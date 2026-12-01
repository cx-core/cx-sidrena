<?php

defined( 'ABSPATH' ) || exit;

require_once CX_SIDRENA_PATH . 'includes/class-settings.php';
require_once CX_SIDRENA_PATH . 'includes/class-i18n.php';
require_once CX_SIDRENA_PATH . 'includes/class-money.php';
require_once CX_SIDRENA_PATH . 'includes/class-fields.php';
require_once CX_SIDRENA_PATH . 'includes/class-catalog.php';
require_once CX_SIDRENA_PATH . 'includes/class-upit.php';
require_once CX_SIDRENA_PATH . 'includes/class-poslovnice.php';
require_once CX_SIDRENA_PATH . 'includes/class-feed-rows.php';
require_once CX_SIDRENA_PATH . 'includes/class-fingerprint.php';
require_once CX_SIDRENA_PATH . 'includes/class-feed-files.php';
require_once CX_SIDRENA_PATH . 'includes/class-archive.php';
require_once CX_SIDRENA_PATH . 'includes/class-feed-routes.php';
require_once CX_SIDRENA_PATH . 'includes/class-page-cache.php';
require_once CX_SIDRENA_PATH . 'includes/class-cron-watch.php';
require_once CX_SIDRENA_PATH . 'includes/class-cron-ping.php';
require_once CX_SIDRENA_PATH . 'includes/class-product-fields.php';
require_once CX_SIDRENA_PATH . 'includes/class-admin-save.php';
require_once CX_SIDRENA_PATH . 'includes/class-admin.php';
require_once CX_SIDRENA_PATH . 'includes/class-export.php';
require_once CX_SIDRENA_PATH . 'includes/class-import-parse.php';
require_once CX_SIDRENA_PATH . 'includes/class-import-excel.php';
require_once CX_SIDRENA_PATH . 'includes/class-bulk-import.php';

final class CX_Sidrena_Plugin {

	private static $instance = null;

	public static function init() {
		self::load_textdomain();

		require_once CX_SIDRENA_PATH . 'includes/class-frontend.php';

		if ( self::woocommerce_active() ) {
			require_once CX_SIDRENA_PATH . 'includes/class-product-meta.php';
			require_once CX_SIDRENA_PATH . 'includes/class-activator.php';
			require_once CX_SIDRENA_PATH . 'includes/class-compat.php';
			require_once CX_SIDRENA_PATH . 'includes/class-import-export.php';
			require_once CX_SIDRENA_PATH . 'includes/lowest-30.php';
			require_once CX_SIDRENA_PATH . 'includes/check.php';
			require_once CX_SIDRENA_PATH . 'includes/class-cart.php';
		}

		self::instance();
	}

	public static function load_textdomain() {
		load_plugin_textdomain( 'cx-sidrena', false, dirname( plugin_basename( CX_SIDRENA_FILE ) ) . '/languages' );
	}

	public static function in_shop_locale( $build ) {
		$locale   = get_locale();
		$switched = switch_to_locale( $locale );
		$own      = $switched ? null : self::load_textdomain_in( $locale );

		try {
			return $build();
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
			if ( null !== $own ) {
				self::release_textdomain( $own );
			}
		}
	}

	private static function load_textdomain_in( $locale ) {
		global $l10n, $wp_textdomain_registry;

		$before = class_exists( 'WP_Translation_Controller' ) ? WP_Translation_Controller::get_instance()->get_locale() : '';

		self::load_textdomain();
		unload_textdomain( 'cx-sidrena', true );

		$path   = $wp_textdomain_registry instanceof WP_Textdomain_Registry ? $wp_textdomain_registry->get( 'cx-sidrena', $locale ) : false;
		$loaded = $path && load_textdomain( 'cx-sidrena', $path . 'cx-sidrena-' . $locale . '.mo', $locale );
		if ( ! $loaded ) {
			$l10n['cx-sidrena'] = new NOOP_Translations();
		}

		return $before;
	}

	private static function release_textdomain( $before ) {
		unload_textdomain( 'cx-sidrena', true );
		if ( '' !== $before && class_exists( 'WP_Translation_Controller' ) ) {
			WP_Translation_Controller::get_instance()->set_locale( $before );
		}
	}

	public static function woocommerce_active() {
		return class_exists( 'WooCommerce' );
	}

	public static function manage_capability() {
		return self::woocommerce_active() ? 'manage_woocommerce' : 'manage_options';
	}

	public static function current_user_can_manage() {
		return current_user_can( self::manage_capability() );
	}

	public static function log_exception( $exception ) {
		if ( ! $exception instanceof Throwable ) {
			return;
		}

		$message = 'Sidrena cijena: ' . $exception->getMessage();
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->error( $message, array( 'source' => 'sidrena-cijena' ) );
			return;
		}

