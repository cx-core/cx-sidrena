<?php

defined( 'ABSPATH' ) || exit;

const CX_SIDRENA_N30_HIST   = '_bazna_povijest';
const CX_SIDRENA_N30_START  = '_bazna_akcija_od';
const CX_SIDRENA_N30_LOWEST = '_bazna_najniza30';
const CX_SIDRENA_N30_SOURCE = '_bazna_najniza30_izvor';
const CX_SIDRENA_N30_WINDOW = 30 * DAY_IN_SECONDS;

function cx_sidrena_n30_lowest( array $hist, $from, $to ) {
	$cands  = array();
	$before = null;
	foreach ( $hist as $e ) {
		if ( ! is_array( $e ) || count( $e ) < 2 || '' === (string) $e[1] ) {
			continue;
		}
		if ( $e[0] < $from ) {
			$before = $e[1];
		} elseif ( $e[0] < $to ) {
			$cands[] = $e[1];
		}
	}
	if ( null !== $before ) {
		$cands[] = $before;
	}
	if ( ! $cands ) {
		return null;
	}
	$min = null;
	foreach ( $cands as $c ) {
		if ( null === $min || (float) $c < (float) $min ) {
			$min = (string) $c;
		}
	}
	return $min;
}

function cx_sidrena_n30_history( $id ) {
	$h = get_post_meta( $id, CX_SIDRENA_N30_HIST, true );
	return is_array( $h ) ? $h : array();
}

function cx_sidrena_n30_track( $product, $now = null ) {
	if ( ! $product instanceof WC_Product || $product->is_type( array( 'variable', 'grouped', 'external' ) ) ) {
		return;
	}
	$id    = $product->get_id();
	$price = (string) $product->get_price( 'edit' );
	if ( ! $id || '' === $price ) {
		return;
	}
	$now     = $now ? (int) $now : time();
	$hist    = cx_sidrena_n30_history( $id );
	$on_sale = $product->is_on_sale( 'edit' );
	$started = get_post_meta( $id, CX_SIDRENA_N30_START, true );

	if ( $on_sale && '' === (string) $started ) {
		$from   = $product->get_date_on_sale_from( 'edit' );
		$anchor = ( $from && $from->getTimestamp() <= $now && $from->getTimestamp() > $now - CX_SIDRENA_N30_WINDOW ) ? $from->getTimestamp() : $now;
		$low    = cx_sidrena_n30_lowest( $hist, $anchor - CX_SIDRENA_N30_WINDOW, $now + 1 );
		$src = 'povijest';
		if ( null === $low ) {
			$low = (string) $product->get_regular_price( 'edit' );
			$src = 'redovna';
		}
		update_post_meta( $id, CX_SIDRENA_N30_START, $now );
		update_post_meta( $id, CX_SIDRENA_N30_LOWEST, $low );
		update_post_meta( $id, CX_SIDRENA_N30_SOURCE, $src );
	} elseif ( ! $on_sale && '' !== (string) $started ) {
		delete_post_meta( $id, CX_SIDRENA_N30_START );
		delete_post_meta( $id, CX_SIDRENA_N30_LOWEST );
		delete_post_meta( $id, CX_SIDRENA_N30_SOURCE );
	}

	$last = $hist ? end( $hist ) : null;
	if ( ! $last || abs( (float) $last[1] - (float) $price ) > 0.0001 ) {
		$hist[] = array( $now, $price );
		$cut  = $now - 40 * DAY_IN_SECONDS;
		$keep = array();
		$prev = null;
		foreach ( $hist as $e ) {
			if ( $e[0] < $cut ) {
				$prev = $e;
			} else {
				$keep[] = $e;
			}
		}
		if ( $prev ) {
			array_unshift( $keep, $prev );
		}
		update_post_meta( $id, CX_SIDRENA_N30_HIST, $keep );
	}
}

add_action( 'woocommerce_after_product_object_save', 'cx_sidrena_n30_track', 20 );
add_action( 'woocommerce_after_product_variation_object_save', 'cx_sidrena_n30_track', 20 );

function cx_sidrena_n30_prior( $product ) {
	if ( ! $product->is_on_sale() ) {
		return null;
	}
	$low = (string) get_post_meta( $product->get_id(), CX_SIDRENA_N30_LOWEST, true );
	if ( '' !== $low ) {
		return $low;
	}
	$from = $product->get_date_on_sale_from();
	$at   = $from ? $from->getTimestamp() : time();
	$low  = cx_sidrena_n30_lowest( cx_sidrena_n30_history( $product->get_id() ), $at - CX_SIDRENA_N30_WINDOW, $at );
	return null !== $low ? $low : (string) $product->get_regular_price();
}

function cx_sidrena_n30_display_enabled() {
	return 'no' !== get_option( 'cx_sidrena_n30_display', 'yes' );
}

function cx_sidrena_n30_seed_batch( $page = 1 ) {
	$ids = get_posts(
		array(
			'post_type'      => array( 'product', 'product_variation' ),
			'post_status'    => 'any',
			'fields'         => 'ids',
			'posts_per_page' => 200,
			'paged'          => (int) $page,
			'orderby'        => 'ID',
			'order'          => 'ASC',
		)
	);
	foreach ( $ids as $id ) {
		if ( ! cx_sidrena_n30_history( $id ) ) {
			$p = wc_get_product( $id );
			if ( $p ) {
				cx_sidrena_n30_track( $p );
			}
		}
	}
	if ( count( $ids ) === 200 ) {
		wp_schedule_single_event( time() + 5, 'cx_sidrena_n30_seed', array( (int) $page + 1 ) );
	} else {
		update_option( 'cx_sidrena_n30_seeded', time(), false );
	}
	return count( $ids );
}
add_action( 'cx_sidrena_n30_seed', 'cx_sidrena_n30_seed_batch' );

add_action(
	'init',
	function () {
		if ( ! get_option( 'cx_sidrena_n30_seeded' ) && function_exists( 'wc_get_product' ) ) {
			update_option( 'cx_sidrena_n30_seeded', 'running', false );
			wp_schedule_single_event( time() + 5, 'cx_sidrena_n30_seed', array( 1 ) );
		}
	}
);

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command(
		'cx-sidrena n30',
		function ( $args ) {
			$what = isset( $args[0] ) ? $args[0] : 'status';
			if ( 'on' === $what || 'off' === $what ) {
				update_option( 'cx_sidrena_n30_display', 'on' === $what ? 'yes' : 'no', true );
			} elseif ( 'status' !== $what ) {
				WP_CLI::error( 'Use: wp cx-sidrena n30 on|off|status' );
			}
			WP_CLI::success( 'Lowest price in 30 days: ' . ( cx_sidrena_n30_display_enabled() ? 'shown' : 'hidden' ) . ' (history is always recorded).' );
		}
	);
}
