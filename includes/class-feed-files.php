<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Feed_Files {

	const CJENIK_PAGE_SIZE = 200;

	const LEGACY_SEARCH_SCRIPT = "<script>(function(){\nvar root=document.getElementById(\"sidrena-cjenik-dom-7f3a9c\");";

	const COLUMNS_ROBA = array( 'naziv', 'sifra', 'marka', 'neto_kolicina', 'jedinica_mjere', 'maloprodajna_cijena', 'posebni_oblik_prodaje', 'cijena_za_jedinicu_mjere', 'barkod', 'ean_barkod', 'bazna_cijena' );

	const COLUMNS_USLUGA = array( 'naziv', 'maloprodajna_cijena', 'posebni_oblik_prodaje', 'bazna_cijena' );

	const COLUMNS_ADMIN = array( 'id', 'vrsta', 'naziv_posebnog_oblika', 'sidrena_datum' );

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function send_import_template() {
		$date = CX_Sidrena_Catalog::instance()->base_date();
		$date = '' === $date ? '10.09.2026.' : $date;

		$columns = array(
			'naziv'                 => array( 'Primjer proizvoda', 'Primjer usluge (dostava HP do 2 kg)' ),
			'sku'                   => array( 'SKU-001', 'USL-HP-2KG' ),
			'vrsta'                 => array( 'proizvod', 'usluga' ),
			'marka'                 => array( 'Marka', '' ),
			'url'                   => array( '', '' ),
			'cijena_redovna'        => array( '10,00', '4,50' ),
			'cijena_akcijska'       => array( '', '' ),
			'naziv_posebnog_oblika' => array( '', '' ),
			'jedinica_mjere'        => array( 'kg', '' ),
			'cijena_jedinice_mjere' => array( '10,00', '' ),
			'sidrena_cijena'        => array( '10,00', '4,50' ),
			'sidrena_datum'         => array( $date, $date ),
			'barkod'                => array( '3850000000000', '' ),
			'dostupnost'            => array( 'dostupno', 'dostupno' ),
			'poslovnica'            => array( '', '' ),
		);
		$csv = array( $this->csv_line( array_keys( $columns ) ) );
		foreach ( array( 0, 1 ) as $example ) {
			$values = array();
			foreach ( $columns as $pair ) {
				$values[] = $pair[ $example ];
			}
			$csv[] = $this->csv_line( $values );
		}

		$name = 'sidrena-cijena-predlozak.csv';
		$this->headers( 'text/csv; charset=utf-8', $name );
		echo "\xEF\xBB\xBF" . implode( '', $csv );
		exit;
	}

	public function send_csv( $filename, $rows, $public = false ) {
		$this->headers( 'text/csv; charset=utf-8', $filename );

		if ( ! $public ) {
			$amounts = $this->csv_price_keys();
			$columns = array( 'naziv', 'sku', 'cijena_redovna', 'cijena_akcijska', 'sidrena_cijena' );
			$csv     = array( $this->csv_line( $columns ) );
			foreach ( $rows as $row ) {
				$line = array();
				foreach ( $columns as $column ) {
					$line[] = in_array( $column, $amounts, true ) ? $this->csv_amount( $row[ $column ] ) : $row[ $column ];
				}
				$csv[] = $this->csv_line( $line );
			}
			echo "\xEF\xBB\xBF" . implode( '', $csv );
			exit;
		}

		echo $this->build_csv_string( $rows, true );
		exit;
	}

	public function csv_line( $fields ) {
		$line = '';
		$glue = '';
		foreach ( $fields as $value ) {
			$line .= $glue . $this->csv_field( $value );
			$glue  = ';';
		}

		return $line . "\r\n";
	}

	public function csv_field( $field ) {
		$text = $this->csv_neutralize_formula( $field );

		return false === strpbrk( $text, ";\"\n\r" ) ? $text : '"' . str_replace( '"', '""', $text ) . '"';
	}

	public function csv_neutralize_formula( $field ) {
		$text = (string) $field;
		if ( is_int( $field ) || is_float( $field ) || '' === $text ) {
			return $text;
		}

		$lead = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 1, 'UTF-8' ) : substr( $text, 0, 1 );

		return in_array( $lead, array( '=', '+', '-', '@', "\t", "\r" ), true ) ? "'" . $text : $text;
	}

	public function csv_price_keys() {
		return array( 'cijena_redovna', 'cijena_akcijska', 'cijena_jedinice_mjere', 'cijena_za_jedinicu_mjere', 'maloprodajna_cijena', 'sidrena_cijena', 'bazna_cijena', 'neto_kolicina' );
	}

	public function csv_amount( $value ) {
		$amount = (string) $value;

		return 1 === preg_match( '/^-?\d+\.\d+$/', $amount ) ? str_replace( '.', ',', $amount ) : $amount;
	}

	public function build_csv_string( $rows, $admin = false ) {
		$columns = $this->public_column_keys( $rows );
		$csv     = array( $this->csv_line( $admin ? array_merge( $columns, self::COLUMNS_ADMIN ) : $columns ) );
		$amounts = $this->csv_price_keys();

		foreach ( $rows as $row ) {
			$legal = $this->legal_row( $row );
			$mine  = $this->public_column_keys( array(), $this->row_vrsta( $row ) );
			$line  = array();
			foreach ( $columns as $column ) {
				$value  = in_array( $column, $mine, true ) ? $legal[ $column ] : '';
				$line[] = in_array( $column, $amounts, true ) ? $this->csv_amount( $value ) : $value;
			}
			$csv[] = $this->csv_line( $admin ? array_merge( $line, array_values( $this->admin_row( $row ) ) ) : $line );
		}

		return "\xEF\xBB\xBF" . implode( '', $csv );
	}

	public function public_column_keys( $rows, $vrsta = null ) {
		if ( null === $vrsta ) {
			$vrsta = $this->feed_is_services_only( $rows ) ? 'usluga' : 'proizvod';
		}

		return 'usluga' === $vrsta ? self::COLUMNS_USLUGA : self::COLUMNS_ROBA;
	}

	public function legal_row( $row ) {
		$value = static function ( $key ) use ( $row ) {
			return isset( $row[ $key ] ) ? (string) $row[ $key ] : '';
		};
		$codes = $this->row_codes( $row );

		return array(
			'naziv'                    => $value( 'naziv' ),
			'sifra'                    => $value( 'sku' ),
			'marka'                    => $value( 'marka' ),
			'neto_kolicina'            => $value( 'neto_kolicina' ),
			'jedinica_mjere'           => $value( 'jedinica_mjere' ),
			'maloprodajna_cijena'      => $value( 'maloprodajna_cijena' ),
			'posebni_oblik_prodaje'    => 'da' === $value( 'poseban_oblik' ) ? 'DA' : 'NE',
			'cijena_za_jedinicu_mjere' => $value( 'cijena_jedinice_mjere' ),
			'barkod'                   => $codes['barkod'],
			'ean_barkod'               => $codes['ean_barkod'],
			'bazna_cijena'             => $value( 'sidrena_cijena' ),
		);
	}

	public function admin_row( $row ) {
		$out = array();
		foreach ( self::COLUMNS_ADMIN as $key ) {
			$out[ $key ] = 'vrsta' === $key ? $this->row_vrsta( $row ) : ( isset( $row[ $key ] ) ? (string) $row[ $key ] : '' );
		}

		return $out;
	}

	public function row_codes( $row ) {
		if ( isset( $row['ean_barkod'] ) ) {
			return array(
				'barkod'     => isset( $row['barkod'] ) ? trim( (string) $row['barkod'] ) : '',
				'ean_barkod' => trim( (string) $row['ean_barkod'] ),
			);
		}

		return $this->split_barcode( isset( $row['barkod'] ) ? trim( (string) $row['barkod'] ) : '' );
	}

	public function split_barcode( $code ) {
		$code = (string) $code;
		if ( CX_Sidrena_Feed_Rows::is_ean( $code ) ) {
			return array( 'barkod' => '', 'ean_barkod' => $code );
		}

		return array( 'barkod' => $code, 'ean_barkod' => '' );
	}

	public function row_vrsta( $row ) {
		return ( isset( $row['vrsta'] ) && 'usluga' === $row['vrsta'] ) ? 'usluga' : 'proizvod';
	}

	public function feed_is_services_only( $rows ) {
		$services = array() !== $rows;
		foreach ( $rows as $row ) {
			if ( 'usluga' !== $this->row_vrsta( $row ) ) {
				return false;
			}
		}

		return $services;
	}

	public function export_format() {
		return class_exists( 'CX_Sidrena_Settings' ) ? CX_Sidrena_Settings::instance()->export_format() : 'xml';
	}

	public function sanitize_ext( $ext ) {
		return is_string( $ext ) && 'csv' === strtolower( $ext ) ? 'csv' : 'xml';
	}

	public function live_filename( $format = '', $oznaka = '', $vrsta = 'proizvod' ) {
		$ext   = '' === $format ? $this->export_format() : $this->sanitize_ext( $format );
		$place = CX_Sidrena_Settings::instance()->normalize_oznaka( $oznaka );
		$name  = CX_Sidrena_Export::PUBLIC_STEM;
		if ( 'usluga' === $vrsta ) {
			$name .= '_usluge';
		}

		return $name . ( '' === $place ? '' : '-' . $place ) . '.' . $ext;
	}

	public function get_uploads_basedir() {
		$upload = wp_upload_dir( null, false );
		$usable = empty( $upload['error'] ) && ! empty( $upload['basedir'] );

		return $usable ? (string) $upload['basedir'] : '';
	}

	public function get_public_dir() {
		$uploads = $this->get_uploads_basedir();

		return '' === $uploads ? '' : trailingslashit( $uploads ) . 'cx-sidrena';
	}

	public function get_public_path( $format = '', $oznaka = '', $vrsta = 'proizvod' ) {
		$folder = $this->get_public_dir();

		return '' === $folder ? '' : trailingslashit( $folder ) . $this->live_filename( $format, $oznaka, $vrsta );
	}

	public function get_cjenik_html_path( $oznaka = '' ) {
		$folder = $this->get_public_dir();
		if ( '' !== $folder ) {
			$place = CX_Sidrena_Settings::instance()->normalize_oznaka( $oznaka );

			return trailingslashit( $folder ) . ( '' === $place ? 'sidrena-cijena-cjenik.html' : 'sidrena-cijena-cjenik-' . $place . '.html' );
		}

		return '';
	}

	public function get_public_url( $format = '', $oznaka = '', $vrsta = 'proizvod' ) {
		$ext       = '' === $format ? $this->export_format() : $this->sanitize_ext( $format );
		$place     = CX_Sidrena_Settings::instance()->normalize_oznaka( $oznaka );
		$structure = get_option( 'permalink_structure' );
		$services  = 'usluga' === $vrsta;

		if ( is_string( $structure ) && '' !== $structure ) {
			$slug = CX_Sidrena_Export::PUBLIC_STEM . ( $services ? '-usluge' : '' ) . ( '' === $place ? '' : '-' . $place );
			return home_url( '/' . $slug . '.' . $ext );
		}

		$query = array( 'sidrena_cijena_xml' => '1', 'sidrena_cijena_ext' => $ext );
		if ( '' !== $place ) {
			$query['sidrena_cijena_oznaka'] = $place;
		}
		if ( $services ) {
			$query['sidrena_cijena_vrsta'] = 'usluga';
		}

		return add_query_arg( $query, home_url( '/' ) );
	}

	public function get_archive_url() {
		$structure = get_option( 'permalink_structure' );
		$pretty    = is_string( $structure ) && '' !== $structure;

		return $pretty ? home_url( '/' . CX_Sidrena_Export::ARCHIVE_SLUG . '/' ) : add_query_arg( 'sidrena_cijena_arhiva', '1', home_url( '/' ) );
	}

	public function get_cjenik_url( $oznaka = '' ) {
		$place     = CX_Sidrena_Settings::instance()->normalize_oznaka( $oznaka );
		$structure = get_option( 'permalink_structure' );

		if ( is_string( $structure ) && '' !== $structure ) {
			return home_url( '/' . CX_Sidrena_Export::CJENIK_SLUG . '/' . ( '' === $place ? '' : $place . '/' ) );
		}

		$query = array( 'sidrena_cijena_cjenik' => '1' );
		if ( '' !== $place ) {
			$query['sidrena_cijena_oznaka'] = $place;
		}

		return add_query_arg( $query, home_url( '/' ) );
	}

	public function get_archive_file_url( $name_or_date, $ext = 'xml' ) {
		$file = CX_Sidrena_Archive::instance()->sanitize_archive_name( $name_or_date );
		if ( '' === $file ) {
			$day    = CX_Sidrena_Archive::instance()->sanitize_archive_date( $name_or_date );
			$format = $this->sanitize_ext( $ext );
			$file   = '' === $day ? '' : CX_Sidrena_Export::PUBLIC_STEM . '_' . $day . '.' . $format;
		}

		if ( '' === $file ) {
			$url = $this->get_archive_url();
		} else {
			$structure = get_option( 'permalink_structure' );
			$pretty    = is_string( $structure ) && '' !== $structure && CX_Sidrena_Archive::instance()->archive_name_allows_pretty_path( $file );
			$url       = $pretty ? home_url( '/' . CX_Sidrena_Export::ARCHIVE_SLUG . '/' . rawurlencode( $file ) ) : add_query_arg( array( 'sidrena_cijena_arhiva_name' => $file ), home_url( '/' ) );
		}

		return $url;
	}

	public function send_xml( $filename, $rows, $missing_only, $public = false ) {
		$root = $missing_only ? 'nedostaje' : 'cjenik';
		$this->headers( 'application/xml; charset=utf-8', $filename );
		echo $this->build_xml_string( $rows, $root, $public, 0, $public );
		exit;
	}

	public function build_xml_string( $rows, $root, $public_fields = false, $timestamp = 0, $admin = false ) {
		$tag = preg_replace( '/[^a-z0-9_\-]/i', '', $root );
		$tag = '' === $tag ? 'cjenik' : $tag;
		$xml = sprintf(
			"<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<%s generated=\"%s\" count=\"%s\" shop=\"%s\">\n",
			$tag,
			$this->xml_value( CX_Sidrena_Archive::legal_date( 'c', $timestamp > 0 ? (int) $timestamp : null ) ),
			$this->xml_value( (string) count( $rows ) ),
			$this->xml_value( home_url( '/' ) )
		);

		foreach ( $rows as $row ) {
			$element = $public_fields ? $this->row_vrsta( $row ) : 'proizvod';
			$exact   = ! empty( $row['tekst'] );
			$legal   = $public_fields ? $this->legal_row( $row ) : null;
			$fields  = array();
			if ( null === $legal ) {
				$fields[] = array( 'naziv', $this->xml_text( $row['naziv'], $exact ) );
				$fields[] = array( 'sku', $this->xml_text( $row['sku'], $exact ) );
				foreach ( array( 'cijena_redovna', 'cijena_akcijska', 'sidrena_cijena' ) as $key ) {
					$fields[] = array( $key, $this->xml_value( $row[ $key ] ) );
				}
			} else {
				foreach ( $this->public_column_keys( array(), $element ) as $key ) {
					$fields[] = array( $key, $this->xml_text( $legal[ $key ], $exact ) );
				}
				if ( $admin ) {
					foreach ( $this->admin_row( $row ) as $key => $value ) {
						$fields[] = array( $key, $this->xml_text( $value, $exact ) );
					}
				}
			}

			$xml .= "\t<" . $element . ">\n";
			foreach ( $fields as $field ) {
				$xml .= "\t\t<" . $field[0] . '>' . $field[1] . '</' . $field[0] . ">\n";
			}
			$xml .= "\t</" . $element . ">\n";
		}

		return $xml . '</' . $tag . '>';
	}

	public function write_feed_file( $rows, $oznaka = '', $outlet = null ) {
		$shown  = array_values(
			array_filter(
				$rows,
				static function ( $row ) {
					return ! isset( $row['objava'] ) || 'ne' !== $row['objava'];
				}
			)
		);
		$ext    = $this->export_format();
		$now    = time();
		$folder = $this->get_public_dir();
		if ( '' === $folder ) {
			return new WP_Error( 'sidrena_xml_uploads', __( 'The uploads folder can\'t be reached.', 'cx-sidrena' ) );
		}
		if ( ! wp_mkdir_p( $folder ) ) {
			return new WP_Error( 'sidrena_xml_mkdir', __( 'The folder for the public price list could not be made on this server.', 'cx-sidrena' ) );
		}
		$this->ensure_dir_index( $folder );

		if ( '' === (string) $oznaka ) {
			$outlet = CX_Sidrena_Archive::ALL_PLACES === $outlet ? $outlet : null;
		} elseif ( ! is_array( $outlet ) ) {
			$found = CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $oznaka );
			if ( ! is_array( $found ) ) {
				return new WP_Error( 'sidrena_poslovnica_missing', __( 'The place of sale has no published price list.', 'cx-sidrena' ) );
			}
			$outlet = $found;
		}
		$kinds = $this->rows_by_vrsta( $shown );
		$main  = array() !== $kinds['proizvod'] || array() === $kinds['usluga'] ? 'proizvod' : 'usluga';
		$arch  = CX_Sidrena_Archive::instance();
		$seq   = $arch->next_pohrana( $arch->oznaka_of( $outlet ), $outlet );
		$code  = is_array( $outlet ) && isset( $outlet['oznaka'] ) ? (string) $outlet['oznaka'] : '';
		$vrste = array();

		foreach ( array( 'proizvod', 'usluga' ) as $vrsta ) {
			if ( array() === $kinds[ $vrsta ] && $vrsta !== $main ) {
				if ( 'usluga' === $vrsta ) {
					$this->drop_live( $this->get_public_path( $ext, $code, $vrsta ) );
				}
				continue;
			}
			$body      = 'csv' === $ext ? $this->build_csv_string( $kinds[ $vrsta ] ) : $this->build_xml_string( $kinds[ $vrsta ], 'cjenik', true, $now );
			$published = $arch->publish( $body, $ext, $outlet, $now, $vrsta, $seq );
			if ( is_wp_error( $published ) ) {
				return $published;
			}
			$vrste[ $vrsta ] = $published + array( 'count' => count( $kinds[ $vrsta ] ) );
		}
		if ( 'usluga' === $main && ! $this->copy_atomic( $this->get_public_path( $ext, $code, 'usluga' ), $this->get_public_path( $ext, $code ) ) ) {
			return new WP_Error( 'sidrena_xml_write', __( 'Saving the public price list file failed.', 'cx-sidrena' ) );
		}

		$page = $this->write_cjenik_html( $shown, $oznaka );
		if ( is_wp_error( $page ) ) {
			return $page;
		}

		$first = $vrste[ $main ];
		$new   = false;
		$bytes = 0;
		$top   = 0;
		foreach ( $vrste as $one ) {
			$new    = $new || $one['new'];
			$bytes += (int) $one['bytes'];
			$top    = max( $top, (int) $one['published'] );
		}

		return array(
			'generated' => $first['generated'],
			'published' => $top,
			'count'     => count( $shown ),
			'bytes'     => $bytes,
			'format'    => $ext,
			'filename'  => $first['filename'],
			'pohrana'   => $first['pohrana'],
			'new'       => $new,
			'main'      => $main,
			'vrste'     => $vrste,
		);
	}

	public function rows_by_vrsta( $rows ) {
		$out = array( 'proizvod' => array(), 'usluga' => array() );
		foreach ( $rows as $row ) {
			$out[ $this->row_vrsta( $row ) ][] = $row;
		}

		return $out;
	}

	private function drop_live( $path ) {
		if ( '' !== $path && is_file( $path ) ) {
			wp_delete_file( $path );
		}
	}

	public function write_atomic( $path, $body ) {
		$tmp = $this->temp_path( $path );
		$put = @file_put_contents( $tmp, $body );
		if ( false === $put || strlen( $body ) !== $put ) {
			$this->drop_temp( $tmp );
			return false;
		}

		return $this->replace_with( $tmp, $path ) ? $put : false;
	}

	public function copy_atomic( $source, $path ) {
		$tmp = $this->temp_path( $path );
		if ( ! @copy( $source, $tmp ) ) {
			$this->drop_temp( $tmp );
			return false;
		}

		return $this->replace_with( $tmp, $path );
	}

	private function temp_path( $path ) {
		return dirname( $path ) . '/.' . basename( $path ) . '.tmp-' . wp_generate_password( 12, false );
	}

	private function replace_with( $tmp, $path ) {
		$done = false;
		try {
			do_action( 'cx_sidrena_feed_tmp_written', $tmp, $path );
			$done = @rename( $tmp, $path );
			if ( ! $done ) {
				$done = @copy( $tmp, $path );
			}
		} finally {
			$this->drop_temp( $tmp );
		}

		return $done;
	}

	private function drop_temp( $tmp ) {
		if ( file_exists( $tmp ) ) {
			wp_delete_file( $tmp );
		}
	}

	public function remove_other_format_live( $format ) {
		$folder = $this->get_public_dir();
		if ( '' === $folder || ! is_dir( $folder ) ) {
			return 0;
		}

		$other   = 'csv' === $this->sanitize_ext( $format ) ? 'xml' : 'csv';
		$stem    = CX_Sidrena_Export::PUBLIC_STEM;
		$live    = cx_sidrena_dir_list( trailingslashit( $folder ), array( $stem . '.' . $other, $stem . '-*.' . $other, $stem . '_usluge*.' . $other ) );
		$removed = 0;
		foreach ( $live as $file ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
				$removed += file_exists( $file ) ? 0 : 1;
			}
		}

		return $removed;
	}

	public function ensure_dir_index( $dir ) {
		$file = trailingslashit( $dir ) . 'index.php';
		if ( is_dir( $dir ) && ! file_exists( $file ) ) {
			@file_put_contents( $file, "<?php\n// Silence.\n" );
		}
	}

	public function remove_live_files() {
		$folder = $this->get_public_dir();
		if ( '' === $folder || ! is_dir( $folder ) ) {
			return 0;
		}

		$removed = 0;
		foreach ( cx_sidrena_dir_list( trailingslashit( $folder ), array( CX_Sidrena_Export::PUBLIC_STEM . '*' ) ) as $file ) {
			if ( is_file( $file ) && preg_match( '/\.(xml|csv|html)$/', $file ) ) {
				wp_delete_file( $file );
				$removed += file_exists( $file ) ? 0 : 1;
			}
		}

		return $removed;
	}

	public function remove_other_places_live( $codes, $pages = array() ) {
		$folder = $this->get_public_dir();
		if ( '' === $folder || ! is_dir( $folder ) ) {
			return 0;
		}

		$keep    = array_fill_keys( array_map( 'strval', (array) $codes ), true );
		$html    = array_fill_keys( array_map( 'strval', (array) $pages ), true );
		$stem    = preg_quote( CX_Sidrena_Export::PUBLIC_STEM, '/' );
		$removed = 0;
		foreach ( cx_sidrena_dir_list( trailingslashit( $folder ), array( CX_Sidrena_Export::PUBLIC_STEM . '*' ) ) as $path ) {
			$name    = basename( $path );
			$is_html = (bool) preg_match( '/^' . $stem . '-cjenik-([A-Za-z0-9-]+)\.html$/D', $name, $m );
			if ( ! is_file( $path )
				|| ! ( $is_html
					|| preg_match( '/^' . $stem . '_usluge-([A-Za-z0-9-]+)\.(?:xml|csv)$/D', $name, $m )
					|| preg_match( '/^' . $stem . '-([A-Za-z0-9-]+)\.(?:xml|csv)$/D', $name, $m ) )
				|| isset( $keep[ $m[1] ] ) || ( $is_html && isset( $html[ $m[1] ] ) ) ) {
				continue;
			}
			wp_delete_file( $path );
			$removed += file_exists( $path ) ? 0 : 1;
		}

		return $removed;
	}

	public function write_cjenik_html( $rows, $oznaka = '' ) {
		$folder = $this->get_public_dir();
		if ( '' === $folder ) {
			return new WP_Error( 'sidrena_xml_uploads', __( 'The uploads folder can\'t be reached.', 'cx-sidrena' ) );
		}
		if ( ! wp_mkdir_p( $folder ) ) {
			return new WP_Error( 'sidrena_xml_mkdir', __( 'The folder for the public price list could not be made on this server.', 'cx-sidrena' ) );
		}

		$target = $this->get_cjenik_html_path( $oznaka );
		$tables = CX_Sidrena_Plugin::in_shop_locale(
			function () use ( $rows, $oznaka ) {
				return $this->build_cjenik_embed_html( $rows, CX_Sidrena_Export::CJENIK_DOM_TOKEN, $oznaka );
			}
		);

		if ( false === $this->write_atomic( $target, '<!-- sidrena-count:' . count( $rows ) . " -->\n" . $tables ) ) {
			return new WP_Error( 'sidrena_cjenik_write', __( 'Saving the price list page failed.', 'cx-sidrena' ) );
		}

		return true;
	}

	public function build_cjenik_embed_html( $rows, $dom_id, $oznaka = '' ) {
		$agreed  = CX_Sidrena_Upit::instance()->for_oznaka( $oznaka );
		$no_rows = array() === $rows;
		$open    = sprintf( '<div class="sidrena-cjenik" id="%s">', esc_attr( $dom_id ) );
		if ( $no_rows && array() === $agreed ) {
			return $open . '<p class="empty">' . esc_html__( 'There is nothing in this price list.', 'cx-sidrena' ) . '</p></div>';
		}

		$pieces = array(
			$open,
			'<div class="cjenik-toolbar"><label class="cjenik-search"><span class="screen-reader-text">' . esc_html__( 'Search price list', 'cx-sidrena' ) . '</span>',
			'<input type="search" class="cjenik-filter" placeholder="' . esc_attr__( 'Find by name, SKU, brand or barcode…', 'cx-sidrena' ) . '" /></label></div>',
		);
		if ( $no_rows ) {
			$pieces[] = $this->build_upit_section( $agreed );
			$pieces[] = '<p class="cjenik-empty-filter" hidden>' . esc_html__( 'Nothing in the price list matches your search.', 'cx-sidrena' ) . '</p></div>';

			return implode( '', $pieces );
		}

		$kinds = $this->rows_by_vrsta( $rows );
		$both  = array() !== $kinds['proizvod'] && array() !== $kinds['usluga'];
		if ( array() !== $kinds['proizvod'] ) {
			$pieces[] = $this->cjenik_table_html( $kinds['proizvod'], $this->cjenik_visible_columns( $kinds['proizvod'] ), 'cjenik-table' );
			$pieces[] = $this->cjenik_pager_html( $both ? __( 'Goods pages', 'cx-sidrena' ) : __( 'Price list pages', 'cx-sidrena' ) );
		}
		if ( array() !== $kinds['usluga'] ) {
			if ( $both ) {
				$pieces[] = '<h2 class="cjenik-usluge-title">' . esc_html__( 'Services', 'cx-sidrena' ) . '</h2>';
			}
			$pieces[] = $this->cjenik_table_html( $kinds['usluga'], $this->cjenik_service_columns( $kinds['usluga'] ), 'cjenik-table cjenik-table--usluge' );
			$pieces[] = $this->cjenik_pager_html( $both ? __( 'Services pages', 'cx-sidrena' ) : __( 'Price list pages', 'cx-sidrena' ) );
		}
		$pieces[] = $this->build_upit_section( $agreed );
		$pieces[] = '<p class="cjenik-empty-filter" hidden>' . esc_html__( 'Nothing in the price list matches your search.', 'cx-sidrena' ) . '</p></div>';

		return implode( '', $pieces );
	}

	private function cjenik_pager_html( $label ) {
		return '<nav class="cjenik-pager" data-page-size="' . (int) self::CJENIK_PAGE_SIZE . '" hidden aria-label="' . esc_attr( $label ) . '"></nav>';
	}

	const CJENIK_MAY_BE_EMPTY = array(
		'sku'                   => true,
		'marka'                 => true,
		'neto_kolicina'         => true,
		'jedinica_mjere'        => true,
		'cijena_jedinice_mjere' => true,
		'barkod'                => true,
		'ean_barkod'            => true,
	);

	private function cjenik_table_html( $rows, $columns, $class ) {
		$amounts    = CX_Sidrena_Catalog::instance();
		$with_stock = isset( $columns['dostupnost'] );
		$classes    = esc_attr( $class );
		$mb         = function_exists( 'mb_strtolower' );

		$head = '';
		foreach ( $columns as $key => $column ) {
			$head .= sprintf( '<th class="cjenik-col-%s">%s</th>', esc_attr( $key ), esc_html( $column['label'] ) );
		}

		$body  = '';
		$count = 0;
		foreach ( $rows as $row ) {
			$v                          = array(
				'naziv' => isset( $row['naziv'] ) ? (string) $row['naziv'] : '',
				'sku'   => isset( $row['sku'] ) ? (string) $row['sku'] : '',
				'marka' => isset( $row['marka'] ) ? trim( (string) $row['marka'] ) : '',
				'url'   => isset( $row['url'] ) ? (string) $row['url'] : '',
			);
			$v                         += $this->row_codes( $row );
			$v['jedinica_mjere']        = isset( $row['jedinica_mjere'] ) ? trim( (string) $row['jedinica_mjere'] ) : '';
			$v['vrsta']                 = ( isset( $row['vrsta'] ) && 'usluga' === $row['vrsta'] ) ? __( 'Service', 'cx-sidrena' ) : __( 'Product', 'cx-sidrena' );
			$v['sidrena_datum']         = isset( $row['sidrena_datum'] ) ? trim( (string) $row['sidrena_datum'] ) : '';
			$v['dostupnost']            = ( isset( $row['dostupnost'] ) && 'nedostupno' === $row['dostupnost'] ) ? 'nedostupno' : 'dostupno';
			$v['stock']                 = 'nedostupno' === $v['dostupnost'] ? __( 'Out of stock', 'cx-sidrena' ) : __( 'In stock', 'cx-sidrena' );
			$v['neto_kolicina']         = isset( $row['neto_kolicina'] ) ? trim( (string) $row['neto_kolicina'] ) : '';
			if ( '' !== $v['neto_kolicina'] ) {
				$v['neto_kolicina'] = str_replace( '.', ',', trim( (string) $row['neto_kolicina'] ) );
			}
			$v['maloprodajna_cijena']   = $amounts->format_amount( isset( $row['maloprodajna_cijena'] ) ? $row['maloprodajna_cijena'] : '' );
			$v['poseban_oblik']         = ( isset( $row['poseban_oblik'] ) && 'da' === $row['poseban_oblik'] ) ? __( 'Yes', 'cx-sidrena' ) : __( 'No', 'cx-sidrena' );
			$v['cijena_jedinice_mjere'] = $amounts->format_amount( isset( $row['cijena_jedinice_mjere'] ) ? $row['cijena_jedinice_mjere'] : '' );
			$v['sidrena_cijena']        = $amounts->format_amount( isset( $row['sidrena_cijena'] ) ? $row['sidrena_cijena'] : '' );

			$words = array( $v['naziv'], $v['sku'], $v['marka'], trim( $v['barkod'] . ' ' . $v['ean_barkod'] ), $v['jedinica_mjere'], $v['vrsta'] );
			if ( $with_stock ) {
				$words[] = $v['stock'];
			}
			$search = $mb ? mb_strtolower( implode( ' ', $words ), 'UTF-8' ) : strtolower( implode( ' ', $words ) );
			$exact  = ! empty( $row['tekst'] );
			$cells  = $this->cjenik_row_cells( $v, $exact );

			$tds = '';
			foreach ( $columns as $key => $column ) {
				$empty = isset( self::CJENIK_MAY_BE_EMPTY[ $key ] ) && in_array( $cells[ $key ], array( '', '-' ), true ) ? ' cjenik-cell-empty' : '';
				$tds  .= sprintf( '<td data-label="%s" class="cjenik-col-%s%s">%s</td>', esc_attr( $column['label'] ), esc_attr( $key ), $empty, $cells[ $key ] );
			}
			$body .= sprintf(
				'<tr data-search="%s"%s>%s</tr>',
				$exact ? $this->text_html( $search, true ) : esc_attr( $search ),
				$count++ >= self::CJENIK_PAGE_SIZE ? ' hidden' : '',
				$tds
			);
		}

		return sprintf( '<div class="cjenik-table-wrap"><table class="%s"><thead><tr>%s</tr></thead><tbody>%s</tbody></table></div>', $classes, $head, $body );
	}

	private function cjenik_row_cells( $row, $exact ) {
		$or_dash = static function ( $value ) {
			return '' !== $value ? $value : '-';
		};
		$name    = $this->text_html( $row['naziv'], $exact );

		return array(
			'naziv'                 => '' === $row['url'] ? $name : sprintf( '<a href="%s">%s</a>', esc_url( $row['url'] ), $name ),
			'sku'                   => $this->text_html( $row['sku'], $exact ),
			'marka'                 => $this->text_html( $or_dash( $row['marka'] ), $exact ),
			'neto_kolicina'         => esc_html( $or_dash( $row['neto_kolicina'] ) ),
			'jedinica_mjere'        => $this->text_html( $or_dash( $row['jedinica_mjere'] ), $exact ),
			'maloprodajna_cijena'   => esc_html( $row['maloprodajna_cijena'] ),
			'poseban_oblik'         => esc_html( $row['poseban_oblik'] ),
			'cijena_jedinice_mjere' => esc_html( $row['cijena_jedinice_mjere'] ),
			'barkod'                => $this->text_html( $or_dash( $row['barkod'] ), $exact ),
			'ean_barkod'            => $this->text_html( $or_dash( $row['ean_barkod'] ), $exact ),
			'sidrena_cijena'        => esc_html( $row['sidrena_cijena'] ),
			'sidrena_datum'         => esc_html( $or_dash( $row['sidrena_datum'] ) ),
			'dostupnost'            => sprintf( '<span class="cjenik-stock is-%s">%s</span>', esc_attr( $row['dostupnost'] ), esc_html( $row['stock'] ) ),
		);
	}

	public function cjenik_service_columns( $rows ) {
		$all = $this->cjenik_visible_columns( $rows );
		$out = array();
		foreach ( array( 'naziv', 'maloprodajna_cijena', 'poseban_oblik', 'sidrena_cijena', 'sidrena_datum' ) as $key ) {
			if ( isset( $all[ $key ] ) ) {
				$out[ $key ] = $all[ $key ];
			}
		}

		return $out;
	}

	private function build_upit_section( $agreed ) {
		$section = '';
		if ( array() !== $agreed ) {
			$goods = 0;
			foreach ( $agreed as $row ) {
				if ( 'proizvod' === CX_Sidrena_Upit::row_vrsta( $row ) ) {
					++$goods;
				}
			}
			list( $title, $note ) = 0 === $goods
				? array(
					__( 'Services with price by agreement', 'cx-sidrena' ),
					__( 'The price of these services is set case by case, so they are not in the price list. You will get the price on request.', 'cx-sidrena' ),
				)
				: array(
					__( 'Price by agreement', 'cx-sidrena' ),
					__( 'What is listed below is not in the price list, because its price is set case by case. You will get the price on request.', 'cx-sidrena' ),
				);
			$name     = __( 'Name', 'cx-sidrena' );
			$criteria = __( 'Criteria', 'cx-sidrena' );
			$mb       = function_exists( 'mb_strtolower' );

			$body = '';
			foreach ( $agreed as $row ) {
				$what  = isset( $row['naziv'] ) ? (string) $row['naziv'] : '';
				$terms = isset( $row['kriteriji'] ) ? (string) $row['kriteriji'] : '';
				$find  = $mb ? mb_strtolower( $what . ' ' . $terms, 'UTF-8' ) : strtolower( $what . ' ' . $terms );
				$exact = ! empty( $row['tekst'] );
				$body .= sprintf(
					'<tr data-search="%s"><td data-label="%s">%s</td><td data-label="%s">%s</td></tr>',
					$exact ? $this->text_html( $find, true ) : esc_attr( $find ),
					esc_attr( $name ),
					$this->text_html( $what, $exact ),
					esc_attr( $criteria ),
					$this->text_html( $terms, $exact )
				);
			}

			$section = sprintf(
				'<h2 class="cjenik-upit-title">%s</h2><p class="cjenik-upit-note">%s</p><div class="cjenik-table-wrap"><table class="cjenik-upit"><thead><tr><th>%s</th><th>%s</th></tr></thead><tbody>%s</tbody></table></div>',
				esc_html( $title ),
				esc_html( $note ),
				esc_html( $name ),
				esc_html( $criteria ),
				$body
			);
		}

		return $section;
	}

	public function cjenik_visible_columns( $rows ) {
		$labels = array(
			'naziv'                 => __( 'Name', 'cx-sidrena' ),
			'sku'                   => __( 'SKU', 'cx-sidrena' ),
			'marka'                 => __( 'Brand', 'cx-sidrena' ),
			'neto_kolicina'         => __( 'Net quantity', 'cx-sidrena' ),
			'jedinica_mjere'        => __( 'Unit of measure', 'cx-sidrena' ),
			'maloprodajna_cijena'   => __( 'Retail price', 'cx-sidrena' ),
			'poseban_oblik'         => __( 'Special form of sale', 'cx-sidrena' ),
			'cijena_jedinice_mjere' => __( 'Unit price', 'cx-sidrena' ),
			'barkod'                => __( 'Barcode', 'cx-sidrena' ),
			'ean_barkod'            => __( 'EAN barcode', 'cx-sidrena' ),
			'sidrena_cijena'        => __( 'Bazna cijena', 'cx-sidrena' ),
			'sidrena_datum'         => __( 'Date of bazna cijena', 'cx-sidrena' ),
			'dostupnost'            => __( 'Availability', 'cx-sidrena' ),
		);
		$always = array( 'naziv', 'maloprodajna_cijena', 'poseban_oblik', 'sidrena_cijena' );

		$has_value = array();
		foreach ( $rows as $row ) {
			$values = array_merge( $row, $this->row_codes( $row ) );
			foreach ( array_diff_key( $labels, $has_value ) as $key => $label ) {
				$value = isset( $values[ $key ] ) ? trim( (string) $values[ $key ] ) : '';
				if ( ! in_array( $value, array( '', '-' ), true ) ) {
					$has_value[ $key ] = true;
				}
			}
		}

		if ( ! CX_Sidrena_Settings::instance()->feed_has_dostupnost() ) {
			unset( $has_value['dostupnost'] );
		}

		$shown = array();
		foreach ( $labels as $key => $label ) {
			if ( isset( $has_value[ $key ] ) || in_array( $key, $always, true ) ) {
				$shown[ $key ] = array( 'label' => $label );
			}
		}

		return $shown;
	}

	public function read_cjenik_snapshot( $oznaka ) {
		$file = $this->get_cjenik_html_path( $oznaka );
		$body = ( '' !== $file && is_readable( $file ) ) ? file_get_contents( $file ) : false;
		if ( ! is_string( $body ) || '' === $body ) {
			return null;
		}

		$body  = self::without_legacy_search_script( $body );
		$count = preg_match( '/<!-- sidrena-count:(\d+) -->/', $body, $found ) ? (int) $found[1] : 0;

		return array(
			'html'  => $body,
			'count' => $count,
		);
	}

	private static function without_legacy_search_script( $html ) {
		$start = strpos( $html, self::LEGACY_SEARCH_SCRIPT );
		while ( false !== $start ) {
			$end = strpos( $html, '</script>', $start );
			if ( false === $end ) {
				break;
			}
			$html  = substr( $html, 0, $start ) . substr( $html, $end + strlen( '</script>' ) );
			$start = strpos( $html, self::LEGACY_SEARCH_SCRIPT, $start );
		}

		return $html;
	}

	public function cjenik_snapshot_embed( $oznaka, $dom_id ) {
		if ( CX_Sidrena_Settings::instance()->is_b2b_only() ) {
			return '';
		}

		$place = CX_Sidrena_Feed_Routes::instance()->served_oznaka( CX_Sidrena_Settings::instance()->normalize_oznaka( $oznaka ) );
		if ( '' !== $place && ! is_array( CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $place ) ) ) {
			CX_Sidrena_Page_Cache::shortcode_shown( false );
			return '<div class="sidrena-cjenik"><p class="empty">' . esc_html__( 'There is nothing in this price list.', 'cx-sidrena' ) . '</p></div>';
		}

		$saved = $this->read_cjenik_snapshot( $place );
		CX_Sidrena_Page_Cache::shortcode_shown( null === $saved );
		if ( null !== $saved ) {
			return str_replace( CX_Sidrena_Export::CJENIK_DOM_TOKEN, $dom_id, $saved['html'] );
		}

		if ( CX_Sidrena_Export::instance()->awaiting_bazna() || CX_Sidrena_Export::instance()->waiting_for_legal_id() ) {
			return '<p class="sidrena-cjenik-pending">' . esc_html( CX_Sidrena_Export::not_published_message() ) . '</p>';
		}

		CX_Sidrena_Feed_Routes::instance()->schedule_public_rebuild();

		return '<p class="sidrena-cjenik-pending">' . esc_html__( 'The price list is being prepared. Check back in a few minutes.', 'cx-sidrena' ) . '</p>';
	}

	public function get_cjenik_embed_html( $oznaka = '', $rows = null ) {
		static $instance = 0;

		$id = 'sidrena-cjenik-' . ( ++$instance );

		return is_array( $rows )
			? $this->build_cjenik_embed_html( $rows, $id, $oznaka )
			: $this->cjenik_snapshot_embed( $oznaka, $id );
	}

	public function xml_value( $value ) {
		return esc_xml( (string) $value );
	}

	public function xml_text( $value, $exact ) {
		return $exact ? htmlspecialchars( wp_check_invalid_utf8( (string) $value ), ENT_QUOTES | ENT_XML1, 'UTF-8', true ) : $this->xml_value( $value );
	}

	public function text_html( $value, $exact ) {
		return $exact ? htmlspecialchars( wp_check_invalid_utf8( (string) $value ), ENT_QUOTES, 'UTF-8', true ) : esc_html( (string) $value );
	}

	public function headers( $content_type, $filename ) {
		$wp_nocache = function_exists( 'nocache_headers' );
		if ( $wp_nocache ) {
			nocache_headers();
		}
		CX_Sidrena_Page_Cache::raw_response();

		$lines = array(
			'Content-Type: ' . $content_type,
			'Content-Disposition: attachment; filename="' . $filename . '"',
			'Pragma: no-cache',
			'Expires: 0',
		);
		foreach ( $lines as $line ) {
			header( $line );
		}
	}

	public static function ascii_filename( $filename ) {
		$name = function_exists( 'remove_accents' ) ? remove_accents( (string) $filename ) : (string) $filename;
		$name = (string) preg_replace( '/[^\x20-\x7E]/', '_', $name );

		return str_replace( array( '"', '\\' ), '', $name );
	}

	public function send_public_file( $path, $filename, $ext ) {
		$this->public_file_headers( $filename, $ext );
		header( 'Cache-Control: public, max-age=300' );

		readfile( $path );
		exit;
	}

	public function send_live_body( $body, $filename, $ext ) {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		$this->public_file_headers( $filename, $ext );
		header( 'X-LiteSpeed-Cache-Control: no-cache' );

		echo $body;
		exit;
	}

	private function public_file_headers( $filename, $ext ) {
		$wp_nocache = function_exists( 'nocache_headers' );
		if ( $wp_nocache ) {
			nocache_headers();
		}
		CX_Sidrena_Page_Cache::raw_response();

		$type = 'csv' === $this->sanitize_ext( $ext ) ? 'text/csv' : 'application/xml';
		header( 'Content-Type: ' . $type . '; charset=utf-8' );
		header( 'Content-Disposition: inline; filename="' . self::ascii_filename( $filename ) . '"; filename*=UTF-8\'\'' . rawurlencode( $filename ) );
		header( 'X-Robots-Tag: noindex, follow' );
	}
}
