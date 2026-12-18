<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Data_Store {

	const VERSION = 1;

	const VERSION_OPTION = 'cx_sidrena_data_version';

	const RETRY_ROW = 'cx_sidrena_data_version.retry';

	const RETRY_WAIT = 3600;

	const ORPHAN_AGE = 300;

	const READ_ROWS = 1000;

	const INSERT_BYTES = 65536;

	const WRITE_TRIES = 5;

	const GENS = 'cx_sidrena_data_gens';

	const LISTS = array(
		'catalog' => array(
			'option'  => 'cx_sidrena_catalog',
			'pointer' => 'cx_sidrena_catalog_gen',
			'table'   => 'cx_sidrena_catalog_rows',
			'keys'    => array( 'id', 'naziv', 'sku', 'marka', 'barkod', 'url', 'cijena_redovna', 'cijena_akcijska', 'sidrena_cijena', 'dostupnost', 'cjm', 'cjm_suffix', 'naziv_posebnog_oblika', 'jedinica_mjere', 'cijena_jedinice_mjere', 'vrsta', 'sidrena_datum', 'poslovnica', 'dodano', 'bazna_auto', 'od_prije', 'tekst' ),
		),
		'upit'    => array(
			'option'  => 'cx_sidrena_upit',
			'pointer' => 'cx_sidrena_upit_gen',
			'table'   => 'cx_sidrena_upit_rows',
			'keys'    => array( 'id', 'naziv', 'kriteriji', 'poslovnica', 'vrsta', 'tekst' ),
		),
	);

	private static $where = array();

	public static function register() {
		add_action( 'plugins_loaded', array( __CLASS__, 'maybe_install' ), 1 );
		foreach ( array( 'added_option', 'updated_option', 'deleted_option' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'on_option' ), 10, 1 );
		}
	}

	public static function on_option( $name ) {
		foreach ( self::LISTS as $list ) {
			if ( $name === $list['option'] || $name === $list['pointer'] ) {
				self::forget();
				return;
			}
		}
	}

	public static function table( $name ) {
		global $wpdb;

		return $wpdb->prefix . $name;
	}

	public static function ready() {
		return (int) get_option( self::VERSION_OPTION, 0 ) >= self::VERSION;
	}

	public static function maybe_install() {
		if ( ! self::ready() && ! self::waiting() ) {
			self::install();
		}
	}

	public static function ensure() {
		if ( self::ready() ) {
			return true;
		}

		return ! self::waiting() && self::install();
	}

	private static function waiting() {
		global $wpdb;
		$at = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::RETRY_ROW ) );
		if ( null === $at ) {
			return false;
		}
		$at = (int) $at;

		return $at <= time() && time() - $at < self::RETRY_WAIT;
	}

	public static function install() {
		global $wpdb;
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		$charset = $wpdb->get_charset_collate();
		$gens    = self::table( self::GENS );
		$sql = array(
			"CREATE TABLE {$gens} (
gen bigint(20) unsigned NOT NULL auto_increment,
lista varchar(16) NOT NULL default '',
kind varchar(16) NOT NULL default '',
made bigint(20) NOT NULL default 0,
rows_n bigint(20) NOT NULL default 0,
sha varchar(64) NOT NULL default '',
bytes bigint(20) NOT NULL default 0,
PRIMARY KEY  (gen),
KEY lista (lista)
) {$charset};",
		);
		foreach ( self::LISTS as $list ) {
			$columns = '';
			foreach ( $list['keys'] as $key ) {
				$columns .= "{$key} longtext NULL,\n";
			}
			$sql[] = 'CREATE TABLE ' . self::table( $list['table'] ) . " (\ngen bigint(20) unsigned NOT NULL,\npos bigint(20) unsigned NOT NULL,\n{$columns}PRIMARY KEY  (gen,pos)\n) {$charset};";
		}

		$quiet = $wpdb->suppress_errors( true );
		dbDelta( $sql );
		$made = self::exists( $gens );
		foreach ( self::LISTS as $list ) {
			$made = $made && self::exists( self::table( $list['table'] ) );
		}
		$wpdb->suppress_errors( $quiet );

		if ( ! $made ) {
			$now = (string) time();
			if ( ! $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", $now, self::RETRY_ROW ) ) ) {
				$quiet = $wpdb->suppress_errors( true );
				$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, %s )", self::RETRY_ROW, $now, self::autoload_off() ) );
				$wpdb->suppress_errors( $quiet );
			}
			return false;
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::RETRY_ROW ) );
		update_option( self::VERSION_OPTION, self::VERSION, true );

		return true;
	}

	private static function exists( $name ) {
		global $wpdb;

		return $name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) );
	}

	public static function autoload_off() {
		return function_exists( 'wp_determine_option_autoload_value' ) ? 'off' : 'no';
	}

	public static function def( $list ) {
		if ( ! isset( self::LISTS[ $list ] ) ) {
			throw new InvalidArgumentException( 'CX Sidrena: no list ' . $list );
		}

		return self::LISTS[ $list ];
	}

	public static function db_hash( $column ) {
		return defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE ? "MD5({$column})" : "SHA2({$column}, 256)";
	}

	public static function pointer( $list ) {
		global $wpdb;
		CX_Sidrena_Archive::no_db_cache();
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::def( $list )['pointer'] ) );
		if ( ! is_string( $raw ) ) {
			return null;
		}
		$p = maybe_unserialize( $raw );
		if ( ! is_array( $p ) || empty( $p['gen'] ) || ! isset( $p['from'], $p['n'], $p['sha'] ) ) {
			return null;
		}

		return array(
			'raw'   => $raw,
			'gen'   => (int) $p['gen'],
			'prev'  => isset( $p['prev'] ) ? (int) $p['prev'] : 0,
			'from'  => (string) $p['from'],
			'n'     => (int) $p['n'],
			'sha'   => (string) $p['sha'],
			'bytes' => isset( $p['bytes'] ) ? (int) $p['bytes'] : 0,
		);
	}

	public static function option_hash( $list ) {
		global $wpdb;
		$h = $wpdb->get_var( $wpdb->prepare( 'SELECT ' . self::db_hash( 'option_value' ) . " FROM {$wpdb->options} WHERE option_name = %s", self::def( $list )['option'] ) );

		return is_string( $h ) ? strtolower( $h ) : '';
	}

	public static function where_now( $list ) {
		$pointer = self::ready() ? self::pointer( $list ) : null;
		$hash = null === $pointer ? '' : self::option_hash( $list );

		self::$where[ $list ] = array(
			'table'   => null !== $pointer && $pointer['from'] === $hash,
			'pointer' => $pointer,
			'hash'    => $hash,
		);

		return self::$where[ $list ];
	}

	public static function where( $list ) {
		return isset( self::$where[ $list ] ) ? self::$where[ $list ] : self::where_now( $list );
	}

	public static function forget() {
		self::$where = array();
	}

	public static function stored( $list, $cached = false ) {
		for ( $try = 0; $try < 3; $try++ ) {
			$w = $cached && 0 === $try ? self::where( $list ) : self::where_now( $list );
			if ( ! $w['table'] ) {
				break;
			}
			$rows = self::read_gen( $list, $w['pointer']['gen'], $w['pointer']['n'] );
			if ( null !== $rows ) {
				return array(
					'value'   => $rows,
					'sha'     => $w['pointer']['sha'],
					'bytes'   => $w['pointer']['bytes'],
					'table'   => true,
					'pointer' => $w['pointer'],
				);
			}
		}

		return self::stored_option( $list );
	}

	public static function mirror( $list ) {
		$w   = self::where_now( $list );
		$opt = self::stored_option( $list );
		$n04 = is_array( $opt['value'] ) ? count( $opt['value'] ) : 0;
		if ( ! $w['table'] ) {
			$state = null !== $w['pointer'] ? 'outside' : 'option';

			return array( 'state' => $state, 'rows_05' => $n04, 'rows_04' => $n04 );
		}

		return array(
			'state'   => $opt['sha'] === $w['pointer']['sha'] ? 'same' : 'stale',
			'rows_05' => (int) $w['pointer']['n'],
			'rows_04' => $n04,
		);
	}

	public static function mirror_sync( $list ) {
		if ( 'stale' !== self::mirror( $list )['state'] ) {
			return null;
		}
		$now = self::stored_table( $list );
		if ( ! is_array( $now ) ) {
			return false;
		}

		return self::write( $list, $now['value'] );
	}

	public static function stored_table( $list ) {
		$w = self::where_now( $list );
		if ( ! $w['table'] ) {
			return null;
		}
		$rows = self::read_gen( $list, $w['pointer']['gen'], $w['pointer']['n'] );

		return null === $rows ? false : array(
			'value'   => $rows,
			'pointer' => $w['pointer']['raw'],
		);
	}

	private static function stored_option( $list ) {
		global $wpdb;
		CX_Sidrena_Archive::no_db_cache();
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::def( $list )['option'] ) );
		$wpdb->flush();
		$raw  = is_string( $raw ) ? $raw : null;
		$read = array(
			'value'   => null === $raw ? array() : maybe_unserialize( $raw ),
			'sha'     => hash( 'sha256', null === $raw ? '' : $raw ),
			'bytes'   => null === $raw ? 0 : strlen( $raw ),
			'table'   => false,
			'pointer' => null,
		);
		unset( $raw );

		return $read;
	}

	public static function sha( $list ) {
		$w = self::where_now( $list );
		if ( $w['table'] ) {
			return $w['pointer']['sha'];
		}
		global $wpdb;
		CX_Sidrena_Archive::no_db_cache();
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::def( $list )['option'] ) );
		$wpdb->flush();

		return hash( 'sha256', is_string( $raw ) ? $raw : '' );
	}

	public static function bytes( $list ) {
		$w = self::where_now( $list );
		if ( $w['table'] ) {
			return $w['pointer']['bytes'];
		}
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT LENGTH(option_value) FROM {$wpdb->options} WHERE option_name = %s", self::def( $list )['option'] ) );
	}

	public static function each_block( $list, $keys, $each ) {
		$w = self::where( $list );
		if ( ! $w['table'] ) {
			return false;
		}
		$keys = array_values( array_intersect( self::def( $list )['keys'], $keys ) );
		for ( $from = 0; $from < $w['pointer']['n']; $from += self::READ_ROWS ) {
			$block = self::read_block( $list, $w['pointer']['gen'], $from, $keys );
			if ( null === $block ) {
				return false;
			}
			call_user_func( $each, $block );
		}

		return true;
	}

	private static function read_gen( $list, $gen, $n ) {
		$rows = array();
		for ( $from = 0; $from < $n; $from += self::READ_ROWS ) {
			$block = self::read_block( $list, $gen, $from, self::def( $list )['keys'] );
			if ( null === $block ) {
				return null;
			}
			foreach ( $block as $row ) {
				$rows[] = $row;
			}
		}

		return count( $rows ) === $n && self::gen_has( $list, $gen, $n ) ? $rows : null;
	}

	private static function read_block( $list, $gen, $from, $keys ) {
		global $wpdb;
		$cols = 'pos, ' . implode( ', ', $keys );
		$got  = $wpdb->get_results( $wpdb->prepare( "SELECT {$cols} FROM " . self::table( self::def( $list )['table'] ) . ' WHERE gen = %d AND pos >= %d AND pos < %d ORDER BY pos', $gen, $from, $from + self::READ_ROWS ), ARRAY_A );
		$wpdb->flush();
		if ( ! is_array( $got ) ) {
			return null;
		}
		$block = array();
		$want  = $from;
		foreach ( $got as $line ) {
			if ( (int) $line['pos'] !== $want ) {
				return null;
			}
			++$want;
			$row = array();
			foreach ( $keys as $key ) {
				if ( null !== $line[ $key ] ) {
					$row[ $key ] = (string) $line[ $key ];
				}
			}
			$block[] = $row;
		}

		return $block;
	}

	private static function gen_has( $list, $gen, $n ) {
		global $wpdb;

		return (string) $n === $wpdb->get_var( $wpdb->prepare( 'SELECT rows_n FROM ' . self::table( self::GENS ) . ' WHERE gen = %d AND lista = %s', $gen, $list ) );
	}

	public static function stream( $list, $sink, $w = null ) {
		$w = is_array( $w ) ? $w : self::where_now( $list );
		if ( ! $w['table'] ) {
			global $wpdb;
			CX_Sidrena_Archive::no_db_cache();
			$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::def( $list )['option'] ) );
			$wpdb->flush();
			call_user_func( $sink, is_string( $raw ) ? $raw : '' );
			return true;
		}

		return self::stream_gen( $list, $w['pointer']['gen'], $w['pointer']['n'], $sink );
	}

	private static function stream_gen( $list, $gen, $n, $sink ) {
		call_user_func( $sink, 'a:' . $n . ':{' );
		for ( $from = 0; $from < $n; $from += self::READ_ROWS ) {
			$block = self::read_block( $list, $gen, $from, self::def( $list )['keys'] );
			if ( null === $block || ( count( $block ) < self::READ_ROWS && $from + count( $block ) !== $n ) ) {
				return false;
			}
			$piece = '';
			foreach ( $block as $i => $row ) {
				$piece .= 'i:' . ( $from + $i ) . ';' . serialize( $row );
			}
			call_user_func( $sink, $piece );
		}
		call_user_func( $sink, '}' );

		return self::gen_has( $list, $gen, $n );
	}

	public static function holds( $list, $bytes ) {
		$at   = 0;
		$same = true;
		$ok   = self::stream(
			$list,
			static function ( $piece ) use ( $bytes, &$at, &$same ) {
				$len = strlen( $piece );
				if ( $same && ( $at + $len > strlen( $bytes ) || 0 !== substr_compare( $bytes, $piece, $at, $len ) ) ) {
					$same = false;
				}
				$at += $len;
			}
		);

		return $ok && $same && strlen( $bytes ) === $at;
	}

	public static function fits( $list, $value ) {
		if ( ! is_array( $value ) ) {
			return false;
		}
		$order = array_flip( self::def( $list )['keys'] );
		$next  = 0;
		foreach ( $value as $index => $row ) {
			if ( $index !== $next || ! is_array( $row ) ) {
				return false;
			}
			++$next;
			$last = -1;
			foreach ( $row as $key => $field ) {
				if ( ! is_string( $key ) || ! isset( $order[ $key ] ) || $order[ $key ] <= $last || ! is_string( $field ) ) {
					return false;
				}
				$last = $order[ $key ];
			}
		}

		return true;
	}

	public static function new_gen( $list, $rows, $kind, $sha, $bytes ) {
		global $wpdb;
		$quiet = $wpdb->suppress_errors( true );
		$made  = $wpdb->insert(
			self::table( self::GENS ),
			array(
				'lista'  => $list,
				'kind'   => $kind,
				'made'   => time(),
				'rows_n' => count( $rows ),
				'sha'    => $sha,
				'bytes'  => $bytes,
			),
			array( '%s', '%s', '%d', '%d', '%s', '%d' )
		);
		$gen   = $made ? (int) $wpdb->insert_id : 0;
		$wpdb->suppress_errors( $quiet );
		if ( $gen <= 0 ) {
			return null;
		}

		$keys   = self::def( $list )['keys'];
		$head   = 'INSERT INTO ' . self::table( self::def( $list )['table'] ) . ' (gen, pos, ' . implode( ', ', $keys ) . ') VALUES ';
		$values = array();
		$size   = 0;
		$pos    = 0;
		$ok     = true;
		foreach ( $rows as $row ) {
			$line = '(' . $gen . ',' . $pos;
			foreach ( $keys as $key ) {
				$line .= isset( $row[ $key ] ) ? ",'" . esc_sql( $row[ $key ] ) . "'" : ',NULL';
			}
			$values[] = $line . ')';
			$size    += strlen( $line );
			++$pos;
			if ( $size >= self::INSERT_BYTES ) {
				$ok     = $ok && self::insert_lines( $head, $values );
				$values = array();
				$size   = 0;
			}
		}
		if ( $values ) {
			$ok = $ok && self::insert_lines( $head, $values );
		}
		if ( ! $ok ) {
			self::drop_gens( $list, array( $gen ) );
			return null;
		}

		return $gen;
	}

	private static function insert_lines( $head, $values ) {
		global $wpdb;
		$errors = isset( $GLOBALS['EZSQL_ERROR'] ) && is_array( $GLOBALS['EZSQL_ERROR'] ) ? count( $GLOBALS['EZSQL_ERROR'] ) : 0;
		$quiet  = $wpdb->suppress_errors( true );
		$done   = $wpdb->query( $head . implode( ',', $values ) );
		$wpdb->suppress_errors( $quiet );
		$wpdb->flush();
		if ( isset( $GLOBALS['EZSQL_ERROR'] ) && is_array( $GLOBALS['EZSQL_ERROR'] ) && count( $GLOBALS['EZSQL_ERROR'] ) > $errors ) {
			array_splice( $GLOBALS['EZSQL_ERROR'], $errors );
		}

		return count( $values ) === (int) $done;
	}

	private static function drop_gens( $list, $gens ) {
		global $wpdb;
		$gens = array_values( array_filter( array_map( 'intval', $gens ) ) );
		if ( ! $gens ) {
			return;
		}
		$in = implode( ',', $gens );
		$wpdb->query( 'DELETE FROM ' . self::table( self::def( $list )['table'] ) . " WHERE gen IN ({$in})" );
		$wpdb->query( 'DELETE FROM ' . self::table( self::GENS ) . " WHERE gen IN ({$in})" );
	}

	private static function pointer_bytes( $gen, $prev, $from, $n, $sha, $bytes ) {
		return serialize(
			array(
				'gen'   => (int) $gen,
				'prev'  => (int) $prev,
				'from'  => (string) $from,
				'n'     => (int) $n,
				'sha'   => (string) $sha,
				'bytes' => (int) $bytes,
			)
		);
	}

	private static function set_pointer( $list, $bytes, $expect = false ) {
		global $wpdb;
		$name  = self::def( $list )['pointer'];
		$quiet = $wpdb->suppress_errors( true );
		if ( null === $expect ) {
			$done = 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, %s )", $name, $bytes, self::autoload_off() ) );
		} elseif ( false === $expect ) {
			$done = false !== $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", $bytes, $name ) );
			if ( $done && 0 === (int) $wpdb->rows_affected ) {
				$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, %s )", $name, $bytes, self::autoload_off() ) );
				CX_Sidrena_Archive::no_db_cache();
				$done = $bytes === $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
			}
		} else {
			$done = 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $bytes, $name, $expect ) );
		}
		$wpdb->suppress_errors( $quiet );
		wp_cache_delete( $name, 'options' );
		$none = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $none ) && isset( $none[ $name ] ) ) {
			unset( $none[ $name ] );
			wp_cache_set( 'notoptions', $none, 'options' );
		}
		self::forget();

		return $done;
	}

	private static function after_move( $list, $old, $gen, $copy ) {
		global $wpdb;
		$gens = self::table( self::GENS );
		$keep = array( (int) $gen );
		if ( null !== $old ) {
			$keep[] = (int) $old['gen'];
			if ( $copy ) {
				$wpdb->update( $gens, array( 'kind' => 'copy' ), array( 'gen' => (int) $old['gen'] ), array( '%s' ), array( '%d' ) );
			}
		}
		$drop = $wpdb->get_col( $wpdb->prepare( "SELECT gen FROM {$gens} WHERE lista = %s AND kind <> 'copy' AND gen NOT IN (" . implode( ',', $keep ) . ') AND ( gen = %d OR made < %d )', $list, null === $old ? 0 : (int) $old['prev'], time() - self::ORPHAN_AGE ) );
		self::drop_gens( $list, is_array( $drop ) ? $drop : array() );
	}

	public static function write( $list, $rows ) {
		$rows = array_values( $rows );
		if ( ! self::ensure() ) {
			self::forget();
			return update_option( self::def( $list )['option'], $rows, false ) || self::holds( $list, serialize( $rows ) );
		}
		$bytes = serialize( $rows );
		$sha   = hash( 'sha256', $bytes );
		$size  = strlen( $bytes );
		$n     = count( $rows );
		$gen   = self::new_gen( $list, $rows, 'save', $sha, $size );
		if ( null === $gen ) {
			return false;
		}
		$known = array();
		for ( $try = 0; $try < self::WRITE_TRIES; $try++ ) {
			$old     = self::pointer( $list );
			$before  = self::option_hash( $list );
			$known[] = $before;
			if ( true !== self::put_option( $list, $bytes ) ) {
				self::drop_gens( $list, array( $gen ) );
				self::forget();
				return false;
			}
			$from    = self::option_hash( $list );
			$known[] = $from;
			if ( self::set_pointer( $list, self::pointer_bytes( $gen, null === $old ? 0 : $old['gen'], $from, $n, $sha, $size ), null === $old ? null : $old['raw'] ) ) {
				self::after_move( $list, $old, $gen, null !== $old && ! in_array( $old['from'], $known, true ) );
				return true;
			}
		}
		self::drop_gens( $list, array( $gen ) );

		return false;
	}

	private static function put_option( $list, $bytes, $only_if = null ) {
		global $wpdb;
		$name  = self::def( $list )['option'];
		$where = " WHERE option_name = '" . esc_sql( $name ) . "'" . ( null === $only_if ? '' : ' AND ' . self::db_hash( 'option_value' ) . " = '" . esc_sql( $only_if ) . "'" );
		$done  = self::quiet_query( "UPDATE {$wpdb->options} SET option_value = '" . esc_sql( $bytes ) . "', autoload = '" . esc_sql( self::autoload_off() ) . "'" . $where );
		if ( is_string( $done ) ) {
			return $done;
		}
		if ( 0 === $done ) {
			$now = self::option_hash( $list );
			if ( null !== $only_if ) {
				if ( $now !== $only_if ) {
					return null;
				}
			} elseif ( '' === $now ) {
				$done = self::quiet_query( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( '" . esc_sql( $name ) . "', '" . esc_sql( $bytes ) . "', '" . esc_sql( self::autoload_off() ) . "' )" );
				if ( 0 === $done ) {
					$done = self::quiet_query( "UPDATE {$wpdb->options} SET option_value = '" . esc_sql( $bytes ) . "', autoload = '" . esc_sql( self::autoload_off() ) . "'" . $where );
				}
				if ( is_string( $done ) ) {
					return $done;
				}
			}
		}
		self::forget_option( $name );

		return true;
	}

	private static function quiet_query( $sql ) {
		global $wpdb;
		$errors = isset( $GLOBALS['EZSQL_ERROR'] ) && is_array( $GLOBALS['EZSQL_ERROR'] ) ? count( $GLOBALS['EZSQL_ERROR'] ) : 0;
		$quiet  = $wpdb->suppress_errors( true );
		$done   = $wpdb->query( $sql );
		$wpdb->suppress_errors( $quiet );
		$sql    = null;
		$error  = substr( trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $wpdb->last_error ) ) ), 0, 300 );
		$wpdb->flush();
		if ( isset( $GLOBALS['EZSQL_ERROR'] ) && is_array( $GLOBALS['EZSQL_ERROR'] ) && count( $GLOBALS['EZSQL_ERROR'] ) > $errors ) {
			array_splice( $GLOBALS['EZSQL_ERROR'], $errors );
		}
		if ( false === $done ) {
			return '' !== $error ? $error : 'error';
		}

		return (int) $done;
	}

	private static function forget_option( $name ) {
		wp_cache_delete( $name, 'options' );
		$all = wp_cache_get( 'alloptions', 'options' );
		if ( is_array( $all ) && isset( $all[ $name ] ) ) {
			unset( $all[ $name ] );
			wp_cache_set( 'alloptions', $all, 'options' );
		}
		$none = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $none ) && isset( $none[ $name ] ) ) {
			unset( $none[ $name ] );
			wp_cache_set( 'notoptions', $none, 'options' );
		}
	}

	public static function swap( $list, $rows, $expect, $kind = 'dates' ) {
		$keys  = self::def( $list )['keys'];
		$order = array();
		foreach ( array_values( $rows ) as $at => $row ) {
			$order[ $at ] = array();
			foreach ( $keys as $key ) {
				if ( is_array( $row ) && array_key_exists( $key, $row ) ) {
					$order[ $at ][ $key ] = $row[ $key ];
				}
			}
			if ( ! is_array( $row ) || count( $order[ $at ] ) !== count( $row ) ) {
				return 'shape';
			}
		}
		$rows  = $order;
		$order = null;
		if ( ! self::fits( $list, $rows ) ) {
			return 'shape';
		}
		$bytes = serialize( $rows );
		$sha   = hash( 'sha256', $bytes );
		$size  = strlen( $bytes );
		$old   = maybe_unserialize( $expect );
		if ( ! is_array( $old ) ) {
			return 'error';
		}
		$gen = self::new_gen( $list, $rows, $kind, $sha, $size );
		if ( null === $gen ) {
			return 'error';
		}
		$put   = self::put_option( $list, $bytes, (string) $old['from'] );
		$bytes = null;
		if ( true !== $put ) {
			self::drop_gens( $list, array( $gen ) );
			self::forget();
			return null === $put ? 'changed' : $put;
		}
		if ( ! self::set_pointer( $list, self::pointer_bytes( $gen, (int) $old['gen'], self::option_hash( $list ), count( $rows ), $sha, $size ), $expect ) ) {
			self::drop_gens( $list, array( $gen ) );
			$now = self::pointer( $list );
			return null === $now || $now['raw'] !== $expect ? 'changed' : 'cas';
		}
		self::after_move( $list, array( 'gen' => (int) $old['gen'], 'prev' => (int) $old['prev'] ), $gen, false );

		return true;
	}

	public static function read_to_replace( $list ) {
		$table = self::stored_table( $list );
		if ( false === $table ) {
			return null;
		}
		if ( is_array( $table ) ) {
			return array(
				'value'  => $table['value'],
				'table'  => true,
				'expect' => $table['pointer'],
			);
		}
		$hash = self::option_hash( $list );
		$read = self::stored_option( $list );

		return array(
			'value'  => is_array( $read['value'] ) ? array_values( $read['value'] ) : array(),
			'table'  => false,
			'expect' => $hash,
		);
	}

	public static function read_if_sha( $list, $sha ) {
		$w = self::where_now( $list );
		if ( $w['table'] ) {
			return hash_equals( (string) $w['pointer']['sha'], $sha ) ? array(
				'value'  => null,
				'table'  => true,
				'expect' => $w['pointer']['raw'],
			) : null;
		}
		$hash = self::option_hash( $list );
		$read = self::stored_option( $list );

		return hash_equals( $read['sha'], $sha ) ? array(
			'value'  => null,
			'table'  => false,
			'expect' => $hash,
		) : null;
	}

	public static function replace( $list, $rows, $read ) {
		if ( ! empty( $read['table'] ) ) {
			$done = self::swap( $list, $rows, (string) $read['expect'], 'remove' );
		} elseif ( '' === (string) $read['expect'] ) {
			$done = 'changed';
		} else {
			$put  = self::put_option( $list, serialize( array_values( $rows ) ), (string) $read['expect'] );
			$done = true === $put ? true : ( null === $put ? 'changed' : $put );
		}
		self::forget();

		return $done;
	}

	public static function adopt( $list, $gen, $old, $from, $n, $sha, $size ) {
		$bytes = self::pointer_bytes( $gen, null === $old ? 0 : $old['gen'], $from, $n, $sha, $size );
		if ( ! self::set_pointer( $list, $bytes, null === $old ? null : $old['raw'] ) ) {
			self::drop_gens( $list, array( $gen ) );
			return false;
		}
		self::after_move( $list, $old, $gen, null !== $old );

		return true;
	}

	public static function discard( $list, $gen ) {
		self::drop_gens( $list, array( $gen ) );
	}

	public static function stream_new( $list, $gen, $n, $sink ) {
		return self::stream_gen( $list, $gen, $n, $sink );
	}

	public static function purge() {
		global $wpdb;
		if ( ! self::ready() ) {
			return;
		}
		foreach ( self::LISTS as $list ) {
			$wpdb->query( 'DELETE FROM ' . self::table( $list['table'] ) );
		}
		$wpdb->query( 'DELETE FROM ' . self::table( self::GENS ) );
		self::forget();
	}
}
