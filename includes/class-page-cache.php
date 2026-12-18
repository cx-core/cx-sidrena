<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Page_Cache {

	const OPTION = 'cx_sidrena_cache_pages';

	const MAX = 20;

	const TAG = 'cx_sidrena';

	public static function no_cache() {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		if ( ! headers_sent() ) {
			header( 'X-LiteSpeed-Cache-Control: no-cache' );
		}
		do_action( 'litespeed_control_set_nocache', 'cx-sidrena' );
	}

	public static function raw_response() {
		add_filter( 'w3tc_can_print_comment', '__return_false', PHP_INT_MAX );
	}

	public static function shortcode_shown( $pending ) {
		if ( $pending ) {
			self::no_cache();
		} else {
			do_action( 'litespeed_tag_add', self::TAG );
		}
		self::remember();
	}

	public static function purge() {
		foreach ( self::pages() as $id ) {
			self::call(
				function () use ( $id ) {
					if ( function_exists( 'w3tc_flush_post' ) ) {
						w3tc_flush_post( $id );
					}
				}
			);
			self::call(
				function () use ( $id ) {
					if ( function_exists( 'wpsc_delete_post_cache' ) && function_exists( 'wpsc_delete_url_cache' ) ) {
						wpsc_delete_post_cache( $id );
					}
				}
			);
			self::call(
				function () use ( $id ) {
					if ( class_exists( 'WPO_Page_Cache' ) && method_exists( 'WPO_Page_Cache', 'delete_single_post_cache' ) ) {
						WPO_Page_Cache::delete_single_post_cache( $id );
					}
				}
			);
		}
		self::call(
			function () {
				do_action( 'litespeed_purge', self::TAG );
			}
		);
	}

	public static function pages() {
		global $wpdb;

		$ids  = self::forget_gone();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_content FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type NOT IN ('revision', 'nav_menu_item') AND ( post_content LIKE %s OR post_content LIKE %s ) LIMIT 500",
				'%' . $wpdb->esc_like( '[sidrena' ) . '%',
				'%' . $wpdb->esc_like( '<!-- wp:cx-sidrena/' ) . '%'
			)
		);
		foreach ( (array) $rows as $row ) {
			if ( preg_match( '/\[sidrena[-_](?:cjenik|arhiva)[\s\]\/]|<!-- wp:cx-sidrena\/(?:cjenik|arhiva)\s/', (string) $row->post_content ) ) {
				$ids[] = (int) $row->ID;
			}
		}

		$visible = array();
		foreach ( array_unique( array_filter( array_map( 'intval', $ids ) ) ) as $id ) {
			if ( 'publish' === get_post_status( $id ) ) {
				$visible[] = $id;
			}
		}
		sort( $visible );

		return $visible;
	}

	public static function remembered() {
		$ids = get_option( self::OPTION, array() );

		return is_array( $ids ) ? array_values( array_filter( array_map( 'intval', $ids ) ) ) : array();
	}

	private static function forget_gone() {
		$ids  = self::remembered();
		$keep = array();
		foreach ( $ids as $id ) {
			if ( 'publish' === get_post_status( $id ) ) {
				$keep[] = $id;
			}
		}
		if ( count( $keep ) !== count( $ids ) ) {
			update_option( self::OPTION, $keep, false );
		}

		return $keep;
	}

	private static function remember() {
		if ( is_admin() || ! function_exists( 'is_singular' ) || ! is_singular() ) {
			return;
		}
		$id = (int) get_queried_object_id();
		if ( $id < 1 || 'publish' !== get_post_status( $id ) ) {
			return;
		}
		$ids = self::remembered();
		if ( count( $ids ) >= self::MAX || in_array( $id, $ids, true ) ) {
			return;
		}
		$ids[] = $id;
		update_option( self::OPTION, $ids, false );
	}

	private static function call( $call ) {
		try {
			$call();
		} catch ( Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'cx-sidrena: page cache purge: ' . $e->getMessage() );
			}
		}
	}
}
