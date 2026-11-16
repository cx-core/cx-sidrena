<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_I18n {

	const CONTEXT = 'sidrena-cijena';

	private static $instance = null;

	private $languages_cache = null;

	private $front_cache = array();

	private $language_depth = 0;

	private $wpml_switched = false;

	private $wpml_previous = null;

	private $pll_switched = false;

	private $pll_previous = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		add_action( 'init', array( $this, 'register_strings' ), 20 );
		add_action( 'wp', array( $this, 'warm_cache' ), 99 );
	}

	public function warm_cache() {
		if ( is_admin() ) {
			return;
		}

		$this->get_front_string( 'prefix' );
		$this->get_front_string( 'tooltip' );
	}

	public function register_strings() {
		$settings = CX_Sidrena_Settings::instance();
		$prefix   = (string) $settings->get( 'prefix' );
		$tooltip  = (string) $settings->get( 'tooltip' );

		do_action( 'wpml_register_single_string', self::CONTEXT, 'prefix', $prefix );
		do_action( 'wpml_register_single_string', self::CONTEXT, 'tooltip', $tooltip );

		if ( function_exists( 'pll_register_string' ) ) {
			pll_register_string( 'prefix', $prefix, 'Sidrena cijena', false );
			pll_register_string( 'tooltip', $tooltip, 'Sidrena cijena', true );
		}
	}

	public function get_languages() {
		if ( null !== $this->languages_cache ) {
			return $this->languages_cache;
		}

		$languages = $this->get_wpml_languages();

		if ( empty( $languages ) ) {
			$languages = $this->get_polylang_languages();
		}

		if ( empty( $languages ) ) {
			$languages = $this->get_translatepress_languages();
		}

		if ( empty( $languages ) ) {
			$locale      = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
			$languages[] = array(
				'code'       => $this->normalize_code( $locale ),
				'name'       => $locale,
				'is_default' => true,
			);
		}

		usort(
			$languages,
			static function ( $a, $b ) {
				$a_default = ! empty( $a['is_default'] ) ? 0 : 1;
				$b_default = ! empty( $b['is_default'] ) ? 0 : 1;
				return $a_default - $b_default;
			}
		);

		if ( did_action( 'wp' ) ) {
			$this->languages_cache = $languages;
		}

		return $languages;
	}

	public function is_multilingual() {
		return count( $this->get_languages() ) > 1;
	}

	public function get_default_language() {
		$default = apply_filters( 'wpml_default_language', null );
		if ( is_string( $default ) && '' !== $default ) {
			return $default;
		}

		if ( function_exists( 'pll_default_language' ) ) {
			$pll = pll_default_language();
			if ( is_string( $pll ) && '' !== $pll ) {
				return $pll;
			}
		}

		$trp = $this->get_translatepress_default_language();
		if ( '' !== $trp ) {
			return $trp;
		}

		$locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
		return $this->normalize_code( $locale );
	}

	public function get_current_language() {
		$lang = apply_filters( 'wpml_current_language', null );
		if ( is_string( $lang ) && '' !== $lang && 'all' !== $lang ) {
			return $lang;
		}

		if ( function_exists( 'pll_current_language' ) ) {
			$pll = pll_current_language();
			if ( is_string( $pll ) && '' !== $pll ) {
				return $pll;
			}
		}

		if ( ! empty( $GLOBALS['TRP_LANGUAGE'] ) && is_string( $GLOBALS['TRP_LANGUAGE'] ) ) {
			return $this->normalize_code( $GLOBALS['TRP_LANGUAGE'] );
		}

		return $this->get_default_language();
	}

	public function uses_post_translations() {
		return has_filter( 'wpml_object_id' ) || function_exists( 'pll_get_post' );
	}

	public function run_in_default_language( $callback ) {
		if ( ! $this->uses_post_translations() ) {
			return $callback();
		}

		$this->language_depth++;
		if ( 1 === $this->language_depth ) {
			$this->push_default_language();
		}

		try {
			return $callback();
		} finally {
			if ( 1 === $this->language_depth ) {
				$this->pop_default_language();
			}
			--$this->language_depth;
		}
	}

	public function source_product_id( $post_id ) {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 || ! $this->uses_post_translations() ) {
			return $post_id > 0 ? $post_id : 0;
		}

		$type = get_post_type( $post_id );
		if ( 'product' !== $type && 'product_variation' !== $type ) {
			return $post_id;
		}

		$lang = $this->get_default_language();
		if ( '' === $lang ) {
			return $post_id;
		}

		if ( has_filter( 'wpml_object_id' ) ) {
			$mapped = apply_filters( 'wpml_object_id', $post_id, $type, false, $lang );
			return $mapped ? (int) $mapped : 0;
		}

		if ( function_exists( 'pll_get_post' ) ) {
			$mapped = pll_get_post( $post_id, $lang );
			return $mapped ? (int) $mapped : 0;
		}

		return $post_id;
	}

	public function is_source_product( $post_id ) {
		if ( ! $this->uses_post_translations() ) {
			return true;
		}

		$post_id = (int) $post_id;
		if ( $post_id <= 0 ) {
			return false;
		}

		return $this->source_product_id( $post_id ) === $post_id;
	}

	private function push_default_language() {
		$default = $this->get_default_language();
		if ( '' === $default ) {
			return;
		}

		if ( has_filter( 'wpml_current_language' ) ) {
			$current             = apply_filters( 'wpml_current_language', null );
			$this->wpml_previous = ( is_string( $current ) && '' !== $current ) ? $current : null;
			$this->wpml_switched = true;
			do_action( 'wpml_switch_language', $default );
		}

		if ( ! function_exists( 'PLL' ) ) {
			return;
		}

		$pll = PLL();
		if ( ! is_object( $pll ) || ! isset( $pll->model ) || ! is_object( $pll->model ) || ! method_exists( $pll->model, 'get_language' ) ) {
			return;
		}

		$language = $pll->model->get_language( $default );
		if ( ! $language ) {
			return;
		}

		$this->pll_previous = isset( $pll->curlang ) ? $pll->curlang : false;
		$this->pll_switched = true;
		$pll->curlang       = $language;
	}

	private function pop_default_language() {
		if ( $this->wpml_switched ) {
			do_action( 'wpml_switch_language', $this->wpml_previous );
			$this->wpml_switched = false;
			$this->wpml_previous = null;
		}

		if ( ! $this->pll_switched || ! function_exists( 'PLL' ) ) {
			$this->pll_switched = false;
			$this->pll_previous = null;
			return;
		}

		$pll = PLL();
		if ( is_object( $pll ) ) {
			$pll->curlang = $this->pll_previous;
		}

		$this->pll_switched = false;
		$this->pll_previous = null;
	}

	public function get_front_string( $key ) {
		$lang      = $this->get_current_language();
		$cache_key = $key . '|' . $lang;

		if ( isset( $this->front_cache[ $cache_key ] ) ) {
			return $this->front_cache[ $cache_key ];
		}

		$result = $this->resolve_front_string( $key, $lang );

		if ( did_action( 'wp' ) ) {
			$this->front_cache[ $cache_key ] = $result;
		}

		return $result;
	}

	private function resolve_front_string( $key, $lang ) {
		$settings     = CX_Sidrena_Settings::instance();
		$base         = (string) $settings->get( $key );
		$default_lang = $this->get_default_language();

		if ( $lang !== $default_lang ) {
			$stored = $settings->get_i18n_value( $key, $lang );
			if ( '' !== $stored ) {
				return $stored;
			}

			$normalized = $this->normalize_code( $lang );
			if ( $normalized !== $lang ) {
				$stored = $settings->get_i18n_value( $key, $normalized );
				if ( '' !== $stored ) {
					return $stored;
				}
			}
		}

		$translated = apply_filters( 'wpml_translate_single_string', $base, self::CONTEXT, $key );

		if ( function_exists( 'pll__' ) ) {
			$pll = pll__( $base );
			if ( is_string( $pll ) && '' !== $pll ) {
				$translated = $pll;
			}
		} elseif ( function_exists( 'pll_translate_string' ) && is_string( $lang ) && '' !== $lang ) {
			$pll = pll_translate_string( $base, $lang );
			if ( is_string( $pll ) && '' !== $pll ) {
				$translated = $pll;
			}
		}

		if ( $translated === $base ) {
			$translated = $this->apply_gettext_default( $key, $base );
		}

		return apply_filters( 'sidrena_cijena_translate_string', $translated, $key, $lang );
	}

	private function apply_gettext_default( $key, $value ) {
		if ( 'prefix' === $key && CX_Sidrena_Settings::DEFAULT_PREFIX === $value ) {
			return __( 'Bazna cijena', 'cx-sidrena' );
		}

		if ( 'tooltip' === $key && CX_Sidrena_Settings::DEFAULT_TOOLTIP === $value ) {
			return __( 'Bazna cijena is the retail price that applied to this product on the stated day. It is shown next to the current price for comparison. It is not a sale price or the lowest price in the last 30 days.', 'cx-sidrena' );
		}

		return $value;
	}

	private function get_wpml_languages() {
		if ( ! has_filter( 'wpml_active_languages' ) ) {
			return array();
		}

		$raw = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) );
		if ( ! is_array( $raw ) || empty( $raw ) ) {
			return array();
		}

		$default = apply_filters( 'wpml_default_language', null );
		$out     = array();

		foreach ( $raw as $code => $info ) {
			$code = is_string( $code ) ? $code : '';
			if ( '' === $code ) {
				continue;
			}

			$name = $code;
			if ( is_array( $info ) ) {
				if ( ! empty( $info['native_name'] ) ) {
					$name = (string) $info['native_name'];
				} elseif ( ! empty( $info['translated_name'] ) ) {
					$name = (string) $info['translated_name'];
				}
			}

			$out[] = array(
				'code'       => $code,
				'name'       => $name,
				'is_default' => (string) $code === (string) $default,
			);
		}

		return $out;
	}

	private function get_polylang_languages() {
		if ( ! function_exists( 'pll_languages_list' ) ) {
			return array();
		}

		$slugs = pll_languages_list( array( 'fields' => 'slug' ) );
		if ( ! is_array( $slugs ) || empty( $slugs ) ) {
			return array();
		}

		$names   = function_exists( 'pll_languages_list' ) ? pll_languages_list( array( 'fields' => 'name' ) ) : array();
		$default = function_exists( 'pll_default_language' ) ? (string) pll_default_language() : '';
		$out     = array();

		foreach ( array_values( $slugs ) as $index => $slug ) {
			$slug = (string) $slug;
			$out[] = array(
				'code'       => $slug,
				'name'       => ( is_array( $names ) && isset( $names[ $index ] ) ) ? (string) $names[ $index ] : $slug,
				'is_default' => $slug === $default,
			);
		}

		return $out;
	}

	private function get_translatepress_default_language() {
		$trp = get_option( 'trp_settings', array() );
		if ( ! is_array( $trp ) || empty( $trp['default-language'] ) || ! is_string( $trp['default-language'] ) ) {
			return '';
		}

		return $this->normalize_code( $trp['default-language'] );
	}

	private function get_translatepress_languages() {
		$trp = get_option( 'trp_settings', array() );
		if ( ! is_array( $trp ) ) {
			return array();
		}

		$published = array();
		if ( ! empty( $trp['publish-languages'] ) && is_array( $trp['publish-languages'] ) ) {
			$published = $trp['publish-languages'];
		} elseif ( ! empty( $trp['translation-languages'] ) && is_array( $trp['translation-languages'] ) ) {
			$published = $trp['translation-languages'];
		}

		if ( empty( $published ) ) {
			return array();
		}

		$default = $this->get_translatepress_default_language();
		$labels  = isset( $trp['language-names'] ) && is_array( $trp['language-names'] ) ? $trp['language-names'] : array();
		$out     = array();

		foreach ( $published as $code ) {
			$code = $this->normalize_code( (string) $code );
			if ( '' === $code ) {
				continue;
			}

			$out[] = array(
				'code'       => $code,
				'name'       => isset( $labels[ $code ] ) ? (string) $labels[ $code ] : $code,
				'is_default' => $code === $default,
			);
		}

		return $out;
	}

	public function normalize_code( $code ) {
		$code = strtolower( str_replace( '-', '_', trim( (string) $code ) ) );
		if ( strlen( $code ) >= 2 ) {
			return substr( $code, 0, 2 );
		}

		return $code;
	}
}
