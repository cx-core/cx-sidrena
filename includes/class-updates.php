<?php

defined( 'ABSPATH' ) || exit;

use YahnisElsts\PluginUpdateChecker\v6\PucFactory;
use YahnisElsts\PluginUpdateChecker\v6p0\Vcs\Api as PucVcsApi;

final class CX_Sidrena_Updates {

	const REPOSITORY = 'https://github.com/cx-core/cx-sidrena/';
	const SLUG       = 'cx-sidrena';

	const ASSET_REGEX = '/^cx-sidrena\.zip$/i';

	private static $checker = null;

	public static function register() {
		require_once CX_SIDRENA_PATH . 'vendor/plugin-update-checker/plugin-update-checker.php';

		self::$checker = PucFactory::buildUpdateChecker( self::REPOSITORY, CX_SIDRENA_FILE, self::SLUG );
		self::$checker->setBranch( 'main' );
		self::$checker->getVcsApi()->enableReleaseAssets( self::ASSET_REGEX, PucVcsApi::REQUIRE_RELEASE_ASSETS );

		add_filter( 'puc_vcs_update_detection_strategies-' . self::SLUG, array( __CLASS__, 'only_latest_release' ) );

		add_filter( 'auto_update_plugin', array( __CLASS__, 'auto_update' ), 20, 2 );
	}

	public static function only_latest_release( $strategies ) {
		return isset( $strategies[ PucVcsApi::STRATEGY_LATEST_RELEASE ] )
			? array( PucVcsApi::STRATEGY_LATEST_RELEASE => $strategies[ PucVcsApi::STRATEGY_LATEST_RELEASE ] )
			: array();
	}

	public static function auto_update( $update, $item ) {
		$file = isset( $item->plugin ) ? (string) $item->plugin : '';
		$slug = isset( $item->slug ) && '' !== (string) $item->slug ? (string) $item->slug : dirname( $file );

		if ( $file === plugin_basename( CX_SIDRENA_FILE ) || ( '' === $file && self::SLUG === $slug ) ) {
			return ! self::opted_out();
		}
		if ( in_array( basename( $file ), array( CX_Sidrena_Migration::PREVIOUS_MAIN, CX_Sidrena_Migration::ADDON_MAIN ), true )
			|| in_array( $slug, array( CX_Sidrena_Migration::PREVIOUS_SLUG, 'bazna-dodatak' ), true ) ) {
			return false;
		}

		return $update;
	}

	public static function opted_out() {
		return defined( 'CX_SIDRENA_AUTO_UPDATE' ) && ! CX_SIDRENA_AUTO_UPDATE;
	}

	public static function status() {
		if ( ! function_exists( 'wp_is_auto_update_enabled_for_type' ) ) {
			require_once ABSPATH . 'wp-admin/includes/update.php';
		}

		if ( self::opted_out() ) {
			$mode = 'constant';
			$text = __( 'manual: automatic updates are turned off by the CX_SIDRENA_AUTO_UPDATE constant in wp-config.php', 'cx-sidrena' );
		} elseif ( ! wp_is_auto_update_enabled_for_type( 'plugin' ) ) {
			$mode = 'site';
			$text = __( 'manual: automatic updates are turned off for the whole site (by the hosting or in wp-config.php)', 'cx-sidrena' );
		} else {
			$mode = 'auto';
			$text = __( 'automatic, from the releases on GitHub (cx-core/cx-sidrena)', 'cx-sidrena' );
		}

		$last      = 0;
		$available = '';
		if ( self::$checker ) {
			$state = self::$checker->getUpdateState();
			$last  = $state ? (int) $state->getLastCheck() : 0;
			$offer = self::$checker->getUpdate();
			if ( $offer && ! empty( $offer->version ) ) {
				$available = (string) $offer->version;
			}
		}

		return array(
			'mode'       => $mode,
			'text'       => $text,
			'last_check' => $last,
			'available'  => $available,
		);
	}
}