		error_log( $message );
	}

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		CX_Sidrena_Settings::instance();
		CX_Sidrena_I18n::instance();
		CX_Sidrena_Catalog::instance();
		CX_Sidrena_Admin::instance();
		CX_Sidrena_Export::instance();
		CX_Sidrena_Archive::register();
		CX_Sidrena_Bulk_Import::instance();
		CX_Sidrena_Frontend::instance();
		CX_Sidrena_Cron_Watch::register();
		CX_Sidrena_Cron_Ping::register();

		if ( ! self::woocommerce_active() ) {
			return;
		}

		CX_Sidrena_Product_Meta::instance();
		CX_Sidrena_Compat::instance();
		CX_Sidrena_Import_Export::instance();
		CX_Sidrena_Cart::instance();
		CX_Sidrena_Import::register();
		CX_Sidrena_Sale_Rule::register();

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			require_once CX_SIDRENA_PATH . 'includes/class-cli.php';
			WP_CLI::add_command( 'cx-sidrena', 'CX_Sidrena_CLI' );
		}
	}

	public static function activate() {
		CX_Sidrena_History::activate();

		$took_over = CX_Sidrena_Migration::copy_from_mjdd();

		CX_Sidrena_Dates::maybe_setup();

		CX_Sidrena_Settings::add_defaults();

		if ( self::woocommerce_active() && ! $took_over ) {
			require_once CX_SIDRENA_PATH . 'includes/class-activator.php';
			CX_Sidrena_Activator::queue_fill_prompt();
		}

		CX_Sidrena_Export::instance()->register_rewrite();
		CX_Sidrena_Export::instance()->sync_daily_schedule();
		CX_Sidrena_Export::instance()->sync_tick();
		CX_Sidrena_Export::instance()->queue_public_xml();
		flush_rewrite_rules();
		update_option( CX_Sidrena_Export::REWRITE_OPTION, CX_Sidrena_Export::rewrite_fingerprint(), false );

		CX_Sidrena_Cron_Watch::restart();
		CX_Sidrena_Cron_Ping::ensure_marker();
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( 'cx_sidrena_snapshot_batch' );
		wp_clear_scheduled_hook( CX_Sidrena_Dates::SETUP_HOOK );
		wp_clear_scheduled_hook( CX_Sidrena_Bulk::CRON_HOOK );
		wp_clear_scheduled_hook( CX_Sidrena_Export::DAILY_HOOK );
		wp_clear_scheduled_hook( CX_Sidrena_Export::GENERATE_HOOK );
		wp_clear_scheduled_hook( CX_Sidrena_Export::TICK_HOOK );
		wp_unschedule_hook( 'cx_sidrena_n30_seed' );
		CX_Sidrena_Cron_Ping::delete_marker();
		flush_rewrite_rules();
	}

	public static function purge_all_data() {
		global $wpdb;

		delete_option( 'cx_sidrena_settings' );
		delete_option( 'cx_sidrena_snapshot_pending' );
		delete_option( 'cx_sidrena_snapshot_page' );
		delete_option( 'cx_sidrena_snapshot_offset' );
		delete_option( 'cx_sidrena_snapshot_child' );
		delete_option( 'cx_sidrena_fill_prompt' );
		delete_option( CX_Sidrena_Settings::PREFIX_CHOICE_OPTION );
		delete_option( CX_Sidrena_Settings::FOLLOWUP_NOTICE_OPTION );
		delete_option( 'cx_sidrena_public_xml' );
		delete_option( 'cx_sidrena_rewrite_ver' );
		delete_option( CX_Sidrena_Catalog::OPTION_KEY );
		delete_option( CX_Sidrena_Upit::OPTION_KEY );
		delete_option( CX_Sidrena_Poslovnice::OPTION_KEY );

		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( 'cx_sidrena_' ) . '%',
				$wpdb->esc_like( '_transient_cx_sidrena_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_cx_sidrena_' ) . '%'
			)
		);
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		self::delete_live_files();
		CX_Sidrena_Cron_Ping::delete_marker();

		wp_clear_scheduled_hook( 'cx_sidrena_snapshot_batch' );
		wp_clear_scheduled_hook( CX_Sidrena_Export::DAILY_HOOK );
		wp_clear_scheduled_hook( CX_Sidrena_Export::GENERATE_HOOK );
		wp_clear_scheduled_hook( CX_Sidrena_Export::TICK_HOOK );
		wp_clear_scheduled_hook( CX_Sidrena_Dates::SETUP_HOOK );
		wp_clear_scheduled_hook( CX_Sidrena_Bulk::CRON_HOOK );
		wp_unschedule_hook( 'cx_sidrena_n30_seed' );
	}

	public static function delete_live_files() {
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return;
		}

		$base  = trailingslashit( $uploads['basedir'] ) . 'cx-sidrena';
		$found = array_merge(
			glob( $base . '/sidrena-cijena*' ) ?: array(),
			glob( $base . '/.sidrena-cijena*.tmp-*' ) ?: array(),
			glob( $base . '/*/.*.tmp-*' ) ?: array()
		);
		foreach ( $found as $file ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
		self::delete_directory( $base . '/imports' );
	}

	private static function delete_directory( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return;
		}

		$items = scandir( $dir );
		if ( ! is_array( $items ) ) {
			return;
		}

		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}

			$path = $dir . DIRECTORY_SEPARATOR . $item;
			if ( is_dir( $path ) ) {
				self::delete_directory( $path );
			} elseif ( is_file( $path ) ) {
				wp_delete_file( $path );
			}
		}

		@rmdir( $dir );
	}
}
