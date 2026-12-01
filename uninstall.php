<?php

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'cx_sidrena_settings' );
delete_option( 'cx_sidrena_snapshot_pending' );
delete_option( 'cx_sidrena_snapshot_page' );
delete_option( 'cx_sidrena_snapshot_offset' );
delete_option( 'cx_sidrena_snapshot_child' );
delete_option( 'cx_sidrena_fill_prompt' );
delete_option( 'cx_sidrena_prefix_choice' );
delete_option( 'cx_sidrena_followup_13_11' );
delete_option( 'cx_sidrena_public_xml' );
delete_option( 'cx_sidrena_rewrite_ver' );
delete_option( 'cx_sidrena_poslovnice' );
delete_option( 'cx_sidrena_catalog' );
delete_option( 'cx_sidrena_upit' );

$sidrena_cijena_uploads = wp_upload_dir( null, false );
if ( empty( $sidrena_cijena_uploads['error'] ) && ! empty( $sidrena_cijena_uploads['basedir'] ) ) {
	$sidrena_cijena_base = trailingslashit( $sidrena_cijena_uploads['basedir'] ) . 'cx-sidrena';
	$sidrena_cijena_live = array_merge(
		glob( $sidrena_cijena_base . '/sidrena-cijena*' ) ?: array(),
		glob( $sidrena_cijena_base . '/.sidrena-cijena*.tmp-*' ) ?: array(),
		glob( $sidrena_cijena_base . '/*/.*.tmp-*' ) ?: array(),
		glob( $sidrena_cijena_base . '/imports/*' ) ?: array()
	);
	foreach ( $sidrena_cijena_live as $sidrena_cijena_file ) {
		if ( is_file( $sidrena_cijena_file ) ) {
			wp_delete_file( $sidrena_cijena_file );
		}
	}
	if ( is_dir( $sidrena_cijena_base . '/imports' ) ) {
		@rmdir( $sidrena_cijena_base . '/imports' );
	}
	foreach ( array_merge( array( $sidrena_cijena_base . '/cron' ), glob( $sidrena_cijena_base . '/.cron.tmp-*' ) ?: array() ) as $sidrena_cijena_file ) {
		if ( is_file( $sidrena_cijena_file ) ) {
			wp_delete_file( $sidrena_cijena_file );
		}
	}
}

wp_clear_scheduled_hook( 'cx_sidrena_snapshot_batch' );
wp_clear_scheduled_hook( 'cx_sidrena_daily_xml' );
wp_clear_scheduled_hook( 'cx_sidrena_generate_xml' );
wp_clear_scheduled_hook( 'cx_sidrena_tick' );
wp_clear_scheduled_hook( 'cx_sidrena_dates_setup' );
wp_clear_scheduled_hook( 'cx_sidrena_bulk_run' );
wp_unschedule_hook( 'cx_sidrena_n30_seed' );

global $wpdb;
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( 'cx_sidrena_' ) . '%',
		$wpdb->esc_like( '_transient_cx_sidrena_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_cx_sidrena_' ) . '%'
	)
);
wp_cache_delete( 'alloptions', 'options' );
