<?php
/**
 * What the public price list is made of, as one hash (CX-SID-71).
 *
 * A price written straight into the database (an ERP sync, an import plugin, SQL) passes no WooCommerce hook, so no
 * build is queued and the price list would wait for 00:05. The tick (CX_Sidrena_Export::run_tick(), every 15 minutes)
 * compares this hash with the one the last build saved and queues a build when they differ. A build that finds
 * nothing changed writes no new file (CX-SID-27).
 *
 * Read with direct SQL, products in blocks of BLOCK by ID, each row hashed as it comes: no product objects and no
 * update_meta_cache(), so memory stays flat on a big shop (Argus U2, CX-SID-215). Only the keys and options the price
 * list is built from, by name: never all of a product's meta (_edit_lock, caches) and never cx_sidrena_%, because what
 * the build itself or a visitor writes (the public file's option, the lock, the cache list, cron times) would change the
 * hash every time and queue a build every 15 minutes (C71-noise). Every SELECT is ordered by a unique key, so the row
 * order of MySQL cannot change the hash.
 *
 * Not in it, so not seen before 00:05: a product's slug (the link in the HTML table; Rook, Q2), data other plugins keep
 * in their own tables (WPML, role prices, discounts), and changes that only time brings (a sale's start or end, the
 * 30-day window), which WooCommerce's own cron and 00:05 already cover.
 *
 * @package CX_Sidrena
 */

defined( 'ABSPATH' ) || exit;

/**
 * Fingerprint of the price list's inputs.
 */
final class CX_Sidrena_Fingerprint {

	/** The hash the last build was made from (autoload no). */
	const OPTION = 'cx_sidrena_fp';

	/** Products read per block. */
	const BLOCK = 500;

	/**
	 * Product meta read by name, besides the barcode keys of CX_Sidrena_Feed_Rows::OTHER_CODE_KEYS: prices and the sale's
	 * dates, stock, SKU, tax, the attributes a size's name is made of (CX-SID-173), and the products of a group.
	 */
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

	/** Product meta read by prefix: ours (bazna, date, unit, codes, brand, service) and a size's attribute values. */
	const META_PREFIXES = array( '_sidrena', '_cx_sidrena', '_bazna', 'attribute_' );

	/** Under a prefix, but not what the price list shows: the price history behind the lowest price in 30 days. */
	const META_SKIP = array( '_bazna_povijest' );

	/** Taxonomies whose terms (name, slug, parent) count; with the brand taxonomy of the settings and every pa_*. */
	const TAXONOMIES = array( 'product_cat', 'product_type', 'product_visibility', 'product_brand' );

	/**
	 * Options, by name. Ours that the price list is made of, and WooCommerce's and WordPress's that change what it shows:
	 * tax and prices, the store address (the file name without an address of its own), the category Dates fall back to,
	 * the shop's name and its links.
	 */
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

	/**
	 * The hash of everything the price list is made of now.
	 *
	 * @return string sha256 hex, or '' when a query failed (then nothing is decided on it).
	 */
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
			$posts = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_type, post_status, post_parent, post_password, post_title, post_date, post_date_gmt, menu_order FROM {$wpdb->posts} WHERE post_type IN ('product','product_variation') AND ID > %d ORDER BY ID LIMIT %d", $last, self::BLOCK ), ARRAY_N ); // phpcs:ignore WordPress.DB
			$add( 'p', $posts );
			if ( ! is_array( $posts ) || array() === $posts ) {
				break;
			}
			$ids  = array_map( 'intval', wp_list_pluck( $posts, 0 ) );
			$last = (int) end( $ids );
			$in   = implode( ',', $ids );
			$add( 'm', $wpdb->get_results( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN ($in) AND $meta_where ORDER BY post_id, meta_key, meta_id", ARRAY_N ) ); // phpcs:ignore WordPress.DB
			$add( 'r', $wpdb->get_results( "SELECT tr.object_id, tt.taxonomy, tt.term_id FROM {$wpdb->term_relationships} tr INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id IN ($in) ORDER BY tr.object_id, tr.term_taxonomy_id", ARRAY_N ) ); // phpcs:ignore WordPress.DB
		} while ( count( $posts ) === self::BLOCK );

		$taxes = self::TAXONOMIES;
		$brand = class_exists( 'CX_Sidrena_Settings' ) ? (string) CX_Sidrena_Settings::instance()->get( 'brand_taxonomy', '' ) : '';
		if ( '' !== $brand ) {
			$taxes[] = $brand;
		}
		$add( 't', $wpdb->get_results( $wpdb->prepare( "SELECT tt.term_taxonomy_id, tt.term_id, tt.taxonomy, tt.parent, t.name, t.slug FROM {$wpdb->term_taxonomy} tt INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id WHERE tt.taxonomy IN (" . implode( ',', array_map( array( __CLASS__, 'quote' ), array_unique( $taxes ) ) ) . ') OR tt.taxonomy LIKE %s ORDER BY tt.term_taxonomy_id', $wpdb->esc_like( 'pa_' ) . '%' ), ARRAY_N ) ); // phpcs:ignore WordPress.DB

		$add( 'o', $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN (" . implode( ',', array_map( array( __CLASS__, 'quote' ), self::OPTIONS ) ) . ') ORDER BY option_name', ARRAY_N ) ); // phpcs:ignore WordPress.DB

		// Tax rates and where they apply: only with WooCommerce, whose tables they are.
		if ( class_exists( 'CX_Sidrena_Plugin' ) && CX_Sidrena_Plugin::woocommerce_active() ) {
			$add( 'x', $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}woocommerce_tax_rates ORDER BY tax_rate_id", ARRAY_N ) ); // phpcs:ignore WordPress.DB
			$add( 'l', $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}woocommerce_tax_rate_locations ORDER BY location_id", ARRAY_N ) ); // phpcs:ignore WordPress.DB
		}
		$wpdb->suppress_errors( $suppress );

		return $ok ? hash_final( $hash ) : '';
	}

	/**
	 * The hash the last build saved, '' when none.
	 *
	 * @return string
	 */
	public static function stored() {
		$value = get_option( self::OPTION, '' );

		return is_string( $value ) ? $value : '';
	}

	/**
	 * Keep the hash a build was made from.
	 *
	 * @param string $hash compute()'s result.
	 */
	public static function save( $hash ) {
		if ( '' !== $hash && self::stored() !== $hash ) {
			update_option( self::OPTION, $hash, false );
		}
	}

	/**
	 * One SQL string literal.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function quote( $value ) {
		global $wpdb;

		return $wpdb->prepare( '%s', (string) $value );
	}
}
