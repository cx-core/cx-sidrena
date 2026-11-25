<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Settings {

	const OPTION_KEY       = 'cx_sidrena_settings';
	const DEFAULT_PREFIX   = 'Bazna cijena';
	const LABEL_PREFIX     = 'Bazna cijena na';
	const GENERIC_PREFIX   = 'Cijena';
	const PREVIOUS_TOOLTIP = 'Sidrena (bazna) cijena je redovna maloprodajna cijena koja je za ovaj proizvod vrijedila na navedeni referentni datum. Služi potrošaču za usporedbu s aktualnom cijenom, sukladno odlukama Vlade RH i Zakonu o zaštiti potrošača. Nije akcijska cijena niti najniža cijena u zadnjih 30 dana.';
	const DEFAULT_TOOLTIP  = 'Bazna cijena je maloprodajna cijena koja je za ovaj proizvod vrijedila na navedeni dan. Ističe se uz aktualnu cijenu radi usporedbe. Nije akcijska cijena niti najniža cijena u zadnjih 30 dana.';
	const PREFIX_CHOICE_OPTION   = 'cx_sidrena_prefix_choice';
	const FOLLOWUP_NOTICE_OPTION = 'cx_sidrena_followup_13_11';

	const KEEP_DAYS_DEFAULT = 1461;

	const KEEP_DAYS_MIN = 30;

	private static $instance = null;

	private $settings = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public static function defaults() {
		return array(
			'prefix'          => self::LABEL_PREFIX,
			'tooltip'         => self::DEFAULT_TOOLTIP,
			'enable_tooltip'  => 'no',
			'auto_display'    => 'yes',
			'auto_fill'       => 'yes',
			'default_date'    => '10.09.2026.',
			'date_style'      => 'plain',
			'enable_cjm'      => 'no',
			'daily_xml'       => 'yes',
			'export_format'   => 'xml',
			'file_oblik'      => 'webshop',
			'file_adresa'     => '',
			'file_oznaka'     => '001',
			'file_pohrana'    => 1,
			'file_oib'        => '',
			'brand_taxonomy'  => '',
			'brand_manual'    => '',
			'multi_poslovnica' => 'no',
			'public_cjenik'    => 'yes',
			'cjenik_link'      => 'yes',
			'discount_badge'   => '',
			'archive_keep_days' => self::KEEP_DAYS_DEFAULT,
			'i18n'            => array(
				'prefix'  => array(),
				'tooltip' => array(),
			),
			'line_color'      => '',
			'feed_dostupnost' => 'no',
			'isti_cjenik'     => 'no',
		);
	}

	public static function add_defaults() {
		if ( false === get_option( self::OPTION_KEY, false ) ) {
			add_option( self::OPTION_KEY, self::defaults() );
		}
	}

	public function get( $key, $default = null ) {
		$settings = $this->all();

		if ( array_key_exists( $key, $settings ) ) {
			return $settings[ $key ];
		}

		$defaults = self::defaults();

		if ( array_key_exists( $key, $defaults ) ) {
			return $defaults[ $key ];
		}

		return $default;
	}

	public function all() {
		if ( null !== $this->settings ) {
			return $this->settings;
		}

		$stored = get_option( self::OPTION_KEY, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$dirty  = false;

		if ( isset( $stored['prefix'] ) ) {
			$stripped = self::strip_date_from_prefix( (string) $stored['prefix'] );
			if ( $stripped !== $stored['prefix'] ) {
				$stored['prefix'] = '' !== $stripped ? $stripped : self::defaults()['prefix'];
				$dirty            = true;
			}
		}

		if ( isset( $stored['tooltip'] ) && self::PREVIOUS_TOOLTIP === $stored['tooltip'] ) {
			$stored['tooltip'] = self::DEFAULT_TOOLTIP;
			$dirty             = true;
		}

		if ( isset( $stored['i18n']['tooltip'] ) && is_array( $stored['i18n']['tooltip'] ) ) {
			foreach ( $stored['i18n']['tooltip'] as $lang => $value ) {
				if ( is_string( $value ) && self::PREVIOUS_TOOLTIP === $value ) {
					$stored['i18n']['tooltip'][ $lang ] = self::DEFAULT_TOOLTIP;
					$dirty                              = true;
				}
			}
		}

		if ( isset( $stored['date_style'] ) && 'na' === $stored['date_style'] ) {
			$stored['date_style'] = 'plain';
			$prefix               = isset( $stored['prefix'] ) ? trim( (string) $stored['prefix'] ) : '';
			if ( '' !== $prefix && ! preg_match( '/\bna$/iu', $prefix ) ) {
				$stored['prefix'] = $prefix . ' na';
			}
			$dirty = true;
		}

		if ( $dirty ) {
			update_option( self::OPTION_KEY, $stored );
		}

		$this->settings = wp_parse_args( $stored, self::defaults() );

		return $this->settings;
	}

	public function flush() {
		$this->settings = null;
	}

	public function save( $settings ) {
		$prev_oib = (string) $this->get( 'file_oib', '' );
		$settings = array_merge( $this->all(), is_array( $settings ) ? $settings : array() );
		$oib      = self::check_legal_id( isset( $settings['file_oib'] ) ? $settings['file_oib'] : '' );

		$clean = array(
			'prefix'         => isset( $settings['prefix'] ) ? self::strip_date_from_prefix( sanitize_text_field( $settings['prefix'] ) ) : self::defaults()['prefix'],
			'tooltip'        => isset( $settings['tooltip'] ) ? sanitize_textarea_field( $settings['tooltip'] ) : self::defaults()['tooltip'],
			'enable_tooltip' => ( isset( $settings['enable_tooltip'] ) && 'yes' === $settings['enable_tooltip'] ) ? 'yes' : 'no',
			'auto_display'   => ( isset( $settings['auto_display'] ) && 'yes' === $settings['auto_display'] ) ? 'yes' : 'no',
			'auto_fill'      => ( isset( $settings['auto_fill'] ) && 'yes' === $settings['auto_fill'] ) ? 'yes' : 'no',
			'default_date'   => isset( $settings['default_date'] ) ? sanitize_text_field( $settings['default_date'] ) : self::defaults()['default_date'],
			'date_style'     => $this->sanitize_date_style( isset( $settings['date_style'] ) ? $settings['date_style'] : self::defaults()['date_style'] ),
			'enable_cjm'     => ( isset( $settings['enable_cjm'] ) && 'yes' === $settings['enable_cjm'] ) ? 'yes' : 'no',
			'daily_xml'      => ( isset( $settings['daily_xml'] ) && 'yes' === $settings['daily_xml'] ) ? 'yes' : 'no',
			'export_format'  => $this->sanitize_format( isset( $settings['export_format'] ) ? $settings['export_format'] : 'xml' ),
			'file_oblik'     => $this->sanitize_file_part( isset( $settings['file_oblik'] ) ? $settings['file_oblik'] : 'webshop', 'webshop' ),
			'file_adresa'    => sanitize_text_field( isset( $settings['file_adresa'] ) ? $settings['file_adresa'] : '' ),
			'file_oznaka'      => $this->webshop_code( isset( $settings['file_oznaka'] ) ? $settings['file_oznaka'] : '001' ),
			'file_pohrana'     => $this->sanitize_pohrana( isset( $settings['file_pohrana'] ) ? $settings['file_pohrana'] : 1 ),
			'file_oib'         => self::LEGAL_ID_REFUSED === $oib['status'] ? $prev_oib : $oib['value'],
			'brand_taxonomy'   => $this->sanitize_brand_taxonomy( isset( $settings['brand_taxonomy'] ) ? $settings['brand_taxonomy'] : '' ),
			'brand_manual'     => sanitize_text_field( isset( $settings['brand_manual'] ) ? $settings['brand_manual'] : '' ),
			'multi_poslovnica' => ( isset( $settings['multi_poslovnica'] ) && 'yes' === $settings['multi_poslovnica'] ) ? 'yes' : 'no',
			'public_cjenik'    => 'yes',
			'cjenik_link'      => ( isset( $settings['cjenik_link'] ) && 'no' === $settings['cjenik_link'] ) ? 'no' : 'yes',
			'discount_badge'   => ( isset( $settings['discount_badge'] ) && in_array( $settings['discount_badge'], array( 'percent', 'akcija', 'hide' ), true ) ) ? $settings['discount_badge'] : '',
			'archive_keep_days' => $this->sanitize_keep_days( isset( $settings['archive_keep_days'] ) ? $settings['archive_keep_days'] : self::KEEP_DAYS_DEFAULT ),
			'i18n'           => $this->sanitize_i18n( isset( $settings['i18n'] ) ? $settings['i18n'] : array() ),
			'line_color'     => self::sanitize_line_color( isset( $settings['line_color'] ) ? $settings['line_color'] : '' ),
			'feed_dostupnost' => ( isset( $settings['feed_dostupnost'] ) && 'yes' === $settings['feed_dostupnost'] ) ? 'yes' : 'no',
			'isti_cjenik'     => ( isset( $settings['isti_cjenik'] ) && 'yes' === $settings['isti_cjenik'] ) ? 'yes' : 'no',
		);

		if ( '' === $clean['default_date'] ) {
			$clean['default_date'] = self::defaults()['default_date'];
		}

		update_option( self::OPTION_KEY, $clean );
		$this->settings = $clean;

		if ( class_exists( 'CX_Sidrena_I18n' ) ) {
			CX_Sidrena_I18n::instance()->register_strings();
		}
	}

	public function line_color() {
		return self::sanitize_line_color( $this->get( 'line_color', '' ) );
	}

	public static function sanitize_line_color( $value ) {
		$value = is_string( $value ) ? sanitize_hex_color( trim( $value ) ) : null;
		if ( ! is_string( $value ) || '' === $value ) {
			return '';
		}

		$value = strtolower( $value );
		if ( 4 === strlen( $value ) ) {
			$value = '#' . $value[1] . $value[1] . $value[2] . $value[2] . $value[3] . $value[3];
		}

		return $value;
	}

	public function get_translated( $key ) {
		if ( class_exists( 'CX_Sidrena_I18n' ) ) {
			return CX_Sidrena_I18n::instance()->get_front_string( $key );
		}

		return (string) $this->get( $key );
	}

	public function is_tooltip_enabled() {
		return 'yes' === $this->get( 'enable_tooltip' );
	}

	public function is_auto_display_enabled() {
		return 'yes' === $this->get( 'auto_display' );
	}

	public function is_auto_fill_enabled() {
		return 'yes' === $this->get( 'auto_fill' );
	}

	public function export_format() {
		return $this->sanitize_format( $this->get( 'export_format', 'xml' ) );
	}

	public function feed_has_dostupnost() {
		return 'yes' === $this->get( 'feed_dostupnost', 'no' );
	}

	public function is_b2b_only() {
		return 'yes' === $this->get( 'b2b_only', 'no' );
	}

	public function is_multi_poslovnica() {
		if ( ! class_exists( 'CX_Sidrena_Poslovnice' ) ) {
			return false;
		}

		return array() !== CX_Sidrena_Poslovnice::instance()->all();
	}

	public function is_isti_cjenik() {
		return 'yes' === $this->get( 'isti_cjenik', 'no' ) && $this->is_multi_poslovnica();
	}

	public static function isti_cjenik_refusal( $oznaka ) {
		$place = CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $oznaka );
		$naziv = is_array( $place ) && '' !== (string) $place['naziv'] ? (string) $place['naziv'] : (string) $oznaka;

		return sprintf( __( "Not saved: the same price list for all places of sale is turned on, so %s can't have items of its own. To give it its own prices, turn that off in Settings, under Places of sale.", 'cx-sidrena' ), $naziv );
	}

	public function is_public_cjenik_enabled() {
		return true;
	}

	public function is_cjm_enabled() {
		return 'yes' === $this->get( 'enable_cjm' );
	}

	public static function append_unit_suffix( $prefix, $suffix ) {
		$prefix = trim( (string) $prefix );
		$suffix = trim( (string) $suffix );
		if ( '' === $prefix || '' === $suffix ) {
			return $prefix;
		}

		if ( false !== stripos( $prefix, $suffix ) ) {
			return $prefix;
		}

		$paren = strpos( $prefix, ' (' );
		if ( false !== $paren ) {
			return trim( substr( $prefix, 0, $paren ) ) . ' ' . $suffix . substr( $prefix, $paren );
		}

		$colon = strpos( $prefix, ':' );
		if ( false !== $colon ) {
			return trim( substr( $prefix, 0, $colon ) ) . ' ' . $suffix . substr( $prefix, $colon );
		}

		return trim( $prefix . ' ' . $suffix );
	}

	public function label_for_catalog_row( $row ) {
		$prefix = $this->prefix_words();

		if ( $this->is_cjm_enabled() && is_array( $row ) && isset( $row['cjm'] ) && 'yes' === $row['cjm'] ) {
			$prefix = self::append_unit_suffix( $prefix, isset( $row['cjm_suffix'] ) ? (string) $row['cjm_suffix'] : '' );
		}

		$date = CX_Sidrena_Catalog::instance()->display_date( is_array( $row ) ? $row : array() );
		if ( '' === $date ) {
			return $prefix;
		}

		return $this->format_prefix_with_date( $prefix, $date );
	}

	const LEGAL_ID_OK = 'ok';

	const LEGAL_ID_WARN = 'warn';

	const LEGAL_ID_REFUSED = 'refused';

	public static function check_legal_id( $raw ) {
		$value = is_string( $raw ) || is_int( $raw ) ? self::clean_legal_id( (string) $raw ) : '';
		if ( '' === $value ) {
			return array( 'status' => self::LEGAL_ID_OK, 'value' => '', 'reason' => 'empty' );
		}
		if ( 1 !== preg_match( '/^\d+$/D', $value ) ) {
			return array( 'status' => self::LEGAL_ID_REFUSED, 'value' => '', 'reason' => 'digits' );
		}
		if ( 11 === strlen( $value ) ) {
			return self::oib_valid( $value )
				? array( 'status' => self::LEGAL_ID_OK, 'value' => $value, 'reason' => 'oib' )
				: array( 'status' => self::LEGAL_ID_REFUSED, 'value' => '', 'reason' => 'oib' );
		}
		if ( 8 === strlen( $value ) && self::mbo_valid( $value ) ) {
			return array( 'status' => self::LEGAL_ID_OK, 'value' => $value, 'reason' => 'mbo' );
		}

		return array( 'status' => self::LEGAL_ID_WARN, 'value' => $value, 'reason' => 'other' );
	}

	public static function clean_legal_id( $raw ) {
		$value = (string) preg_replace( '/[\s.\-]+/u', '', (string) $raw );

		return (string) preg_replace( '/^HR/i', '', $value );
	}

	public static function oib_valid( $oib ) {
		if ( 1 !== preg_match( '/^\d{11}$/D', (string) $oib ) ) {
			return false;
		}
		$a = 10;
		for ( $i = 0; $i < 10; $i++ ) {
			$a = ( $a + (int) $oib[ $i ] ) % 10;
			$a = ( 0 === $a ? 10 : $a ) * 2 % 11;
		}
		$k = 11 - $a;

		return ( 10 === $k ? 0 : $k ) === (int) $oib[10];
	}

	public static function mbo_valid( $mbo ) {
		if ( 1 !== preg_match( '/^\d{8}$/D', (string) $mbo ) ) {
			return false;
		}
		$sum = 0;
		for ( $i = 0; $i < 7; $i++ ) {
			$sum += (int) $mbo[ $i ] * ( 8 - $i );
		}
		$r = $sum % 11;

		return ( $r <= 1 ? 0 : 11 - $r ) === (int) $mbo[7];
	}

	public function legal_id() {
		$check = self::check_legal_id( $this->get( 'file_oib', '' ) );

		return self::LEGAL_ID_REFUSED === $check['status'] ? '' : $check['value'];
	}

	private function webshop_code( $value ) {
		$code = $this->normalize_oznaka( $value ) ?: '001';
		$old  = $this->normalize_oznaka( (string) $this->get( 'file_oznaka', '001' ) ) ?: '001';
		if ( strtoupper( $code ) === strtoupper( $old ) || ! class_exists( 'CX_Sidrena_Poslovnice' ) ) {
			return $code;
		}
		foreach ( CX_Sidrena_Poslovnice::instance()->all() as $row ) {
			if ( strtoupper( (string) $row['oznaka'] ) === strtoupper( $code ) ) {
				return $old;
			}
		}

		return $code;
	}

	public function normalize_oznaka( $value ) {
		$value = is_string( $value ) || is_numeric( $value ) ? (string) $value : '';
		$value = sanitize_text_field( $value );
		$value = preg_replace( '/[^A-Za-z0-9\-]/', '', $value );
		$value = is_string( $value ) ? trim( $value, '-' ) : '';

		return $value;
	}

	public function sanitize_file_part( $value, $fallback = '' ) {
		$value = is_string( $value ) || is_numeric( $value ) ? (string) $value : '';
		$value = sanitize_text_field( $value );
		$value = str_replace( array( '_', '/', '\\', ':', '?', '*', '"', '<', '>', '|' ), ' ', $value );
		$value = preg_replace( '/[^\p{L}\p{N} .\-]+/u', ' ', $value );
		$value = preg_replace( '/\s+/u', ' ', $value );
		$value = is_string( $value ) ? trim( $value ) : '';

		if ( '' === $value ) {
			return $fallback;
		}

		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $value, 0, 80, 'UTF-8' );
		}

		return substr( $value, 0, 80 );
	}

	public function brand_taxonomy_choices() {
		if ( ! class_exists( 'CX_Sidrena_Plugin' ) || ! CX_Sidrena_Plugin::woocommerce_active() ) {
			return array();
		}

		$skip  = array( 'product_type', 'product_visibility', 'product_shipping_class' );
		$taxes = get_object_taxonomies( 'product', 'objects' );
		$out   = array();

		if ( ! is_array( $taxes ) ) {
			return $out;
		}

		foreach ( $taxes as $tax ) {
			if ( ! $tax instanceof WP_Taxonomy || in_array( $tax->name, $skip, true ) ) {
				continue;
			}

			$label = isset( $tax->labels->singular_name ) ? (string) $tax->labels->singular_name : (string) $tax->label;
			$out[ $tax->name ] = $label . ' (' . $tax->name . ')';
		}

		asort( $out );

		return $out;
	}

	public function sanitize_brand_taxonomy( $value ) {
		$value = is_string( $value ) ? sanitize_key( $value ) : '';
		if ( '' === $value ) {
			return '';
		}

		$choices = $this->brand_taxonomy_choices();

		return isset( $choices[ $value ] ) ? $value : '';
	}

	public function manual_marka() {
		return trim( (string) $this->get( 'brand_manual', '' ) );
	}

	public function row_marka( $marka ) {
		$marka = trim( (string) $marka );

		return '' !== $marka ? $marka : $this->manual_marka();
	}

	public function product_marka( $product, $ours = null ) {
		$manual = $this->manual_marka();
		$tax    = (string) $this->get( 'brand_taxonomy', '' );

		if ( '' === $tax && '' === $manual ) {
			$tax = 'product_brand';
		}

		if ( ! $product instanceof WC_Product ) {
			return $manual;
		}
		if ( '' === $tax || ! taxonomy_exists( $tax ) ) {
			return $this->imported_marka( $product, $manual, $ours );
		}

		$ids = array( (int) $product->get_id() );
		if ( $product->is_type( 'variation' ) ) {
			$ids[] = (int) $product->get_parent_id();
		}

		foreach ( $ids as $id ) {
			if ( $id < 1 ) {
				continue;
			}

			$terms = wp_get_post_terms( $id, $tax, array( 'fields' => 'names' ) );
			if ( is_wp_error( $terms ) || empty( $terms ) ) {
				continue;
			}

			$names = array();
			foreach ( $terms as $term ) {
				$term = trim( (string) $term );
				if ( '' !== $term ) {
					$names[] = $term;
				}
			}

			if ( array() !== $names ) {
				return implode( ', ', $names );
			}
		}

		return $this->imported_marka( $product, $manual, $ours );
	}

	private function imported_marka( $product, $fallback, $ours = null ) {
		$ids = array( (int) $product->get_id() );
		if ( $product->is_type( 'variation' ) ) {
			$ids[] = (int) $product->get_parent_id();
		}
		foreach ( $ids as $n => $id ) {
			$marka = 0 === $n && null !== $ours ? trim( (string) $ours ) : ( $id > 0 ? trim( (string) get_post_meta( $id, CX_Sidrena_Feed_Rows::META_MARKA, true ) ) : '' );
			if ( '' !== $marka ) {
				return $marka;
			}
		}

		return $fallback;
	}

	public function assign_product_marka( $product, $marka ) {
		$tax   = (string) $this->get( 'brand_taxonomy', '' );
		$marka = sanitize_text_field( (string) $marka );

		if ( '' === $tax || '' === $marka || ! taxonomy_exists( $tax ) || ! $product instanceof WC_Product ) {
			return false;
		}

		$product_id = $product->is_type( 'variation' ) ? (int) $product->get_parent_id() : (int) $product->get_id();
		if ( $product_id < 1 ) {
			return false;
		}

		$term = term_exists( $marka, $tax );
		if ( ! $term ) {
			$term = wp_insert_term( $marka, $tax );
		}

		if ( is_wp_error( $term ) || empty( $term['term_id'] ) ) {
			return false;
		}

		$result = wp_set_object_terms( $product_id, array( (int) $term['term_id'] ), $tax, false );

		return ! is_wp_error( $result );
	}

	public function default_file_address() {
		$parts = array();
		foreach ( array( 'woocommerce_store_address', 'woocommerce_store_address_2', 'woocommerce_store_postcode', 'woocommerce_store_city' ) as $key ) {
			$value = trim( (string) get_option( $key, '' ) );
			if ( '' !== $value ) {
				$parts[] = $value;
			}
		}

		if ( array() !== $parts ) {
			return implode( ' ', $parts );
		}

		$host = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );

		return '' !== $host ? $host : 'webshop';
	}

	public function sanitize_file_token( $value, $fallback = 'WEBSHOP' ) {
		$value = is_string( $value ) || is_numeric( $value ) ? (string) $value : '';
		$value = remove_accents( $value );
		$value = function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $value, 'UTF-8' ) : strtoupper( $value );
		$value = preg_replace( '/[^A-Z0-9]/', '', $value );

		return ( is_string( $value ) && '' !== $value ) ? $value : $fallback;
	}

	public function sanitize_file_code( $value, $width = 3, $fallback = '001' ) {
		$token = $this->sanitize_file_token( $value, '' );
		if ( '' === $token ) {
			$token = $fallback;
		}

		if ( ctype_digit( $token ) ) {
			return str_pad( $token, $width, '0', STR_PAD_LEFT );
		}

		return $token;
	}

	public function sanitize_pohrana( $value ) {
		$n = absint( $value );

		return $n > 0 ? $n : 1;
	}

	public function sanitize_keep_days( $value ) {
		if ( ! is_numeric( $value ) ) {
			return self::KEEP_DAYS_DEFAULT;
		}
		$n = (int) $value;
		if ( 0 === $n ) {
			return 0;
		}

		return min( max( $n, self::KEEP_DAYS_MIN ), 36525 );
	}

	public function get_i18n_value( $key, $lang ) {
		$i18n = $this->get( 'i18n' );
		if ( ! is_array( $i18n ) || empty( $i18n[ $key ] ) || ! is_array( $i18n[ $key ] ) ) {
			return '';
		}

		$lang = (string) $lang;
		if ( isset( $i18n[ $key ][ $lang ] ) && is_string( $i18n[ $key ][ $lang ] ) ) {
			return trim( $i18n[ $key ][ $lang ] );
		}

		return '';
	}

	public static function strip_date_from_prefix( $prefix ) {
		$prefix = preg_replace( '/\s*\(\s*\d{1,2}\.\d{1,2}\.\d{4}\.?\s*\)\s*/', '', $prefix );
		$prefix = preg_replace( '/\s*:\s*\d{1,2}\.\d{1,2}\.\d{4}\.?\s*/', '', $prefix );
		$prefix = preg_replace( '/\s+\d{1,2}\.\d{1,2}\.\d{4}\.?\s*/', ' ', $prefix );
		$prefix = is_string( $prefix ) ? trim( preg_replace( '/\s+/', ' ', $prefix ) ) : '';

		return $prefix;
	}

	public function get_preview_label() {
		$prefix = $this->prefix_words( true );
		$date   = trim( (string) $this->get( 'default_date' ) );
		if ( '' === $date ) {
			return $prefix;
		}

		return $this->format_prefix_with_date( $prefix, rtrim( $date, '.' ) . '.' );
	}

	public function preview_separator( $stored_only = true ) {
		return '' === $this->prefix_words( $stored_only ) ? ' ' : ': ';
	}

	public static function is_generic_prefix( $prefix ) {
		$prefix = trim( (string) $prefix );

		return in_array( $prefix, array( self::GENERIC_PREFIX, self::GENERIC_PREFIX . ' na' ), true );
	}

	public static function bazna_replacement( $prefix ) {
		$prefix = trim( (string) $prefix );
		if ( preg_match( '/\bna$/iu', $prefix ) ) {
			return self::DEFAULT_PREFIX . ' na';
		}

		return self::DEFAULT_PREFIX;
	}

	public function apply_bazna_prefix() {
		$all  = $this->all();
		$i18n = ( isset( $all['i18n'] ) && is_array( $all['i18n'] ) ) ? $all['i18n'] : array();

		if ( isset( $i18n['prefix'] ) && is_array( $i18n['prefix'] ) ) {
			foreach ( $i18n['prefix'] as $lang => $value ) {
				if ( self::is_generic_prefix( $value ) ) {
					$i18n['prefix'][ $lang ] = self::bazna_replacement( $value );
				}
			}
		}

		$this->save(
			array(
				'prefix' => self::bazna_replacement( isset( $all['prefix'] ) ? $all['prefix'] : '' ),
				'i18n'   => $i18n,
			)
		);
	}

	public function prefix_words( $stored_only = false ) {
		$raw    = $stored_only ? (string) $this->get( 'prefix' ) : $this->get_translated( 'prefix' );
		$prefix = self::strip_date_from_prefix( $raw );
		if ( '' === $prefix && 'plain' !== $this->get( 'date_style' ) ) {
			$prefix = $stored_only ? self::DEFAULT_PREFIX : __( 'Bazna cijena', 'cx-sidrena' );
		}

		return $prefix;
	}

	public function format_prefix_with_date( $prefix, $date ) {
		$prefix = trim( (string) $prefix );
		$date   = CX_Sidrena_Money::customer_date( $date );

		if ( '' === $date ) {
			return $prefix;
		}

		if ( '' === $prefix && 'plain' === $this->get( 'date_style' ) ) {
			return $date;
		}

		if ( 'plain' === $this->get( 'date_style' ) ) {
			return $prefix . ' ' . $date;
		}

		return $prefix . ' (' . $date . ')';
	}

	private function sanitize_i18n( $raw ) {
		$out = array(
			'prefix'  => array(),
			'tooltip' => array(),
		);

		if ( ! is_array( $raw ) ) {
			return $out;
		}

		$default_lang = class_exists( 'CX_Sidrena_I18n' ) ? CX_Sidrena_I18n::instance()->get_default_language() : '';

		foreach ( array( 'prefix', 'tooltip' ) as $key ) {
			if ( empty( $raw[ $key ] ) || ! is_array( $raw[ $key ] ) ) {
				continue;
			}

			foreach ( $raw[ $key ] as $lang => $value ) {
				$lang = strtolower( preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $lang ) );
				if ( '' === $lang || $lang === $default_lang ) {
					continue;
				}

				if ( 'prefix' === $key ) {
					$out[ $key ][ $lang ] = self::strip_date_from_prefix( sanitize_text_field( (string) $value ) );
				} else {
					$out[ $key ][ $lang ] = sanitize_textarea_field( (string) $value );
				}
			}
		}

		return $out;
	}

	private function sanitize_date_style( $style ) {
		$style = is_string( $style ) ? $style : '';
		if ( 'na' === $style ) {
			return 'plain';
		}

		return in_array( $style, array( 'parens', 'plain' ), true ) ? $style : 'parens';
	}

	private function sanitize_format( $value ) {
		$value = is_string( $value ) ? strtolower( $value ) : '';

		return 'csv' === $value ? 'csv' : 'xml';
	}
}
