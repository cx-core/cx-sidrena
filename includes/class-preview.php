<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Preview {

	const QUERY = 'cx_preview';

	const NONCE = 'cx_sidrena_preview';

	const FIELD = 'cx_draft';

	const KEYS = array( 'prefix', 'discount_badge', 'date_style', 'line_color', 'enable_tooltip', 'tooltip' );

	const N30_KEY = 'n30_display';

	const MAX_PRODUCTS = 6;

	const SCAN = 50;

	private static $record = null;

	private static $n30 = null;

	public static function maybe_register() {
		if ( isset( $_GET[ self::QUERY ] ) ) {
			add_action( 'init', array( __CLASS__, 'start' ), 0 );
		}
	}

	public static function start() {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}
		$nonce = isset( $_GET[ self::QUERY ] ) && is_string( $_GET[ self::QUERY ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::QUERY ] ) ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, self::NONCE ) || ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			return;
		}

		$draft    = self::posted_draft();
		$shop     = CX_Sidrena_Settings::instance();
		self::$record = $shop->with_draft( $draft['settings'], array( $shop, 'all' ) );
		self::$n30    = $draft['n30'];

		add_filter( 'pre_option_' . CX_Sidrena_Settings::OPTION_KEY, array( __CLASS__, 'draft_record' ), PHP_INT_MAX );
		add_filter( 'pre_update_option_' . CX_Sidrena_Settings::OPTION_KEY, array( __CLASS__, 'keep_old' ), PHP_INT_MAX, 2 );
		if ( null !== self::$n30 ) {
			add_filter( 'pre_option_cx_sidrena_n30_display', array( __CLASS__, 'draft_n30' ), PHP_INT_MAX );
			add_filter( 'pre_update_option_cx_sidrena_n30_display', array( __CLASS__, 'keep_old' ), PHP_INT_MAX, 2 );
		}
		$shop->flush();

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		add_filter( 'wp_headers', array( __CLASS__, 'headers' ), PHP_INT_MAX );
		add_action( 'wp_head', array( __CLASS__, 'print_ready' ), 1 );
	}

	private static function posted_draft() {
		$posted = isset( $_POST[ self::FIELD ] ) && is_array( $_POST[ self::FIELD ] ) ? wp_unslash( $_POST[ self::FIELD ] ) : array();
		$draft  = array();
		foreach ( self::KEYS as $key ) {
			if ( array_key_exists( $key, $posted ) ) {
				$draft[ $key ] = $posted[ $key ];
			}
		}
		$n30 = null;
		if ( array_key_exists( self::N30_KEY, $posted ) ) {
			$n30 = 'yes' === $posted[ self::N30_KEY ] ? 'yes' : 'no';
		}

		return array(
			'settings' => $draft,
			'n30'      => $n30,
		);
	}

	public static function draft_record( $pre ) {
		return null === self::$record ? $pre : self::$record;
	}

	public static function draft_n30( $pre ) {
		return null === self::$n30 ? $pre : self::$n30;
	}

	public static function keep_old( $value, $old ) {
		return $old;
	}

	public static function headers( $headers ) {
		$headers                   = array_merge( is_array( $headers ) ? $headers : array(), wp_get_nocache_headers() );
		$headers['X-Robots-Tag'] = 'noindex';

		return $headers;
	}

	public static function print_ready() {
		$js = 'if(window.parent!==window){document.addEventListener("DOMContentLoaded",function(){window.parent.postMessage({cx:"preview-ready"},'
			. wp_json_encode( self::admin_origin() ) . ');});}';
		wp_print_inline_script_tag( $js, array( 'id' => 'cx-sidrena-preview-ready' ) );
	}

	public static function admin_origin() {
		$parts = wp_parse_url( admin_url() );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}

		return ( isset( $parts['scheme'] ) ? $parts['scheme'] : 'https' ) . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
	}

	public static function pick_products() {
		if ( false === CX_Sidrena_Plugin::woocommerce_active() ) {
			return array();
		}

		$picked = array();
		$take   = static function ( $ids, $test = null ) use ( &$picked ) {
			foreach ( $ids as $id ) {
				$id = (int) $id;
				if ( isset( $picked[ $id ] ) ) {
					continue;
				}
				$product = wc_get_product( $id );
				if ( $product instanceof WC_Product && ( null === $test || $test( $product ) ) ) {
					$picked[ $id ] = $product;
					return;
				}
			}
		};

		$on_sale = array();
		foreach ( wc_get_product_ids_on_sale() as $id ) {
			$post      = get_post( (int) $id );
			$on_sale[] = $post instanceof WP_Post && 'product_variation' === $post->post_type ? (int) $post->post_parent : (int) $id;
		}
		$on_sale = array_values( array_unique( array_filter( $on_sale ) ) );

		$take( $on_sale ? self::listed( array( 'post__in' => $on_sale ), self::SCAN ) : array() );
		$fields = CX_Sidrena_Product_Meta::instance();
		$take(
			self::listed( array( 'meta_query' => array( array( 'key' => CX_Sidrena_Product_Meta::META_NETO, 'compare' => 'EXISTS' ) ) ), self::SCAN ),
			static function ( $product ) use ( $fields ) {
				$unit = $fields->unit_price( $product );
				return null !== $unit && $unit['page'];
			}
		);
		$take( self::listed( array( 'tax_query' => array( array( 'taxonomy' => 'product_type', 'field' => 'slug', 'terms' => array( 'variable' ) ) ) ), self::SCAN ) );
		$take(
			self::listed( array(), self::SCAN ),
			static function ( $product ) {
				return ! $product->is_on_sale();
			}
		);
		$take(
			self::listed( array( 'meta_query' => array( array( 'key' => CX_Sidrena_Product_Fields::META_SERVICE, 'value' => 'yes' ) ) ), self::SCAN ),
			array( 'CX_Sidrena_Product_Fields', 'is_service' )
		);
		$take( self::listed( array(), self::MAX_PRODUCTS + 1 ) );

		return array_slice( array_values( $picked ), 0, self::MAX_PRODUCTS );
	}

	public static function data() {
		if ( false === CX_Sidrena_Plugin::current_user_can_manage() ) {
			return array();
		}
		$products = array();
		foreach ( self::pick_products() as $product ) {
			$products[] = self::product_data( $product );
		}
		$current = CX_Sidrena_Settings::instance();

		return array(
			'products' => $products,
			'shop'     => CX_Sidrena_Plugin::woocommerce_active() ? (string) get_post_type_archive_link( 'product' ) : '',
			'query'    => self::QUERY,
			'nonce'    => wp_create_nonce( self::NONCE ),
			'field'    => self::FIELD,
			'n30Key'   => self::N30_KEY,
			'wait'     => 6000,
			'delay'    => 300,
			'saved'    => array(
				'prefix'         => (string) $current->get( 'prefix' ),
				'discount_badge' => (string) $current->get( 'discount_badge' ),
				'date_style'     => (string) $current->get( 'date_style' ),
				'line_color'     => $current->line_color(),
				'enable_tooltip' => $current->is_tooltip_enabled() ? 'yes' : 'no',
				'tooltip'        => (string) $current->get_translated( 'tooltip' ),
				'n30_display'    => function_exists( 'cx_sidrena_n30_display_enabled' ) && cx_sidrena_n30_display_enabled() ? 'yes' : 'no',
			),
			'badgeDefault' => class_exists( 'CX_Sidrena_Badge' ) && CX_Sidrena_Plugin::woocommerce_active() ? CX_Sidrena_Badge::default_mode() : 'akcija',
			'texts'    => array(
				'preview'    => __( 'Preview', 'cx-sidrena' ),
				'product'    => __( 'Product', 'cx-sidrena' ),
				'list'       => __( 'List', 'cx-sidrena' ),
				'note'       => __( 'Real products from your shop, with your theme. Customers see nothing until you save.', 'cx-sidrena' ),
				'drawing'    => __( 'Preview is not available, this is a drawing.', 'cx-sidrena' ),
				'open'       => __( 'Open the product in a new tab.', 'cx-sidrena' ),
				'sale'       => __( 'Sale', 'cx-sidrena' ),
				'percent'    => __( '−%d%%', 'cx-sidrena' ),
				'lowest'     => __( 'Lowest price in the 30 days before the discount: %s', 'cx-sidrena' ),
				'bazna'      => __( 'Bazna cijena', 'cx-sidrena' ),
			),
		);
	}

	public static function enqueue() {
		wp_enqueue_style( 'cx-sidrena-admin-preview', CX_SIDRENA_URL . 'assets/css/admin-preview.css', array(), CX_SIDRENA_VERSION );
		wp_enqueue_script( 'cx-sidrena-admin-preview', CX_SIDRENA_URL . 'assets/js/admin-preview.js', array(), CX_SIDRENA_VERSION, true );
		wp_add_inline_script(
			'cx-sidrena-admin-preview',
			'var cxSidrenaPreview = ' . wp_json_encode( self::data(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE ) . ';',
			'before'
		);
	}

	public static function product_data( $product ) {
		$front = CX_Sidrena_Frontend::instance();
		$fields = CX_Sidrena_Product_Meta::instance();
		$state = $front->sale_state( $product );
		$sale  = null !== $state && 'sale' === $state['kind'];

		$low = '';
		if ( $sale && '' !== $state['low'] ) {
			$low = wc_price( wc_get_price_to_display( $product, array( 'price' => $state['low'] ) ) );
			if ( abs( (float) $state['high'] - (float) $state['low'] ) > 0.0001 ) {
				$low .= ' – ' . wc_price( wc_get_price_to_display( $product, array( 'price' => $state['high'] ) ) );
			}
		}

		remove_filter( 'woocommerce_get_price_html', array( $front, 'price_block' ), 9999 );
		$price = $product->get_price_html();
		add_filter( 'woocommerce_get_price_html', array( $front, 'price_block' ), 9999, 2 );

		$unit = $fields->unit_price( $product );
		$line = CX_Sidrena_Settings::instance()->is_auto_display_enabled() ? (string) $front->get_html_for_product( $product ) : '';
		$line = (string) preg_replace( '#<span class="sidrena-cijena__tooltip">[^<]*</span>#', '', $line );
		$amount = preg_match( '#<span class="sidrena-cijena__amount">(.*)</span></span>$#s', $line, $m ) ? $m[1] : '';
		$image  = $product->get_image_id() ? wp_get_attachment_image_url( $product->get_image_id(), 'woocommerce_single' ) : '';

		return array(
			'id'      => (int) $product->get_id(),
			'name'    => self::text( $product->get_name() ),
			'url'     => (string) get_permalink( $product->get_id() ),
			'image'   => $image ? (string) $image : (string) wc_placeholder_img_src( 'woocommerce_single' ),
			'price'   => self::text( $price ),
			'regular' => $sale ? self::text( wc_price( wc_get_price_to_display( $product, array( 'price' => $state['regular'] ) ) ) ) : '',
			'sale'    => $sale ? self::text( wc_price( wc_get_price_to_display( $product, array( 'price' => $state['sale'] ) ) ) ) : '',
			'badge'   => $product->is_on_sale() && $front->badge_allowed( $product ),
			'percent' => class_exists( 'CX_Sidrena_Badge' ) ? CX_Sidrena_Badge::instance()->percent_for( $product ) : null,
			'low'     => self::text( $low ),
			'unit'    => null !== $unit && $unit['page'] ? self::text( $fields->unit_price_html( $unit ) ) : '',
			'bazna'   => self::text( $amount ),
			'date'    => '' === $amount ? '' : self::shown_date( $product ),
		);
	}

	private static function shown_date( $product ) {
		$fields = CX_Sidrena_Product_Meta::instance();
		$ids  = $product->is_type( 'variable' ) ? $product->get_visible_children() : array( $product->get_id() );
		foreach ( $ids as $id ) {
			$from = $fields->display_id( (int) $id );
			if ( '' !== $fields->get_price( $from ) ) {
				return CX_Sidrena_Money::customer_date( $fields->get_display_date( $from ) );
			}
		}

		return '';
	}

	private static function text( $html ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $html ), ENT_QUOTES, 'UTF-8' );

		return trim( (string) preg_replace( '/[ \t\r\n]+/', ' ', $text ) );
	}

	private static function listed( array $args, $limit ) {
		$hidden = array( 'exclude-from-catalog' );
		if ( 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' ) ) {
			$hidden[] = 'outofstock';
		}
		$tax   = isset( $args['tax_query'] ) ? $args['tax_query'] : array();
		$tax[] = array(
			'taxonomy' => 'product_visibility',
			'field'    => 'name',
			'terms'    => $hidden,
			'operator' => 'NOT IN',
		);
		$query = new WP_Query(
			array_merge(
				$args,
				array(
					'post_type'              => 'product',
					'post_status'            => 'publish',
					'has_password'           => false,
					'tax_query'              => $tax,
					'orderby'                => array(
						'date' => 'ASC',
						'ID'   => 'ASC',
					),
					'posts_per_page'         => (int) $limit,
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'ignore_sticky_posts'    => true,
					'suppress_filters'       => true,
					'update_post_term_cache' => false,
				)
			)
		);

		return array_map( 'intval', $query->posts );
	}
}
