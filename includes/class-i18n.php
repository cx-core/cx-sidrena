<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_I18n {

	const CONTEXT = 'sidrena-cijena';

	private static $instance = null;

	private $languages = null;

	private $front = array();

	private $depth = 0;

	private $restore = array();

	public static function instance() {
		if ( ! ( self::$instance instanceof self ) ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		$hooks = array(
			'init' => array( 'register_strings', 20 ),
			'wp'   => array( 'warm_cache', 99 ),
		);
		foreach ( $hooks as $hook => $call ) {
			add_action( $hook, array( $this, $call[0] ), $call[1] );
		}
	}

	public function warm_cache() {
		if ( is_admin() ) {
			return;
		}

		foreach ( array( 'prefix', 'tooltip' ) as $name ) {
			$this->get_front_string( $name );
		}
	}

	public function register_strings() {
		$saved = CX_Sidrena_Settings::instance();
		$texts = array(
			'prefix'  => (string) $saved->get( 'prefix' ),
			'tooltip' => (string) $saved->get( 'tooltip' ),
		);

		foreach ( $texts as $name => $text ) {
			do_action( 'wpml_register_single_string', self::CONTEXT, $name, $text );
		}

		if ( ! function_exists( 'pll_register_string' ) ) {
			return;
		}
		foreach ( $texts as $name => $text ) {
			pll_register_string( $name, $text, 'Sidrena cijena', 'tooltip' === $name );
		}
	}

	public function get_languages() {
		if ( null !== $this->languages ) {
			return $this->languages;
		}

		$list = $this->wpml_list();
		if ( empty( $list ) ) {
			$list = $this->polylang_list();
		}
		if ( empty( $list ) ) {
			$list = $this->translatepress_list();
		}
		if ( empty( $list ) ) {
			$locale = $this->site_locale();
			$list   = array( $this->language( $this->normalize_code( $locale ), $locale, true ) );
		}

		usort(
			$list,
			static function ( $first, $second ) {
				return (int) empty( $first['is_default'] ) - (int) empty( $second['is_default'] );
			}
		);

		if ( 0 < did_action( 'wp' ) ) {
			$this->languages = $list;
		}

		return $list;
	}

	public function is_multilingual() {
		return 1 < count( $this->get_languages() );
	}

	public function get_default_language() {
		$code = $this->wpml_says( 'wpml_default_language' );
		if ( '' !== $code ) {
			return $code;
		}

		$code = $this->polylang_says( 'pll_default_language' );
		if ( '' !== $code ) {
			return $code;
		}

		$code = $this->translatepress_source();
		if ( '' !== $code ) {
			return $code;
		}

		return $this->normalize_code( $this->site_locale() );
	}

	public function get_current_language() {
		$code = $this->wpml_says( 'wpml_current_language' );
		if ( '' !== $code && 'all' !== $code ) {
			return $code;
		}

		$code = $this->polylang_says( 'pll_current_language' );
		if ( '' !== $code ) {
			return $code;
		}

		$visitor = isset( $GLOBALS['TRP_LANGUAGE'] ) ? $GLOBALS['TRP_LANGUAGE'] : '';

		return ( ! empty( $visitor ) && is_string( $visitor ) ) ? $this->normalize_code( $visitor ) : $this->get_default_language();
	}

	public function uses_post_translations() {
		return false !== has_filter( 'wpml_object_id' ) || function_exists( 'pll_get_post' );
	}

	public function run_in_default_language( $callback ) {
		if ( false === $this->uses_post_translations() ) {
			$result = $callback();
			return $result;
		}

		++$this->depth;
		if ( 1 === $this->depth ) {
			$this->switch_to_source();
		}

		try {
			$result = $callback();
			return $result;
		} finally {
			if ( 1 === $this->depth ) {
				$this->switch_back();
			}
			--$this->depth;
		}
	}

	public function source_product_id( $post_id ) {
		$id = (int) $post_id;
		if ( $id <= 0 ) {
			return 0;
		}
		if ( false === $this->uses_post_translations() ) {
			return $id;
		}

		$type      = get_post_type( $id );
		$translate = array(
			'product'           => true,
			'product_variation' => true,
		);
		if ( ! is_string( $type ) || ! isset( $translate[ $type ] ) ) {
			return $id;
		}

		$source_language = $this->get_default_language();
		if ( '' === $source_language ) {
			return $id;
		}

		if ( false !== has_filter( 'wpml_object_id' ) ) {
			$found = apply_filters( 'wpml_object_id', $id, $type, false, $source_language );
		} elseif ( function_exists( 'pll_get_post' ) ) {
			$found = pll_get_post( $id, $source_language );
		} else {
			return $id;
		}

		return $found ? (int) $found : 0;
	}

	public function is_source_product( $post_id ) {
		if ( false === $this->uses_post_translations() ) {
			return true;
		}

		$id = (int) $post_id;

		return $id > 0 && $this->source_product_id( $id ) === $id;
	}

	public function get_front_string( $key ) {
		$language = $this->get_current_language();
		$slot     = $key . '|' . $language;
		$kept     = isset( $this->front[ $slot ] ) ? $this->front[ $slot ] : null;

		return null !== $kept ? $kept : $this->keep_front( $slot, $this->front_text( $key, $language ) );
	}

	private function keep_front( $slot, $text ) {
		if ( 0 < did_action( 'wp' ) ) {
			$this->front[ $slot ] = $text;
		}

		return $text;
	}

	public function normalize_code( $code ) {
		$short = trim( (string) $code );
		$short = strtolower( strtr( $short, '-', '_' ) );

		return strlen( $short ) < 2 ? $short : substr( $short, 0, 2 );
	}

	private function front_text( $key, $language ) {
		$record = CX_Sidrena_Settings::instance();
		$saved  = (string) $record->get( $key );

		if ( $language !== $this->get_default_language() ) {
			$own = $this->owner_text( $record, $key, $language );
			if ( '' !== $own ) {
				return $own;
			}
		}

		$text = apply_filters( 'wpml_translate_single_string', $saved, self::CONTEXT, $key );
		$text = $this->polylang_text( $saved, $language, $text );
		if ( $text === $saved ) {
			$text = $this->plugin_text( $key, $saved );
		}

		return apply_filters( 'sidrena_cijena_translate_string', $text, $key, $language );
	}

	private function owner_text( $record, $key, $language ) {
		$own = $record->get_i18n_value( $key, $language );
		if ( '' !== $own && ! self::our_old_default( $key, $own ) ) {
			return $own;
		}

		$short = $this->normalize_code( $language );
		$own   = $short !== $language ? $record->get_i18n_value( $key, $short ) : '';

		return self::our_old_default( $key, $own ) ? '' : $own;
	}

	private static function our_old_default( $key, $text ) {
		return 'tooltip' === $key && CX_Sidrena_Settings::OLD_DEFAULT_TOOLTIP === $text;
	}

	private function polylang_text( $saved, $language, $text ) {
		$has_pll = function_exists( 'pll__' );
		if ( $has_pll ) {
			$polylang = pll__( $saved );
		} elseif ( function_exists( 'pll_translate_string' ) && is_string( $language ) && '' !== $language ) {
			$polylang = pll_translate_string( $saved, $language );
		} else {
			return $text;
		}

		return ( is_string( $polylang ) && '' !== $polylang ) ? $polylang : $text;
	}

	private function plugin_text( $key, $saved ) {
		if ( 'prefix' === $key && CX_Sidrena_Settings::DEFAULT_PREFIX === $saved ) {
			$saved = __( 'Bazna cijena', 'cx-sidrena' );
		} elseif ( 'tooltip' === $key && in_array( $saved, array( CX_Sidrena_Settings::DEFAULT_TOOLTIP, CX_Sidrena_Settings::OLD_DEFAULT_TOOLTIP ), true ) ) {
			$saved = __( 'Bazna cijena is the price of this product on the stated day, as the Pravilnik o isticanju bazne cijene proizvoda defines it. If the product was on sale then, it is the price the Pravilnik sets for that case. It is not a sale price or the lowest price in the last 30 days.', 'cx-sidrena' );
		}

		return $saved;
	}

	private function switch_to_source() {
		$source_language = $this->get_default_language();
		if ( '' === $source_language ) {
			return;
		}

		if ( false !== has_filter( 'wpml_current_language' ) ) {
			$now                   = apply_filters( 'wpml_current_language', null );
			$this->restore['wpml'] = ( is_string( $now ) && '' !== $now ) ? $now : null;
			do_action( 'wpml_switch_language', $source_language );
		}

		$polylang = function_exists( 'PLL' ) ? PLL() : null;
		if ( ! $this->polylang_switchable( $polylang ) ) {
			return;
		}

		$target = $polylang->model->get_language( $source_language );
		if ( ! $target ) {
			return;
		}

		$this->restore['pll'] = isset( $polylang->curlang ) ? $polylang->curlang : false;
		$polylang->curlang    = $target;
	}

	private function switch_back() {
		if ( array_key_exists( 'wpml', $this->restore ) ) {
			do_action( 'wpml_switch_language', $this->restore['wpml'] );
			unset( $this->restore['wpml'] );
		}

		if ( array_key_exists( 'pll', $this->restore ) && function_exists( 'PLL' ) ) {
			$polylang = PLL();
			if ( is_object( $polylang ) ) {
				$polylang->curlang = $this->restore['pll'];
			}
		}
		unset( $this->restore['pll'] );
	}

	private function polylang_switchable( $polylang ) {
		return is_object( $polylang )
			&& isset( $polylang->model )
			&& is_object( $polylang->model )
			&& method_exists( $polylang->model, 'get_language' );
	}

	private function wpml_says( $filter ) {
		$code = apply_filters( $filter, null );

		return is_string( $code ) ? $code : '';
	}

	private function polylang_says( $function ) {
		if ( ! function_exists( $function ) ) {
			return '';
		}
		$code = $function();

		return is_string( $code ) ? $code : '';
	}

	private function translatepress_source() {
		$options = $this->translatepress_options();
		if ( is_array( $options ) && ! empty( $options['default-language'] ) && is_string( $options['default-language'] ) ) {
			return $this->normalize_code( $options['default-language'] );
		}

		return '';
	}

	private function translatepress_options() {
		return get_option( 'trp_settings', array() );
	}

	private function site_locale() {
		return function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
	}

	private function language( $code, $name, $is_default ) {
		return array(
			'code'       => $code,
			'name'       => $name,
			'is_default' => $is_default,
		);
	}

	private function wpml_list() {
		if ( false === has_filter( 'wpml_active_languages' ) ) {
			return array();
		}

		$active = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) );
		if ( empty( $active ) || ! is_array( $active ) ) {
			return array();
		}

		$source_language = apply_filters( 'wpml_default_language', null );
		$list            = array();
		foreach ( $active as $code => $info ) {
			if ( ! is_string( $code ) || '' === $code ) {
				continue;
			}
			$list[] = $this->language( $code, $this->wpml_name( $code, $info ), $code === (string) $source_language );
		}

		return $list;
	}

	private function wpml_name( $code, $info ) {
		$fields = is_array( $info ) ? $info : array();
		foreach ( array( 'native_name', 'translated_name' ) as $field ) {
			if ( ! empty( $fields[ $field ] ) ) {
				return (string) $fields[ $field ];
			}
		}

		return $code;
	}

	private function polylang_list() {
		if ( false === function_exists( 'pll_languages_list' ) ) {
			return array();
		}

		$codes = pll_languages_list( array( 'fields' => 'slug' ) );
		if ( empty( $codes ) || ! is_array( $codes ) ) {
			return array();
		}

		$names           = pll_languages_list( array( 'fields' => 'name' ) );
		$source_language = function_exists( 'pll_default_language' ) ? (string) pll_default_language() : '';

		$list     = array();
		$position = 0;
		foreach ( $codes as $listed ) {
			$code   = (string) $listed;
			$name   = ( is_array( $names ) && isset( $names[ $position ] ) ) ? (string) $names[ $position ] : $code;
			$list[] = $this->language( $code, $name, $code === $source_language );
			++$position;
		}

		return $list;
	}

	private function translatepress_list() {
		$options = $this->translatepress_options();
		if ( false === is_array( $options ) ) {
			return array();
		}

		$codes = array();
		foreach ( array( 'publish-languages', 'translation-languages' ) as $field ) {
			if ( ! empty( $options[ $field ] ) && is_array( $options[ $field ] ) ) {
				$codes = $options[ $field ];
				break;
			}
		}
		if ( empty( $codes ) ) {
			return array();
		}

		$source_language = $this->translatepress_source();
		$names           = ( isset( $options['language-names'] ) && is_array( $options['language-names'] ) ) ? $options['language-names'] : array();
		$list            = array();
		foreach ( $codes as $published ) {
			$short = $this->normalize_code( (string) $published );
			if ( '' === $short ) {
				continue;
			}
			$list[] = $this->language( $short, isset( $names[ $short ] ) ? (string) $names[ $short ] : $short, $short === $source_language );
		}

		return $list;
	}
}
