<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Archive {

	const LEGAL_TIMEZONE = 'Europe/Zagreb';

	const PUBLIC_DAYS = 15;

	const KEPT_PREFIX = 'cuvano-';

	const KEPT_ACTION = 'cx_sidrena_kept_download';

	const KEPT_LIST_MAX = 100;

	const POHRANA_ROW = 'cx_sidrena_pohrana';

	const ALL_PLACES = 'ZA_SVA_PRODAJNA_MJESTA';

	const SWITCH_OPTION = 'cx_sidrena_isti_switch';

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public static function register() {
		add_action( 'admin_post_' . self::KEPT_ACTION, array( __CLASS__, 'download_kept' ) );
	}

	public static function legal_timezone() {
		$name = apply_filters( 'cx_sidrena_legal_timezone', self::LEGAL_TIMEZONE );
		try {
			return new DateTimeZone( is_string( $name ) && '' !== $name ? $name : self::LEGAL_TIMEZONE );
		} catch ( Exception $e ) {
			return new DateTimeZone( self::LEGAL_TIMEZONE );
		}
	}

	public static function legal_date( $format, $timestamp = null ) {
		return wp_date( $format, null === $timestamp ? time() : (int) $timestamp, self::legal_timezone() );
	}

	public static function legal_when( $timestamp, $now = null ) {
		if ( self::legal_date( 'Y-m-d', $timestamp ) === self::legal_date( 'Y-m-d', $now ) ) {
			return sprintf( __( 'today at %s', 'cx-sidrena' ), self::legal_date( 'H:i', $timestamp ) );
		}
		return sprintf( __( 'on %1$s at %2$s', 'cx-sidrena' ), self::legal_date( 'j.n.Y.', $timestamp ), self::legal_date( 'H:i', $timestamp ) );
	}

	public function legal_filename( $format = '', $timestamp = 0, $pohrana = 0, $outlet = null, $vrsta = 'proizvod' ) {
		$settings = CX_Sidrena_Settings::instance();
		$format   = '' === $format ? CX_Sidrena_Feed_Files::instance()->export_format() : CX_Sidrena_Feed_Files::instance()->sanitize_ext( $format );
		$tz       = self::legal_timezone();
		$dt       = $timestamp > 0 ? new DateTime( '@' . (int) $timestamp ) : new DateTime( 'now', $tz );
		$dt->setTimezone( $tz );

		if ( self::ALL_PLACES === $outlet ) {
			$seq   = $pohrana > 0 ? (int) $pohrana : $this->next_pohrana( self::ALL_PLACES, $outlet );
			$parts = array( self::ALL_PLACES, self::vrsta_token( $vrsta ), (string) $seq, $dt->format( 'Ymd' ), $dt->format( 'Hi' ) );
			$oib   = $settings->legal_id();
			if ( '' !== $oib ) {
				array_unshift( $parts, $oib );
			}

			return implode( '_', $parts ) . '.' . $format;
		}

		if ( is_array( $outlet ) ) {
			$oblik  = $settings->sanitize_file_part( isset( $outlet['oblik'] ) ? $outlet['oblik'] : '', '' );
			$adresa = $settings->sanitize_file_part( isset( $outlet['adresa'] ) ? $outlet['adresa'] : '', '' );
			$oznaka = $settings->normalize_oznaka( isset( $outlet['oznaka'] ) ? $outlet['oznaka'] : '' );
		} else {
			$oblik  = $settings->sanitize_file_part( $settings->get( 'file_oblik', 'webshop' ), 'webshop' );
			$adresa = $settings->sanitize_file_part( $settings->get( 'file_adresa', '' ), '' );
			$oznaka = $settings->normalize_oznaka( $settings->get( 'file_oznaka', '001' ) );
		}
		$seq = $pohrana > 0 ? (int) $pohrana : $this->next_pohrana( $this->scope_oznaka( $outlet ), $outlet );

		if ( '' === $adresa && ! is_array( $outlet ) ) {
			$adresa = $settings->sanitize_file_part( $settings->default_file_address(), 'webshop' );
		}
		if ( '' === $oznaka ) {
			$oznaka = '001';
		}

		$oib   = $settings->legal_id();
		$parts = array( $oblik, $adresa, $oznaka, self::vrsta_token( $vrsta ), (string) $seq, $dt->format( 'Ymd' ), $dt->format( 'Hi' ) );
		if ( '' !== $oib ) {
			array_unshift( $parts, $oib );
		}

		return implode( '_', $parts ) . '.' . $format;
	}

	public static function vrsta_token( $vrsta ) {
		return 'usluga' === $vrsta ? 'USLUGA' : 'ROBA';
	}

	public function parse_name( $name ) {
		$parts = explode( '_', (string) pathinfo( (string) $name, PATHINFO_FILENAME ) );
		$n     = count( $parts );

		if ( ( 7 === $n || 8 === $n )
			&& preg_match( '/^\d{4}$/D', $parts[ $n - 1 ] ) && preg_match( '/^\d{8}$/D', $parts[ $n - 2 ] )
			&& preg_match( '/^\d+$/D', $parts[ $n - 3 ] ) && in_array( $parts[ $n - 4 ], array( 'ROBA', 'USLUGA' ), true )
			&& ( 7 === $n || preg_match( '/^\d+$/D', $parts[0] ) ) ) {
			$o = 8 === $n ? 1 : 0;
			return array(
				'oib'     => 8 === $n ? $parts[0] : '',
				'oblik'   => $parts[ $o ],
				'adresa'  => $parts[ $o + 1 ],
				'oznaka'  => $parts[ $o + 2 ],
				'vrsta'   => 'USLUGA' === $parts[ $n - 4 ] ? 'usluga' : 'proizvod',
				'pohrana' => absint( $parts[ $n - 3 ] ),
				'legal'   => true,
			);
		}

		if ( 9 === $n && preg_match( '/^\d+$/D', $parts[0] ) && 'ZA' === $parts[1] && 'SVA' === $parts[2] && 'PRODAJNA' === $parts[3]
			&& 'MJESTA' === $parts[4] && in_array( $parts[5], array( 'ROBA', 'USLUGA' ), true ) && preg_match( '/^\d+$/D', $parts[6] )
			&& preg_match( '/^\d{8}$/D', $parts[7] ) && preg_match( '/^\d{4}$/D', $parts[8] ) ) {
			return array(
				'oib'     => $parts[0],
				'oblik'   => '',
				'adresa'  => '',
				'oznaka'  => self::ALL_PLACES,
				'vrsta'   => 'USLUGA' === $parts[5] ? 'usluga' : 'proizvod',
				'pohrana' => absint( $parts[6] ),
				'legal'   => true,
			);
		}

		if ( 6 !== $n ) {
			return null;
		}
		$date = $parts[4];
		$time = $parts[5];
		$old  = (bool) preg_match( '/^\d{8}$/', $date ) && (bool) preg_match( '/^\d{4}$/', $time );
		$new  = (bool) preg_match( '/^\d{2}\.\d{2}\.\d{4}$/', $date ) && (bool) preg_match( '/^\d{2}[:\-]\d{2}$/', $time );
		if ( ! $old && ! $new ) {
			return null;
		}

		return array(
			'oib'     => '',
			'oblik'   => $parts[0],
			'adresa'  => $parts[1],
			'oznaka'  => $parts[2],
			'vrsta'   => 'proizvod',
			'pohrana' => absint( $parts[3] ),
			'legal'   => false,
		);
	}

	public function archive_name_for_disk( $filename ) {
		if ( '\\' === DIRECTORY_SEPARATOR && false !== strpos( $filename, ':' ) ) {
			return str_replace( ':', '-', $filename );
		}

		return $filename;
	}

	public function published_filename( $format = '' ) {
		$meta = CX_Sidrena_Export::instance()->get_public_meta();
		if ( ! empty( $meta['filename'] ) && is_string( $meta['filename'] ) ) {
			$name = $this->sanitize_archive_name( $meta['filename'] );
			if ( '' !== $name ) {
				return $name;
			}
		}

		$stamp = ! empty( $meta['generated'] ) ? (int) $meta['generated'] : 0;

		return $this->legal_filename( $format, $stamp );
	}

	public function get_archive_dir() {
		$dir = CX_Sidrena_Feed_Files::instance()->get_public_dir();
		if ( '' === $dir ) {
			return '';
		}

		return trailingslashit( $dir ) . 'arhiva';
	}

	public function publish( $body, $format, $outlet = null, $timestamp = 0, $vrsta = 'proizvod', $pohrana = 0, $live = '' ) {
		$ff        = CX_Sidrena_Feed_Files::instance();
		$format    = $ff->sanitize_ext( $format );
		$timestamp = $timestamp > 0 ? (int) $timestamp : time();
		$dir       = $this->get_archive_dir();
		if ( '' === $dir || ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'sidrena_xml_archive_mkdir', __( 'The archive folder could not be created.', 'cx-sidrena' ) );
		}

		$index = trailingslashit( $dir ) . 'index.php';
		if ( ! file_exists( $index ) ) {
			file_put_contents( $index, "<?php\ndefined( 'ABSPATH' ) || exit;\n" );
		}

		$oznaka = $this->scope_oznaka( $outlet );
		if ( '' === $live ) {
			$live = $ff->get_public_path( $format, is_array( $outlet ) && isset( $outlet['oznaka'] ) ? $outlet['oznaka'] : '', $vrsta );
		}
		$newest = $this->newest_of_list( $outlet, $vrsta, $timestamp );
		if ( null !== $newest && $this->switched_from( $newest['name'] ) ) {
			$newest = null;
		}

		if ( null !== $newest && $this->is_current( $newest, $body, $format, $outlet, $timestamp, $vrsta ) ) {
			clearstatcache( true, $live );
			$have = file_exists( $live ) ? @hash_file( 'sha256', $live ) : false;
			if ( false === $have || $have !== hash_file( 'sha256', $newest['path'] ) ) {
				if ( ! $ff->copy_atomic( $newest['path'], $live ) ) {
					return new WP_Error( 'sidrena_xml_write', __( 'The public price list could not be saved.', 'cx-sidrena' ) );
				}
			}

			return array(
				'filename'  => $newest['name'],
				'pohrana'   => $this->archive_pohrana_from_name( $newest['name'] ),
				'generated' => $timestamp,
				'published' => $this->archive_file_timestamp( $newest['name'], $newest['path'] ),
				'new'       => false,
				'bytes'     => (int) filesize( $newest['path'] ),
			);
		}

		$pohrana = $pohrana > 0 ? (int) $pohrana : $this->next_pohrana( $oznaka, $outlet );
		$name    = $this->legal_filename( $format, $timestamp, $pohrana, $outlet, $vrsta );
		for ( $tries = 0; $this->name_taken( $name ) && $tries < 1000; $tries++ ) {
			++$pohrana;
			$name = $this->legal_filename( $format, $timestamp, $pohrana, $outlet, $vrsta );
		}
		if ( $this->name_taken( $name ) ) {
			return new WP_Error( 'sidrena_xml_archive_copy', __( 'The archive price list could not be saved.', 'cx-sidrena' ) );
		}

		$path    = trailingslashit( $dir ) . $name;
		$written = $ff->write_atomic( $path, $body );
		if ( false === $written ) {
			return new WP_Error( 'sidrena_xml_archive_copy', __( 'The archive price list could not be saved.', 'cx-sidrena' ) );
		}
		if ( ! $ff->copy_atomic( $path, $live ) ) {
			return new WP_Error( 'sidrena_xml_write', __( 'The public price list could not be saved.', 'cx-sidrena' ) );
		}

		$this->raise_pohrana( is_array( $outlet ) && isset( $outlet['id'] ) ? $outlet['id'] : '', $pohrana + 1 );

		$this->move_old();

		return array(
			'filename'  => $name,
			'pohrana'   => $pohrana,
			'generated' => $timestamp,
			'published' => $timestamp,
			'new'       => true,
			'bytes'     => (int) $written,
		);
	}

	private function is_current( $newest, $body, $format, $outlet, $timestamp, $vrsta = 'proizvod' ) {
		if ( $newest['ext'] !== $format ) {
			return false;
		}
		if ( $this->name_key( $newest['name'] ) !== $this->name_key( $this->legal_filename( $format, $timestamp, 1, $outlet, $vrsta ) ) ) {
			return false;
		}
		if ( $newest['date'] !== self::legal_date( 'd-m-Y', $timestamp ) ) {
			return false;
		}

		$old = file_get_contents( $newest['path'] );

		return is_string( $old ) && self::without_generated( $old ) === self::without_generated( $body );
	}

	public static function without_generated( $body ) {
		return (string) preg_replace( '/(<cjenik\b[^>]*?)\s+generated="[^"]*"/', '$1', (string) $body, 1 );
	}

	public function name_key( $name ) {
		$ext = '.' . strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );
		$p   = $this->parse_name( $name );
		if ( null === $p ) {
			return 'other:' . (string) pathinfo( $name, PATHINFO_FILENAME ) . $ext;
		}

		return ( $p['legal'] ? '' : 'old:' ) . implode( '_', array( $p['oib'], $p['oblik'], $p['adresa'], $p['oznaka'], self::vrsta_token( $p['vrsta'] ) ) ) . $ext;
	}

	public function current_name_key( $outlet = null ) {
		return $this->name_key( $this->legal_filename( '', time(), 1, $outlet ) );
	}

	public function oznaka_of( $outlet ) {
		return $this->scope_oznaka( $outlet );
	}

	private function scope_oznaka( $outlet ) {
		if ( self::ALL_PLACES === $outlet ) {
			return self::ALL_PLACES;
		}
		$settings = CX_Sidrena_Settings::instance();
		$oznaka   = is_array( $outlet )
			? $settings->normalize_oznaka( isset( $outlet['oznaka'] ) ? $outlet['oznaka'] : '' )
			: $settings->normalize_oznaka( $settings->get( 'file_oznaka', '001' ) );

		return '' !== $oznaka ? $oznaka : '001';
	}

	public function newest_file( $oznaka, $vrsta = 'proizvod' ) {
		foreach ( $this->get_archive_files() as $file ) {
			$p = $this->parse_name( $file['name'] );
			if ( null !== $p && $p['oznaka'] === $oznaka && $p['vrsta'] === $vrsta ) {
				return $file;
			}
		}

		return null;
	}

	private function newest_of_list( $outlet, $vrsta, $timestamp ) {
		if ( self::ALL_PLACES === $outlet ) {
			return $this->newest_file( self::ALL_PLACES, $vrsta );
		}
		$oznaka = $this->scope_oznaka( $outlet );
		$other  = false;
		if ( is_array( $outlet ) ) {
			if ( $oznaka === $this->scope_oznaka( null ) ) {
				$other = null;
			}
		} else {
			$place = CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $oznaka );
			if ( is_array( $place ) ) {
				$other = $place;
			}
		}
		if ( false === $other ) {
			return $this->newest_file( $oznaka, $vrsta );
		}

		$pair   = function ( $scope ) use ( $timestamp, $vrsta ) {
			$p = $this->parse_name( $this->legal_filename( '', $timestamp, 1, $scope, $vrsta ) );
			return null === $p ? '' : $p['oblik'] . "\0" . $p['adresa'];
		};
		$theirs = $pair( $other );
		if ( $theirs === $pair( $outlet ) ) {
			return $this->newest_file( $oznaka, $vrsta );
		}
		foreach ( $this->get_archive_files() as $file ) {
			$p = $this->parse_name( $file['name'] );
			if ( null !== $p && $p['oznaka'] === $oznaka && $p['vrsta'] === $vrsta && $p['oblik'] . "\0" . $p['adresa'] !== $theirs ) {
				return $file;
			}
		}

		return null;
	}

	private function all_archive_names() {
		$names = array();
		foreach ( $this->get_archive_files() as $file ) {
			$names[] = $file['name'];
		}
		foreach ( $this->kept_files() as $file ) {
			$names[] = $file['name'];
		}

		return $names;
	}

	private function name_taken( $name ) {
		return in_array( $name, $this->all_archive_names(), true );
	}

	public function next_pohrana( $oznaka, $outlet = null ) {
		$stored  = $this->stored_pohrana( $outlet );
		$highest = 0;
		$codes   = array( $oznaka => true );
		if ( ! is_array( $outlet ) ) {
			$codes[ self::ALL_PLACES ]             = true;
			$codes[ $this->scope_oznaka( null ) ] = true;
		}
		foreach ( $this->all_archive_names() as $name ) {
			if ( isset( $codes[ $this->archive_oznaka_from_name( $name ) ] ) ) {
				$highest = max( $highest, $this->archive_pohrana_from_name( $name ) );
			}
		}

		return max( $stored, $highest + 1 );
	}

	public function stored_pohrana( $outlet = null ) {
		$settings = CX_Sidrena_Settings::instance();
		$old      = is_array( $outlet )
			? $settings->sanitize_pohrana( isset( $outlet['pohrana'] ) ? $outlet['pohrana'] : 1 )
			: $settings->sanitize_pohrana( $settings->get( 'file_pohrana', 1 ) );
		$row      = $this->read_pohrana_row( $this->pohrana_row_name( is_array( $outlet ) && isset( $outlet['id'] ) ? $outlet['id'] : '' ) );

		return max( $old, null === $row ? 0 : $row );
	}

	public function raise_pohrana( $outlet_id, $to ) {
		global $wpdb;

		self::no_db_cache();
		$name = $this->pohrana_row_name( $outlet_id );
		$to   = CX_Sidrena_Settings::instance()->sanitize_pohrana( $to );
		for ( $try = 0; $try < 5; $try++ ) {
			$have = $this->read_pohrana_row( $name );
			if ( null === $have ) {
				$suppress = $wpdb->suppress_errors( true );
				$ins      = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", $name, (string) $to ) );
				$wpdb->suppress_errors( $suppress );
				if ( $ins ) {
					return $to;
				}
				continue;
			}
			if ( $have >= $to ) {
				return $have;
			}
			$done = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) $to, $name, (string) $have ) );
			if ( 1 === (int) $done ) {
				return $to;
			}
		}

		$have = $this->read_pohrana_row( $name );

		return null === $have ? 0 : $have;
	}

	private function read_pohrana_row( $name ) {
		global $wpdb;

		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );

		return null === $value ? null : (int) $value;
	}

	private function pohrana_row_name( $outlet_id ) {
		$id = preg_replace( '/[^a-z0-9]/i', '', (string) $outlet_id );

		return '' === $id ? self::POHRANA_ROW : self::POHRANA_ROW . '.' . strtolower( $id );
	}

	public static function no_db_cache() {
		if ( ! defined( 'DONOTCACHEDB' ) ) {
			define( 'DONOTCACHEDB', true );
		}
	}

	public function archive_public_xml() {
		$meta = CX_Sidrena_Export::instance()->get_public_meta();
		$name = isset( $meta['filename'] ) ? $this->sanitize_archive_name( $meta['filename'] ) : '';
		$path = '' !== $name ? trailingslashit( $this->get_archive_dir() ) . $name : '';
		if ( '' === $path || ! file_exists( $path ) ) {
			return new WP_Error( 'sidrena_xml_archive_source', __( 'The public price list does not exist yet.', 'cx-sidrena' ) );
		}

		return $path;
	}

	public function get_archive_files() {
		$dir   = $this->get_archive_dir();
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return array();
		}

		$found = glob(
			trailingslashit( $dir ) . '*.{xml,csv}',
			defined( 'GLOB_BRACE' ) ? GLOB_BRACE : 0
		);
		if ( ! is_array( $found ) || array() === $found ) {
			$found = array_merge(
				glob( trailingslashit( $dir ) . '*.xml' ) ?: array(),
				glob( trailingslashit( $dir ) . '*.csv' ) ?: array()
			);
		}

		$files = array();
		foreach ( $found as $path ) {
			$base = basename( $path );
			$ext  = strtolower( (string) pathinfo( $base, PATHINFO_EXTENSION ) );
			if ( ! in_array( $ext, array( 'xml', 'csv' ), true ) ) {
				continue;
			}

			$files[] = array(
				'date'  => $this->archive_file_date( $base ),
				'ext'   => $ext,
				'name'  => $base,
				'path'  => $path,
				'url'   => CX_Sidrena_Feed_Files::instance()->get_archive_file_url( $base, $ext ),
				'bytes' => (int) filesize( $path ),
				'stamp' => $this->archive_file_timestamp( $base, $path ),
			);
		}

		usort( $files, array( $this, 'compare_newest_first' ) );

		return $files;
	}

	public function compare_newest_first( $a, $b ) {
		$cmp = (int) $b['stamp'] <=> (int) $a['stamp'];
		if ( 0 !== $cmp ) {
			return $cmp;
		}
		$cmp = $this->archive_pohrana_from_name( $b['name'] ) <=> $this->archive_pohrana_from_name( $a['name'] );
		if ( 0 !== $cmp ) {
			return $cmp;
		}

		return strcmp( $b['name'], $a['name'] );
	}

	public function archive_group_key( $name, $ctx = null ) {
		return $this->owner_group_key( $this->file_owner( $name, $ctx ) );
	}

	private function owner_group_key( $o ) {
		if ( 'legacy' === $o['owner'] ) {
			return 'legacy';
		}
		if ( 'all' === $o['owner'] ) {
			$key = 'all';
		} else {
			$key = 'webshop' === $o['owner'] ? 'webshop' : ( 'place' === $o['owner'] ? 'place:' : 'oznaka:' ) . $o['code'];
		}

		return $key . ( 'usluga' === $o['vrsta'] ? ':usluge' : '' );
	}

	public function owner_context() {
		$settings = CX_Sidrena_Settings::instance();
		$default  = $settings->sanitize_file_part( $settings->default_file_address(), 'webshop' );
		$pairs    = static function ( $oblik, $adresa ) use ( $default ) {
			$out = array( $oblik . "\0" . $adresa => true );
			foreach ( array( $oblik, 'webshop' ) as $o ) {
				foreach ( array( $adresa, $default ) as $a ) {
					if ( '' !== $o && '' !== $a ) {
						$out[ $o . "\0" . $a ] = true;
					}
				}
			}
			return $out;
		};

		$places = array();
		foreach ( CX_Sidrena_Poslovnice::instance()->all() as $row ) {
			$places[ (string) $row['oznaka'] ] = $pairs(
				$settings->sanitize_file_part( isset( $row['oblik'] ) ? $row['oblik'] : '', '' ),
				$settings->sanitize_file_part( isset( $row['adresa'] ) ? $row['adresa'] : '', '' )
			);
		}
		$adresa = $settings->sanitize_file_part( $settings->get( 'file_adresa', '' ), '' );

		return array(
			'web'       => $this->scope_oznaka( null ),
			'web_pairs' => $pairs( $settings->sanitize_file_part( $settings->get( 'file_oblik', 'webshop' ), 'webshop' ), '' !== $adresa ? $adresa : $default ),
			'places'    => $places,
		);
	}

	public function file_owner( $name, $ctx = null ) {
		$p    = $this->parse_name( $name );
		if ( null !== $p && self::ALL_PLACES === $p['oznaka'] ) {
			return array( 'owner' => 'all', 'code' => self::ALL_PLACES, 'vrsta' => $p['vrsta'] );
		}
		$code = null === $p ? '' : CX_Sidrena_Settings::instance()->normalize_oznaka( (string) $p['oznaka'] );
		if ( '' === $code ) {
			return array( 'owner' => 'legacy', 'code' => '', 'vrsta' => 'proizvod' );
		}
		$ctx  = null === $ctx ? $this->owner_context() : $ctx;
		$out  = array( 'owner' => 'oznaka', 'code' => $code, 'vrsta' => $p['vrsta'] );
		if ( ! isset( $ctx['places'][ $code ] ) ) {
			$out['owner'] = $code === $ctx['web'] ? 'webshop' : 'oznaka';
			return $out;
		}

		$pair  = $p['oblik'] . "\0" . $p['adresa'];
		$web   = isset( $ctx['web_pairs'][ $pair ] );
		$place = isset( $ctx['places'][ $code ][ $pair ] );
		if ( $web && $place ) {
			$out['owner'] = $code === $ctx['web'] || '001' === $code ? 'oznaka' : 'place';
		} else {
			$out['owner'] = $web ? 'webshop' : 'place';
		}

		return $out;
	}

	public function archive_oznaka_from_name( $name ) {
		$p = $this->parse_name( $name );

		return null === $p ? '' : (string) $p['oznaka'];
	}

	public function sanitize_archive_date( $date ) {
		$date = is_string( $date ) ? $date : '';
		if ( ! preg_match( '/^(\d{2})-(\d{2})-(\d{4})$/', $date, $match ) ) {
			return '';
		}

		if ( ! checkdate( (int) $match[2], (int) $match[1], (int) $match[3] ) ) {
			return '';
		}

		return $match[1] . '-' . $match[2] . '-' . $match[3];
	}

	public function archive_name_allows_pretty_path( $name ) {
		return (bool) preg_match( '/^[A-Za-z0-9._-]+\.(xml|csv)$/', $name );
	}

	public function sanitize_archive_name( $name ) {
		$name = is_string( $name ) ? $name : '';
		$name = rawurldecode( $name );
		$name = str_replace( '\\', '/', $name );
		$name = basename( $name );

		if ( '' === $name || false !== strpos( $name, '..' ) ) {
			return '';
		}

		if ( $this->archive_name_allows_pretty_path( $name ) ) {
			return $name;
		}

		if ( ! preg_match( '/^[\p{L}\p{N} .,\'_\-:]+\.(xml|csv)$/u', $name ) ) {
			return '';
		}

		if ( strlen( $name ) > 240 ) {
			return '';
		}

		return $name;
	}

	public function archive_file_date( $name ) {
		if ( preg_match( '/_(\d{2})\.(\d{2})\.(\d{4})_\d{2}[:\-]\d{2}\.(xml|csv)$/', $name, $match ) ) {
			return $match[1] . '-' . $match[2] . '-' . $match[3];
		}

		if ( preg_match( '/_(\d{8})_\d{4}\.(xml|csv)$/', $name, $match ) ) {
			$parsed = DateTime::createFromFormat( '!Ymd', $match[1], self::legal_timezone() );
			return $parsed instanceof DateTime ? $parsed->format( 'd-m-Y' ) : $match[1];
		}

		if ( preg_match( '/_(\d{2}-\d{2}-\d{4})\.(xml|csv)$/', $name, $match ) ) {
			return $match[1];
		}

		return '';
	}

	public function archive_file_timestamp( $name, $path ) {
		if ( preg_match( '/_(\d{2})\.(\d{2})\.(\d{4})_(\d{2})[:\-](\d{2})\.(xml|csv)$/', $name, $match ) ) {
			$parsed = DateTime::createFromFormat( '!d.m.Y H:i', $match[1] . '.' . $match[2] . '.' . $match[3] . ' ' . $match[4] . ':' . $match[5], self::legal_timezone() );
			if ( $parsed instanceof DateTime ) {
				return $parsed->getTimestamp();
			}
		}

		if ( preg_match( '/_(\d{8})_(\d{4})\.(xml|csv)$/', $name, $match ) ) {
			$parsed = DateTime::createFromFormat( '!YmdHi', $match[1] . $match[2], self::legal_timezone() );
			if ( $parsed instanceof DateTime ) {
				return $parsed->getTimestamp();
			}
		}

		$legacy = $this->archive_file_date( $name );
		if ( '' !== $legacy ) {
			$stamp = $this->archive_date_timestamp( $legacy );
			if ( $stamp ) {
				return $stamp;
			}
		}

		return file_exists( $path ) ? (int) filemtime( $path ) : 0;
	}

	public function archive_date_timestamp( $date ) {
		$parsed = DateTime::createFromFormat( '!d-m-Y', $date, self::legal_timezone() );
		return $parsed instanceof DateTime ? $parsed->getTimestamp() : 0;
	}

	public function archive_pohrana_from_name( $name ) {
		$p = $this->parse_name( $name );

		return null === $p || '' === $p['oznaka'] ? 0 : (int) $p['pohrana'];
	}

	public function archive_file_oznaka( $name ) {
		return CX_Sidrena_Settings::instance()->normalize_oznaka( $this->archive_oznaka_from_name( $name ) );
	}

	public function public_files( $files = null, $now = null ) {
		$files = null === $files ? $this->get_archive_files() : $files;
		$now   = null === $now ? time() : (int) $now;
		$ctx   = $this->owner_context();
		$order = array_keys( $files );
		usort(
			$order,
			function ( $a, $b ) use ( $files ) {
				return $this->compare_newest_first( $files[ $a ], $files[ $b ] );
			}
		);

		$owners = array();
		$all    = array( 'proizvod' => array(), 'usluga' => array() );
		foreach ( $files as $i => $file ) {
			$owners[ $i ] = $this->file_owner( $file['name'], $ctx );
			if ( 'all' === $owners[ $i ]['owner'] ) {
				$all[ $owners[ $i ]['vrsta'] ][] = $file;
			}
		}

		$next = array();
		$keep = array();
		foreach ( $order as $i ) {
			$file    = $files[ $i ];
			$o       = $owners[ $i ];
			$key     = $this->owner_group_key( $o );
			$by_code = 'legacy' === $key ? $key : $this->owner_group_key( array( 'owner' => 'oznaka' ) + $o );
			$list    = 'legacy' === $key ? '*' : ( 'oznaka' === $o['owner'] ? $by_code : $key );
			$by      = isset( $next[ $list ] ) ? $next[ $list ] : null;
			if ( 'all' === $o['owner'] ) {
				$web = 'usluga' === $o['vrsta'] ? 'webshop:usluge' : 'webshop';
				$by  = isset( $next[ $web ] ) && ( null === $by || $next[ $web ] < $by ) ? $next[ $web ] : $by;
			} elseif ( 'legacy' !== $key ) {
				$za = $this->all_places_after( $file, $all[ $o['vrsta'] ] );
				$by = null !== $za && ( null === $by || $za < $by ) ? $za : $by;
			}
			if ( null === $by || $now < $this->public_until( $by ) ) {
				$keep[ $i ] = true;
			}
			foreach ( array_unique( array( $key, $by_code, '*' ) ) as $k ) {
				$next[ $k ] = (int) $file['stamp'];
			}
		}

		$out = array();
		foreach ( $files as $i => $file ) {
			if ( isset( $keep[ $i ] ) ) {
				$out[] = $file;
			}
		}

		return $out;
	}

	private function all_places_after( $file, $all ) {
		$first = null;
		foreach ( $all as $za ) {
			$after = (int) $za['stamp'] > (int) $file['stamp'];
			if ( ! $after && (int) $za['stamp'] === (int) $file['stamp'] && isset( $za['path'], $file['path'] ) && is_file( $za['path'] ) && is_file( $file['path'] ) ) {
				$after = filemtime( $za['path'] ) > filemtime( $file['path'] );
			}
			if ( $after && ( null === $first || (int) $za['stamp'] < $first ) ) {
				$first = (int) $za['stamp'];
			}
		}

		return $first;
	}

	public function mark_switch( $on ) {
		$seen  = array();
		$names = array();
		foreach ( $this->get_archive_files() as $file ) {
			$key = $this->name_key( $file['name'] );
			if ( ! isset( $seen[ $key ] ) ) {
				$seen[ $key ] = true;
				$names[]      = $file['name'];
			}
		}
		update_option( self::SWITCH_OPTION, array( 'at' => time(), 'on' => (bool) $on, 'names' => $names ), false );
	}

	private function switched_from( $name ) {
		$switch = get_option( self::SWITCH_OPTION, array() );

		return is_array( $switch ) && isset( $switch['names'] ) && in_array( $name, (array) $switch['names'], true );
	}

	public function is_public( $name ) {
		foreach ( $this->public_files() as $file ) {
			if ( $file['name'] === $name ) {
				return true;
			}
		}

		return false;
	}

	private function public_until( $replaced ) {
		$day = new DateTime( '@' . (int) $replaced );
		$day->setTimezone( self::legal_timezone() );
		$day->setTime( 0, 0, 0 );
		$day->modify( '+' . ( self::PUBLIC_DAYS + 1 ) . ' days' );

		return $day->getTimestamp();
	}

	public function kept_dir( $create = false ) {
		$base = CX_Sidrena_Feed_Files::instance()->get_public_dir();
		if ( '' === $base ) {
			return '';
		}

		if ( $create ) {
			CX_Sidrena_Feed_Files::instance()->ensure_dir_index( $base );
		}

		$found = glob( trailingslashit( $base ) . self::KEPT_PREFIX . '*', defined( 'GLOB_ONLYDIR' ) ? GLOB_ONLYDIR : 0 );
		if ( is_array( $found ) && array() !== $found ) {
			sort( $found );
			foreach ( $found as $dir ) {
				if ( is_dir( $dir ) ) {
					return $dir;
				}
			}
		}

		if ( ! $create ) {
			return '';
		}

		$dir = trailingslashit( $base ) . self::KEPT_PREFIX . strtolower( wp_generate_password( 20, false ) );
		if ( ! wp_mkdir_p( $dir ) ) {
			return '';
		}
		file_put_contents( $dir . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
		file_put_contents( $dir . '/web.config', "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n" );
		file_put_contents( $dir . '/index.php', "<?php\n// Silence.\n" );

		return $dir;
	}

	public function move_old() {
		$files  = $this->get_archive_files();
		$public = array();
		foreach ( $this->public_files( $files ) as $file ) {
			$public[ $file['name'] ] = true;
		}

		$moved = 0;
		$dir   = '';
		foreach ( $files as $file ) {
			if ( isset( $public[ $file['name'] ] ) ) {
				continue;
			}
			if ( '' === $dir ) {
				$dir = $this->kept_dir( true );
				if ( '' === $dir ) {
					return $moved;
				}
			}
			$moved += $this->keep_one( $file['path'], $dir ) ? 1 : 0;
		}

		return $moved;
	}

	private function keep_one( $path, $dir ) {
		$body = file_get_contents( $path );
		if ( ! is_string( $body ) ) {
			return false;
		}

		$sha  = hash( 'sha256', $body );
		$gz   = function_exists( 'gzencode' ) && function_exists( 'gzdecode' );
		$dest = trailingslashit( $dir ) . basename( $path ) . ( $gz ? '.gz' : '' );
		$ff   = CX_Sidrena_Feed_Files::instance();

		if ( file_exists( $dest ) ) {
			$ok = $sha === $this->kept_sha( $dest );
		} else {
			$ok = false !== $ff->write_atomic( $dest, $gz ? gzencode( $body, 9 ) : $body ) && $sha === $this->kept_sha( $dest );
			if ( ! $ok && file_exists( $dest ) ) {
				wp_delete_file( $dest );
			}
		}

		if ( ! $ok ) {
			CX_Sidrena_Plugin::log_exception( new RuntimeException( 'CX Sidrena: an archive file was not moved, its kept copy did not read back the same: ' . basename( $path ) ) );
			return false;
		}

		wp_delete_file( $path );

		return ! file_exists( $path );
	}

	private function kept_sha( $path ) {
		$body = $this->kept_body( $path );

		return is_string( $body ) ? hash( 'sha256', $body ) : '';
	}

	private function kept_body( $path ) {
		$raw = file_get_contents( $path );
		if ( ! is_string( $raw ) ) {
			return false;
		}
		if ( '.gz' !== substr( $path, -3 ) ) {
			return $raw;
		}

		return function_exists( 'gzdecode' ) ? @gzdecode( $raw ) : false;
	}

	public function kept_files() {
		$dir = $this->kept_dir();
		if ( '' === $dir ) {
			return array();
		}

		$found = array_merge(
			glob( trailingslashit( $dir ) . '*.xml' ) ?: array(),
			glob( trailingslashit( $dir ) . '*.csv' ) ?: array(),
			glob( trailingslashit( $dir ) . '*.xml.gz' ) ?: array(),
			glob( trailingslashit( $dir ) . '*.csv.gz' ) ?: array()
		);

		$files = array();
		foreach ( $found as $path ) {
			$gz   = '.gz' === substr( $path, -3 );
			$name = basename( $path, $gz ? '.gz' : '' );
			$size = (int) filesize( $path );
			if ( $gz && $size >= 18 ) {
				$fh = fopen( $path, 'rb' );
				if ( $fh ) {
					fseek( $fh, -4, SEEK_END );
					$tail = unpack( 'V', (string) fread( $fh, 4 ) );
					fclose( $fh );
					$size = is_array( $tail ) ? (int) $tail[1] : $size;
				}
			}
			$files[] = array(
				'name'  => $name,
				'path'  => $path,
				'date'  => $this->archive_file_date( $name ),
				'stamp' => $this->archive_file_timestamp( $name, $path ),
				'bytes' => $size,
				'ext'   => strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) ),
			);
		}

		usort(
			$files,
			function ( $a, $b ) {
				$cmp = $b['stamp'] <=> $a['stamp'];
				return 0 !== $cmp ? $cmp : $this->archive_pohrana_from_name( $b['name'] ) <=> $this->archive_pohrana_from_name( $a['name'] );
			}
		);

		return $files;
	}

	public function kept_months() {
		$months = array();
		foreach ( $this->kept_files() as $file ) {
			$months[ $file['stamp'] ? self::legal_date( 'Y-m', $file['stamp'] ) : '0000-00' ][] = $file;
		}
		krsort( $months );

		return $months;
	}

	public function read_kept( $name ) {
		$name = $this->sanitize_archive_name( $name );
		foreach ( '' !== $name ? $this->kept_files() : array() as $file ) {
			if ( $file['name'] === $name ) {
				$body = $this->kept_body( $file['path'] );
				if ( is_string( $body ) ) {
					return $body;
				}
				break;
			}
		}

		return new WP_Error( 'cx_sidrena_kept_missing', __( 'Archive price list not found.', 'cx-sidrena' ) );
	}

	public static function keep_days() {
		return CX_Sidrena_Settings::instance()->sanitize_keep_days( CX_Sidrena_Settings::instance()->get( 'archive_keep_days', CX_Sidrena_Settings::KEEP_DAYS_DEFAULT ) );
	}

	public function purge_kept( $now = null ) {
		$days = self::keep_days();
		if ( 0 === $days ) {
			return 0;
		}

		$limit = new DateTime( '@' . ( null === $now ? time() : (int) $now ) );
		$limit->setTimezone( self::legal_timezone() );
		$limit->setTime( 0, 0, 0 );
		$limit->modify( '-' . $days . ' days' );

		$deleted = 0;
		foreach ( $this->kept_files() as $file ) {
			if ( $file['stamp'] > 0 && $file['stamp'] < $limit->getTimestamp() ) {
				wp_delete_file( $file['path'] );
				$deleted += file_exists( $file['path'] ) ? 0 : 1;
			}
		}

		return $deleted;
	}

	public function maintain() {
		$this->move_old();
		$this->purge_kept();
	}

	public static function kept_url( $name ) {
		return wp_nonce_url( add_query_arg( array( 'action' => self::KEPT_ACTION, 'name' => rawurlencode( $name ) ), admin_url( 'admin-post.php' ) ), self::KEPT_ACTION );
	}

	public static function download_kept() {
		check_admin_referer( self::KEPT_ACTION );
		if ( ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'cx-sidrena' ), '', array( 'response' => 403 ) );
		}

		$name = isset( $_GET['name'] ) ? (string) wp_unslash( $_GET['name'] ) : '';
		$body = self::instance()->read_kept( $name );
		if ( is_wp_error( $body ) ) {
			wp_die( esc_html( $body->get_error_message() ), '', array( 'response' => 404, 'back_link' => true ) );
		}

		$name = self::instance()->sanitize_archive_name( $name );
		nocache_headers();
		CX_Sidrena_Page_Cache::raw_response();
		header( 'Content-Type: ' . ( 'csv' === strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) ) ? 'text/csv' : 'application/xml' ) . '; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . str_replace( array( '"', "\r", "\n" ), '', $name ) . '"; filename*=UTF-8\'\'' . rawurlencode( $name ) );
		header( 'Content-Length: ' . strlen( $body ) );
		echo $body;
		exit;
	}

	public function get_archive_embed_html( $oznaka = '' ) {
		$files  = $this->public_files();
		$oznaka = CX_Sidrena_Settings::instance()->normalize_oznaka( $oznaka );
		if ( '' !== $oznaka ) {
			$ctx     = $this->owner_context();
			$both    = $oznaka === $ctx['web'] && isset( $ctx['places'][ $oznaka ] );
			$want    = $oznaka === $ctx['web'] ? 'webshop' : ( isset( $ctx['places'][ $oznaka ] ) ? 'place' : 'oznaka' );
			$matched = array();
			foreach ( $files as $file ) {
				$o = $this->file_owner( isset( $file['name'] ) ? (string) $file['name'] : '', $ctx );
				if ( 'legacy' === $o['owner'] ) {
					continue;
				}
				if ( 'all' === $o['owner'] || ( $both ? $o['code'] === $oznaka : ( $o['owner'] === $want && ( 'webshop' === $want || $o['code'] === $oznaka ) ) ) ) {
					$matched[] = $file;
				}
			}
			$files = $matched;
		}

		if ( array() === $files ) {
			return '<p class="sidrena-arhiva-empty">' . esc_html__( 'The archive is empty.', 'cx-sidrena' ) . '</p>';
		}

		$html = '<ol class="sidrena-arhiva">';
		foreach ( $files as $file ) {
			$stamp = isset( $file['stamp'] ) ? (int) $file['stamp'] : 0;
			$label = $stamp ? self::legal_date( 'd.m.Y. H:i', $stamp ) : ( isset( $file['date'] ) ? (string) $file['date'] : '' );
			$name  = isset( $file['name'] ) ? (string) $file['name'] : '';
			$url   = isset( $file['url'] ) ? (string) $file['url'] : '';
			$html .= '<li><a href="' . esc_url( $url ) . '">' . esc_html( $name ) . '</a>';
			if ( '' !== $label ) {
				$html .= '<span>' . esc_html( $label ) . '</span>';
			}
			$html .= '</li>';
		}
		$html .= '</ol>';

		return $html;
	}

	public function get_outlet_meta( $oznaka ) {
		$oznaka = CX_Sidrena_Settings::instance()->normalize_oznaka( $oznaka );
		$stored = CX_Sidrena_Export::instance()->get_public_meta();
		if ( '' === $oznaka || empty( $stored['outlets'] ) || ! is_array( $stored['outlets'] ) ) {
			return array();
		}

		if ( isset( $stored['outlets'][ $oznaka ] ) && is_array( $stored['outlets'][ $oznaka ] ) ) {
			return $stored['outlets'][ $oznaka ];
		}

		return array();
	}
}
