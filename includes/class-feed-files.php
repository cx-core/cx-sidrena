<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Feed_Files {

	const CJENIK_PAGE_SIZE = 200;

	const COLUMNS_ROBA = array( 'naziv', 'sifra', 'marka', 'neto_kolicina', 'jedinica_mjere', 'maloprodajna_cijena', 'poseban_oblik', 'cijena_jedinice_mjere', 'barkod', 'ean_barkod', 'bazna_cijena' );

	const COLUMNS_USLUGA = array( 'naziv', 'maloprodajna_cijena', 'poseban_oblik', 'bazna_cijena' );

	const COLUMNS_ADMIN = array( 'id', 'vrsta', 'naziv_posebnog_oblika', 'sidrena_datum' );

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function send_import_template() {
		$date = CX_Sidrena_Catalog::instance()->normalize_date( (string) CX_Sidrena_Settings::instance()->get( 'default_date' ) );
		if ( '' === $date ) {
			$date = '10.09.2026.';
		}

		$keys = array( 'naziv', 'sku', 'vrsta', 'marka', 'url', 'cijena_redovna', 'cijena_akcijska', 'naziv_posebnog_oblika', 'jedinica_mjere', 'cijena_jedinice_mjere', 'sidrena_cijena', 'sidrena_datum', 'barkod', 'dostupnost', 'poslovnica' );
		$lines   = array();
		$lines[] = $this->csv_line( $keys );
		$lines[] = $this->csv_line(
			array(
				'Primjer proizvoda',
				'SKU-001',
				'proizvod',
				'Marka',
				'',
				'10,00',
				'',
				'',
				'kg',
				'10,00',
				'10,00',
				$date,
				'3850000000000',
				'dostupno',
				'',
			)
		);
		$lines[] = $this->csv_line(
			array(
				'Primjer usluge (dostava HP do 2 kg)',
				'USL-HP-2KG',
				'usluga',
				'',
				'',
				'4,50',
				'',
				'',
				'',
				'',
				'4,50',
				$date,
				'',
				'dostupno',
				'',
			)
		);

		$this->headers( 'text/csv; charset=utf-8', 'sidrena-cijena-predlozak.csv' );
		echo chr( 0xEF ) . chr( 0xBB ) . chr( 0xBF ) . implode( '', $lines );
		exit;
	}

	public function send_csv( $filename, $rows, $public = false ) {
		$this->headers( 'text/csv; charset=utf-8', $filename );

		if ( $public ) {
			echo $this->build_csv_string( $rows, true );
			exit;
		}

		$lines   = array();
		$lines[] = $this->csv_line( array( 'naziv', 'sku', 'cijena_redovna', 'cijena_akcijska', 'sidrena_cijena' ) );

		foreach ( $rows as $row ) {
			$lines[] = $this->csv_line(
				array(
					$row['naziv'],
					$row['sku'],
					$this->csv_amount( $row['cijena_redovna'] ),
					$this->csv_amount( $row['cijena_akcijska'] ),
					$this->csv_amount( $row['sidrena_cijena'] ),
				)
			);
		}

		echo chr( 0xEF ) . chr( 0xBB ) . chr( 0xBF ) . implode( '', $lines );
		exit;
	}

	public function csv_line( $fields ) {
		$escaped = array();

		foreach ( $fields as $field ) {
			$escaped[] = $this->csv_field( $field );
		}

		return implode( ';', $escaped ) . "\r\n";
	}

	public function csv_field( $field ) {
		$field = $this->csv_neutralize_formula( $field );

		if ( false !== strpbrk( $field, ";\"\n\r" ) ) {
			$field = '"' . str_replace( '"', '""', $field ) . '"';
		}

		return $field;
	}

	public function csv_neutralize_formula( $field ) {
		if ( is_int( $field ) || is_float( $field ) ) {
			return (string) $field;
		}

		$field = (string) $field;
		if ( '' === $field ) {
			return $field;
		}

		$triggers = array( '=', '+', '-', '@', chr( 0x09 ), chr( 0x0D ) );
		$first    = function_exists( 'mb_substr' ) ? mb_substr( $field, 0, 1, 'UTF-8' ) : substr( $field, 0, 1 );

		if ( in_array( $first, $triggers, true ) ) {
			return "'" . $field;
		}

		return $field;
	}

	public function csv_price_keys() {
		return array( 'cijena_redovna', 'cijena_akcijska', 'cijena_jedinice_mjere', 'maloprodajna_cijena', 'sidrena_cijena', 'bazna_cijena', 'neto_kolicina' );
	}

	public function csv_amount( $value ) {
		$value = (string) $value;
		if ( preg_match( '/^-?\d+\.\d+$/', $value ) ) {
			return str_replace( '.', ',', $value );
		}

		return $value;
	}

	public function build_csv_string( $rows, $admin = false ) {
		$keys  = $this->public_column_keys( $rows );
		$lines = array();
		$lines[] = $this->csv_line( $admin ? array_merge( $keys, self::COLUMNS_ADMIN ) : $keys );

		$price_keys = $this->csv_price_keys();

		foreach ( $rows as $row ) {
			$legal = $this->legal_row( $row );
			$own   = $this->public_column_keys( array(), $this->row_vrsta( $row ) );
			$cells = array();
			foreach ( $keys as $key ) {
				$cell = in_array( $key, $own, true ) ? $legal[ $key ] : '';
				if ( in_array( $key, $price_keys, true ) ) {
					$cell = $this->csv_amount( $cell );
				}
				$cells[] = $cell;
			}
			if ( $admin ) {
				$cells = array_merge( $cells, array_values( $this->admin_row( $row ) ) );
			}
			$lines[] = $this->csv_line( $cells );
		}

		return chr( 0xEF ) . chr( 0xBB ) . chr( 0xBF ) . implode( '', $lines );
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
			'naziv'                 => $value( 'naziv' ),
			'sifra'                 => $value( 'sku' ),
			'marka'                 => $value( 'marka' ),
			'neto_kolicina'         => $value( 'neto_kolicina' ),
			'jedinica_mjere'        => $value( 'jedinica_mjere' ),
			'maloprodajna_cijena'   => $value( 'maloprodajna_cijena' ),
			'poseban_oblik'         => 'da' === $value( 'poseban_oblik' ) ? 'DA' : 'NE',
			'cijena_jedinice_mjere' => $value( 'cijena_jedinice_mjere' ),
			'barkod'                => $codes['barkod'],
			'ean_barkod'            => $codes['ean_barkod'],
			'bazna_cijena'          => $value( 'sidrena_cijena' ),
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
		if ( array() === $rows ) {
			return false;
		}

		foreach ( $rows as $row ) {
			$vrsta = isset( $row['vrsta'] ) ? $row['vrsta'] : 'proizvod';
			if ( 'usluga' !== $vrsta ) {
				return false;
			}
		}

		return true;
	}

	public function export_format() {
		if ( class_exists( 'CX_Sidrena_Settings' ) ) {
			return CX_Sidrena_Settings::instance()->export_format();
		}

		return 'xml';
	}

	public function sanitize_ext( $ext ) {
		$ext = is_string( $ext ) ? strtolower( $ext ) : '';

		return 'csv' === $ext ? 'csv' : 'xml';
	}

	public function live_filename( $format = '', $oznaka = '', $vrsta = 'proizvod' ) {
		$format = '' === $format ? $this->export_format() : $this->sanitize_ext( $format );
		$oznaka = CX_Sidrena_Settings::instance()->normalize_oznaka( $oznaka );
		if ( 'usluga' === $vrsta ) {
			return CX_Sidrena_Export::PUBLIC_STEM . '_usluge' . ( '' !== $oznaka ? '-' . $oznaka : '' ) . '.' . $format;
		}
		if ( '' !== $oznaka ) {
			return CX_Sidrena_Export::PUBLIC_STEM . '-' . $oznaka . '.' . $format;
		}

		return CX_Sidrena_Export::PUBLIC_STEM . '.' . $format;
	}

	public function get_uploads_basedir() {
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return '';
		}

		return (string) $uploads['basedir'];
	}

	public function get_public_dir() {
		$base = $this->get_uploads_basedir();
		if ( '' === $base ) {
			return '';
		}

		return trailingslashit( $base ) . 'cx-sidrena';
	}

	public function get_public_path( $format = '', $oznaka = '', $vrsta = 'proizvod' ) {
		$dir = $this->get_public_dir();
		if ( '' === $dir ) {
			return '';
		}

		return trailingslashit( $dir ) . $this->live_filename( $format, $oznaka, $vrsta );
	}

	public function get_cjenik_html_path( $oznaka = '' ) {
		$dir = $this->get_public_dir();
		if ( '' === $dir ) {
			return '';
		}

		$oznaka = CX_Sidrena_Settings::instance()->normalize_oznaka( $oznaka );
		$name   = '' === $oznaka ? 'sidrena-cijena-cjenik.html' : 'sidrena-cijena-cjenik-' . $oznaka . '.html';

		return trailingslashit( $dir ) . $name;
	}

	public function get_public_url( $format = '', $oznaka = '', $vrsta = 'proizvod' ) {
		$format     = '' === $format ? $this->export_format() : $this->sanitize_ext( $format );
		$oznaka     = CX_Sidrena_Settings::instance()->normalize_oznaka( $oznaka );
		$permalinks = get_option( 'permalink_structure' );
		$usluge     = 'usluga' === $vrsta;

		if ( is_string( $permalinks ) && '' !== $permalinks ) {
			$stem = CX_Sidrena_Export::PUBLIC_STEM . ( $usluge ? '-usluge' : '' );
			return home_url( '/' . $stem . ( '' !== $oznaka ? '-' . $oznaka : '' ) . '.' . $format );
		}

		$args = array(
			'sidrena_cijena_xml' => '1',
			'sidrena_cijena_ext' => $format,
		);
		if ( '' !== $oznaka ) {
			$args['sidrena_cijena_oznaka'] = $oznaka;
		}
		if ( $usluge ) {
			$args['sidrena_cijena_vrsta'] = 'usluga';
		}

		return add_query_arg( $args, home_url( '/' ) );
	}

	public function get_archive_url() {
		$permalinks = get_option( 'permalink_structure' );

		if ( is_string( $permalinks ) && '' !== $permalinks ) {
			return home_url( '/' . CX_Sidrena_Export::ARCHIVE_SLUG . '/' );
		}

		return add_query_arg( 'sidrena_cijena_arhiva', '1', home_url( '/' ) );
	}

	public function get_cjenik_url( $oznaka = '' ) {
		$oznaka     = CX_Sidrena_Settings::instance()->normalize_oznaka( $oznaka );
		$permalinks = get_option( 'permalink_structure' );

		if ( is_string( $permalinks ) && '' !== $permalinks ) {
			$path = '/' . CX_Sidrena_Export::CJENIK_SLUG . '/';
			if ( '' !== $oznaka ) {
				$path .= $oznaka . '/';
			}

			return home_url( $path );
		}

		$args = array(
			'sidrena_cijena_cjenik' => '1',
		);
		if ( '' !== $oznaka ) {
			$args['sidrena_cijena_oznaka'] = $oznaka;
		}

		return add_query_arg( $args, home_url( '/' ) );
	}

	public function get_archive_file_url( $name_or_date, $ext = 'xml' ) {
		$name = CX_Sidrena_Archive::instance()->sanitize_archive_name( $name_or_date );
		if ( '' === $name ) {
			$date = CX_Sidrena_Archive::instance()->sanitize_archive_date( $name_or_date );
			$ext  = $this->sanitize_ext( $ext );
			if ( '' === $date ) {
				return $this->get_archive_url();
			}
			$name = CX_Sidrena_Export::PUBLIC_STEM . '_' . $date . '.' . $ext;
		}

		$permalinks = get_option( 'permalink_structure' );
		$pretty     = is_string( $permalinks ) && '' !== $permalinks
			&& CX_Sidrena_Archive::instance()->archive_name_allows_pretty_path( $name );

		if ( $pretty ) {
			return home_url( '/' . CX_Sidrena_Export::ARCHIVE_SLUG . '/' . rawurlencode( $name ) );
		}

		return add_query_arg(
			array(
				'sidrena_cijena_arhiva_name' => $name,
			),
			home_url( '/' )
		);
	}

	public function send_xml( $filename, $rows, $missing_only, $public = false ) {
		$this->headers( 'application/xml; charset=utf-8', $filename );
		echo $this->build_xml_string( $rows, $missing_only ? 'nedostaje' : 'cjenik', $public, 0, $public );
		exit;
	}

	public function build_xml_string( $rows, $root, $public_fields = false, $timestamp = 0, $admin = false ) {
		$root = preg_replace( '/[^a-z0-9_\-]/i', '', $root );
		if ( '' === $root ) {
			$root = 'cjenik';
		}

		$xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		$xml .= '<' . $root . ' generated="' . $this->xml_value( CX_Sidrena_Archive::legal_date( 'c', $timestamp > 0 ? (int) $timestamp : null ) ) . '" count="' . $this->xml_value( (string) count( $rows ) ) . '" shop="' . $this->xml_value( home_url( '/' ) ) . '">' . "\n";

		foreach ( $rows as $row ) {
			$row_tag = $public_fields ? $this->row_vrsta( $row ) : 'proizvod';
			$exact   = ! empty( $row['tekst'] );
			$xml    .= "\t<" . $row_tag . ">\n";
			if ( $public_fields ) {
				$legal = $this->legal_row( $row );
				foreach ( $this->public_column_keys( array(), $row_tag ) as $key ) {
					$xml .= "\t\t<" . $key . ">" . $this->xml_text( $legal[ $key ], $exact ) . "</" . $key . ">\n";
				}
				if ( $admin ) {
					foreach ( $this->admin_row( $row ) as $key => $value ) {
						$xml .= "\t\t<" . $key . ">" . $this->xml_text( $value, $exact ) . "</" . $key . ">\n";
					}
				}
			} else {
				$xml .= "\t\t<naziv>" . $this->xml_text( $row['naziv'], $exact ) . "</naziv>\n";
				$xml .= "\t\t<sku>" . $this->xml_text( $row['sku'], $exact ) . "</sku>\n";
				$xml .= "\t\t<cijena_redovna>" . $this->xml_value( $row['cijena_redovna'] ) . "</cijena_redovna>\n";
				$xml .= "\t\t<cijena_akcijska>" . $this->xml_value( $row['cijena_akcijska'] ) . "</cijena_akcijska>\n";
				$xml .= "\t\t<sidrena_cijena>" . $this->xml_value( $row['sidrena_cijena'] ) . "</sidrena_cijena>\n";
			}
			$xml .= "\t</" . $row_tag . ">\n";
		}

		$xml .= '</' . $root . '>';

		return $xml;
	}

	public function write_feed_file( $rows, $oznaka = '', $outlet = null ) {
		$rows   = array_values(
			array_filter(
				$rows,
				static function ( $row ) {
					return ! isset( $row['objava'] ) || 'ne' !== $row['objava'];
				}
			)
		);
		$format = $this->export_format();
		$now    = time();
		$dir    = $this->get_public_dir();

		if ( '' === $dir ) {
			return new WP_Error( 'sidrena_xml_uploads', __( 'Uploads folder is not available.', 'cx-sidrena' ) );
		}

		if ( ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'sidrena_xml_mkdir', __( 'The public price list folder could not be created.', 'cx-sidrena' ) );
		}
		$this->ensure_dir_index( $dir );

		if ( '' === (string) $oznaka ) {
			$outlet = CX_Sidrena_Archive::ALL_PLACES === $outlet ? $outlet : null;
		} elseif ( ! is_array( $outlet ) ) {
			$outlet = CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $oznaka );
			if ( ! is_array( $outlet ) ) {
				return new WP_Error( 'sidrena_poslovnica_missing', __( 'The outlet has no published price list.', 'cx-sidrena' ) );
			}
		}
		$kinds = $this->rows_by_vrsta( $rows );
		$main  = array() !== $kinds['proizvod'] || array() === $kinds['usluga'] ? 'proizvod' : 'usluga';
		$arch  = CX_Sidrena_Archive::instance();
		$seq   = $arch->next_pohrana( $arch->oznaka_of( $outlet ), $outlet );
		$code  = is_array( $outlet ) && isset( $outlet['oznaka'] ) ? (string) $outlet['oznaka'] : '';
		$vrste = array();

		foreach ( array( 'proizvod', 'usluga' ) as $vrsta ) {
			if ( array() === $kinds[ $vrsta ] && $vrsta !== $main ) {
				if ( 'usluga' === $vrsta ) {
					$this->drop_live( $this->get_public_path( $format, $code, $vrsta ) );
				}
				continue;
			}
			$body      = 'csv' === $format ? $this->build_csv_string( $kinds[ $vrsta ] ) : $this->build_xml_string( $kinds[ $vrsta ], 'cjenik', true, $now );
			$published = $arch->publish( $body, $format, $outlet, $now, $vrsta, $seq );
			if ( is_wp_error( $published ) ) {
				return $published;
			}
			$vrste[ $vrsta ] = $published + array( 'count' => count( $kinds[ $vrsta ] ) );
		}
		if ( 'usluga' === $main && ! $this->copy_atomic( $this->get_public_path( $format, $code, 'usluga' ), $this->get_public_path( $format, $code ) ) ) {
			return new WP_Error( 'sidrena_xml_write', __( 'The public price list could not be saved.', 'cx-sidrena' ) );
		}

		$html_result = $this->write_cjenik_html( $rows, $oznaka );
		if ( is_wp_error( $html_result ) ) {
			return $html_result;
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
			'count'     => count( $rows ),
			'bytes'     => $bytes,
			'format'    => $format,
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
		$dir = $this->get_public_dir();
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return 0;
		}

		$other   = 'csv' === $this->sanitize_ext( $format ) ? 'xml' : 'csv';
		$stem    = trailingslashit( $dir ) . CX_Sidrena_Export::PUBLIC_STEM;
		$found   = array_merge( glob( $stem . '.' . $other ) ?: array(), glob( $stem . '-*.' . $other ) ?: array(), glob( $stem . '_usluge*.' . $other ) ?: array() );
		$removed = 0;
		foreach ( $found as $path ) {
			if ( is_file( $path ) ) {
				wp_delete_file( $path );
				$removed += file_exists( $path ) ? 0 : 1;
			}
		}

		return $removed;
	}

	public function ensure_dir_index( $dir ) {
		$index = trailingslashit( $dir ) . 'index.php';
		if ( is_dir( $dir ) && ! file_exists( $index ) ) {
			@file_put_contents( $index, "<?php\n// Silence.\n" );
		}
	}

	public function remove_live_files() {
		$dir = $this->get_public_dir();
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return 0;
		}

		$stem    = trailingslashit( $dir ) . CX_Sidrena_Export::PUBLIC_STEM;
		$removed = 0;
		foreach ( glob( $stem . '*' ) ?: array() as $path ) {
			if ( is_file( $path ) && preg_match( '/\.(xml|csv|html)$/', $path ) ) {
				wp_delete_file( $path );
				$removed += file_exists( $path ) ? 0 : 1;
			}
		}

		return $removed;
	}

	public function remove_other_places_live( $codes, $pages = array() ) {
		$dir = $this->get_public_dir();
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return 0;
		}

		$keep    = array_fill_keys( array_map( 'strval', (array) $codes ), true );
		$html    = array_fill_keys( array_map( 'strval', (array) $pages ), true );
		$stem    = preg_quote( CX_Sidrena_Export::PUBLIC_STEM, '/' );
		$removed = 0;
		foreach ( glob( trailingslashit( $dir ) . CX_Sidrena_Export::PUBLIC_STEM . '*' ) ?: array() as $path ) {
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
		$dir = $this->get_public_dir();
		if ( '' === $dir ) {
			return new WP_Error( 'sidrena_xml_uploads', __( 'Uploads folder is not available.', 'cx-sidrena' ) );
		}

		if ( ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'sidrena_xml_mkdir', __( 'The public price list folder could not be created.', 'cx-sidrena' ) );
		}

		$path = $this->get_cjenik_html_path( $oznaka );
		$html = CX_Sidrena_Plugin::in_shop_locale(
			function () use ( $rows, $oznaka ) {
				return $this->build_cjenik_embed_html( $rows, CX_Sidrena_Export::CJENIK_DOM_TOKEN, $oznaka );
			}
		);
		$body = '<!-- sidrena-count:' . count( $rows ) . " -->\n" . $html;
		$written = $this->write_atomic( $path, $body );

		if ( false === $written ) {
			return new WP_Error( 'sidrena_cjenik_write', __( 'The HTML price list could not be saved.', 'cx-sidrena' ) );
		}

		return true;
	}

	public function build_cjenik_embed_html( $rows, $dom_id, $oznaka = '' ) {
		$upit    = CX_Sidrena_Upit::instance()->for_oznaka( $oznaka );
		$html    = '<div class="sidrena-cjenik" id="' . esc_attr( $dom_id ) . '">';

		if ( array() === $rows && array() === $upit ) {
			$html .= '<p class="empty">' . esc_html__( 'The price list is empty.', 'cx-sidrena' ) . '</p>';
			$html .= '</div>';
			return $html;
		}

		$html .= '<div class="cjenik-toolbar">';
		$html .= '<label class="cjenik-search"><span class="screen-reader-text">' . esc_html__( 'Search price list', 'cx-sidrena' ) . '</span>';
		$html .= '<input type="search" class="cjenik-filter" placeholder="' . esc_attr__( 'Search name, SKU, brand, or barcode…', 'cx-sidrena' ) . '" /></label>';
		$html .= '</div>';

		if ( array() === $rows ) {
			$html .= $this->build_upit_section( $upit );
			$html .= '<p class="cjenik-empty-filter" hidden>' . esc_html__( 'No products match the search.', 'cx-sidrena' ) . '</p>';
			$html .= '</div>';
			$html .= $this->cjenik_filter_script( $dom_id );
			return $html;
		}

		$kinds     = $this->rows_by_vrsta( $rows );
		$row_index = 0;
		if ( array() !== $kinds['proizvod'] ) {
			$html .= $this->cjenik_table_html( $kinds['proizvod'], $this->cjenik_visible_columns( $kinds['proizvod'] ), $row_index, 'cjenik-table' );
		}
		if ( array() !== $kinds['usluga'] ) {
			if ( array() !== $kinds['proizvod'] ) {
				$html .= '<h2 class="cjenik-usluge-title">' . esc_html__( 'Services', 'cx-sidrena' ) . '</h2>';
			}
			$html .= $this->cjenik_table_html( $kinds['usluga'], $this->cjenik_service_columns( $kinds['usluga'] ), $row_index, 'cjenik-table cjenik-table--usluge' );
		}
		$html .= '<nav class="cjenik-pager" data-page-size="' . (int) self::CJENIK_PAGE_SIZE . '" hidden aria-label="' . esc_attr__( 'Price list pages', 'cx-sidrena' ) . '"></nav>';
		$html .= $this->build_upit_section( $upit );
		$html .= '<p class="cjenik-empty-filter" hidden>' . esc_html__( 'No products match the search.', 'cx-sidrena' ) . '</p>';
		$html .= '</div>';
		$html .= $this->cjenik_filter_script( $dom_id );

		return $html;
	}

	private function cjenik_table_html( $rows, $columns, &$row_index, $class ) {
		$catalog    = CX_Sidrena_Catalog::instance();
		$with_stock = isset( $columns['dostupnost'] );
		$html       = '<div class="cjenik-table-wrap"><table class="' . esc_attr( $class ) . '">';
		$html      .= '<thead><tr>';
		foreach ( $columns as $column ) {
			$html .= '<th>' . esc_html( $column['label'] ) . '</th>';
		}
		$html .= '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			$naziv       = isset( $row['naziv'] ) ? (string) $row['naziv'] : '';
			$sku         = isset( $row['sku'] ) ? (string) $row['sku'] : '';
			$marka       = isset( $row['marka'] ) ? trim( (string) $row['marka'] ) : '';
			$url         = isset( $row['url'] ) ? (string) $row['url'] : '';
			$codes       = $this->row_codes( $row );
			$jedinica    = isset( $row['jedinica_mjere'] ) ? trim( (string) $row['jedinica_mjere'] ) : '';
			$vrsta       = ( isset( $row['vrsta'] ) && 'usluga' === $row['vrsta'] ) ? 'usluga' : 'proizvod';
			$vrsta_label = 'usluga' === $vrsta ? __( 'Service', 'cx-sidrena' ) : __( 'Product', 'cx-sidrena' );
			$datum       = isset( $row['sidrena_datum'] ) ? trim( (string) $row['sidrena_datum'] ) : '';
			$dostupnost  = ( isset( $row['dostupnost'] ) && 'nedostupno' === $row['dostupnost'] ) ? 'nedostupno' : 'dostupno';
			$stock_label = 'nedostupno' === $dostupnost
				? __( 'Out of stock', 'cx-sidrena' )
				: __( 'In stock', 'cx-sidrena' );
			$search_src  = $naziv . ' ' . $sku . ' ' . $marka . ' ' . trim( $codes['barkod'] . ' ' . $codes['ean_barkod'] ) . ' ' . $jedinica . ' ' . $vrsta_label . ( $with_stock ? ' ' . $stock_label : '' );
			$search      = function_exists( 'mb_strtolower' ) ? mb_strtolower( $search_src, 'UTF-8' ) : strtolower( $search_src );
			$exact       = ! empty( $row['tekst'] );

			$naziv_html = '' !== $url
				? '<a href="' . esc_url( $url ) . '">' . $this->text_html( $naziv, $exact ) . '</a>'
				: $this->text_html( $naziv, $exact );

			$cells = array(
				'naziv'                 => $naziv_html,
				'sku'                   => $this->text_html( $sku, $exact ),
				'marka'                 => $this->text_html( '' !== $marka ? $marka : '-', $exact ),
				'neto_kolicina'         => esc_html( '' !== trim( isset( $row['neto_kolicina'] ) ? (string) $row['neto_kolicina'] : '' ) ? str_replace( '.', ',', trim( (string) $row['neto_kolicina'] ) ) : '-' ),
				'jedinica_mjere'        => $this->text_html( '' !== $jedinica ? $jedinica : '-', $exact ),
				'maloprodajna_cijena'   => esc_html( $catalog->format_amount( isset( $row['maloprodajna_cijena'] ) ? $row['maloprodajna_cijena'] : '' ) ),
				'poseban_oblik'         => esc_html( ( isset( $row['poseban_oblik'] ) && 'da' === $row['poseban_oblik'] ) ? __( 'Yes', 'cx-sidrena' ) : __( 'No', 'cx-sidrena' ) ),
				'cijena_jedinice_mjere' => esc_html( $catalog->format_amount( isset( $row['cijena_jedinice_mjere'] ) ? $row['cijena_jedinice_mjere'] : '' ) ),
				'barkod'                => $this->text_html( '' !== $codes['barkod'] ? $codes['barkod'] : '-', $exact ),
				'ean_barkod'            => $this->text_html( '' !== $codes['ean_barkod'] ? $codes['ean_barkod'] : '-', $exact ),
				'sidrena_cijena'        => esc_html( $catalog->format_amount( isset( $row['sidrena_cijena'] ) ? $row['sidrena_cijena'] : '' ) ),
				'sidrena_datum'         => esc_html( '' !== $datum ? $datum : '-' ),
				'dostupnost'            => '<span class="cjenik-stock is-' . esc_attr( $dostupnost ) . '">' . esc_html( $stock_label ) . '</span>',
			);

			$hidden = $row_index >= self::CJENIK_PAGE_SIZE ? ' hidden' : '';
			++$row_index;

			$html .= '<tr data-search="' . ( $exact ? $this->text_html( $search, true ) : esc_attr( $search ) ) . '"' . $hidden . '>';
			foreach ( $columns as $key => $column ) {
				$html .= '<td data-label="' . esc_attr( $column['label'] ) . '">' . $cells[ $key ] . '</td>';
			}
			$html .= '</tr>';
		}

		$html .= '</tbody></table></div>';

		return $html;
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

	private function build_upit_section( $rows ) {
		if ( array() === $rows ) {
			return '';
		}

		$products = 0;
		foreach ( $rows as $row ) {
			$products += 'proizvod' === CX_Sidrena_Upit::row_vrsta( $row ) ? 1 : 0;
		}
		if ( 0 === $products ) {
			$title = __( 'Services with price by agreement', 'cx-sidrena' );
			$note  = __( 'The price of these services is set case by case, so they are not in the price list. You will get the price on request.', 'cx-sidrena' );
		} else {
			$title = __( 'Price by agreement', 'cx-sidrena' );
			$note  = __( 'What is listed below is not in the price list, because its price is set case by case. You will get the price on request.', 'cx-sidrena' );
		}

		$label_naziv     = __( 'Name', 'cx-sidrena' );
		$label_kriteriji = __( 'Criteria', 'cx-sidrena' );

		$html  = '<h2 class="cjenik-upit-title">' . esc_html( $title ) . '</h2>';
		$html .= '<p class="cjenik-upit-note">' . esc_html( $note ) . '</p>';
		$html .= '<div class="cjenik-table-wrap"><table class="cjenik-upit">';
		$html .= '<thead><tr>';
		$html .= '<th>' . esc_html( $label_naziv ) . '</th>';
		$html .= '<th>' . esc_html( $label_kriteriji ) . '</th>';
		$html .= '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			$naziv     = isset( $row['naziv'] ) ? (string) $row['naziv'] : '';
			$kriteriji = isset( $row['kriteriji'] ) ? (string) $row['kriteriji'] : '';
			$search    = $naziv . ' ' . $kriteriji;
			$search    = function_exists( 'mb_strtolower' ) ? mb_strtolower( $search, 'UTF-8' ) : strtolower( $search );

			$exact = ! empty( $row['tekst'] );
			$html .= '<tr data-search="' . ( $exact ? $this->text_html( $search, true ) : esc_attr( $search ) ) . '">';
			$html .= '<td data-label="' . esc_attr( $label_naziv ) . '">' . $this->text_html( $naziv, $exact ) . '</td>';
			$html .= '<td data-label="' . esc_attr( $label_kriteriji ) . '">' . $this->text_html( $kriteriji, $exact ) . '</td>';
			$html .= '</tr>';
		}

		$html .= '</tbody></table></div>';

		return $html;
	}

	private function cjenik_filter_script( $dom_id ) {
		$script = <<<'JS'
(function(){
var root=document.getElementById(__DOM__);
if(!root)return;
var input=root.querySelector(".cjenik-filter");
if(!input)return;
var productRows=root.querySelectorAll(".cjenik-table tbody tr");
var upitRows=root.querySelectorAll(".cjenik-upit tbody tr");
var empty=root.querySelector(".cjenik-empty-filter");
var pager=root.querySelector(".cjenik-pager");
var table=root.querySelector(".cjenik-table");
var wrap=table&&table.closest?table.closest(".cjenik-table-wrap"):null;
var PAGE=200;
if(pager){
var size=parseInt(pager.getAttribute("data-page-size"),10);
if(size>0)PAGE=size;
}
var page=1;
function matches(row,q){
return !q||(row.getAttribute("data-search")||"").indexOf(q)!==-1;
}
function pageList(total,current){
var list=[];
var n;
if(total<=9){
for(n=1;n<=total;n++)list.push(n);
return list;
}
var keep={};
keep[1]=true;
keep[total]=true;
for(n=current-2;n<=current+2;n++){
if(n>=1&&n<=total)keep[n]=true;
}
var nums=[];
for(n=1;n<=total;n++){
if(keep[n])nums.push(n);
}
var prev=0;
for(n=0;n<nums.length;n++){
if(prev&&nums[n]-prev>1)list.push(0);
list.push(nums[n]);
prev=nums[n];
}
return list;
}
function addButton(num){
var btn=document.createElement("button");
btn.type="button";
btn.className="cjenik-page"+(num===page?" is-current":"");
btn.textContent=String(num);
if(num===page)btn.setAttribute("aria-current","page");
btn.addEventListener("click",function(){
page=num;
render(false);
if(wrap&&wrap.scrollIntoView)wrap.scrollIntoView(true);
});
pager.appendChild(btn);
}
function render(resetPage){
var q=(input.value||"").toLowerCase().trim();
if(resetPage)page=1;
var matched=[];
var i;
var upitShown=0;
for(i=0;i<productRows.length;i++){
if(matches(productRows[i],q))matched.push(productRows[i]);
else productRows[i].hidden=true;
}
for(i=0;i<upitRows.length;i++){
var showUpit=matches(upitRows[i],q);
upitRows[i].hidden=!showUpit;
if(showUpit)upitShown++;
}
var pages=Math.ceil(matched.length/PAGE);
if(pages<1)pages=1;
if(page>pages)page=pages;
var start=(page-1)*PAGE;
var end=start+PAGE;
for(i=0;i<matched.length;i++){
matched[i].hidden=i<start||i>=end;
}
if(empty)empty.hidden=(matched.length+upitShown)!==0;
if(!pager)return;
pager.innerHTML="";
if(pages<=1){
pager.hidden=true;
return;
}
pager.hidden=false;
var items=pageList(pages,page);
for(i=0;i<items.length;i++){
if(items[i]===0){
var gap=document.createElement("span");
gap.className="cjenik-page-gap";
gap.textContent="\u2026";
gap.setAttribute("aria-hidden","true");
pager.appendChild(gap);
}else{
addButton(items[i]);
}
}
}
input.addEventListener("input",function(){render(true);});
render(false);
})();
JS;

		$script = str_replace( '__DOM__', wp_json_encode( $dom_id ), $script );

		return '<script>' . $script . '</script>';
	}

	public function cjenik_visible_columns( $rows ) {
		$all = array(
			'naziv'                 => array( 'label' => __( 'Name', 'cx-sidrena' ), 'always' => true ),
			'sku'                   => array( 'label' => __( 'SKU', 'cx-sidrena' ), 'always' => false ),
			'marka'                 => array( 'label' => __( 'Brand', 'cx-sidrena' ), 'always' => false ),
			'neto_kolicina'         => array( 'label' => __( 'Net quantity', 'cx-sidrena' ), 'always' => false ),
			'jedinica_mjere'        => array( 'label' => __( 'Unit of measure', 'cx-sidrena' ), 'always' => false ),
			'maloprodajna_cijena'   => array( 'label' => __( 'Retail price', 'cx-sidrena' ), 'always' => true ),
			'poseban_oblik'         => array( 'label' => __( 'Special form of sale', 'cx-sidrena' ), 'always' => true ),
			'cijena_jedinice_mjere' => array( 'label' => __( 'Unit price', 'cx-sidrena' ), 'always' => false ),
			'barkod'                => array( 'label' => __( 'Barcode', 'cx-sidrena' ), 'always' => false ),
			'ean_barkod'            => array( 'label' => __( 'EAN barcode', 'cx-sidrena' ), 'always' => false ),
			'sidrena_cijena'        => array( 'label' => __( 'Bazna cijena', 'cx-sidrena' ), 'always' => true ),
			'sidrena_datum'         => array( 'label' => __( 'Date of bazna cijena', 'cx-sidrena' ), 'always' => false ),
			'dostupnost'            => array( 'label' => __( 'Availability', 'cx-sidrena' ), 'always' => false ),
		);

		$filled = array();
		foreach ( $rows as $row ) {
			$row = array_merge( $row, $this->row_codes( $row ) );
			foreach ( $all as $key => $column ) {
				if ( isset( $filled[ $key ] ) ) {
					continue;
				}
				$value = isset( $row[ $key ] ) ? trim( (string) $row[ $key ] ) : '';
				if ( '' !== $value && '-' !== $value ) {
					$filled[ $key ] = true;
				}
			}
		}

		if ( ! CX_Sidrena_Settings::instance()->feed_has_dostupnost() ) {
			unset( $filled['dostupnost'] );
		}

		$out = array();
		foreach ( $all as $key => $column ) {
			if ( ! empty( $column['always'] ) || isset( $filled[ $key ] ) ) {
				$out[ $key ] = array( 'label' => $column['label'] );
			}
		}

		return $out;
	}

	public function read_cjenik_snapshot( $oznaka ) {
		$path = $this->get_cjenik_html_path( $oznaka );
		if ( '' === $path || ! is_readable( $path ) ) {
			return null;
		}

		$html = file_get_contents( $path );
		if ( ! is_string( $html ) || '' === $html ) {
			return null;
		}

		$count = 0;
		if ( preg_match( '/<!-- sidrena-count:(\d+) -->/', $html, $match ) ) {
			$count = (int) $match[1];
		}

		return array(
			'html'  => $html,
			'count' => $count,
		);
	}

	public function cjenik_snapshot_embed( $oznaka, $dom_id ) {
		if ( CX_Sidrena_Settings::instance()->is_b2b_only() ) {
			return '';
		}

		$oznaka = CX_Sidrena_Feed_Routes::instance()->served_oznaka( CX_Sidrena_Settings::instance()->normalize_oznaka( $oznaka ) );
		if ( '' !== $oznaka ) {
			$outlet = CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $oznaka );
			if ( ! is_array( $outlet ) ) {
				return '<div class="sidrena-cjenik"><p class="empty">' . esc_html__( 'The price list is empty.', 'cx-sidrena' ) . '</p></div>';
			}
		}

		$snapshot = $this->read_cjenik_snapshot( $oznaka );
		if ( null === $snapshot && ( CX_Sidrena_Export::instance()->awaiting_bazna() || CX_Sidrena_Export::instance()->waiting_for_legal_id() ) ) {
			return '<p class="sidrena-cjenik-pending">' . esc_html( CX_Sidrena_Export::not_published_message() ) . '</p>';
		}
		if ( null === $snapshot ) {
			CX_Sidrena_Feed_Routes::instance()->schedule_public_rebuild();
			return '<p class="sidrena-cjenik-pending">' . esc_html__( 'The price list is being prepared. Refresh the page in a few minutes.', 'cx-sidrena' ) . '</p>';
		}

		return str_replace( CX_Sidrena_Export::CJENIK_DOM_TOKEN, $dom_id, $snapshot['html'] );
	}

	public function get_cjenik_embed_html( $oznaka = '', $rows = null ) {
		static $instance = 0;

		++$instance;
		$dom_id = 'sidrena-cjenik-' . $instance;

		if ( is_array( $rows ) ) {
			return $this->build_cjenik_embed_html( $rows, $dom_id, $oznaka );
		}

		return $this->cjenik_snapshot_embed( $oznaka, $dom_id );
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
		if ( function_exists( 'nocache_headers' ) ) {
			nocache_headers();
		}

		header( 'Content-Type: ' . $content_type );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Pragma: no-cache' );
		header( 'Expires: 0' );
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
		if ( function_exists( 'nocache_headers' ) ) {
			nocache_headers();
		}

		$ext = $this->sanitize_ext( $ext );
		if ( 'csv' === $ext ) {
			header( 'Content-Type: text/csv; charset=utf-8' );
		} else {
			header( 'Content-Type: application/xml; charset=utf-8' );
		}

		header( 'Content-Disposition: inline; filename="' . self::ascii_filename( $filename ) . '"; filename*=UTF-8\'\'' . rawurlencode( $filename ) );
		header( 'X-Robots-Tag: noindex, follow' );
	}
}
