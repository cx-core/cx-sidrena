<?php

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

( static function () {
	global $wpdb;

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

	$up  = wp_upload_dir( null, false );
	$dir = empty( $up['error'] ) && ! empty( $up['basedir'] ) ? trailingslashit( $up['basedir'] ) . 'cx-sidrena' : '';
	if ( '' !== $dir ) {
		require_once __DIR__ . '/includes/dir-list.php';
		$files = array_merge(
			cx_sidrena_dir_list( $dir, array( 'sidrena-cijena*', '.sidrena-cijena*.tmp-*' ) ),
			cx_sidrena_dir_list_sub( $dir, '.*.tmp-*' ),
			cx_sidrena_dir_list( $dir . '/imports', array( '*' ) )
		);
		foreach ( $files as $file ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
		if ( is_dir( $dir . '/imports' ) ) {
			@rmdir( $dir . '/imports' );
		}

		foreach ( array_merge( array( $dir . '/cron' ), cx_sidrena_dir_list( $dir, array( '.cron.tmp-*' ) ) ) as $file ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
	}

	$jobs = array( 'cx_sidrena_snapshot_batch', 'cx_sidrena_daily_xml', 'cx_sidrena_generate_xml', 'cx_sidrena_tick', 'cx_sidrena_dates_setup', 'cx_sidrena_bulk_run', 'cx_sidrena_monitor', 'cx_sidrena_oznake' );
	foreach ( $jobs as $hook ) {
		wp_clear_scheduled_hook( $hook );
	}
	wp_unschedule_hook( 'cx_sidrena_n30_seed' );

	foreach ( array( 'cx_sidrena_catalog_rows', 'cx_sidrena_upit_rows', 'cx_sidrena_data_gens' ) as $sidrena_cijena_table ) {
		$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . $sidrena_cijena_table );
	}

	$prefixes = array( 'cx_sidrena_', '_transient_cx_sidrena_', '_transient_timeout_cx_sidrena_' );
	$likes    = array();
	foreach ( $prefixes as $prefix ) {
		$likes[] = $wpdb->esc_like( $prefix ) . '%';
	}
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", $likes ) );
	wp_cache_delete( 'alloptions', 'options' );
} )();
