<?php

defined( 'ABSPATH' ) || exit;

final class CX_Sidrena_Setup {

	const OPTION = 'cx_sidrena_setup';

	const STATES = array( 'open', 'later', 'done' );

	const STEPS = 3;

	const PREVIEW_NONCE = 'cx_sidrena_legal_preview';

	public static function register() {
		add_action( 'wp_ajax_' . self::PREVIEW_NONCE, array( __CLASS__, 'ajax_legal_preview' ) );
		$stored = get_option( self::OPTION, false );
		if ( false === $stored ) {
			add_action( 'init', array( __CLASS__, 'run_update' ), 20 );
		}
		if ( is_admin() ) {
			require_once __DIR__ . '/admin/class-admin-setup.php';
			CX_Sidrena_Admin_Setup::register();
			if ( is_array( $stored ) && isset( $stored['state'] ) && 'open' === $stored['state'] ) {
				add_action( 'admin_init', array( __CLASS__, 'first_visit' ), 2 );
			}
		}
	}

	public static function first_visit() {
		$get = $_GET;
		$menu = isset( $_SERVER['REQUEST_METHOD'] ) && 'GET' === $_SERVER['REQUEST_METHOD']
			&& array( 'page' ) === array_keys( $get ) && 'sidrena-cijena' === $get['page']
			&& ! wp_doing_ajax() && ! wp_doing_cron() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) && ! ( defined( 'WP_CLI' ) && WP_CLI );
		if ( ! $menu || ! self::is_open() || ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			return;
		}
		wp_safe_redirect( CX_Sidrena_Admin::url( 'setup', array( 'step' => 1 ) ), 302 );
		exit;
	}

	public static function ajax_legal_preview() {
		if ( ! check_ajax_referer( self::PREVIEW_NONCE, 'nonce', false ) || ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			wp_send_json_error( array( 'code' => 'denied' ), 403 );
		}
		$raw   = isset( $_POST['file_oib'] ) ? sanitize_text_field( wp_unslash( $_POST['file_oib'] ) ) : '';
		$kind  = isset( $_POST['legal_kind'] ) ? CX_Sidrena_Settings::clean_legal_kind( sanitize_key( wp_unslash( $_POST['legal_kind'] ) ) ) : '';
		$draft = array( 'file_oib' => $raw );
		if ( '' !== $kind ) {
			$draft[ CX_Sidrena_Settings::LEGAL_KIND_KEY ] = $kind;
		}
		if ( isset( $_POST['file_adresa'] ) ) {
			$draft['file_adresa'] = sanitize_text_field( wp_unslash( $_POST['file_adresa'] ) );
		}
		$shop  = CX_Sidrena_Settings::instance();
		$kind  = '' !== $kind ? $kind : ( $shop->legal_kind_chosen() ? $shop->legal_kind() : '' );
		$check = CX_Sidrena_Settings::check_legal_id( $raw, $kind );
		$name  = $shop->with_draft(
			$draft,
			static function () use ( $shop ) {
				return array( CX_Sidrena_Archive::instance()->legal_filename(), '' !== $shop->legal_id() );
			}
		);
		wp_send_json_success(
			array(
				'status'    => $check['status'],
				'reason'    => $check['reason'],
				'kind'      => $kind,
				'value'     => $check['value'],
				'file_name' => $name[0],
				'has_id'    => $name[1],
			)
		);
	}

	public static function on_activate( $new_install ) {
		if ( false !== get_option( self::OPTION, false ) ) {
			return;
		}
		$fresh = $new_install
			&& false === get_option( 'sidrena_cijena_settings', false )
			&& ! ( class_exists( 'CX_Sidrena_Dates' ) && CX_Sidrena_Plugin::woocommerce_active() && CX_Sidrena_Dates::any_bazna() );
		if ( $fresh ) {
			add_option( self::OPTION, self::record( 'open', 1, '', time() ), '', true );
			return;
		}
		self::run_update();
	}

	public static function run_update() {
		if ( false !== get_option( self::OPTION, false ) ) {
			return;
		}
		if ( class_exists( 'CX_Sidrena_Dates' ) && ! CX_Sidrena_Dates::keep_default_shown() ) {
			return;
		}
		add_option( self::OPTION, self::record( 'done', 0, '', time() ), '', true );
	}

	public static function state() {
		$o = get_option( self::OPTION, null );
		$o = is_array( $o ) ? $o : array();

		return array(
			'state' => isset( $o['state'] ) && in_array( $o['state'], self::STATES, true ) ? (string) $o['state'] : '',
			'step'  => isset( $o['step'] ) ? max( 0, min( self::STEPS, (int) $o['step'] ) ) : 0,
			'by'    => isset( $o['by'] ) ? (string) $o['by'] : '',
			'at'    => isset( $o['at'] ) ? (int) $o['at'] : 0,
		);
	}

	public static function is_open() {
		return 'open' === self::state()['state'];
	}

	public static function set( $state, $step = 0, $user = null ) {
		if ( ! in_array( $state, self::STATES, true ) ) {
			return false;
		}
		$user = null === $user ? get_current_user_id() : (int) $user;
		$u    = $user ? get_userdata( $user ) : false;
		update_option( self::OPTION, self::record( $state, (int) $step, $u ? (string) $u->display_name : '', time() ), true );

		return true;
	}

	private static function record( $state, $step, $by, $at ) {
		return array(
			'state' => $state,
			'step'  => max( 0, min( self::STEPS, (int) $step ) ),
			'by'    => $by,
			'at'    => (int) $at,
		);
	}
}
