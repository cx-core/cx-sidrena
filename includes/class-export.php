<?php
/**
 * XML / CSV catalog and missing-price exports.
 *
 * @package CX_Sidrena
 */

defined( 'ABSPATH' ) || exit;

/**
 * Downloadable pricelist export.
 */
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
	const REBUILD_LOCK     = 'cx_sidrena_rebuild_lock'; // the lock of 0.2.2 and before (a transient); still respected
	const CHANGE_DELAY     = 60;
	// A run of changes closer together than CHANGE_DELAY (stock every few seconds) pushes the build on, but never further
	// than CHANGE_MAX_WAIT from the first change of the run, whose time is in CHANGE_FIRST (autoload no). Every build
	// deletes it as it starts (CX-SID-71).
	const CHANGE_FIRST     = 'cx_sidrena_change_first';
	const CHANGE_MAX_WAIT  = 300;
	// Since CX-SID-72 every queued build starts a run too (queue_public_xml()): while CHANGE_FIRST is there, the price
	// list is out of date, and its reader may build it (CX_Sidrena_Feed_Routes::freshen_for_reader()). How long the last
	// whole build took, in seconds (autoload no): a reader builds only when that fits in its wait.
	const TOOK_ROW         = 'cx_sidrena_build_took';
	// The tick (CX-SID-71): every 15 minutes, a build when what the price list is made of changed without a hook
	// (CX_Sidrena_Fingerprint). Its own interval, as the server cron of the instructions.
	const TICK_HOOK        = 'cx_sidrena_tick';
	const TICK_SCHEDULE    = 'cx_sidrena_15min';
	const TICK_INTERVAL    = 900;
	// The rebuild lock (CX-SID-119): a row in the options table, "<time>:<token>". One request wins the insert; a lock
	// older than REBUILD_STALE was left by a build that died, and exactly one request takes it over.
	const REBUILD_LOCK_ROW = 'cx_sidrena_rebuild.lock';
	const REBUILD_STALE    = 900; // 15 minutes, as the transient's expiry was
	// CX-SID-210: the owner's build runs in a request of the shop's front (front_build_url()).
	const FRONT_PARAM      = 'cx_sidrena_build'; // the one-off token on the front request
	const FRONT_FALLBACK   = 'cx_sidrena_front'; // 0: the front did not let the build through, it ran in admin
	const FRONT_ROW        = 'cx_sidrena_bt_'; // one options row per token: cx_sidrena_bt_<sha256 of the token, 40>
	const FRONT_TTL        = 120; // seconds a token is good for
	const BUSY_DELAY       = 60;  // a build that found another one running comes again after this many seconds
	const RETRY_OPTION     = 'cx_sidrena_rebuild_fails'; // failed builds in a row; deleted by a build that succeeds
	const RETRY_DELAYS     = array( 300, 900, 3600 );    // after the 1st, 2nd, and every later failure
	// The first price list waits for the first bazna (CX-SID-68): set by a build that published nothing for that reason,
	// deleted by a build that published. An options row, not a transient: it must outlive the request (a transient
	// lives only in one request's memory on a shop with W3TC's object-cache.php and its cache off).
	const AWAIT_BAZNA      = 'cx_sidrena_await_bazna';
	// The columns of the public files (CX_Sidrena_Feed_Files::COLUMNS_*). Every build stores it in the public meta; a
	// shop whose meta has another one (an update) gets one rebuild on the next visit, not at 00:05 (CX-SID-109).
	const FEED_LAYOUT      = '043'; // 043: the columns posebni_oblik_prodaje and cijena_za_jedinicu_mjere (CX-SID-277, the inspectorate's names); 030: the 0.3.0 rules (every sale DA 179, places 74, services 75/130/138, brand and EAN 122, tax 160, unit price 38), rebuilt right after the update to 0.3.0; before: 88 (0.2.3)

	/**
	 * Singleton.
	 *
	 * @var self|null
	 */
	private static $instance = null;

	/**
	 * While a feed is being written, product hooks must not schedule another run.
	 *
	 * @var bool
	 */
	private $suppress_change_queue = false;

	/**
	 * The 00:05 run clears the page caches itself, after the archive's upkeep (CX-SID-141).
	 *
	 * @var bool
	 */
	private $defer_cache_purge = false;

	/**
	 * The value of the rebuild lock row while this request holds it, else ''.
	 *
	 * @var string
	 */
	private $lock_value = '';

	/**
	 * @return self
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Hook download, regenerate, rewrite, and public serve.
	 */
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
		// A settings change: B2B on or off (CX-SID-28), anything else queues a build (CX-SID-71). Caught on the option
		// itself, so it works whoever writes it (the Settings form, CX-SID-31's switch, WP-CLI). The option written for
		// the first time (add_option: after a purge) fires add_option_*, not update_option_*.
		add_action( 'update_option_' . CX_Sidrena_Settings::OPTION_KEY, array( $this, 'after_settings_change' ), 10, 2 );
		add_action( 'add_option_' . CX_Sidrena_Settings::OPTION_KEY, array( $this, 'after_settings_added' ), 10, 2 );
		// Dates (CX-SID-71, 137): the date of every product without one of its own follows them.
		add_action( 'update_option_' . CX_Sidrena_Dates::OPTION, array( $this, 'queue_public_xml' ), 10, 0 );
		add_action( 'add_option_' . CX_Sidrena_Dates::OPTION, array( $this, 'queue_public_xml' ), 10, 0 );
		add_action( 'cx_sidrena_b2b_only_changed', array( $this, 'apply_b2b_only' ) );
		add_filter( 'query_vars', array( $this, 'register_query_var' ) );
		add_action( 'parse_request', array( $this, 'maybe_serve_public_xml' ), 0 );
		add_action( 'template_redirect', array( $this, 'maybe_serve_public_xml' ), 0 );
		add_action( 'admin_init', array( $this, 'handle_download' ) );
	}

	/**
	 * Pretty URLs: /sidrena-cijena.xml|.csv, /arhiva-sidrene-cijene, /sidrena-cjenik
	 */
	public function register_rewrite() {
		CX_Sidrena_Feed_Routes::instance()->register_rewrite();
	}

	/**
	 * Rewrite option value including Woo vs standalone mode.
	 *
	 * @return string
	 */
	public static function rewrite_fingerprint() {
		return CX_Sidrena_Feed_Routes::rewrite_fingerprint();
	}

	/**
	 * Flush permalinks once after adding archive routes.
	 */
	public function maybe_flush_rewrites() {
		CX_Sidrena_Feed_Routes::instance()->maybe_flush_rewrites();
	}

	/**
	 * Expose the public XML and archive query vars.
	 *
	 * @param array<int, string> $vars Query vars.
	 * @return array<int, string>
	 */
	public function register_query_var( $vars ) {
		return CX_Sidrena_Feed_Routes::instance()->register_query_var($vars);
	}

	/**
	 * Stream a file when the settings export form is submitted.
	 */

	public function handle_download() {
		if ( ! isset( $_POST['sidrena_cijena_action'] ) ) {
			return;
		}

		$action = sanitize_text_field( wp_unslash( $_POST['sidrena_cijena_action'] ) );
		if ( ! in_array( $action, array( 'export_cjenik', 'export_missing', 'export_template' ), true ) ) {
			return;
		}

		if ( ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			return;
		}

		check_admin_referer( 'sidrena_cijena_export', 'sidrena_cijena_export_nonce' );

		if ( 'export_template' === $action ) {
			CX_Sidrena_Feed_Files::instance()->send_import_template();
			return;
		}

		$format       = ( isset( $_POST['sidrena_cijena_export_format'] ) && 'xml' === $_POST['sidrena_cijena_export_format'] ) ? 'xml' : 'csv';
		$missing_only = ( 'export_missing' === $action );
		$public       = ! $missing_only;
		$rows         = $this->admin_codes( $this->collect_rows( $missing_only, $public ), $public ? 'id' : 'woo_id' );
		$stamp        = gmdate( 'Y-m-d' );
		$basename     = $missing_only ? 'sidrena-nedostaje-' . $stamp : 'sidrena-cjenik-' . $stamp;

		if ( 'xml' === $format ) {
			CX_Sidrena_Feed_Files::instance()->send_xml( $basename . '.xml', $rows, $missing_only, $public );
		} else {
			CX_Sidrena_Feed_Files::instance()->send_csv( $basename . '.csv', $rows, $public );
		}
	}

	/**
	 * The šifra of the admin's downloads (CX-SID-153): a WooCommerce variation without a SKU of its own gets
	 * CX_Sidrena_Feed_Rows::admin_sifra(), ID-<its id>, so the file comes back on Import to that variation. Each row is
	 * known by its WooCommerce id (the price list's id column; the file without bazna cijena has none, its rows carry
	 * woo_id). A manual row's id has its "d" with WooCommerce on, and it has no woo_id: never rewritten. The public files
	 * are built elsewhere and keep the parent's SKU (U13).
	 *
	 * @param array<int, array<string, string>> $rows Rows.
	 * @param string                            $key  The row's key that holds the WooCommerce id.
	 * @return array<int, array<string, string>>
	 */
	private function admin_codes( $rows, $key ) {
		if ( ! CX_Sidrena_Plugin::woocommerce_active() ) {
			return $rows; // manual rows only, with plain numbers for ids
		}

		$feed = CX_Sidrena_Feed_Rows::instance();
		foreach ( $rows as $i => $row ) {
			$id = isset( $row[ $key ] ) ? (string) $row[ $key ] : '';
			// Only a variation without a SKU of its own; every other row keeps its šifra as built (the meta is cached).
			if ( '' === $id || ! ctype_digit( $id ) || 'product_variation' !== get_post_type( (int) $id ) || '' !== (string) get_post_meta( (int) $id, '_sku', true ) ) {
				continue;
			}
			$product = wc_get_product( (int) $id );
			if ( $product ) {
				$rows[ $i ]['sku'] = $feed->admin_sifra( $product );
			}
		}

		return $rows;
	}

	/**
	 * Collect catalog rows: name, sku, prices.
	 *
	 * @param bool $missing_only Only products/variations without sidrena price.
	 * @param bool $public       Published catalog for the public XML (adds id/url).
	 * @return array<int, array<string, string>>
	 */
	public function collect_rows( $missing_only = false, $public = false, $only_ids = null, $catalog_scope = null ) {
		return CX_Sidrena_Feed_Rows::instance()->collect_rows($missing_only, $public, $only_ids, $catalog_scope);
	}

	/**
	 * xml or csv from settings.
	 *
	 * @return string
	 */
	public function export_format() {
		return CX_Sidrena_Feed_Files::instance()->export_format();
	}

	/**
	 * Live public filename for a format.
	 *
	 * @param string $format xml|csv.
	 * @return string
	 */
	public function live_filename( $format = '', $oznaka = '' ) {
		return CX_Sidrena_Feed_Files::instance()->live_filename($format, $oznaka);
	}

	/**
	 * Archive name from the 18 September 2026 ministry example:
	 * prodavaonica_Ilica 150 Zagreb_P-01_104_01.10.2026_07:45.xml
	 *
	 * Spaces, hyphens, and the typed case stay. Date is DD.MM.YYYY and time
	 * is HH:MM in the site timezone. A Windows disk cannot store the colon,
	 * so that server writes 07-45 instead.
	 *
	 * @param string              $format    xml|csv.
	 * @param int                 $timestamp Unix time of publication, 0 = now.
	 * @param int                 $pohrana   Storage sequence, 0 = next unused number (does not consume).
	 * @param array<string,mixed>|null $outlet Outlet row, or null for the single shop.
	 * @return string
	 */
	public function legal_filename( $format = '', $timestamp = 0, $pohrana = 0, $outlet = null ) {
		return CX_Sidrena_Archive::instance()->legal_filename($format, $timestamp, $pohrana, $outlet);
	}

	/**
	 * Last published legal filename, or a preview of the next one.
	 *
	 * @param string $format xml|csv.
	 * @return string
	 */
	public function published_filename( $format = '' ) {
		return CX_Sidrena_Archive::instance()->published_filename($format);
	}

	/**
	 * Build an XML document string.
	 *
	 * @param array<int, array<string, string>> $rows           Rows.
	 * @param string                            $root           Root element name.
	 * @param bool                              $public_fields  The public price list's columns.
	 * @return string
	 */
	public function build_xml_string( $rows, $root, $public_fields = false ) {
		return CX_Sidrena_Feed_Files::instance()->build_xml_string($rows, $root, $public_fields);
	}

	/**
	 * Absolute directory for the public XML file.
	 *
	 * @return string
	 */
	public function get_public_dir() {
		return CX_Sidrena_Feed_Files::instance()->get_public_dir();
	}

	/**
	 * Absolute path of the live public feed.
	 *
	 * @param string $format xml|csv, empty = current setting.
	 * @return string
	 */
	public function get_public_path( $format = '', $oznaka = '' ) {
		return CX_Sidrena_Feed_Files::instance()->get_public_path($format, $oznaka);
	}

	/**
	 * Absolute path of the generated HTML table for the public page and shortcode.
	 *
	 * @param string $oznaka Outlet code, empty for the full catalog.
	 * @return string
	 */
	public function get_cjenik_html_path( $oznaka = '' ) {
		return CX_Sidrena_Feed_Files::instance()->get_cjenik_html_path($oznaka);
	}

	/**
	 * Public URL (pretty permalink, or query fallback).
	 *
	 * @param string $format xml|csv, empty = current setting.
	 * @return string
	 */
	public function get_public_url( $format = '', $oznaka = '' ) {
		return CX_Sidrena_Feed_Files::instance()->get_public_url($format, $oznaka);
	}

	/**
	 * Public archive index URL.
	 *
	 * @return string
	 */
	public function get_archive_url() {
		return CX_Sidrena_Feed_Files::instance()->get_archive_url();
	}

	/**
	 * Public HTML pricelist URL (standalone mode).
	 *
	 * @return string
	 */
	public function get_cjenik_url( $oznaka = '' ) {
		return CX_Sidrena_Feed_Files::instance()->get_cjenik_url( $oznaka );
	}

	/**
	 * Public URL for one archived feed file.
	 *
	 * @param string $name_or_date Legal filename or legacy d-m-Y.
	 * @param string $ext          xml|csv (legacy date URLs).
	 * @return string
	 */
	public function get_archive_file_url( $name_or_date, $ext = 'xml' ) {
		return CX_Sidrena_Feed_Files::instance()->get_archive_file_url($name_or_date, $ext);
	}

	/**
	 * Directory for dated archive XML files.
	 *
	 * @return string
	 */
	public function get_archive_dir() {
		return CX_Sidrena_Archive::instance()->get_archive_dir();
	}

	/**
	 * The webshop's newest archive file. The build itself archives (CX-SID-27); callers that still run this after
	 * regenerate_public_xml() change nothing.
	 *
	 * @return string|WP_Error Path or error.
	 */
	public function archive_public_xml() {
		return CX_Sidrena_Archive::instance()->archive_public_xml();
	}

	/**
	 * Archived feed files, newest first. Older days keep their original xml/csv type.
	 *
	 * @return array<int, array{date:string,ext:string,name:string,path:string,url:string,bytes:int}>
	 */
	public function get_archive_files() {
		return CX_Sidrena_Archive::instance()->get_archive_files();
	}

	/**
	 * Align the daily cron with the setting: 00:05 on the legal clock (CX_Sidrena_Archive::legal_timezone).
	 */
	public function sync_daily_schedule() {
		if ( 'yes' !== CX_Sidrena_Settings::instance()->get( 'daily_xml' ) ) {
			wp_clear_scheduled_hook( self::DAILY_HOOK );
			return;
		}

		$next = wp_next_scheduled( self::DAILY_HOOK );
		if ( $next && $this->timestamp_is_daily_hour( $next ) ) {
			return;
		}

		wp_clear_scheduled_hook( self::DAILY_HOOK );
		wp_schedule_event( $this->next_daily_timestamp(), 'daily', self::DAILY_HOOK );
	}

	/**
	 * The tick's interval (CX-SID-71). Its name is not translated: only cron tools show it.
	 *
	 * @param array<string, array<string, mixed>> $schedules WordPress's schedules.
	 * @return array<string, array<string, mixed>>
	 */
	public static function cron_schedules( $schedules ) {
		$schedules = is_array( $schedules ) ? $schedules : array();
		$schedules[ self::TICK_SCHEDULE ] = array(
			'interval' => self::TICK_INTERVAL,
			'display'  => 'CX Sidrena: 15 min',
		);

		return $schedules;
	}

	/**
	 * One tick event every 15 minutes, none on a B2B shop (nothing is published there). A request that finds it in place
	 * reads the cron array WordPress already holds and writes nothing.
	 */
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

	/**
	 * The tick (CX-SID-71): a build when what the price list is made of differs from what the last build was made of,
	 * e.g. a price an ERP wrote straight into the database. Pravilnik 1584 art. 3(5): a changed price list is published
	 * by 11:00 on the day of the change, not at the next 00:05.
	 *
	 * Nothing while there is no reason to look: a B2B shop (a stale event), a build already queued (it saves its own
	 * fingerprint) or running, failed builds waiting for their retry (CX-SID-119's 5, 15, 60 minutes rule; a build from
	 * every tick would be every 15 minutes, Rook Q1), and a shop without its OIB, whose builds are refused (CX-SID-159).
	 */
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

	/**
	 * Cron callback, 00:05: the morning file. The build archives what it publishes (CX_Sidrena_Archive::publish()),
	 * then the archive's upkeep (CX_Sidrena_Archive::maintain()).
	 */

	public function run_daily_regenerate() {
		$this->defer_cache_purge = true;
		try {
			$result = $this->regenerate_public_xml();
		} finally {
			$this->defer_cache_purge = false;
		}
		// Also when the build failed: files no longer public (replaced more than 15 days ago) are kept, kept files past
		// their period go.
		CX_Sidrena_Archive::instance()->maintain();
		// The pages with our shortcodes, once, with the archive as it is now (CX-SID-141).
		if ( ! is_wp_error( $result ) ) {
			CX_Sidrena_Page_Cache::purge();
		}
	}

	/**
	 * Queue a one-off public XML build (activation, a setting, Dates, places, the tick, a visit to a missing file). The
	 * price list is out of date from now until a build starts (CHANGE_FIRST, CX-SID-72).
	 */

	public function queue_public_xml() {
		if ( CX_Sidrena_Settings::instance()->is_b2b_only() ) {
			return;
		}

		$this->change_started( time() );
		// A build already due within a minute is enough (a change's); a retry an hour away is not (CX-SID-119).
		$this->queue_build( 5, self::CHANGE_DELAY );
	}

	/**
	 * The start of the run of changes (CHANGE_FIRST): the one there is, or this change's.
	 *
	 * @param int $now Now.
	 * @return int The run's start.
	 */
	private function change_started( $now ) {
		$first = get_option( self::CHANGE_FIRST, false );
		// None yet, or not a time this code wrote (a string, a time ahead of the clock): this change starts the run.
		if ( ! is_numeric( $first ) || (int) $first > $now ) {
			update_option( self::CHANGE_FIRST, $now, false );
			return $now;
		}

		return (int) $first;
	}

	/**
	 * One queued build in $delay seconds, unless one is already due within $enough seconds. A later one (a retry of a
	 * failed build) is replaced by this sooner one; if that fails too, it queues its own retry.
	 *
	 * @param int $delay  Seconds from now.
	 * @param int $enough An existing build due within this many seconds is kept.
	 */
	private function queue_build( $delay, $enough ) {
		$next = wp_next_scheduled( self::GENERATE_HOOK );
		if ( $next && (int) $next <= time() + (int) $enough ) {
			return;
		}

		wp_clear_scheduled_hook( self::GENERATE_HOOK );
		wp_schedule_single_event( time() + (int) $delay, self::GENERATE_HOOK );
	}

	/**
	 * A build failed when the owner asked for it (Settings, Status): the next attempt within 5 minutes, also when the
	 * retries are already an hour apart, so the message "in a few minutes" is true (CX-SID-119).
	 */
	public function retry_soon() {
		if ( CX_Sidrena_Settings::instance()->is_b2b_only() ) {
			return;
		}

		$this->queue_build( self::RETRY_DELAYS[0], self::RETRY_DELAYS[0] );
	}

	/**
	 * The token of this request's front build, set when the plugin loaded with a valid one; '' otherwise.
	 *
	 * @var string
	 */
	private static $front_token = '';

	/**
	 * The owner's build ("Save and generate now", "Update now"; CX-SID-210): the build itself, the archive, the flag,
	 * a retry soon after a failure. The same wherever it runs (the front request, or admin when the front did not let it
	 * through).
	 *
	 * @return string The flag (result_flag()).
	 */
	public function owner_build() {
		$result = $this->regenerate_public_xml();
		if ( ! is_wp_error( $result ) ) {
			$this->archive_public_xml();
		}
		// Busy is not a failure: the build that was running is followed by one with what was just saved (CX-SID-119).
		$flag = self::result_flag( $result );
		if ( in_array( $flag, array( '0', 'fail' ), true ) ) {
			$this->retry_soon();
		}

		return $flag;
	}

	/**
	 * Where the owner's browser goes to build the price list (CX-SID-210): the shop's home page with a one-off token.
	 *
	 * A price list shows what a customer pays. Some discount plugins add their price filters only when the request is
	 * not an admin one, decided when they load (WooCommerce Advanced Discounts, class-wad.php:76-80), or only for a
	 * visitor who is not logged in. Inside the admin request those filters do not exist, so nothing done there (a user
	 * of 0, a front "screen") gives the customer's price, while cron's builds did: the file depended on who built it.
	 * So the owner's own browser makes one request to the front, as a visitor: no cron and no request from the site to
	 * itself (both fail on hosts that block them). The token is one row of its own, good for FRONT_TTL seconds, for this
	 * user, with the admin address to return to (never taken from the request) and the name of its flag.
	 *
	 * @param string $return_url The admin page the owner returns to (its flag is added to it).
	 * @param string $flag_key   sidrena_xml (Settings) or cx_updated (Status).
	 * @return string The URL, or '' when the token could not be stored (then the build runs in admin, as before).
	 */
	public static function front_build_url( $return_url, $flag_key ) {
		global $wpdb;

		self::front_forget_expired();
		$token = wp_generate_password( 32, false );
		$value = ( time() + self::FRONT_TTL ) . '|' . get_current_user_id() . '|' . $flag_key . '|' . $return_url;
		$saved = $wpdb->insert( $wpdb->options, array( 'option_name' => self::front_row_name( $token ), 'option_value' => $value, 'autoload' => 'no' ) ); // phpcs:ignore WordPress.DB
		if ( 1 !== (int) $saved ) {
			return '';
		}

		return add_query_arg( self::FRONT_PARAM, $token, home_url( '/' ) );
	}

	/**
	 * At the plugin's load (cx-sidrena.php), before any other plugin of ours runs: a front request with a valid token
	 * becomes a visitor's. Its cookies are emptied for this request only (the browser keeps them), so nobody is logged
	 * in, no cart or currency of the owner's is read, and plugins decide as for any customer. Plugins loaded before ours
	 * (must-use plugins, and plugins before it in the list) may already have read them. The build runs on wp_loaded
	 * (front_build_run()); if the request ends before it, the owner goes back to admin (front_build_shutdown()).
	 * In admin, the address it comes back to: front_fallback().
	 */
	public static function front_build_early() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- a one-off token, checked against its row
		if ( ! isset( $_GET[ self::FRONT_PARAM ] ) || ! is_string( $_GET[ self::FRONT_PARAM ] ) ) {
			return;
		}
		$token = $_GET[ self::FRONT_PARAM ]; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- checked by its form below
		if ( is_admin() ) {
			if ( isset( $_GET[ self::FRONT_FALLBACK ] ) ) {
				add_action( 'admin_init', array( __CLASS__, 'front_fallback' ), 1 );
			}
			return;
		}
		// phpcs:enable
		if ( ! self::front_token_form( $token ) || ! self::front_request_ok() ) {
			return;
		}
		$row = self::front_row( $token );
		if ( null === $row || $row['exp'] < time() ) {
			return; // used, expired or unknown: the page as for anyone, nothing built
		}

		self::$front_token = $token;
		$_COOKIE           = array();
		unset( $_SERVER['HTTP_COOKIE'] );
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		ob_start();
		// After init (WooCommerce's post types on 5, a guard's checks on 10) and wp_loaded's own work (a discount plugin
		// sets itself up there), before parse_request, wp and template_redirect: WooCommerce's "Coming soon" and the
		// "under construction" plugins stop a visitor only there, after the build.
		add_action( 'wp_loaded', array( __CLASS__, 'front_build_run' ), 1000 );
		// Priority 0: before WordPress flushes the output buffers (wp_ob_end_flush_all, priority 1).
		add_action( 'shutdown', array( __CLASS__, 'front_build_shutdown' ), 0 );
	}

	/**
	 * wp_loaded, on the front request with a valid token: the build, then back to the admin page with its flag.
	 */
	public static function front_build_run() {
		if ( '' === self::$front_token || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}
		$row = self::front_take( self::$front_token );
		if ( null === $row ) {
			return; // another request with the same token took it: it builds, this one does not
		}

		wp_raise_memory_limit( 'admin' ); // the limit the build had in admin
		$flag = self::instance()->owner_build();
		self::front_leave();
		wp_safe_redirect( add_query_arg( $row['key'], $flag, $row['url'] ) );
		exit;
	}

	/**
	 * At the end of the front request: the token was not used, so something stopped a visitor before the build (a
	 * maintenance or security plugin). Its page is dropped and the owner goes back to the admin page, where the build
	 * runs as before 0.3.4, and the notice says the customers' discounts may be missing (front_fallback()). Not when the
	 * output was already sent, or the token was used (built, or taken by another request).
	 */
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

	/**
	 * Before the front request's redirect: nothing of its own output, and no cookie set for the visitor it was (the
	 * owner's browser keeps its own session and cart).
	 */
	private static function front_leave() {
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		if ( ! headers_sent() ) {
			header_remove( 'Set-Cookie' );
			if ( function_exists( 'nocache_headers' ) ) {
				nocache_headers();
			}
		}
	}

	/**
	 * admin_init, the address the front request came back to (cx_sidrena_front=0 and the token): the token is this
	 * user's and unused, so the build runs here, as before 0.3.4, and the page says so (CX_Sidrena_Admin::fallback_text()).
	 * Any other token: the page as it is, nothing built.
	 */
	public static function front_fallback() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the token is the check
		$token = isset( $_GET[ self::FRONT_PARAM ] ) && is_string( $_GET[ self::FRONT_PARAM ] ) ? $_GET[ self::FRONT_PARAM ] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		// phpcs:enable
		if ( wp_doing_ajax() || ! self::front_token_form( $token ) || ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			return;
		}
		$row = self::front_row( $token );
		if ( null === $row || (int) $row['user'] !== get_current_user_id() || $row['exp'] < time() ) {
			return;
		}
		$row = self::front_take( $token );
		if ( null === $row ) {
			return;
		}

		$flag = self::instance()->owner_build();
		wp_safe_redirect(
			add_query_arg(
				array(
					$row['key']          => $flag,
					self::FRONT_FALLBACK => '0',
				),
				$row['url']
			)
		);
		exit;
	}

	/**
	 * A plain front page request: not admin, AJAX, cron, WP-CLI, XML-RPC or REST, and a GET of index.php.
	 *
	 * @return bool
	 */
	private static function front_request_ok() {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		if ( 'GET' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) || isset( $_GET['rest_route'] ) ) { // phpcs:ignore WordPress.Security
			return false;
		}
		if ( isset( $GLOBALS['pagenow'] ) && 'index.php' !== $GLOBALS['pagenow'] ) {
			return false;
		}
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : ''; // phpcs:ignore WordPress.Security
		$path = (string) strtok( $uri, '?' );
		$rest = '/' . ( function_exists( 'rest_get_url_prefix' ) ? rest_get_url_prefix() : 'wp-json' );

		return false === strpos( $path . '/', $rest . '/' );
	}

	/**
	 * @param mixed $token From the request.
	 * @return bool 32 letters and digits, as front_build_url() makes them.
	 */
	private static function front_token_form( $token ) {
		return is_string( $token ) && 1 === preg_match( '/\A[A-Za-z0-9]{32}\z/', $token );
	}

	/**
	 * @param string $token Token.
	 * @return string Its options row.
	 */
	private static function front_row_name( $token ) {
		return self::FRONT_ROW . substr( hash( 'sha256', $token ), 0, 40 );
	}

	/**
	 * The token's row, read without taking it.
	 *
	 * @param string $token Token.
	 * @return array{exp:int, user:int, key:string, url:string}|null
	 */
	private static function front_row( $token ) {
		global $wpdb;

		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::front_row_name( $token ) ) ); // phpcs:ignore WordPress.DB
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

	/**
	 * Take the token: its row is deleted, and only the request whose DELETE removed it gets it (one token, one build,
	 * also for two requests at the same time). An expired one is deleted and given to nobody.
	 *
	 * @param string $token Token.
	 * @return array{exp:int, user:int, key:string, url:string}|null
	 */
	private static function front_take( $token ) {
		global $wpdb;

		$row = self::front_row( $token );
		if ( null === $row ) {
			return null;
		}
		$gone = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::front_row_name( $token ) ) ); // phpcs:ignore WordPress.DB
		if ( 1 !== (int) $gone || $row['exp'] < time() ) {
			return null;
		}

		return $row;
	}

	/**
	 * Tokens never used (the owner closed the tab) go when a new one is made.
	 */
	private static function front_forget_expired() {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::FRONT_ROW ) . '%' ) ); // phpcs:ignore WordPress.DB
		foreach ( (array) $rows as $r ) {
			if ( (int) strtok( (string) $r->option_value, '|' ) < time() ) {
				$wpdb->delete( $wpdb->options, array( 'option_name' => $r->option_name ) ); // phpcs:ignore WordPress.DB
			}
		}
	}

	/**
	 * What the owner is told about a build's result (Settings ?sidrena_xml=, Status ?cx_updated=):
	 * '1' built, 'b2b' nothing to publish, 'nobazna' the first price list waits for the first bazna (CX-SID-68), 'nooib'
	 * no OIB or MBO, so nothing is published (CX-SID-159), 'busy' another build was running (this one comes after it),
	 * '2' no outlet has products, '0' a file or folder could not be written (the uploads folder), 'fail' any other
	 * failure.
	 *
	 * @param array<string, mixed>|WP_Error $result The build's result.
	 * @return string
	 */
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

	/**
	 * Rebuild the public file a minute after the last price, sale, or stock change.
	 *
	 * Each new change pushes the single cron event forward, so a burst of saves writes the catalog once, but never
	 * further than CHANGE_MAX_WAIT after the first change since the last build (CX-SID-71: stock that changes every
	 * few seconds would otherwise hold the build off until 00:05). The daily 00:05 job is a separate hook and stays.
	 */
	public function queue_feed_after_change() {
		if ( $this->suppress_change_queue || CX_Sidrena_Settings::instance()->is_b2b_only() ) {
			return;
		}

		$now  = time();
		$wait = min( self::CHANGE_DELAY, max( 0, $this->change_started( $now ) + self::CHANGE_MAX_WAIT - $now ) );

		wp_clear_scheduled_hook( self::GENERATE_HOOK );
		wp_schedule_single_event( $now + $wait, self::GENERATE_HOOK );
	}

	/**
	 * Run $fn with the product hooks' build queue off (CX-SID-223, Rook 4990/5001): WooCommerce's scheduled-sale job, run
	 * by a ping right before our own build in the same request, saves the products it changes; that build has them, so
	 * they queue no second one (on S14 a build takes 250 of 256 MB).
	 *
	 * @param callable $fn What to run.
	 * @return mixed What $fn returns.
	 */
	public function without_change_queue( $fn ) {
		$was                         = $this->suppress_change_queue;
		$this->suppress_change_queue = true;
		try {
			return $fn();
		} finally {
			$this->suppress_change_queue = $was;
		}
	}

	/**
	 * Queue a rebuild when a product or variation is trashed, restored, or deleted.
	 *
	 * @param int $post_id Post ID.
	 */
	public function queue_feed_after_product_post( $post_id ) {
		$type = get_post_type( $post_id );
		if ( ! in_array( $type, array( 'product', 'product_variation' ), true ) ) {
			return;
		}

		$this->queue_feed_after_change();
	}

	/**
	 * Cron callback for the one-off build (a change, activation, a setting). The build archives what it publishes.
	 */

	public function run_queued_generate() {
		$this->regenerate_public_xml();
	}

	/**
	 * Public feed hits never build the catalog. A missing file is queued once.
	 */
	public function maybe_ensure_public_xml_on_init() {
		CX_Sidrena_Feed_Routes::instance()->maybe_ensure_public_xml_on_init();
	}

	/**
	 * One catalog rebuild at a time (CX-SID-119). The old lock was a transient, read and then written, so two requests
	 * could both take it. Now a row in the options table: INSERT IGNORE lets one request win. A lock older than
	 * REBUILD_STALE was left by a build that died; the UPDATE checks the old value, so only one request takes it over.
	 * While a build of 0.2.2 may still run (the update's window), its transient counts as busy too.
	 *
	 * @return bool
	 */
	private function acquire_rebuild_lock() {
		global $wpdb;

		// A build: none of its own queries from a database query cache (the lock, the counter; CX-SID-119 dopuna).
		CX_Sidrena_Archive::no_db_cache();
		if ( get_transient( self::REBUILD_LOCK ) ) {
			return false;
		}

		$mine = time() . ':' . wp_generate_password( 20, false );
		for ( $try = 0; $try < 2; $try++ ) {
			$suppress = $wpdb->suppress_errors( true );
			$ins      = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", self::REBUILD_LOCK_ROW, $mine ) ); // phpcs:ignore WordPress.DB
			$wpdb->suppress_errors( $suppress );
			if ( $ins ) {
				$this->lock_value = $mine;
				return true;
			}

			$held = $this->rebuild_lock_value();
			if ( null === $held ) {
				continue; // released in between: try again
			}
			if ( (int) $held > time() - self::REBUILD_STALE ) {
				return false;
			}

			$took = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $mine, self::REBUILD_LOCK_ROW, $held ) ); // phpcs:ignore WordPress.DB
			if ( 1 === (int) $took ) {
				$this->lock_value = $mine;
				return true;
			}

			return false; // another request took it over first
		}

		return false;
	}

	/**
	 * Release the lock, only if it is still ours: a build that ran past REBUILD_STALE and was taken over must not
	 * remove the lock of the build that took over.
	 */
	private function release_rebuild_lock() {
		global $wpdb;

		if ( '' === $this->lock_value ) {
			return;
		}

		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::REBUILD_LOCK_ROW, $this->lock_value ) ); // phpcs:ignore WordPress.DB
		$this->lock_value = '';
	}

	/**
	 * @return string|null The lock row's value, or null when nobody holds it.
	 */
	private function rebuild_lock_value() {
		global $wpdb;

		$held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::REBUILD_LOCK_ROW ) ); // phpcs:ignore WordPress.DB

		return null === $held ? null : (string) $held;
	}

	/**
	 * Whether a rebuild is running now (a lock younger than REBUILD_STALE, or the transient of 0.2.2).
	 *
	 * @return bool
	 */
	public function rebuild_running() {
		// Reached on a public visit only when a rebuild may be queued (a missing file, an older layout), never on an
		// ordinary page view (CX_Sidrena_Feed_Routes::schedule_public_rebuild(); Rook, 2925).
		CX_Sidrena_Archive::no_db_cache();
		if ( get_transient( self::REBUILD_LOCK ) ) {
			return true;
		}

		$held = $this->rebuild_lock_value();

		return null !== $held && (int) $held > time() - self::REBUILD_STALE;
	}

	/**
	 * Another build holds the lock: this one is not dropped but comes again after BUSY_DELAY (CX-SID-119). Read at
	 * its start, so what was saved meanwhile (the OIB in the file name) is in it.
	 *
	 * @return WP_Error
	 */
	private function busy() {
		$this->queue_build( self::BUSY_DELAY, self::BUSY_DELAY );

		return new WP_Error( 'sidrena_xml_busy', __( 'The public price list is already being generated.', 'cx-sidrena' ) );
	}

	/**
	 * After a build: a failure queues its retry in 5, then 15 minutes, then every hour until one succeeds; a success
	 * clears the count (CX-SID-119). Not a failure: busy (it is queued), B2B (nothing to publish), no outlet products,
	 * no bazna yet (CX-SID-68: the first bazna queues the build, as every product change does), no OIB or MBO
	 * (CX-SID-159: saving it in Settings queues the build; a retry would only be refused again, for ever).
	 *
	 * @param array<string, mixed>|WP_Error $result The build's result.
	 */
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

	/**
	 * Build the public XML if the file is missing. Wp-admin only; public requests queue cron.
	 *
	 * @return array<string, mixed>|WP_Error|true True when the file already exists.
	 */

	public function maybe_ensure_public_xml() {
		if ( CX_Sidrena_Settings::instance()->is_b2b_only() ) {
			return true; // nothing is published (CX-SID-28)
		}

		if ( ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			CX_Sidrena_Feed_Routes::instance()->schedule_public_rebuild_if_missing();
			return true;
		}

		// One price list for all places (CX-SID-113): a place's address is the webshop's file.
		if ( CX_Sidrena_Settings::instance()->is_multi_poslovnica() && ! CX_Sidrena_Settings::instance()->is_isti_cjenik() ) {
			$oznaka = CX_Sidrena_Feed_Routes::instance()->requested_oznaka();
			if ( '' === $oznaka ) {
				return true;
			}

			if ( file_exists( $this->get_public_path( $this->export_format(), $oznaka ) ) ) {
				return true;
			}

			if ( CX_Sidrena_Feed_Routes::instance()->outlet_has_nothing( $oznaka ) ) {
				return true; // nothing to publish: the address answers 404 with the reason (CX-SID-74, N4)
			}

			return $this->regenerate_one_outlet( $oznaka );
		}

		if ( file_exists( $this->get_public_path() ) ) {
			return true;
		}

		return $this->regenerate_public_xml();
	}

	public function get_next_daily_timestamp() {
		$next = wp_next_scheduled( self::DAILY_HOOK );
		return $next ? (int) $next : 0;
	}

	/**
	 * Whether a timestamp falls on 00:05 on the legal clock.
	 *
	 * @param int $timestamp Unix timestamp.
	 * @return bool
	 */

	private function timestamp_is_daily_hour( $timestamp ) {
		$dt = new DateTime( '@' . (int) $timestamp );
		$dt->setTimezone( CX_Sidrena_Archive::legal_timezone() );

		return self::DAILY_HOUR === (int) $dt->format( 'G' ) && self::DAILY_MINUTE === (int) $dt->format( 'i' );
	}

	/**
	 * Next 00:05 on the legal clock (after midnight, before the 11:00 deadline).
	 *
	 * @return int
	 */

	private function next_daily_timestamp() {
		$tz   = CX_Sidrena_Archive::legal_timezone();
		$now  = new DateTime( 'now', $tz );
		$next = new DateTime( sprintf( 'today %02d:%02d:00', self::DAILY_HOUR, self::DAILY_MINUTE ), $tz );

		if ( $next <= $now ) {
			$next->modify( '+1 day' );
		}

		return $next->getTimestamp();
	}

	/**
	 * Last public XML generation meta.
	 *
	 * @return array<string, mixed>
	 */

	public function get_public_meta() {
		$stored = get_option( self::PUBLIC_OPTION, array() );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Drop this request's copy of the meta, so the next get_public_meta() reads it from the database (CX-SID-72, return
	 * 1): a reader whose copy is older than the database's, after a build in another worker. The option is stored with
	 * update_option() and no autoload argument, so its copy is in alloptions (autoloaded) or under its own name; both go.
	 * A persistent object cache loses them too and fills them again on the next read.
	 */
	public function forget_cached_meta() {
		wp_cache_delete( self::PUBLIC_OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
	}

	/**
	 * Write the public catalog XML to uploads.
	 *
	 * @return array<string, mixed>|WP_Error
	 */

	public function regenerate_public_xml() {
		if ( CX_Sidrena_Settings::instance()->is_b2b_only() ) {
			return $this->b2b_no_price_list();
		}

		// No OIB or MBO: nothing is built and nothing is written (CX-SID-159, waiting_for_legal_id()).
		if ( $this->waiting_for_legal_id() ) {
			$result = $this->no_legal_id();
			$this->after_build( $result );
			return $result;
		}

		if ( ! $this->acquire_rebuild_lock() ) {
			return $this->busy();
		}
		$started = microtime( true );

		// What this build is made of (CX-SID-71), read before its rows, so a change written while it runs differs from it
		// and the next tick queues a build. A change from now on starts a new run of changes (CHANGE_FIRST).
		try {
			$fingerprint = CX_Sidrena_Fingerprint::compute();
		} catch ( Throwable $e ) {
			$fingerprint = '';
		}
		delete_option( self::CHANGE_FIRST );

		$this->suppress_change_queue = true;

		try {
			// The whole build as a visitor, whoever started it (CX-SID-28): the rows, the files and the HTML table.
			$result = CX_Sidrena_Feed_Rows::as_visitor(
				function () {
					return $this->build_public_feeds();
				}
			);
			if ( ! is_wp_error( $result ) ) {
				// Only after a complete build in the current format: until then the old file is the only price list.
				CX_Sidrena_Feed_Files::instance()->remove_other_format_live( $this->export_format() );
			}
		} catch ( Throwable $e ) {
			$result = $this->feed_failure( $e );
		} finally {
			$this->suppress_change_queue = false;
			$this->release_rebuild_lock();
		}

		$this->after_build( $result );
		// Kept after a build that published, or that read everything and found nothing to publish (no bazna yet, places
		// without products): the tick would otherwise queue the same full build every 15 minutes. Never after a failure.
		if ( ! is_wp_error( $result ) || in_array( $result->get_error_code(), array( 'sidrena_no_bazna', 'sidrena_poslovnice_empty' ), true ) ) {
			CX_Sidrena_Fingerprint::save( $fingerprint );
			// How long a whole build takes on this shop (CX-SID-72), its fingerprint included: what a reader would wait.
			update_option( self::TOOK_ROW, (string) max( 1, (int) ceil( microtime( true ) - $started ) ), false );
		}
		// A page cache keeps the pages with our shortcodes: they show the new price list once cleared (CX-SID-141).
		if ( ! is_wp_error( $result ) && ! $this->defer_cache_purge ) {
			CX_Sidrena_Page_Cache::purge();
		}

		return $result;
	}

	/**
	 * The live files of the webshop (and of every outlet), under the rebuild lock.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private function build_public_feeds() {
		if ( CX_Sidrena_Settings::instance()->is_isti_cjenik() ) {
			return $this->build_all_places();
		}
		if ( CX_Sidrena_Settings::instance()->is_multi_poslovnica() ) {
			return $this->regenerate_poslovnice_feeds();
		}

		if ( CX_Sidrena_Plugin::woocommerce_active() && ! function_exists( 'wc_get_products' ) ) {
			return new WP_Error( 'sidrena_xml_wc', __( 'WooCommerce is not ready to generate the price list.', 'cx-sidrena' ) );
		}

		try {
			$rows    = $this->collect_rows( false, true, null, null );
			$waiting = $this->wait_for_first_bazna( array( $rows ) );
			if ( null !== $waiting ) {
				return $waiting;
			}

			$result = CX_Sidrena_Feed_Files::instance()->write_feed_file( $rows, '' );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			CX_Sidrena_Feed_Files::instance()->remove_other_places_live( array() ); // the last place was deleted (CX-SID-74, N6)

			update_option( self::PUBLIC_OPTION, $result + array( 'layout' => self::FEED_LAYOUT ) );
			delete_option( self::AWAIT_BAZNA );

			return $result;
		} catch ( Throwable $e ) {
			return $this->feed_failure( $e );
		}
	}

	/**
	 * One price list for every place of sale (CX-SID-113; NN 132/2026-1584 art. 6(4)): the webshop's rows (WooCommerce
	 * and its own manual rows, also those picked for a place without WooCommerce: T76, the whole list) in one pair of
	 * files named OIB_ZA_SVA_PRODAJNA_MJESTA_ROBA|USLUGA_..., at the webshop's addresses, with the webshop's storage
	 * numbers. The places' own live files and pages go: their addresses give this price list (CX_Sidrena_Feed_Routes);
	 * their archive stays, 15 days from the replacement (CX_Sidrena_Archive::public_files()).
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private function build_all_places() {
		if ( CX_Sidrena_Plugin::woocommerce_active() && ! function_exists( 'wc_get_products' ) ) {
			return new WP_Error( 'sidrena_xml_wc', __( 'WooCommerce is not ready to generate the price list.', 'cx-sidrena' ) );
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
		} catch ( Throwable $e ) {
			return $this->feed_failure( $e );
		}
	}

	/**
	 * Rebuild every outlet feed that has products.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private function regenerate_poslovnice_feeds() {
		if ( CX_Sidrena_Plugin::woocommerce_active() && ! function_exists( 'wc_get_products' ) ) {
			return new WP_Error( 'sidrena_xml_wc', __( 'WooCommerce is not ready to generate the price list.', 'cx-sidrena' ) );
		}

		try {
			$prev    = $this->get_public_meta();
			$stored  = ( isset( $prev['outlets'] ) && is_array( $prev['outlets'] ) ) ? $prev['outlets'] : array();
			$total   = 0;
			$latest  = 0;

			$bundle   = CX_Sidrena_Feed_Rows::instance()->collect_public_by_scope();
			$web_rows = isset( $bundle['webshop'] ) ? $bundle['webshop'] : array();
			$scoped   = isset( $bundle['outlets'] ) && is_array( $bundle['outlets'] ) ? $bundle['outlets'] : array();
			// A bazna in any one outlet publishes them all (CX-SID-68): the webshop and every outlet are one price list.
			$waiting = $this->wait_for_first_bazna( array_merge( array( $web_rows ), array_values( $scoped ) ) );
			if ( null !== $waiting ) {
				return $waiting;
			}

			$web = CX_Sidrena_Feed_Files::instance()->write_feed_file( $web_rows, '' );
			if ( is_wp_error( $web ) ) {
				return $web;
			}
			$total  += (int) $web['count'];
			$latest  = max( $latest, (int) $web['generated'] );

			$built = array();
			foreach ( CX_Sidrena_Poslovnice::instance()->with_products() as $outlet ) {
				$rows   = isset( $scoped[ $outlet['oznaka'] ] ) ? $scoped[ $outlet['oznaka'] ] : null;
				$result = $this->write_outlet_feed( $outlet, $stored, $rows );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				$built[ $outlet['oznaka'] ] = $result;
				$total                     += (int) $result['count'];
				$latest                     = max( $latest, (int) $result['generated'] );
			}
			// A place with only rows by agreement (CX-SID-76) has its page and no file, not even an empty one, and no entry
			// (CX-SID-145, Kai 3338): only its HTML is written, and its live XML/CSV from when it had products go (its
			// archive stays, art. 3(6)).
			$pages = array();
			foreach ( CX_Sidrena_Poslovnice::instance()->with_pages() as $outlet ) {
				if ( isset( $built[ $outlet['oznaka'] ] ) ) {
					continue;
				}
				$html = CX_Sidrena_Feed_Files::instance()->write_cjenik_html( array(), $outlet['oznaka'] );
				if ( is_wp_error( $html ) ) {
					return $html;
				}
				$pages[] = $outlet['oznaka'];
			}
			// A place that is gone, renamed or has nothing to publish has no live files and no entry (CX-SID-74, N6).
			$stored = $built;
			CX_Sidrena_Feed_Files::instance()->remove_other_places_live( array_keys( $built ), $pages );

			$meta = array(
				'generated' => $latest > 0 ? $latest : time(),
				'count'     => $total,
				'format'    => $this->export_format(),
				'published' => $web['published'],
				'filename'  => $web['filename'],
				'pohrana'   => $web['pohrana'],
				'outlets'   => $stored,
				'layout'    => self::FEED_LAYOUT,
			);
			$meta['webshop'] = $web;
			update_option( self::PUBLIC_OPTION, $meta );
			delete_option( self::AWAIT_BAZNA );

			return $meta;
		} catch ( Throwable $e ) {
			return $this->feed_failure( $e );
		}
	}

	/**
	 * Rebuild one outlet when its public URL is opened and the file is missing.
	 *
	 * @param string $oznaka Object code.
	 * @return array<string, mixed>|WP_Error|true
	 */

	private function regenerate_one_outlet( $oznaka ) {
		if ( CX_Sidrena_Settings::instance()->is_b2b_only() ) {
			return $this->b2b_no_price_list();
		}

		if ( $this->waiting_for_legal_id() ) {
			return $this->no_legal_id(); // CX-SID-159, as regenerate_public_xml()
		}

		$outlet = CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $oznaka );
		if ( ! is_array( $outlet ) ) {
			return new WP_Error( 'sidrena_poslovnica_missing', __( 'The outlet has no published price list.', 'cx-sidrena' ) );
		}

		// Under the same lock as the whole build (CX-SID-119): both write the public meta and the storage numbers.
		if ( ! $this->acquire_rebuild_lock() ) {
			return $this->busy();
		}

		try {
			$prev   = $this->get_public_meta();
			$stored = ( isset( $prev['outlets'] ) && is_array( $prev['outlets'] ) ) ? $prev['outlets'] : array();
			$result = CX_Sidrena_Feed_Rows::as_visitor(
				function () use ( $outlet, $stored ) {
					return $this->write_outlet_feed( $outlet, $stored );
				}
			);
			if ( is_wp_error( $result ) ) {
				return $result;
			}

			$stored[ $outlet['oznaka'] ] = $result;
			$prev['generated']           = (int) $result['generated'];
			$prev['format']              = $this->export_format();
			$prev['outlets']             = $stored;
			update_option( self::PUBLIC_OPTION, $prev );
			CX_Sidrena_Page_Cache::purge(); // a place's shortcode pages (CX-SID-141)

			return $result;
		} catch ( Throwable $e ) {
			return $this->feed_failure( $e );
		} finally {
			$this->release_rebuild_lock();
		}
	}

	/**
	 * A shop that sells only to businesses (B2B) publishes no price list (CX-SID-28): no build, and the live files and
	 * HTML tables go, so its addresses answer 404 (CX_Sidrena_Feed_Routes). The archive stays as CX-SID-27 keeps it.
	 *
	 * @return WP_Error
	 */
	private function b2b_no_price_list() {
		wp_clear_scheduled_hook( self::GENERATE_HOOK );
		CX_Sidrena_Feed_Files::instance()->remove_live_files();

		return new WP_Error( 'sidrena_b2b_only', self::b2b_message() );
	}

	/**
	 * What the owner reads when the shop is B2B only (Status, Settings, the build's error).
	 *
	 * @return string
	 */
	public static function b2b_message() {
		return __( 'Your shop sells only to businesses (B2B), so no public price list is made. The archive stays as it is.', 'cx-sidrena' );
	}

	/**
	 * The first price list waits for the first bazna (CX-SID-68, SPEC §2.8). A price list without a bazna is not
	 * compliant (art. 3(2) of the Pravilnik o cjeniku) and, once published, must be kept and shown for 15 days, so a shop
	 * that has never published publishes nothing until one row of its public price list has a bazna: no file, no HTML
	 * table, no archive file. However it got there (the product, Import, Fix all, WP-CLI, MJDD's data): every way in is
	 * the owner's. A shop that has published goes on as before, also without a bazna: its price list must exist and be
	 * current (art. 3(1)); Status is red then. Nothing is filled in here and nothing is deleted.
	 *
	 * @param array<int, array<int, array<string, string>>> $row_sets The public rows, one set per scope.
	 * @return WP_Error|null The refusal, or null to publish.
	 */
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

		// Public visits stop queueing builds (CX_Sidrena_Feed_Routes::schedule_public_rebuild()); the ways a bazna gets
		// in queue one as before, and so does 00:05.
		update_option( self::AWAIT_BAZNA, time(), false );

		return new WP_Error( 'sidrena_no_bazna', self::no_bazna_message() );
	}

	/**
	 * Whether this shop has ever published a price list: a build's meta, a live file, or a file in the archive (also
	 * one taken over from MJDD).
	 *
	 * @return bool
	 */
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

	/**
	 * Whether a live price list is there now: any live XML or CSV file (goods or services, webshop or a place, either
	 * format; the glob of CX_Sidrena_Feed_Files::remove_live_files()). Not the meta or the archive, as ever_published():
	 * after B2B was on, the live files are gone and the permanent address answers 404 (CX-SID-171).
	 *
	 * @return bool
	 */
	public function live_published() {
		$dir = CX_Sidrena_Feed_Files::instance()->get_public_dir();
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return false;
		}

		foreach ( glob( trailingslashit( $dir ) . self::PUBLIC_STEM . '*' ) ?: array() as $path ) {
			if ( is_file( $path ) && preg_match( '/\.(xml|csv)$/', $path ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the last build published nothing because no row had a bazna yet (CX-SID-68).
	 *
	 * @return bool
	 */
	public function awaiting_bazna() {
		return false !== get_option( self::AWAIT_BAZNA, false );
	}

	/**
	 * Whether nothing is published because the shop has no OIB or MBO (CX-SID-159). The Pravilnik puts it in every file's
	 * name, NN 132/2026-1584 art. 6(3): »Naziv datoteke iz stavka 1. ovoga članka uključuje osobni identifikacijski broj
	 * kada je riječ o trgovcu – pravnoj osobi, odnosno matični broj kada je riječ o trgovcu – fizičkoj osobi, […]«.
	 * Without it no file is made (we do not invent a stand-in), for the webshop or a place: no XML or CSV, no archive
	 * file, no HTML table. What was published stays as it is (Rook, 3587): the live file, the HTML table, the archive and
	 * the permanent address; nothing is removed, also not after a format switch or a new place (those remove only after a
	 * build). legal_id() is '' for an empty field and for a value written past save() that may not be stored; a number
	 * saved with a warning (MIBPG, an MBO with a wrong check digit, another length) is used, as before (CX-SID-110).
	 * Saving the number in Settings changes the name, so a build is queued within a minute (CX_Sidrena_Admin_Save).
	 * A B2B shop publishes nothing anyway and is not waiting.
	 *
	 * @return bool
	 */
	public function waiting_for_legal_id() {
		$settings = CX_Sidrena_Settings::instance();

		return ! $settings->is_b2b_only() && '' === $settings->legal_id();
	}

	/**
	 * A build refused for the missing OIB or MBO (CX-SID-159): nothing is cleared, nothing is queued.
	 *
	 * @return WP_Error
	 */
	private function no_legal_id() {
		return new WP_Error( 'sidrena_no_legal_id', self::no_legal_id_message() );
	}

	/**
	 * What the owner reads after "Update now" or "Save and generate now" without an OIB or MBO (CX-SID-159), and the
	 * build's error (WP-CLI).
	 *
	 * @return string
	 */
	public static function no_legal_id_message() {
		return __( 'The price list was not generated because the OIB, MBO or MIBPG is missing.', 'cx-sidrena' );
	}

	/**
	 * What the owner reads while the first price list waits for the first bazna (Kai's sentence, CX-SID-68): Status
	 * and "Save and generate now".
	 *
	 * @return string
	 */
	public static function no_bazna_message() {
		return __( 'The price list has not been published yet because no bazna cijena has been entered. The obligation to publish applies from 17.11.2026.', 'cx-sidrena' );
	}

	/**
	 * What a visitor reads at the price list's addresses before the first price list (SPEC §2.8).
	 *
	 * @return string
	 */
	public static function not_published_message() {
		return __( 'The price list has not been published yet.', 'cx-sidrena' );
	}

	/**
	 * The settings option changed: B2B on or off (CX-SID-28), or anything else, which queues a build (CX-SID-71).
	 *
	 * @param mixed $old Old value.
	 * @param mixed $new New value.
	 */
	public function after_settings_change( $old, $new ) {
		$old = is_array( $old ) ? $old : array();
		$new = is_array( $new ) ? $new : array();
		$was = isset( $old['b2b_only'] ) && 'yes' === $old['b2b_only'];
		$is  = isset( $new['b2b_only'] ) && 'yes' === $new['b2b_only'];

		// Written straight to the option (not through save()): the cached settings would still say the old value.
		CX_Sidrena_Settings::instance()->flush();

		if ( $was !== $is ) {
			$this->apply_b2b_only();
			return;
		}

		// Any other change (CX-SID-71): the default date (137), the brand, the unit price, the availability column (28).
		// No list of keys, it would go stale; a build that finds the price list the same writes no new file (CX-SID-27).
		$this->queue_public_xml();
	}

	/**
	 * The settings option written for the first time (after a purge, or by code): as a change from nothing.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  New value.
	 */
	public function after_settings_added( $option, $value ) {
		$this->after_settings_change( array(), $value );
	}

	/**
	 * B2B switched: on, the live price list goes now; off, a build in a few seconds brings it back.
	 */
	public function apply_b2b_only() {
		if ( CX_Sidrena_Settings::instance()->is_b2b_only() ) {
			$this->b2b_no_price_list();
			return;
		}

		$this->queue_public_xml();
	}

	/**
	 * Log a feed failure and return a fixed message safe to show in wp-admin.
	 *
	 * @param Throwable $exception Caught error.
	 * @return WP_Error
	 */

	private function feed_failure( $exception ) {
		CX_Sidrena_Plugin::log_exception( $exception );

		return new WP_Error( 'sidrena_xml_fatal', __( 'The public price list could not be generated.', 'cx-sidrena' ) );
	}

	/**
	 * Write one outlet feed: its archive file and live file (CX_Sidrena_Archive::publish()).
	 *
	 * @param array<string, mixed>             $outlet Outlet.
	 * @param array<string, array<string, mixed>> $stored Previous per-outlet meta.
	 * @param array<int, array<string, string>>|null $rows Prebuilt rows, or null to collect.
	 * @return array<string, mixed>|WP_Error
	 */
	private function write_outlet_feed( $outlet, $stored, $rows = null ) {
		if ( null === $rows ) {
			// null: all of the webshop's products (dodjela "svi", CX-SID-74).
			$ids  = 'svi' === CX_Sidrena_Poslovnice::instance()->dodjela( $outlet ) ? null : ( isset( $outlet['products'] ) ? $outlet['products'] : array() );
			$rows = $this->collect_rows( false, true, $ids, $outlet['oznaka'] );
		}
		return CX_Sidrena_Feed_Files::instance()->write_feed_file( $rows, $outlet['oznaka'], $outlet );
	}

	/**
	 * Last generation meta for one outlet.
	 *
	 * @param string $oznaka Object code.
	 * @return array<string, mixed>
	 */
	public function get_outlet_meta( $oznaka ) {
		return CX_Sidrena_Archive::instance()->get_outlet_meta($oznaka);
	}

	/**
	 * Serve public XML, archive index, or an archived file.
	 */
	public function maybe_serve_public_xml() {
		CX_Sidrena_Feed_Routes::instance()->maybe_serve_public_xml();
	}

	/**
	 * File list for the [sidrena-arhiva] shortcode. Name and date only.
	 *
	 * @param string $oznaka Object code, empty for every file.
	 * @return string
	 */
	public function get_archive_embed_html( $oznaka = '' ) {
		return CX_Sidrena_Archive::instance()->get_archive_embed_html( $oznaka );
	}

	/**
	 * Searchable pricelist table for the public page and the [sidrena-cjenik] shortcode.
	 *
	 * Reads the file written with the public feed. A missing file queues one rebuild.
	 *
	 * @param string                                  $oznaka Outlet code, empty for the full list.
	 * @param array<int, array<string, string>>|null $rows   Already built rows. Public calls leave this null.
	 * @return string
	 */
	public function get_cjenik_embed_html( $oznaka = '', $rows = null ) {
		return CX_Sidrena_Feed_Files::instance()->get_cjenik_embed_html($oznaka, $rows);
	}
}
