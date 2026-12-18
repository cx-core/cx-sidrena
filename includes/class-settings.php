<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Settings {

	const OPTION_KEY       = 'cx_sidrena_settings';
	const DEFAULT_PREFIX   = 'Bazna cijena';
	const LABEL_PREFIX     = 'Bazna cijena na';
	const GENERIC_PREFIX   = 'Cijena';
	const PREVIOUS_TOOLTIP = 'Sidrena (bazna) cijena je redovna maloprodajna cijena koja je za ovaj proizvod vrijedila na navedeni referentni datum. Služi potrošaču za usporedbu s aktualnom cijenom, sukladno odlukama Vlade RH i Zakonu o zaštiti potrošača. Nije akcijska cijena niti najniža cijena u zadnjih 30 dana.';
	const DEFAULT_TOOLTIP  = 'Bazna cijena je cijena ovog proizvoda na navedeni dan, kako je određuje Pravilnik o isticanju bazne cijene proizvoda. Ako je proizvod tada bio na akciji, to je cijena koju Pravilnik propisuje za taj slučaj. Nije akcijska cijena niti najniža cijena u zadnjih 30 dana.';
	const OLD_DEFAULT_TOOLTIP = 'Bazna cijena je maloprodajna cijena koja je za ovaj proizvod vrijedila na navedeni dan. Ističe se uz aktualnu cijenu radi usporedbe. Nije akcijska cijena niti najniža cijena u zadnjih 30 dana.';
	const PREFIX_CHOICE_OPTION   = 'cx_sidrena_prefix_choice';
	const FOLLOWUP_NOTICE_OPTION = 'cx_sidrena_followup_13_11';

	const KEEP_DAYS_DEFAULT = 1461;

	const KEEP_DAYS_MIN = 30;

	const LEGAL_ID_OK = 'ok';

	const LEGAL_ID_WARN = 'warn';

	const LEGAL_ID_REFUSED = 'refused';

	const LEGAL_KINDS = array( 'tvrtka', 'obrt', 'opg' );

	const LEGAL_KIND_KEY = 'legal_kind';

	private static $keep_days_max = 36525;

	private static $switches = array( 'enable_tooltip', 'auto_display', 'auto_fill', 'enable_cjm', 'daily_xml', 'multi_poslovnica', 'feed_dostupnost', 'isti_cjenik' );

	private static $not_brands = array( 'product_type', 'product_visibility', 'product_shipping_class' );

	private static $instance = null;

	private $cache = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public static function defaults() {
		return array(
			'prefix'            => self::LABEL_PREFIX,
			'tooltip'           => self::DEFAULT_TOOLTIP,
			'enable_tooltip'    => 'no',
			'auto_display'      => 'yes',
			'auto_fill'         => 'yes',
			'default_date'      => '10.09.2026.',
			'date_style'        => 'plain',
			'enable_cjm'        => 'no',
			'daily_xml'         => 'yes',
			'export_format'     => 'xml',
			'file_oblik'        => 'webshop',
			'file_adresa'       => '',
			'file_oznaka'       => '001',
			'file_pohrana'      => 1,
			'file_oib'          => '',
			'brand_taxonomy'    => '',
			'brand_manual'      => '',
			'multi_poslovnica'  => 'no',
			'public_cjenik'     => 'yes',
			'cjenik_link'       => 'yes',
			'discount_badge'    => '',
			'archive_keep_days' => self::KEEP_DAYS_DEFAULT,
			'i18n'              => array_fill_keys( array( 'prefix', 'tooltip' ), array() ),
			'line_color'        => '',
			'feed_dostupnost'   => 'no',
			'isti_cjenik'       => 'no',
		);
	}

	public static function add_defaults() {
		if ( false !== get_option( self::OPTION_KEY, false ) ) {
			return;
		}

		$fresh = self::defaults();
		add_option( self::OPTION_KEY, $fresh );
	}

	public function get( $key, $default = null ) {
		$source = $this->all();
		if ( ! array_key_exists( $key, $source ) ) {
			$source = self::defaults();
			if ( ! array_key_exists( $key, $source ) ) {
				return $default;
			}
		}

		return $source[ $key ];
	}

	public function all() {
		if ( is_array( $this->cache ) ) {
			return $this->cache;
		}

		$saved = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}

		$current = self::bring_up_to_date( $saved );
		if ( $current !== $saved ) {
			update_option( self::OPTION_KEY, $current );
		}

		$this->cache = array_merge( self::defaults(), $current );

		return $this->cache;
	}

	public function flush() {
		$this->cache = null;
	}

	public function save( $settings ) {
		$record = $this->record_for( $settings );

		update_option( self::OPTION_KEY, $record );
		$this->cache = $record;

		$languages = class_exists( 'CX_Sidrena_I18n' ) ? CX_Sidrena_I18n::instance() : null;
		if ( null !== $languages ) {
			$languages->register_strings();
		}
	}

	private function record_for( $settings ) {
		$kept_oib  = (string) $this->get( 'file_oib', '' );
		$posted    = array_merge( $this->all(), is_array( $settings ) ? $settings : array() );
		$kept_kind = $this->legal_kind_chosen() ? $this->legal_kind() : '';
		$new_kind  = is_array( $settings ) && isset( $settings[ self::LEGAL_KIND_KEY ] ) ? self::clean_legal_kind( $settings[ self::LEGAL_KIND_KEY ] ) : '';
		$kind      = '' !== $new_kind ? $new_kind : $kept_kind;
		$oib       = self::check_legal_id( isset( $posted['file_oib'] ) ? $posted['file_oib'] : '', $kind );
		$refused   = self::LEGAL_ID_REFUSED === $oib['status'];

		$record = array();
		foreach ( self::defaults() as $key => $default ) {
			$value          = isset( $posted[ $key ] ) ? $posted[ $key ] : null;
			$record[ $key ] = 'file_oib' === $key
				? ( $refused ? $kept_oib : $oib['value'] )
				: $this->clean( $key, $value, $default );
		}
		$kind = $refused ? $kept_kind : $kind;
		if ( '' !== $kind ) {
			$record[ self::LEGAL_KIND_KEY ] = $kind;
		}

		return $record;
	}

	public function line_color() {
		return self::sanitize_line_color( $this->get( 'line_color', '' ) );
	}

	public static function sanitize_line_color( $value ) {
		$hex = is_string( $value ) ? sanitize_hex_color( trim( $value ) ) : null;
		if ( ! is_string( $hex ) || '' === $hex ) {
			return '';
		}

		$hex = strtolower( $hex );
		if ( 4 !== strlen( $hex ) ) {
			return $hex;
		}

		return '#' . str_repeat( $hex[1], 2 ) . str_repeat( $hex[2], 2 ) . str_repeat( $hex[3], 2 );
	}

	public function get_translated( $key ) {
		return class_exists( 'CX_Sidrena_I18n' ) ? CX_Sidrena_I18n::instance()->get_front_string( $key ) : (string) $this->get( $key );
	}

	public function is_tooltip_enabled() {
		return $this->is_on( 'enable_tooltip' );
	}

	public function is_auto_display_enabled() {
		return $this->is_on( 'auto_display' );
	}

	public function is_auto_fill_enabled() {
		return $this->is_on( 'auto_fill' );
	}

	public function export_format() {
		return $this->format( $this->get( 'export_format', 'xml' ) );
	}

	public function feed_has_dostupnost() {
		return 'yes' === $this->get( 'feed_dostupnost', 'no' );
	}

	public function is_b2b_only() {
		return 'yes' === $this->get( 'b2b_only', 'no' );
	}

	public function is_multi_poslovnica() {
		return class_exists( 'CX_Sidrena_Poslovnice' ) && array() !== CX_Sidrena_Poslovnice::instance()->all();
	}

	public function is_isti_cjenik() {
		return 'yes' === $this->get( 'isti_cjenik', 'no' ) && $this->is_multi_poslovnica();
	}

	public static function isti_cjenik_refusal( $oznaka ) {
		$place = CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $oznaka );
		$name  = is_array( $place ) ? (string) $place['naziv'] : '';

		return sprintf( __( "Not saved: the same price list for all places of sale is turned on, so %s can't have items of its own. To give it its own prices, turn off the same price list in Price list → Places of sale.", 'cx-sidrena' ), '' !== $name ? $name : (string) $oznaka );
	}

	public function is_public_cjenik_enabled() {
		return true;
	}

	public function is_cjm_enabled() {
		return $this->is_on( 'enable_cjm' );
	}

	public static function append_unit_suffix( $prefix, $suffix ) {
		$label = trim( (string) $prefix );
		$unit  = trim( (string) $suffix );
		if ( '' === $label || '' === $unit || false !== stripos( $label, $unit ) ) {
			return $label;
		}

		$at = strpos( $label, ' (' );
		if ( false === $at ) {
			$at = strpos( $label, ':' );
		}
		if ( false === $at ) {
			$at = strlen( $label );
		}
		$words = trim( substr( $label, 0, $at ) );
		$rest  = substr( $label, $at );

		if ( preg_match( '/^(.*\S)\s+(na)$/iu', $words, $m ) ) {
			return $m[1] . ' ' . $unit . ' ' . $m[2] . $rest;
		}

		return $words . ' ' . $unit . $rest;
	}

	public function label_for_catalog_row( $row ) {
		$label = $this->prefix_words();
		$item  = is_array( $row ) ? $row : array();
		$unit  = isset( $item['cjm'] ) && 'yes' === $item['cjm'];
		if ( $unit && $this->is_cjm_enabled() ) {
			$label = self::append_unit_suffix( $label, isset( $item['cjm_suffix'] ) ? (string) $item['cjm_suffix'] : '' );
		}

		$date = CX_Sidrena_Catalog::instance()->display_date( $item );

		return '' === $date ? $label : $this->format_prefix_with_date( $label, $date );
	}

	public static function check_legal_id( $raw, $kind = '' ) {
		$digits = ( is_string( $raw ) || is_int( $raw ) ) ? self::clean_legal_id( (string) $raw ) : '';

		if ( '' === $digits ) {
			return self::legal_answer( self::LEGAL_ID_OK, '', 'empty' );
		}
		if ( 1 !== preg_match( '/^\d+$/D', $digits ) ) {
			return self::legal_answer( self::LEGAL_ID_REFUSED, '', 'digits' );
		}
		$kind = self::clean_legal_kind( $kind );
		if ( 'obrt' === $kind || 'opg' === $kind ) {
			if ( 11 === strlen( $digits ) ) {
				return self::legal_answer( self::LEGAL_ID_REFUSED, '', 'oib_fizicka' );
			}
			if ( 'opg' === $kind ) {
				return strlen( $digits ) >= 6 ? self::legal_answer( self::LEGAL_ID_OK, $digits, 'mibpg' ) : self::legal_answer( self::LEGAL_ID_WARN, $digits, 'mibpg' );
			}
			if ( 8 === strlen( $digits ) ) {
				return self::legal_answer( self::mbo_valid( $digits ) ? self::LEGAL_ID_OK : self::LEGAL_ID_WARN, $digits, 'mbo' );
			}
			return self::legal_answer( self::LEGAL_ID_WARN, $digits, 'other' );
		}
		if ( 11 === strlen( $digits ) ) {
			return self::oib_valid( $digits ) ? self::legal_answer( self::LEGAL_ID_OK, $digits, 'oib' ) : self::legal_answer( self::LEGAL_ID_REFUSED, '', 'oib' );
		}
		if ( 8 === strlen( $digits ) && self::mbo_valid( $digits ) ) {
			return 'tvrtka' === $kind ? self::legal_answer( self::LEGAL_ID_WARN, $digits, 'tvrtka_oib' ) : self::legal_answer( self::LEGAL_ID_OK, $digits, 'mbo' );
		}

		return self::legal_answer( self::LEGAL_ID_WARN, $digits, 'other' );
	}

	public static function clean_legal_id( $raw ) {
		$bare = (string) preg_replace( '/[\s.\-]+/u', '', (string) $raw );

		return (string) preg_replace( '/^HR/i', '', $bare );
	}

	public static function oib_valid( $oib ) {
		if ( 1 !== preg_match( '/^\d{11}$/D', (string) $oib ) ) {
			return false;
		}

		$carry = 10;
		for ( $at = 0; $at < 10; $at++ ) {
			$sum   = ( $carry + (int) $oib[ $at ] ) % 10;
			$carry = ( 0 === $sum ? 10 : $sum ) * 2 % 11;
		}

		return ( 11 - $carry ) % 10 === (int) $oib[10];
	}

	public static function mbo_valid( $mbo ) {
		if ( 1 !== preg_match( '/^\d{8}$/D', (string) $mbo ) ) {
			return false;
		}

		$sum = 0;
		for ( $at = 0, $weight = 8; $weight >= 2; $at++, $weight-- ) {
			$sum += (int) $mbo[ $at ] * $weight;
		}
		$rest = $sum % 11;

		return ( $rest < 2 ? 0 : 11 - $rest ) === (int) $mbo[7];
	}

	public function legal_id() {
		$check = self::check_legal_id( $this->get( 'file_oib', '' ), $this->legal_kind_chosen() ? $this->legal_kind() : '' );

		return self::LEGAL_ID_REFUSED === $check['status'] ? '' : $check['value'];
	}

	public function legal_kind() {
		$chosen = $this->chosen_legal_kind();

		return '' !== $chosen ? $chosen : $this->derived_legal_kind();
	}

	public function derived_legal_kind() {
		$digits = self::clean_legal_id( (string) $this->get( 'file_oib', '' ) );
		if ( '' === $digits || ( 11 === strlen( $digits ) && self::oib_valid( $digits ) ) ) {
			return 'tvrtka';
		}

		return 8 === strlen( $digits ) ? 'obrt' : 'opg';
	}

	public function legal_kind_chosen() {
		return '' !== $this->chosen_legal_kind();
	}

	private function chosen_legal_kind() {
		$record = $this->all();

		return isset( $record[ self::LEGAL_KIND_KEY ] ) ? self::clean_legal_kind( $record[ self::LEGAL_KIND_KEY ] ) : '';
	}

	public static function clean_legal_kind( $kind ) {
		return is_string( $kind ) && in_array( $kind, self::LEGAL_KINDS, true ) ? $kind : '';
	}

	public function with_draft( array $draft, callable $fn ) {
		$before      = $this->all();
		$this->cache = $this->record_for( $draft );
		try {
			return $fn();
		} finally {
			$this->cache = $before;
		}
	}

	public function normalize_oznaka( $value ) {
		$text = ( is_string( $value ) || is_numeric( $value ) ) ? (string) $value : '';
		$code = preg_replace( '/[^A-Za-z0-9\-]/', '', sanitize_text_field( $text ) );

		return is_string( $code ) ? trim( $code, '-' ) : '';
	}

	public function sanitize_file_part( $value, $fallback = '' ) {
		$text = ( is_string( $value ) || is_numeric( $value ) ) ? (string) $value : '';
		$text = str_replace( array( '_', '/', '\\', ':', '?', '*', '"', '<', '>', '|' ), ' ', sanitize_text_field( $text ) );
		$text = preg_replace( array( '/[^\p{L}\p{N} .\-]+/u', '/\s+/u' ), ' ', $text );
		$text = is_string( $text ) ? trim( $text ) : '';

		if ( '' === $text ) {
			return $fallback;
		}

		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 80, 'UTF-8' ) : substr( $text, 0, 80 );
	}

	public function brand_taxonomy_choices() {
		$choices = array();
		$woo     = class_exists( 'CX_Sidrena_Plugin' ) && CX_Sidrena_Plugin::woocommerce_active();
		if ( ! $woo ) {
			return $choices;
		}

		$taxonomies = get_object_taxonomies( 'product', 'objects' );
		foreach ( is_array( $taxonomies ) ? $taxonomies : array() as $taxonomy ) {
			if ( ! $taxonomy instanceof WP_Taxonomy || in_array( $taxonomy->name, self::$not_brands, true ) ) {
				continue;
			}
			$label                       = isset( $taxonomy->labels->singular_name ) ? (string) $taxonomy->labels->singular_name : (string) $taxonomy->label;
			$choices[ $taxonomy->name ] = $label . ' (' . $taxonomy->name . ')';
		}
		asort( $choices );

		return $choices;
	}

	public function sanitize_brand_taxonomy( $value ) {
		$slug = is_string( $value ) ? sanitize_key( $value ) : '';

		return ( '' !== $slug && array_key_exists( $slug, $this->brand_taxonomy_choices() ) ) ? $slug : '';
	}

	public function manual_marka() {
		$brand = $this->get( 'brand_manual', '' );

		return trim( (string) $brand );
	}

	public function row_marka( $marka ) {
		$own = trim( (string) $marka );
		if ( '' === $own ) {
			return $this->manual_marka();
		}

		return $own;
	}

	public function product_marka( $product, $ours = null ) {
		$shop     = $this->manual_marka();
		$taxonomy = (string) $this->get( 'brand_taxonomy', '' );
		if ( '' === $taxonomy && '' === $shop ) {
			$taxonomy = 'product_brand';
		}

		if ( ! $product instanceof WC_Product ) {
			return $shop;
		}

		if ( '' !== $taxonomy && taxonomy_exists( $taxonomy ) ) {
			foreach ( self::product_and_parent( $product ) as $id ) {
				$names = $id > 0 ? wp_get_post_terms( $id, $taxonomy, array( 'fields' => 'names' ) ) : array();
				if ( is_wp_error( $names ) || ! $names ) {
					continue;
				}
				$found = array_values( array_filter( array_map( 'trim', array_map( 'strval', $names ) ), 'strlen' ) );
				if ( $found ) {
					return implode( ', ', $found );
				}
			}
		}

		foreach ( self::product_and_parent( $product ) as $n => $id ) {
			if ( 0 === $n && null !== $ours ) {
				$imported = trim( (string) $ours );
			} else {
				$imported = $id > 0 ? trim( (string) get_post_meta( $id, CX_Sidrena_Feed_Rows::META_MARKA, true ) ) : '';
			}
			if ( '' !== $imported ) {
				return $imported;
			}
		}

		return $shop;
	}

	public function default_file_address() {
		$address = array();
		foreach ( array( 'woocommerce_store_address', 'woocommerce_store_address_2', 'woocommerce_store_postcode', 'woocommerce_store_city' ) as $option ) {
			$part = trim( (string) get_option( $option, '' ) );
			if ( '' !== $part ) {
				$address[] = $part;
			}
		}
		if ( $address ) {
			return implode( ' ', $address );
		}

		$site_host = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$site_host = (string) $site_host;

		return '' === $site_host ? 'webshop' : $site_host;
	}

	public function sanitize_file_token( $value, $fallback = 'WEBSHOP' ) {
		$text  = remove_accents( ( is_string( $value ) || is_numeric( $value ) ) ? (string) $value : '' );
		$upper = function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $text, 'UTF-8' ) : strtoupper( $text );
		$token = preg_replace( '/[^A-Z0-9]/', '', $upper );

		return ( is_string( $token ) && '' !== $token ) ? $token : $fallback;
	}

	public function sanitize_pohrana( $value ) {
		return max( 1, absint( $value ) );
	}

	public function sanitize_keep_days( $value ) {
		if ( ! is_numeric( $value ) ) {
			return self::KEEP_DAYS_DEFAULT;
		}

		$days = (int) $value;

		return 0 === $days ? 0 : min( max( $days, self::KEEP_DAYS_MIN ), self::$keep_days_max );
	}

	public function get_i18n_value( $key, $lang ) {
		$stored = $this->get( 'i18n' );
		$texts  = is_array( $stored ) && ! empty( $stored[ $key ] ) && is_array( $stored[ $key ] ) ? $stored[ $key ] : array();
		$code   = (string) $lang;

		return isset( $texts[ $code ] ) && is_string( $texts[ $code ] ) ? trim( $texts[ $code ] ) : '';
	}

	public static function strip_date_from_prefix( $prefix ) {
		$date  = '\d{1,2}\.\d{1,2}\.\d{4}\.?';
		$words = preg_replace(
			array( '/\s*\(\s*' . $date . '\s*\)\s*/', '/\s*:\s*' . $date . '\s*/', '/\s+' . $date . '\s*/' ),
			array( '', '', ' ' ),
			$prefix
		);

		return is_string( $words ) ? trim( preg_replace( '/\s+/', ' ', $words ) ) : '';
	}

	public function preview_separator( $stored_only = true ) {
		$words = $this->prefix_words( $stored_only );

		return '' === $words ? ' ' : ': ';
	}

	public static function is_generic_prefix( $prefix ) {
		return in_array( trim( (string) $prefix ), array( self::GENERIC_PREFIX, self::GENERIC_PREFIX . ' na' ), true );
	}

	public static function bazna_replacement( $prefix ) {
		return 1 === preg_match( '/\bna$/iu', trim( (string) $prefix ) ) ? self::DEFAULT_PREFIX . ' na' : self::DEFAULT_PREFIX;
	}

	public function apply_bazna_prefix() {
		$current    = $this->all();
		$translated = isset( $current['i18n'] ) && is_array( $current['i18n'] ) ? $current['i18n'] : array();

		if ( isset( $translated['prefix'] ) && is_array( $translated['prefix'] ) ) {
			foreach ( $translated['prefix'] as $lang => $label ) {
				if ( self::is_generic_prefix( $label ) ) {
					$translated['prefix'][ $lang ] = self::bazna_replacement( $label );
				}
			}
		}

		$own     = isset( $current['prefix'] ) ? $current['prefix'] : '';
		$changes = array(
			'prefix' => self::bazna_replacement( $own ),
			'i18n'   => $translated,
		);
		$this->save( $changes );
	}

	public function prefix_words( $stored_only = false ) {
		$words = self::strip_date_from_prefix( $stored_only ? (string) $this->get( 'prefix' ) : $this->get_translated( 'prefix' ) );
		if ( '' !== $words || 'plain' === $this->get( 'date_style' ) ) {
			return $words;
		}

		return $stored_only ? self::DEFAULT_PREFIX : __( 'Bazna cijena', 'cx-sidrena' );
	}

	public function format_prefix_with_date( $prefix, $date ) {
		$words = trim( (string) $prefix );
		$when  = CX_Sidrena_Money::customer_date( $date );

		if ( '' === $when ) {
			return $words;
		}
		if ( 'plain' !== $this->get( 'date_style' ) ) {
			return $words . ' (' . $when . ')';
		}

		return '' === $words ? $when : $words . ' ' . $when;
	}

	private static function bring_up_to_date( array $rec ) {
		if ( isset( $rec['prefix'] ) ) {
			$words = self::strip_date_from_prefix( (string) $rec['prefix'] );
			if ( $rec['prefix'] !== $words ) {
				$rec['prefix'] = '' === $words ? self::LABEL_PREFIX : $words;
			}
		}

		$retire = static function ( $text ) {
			return self::PREVIOUS_TOOLTIP === $text ? self::OLD_DEFAULT_TOOLTIP : $text;
		};
		if ( isset( $rec['tooltip'] ) ) {
			$rec['tooltip'] = $retire( $rec['tooltip'] );
		}
		if ( is_array( $rec['i18n']['tooltip'] ?? null ) ) {
			$rec['i18n']['tooltip'] = array_map( $retire, $rec['i18n']['tooltip'] );
		}

		if ( 'na' === ( $rec['date_style'] ?? null ) ) {
			$rec['date_style'] = 'plain';
			$label             = trim( (string) ( $rec['prefix'] ?? '' ) );
			if ( '' !== $label && 1 !== preg_match( '/\bna$/iu', $label ) ) {
				$rec['prefix'] = $label . ' na';
			}
		}

		return $rec;
	}

	private function clean( $key, $value, $default ) {
		if ( in_array( $key, self::$switches, true ) ) {
			return 'yes' === $value ? 'yes' : 'no';
		}

		switch ( $key ) {
			case 'prefix':
				return null === $value ? $default : self::strip_date_from_prefix( sanitize_text_field( $value ) );
			case 'tooltip':
				return null === $value ? $default : sanitize_textarea_field( $value );
			case 'default_date':
				$date = null === $value ? '' : sanitize_text_field( $value );
				return '' === $date ? $default : $date;
			case 'date_style':
				return $this->date_style( null === $value ? $default : $value );
			case 'export_format':
				return $this->format( null === $value ? $default : $value );
			case 'file_oblik':
				return $this->sanitize_file_part( null === $value ? $default : $value, $default );
			case 'file_adresa':
			case 'brand_manual':
				return sanitize_text_field( null === $value ? '' : $value );
			case 'file_oznaka':
				return $this->webshop_code( null === $value ? $default : $value );
			case 'file_pohrana':
				return $this->sanitize_pohrana( null === $value ? $default : $value );
			case 'brand_taxonomy':
				return $this->sanitize_brand_taxonomy( null === $value ? '' : $value );
			case 'public_cjenik':
				return 'yes';
			case 'cjenik_link':
				return 'no' === $value ? 'no' : 'yes';
			case 'discount_badge':
				return in_array( $value, array( 'percent', 'akcija', 'hide' ), true ) ? $value : '';
			case 'archive_keep_days':
				return $this->sanitize_keep_days( null === $value ? $default : $value );
			case 'i18n':
				return $this->translations( $value );
			case 'line_color':
				return self::sanitize_line_color( null === $value ? '' : $value );
		}

		return $default;
	}

	private function webshop_code( $value ) {
		$code  = $this->normalize_oznaka( $value );
		$code  = $code ? $code : '001';
		$saved = $this->normalize_oznaka( (string) $this->get( 'file_oznaka', '001' ) );
		$saved = $saved ? $saved : '001';
		if ( strtoupper( $code ) === strtoupper( $saved ) || ! class_exists( 'CX_Sidrena_Poslovnice' ) ) {
			return $code;
		}

		foreach ( CX_Sidrena_Poslovnice::instance()->all() as $place ) {
			if ( strtoupper( (string) $place['oznaka'] ) === strtoupper( $code ) ) {
				return $saved;
			}
		}

		return $code;
	}

	private function translations( $given ) {
		$by_key = array_fill_keys( array( 'prefix', 'tooltip' ), array() );
		if ( ! is_array( $given ) ) {
			return $by_key;
		}

		$site = class_exists( 'CX_Sidrena_I18n' ) ? CX_Sidrena_I18n::instance()->get_default_language() : '';
		foreach ( array_keys( $by_key ) as $key ) {
			$texts = isset( $given[ $key ] ) && is_array( $given[ $key ] ) ? $given[ $key ] : array();
			foreach ( $texts as $lang => $text ) {
				$code = strtolower( preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $lang ) );
				if ( '' === $code || $code === $site ) {
					continue;
				}
				$by_key[ $key ][ $code ] = 'prefix' === $key
					? self::strip_date_from_prefix( sanitize_text_field( (string) $text ) )
					: sanitize_textarea_field( (string) $text );
			}
		}

		return $by_key;
	}

	private function date_style( $style ) {
		return ( 'na' === $style || 'plain' === $style ) ? 'plain' : 'parens';
	}

	private function format( $value ) {
		return ( is_string( $value ) && 'csv' === strtolower( $value ) ) ? 'csv' : 'xml';
	}

	private function is_on( $key ) {
		return 'yes' === $this->get( $key );
	}

	private static function legal_answer( $status, $value, $reason ) {
		return array(
			'status' => $status,
			'value'  => $value,
			'reason' => $reason,
		);
	}

	private static function product_and_parent( $product ) {
		$own = (int) $product->get_id();

		return $product->is_type( 'variation' ) ? array( $own, (int) $product->get_parent_id() ) : array( $own );
	}
}
