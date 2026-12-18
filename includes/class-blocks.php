<?php

defined( 'ABSPATH' ) || exit;

final class CX_Sidrena_Blocks {

	const SCRIPT = 'cx-sidrena-blok';

	public static function register() {
		add_action( 'init', array( __CLASS__, 'register_blocks' ) );
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'editor_data' ) );
	}

	public static function register_blocks() {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}

		self::register_assets();
		register_block_type(
			CX_SIDRENA_PATH . 'blocks/cjenik',
			array(
				'title'           => __( 'Price list', 'cx-sidrena' ),
				'description'     => __( 'The table of the public price list, with search, as on the price list page.', 'cx-sidrena' ),
				'keywords'        => self::keywords(
					__( 'price list, cjenik, bazna cijena', 'cx-sidrena' )
				),
				'render_callback' => array( __CLASS__, 'render_cjenik' ),
			)
		);
		register_block_type(
			CX_SIDRENA_PATH . 'blocks/arhiva',
			array(
				'title'           => __( 'Price list archive', 'cx-sidrena' ),
				'description'     => __( 'The list of archived price lists, as on the archive page.', 'cx-sidrena' ),
				'keywords'        => self::keywords(
					__( 'archive, arhiva, cjenik', 'cx-sidrena' )
				),
				'render_callback' => array( __CLASS__, 'render_arhiva' ),
			)
		);
	}

	private static function register_assets() {
		if ( ! is_admin() ) {
			return;
		}
		wp_register_script(
			self::SCRIPT,
			CX_SIDRENA_URL . 'assets/js/blok.js',
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render', 'wp-i18n' ),
			CX_SIDRENA_VERSION,
			false
		);
		$sheets = array(
			'sidrena-cijena-cjenik-embed' => 'assets/css/cjenik-embed.css',
			'sidrena-cijena-arhiva-embed' => 'assets/css/archive-embed.css',
		);
		foreach ( $sheets as $handle => $file ) {
			if ( ! wp_style_is( $handle, 'registered' ) ) {
				wp_register_style( $handle, CX_SIDRENA_URL . $file, array(), CX_SIDRENA_VERSION );
			}
		}
	}

	public static function editor_data() {
		if ( ! wp_script_is( self::SCRIPT, 'registered' ) ) {
			return;
		}
		$json = wp_json_encode( self::data( get_post() ), JSON_HEX_TAG | JSON_HEX_AMP );
		if ( false === $json ) {
			return;
		}
		wp_add_inline_script( self::SCRIPT, 'window.cxSidrenaBlok = ' . $json . ';', 'before' );
	}

	public static function data( $post ) {
		$places = array();
		$codes  = array( '' );
		foreach ( CX_Sidrena_Poslovnice::instance()->all() as $row ) {
			$code     = (string) $row['oznaka'];
			$places[] = array(
				'oznaka' => $code,
				'naziv'  => '' !== (string) $row['naziv'] ? (string) $row['naziv'] : $code,
			);
			$codes[]  = $code;
		}
		if ( $post instanceof WP_Post ) {
			$codes = array_merge( $codes, self::written( parse_blocks( (string) $post->post_content ) ) );
		}

		$shop   = CX_Sidrena_Settings::instance();
		$oznake = array();
		$seen   = array();
		foreach ( $codes as $code ) {
			if ( isset( $seen[ 'k' . $code ] ) ) {
				continue;
			}
			$seen[ 'k' . $code ] = true;
			$kod                 = $shop->normalize_oznaka( $code );
			$place               = '' === $kod ? null : CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $kod );
			$oznake[]            = array(
				'oznaka' => $code,
				'kod'    => $kod,
				'mjesto' => '' === $kod ? '' : ( is_array( $place ) ? (string) $place['oznaka'] : null ),
				'cjenik' => self::cjenik_state( $code ),
				'arhiva' => self::arhiva_state( $code ),
			);
		}

		$data = array(
			'places' => $places,
			'oznake' => $oznake,
			'text'   => self::texts(),
		);
		if ( CX_Sidrena_Plugin::current_user_can_manage() ) {
			$data['status'] = CX_Sidrena_Admin_Status::url();
		}

		return $data;
	}

	public static function cjenik_state( $oznaka ) {
		if ( CX_Sidrena_Settings::instance()->is_b2b_only() ) {
			return 'b2b';
		}

		$place = CX_Sidrena_Feed_Routes::instance()->served_oznaka( CX_Sidrena_Settings::instance()->normalize_oznaka( $oznaka ) );
		if ( '' !== $place && ! is_array( CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $place ) ) ) {
			return 'removed';
		}
		if ( null !== CX_Sidrena_Feed_Files::instance()->read_cjenik_snapshot( $place ) ) {
			return 'ready';
		}
		if ( CX_Sidrena_Export::instance()->awaiting_bazna() || CX_Sidrena_Export::instance()->waiting_for_legal_id() ) {
			return 'unpublished';
		}

		return 'pending';
	}

	public static function arhiva_state( $oznaka ) {
		$html = CX_Sidrena_Export::instance()->get_archive_embed_html( $oznaka );
		if ( 0 === strpos( $html, '<ol' ) ) {
			return 'ready';
		}
		$kod = CX_Sidrena_Settings::instance()->normalize_oznaka( $oznaka );

		return '' !== $kod && ! is_array( CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $kod ) ) ? 'removed' : 'empty';
	}

	private static function written( $blocks ) {
		$out = array();
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$name = isset( $block['blockName'] ) ? $block['blockName'] : '';
			if ( ( 'cx-sidrena/cjenik' === $name || 'cx-sidrena/arhiva' === $name ) && isset( $block['attrs']['oznaka'] ) && is_string( $block['attrs']['oznaka'] ) ) {
				$out[] = $block['attrs']['oznaka'];
			}
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$out = array_merge( $out, self::written( $block['innerBlocks'] ) );
			}
		}

		return $out;
	}

	private static function texts() {
		return array(
			'b2b'          => __( 'This shop sells only to businesses and publishes no price list.', 'cx-sidrena' ),
			'b2bOwner'     => __( 'Visitors see nothing here.', 'cx-sidrena' ),
			'unpublished'  => CX_Sidrena_Export::not_published_message(),
			'statusOwner'  => __( 'Status shows what is missing.', 'cx-sidrena' ),
			'openStatus'   => __( 'Open Status', 'cx-sidrena' ),
			'pending'      => __( 'The price list is being prepared.', 'cx-sidrena' ),
			'pendingOwner' => __( 'It appears here after the next build.', 'cx-sidrena' ),
			'empty'        => __( 'There is nothing in this price list.', 'cx-sidrena' ),
			'removedOwner' => __( 'This place of sale has been removed. Choose another one in the block settings.', 'cx-sidrena' ),
			'archiveEmpty' => __( 'The archive has no price lists yet.', 'cx-sidrena' ),
			'archiveOwner' => __( 'Each published price list is added to it.', 'cx-sidrena' ),
			'field'        => __( 'Place of sale', 'cx-sidrena' ),
			'webshop'      => __( 'Webshop', 'cx-sidrena' ),
			'removed'      => __( 'Removed place of sale (%s)', 'cx-sidrena' ),
		);
	}

	public static function render_cjenik( $attributes ) {
		return CX_Sidrena_Frontend::instance()->cjenik_shortcode( array( 'oznaka' => self::oznaka( $attributes ) ) );
	}

	public static function render_arhiva( $attributes ) {
		return CX_Sidrena_Frontend::instance()->arhiva_shortcode( array( 'oznaka' => self::oznaka( $attributes ) ) );
	}

	private static function oznaka( $attributes ) {
		$value = is_array( $attributes ) && isset( $attributes['oznaka'] ) ? $attributes['oznaka'] : '';

		return is_scalar( $value ) ? (string) $value : '';
	}

	private static function keywords( $text ) {
		return array_values( array_filter( array_map( 'trim', explode( ',', $text ) ), 'strlen' ) );
	}
}
