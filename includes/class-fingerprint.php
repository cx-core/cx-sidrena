<?php

defined( 'ABSPATH' ) || exit;

final class CX_Sidrena_Fingerprint {

	const OPTION = 'cx_sidrena_fp';

	const BLOCK = 500;

	const META_KEYS = array(
		'_price',
		'_regular_price',
		'_sale_price',
		'_sale_price_dates_from',
		'_sale_price_dates_to',
		'_stock',
		'_stock_status',
		'_manage_stock',
		'_backorders',
		'_sku',
		'_tax_status',
		'_tax_class',
		'_product_attributes',
		'_children',
	);

	const META_PREFIXES = array( '_sidrena', '_cx_sidrena', '_bazna', 'attribute_' );

	const META_SKIP = array( '_bazna_povijest' );

	const TAXONOMIES = array( 'product_cat', 'product_type', 'product_visibility', 'product_brand' );

	const OPTIONS = array(
		'cx_sidrena_settings',
		'cx_sidrena_dates',
		'cx_sidrena_catalog',
		'cx_sidrena_poslovnice',
		'cx_sidrena_upit',
		'cx_sidrena_display_ours',
		'cx_sidrena_n30_display',
		'woocommerce_prices_include_tax',
		'woocommerce_tax_display_shop',
		'woocommerce_calc_taxes',
		'woocommerce_tax_based_on',
		'woocommerce_tax_round_at_subtotal',
		'woocommerce_default_country',
		'woocommerce_currency',
		'woocommerce_currency_pos',
		'woocommerce_price_num_decimals',
		'woocommerce_price_decimal_sep',
		'woocommerce_price_thousand_sep',
		'woocommerce_manage_stock',
		'woocommerce_hide_out_of_stock_items',
		'woocommerce_store_address',
		'woocommerce_store_address_2',
		'woocommerce_store_postcode',
		'woocommerce_store_city',
		'default_product_cat',
		'blogname',
		'home',
		'permalink_structure',
	);

	public static function compute() {
		global $wpdb;

		$hash = hash_init( 'sha256' );
		$ok   = true;
		$add  = static function ( $tag, $rows ) use ( $hash, &$ok ) {
			if ( ! is_array( $rows ) ) {
				$ok = false;
				return;
			}
			foreach ( $rows as $row ) {
				hash_update( $hash, $tag . "\x1f" . implode( "\x1f", array_map( 'strval', (array) $row ) ) . "\x1e" );
			}
		};

		$keys = array_values( array_unique( array_merge( self::META_KEYS, CX_Sidrena_Feed_Rows::OTHER_CODE_KEYS ) ) );
		$like = array();
		foreach ( self::META_PREFIXES as $prefix ) {
			$like[] = $wpdb->prepare( 'meta_key LIKE %s', $wpdb->esc_like( $prefix ) . '%' );
		}
		$in_keys = implode( ',', array_map( array( __CLASS__, 'quote' ), $keys ) );
		$skip    = implode( ',', array_map( array( __CLASS__, 'quote' ), self::META_SKIP ) );
		$meta_where = "( meta_key IN ($in_keys) OR " . implode( ' OR ', $like ) . " ) AND meta_key NOT IN ($skip)";

		$suppress = $wpdb->suppress_errors( true );
		$last     = 0;
		do {
			$posts = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_type, post_status, post_parent, post_password, post_title, post_date, post_date_gmt, menu_order FROM {$wpdb->posts} WHERE post_type IN ('product','product_variation') AND ID > %d ORDER BY ID LIMIT %d", $last, self::BLOCK ), ARRAY_N );
			$add( 'p', $posts );
			if ( ! is_array( $posts ) || array() === $posts ) {
				break;
			}
			$ids  = array_map( 'intval', wp_list_pluck( $posts, 0 ) );
			$last = (int) end( $ids );
			$in   = implode( ',', $ids );
			$add( 'm', $wpdb->get_results( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN ($in) AND $meta_where ORDER BY post_id, meta_key, meta_id", ARRAY_N ) );
			$add( 'r', $wpdb->get_results( "SELECT tr.object_id, tt.taxonomy, tt.term_id FROM {$wpdb->term_relationships} tr INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id IN ($in) ORDER BY tr.object_id, tr.term_taxonomy_id", ARRAY_N ) );
		} while ( count( $posts ) === self::BLOCK );

		$taxes = self::TAXONOMIES;
		$brand = class_exists( 'CX_Sidrena_Settings' ) ? (string) CX_Sidrena_Settings::instance()->get( 'brand_taxonomy', '' ) : '';
		if ( '' !== $brand ) {
			$taxes[] = $brand;
		}
		$add( 't', $wpdb->get_results( $wpdb->prepare( "SELECT tt.term_taxonomy_id, tt.term_id, tt.taxonomy, tt.parent, t.name, t.slug FROM {$wpdb->term_taxonomy} tt INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id WHERE tt.taxonomy IN (" . implode( ',', array_map( array( __CLASS__, 'quote' ), array_unique( $taxes ) ) ) . ') OR tt.taxonomy LIKE %s ORDER BY tt.term_taxonomy_id', $wpdb->esc_like( 'pa_' ) . '%' ), ARRAY_N ) );

		$lists = array();
		foreach ( CX_Sidrena_Data_Store::LISTS as $list => $def ) {
			if ( CX_Sidrena_Data_Store::where_now( $list )['table'] ) {
				$lists[ $def['option'] ] = $list;
			}
		}
		$names = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name IN (" . implode( ',', array_map( array( __CLASS__, 'quote' ), self::OPTIONS ) ) . ') ORDER BY option_name' );
		$plain = array_values( array_diff( self::OPTIONS, array_keys( $lists ) ) );
		$found = $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN (" . implode( ',', array_map( array( __CLASS__, 'quote' ), $plain ) ) . ')', ARRAY_N );
		if ( ! is_array( $names ) || ! is_array( $found ) ) {
			$ok = false;
		} else {
			$value = array();
			foreach ( $found as $o ) {
				$value[ $o[0] ] = $o[1];
			}
			$found = null;
			foreach ( $names as $name ) {
				if ( isset( $lists[ $name ] ) ) {
					hash_update( $hash, 'o' . "\x1f" . $name . "\x1f" );
					$ok = CX_Sidrena_Data_Store::stream(
						$lists[ $name ],
						static function ( $piece ) use ( $hash ) {
							hash_update( $hash, $piece );
						}
					) && $ok;
					hash_update( $hash, "\x1e" );
				} elseif ( array_key_exists( $name, $value ) ) {
					$add( 'o', array( array( $name, $value[ $name ] ) ) );
				}
			}
			$value = null;
		}

		if ( class_exists( 'CX_Sidrena_Plugin' ) && CX_Sidrena_Plugin::woocommerce_active() ) {
			$add( 'x', $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}woocommerce_tax_rates ORDER BY tax_rate_id", ARRAY_N ) );
			$add( 'l', $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}woocommerce_tax_rate_locations ORDER BY location_id", ARRAY_N ) );
		}
		$wpdb->suppress_errors( $suppress );

		return $ok ? hash_final( $hash ) : '';
	}

	public static function stored() {
		$value = get_option( self::OPTION, '' );
		if ( ! is_string( $value ) ) {
			return '';
		}

		return $value;
	}

	public static function save( $hash ) {
		if ( '' !== $hash && self::stored() !== $hash ) {
			update_option( self::OPTION, $hash, false );
		}
	}

	private static function quote( $value ) {
		global $wpdb;

		return $wpdb->prepare( '%s', (string) $value );
	}
}
