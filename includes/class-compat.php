<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Compat {

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		if ( ! CX_Sidrena_Settings::instance()->is_auto_display_enabled() ) {
			return;
		}

		add_filter( 'et_module_shortcode_output', array( $this, 'filter_divi_module' ), 20, 2 );
		add_filter( 'et_pb_wc_price_shortcode_output', array( $this, 'append_html' ), 20 );
		add_filter( 'render_block', array( $this, 'filter_price_block' ), 20, 3 );
		add_filter( 'do_shortcode_tag', array( $this, 'filter_price_shortcode' ), 20, 3 );
		add_filter( 'bricks/element/render', array( $this, 'filter_bricks_element' ), 20, 2 );
		add_filter( 'fl_builder_render_module_content', array( $this, 'filter_beaver_module' ), 20, 2 );
		add_filter( 'fusion_element_woo_price_content', array( $this, 'append_html' ), 20 );
		add_filter( 'elementor/widget/render_content', array( $this, 'filter_elementor_family' ), 25, 2 );
	}

	public static function lowest_price_plugin_active() {
		if ( defined( 'WPLP_VERSION' ) || defined( 'WPLP_FILE' ) ) {
			return true;
		}

		if ( class_exists( 'Lowest_Price', false ) || class_exists( '\Lowest_Price\Frontend\WPLP_Frontend', false ) ) {
			return true;
		}

		if ( function_exists( 'lowest_price' ) ) {
			return true;
		}

		return false;
	}

	public static function lowest_price_plugin_label() {
		if ( defined( 'WPLP_VERSION' ) ) {
			return sprintf(
				__( 'WooCommerce Lowest Price (Media X %s)', 'cx-sidrena' ),
				WPLP_VERSION
			);
		}

		if ( class_exists( 'Lowest_Price', false ) || function_exists( 'lowest_price' ) ) {
			return __( 'WooCommerce Lowest Price (Igor Kovačić)', 'cx-sidrena' );
		}

		return __( 'WooCommerce Lowest Price', 'cx-sidrena' );
	}

	public static function merge_price_html( $content, $sidrena_html, $into_price = true ) {
		if ( ! is_string( $content ) || '' === $content ) {
			return $content;
		}

		if ( ! is_string( $sidrena_html ) || '' === $sidrena_html ) {
			return $content;
		}

		if ( false !== strpos( $content, 'sidrena-cijena' ) ) {
			return $content;
		}

		$before_lowest = self::insert_before_lowest_price_line( $content, $sidrena_html );
		if ( null !== $before_lowest ) {
			return $before_lowest;
		}

		if ( preg_match( '/<(?:span|div|p)[^>]*\bactual_price\b/i', $content ) ) {
			return $content . $sidrena_html;
		}

		if ( $into_price ) {
			$inside = self::insert_at_end_of_price_element( $content, $sidrena_html );
			if ( null !== $inside ) {
				return $inside;
			}
		}

		return $content . $sidrena_html;
	}

	const PRICE_ELEMENT = '/<(p|div|span)\b[^>]*\bclass=(["\'])[^"\']*(?<=["\'\s])price(?=["\'\s])[^"\']*\2[^>]*>/';

	public static function has_price_element( $content ) {
		return is_string( $content ) && 1 === preg_match( self::PRICE_ELEMENT, $content );
	}

	private static function insert_at_end_of_price_element( $content, $sidrena_html ) {
		if ( ! preg_match( self::PRICE_ELEMENT, $content, $open, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}

		$close = self::price_element_close( $content, $open );
		if ( null === $close ) {
			return null;
		}

		return substr( $content, 0, $close ) . $sidrena_html . substr( $content, $close );
	}

	public static function replace_price_element_content( $content, $inner ) {
		if ( ! is_string( $content ) || ! preg_match( self::PRICE_ELEMENT, $content, $open, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}

		$close = self::price_element_close( $content, $open );
		if ( null === $close ) {
			return null;
		}

		$from = $open[0][1] + strlen( $open[0][0] );

		return substr( $content, 0, $from ) . $inner . substr( $content, $close );
	}

	private static function price_element_close( $content, $open ) {
		$from = $open[0][1] + strlen( $open[0][0] );
		if ( ! preg_match_all( '#<(/?)' . $open[1][0] . '\b[^>]*>#i', $content, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE, $from ) ) {
			return null;
		}

		$depth = 1;
		foreach ( $tags as $tag ) {
			if ( '/' === $tag[1][0] ) {
				--$depth;
				if ( 0 === $depth ) {
					return $tag[0][1];
				}
			} elseif ( '/>' !== substr( $tag[0][0], -2 ) ) {
				++$depth;
			}
		}

		return null;
	}

	public static function add_class( $html, $class_name ) {
		$out = preg_replace( '/^(<[a-z]+\b[^>]*?\bclass="[^"]*)"/', '$1 ' . $class_name . '"', (string) $html, 1 );

		return is_string( $out ) ? $out : (string) $html;
	}

	private static function insert_before_lowest_price_line( $content, $sidrena_html ) {
		if ( ! preg_match( '/<(?:span|div|p)[^>]*\blowest_price\b/i', $content, $match, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}

		$lowest_pos = isset( $match[0][1] ) ? (int) $match[0][1] : -1;
		if ( $lowest_pos < 1 ) {
			return null;
		}

		$before = substr( $content, 0, $lowest_pos );
		$has_current_price = (
			false !== stripos( $before, 'woocommerce-Price-amount' )
			|| false !== stripos( $before, '<ins' )
			|| false !== stripos( $before, '<del' )
			|| false !== stripos( $before, 'actual_price' )
		);

		if ( ! $has_current_price ) {
			return null;
		}

		$replaced = preg_replace(
			'/(?:<br\s*\/?>\s*)?(<(?:span|div|p)[^>]*\blowest_price\b[^>]*>)/i',
			$sidrena_html . '$1',
			$content,
			1
		);

		return ( is_string( $replaced ) && $replaced !== $content ) ? $replaced : null;
	}

	public static function price_selectors() {
		return array(
			'.elementor-widget-woocommerce-product-price p.price',
			'.elementor-widget-woocommerce-product-price .price',
			'.elementor-widget-jet-single-price .price',
			'.jet-woo-product-price .price',
			'.jet-single-price .price',
			'.et_pb_wc_price .price',
			'.et_pb_module.et_pb_wc_price p.price',
			'.oxy-product-price .price',
			'.oxy-woo-element .price',
			'.ct-woo-product-price .price',
			'.brxe-product-price .price',
			'.brxe-woocommerce-product-price .price',
			'.fl-module-woocommerce-product-price .price',
			'.fl-woo-price .price',
			'.bde-woocommerce-product-price .price',
			'.breakdance-woocommerce-product-price .price',
			'.brz-woo-price .price',
			'.fusion-tb-woo-price .price',
			'.fusion-woo-price-tb .price',
			'.wd-single-price .price',
			'.wd-product-price .price',
			'.product-page-price',
			'.product-info .price-wrapper .price',
			'.shopengine-product-price .price',
			'.wpb_wrapper > p.price',
			'.vc_woo_product_price .price',
			'.wc-block-components-product-price',
			'.wp-block-woocommerce-product-price .price',
			'.summary > p.price',
			'.entry-summary > p.price',
			'.product-summary > p.price',
			'.single-product-summary .price',
		);
	}

	public static function watch_roots() {
		return array(
			'.elementor-widget-woocommerce-product-price',
			'.elementor-widget-jet-single-price',
			'.jet-single-price',
			'.et_pb_wc_price',
			'.oxy-product-price',
			'.brxe-product-price',
			'.fl-module-woocommerce-product-price',
			'.fusion-tb-woo-price',
			'.wd-single-price',
			'.shopengine-product-price',
			'.wc-block-components-product-price',
			'.wp-block-woocommerce-product-price',
			'.summary',
			'.entry-summary',
		);
	}

	public function filter_divi_module( $output, $render_slug ) {
		if ( 'et_pb_wc_price' !== $render_slug ) {
			return $output;
		}

		return $this->insert_into_price_markup( $output );
	}

	public function filter_price_block( $content, $block, $instance = null ) {
		$name = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
		if ( '' === $name ) {
			return $content;
		}

		$known = array(
			'woocommerce/product-price',
			'divi/wc-product-price',
		);

		if ( ! in_array( $name, $known, true ) && false === strpos( $name, 'product-price' ) ) {
			return $content;
		}

		if ( $instance instanceof WP_Block && CX_Sidrena_Plugin::woocommerce_active() ) {
			$product = CX_Sidrena_Frontend::instance()->product_from_block( $block, $instance );
			if ( $product ) {
				return $this->insert_into_price_markup( $content, $product );
			}
		}

		return $this->insert_into_price_markup( $content );
	}

	public function filter_price_shortcode( $output, $tag, $attr ) {
		$tags = array(
			'product_price',
			'woocommerce_product_price',
			'woodmart_product_price',
		);

		if ( ! in_array( $tag, $tags, true ) ) {
			return $output;
		}

		return $this->insert_into_price_markup( $output );
	}

	public function filter_bricks_element( $html, $element ) {
		$name = '';
		if ( is_object( $element ) && isset( $element->name ) ) {
			$name = (string) $element->name;
		}

		if ( 'product-price' !== $name && 'woocommerce-product-price' !== $name ) {
			return $html;
		}

		return $this->insert_into_price_markup( $html );
	}

	public function filter_beaver_module( $out, $module ) {
		$slug = '';
		if ( is_object( $module ) && isset( $module->slug ) ) {
			$slug = (string) $module->slug;
		}

		if ( false === strpos( $slug, 'price' ) || false === strpos( $slug, 'woo' ) ) {
			return $out;
		}

		return $this->insert_into_price_markup( $out );
	}

	public function filter_elementor_family( $content, $widget ) {
		if ( ! is_object( $widget ) || ! method_exists( $widget, 'get_name' ) ) {
			return $content;
		}

		$name  = $widget->get_name();
		$match = array(
			'jet-single-price',
			'jet-woo-builder-archive-product-price',
			'shopengine-product-price',
			'ae-woo-price',
			'woocommerce-product-price',
		);

		if ( ! in_array( $name, $match, true ) && false === strpos( $name, 'product-price' ) && false === strpos( $name, 'single-price' ) ) {
			return $content;
		}

		return $this->insert_into_price_markup( $content );
	}

	public function append_html( $html ) {
		return $this->insert_into_price_markup( $html );
	}

	private function insert_into_price_markup( $content, $product = null ) {
		if ( ! CX_Sidrena_Settings::instance()->is_auto_display_enabled() ) {
			return $content;
		}

		if ( ! is_string( $content ) || '' === $content ) {
			return $content;
		}

		if ( false !== strpos( $content, 'sidrena-cijena' ) ) {
			return $content;
		}

		$html = CX_Sidrena_Frontend::instance()->get_html_for_context( $product );
		if ( '' === $html ) {
			return $content;
		}

		return self::merge_price_html( $content, $html );
	}
}
