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
		$shop  = CX_Sidrena_Settings::instance();
		$ext   = '' === $format ? CX_Sidrena_Feed_Files::instance()->export_format() : CX_Sidrena_Feed_Files::instance()->sanitize_ext( $format );
		$zone  = self::legal_timezone();
		$when  = $timestamp > 0 ? new DateTime( '@' . (int) $timestamp ) : new DateTime( 'now', $zone );
		$when->setTimezone( $zone );

		$all = self::ALL_PLACES === $outlet;
		if ( $all ) {
			$place = array( self::ALL_PLACES );
		} elseif ( is_array( $outlet ) ) {
			$place = array(
				$shop->sanitize_file_part( $outlet['oblik'] ?? '', '' ),
				$shop->sanitize_file_part( $outlet['adresa'] ?? '', '' ),
				$shop->normalize_oznaka( $outlet['oznaka'] ?? '' ),
			);
		} else {
			$place = array(
				$shop->sanitize_file_part( $shop->get( 'file_oblik', 'webshop' ), 'webshop' ),
				$shop->sanitize_file_part( $shop->get( 'file_adresa', '' ), '' ),
				$shop->normalize_oznaka( $shop->get( 'file_oznaka', '001' ) ),
			);
		}
		$number = $pohrana > 0 ? (int) $pohrana : $this->next_pohrana( $this->scope_oznaka( $outlet ), $outlet );
		if ( ! $all ) {
			if ( '' === $place[1] && ! is_array( $outlet ) ) {
				$place[1] = $shop->sanitize_file_part( $shop->default_file_address(), 'webshop' );
			}
			if ( '' === $place[2] ) {
				$place[2] = '001';
			}
		}

		$parts = array_merge( $place, array( self::vrsta_token( $vrsta ), (string) $number, $when->format( 'Ymd' ), $when->format( 'Hi' ) ) );
		$id    = $shop->legal_id();
		if ( '' !== $id ) {
			array_unshift( $parts, $id );
		}

		return implode( '_', $parts ) . '.' . $ext;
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
		$compact = preg_match( '/^\d{8}$/', $parts[4] ) && preg_match( '/^\d{4}$/', $parts[5] );
		$dotted  = preg_match( '/^\d{2}\.\d{2}\.\d{4}$/', $parts[4] ) && preg_match( '/^\d{2}[:\-]\d{2}$/', $parts[5] );
		if ( ! $compact && ! $dotted ) {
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
		$windows = '\\' === DIRECTORY_SEPARATOR;

		return $windows && false !== strpos( $filename, ':' ) ? str_replace( ':', '-', $filename ) : $filename;
	}

	public function published_filename( $format = '' ) {
		$published = CX_Sidrena_Export::instance()->get_public_meta();
		$name      = ! empty( $published['filename'] ) && is_string( $published['filename'] ) ? $this->sanitize_archive_name( $published['filename'] ) : '';
		if ( '' !== $name ) {
			return $name;
		}

		return $this->legal_filename( $format, empty( $published['generated'] ) ? 0 : (int) $published['generated'] );
	}

	public function get_archive_dir() {
		$base = CX_Sidrena_Feed_Files::instance()->get_public_dir();

		return '' === $base ? '' : trailingslashit( $base ) . 'arhiva';
	}

	public function publish( $body, $format, $outlet = null, $timestamp = 0, $vrsta = 'proizvod', $pohrana = 0, $live = '' ) {
		$ff        = CX_Sidrena_Feed_Files::instance();
		$format    = $ff->sanitize_ext( $format );
		$timestamp = $timestamp > 0 ? (int) $timestamp : time();
		$folder    = $this->get_archive_dir();
		if ( '' === $folder || ! wp_mkdir_p( $folder ) ) {
			return new WP_Error( 'sidrena_xml_archive_mkdir', __( 'The archive folder could not be made on this server.', 'cx-sidrena' ) );
		}

		$guard = trailingslashit( $folder ) . 'index.php';
		if ( ! file_exists( $guard ) ) {
			file_put_contents( $guard, "<?php\ndefined( 'ABSPATH' ) || exit;\n" );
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
					return new WP_Error( 'sidrena_xml_write', __( 'Saving the public price list file failed.', 'cx-sidrena' ) );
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
		$fresh   = $this->legal_filename( $format, $timestamp, $pohrana, $outlet, $vrsta );
		for ( $tries = 0; $this->name_taken( $fresh ) && $tries < 1000; $tries++ ) {
			++$pohrana;
			$fresh = $this->legal_filename( $format, $timestamp, $pohrana, $outlet, $vrsta );
		}
		if ( $this->name_taken( $fresh ) ) {
			return new WP_Error( 'sidrena_xml_archive_copy', __( 'The price list could not be saved to the archive.', 'cx-sidrena' ) );
		}

		$path    = trailingslashit( $folder ) . $fresh;
		$written = $ff->write_atomic( $path, $body );
		if ( false === $written ) {
			return new WP_Error( 'sidrena_xml_archive_copy', __( 'The price list could not be saved to the archive.', 'cx-sidrena' ) );
		}
		if ( ! $ff->copy_atomic( $path, $live ) ) {
			return new WP_Error( 'sidrena_xml_write', __( 'Saving the public price list file failed.', 'cx-sidrena' ) );
		}

		$this->raise_pohrana( is_array( $outlet ) && isset( $outlet['id'] ) ? $outlet['id'] : '', $pohrana + 1 );

		$this->move_old();

		return array(
			'filename'  => $fresh,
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
		$shop = CX_Sidrena_Settings::instance();
		$code = $shop->normalize_oznaka( is_array( $outlet ) ? ( $outlet['oznaka'] ?? '' ) : $shop->get( 'file_oznaka', '001' ) );

		return '' === $code ? '001' : $code;
	}

	public function newest_file( $oznaka, $vrsta = 'proizvod' ) {
		foreach ( $this->get_archive_files() as $entry ) {
			$p = $this->parse_name( $entry['name'] );
			if ( null !== $p && $p['oznaka'] === $oznaka && $p['vrsta'] === $vrsta ) {
				return $entry;
			}
		}

		return null;
	}

	private function newest_of_list( $outlet, $vrsta, $timestamp ) {
		if ( self::ALL_PLACES === $outlet ) {
			return $this->newest_file( self::ALL_PLACES, $vrsta );
		}
		$oznaka   = $this->scope_oznaka( $outlet );
		$is_place = is_array( $outlet );
		if ( $is_place ) {
			$other = $oznaka === $this->scope_oznaka( null ) ? null : false;
		} else {
			$place = CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $oznaka );
			$other = is_array( $place ) ? $place : false;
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
		foreach ( $this->get_archive_files() as $entry ) {
			$p = $this->parse_name( $entry['name'] );
			if ( null !== $p && $p['oznaka'] === $oznaka && $p['vrsta'] === $vrsta && $p['oblik'] . "\0" . $p['adresa'] !== $theirs ) {
				return $entry;
			}
		}

		return null;
	}

	private function all_archive_names() {
		$names = array();
		foreach ( $this->get_archive_files() as $entry ) {
			$names[] = $entry['name'];
		}
		foreach ( $this->kept_files() as $entry ) {
			$names[] = $entry['name'];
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
		$shared  = ! is_array( $outlet );
		if ( $shared ) {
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
		$shop = CX_Sidrena_Settings::instance();
		$old  = $shop->sanitize_pohrana( is_array( $outlet ) ? ( $outlet['pohrana'] ?? 1 ) : $shop->get( 'file_pohrana', 1 ) );
		$row  = $this->read_pohrana_row( $this->pohrana_row_name( is_array( $outlet ) ? ( $outlet['id'] ?? '' ) : '' ) );

		return max( $old, (int) $row );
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
			if ( (int) $have >= $to ) {
				return (int) $have;
			}
			$done = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) $to, $name, $have ) );
			if ( 1 === (int) $done ) {
				return $to;
			}
		}

		return (int) $this->read_pohrana_row( $name );
	}

	private function read_pohrana_row( $name ) {
		global $wpdb;

		$found = $wpdb->get_row( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );

		return is_object( $found ) ? (string) $found->option_value : null;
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
		$published = CX_Sidrena_Export::instance()->get_public_meta();
		$name      = isset( $published['filename'] ) ? $this->sanitize_archive_name( $published['filename'] ) : '';
		$path      = '' !== $name ? trailingslashit( $this->get_archive_dir() ) . $name : '';
		if ( '' === $path || ! file_exists( $path ) ) {
			return new WP_Error( 'sidrena_xml_archive_source', __( 'There is no public price list yet.', 'cx-sidrena' ) );
		}

		return $path;
	}

	public function get_archive_files() {
		$folder = $this->get_archive_dir();
		if ( '' === $folder || ! is_dir( $folder ) ) {
			return array();
		}

		$files = array();
		foreach ( cx_sidrena_dir_list( trailingslashit( $folder ), array( '*.xml', '*.csv' ) ) as $path ) {
			$name = basename( $path );
			$ext  = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );
			if ( 'xml' !== $ext && 'csv' !== $ext ) {
				continue;
			}
			$date   = $this->archive_file_date( $name );
			$url    = CX_Sidrena_Feed_Files::instance()->get_archive_file_url( $name, $ext );
			$bytes  = (int) filesize( $path );
			$stamp  = $this->archive_file_timestamp( $name, $path );
			$files[] = compact( 'date', 'ext', 'name', 'path', 'url', 'bytes', 'stamp' );
		}

		usort( $files, array( $this, 'compare_newest_first' ) );

		return $files;
	}

	public function compare_newest_first( $a, $b ) {
		return ( (int) $b['stamp'] <=> (int) $a['stamp'] )
			?: ( $this->archive_pohrana_from_name( $b['name'] ) <=> $this->archive_pohrana_from_name( $a['name'] ) )
			?: strcmp( $b['name'], $a['name'] );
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
		$shop    = CX_Sidrena_Settings::instance();
		$default = $shop->sanitize_file_part( $shop->default_file_address(), 'webshop' );
		$pairs   = static function ( $oblik, $adresa ) use ( $default ) {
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
				$shop->sanitize_file_part( isset( $row['oblik'] ) ? $row['oblik'] : '', '' ),
				$shop->sanitize_file_part( isset( $row['adresa'] ) ? $row['adresa'] : '', '' )
			);
		}
		$adresa = $shop->sanitize_file_part( $shop->get( 'file_adresa', '' ), '' );

		return array(
			'web'       => $this->scope_oznaka( null ),
			'web_pairs' => $pairs( $shop->sanitize_file_part( $shop->get( 'file_oblik', 'webshop' ), 'webshop' ), '' !== $adresa ? $adresa : $default ),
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
		if ( ! is_string( $date ) || ! preg_match( '/^(\d{2})-(\d{2})-(\d{4})$/', $date, $part ) ) {
			return '';
		}

		return checkdate( (int) $part[2], (int) $part[1], (int) $part[3] ) ? $part[1] . '-' . $part[2] . '-' . $part[3] : '';
	}

	public function archive_name_allows_pretty_path( $name ) {
		return 1 === preg_match( '/^[A-Za-z0-9._-]+\.(xml|csv)$/', $name );
	}

	public function sanitize_archive_name( $name ) {
		$base = basename( str_replace( '\\', '/', rawurldecode( is_string( $name ) ? $name : '' ) ) );
		if ( '' === $base || false !== strpos( $base, '..' ) ) {
			return '';
		}
		if ( $this->archive_name_allows_pretty_path( $base ) ) {
			return $base;
		}
		$ours = 1 === preg_match( '/^[\p{L}\p{N} .,\'_\-:]+\.(xml|csv)$/u', $base ) && strlen( $base ) <= 240;

		return $ours ? $base : '';
	}

	public function archive_file_date( $name ) {
		if ( preg_match( '/_(\d{2})\.(\d{2})\.(\d{4})_\d{2}[:\-]\d{2}\.(xml|csv)$/', $name, $m ) ) {
			return implode( '-', array( $m[1], $m[2], $m[3] ) );
		}
		if ( preg_match( '/_(\d{8})_\d{4}\.(xml|csv)$/', $name, $m ) ) {
			$day = DateTime::createFromFormat( '!Ymd', $m[1], self::legal_timezone() );

			return false === $day ? $m[1] : $day->format( 'd-m-Y' );
		}

		return preg_match( '/_(\d{2}-\d{2}-\d{4})\.(xml|csv)$/', $name, $m ) ? $m[1] : '';
	}

	public function archive_file_timestamp( $name, $path ) {
		$minute = false;
		if ( preg_match( '/_(\d{2})\.(\d{2})\.(\d{4})_(\d{2})[:\-](\d{2})\.(xml|csv)$/', $name, $m ) ) {
			$minute = DateTime::createFromFormat( '!d.m.Y H:i', "{$m[1]}.{$m[2]}.{$m[3]} {$m[4]}:{$m[5]}", self::legal_timezone() );
		}
		if ( false === $minute && preg_match( '/_(\d{8})_(\d{4})\.(xml|csv)$/', $name, $m ) ) {
			$minute = DateTime::createFromFormat( '!YmdHi', $m[1] . $m[2], self::legal_timezone() );
		}
		if ( false !== $minute ) {
			return $minute->getTimestamp();
		}

		$day   = $this->archive_file_date( $name );
		$stamp = '' === $day ? 0 : $this->archive_date_timestamp( $day );

		return $stamp ? $stamp : ( file_exists( $path ) ? (int) filemtime( $path ) : 0 );
	}

	public function archive_date_timestamp( $date ) {
		$day = DateTime::createFromFormat( '!d-m-Y', $date, self::legal_timezone() );

		return false === $day ? 0 : $day->getTimestamp();
	}

	public function archive_pohrana_from_name( $name ) {
		$p = $this->parse_name( $name );

		return null === $p || '' === $p['oznaka'] ? 0 : (int) $p['pohrana'];
	}

	public function archive_file_oznaka( $name ) {
		$shop = CX_Sidrena_Settings::instance();

		return $shop->normalize_oznaka( $this->archive_oznaka_from_name( $name ) );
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
		foreach ( $this->get_archive_files() as $entry ) {
			$key = $this->name_key( $entry['name'] );
			if ( ! isset( $seen[ $key ] ) ) {
				$seen[ $key ] = true;
				$names[]      = $entry['name'];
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

		$found = cx_sidrena_dir_list( trailingslashit( $base ), array( self::KEPT_PREFIX . '*' ), true );
		if ( is_array( $found ) && array() !== $found ) {
			sort( $found );
			foreach ( $found as $kept ) {
				if ( is_dir( $kept ) ) {
					return $kept;
				}
			}
		}

		if ( ! $create ) {
			return '';
		}

		$kept = trailingslashit( $base ) . self::KEPT_PREFIX . strtolower( wp_generate_password( 20, false ) );
		if ( ! wp_mkdir_p( $kept ) ) {
			return '';
		}
		file_put_contents( $kept . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
		file_put_contents( $kept . '/web.config', "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n" );
		file_put_contents( $kept . '/index.php', "<?php\n// Silence.\n" );

		return $kept;
	}

	public function move_old() {
		$all  = $this->get_archive_files();
		$live = array();
		foreach ( $this->public_files( $all ) as $file ) {
			$live[ $file['name'] ] = true;
		}

		$old = array();
		foreach ( $all as $file ) {
			if ( ! isset( $live[ $file['name'] ] ) ) {
				$old[] = $file['path'];
			}
		}
		if ( array() === $old ) {
			return 0;
		}

		$kept = $this->kept_dir( true );
		if ( '' === $kept ) {
			return 0;
		}

		$moved = 0;
		foreach ( $old as $path ) {
			$moved += $this->keep_one( $path, $kept ) ? 1 : 0;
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
		$kept = $this->kept_dir();
		if ( '' === $kept ) {
			return array();
		}

		$found = cx_sidrena_dir_list( trailingslashit( $kept ), array( '*.xml', '*.csv', '*.xml.gz', '*.csv.gz' ) );

		$list = array();
		foreach ( $found as $kept_path ) {
			$gz   = '.gz' === substr( $kept_path, -3 );
			$name = basename( $kept_path, $gz ? '.gz' : '' );
			$size = (int) filesize( $kept_path );
			if ( $gz && $size >= 18 ) {
				$fh = fopen( $kept_path, 'rb' );
				if ( $fh ) {
					fseek( $fh, -4, SEEK_END );
					$tail = unpack( 'V', (string) fread( $fh, 4 ) );
					fclose( $fh );
					$size = is_array( $tail ) ? (int) $tail[1] : $size;
				}
			}
			$list[] = array(
				'name'  => $name,
				'path'  => $kept_path,
				'date'  => $this->archive_file_date( $name ),
				'stamp' => $this->archive_file_timestamp( $name, $kept_path ),
				'bytes' => $size,
				'ext'   => strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) ),
			);
		}

		usort(
			$list,
			function ( $a, $b ) {
				return ( $b['stamp'] <=> $a['stamp'] ) ?: ( $this->archive_pohrana_from_name( $b['name'] ) <=> $this->archive_pohrana_from_name( $a['name'] ) );
			}
		);

		return $list;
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

		return new WP_Error( 'cx_sidrena_kept_missing', __( 'The requested price list is not in the archive.', 'cx-sidrena' ) );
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
		$list = $this->public_files();
		$code = CX_Sidrena_Settings::instance()->normalize_oznaka( $oznaka );
		if ( '' !== $code ) {
			$ctx   = $this->owner_context();
			$web   = $code === $ctx['web'];
			$place = isset( $ctx['places'][ $code ] );
			$list  = array_values(
				array_filter(
					$list,
					function ( $entry ) use ( $code, $ctx, $web, $place ) {
						$o = $this->file_owner( isset( $entry['name'] ) ? (string) $entry['name'] : '', $ctx );
						if ( 'legacy' === $o['owner'] ) {
							return false;
						}
						if ( 'all' === $o['owner'] ) {
							return true;
						}
						if ( $web && $place ) {
							return $o['code'] === $code;
						}
						if ( $web ) {
							return 'webshop' === $o['owner'];
						}
						return ( $place ? 'place' : 'oznaka' ) === $o['owner'] && $o['code'] === $code;
					}
				)
			);
		}

		if ( array() === $list ) {
			return '<p class="sidrena-arhiva-empty">' . esc_html__( 'The archive has no price lists yet.', 'cx-sidrena' ) . '</p>';
		}

		$items = '';
		foreach ( $list as $entry ) {
			$when   = isset( $entry['stamp'] ) ? (int) $entry['stamp'] : 0;
			$label  = $when ? self::legal_date( 'd.m.Y. H:i', $when ) : ( isset( $entry['date'] ) ? (string) $entry['date'] : '' );
			$items .= '<li><a href="' . esc_url( isset( $entry['url'] ) ? (string) $entry['url'] : '' ) . '">'
				. esc_html( isset( $entry['name'] ) ? (string) $entry['name'] : '' ) . '</a>'
				. ( '' !== $label ? '<span>' . esc_html( $label ) . '</span>' : '' ) . '</li>';
		}

		return '<ol class="sidrena-arhiva">' . $items . '</ol>';
	}

	public function get_outlet_meta( $oznaka ) {
		$code   = CX_Sidrena_Settings::instance()->normalize_oznaka( $oznaka );
		$places = CX_Sidrena_Export::instance()->get_public_meta()['outlets'] ?? null;
		$row    = '' !== $code && is_array( $places ) ? ( $places[ $code ] ?? null ) : null;

		return is_array( $row ) ? $row : array();
	}
}
