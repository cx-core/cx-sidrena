<?php

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-badge.php';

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
				'html'           => ( $auto && $product ) ? $this->get_html_for_product( $product ) : '',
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
		if ( ! CX_Sidrena_Settings::instance()->is_auto_display_enabled() ) {
			return $price_html;
		}

		if ( is_admin() && ! wp_doing_ajax() && ! $this->is_elementor_preview() ) {
			return $price_html;
		}

		if ( ! $product instanceof WC_Product ) {
			return $price_html;
		}

		if ( '' === $price_html ) {
			return $price_html;
		}

		if ( false !== strpos( $price_html, 'sidrena-cijena' ) ) {
			return $price_html;
		}

		$html = $this->get_html_for_product( $product );
		if ( '' === $html ) {
			return $price_html;
		}

		if ( $own_row ) {
			$html = CX_Sidrena_Compat::add_class( $html, self::OWN_ROW );
		}

		return CX_Sidrena_Compat::merge_price_html( $price_html, $html, false );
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
			'<p class="cx-sidrena-cjenik-link"><a href="%1$s">%2$s</a></p>',
			esc_url( CX_Sidrena_Feed_Files::instance()->get_cjenik_url() ),
			esc_html__( 'Price list', 'cx-sidrena' )
		);
	}

	private function cjenik_published() {
		$path = CX_Sidrena_Feed_Files::instance()->get_cjenik_html_path();
		if ( '' === $path || ! is_readable( $path ) ) {
			return false;
		}

		$fh = fopen( $path, 'rb' );
		if ( ! $fh ) {
			return false;
		}
		$first = (string) fgets( $fh, 128 );
		fclose( $fh );

		return (bool) preg_match( '/<!-- sidrena-count:([1-9]\d*) -->/', $first );
	}

	public function append_to_elementor_widget( $content, $widget ) {
		if ( ! is_object( $widget ) || ! method_exists( $widget, 'get_name' ) ) {
			return $content;
		}

		if ( 'woocommerce-product-price' !== $widget->get_name() ) {
			return $content;
		}

		if ( '' === $content || false !== strpos( $content, 'sidrena-cijena' ) ) {
			return $content;
		}

		$html = $this->get_html_for_context();
		if ( '' === $html ) {
			return $content;
		}

		return CX_Sidrena_Compat::merge_price_html( $content, $html );
	}

	public function add_variation_data( $data, $product, $variation ) {
		$html                         = $this->get_html_for_product( $variation );
		$data['sidrena_cijena_html'] = $html;

		if ( '' === $html ) {
			return $data;
		}

		$price_html = isset( $data['price_html'] ) ? (string) $data['price_html'] : '';
		if ( false !== strpos( $price_html, 'sidrena-cijena' ) ) {
			return $data;
		}

		if ( '' === trim( $price_html ) ) {
			$data['sidrena_cijena_inplace'] = true;
			return $data;
		}

		if ( false === strpos( $price_html, 'sidrena-cijena' ) ) {
			$price_html = CX_Sidrena_Compat::merge_price_html( $price_html, $html );
		}

		$data['price_html'] = $price_html;

		return $data;
	}

	public function append_to_price_block( $content, $block, $instance = null ) {
		if ( '' === $content || false !== strpos( $content, 'sidrena-cijena' ) ) {
			return $content;
		}

		$product = $this->product_from_block( $block, $instance );
		if ( ! $product ) {
			return $content;
		}

		return CX_Sidrena_Compat::merge_price_html( $content, $this->get_html_for_product( $product ) );
	}

	public function render_action( $product = null ) {
		echo wp_kses_post( $this->get_html_for_context( $product ) );
	}

	public function get_html_for_context( $product = null ) {
		if ( CX_Sidrena_Plugin::woocommerce_active() && $product instanceof WC_Product ) {
			return $this->get_html_for_product( $product );
		}

		if ( is_numeric( $product ) && $product ) {
			if ( CX_Sidrena_Plugin::woocommerce_active() ) {
				$resolved = wc_get_product( $product );
				if ( $resolved instanceof WC_Product && $this->explicit_product_allowed( $resolved ) ) {
					return $this->get_html_for_product( $resolved );
				}

				if ( $resolved instanceof WC_Product ) {
					return '';
				}
			}

			$row = CX_Sidrena_Catalog::instance()->get( $product );
			return ( $row && CX_Sidrena_Catalog::instance()->is_public_row( $row ) ) ? $this->get_html_for_catalog_row( $row ) : '';
		}

		$resolved = $this->current_product();
		return $resolved ? $this->get_html_for_product( $resolved ) : '';
	}

	private function current_product() {
		global $product;

		if ( $product instanceof WC_Product ) {
			return $product;
		}

		if ( function_exists( 'wc_get_product' ) ) {
			$resolved = wc_get_product( get_the_ID() );
			if ( $resolved instanceof WC_Product ) {
				return $resolved;
			}
		}

		return null;
	}

	private function is_elementor_preview() {
		if ( isset( $_GET['elementor-preview'] ) ) {
			return true;
		}

		return isset( $_GET['action'] ) && 'elementor' === $_GET['action'];
	}

	public function product_from_block( $block, $instance = null ) {
		$product_id = 0;

		if ( ! empty( $block['attrs']['productId'] ) ) {
			$product_id = absint( $block['attrs']['productId'] );
		}

		if ( ! $product_id && $instance instanceof WP_Block && ! empty( $instance->context['postId'] ) ) {
			$product_id = absint( $instance->context['postId'] );
		}

		if ( ! $product_id && ! empty( $block['context']['postId'] ) ) {
			$product_id = absint( $block['context']['postId'] );
		}

		if ( ! $product_id && ! $instance instanceof WP_Block ) {
			$product_id = get_the_ID();
		}

		$product = $product_id ? wc_get_product( $product_id ) : null;
		return $product instanceof WC_Product ? $product : null;
	}

	public function cjenik_shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'oznaka' => '',
			),
			$atts,
			'sidrena-cjenik'
		);

		$this->enqueue_cjenik_embed_style();
		self::enqueue_cjenik_search_script();
		self::enqueue_cjenik_fit_script();

		return CX_Sidrena_Export::instance()->get_cjenik_embed_html( (string) $atts['oznaka'] );
	}

	public function arhiva_shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'oznaka' => '',
			),
			$atts,
			'sidrena-arhiva'
		);

		$this->enqueue_archive_embed_style();
		CX_Sidrena_Page_Cache::shortcode_shown( false );

		return CX_Sidrena_Export::instance()->get_archive_embed_html( (string) $atts['oznaka'] );
	}

	private function content_has_cjenik_shortcode() {
		$post = get_post();
		if ( ! $post instanceof WP_Post ) {
			return false;
		}

		return has_shortcode( $post->post_content, 'sidrena-cjenik' ) || has_shortcode( $post->post_content, 'sidrena_cjenik' );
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

		if ( did_action( 'wp_head' ) && ! wp_style_is( $handle, 'done' ) ) {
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

		if ( did_action( 'wp_head' ) && ! wp_style_is( $handle, 'done' ) ) {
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

		$prikaz = $this->normalize_prikaz( isset( $atts['prikaz'] ) ? $atts['prikaz'] : '' );
		$raw_id = isset( $atts['id'] ) ? trim( (string) $atts['id'] ) : '';
		if ( preg_match( '/^d(\d+)$/i', $raw_id, $match ) ) {
			$row = CX_Sidrena_Catalog::instance()->get( $match[1] );
			if ( ! $row || ! CX_Sidrena_Catalog::instance()->is_public_row( $row ) ) {
				return '';
			}

			return '' !== $prikaz ? $this->catalog_plain_amount( $row, $prikaz ) : $this->get_html_for_catalog_row( $row );
		}

		$item_id = absint( $raw_id );

		if ( CX_Sidrena_Plugin::woocommerce_active() ) {
			if ( $item_id ) {
				$product = wc_get_product( $item_id );
			} else {
				$product = $this->current_product();
				if ( ! $product ) {
					$product = wc_get_product( get_the_ID() );
				}
			}

			if ( $product instanceof WC_Product ) {
				if ( $item_id && ! $this->explicit_product_allowed( $product ) ) {
					return '';
				}

				return '' !== $prikaz ? $this->product_plain_amount( $product, $prikaz ) : $this->get_html_for_product( $product );
			}
		}

		if ( ! $item_id ) {
			return '';
		}

		$row = CX_Sidrena_Catalog::instance()->get( $item_id );
		if ( ! $row || ! CX_Sidrena_Catalog::instance()->is_public_row( $row ) ) {
			return '';
		}

		return '' !== $prikaz ? $this->catalog_plain_amount( $row, $prikaz ) : $this->get_html_for_catalog_row( $row );
	}

	private function normalize_prikaz( $value ) {
		$value = sanitize_key( (string) $value );

		return in_array( $value, array( 'redovna', 'akcijska', 'sidrena' ), true ) ? $value : '';
	}

	private function catalog_plain_amount( $row, $prikaz ) {
		$keys = array(
			'redovna'  => 'cijena_redovna',
			'akcijska' => 'cijena_akcijska',
			'sidrena'  => 'sidrena_cijena',
		);
		$raw  = isset( $row[ $keys[ $prikaz ] ] ) ? trim( (string) $row[ $keys[ $prikaz ] ] ) : '';
		if ( '' === $raw ) {
			return '';
		}

		return esc_html( CX_Sidrena_Catalog::instance()->format_amount( $raw ) );
	}

	private function product_plain_amount( $product, $prikaz ) {
		if ( ! $product instanceof WC_Product || ! $this->viewer_may_see_product( $product ) || $product->is_type( 'grouped' ) ) {
			return '';
		}

		if ( $product->is_type( 'variable' ) ) {
			return $this->variable_plain_amount( $product, $prikaz );
		}

		$amount = $this->product_display_amount( $product, $prikaz );
		if ( null === $amount ) {
			return '';
		}

		return $this->format_plain_price( $amount );
	}

	private function variable_plain_amount( $product, $prikaz ) {
		$child_ids = method_exists( $product, 'get_visible_children' ) ? $product->get_visible_children() : $product->get_children();
		$amounts   = array();

		foreach ( $child_ids as $variation_id ) {
			$variation = wc_get_product( $variation_id );
			if ( ! $variation || ! $variation->is_purchasable() || ! $this->viewer_may_see_product( $variation ) ) {
				continue;
			}

			$display = $this->product_display_amount( $variation, $prikaz );
			if ( null === $display ) {
				continue;
			}

			$amounts[] = $display;
		}

		if ( empty( $amounts ) ) {
			return '';
		}

		$min  = min( $amounts );
		$text = $this->format_plain_price( $min );
		if ( $min === max( $amounts ) ) {
			return $text;
		}

		return sprintf(
			esc_html__( 'from %s', 'cx-sidrena' ),
			$text
		);
	}

	private function product_display_amount( $product, $prikaz ) {
		if ( 'sidrena' === $prikaz ) {
			$meta = CX_Sidrena_Product_Meta::instance();
			$raw  = $meta->get_price( $meta->display_id( $product->get_id() ) );
			if ( '' === $raw ) {
				return null;
			}

			return $meta->get_price_to_display( $product, $raw );
		}

		$raw = 'akcijska' === $prikaz ? (string) $product->get_sale_price() : (string) $product->get_regular_price();
		if ( '' === trim( $raw ) ) {
			return null;
		}

		if ( function_exists( 'wc_get_price_to_display' ) ) {
			return (float) wc_get_price_to_display(
				$product,
				array(
					'price' => (float) $raw,
				)
			);
		}

		return (float) $raw;
	}

	private function format_plain_price( $amount ) {
		if ( function_exists( 'wc_price' ) ) {
			$text = html_entity_decode( wp_strip_all_tags( wc_price( $amount ) ), ENT_QUOTES, 'UTF-8' );

			return esc_html( trim( $text ) );
		}

		return esc_html( CX_Sidrena_Catalog::instance()->format_amount( (string) $amount ) );
	}

	public function get_html_for_catalog_row( $row ) {
		if ( ! is_array( $row ) ) {
			return '';
		}

		if ( '' === (string) $row['sidrena_cijena'] ) {
			if ( 'usluga' === CX_Sidrena_Catalog::instance()->row_vrsta( $row ) ) {
				return '';
			}

			$price_html = $this->catalog_current_price_html( $row );

			return '' === $price_html ? '' : '<span class="sidrena-cijena-item">' . $price_html . '</span>';
		}

		$settings = CX_Sidrena_Settings::instance();
		$catalog  = CX_Sidrena_Catalog::instance();
		$line     = $this->render_line(
			$settings->label_for_catalog_row( $row ),
			esc_html( $catalog->format_amount( $row['sidrena_cijena'] ) ),
			$settings->is_tooltip_enabled() ? $settings->get_translated( 'tooltip' ) : '',
			true
		);

		$price_html = $this->catalog_current_price_html( $row );
		if ( '' === $price_html ) {
			return $line;
		}

		return '<span class="sidrena-cijena-item">' . $price_html . $line . '</span>';
	}

	private function catalog_current_price_html( $row ) {
		$catalog = CX_Sidrena_Catalog::instance();
		$regular = isset( $row['cijena_redovna'] ) ? (string) $row['cijena_redovna'] : '';
		$sale    = isset( $row['cijena_akcijska'] ) ? (string) $row['cijena_akcijska'] : '';

		if ( '' === $regular && '' === $sale ) {
			return '';
		}

		if ( '' !== $sale && $sale !== $regular ) {
			$html = '<span class="sidrena-cijena-item__price">';
			if ( '' !== $regular ) {
				$html .= '<del>' . esc_html( $catalog->format_amount( $regular ) ) . '</del> ';
			}
			$html .= '<ins>' . esc_html( $catalog->format_amount( $sale ) ) . '</ins>';
			$html .= '</span>';

			return $html;
		}

		$amount = '' !== $sale ? $sale : $regular;

		return '<span class="sidrena-cijena-item__price">' . esc_html( $catalog->format_amount( $amount ) ) . '</span>';
	}

	public function get_html_for_product( $product ) {
		if ( ! $product instanceof WC_Product || ! $this->viewer_may_see_product( $product ) ) {
			return '';
		}

		$settings = CX_Sidrena_Settings::instance();
		$meta     = CX_Sidrena_Product_Meta::instance();

		if ( $product->is_type( 'grouped' ) ) {
			return '';
		}

		if ( $product->is_type( 'variable' ) ) {
			return $this->get_html_for_variable( $product );
		}

		$stored_id = $meta->display_id( $product->get_id() );
		$price     = $meta->get_price( $stored_id );
		if ( '' === $price ) {
			return '';
		}

		return $this->render_line(
			$meta->get_display_prefix( $stored_id ),
			$meta->format_price_html( $product, $price ),
			$settings->is_tooltip_enabled() ? $settings->get_translated( 'tooltip' ) : '',
			true
		);
	}

	private function get_html_for_variable( $product ) {
		$settings  = CX_Sidrena_Settings::instance();
		$meta      = CX_Sidrena_Product_Meta::instance();
		$prices    = array();
		$prefixes  = array();
		$prefix    = $meta->get_display_prefix( $meta->display_id( $product->get_id() ) );
		$child_ids = method_exists( $product, 'get_visible_children' ) ? $product->get_visible_children() : $product->get_children();

		foreach ( $child_ids as $variation_id ) {
			$variation = wc_get_product( $variation_id );
			if ( ! $variation || ! $variation->is_purchasable() || ! $this->viewer_may_see_product( $variation ) ) {
				continue;
			}

			$stored_id = $meta->display_id( $variation_id );
			$value     = $meta->get_price( $stored_id );
			if ( '' === $value ) {
				continue;
			}

			$display = $meta->get_price_to_display( $variation, $value );
			if ( null === $display ) {
				continue;
			}

			$prices[]   = $display;
			$prefix     = $meta->get_display_prefix( $stored_id );
			$prefixes[] = $prefix;
		}

		if ( empty( $prices ) || count( array_unique( $prefixes ) ) > 1 ) {
			return '';
		}

		$min    = min( $prices );
		$max    = max( $prices );
		$amount = abs( (float) $min - (float) $max ) < 0.00001 ? wc_price( $min ) : wc_format_price_range( $min, $max );

		return $this->render_line(
			$prefix,
			$amount,
			$settings->is_tooltip_enabled() ? $settings->get_translated( 'tooltip' ) : '',
			true,
			true
		);
	}

	private function viewer_may_see_product( $product ) {
		$ids = array( (int) $product->get_id() );
		if ( $product->get_parent_id() ) {
			$ids[] = (int) $product->get_parent_id();
		}

		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! $post instanceof WP_Post ) {
				return false;
			}

			if ( 'publish' !== $post->post_status && ! current_user_can( 'edit_post', $id ) ) {
				return false;
			}

			if ( post_password_required( $post ) ) {
				return false;
			}
		}

		return true;
	}

	private function explicit_product_allowed( $product ) {
		if ( $this->is_queried_product( $product ) ) {
			return true;
		}

		$subject = $product;
		if ( $product->get_parent_id() ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( $parent instanceof WC_Product ) {
				$subject = $parent;
			}
		}

		return 'hidden' !== $subject->get_catalog_visibility();
	}

	private function is_queried_product( $product ) {
		$current_id = (int) get_queried_object_id();
		if ( $current_id < 1 ) {
			return false;
		}

		return $current_id === (int) $product->get_id() || $current_id === (int) $product->get_parent_id();
	}

	private function render_line( $prefix, $price, $tooltip, $price_is_html = false, $is_variable = false ) {
		$formatted = $price_is_html ? (string) $price : wc_price( $price );
		$classes   = 'sidrena-cijena';
		if ( $is_variable ) {
			$classes .= ' sidrena-cijena--variable';
		}

		$has_tooltip = '' !== trim( (string) $tooltip );
		if ( $has_tooltip ) {
			$classes .= ' sidrena-cijena--has-tooltip';
		}

		$separator = CX_Sidrena_Settings::instance()->preview_separator( false );

		$html  = '<span class="' . esc_attr( $classes ) . '"' . ( $has_tooltip ? ' tabindex="0" aria-label="' . esc_attr( $tooltip ) . '"' : '' ) . '>';
		$html .= '<span class="sidrena-cijena__text">';
		$html .= '<span class="sidrena-cijena__prefix">' . esc_html( $prefix ) . '</span>';
		$html .= '<span class="sidrena-cijena__sep">' . esc_html( $separator ) . '</span>';
		$html .= '<span class="sidrena-cijena__amount">' . wp_kses_post( $formatted ) . '</span>';
		$html .= '</span>';
		if ( $has_tooltip ) {
			$html .= '<span class="sidrena-cijena__tooltip">' . esc_html( $tooltip ) . '</span>';
		}

		return $html . '</span>';
	}
}
