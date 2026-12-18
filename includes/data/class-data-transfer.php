<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Data_Transfer {

	const STEP_OPTION = 'cx_sidrena_data_step';

	const LOCK = 'cx_sidrena_data_step.lock';

	const LOCK_AGE = 300;

	const WAIT = 3600;

	private static $busy = null;

	private static $reserve = null;

	private static $shutdown = false;

	public static $last = array();

	public static function register() {
		add_action( 'init', array( __CLASS__, 'on_init' ), 95, 0 );
	}

	public static function on_init() {
		if ( ! self::may_work() ) {
			return;
		}
		foreach ( array_keys( CX_Sidrena_Data_Store::LISTS ) as $list ) {
			self::$last[ $list ] = self::run( $list );
		}
	}

	private static function may_work() {
		if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return true;
		}

		return is_admin() && function_exists( 'wp_get_current_user' ) && CX_Sidrena_Plugin::current_user_can_manage();
	}

	public static function run( $list ) {
		global $wpdb;
		if ( ! CX_Sidrena_Data_Store::ensure() ) {
			return 'no-table';
		}
		$where = CX_Sidrena_Data_Store::where_now( $list );
		if ( $where['table'] ) {
			return 'table';
		}
		$def  = CX_Sidrena_Data_Store::def( $list );
		$size = (int) $wpdb->get_var( $wpdb->prepare( "SELECT LENGTH(option_value) FROM {$wpdb->options} WHERE option_name = %s", $def['option'] ) );
		if ( null === $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s", $def['option'] ) ) ) {
			return 'none';
		}

		wp_raise_memory_limit( 'admin' );
		$limit = (int) wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		$hash  = '' !== $where['hash'] ? $where['hash'] : CX_Sidrena_Data_Store::option_hash( $list );
		$key   = $hash . '|' . $limit;
		$was   = self::state( $list );
		if ( null !== $was && 'shape' === $was['status'] && 0 === strpos( $was['key'], $hash . '|' ) ) {
			return 'shape';
		}
		if ( null !== $was && $was['key'] === $key && ( 'died' !== $was['status'] || time() - $was['at'] < self::WAIT ) ) {
			return 'died' === $was['status'] ? 'later' : $was['status'];
		}
		$need = (int) ( ceil( memory_get_usage( false ) / 2097152 ) * 2097152 ) + 2097152 + (int) ceil( $size * CX_Sidrena_Catalog::STEP_FACTOR );
		if ( $limit > 0 && $need > $limit ) {
			self::keep( $list, 'memory', $key );
			return 'memory';
		}
		if ( $limit > 0 && memory_get_usage( true ) + (int) ceil( $size * CX_Sidrena_Catalog::BIG_FACTOR ) > $limit ) {
			return 'later';
		}
		if ( ! self::lock( $list, $key ) ) {
			return 'busy';
		}
		self::$busy = array( $list, $key, 0 );
		if ( ! self::$shutdown ) {
			self::$shutdown = true;
			register_shutdown_function( array( __CLASS__, 'on_shutdown' ) );
		}
		self::$reserve = str_repeat( ' ', 262144 );
		try {
			$result = self::copy( $list, $key, $where['pointer'] );
		} catch ( Throwable $e ) {
			if ( self::$busy[2] > 0 ) {
				CX_Sidrena_Data_Store::discard( $list, self::$busy[2] );
			}
			self::keep( $list, 'died', $key );
			$result = 'died';
		}
		self::$busy    = null;
		self::$reserve = null;
		self::unlock();

		return $result;
	}

	private static function copy( $list, $key, $pointer ) {
		global $wpdb;
		$def = CX_Sidrena_Data_Store::def( $list );
		CX_Sidrena_Archive::no_db_cache();
		$got = $wpdb->get_row( $wpdb->prepare( 'SELECT option_value, ' . CX_Sidrena_Data_Store::db_hash( 'option_value' ) . " FROM {$wpdb->options} WHERE option_name = %s", $def['option'] ), ARRAY_N );
		$wpdb->flush();
		if ( ! is_array( $got ) ) {
			return 'changed';
		}
		$raw  = (string) $got[0];
		$hash = strtolower( (string) $got[1] );
		$got  = null;
		if ( 0 !== strpos( $key, $hash . '|' ) ) {
			return 'changed';
		}
		$rows = maybe_unserialize( $raw );
		if ( ! CX_Sidrena_Data_Store::fits( $list, $rows ) ) {
			self::keep( $list, 'shape', $key );
			return 'shape';
		}
		$n   = count( $rows );
		$sha = hash( 'sha256', $raw );
		$gen = CX_Sidrena_Data_Store::new_gen( $list, $rows, 'transfer', $sha, strlen( $raw ) );
		$rows = null;
		if ( null === $gen ) {
			self::keep( $list, 'died', $key );
			return 'died';
		}
		self::$busy[2] = $gen;

		$at   = 0;
		$same = true;
		$read = CX_Sidrena_Data_Store::stream_new(
			$list,
			$gen,
			$n,
			static function ( $piece ) use ( $raw, &$at, &$same ) {
				$len = strlen( $piece );
				if ( $same && ( $at + $len > strlen( $raw ) || 0 !== substr_compare( $raw, $piece, $at, $len ) ) ) {
					$same = false;
				}
				$at += $len;
			}
		);
		$whole = $read && $same && strlen( $raw ) === $at;
		$size  = strlen( $raw );
		$raw   = null;
		if ( ! $whole ) {
			CX_Sidrena_Data_Store::discard( $list, $gen );
			self::$busy[2] = 0;
			self::keep( $list, 'shape', $key );
			return 'shape';
		}
		if ( CX_Sidrena_Data_Store::option_hash( $list ) !== $hash || ! CX_Sidrena_Data_Store::adopt( $list, $gen, $pointer, $hash, $n, $sha, $size ) ) {
			CX_Sidrena_Data_Store::discard( $list, $gen );
			self::$busy[2] = 0;
			return 'changed';
		}
		self::$busy[2] = 0;
		self::not_autoloaded( $def['option'] );
		self::clear( $list );

		return 'done';
	}

	private static function not_autoloaded( $option ) {
		global $wpdb;
		$flag = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $option ) );
		if ( ! in_array( $flag, array( 'yes', 'on', 'auto-on', 'auto' ), true ) ) {
			return;
		}
		if ( function_exists( 'wp_set_option_autoload' ) ) {
			wp_set_option_autoload( $option, false );
			return;
		}
		$wpdb->update( $wpdb->options, array( 'autoload' => CX_Sidrena_Data_Store::autoload_off() ), array( 'option_name' => $option ) );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( $option, 'options' );
	}

	public static function state( $list ) {
		$all = get_option( self::STEP_OPTION, array() );
		if ( ! is_array( $all ) || ! isset( $all[ $list ]['status'], $all[ $list ]['key'], $all[ $list ]['at'] ) ) {
			return null;
		}

		return array(
			'status' => (string) $all[ $list ]['status'],
			'key'    => (string) $all[ $list ]['key'],
			'at'     => (int) $all[ $list ]['at'],
		);
	}

	private static function keep( $list, $status, $key ) {
		$all          = get_option( self::STEP_OPTION, array() );
		$all          = is_array( $all ) ? $all : array();
		$all[ $list ] = array(
			'status' => $status,
			'key'    => $key,
			'at'     => time(),
		);
		update_option( self::STEP_OPTION, $all, false );
	}

	private static function clear( $list ) {
		$all = get_option( self::STEP_OPTION, array() );
		if ( ! is_array( $all ) || ! isset( $all[ $list ] ) ) {
			return;
		}
		unset( $all[ $list ] );
		if ( $all ) {
			update_option( self::STEP_OPTION, $all, false );
		} else {
			delete_option( self::STEP_OPTION );
		}
	}

	private static function lock( $list, $key ) {
		global $wpdb;
		$quiet = $wpdb->suppress_errors( true );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK ) );
		$held  = is_object( $row ) ? (string) $row->option_value : null;
		if ( null !== $held ) {
			$p = explode( "\n", $held );
			if ( (int) $p[0] > time() - self::LOCK_AGE ) {
				$wpdb->suppress_errors( $quiet );
				return false;
			}
			if ( 1 === (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::LOCK, $held ) ) && count( $p ) >= 3 ) {
				self::keep( $p[1], 'died', $p[2] );
			}
		}
		$won = (bool) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, %s )", self::LOCK, time() . "\n" . $list . "\n" . $key, CX_Sidrena_Data_Store::autoload_off() ) );
		$wpdb->suppress_errors( $quiet );

		return $won;
	}

	private static function unlock() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::LOCK ) );
	}

	public static function on_shutdown() {
		if ( null === self::$busy ) {
			return;
		}
		self::$reserve            = null;
		list( $list, $key, $gen ) = self::$busy;
		self::$busy               = null;
		if ( $gen > 0 ) {
			CX_Sidrena_Data_Store::discard( $list, $gen );
		}
		self::keep( $list, 'died', $key );
		self::unlock();
	}
}
