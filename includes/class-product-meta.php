<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Product_Meta {

	const META_NETO    = '_cx_sidrena_neto';
	const META_NETO_JM = '_cx_sidrena_neto_jm';

	const NETO_UNITS = array( 'g', 'kg', 'ml', 'l' );

	const META_EXCLUDE = '_cx_sidrena_exclude';

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		add_action( 'init', array( $this, 'register_meta' ), 10, 1 );
		add_action(
			'woocommerce_after_product_object_save',
			array( $this, 'maybe_autofill' ),
			20,
			1
		);
		add_action( 'woocommerce_save_product_variation', array( $this, 'fill_new_variation' ), 20, 1 );
		add_filter( 'woocommerce_duplicate_product_exclude_meta', array( $this, 'exclude_from_duplicate' ), 10, 1 );
	}

	public function exclude_from_duplicate( $exclude ) {
		$skip = (array) $exclude;
		foreach ( self::copy_skips() as $key ) {
			$skip[] = $key;
		}

		return array_values( array_unique( $skip ) );
	}

	private static function copy_skips() {
		$bazna  = array( CX_SIDRENA_META_PRICE, CX_SIDRENA_META_DATE, CX_Sidrena_History::IZVOR_META );
		$lowest = array( CX_SIDRENA_N30_HIST, CX_SIDRENA_N30_START, CX_SIDRENA_N30_LOWEST, CX_SIDRENA_N30_SOURCE );

		return array_merge( $bazna, $lowest, array( self::META_EXCLUDE ) );
	}

	public function fill_new_variation( $variation_id ) {
		if ( ! $this->fill_allowed( $variation_id ) ) {
			return;
		}
		$variation = wc_get_product( $variation_id );
		if ( ! $variation ) {
			return;
		}
		if ( $this->fill_from_regular( $variation ) && class_exists( 'CX_Sidrena_Export' ) ) {
			CX_Sidrena_Export::instance()->queue_feed_after_change();
		}
	}

	public function register_meta() {
		$may_edit = static function () {
			return true === current_user_can( 'edit_products' );
		};
		$cleaners = array(
			CX_SIDRENA_META_PRICE           => '',
			CX_SIDRENA_META_DATE            => '',
			CX_SIDRENA_META_CJM             => '',
			CX_SIDRENA_META_CJM_SUFFIX      => '',
			CX_SIDRENA_META_OBLIK           => '',
			CX_SIDRENA_META_JEDINICA        => '',
			CX_SIDRENA_META_JEDINICA_CIJENA => '',
			self::META_NETO                 => 'normalize_neto',
			self::META_NETO_JM              => 'normalize_neto_unit',
		);
		foreach ( array( 'product', 'product_variation' ) as $post_type ) {
			foreach ( $cleaners as $key => $cleaner ) {
				$spec = array(
					'single'        => true,
					'type'          => 'string',
					'show_in_rest'  => true,
					'auth_callback' => $may_edit,
				);
				if ( '' !== $cleaner ) {
					$spec['sanitize_callback'] = array( $this, $cleaner );
				}
				register_post_meta( $post_type, $key, $spec );
			}
		}
	}

	public function get_price( $product_id ) {
		return $this->read_text( $product_id, CX_SIDRENA_META_PRICE );
	}

	public function display_id( $product_id ) {
		$id = (int) $product_id;
		if ( $id <= 0 ) {
			return 0;
		}
		if ( '' !== $this->get_price( $id ) || ! class_exists( 'CX_Sidrena_I18n' ) ) {
			return $id;
		}

		$original = CX_Sidrena_I18n::instance()->source_product_id( $id );
		$use      = $original > 0 && $original !== $id && '' !== $this->get_price( $original );

		return $use ? $original : $id;
	}

	public function get_price_to_display( $product, $raw_price = null ) {
		if ( ! $product instanceof WC_Product ) {
			return null;
		}

		$stored = null === $raw_price ? $this->get_price( $product->get_id() ) : (string) $raw_price;
		if ( '' === $stored ) {
			return null;
		}
		$stored = function_exists( 'wc_format_decimal' ) ? wc_format_decimal( $stored ) : $stored;
		if ( null === $stored || false === $stored || '' === $stored ) {
			return null;
		}

		$gross = (float) $stored;
		if ( $this->store_tax_applies( $product ) ) {
			$gross = $this->to_price_decimals( $gross + $this->store_tax( $product, $gross, false ) );
		}

		return (float) apply_filters( 'sidrena_cijena_price_to_display', $gross, $product, $stored );
	}

	public function display_price_to_stored( $product, $display_price, $current_stored = '' ) {
		$given = $this->normalize_price( $display_price );
		if ( ! $product instanceof WC_Product ) {
			return $given;
		}
		if ( '' === $given || ! is_numeric( $given ) ) {
			return '';
		}

		$now = is_scalar( $current_stored ) ? trim( (string) $current_stored ) : '';
		if ( '' !== $now ) {
			$shown_now = $this->get_price_to_display( $product, $now );
			if ( null !== $shown_now && $this->same_at_price_decimals( $shown_now, $given ) ) {
				return $now;
			}
		}
		if ( ! $this->store_tax_applies( $product ) ) {
			return $given;
		}

		$gross = (float) $given;
		$net   = $gross - $this->store_tax( $product, $gross, true );
		$back  = $this->normalize_price( $net < 0 ? 0 : $net );

		return '' !== $back ? $back : $given;
	}

	public function format_price_html( $product, $raw_price = null ) {
		$gross = $this->get_price_to_display( $product, $raw_price );

		return null === $gross ? '' : wc_price( $gross );
	}

	public function get_date( $product_id ) {
		return $this->read_text( $product_id, CX_SIDRENA_META_DATE );
	}

	public function is_excluded( $product_id ) {
		$post = absint( $product_id );

		return $post > 0 && 'yes' === get_post_meta( $post, self::META_EXCLUDE, true );
	}

	public function set_excluded( $product_id, $excluded ) {
		$post = absint( $product_id );
		$want = (bool) $excluded;
		if ( 0 === $post || $want === $this->is_excluded( $post ) ) {
			return false;
		}

		if ( $want ) {
			update_post_meta( $post, self::META_EXCLUDE, 'yes' );
		} else {
			delete_post_meta( $post, self::META_EXCLUDE );
		}

		return true;
	}

	public function excluded_count() {
		global $wpdb;

		$ids = array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT p.ID FROM {$wpdb->posts} p
					JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
					WHERE p.post_type IN ( 'product', 'product_variation' ) AND p.post_status <> 'trash'",
					self::META_EXCLUDE
				)
			)
		);
		if ( $ids ) {
			update_meta_cache( 'post', $ids );
		}

		return count( array_filter( $ids, array( $this, 'is_excluded' ) ) );
	}

	public function set_price( $product_id, $price ) {
		$this->write_text( $product_id, CX_SIDRENA_META_PRICE, $this->normalize_price( $price ) );
	}

	public function set_date( $product_id, $date ) {
		$this->write_text( $product_id, CX_SIDRENA_META_DATE, sanitize_text_field( $date ) );
	}

	public function is_cjm_enabled( $product_id ) {
		$flag = get_post_meta( $product_id, CX_SIDRENA_META_CJM, true );

		return 'yes' === $flag;
	}

	public function set_cjm_enabled( $product_id, $enabled ) {
		$this->write_text( $product_id, CX_SIDRENA_META_CJM, $enabled ? 'yes' : '' );
	}

	public function get_cjm_suffix( $product_id ) {
		return $this->read_text( $product_id, CX_SIDRENA_META_CJM_SUFFIX );
	}

	public function set_cjm_suffix( $product_id, $suffix ) {
		$this->write_text( $product_id, CX_SIDRENA_META_CJM_SUFFIX, sanitize_text_field( $suffix ) );
	}

	public function get_oblik( $product_id ) {
		return $this->read_text( $product_id, CX_SIDRENA_META_OBLIK );
	}

	public function set_oblik( $product_id, $name ) {
		$this->write_text( $product_id, CX_SIDRENA_META_OBLIK, sanitize_text_field( $name ) );
	}

	public function public_oblik_name( $product ) {
		$on_sale = $product instanceof WC_Product && $product->is_on_sale() && '' !== (string) $product->get_sale_price();
		if ( ! $on_sale ) {
			return '';
		}

		$own = trim( $this->get_oblik( $product->get_id() ) );

		return '' === $own ? 'akcija' : $own;
	}

	public function get_jedinica( $product_id ) {
		return $this->read_text( $product_id, CX_SIDRENA_META_JEDINICA );
	}

	public function set_jedinica( $product_id, $unit ) {
		$this->write_text( $product_id, CX_SIDRENA_META_JEDINICA, sanitize_text_field( $unit ) );
	}

	public function get_jedinica_cijena( $product_id ) {
		return $this->read_text( $product_id, CX_SIDRENA_META_JEDINICA_CIJENA );
	}

	public function set_jedinica_cijena( $product_id, $price ) {
		$this->write_text( $product_id, CX_SIDRENA_META_JEDINICA_CIJENA, $this->normalize_price( $price ) );
	}

	public function get_neto( $product_id ) {
		$quantity = $this->read_text( $product_id, self::META_NETO );
		$unit     = $this->read_text( $product_id, self::META_NETO_JM );

		return array(
			'neto' => $quantity,
			'jm'   => $unit,
		);
	}

	public function set_neto( $product_id, $quantity, $unit ) {
		$typed = '';
		if ( is_scalar( $quantity ) ) {
			$typed = trim( str_replace( "\xc2\xa0", ' ', (string) $quantity ) );
		}
		if ( '' === $typed ) {
			delete_post_meta( $product_id, self::META_NETO );
			delete_post_meta( $product_id, self::META_NETO_JM );
			return true;
		}

		$net = $this->countable_neto( $this->normalize_neto( $typed ), $this->normalize_neto_unit( $unit ) );
		if ( null === $net ) {
			return false;
		}
		update_post_meta( $product_id, self::META_NETO, $net['neto'] );
		update_post_meta( $product_id, self::META_NETO_JM, $net['jm'] );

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

		return $this->countable_neto( $this->normalize_neto( $stored['neto'] ), $this->normalize_neto_unit( $stored['jm'] ) );
	}

	private function countable_neto( $quantity, $unit ) {
		if ( '' === $quantity || '' === $unit || null === self::tenth_grams( $quantity, $unit ) ) {
			return null;
		}

		return array(
			'neto' => $quantity,
			'jm'   => $unit,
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
		$net = $this->readable_neto( $product->get_id() );
		if ( null === $net ) {
			return null;
		}

		$pack   = $this->pack_from_name( $product );
		$pieces = null === $pack ? 1 : $pack['pieces'];
		$tenths = self::tenth_grams( $net['neto'], $net['jm'] ) * $pieces;

		$paid = $this->get_price_to_display( $product, CX_Sidrena_Feed_Rows::instance()->active_raw_price( $product ) );
		if ( null === $paid || $paid < 0 ) {
			return null;
		}

		$places = max( 0, $this->price_decimals() );
		$cents  = (int) str_replace( '.', '', number_format( $paid, $places, '.', '' ) );
		if ( $cents > 1000000000000 ) {
			return null;
		}
		$per_unit = intdiv( 20000 * $cents + $tenths, 2 * $tenths );

		$kilos = intdiv( $tenths, 10000 );
		$rest  = rtrim( str_pad( (string) ( $tenths % 10000 ), 4, '0', STR_PAD_LEFT ), '0' );

		return array(
			'neto'   => '' === $rest ? (string) $kilos : $kilos . '.' . $rest,
			'jm'     => in_array( $net['jm'], array( 'g', 'kg' ), true ) ? 'kg' : 'l',
			'amount' => (float) ( $per_unit / ( 10 ** $places ) ),
			'page'   => $tenths >= 500 && $per_unit !== $cents,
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
		if ( ! CX_Sidrena_Settings::instance()->is_auto_fill_enabled() || ! $product instanceof WC_Product ) {
			return;
		}
		if ( self::existed_before_install( $product->get_id() ) ) {
			return;
		}
		if ( $product->is_type( array( 'variable', 'grouped', 'variable-subscription' ) ) ) {
			return;
		}

		$this->fill_from_regular( $product );
	}

	private function fill_allowed( $post_id ) {
		return CX_Sidrena_Settings::instance()->is_auto_fill_enabled() && ! self::existed_before_install( $post_id );
	}

	private function fill_from_regular( $product ) {
		$when = CX_Sidrena_Dates::date_for( $product->get_id() );

		return CX_Sidrena_History::with(
			array(
				'type'      => 'new',
				'date_from' => $when['from'],
			),
			function () use ( $product, $when ) {
				return $this->snapshot_if_empty( $product, $when['date'] );
			}
		);
	}

	public function can_snapshot( $product ) {
		if ( ! $product instanceof WC_Product || $product->is_type( array( 'variable', 'grouped' ) ) ) {
			return false;
		}
		$has_bazna = '' !== $this->get_price( $product->get_id() );
		$price     = $has_bazna ? null : $product->get_regular_price();

		return null !== $price && '' !== $price;
	}

	public function snapshot_if_empty( $product, $date = '' ) {
		if ( true !== $this->can_snapshot( $product ) ) {
			return false;
		}

		$target = $product->get_id();
		$this->set_price( $target, $product->get_regular_price() );
		$wanted = is_string( $date ) ? trim( $date ) : '';
		$keep   = '' === $wanted || '' !== $this->get_date( $target );
		if ( ! $keep ) {
			$this->set_date( $target, $wanted );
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
		$today = function_exists( 'wp_date' ) ? wp_date( 'd.m.Y.' ) : date_i18n( 'd.m.Y.' );
		$today = trim( (string) $today );

		return '' === $today ? '' : rtrim( $today, '.' ) . '.';
	}

	public function get_display_prefix( $product_id ) {
		$shop  = CX_Sidrena_Settings::instance();
		$words = $shop->prefix_words();
		if ( $shop->is_cjm_enabled() && $this->is_cjm_enabled( $product_id ) ) {
			$words = CX_Sidrena_Settings::append_unit_suffix( $words, $this->get_cjm_suffix( $product_id ) );
		}

		return $shop->format_prefix_with_date( $words, $this->get_display_date( $product_id ) );
	}

	public function get_display_date( $product_id ) {
		$own = trim( $this->get_date( $product_id ) );
		$day = '' !== $own ? $own : CX_Sidrena_Dates::date_for( (int) $product_id )['date'];

		return CX_Sidrena_Money::normalize_date_display( $day );
	}

	public function normalize_price( $price ) {
		return (string) CX_Sidrena_Money::normalize_price_woo( $price );
	}

	private function read_text( $post, $key ) {
		$stored = get_post_meta( $post, $key, true );

		return is_string( $stored ) ? $stored : '';
	}

	private function write_text( $post, $key, $value ) {
		if ( '' === $value ) {
			delete_post_meta( $post, $key );
			return;
		}
		update_post_meta( $post, $key, $value );
	}

	private function store_tax_applies( $product ) {
		$woo_tax = class_exists( 'WC_Tax' ) && function_exists( 'wc_prices_include_tax' ) && function_exists( 'wc_round_tax_total' );

		return $woo_tax && $product->is_taxable() && ! wc_prices_include_tax();
	}

	private function store_tax( $product, $amount, $inclusive ) {
		$parts = WC_Tax::calc_tax( $amount, WC_Tax::get_base_tax_rates( $product->get_tax_class() ), $inclusive );
		if ( ! $inclusive && 'yes' !== get_option( 'woocommerce_tax_round_at_subtotal' ) ) {
			$parts = array_map( 'wc_round_tax_total', $parts );
		}

		return (float) array_sum( $parts );
	}

	private function price_decimals() {
		if ( ! function_exists( 'wc_get_price_decimals' ) ) {
			return 2;
		}

		return (int) wc_get_price_decimals();
	}

	private function to_price_decimals( $amount ) {
		$places = $this->price_decimals();
		if ( ! class_exists( '\Automattic\WooCommerce\Utilities\NumberUtil' ) ) {
			return round( $amount, $places );
		}

		return (float) \Automattic\WooCommerce\Utilities\NumberUtil::round( $amount, $places );
	}

	private function same_at_price_decimals( $a, $b ) {
		$places = $this->price_decimals();

		return round( (float) $b, $places ) === round( (float) $a, $places );
	}
}
