<?php

defined( 'ABSPATH' ) || exit;

final class CX_Sidrena_Cron_Ping {

	const PARAM = 'cx_sidrena_ping';

	const STATE = 'cx_sidrena_ping_state';

	const LOCK = 'cx_sidrena_ping.lock';

	const TURN = 'cx_sidrena_bg_turn';

	const GAP = 900;

	const MORE_TTL = 60;

	const P2_DEAD = 600;

	const BACKOFF = array( HOUR_IN_SECONDS, 6 * HOUR_IN_SECONDS );

	const LOCK_STALE = 600;

	const UNOWNED_GRACE = 2;

	const CRON_LOCK = 60;

	const OURS = array( CX_Sidrena_Export::GENERATE_HOOK, CX_Sidrena_Export::DAILY_HOOK, CX_Sidrena_Export::TICK_HOOK );

	const SALES = 'woocommerce_scheduled_sales';

	const SALES_AS_MAX = 5;

	private static $mode = '';

	private static $mine = '';

	private static $cron = '';

	public static function early() {
		$what = isset( $_GET[ self::PARAM ] ) && is_string( $_GET[ self::PARAM ] ) ? $_GET[ self::PARAM ] : '';
		$cron = defined( 'DOING_CRON' ) && DOING_CRON;
		if ( $cron ) {
			if ( '2' === $what && self::is_get() ) {
				self::ping2();
				return;
			}
			self::mark_plain();
			return;
		}
		if ( ( '1' === $what || 'day' === $what ) && self::is_front_get() ) {
			self::front( $what );
		}
	}

	private static function front( $what ) {
		self::quiet_answer();
		$now   = time();
		$state = self::state();
		if ( '1' === $what ) {
			list( $start ) = self::marker();
			if ( ( $start > 0 && $start > $now - self::GAP ) || (int) $state['p1'] > $now - self::GAP ) {
				self::leave( 'later' );
			}
		} elseif ( (int) $state['day'] > $now - self::GAP ) {
			self::leave( 'later' );
		}
		if ( ! self::take_lock( $what ) ) {
			self::leave( 'busy' );
		}
		$state = self::state();
		if ( '1' === $what ? (int) $state['p1'] > $now - self::GAP : (int) $state['day'] > $now - self::GAP ) {
			self::release_lock();
			self::leave( 'later' );
		}
		if ( ! self::take_cron() ) {
			self::release_lock();
			self::leave( 'busy' );
		}

		if ( '1' === $what ) {
			$state['p1'] = $now;
			if ( (int) $state['p2_open'] > 0 && (int) $state['p2_open'] < $now - self::P2_DEAD ) {
				$state['fails']   = (int) $state['fails'] + 1;
				$wait             = 1 === $state['fails'] ? self::BACKOFF[0] : self::BACKOFF[1];
				$state['p2_next'] = $now + $wait;
				$state['p2_open'] = 0;
			}
			self::mark( $now, self::$cron );
		} else {
			$state['day'] = $now;
			list( $start ) = self::marker();
			self::mark( $start, self::$cron );
		}
		self::save_state( $state );

		self::$mode = $what;
		if ( ! defined( 'DOING_CRON' ) ) {
			define( 'DOING_CRON', true );
		}
		add_action( 'wp_loaded', array( __CLASS__, 'run_front' ), PHP_INT_MAX - 10 );
		register_shutdown_function( array( __CLASS__, 'shutdown_front' ) );
	}

