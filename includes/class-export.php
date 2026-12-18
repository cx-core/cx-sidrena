<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Export {

	const BATCH_SIZE       = 100;
	const PUBLIC_STEM      = 'sidrena-cijena';
	const PUBLIC_OPTION    = 'cx_sidrena_public_xml';
	const DAILY_HOOK       = 'cx_sidrena_daily_xml';
	const GENERATE_HOOK    = 'cx_sidrena_generate_xml';
	const DAILY_HOUR       = 0;
	const DAILY_MINUTE     = 5;
	const ARCHIVE_SLUG     = 'arhiva-sidrene-cijene';
	const CJENIK_SLUG      = 'sidrena-cjenik';
	const CJENIK_DOM_TOKEN = 'sidrena-cjenik-dom-7f3a9c';
	const ARCHIVE_MAX      = 30;
	const REWRITE_OPTION   = 'cx_sidrena_rewrite_ver';
	const REWRITE_VERSION  = '11';
	const REBUILD_LOCK     = 'cx_sidrena_rebuild_lock';
	const CHANGE_DELAY     = 60;
	const CHANGE_FIRST     = 'cx_sidrena_change_first';
	const CHANGE_MAX_WAIT  = 300;
	const TOOK_ROW         = 'cx_sidrena_build_took';
	const TICK_HOOK        = 'cx_sidrena_tick';
	const TICK_SCHEDULE    = 'cx_sidrena_15min';
	const TICK_INTERVAL    = 900;
	const REBUILD_LOCK_ROW = 'cx_sidrena_rebuild.lock';
	const REBUILD_STALE    = 900;
	const FRONT_PARAM      = 'cx_sidrena_build';
	const FRONT_FALLBACK   = 'cx_sidrena_front';
	const FRONT_ROW        = 'cx_sidrena_bt_';
	const FRONT_TTL        = 120;
	const BUSY_DELAY       = 60;
	const RETRY_OPTION     = 'cx_sidrena_rebuild_fails';
	const RETRY_DELAYS     = array( 300, 900, 3600 );
	const AWAIT_BAZNA      = 'cx_sidrena_await_bazna';
	const FEED_LAYOUT      = '043';

	private static $instance = null;

	private $suppress_change_queue = false;

	private $defer_cache_purge = false;

	private $lock_value = '';

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		add_action( 'init', array( $this, 'register_rewrite' ) );
		add_action( 'admin_init', array( $this, 'maybe_flush_rewrites' ) );
		add_action( 'init', array( $this, 'sync_daily_schedule' ), 20 );
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) );
		add_action( 'init', array( $this, 'sync_tick' ), 20 );
		add_action( self::TICK_HOOK, array( $this, 'run_tick' ) );
		add_action( 'init', array( $this, 'maybe_ensure_public_xml_on_init' ), 30 );
		add_action( self::DAILY_HOOK, array( $this, 'run_daily_regenerate' ) );
		add_action( self::GENERATE_HOOK, array( $this, 'run_queued_generate' ) );

		if ( CX_Sidrena_Plugin::woocommerce_active() ) {
			add_action( 'woocommerce_new_product', array( $this, 'queue_feed_after_change' ) );
			add_action( 'woocommerce_update_product', array( $this, 'queue_feed_after_change' ) );
			add_action( 'woocommerce_product_set_stock', array( $this, 'queue_feed_after_change' ) );
			add_action( 'woocommerce_variation_set_stock', array( $this, 'queue_feed_after_change' ) );
			add_action( 'woocommerce_product_set_stock_status', array( $this, 'queue_feed_after_change' ) );
			add_action( 'trashed_post', array( $this, 'queue_feed_after_product_post' ) );
			add_action( 'untrashed_post', array( $this, 'queue_feed_after_product_post' ) );
			add_action( 'before_delete_post', array( $this, 'queue_feed_after_product_post' ) );
		}
		add_action( 'update_option_' . CX_Sidrena_Settings::OPTION_KEY, array( $this, 'after_settings_change' ), 10, 2 );
		add_action( 'add_option_' . CX_Sidrena_Settings::OPTION_KEY, array( $this, 'after_settings_added' ), 10, 2 );
		add_action( 'update_option_' . CX_Sidrena_Dates::OPTION, array( $this, 'queue_public_xml' ), 10, 0 );
		add_action( 'add_option_' . CX_Sidrena_Dates::OPTION, array( $this, 'queue_public_xml' ), 10, 0 );
		add_action( 'cx_sidrena_b2b_only_changed', array( $this, 'apply_b2b_only' ) );
		add_filter( 'query_vars', array( $this, 'register_query_var' ) );
		add_action( 'parse_request', array( $this, 'maybe_serve_public_xml' ), 0 );
		add_action( 'template_redirect', array( $this, 'maybe_serve_public_xml' ), 0 );
		add_action( 'admin_init', array( $this, 'handle_download' ) );
	}

	public function register_rewrite() {
		CX_Sidrena_Feed_Routes::instance()->register_rewrite();
	}

	public static function rewrite_fingerprint() {
		return CX_Sidrena_Feed_Routes::rewrite_fingerprint();
	}

	public function maybe_flush_rewrites() {
		CX_Sidrena_Feed_Routes::instance()->maybe_flush_rewrites();
	}

	public function register_query_var( $vars ) {
		return CX_Sidrena_Feed_Routes::instance()->register_query_var($vars);
	}

	public function handle_download() {
		$asked = isset( $_POST['sidrena_cijena_action'] ) ? sanitize_text_field( wp_unslash( $_POST['sidrena_cijena_action'] ) ) : '';
		if ( ! in_array( $asked, array( 'export_cjenik', 'export_missing', 'export_template' ), true ) || ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			return;
		}

		check_admin_referer( 'sidrena_cijena_export', 'sidrena_cijena_export_nonce' );

		if ( 'export_template' === $asked ) {
			CX_Sidrena_Feed_Files::instance()->send_import_template();
			return;
		}

		$missing = 'export_missing' === $asked;
		$public  = ! $missing;
		$rows    = $this->admin_codes( $this->collect_rows( $missing, $public ), $public ? 'id' : 'woo_id' );
		$name    = ( $missing ? 'sidrena-nedostaje-' : 'sidrena-cjenik-' ) . gmdate( 'Y-m-d' );
		$as_xml  = isset( $_POST['sidrena_cijena_export_format'] ) && 'xml' === $_POST['sidrena_cijena_export_format'];

		if ( $as_xml ) {
			CX_Sidrena_Feed_Files::instance()->send_xml( $name . '.xml', $rows, $missing, $public );
		} else {
			CX_Sidrena_Feed_Files::instance()->send_csv( $name . '.csv', $rows, $public );
		}
	}

	private function admin_codes( $rows, $key ) {
		$feed = CX_Sidrena_Plugin::woocommerce_active() ? CX_Sidrena_Feed_Rows::instance() : null;
		if ( null !== $feed ) {
			foreach ( $rows as $i => $row ) {
				$id = isset( $row[ $key ] ) ? (string) $row[ $key ] : '';
				if ( '' === $id || ! ctype_digit( $id ) || 'product_variation' !== get_post_type( (int) $id ) || '' !== (string) get_post_meta( (int) $id, '_sku', true ) ) {
					continue;
				}
				$variation = wc_get_product( (int) $id );
				if ( $variation ) {
					$rows[ $i ]['sku'] = $feed->admin_sifra( $variation );
				}
			}
		}

		return $rows;
	}

	public function collect_rows( $missing_only = false, $public = false, $only_ids = null, $catalog_scope = null ) {
		return CX_Sidrena_Feed_Rows::instance()->collect_rows($missing_only, $public, $only_ids, $catalog_scope);
	}

	public function export_format() {
		return CX_Sidrena_Feed_Files::instance()->export_format();
	}

	public function live_filename( $format = '', $oznaka = '' ) {
		return CX_Sidrena_Feed_Files::instance()->live_filename($format, $oznaka);
	}

	public function legal_filename( $format = '', $timestamp = 0, $pohrana = 0, $outlet = null ) {
		return CX_Sidrena_Archive::instance()->legal_filename($format, $timestamp, $pohrana, $outlet);
	}

	public function published_filename( $format = '' ) {
		return CX_Sidrena_Archive::instance()->published_filename($format);
	}

	public function build_xml_string( $rows, $root, $public_fields = false ) {
		return CX_Sidrena_Feed_Files::instance()->build_xml_string($rows, $root, $public_fields);
	}

	public function get_public_dir() {
		return CX_Sidrena_Feed_Files::instance()->get_public_dir();
	}

	public function get_public_path( $format = '', $oznaka = '' ) {
		return CX_Sidrena_Feed_Files::instance()->get_public_path($format, $oznaka);
	}

	public function get_cjenik_html_path( $oznaka = '' ) {
		return CX_Sidrena_Feed_Files::instance()->get_cjenik_html_path($oznaka);
	}

	public function get_public_url( $format = '', $oznaka = '' ) {
		return CX_Sidrena_Feed_Files::instance()->get_public_url($format, $oznaka);
	}

	public function get_archive_url() {
		return CX_Sidrena_Feed_Files::instance()->get_archive_url();
	}

	public function get_cjenik_url( $oznaka = '' ) {
		return CX_Sidrena_Feed_Files::instance()->get_cjenik_url( $oznaka );
	}

	public function get_archive_file_url( $name_or_date, $ext = 'xml' ) {
		return CX_Sidrena_Feed_Files::instance()->get_archive_file_url($name_or_date, $ext);
	}

	public function get_archive_dir() {
		return CX_Sidrena_Archive::instance()->get_archive_dir();
	}

	public function archive_public_xml() {
		return CX_Sidrena_Archive::instance()->archive_public_xml();
	}

	public function get_archive_files() {
		return CX_Sidrena_Archive::instance()->get_archive_files();
	}

	public function sync_daily_schedule() {
		$daily = 'yes' === CX_Sidrena_Settings::instance()->get( 'daily_xml' );
		if ( $daily ) {
			$at = wp_next_scheduled( self::DAILY_HOOK );
			if ( $at && $this->timestamp_is_daily_hour( $at ) ) {
				return;
			}
		}

		wp_clear_scheduled_hook( self::DAILY_HOOK );
		if ( $daily ) {
			$first = $this->next_daily_timestamp();
			wp_schedule_event( $first, 'daily', self::DAILY_HOOK );
		}
	}

	public static function cron_schedules( $schedules ) {
		$schedules = is_array( $schedules ) ? $schedules : array();
		$schedules[ self::TICK_SCHEDULE ] = array(
			'interval' => self::TICK_INTERVAL,
			'display'  => 'Cx-sidrena: 15 min',
		);

		return $schedules;
	}

	public function sync_tick() {
		$next = wp_next_scheduled( self::TICK_HOOK );
		if ( CX_Sidrena_Settings::instance()->is_b2b_only() ) {
			if ( $next ) {
				wp_clear_scheduled_hook( self::TICK_HOOK );
			}
			return;
		}

		if ( $next && self::TICK_SCHEDULE === wp_get_schedule( self::TICK_HOOK ) ) {
			return;
		}

		wp_clear_scheduled_hook( self::TICK_HOOK );
		wp_schedule_event( time() + self::TICK_INTERVAL, self::TICK_SCHEDULE, self::TICK_HOOK );
	}

	public function run_tick() {
		if ( CX_Sidrena_Settings::instance()->is_b2b_only() || wp_next_scheduled( self::GENERATE_HOOK ) ) {
			return;
		}
		if ( (int) get_option( self::RETRY_OPTION, 0 ) > 0 || $this->waiting_for_legal_id() || $this->rebuild_running() ) {
			return;
		}

		$now = CX_Sidrena_Fingerprint::compute();
		if ( '' === $now || CX_Sidrena_Fingerprint::stored() === $now ) {
			return;
		}

		$this->queue_public_xml();
	}

	public function run_daily_regenerate() {
		$this->defer_cache_purge = true;
		try {
			$built = $this->regenerate_public_xml();
		} finally {
			$this->defer_cache_purge = false;
		}
		CX_Sidrena_Archive::instance()->maintain();
		if ( ! is_wp_error( $built ) ) {
			CX_Sidrena_Page_Cache::purge();
		}
	}

	public function queue_public_xml() {
		if ( CX_Sidrena_Settings::instance()->is_b2b_only() ) {
			return;
		}

		$this->change_started( time() );
		$this->queue_build( 5, self::CHANGE_DELAY );
	}

	private function change_started( $now ) {
		$first = get_option( self::CHANGE_FIRST, false );
		if ( ! is_numeric( $first ) || (int) $first > $now ) {
			update_option( self::CHANGE_FIRST, $now, false );
			return $now;
		}

		return (int) $first;
	}

	private function queue_build( $delay, $enough ) {
		$next = wp_next_scheduled( self::GENERATE_HOOK );
		if ( $next && (int) $next <= time() + (int) $enough ) {
			return;
		}

		wp_clear_scheduled_hook( self::GENERATE_HOOK );
		wp_schedule_single_event( time() + (int) $delay, self::GENERATE_HOOK );
	}

	public function retry_soon() {
		if ( CX_Sidrena_Settings::instance()->is_b2b_only() ) {
			return;
		}

		$this->queue_build( self::RETRY_DELAYS[0], self::RETRY_DELAYS[0] );
	}

	private static $front_token = '';

	public function owner_build() {
		$built = $this->regenerate_public_xml();
		if ( ! is_wp_error( $built ) ) {
			$this->archive_public_xml();
		}
		$flag = self::result_flag( $built );
		if ( in_array( $flag, array( '0', 'fail' ), true ) ) {
			$this->retry_soon();
		}

		return $flag;
	}

	public static function front_build_url( $return_url, $flag_key ) {
		global $wpdb;

		self::front_forget_expired();
		$token = wp_generate_password( 32, false );
		$value = ( time() + self::FRONT_TTL ) . '|' . get_current_user_id() . '|' . $flag_key . '|' . $return_url;
		$saved = $wpdb->insert( $wpdb->options, array( 'option_name' => self::front_row_name( $token ), 'option_value' => $value, 'autoload' => 'no' ) );
		if ( 1 !== (int) $saved ) {
			return '';
		}

		return add_query_arg( self::FRONT_PARAM, $token, home_url( '/' ) );
	}

	public static function front_build_early() {
		if ( ! isset( $_GET[ self::FRONT_PARAM ] ) || ! is_string( $_GET[ self::FRONT_PARAM ] ) ) {
			return;
		}
		$token = $_GET[ self::FRONT_PARAM ];
		if ( is_admin() ) {
			if ( isset( $_GET[ self::FRONT_FALLBACK ] ) ) {
				add_action( 'admin_init', array( __CLASS__, 'front_fallback' ), 1 );
			}
			return;
		}
		if ( ! self::front_token_form( $token ) || ! self::front_request_ok() ) {
			return;
		}
		$row = self::front_row( $token );
		if ( null === $row || $row['exp'] < time() ) {
			return;
		}

		self::$front_token = $token;
		$_COOKIE           = array();
		unset( $_SERVER['HTTP_COOKIE'] );
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		ob_start();
		add_action( 'wp_loaded', array( __CLASS__, 'front_build_run' ), 1000 );
		add_action( 'shutdown', array( __CLASS__, 'front_build_shutdown' ), 0 );
	}

	public static function front_build_run() {
		if ( '' === self::$front_token || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}
		$taken = self::front_take( self::$front_token );
		if ( null === $taken ) {
			return;
		}

		wp_raise_memory_limit( 'admin' );
		$flag = self::instance()->owner_build();
		self::front_leave();
		wp_safe_redirect( add_query_arg( $taken['key'], $flag, $taken['url'] ) );
		exit;
	}

	public static function front_build_shutdown() {
		if ( '' === self::$front_token ) {
			return;
		}
		$token             = self::$front_token;
		self::$front_token = '';
		$row               = self::front_row( $token );
		if ( null === $row || headers_sent() ) {
			return;
		}

		$back = add_query_arg(
			array(
				self::FRONT_FALLBACK => '0',
				self::FRONT_PARAM    => $token,
			),
			$row['url']
		);
		self::front_leave();
		header_remove();
		header( 'Cache-Control: no-cache, must-revalidate, max-age=0, no-store, private' );
		header( 'Location: ' . $back, true, 302 );
	}

	private static function front_leave() {
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		if ( ! headers_sent() ) {
			header_remove( 'Set-Cookie' );
			$wp_nocache = function_exists( 'nocache_headers' );
			if ( $wp_nocache ) {
				nocache_headers();
			}
		}
	}

	public static function front_fallback() {
		$token = isset( $_GET[ self::FRONT_PARAM ] ) && is_string( $_GET[ self::FRONT_PARAM ] ) ? $_GET[ self::FRONT_PARAM ] : '';
		if ( wp_doing_ajax() || ! self::front_token_form( $token ) || ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			return;
		}
		$row = self::front_row( $token );
		if ( null === $row || (int) $row['user'] !== get_current_user_id() || $row['exp'] < time() ) {
			return;
		}
		$taken = self::front_take( $token );
		if ( null === $taken ) {
			return;
		}

		$flag = self::instance()->owner_build();
		wp_safe_redirect(
			add_query_arg(
				array(
					$taken['key']        => $flag,
					self::FRONT_FALLBACK => '0',
				),
				$taken['url']
			)
		);
		exit;
	}

	private static function front_request_ok() {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		if ( 'GET' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) || isset( $_GET['rest_route'] ) ) {
			return false;
		}
		if ( isset( $GLOBALS['pagenow'] ) && 'index.php' !== $GLOBALS['pagenow'] ) {
			return false;
		}
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
		$path = (string) strtok( $uri, '?' );
		$rest = '/' . ( function_exists( 'rest_get_url_prefix' ) ? rest_get_url_prefix() : 'wp-json' );

		return false === strpos( $path . '/', $rest . '/' );
	}

	private static function front_token_form( $token ) {
		return is_string( $token ) && 1 === preg_match( '/\A[A-Za-z0-9]{32}\z/', $token );
	}

	private static function front_row_name( $token ) {
		return self::FRONT_ROW . substr( hash( 'sha256', $token ), 0, 40 );
	}

	private static function front_row( $token ) {
		global $wpdb;

		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::front_row_name( $token ) ) );
		if ( ! is_string( $value ) ) {
			return null;
		}
		$parts = explode( '|', $value, 4 );
		if ( 4 !== count( $parts ) || ! in_array( $parts[2], array( 'sidrena_xml', 'cx_updated' ), true ) ) {
			return null;
		}

		return array(
			'exp'  => (int) $parts[0],
			'user' => (int) $parts[1],
			'key'  => $parts[2],
			'url'  => $parts[3],
		);
	}

	private static function front_take( $token ) {
		global $wpdb;

		$stored = self::front_row( $token );
		if ( null === $stored ) {
			return null;
		}
		$gone = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::front_row_name( $token ) ) );
		if ( 1 !== (int) $gone || $stored['exp'] < time() ) {
			return null;
		}

		return $stored;
	}

	private static function front_forget_expired() {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::FRONT_ROW ) . '%' ) );
		foreach ( (array) $rows as $r ) {
			if ( (int) strtok( (string) $r->option_value, '|' ) < time() ) {
				$wpdb->delete( $wpdb->options, array( 'option_name' => $r->option_name ) );
			}
		}
	}

	public static function result_flag( $result ) {
		if ( ! is_wp_error( $result ) ) {
			return '1';
		}

		$code  = $result->get_error_code();
		$flags = array(
			'sidrena_b2b_only'          => 'b2b',
			'sidrena_no_bazna'          => 'nobazna',
			'sidrena_no_legal_id'       => 'nooib',
			'sidrena_xml_busy'          => 'busy',
			'sidrena_poslovnice_empty'  => '2',
			'sidrena_xml_uploads'       => '0',
			'sidrena_xml_mkdir'         => '0',
			'sidrena_xml_write'         => '0',
			'sidrena_cjenik_write'      => '0',
			'sidrena_xml_archive_mkdir' => '0',
			'sidrena_xml_archive_copy'  => '0',
		);

		return isset( $flags[ $code ] ) ? $flags[ $code ] : 'fail';
	}

	public function queue_feed_after_change() {
		if ( $this->suppress_change_queue || CX_Sidrena_Settings::instance()->is_b2b_only() ) {
			return;
		}

		$now  = time();
		$wait = min( self::CHANGE_DELAY, max( 0, $this->change_started( $now ) + self::CHANGE_MAX_WAIT - $now ) );

		wp_clear_scheduled_hook( self::GENERATE_HOOK );
		wp_schedule_single_event( $now + $wait, self::GENERATE_HOOK );
	}

	public function without_change_queue( $fn ) {
		$was                         = $this->suppress_change_queue;
		$this->suppress_change_queue = true;
		try {
			return $fn();
		} finally {
			$this->suppress_change_queue = $was;
		}
	}

	public function queue_feed_after_product_post( $post_id ) {
		if ( in_array( get_post_type( $post_id ), array( 'product', 'product_variation' ), true ) ) {
			$this->queue_feed_after_change();
		}
	}

	public function run_queued_generate() {
		$this->regenerate_public_xml();
	}

	public function maybe_ensure_public_xml_on_init() {
		CX_Sidrena_Feed_Routes::instance()->maybe_ensure_public_xml_on_init();
	}

	private function acquire_rebuild_lock() {
		global $wpdb;

		CX_Sidrena_Archive::no_db_cache();
		if ( get_transient( self::REBUILD_LOCK ) ) {
			return false;
		}

		$mine = time() . ':' . wp_generate_password( 20, false );
		for ( $try = 0; $try < 2; $try++ ) {
			$suppress = $wpdb->suppress_errors( true );
			$ins      = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", self::REBUILD_LOCK_ROW, $mine ) );
			$wpdb->suppress_errors( $suppress );
			if ( $ins ) {
				$this->lock_value = $mine;
				return true;
			}

			$held = $this->rebuild_lock_value();
			if ( null === $held ) {
				continue;
			}
			if ( (int) $held > time() - self::REBUILD_STALE ) {
				return false;
			}

			$took = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $mine, self::REBUILD_LOCK_ROW, $held ) );
			if ( 1 === (int) $took ) {
				$this->lock_value = $mine;
				return true;
			}

			return false;
		}

		return false;
	}

	private function release_rebuild_lock() {
		global $wpdb;

		if ( '' === $this->lock_value ) {
			return;
		}

		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::REBUILD_LOCK_ROW, $this->lock_value ) );
		$this->lock_value = '';
	}

	private function rebuild_lock_value() {
		global $wpdb;

		$found = $wpdb->get_row( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::REBUILD_LOCK_ROW ) );

		return is_object( $found ) ? (string) $found->option_value : null;
	}

	public function rebuild_running() {
		CX_Sidrena_Archive::no_db_cache();
		if ( get_transient( self::REBUILD_LOCK ) ) {
			return true;
		}

		$held = $this->rebuild_lock_value();

		return null !== $held && (int) $held > time() - self::REBUILD_STALE;
	}

	private function busy() {
		$this->queue_build( self::BUSY_DELAY, self::BUSY_DELAY );

		return new WP_Error( 'sidrena_xml_busy', __( 'A build of the public price list is already running.', 'cx-sidrena' ) );
	}

	private function after_build( $result ) {
		if ( ! is_wp_error( $result ) ) {
			delete_option( self::RETRY_OPTION );
			return;
		}

		if ( in_array( $result->get_error_code(), array( 'sidrena_b2b_only', 'sidrena_no_bazna', 'sidrena_no_legal_id', 'sidrena_poslovnice_empty', 'sidrena_xml_busy' ), true ) ) {
			return;
		}

		$fails = (int) get_option( self::RETRY_OPTION, 0 ) + 1;
		update_option( self::RETRY_OPTION, $fails, false );
		$delay = self::RETRY_DELAYS[ min( $fails, count( self::RETRY_DELAYS ) ) - 1 ];
		$this->queue_build( $delay, $delay );
	}

	public function maybe_ensure_public_xml() {
		if ( CX_Sidrena_Settings::instance()->is_b2b_only() ) {
			return true;
		}

		if ( ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			CX_Sidrena_Feed_Routes::instance()->schedule_public_rebuild_if_missing();
			return true;
		}

		$per_place = CX_Sidrena_Settings::instance()->is_multi_poslovnica() && ! CX_Sidrena_Settings::instance()->is_isti_cjenik();
		if ( ! $per_place ) {
			return file_exists( $this->get_public_path() ) ? true : $this->regenerate_public_xml();
		}

		$place_code = CX_Sidrena_Feed_Routes::instance()->requested_oznaka();
		$nothing    = '' === $place_code
			|| file_exists( $this->get_public_path( $this->export_format(), $place_code ) )
			|| CX_Sidrena_Feed_Routes::instance()->outlet_has_nothing( $place_code );

		return $nothing ? true : $this->regenerate_one_outlet( $place_code );
	}

	public function get_next_daily_timestamp() {
		return (int) wp_next_scheduled( self::DAILY_HOOK );
	}

	private function timestamp_is_daily_hour( $when ) {
		$local = new DateTime( '@' . (int) $when );
		$local->setTimezone( CX_Sidrena_Archive::legal_timezone() );

		return sprintf( '%02d:%02d', self::DAILY_HOUR, self::DAILY_MINUTE ) === $local->format( 'H:i' );
	}

	private function next_daily_timestamp() {
		$now = new DateTimeImmutable( 'now', CX_Sidrena_Archive::legal_timezone() );
		$at  = $now->setTime( self::DAILY_HOUR, self::DAILY_MINUTE );

		return ( $at > $now ? $at : $at->modify( '+1 day' ) )->getTimestamp();
	}

	public function get_public_meta() {
		$last = get_option( self::PUBLIC_OPTION, array() );
		if ( is_array( $last ) ) {
			return $last;
		}

		return array();
	}

	public function forget_cached_meta() {
		wp_cache_delete( self::PUBLIC_OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
	}

	public function regenerate_public_xml() {
		if ( CX_Sidrena_Settings::instance()->is_b2b_only() ) {
			return $this->b2b_no_price_list();
		}

		if ( $this->waiting_for_legal_id() ) {
			$result = $this->no_legal_id();
			$this->after_build( $result );
			return $result;
		}

		if ( ! $this->acquire_rebuild_lock() ) {
			return $this->busy();
		}
		$started = microtime( true );

		try {
			$fingerprint = CX_Sidrena_Fingerprint::compute();
		} catch ( Throwable $e ) {
			$fingerprint = '';
		}
		delete_option( self::CHANGE_FIRST );

		$this->suppress_change_queue = true;

		try {
			$result = CX_Sidrena_Feed_Rows::as_visitor(
				function () {
					return $this->build_public_feeds();
				}
			);
			if ( ! is_wp_error( $result ) ) {
				CX_Sidrena_Feed_Files::instance()->remove_other_format_live( $this->export_format() );
			}
		} catch ( Throwable $e ) {
			$result = $this->feed_failure( $e );
		} finally {
			$this->suppress_change_queue = false;
			$this->release_rebuild_lock();
		}

		$this->after_build( $result );
		if ( ! is_wp_error( $result ) || in_array( $result->get_error_code(), array( 'sidrena_no_bazna', 'sidrena_poslovnice_empty' ), true ) ) {
			CX_Sidrena_Fingerprint::save( $fingerprint );
			update_option( self::TOOK_ROW, (string) max( 1, (int) ceil( microtime( true ) - $started ) ), false );
		}
		if ( ! is_wp_error( $result ) && ! $this->defer_cache_purge ) {
			CX_Sidrena_Page_Cache::purge();
		}

		return $result;
	}

	private function build_public_feeds() {
		if ( CX_Sidrena_Settings::instance()->is_isti_cjenik() ) {
			return $this->build_all_places();
		}
		if ( CX_Sidrena_Settings::instance()->is_multi_poslovnica() ) {
			return $this->regenerate_poslovnice_feeds();
		}

		if ( CX_Sidrena_Plugin::woocommerce_active() && ! function_exists( 'wc_get_products' ) ) {
			return new WP_Error( 'sidrena_xml_wc', __( 'WooCommerce isn\'t loaded, so the price list can\'t be built.', 'cx-sidrena' ) );
		}

		try {
			$shop_rows = $this->collect_rows( false, true, null, null );
			$waiting   = $this->wait_for_first_bazna( array( $shop_rows ) );
			if ( null !== $waiting ) {
				return $waiting;
			}

			$written = CX_Sidrena_Feed_Files::instance()->write_feed_file( $shop_rows, '' );
			if ( is_wp_error( $written ) ) {
				return $written;
			}
			CX_Sidrena_Feed_Files::instance()->remove_other_places_live( array() );

			update_option( self::PUBLIC_OPTION, $written + array( 'layout' => self::FEED_LAYOUT ) );
			delete_option( self::AWAIT_BAZNA );

			return $written;
		} catch ( Throwable $thrown ) {
			return $this->feed_failure( $thrown );
		}
	}

	private function build_all_places() {
		if ( CX_Sidrena_Plugin::woocommerce_active() && ! function_exists( 'wc_get_products' ) ) {
			return new WP_Error( 'sidrena_xml_wc', __( 'WooCommerce isn\'t loaded, so the price list can\'t be built.', 'cx-sidrena' ) );
		}

		try {
			$feed = CX_Sidrena_Feed_Rows::instance();
			$rows = CX_Sidrena_Plugin::woocommerce_active()
				? $this->collect_rows( false, true, null, '' )
				: $feed->finish_public_rows( CX_Sidrena_Catalog::instance()->to_export_rows_for( false, true, '', array() ) );
			$waiting = $this->wait_for_first_bazna( array( $rows ) );
			if ( null !== $waiting ) {
				return $waiting;
			}

			$result = CX_Sidrena_Feed_Files::instance()->write_feed_file( $rows, '', CX_Sidrena_Archive::ALL_PLACES );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			CX_Sidrena_Feed_Files::instance()->remove_other_places_live( array() );

			update_option( self::PUBLIC_OPTION, $result + array( 'layout' => self::FEED_LAYOUT, 'za_sva' => true ) );
			delete_option( self::AWAIT_BAZNA );

			return $result;
		} catch ( Throwable $thrown ) {
			return $this->feed_failure( $thrown );
		}
	}

	private function regenerate_poslovnice_feeds() {
		if ( CX_Sidrena_Plugin::woocommerce_active() && ! function_exists( 'wc_get_products' ) ) {
			return new WP_Error( 'sidrena_xml_wc', __( 'WooCommerce isn\'t loaded, so the price list can\'t be built.', 'cx-sidrena' ) );
		}

		try {
			$last  = $this->get_public_meta();
			$known = is_array( $last['outlets'] ?? null ) ? $last['outlets'] : array();

			$by_scope   = CX_Sidrena_Feed_Rows::instance()->collect_public_by_scope();
			$shop_rows  = $by_scope['webshop'] ?? array();
			$place_rows = is_array( $by_scope['outlets'] ?? null ) ? $by_scope['outlets'] : array();
			$waiting = $this->wait_for_first_bazna( array_merge( array( $shop_rows ), array_values( $place_rows ) ) );
			if ( null !== $waiting ) {
				return $waiting;
			}

			$shop = CX_Sidrena_Feed_Files::instance()->write_feed_file( $shop_rows, '' );
			if ( is_wp_error( $shop ) ) {
				return $shop;
			}
			$row_count = (int) $shop['count'];
			$newest    = max( 0, (int) $shop['generated'] );

			$built = array();
			foreach ( CX_Sidrena_Poslovnice::instance()->with_products() as $place ) {
				$file = $this->write_outlet_feed( $place, $known, $place_rows[ $place['oznaka'] ] ?? null );
				if ( is_wp_error( $file ) ) {
					return $file;
				}
				$built[ $place['oznaka'] ] = $file;
				$row_count                += (int) $file['count'];
				$newest                    = max( $newest, (int) $file['generated'] );
			}
			$pages = array();
			foreach ( CX_Sidrena_Poslovnice::instance()->with_pages() as $place ) {
				if ( isset( $built[ $place['oznaka'] ] ) ) {
					continue;
				}
				$html = CX_Sidrena_Feed_Files::instance()->write_cjenik_html( array(), $place['oznaka'] );
				if ( is_wp_error( $html ) ) {
					return $html;
				}
				$pages[] = $place['oznaka'];
			}
			CX_Sidrena_Feed_Files::instance()->remove_other_places_live( array_keys( $built ), $pages );

			$when        = $newest ?: time();
			$file_format = $this->export_format();
			$written     = array(
				'generated' => $when,
				'count'     => $row_count,
				'format'    => $file_format,
				'published' => $shop['published'],
				'filename'  => $shop['filename'],
				'pohrana'   => $shop['pohrana'],
				'outlets'   => $built,
				'layout'    => self::FEED_LAYOUT,
				'webshop'   => $shop,
			);
			update_option( self::PUBLIC_OPTION, $written );
			delete_option( self::AWAIT_BAZNA );

			return $written;
		} catch ( Throwable $thrown ) {
			return $this->feed_failure( $thrown );
		}
	}

	private function regenerate_one_outlet( $place_code ) {
		if ( CX_Sidrena_Settings::instance()->is_b2b_only() ) {
			return $this->b2b_no_price_list();
		}

		if ( $this->waiting_for_legal_id() ) {
			return $this->no_legal_id();
		}

		$place = CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $place_code );
		if ( ! is_array( $place ) ) {
			return new WP_Error( 'sidrena_poslovnica_missing', __( 'The place of sale has no published price list.', 'cx-sidrena' ) );
		}

		if ( ! $this->acquire_rebuild_lock() ) {
			return $this->busy();
		}

		try {
			$last  = $this->get_public_meta();
			$known = is_array( $last['outlets'] ?? null ) ? $last['outlets'] : array();
			$file  = CX_Sidrena_Feed_Rows::as_visitor(
				function () use ( $place, $known ) {
					return $this->write_outlet_feed( $place, $known );
				}
			);
			if ( is_wp_error( $file ) ) {
				return $file;
			}

			$known[ $place['oznaka'] ] = $file;
			$last['generated']         = (int) $file['generated'];
			$last['format']            = $this->export_format();
			$last['outlets']           = $known;
			update_option( self::PUBLIC_OPTION, $last );
			CX_Sidrena_Page_Cache::purge();

			return $file;
		} catch ( Throwable $thrown ) {
			return $this->feed_failure( $thrown );
		} finally {
			$this->release_rebuild_lock();
		}
	}

	private function b2b_no_price_list() {
		wp_clear_scheduled_hook( self::GENERATE_HOOK );
		CX_Sidrena_Feed_Files::instance()->remove_live_files();

		return new WP_Error( 'sidrena_b2b_only', self::b2b_message() );
	}

	public static function b2b_message() {
		return __( 'Your shop sells only to businesses (B2B), so no public price list is made. The archive stays as it is.', 'cx-sidrena' );
	}

	private function wait_for_first_bazna( $row_sets ) {
		foreach ( $row_sets as $rows ) {
			foreach ( (array) $rows as $row ) {
				if ( '' !== trim( isset( $row['sidrena_cijena'] ) ? (string) $row['sidrena_cijena'] : '' ) ) {
					return null;
				}
			}
		}

		if ( $this->ever_published() ) {
			return null;
		}

		update_option( self::AWAIT_BAZNA, time(), false );

		return new WP_Error( 'sidrena_no_bazna', self::no_bazna_message() );
	}

	public function ever_published() {
		$meta = $this->get_public_meta();
		if ( ! empty( $meta['generated'] ) ) {
			return true;
		}

		foreach ( array( 'xml', 'csv' ) as $ext ) {
			if ( file_exists( $this->get_public_path( $ext ) ) ) {
				return true;
			}
		}

		return array() !== $this->get_archive_files();
	}

	public function live_published() {
		$folder = CX_Sidrena_Feed_Files::instance()->get_public_dir();
		if ( '' === $folder || ! is_dir( $folder ) ) {
			return false;
		}

		foreach ( scandir( $folder ) ?: array() as $name ) {
			if ( 0 === strpos( $name, self::PUBLIC_STEM ) && preg_match( '/\.(xml|csv)$/', $name ) && is_file( trailingslashit( $folder ) . $name ) ) {
				return true;
			}
		}

		return false;
	}

	public function awaiting_bazna() {
		return false !== get_option( self::AWAIT_BAZNA, false );
	}

	public function waiting_for_legal_id() {
		$shop = CX_Sidrena_Settings::instance();

		return ! $shop->is_b2b_only() && '' === $shop->legal_id();
	}

	private function no_legal_id() {
		return new WP_Error( 'sidrena_no_legal_id', self::no_legal_id_message() );
	}

	public static function no_legal_id_message() {
		return __( 'The price list was not generated because the OIB or registration number is missing.', 'cx-sidrena' );
	}

	public static function no_bazna_message() {
		return __( 'The price list has not been published yet because no bazna cijena has been entered. The obligation to publish applies from 17.11.2026.', 'cx-sidrena' );
	}

	public static function not_published_message() {
		return __( 'The price list has not been published yet.', 'cx-sidrena' );
	}

	public function after_settings_change( $old, $new ) {
		$old = is_array( $old ) ? $old : array();
		$new = is_array( $new ) ? $new : array();
		$was = isset( $old['b2b_only'] ) && 'yes' === $old['b2b_only'];
		$is  = isset( $new['b2b_only'] ) && 'yes' === $new['b2b_only'];

		CX_Sidrena_Settings::instance()->flush();

		if ( $was !== $is ) {
			$this->apply_b2b_only();
			return;
		}

		$this->queue_public_xml();
	}

	public function after_settings_added( $option, $value ) {
		$this->after_settings_change( array(), $value );
	}

	public function apply_b2b_only() {
		if ( CX_Sidrena_Settings::instance()->is_b2b_only() ) {
			$this->b2b_no_price_list();
			return;
		}

		$this->queue_public_xml();
	}

	private function feed_failure( $caught ) {
		$answer = new WP_Error( 'sidrena_xml_fatal', __( 'Building the public price list failed.', 'cx-sidrena' ) );
		CX_Sidrena_Plugin::log_exception( $caught );

		return $answer;
	}

	private function write_outlet_feed( $place, $known, $given = null ) {
		$rows = $given;
		if ( null === $given ) {
			$ids  = 'svi' === CX_Sidrena_Poslovnice::instance()->dodjela( $place ) ? null : ( $place['products'] ?? array() );
			$rows = $this->collect_rows( false, true, $ids, $place['oznaka'] );
		}
		return CX_Sidrena_Feed_Files::instance()->write_feed_file( $rows, $place['oznaka'], $place );
	}

	public function get_outlet_meta( $oznaka ) {
		return CX_Sidrena_Archive::instance()->get_outlet_meta($oznaka);
	}

	public function maybe_serve_public_xml() {
		CX_Sidrena_Feed_Routes::instance()->maybe_serve_public_xml();
	}

	public function get_archive_embed_html( $oznaka = '' ) {
		return CX_Sidrena_Archive::instance()->get_archive_embed_html( $oznaka );
	}

	public function get_cjenik_embed_html( $oznaka = '', $rows = null ) {
		return CX_Sidrena_Feed_Files::instance()->get_cjenik_embed_html($oznaka, $rows);
	}
}
