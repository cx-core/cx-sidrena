<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Badge {

	const SETTING = 'discount_badge';

	const MODES = array( 'percent', 'akcija', 'hide' );

	const OWN_THEME_SELECTORS = array();

	const SEEN_OPTION = 'cx_sidrena_badge_theme';

	const GRID_ONSALE = 'wc-block-grid__product-onsale';

	private static $instance = null;

	private $flash_buffers = array();

	private $ordo_saved = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		add_filter( 'woocommerce_sale_flash', array( $this, 'start_flash' ), PHP_INT_MIN, 3 );
		add_filter( 'woocommerce_sale_flash', array( $this, 'filter_sale_flash' ), PHP_INT_MAX, 3 );
		add_filter( 'render_block_woocommerce/product-sale-badge', array( $this, 'filter_sale_badge_block' ), 20, 3 );
		add_filter( 'woocommerce_blocks_product_grid_item_html', array( $this, 'filter_grid_item' ), 20, 3 );
		add_filter( 'render_block_woocommerce/product-image', array( $this, 'filter_product_image_block' ), 20, 3 );

		add_action( 'woocommerce_after_shop_loop_item_title', array( $this, 'ordo_before' ), 0 );
		add_action( 'woocommerce_after_shop_loop_item_title', array( $this, 'ordo_after' ), 2 );
		add_action( 'ftc_before_product_image', array( $this, 'ordo_before' ), 9 );
		add_action( 'ftc_before_product_image', array( $this, 'ordo_after' ), 11 );

		add_action( 'wp_enqueue_scripts', array( $this, 'own_theme_css' ), 20 );
		add_action( 'wp', array( $this, 'remember_theme_mode' ), 99 );
	}

	public function remember_theme_mode() {
		$not_a_page = is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST );
		if ( $not_a_page ) {
			return;
		}

		$seen  = get_option( self::SEEN_OPTION, array() );
		$seen  = is_array( $seen ) ? $seen : array();
		$theme = get_stylesheet();
		$mode  = self::theme_mode();
		if ( ! isset( $seen[ $theme ] ) || $seen[ $theme ] !== $mode ) {
			$seen[ $theme ] = $mode;
			update_option( self::SEEN_OPTION, $seen, false );
		}
	}

	public static function seen_theme_mode() {
		$seen = get_option( self::SEEN_OPTION, array() );
		$theme = get_stylesheet();

		return ( is_array( $seen ) && isset( $seen[ $theme ] ) ) ? (string) $seen[ $theme ] : null;
	}

	public static function theme_mode() {
		static $known = null;
		if ( null !== $known ) {
			return $known;
		}

		if ( 'ordo' === get_template() && function_exists( 'ftc_template_loop_product_label' ) ) {
			$mode = 'ordo';
		} elseif ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ) {
			$mode = 'block';
		} else {
			$loop   = has_action( 'woocommerce_before_shop_loop_item_title', 'woocommerce_show_product_loop_sale_flash' );
			$single = has_action( 'woocommerce_before_single_product_summary', 'woocommerce_show_product_sale_flash' );
			$mode   = ( false === $loop && false === $single ) ? 'own' : 'woo';
		}

		$known = did_action( 'wp' ) ? $mode : null;

		return $mode;
	}

	public static function default_mode() {
		return 'ordo' === self::theme_mode() ? 'percent' : 'akcija';
	}

	public static function mode() {
		$chosen = (string) CX_Sidrena_Settings::instance()->get( self::SETTING, '' );

		return in_array( $chosen, self::MODES, true ) ? $chosen : self::default_mode();
	}

	public static function percent_off( $struck, $sale, $decimals = 2 ) {
		$scale  = 10 ** max( 0, (int) $decimals );
		$struck = (int) round( (float) $struck * $scale );
		$sale   = (int) round( (float) $sale * $scale );
		if ( $struck <= 0 || $sale >= $struck ) {
			return 0;
		}

		return intdiv( ( $struck - $sale ) * 100, $struck );
	}

	public function percent_for( $product ) {
		$state = CX_Sidrena_Frontend::instance()->sale_state( $product );
		if ( null === $state || 'sale' !== $state['kind'] ) {
			return null;
		}

		$struck = wc_get_price_to_display( $product, array( 'price' => $state['regular'] ) );
		$sale   = wc_get_price_to_display( $product, array( 'price' => $state['sale'] ) );
		$pct    = self::percent_off( $struck, $sale, wc_get_price_decimals() );

		return $pct >= 1 ? $pct : null;
	}

	public function text_for( $product ) {
		if ( ! CX_Sidrena_Frontend::instance()->badge_allowed( $product ) ) {
			return null;
		}

		$mode = self::mode();
		if ( 'hide' === $mode ) {
			return null;
		}

		$pct = 'percent' === $mode ? $this->percent_for( $product ) : null;
		if ( null !== $pct ) {
			return sprintf( __( '−%d%%', 'cx-sidrena' ), $pct );
		}

		return __( 'Sale', 'cx-sidrena' );
	}

	public function start_flash( $html ) {
		if ( ob_start() ) {
			$this->flash_buffers[] = ob_get_level();
		}

		return $html;
	}

	public function filter_sale_flash( $html, $post = null, $product = null ) {
		$html  = (string) $html;
		$level = array_pop( $this->flash_buffers );
		if ( null !== $level && ob_get_level() === $level ) {
			$html = (string) ob_get_clean() . $html;
		}

		if ( ! $product instanceof WC_Product ) {
			$product = isset( $GLOBALS['product'] ) ? $GLOBALS['product'] : null;
		}
		$on_sale = $product instanceof WC_Product && $product->is_on_sale();
		if ( ! $on_sale ) {
			return $html;
		}

		return self::replace_onsale( $html, $this->text_for( $product ) );
	}

	public function filter_sale_badge_block( $content, $block, $instance = null ) {
		$id      = ( $instance instanceof WP_Block && ! empty( $instance->context['postId'] ) ) ? (int) $instance->context['postId'] : (int) get_the_ID();
		$product = $id ? wc_get_product( $id ) : null;
		if ( ! $product instanceof WC_Product || '' === (string) $content || ! $product->is_on_sale() ) {
			return $content;
		}

		$text = $this->text_for( $product );
		if ( null === $text ) {
			return '';
		}

		$out = preg_replace_callback(
			'/(<span\b[^>]*class=(["\'])[^"\']*\bwc-block-components-product-sale-badge__text\b[^"\']*\2[^>]*>)(.*?)(<\/span>)/s',
			static function ( $m ) use ( $text ) {
				return $m[1] . esc_html( $text ) . $m[4];
			},
			(string) $content,
			1
		);

		return is_string( $out ) ? $out : $content;
	}

	public function filter_grid_item( $html, $data = null, $product = null ) {
		return $this->replace_grid_onsale( $html, $product );
	}

	public function filter_product_image_block( $content, $block, $instance = null ) {
		if ( ! is_string( $content ) || false === strpos( $content, self::GRID_ONSALE ) ) {
			return $content;
		}

		$id = ( $instance instanceof WP_Block && ! empty( $instance->context['postId'] ) ) ? (int) $instance->context['postId'] : (int) get_the_ID();

		return $this->replace_grid_onsale( $content, $id ? wc_get_product( $id ) : null );
	}

	public function ordo_before() {
		global $smof_data, $product;

		$this->ordo_after();
		if ( 'ordo' !== self::theme_mode() || ! is_array( $smof_data ) || ! $product instanceof WC_Product || ! $product->is_on_sale() ) {
			return;
		}

		$text             = $this->text_for( $product );
		$this->ordo_saved = array(
			'as'    => array_key_exists( 'ftc_show_sale_label_as', $smof_data ) ? $smof_data['ftc_show_sale_label_as'] : null,
			'label' => array_key_exists( 'ftc_product_sale_label_text', $smof_data ) ? $smof_data['ftc_product_sale_label_text'] : null,
			'off'   => null === $text,
		);

		if ( null === $text ) {
			add_filter( 'woocommerce_product_is_on_sale', '__return_false', PHP_INT_MAX );
			return;
		}

		$smof_data['ftc_show_sale_label_as']      = 'text';
		$smof_data['ftc_product_sale_label_text'] = $text;
	}

	public function ordo_after() {
		global $smof_data;

		if ( null === $this->ordo_saved ) {
			return;
		}

		$saved            = $this->ordo_saved;
		$this->ordo_saved = null;
		if ( $saved['off'] ) {
			remove_filter( 'woocommerce_product_is_on_sale', '__return_false', PHP_INT_MAX );
			return;
		}

		if ( is_array( $smof_data ) ) {
			foreach ( array( 'as' => 'ftc_show_sale_label_as', 'label' => 'ftc_product_sale_label_text' ) as $k => $key ) {
				if ( null === $saved[ $k ] ) {
					unset( $smof_data[ $key ] );
				} else {
					$smof_data[ $key ] = $saved[ $k ];
				}
			}
		}
	}

	public function own_theme_css() {
		if ( is_admin() || 'hide' !== self::mode() || 'own' !== self::theme_mode() ) {
			return;
		}

		$template = get_template();
		$selector = isset( self::OWN_THEME_SELECTORS[ $template ] ) ? self::OWN_THEME_SELECTORS[ $template ] : '.woocommerce .onsale, .woocommerce-page .onsale';
		wp_add_inline_style( 'sidrena-cijena', $selector . '{display:none!important}' );
	}

	public static function replace_onsale( $html, $text ) {
		$html   = (string) $html;
		$offset = 0;
		$found  = false;
		while ( preg_match( '/<([a-z][a-z0-9]*)\b[^>]*\bclass\s*=\s*(["\'])(?:(?!\2).)*?(?<![\w-])onsale(?![\w-])(?:(?!\2).)*\2[^>]*>/is', $html, $m, PREG_OFFSET_CAPTURE, $offset ) ) {
			$start = $m[0][1];
			$open  = $m[0][0];
			$end   = self::closing_tag_end( $html, strtolower( $m[1][0] ), $start + strlen( $open ) );
			if ( null === $end ) {
				break;
			}

			$found   = true;
			$element = null === $text ? '' : $open . esc_html( $text ) . '</' . $m[1][0] . '>';
			$html    = substr( $html, 0, $start ) . $element . substr( $html, $end );
			$offset  = $start + strlen( $element );
		}

		if ( ! $found && '' !== trim( $html ) ) {
			return null === $text ? '' : '<span class="onsale">' . esc_html( $text ) . '</span>';
		}

		if ( null === $text && '' === trim( wp_strip_all_tags( $html ) ) && false === stripos( $html, '<img' ) && false === stripos( $html, '<svg' ) ) {
			return '';
		}

		return $html;
	}

	private function replace_grid_onsale( $html, $product ) {
		if ( ! is_string( $html ) || false === strpos( $html, self::GRID_ONSALE ) || ! $product instanceof WC_Product || ! $product->is_on_sale() ) {
			return $html;
		}

		$badge = self::find_element( $html, 'class', self::GRID_ONSALE );
		if ( null === $badge ) {
			return $html;
		}

		$text = $this->text_for( $product );
		if ( null === $text ) {
			return substr( $html, 0, $badge['start'] ) . substr( $html, $badge['end'] );
		}

		$inner = substr( $html, $badge['inner'], $badge['close'] - $badge['inner'] );
		$shown = self::find_element( $inner, 'aria-hidden', 'true' );
		$inner = null === $shown
			? esc_html( $text )
			: substr( $inner, 0, $shown['inner'] ) . esc_html( $text ) . substr( $inner, $shown['close'] );

		return substr( $html, 0, $badge['inner'] ) . $inner . substr( $html, $badge['close'] );
	}

	private static function find_element( $html, $attr, $value ) {
		if ( ! preg_match_all( '/<([a-z][a-z0-9-]*)((?:\s+[^\s"\'>\/=]+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?)*)\s*\/?>/i', $html, $tags, PREG_OFFSET_CAPTURE | PREG_SET_ORDER ) ) {
			return null;
		}

		foreach ( $tags as $t ) {
			$found = null;
			if ( ! preg_match_all( '/([^\s"\'>\/=]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+)))?/', $t[2][0], $attrs, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL ) ) {
				continue;
			}
			foreach ( $attrs as $a ) {
				if ( strtolower( $a[1] ) === $attr ) {
					$found = (string) ( $a[2] ?? $a[3] ?? $a[4] ?? '' );
					break;
				}
			}
			if ( null === $found ) {
				continue;
			}

			$match = 'class' === $attr
				? in_array( $value, preg_split( '/[\t\n\f\r ]+/', $found, -1, PREG_SPLIT_NO_EMPTY ), true )
				: strtolower( trim( $found ) ) === $value;
			if ( ! $match ) {
				continue;
			}

			$start = $t[0][1];
			$inner = $start + strlen( $t[0][0] );
			$end   = '/' === substr( $t[0][0], -2, 1 ) ? null : self::closing_tag_end( $html, strtolower( $t[1][0] ), $inner );
			if ( null === $end ) {
				return null;
			}

			return array(
				'start' => $start,
				'inner' => $inner,
				'close' => strrpos( substr( $html, 0, $end ), '</' ),
				'end'   => $end,
			);
		}

		return null;
	}

	private static function closing_tag_end( $html, $tag, $from ) {
		$depth = 1;
		if ( ! preg_match_all( '/<(\/?)' . preg_quote( $tag, '/' ) . '\b[^>]*>/i', $html, $all, PREG_OFFSET_CAPTURE | PREG_SET_ORDER, $from ) ) {
			return null;
		}

		foreach ( $all as $t ) {
			if ( '/' === $t[1][0] ) {
				$depth--;
			} elseif ( '/' !== substr( $t[0][0], -2, 1 ) ) {
				$depth++;
			}
			if ( 0 === $depth ) {
				return $t[0][1] + strlen( $t[0][0] );
			}
		}

		return null;
	}
}
