<?php

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-badge.php';
require_once __DIR__ . '/class-preview.php';

class CX_Sidrena_Frontend {

	const OWN_ROW = 'cx-sidrena-own-row';

	private static $instance = null;

	private $text_vars_printed = false;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		CX_Sidrena_Preview::maybe_register();
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'sidrena_cijena', array( $this, 'render_action' ), 10, 1 );
		add_shortcode( 'sidrena-cijena', array( $this, 'shortcode' ) );
		add_shortcode( 'sidrena_cijena', array( $this, 'shortcode' ) );
		add_shortcode( 'sidrena-cjenik', array( $this, 'cjenik_shortcode' ) );
		add_shortcode( 'sidrena_cjenik', array( $this, 'cjenik_shortcode' ) );
		add_shortcode( 'sidrena-arhiva', array( $this, 'arhiva_shortcode' ) );
		add_shortcode( 'sidrena_arhiva', array( $this, 'arhiva_shortcode' ) );

		add_action( 'wp_footer', array( $this, 'render_cjenik_link' ) );
		add_action( 'wp_body_open', array( $this, 'print_text_vars' ), 1 );
		add_action( 'wp_footer', array( $this, 'print_text_vars' ), 1 );

		if ( ! CX_Sidrena_Plugin::woocommerce_active() ) {
			return;
		}

		add_filter( 'woocommerce_get_price_html', array( $this, 'price_block' ), 9999, 2 );
		CX_Sidrena_Badge::instance();
		add_filter( 'woocommerce_available_variation', array( $this, 'add_unit_data' ), 12, 3 );
		add_filter( 'woocommerce_available_variation', array( $this, 'add_n30_data' ), 11, 3 );

		if ( CX_Sidrena_Settings::instance()->is_auto_display_enabled() ) {
			add_filter( 'render_block_woocommerce/product-price', array( $this, 'append_to_price_block' ), 20, 3 );
			add_filter( 'elementor/widget/render_content', array( $this, 'append_to_elementor_widget' ), 20, 2 );
			add_filter( 'woocommerce_available_variation', array( $this, 'add_variation_data' ), 10, 3 );
		}
	}

	public function enqueue_assets() {
		if ( is_admin() ) {
			return;
		}

		wp_enqueue_style(
			'sidrena-cijena',
			CX_SIDRENA_URL . 'assets/css/frontend.css',
			array(),
			CX_SIDRENA_VERSION
		);

		$own = CX_Sidrena_Settings::instance()->line_color();
		if ( '' !== $own ) {
			wp_add_inline_style( 'sidrena-cijena', ':root{--cx-sidrena-own:' . $own . ';}' );
		}

		if ( $this->content_has_cjenik_shortcode() ) {
			$this->enqueue_cjenik_embed_style();
		}

		if ( ! CX_Sidrena_Plugin::woocommerce_active() ) {
			return;
		}

		$auto = CX_Sidrena_Settings::instance()->is_auto_display_enabled();

		wp_enqueue_script(
			'cx-sidrena-text-vars',
			CX_SIDRENA_URL . 'assets/js/text-vars.js',
			array(),
			CX_SIDRENA_VERSION,
			true
		);

		wp_enqueue_script(
			'sidrena-cijena',
			CX_SIDRENA_URL . 'assets/js/frontend.js',
			array( 'jquery', 'cx-sidrena-text-vars' ),
			CX_SIDRENA_VERSION,
			true
		);

		$product = is_singular( 'product' ) ? $this->current_product() : null;
		wp_localize_script(
			'sidrena-cijena',
			'sidrenaCijenaFront',
			array(
				'line'           => array( 'html' => ( $auto && $product ) ? $this->get_html_for_product( $product ) : '' ),
				'productId'      => $product ? $product->get_id() : 0,
				'selectors'      => CX_Sidrena_Compat::price_selectors(),
				'watchRoots'     => CX_Sidrena_Compat::watch_roots(),
				'hasLowestPrice' => CX_Sidrena_Compat::lowest_price_plugin_active(),
				'ownColor'       => $own,
			)
		);
	}

	public function print_text_vars() {
		if ( $this->text_vars_printed || is_admin() ) {
			return;
		}
		$this->text_vars_printed = true;

		$js = file_get_contents( CX_SIDRENA_PATH . 'assets/js/text-vars.js' );
		if ( false === $js ) {
			return;
		}

		wp_print_inline_script_tag( trim( (string) preg_replace( '#^/\*.*?\*/#s', '', $js ) ), array( 'id' => 'cx-sidrena-text-vars' ) );
	}

	public function append_to_price_html( $price_html, $product, $own_row = false ) {
		$shown = CX_Sidrena_Settings::instance()->is_auto_display_enabled()
			&& ( ! is_admin() || ( wp_doing_ajax() && ! doing_action( 'wp_ajax_inline-save' ) ) || $this->is_elementor_preview() )
			&& $product instanceof WC_Product
			&& '' !== $price_html
			&& false === strpos( $price_html, 'sidrena-cijena' );
		$line  = $shown ? $this->get_html_for_product( $product ) : '';
		if ( '' !== $line && $own_row ) {
			$line = CX_Sidrena_Compat::add_class( $line, self::OWN_ROW );
		}

		return '' === $line ? $price_html : CX_Sidrena_Compat::merge_price_html( $price_html, $line, false );
	}

	public function price_block( $html, $product ) {
		if ( ! $product instanceof WC_Product ) {
			return $html;
		}

		$own_row = CX_Sidrena_Compat::has_price_element( $html ) && ! CX_Sidrena_Compat::lowest_price_plugin_active();

		return $this->append_to_price_html( $this->lowest_part( $html, $product, $own_row ), $product, $own_row );
	}

	private function lowest_part( $html, $product, $own_row = false ) {
		return CX_Sidrena_Compat::merge_price_html( $this->sale_part( $html, $product, $own_row ), $this->unit_line( $product, $own_row ), false );
	}

	private function sale_part( $html, $product, $own_row = false ) {
		$state = $this->sale_state( $product );
		if ( null === $state || 'sale' !== $state['kind'] || ! self::lowest_line_on() || '' === $state['low'] ) {
			return $html;
		}

		return $html . $this->lowest_line( $product, $state, $own_row );
	}

	public static function lowest_line_on() {
		return function_exists( 'cx_sidrena_n30_display_enabled' ) && cx_sidrena_n30_display_enabled() && ! CX_Sidrena_Compat::lowest_price_plugin_active();
	}

	private function lowest_line( $product, $state, $own_row = false ) {
		$amount = wc_price( wc_get_price_to_display( $product, array( 'price' => $state['low'] ) ) );
		if ( abs( (float) $state['high'] - (float) $state['low'] ) > 0.0001 ) {
			$amount .= ' – ' . wc_price( wc_get_price_to_display( $product, array( 'price' => $state['high'] ) ) );
		}
		$text = sprintf(
			esc_html__( 'Lowest price in the 30 days before the discount: %s', 'cx-sidrena' ),
			$amount
		);

		return '<span class="bazna-najniza30' . ( $product->is_type( 'variable' ) ? ' bazna-najniza30--variable' : '' ) . ( $own_row ? ' ' . self::OWN_ROW : '' ) . '" style="display:block">'
			. $text . '</span>';
	}

	public function unit_line( $product, $own_row = false ) {
		if ( ! $product instanceof WC_Product || ! $this->unit_on_page( $product ) ) {
			return '';
		}

		$meta = CX_Sidrena_Product_Meta::instance();
		$unit = $meta->unit_price( $product );
		if ( null === $unit || ! $unit['page'] ) {
			return '';
		}

		return '<span class="cx-sidrena-jm' . ( $own_row ? ' ' . self::OWN_ROW : '' ) . '">'
			. '<span class="cx-sidrena-sr">' . esc_html__( 'Unit price:', 'cx-sidrena' ) . ' </span>'
			. $meta->unit_price_html( $unit ) . '</span>';
	}

	private function unit_on_page( $product ) {
		if ( $product->is_type( 'variation' ) && wp_doing_ajax() && isset( $_GET['wc-ajax'] ) && 'get_variation' === $_GET['wc-ajax'] ) {
			return true;
		}

		return is_singular( 'product' ) && $this->is_queried_product( $product );
	}

	public function add_unit_data( $data, $product, $variation ) {
		$data['cx_jm_html'] = $variation instanceof WC_Product ? $this->unit_line( $variation ) : '';

		return $data;
	}

	public function add_n30_data( $data, $product, $variation ) {
		$data['cx_n30_html'] = $variation instanceof WC_Product ? $this->sale_part( '', $variation ) : '';

		return $data;
	}

	public function sale_state( $product ) {
		if ( ! $product instanceof WC_Product || ! function_exists( 'cx_sidrena_n30_prior' ) || ! $product->is_on_sale() ) {
			return null;
		}

		if ( CX_Sidrena_Compat::lowest_price_plugin_active() ) {
			return null;
		}

		if ( $product->is_type( 'grouped' ) ) {
			return self::lowest_line_on() ? self::range_state() : null;
		}

		if ( '' === (string) $product->get_price() ) {
			return null;
		}

		if ( $product->is_type( 'variable' ) ) {
			return $this->variable_sale_state( $product );
		}

		$low = (string) cx_sidrena_n30_prior( $product );

		return array(
			'kind'    => 'sale',
			'regular' => (string) $product->get_regular_price(),
			'sale'    => (string) $product->get_sale_price(),
			'low'     => $low,
			'high'    => $low,
		);
	}

	private static function range_state() {
		return array( 'kind' => 'range', 'regular' => '', 'sale' => '', 'low' => '', 'high' => '' );
	}

	private function variable_sale_state( $product ) {
		$lows = array();
		$one  = null;
		foreach ( $product->get_visible_children() as $variation_id ) {
			$variation = wc_get_product( $variation_id );
			if ( $variation && $variation->is_on_sale() && $variation->is_purchasable() ) {
				$lows[] = (string) cx_sidrena_n30_prior( $variation );
				$one    = array( (string) $variation->get_regular_price(), (string) $variation->get_sale_price() );
			}
		}

		if ( ! $lows ) {
			return null;
		}

		$prices = $product->get_variation_prices( true );
		$single = $prices['price'] && min( $prices['price'] ) === max( $prices['price'] ) && min( $prices['regular_price'] ) === max( $prices['regular_price'] );
		if ( ! $single ) {
			return self::lowest_line_on() ? self::range_state() : null;
		}

		$low  = $lows[0];
		$high = $lows[0];
		foreach ( $lows as $l ) {
			if ( (float) $l < (float) $low ) {
				$low = $l;
			}
			if ( (float) $l > (float) $high ) {
				$high = $l;
			}
		}

		return array(
			'kind'    => 'sale',
			'regular' => $one[0],
			'sale'    => $one[1],
			'low'     => $low,
			'high'    => $high,
		);
	}

	public function badge_allowed( $product ) {
		$state = $this->sale_state( $product );

		return null === $state || 'sale' === $state['kind'];
	}

	public function render_cjenik_link() {
		if ( is_admin() || 'no' === CX_Sidrena_Settings::instance()->get( 'cjenik_link' ) || ! class_exists( 'CX_Sidrena_Feed_Files' ) ) {
			return;
		}

		if ( function_exists( 'is_embed' ) && is_embed() ) {
			return;
		}

		if ( ! $this->cjenik_published() ) {
			return;
		}

		printf(
			'<p class="%1$s"><a href="%2$s">%3$s</a></p>',
			esc_attr( $this->cjenik_link_on_flatsome_footer() ? 'cx-sidrena-cjenik-link cx-sidrena-cjenik-link--on-footer' : 'cx-sidrena-cjenik-link' ),
			esc_url( CX_Sidrena_Feed_Files::instance()->get_cjenik_url() ),
			esc_html__( 'Price list', 'cx-sidrena' )
		);
	}

	private function cjenik_link_on_flatsome_footer() {
		return 'flatsome' === get_template() && '' === (string) get_theme_mod( 'body_bg', '' ) && '' === (string) get_theme_mod( 'body_bg_image', '' );
	}

	private function cjenik_published() {
		$snapshot = CX_Sidrena_Feed_Files::instance()->get_cjenik_html_path();
		if ( '' === $snapshot || ! is_readable( $snapshot ) ) {
			return false;
		}

		$fh = fopen( $snapshot, 'rb' );
		if ( ! $fh ) {
			return false;
		}
		$first = (string) fgets( $fh, 128 );
		fclose( $fh );

		return (bool) preg_match( '/<!-- sidrena-count:([1-9]\d*) -->/', $first );
	}

	public function append_to_elementor_widget( $content, $widget ) {
		$price_widget = is_object( $widget ) && method_exists( $widget, 'get_name' ) && 'woocommerce-product-price' === $widget->get_name();
		$line         = $price_widget && '' !== $content && false === strpos( $content, 'sidrena-cijena' ) ? $this->get_html_for_context() : '';

		return '' === $line ? $content : CX_Sidrena_Compat::merge_price_html( $content, $line );
	}

	public function add_variation_data( $data, $product, $variation ) {
		$size_line                   = $this->get_html_for_product( $variation );
		$data['sidrena_cijena_html'] = $size_line;
		$size_price                  = isset( $data['price_html'] ) && '' !== $size_line ? (string) $data['price_html'] : '';
		if ( '' === $size_line || false !== strpos( $size_price, 'sidrena-cijena' ) ) {
			return $data;
		}

		if ( '' === trim( $size_price ) ) {
			$data['sidrena_cijena_inplace'] = true;
		} else {
			$data['price_html'] = CX_Sidrena_Compat::merge_price_html( $size_price, $size_line );
		}

		return $data;
	}

	public function append_to_price_block( $content, $block, $instance = null ) {
		$for = '' === $content || false !== strpos( $content, 'sidrena-cijena' ) ? null : $this->product_from_block( $block, $instance );

		return $for ? CX_Sidrena_Compat::merge_price_html( $content, $this->get_html_for_product( $for ) ) : $content;
	}

	public function render_action( $product = null ) {
		$line = $this->get_html_for_context( $product );
		echo wp_kses_post( $line );
	}

	public function get_html_for_context( $product = null ) {
		$is_product = CX_Sidrena_Plugin::woocommerce_active() && $product instanceof WC_Product;
		if ( ! $is_product && is_numeric( $product ) && $product ) {
			$named = CX_Sidrena_Plugin::woocommerce_active() ? wc_get_product( $product ) : false;
			if ( $named instanceof WC_Product ) {
				return $this->explicit_product_allowed( $named ) ? $this->get_html_for_product( $named ) : '';
			}

			$manual = CX_Sidrena_Catalog::instance()->get( $product );
			return $manual && CX_Sidrena_Catalog::instance()->is_public_row( $manual ) ? $this->get_html_for_catalog_row( $manual ) : '';
		}

		$shown = $is_product ? $product : $this->current_product();

		return $shown ? $this->get_html_for_product( $shown ) : '';
	}

	private function current_product() {
		global $product;

		$found = $product instanceof WC_Product ? $product : null;
		if ( null === $found && function_exists( 'wc_get_product' ) ) {
			$found = wc_get_product( get_the_ID() );
		}

		return $found instanceof WC_Product ? $found : null;
	}

	private function is_elementor_preview() {
		return isset( $_GET['elementor-preview'] ) || ( isset( $_GET['action'] ) && 'elementor' === $_GET['action'] );
	}

	public function product_from_block( $block, $instance = null ) {
		$has_instance = $instance instanceof WP_Block;
		$named_ids    = array(
			isset( $block['attrs']['productId'] ) ? $block['attrs']['productId'] : 0,
			$has_instance && isset( $instance->context['postId'] ) ? $instance->context['postId'] : 0,
			isset( $block['context']['postId'] ) ? $block['context']['postId'] : 0,
		);

		$id = 0;
		foreach ( $named_ids as $named ) {
			if ( ! $id && ! empty( $named ) ) {
				$id = absint( $named );
			}
		}
		if ( ! $id && ! $has_instance ) {
			$id = get_the_ID();
		}

		$found = $id ? wc_get_product( $id ) : null;
		return $found instanceof WC_Product ? $found : null;
	}

	public function cjenik_shortcode( $atts ) {
		$args = shortcode_atts(
			array(
				'oznaka' => '',
			),
			$atts,
			'sidrena-cjenik'
		);

		$this->enqueue_cjenik_embed_style();
		self::enqueue_cjenik_search_script();
		self::enqueue_cjenik_fit_script();

		return self::keep_text( CX_Sidrena_Export::instance()->get_cjenik_embed_html( (string) $args['oznaka'] ) );
	}

	public static function keep_text( $html ) {
		if ( '' === $html || ! function_exists( 'wp_html_split' ) ) {
			return $html;
		}

		$pieces = wp_html_split( $html );
		$raw   = false;
		foreach ( $pieces as $i => $piece ) {
			if ( '' === $piece ) {
				continue;
			}

			if ( '<' === $piece[0] ) {
				if ( preg_match( '#^<(/?)(script|style)\b#i', $piece, $m ) ) {
					$raw = '' === $m[1];
				}
				continue;
			}

			if ( ! $raw ) {
				$pieces[ $i ] = self::untexturize( $piece );
			}
		}

		return implode( '', $pieces );
	}

	private static function untexturize( $text ) {
		$text = str_replace( array( '-', '`', "'", '"', ' (tm)' ), array( '&#45;', '&#96;', '&#039;', '&quot;', ' &#40;tm)' ), $text );
		$text = (string) preg_replace( '/(?<=\d)x(?=\d)/', '&#120;', $text );

		return (string) preg_replace_callback(
			'/\.{3,}/',
			function ( $m ) {
				return str_repeat( '&#46;', strlen( $m[0] ) );
			},
			$text
		);
	}

	public function arhiva_shortcode( $atts ) {
		$place = shortcode_atts( array( 'oznaka' => '' ), $atts, 'sidrena-arhiva' )['oznaka'];
		$this->enqueue_archive_embed_style();
		CX_Sidrena_Page_Cache::shortcode_shown( false );

		return CX_Sidrena_Export::instance()->get_archive_embed_html( (string) $place );
	}

	private function content_has_cjenik_shortcode() {
		$post = get_post();
		if ( $post instanceof WP_Post ) {
			foreach ( array( 'sidrena-cjenik', 'sidrena_cjenik' ) as $tag ) {
				if ( has_shortcode( $post->post_content, $tag ) ) {
					return true;
				}
			}
			if ( has_block( 'cx-sidrena/cjenik', $post ) ) {
				return true;
			}
		}

		return false;
	}

	private function enqueue_cjenik_embed_style() {
		$handle = 'sidrena-cijena-cjenik-embed';
		if ( ! wp_style_is( $handle, 'registered' ) ) {
			wp_register_style(
				$handle,
				CX_SIDRENA_URL . 'assets/css/cjenik-embed.css',
				array(),
				CX_SIDRENA_VERSION
			);
		}
		wp_enqueue_style( $handle );

		$late = did_action( 'wp_head' ) && ! wp_style_is( $handle, 'done' );
		if ( $late ) {
			wp_print_styles( $handle );
		}
	}

	public static function enqueue_cjenik_search_script() {
		$handle = 'sidrena-cijena-cjenik-search';
		if ( ! wp_script_is( $handle, 'registered' ) ) {
			wp_register_script( $handle, CX_SIDRENA_URL . 'assets/js/cjenik-search.js', array(), CX_SIDRENA_VERSION, true );
		}

		wp_enqueue_script( $handle );
	}

	public static function print_cjenik_search_script() {
		self::enqueue_cjenik_search_script();
		wp_print_scripts( 'sidrena-cijena-cjenik-search' );
	}

	public static function enqueue_cjenik_fit_script() {
		$handle = 'sidrena-cijena-cjenik-fit';
		if ( ! wp_script_is( $handle, 'registered' ) ) {
			wp_register_script( $handle, CX_SIDRENA_URL . 'assets/js/cjenik-fit.js', array(), CX_SIDRENA_VERSION, true );
		}

		wp_enqueue_script( $handle );
	}

	public static function print_cjenik_fit_script() {
		self::enqueue_cjenik_fit_script();
		wp_print_scripts( 'sidrena-cijena-cjenik-fit' );
	}

	private function enqueue_archive_embed_style() {
		$handle = 'sidrena-cijena-arhiva-embed';
		if ( ! wp_style_is( $handle, 'registered' ) ) {
			wp_register_style(
				$handle,
				CX_SIDRENA_URL . 'assets/css/archive-embed.css',
				array(),
				CX_SIDRENA_VERSION
			);
		}
		wp_enqueue_style( $handle );

		$late = did_action( 'wp_head' ) && ! wp_style_is( $handle, 'done' );
		if ( $late ) {
			wp_print_styles( $handle );
		}
	}

	public function shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'id'     => 0,
				'prikaz' => '',
			),
			$atts,
			'sidrena-cijena'
		);

		$asked = isset( $atts['prikaz'] ) ? $atts['prikaz'] : '';
		$show  = $this->normalize_prikaz( $asked );
		$named = '';
		if ( isset( $atts['id'] ) ) {
			$named = trim( (string) $atts['id'] );
		}

		if ( 1 === preg_match( '/^d(\d+)$/i', $named, $found ) ) {
			$row_id = $found[1];
		} else {
			$number = absint( $named );
			$item   = null;
			$shop   = CX_Sidrena_Plugin::woocommerce_active();
			if ( $shop && $number ) {
				$item = wc_get_product( $number );
			} elseif ( $shop ) {
				$item = $this->current_product();
				if ( ! $item ) {
					$item = wc_get_product( get_the_ID() );
				}
			}

			if ( $item instanceof WC_Product ) {
				if ( $number && ! $this->explicit_product_allowed( $item ) ) {
					return '';
				}

				return '' === $show ? $this->get_html_for_product( $item ) : $this->product_plain_amount( $item, $show );
			}

			if ( ! $number ) {
				return '';
			}

			$row_id = $number;
		}

		$entry = CX_Sidrena_Catalog::instance()->get( $row_id );
		if ( ! $entry || ! CX_Sidrena_Catalog::instance()->is_public_row( $entry ) ) {
			return '';
		}

		return '' === $show ? $this->get_html_for_catalog_row( $entry ) : $this->catalog_plain_amount( $entry, $show );
	}

	private function normalize_prikaz( $asked ) {
		$key     = sanitize_key( (string) $asked );
		$allowed = array(
			'redovna'  => true,
			'akcijska' => true,
			'sidrena'  => true,
		);

		return is_string( $key ) && isset( $allowed[ $key ] ) ? $key : '';
	}

	private function catalog_plain_amount( $item, $which ) {
		if ( 'sidrena' === $which ) {
			$field = 'sidrena_cijena';
		} elseif ( 'akcijska' === $which ) {
			$field = 'cijena_akcijska';
		} else {
			$field = 'cijena_redovna';
		}

		if ( ! isset( $item[ $field ] ) ) {
			return '';
		}

		$entered = trim( (string) $item[ $field ] );

		return '' === $entered ? '' : esc_html( CX_Sidrena_Catalog::instance()->format_amount( $entered ) );
	}

	private function product_plain_amount( $item, $which ) {
		$shown = $item instanceof WC_Product && $this->viewer_may_see_product( $item ) && ! $item->is_type( 'grouped' );
		if ( ! $shown ) {
			return '';
		}

		if ( ! $item->is_type( 'variable' ) ) {
			$amount = $this->product_display_amount( $item, $which );

			return null === $amount ? '' : $this->format_plain_price( $amount );
		}

		return $this->variable_plain_amount( $item, $which );
	}

	private function variable_plain_amount( $parent, $which ) {
		$sizes = method_exists( $parent, 'get_visible_children' ) ? $parent->get_visible_children() : $parent->get_children();
		$low   = null;
		$high  = null;
		foreach ( $sizes as $size_id ) {
			$size   = wc_get_product( $size_id );
			$usable = $size && $size->is_purchasable() && $this->viewer_may_see_product( $size );
			$amount = $usable ? $this->product_display_amount( $size, $which ) : null;
			if ( ! isset( $amount ) ) {
				continue;
			}

			if ( null === $low || $amount < $low ) {
				$low = $amount;
			}
			if ( null === $high || $amount > $high ) {
				$high = $amount;
			}
		}

		if ( null === $low ) {
			return '';
		}

		$text = $this->format_plain_price( $low );
		if ( $low === $high ) {
			return $text;
		}

		return sprintf(
			esc_html__( 'from %s', 'cx-sidrena' ),
			$text
		);
	}

	private function product_display_amount( $item, $which ) {
		if ( 'sidrena' !== $which ) {
			$entered = (string) ( 'akcijska' === $which ? $item->get_sale_price() : $item->get_regular_price() );
			if ( '' === trim( $entered ) ) {
				return null;
			}

			if ( ! function_exists( 'wc_get_price_to_display' ) ) {
				return (float) $entered;
			}

			return (float) wc_get_price_to_display( $item, array( 'price' => (float) $entered ) );
		}

		$meta   = CX_Sidrena_Product_Meta::instance();
		$stored = $meta->get_price( $meta->display_id( $item->get_id() ) );

		return '' === $stored ? null : $meta->get_price_to_display( $item, $stored );
	}

	private function format_plain_price( $value ) {
		if ( ! function_exists( 'wc_price' ) ) {
			$text = CX_Sidrena_Catalog::instance()->format_amount( (string) $value );

			return esc_html( $text );
		}

		$plain = wp_strip_all_tags( wc_price( $value ) );

		return esc_html( trim( html_entity_decode( $plain, ENT_QUOTES, 'UTF-8' ) ) );
	}

	public function get_html_for_catalog_row( $row ) {
		if ( ! is_array( $row ) ) {
			return '';
		}

		$line = '';
		if ( '' !== (string) $row['sidrena_cijena'] ) {
			$settings = CX_Sidrena_Settings::instance();
			$catalog  = CX_Sidrena_Catalog::instance();
			$label    = $settings->label_for_catalog_row( $row );
			$amount   = esc_html( $catalog->format_amount( $row['sidrena_cijena'] ) );
			$tip      = $settings->is_tooltip_enabled() ? $settings->get_translated( 'tooltip' ) : '';
			$line     = $this->render_line( $label, $amount, $tip, true );
		} elseif ( 'usluga' === CX_Sidrena_Catalog::instance()->row_vrsta( $row ) ) {
			return '';
		}

		$current = $this->catalog_current_price_html( $row );
		if ( '' === $current ) {
			return $line;
		}

		return '<span class="sidrena-cijena-item">' . $current . $line . '</span>';
	}

	private function catalog_current_price_html( $item ) {
		$regular = (string) ( isset( $item['cijena_redovna'] ) ? $item['cijena_redovna'] : '' );
		$sale    = (string) ( isset( $item['cijena_akcijska'] ) ? $item['cijena_akcijska'] : '' );
		$catalog = CX_Sidrena_Catalog::instance();

		if ( '' === $sale || $sale === $regular ) {
			$one = '' === $sale ? $regular : $sale;

			return '' === $one ? '' : '<span class="sidrena-cijena-item__price">' . esc_html( $catalog->format_amount( $one ) ) . '</span>';
		}

		$struck = '' === $regular ? '' : '<del>' . esc_html( $catalog->format_amount( $regular ) ) . '</del> ';

		return '<span class="sidrena-cijena-item__price">' . $struck . '<ins>' . esc_html( $catalog->format_amount( $sale ) ) . '</ins></span>';
	}

	public function get_html_for_product( $product ) {
		$visible = $product instanceof WC_Product && $this->viewer_may_see_product( $product );
		if ( ! $visible ) {
			return '';
		}

		$settings = CX_Sidrena_Settings::instance();
		$meta     = CX_Sidrena_Product_Meta::instance();
		if ( $product->is_type( 'grouped' ) ) {
			return '';
		}

		if ( $product->is_type( 'variable' ) ) {
			$line = $this->get_html_for_variable( $product );
		} else {
			$from  = $meta->display_id( $product->get_id() );
			$bazna = $meta->get_price( $from );
			$line  = '';
			if ( '' !== $bazna ) {
				$label   = $meta->get_display_prefix( $from );
				$amount  = $meta->format_price_html( $product, $bazna );
				$tooltip = $settings->is_tooltip_enabled() ? $settings->get_translated( 'tooltip' ) : '';
				$line    = $this->render_line( $label, $amount, $tooltip, true );
			}
		}

		return $line;
	}

	private function get_html_for_variable( $parent ) {
		$settings = CX_Sidrena_Settings::instance();
		$meta     = CX_Sidrena_Product_Meta::instance();
		$sizes    = method_exists( $parent, 'get_visible_children' ) ? $parent->get_visible_children() : $parent->get_children();
		$shown    = array();
		foreach ( $sizes as $size_id ) {
			$size = wc_get_product( $size_id );
			if ( ! $size || ! $size->is_purchasable() || ! $this->viewer_may_see_product( $size ) ) {
				continue;
			}

			$from   = $meta->display_id( $size_id );
			$bazna  = $meta->get_price( $from );
			$amount = '' === $bazna ? null : $meta->get_price_to_display( $size, $bazna );
			if ( null !== $amount ) {
				$shown[] = array(
					'amount' => $amount,
					'label'  => $meta->get_display_prefix( $from ),
				);
			}
		}

		$labels = array_unique( array_column( $shown, 'label' ) );
		if ( 1 !== count( $labels ) ) {
			return '';
		}

		$amounts = array_column( $shown, 'amount' );
		$low     = min( $amounts );
		$high    = max( $amounts );
		$range   = abs( (float) $low - (float) $high ) < 0.00001 ? wc_price( $low ) : wc_format_price_range( $low, $high );
		$tooltip = $settings->is_tooltip_enabled() ? $settings->get_translated( 'tooltip' ) : '';

		return $this->render_line( reset( $labels ), $range, $tooltip, true, true );
	}

	private function viewer_may_see_product( $item ) {
		$post_ids = array( (int) $item->get_id() );
		if ( $item->get_parent_id() ) {
			$post_ids[] = (int) $item->get_parent_id();
		}

		foreach ( $post_ids as $post_id ) {
			$post = get_post( $post_id );
			$open = $post instanceof WP_Post
				&& ( 'publish' === $post->post_status || current_user_can( 'edit_post', $post_id ) )
				&& ! post_password_required( $post );
			if ( ! $open ) {
				return false;
			}
		}

		return true;
	}

	private function explicit_product_allowed( $item ) {
		if ( $this->is_queried_product( $item ) ) {
			return true;
		}

		$parent = $item->get_parent_id() ? wc_get_product( $item->get_parent_id() ) : null;
		$listed = $parent instanceof WC_Product ? $parent : $item;

		return 'hidden' !== $listed->get_catalog_visibility();
	}

	private function is_queried_product( $item ) {
		$page = (int) get_queried_object_id();

		return $page > 0 && ( (int) $item->get_id() === $page || (int) $item->get_parent_id() === $page );
	}

	private function render_line( $label, $amount, $tooltip, $amount_is_html = false, $is_variable = false ) {
		$amount_html = $amount_is_html ? (string) $amount : wc_price( $amount );
		$has_tip     = '' !== trim( (string) $tooltip );
		$class       = 'sidrena-cijena' . ( $is_variable ? ' sidrena-cijena--variable' : '' ) . ( $has_tip ? ' sidrena-cijena--has-tooltip' : '' );

		return '<span class="' . esc_attr( $class ) . '"' . ( $has_tip ? ' tabindex="0" aria-label="' . esc_attr( $tooltip ) . '"' : '' ) . '>'
			. '<span class="sidrena-cijena__text">'
			. '<span class="sidrena-cijena__prefix">' . esc_html( $label ) . '</span>'
			. '<span class="sidrena-cijena__sep">' . esc_html( CX_Sidrena_Settings::instance()->preview_separator( false ) ) . '</span>'
			. '<span class="sidrena-cijena__amount">' . wp_kses_post( $amount_html ) . '</span>'
			. '</span>'
			. ( $has_tip ? '<span class="sidrena-cijena__tooltip">' . esc_html( $tooltip ) . '</span>' : '' )
			. '</span>';
	}
}
