<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Product_Meta {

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

		if ( function_exists( 'wc_get_price_to_display' ) ) {
			$amount = (float) wc_get_price_to_display(
				$product,
				array(
					'price' => (float) $raw,
				)
			);
		} else {
			$amount = (float) $raw;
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

		if ( ! $this->tax_changes_display( $product ) ) {
			return $display;
		}

		$show_incl  = 'incl' === get_option( 'woocommerce_tax_display_shop' );
		$store_incl = function_exists( 'wc_prices_include_tax' ) && wc_prices_include_tax();
		if ( $show_incl === $store_incl || ! class_exists( 'WC_Tax' ) ) {
			return $display;
		}

		$rates  = WC_Tax::get_rates( $product->get_tax_class() );
		$amount = (float) $display;
		if ( $show_incl && ! $store_incl ) {
			$taxes  = WC_Tax::calc_tax( $amount, $rates, true );
			$stored = $amount - (float) array_sum( $taxes );
		} else {
			$taxes  = WC_Tax::calc_tax( $amount, $rates, false );
			$stored = $amount + (float) array_sum( $taxes );
		}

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

		if ( class_exists( 'CX_Sidrena_Frontend' ) ) {
			$front = CX_Sidrena_Frontend::instance();
			$state = $front->sale_state( $product );
			if ( null !== $state && 'not_lower' === $state['kind'] ) {
				return '';
			}

			if ( null !== $state && $product->is_type( 'variation' ) && ! $this->size_price_shown( $product ) ) {
				$parent = wc_get_product( $product->get_parent_id() );
				$whole  = $parent ? $front->sale_state( $parent ) : null;
				if ( null !== $whole && 'not_lower' === $whole['kind'] ) {
					return '';
				}
			}
		}

		$override = trim( $this->get_oblik( $product->get_id() ) );
		return '' !== $override ? $override : 'akcija';
	}

	private function size_price_shown( $variation ) {
		$parent = wc_get_product( $variation->get_parent_id() );
		if ( ! $parent instanceof WC_Product_Variable ) {
			return true;
		}

		$shown = '' === (string) $variation->get_price()
			|| $parent->get_variation_sale_price( 'min' ) !== $parent->get_variation_sale_price( 'max' )
			|| $parent->get_variation_regular_price( 'min' ) !== $parent->get_variation_regular_price( 'max' );

		return (bool) apply_filters( 'woocommerce_show_variation_price', $shown, $parent, $variation );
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

	private function tax_changes_display( $product ) {
		if ( ! function_exists( 'wc_tax_enabled' ) || ! wc_tax_enabled() ) {
			return false;
		}

		return $product->is_taxable();
	}

	private function display_amounts_match( $left, $right ) {
		$decimals = function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2;

		return round( (float) $left, $decimals ) === round( (float) $right, $decimals );
	}
}
