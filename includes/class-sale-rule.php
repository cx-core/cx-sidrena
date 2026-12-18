<?php

defined( 'ABSPATH' ) || exit;

final class CX_Sidrena_Sale_Rule {

	const ACTION = 'cx_sidrena_import_sale_rule';

	const RULES = array(
		'02.05.2025.' => 'lowest_30',
		'10.09.2026.' => 'regular',
	);

	public static function register() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'download' ) );
	}

	public static function url() {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION ), self::ACTION );
	}

	public static function rule( $date, $from, $id ) {
		$rule = 'added' === $from ? 'regular' : ( isset( self::RULES[ $date ] ) ? self::RULES[ $date ] : '' );
		$rule = (string) apply_filters( 'cx_sidrena_sale_rule', $rule, $date, $from, (int) $id );

		return in_array( $rule, array( 'lowest_30', 'regular' ), true ) ? $rule : '';
	}

	public static function rows() {
		if ( ! CX_Sidrena_Dates::dates_saved() ) {
			return new WP_Error( 'dates_not_saved', __( 'Save Dates in Settings first. They set each product\'s date.', 'cx-sidrena' ) );
		}
		$ids = CX_Sidrena_Fill::candidates();
		if ( $ids ) {
			_prime_post_caches( $ids, false, true );
		}
		$offers = array();
		foreach ( $ids as $id ) {
			$p = wc_get_product( $id );
			if ( ! $p || ! $p->is_on_sale() ) {
				continue;
			}
			if ( '' !== trim( (string) get_post_meta( $id, CX_SIDRENA_META_PRICE, true ) ) ) {
				continue;
			}
			$d     = CX_Sidrena_Dates::date_for( $id );
			$rule  = self::rule( $d['date'], $d['from'], $id );
			$bazna = '';
			if ( 'regular' === $rule ) {
				$bazna = (string) $p->get_regular_price( 'edit' );
			} elseif ( 'lowest_30' === $rule && function_exists( 'cx_sidrena_n30_prior' ) ) {
				$bazna = (string) cx_sidrena_n30_prior( $p );
			}
			$post     = get_post( $id );
			$offers[] = array(
				'id'      => (int) $id,
				'sku'     => (string) $p->get_sku( 'edit' ),
				'name'    => CX_Sidrena_Import::export_name(
					(object) array(
						'post_type'    => $post->post_type,
						'post_title'   => $post->post_title,
						'post_excerpt' => $post->post_excerpt,
						'parent_title' => $post->post_parent ? (string) get_post_field( 'post_title', $post->post_parent, 'raw' ) : '',
					)
				),
				'date'    => $d['date'],
				'from'    => $d['from'],
				'rule'    => $rule,
				'bazna'   => $bazna,
				'regular' => (string) $p->get_regular_price( 'edit' ),
				'sale'    => (string) $p->get_sale_price( 'edit' ),
			);
		}

		return $offers;
	}

	public static function csv( array $rows ) {
		$f   = CX_Sidrena_Feed_Files::instance();
		$out = "\xEF\xBB\xBF" . $f->csv_line( array( 'SKU', 'ID', 'Product name', 'Bazna cijena', 'Date', 'Lowest price in 30 days', 'Rule', 'Regular price', 'Sale price' ) );
		foreach ( $rows as $r ) {
			$out .= $f->csv_line( array( $r['sku'], (string) $r['id'], $r['name'], self::comma( $r['bazna'] ), '', '', self::rule_label( $r ), self::comma( $r['regular'] ), self::comma( $r['sale'] ) ) );
		}

		return $out;
	}

	public static function rule_label( array $r ) {
		$check = sprintf(
			__( 'Suggested from today\'s sale and prices: in your own records, check the sale and price on %s', 'cx-sidrena' ),
			$r['date']
		);
		if ( 'lowest_30' === $r['rule'] ) {
			return sprintf( __( '%s: the lowest price in the 30 days before the sale', 'cx-sidrena' ), $r['date'] ) . '. ' . $check;
		}
		if ( 'regular' === $r['rule'] ) {
			return sprintf( __( '%s: the regular price before the sale', 'cx-sidrena' ), $r['date'] ) . '. ' . $check;
		}
		return sprintf( __( '%s: no rule for this date, enter the bazna cijena', 'cx-sidrena' ), $r['date'] );
	}

	private static function comma( $v ) {
		$v = trim( (string) $v );
		if ( '' === $v || ! is_numeric( $v ) ) {
			return $v;
		}

		return str_replace( '.', ',', wc_format_decimal( $v, wc_get_price_decimals() ) );
	}

	public static function download() {
		check_admin_referer( self::ACTION );
		if ( ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'cx-sidrena' ), '', array( 'response' => 403 ) );
		}
		$rows = self::rows();
		if ( is_wp_error( $rows ) ) {
			wp_die( esc_html( $rows->get_error_message() ), '', array( 'response' => 409, 'back_link' => true ) );
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="bazna-cijene-akcije-' . wp_date( 'Y-m-d' ) . '.csv"' );
		echo self::csv( $rows );
		exit;
	}
}
