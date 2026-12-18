<?php

defined( 'ABSPATH' ) || exit;

final class CX_Sidrena_Admin_Import {

	public static function register() {
		CX_Sidrena_Admin::register_screen( 'import', '', array( __CLASS__, 'render' ) );
	}

	public static function render() {
		include CX_SIDRENA_PATH . 'includes/admin/tab-import.php';
	}
}
