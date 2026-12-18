<?php

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-settings.php';
require_once __DIR__ . '/class-setup.php';
require_once __DIR__ . '/class-i18n.php';
require_once __DIR__ . '/class-money.php';
require_once __DIR__ . '/class-fields.php';
require_once __DIR__ . '/class-catalog.php';
require_once __DIR__ . '/class-upit.php';
require_once __DIR__ . '/class-poslovnice.php';
require_once __DIR__ . '/class-feed-rows.php';
require_once __DIR__ . '/class-fingerprint.php';
require_once __DIR__ . '/class-feed-files.php';
require_once __DIR__ . '/class-archive.php';
require_once __DIR__ . '/class-feed-routes.php';
require_once __DIR__ . '/class-page-cache.php';
require_once __DIR__ . '/class-cron-watch.php';
require_once __DIR__ . '/class-cron-ping.php';
require_once __DIR__ . '/class-monitor.php';
require_once __DIR__ . '/class-robots.php';
require_once __DIR__ . '/class-blocks.php';
require_once __DIR__ . '/class-product-fields.php';
require_once __DIR__ . '/class-admin-save.php';
require_once __DIR__ . '/class-admin.php';
require_once __DIR__ . '/class-export.php';
require_once __DIR__ . '/class-import-parse.php';
require_once __DIR__ . '/class-import-excel.php';
require_once __DIR__ . '/class-bulk-import.php';

final class CX_Sidrena_Plugin {

	private static $instance = null;

	public static function init() {
		self::load_textdomain();
		CX_Sidrena_Setup::register();

		require_once __DIR__ . '/class-frontend.php';
		if ( self::woocommerce_active() ) {
			require_once __DIR__ . '/class-product-meta.php';
			require_once __DIR__ . '/class-activator.php';
			require_once __DIR__ . '/class-compat.php';
			require_once __DIR__ . '/class-import-export.php';
			require_once __DIR__ . '/lowest-30.php';
			require_once __DIR__ . '/check.php';
			require_once __DIR__ . '/class-cart.php';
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
		return class_exists( WooCommerce::class );
	}

	public static function manage_capability() {
		if ( self::woocommerce_active() ) {
			return 'manage_woocommerce';
		}
		return 'manage_options';
	}

	public static function current_user_can_manage() {
		return current_user_can( self::manage_capability() );
	}

	public static function log_exception( $exception ) {
		if ( $exception instanceof Throwable ) {
			$message = 'Cx-sidrena: ' . $exception->getMessage();
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->error( $message, array( 'source' => 'sidrena-cijena' ) );
			} else {
				error_log( $message );
			}
		}
	}

	public static function instance() {
		self::$instance = self::$instance ?? new self();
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
		CX_Sidrena_Robots::register();
		CX_Sidrena_Blocks::register();
		CX_Sidrena_Cron_Watch::register();
		CX_Sidrena_Cron_Ping::register();
		CX_Sidrena_Monitor::register();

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
			require_once __DIR__ . '/class-cli.php';
			WP_CLI::add_command( 'cx-sidrena', CX_Sidrena_CLI::class );
		}
	}

	public static function activate() {
		CX_Sidrena_History::activate();

		$new_install = false === get_option( CX_Sidrena_Settings::OPTION_KEY, false ) && false === get_option( CX_Sidrena_Migration::DONE_OPTION, false );

		$took_over = CX_Sidrena_Migration::copy_from_previous();

		CX_Sidrena_Dates::maybe_setup();

		CX_Sidrena_Settings::add_defaults();
		CX_Sidrena_Setup::on_activate( $new_install && ! $took_over );

		if ( self::woocommerce_active() && ! $took_over ) {
			require_once __DIR__ . '/class-activator.php';
			CX_Sidrena_Activator::queue_fill_prompt();
		}

		$export = CX_Sidrena_Export::instance();
		$export->register_rewrite();
		$export->sync_daily_schedule();
		$export->sync_tick();
		$export->queue_public_xml();
		flush_rewrite_rules();
		update_option( CX_Sidrena_Export::REWRITE_OPTION, CX_Sidrena_Export::rewrite_fingerprint(), false );

		CX_Sidrena_Cron_Watch::restart();
		CX_Sidrena_Cron_Ping::ensure_marker();
	}

	public static function deactivate() {
		self::clear_jobs(
			array(
				'cx_sidrena_snapshot_batch',
				CX_Sidrena_Dates::SETUP_HOOK,
				CX_Sidrena_Bulk::CRON_HOOK,
				CX_Sidrena_Export::DAILY_HOOK,
				CX_Sidrena_Export::GENERATE_HOOK,
				CX_Sidrena_Export::TICK_HOOK,
				CX_Sidrena_Monitor::HOOK,
				'cx_sidrena_oznake',
			)
		);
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
		CX_Sidrena_Data_Store::purge();
		delete_option( CX_Sidrena_Poslovnice::OPTION_KEY );

		$prefixes = array( 'cx_sidrena_', '_transient_cx_sidrena_', '_transient_timeout_cx_sidrena_' );
		$likes    = array();
		foreach ( $prefixes as $prefix ) {
			$likes[] = $wpdb->esc_like( $prefix ) . '%';
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", $likes ) );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		self::delete_live_files();
		CX_Sidrena_Cron_Ping::delete_marker();

		self::clear_jobs(
			array(
				'cx_sidrena_snapshot_batch',
				CX_Sidrena_Export::DAILY_HOOK,
				CX_Sidrena_Export::GENERATE_HOOK,
				CX_Sidrena_Export::TICK_HOOK,
				CX_Sidrena_Dates::SETUP_HOOK,
				CX_Sidrena_Bulk::CRON_HOOK,
				'cx_sidrena_oznake',
			)
		);
	}

	private static function clear_jobs( $hooks ) {
		foreach ( $hooks as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
		wp_unschedule_hook( 'cx_sidrena_n30_seed' );
	}

	public static function delete_live_files() {
		$up = wp_upload_dir( null, false );
		if ( empty( $up['basedir'] ) || ! empty( $up['error'] ) ) {
			return;
		}

		$dir = trailingslashit( $up['basedir'] ) . 'cx-sidrena';
		$files = array_merge(
			cx_sidrena_dir_list( $dir, array( 'sidrena-cijena*', '.sidrena-cijena*.tmp-*' ) ),
			cx_sidrena_dir_list_sub( $dir, '.*.tmp-*' )
		);
		foreach ( $files as $file ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
		self::delete_tree( $dir . '/imports' );
	}

	private static function delete_tree( $dir ) {
		$names = is_dir( $dir ) ? scandir( $dir ) : false;
		if ( false === $names ) {
			return;
		}

		foreach ( array_diff( $names, array( '.', '..' ) ) as $name ) {
			$entry = $dir . DIRECTORY_SEPARATOR . $name;
			if ( is_dir( $entry ) ) {
				self::delete_tree( $entry );
			} elseif ( is_file( $entry ) ) {
				wp_delete_file( $entry );
			}
		}
		@rmdir( $dir );
	}
}
