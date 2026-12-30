<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Bulk_Import {

	const BATCH_SIZE = 40;
	const MAX_ROWS   = 25000;
	const MAX_BYTES  = 20971520;
	const JOB        = 'cx_sidrena_imp_';
	const JOB_TTL    = HOUR_IN_SECONDS;
	const PART_ROWS  = 500;
	const PART_BYTES = 1048576;
	const BIG_SHARE = 0.2;

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		$handlers = array(
			'wp_ajax_sidrena_cijena_import_parse'    => 'ajax_parse',
			'wp_ajax_sidrena_cijena_import_run'      => 'ajax_run',
			'wp_ajax_sidrena_cijena_import_list'     => 'ajax_list',
			'wp_ajax_sidrena_cijena_import_confirm'  => 'ajax_confirm',
			'wp_ajax_sidrena_cijena_import_history'  => 'ajax_history',
			'wp_ajax_sidrena_cijena_import_template' => 'ajax_template',
		);
		$tidy     = is_admin() ? array( 'purge_legacy_upload_imports', 'purge_old_jobs', 'purge_expired_jobs' ) : array();
		foreach ( $handlers as $action => $method ) {
			add_action( $action, array( $this, $method ) );
		}
		foreach ( $tidy as $method ) {
			add_action( 'admin_init', array( $this, $method ) );
		}
	}

	private function refuse_with_woocommerce() {
		$shop = CX_Sidrena_Plugin::woocommerce_active();
		if ( ! $shop ) {
			return;
		}
		wp_send_json_error( array( 'message' => __( 'Bulk import is no longer available with WooCommerce. Import bazna cijene on the Import tab.', 'cx-sidrena' ) ) );
	}

	public function ajax_parse() {
		check_ajax_referer( 'sidrena_cijena_import', 'nonce', true );
		$with_woo = CX_Sidrena_Plugin::woocommerce_active();

		$may = CX_Sidrena_Plugin::current_user_can_manage();
		if ( ! $may ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to import.', 'cx-sidrena' ) ), 403 );
		}

		$upload = isset( $_FILES['file'] ) ? $_FILES['file'] : null;
		if ( empty( $upload ) || ! isset( $upload['tmp_name'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Upload a CSV or XML file.', 'cx-sidrena' ) ) );
		}

		$cilj  = '';
		$redak = null;
		$kept  = null;
		$also  = array();
		if ( $with_woo ) {
			$cilj = isset( $_POST['cilj'] ) ? sanitize_text_field( wp_unslash( $_POST['cilj'] ) ) : '';
			$sent = isset( $_POST['redak'] ) ? trim( (string) wp_unslash( $_POST['redak'] ) ) : '';
			if ( '' !== $sent ) {
				if ( 1 !== preg_match( '/^\d{1,7}$/', $sent ) ) {
					$this->parse_fail( __( 'This is not a valid file.', 'cx-sidrena' ), 'bad_row' );
				}
				$redak = (int) $sent;
			}
		}

		if ( ! empty( $upload['error'] ) ) {
			wp_send_json_error( array( 'message' => __( 'File upload failed.', 'cx-sidrena' ) ) );
		}

		$fname = isset( $upload['name'] ) ? sanitize_file_name( wp_unslash( $upload['name'] ) ) : '';
		$kind  = strtolower( pathinfo( $fname, PATHINFO_EXTENSION ) );
		if ( 'csv' !== $kind && 'xml' !== $kind && 'txt' !== $kind ) {
			if ( $with_woo && 'ods' === $kind ) {
				$this->parse_fail( $this->excel_message( 'ods' ), 'ods' );
			}
			if ( ! $with_woo || ( 'xls' !== $kind && 'xlsx' !== $kind ) ) {
				$this->parse_fail( $with_woo ? $this->excel_message( 'other' ) : __( 'This import reads only CSV and XML.', 'cx-sidrena' ), 'other' );
			}
		}

		$path = isset( $upload['tmp_name'] ) ? (string) $upload['tmp_name'] : '';
		if ( '' === $path || ! is_uploaded_file( $path ) ) {
			wp_send_json_error( array( 'message' => __( 'This is not a valid file.', 'cx-sidrena' ) ) );
		}
		$size = filesize( $path );
		if ( false === $size || self::MAX_BYTES < $size ) {
			wp_send_json_error( array( 'message' => __( 'The import takes files up to 20 MB, and this one is larger.', 'cx-sidrena' ) ) );
		}
		$body = file_get_contents( $path );
		if ( false === $body || '' === trim( $body ) ) {
			$this->parse_fail( __( 'There is nothing in this file.', 'cx-sidrena' ), 'empty' );
		}
		$sha256 = hash( 'sha256', $body );

		$reader = CX_Sidrena_Import_Parse::instance();
		$sheets = null;
		$box = $with_woo ? CX_Sidrena_Import_Excel::container( $body ) : '';
		if ( '' === $box && $with_woo && ( 'xls' === $kind || 'xlsx' === $kind ) && preg_match( '/^(\xEF\xBB\xBF)?\s*</', $body ) ) {
			$this->parse_fail( $this->excel_message( 'xls' ), 'xls' );
		}
		if ( '' !== $box ) {
			$sheet = CX_Sidrena_Import_Excel::instance()->read( $body, self::MAX_ROWS );
			if ( is_wp_error( $sheet ) ) {
				$why = $sheet->get_error_code();
				$this->parse_fail( 'empty' === $why ? __( 'There is nothing in this file.', 'cx-sidrena' ) : $this->excel_message( $why ), $why );
			}
			if ( ! empty( $sheet['more'] ) ) {
				$this->parse_fail( self::too_many_rows_message(), 'rows' );
			}
			$grid   = $sheet['rows'];
			$sheets = $sheet['sheets'];
			unset( $sheet );
			$target = $this->shape_key( $cilj );
			$kept   = null === $redak ? $this->kept_shape( $target ) : null;
			$also   = null === $redak ? $this->names_candidates( $target ) : array();
			$table  = $reader->parse_grid( $grid, $redak, $this->known_name(), $also ? (array) $kept + array( 'also' => $also ) : $kept );
			if ( is_wp_error( $table ) ) {
				$why = $table->get_error_code();
				$this->parse_fail( $table->get_error_message(), 'too_many_rows' === $why ? 'rows' : ( 'bad_row' === $why ? 'bad_row' : 'empty' ) );
			}
		} else {
			$body = $reader->normalize_encoding( $body );
			if ( $with_woo && ! $this->is_utf8( $body ) ) {
				$this->parse_fail( __( "Letters such as č, ć and ž can't be read in this file. Save it as CSV UTF-8 and upload it again.", 'cx-sidrena' ), 'encoding' );
			}
			if ( 'xml' === $kind ) {
				$table = $reader->parse_xml( $body );
			} elseif ( ! $with_woo ) {
				$table = $reader->parse_csv( $body );
			} else {
				$target = $this->shape_key( $cilj );
				$kept   = null === $redak ? $this->kept_shape( $target ) : null;
				$also   = null === $redak ? $this->names_candidates( $target ) : array();
				$table  = $reader->parse_csv_table( $body, $redak, $this->known_name(), $also ? (array) $kept + array( 'also' => $also ) : $kept );
				if ( is_wp_error( $table ) && 'bad_row' === $table->get_error_code() ) {
					$this->parse_fail( $table->get_error_message(), 'bad_row' );
				}
			}
			if ( is_wp_error( $table ) ) {
				if ( 'too_many_rows' === $table->get_error_code() ) {
					$this->parse_fail( $table->get_error_message(), 'rows' );
				}
				$texted = array_filter( preg_split( '/\r\n|\r|\n/', $body ), 'trim' );
				$this->parse_fail( $table->get_error_message(), ( 'csv' === $table->get_error_code() && count( $texted ) < 2 ) ? 'empty' : 'other' );
			}
		}
		unset( $body );

		$this->no_db_cache();
		$this->purge_old_jobs();
		$this->purge_expired_jobs();

		$token = $this->store_job( $table['fields'], $table['rows'], $fname, 'xml' === $kind ? 'xml' : 'csv' );
		if ( '' === $token ) {
			wp_send_json_error( array( 'message' => __( 'The file could not be kept for the import in the database. Nothing was imported.', 'cx-sidrena' ) ) );
		}
		if ( $with_woo ) {
			$extra = array( 'sha256' => $sha256 );
			if ( isset( $table['header'] ) ) {
				$extra['redak'] = (int) $table['header']['row'];
				$extra['lines'] = $table['lines'];
			}
			$job = $this->job_get( $token );
			if ( ! is_array( $job ) || ! $this->job_put( $token, $extra + $job ) ) {
				$this->delete_job( $token );
				$this->parse_fail( __( 'The file could not be kept for the import in the database. Nothing was imported.', 'cx-sidrena' ), 'other' );
			}
		}

		$guessed = array( 'sku' => $reader->guess_sku_field( $table['fields'] ) );
		foreach ( self::name_aliases() as $key => $names ) {
			$guessed[ $key ] = $reader->guess_named_field( $table['fields'], $names );
		}
		$guessed = $this->till_guesses( $table['fields'], $with_woo, $guessed );
		$about   = array();
		if ( isset( $table['header'] ) ) {
			if ( 'applied' === $table['saved'] && is_array( $kept ) ) {
				$guessed = $this->kept_guesses( $guessed, $kept, $table['fields'] );
			}
			$from = null === ( $table['also'] ?? null ) ? null : ( $also[ $table['also'] ] ?? null );
			if ( 'header' === $table['saved'] && is_array( $from ) ) {
				$guessed = $this->kept_guesses( $guessed, $from, $table['fields'] );
			}
			$about = $this->table_answer( $table, $guessed );
			if ( 'header' === $table['saved'] && is_array( $from ) ) {
				$about['saved_from'] = $this->names_from( $from );
			}
		}

		$answer = null === $sheets ? array() : array( 'sheets' => $sheets );
		wp_send_json_success(
			$answer + array(
				'token'    => $token,
				'fields'   => $table['fields'],
				'total'    => count( $table['rows'] ),
				'preview'  => array_slice( $table['rows'], 0, 4 ),
				'filename' => $fname,
				'guessed'  => $guessed,
			) + $about
		);
	}

	private static function name_aliases() {
		return array(
			'name'            => array( 'naziv', 'name', 'title', 'proizvod', 'product', 'product_name', 'usluga' ),
			'url'             => array( 'url', 'link', 'permalink', 'href' ),
			'regular'         => array( 'cijena_redovna', 'maloprodajna_cijena', 'maloprodajna', 'regular_price', 'regular', 'price', 'cijena', 'cijena_s_pdvom', 'cijena_s_pdv_om' ),
			'sale'            => array( 'cijena_akcijska', 'sale_price', 'sale', 'akcijska' ),
			'sidrena'         => array( 'sidrena_cijena', 'sidrena', 'bazna_cijena', 'anchor_price' ),
			'datum'           => array( 'sidrena_datum', 'sidrena_cijena_datum', 'datum', 'sidrena_datum', 'datum_sidrene' ),
			'vrsta'           => array( 'vrsta', 'tip', 'type', 'usluga_proizvod' ),
			'poslovnica'      => array( 'poslovnica', 'oznaka', 'outlet' ),
			'jedinica'        => array( 'jedinica_mjere', 'jedinica', 'unit', 'unit_of_measure', 'mjerna_jedinica' ),
			'jedinica_cijena' => array( 'cijena_jedinice_mjere', 'cijena_jedinice', 'cijena_za_jedinicu', 'cijena_za_jedinicu_mjere', 'unit_price' ),
			'marka'           => array( 'marka', 'brand', 'proizvodjac', 'manufacturer' ),
			'barkod'          => array( 'barkod', 'barcode', 'ean', 'ean_barkod', 'gtin' ),
			'oblik'           => array( 'naziv_posebnog_oblika', 'oblik', 'naziv_posebnog_oblika_prodaje' ),
			'cjm'             => array( 'cjm', 'sidrena_cijena_cjm' ),
			'cjm_suffix'      => array( 'cjm_suffix', 'cjm_dodatak', 'sidrena_cijena_cjm_suffix' ),
			'dostupnost'      => array( 'dostupnost', 'availability', 'stock_status', 'zaliha' ),
			'id'              => array( 'id' ),
		);
	}

	private static function till_aliases() {
		return array(
			'name'     => array( 'naziv_artikla', 'naziv_usluge', 'artikl', 'opis', 'naziv_proizvoda' ),
			'regular'  => array( 'mpc', 'mpc_s_pdv', 'mp_cijena', 'cijena_s_pdv', 'prodajna_cijena', 'vpc_s_pdv' ),
			'sidrena'  => array( 'bazna', 'bazna_mpc' ),
			'datum'    => array( 'datum_bazne', 'datum_bazne_cijene' ),
			'jedinica' => array( 'jmj', 'jm', 'jed_mj', 'mjera' ),
			'sale'     => array( 'akcijska_cijena', 'akcijska_mpc', 'mpc_akcija' ),
			'sku'      => array( 'sifra_proizvoda' ),
			'marka'    => array( 'marka_proizvoda' ),
		);
	}

	private function known_name() {
		$all = array( 'sku', 'sifra', 'sifra_artikla', 'article', 'artikl', 'product_sku', 'productsku' );
		foreach ( array( self::name_aliases(), self::till_aliases() ) as $lists ) {
			foreach ( $lists as $names ) {
				$all = array_merge( $all, $names );
			}
		}
		$all = array_fill_keys( $all, true );

		return static function ( $cell ) use ( $all ) {
			$norm = str_replace( array( ' ', '-', '.' ), '_', strtolower( remove_accents( (string) $cell ) ) );
			return isset( $all[ $norm ] );
		};
	}

	private function table_answer( $parsed, $guessed ) {
		$reader = CX_Sidrena_Import_Parse::instance();
		$fields = $parsed['fields'];
		$width  = count( $fields );
		$row    = (int) $parsed['header']['row'];
		$code   = array_values( array_filter( array( $guessed['sku'], $guessed['id'] ) ) );
		$price  = array_values( array_filter( array( $guessed['regular'], $guessed['sale'], $guessed['sidrena'], $guessed['jedinica_cijena'] ) ) );
		$assoc  = static function ( $cells ) use ( $fields ) {
			$out = array();
			foreach ( $fields as $i => $f ) {
				$out[ $f ] = isset( $cells[ $i ] ) ? (string) $cells[ $i ] : '';
			}
			return $out;
		};

		$head  = array();
		$names = array_fill( 0, $width, '' );
		foreach ( $parsed['head'] as $h ) {
			$n     = (int) $h[0];
			$cells = null === $h[1] ? array_fill( 0, $width, '' ) : array_values( $h[1] );
			if ( null === $h[1] ) {
				$kind = 'empty';
			} elseif ( $n < $row ) {
				$kind = 'above';
			} elseif ( $n === $row ) {
				$kind  = 'names';
				$names = $cells;
			} else {
				$kind = '' !== $reader->heading_of( $assoc( $cells ), $code, $price ) ? 'section' : 'data';
			}
			$head[] = array(
				'row'   => $n,
				'kind'  => $kind,
				'cells' => $cells,
			);
		}

		$examples = array_fill( 0, $width, array() );
		$has_text = array();
		$taken    = 0;
		$services = '';
		foreach ( $parsed['rows'] as $r ) {
			$heading = $reader->heading_of( $r, $code, $price );
			if ( '' !== $heading ) {
				if ( '' === $services && $reader->is_services_heading( $heading ) ) {
					$services = $heading;
				}
			} elseif ( $taken < 5 ) {
				foreach ( $fields as $i => $f ) {
					$examples[ $i ][] = (string) $r[ $f ];
				}
				++$taken;
			}
			foreach ( $fields as $i => $f ) {
				if ( ! isset( $has_text[ $i ] ) && '' !== (string) $r[ $f ] ) {
					$has_text[ $i ] = true;
				}
			}
		}
		$columns = array();
		foreach ( $fields as $i => $f ) {
			$columns[] = array(
				'n'        => $i + 1,
				'field'    => $f,
				'name'     => (string) $names[ $i ],
				'examples' => $examples[ $i ],
				'empty'    => '' === (string) $names[ $i ] && ! isset( $has_text[ $i ] ),
			);
		}
		$options = array();
		foreach ( $parsed['options'] as $o ) {
			$options[] = array(
				'row'   => (int) $o[0],
				'cells' => array_values( $o[1] ),
			);
		}

		return array(
			'header'           => $parsed['header'],
			'saved'            => $parsed['saved'],
			'head_rows'        => $head,
			'header_options'   => $options,
			'columns'          => $columns,
			'services_heading' => $services,
		);
	}

	const SHAPE_LATER_KEYS = array( 'barkod' );

	private function kept_guesses( $guessed, $kept, $fields ) {
		$out   = array_fill_keys( array_keys( $guessed ), '' );
		$known = is_array( $kept['keys'] ) ? $kept['keys'] : array();
		foreach ( self::SHAPE_LATER_KEYS as $key ) {
			if ( array_key_exists( $key, $out ) && ! in_array( $key, $known, true ) ) {
				$out[ $key ] = $guessed[ $key ];
			}
		}
		foreach ( (array) $kept['map'] as $key => $field ) {
			if ( array_key_exists( $key, $out ) && in_array( (string) $field, $fields, true ) ) {
				$out[ $key ] = (string) $field;
			}
		}

		return $out;
	}

	const SHAPE_OPTION = 'cx_sidrena_uvoz_oblik';

	private function shape_key( $cilj ) {
		if ( '' === (string) $cilj ) {
			return '';
		}
		if ( 'webshop' === strtolower( (string) $cilj ) ) {
			return 'webshop';
		}
		$place = $this->place_by_code( $cilj );

		return null === $place ? '' : (string) $place['id'];
	}

	private function kept_shape( $key ) {
		if ( '' === $key ) {
			return null;
		}
		$all = get_option( self::SHAPE_OPTION, array() );
		$one = is_array( $all ) && isset( $all[ $key ] ) && is_array( $all[ $key ] ) ? $all[ $key ] : null;
		if ( null === $one || ! isset( $one['redak'], $one['fields'], $one['map'] ) || ! is_array( $one['fields'] ) ) {
			return null;
		}
		if ( 'webshop' !== $key ) {
			$place = null;
			foreach ( CX_Sidrena_Poslovnice::instance()->all() as $p ) {
				if ( (string) $p['id'] === $key ) {
					$place = $p;
				}
			}
			if ( null === $place || ! isset( $one['oznaka'] ) || CX_Sidrena_Poslovnice::code_key( $place['oznaka'] ) !== CX_Sidrena_Poslovnice::code_key( (string) $one['oznaka'] ) ) {
				return null;
			}
		}

		return array(
			'redak'  => (int) $one['redak'],
			'fields' => array_values( array_map( 'strval', $one['fields'] ) ),
			'map'    => (array) $one['map'],
			'keys'   => isset( $one['keys'] ) && is_array( $one['keys'] ) ? array_values( array_map( 'strval', $one['keys'] ) ) : null,
		);
	}

	const NAMES_OPTION = 'cx_sidrena_uvoz_nazivi';

	const NAMES_KEEP = 50;

	private function names_candidates( $key ) {
		$all  = '' === (string) $key ? array() : get_option( self::NAMES_OPTION, array() );
		$own  = array();
		$any  = array();
		$code = '';
		foreach ( 'webshop' === (string) $key || ! $all ? array() : CX_Sidrena_Poslovnice::instance()->all() as $place ) {
			if ( (string) $place['id'] === (string) $key ) {
				$code = CX_Sidrena_Poslovnice::code_key( (string) $place['oznaka'] );
			}
		}
		foreach ( array_reverse( is_array( $all ) ? array_values( $all ) : array() ) as $one ) {
			if ( ! is_array( $one ) || ! isset( $one['redak'], $one['fields'], $one['map'], $one['cilj'] ) || ! is_array( $one['fields'] ) ) {
				continue;
			}
			$same = (string) $one['cilj'] === (string) $key
				&& ( 'webshop' === (string) $key || CX_Sidrena_Poslovnice::code_key( (string) ( $one['oznaka'] ?? '' ) ) === $code );
			if ( $same ) {
				$own[] = $one;
			} else {
				$any[] = $one;
			}
		}

		return array_merge( $own, $any );
	}

	private function names_from( $one ) {
		if ( 'webshop' === (string) $one['cilj'] ) {
			return array( 'at' => (int) ( $one['at'] ?? 0 ), 'cilj' => 'webshop', 'naziv' => __( 'Webshop', 'cx-sidrena' ) );
		}
		$code  = (string) ( $one['oznaka'] ?? '' );
		$naziv = '';
		foreach ( CX_Sidrena_Poslovnice::instance()->all() as $place ) {
			if ( (string) $place['id'] === (string) $one['cilj'] && CX_Sidrena_Poslovnice::code_key( (string) $place['oznaka'] ) === CX_Sidrena_Poslovnice::code_key( $code ) ) {
				$naziv = '' !== (string) $place['naziv'] ? (string) $place['naziv'] : (string) $place['oznaka'];
			}
		}

		return array( 'at' => (int) ( $one['at'] ?? 0 ), 'cilj' => $code, 'naziv' => $naziv );
	}

	private function keep_names( $state ) {
		$shape = $state['shape'];
		$key   = 'usluge' === $state['kind'] ? 'webshop' : (string) $state['place_id'];
		if ( '' === $key || (int) $shape['redak'] <= 0 ) {
			return;
		}
		$fields = array_values( (array) $shape['fields'] );
		$all    = get_option( self::NAMES_OPTION, array() );
		$out    = array();
		foreach ( is_array( $all ) ? $all : array() as $one ) {
			if ( is_array( $one ) && (string) ( $one['cilj'] ?? '' ) === (string) $key && array_values( (array) ( $one['fields'] ?? array() ) ) === $fields ) {
				continue;
			}
			$out[] = $one;
		}
		$add = array(
			'redak'  => (int) $shape['redak'],
			'fields' => $fields,
			'map'    => (array) $shape['map'],
			'keys'   => isset( $shape['keys'] ) && is_array( $shape['keys'] ) ? array_values( $shape['keys'] ) : null,
			'at'     => (int) $state['at'],
			'cilj'   => $key,
			'oznaka' => (string) $state['oznaka'],
		);
		update_option( self::NAMES_OPTION, array_slice( array_merge( $out, array( $add ) ), -self::NAMES_KEEP ), false );
	}

	public static function forget_gone_places( $deleted = array(), $renamed = array() ) {
		self::forget_gone_histories( $deleted, $renamed );
		$all = get_option( self::SHAPE_OPTION, null );
		if ( ! is_array( $all ) ) {
			return;
		}
		$gone = array();
		foreach ( (array) $deleted as $code ) {
			$gone[ CX_Sidrena_Poslovnice::code_key( (string) $code ) ] = true;
		}
		$moved = array();
		foreach ( (array) $renamed as $from => $to ) {
			$moved[ CX_Sidrena_Poslovnice::code_key( (string) $from ) ] = (string) $to;
		}
		$ids = array();
		foreach ( CX_Sidrena_Poslovnice::instance()->all() as $p ) {
			$ids[ (string) $p['id'] ] = true;
		}
		$out = array();
		foreach ( $all as $key => $one ) {
			if ( 'webshop' === (string) $key ) {
				$out[ $key ] = $one;
				continue;
			}
			$code = is_array( $one ) && isset( $one['oznaka'] ) ? CX_Sidrena_Poslovnice::code_key( (string) $one['oznaka'] ) : '';
			if ( ! isset( $ids[ (string) $key ] ) || isset( $gone[ $code ] ) ) {
				continue;
			}
			if ( isset( $moved[ $code ] ) ) {
				$one['oznaka'] = $moved[ $code ];
			}
			$out[ $key ] = $one;
		}
		if ( $out !== $all ) {
			update_option( self::SHAPE_OPTION, $out, false );
		}
	}

	private static function forget_gone_histories( $deleted, $renamed ) {
		global $wpdb;
		$gone = array();
		foreach ( (array) $deleted as $code ) {
			$gone[ CX_Sidrena_Poslovnice::code_key( (string) $code ) ] = true;
		}
		$moved = array();
		foreach ( (array) $renamed as $from => $to ) {
			$moved[ CX_Sidrena_Poslovnice::code_key( (string) $from ) ] = (string) $to;
		}
		$ids = array();
		foreach ( CX_Sidrena_Poslovnice::instance()->all() as $p ) {
			$ids[ (string) $p['id'] ] = true;
		}
		$ids[ self::WEBSHOP_ID ] = true;
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::HISTORY ) . '%' ) );
		foreach ( (array) $names as $name ) {
			$one  = get_option( $name, null );
			$code = is_array( $one ) && isset( $one['oznaka'] ) ? CX_Sidrena_Poslovnice::code_key( (string) $one['oznaka'] ) : '';
			if ( ! isset( $ids[ substr( (string) $name, strlen( self::HISTORY ) ) ] ) || isset( $gone[ $code ] ) ) {
				delete_option( $name );
			} elseif ( isset( $moved[ $code ] ) ) {
				$one['oznaka'] = $moved[ $code ];
				update_option( $name, $one, false );
			}
		}
		$kept = get_option( self::TARGETS_OPTION, null );
		if ( ! is_array( $kept ) ) {
			return;
		}
		$out = $kept;
		foreach ( $kept as $k => $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['kind'], $entry['place_id'] ) || 'mjesto' !== $entry['kind'] || ! empty( $entry['gone'] ) ) {
				continue;
			}
			$code = isset( $entry['oznaka'] ) ? CX_Sidrena_Poslovnice::code_key( (string) $entry['oznaka'] ) : '';
			if ( ! isset( $ids[ (string) $entry['place_id'] ] ) || isset( $gone[ $code ] ) ) {
				$out[ $k ]['gone'] = true;
			}
		}
		if ( $out !== $kept ) {
			update_option( self::TARGETS_OPTION, $out, false );
		}
	}

	public function ajax_run() {
		check_ajax_referer( 'sidrena_cijena_import', 'nonce', true );
		$to_woo = CX_Sidrena_Plugin::woocommerce_active();
		if ( $to_woo ) {
			$this->ajax_run_woo();
			return;
		}

		$may = CX_Sidrena_Plugin::current_user_can_manage();
		if ( ! $may ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to import.', 'cx-sidrena' ) ), 403 );
		}

		$isti_place = isset( $_POST['import_poslovnica'] ) ? sanitize_text_field( wp_unslash( $_POST['import_poslovnica'] ) ) : '';
		if ( '' !== $isti_place && 'webshop' !== $isti_place && CX_Sidrena_Settings::instance()->is_isti_cjenik() && null !== CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $isti_place ) ) {
			wp_send_json_error( array( 'message' => CX_Sidrena_Settings::isti_cjenik_refusal( $isti_place ) ) );
		}

		$job_key    = isset( $_POST['token'] ) ? sanitize_key( wp_unslash( $_POST['token'] ) ) : '';
		$start      = isset( $_POST['offset'] ) ? absint( wp_unslash( $_POST['offset'] ) ) : 0;
		$posted_map = isset( $_POST['map'] ) && is_array( $_POST['map'] ) ? wp_unslash( $_POST['map'] ) : array();

		$this->no_db_cache();
		$job = $this->load_job( $job_key );
		if ( null === $job ) {
			wp_send_json_error( array( 'message' => __( 'This import was not found or has expired (an import is kept for an hour after the file is read). Nothing was imported. Upload the file again.', 'cx-sidrena' ) ) );
		}

		$sku_col = isset( $posted_map['sku'] ) ? sanitize_text_field( $posted_map['sku'] ) : '';
		$id_col  = isset( $posted_map['id'] ) ? sanitize_text_field( $posted_map['id'] ) : '';
		$woo_on  = CX_Sidrena_Plugin::woocommerce_active();

		if ( $woo_on && '' === $sku_col && '' === $id_col ) {
			wp_send_json_error( array( 'message' => __( 'Choose which column has the SKU or the ID.', 'cx-sidrena' ) ) );
		}

		$outlet = isset( $_POST['import_poslovnica'] ) ? sanitize_text_field( wp_unslash( $_POST['import_poslovnica'] ) ) : '';
		if ( '' === $outlet ) {
			wp_send_json_error( array( 'message' => __( 'Select the place of sale to import into.', 'cx-sidrena' ) ) );
		}
		if ( 'webshop' !== $outlet && null === CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $outlet ) ) {
			wp_send_json_error( array( 'message' => __( 'The selected place of sale does not exist.', 'cx-sidrena' ) ) );
		}

		$columns = $job['fields'];
		if ( '' !== $sku_col && ! in_array( $sku_col, $columns, true ) ) {
			wp_send_json_error( array( 'message' => __( 'The column chosen for SKU is not in the file.', 'cx-sidrena' ) ) );
		}
		if ( '' !== $id_col && ! in_array( $id_col, $columns, true ) ) {
			wp_send_json_error( array( 'message' => __( 'The column chosen for ID is not in the file.', 'cx-sidrena' ) ) );
		}

		$col = array();
		foreach ( array( 'regular', 'sale', 'sidrena', 'name', 'url', 'dostupnost', 'datum', 'jedinica', 'jedinica_cijena', 'marka', 'barkod', 'oblik', 'cjm', 'cjm_suffix', 'vrsta', 'poslovnica' ) as $key ) {
			$col[ $key ] = $this->mapped_field( $posted_map, $key, $columns );
		}
		$retail_is_display  = $this->is_display_retail_column( $col['regular'] );
		$sidrena_is_display = $this->file_has_display_retail( $columns );
		$flag_field         = $this->special_form_flag_field( $columns );

		$total = (int) $job['total'];
		$batch = $this->job_rows( $job_key, $job, $start, self::BATCH_SIZE );
		if ( null === $batch ) {
			$this->delete_job( $job_key );
			wp_send_json_error( array( 'message' => __( 'Part of this import is missing on the server. Nothing was imported. Upload the file again.', 'cx-sidrena' ) ) );
		}
		$n = array();
		foreach ( array( 'updated', 'skipped', 'missing', 'created', 'special', 'unpub', 'unclear', 'other' ) as $key ) {
			$n[ $key ] = isset( $_POST[ $key ] ) ? absint( wp_unslash( $_POST[ $key ] ) ) : 0;
		}
		$examples  = array();
		$excel     = null;
		$ean_field = $this->ean_fallback_field( $columns, $col['barkod'] );
		$amounts   = array_filter( array( $col['regular'], $col['sale'], $col['sidrena'], $col['jedinica_cijena'] ) );
		$from_xml  = isset( $job['kind'] ) && 'xml' === $job['kind'];
		$at        = $start;

		if ( ! $woo_on ) {
			$katalog = CX_Sidrena_Catalog::instance();
			$working = 0 === $start ? array( 'catalog' => $this->catalog_sha(), 'rows' => null ) : $this->job_get( $job_key . '_w' );
			if ( ! is_array( $working ) || ! isset( $working['catalog'] ) || ( 0 !== $start && ! is_array( $working['rows'] ) ) ) {
				$this->delete_job( $job_key );
				wp_send_json_error( array( 'message' => __( 'Part of this import is missing on the server. Nothing was imported. Upload the file again.', 'cx-sidrena' ) ) );
			}
			$katalog->begin_batch( $working['rows'] );
			$names_there = null;

			foreach ( $batch as $cells ) {
				++$at;
				if ( ! is_array( $cells ) ) {
					++$n['skipped'];
					continue;
				}
				$unread = $this->unread_amounts( $cells, $amounts );
				if ( $unread ) {
					++$n['unclear'];
					foreach ( $unread as $column => $value ) {
						if ( count( $examples ) < 5 ) {
							$examples[] = array(
								'line'   => $from_xml ? $at : $at + 1,
								'xml'    => $from_xml,
								'naziv'  => ( $col['name'] && isset( $cells[ $col['name'] ] ) ) ? sanitize_text_field( (string) $cells[ $col['name'] ] ) : '',
								'column' => sanitize_text_field( (string) $column ),
								'value'  => sanitize_text_field( (string) $value ),
							);
						}
					}
					continue;
				}
				if ( $retail_is_display && $this->special_form_unnamed( $cells, $flag_field, $col['oblik'] ) ) {
					++$n['special'];
					continue;
				}

				$item = $this->catalog_item_from_map( $cells, $sku_col, $col['name'], $col['url'], $col['regular'], $col['sale'], $col['sidrena'], $col['dostupnost'], $col['jedinica'], $col['jedinica_cijena'], $col['marka'], $col['oblik'], $col['cjm'], $col['cjm_suffix'], $col['vrsta'], $col['datum'], $col['poslovnica'] );
				$cut  = $this->barcode_into( $item, $cells, $col['barkod'], $ean_field );
				if ( null !== $cut && null === $excel ) {
					$excel = array(
						'line'    => $from_xml ? $at : $at + 1,
						'xml'     => $from_xml,
						'message' => self::excel_barcode_message( $cut ),
					);
				}
				$id_cell   = ( '' !== $id_col && isset( $cells[ $id_col ] ) ) ? trim( (string) $cells[ $id_col ] ) : '';
				$manual_id = $this->import_id_target( $id_cell, false )['catalog'];
				if ( '' !== $manual_id ) {
					$item['id'] = $manual_id;
					$this->keep_stored_sku( $item, $katalog );
				}
				if ( $sidrena_is_display && '' === $manual_id && '' === CX_Sidrena_Money::plain_text( wp_unslash( (string) $item['sku'] ) ) ) {
					if ( null === $names_there ) {
						$names_there = $this->stored_names_of( $katalog, $katalog->row_poslovnica( array( 'poslovnica' => isset( $item['poslovnica'] ) ? $item['poslovnica'] : '' ) ) );
					}
					if ( isset( $names_there[ CX_Sidrena_Money::plain_text( wp_unslash( (string) $item['naziv'] ) ) ] ) ) {
						++$n['skipped'];
						continue;
					}
				}

				$did = $katalog->upsert_working_row( $item );
				if ( in_array( $did, array( 'updated', 'created' ), true ) && ! $katalog->is_public_row( $katalog->last_upsert_row() ) ) {
					++$n['unpub'];
				}

				++$n[ in_array( $did, array( 'updated', 'created', 'other' ), true ) ? $did : 'skipped' ];
			}

			if ( $at < $total ) {
				$kept = $this->job_put( $job_key . '_w', array( 'catalog' => $working['catalog'], 'rows' => $katalog->batch_rows() ) );
				$katalog->drop_batch();
				if ( ! $kept ) {
					$this->delete_job( $job_key );
					wp_send_json_error( array( 'message' => __( 'The import could not keep its progress in the database. Nothing was imported. Upload the file again.', 'cx-sidrena' ) ) );
				}
			} elseif ( $this->catalog_sha() !== $working['catalog'] ) {
				$katalog->drop_batch();
				$this->delete_job( $job_key );
				wp_send_json_error( array( 'message' => __( 'The price list was changed while the import was running (in another tab or by another user). Nothing was imported. Upload the file again.', 'cx-sidrena' ) ) );
			} else {
				CX_Sidrena_History::with(
					array( 'type' => 'bulk' ),
					static function () use ( $katalog ) {
						$katalog->commit_batch( true );
					}
				);
			}
		}

		$done = $at >= $total;
		if ( $done ) {
			$this->delete_job( $job_key );
			if ( $woo_on && class_exists( 'CX_Sidrena_Export' ) ) {
				$feeds = CX_Sidrena_Export::instance();
				$feeds->queue_public_xml();
			}
		}

		wp_send_json_success(
			array( 'offset' => $at, 'total' => $total ) + $n + array(
				'unclear_examples' => $examples,
				'barcode_excel'    => $excel,
				'done'             => $done,
				'percent'          => $total ? (int) round( ( $at / $total ) * 100 ) : 100,
			)
		);
	}

	private function stored_names_of( $catalog, $list ) {
		$names = array();
		foreach ( $catalog->all() as $stored ) {
			if ( is_array( $stored ) && $catalog->row_poslovnica( $stored ) === $list ) {
				$names[ isset( $stored['naziv'] ) ? (string) $stored['naziv'] : '' ] = true;
			}
		}

		return $names;
	}

	private function import_id_target( $raw, $woo ) {
		$cell = trim( (string) $raw );
		$to   = array( 'woo' => 0, 'catalog' => '' );
		if ( '' === $cell ) {
			return $to;
		}
		if ( preg_match( '/^d(\d+)$/i', $cell, $digits ) ) {
			$to['catalog'] = $digits[1];
		} elseif ( preg_match( '/^\d+$/', $cell ) ) {
			$to['woo']     = $woo ? (int) $cell : 0;
			$to['catalog'] = $woo ? '' : $cell;
		}

		return $to;
	}

	private function mapped_field( $map, $key, $fields ) {
		$column = isset( $map[ $key ] ) ? sanitize_text_field( $map[ $key ] ) : '';

		return ( '' !== $column && in_array( $column, $fields, true ) ) ? $column : '';
	}

	private function mapped_text( $row, $field ) {
		$cell = ( '' !== $field && is_array( $row ) && isset( $row[ $field ] ) ) ? trim( (string) $row[ $field ] ) : '';

		return '' === $cell ? null : $cell;
	}

	private function catalog_item_from_map( $row, $sku_field, $name, $url, $regular, $sale, $sidrena, $dostupnost, $jedinica, $jedinica_cijena, $marka, $oblik, $cjm, $cjm_suffix, $vrsta, $datum, $poslovnica ) {
		$cell  = static function ( $column ) use ( $row ) {
			return ( $column && isset( $row[ $column ] ) ) ? $row[ $column ] : null;
		};
		$price = function ( $column ) use ( $cell ) {
			$raw = $cell( $column );

			return null === $raw ? '' : $this->import_price( $raw );
		};
		$mpc        = $price( $regular );
		$akcijska   = $price( $sale );
		$named_form = $this->is_display_retail_column( $regular ) && null !== $this->mapped_text( $row, $oblik );
		if ( $named_form && '' === $akcijska ) {
			$akcijska = $mpc;
		}

		$text  = static function ( $column ) use ( $cell ) {
			$raw = $cell( $column );

			return null === $raw ? '' : $raw;
		};

		$item = array(
			'naziv'           => $text( $name ),
			'sku'             => $text( $sku_field ),
			'url'             => $text( $url ),
			'cijena_redovna'  => $named_form ? '' : $mpc,
			'cijena_akcijska' => $akcijska,
			'sidrena_cijena'  => $price( $sidrena ),
		);
		$optional = array(
			array( 'marka', $marka ),
			array( 'dostupnost', $dostupnost ),
			array( 'jedinica_mjere', $jedinica ),
			array( 'naziv_posebnog_oblika', $oblik ),
			array( 'cjm', $cjm ),
			array( 'cjm_suffix', $cjm_suffix ),
			array( 'vrsta', $vrsta ),
			array( 'sidrena_datum', $datum ),
			array( 'poslovnica', $poslovnica ),
		);
		foreach ( $optional as $pair ) {
			$this->assign_mapped_text( $item, $pair[0], $row, $pair[1] );
		}
		$chosen = isset( $_POST['import_poslovnica'] ) ? sanitize_text_field( wp_unslash( $_POST['import_poslovnica'] ) ) : null;
		if ( null !== $chosen ) {
			$item['poslovnica'] = in_array( strtolower( $chosen ), array( '', 'webshop' ), true ) ? '' : $chosen;
		}
		$per_unit = $jedinica_cijena ? $this->import_price( null === $cell( $jedinica_cijena ) ? '' : $cell( $jedinica_cijena ) ) : '';
		if ( '' !== $per_unit ) {
			$item['cijena_jedinice_mjere'] = $per_unit;
		}

		return $item;
	}

	private function assign_mapped_text( &$item, $key, $row, $field ) {
		$text = $this->mapped_text( $row, $field );
		if ( null !== $text ) {
			$item[ $key ] = $text;
		}
	}

	private function ean_fallback_field( $fields, $barkod ) {
		if ( '' === $barkod ) {
			return '';
		}
		$ean = CX_Sidrena_Import_Parse::instance()->guess_named_field( $fields, array( 'ean_barkod' ) );

		return $ean !== $barkod ? $ean : '';
	}

	private function barcode_into( &$item, $row, $barkod, $ean_field ) {
		$value = $this->mapped_text( $row, $barkod );
		if ( null === $value && '' !== $ean_field ) {
			$value = $this->mapped_text( $row, $ean_field );
		}
		if ( null === $value ) {
			return null;
		}
		if ( 1 === preg_match( '/^\d+(?:[.,]\d+)?E\+?\d+$/iD', $value ) ) {
			return $value;
		}
		$item['barkod'] = $value;

		return null;
	}

	private static function excel_barcode_message( $cell ) {
		return sprintf( __( 'The %1$s came as %2$s: Excel turned it into a number and cut it. In Excel set the column to Text, enter the codes again and save as "CSV UTF-8".', 'cx-sidrena' ), __( 'barcode', 'cx-sidrena' ), $cell );
	}

	private function special_form_flag_field( $fields ) {
		return CX_Sidrena_Import_Parse::instance()->guess_named_field( $fields, array( 'posebni_oblik_prodaje', 'poseban_oblik' ) );
	}

	private function special_form_unnamed( $row, $flag_field, $oblik ) {
		$flag = $this->mapped_text( $row, $flag_field );
		if ( null === $flag || ! in_array( strtolower( $flag ), array( 'da', 'yes', '1', 'true' ), true ) ) {
			return false;
		}

		return null === $this->mapped_text( $row, $oblik );
	}

	private function is_display_retail_column( $field ) {
		$name = str_replace( array( ' ', '-', '.' ), '_', strtolower( remove_accents( (string) $field ) ) );

		return 'maloprodajna_cijena' === $name || 'maloprodajna' === $name;
	}

	private function file_has_display_retail( $fields ) {
		$found = false;
		foreach ( (array) $fields as $column ) {
			$found = $found || $this->is_display_retail_column( $column );
		}

		return $found;
	}

	private function is_cjm_on( $value ) {
		$cell = strtolower( trim( (string) $value ) );

		return 'yes' === $cell || '1' === $cell || 'true' === $cell;
	}

	private function import_price( $value ) {
		$read = CX_Sidrena_Money::read_amount( $value )['value'];

		return class_exists( 'CX_Sidrena_Product_Meta' ) ? CX_Sidrena_Product_Meta::instance()->normalize_price( $read ) : CX_Sidrena_Catalog::instance()->normalize_price( $read );
	}

	private function unread_amounts( $row, $columns ) {
		$out = array();
		foreach ( $columns as $column ) {
			$cell = isset( $row[ $column ] ) ? (string) $row[ $column ] : '';
			if ( '' !== CX_Sidrena_Money::read_amount( $cell )['error'] ) {
				$out[ $column ] = $cell;
			}
		}

		return $out;
	}

	private function no_db_cache() {
		if ( ! defined( 'DONOTCACHEDB' ) ) {
			define( 'DONOTCACHEDB', true );
		}
	}

	public function store_job( $fields, $rows, $name, $kind = 'csv' ) {
		$token = strtolower( (string) wp_generate_password( 32, false, false ) );
		$rows  = array_values( (array) $rows );
		$job   = array(
			'created'  => time(),
			'user'     => get_current_user_id(),
			'filename' => (string) $name,
			'kind'     => 'xml' === $kind ? 'xml' : 'csv',
			'fields'   => array_values( (array) $fields ),
			'total'    => count( $rows ),
			'parts'    => array(),
			'complete' => false,
		);
		if ( ! $this->job_put( $token, $job ) ) {
			return '';
		}

		$part  = array();
		$bytes = 0;
		$from  = 0;
		foreach ( $rows as $i => $row ) {
			$size = strlen( (string) wp_json_encode( $row ) );
			if ( $part && ( count( $part ) >= self::PART_ROWS || $bytes + $size > self::PART_BYTES ) ) {
				if ( ! $this->job_put( $token . '_' . count( $job['parts'] ), $part ) ) {
					$this->delete_job( $token );
					return '';
				}
				$job['parts'][] = $from;
				$part           = array();
				$bytes          = 0;
				$from           = $i;
			}
			$part[] = $row;
			$bytes += $size;
		}
		if ( $part ) {
			if ( ! $this->job_put( $token . '_' . count( $job['parts'] ), $part ) ) {
				$this->delete_job( $token );
				return '';
			}
			$job['parts'][] = $from;
		}

		$job['complete'] = true;
		if ( ! $this->job_put( $token, $job ) ) {
			$this->delete_job( $token );
			return '';
		}

		return $token;
	}

	private function load_job( $token ) {
		if ( ! preg_match( '/^[a-z0-9]{32}$/', (string) $token ) ) {
			return null;
		}

		$job = $this->job_get( $token );
		if ( ! is_array( $job ) || empty( $job['complete'] ) || ! isset( $job['created'], $job['total'], $job['parts'], $job['fields'] ) ) {
			return null;
		}

		if ( (int) $job['created'] < time() - self::JOB_TTL ) {
			$this->delete_job( $token );
			return null;
		}

		return $job;
	}

	private function job_rows( $token, $job, $offset, $count ) {
		$out   = array();
		$parts = array_map( 'intval', (array) $job['parts'] );
		$end   = min( (int) $job['total'], $offset + $count );
		foreach ( $parts as $n => $from ) {
			$to = isset( $parts[ $n + 1 ] ) ? $parts[ $n + 1 ] : (int) $job['total'];
			if ( $to <= $offset || $from >= $end ) {
				continue;
			}
			$rows = $this->job_get( $token . '_' . $n );
			if ( ! is_array( $rows ) || count( $rows ) !== $to - $from ) {
				return null;
			}
			foreach ( $rows as $k => $one ) {
				$pos = $from + $k;
				if ( $pos >= $offset && $pos < $end ) {
					$out[] = $one;
				}
			}
		}

		return count( $out ) === max( 0, $end - $offset ) ? $out : null;
	}

	private function job_get( $key ) {
		global $wpdb;
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::JOB . $key ) );
		if ( ! is_string( $raw ) ) {
			return null;
		}

		return json_decode( $raw, true );
	}

	private function job_put( $key, $value ) {
		global $wpdb;
		$json = wp_json_encode( $value );
		if ( false === $json ) {
			return false;
		}

		$name = self::JOB . $key;
		$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) );
		$ok = $wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => $name,
				'option_value' => $json,
				'autoload'     => 'no',
			)
		);
		if ( false === $ok ) {
			error_log( 'CX Sidrena import: the job could not be written: ' . $wpdb->last_error );
			return false;
		}

		return true;
	}

	private function delete_job( $token ) {
		global $wpdb;
		if ( ! preg_match( '/^[a-z0-9]{32}$/', (string) $token ) ) {
			return;
		}

		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s OR option_name LIKE %s", self::JOB . $token, $wpdb->esc_like( self::JOB . $token . '_' ) . '%' ) );
	}

	public function purge_expired_jobs() {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::JOB ) . '%' ) );
		$jobs = array();
		foreach ( (array) $rows as $row ) {
			$token = substr( (string) $row->option_name, strlen( self::JOB ), 32 );
			if ( ! preg_match( '/^[a-z0-9]{32}$/', $token ) ) {
				continue;
			}
			if ( self::JOB . $token === $row->option_name ) {
				$job            = json_decode( (string) $row->option_value, true );
				$jobs[ $token ] = is_array( $job ) && isset( $job['created'] ) ? (int) $job['created'] : 0;
			} elseif ( ! array_key_exists( $token, $jobs ) ) {
				$jobs[ $token ] = null;
			}
		}
		foreach ( $jobs as $token => $created ) {
			if ( null === $created || $created < time() - self::JOB_TTL ) {
				$this->delete_job( $token );
			}
		}
	}

	private function catalog_sha() {
		return CX_Sidrena_Catalog::instance()->stored_sha();
	}

	const TARGETS_OPTION = 'cx_sidrena_uvoz_cilj';

	const TARGETS_KEEP = 200;

	const LIST_PAGE = 50;

	const HISTORY = 'cx_sidrena_mjesto_sifre_';

	const WEBSHOP_ID = 'webshop';

	private static function webshop_target() {
		return array( 'id' => self::WEBSHOP_ID, 'oznaka' => '' );
	}

	private function webshop_later() {
		return null !== $this->place_history( self::webshop_target() ) || $this->had_import( 'usluge', null );
	}

	private function kept_razred( $place ) {
		$one = '' === (string) $place['id'] ? null : get_option( self::HISTORY . $place['id'], null );
		if ( is_array( $one ) && isset( $one['oznaka'], $one['razred'] )
			&& CX_Sidrena_Poslovnice::code_key( (string) $one['oznaka'] ) === CX_Sidrena_Poslovnice::code_key( (string) $place['oznaka'] )
			&& in_array( $one['razred'], array( CX_Sidrena_Dates::CLASS_FOOD, CX_Sidrena_Dates::CLASS_OTHER ), true ) ) {
			return (string) $one['razred'];
		}

		return '';
	}

	private function place_history( $place ) {
		$one = '' === (string) $place['id'] ? null : get_option( self::HISTORY . $place['id'], null );
		if ( ! is_array( $one ) || ! isset( $one['oznaka'], $one['sifre'] ) || ! is_array( $one['sifre'] )
			|| CX_Sidrena_Poslovnice::code_key( (string) $one['oznaka'] ) !== CX_Sidrena_Poslovnice::code_key( (string) $place['oznaka'] ) ) {
			return null;
		}
		$out = array();
		foreach ( $one['sifre'] as $sku => $kept ) {
			$parts               = explode( '|', (string) $kept, 2 );
			$out[ (string) $sku ] = array( 'b' => $parts[0], 'd' => isset( $parts[1] ) ? $parts[1] : '' );
		}

		return $out;
	}

	private function is_later( $place ) {
		if ( null !== $this->place_history( $place ) ) {
			return true;
		}
		$kept = get_option( self::TARGETS_OPTION, array() );
		foreach ( is_array( $kept ) ? $kept : array() as $entry ) {
			if ( is_array( $entry ) && isset( $entry['kind'], $entry['place_id'], $entry['oznaka'] ) && 'mjesto' === $entry['kind'] && empty( $entry['gone'] )
				&& '' !== (string) $place['id'] && (string) $entry['place_id'] === (string) $place['id']
				&& CX_Sidrena_Poslovnice::code_key( (string) $entry['oznaka'] ) === CX_Sidrena_Poslovnice::code_key( (string) $place['oznaka'] ) ) {
				return true;
			}
		}

		return false;
	}

	private static function code_norm( $sku ) {
		$s = preg_replace( '/[\s\p{Z}.]+/u', '', (string) $sku );
		$s = null === $s ? str_replace( array( '.', ' ' ), '', (string) $sku ) : $s;
		$s = function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );

		return ltrim( $s, '0' );
	}

	private function keep_history( $place, $before, $after, $razred = '' ) {
		$catalog = \CX_Sidrena_Catalog::instance();
		$web     = self::WEBSHOP_ID === (string) $place['id'];
		$sifre   = array();
		foreach ( (array) $this->place_history( $place ) as $sku => $kept ) {
			$sifre[ $sku ] = $kept['b'] . '|' . $kept['d'];
		}
		foreach ( array( $before, $after ) as $rows ) {
			foreach ( (array) $rows as $row ) {
				if ( ! is_array( $row ) || $catalog->row_poslovnica( $row ) !== (string) $place['oznaka'] || ( $web && 'usluga' !== $catalog->row_vrsta( $row ) ) ) {
					continue;
				}
				$sku   = (string) ( isset( $row['sku'] ) ? $row['sku'] : '' );
				$bazna = isset( $row['sidrena_cijena'] ) ? trim( (string) $row['sidrena_cijena'] ) : '';
				if ( '' !== $sku && '' !== $bazna ) {
					$sifre[ $sku ] = $bazna . '|' . $catalog->display_date( $row );
				}
			}
		}
		$one    = array( 'oznaka' => (string) $place['oznaka'], 'sifre' => $sifre );
		$razred = '' !== $razred ? $razred : $this->kept_razred( $place );
		if ( '' !== $razred ) {
			$one['razred'] = $razred;
		}
		update_option( self::HISTORY . $place['id'], $one, false );
	}

	private function parse_fail( $message, $code ) {
		wp_send_json_error( CX_Sidrena_Plugin::woocommerce_active() ? array( 'message' => $message, 'code' => $code ) : array( 'message' => $message ) );
	}

	public static function too_many_rows_message() {
		return sprintf( __( 'The file has more than %s rows, and a price list can have at most that many. Export from your till only the items you offer now, and upload that file.', 'cx-sidrena' ), number_format_i18n( self::MAX_ROWS ) );
	}

	private function excel_message( $code ) {
		if ( 'ods' === $code ) {
			return __( "This is an OpenDocument (.ods) file, which can't be read here. Save it as Excel (.xlsx) or CSV and upload that file.", 'cx-sidrena' );
		}
		if ( 'other' === $code ) {
			return __( 'Upload an Excel, CSV or XML file.', 'cx-sidrena' );
		}

		return __( "This Excel file can't be read. Open it in Excel, save it as CSV UTF-8 and upload that file.", 'cx-sidrena' );
	}

	private function is_utf8( $text ) {
		return function_exists( 'wp_is_valid_utf8' ) ? wp_is_valid_utf8( $text )
			: ( function_exists( 'mb_check_encoding' ) ? mb_check_encoding( $text, 'UTF-8' ) : 1 === preg_match( '//u', $text ) );
	}

	private function till_guesses( $fields, $woo, $guessed ) {
		if ( ! $woo ) {
			return $guessed;
		}
		foreach ( self::till_aliases() as $key => $names ) {
			if ( isset( $guessed[ $key ] ) && '' === $guessed[ $key ] ) {
				$guessed[ $key ] = CX_Sidrena_Import_Parse::instance()->guess_named_field( $fields, $names );
			}
		}

		return $guessed;
	}

	private function woo_guard() {
		check_ajax_referer( 'sidrena_cijena_import', 'nonce', true );
		if ( ! \CX_Sidrena_Plugin::woocommerce_active() ) {
			wp_send_json_error( array( 'message' => __( 'This import needs WooCommerce.', 'cx-sidrena' ) ) );
		}
		if ( ! \CX_Sidrena_Plugin::current_user_can_manage() ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to import.', 'cx-sidrena' ) ), 403 );
		}
		$this->no_db_cache();
	}

	private function fail( $code, $message, $more = array() ) {
		wp_send_json_error( array( 'code' => $code, 'message' => $message ) + $more );
	}

	private function place_by_code( $cilj ) {
		foreach ( CX_Sidrena_Poslovnice::instance()->all() as $place ) {
			if ( '' !== (string) $place['oznaka'] && CX_Sidrena_Poslovnice::code_key( $place['oznaka'] ) === CX_Sidrena_Poslovnice::code_key( $cilj ) ) {
				return $place;
			}
		}

		return null;
	}

	public static function consent_text( $kind, $naziv = '', $clicked = true ) {
		if ( ! $clicked ) {
			if ( 'mjesto' === $kind ) {
				return sprintf( __( 'I confirm, on behalf of the shop owner, that this file is the price list of %s, and that each bazna cijena in it is the retail price applied there on the date given with it: 10 September 2026, or the day the goods or service were first offered, if that was later.', 'cx-sidrena' ), $naziv );
			}

			return __( "I confirm, on behalf of the shop owner, that this file is the webshop's price list of services, and that each bazna cijena in it is the retail price applied on the date given with it: 10 September 2026, or the day the service was first offered, if that was later.", 'cx-sidrena' );
		}
		if ( 'mjesto' === $kind ) {
			return sprintf( __( 'By clicking you confirm, on behalf of the shop owner, that this file is the price list of %s, and that each bazna cijena in it is the bazna cijena as the Pravilnik defines it, applied there on the date given with it: 2 May 2025 for food, drinks, cosmetics, cleaning products, toiletries and household products, 10 September 2026 for other goods and services, or the day they were first offered, if that was later; for an item that was on sale on that date, the price the Pravilnik requires for that case.', 'cx-sidrena' ), $naziv );
		}

		return __( "By clicking you confirm, on behalf of the shop owner, that this file is the webshop's price list of services, and that each bazna cijena in it is the retail price applied on the date given with it: 10 September 2026, or the day the service was first offered, if that was later; for a service that was on sale on that date, its price before the sale.", 'cx-sidrena' );
	}

	public static function button( $kind, $naziv = '' ) {
		if ( 'mjesto' === $kind ) {
			return sprintf( __( 'This is the price list of %s: import and publish', 'cx-sidrena' ), $naziv );
		}

		return __( "These are the webshop's services: import and publish", 'cx-sidrena' );
	}

	public static function big_button( $kind, $naziv, $removed ) {
		if ( 'mjesto' === $kind ) {
			return sprintf( _n( 'Yes, remove %1$s item and import the price list of %2$s', 'Yes, remove %1$s items and import the price list of %2$s', (int) $removed, 'cx-sidrena' ), number_format_i18n( (int) $removed ), $naziv );
		}

		return sprintf( _n( "Yes, remove %s service and import the webshop's services", "Yes, remove %s services and import the webshop's services", (int) $removed, 'cx-sidrena' ), number_format_i18n( (int) $removed ) );
	}

	public static function same_text( $kind, $naziv, $file, $out = 0, $kept = 1 ) {
		$out = (int) $out;
		if ( $out > 0 && (int) $kept < 1 ) {
			return __( 'No row in this file can be imported. The reasons are in the table.', 'cx-sidrena' );
		}
		if ( $out > 0 && 'mjesto' === $kind ) {
			return sprintf( _n( 'Nothing has changed: %3$s row in “%1$s” will not be imported, and the others are the same as in the current price list of %2$s. The reasons are in the table.', 'Nothing has changed: %3$s rows in “%1$s” will not be imported, and the others are the same as in the current price list of %2$s. The reasons are in the table.', $out, 'cx-sidrena' ), $file, $naziv, number_format_i18n( $out ) );
		}
		if ( $out > 0 ) {
			return sprintf( _n( 'Nothing has changed: %2$s row in “%1$s” will not be imported, and the other services are the same as the webshop\'s services now. The reasons are in the table.', 'Nothing has changed: %2$s rows in “%1$s” will not be imported, and the other services are the same as the webshop\'s services now. The reasons are in the table.', $out, 'cx-sidrena' ), $file, number_format_i18n( $out ) );
		}
		if ( 'mjesto' === $kind ) {
			return sprintf( __( 'Nothing has changed: the price list in “%1$s” is the same as the current price list of %2$s, so there is nothing to import.', 'cx-sidrena' ), $file, $naziv );
		}

		return sprintf( __( "Nothing has changed: the services in “%s” are the same as the webshop's services now, so there is nothing to import.", 'cx-sidrena' ), $file );
	}

	private function web_rows( $place ) {
		$meta = CX_Sidrena_Archive::instance()->get_outlet_meta( (string) $place['oznaka'] );
		if ( ! isset( $meta['vrste'] ) || ! is_array( $meta['vrste'] ) ) {
			return null;
		}
		$in_file = isset( $meta['vrste']['proizvod']['count'] ) ? (int) $meta['vrste']['proizvod']['count'] : 0;
		$catalog = \CX_Sidrena_Catalog::instance();
		$own     = 0;
		foreach ( $catalog->all() as $row ) {
			if ( $catalog->row_poslovnica( $row ) === (string) $place['oznaka'] && 'usluga' !== $catalog->row_vrsta( $row ) ) {
				++$own;
			}
		}

		return max( 0, $in_file - $own );
	}

	public function targets() {
		$places  = CX_Sidrena_Poslovnice::instance();
		$catalog = \CX_Sidrena_Catalog::instance();
		$kept    = get_option( self::TARGETS_OPTION, array() );
		$kept    = is_array( $kept ) ? $kept : array();
		$count   = array();
		$web     = 0;
		foreach ( $catalog->all() as $row ) {
			if ( ! $catalog->is_public_row( $row ) ) {
				continue;
			}
			$code = $catalog->row_poslovnica( $row );
			$count[ $code ] = ( isset( $count[ $code ] ) ? $count[ $code ] : 0 ) + 1;
			if ( '' === $code && 'usluga' === $catalog->row_vrsta( $row ) ) {
				++$web;
			}
		}
		$out = array();
		foreach ( $places->all() as $place ) {
			$last = null;
			foreach ( $kept as $entry ) {
				if ( is_array( $entry ) && 'mjesto' === ( isset( $entry['kind'] ) ? $entry['kind'] : '' ) && isset( $entry['place_id'] ) && (string) $entry['place_id'] === (string) $place['id']
					&& ( null === $last || (int) $entry['at'] > (int) $last['at'] ) ) {
					$last = $entry;
				}
			}
			$dodjela = 'svi' === $places->dodjela( $place ) ? 'svi' : ( $places->carries_web_products( $place ) ? 'odabrani' : 'nijedan' );
			$out[ count( $out ) ] = array(
				'oznaka'   => (string) $place['oznaka'],
				'naziv'    => '' !== (string) $place['naziv'] ? (string) $place['naziv'] : (string) $place['oznaka'],
				'dodjela'  => $dodjela,
				'products' => count( (array) $place['products'] ),
				'web_rows' => 'nijedan' === $dodjela ? 0 : $this->web_rows( $place ),
				'imported' => null === $last ? null : array(
					'at'    => (int) $last['at'],
					'items' => isset( $count[ (string) $place['oznaka'] ] ) ? $count[ (string) $place['oznaka'] ] : 0,
				),
				'later'        => $this->is_later( $place ),
				'default_date' => CX_Sidrena_Catalog::instance()->base_date(),
				'default_from' => CX_Sidrena_Catalog::instance()->base_source(),
			);
		}

		return array(
			'places'           => $out,
			'webshop_services' => $web,
			'webshop_later'    => $this->webshop_later(),
			'isti_cjenik'      => CX_Sidrena_Settings::instance()->is_isti_cjenik(),
		);
	}

	private function keep_stored_sku( &$item, $catalog ) {
		if ( '' !== trim( (string) ( isset( $item['sku'] ) ? $item['sku'] : '' ) ) ) {
			return;
		}
		$rows   = $catalog->batch_rows();
		$oznaka = $catalog->row_poslovnica( $item );
		$found  = $this->find_in_target( $rows, $oznaka, '', (string) $item['id'] );
		$before = ( null !== $found['index'] && isset( $rows[ $found['index'] ] ) ) ? $rows[ $found['index'] ] : null;
		$sku    = is_array( $before ) && isset( $before['sku'] ) ? (string) $before['sku'] : '';
		if ( '' !== $sku && $this->find_in_target( $rows, $oznaka, $sku, '' )['index'] === $found['index'] ) {
			$item['sku'] = $sku;
		}
	}

	private function find_in_target( $rows, $oznaka, $sku, $did ) {
		$catalog = \CX_Sidrena_Catalog::instance();
		if ( '' !== $did ) {
			foreach ( $rows as $existing ) {
				if ( isset( $existing['id'] ) && (string) $existing['id'] === $did && $catalog->row_poslovnica( $existing ) !== $oznaka ) {
					return array( 'other' => true, 'index' => null );
				}
			}
		}
		if ( '' !== $sku ) {
			foreach ( $rows as $i => $existing ) {
				if ( isset( $existing['sku'] ) && (string) $existing['sku'] === $sku && $catalog->row_poslovnica( $existing ) === $oznaka ) {
					return array( 'other' => false, 'index' => $i );
				}
			}
		}
		if ( '' !== $did ) {
			foreach ( $rows as $i => $existing ) {
				if ( isset( $existing['id'] ) && (string) $existing['id'] === $did ) {
					return array( 'other' => false, 'index' => $i );
				}
			}
		}

		return array( 'other' => false, 'index' => null );
	}

	private function shown_values( $row ) {
		if ( ! is_array( $row ) ) {
			return null;
		}
		$catalog = \CX_Sidrena_Catalog::instance();

		return array(
			'cijena'   => isset( $row['cijena_redovna'] ) ? (string) $row['cijena_redovna'] : '',
			'akcijska' => isset( $row['cijena_akcijska'] ) ? (string) $row['cijena_akcijska'] : '',
			'bazna'    => isset( $row['sidrena_cijena'] ) ? (string) $row['sidrena_cijena'] : '',
			'datum'    => $catalog->display_date( $row ),
		);
	}

	private function row_print( $row ) {
		$keys = array( 'naziv', 'sku', 'marka', 'barkod', 'cijena_redovna', 'cijena_akcijska', 'sidrena_cijena', 'sidrena_datum', 'vrsta', 'jedinica_mjere', 'cijena_jedinice_mjere', 'naziv_posebnog_oblika', 'cjm', 'cjm_suffix', 'dostupnost', 'poslovnica', 'url' );
		$out  = array();
		foreach ( $keys as $key ) {
			$out[ $key ] = isset( $row[ $key ] ) ? (string) $row[ $key ] : '';
		}

		return (string) wp_json_encode( $out );
	}

	private function ajax_run_woo() {
		$cilj = isset( $_POST['cilj'] ) ? sanitize_text_field( wp_unslash( $_POST['cilj'] ) ) : '';
		if ( '' === $cilj ) {
			$this->refuse_with_woocommerce();
		}
		if ( ! \CX_Sidrena_Plugin::current_user_can_manage() ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to import.', 'cx-sidrena' ) ), 403 );
		}

		$token  = isset( $_POST['token'] ) ? \sanitize_key( wp_unslash( $_POST['token'] ) ) : '';
		$offset = isset( $_POST['offset'] ) ? \absint( wp_unslash( $_POST['offset'] ) ) : 0;
		$map    = isset( $_POST['map'] ) && is_array( $_POST['map'] ) ? \wp_unslash( $_POST['map'] ) : array();
		$razred_in = isset( $_POST['razred'] ) ? sanitize_text_field( wp_unslash( $_POST['razred'] ) ) : '';
		$od_in     = isset( $_POST['od'] ) ? sanitize_text_field( wp_unslash( $_POST['od'] ) ) : '';

		$this->no_db_cache();
		$job = $this->load_job( $token );
		if ( null === $job ) {
			$this->fail( 'expired', __( 'This import was not found or has expired (an import is kept for an hour after the file is read). Nothing was imported. Upload the file again.', 'cx-sidrena' ) );
		}

		$web   = 'webshop' === strtolower( $cilj );
		$place = $web ? null : $this->place_by_code( $cilj );
		if ( ! $web && null === $place ) {
			$this->fail( 'no_place', __( 'The selected place of sale does not exist.', 'cx-sidrena' ) );
		}
		$kind   = $web ? 'usluge' : 'mjesto';
		$oznaka = $web ? '' : (string) $place['oznaka'];

		$fields = $job['fields'];
		$col    = array();
		foreach ( array( 'sku', 'id', 'name', 'regular' ) as $key ) {
			$col[ $key ] = $this->mapped_field( $map, $key, $fields );
		}
		if ( '' === $col['sku'] && '' === $col['id'] ) {
			$this->fail( 'no_columns', __( 'Choose which column has the SKU or the ID.', 'cx-sidrena' ) );
		}
		if ( '' === $col['name'] || '' === $col['regular'] ) {
			$this->fail( 'no_columns', __( 'Choose a column for Name and for Regular price.', 'cx-sidrena' ) );
		}
		foreach ( array( 'sale', 'sidrena', 'url', 'dostupnost', 'datum', 'jedinica', 'jedinica_cijena', 'marka', 'barkod', 'oblik', 'cjm', 'cjm_suffix', 'vrsta' ) as $key ) {
			$col[ $key ] = $this->mapped_field( $map, $key, $fields );
		}
		$ean_field         = $this->ean_fallback_field( $fields, $col['barkod'] );
		$retail_is_display = $this->is_display_retail_column( $col['regular'] );
		$flag_field        = $this->special_form_flag_field( $fields );
		$amounts           = array_filter( array( $col['regular'], $col['sale'], $col['sidrena'], $col['jedinica_cijena'] ) );
		$from_xml          = isset( $job['kind'] ) && 'xml' === $job['kind'];
		$lines       = isset( $job['lines'] ) && is_array( $job['lines'] ) && ! $from_xml ? $job['lines'] : null;
		$headings    = null !== $lines;
		$code_fields = array_values( array_filter( array( $col['sku'], $col['id'] ) ) );
		$map_kept    = array_filter( $col );
		$map_print = hash( 'sha256', (string) wp_json_encode( array( $cilj, $col['sku'], $col['id'], $col['name'], $col['regular'], $col['sale'], $col['sidrena'], $col['url'], $col['dostupnost'], $col['datum'], $col['jedinica'], $col['jedinica_cijena'], $col['marka'], $col['oblik'], $col['cjm'], $col['cjm_suffix'], $col['vrsta'], $col['barkod'] ) ) );
		$catalog   = \CX_Sidrena_Catalog::instance();
		$places    = CX_Sidrena_Poslovnice::instance();

		if ( 0 === $offset ) {
			$print = 'mjesto' === $kind ? $places->import_fingerprint( $oznaka ) : null;
			if ( null !== $print && null === $print['row'] ) {
				$this->fail( 'no_place', __( 'The selected place of sale does not exist.', 'cx-sidrena' ) );
			}
			if ( 'mjesto' === $kind && CX_Sidrena_Settings::instance()->is_isti_cjenik() ) {
				$this->fail( 'isti_cjenik', CX_Sidrena_Settings::isti_cjenik_refusal( $oznaka ) );
			}
			$state = array(
				'kind'     => $kind,
				'oznaka'   => (string) $oznaka,
				'place_id' => null === $place ? '' : (string) $place['id'],
				'naziv'    => null === $place ? '' : ( '' !== (string) $place['naziv'] ? (string) $place['naziv'] : $oznaka ),
				'switch'   => null !== $place && $places->carries_web_products( $print['row'] ),
				'dodjela'  => null === $place ? '' : $places->dodjela( $print['row'] ),
				'web_rows' => null === $place ? null : $this->web_rows( $place ),
				'map'      => $map_print,
				'catalog'  => $this->catalog_sha(),
				'place'    => null === $print ? null : $print['fingerprint'],
				'raw'      => null === $print ? null : $print['raw'],
				'file'     => isset( $job['filename'] ) ? (string) $job['filename'] : '',
				'sha256'   => isset( $job['sha256'] ) ? (string) $job['sha256'] : '',
				'rows'     => $catalog->all(),
				'touched'  => array(),
				'seen'     => array(),
				'res'      => array(),
				'goods'    => 0,
				'services' => 0,
				'next'     => 0,
				'done'     => false,
				'sections' => array( 'count' => 0, 'names' => array() ),
				'in_usl'   => false,
				'has_usl'  => $headings && '' === $col['vrsta'] && $this->file_has_services( $token, $job, $code_fields, $amounts ),
				'shape'    => isset( $job['redak'] ) && ! $from_xml ? array(
					'redak'  => (int) $job['redak'],
					'fields' => array_values( (array) $job['fields'] ),
					'map'    => $map_kept,
					'keys'   => array_keys( $col ),
				) : null,
				'today'    => wp_date( 'Y-m-d' ),
				'today_d'  => wp_date( 'd.m.Y.' ),
				'later'    => null !== $place ? $this->is_later( $place ) : $this->webshop_later(),
				'hist'     => array(),
				'norm'     => array(),
			);
			$state['current']  = $this->removable_count( $state['rows'], $kind, $oznaka );
			$state['imported'] = $this->had_import( $kind, $place );
			$who = null !== $place ? $place : self::webshop_target();
			if ( $state['later'] ) {
				$state['hist'] = (array) $this->place_history( $who );
				foreach ( $state['rows'] as $row ) {
					$sku = (string) ( isset( $row['sku'] ) ? $row['sku'] : '' );
					$n   = self::code_norm( $sku );
					if ( '' !== $n && ! isset( $state['norm'][ $n ] ) && $catalog->row_poslovnica( $row ) === $oznaka
						&& ( null !== $place || 'usluga' === $catalog->row_vrsta( $row ) ) ) {
						$state['norm'][ $n ] = $sku;
					}
				}
				foreach ( array_keys( $state['hist'] ) as $sku ) {
					$n = self::code_norm( (string) $sku );
					if ( '' !== $n && ! isset( $state['norm'][ $n ] ) ) {
						$state['norm'][ $n ] = (string) $sku;
					}
				}
			}
			$state['razred'] = '';
			$state['od']     = '';
			if ( null !== $place && ! $state['later'] && ( '' !== $razred_in || '' !== $od_in ) ) {
				$razred = CX_Sidrena_Dates::CLASS_FOOD === $razred_in ? CX_Sidrena_Dates::CLASS_FOOD : CX_Sidrena_Dates::CLASS_OTHER;
				$od     = '';
				if ( '' !== $od_in ) {
					$od = CX_Sidrena_History::parse_date( $od_in );
					if ( '' === $od ) {
						$this->fail( 'bad_date', __( 'The date must be a real date, e.g. 10.9.2026.', 'cx-sidrena' ) );
					}
					$class = CX_Sidrena_Dates::own_date_class( $od, $razred );
					if ( is_wp_error( $class ) ) {
						$this->fail( (string) $class->get_error_code(), $class->get_error_message() );
					}
				} elseif ( CX_Sidrena_Dates::CLASS_FOOD === $razred ) {
					$od = CX_Sidrena_Dates::CLASS_FOOD;
				}
				$state['razred'] = $razred;
				$state['od']     = $od;
			}
			$state['bound'] = '' !== $state['razred'] ? $state['razred'] : $this->kept_razred( $who );
			$state['bound'] = '' !== $state['bound'] ? $state['bound'] : CX_Sidrena_Dates::CLASS_FOOD;
		} else {
			$state = $this->job_get( $token . '_u' );
			if ( ! is_array( $state ) || $state['map'] !== $map_print || (int) $state['next'] !== $offset || ! empty( $state['done'] ) ) {
				$this->delete_job( $token );
				$this->fail( 'missing', __( 'Part of this import is missing on the server. Nothing was imported. Upload the file again.', 'cx-sidrena' ) );
			}
		}

		$total = (int) $job['total'];
		$slice = $this->job_rows( $token, $job, $offset, self::BATCH_SIZE );
		if ( null === $slice ) {
			$this->delete_job( $token );
			$this->fail( 'missing', __( 'Part of this import is missing on the server. Nothing was imported. Upload the file again.', 'cx-sidrena' ) );
		}

		$processed = (int) $offset;
		$parser    = \CX_Sidrena_Import_Parse::instance();
		$catalog->begin_batch( $state['rows'] );
		foreach ( (array) $slice as $row ) {
			$processed += 1;
			$line = null !== $lines ? CX_Sidrena_Import_Parse::line_of( $lines, $processed - 1 ) : ( $from_xml ? $processed : $processed + 1 );
			if ( ! is_array( $row ) ) {
				$state['res'][] = array( 'line' => $line, 'naziv' => '', 'sifra' => '', 'vrsta' => 'roba', 'list' => 'skipped', 'code' => 'no_name', 'detail' => '' );
				continue;
			}
			$heading = $headings ? $parser->heading_of( $row, $code_fields, $amounts ) : '';
			if ( '' !== $heading ) {
				++$state['sections']['count'];
				if ( count( $state['sections']['names'] ) < 20 ) {
					$state['sections']['names'][] = $heading;
				}
				$state['in_usl'] = $parser->is_services_heading( $heading );
				continue;
			}
			$vrsta_raw = $this->mapped_text( $row, $col['vrsta'] );
			if ( '' === $col['vrsta'] && ! empty( $state['has_usl'] ) ) {
				$vrsta = empty( $state['in_usl'] ) ? 'proizvod' : 'usluga';
			} else {
				$vrsta = null === $vrsta_raw ? ( 'usluge' === $kind ? 'usluga' : 'proizvod' ) : $catalog->normalize_vrsta( $vrsta_raw );
			}
			if ( 'usluga' === $vrsta ) {
				++$state['services'];
			} else {
				++$state['goods'];
			}
			$sku   = CX_Sidrena_Money::plain_text( null === $this->mapped_text( $row, $col['sku'] ) ? '' : $this->mapped_text( $row, $col['sku'] ) );
			$idraw = null === $this->mapped_text( $row, $col['id'] ) ? '' : $this->mapped_text( $row, $col['id'] );
			$did   = preg_match( '/^d(\d+)$/i', $idraw, $m ) ? $m[1] : '';
			$entry = array(
				'line'   => $line,
				'naziv'  => sanitize_text_field( null === $this->mapped_text( $row, $col['name'] ) ? '' : $this->mapped_text( $row, $col['name'] ) ),
				'sifra'  => '' !== $sku ? $sku : ( '' !== $did ? 'd' . $did : '' ),
				'vrsta'  => 'usluga' === $vrsta ? 'usluga' : 'roba',
			);
			$skip  = static function ( $code, $detail = '' ) use ( &$state, $entry ) {
				$state['res'][] = $entry + array( 'list' => 'skipped', 'code' => $code, 'detail' => (string) $detail );
			};

			if ( 'usluge' === $kind && 'usluga' !== $vrsta ) {
				$skip( 'goods_to_webshop' );
				continue;
			}
			if ( '' === $sku && '' === $did ) {
				$skip( 'no_code' );
				continue;
			}
			$found = $this->find_in_target( $catalog->batch_rows(), $oznaka, $sku, $did );
			if ( $found['other'] ) {
				$skip( 'other_place', $this->owner_of_id( $catalog->batch_rows(), $did ) );
				continue;
			}
			$before = null === $found['index'] ? null : $catalog->batch_rows()[ $found['index'] ];
			if ( 'usluge' === $kind && null !== $before && 'usluga' !== $catalog->row_vrsta( $before ) ) {
				$skip( 'goods_to_webshop' );
				continue;
			}
			$keys   = array_filter( array( '' !== $sku ? 's:' . $sku : '', '' !== $did ? 'd:' . $did : '', null !== $before ? 'r:' . $before['id'] : '' ) );
			$first  = null;
			foreach ( $keys as $key ) {
				if ( isset( $state['seen'][ $key ] ) ) {
					$first = $state['seen'][ $key ];
					break;
				}
			}
			if ( null !== $first ) {
				$skip( 'duplicate_code', $first );
				continue;
			}
			foreach ( $keys as $key ) {
				$state['seen'][ $key ] = $line;
			}
			if ( null !== $before ) {
				$state['touched'][ (string) $before['id'] ] = true;
			}
			$unread = $this->unread_amounts( $row, $amounts );
			if ( $unread ) {
				$skip( 'unclear_amount', reset( $unread ) );
				continue;
			}
			if ( $retail_is_display && $this->special_form_unnamed( $row, $flag_field, $col['oblik'] ) ) {
				$skip( 'special_form' );
				continue;
			}

			$item               = $this->catalog_item_from_map( $row, $col['sku'], $col['name'], $col['url'], $col['regular'], $col['sale'], $col['sidrena'], $col['dostupnost'], $col['jedinica'], $col['jedinica_cijena'], $col['marka'], $col['oblik'], $col['cjm'], $col['cjm_suffix'], '', $col['datum'], '' );
			$this->barcode_into( $item, $row, $col['barkod'], $ean_field );
			$item['sku']        = $sku;
			if ( '' === $sku && null !== $before && '' !== (string) $before['sku']
				&& $this->find_in_target( $catalog->batch_rows(), $oznaka, (string) $before['sku'], '' )['index'] === $found['index'] ) {
				$item['sku'] = (string) $before['sku'];
			}
			$item['vrsta']      = $vrsta;
			$item['poslovnica'] = $oznaka;
			if ( '' !== $did ) {
				$item['id'] = $did;
			}
			if ( ! empty( $state['od'] ) && 'usluga' !== $vrsta && ( ! isset( $item['sidrena_datum'] ) || '' === trim( (string) $item['sidrena_datum'] ) )
				&& ( null === $before || '' === trim( (string) ( isset( $before['sidrena_datum'] ) ? $before['sidrena_datum'] : '' ) ) ) ) {
				$item['sidrena_datum'] = (string) $state['od'];
			}
			$returned = null;
			$od_danas = false;
			if ( null === $before && '' !== $sku && ! empty( $state['later'] ) ) {
				$has_date  = isset( $item['sidrena_datum'] ) && '' !== trim( (string) $item['sidrena_datum'] );
				$has_bazna = '' !== (string) $item['sidrena_cijena'];
				if ( isset( $state['hist'][ $sku ] ) ) {
					if ( ! $has_date ) {
						$old = $state['hist'][ $sku ];
						if ( ! $has_bazna || CX_Sidrena_Money::same_amount( $item['sidrena_cijena'], $old['b'] ) ) {
							$item['sidrena_cijena'] = $old['b'];
							$item['sidrena_datum']  = $old['d'];
							$returned               = 'earlier';
						} else {
							$item['sidrena_datum'] = $state['today_d'];
							$returned              = 'today';
						}
					}
				} else {
					$n = self::code_norm( $sku );
					if ( '' !== $n && isset( $state['norm'][ $n ] ) ) {
						if ( ! $has_date || ! $has_bazna ) {
							$state['res'][] = $entry + array( 'list' => 'like_code', 'code' => 'like_code', 'detail' => (string) $state['norm'][ $n ] );
							continue;
						}
					} elseif ( ! $has_date ) {
						if ( ! $has_bazna ) {
							$item['sidrena_cijena'] = $item['cijena_redovna'];
						}
						$item['sidrena_datum'] = $state['today_d'];
						$od_danas              = '' !== (string) $item['sidrena_cijena'];
					}
				}
			}
			$result = (string) $catalog->upsert_working_row( $item );
			if ( 'other' === $result ) {
				$skip( 'other_place', $this->owner_of_id( $catalog->batch_rows(), $did ) );
				continue;
			}
			if ( 'created' !== $result && 'updated' !== $result ) {
				$skip( '' === trim( (string) $item['naziv'] ) ? 'no_name' : ( '' === (string) $item['cijena_redovna'] ? 'no_price' : 'no_bazna' ) );
				continue;
			}
			$after = $catalog->last_upsert_row();
			$entry += array(
				'old'           => $this->shown_values( $before ),
				'new'           => $this->shown_values( $after ),
				'datum_default' => 'usluga' !== $vrsta && '' === trim( (string) $after['sidrena_datum'] ),
			);
			$entry['returned'] = $returned;
			$file_date = $this->mapped_text( $row, $col['datum'] );
			if ( null !== $file_date && ! CX_Sidrena_Money::is_real_date( $file_date ) ) {
				$entry['bad_date'] = $file_date;
			} elseif ( null !== $file_date ) {
				$bound = 'usluga' === $vrsta ? CX_Sidrena_Dates::CLASS_OTHER : ( isset( $state['bound'] ) ? (string) $state['bound'] : '' );
				$ymd   = CX_Sidrena_Catalog::ymd( $file_date );
				if ( '' !== $bound && $ymd > 0 && $ymd < CX_Sidrena_Catalog::ymd( $bound ) ) {
					$entry['early_date'] = $bound;
				}
			}
			if ( ! $catalog->is_public_row( $after ) ) {
				$why            = $catalog->service_state( $after )['reason'];
				$state['res'][] = $entry + array( 'list' => 'waits', 'code' => 'no_bazna' === $why ? 'no_bazna' : 'no_date' );
			} elseif ( null === $before ) {
				$state['res'][] = $entry + array( 'list' => $od_danas ? 'od_danas' : 'new', 'code' => '' );
			} else {
				$was = $this->row_print( $before );
				$now = $this->row_print( $after );
				if ( $was === $now ) {
					$state['res'][] = $entry + array( 'list' => 'same', 'code' => '' );
				} else {
					$old_f = json_decode( $was, true );
					$new_f = json_decode( $now, true );
					$old_f = is_array( $old_f ) ? $old_f : array();
					$new_f = is_array( $new_f ) ? $new_f : array();
					$diff  = array();
					foreach ( array_keys( $old_f + $new_f ) as $key ) {
						if ( ( isset( $old_f[ $key ] ) ? $old_f[ $key ] : null ) !== ( isset( $new_f[ $key ] ) ? $new_f[ $key ] : null ) ) {
							$diff[] = $key;
						}
					}
					$state['res'][] = $entry + array( 'list' => 'changed', 'code' => '', 'fields' => $diff );
				}
			}
		}
		$state['rows'] = $catalog->batch_rows();
		$catalog->drop_batch();
		$state['next'] = $processed;

		$done = $total <= $processed;
		if ( $done ) {
			$keep = array();
			foreach ( $state['rows'] as $row ) {
				$id = (string) ( isset( $row['id'] ) ? $row['id'] : '' );
				if ( '' !== $id && empty( $state['touched'][ $id ] ) && $catalog->row_poslovnica( $row ) === $oznaka
					&& ( 'mjesto' === $kind || 'usluga' === $catalog->row_vrsta( $row ) ) ) {
					$state['res'][] = array(
						'line'  => 0,
						'naziv' => (string) $row['naziv'],
						'sifra' => '' !== (string) $row['sku'] ? (string) $row['sku'] : 'd' . $id,
						'vrsta' => 'usluga' === $catalog->row_vrsta( $row ) ? 'usluga' : 'roba',
						'old'   => $this->shown_values( $row ),
						'new'   => null,
						'list'  => 'removed',
						'code'  => 'removed',
					);
					continue;
				}
				$keep[ count( $keep ) ] = $row;
			}
			$state['rows'] = $keep;
			$state['done'] = true;
		}
		if ( ! $this->job_put( $token . '_u', $state ) ) {
			$this->delete_job( $token );
			$this->fail( 'missing', __( 'The import could not keep its progress in the database. Nothing was imported. Upload the file again.', 'cx-sidrena' ) );
		}

		$answer = array(
			'offset'  => (int) $processed,
			'total'   => $total,
			'percent' => $total ? (int) \round( ( $processed / $total ) * 100 ) : 100,
			'done'    => $done,
		);
		if ( $done ) {
			$back = 0;
			foreach ( $state['res'] as $r ) {
				if ( isset( $r['returned'] ) && 'earlier' === $r['returned'] ) {
					++$back;
				}
			}
			$answer += $this->summary( $state ) + array(
				'sections'     => isset( $state['sections'] ) ? $state['sections'] : array( 'count' => 0, 'names' => array() ),
				'returned_earlier' => $back,
				'today'            => isset( $state['today'] ) ? $state['today'] : wp_date( 'Y-m-d' ),
				'consent'      => self::consent_text( $kind, $state['naziv'] ),
				'place_switch' => $state['switch'] ? array( 'dodjela' => $state['dodjela'], 'web_rows' => $state['web_rows'] ) : null,
			);
			$answer['button']     = self::button( $kind, $state['naziv'] );
			$answer['big_button'] = $answer['big'] ? self::big_button( $kind, $state['naziv'], $answer['counts']['removed'] ) : null;
			$answer['same_text']  = $answer['same'] ? self::same_text( $kind, $state['naziv'], $state['file'], self::not_in( $answer['counts'] ), self::going_in( $answer['counts'] ) ) : null;
		}
		wp_send_json_success( $answer );
	}

	private function file_has_services( $token, $job, $code_fields, $amounts ) {
		$parser = \CX_Sidrena_Import_Parse::instance();
		foreach ( array_keys( (array) $job['parts'] ) as $n ) {
			foreach ( (array) $this->job_get( $token . '_' . $n ) as $row ) {
				if ( is_array( $row ) && $parser->is_services_heading( $parser->heading_of( $row, $code_fields, $amounts ) ) ) {
					return true;
				}
			}
		}

		return false;
	}

	private function owner_of_id( $rows, $id ) {
		$catalog = \CX_Sidrena_Catalog::instance();
		foreach ( $rows as $row ) {
			if ( isset( $row['id'] ) && $id === (string) $row['id'] ) {
				$code = $catalog->row_poslovnica( $row );
				if ( '' === $code ) {
					return __( 'Webshop', 'cx-sidrena' );
				}
				$place = $this->place_by_code( $code );
				return null !== $place && '' !== (string) $place['naziv'] ? (string) $place['naziv'] : $code;
			}
		}

		return '';
	}

	private function summary( $state ) {
		$counts  = array( 'new' => 0, 'changed' => 0, 'same' => 0, 'waits' => 0, 'skipped' => 0, 'removed' => 0, 'od_danas' => 0, 'like_code' => 0 );
		$reasons = array();
		$bad     = array( 'count' => 0, 'lines' => array(), 'more' => false );
		$early   = array( 'count' => 0, 'lines' => array(), 'more' => false );
		foreach ( $state['res'] as $r ) {
			++$counts[ $r['list'] ];
			if ( '' !== (string) $r['code'] && 'removed' !== $r['code'] ) {
				$reasons[ $r['code'] ] = ( isset( $reasons[ $r['code'] ] ) ? $reasons[ $r['code'] ] : 0 ) + 1;
			}
			if ( isset( $r['bad_date'] ) ) {
				++$bad['count'];
				if ( count( $bad['lines'] ) < 10 ) {
					$bad['lines'][] = (int) $r['line'];
				} else {
					$bad['more'] = true;
				}
			}
			if ( isset( $r['early_date'] ) ) {
				++$early['count'];
				if ( count( $early['lines'] ) < 10 ) {
					$early['lines'][] = (int) $r['line'];
				} else {
					$early['more'] = true;
				}
			}
		}

		return array(
			'counts'   => $counts,
			'goods'    => (int) $state['goods'],
			'services' => (int) $state['services'],
			'reasons'  => $reasons,
			'bad_date' => $bad,
			'early_date' => $early,
		) + $this->guard_counts( $state, $counts );
	}

	private static function going_in( $counts ) {
		return (int) $counts['new'] + (int) $counts['changed'] + (int) $counts['same'] + (int) $counts['od_danas'];
	}

	private static function not_in( $counts ) {
		return (int) $counts['skipped'] + (int) $counts['like_code'];
	}

	private function guard_counts( $state, $counts ) {
		$same = 0 === $counts['new'] + $counts['od_danas'] + $counts['changed'] + $counts['removed'] && empty( $state['switch'] );
		if ( $same && $counts['waits'] > 0 ) {
			foreach ( $state['res'] as $r ) {
				if ( 'waits' === $r['list'] && ( ! isset( $r['old'], $r['new'] ) || ! is_array( $r['old'] ) || $r['old'] !== $r['new'] ) ) {
					$same = false;
					break;
				}
			}
		}
		$current = isset( $state['current'] ) ? (int) $state['current'] : 0;
		$removed = (int) $counts['removed'];
		$big = ! empty( $state['imported'] ) && $current > 0 && $removed * 100 > (int) round( self::BIG_SHARE * 100 ) * $current;

		return array(
			'same'    => $same,
			'big'     => $big,
			'current' => $current,
			'removed_percent' => $current > 0 ? (int) round( 100 * $removed / $current ) : 0,
		);
	}

	private function removable_count( $rows, $kind, $oznaka ) {
		$catalog = \CX_Sidrena_Catalog::instance();
		$n       = 0;
		foreach ( $rows as $row ) {
			if ( '' !== (string) ( isset( $row['id'] ) ? $row['id'] : '' ) && $catalog->row_poslovnica( $row ) === $oznaka
				&& ( 'mjesto' === $kind || 'usluga' === $catalog->row_vrsta( $row ) ) ) {
				++$n;
			}
		}

		return $n;
	}

	private function had_import( $kind, $place ) {
		if ( 'mjesto' === $kind ) {
			return null !== $place && $this->is_later( $place );
		}
		$kept = get_option( self::TARGETS_OPTION, array() );
		foreach ( is_array( $kept ) ? $kept : array() as $entry ) {
			if ( is_array( $entry ) && isset( $entry['kind'] ) && 'usluge' === $entry['kind'] && empty( $entry['gone'] ) ) {
				return true;
			}
		}

		return false;
	}

	public function ajax_list() {
		$this->woo_guard();
		$token = isset( $_POST['token'] ) ? \sanitize_key( wp_unslash( $_POST['token'] ) ) : '';
		$list  = isset( $_POST['list'] ) ? sanitize_key( wp_unslash( $_POST['list'] ) ) : '';
		$page  = isset( $_POST['page'] ) ? max( 1, absint( wp_unslash( $_POST['page'] ) ) ) : 1;
		$state = null === $this->load_job( $token ) ? null : $this->job_get( $token . '_u' );
		if ( ! is_array( $state ) ) {
			$this->fail( 'expired', __( 'This import was not found or has expired (an import is kept for an hour after the file is read). Nothing was imported. Upload the file again.', 'cx-sidrena' ) );
		}
		if ( empty( $state['done'] ) ) {
			$this->fail( 'not_ready', __( 'The file has not been read to the end yet.', 'cx-sidrena' ) );
		}
		$rows = array();
		foreach ( $state['res'] as $r ) {
			if ( $r['list'] === $list ) {
				$rows[] = array(
					'line'   => (int) $r['line'],
					'naziv'  => (string) $r['naziv'],
					'sifra'  => (string) $r['sifra'],
					'vrsta'  => (string) $r['vrsta'],
					'old'    => isset( $r['old'] ) ? $r['old'] : null,
					'new'    => isset( $r['new'] ) ? $r['new'] : null,
					'datum'  => isset( $r['new'] ) && is_array( $r['new'] ) ? array( 'value' => $r['new']['datum'], 'default' => ! empty( $r['datum_default'] ) ) : null,
					'reason' => '' === (string) $r['code'] ? null : array( 'code' => (string) $r['code'], 'detail' => isset( $r['detail'] ) ? (string) $r['detail'] : '' ),
					'returned' => isset( $r['returned'] ) ? $r['returned'] : null,
					'bad_date' => isset( $r['bad_date'] ) ? (string) $r['bad_date'] : null,
					'fields'   => isset( $r['fields'] ) ? $r['fields'] : null,
				);
			}
		}
		$pages = max( 1, (int) ceil( count( $rows ) / self::LIST_PAGE ) );
		wp_send_json_success(
			array(
				'rows'  => array_slice( $rows, ( min( $page, $pages ) - 1 ) * self::LIST_PAGE, self::LIST_PAGE ),
				'pages' => $pages,
				'total' => count( $rows ),
			)
		);
	}

	private function confirmed_result( $token ) {
		$kept = get_option( self::TARGETS_OPTION, array() );
		foreach ( is_array( $kept ) ? $kept : array() as $entry ) {
			if ( is_array( $entry ) && isset( $entry['token'] ) && hash_equals( (string) $entry['token'], hash( 'sha256', (string) $token ) ) ) {
				return $entry['result'];
			}
		}

		return null;
	}

	public function ajax_confirm() {
		$this->woo_guard();
		$token = isset( $_POST['token'] ) ? \sanitize_key( wp_unslash( $_POST['token'] ) ) : '';
		$get   = static function ( $k ) {
			return isset( $_POST[ $k ] ) ? sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) : '';
		};
		$state = null === $this->load_job( $token ) ? null : $this->job_get( $token . '_u' );
		if ( ! is_array( $state ) ) {
			$done = $this->confirmed_result( $token );
			if ( null !== $done ) {
				$this->fail( 'already_confirmed', __( 'This import is already confirmed.', 'cx-sidrena' ), $done + array( 'targets' => $this->screen_targets() ) );
			}
			$this->fail( 'expired', __( 'This import was not found or has expired (an import is kept for an hour after the file is read). Nothing was imported. Upload the file again.', 'cx-sidrena' ) );
		}
		if ( empty( $state['done'] ) ) {
			$this->fail( 'not_ready', __( 'The file has not been read to the end yet.', 'cx-sidrena' ) );
		}
		$clicked = '1' === $get( 'clicked' );
		if ( ! $clicked && '1' !== $get( 'consent' ) ) {
			$this->fail( 'no_consent', __( 'Tick the confirmation.', 'cx-sidrena' ) );
		}
		$sum   = $this->summary( $state );
		$text  = self::consent_text( $state['kind'], $state['naziv'], $clicked );
		$extra = $sum['big'] ? self::big_button( $state['kind'], $state['naziv'], $sum['counts']['removed'] ) : '';
		if ( $clicked ) {
			$ok = CX_Sidrena_Fill::clicked( $text, '' !== $extra ? $extra : self::button( $state['kind'], $state['naziv'] ) );
		} else {
			$ok = CX_Sidrena_Fill::confirmation(
				array(
					'confirmed_by' => $get( 'confirmed_by' ),
					'confirmed_on' => $get( 'confirmed_on' ),
					'consent'      => '' !== $extra ? $text . "\n" . $extra : $text,
				)
			);
		}
		if ( is_wp_error( $ok ) ) {
			$this->fail( $ok->get_error_code(), $ok->get_error_message() );
		}
		$in = self::going_in( $sum['counts'] );
		if ( 0 === $in ) {
			$this->fail( 'nothing', __( 'No row in this file can be imported. The reasons are in the table.', 'cx-sidrena' ) );
		}
		if ( $sum['same'] ) {
			$this->fail( 'same', self::same_text( $state['kind'], $state['naziv'], $state['file'], self::not_in( $sum['counts'] ), $in ) );
		}
		if ( $sum['big'] && '1' !== $get( 'big_ok' ) ) {
			$this->fail( 'big', __( 'Confirm removing the items under Removed too.', 'cx-sidrena' ) );
		}

		global $wpdb;
		if ( 1 !== (int) $wpdb->delete( $wpdb->options, array( 'option_name' => self::JOB . $token . '_u' ) ) ) {
			$done = $this->confirmed_result( $token );
			if ( null !== $done ) {
				$this->fail( 'already_confirmed', __( 'This import is already confirmed.', 'cx-sidrena' ), $done + array( 'targets' => $this->screen_targets() ) );
			}
			$this->fail( 'expired', __( 'This import was not found or has expired (an import is kept for an hour after the file is read). Nothing was imported. Upload the file again.', 'cx-sidrena' ) );
		}

		$changed = __( 'The price list changed after the preview, so nothing was written. Upload the file again.', 'cx-sidrena' );
		$moved   = __( 'The places of sale changed after the preview, so nothing was written. Upload the file again.', 'cx-sidrena' );
		$places  = CX_Sidrena_Poslovnice::instance();
		if ( $this->catalog_sha() !== $state['catalog'] ) {
			$this->delete_job( $token );
			$this->fail( 'changed_since_preview', $changed );
		}
		$print = 'mjesto' === $state['kind'] ? $places->import_fingerprint( $state['oznaka'] ) : null;
		if ( null !== $print && ( null === $print['fingerprint'] || $print['fingerprint'] !== $state['place'] ) ) {
			$this->delete_job( $token );
			$this->fail( 'place_changed_since_preview', $moved );
		}
		if ( 'mjesto' === $state['kind'] && CX_Sidrena_Settings::instance()->is_isti_cjenik() ) {
			$this->delete_job( $token );
			$this->fail( 'isti_cjenik', CX_Sidrena_Settings::isti_cjenik_refusal( $state['oznaka'] ) );
		}
		$conf = CX_Sidrena_History::start_confirmation(
			array(
				'kind'         => $state['kind'],
				'confirmed_by' => $ok['by'],
				'confirmed_on' => $ok['on'],
				'consent'      => $ok['consent'],
				'file_name'    => $state['file'],
				'file_sha256'  => $state['sha256'],
				'total'        => $in + $sum['counts']['waits'],
			)
		);
		if ( is_wp_error( $conf ) ) {
			$this->delete_job( $token );
			$this->fail( 'db', $conf->get_error_message() );
		}
		$switched = false;
		if ( null !== $print && $state['switch'] ) {
			$after = $places->switch_to_own_rows( $state['oznaka'], $print['raw'] );
			if ( false === $after ) {
				CX_Sidrena_History::drop_unfinished_confirmation( $conf );
				$this->delete_job( $token );
				$this->fail( 'place_changed_since_preview', $moved );
			}
			$switched = true;
		}
		$rows_before = CX_Sidrena_Catalog::instance()->all();
		$sha_before  = CX_Sidrena_Catalog::instance()->stored_sha();
		$clean      = CX_Sidrena_History::with(
			array(
				'type' => $state['kind'],
				'ref'  => (int) $conf,
			),
			static function () use ( $state ) {
				return CX_Sidrena_Catalog::instance()->save( $state['rows'], false );
			}
		);
		$sha_after  = CX_Sidrena_Catalog::instance()->stored_sha();
		if ( ! CX_Sidrena_Data_Store::holds( 'catalog', maybe_serialize( $clean ) ) ) {
			$back = ! $switched || $places->undo_switch( $print['raw'], $after );
			CX_Sidrena_History::drop_unfinished_confirmation( $conf );
			$this->delete_job( $token );
			$this->fail(
				'db',
				$back ? __( 'The price list could not be saved, so nothing was written.', 'cx-sidrena' )
					: __( 'The price list could not be saved, and the place of sale could not be set back. Check it under Places of sale.', 'cx-sidrena' )
			);
		}
		$result = array(
			'import_id'      => (int) $conf,
			'written'        => array( 'goods' => 0, 'services' => 0 ),
			'waits'          => $sum['counts']['waits'],
			'removed'        => $sum['counts']['removed'],
			'skipped'        => $sum['counts']['skipped'] + $sum['counts']['like_code'],
			'od_danas'       => $sum['counts']['od_danas'],
			'place_switched' => $switched,
			'url'            => CX_Sidrena_Feed_Files::instance()->get_cjenik_url( $state['oznaka'] ),
		);
		foreach ( $state['res'] as $r ) {
			if ( in_array( $r['list'], array( 'new', 'changed', 'same', 'od_danas' ), true ) ) {
				++$result['written'][ 'usluga' === $r['vrsta'] ? 'services' : 'goods' ];
			}
		}
		CX_Sidrena_History::finish_confirmation(
			$conf,
			array(
				'updated'   => $sum['counts']['new'] + $sum['counts']['changed'] + $sum['counts']['od_danas'],
				'unchanged' => $sum['counts']['same'],
				'invalid'   => $sum['counts']['skipped'] + $sum['counts']['like_code'],
				'skipped'   => $sum['counts']['waits'],
			)
		);
		$kept = get_option( self::TARGETS_OPTION, array() );
		$kept = is_array( $kept ) ? $kept : array();
		$kept[ (string) $conf ] = array(
			'token'    => hash( 'sha256', $token ),
			'kind'     => $state['kind'],
			'place_id' => $state['place_id'],
			'oznaka'   => $state['oznaka'],
			'naziv'    => $state['naziv'],
			'removed'  => $sum['counts']['removed'],
			'place_switched' => $switched,
			'at'       => time(),
			'result'   => $result,
		);
		if ( ! empty( $state['razred'] ) ) {
			$kept[ (string) $conf ]['razred'] = (string) $state['razred'];
		}
		if ( count( $kept ) > self::TARGETS_KEEP ) {
			ksort( $kept, SORT_NUMERIC );
			$kept = array_slice( $kept, -self::TARGETS_KEEP, null, true );
		}
		update_option( self::TARGETS_OPTION, $kept, false );
		if ( ! empty( $state['shape'] ) && is_array( $state['shape'] ) ) {
			$key = 'usluge' === $state['kind'] ? 'webshop' : (string) $state['place_id'];
			if ( '' !== $key ) {
				$shapes         = get_option( self::SHAPE_OPTION, array() );
				$shapes         = is_array( $shapes ) ? $shapes : array();
				$shapes[ $key ] = $state['shape'] + array( 'oznaka' => (string) $state['oznaka'] );
				update_option( self::SHAPE_OPTION, $shapes, false );
				$this->keep_names( $state + array( 'at' => $kept[ (string) $conf ]['at'] ) );
			}
		}
		$razred = isset( $state['razred'] ) ? (string) $state['razred'] : '';
		if ( 'mjesto' === $state['kind'] && '' !== (string) $state['place_id'] ) {
			$this->keep_history( array( 'id' => $state['place_id'], 'oznaka' => $state['oznaka'] ), $rows_before, $clean, $razred );
		} elseif ( 'usluge' === $state['kind'] ) {
			$this->keep_history( self::webshop_target(), $rows_before, $clean );
		}
		$this->delete_job( $token );
		if ( $switched || $sha_before !== $sha_after ) {
			\CX_Sidrena_Export::instance()->queue_public_xml();
		}
		wp_send_json_success( $result + array( 'targets' => $this->screen_targets() ) );
	}

	private function screen_targets() {
		return CX_Sidrena_Admin::targets_for_screen( $this->targets() );
	}

	public function ajax_history() {
		$this->woo_guard();
		global $wpdb;
		$page  = isset( $_POST['page'] ) ? max( 1, absint( wp_unslash( $_POST['page'] ) ) ) : 1;
		$table = CX_Sidrena_History::confirmations_table();
		$per   = 20;
		$kinds = "kind IN ('import','mjesto','usluge')";
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$kinds} ORDER BY id DESC LIMIT %d OFFSET %d", $per, ( $page - 1 ) * $per ), ARRAY_A );
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$kinds}" );
		$kept  = get_option( self::TARGETS_OPTION, array() );
		$kept  = is_array( $kept ) ? $kept : array();
		$stops = CX_Sidrena_Import::stopped();
		$out   = array();
		foreach ( (array) $rows as $r ) {
			$u      = get_userdata( (int) $r['user_id'] );
			$on     = preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', (string) $r['confirmed_on'], $m ) ? "{$m[3]}.{$m[2]}.{$m[1]}." : '';
			$target = isset( $kept[ (string) $r['id'] ] ) ? $kept[ (string) $r['id'] ] : null;
			$list   = in_array( (string) $r['kind'], array( 'mjesto', 'usluge' ), true );
			$out[ count( $out ) ] = array(
				'import_id'    => (int) $r['id'],
				'kind'         => (string) $r['kind'],
				'target'       => null === $target ? null : array( 'oznaka' => (string) $target['oznaka'], 'naziv' => (string) $target['naziv'] ),
				'at'           => wp_date( 'd.m.Y. H:i', (int) $r['started_at'] ),
				'user'         => $u ? $u->user_login : '',
				'confirmed_by' => (string) $r['confirmed_by'],
				'confirmed_on' => $on,
				'updated'      => (int) $r['updated'],
				'items'        => $list ? (int) $r['updated'] + (int) $r['unchanged'] : null,
				'removed'      => null === $target ? ( $list ? null : 0 ) : (int) $target['removed'],
				'file'         => (string) $r['file_name'],
				'short'        => substr( (string) $r['file_sha256'], 0, 8 ),
				'sha256'       => (string) $r['file_sha256'],
				'finished'     => ! empty( $r['finished_at'] ),
				'stopped'      => 'import' === (string) $r['kind'] && isset( $stops[ (string) $r['id'] ] ) ? $stops[ (string) $r['id'] ] : null,
			);
		}
		wp_send_json_success(
			array(
				'rows'  => $out,
				'pages' => max( 1, (int) ceil( $total / $per ) ),
			)
		);
	}

	public function ajax_template() {
		$this->woo_guard();
		$cilj  = isset( $_GET['cilj'] ) ? sanitize_text_field( wp_unslash( $_GET['cilj'] ) ) : '';
		$web   = 'webshop' === strtolower( $cilj );
		$files = \CX_Sidrena_Feed_Files::instance();
		$date  = CX_Sidrena_Catalog::instance()->base_date();
		$date  = '' === $date ? '10.09.2026.' : $date;
		$body  = $files->csv_line( array( 'naziv', 'sku', 'vrsta', 'marka', 'barkod', 'cijena_redovna', 'cijena_akcijska', 'naziv_posebnog_oblika', 'jedinica_mjere', 'cijena_jedinice_mjere', 'sidrena_cijena', 'sidrena_datum' ) );
		if ( ! $web ) {
			$body .= $files->csv_line( array( 'Primjer artikla', 'ART-001', 'proizvod', 'Marka', '', '10,00', '', '', 'kom', '', '10,00', $date ) );
		}
		$body .= $files->csv_line( array( 'Primjer usluge', 'USL-001', 'usluga', '', '', '25,00', '', '', '', '', '25,00', '10.09.2026.' ) );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . ( $web ? 'predlozak-usluge.csv' : 'predlozak-cjenik-mjesta.csv' ) . '"' );
		echo "\xEF\xBB\xBF" . $body;
		exit;
	}

	private function get_import_dir() {
		$tmp = get_temp_dir();

		return ( is_string( $tmp ) && '' !== $tmp ) ? trailingslashit( $tmp ) . 'sidrena-cijena-imports' : '';
	}

	public function purge_legacy_upload_imports() {
		$up = wp_upload_dir( null, false );
		if ( ! empty( $up['error'] ) || empty( $up['basedir'] ) ) {
			return;
		}
		$folder = wp_normalize_path( trailingslashit( $up['basedir'] ) . 'cx-sidrena/imports' );
		$found  = is_dir( $folder ) ? cx_sidrena_dir_list( trailingslashit( $folder ), array( '*.json' ) ) : null;
		foreach ( is_array( $found ) ? $found : array() as $one ) {
			if ( is_file( $one ) ) {
				wp_delete_file( $one );
			}
		}
	}

	public function purge_old_jobs() {
		$folder = $this->get_import_dir();
		$found  = is_dir( $folder ) ? cx_sidrena_dir_list( trailingslashit( $folder ), array( '*.json' ) ) : null;
		if ( ! is_array( $found ) ) {
			return;
		}
		$hour_ago = time() - HOUR_IN_SECONDS;
		foreach ( $found as $one ) {
			if ( filemtime( $one ) && filemtime( $one ) < $hour_ago ) {
				wp_delete_file( $one );
			}
		}
	}
}