	public static function run_front() {
		ignore_user_abort( true );
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'cron' );
		}
		ob_start();
		$ran = array();
		try {
			if ( 'day' === self::$mode ) {
				$ran = self::run_day();
			} else {
				$ran = self::run_ours();
			}
		} finally {
			while ( 0 < ob_get_level() ) {
				ob_end_clean();
			}
		}

		$more = false;
		if ( '1' === self::$mode ) {
			$state = self::state();
			if ( self::others_due() && time() >= (int) $state['p2_next'] ) {
				$state['more'] = time();
				self::save_state( $state );
				$more = true;
			}
		}
		self::release_cron();
		self::release_lock();
		self::$mode = '';
		if ( $more && ! headers_sent() ) {
			header( 'X-CX-Sidrena-More: 1' );
		}
		self::leave( ( $more ? 'more' : 'ok' ) . ' ' . count( $ran ) );
	}

	public static function shutdown_front() {
		if ( '' === self::$mode ) {
			return;
		}
		self::release_cron();
		self::release_lock();
	}

	private static function run_ours() {
		$build = false;
		foreach ( (array) wp_get_ready_cron_jobs() as $hooks ) {
			$build = $build || isset( $hooks[ CX_Sidrena_Export::GENERATE_HOOK ] ) || isset( $hooks[ CX_Sidrena_Export::DAILY_HOOK ] );
		}
		$queued = wp_next_scheduled( CX_Sidrena_Export::GENERATE_HOOK );
		$ran    = self::run_sales( $build );
		$sales  = array() !== $ran;
		foreach ( (array) wp_get_ready_cron_jobs() as $ts => $hooks ) {
			foreach ( (array) $hooks as $hook => $events ) {
				if ( ! in_array( $hook, self::OURS, true ) ) {
					continue;
				}
				foreach ( (array) $events as $event ) {
					self::run_event( $ts, $hook, $event );
					$ran[] = $hook;
				}
			}
		}
		$next = wp_next_scheduled( CX_Sidrena_Export::GENERATE_HOOK );
		if ( $sales && ! $build && $next && $next !== $queued && self::run_queued_build() ) {
			$ran[] = CX_Sidrena_Export::GENERATE_HOOK;
		}

		return $ran;
	}

	private static function run_day() {
		$build = (bool) wp_next_scheduled( CX_Sidrena_Export::GENERATE_HOOK );
		foreach ( (array) wp_get_ready_cron_jobs() as $hooks ) {
			$build = $build || isset( $hooks[ CX_Sidrena_Export::DAILY_HOOK ] );
		}
		$ran = self::run_sales( $build );
		foreach ( (array) wp_get_ready_cron_jobs() as $ts => $hooks ) {
			if ( isset( $hooks[ CX_Sidrena_Export::DAILY_HOOK ] ) ) {
				foreach ( (array) $hooks[ CX_Sidrena_Export::DAILY_HOOK ] as $event ) {
					self::run_event( $ts, CX_Sidrena_Export::DAILY_HOOK, $event );
					$ran[] = CX_Sidrena_Export::DAILY_HOOK;
				}
			}
		}
		if ( self::run_queued_build() ) {
			$ran[] = CX_Sidrena_Export::GENERATE_HOOK;
		}
		CX_Sidrena_Export::instance()->run_tick();
		$ran[] = CX_Sidrena_Export::TICK_HOOK;
		if ( self::run_queued_build() ) {
			$ran[] = CX_Sidrena_Export::GENERATE_HOOK;
		}

		return $ran;
	}

	private static function run_queued_build() {
		$ts = wp_next_scheduled( CX_Sidrena_Export::GENERATE_HOOK );
		if ( ! $ts ) {
			return false;
		}
		wp_unschedule_event( $ts, CX_Sidrena_Export::GENERATE_HOOK );
		do_action( CX_Sidrena_Export::GENERATE_HOOK );

		return true;
	}

	private static function run_sales( $build_follows ) {
		$ran = array();
		$run = static function () use ( &$ran ) {
			foreach ( (array) wp_get_ready_cron_jobs() as $ts => $hooks ) {
				if ( isset( $hooks[ self::SALES ] ) ) {
					foreach ( (array) $hooks[ self::SALES ] as $event ) {
						self::run_event( $ts, self::SALES, $event );
						$ran[] = self::SALES;
					}
				}
			}
			if ( ! class_exists( 'ActionScheduler' ) || ! method_exists( 'ActionScheduler', 'is_initialized' ) || ! ActionScheduler::is_initialized() ) {
				return;
			}
			$store = ActionScheduler::store();
			try {
				$claim = $store->stake_claim( self::SALES_AS_MAX, null, array( self::SALES ) );
			} catch ( Throwable $e ) {
				return;
			}
			try {
				foreach ( (array) $claim->get_actions() as $id ) {
					ActionScheduler::runner()->process_action( $id, 'CX Sidrena' );
					$ran[] = self::SALES;
				}
			} finally {
				$store->release_claim( $claim );
			}
		};
		if ( $build_follows ) {
			CX_Sidrena_Export::instance()->without_change_queue( $run );
		} else {
			$run();
		}

		return $ran;
	}

	private static function run_event( $ts, $hook, $event ) {
		$args = isset( $event['args'] ) ? (array) $event['args'] : array();
		if ( ! empty( $event['schedule'] ) ) {
			wp_reschedule_event( $ts, $event['schedule'], $hook, $args );
		}
		wp_unschedule_event( $ts, $hook, $args );
		do_action_ref_array( $hook, $args );
	}

	private static function others_due() {
		return (bool) wp_get_ready_cron_jobs();
	}

	private static function ping2() {
		$now   = time();
		$state = self::state();
		if ( (int) $state['more'] < $now - self::MORE_TTL || $now < (int) $state['p2_next'] ) {
			self::stop_cron_request();
		}
		if ( ! self::take_lock( '2' ) ) {
			self::stop_cron_request();
		}
		$state = self::state();
		if ( (int) $state['more'] < $now - self::MORE_TTL || $now < (int) $state['p2_next'] || ! self::take_cron() ) {
			self::release_lock();
			self::stop_cron_request();
		}
		$state['more']    = 0;
		$state['p2_open'] = $now;
		self::save_state( $state );
		self::mark( $now, self::$cron );
		self::$mode = '2';
		$GLOBALS['doing_wp_cron'] = self::$cron;
		self::strip_cookies();
		register_shutdown_function( array( __CLASS__, 'shutdown_ping2' ) );
	}

	public static function shutdown_ping2() {
		if ( '2' !== self::$mode ) {
			return;
		}
		$err = error_get_last();
		if ( ! ( $err && in_array( $err['type'], array( E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR ), true ) ) ) {
			$state            = self::state();
			$state['p2_open'] = 0;
			$state['fails']   = 0;
			$state['p2_next'] = 0;
			self::save_state( $state );
		}
		self::release_lock();
		self::$mode = '';
	}

	private static function mark_plain() {
		$spawned = isset( $_GET['doing_wp_cron'] ) && is_string( $_GET['doing_wp_cron'] ) ? (string) $_GET['doing_wp_cron'] : '';
		list( , $owner ) = self::marker();
		self::mark( time(), '' !== $spawned ? $spawned : $owner );
		add_action( version_compare( $GLOBALS['wp_version'], '6.8', '>=' ) ? 'set_transient' : 'setted_transient', array( __CLASS__, 'owned_lock' ), 10, 2 );
	}

	public static function owned_lock( $transient, $value ) {
		if ( 'doing_cron' === $transient && is_scalar( $value ) ) {
			list( $start ) = self::marker();
			self::mark( $start, (string) $value );
		}
	}

	private static function take_lock( $what ) {
		global $wpdb;

		self::no_db_cache();
		$mine     = time() . ':' . $what . ':' . self::random();
		$suppress = $wpdb->suppress_errors( true );
		$ins      = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", self::LOCK, $mine ) );
		$wpdb->suppress_errors( $suppress );
		if ( 1 === (int) $ins ) {
			self::$mine = $mine;
			return true;
		}
		$row  = $wpdb->get_row( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK ) );
		$held = is_object( $row ) ? (string) $row->option_value : null;
		if ( null === $held || (int) $held > time() - self::LOCK_STALE ) {
			return false;
		}
		$took = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $mine, self::LOCK, $held ) );
		if ( 1 !== (int) $took ) {
			return false;
		}
		self::$mine = $mine;

		return true;
	}

	private static function release_lock() {
		global $wpdb;

		if ( '' === self::$mine ) {
			return;
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::LOCK, self::$mine ) );
		self::$mine = '';
	}

	private static function take_cron() {
		$held = self::doing_cron();
		$now  = microtime( true );
		if ( null !== $held && (float) $held + self::CRON_LOCK > $now ) {
			list( , $owner ) = self::marker();
			if ( $held === $owner ) {
				return false;
			}
			$age = $now - (float) $held;
			if ( $age < self::UNOWNED_GRACE ) {
				usleep( (int) ( ( self::UNOWNED_GRACE - max( 0, $age ) ) * 1000000 ) );
				list( , $owner ) = self::marker();
				$held             = self::doing_cron();
				if ( null !== $held && $held === $owner ) {
					return false;
				}
			}
		}
		$value = sprintf( '%.22F', microtime( true ) );
		set_transient( 'doing_cron', $value );
		self::$cron = $value;

		return true;
	}

	private static function release_cron() {
		if ( '' === self::$cron ) {
			return;
		}
		if ( self::doing_cron() === self::$cron ) {
			delete_transient( 'doing_cron' );
		}
		self::$cron = '';
	}

	private static function doing_cron() {
		global $wpdb;

		if ( wp_using_ext_object_cache() ) {
			$value = wp_cache_get( 'doing_cron', 'transient', true );
			return false === $value || null === $value ? null : (string) $value;
		}
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", '_transient_doing_cron' ) );

		return is_string( $value ) ? $value : null;
	}

	private static function state() {
		global $wpdb;

		self::no_db_cache();
		$raw  = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::STATE ) );
		$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
		$out  = array( 'p1' => 0, 'more' => 0, 'p2_open' => 0, 'fails' => 0, 'p2_next' => 0, 'day' => 0 );
		foreach ( array_keys( $out ) as $k ) {
			if ( is_array( $data ) && isset( $data[ $k ] ) && is_numeric( $data[ $k ] ) ) {
				$out[ $k ] = (int) $data[ $k ];
			}
		}

		return $out;
	}

	private static function save_state( $state ) {
		global $wpdb;

		$value = wp_json_encode( $state );
		$n     = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", $value, self::STATE ) );
		if ( 0 === (int) $n && null === $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s", self::STATE ) ) ) {
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", self::STATE, $value ) );
		}
	}

	public static function marker_path() {
		$up = wp_upload_dir( null, false );

		return empty( $up['basedir'] ) || ! empty( $up['error'] ) ? '' : trailingslashit( $up['basedir'] ) . 'cx-sidrena/cron';
	}

	private static function no_db_cache() {
		if ( ! defined( 'DONOTCACHEDB' ) ) {
			define( 'DONOTCACHEDB', true );
		}
	}

	private static function random() {
		try {
			return bin2hex( random_bytes( 6 ) );
		} catch ( Exception $e ) {
			return (string) mt_rand( 100000, 999999 ) . (string) mt_rand( 100000, 999999 );
		}
	}

	private static function marker_url() {
		$up = wp_upload_dir( null, false );

		return empty( $up['baseurl'] ) ? '' : trailingslashit( $up['baseurl'] ) . 'cx-sidrena/cron';
	}

	private static function marker() {
		$path = self::marker_path();
		if ( '' === $path ) {
			return array( 0, '' );
		}
		clearstatcache( true, $path );
		$raw = is_file( $path ) ? (string) file_get_contents( $path ) : '';
		$p   = explode( ' ', trim( $raw ) . ' ', 2 );

		return array( ctype_digit( $p[0] ) ? (int) $p[0] : 0, trim( (string) $p[1] ) );
	}

	public static function mark( $start, $owner ) {
		$path = self::marker_path();
		if ( '' === $path ) {
			return;
		}
		$dir = dirname( $path );
		if ( ! is_dir( $dir ) ) {
			$made = wp_mkdir_p( $dir );
			if ( ! $made ) {
				return;
			}
			@file_put_contents( $dir . '/index.php', "<?php\n// Silence.\n" );
		}
		$tmp = $dir . '/.cron.tmp-' . self::random();
		if ( false !== @file_put_contents( $tmp, (int) $start . ' ' . preg_replace( '/[^0-9.]/', '', (string) $owner ) ) ) {
			@rename( $tmp, $path );
		}
	}

	public static function ensure_marker() {
		$path = self::marker_path();
		if ( '' !== $path && ! is_file( $path ) ) {
			self::mark( 1, '' );
		}
	}

	public static function delete_marker() {
		$path = self::marker_path();
		if ( '' === $path ) {
			return;
		}
		foreach ( array_merge( array( $path ), cx_sidrena_dir_list( dirname( $path ), array( '.cron.tmp-*' ) ) ) as $file ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
	}

	private static function quiet_answer() {
		self::strip_cookies();
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		if ( ! headers_sent() ) {
			header( 'Cache-Control: no-cache, must-revalidate, max-age=0, no-store, private' );
			header( 'X-LiteSpeed-Cache-Control: no-cache' );
			header( 'X-Robots-Tag: noindex' );
			header( 'Content-Type: text/plain; charset=utf-8' );
		}
	}

	private static function strip_cookies() {
		$_COOKIE = array();
		unset( $_SERVER['HTTP_COOKIE'] );
		if ( function_exists( 'header_register_callback' ) ) {
			header_register_callback(
				static function () {
					header_remove( 'Set-Cookie' );
				}
			);
		}
	}

	private static function leave( $body ) {
		if ( ! headers_sent() ) {
			header_remove( 'Set-Cookie' );
			status_header( 200 );
		}
		echo esc_html( $body );
		exit;
	}

	private static function stop_cron_request() {
		exit;
	}

	private static function is_front_get() {
		if ( ! self::is_get() || is_admin() || wp_doing_ajax() || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}

		return ! isset( $GLOBALS['pagenow'] ) || 'index.php' === $GLOBALS['pagenow'];
	}

	private static function is_get() {
		return 'GET' === ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' );
	}

	public static function register() {
		add_action( 'wp_footer', array( __CLASS__, 'visitor_script' ), 99 );
		add_action( 'admin_footer', array( __CLASS__, 'owner_script' ) );
		add_action( 'wp_ajax_cx_sidrena_bg', array( __CLASS__, 'owner_ajax' ) );
		add_action( 'admin_init', array( __CLASS__, 'ensure_marker' ) );
	}

	public static function visitor_script() {
		if ( is_admin() || is_feed() || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
			return;
		}
		$marker = self::marker_url();
		if ( '' === $marker ) {
			return;
		}
		$js = '(function(){var m=' . wp_json_encode( $marker ) . ',p=' . wp_json_encode( home_url( '/?' . self::PARAM . '=1' ) ) . ',q=' . wp_json_encode( site_url( 'wp-cron.php?' . self::PARAM . '=2' ) ) . ',g=' . (int) self::GAP . ',o={cache:"no-store",credentials:"omit",keepalive:true};'
			. 'function ping(){fetch(p,o).then(function(r){if(r.headers.get("X-CX-Sidrena-More"))fetch(q,o).catch(function(){});}).catch(function(){});}'
			. 'function go(){fetch(m+"?"+Date.now(),{cache:"no-store",credentials:"omit"}).then(function(r){if(!r.ok)return;var d=Date.parse(r.headers.get("Date")||"");return r.text().then(function(t){var l=parseInt(t,10);if(d>0&&l>0&&d/1000-l>=g)ping();});}).catch(function(){});}'
			. 'if(document.readyState==="complete")setTimeout(go,300);else addEventListener("load",function(){setTimeout(go,300);});})();';
		if ( function_exists( 'wp_print_inline_script_tag' ) ) {
			wp_print_inline_script_tag( $js, array( 'id' => 'cx-sidrena-cron' ) );
		} else {
			echo '<script id="cx-sidrena-cron">' . $js . "</script>\n";
		}
	}

	public static function owner_script() {
		$next = wp_next_scheduled( CX_Sidrena_Export::GENERATE_HOOK );
		if ( ! $next || ! CX_Sidrena_Plugin::current_user_can_manage() || ! is_numeric( get_option( CX_Sidrena_Export::CHANGE_FIRST, false ) ) ) {
			return;
		}
		$wait = max( 0, (int) $next - time() );
		$js   = '(function(){var a=' . wp_json_encode( admin_url( 'admin-ajax.php' ) ) . ',n=' . wp_json_encode( wp_create_nonce( 'cx_sidrena_bg' ) ) . ',t=0;'
			. 'function ask(){t++;var f=new FormData();f.append("action","cx_sidrena_bg");f.append("n",n);fetch(a,{method:"POST",body:f,credentials:"same-origin"}).then(function(r){return r.json();}).then(function(j){if(j&&j.url){fetch(j.url,{credentials:"omit",redirect:"manual",cache:"no-store",keepalive:true}).catch(function(){});}else if(j&&j.wait>0&&t<5){setTimeout(ask,j.wait*1000+500);}}).catch(function(){});}'
			. 'setTimeout(ask,' . ( $wait * 1000 + 500 ) . ');})();';
		if ( function_exists( 'wp_print_inline_script_tag' ) ) {
			wp_print_inline_script_tag( $js, array( 'id' => 'cx-sidrena-bg' ) );
		} else {
			echo '<script id="cx-sidrena-bg">' . $js . "</script>\n";
		}
	}

	public static function owner_ajax() {
		check_ajax_referer( 'cx_sidrena_bg', 'n' );
		if ( ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			wp_send_json( array( 'url' => '' ) );
		}
		$first = get_option( CX_Sidrena_Export::CHANGE_FIRST, false );
		$next  = wp_next_scheduled( CX_Sidrena_Export::GENERATE_HOOK );
		if ( ! is_numeric( $first ) || ! $next ) {
			wp_send_json( array( 'url' => '' ) );
		}
		if ( (int) $next > time() + 1 ) {
			wp_send_json( array( 'url' => '', 'wait' => (int) $next - time() ) );
		}
		if ( ! self::take_turn( (string) (int) $first ) ) {
			wp_send_json( array( 'url' => '' ) );
		}
		wp_send_json( array( 'url' => CX_Sidrena_Export::front_build_url( admin_url( 'index.php' ), 'cx_updated' ) ) );
	}

	private static function take_turn( $first ) {
		global $wpdb;

		self::no_db_cache();
		$suppress = $wpdb->suppress_errors( true );
		$ins      = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", self::TURN, $first ) );
		$wpdb->suppress_errors( $suppress );
		if ( 1 === (int) $ins ) {
			return true;
		}
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::TURN ) );
		$old = is_object( $row ) ? (string) $row->option_value : null;
		if ( null === $old || $old === $first ) {
			return false;
		}

		return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $first, self::TURN, $old ) );
	}
}
