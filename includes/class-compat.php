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

		$builders = array(
			'et_module_shortcode_output'       => array( 'filter_divi_module', 20, 2 ),
			'et_pb_wc_price_shortcode_output'  => array( 'append_html', 20, 1 ),
			'render_block'                     => array( 'filter_price_block', 20, 3 ),
			'do_shortcode_tag'                 => array( 'filter_price_shortcode', 20, 3 ),
			'bricks/element/render'            => array( 'filter_bricks_element', 20, 2 ),
			'fl_builder_render_module_content' => array( 'filter_beaver_module', 20, 2 ),
			'fusion_element_woo_price_content' => array( 'append_html', 20, 1 ),
			'elementor/widget/render_content'  => array( 'filter_elementor_family', 25, 2 ),
		);
		foreach ( $builders as $filter => $how ) {
			list( $method, $priority, $takes ) = $how;
			add_filter( $filter, array( $this, $method ), $priority, $takes );
		}
	}

	public static function lowest_price_plugin_active() {
		return defined( 'WPLP_VERSION' )
			|| defined( 'WPLP_FILE' )
			|| class_exists( 'Lowest_Price', false )
			|| class_exists( '\Lowest_Price\Frontend\WPLP_Frontend', false )
			|| function_exists( 'lowest_price' );
	}

	public static function lowest_price_plugin_label() {
		if ( defined( 'WPLP_VERSION' ) ) {
			return sprintf( 'WooCommerce Lowest Price (Media X %s)', WPLP_VERSION );
		}

		if ( class_exists( 'Lowest_Price', false ) || function_exists( 'lowest_price' ) ) {
			return 'WooCommerce Lowest Price (Igor Kovačić)';
		}

		return 'WooCommerce Lowest Price';
	}

	public static function merge_price_html( $content, $sidrena_html, $into_price = true ) {
		$both = is_string( $content ) && '' !== $content && is_string( $sidrena_html ) && '' !== $sidrena_html;
		if ( ! $both || false !== strpos( $content, 'sidrena-cijena' ) ) {
			return $content;
		}

		$their_price = '/<(?:span|div|p)[^>]*\bactual_price\b/i';
		$joined      = self::insert_before_lowest_price_line( $content, $sidrena_html );
		if ( null === $joined && ! preg_match( $their_price, $content ) && $into_price ) {
			$joined = self::insert_at_end_of_price_element( $content, $sidrena_html );
		}

		return null === $joined ? $content . $sidrena_html : $joined;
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

	private static function insert_before_lowest_price_line( $price_html, $ours ) {
		$their_line = '/<(?:span|div|p)[^>]*\blowest_price\b/i';
		$at         = preg_match( $their_line, $price_html, $found, PREG_OFFSET_CAPTURE ) && isset( $found[0][1] ) ? (int) $found[0][1] : 0;
		if ( $at < 1 ) {
			return null;
		}

		$head  = substr( $price_html, 0, $at );
		$shown = false;
		foreach ( array( 'woocommerce-Price-amount', '<ins', '<del', 'actual_price' ) as $mark ) {
			if ( false !== stripos( $head, $mark ) ) {
				$shown = true;
				break;
			}
		}
		if ( ! $shown ) {
			return null;
		}

		$with_br = '/(?:<br\s*\/?>\s*)?(<(?:span|div|p)[^>]*\blowest_price\b[^>]*>)/i';
		$out     = preg_replace( $with_br, $ours . '$1', $price_html, 1 );

		return is_string( $out ) && $out !== $price_html ? $out : null;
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
		return 'et_pb_wc_price' === $render_slug ? $this->insert_into_price_markup( $output ) : $output;
	}

	public function filter_price_block( $content, $block, $instance = null ) {
		$block_name = (string) ( $block['blockName'] ?? '' );
		if ( '' === $block_name ) {
			return $content;
		}

		$price_blocks = array(
			'woocommerce/product-price',
			'divi/wc-product-price',
		);
		if ( ! in_array( $block_name, $price_blocks, true ) && false === strpos( $block_name, 'product-price' ) ) {
			return $content;
		}

		$product = null;
		if ( $instance instanceof WP_Block && CX_Sidrena_Plugin::woocommerce_active() ) {
			$product = CX_Sidrena_Frontend::instance()->product_from_block( $block, $instance ) ?: null;
		}

		return $this->insert_into_price_markup( $content, $product );
	}

	public function filter_price_shortcode( $output, $tag, $attr ) {
		$tags = array(
			'product_price',
			'woocommerce_product_price',
			'woodmart_product_price',
		);

		return in_array( $tag, $tags, true ) ? $this->insert_into_price_markup( $output ) : $output;
	}

	public function filter_bricks_element( $html, $element ) {
		$element_name = is_object( $element ) && isset( $element->name ) ? (string) $element->name : '';
		$is_price     = in_array( $element_name, array( 'product-price', 'woocommerce-product-price' ), true );

		return $is_price ? $this->insert_into_price_markup( $html ) : $html;
	}

	public function filter_beaver_module( $out, $module ) {
		$module_slug = is_object( $module ) && isset( $module->slug ) ? (string) $module->slug : '';
		$woo_price   = false !== strpos( $module_slug, 'price' ) && false !== strpos( $module_slug, 'woo' );

		return $woo_price ? $this->insert_into_price_markup( $out ) : $out;
	}

	public function filter_elementor_family( $content, $widget ) {
		$named = is_object( $widget ) && method_exists( $widget, 'get_name' );
		if ( ! $named ) {
			return $content;
		}

		$widget_name   = $widget->get_name();
		$price_widgets = array(
			'jet-single-price',
			'jet-woo-builder-archive-product-price',
			'shopengine-product-price',
			'ae-woo-price',
			'woocommerce-product-price',
		);

		$is_price = in_array( $widget_name, $price_widgets, true )
			|| false !== strpos( $widget_name, 'product-price' )
			|| false !== strpos( $widget_name, 'single-price' );

		return $is_price ? $this->insert_into_price_markup( $content ) : $content;
	}

	public function append_html( $html ) {
		return $this->insert_into_price_markup( $html, null );
	}

	private function insert_into_price_markup( $content, $product = null ) {
		if ( ! CX_Sidrena_Settings::instance()->is_auto_display_enabled() ) {
			return $content;
		}

		$empty = ! is_string( $content ) || '' === $content;
		if ( $empty || false !== strpos( $content, 'sidrena-cijena' ) ) {
			return $content;
		}

		$ours = CX_Sidrena_Frontend::instance()->get_html_for_context( $product );

		return '' === $ours ? $content : self::merge_price_html( $content, $ours );
	}
}
