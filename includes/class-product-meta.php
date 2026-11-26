<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Product_Meta {

	const META_NETO    = '_cx_sidrena_neto';
	const META_NETO_JM = '_cx_sidrena_neto_jm';

	const NETO_UNITS = array( 'g', 'kg', 'ml', 'l' );

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		add_action( 'init', array( $this, 'register_meta' ) );
		add_action( 'woocommerce_after_product_object_save', array( $this, 'maybe_autofill' ), 20, 1 );
		add_action( 'woocommerce_save_product_variation', array( $this, 'fill_new_variation' ), 20 );
		add_filter( 'woocommerce_duplicate_product_exclude_meta', array( $this, 'exclude_from_duplicate' ) );
	}

	public function exclude_from_duplicate( $exclude ) {
		$ours = array(
			CX_SIDRENA_META_PRICE,
			CX_SIDRENA_META_DATE,
			CX_Sidrena_History::IZVOR_META,
			CX_SIDRENA_N30_HIST,
			CX_SIDRENA_N30_START,
			CX_SIDRENA_N30_LOWEST,
			CX_SIDRENA_N30_SOURCE,
		);

		return array_values( array_unique( array_merge( (array) $exclude, $ours ) ) );
	}

	public function fill_new_variation( $variation_id ) {
		if ( ! CX_Sidrena_Settings::instance()->is_auto_fill_enabled() ) {
			return;
		}
		if ( self::existed_before_install( $variation_id ) ) {
			return;
		}
		$variation = wc_get_product( $variation_id );
		if ( ! $variation ) {
			return;
		}
		$date    = CX_Sidrena_Dates::date_for( $variation->get_id() );
		$written = CX_Sidrena_History::with(
			array(
				'type'      => 'new',
				'date_from' => $date['from'],
			),
			function () use ( $variation, $date ) {
				return $this->snapshot_if_empty( $variation, $date['date'] );
			}
		);
		if ( $written && class_exists( 'CX_Sidrena_Export' ) ) {
			CX_Sidrena_Export::instance()->queue_feed_after_change();
		}
	}

	public function register_meta() {
		$args = array(
			'single'        => true,
			'type'          => 'string',
			'show_in_rest'  => true,
			'auth_callback' => static function () {
				return current_user_can( 'edit_products' );
			},
		);

		foreach ( array( 'product', 'product_variation' ) as $type ) {
			register_post_meta( $type, CX_SIDRENA_META_PRICE, $args );
			register_post_meta( $type, CX_SIDRENA_META_DATE, $args );
			register_post_meta( $type, CX_SIDRENA_META_CJM, $args );
			register_post_meta( $type, CX_SIDRENA_META_CJM_SUFFIX, $args );
			register_post_meta( $type, CX_SIDRENA_META_OBLIK, $args );
			register_post_meta( $type, CX_SIDRENA_META_JEDINICA, $args );
			register_post_meta( $type, CX_SIDRENA_META_JEDINICA_CIJENA, $args );
			register_post_meta( $type, self::META_NETO, $args + array( 'sanitize_callback' => array( $this, 'normalize_neto' ) ) );
			register_post_meta( $type, self::META_NETO_JM, $args + array( 'sanitize_callback' => array( $this, 'normalize_neto_unit' ) ) );
		}
	}

	public function get_price( $product_id ) {
		$value = get_post_meta( $product_id, CX_SIDRENA_META_PRICE, true );
		return is_string( $value ) ? $value : '';
	}

	public function display_id( $product_id ) {
		$product_id = (int) $product_id;
		if ( $product_id <= 0 ) {
			return 0;
		}

		if ( '' !== $this->get_price( $product_id ) ) {
			return $product_id;
		}

		if ( ! class_exists( 'CX_Sidrena_I18n' ) ) {
			return $product_id;
		}

		$source = CX_Sidrena_I18n::instance()->source_product_id( $product_id );
		if ( $source > 0 && $source !== $product_id && '' !== $this->get_price( $source ) ) {
			return $source;
		}

		return $product_id;
	}

	public function get_price_to_display( $product, $raw_price = null ) {
		if ( ! $product instanceof WC_Product ) {
			return null;
		}

		$raw = null === $raw_price ? $this->get_price( $product->get_id() ) : (string) $raw_price;
		if ( '' === $raw ) {
			return null;
		}

		if ( function_exists( 'wc_format_decimal' ) ) {
			$raw = wc_format_decimal( $raw );
			if ( false === $raw || null === $raw || '' === $raw ) {
				return null;
			}
		}

		$amount = (float) $raw;
		if ( $this->adds_base_tax( $product ) ) {
			$taxes  = WC_Tax::calc_tax( $amount, WC_Tax::get_base_tax_rates( $product->get_tax_class() ), false );
			$tax    = 'yes' === get_option( 'woocommerce_tax_round_at_subtotal' ) ? array_sum( $taxes ) : array_sum( array_map( 'wc_round_tax_total', $taxes ) );
			$amount = $this->round_price( $amount + (float) $tax );
		}

		return (float) apply_filters( 'sidrena_cijena_price_to_display', $amount, $product, $raw );
	}

	public function display_price_to_stored( $product, $display_price, $current_stored = '' ) {
		if ( ! $product instanceof WC_Product ) {
			return $this->normalize_price( $display_price );
		}

		$display = $this->normalize_price( $display_price );
		if ( '' === $display || ! is_numeric( $display ) ) {
			return '';
		}

		$current_stored = is_scalar( $current_stored ) ? trim( (string) $current_stored ) : '';
		if ( '' !== $current_stored ) {
			$current_display = $this->get_price_to_display( $product, $current_stored );
			if ( null !== $current_display && $this->display_amounts_match( $current_display, $display ) ) {
				return $current_stored;
			}
		}

		if ( ! $this->adds_base_tax( $product ) ) {
			return $display;
		}

		$amount = (float) $display;
		$stored = $amount - (float) array_sum( WC_Tax::calc_tax( $amount, WC_Tax::get_base_tax_rates( $product->get_tax_class() ), true ) );
		if ( $stored < 0 ) {
			$stored = 0;
		}

		$normalized = $this->normalize_price( $stored );
		return '' === $normalized ? $display : $normalized;
	}

	public function format_price_html( $product, $raw_price = null ) {
		$amount = $this->get_price_to_display( $product, $raw_price );
		if ( null === $amount ) {
			return '';
		}

		return wc_price( $amount );
	}

	public function get_date( $product_id ) {
		$value = get_post_meta( $product_id, CX_SIDRENA_META_DATE, true );
		return is_string( $value ) ? $value : '';
	}

	public function set_price( $product_id, $price ) {
		$price = $this->normalize_price( $price );

		if ( '' === $price ) {
			delete_post_meta( $product_id, CX_SIDRENA_META_PRICE );
			return;
		}

		update_post_meta( $product_id, CX_SIDRENA_META_PRICE, $price );
	}

	public function set_date( $product_id, $date ) {
		$date = sanitize_text_field( $date );

		if ( '' === $date ) {
			delete_post_meta( $product_id, CX_SIDRENA_META_DATE );
			return;
		}

		update_post_meta( $product_id, CX_SIDRENA_META_DATE, $date );
	}

	public function is_cjm_enabled( $product_id ) {
		return 'yes' === get_post_meta( $product_id, CX_SIDRENA_META_CJM, true );
	}

	public function set_cjm_enabled( $product_id, $enabled ) {
		if ( $enabled ) {
			update_post_meta( $product_id, CX_SIDRENA_META_CJM, 'yes' );
			return;
		}

		delete_post_meta( $product_id, CX_SIDRENA_META_CJM );
	}

	public function get_cjm_suffix( $product_id ) {
		$value = get_post_meta( $product_id, CX_SIDRENA_META_CJM_SUFFIX, true );
		return is_string( $value ) ? $value : '';
	}

	public function set_cjm_suffix( $product_id, $suffix ) {
		$suffix = sanitize_text_field( $suffix );

		if ( '' === $suffix ) {
			delete_post_meta( $product_id, CX_SIDRENA_META_CJM_SUFFIX );
			return;
		}

		update_post_meta( $product_id, CX_SIDRENA_META_CJM_SUFFIX, $suffix );
	}

	public function get_oblik( $product_id ) {
		$value = get_post_meta( $product_id, CX_SIDRENA_META_OBLIK, true );
		return is_string( $value ) ? $value : '';
	}

	public function set_oblik( $product_id, $name ) {
		$name = sanitize_text_field( $name );

		if ( '' === $name ) {
			delete_post_meta( $product_id, CX_SIDRENA_META_OBLIK );
			return;
		}

		update_post_meta( $product_id, CX_SIDRENA_META_OBLIK, $name );
	}

	public function public_oblik_name( $product ) {
		if ( ! $product instanceof WC_Product || ! $product->is_on_sale() ) {
			return '';
		}

		if ( '' === (string) $product->get_sale_price() ) {
			return '';
		}

		$override = trim( $this->get_oblik( $product->get_id() ) );
		return '' !== $override ? $override : 'akcija';
	}

	public function get_jedinica( $product_id ) {
		$value = get_post_meta( $product_id, CX_SIDRENA_META_JEDINICA, true );
		return is_string( $value ) ? $value : '';
	}

	public function set_jedinica( $product_id, $unit ) {
		$unit = sanitize_text_field( $unit );

		if ( '' === $unit ) {
			delete_post_meta( $product_id, CX_SIDRENA_META_JEDINICA );
			return;
		}

		update_post_meta( $product_id, CX_SIDRENA_META_JEDINICA, $unit );
	}

	public function get_jedinica_cijena( $product_id ) {
		$value = get_post_meta( $product_id, CX_SIDRENA_META_JEDINICA_CIJENA, true );
		return is_string( $value ) ? $value : '';
	}

	public function set_jedinica_cijena( $product_id, $price ) {
		$price = $this->normalize_price( $price );

		if ( '' === $price ) {
			delete_post_meta( $product_id, CX_SIDRENA_META_JEDINICA_CIJENA );
			return;
		}

		update_post_meta( $product_id, CX_SIDRENA_META_JEDINICA_CIJENA, $price );
	}

	public function get_neto( $product_id ) {
		$neto = get_post_meta( $product_id, self::META_NETO, true );
		$jm   = get_post_meta( $product_id, self::META_NETO_JM, true );

		return array(
			'neto' => is_string( $neto ) ? $neto : '',
			'jm'   => is_string( $jm ) ? $jm : '',
		);
	}

	public function set_neto( $product_id, $quantity, $unit ) {
		$raw = is_scalar( $quantity ) ? trim( str_replace( "\xc2\xa0", ' ', (string) $quantity ) ) : '';
		if ( '' === $raw ) {
			delete_post_meta( $product_id, self::META_NETO );
			delete_post_meta( $product_id, self::META_NETO_JM );
			return true;
		}

		$neto = $this->normalize_neto( $raw );
		$jm   = $this->normalize_neto_unit( $unit );
		if ( '' === $neto || '' === $jm || null === self::tenth_grams( $neto, $jm ) ) {
			return false;
		}

		update_post_meta( $product_id, self::META_NETO, $neto );
		update_post_meta( $product_id, self::META_NETO_JM, $jm );
		return true;
	}

	public function normalize_neto( $quantity ) {
		$raw = is_scalar( $quantity ) ? trim( (string) $quantity ) : '';
		if ( ! preg_match( '/^(\d{1,9})(?:[.,](\d{1,4}))?$/', $raw, $m ) ) {
			return '';
		}

		$whole    = ltrim( $m[1], '0' );
		$fraction = isset( $m[2] ) ? rtrim( $m[2], '0' ) : '';
		if ( '' === $whole && '' === $fraction ) {
			return '';
		}

		return ( '' === $whole ? '0' : $whole ) . ( '' === $fraction ? '' : '.' . $fraction );
	}

	public function normalize_neto_unit( $unit ) {
		$unit = is_scalar( $unit ) ? strtolower( trim( (string) $unit ) ) : '';
		return in_array( $unit, self::NETO_UNITS, true ) ? $unit : '';
	}

	public function readable_neto( $product_id ) {
		$stored = $this->get_neto( $product_id );
		$neto   = $this->normalize_neto( $stored['neto'] );
		$jm     = $this->normalize_neto_unit( $stored['jm'] );
		if ( '' === $neto || '' === $jm || null === self::tenth_grams( $neto, $jm ) ) {
			return null;
		}

		return array(
			'neto' => $neto,
			'jm'   => $jm,
		);
	}

	private static function tenth_grams( $neto, $jm ) {
		$parts    = explode( '.', $neto );
		$whole    = (int) $parts[0];
		$fraction = isset( $parts[1] ) ? $parts[1] : '';
		if ( 'g' === $jm || 'ml' === $jm ) {
			$units = strlen( $fraction ) <= 1 ? $whole * 10 + (int) str_pad( $fraction, 1, '0' ) : null;
		} else {
			$units = $whole * 10000 + (int) str_pad( $fraction, 4, '0' );
		}

		return ( null !== $units && $units > 0 ) ? $units : null;
	}

	public function unit_price( $product ) {
		if ( ! $product instanceof WC_Product || $product->is_type( array( 'variable', 'variable-subscription', 'grouped' ) ) ) {
			return null;
		}

		$stored = $this->readable_neto( $product->get_id() );
		if ( null === $stored ) {
			return null;
		}
		$jm     = $stored['jm'];
		$pack   = $this->pack_from_name( $product );
		$pieces = null === $pack ? 1 : $pack['pieces'];
		$units  = self::tenth_grams( $stored['neto'], $jm ) * $pieces;

		$paid = $this->get_price_to_display( $product, CX_Sidrena_Feed_Rows::instance()->active_raw_price( $product ) );
		if ( null === $paid || $paid < 0 ) {
			return null;
		}

		$decimals = function_exists( 'wc_get_price_decimals' ) ? max( 0, (int) wc_get_price_decimals() ) : 2;
		$shown    = (int) str_replace( '.', '', number_format( $paid, $decimals, '.', '' ) );
		if ( $shown > 1000000000000 ) {
			return null;
		}
		$amount = intdiv( 2 * $shown * 10000 + $units, 2 * $units );

		return array(
			'neto'   => rtrim( rtrim( intdiv( $units, 10000 ) . '.' . str_pad( (string) ( $units % 10000 ), 4, '0', STR_PAD_LEFT ), '0' ), '.' ),
			'jm'     => ( 'g' === $jm || 'kg' === $jm ) ? 'kg' : 'l',
			'amount' => (float) ( $amount / ( 10 ** $decimals ) ),
			'page'   => $units >= 500 && $amount !== $shown,
			'pieces' => $pieces,
		);
	}

	public function pack_from_name( $product ) {
		if ( ! $product instanceof WC_Product || ! class_exists( 'CX_Sidrena_Feed_Rows' ) ) {
			return null;
		}

		return self::pack_in_text( CX_Sidrena_Feed_Rows::instance()->feed_naziv( $product ) );
	}

	public static function pack_in_text( $text ) {
		$text = (string) $text;
		if ( ! preg_match_all( '/(?<![\p{L}\p{N}.,])(\d{1,2})[\s\x{00A0}]*\+[\s\x{00A0}]*(\d{1,2})[\s\x{00A0}]+(gratis|besplatno)(?![\p{L}\p{N}])/iu', $text, $hits, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return null;
		}

		$pair = null;
		$form = '';
		foreach ( $hits as $hit ) {
			$before = (string) preg_replace( '/[\s\x{00A0}]+$/u', '', substr( $text, 0, $hit[0][1] ) );
			$n      = (int) $hit[1][0];
			$m      = (int) $hit[2][0];
			if ( '+' === substr( $before, -1 ) || $n < 1 || $m < 1 ) {
				return null;
			}
			if ( null === $pair ) {
				$pair = array( $n, $m );
				$form = (string) preg_replace( '/[\s\x{00A0}]+/u', ' ', $hit[0][0] );
			} elseif ( array( $n, $m ) !== $pair ) {
				return null;
			}
		}

		return array(
			'pieces' => $pair[0] + $pair[1],
			'form'   => $form,
		);
	}

	public function unit_price_html( $unit ) {
		return wc_price( $unit['amount'] ) . '/' . esc_html( $unit['jm'] );
	}

	public function maybe_autofill( $product ) {
		if ( ! CX_Sidrena_Settings::instance()->is_auto_fill_enabled() ) {
			return;
		}

		if ( ! $product instanceof WC_Product ) {
			return;
		}
		if ( self::existed_before_install( $product->get_id() ) ) {
			return;
		}

		if ( $product->is_type( 'variable' ) || $product->is_type( 'grouped' ) || $product->is_type( 'variable-subscription' ) ) {
			return;
		}

		$date = CX_Sidrena_Dates::date_for( $product->get_id() );
		CX_Sidrena_History::with(
			array(
				'type'      => 'new',
				'date_from' => $date['from'],
			),
			function () use ( $product, $date ) {
				return $this->snapshot_if_empty( $product, $date['date'] );
			}
		);
	}

	public function can_snapshot( $product ) {
		if ( ! $product instanceof WC_Product ) {
			return false;
		}

		if ( $product->is_type( 'variable' ) || $product->is_type( 'grouped' ) ) {
			return false;
		}

		if ( '' !== $this->get_price( $product->get_id() ) ) {
			return false;
		}

		$regular = $product->get_regular_price();

		return ! ( '' === $regular || null === $regular );
	}

	public function snapshot_if_empty( $product, $date = '' ) {
		if ( ! $this->can_snapshot( $product ) ) {
			return false;
		}

		$id = $product->get_id();
		$this->set_price( $id, $product->get_regular_price() );

		$date = is_string( $date ) ? trim( $date ) : '';
		if ( '' !== $date && '' === $this->get_date( $id ) ) {
			$this->set_date( $id, $date );
		}

		return true;
	}

	public static function existed_before_install( $post_id ) {
		$done  = get_option( 'cx_sidrena_migrated', array() );
		$since = is_array( $done ) && ! empty( $done['first'] ) ? (int) $done['first'] : 0;
		if ( $since <= 0 ) {
			return true;
		}
		$created = get_post_timestamp( (int) $post_id );

		return false !== $created && $created < $since;
	}

	public static function today_date() {
		$date = function_exists( 'wp_date' ) ? wp_date( 'd.m.Y.' ) : date_i18n( 'd.m.Y.' );
		$date = trim( (string) $date );

		if ( '' === $date ) {
			return '';
		}

		return rtrim( $date, '.' ) . '.';
	}

	public function get_display_prefix( $product_id ) {
		$label = $this->get_label_text( $product_id );
		$date  = $this->get_display_date( $product_id );

		return CX_Sidrena_Settings::instance()->format_prefix_with_date( $label, $date );
	}

	public function get_display_date( $product_id ) {
		$custom = trim( $this->get_date( $product_id ) );
		if ( '' !== $custom ) {
			return $this->normalize_date( $custom );
		}

		return $this->normalize_date( CX_Sidrena_Dates::date_for( (int) $product_id )['date'] );
	}

	private function get_label_text( $product_id ) {
		$label = CX_Sidrena_Settings::instance()->prefix_words();

		return $this->apply_cjm_suffix( $label, $product_id );
	}

	private function normalize_date( $date ) {
		return CX_Sidrena_Money::normalize_date_display( $date );
	}

	private function apply_cjm_suffix( $prefix, $product_id ) {
		if ( ! CX_Sidrena_Settings::instance()->is_cjm_enabled() ) {
			return $prefix;
		}

		if ( ! $this->is_cjm_enabled( $product_id ) ) {
			return $prefix;
		}

		return CX_Sidrena_Settings::append_unit_suffix( $prefix, $this->get_cjm_suffix( $product_id ) );
	}

	public function normalize_price( $price ) {
		return CX_Sidrena_Money::normalize_price_woo( $price );
	}

	private function adds_base_tax( $product ) {
		if ( ! class_exists( 'WC_Tax' ) || ! function_exists( 'wc_prices_include_tax' ) || ! function_exists( 'wc_round_tax_total' ) ) {
			return false;
		}

		return $product->is_taxable() && ! wc_prices_include_tax();
	}

	private function round_price( $amount ) {
		$decimals = function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2;
		if ( class_exists( '\Automattic\WooCommerce\Utilities\NumberUtil' ) ) {
			return (float) \Automattic\WooCommerce\Utilities\NumberUtil::round( $amount, $decimals );
		}

		return round( $amount, $decimals );
	}

	private function display_amounts_match( $left, $right ) {
		$decimals = function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2;

		return round( (float) $left, $decimals ) === round( (float) $right, $decimals );
	}
}
