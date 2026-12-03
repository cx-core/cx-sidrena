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

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		add_action( 'wp_ajax_sidrena_cijena_import_parse', array( $this, 'ajax_parse' ) );
		add_action( 'wp_ajax_sidrena_cijena_import_run', array( $this, 'ajax_run' ) );
		add_action( 'wp_ajax_sidrena_cijena_import_list', array( $this, 'ajax_list' ) );
		add_action( 'wp_ajax_sidrena_cijena_import_confirm', array( $this, 'ajax_confirm' ) );
		add_action( 'wp_ajax_sidrena_cijena_import_history', array( $this, 'ajax_history' ) );
		add_action( 'wp_ajax_sidrena_cijena_import_template', array( $this, 'ajax_template' ) );

		if ( is_admin() ) {
			add_action( 'admin_init', array( $this, 'purge_legacy_upload_imports' ) );
			add_action( 'admin_init', array( $this, 'purge_old_jobs' ) );
			add_action( 'admin_init', array( $this, 'purge_expired_jobs' ) );
		}
	}

	private function refuse_with_woocommerce() {
		if ( CX_Sidrena_Plugin::woocommerce_active() ) {
			wp_send_json_error( array( 'message' => __( 'Bulk import is no longer available with WooCommerce. Import bazna cijene on the Import tab.', 'cx-sidrena' ) ) );
		}
	}

	public function ajax_parse() {
		check_ajax_referer( 'sidrena_cijena_import', 'nonce' );
		$woo = CX_Sidrena_Plugin::woocommerce_active();

		if ( ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to import.', 'cx-sidrena' ) ), 403 );
		}

		if ( empty( $_FILES['file'] ) || ! isset( $_FILES['file']['tmp_name'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Select a CSV or XML file.', 'cx-sidrena' ) ) );
		}

		$cilj  = '';
		$redak = null;
		$kept  = null;
		if ( $woo ) {
			$cilj = isset( $_POST['cilj'] ) ? sanitize_text_field( wp_unslash( $_POST['cilj'] ) ) : '';
			if ( isset( $_POST['redak'] ) && '' !== trim( (string) wp_unslash( $_POST['redak'] ) ) ) {
				$raw_row = trim( (string) wp_unslash( $_POST['redak'] ) );
				if ( ! preg_match( '/^\d{1,7}$/', $raw_row ) ) {
					$this->parse_fail( __( 'The file is not valid.', 'cx-sidrena' ), 'bad_row' );
				}
				$redak = (int) $raw_row;
			}
		}

		$file = $_FILES['file'];
		if ( ! empty( $file['error'] ) ) {
			wp_send_json_error( array( 'message' => __( 'File upload failed.', 'cx-sidrena' ) ) );
		}

		$name = isset( $file['name'] ) ? sanitize_file_name( wp_unslash( $file['name'] ) ) : '';
		$ext  = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );

		if ( ! in_array( $ext, array( 'csv', 'xml', 'txt' ), true ) ) {
			if ( $woo && 'ods' === $ext ) {
				$this->parse_fail( $this->excel_message( 'ods' ), 'ods' );
			}
			if ( ! $woo || ! in_array( $ext, array( 'xls', 'xlsx' ), true ) ) {
				$this->parse_fail( $woo ? $this->excel_message( 'other' ) : __( 'Only CSV and XML are allowed.', 'cx-sidrena' ), 'other' );
			}
		}

		$tmp = isset( $file['tmp_name'] ) ? (string) $file['tmp_name'] : '';
		if ( '' === $tmp || ! is_uploaded_file( $tmp ) ) {
			wp_send_json_error( array( 'message' => __( 'The file is not valid.', 'cx-sidrena' ) ) );
		}

		$bytes = filesize( $tmp );
		if ( false === $bytes || $bytes > self::MAX_BYTES ) {
			wp_send_json_error( array( 'message' => __( 'The file is larger than 20 MB.', 'cx-sidrena' ) ) );
		}

		$contents = file_get_contents( $tmp );
		if ( false === $contents || '' === trim( $contents ) ) {
			$this->parse_fail( __( 'The file is empty.', 'cx-sidrena' ), 'empty' );
		}
		$sha256 = hash( 'sha256', $contents );

		$parser = CX_Sidrena_Import_Parse::instance();
		$sheets = null;
		$box = $woo ? CX_Sidrena_Import_Excel::container( $contents ) : '';
		if ( '' === $box && $woo && in_array( $ext, array( 'xls', 'xlsx' ), true ) && preg_match( '/^(\xEF\xBB\xBF)?\s*</', $contents ) ) {
			$this->parse_fail( $this->excel_message( 'xls' ), 'xls' );
		}
		if ( '' !== $box ) {
			$read = CX_Sidrena_Import_Excel::instance()->read( $contents, self::MAX_ROWS );
			if ( is_wp_error( $read ) ) {
				$code = $read->get_error_code();
				$this->parse_fail( 'empty' === $code ? __( 'The file is empty.', 'cx-sidrena' ) : $this->excel_message( $code ), $code );
			}
			if ( ! empty( $read['more'] ) ) {
				$this->parse_fail( self::too_many_rows_message(), 'rows' );
			}
			$grid   = $read['rows'];
			$sheets = $read['sheets'];
			unset( $read );
			$target = $this->shape_key( $cilj );
			$kept   = null === $redak ? $this->kept_shape( $target ) : null;
			$parsed = $parser->parse_grid( $grid, $redak, $this->known_name(), $kept );
			if ( is_wp_error( $parsed ) && 'too_many_rows' === $parsed->get_error_code() ) {
				$this->parse_fail( $parsed->get_error_message(), 'rows' );
			}
			if ( is_wp_error( $parsed ) ) {
				$this->parse_fail( $parsed->get_error_message(), 'bad_row' === $parsed->get_error_code() ? 'bad_row' : 'empty' );
			}
		} else {
			$contents = $parser->normalize_encoding( $contents );
			if ( $woo && ! $this->is_utf8( $contents ) ) {
				$this->parse_fail( __( "Letters such as č, ć and ž can't be read in this file. Save it as CSV UTF-8 and upload it again.", 'cx-sidrena' ), 'encoding' );
			}
			if ( 'xml' === $ext ) {
				$parsed = $parser->parse_xml( $contents );
			} elseif ( $woo ) {
				$target = $this->shape_key( $cilj );
				$kept   = null === $redak ? $this->kept_shape( $target ) : null;
				$parsed = $parser->parse_csv_table( $contents, $redak, $this->known_name(), $kept );
				if ( is_wp_error( $parsed ) && 'bad_row' === $parsed->get_error_code() ) {
					$this->parse_fail( $parsed->get_error_message(), 'bad_row' );
				}
			} else {
				$parsed = $parser->parse_csv( $contents );
			}

			if ( is_wp_error( $parsed ) && 'too_many_rows' === $parsed->get_error_code() ) {
				$this->parse_fail( $parsed->get_error_message(), 'rows' );
			}
			if ( is_wp_error( $parsed ) ) {
				$lines = array_filter( preg_split( '/\r\n|\r|\n/', $contents ), 'trim' );
				$this->parse_fail( $parsed->get_error_message(), 'csv' === $parsed->get_error_code() && count( $lines ) <= 1 ? 'empty' : 'other' );
			}
		}
		unset( $contents );

		$this->no_db_cache();
		$this->purge_old_jobs();
		$this->purge_expired_jobs();

		$token = $this->store_job( $parsed['fields'], $parsed['rows'], $name, 'xml' === $ext ? 'xml' : 'csv' );
		if ( '' === $token ) {
			wp_send_json_error( array( 'message' => __( 'The file could not be kept for the import in the database. Nothing was imported.', 'cx-sidrena' ) ) );
		}
		if ( $woo ) {
			$job  = $this->job_get( $token );
			$more = array( 'sha256' => $sha256 );
			if ( isset( $parsed['header'] ) ) {
				$more += array(
					'redak' => (int) $parsed['header']['row'],
					'lines' => $parsed['lines'],
				);
			}
			if ( ! is_array( $job ) || ! $this->job_put( $token, $more + $job ) ) {
				$this->delete_job( $token );
				$this->parse_fail( __( 'The file could not be kept for the import in the database. Nothing was imported.', 'cx-sidrena' ), 'other' );
			}
		}

		$answer = array();
		if ( null !== $sheets ) {
			$answer['sheets'] = $sheets;
		}
		$guessed = array( 'sku' => $parser->guess_sku_field( $parsed['fields'] ) );
		foreach ( self::name_aliases() as $key => $names ) {
			$guessed[ $key ] = $parser->guess_named_field( $parsed['fields'], $names );
		}
		$guessed = $this->till_guesses( $parsed['fields'], $woo, $guessed );
		$more    = array();
		if ( isset( $parsed['header'] ) ) {
			if ( 'applied' === $parsed['saved'] && is_array( $kept ) ) {
				$guessed = $this->kept_guesses( $guessed, $kept, $parsed['fields'] );
			}
			$more = $this->table_answer( $parsed, $guessed );
		}
		wp_send_json_success(
			$answer + array(
				'token'    => $token,
				'fields'   => $parsed['fields'],
				'total'    => count( $parsed['rows'] ),
				'preview'  => array_slice( $parsed['rows'], 0, 4 ),
				'filename' => $name,
				'guessed'  => $guessed,
			) + $more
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
		$parser = CX_Sidrena_Import_Parse::instance();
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
				$kind = '' !== $parser->heading_of( $assoc( $cells ), $code, $price ) ? 'section' : 'data';
			}
			$head[] = array(
				'row'   => $n,
				'kind'  => $kind,
				'cells' => $cells,
			);
		}

		$examples = array_fill( 0, $width, array() );
		$filled   = array();
		$taken    = 0;
		$services = '';
		foreach ( $parsed['rows'] as $r ) {
			$heading = $parser->heading_of( $r, $code, $price );
			if ( '' !== $heading ) {
				if ( '' === $services && $parser->is_services_heading( $heading ) ) {
					$services = $heading;
				}
			} elseif ( $taken < 5 ) {
				foreach ( $fields as $i => $f ) {
					$examples[ $i ][] = (string) $r[ $f ];
				}
				++$taken;
			}
			foreach ( $fields as $i => $f ) {
				if ( ! isset( $filled[ $i ] ) && '' !== (string) $r[ $f ] ) {
					$filled[ $i ] = true;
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
				'empty'    => '' === (string) $names[ $i ] && ! isset( $filled[ $i ] ),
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
		check_ajax_referer( 'sidrena_cijena_import', 'nonce' );
		if ( CX_Sidrena_Plugin::woocommerce_active() ) {
			$this->ajax_run_woo();
			return;
		}

		if ( ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to import.', 'cx-sidrena' ) ), 403 );
		}

		$isti_place = isset( $_POST['import_poslovnica'] ) ? sanitize_text_field( wp_unslash( $_POST['import_poslovnica'] ) ) : '';
		if ( '' !== $isti_place && 'webshop' !== $isti_place && CX_Sidrena_Settings::instance()->is_isti_cjenik() && null !== CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $isti_place ) ) {
			wp_send_json_error( array( 'message' => CX_Sidrena_Settings::isti_cjenik_refusal( $isti_place ) ) );
		}

		$token  = isset( $_POST['token'] ) ? sanitize_key( wp_unslash( $_POST['token'] ) ) : '';
		$offset = isset( $_POST['offset'] ) ? absint( wp_unslash( $_POST['offset'] ) ) : 0;
		$map    = isset( $_POST['map'] ) && is_array( $_POST['map'] ) ? wp_unslash( $_POST['map'] ) : array();

		$this->no_db_cache();
		$job = $this->load_job( $token );
		if ( null === $job ) {
			wp_send_json_error( array( 'message' => __( 'This import was not found or has expired (an import is kept for an hour after the file is read). Nothing was imported. Upload the file again.', 'cx-sidrena' ) ) );
		}

		$sku_field = isset( $map['sku'] ) ? sanitize_text_field( $map['sku'] ) : '';
		$id_field  = isset( $map['id'] ) ? sanitize_text_field( $map['id'] ) : '';
		$woo       = CX_Sidrena_Plugin::woocommerce_active();

		if ( $woo && '' === $sku_field && '' === $id_field ) {
			wp_send_json_error( array( 'message' => __( 'Select the column for SKU or ID.', 'cx-sidrena' ) ) );
		}

		$import_outlet = isset( $_POST['import_poslovnica'] ) ? sanitize_text_field( wp_unslash( $_POST['import_poslovnica'] ) ) : '';
		if ( '' === $import_outlet ) {
			wp_send_json_error( array( 'message' => __( 'Select the outlet to import into.', 'cx-sidrena' ) ) );
		}
		if ( 'webshop' !== $import_outlet && null === CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $import_outlet ) ) {
			wp_send_json_error( array( 'message' => __( 'The selected outlet does not exist.', 'cx-sidrena' ) ) );
		}

		$fields = $job['fields'];
		if ( '' !== $sku_field && ! in_array( $sku_field, $fields, true ) ) {
			wp_send_json_error( array( 'message' => __( 'The selected SKU column does not exist in the file.', 'cx-sidrena' ) ) );
		}
		if ( '' !== $id_field && ! in_array( $id_field, $fields, true ) ) {
			wp_send_json_error( array( 'message' => __( 'The selected ID column does not exist in the file.', 'cx-sidrena' ) ) );
		}

		$regular            = $this->mapped_field( $map, 'regular', $fields );
		$sale               = $this->mapped_field( $map, 'sale', $fields );
		$sidrena            = $this->mapped_field( $map, 'sidrena', $fields );
		$name               = $this->mapped_field( $map, 'name', $fields );
		$url                = $this->mapped_field( $map, 'url', $fields );
		$dostupnost         = $this->mapped_field( $map, 'dostupnost', $fields );
		$datum              = $this->mapped_field( $map, 'datum', $fields );
		$jedinica           = $this->mapped_field( $map, 'jedinica', $fields );
		$jedinica_cijena    = $this->mapped_field( $map, 'jedinica_cijena', $fields );
		$marka              = $this->mapped_field( $map, 'marka', $fields );
		$barkod             = $this->mapped_field( $map, 'barkod', $fields );
		$oblik              = $this->mapped_field( $map, 'oblik', $fields );
		$cjm                = $this->mapped_field( $map, 'cjm', $fields );
		$cjm_suffix         = $this->mapped_field( $map, 'cjm_suffix', $fields );
		$vrsta              = $this->mapped_field( $map, 'vrsta', $fields );
		$poslovnica         = $this->mapped_field( $map, 'poslovnica', $fields );
		$retail_is_display  = $this->is_display_retail_column( $regular );
		$sidrena_is_display = $this->file_has_display_retail( $fields );
		$flag_field         = $this->special_form_flag_field( $fields );

		$total = (int) $job['total'];
		$slice = $this->job_rows( $token, $job, $offset, self::BATCH_SIZE );
		if ( null === $slice ) {
			$this->delete_job( $token );
			wp_send_json_error( array( 'message' => __( 'Part of this import is missing on the server. Nothing was imported. Upload the file again.', 'cx-sidrena' ) ) );
		}
		$updated   = isset( $_POST['updated'] ) ? absint( wp_unslash( $_POST['updated'] ) ) : 0;
		$skipped   = isset( $_POST['skipped'] ) ? absint( wp_unslash( $_POST['skipped'] ) ) : 0;
		$missing   = isset( $_POST['missing'] ) ? absint( wp_unslash( $_POST['missing'] ) ) : 0;
		$created   = isset( $_POST['created'] ) ? absint( wp_unslash( $_POST['created'] ) ) : 0;
		$special   = isset( $_POST['special'] ) ? absint( wp_unslash( $_POST['special'] ) ) : 0;
		$unpub     = isset( $_POST['unpub'] ) ? absint( wp_unslash( $_POST['unpub'] ) ) : 0;
		$unclear   = isset( $_POST['unclear'] ) ? absint( wp_unslash( $_POST['unclear'] ) ) : 0;
		$other     = isset( $_POST['other'] ) ? absint( wp_unslash( $_POST['other'] ) ) : 0;
		$examples  = array();
		$excel     = null;
		$ean_field = $this->ean_fallback_field( $fields, $barkod );
		$amounts   = array_filter( array( $regular, $sale, $sidrena, $jedinica_cijena ) );
		$from_xml  = isset( $job['kind'] ) && 'xml' === $job['kind'];
		$processed = $offset;

		if ( ! $woo ) {
			$catalog = CX_Sidrena_Catalog::instance();
			$working = 0 === $offset ? array( 'catalog' => $this->catalog_sha(), 'rows' => null ) : $this->job_get( $token . '_w' );
			if ( ! is_array( $working ) || ! isset( $working['catalog'] ) || ( 0 !== $offset && ! is_array( $working['rows'] ) ) ) {
				$this->delete_job( $token );
				wp_send_json_error( array( 'message' => __( 'Part of this import is missing on the server. Nothing was imported. Upload the file again.', 'cx-sidrena' ) ) );
			}
			$catalog->begin_batch( $working['rows'] );

			foreach ( $slice as $row ) {
				++$processed;
				if ( ! is_array( $row ) ) {
					++$skipped;
					continue;
				}
				$unread = $this->unread_amounts( $row, $amounts );
				if ( $unread ) {
					++$unclear;
					foreach ( $unread as $column => $value ) {
						if ( count( $examples ) < 5 ) {
							$examples[] = array(
								'line'   => $from_xml ? $processed : $processed + 1,
								'xml'    => $from_xml,
								'naziv'  => ( $name && isset( $row[ $name ] ) ) ? sanitize_text_field( (string) $row[ $name ] ) : '',
								'column' => sanitize_text_field( (string) $column ),
								'value'  => sanitize_text_field( (string) $value ),
							);
						}
					}
					continue;
				}
				if ( $retail_is_display && $this->special_form_unnamed( $row, $flag_field, $oblik ) ) {
					++$special;
					continue;
				}

				$item = $this->catalog_item_from_map( $row, $sku_field, $name, $url, $regular, $sale, $sidrena, $dostupnost, $jedinica, $jedinica_cijena, $marka, $oblik, $cjm, $cjm_suffix, $vrsta, $datum, $poslovnica );
				$cut  = $this->barcode_into( $item, $row, $barkod, $ean_field );
				if ( null !== $cut && null === $excel ) {
					$excel = array(
						'line'    => $from_xml ? $processed : $processed + 1,
						'xml'     => $from_xml,
						'message' => self::excel_barcode_message( $cut ),
					);
				}
				$id_raw = ( '' !== $id_field && isset( $row[ $id_field ] ) ) ? trim( (string) $row[ $id_field ] ) : '';
				$catalog_id = $this->import_id_target( $id_raw, false )['catalog'];
				if ( '' !== $catalog_id ) {
					$item['id'] = $catalog_id;
				}

				$result = $catalog->upsert_working_row( $item );
				if ( in_array( $result, array( 'updated', 'created' ), true ) && ! $catalog->is_public_row( $catalog->last_upsert_row() ) ) {
					++$unpub;
				}

				if ( 'updated' === $result ) {
					++$updated;
				} elseif ( 'created' === $result ) {
					++$created;
				} elseif ( 'other' === $result ) {
					++$other;
				} else {
					++$skipped;
				}
			}

			if ( $processed < $total ) {
				$kept = $this->job_put( $token . '_w', array( 'catalog' => $working['catalog'], 'rows' => $catalog->batch_rows() ) );
				$catalog->drop_batch();
				if ( ! $kept ) {
					$this->delete_job( $token );
					wp_send_json_error( array( 'message' => __( 'The import could not keep its progress in the database. Nothing was imported. Upload the file again.', 'cx-sidrena' ) ) );
				}
			} elseif ( $this->catalog_sha() !== $working['catalog'] ) {
				$catalog->drop_batch();
				$this->delete_job( $token );
				wp_send_json_error( array( 'message' => __( 'The price list was changed while the import was running (in another tab or by another user). Nothing was imported. Upload the file again.', 'cx-sidrena' ) ) );
			} else {
				CX_Sidrena_History::with(
					array( 'type' => 'bulk' ),
					static function () use ( $catalog ) {
						$catalog->commit_batch( true );
					}
				);
			}
		}

		$done = $processed >= $total;
		if ( $done ) {
			$this->delete_job( $token );
			if ( $woo && class_exists( 'CX_Sidrena_Export' ) ) {
				CX_Sidrena_Export::instance()->queue_public_xml();
			}
		}

		wp_send_json_success(
			array(
				'offset'    => $processed,
				'total'     => $total,
				'updated'   => $updated,
				'skipped'   => $skipped,
				'missing'   => $missing,
				'created'   => $created,
				'special'   => $special,
				'unpub'     => $unpub,
				'unclear'   => $unclear,
				'other'     => $other,
				'unclear_examples' => $examples,
				'barcode_excel'    => $excel,
				'done'      => $done,
				'percent'   => $total ? (int) round( ( $processed / $total ) * 100 ) : 100,
			)
		);
	}

	private function import_id_target( $raw, $woo ) {
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return array(
				'woo'     => 0,
				'catalog' => '',
			);
		}

		if ( preg_match( '/^d(\d+)$/i', $raw, $matches ) ) {
			return array(
				'woo'     => 0,
				'catalog' => $matches[1],
			);
		}

		if ( preg_match( '/^\d+$/', $raw ) ) {
			if ( $woo ) {
				return array(
					'woo'     => (int) $raw,
					'catalog' => '',
				);
			}

			return array(
				'woo'     => 0,
				'catalog' => $raw,
			);
		}

		return array(
			'woo'     => 0,
			'catalog' => '',
		);
	}

	private function mapped_field( $map, $key, $fields ) {
		$value = isset( $map[ $key ] ) ? sanitize_text_field( $map[ $key ] ) : '';
		if ( '' === $value || ! in_array( $value, $fields, true ) ) {
			return '';
		}

		return $value;
	}

	private function mapped_text( $row, $field ) {
		if ( '' === $field || ! is_array( $row ) || ! isset( $row[ $field ] ) ) {
			return null;
		}

		$value = trim( (string) $row[ $field ] );
		if ( '' === $value ) {
			return null;
		}

		return $value;
	}

	private function catalog_item_from_map( $row, $sku_field, $name, $url, $regular, $sale, $sidrena, $dostupnost, $jedinica, $jedinica_cijena, $marka, $oblik, $cjm, $cjm_suffix, $vrsta, $datum, $poslovnica ) {
		$retail      = $regular && isset( $row[ $regular ] ) ? $this->import_price( $row[ $regular ] ) : '';
		$sale_amount = $sale && isset( $row[ $sale ] ) ? $this->import_price( $row[ $sale ] ) : '';
		if ( $this->is_display_retail_column( $regular ) && null !== $this->mapped_text( $row, $oblik ) ) {
			$regular_amount = '';
			if ( '' === $sale_amount && '' !== $retail ) {
				$sale_amount = $retail;
			}
		} else {
			$regular_amount = $retail;
		}

		$item = array(
			'naziv'           => $name && isset( $row[ $name ] ) ? $row[ $name ] : '',
			'sku'             => $sku_field && isset( $row[ $sku_field ] ) ? $row[ $sku_field ] : '',
			'url'             => $url && isset( $row[ $url ] ) ? $row[ $url ] : '',
			'cijena_redovna'  => $regular_amount,
			'cijena_akcijska' => $sale_amount,
			'sidrena_cijena'  => $sidrena && isset( $row[ $sidrena ] ) ? $this->import_price( $row[ $sidrena ] ) : '',
		);
		$this->assign_mapped_text( $item, 'marka', $row, $marka );
		$this->assign_mapped_text( $item, 'dostupnost', $row, $dostupnost );
		$this->assign_mapped_text( $item, 'jedinica_mjere', $row, $jedinica );
		$this->assign_mapped_text( $item, 'naziv_posebnog_oblika', $row, $oblik );
		$this->assign_mapped_text( $item, 'cjm', $row, $cjm );
		$this->assign_mapped_text( $item, 'cjm_suffix', $row, $cjm_suffix );
		$this->assign_mapped_text( $item, 'vrsta', $row, $vrsta );
		$this->assign_mapped_text( $item, 'sidrena_datum', $row, $datum );
		$this->assign_mapped_text( $item, 'poslovnica', $row, $poslovnica );
		if ( isset( $_POST['import_poslovnica'] ) ) {
			$target = sanitize_text_field( wp_unslash( $_POST['import_poslovnica'] ) );
			$item['poslovnica'] = ( '' === $target || 'webshop' === strtolower( $target ) ) ? '' : $target;
		}
		if ( $jedinica_cijena ) {
			$unit_price = $this->import_price( isset( $row[ $jedinica_cijena ] ) ? $row[ $jedinica_cijena ] : '' );
			if ( '' !== $unit_price ) {
				$item['cijena_jedinice_mjere'] = $unit_price;
			}
		}

		return $item;
	}

	private function assign_mapped_text( &$item, $key, $row, $field ) {
		$value = $this->mapped_text( $row, $field );
		if ( null === $value ) {
			return;
		}

		$item[ $key ] = $value;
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
		$field = strtolower( remove_accents( (string) $field ) );
		$field = str_replace( array( ' ', '-', '.' ), '_', $field );

		return in_array( $field, array( 'maloprodajna_cijena', 'maloprodajna' ), true );
	}

	private function file_has_display_retail( $fields ) {
		foreach ( (array) $fields as $field ) {
			if ( $this->is_display_retail_column( $field ) ) {
				return true;
			}
		}

		return false;
	}

	private function is_cjm_on( $value ) {
		$value = strtolower( trim( (string) $value ) );

		return in_array( $value, array( 'yes', '1', 'true' ), true );
	}

	private function import_price( $value ) {
		$value = CX_Sidrena_Money::read_amount( $value )['value'];

		if ( class_exists( 'CX_Sidrena_Product_Meta' ) ) {
			return CX_Sidrena_Product_Meta::instance()->normalize_price( $value );
		}

		return CX_Sidrena_Catalog::instance()->normalize_price( $value );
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
		$token = strtolower( wp_generate_password( 32, false, false ) );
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
			foreach ( $rows as $i => $row ) {
				$at = $from + $i;
				if ( $at >= $offset && $at < $end ) {
					$out[] = $row;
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
		global $wpdb;
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", CX_Sidrena_Catalog::OPTION_KEY ) );

		return hash( 'sha256', is_string( $raw ) ? $raw : '' );
	}

	const TARGETS_OPTION = 'cx_sidrena_uvoz_cilj';

	const TARGETS_KEEP = 200;

	const LIST_PAGE = 50;

	const HISTORY = 'cx_sidrena_mjesto_sifre_';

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

	private function keep_history( $place, $before, $after ) {
		$catalog = CX_Sidrena_Catalog::instance();
		$sifre   = array();
		foreach ( (array) $this->place_history( $place ) as $sku => $kept ) {
			$sifre[ $sku ] = $kept['b'] . '|' . $kept['d'];
		}
		foreach ( array( $before, $after ) as $rows ) {
			foreach ( (array) $rows as $row ) {
				if ( ! is_array( $row ) || $catalog->row_poslovnica( $row ) !== (string) $place['oznaka'] ) {
					continue;
				}
				$sku   = isset( $row['sku'] ) ? (string) $row['sku'] : '';
				$bazna = isset( $row['sidrena_cijena'] ) ? trim( (string) $row['sidrena_cijena'] ) : '';
				if ( '' !== $sku && '' !== $bazna ) {
					$sifre[ $sku ] = $bazna . '|' . $catalog->display_date( $row );
				}
			}
		}
		update_option( self::HISTORY . $place['id'], array( 'oznaka' => (string) $place['oznaka'], 'sifre' => $sifre ), false );
	}

	private function parse_fail( $message, $code ) {
		$data = array( 'message' => $message );
		if ( CX_Sidrena_Plugin::woocommerce_active() ) {
			$data['code'] = $code;
		}
		wp_send_json_error( $data );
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
		if ( function_exists( 'wp_is_valid_utf8' ) ) {
			return wp_is_valid_utf8( $text );
		}
		if ( function_exists( 'mb_check_encoding' ) ) {
			return mb_check_encoding( $text, 'UTF-8' );
		}

		return 1 === preg_match( '//u', $text );
	}

	private function till_guesses( $fields, $woo, $guessed ) {
		if ( ! $woo ) {
			return $guessed;
		}
		$parser = CX_Sidrena_Import_Parse::instance();
		foreach ( self::till_aliases() as $key => $names ) {
			if ( isset( $guessed[ $key ] ) && '' === $guessed[ $key ] ) {
				$guessed[ $key ] = $parser->guess_named_field( $fields, $names );
			}
		}

		return $guessed;
	}

	private function woo_guard() {
		check_ajax_referer( 'sidrena_cijena_import', 'nonce' );
		if ( ! CX_Sidrena_Plugin::woocommerce_active() ) {
			wp_send_json_error( array( 'message' => __( 'This import needs WooCommerce.', 'cx-sidrena' ) ) );
		}
		if ( ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to import.', 'cx-sidrena' ) ), 403 );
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

	public static function consent_text( $kind, $naziv = '' ) {
		if ( 'mjesto' === $kind ) {
			return sprintf( __( 'I confirm, on behalf of the shop owner, that this file is the price list of %s, and that each bazna cijena in it is the retail price applied there on the date given with it: 10 September 2026, or the day the goods or service were first offered, if that was later.', 'cx-sidrena' ), $naziv );
		}

		return __( "I confirm, on behalf of the shop owner, that this file is the webshop's price list of services, and that each bazna cijena in it is the retail price applied on the date given with it: 10 September 2026, or the day the service was first offered, if that was later.", 'cx-sidrena' );
	}

	private function web_rows( $place ) {
		$meta = CX_Sidrena_Archive::instance()->get_outlet_meta( (string) $place['oznaka'] );
		if ( ! isset( $meta['vrste'] ) || ! is_array( $meta['vrste'] ) ) {
			return null;
		}
		$in_file = isset( $meta['vrste']['proizvod']['count'] ) ? (int) $meta['vrste']['proizvod']['count'] : 0;
		$catalog = CX_Sidrena_Catalog::instance();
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
		$catalog = CX_Sidrena_Catalog::instance();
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
			$out[]   = array(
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
			'isti_cjenik'      => CX_Sidrena_Settings::instance()->is_isti_cjenik(),
		);
	}

	private function find_in_target( $rows, $oznaka, $sku, $did ) {
		$catalog = CX_Sidrena_Catalog::instance();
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
		$catalog = CX_Sidrena_Catalog::instance();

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
		if ( ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to import.', 'cx-sidrena' ) ), 403 );
		}

		$token  = isset( $_POST['token'] ) ? sanitize_key( wp_unslash( $_POST['token'] ) ) : '';
		$offset = isset( $_POST['offset'] ) ? absint( wp_unslash( $_POST['offset'] ) ) : 0;
		$map    = isset( $_POST['map'] ) && is_array( $_POST['map'] ) ? wp_unslash( $_POST['map'] ) : array();

		$this->no_db_cache();
		$job = $this->load_job( $token );
		if ( null === $job ) {
			$this->fail( 'expired', __( 'This import was not found or has expired (an import is kept for an hour after the file is read). Nothing was imported. Upload the file again.', 'cx-sidrena' ) );
		}

		$place = null;
		if ( 'webshop' === strtolower( $cilj ) ) {
			$kind   = 'usluge';
			$oznaka = '';
		} else {
			$place = $this->place_by_code( $cilj );
			if ( null === $place ) {
				$this->fail( 'no_place', __( 'The selected outlet does not exist.', 'cx-sidrena' ) );
			}
			$kind   = 'mjesto';
			$oznaka = (string) $place['oznaka'];
		}

		$fields    = $job['fields'];
		$sku_field = $this->mapped_field( $map, 'sku', $fields );
		$id_field  = $this->mapped_field( $map, 'id', $fields );
		$name      = $this->mapped_field( $map, 'name', $fields );
		$regular   = $this->mapped_field( $map, 'regular', $fields );
		if ( '' === $sku_field && '' === $id_field ) {
			$this->fail( 'no_columns', __( 'Select the column for SKU or ID.', 'cx-sidrena' ) );
		}
		if ( '' === $name || '' === $regular ) {
			$this->fail( 'no_columns', __( 'Choose a column for Name and for Regular price.', 'cx-sidrena' ) );
		}
		$sale               = $this->mapped_field( $map, 'sale', $fields );
		$sidrena            = $this->mapped_field( $map, 'sidrena', $fields );
		$url                = $this->mapped_field( $map, 'url', $fields );
		$dostupnost         = $this->mapped_field( $map, 'dostupnost', $fields );
		$datum              = $this->mapped_field( $map, 'datum', $fields );
		$jedinica           = $this->mapped_field( $map, 'jedinica', $fields );
		$jedinica_cijena    = $this->mapped_field( $map, 'jedinica_cijena', $fields );
		$marka              = $this->mapped_field( $map, 'marka', $fields );
		$barkod             = $this->mapped_field( $map, 'barkod', $fields );
		$ean_field          = $this->ean_fallback_field( $fields, $barkod );
		$oblik              = $this->mapped_field( $map, 'oblik', $fields );
		$cjm                = $this->mapped_field( $map, 'cjm', $fields );
		$cjm_suffix         = $this->mapped_field( $map, 'cjm_suffix', $fields );
		$vrsta_field        = $this->mapped_field( $map, 'vrsta', $fields );
		$retail_is_display  = $this->is_display_retail_column( $regular );
		$flag_field         = $this->special_form_flag_field( $fields );
		$amounts            = array_filter( array( $regular, $sale, $sidrena, $jedinica_cijena ) );
		$from_xml           = isset( $job['kind'] ) && 'xml' === $job['kind'];
		$lines              = isset( $job['lines'] ) && is_array( $job['lines'] ) && ! $from_xml ? $job['lines'] : null;
		$headings           = null !== $lines;
		$code_fields        = array_values( array_filter( array( $sku_field, $id_field ) ) );
		$map_all            = array(
			'sku'             => $sku_field,
			'id'              => $id_field,
			'name'            => $name,
			'regular'         => $regular,
			'sale'            => $sale,
			'sidrena'         => $sidrena,
			'url'             => $url,
			'dostupnost'      => $dostupnost,
			'datum'           => $datum,
			'jedinica'        => $jedinica,
			'jedinica_cijena' => $jedinica_cijena,
			'marka'           => $marka,
			'barkod'          => $barkod,
			'oblik'           => $oblik,
			'cjm'             => $cjm,
			'cjm_suffix'      => $cjm_suffix,
			'vrsta'           => $vrsta_field,
		);
		$map_kept           = array_filter( $map_all );
		$map_print          = hash( 'sha256', (string) wp_json_encode( array( $cilj, $sku_field, $id_field, $name, $regular, $sale, $sidrena, $url, $dostupnost, $datum, $jedinica, $jedinica_cijena, $marka, $oblik, $cjm, $cjm_suffix, $vrsta_field, $barkod ) ) );
		$catalog            = CX_Sidrena_Catalog::instance();
		$places             = CX_Sidrena_Poslovnice::instance();

		if ( 0 === $offset ) {
			$print = 'mjesto' === $kind ? $places->import_fingerprint( $oznaka ) : null;
			if ( null !== $print && null === $print['row'] ) {
				$this->fail( 'no_place', __( 'The selected outlet does not exist.', 'cx-sidrena' ) );
			}
			if ( 'mjesto' === $kind && CX_Sidrena_Settings::instance()->is_isti_cjenik() ) {
				$this->fail( 'isti_cjenik', CX_Sidrena_Settings::isti_cjenik_refusal( $oznaka ) );
			}
			$state = array(
				'kind'     => $kind,
				'oznaka'   => $oznaka,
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
				'has_usl'  => $headings && '' === $vrsta_field && $this->file_has_services( $token, $job, $code_fields, $amounts ),
				'shape'    => isset( $job['redak'] ) && ! $from_xml ? array(
					'redak'  => (int) $job['redak'],
					'fields' => array_values( (array) $job['fields'] ),
					'map'    => $map_kept,
					'keys'   => array_keys( $map_all ),
				) : null,
				'today'    => wp_date( 'Y-m-d' ),
				'today_d'  => wp_date( 'd.m.Y.' ),
				'later'    => null !== $place && $this->is_later( $place ),
				'hist'     => array(),
				'norm'     => array(),
			);
			if ( $state['later'] ) {
				$state['hist'] = (array) $this->place_history( $place );
				foreach ( $state['rows'] as $row ) {
					$sku = isset( $row['sku'] ) ? (string) $row['sku'] : '';
					$n   = self::code_norm( $sku );
					if ( '' !== $n && ! isset( $state['norm'][ $n ] ) && $catalog->row_poslovnica( $row ) === $oznaka ) {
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

		$processed = $offset;
		$parser    = CX_Sidrena_Import_Parse::instance();
		$catalog->begin_batch( $state['rows'] );
		foreach ( $slice as $row ) {
			++$processed;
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
			$vrsta_raw = $this->mapped_text( $row, $vrsta_field );
			if ( '' === $vrsta_field && ! empty( $state['has_usl'] ) ) {
				$vrsta = empty( $state['in_usl'] ) ? 'proizvod' : 'usluga';
			} else {
				$vrsta = null === $vrsta_raw ? ( 'usluge' === $kind ? 'usluga' : 'proizvod' ) : $catalog->normalize_vrsta( $vrsta_raw );
			}
			if ( 'usluga' === $vrsta ) {
				++$state['services'];
			} else {
				++$state['goods'];
			}
			$sku   = CX_Sidrena_Money::plain_text( null === $this->mapped_text( $row, $sku_field ) ? '' : $this->mapped_text( $row, $sku_field ) );
			$idraw = null === $this->mapped_text( $row, $id_field ) ? '' : $this->mapped_text( $row, $id_field );
			$did   = preg_match( '/^d(\d+)$/i', $idraw, $m ) ? $m[1] : '';
			$entry = array(
				'line'   => $line,
				'naziv'  => sanitize_text_field( null === $this->mapped_text( $row, $name ) ? '' : $this->mapped_text( $row, $name ) ),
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
			if ( $retail_is_display && $this->special_form_unnamed( $row, $flag_field, $oblik ) ) {
				$skip( 'special_form' );
				continue;
			}

			$item               = $this->catalog_item_from_map( $row, $sku_field, $name, $url, $regular, $sale, $sidrena, $dostupnost, $jedinica, $jedinica_cijena, $marka, $oblik, $cjm, $cjm_suffix, '', $datum, '' );
			$this->barcode_into( $item, $row, $barkod, $ean_field );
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
			$result = $catalog->upsert_working_row( $item );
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
			$file_date = $this->mapped_text( $row, $datum );
			if ( null !== $file_date && ! CX_Sidrena_Money::is_real_date( $file_date ) ) {
				$entry['bad_date'] = $file_date;
			}
			if ( ! $catalog->is_public_row( $after ) ) {
				$why            = $catalog->service_state( $after )['reason'];
				$state['res'][] = $entry + array( 'list' => 'waits', 'code' => 'no_bazna' === $why ? 'no_bazna' : 'no_date' );
			} elseif ( null === $before ) {
				$state['res'][] = $entry + array( 'list' => $od_danas ? 'od_danas' : 'new', 'code' => '' );
			} else {
				$state['res'][] = $entry + array( 'list' => $this->row_print( $before ) === $this->row_print( $after ) ? 'same' : 'changed', 'code' => '' );
			}
		}
		$state['rows'] = $catalog->batch_rows();
		$catalog->drop_batch();
		$state['next'] = $processed;

		$done = $processed >= $total;
		if ( $done ) {
			$keep = array();
			foreach ( $state['rows'] as $row ) {
				$id = isset( $row['id'] ) ? (string) $row['id'] : '';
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
				$keep[] = $row;
			}
			$state['rows'] = $keep;
			$state['done'] = true;
		}
		if ( ! $this->job_put( $token . '_u', $state ) ) {
			$this->delete_job( $token );
			$this->fail( 'missing', __( 'The import could not keep its progress in the database. Nothing was imported. Upload the file again.', 'cx-sidrena' ) );
		}

		$answer = array(
			'offset'  => $processed,
			'total'   => $total,
			'percent' => $total ? (int) round( ( $processed / $total ) * 100 ) : 100,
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
		}
		wp_send_json_success( $answer );
	}

	private function file_has_services( $token, $job, $code_fields, $amounts ) {
		$parser = CX_Sidrena_Import_Parse::instance();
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
		$catalog = CX_Sidrena_Catalog::instance();
		foreach ( $rows as $row ) {
			if ( isset( $row['id'] ) && (string) $row['id'] === $id ) {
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
		}

		return array(
			'counts'   => $counts,
			'goods'    => (int) $state['goods'],
			'services' => (int) $state['services'],
			'reasons'  => $reasons,
			'bad_date' => $bad,
		);
	}

	public function ajax_list() {
		$this->woo_guard();
		$token = isset( $_POST['token'] ) ? sanitize_key( wp_unslash( $_POST['token'] ) ) : '';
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
		$token = isset( $_POST['token'] ) ? sanitize_key( wp_unslash( $_POST['token'] ) ) : '';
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
		if ( '1' !== $get( 'consent' ) ) {
			$this->fail( 'no_consent', __( 'Tick the confirmation.', 'cx-sidrena' ) );
		}
		$ok = CX_Sidrena_Fill::confirmation(
			array(
				'confirmed_by' => $get( 'confirmed_by' ),
				'confirmed_on' => $get( 'confirmed_on' ),
				'consent'      => self::consent_text( $state['kind'], $state['naziv'] ),
			)
		);
		if ( is_wp_error( $ok ) ) {
			$this->fail( $ok->get_error_code(), $ok->get_error_message() );
		}
		$sum = $this->summary( $state );
		$in  = $sum['counts']['new'] + $sum['counts']['changed'] + $sum['counts']['same'] + $sum['counts']['od_danas'];
		if ( 0 === $in ) {
			$this->fail( 'nothing', __( 'No row in this file can be imported. The reasons are in the table.', 'cx-sidrena' ) );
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
		$raw_before  = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", CX_Sidrena_Catalog::OPTION_KEY ) );
		$clean      = CX_Sidrena_History::with(
			array(
				'type' => $state['kind'],
				'ref'  => (int) $conf,
			),
			static function () use ( $state ) {
				return CX_Sidrena_Catalog::instance()->save( $state['rows'], false );
			}
		);
		$raw_after  = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", CX_Sidrena_Catalog::OPTION_KEY ) );
		if ( $raw_after !== maybe_serialize( $clean ) ) {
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
			}
		}
		if ( 'mjesto' === $state['kind'] && '' !== (string) $state['place_id'] ) {
			$this->keep_history( array( 'id' => $state['place_id'], 'oznaka' => $state['oznaka'] ), $rows_before, $clean );
		}
		$this->delete_job( $token );
		if ( $switched || $raw_before !== $raw_after ) {
			CX_Sidrena_Export::instance()->queue_public_xml();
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
		$out   = array();
		foreach ( (array) $rows as $r ) {
			$u      = get_userdata( (int) $r['user_id'] );
			$on     = preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', (string) $r['confirmed_on'], $m ) ? "{$m[3]}.{$m[2]}.{$m[1]}." : '';
			$target = isset( $kept[ (string) $r['id'] ] ) ? $kept[ (string) $r['id'] ] : null;
			$out[]  = array(
				'import_id'    => (int) $r['id'],
				'kind'         => (string) $r['kind'],
				'target'       => null === $target ? null : array( 'oznaka' => (string) $target['oznaka'], 'naziv' => (string) $target['naziv'] ),
				'at'           => wp_date( 'd.m.Y. H:i', (int) $r['started_at'] ),
				'user'         => $u ? $u->user_login : '',
				'confirmed_by' => (string) $r['confirmed_by'],
				'confirmed_on' => $on,
				'updated'      => (int) $r['updated'],
				'removed'      => null === $target ? 0 : (int) $target['removed'],
				'file'         => (string) $r['file_name'],
				'short'        => substr( (string) $r['file_sha256'], 0, 8 ),
				'sha256'       => (string) $r['file_sha256'],
				'finished'     => ! empty( $r['finished_at'] ),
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
		$files = CX_Sidrena_Feed_Files::instance();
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
		$base = get_temp_dir();
		if ( ! is_string( $base ) || '' === $base ) {
			return '';
		}

		return trailingslashit( $base ) . 'sidrena-cijena-imports';
	}

	public function purge_legacy_upload_imports() {
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return;
		}

		$dir = wp_normalize_path( trailingslashit( $uploads['basedir'] ) . 'cx-sidrena/imports' );
		if ( ! is_dir( $dir ) ) {
			return;
		}

		$files = glob( trailingslashit( $dir ) . '*.json' );
		if ( ! is_array( $files ) ) {
			return;
		}

		foreach ( $files as $file ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
	}

	public function purge_old_jobs() {
		$dir = $this->get_import_dir();
		if ( ! is_dir( $dir ) ) {
			return;
		}

		$files = glob( trailingslashit( $dir ) . '*.json' );
		if ( ! is_array( $files ) ) {
			return;
		}

		$cutoff = time() - HOUR_IN_SECONDS;
		foreach ( $files as $file ) {
			if ( filemtime( $file ) && filemtime( $file ) < $cutoff ) {
				wp_delete_file( $file );
			}
		}
	}
}
