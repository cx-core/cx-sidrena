<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Feed_Rows {

	const META_MARKA  = '_cx_sidrena_marka';
	const META_EAN    = '_cx_sidrena_ean';
	const META_BARKOD = '_cx_sidrena_barkod';

	const OTHER_CODE_KEYS = array( '_global_unique_id', '_gtin', '_ean', '_upc', '_isbn', '_barcode', 'barcode', '_alg_ean', '_wpm_gtin_code', 'hwp_product_gtin' );

	const META_BATCH = 25;

	private static $instance = null;

	private $id_codes_taken = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function collect_rows( $missing_only = false, $public = false, $only_ids = null, $catalog_scope = null ) {
		$this->id_codes_taken = null;
		$collect              = function () use ( $missing_only, $public, $only_ids, $catalog_scope ) {
			return CX_Sidrena_I18n::instance()->run_in_default_language(
				function () use ( $missing_only, $public, $only_ids, $catalog_scope ) {
					return $this->collect_rows_now( $missing_only, $public, $only_ids, $catalog_scope );
				}
			);
		};

		if ( ! $public ) {
			return $collect();
		}

		return $this->finish_public_rows( self::as_visitor( $collect ) );
	}

	public static function as_visitor( $callback ) {
		$who = get_current_user_id();
		if ( 0 === $who ) {
			return $callback();
		}

		wp_set_current_user( 0 );
		try {
			return $callback();
		} finally {
			wp_set_current_user( $who );
		}
	}

	public function finish_public_rows( $rows ) {
		$out = array();
		foreach ( $rows as $row ) {
			if ( '' === trim( isset( $row['maloprodajna_cijena'] ) ? (string) $row['maloprodajna_cijena'] : '' ) ) {
				continue;
			}

			if ( '' === trim( isset( $row['sidrena_cijena'] ) ? (string) $row['sidrena_cijena'] : '' ) ) {
				$row['sidrena_datum'] = '';
			}

			$oblik                = isset( $row['naziv_posebnog_oblika'] ) ? trim( (string) $row['naziv_posebnog_oblika'] ) : '';
			$row['poseban_oblik'] = '' !== $oblik ? 'da' : 'ne';

			$out[] = $row;
		}

		return $out;
	}

	private function collect_rows_now( $missing_only = false, $public = false, $only_ids = null, $catalog_scope = null ) {
		if ( ! CX_Sidrena_Plugin::woocommerce_active() ) {
			$assigned = array();
			if ( is_string( $catalog_scope ) && '' !== $catalog_scope ) {
				$places   = CX_Sidrena_Poslovnice::instance();
				$outlet   = $places->get_by_oznaka( $catalog_scope );
				$assigned = ( is_array( $outlet ) && isset( $outlet['products'] ) ) ? $outlet['products'] : array();
				if ( is_array( $outlet ) && 'svi' === $places->dodjela( $outlet ) ) {
					$assigned = array();
					foreach ( CX_Sidrena_Catalog::instance()->to_export_rows_for( false, false, '', array_keys( $places->assigned_ids_lookup() ) ) as $row ) {
						$assigned[] = (string) $row['id'];
					}
				}
			} elseif ( is_string( $catalog_scope ) && '' === $catalog_scope ) {
				$assigned = array_keys( CX_Sidrena_Poslovnice::instance()->assigned_ids_lookup() );
			}

			return CX_Sidrena_Catalog::instance()->to_export_rows_for( $missing_only, $public, $catalog_scope, $assigned );
		}

		if ( is_array( $only_ids ) ) {
			$rows = $this->collect_rows_for_ids( $only_ids, $missing_only, $public );
			if ( is_string( $catalog_scope ) && '' !== $catalog_scope ) {
				$rows = $this->apply_outlet_dostupnost( $rows, $catalog_scope );
			}
			$this->append_extra_catalog_rows( $rows, $missing_only, $public, $catalog_scope, $only_ids );
			return $rows;
		}

		$rows = $this->collect_woo_rows( $missing_only, $public );
		if ( is_string( $catalog_scope ) && '' !== $catalog_scope ) {
			$rows = $this->apply_outlet_dostupnost( $rows, $catalog_scope );
		}
		$this->append_extra_catalog_rows( $rows, $missing_only, $public, $catalog_scope, null );

		return $rows;
	}

	public function collect_woo_rows( $missing_only, $public ) {
		$meta = CX_Sidrena_Product_Meta::instance();
		$rows = array();
		$page = 1;
		$lang = $this->polylang_catalog_lang();

		$forward_lang = static function ( $args, $query_vars ) {
			if ( isset( $query_vars['lang'] ) && is_string( $query_vars['lang'] ) && '' !== $query_vars['lang'] ) {
				$args['lang'] = $query_vars['lang'];
			}

			return $args;
		};

		if ( '' !== $lang ) {
			add_filter( 'woocommerce_product_data_store_cpt_get_products_query', $forward_lang, 10, 2 );
		}

		try {
			while ( true ) {
				$query = array(
					'status'  => $public ? array( 'publish' ) : array( 'publish', 'private', 'draft', 'pending' ),
					'type'    => array( 'simple', 'variable', 'external', 'subscription', 'variable-subscription' ),
					'limit'   => CX_Sidrena_Export::BATCH_SIZE,
					'page'    => $page,
					'return'  => 'ids',
					'orderby' => 'ID',
					'order'   => 'ASC',
				);
				if ( '' !== $lang ) {
					$query['lang'] = $lang;
				}

				$ids = wc_get_products( $query );

				if ( empty( $ids ) ) {
					break;
				}

				foreach ( array_chunk( $ids, self::META_BATCH ) as $chunk ) {
					update_meta_cache( 'post', $chunk );

					foreach ( $chunk as $product_id ) {
						$product = wc_get_product( $product_id );
						if ( ! $product ) {
							continue;
						}

						if ( $product->is_type( 'variable' ) || $product->is_type( 'variable-subscription' ) ) {
							$children = $product->get_children();
							if ( ! empty( $children ) ) {
								update_meta_cache( 'post', $children );
							}
							foreach ( $children as $variation_id ) {
								$variation = wc_get_product( $variation_id );
								if ( $variation ) {
									$this->maybe_add_row( $rows, $variation, $meta, $missing_only, $public );
								}
							}
							$this->forget_meta( $children );
							continue;
						}

						$this->maybe_add_row( $rows, $product, $meta, $missing_only, $public );
					}

					$this->forget_meta( $chunk );
				}

				if ( count( $ids ) < CX_Sidrena_Export::BATCH_SIZE ) {
					break;
				}

				++$page;
			}

			return $rows;
		} finally {
			if ( '' !== $lang ) {
				remove_filter( 'woocommerce_product_data_store_cpt_get_products_query', $forward_lang, 10 );
			}
		}
	}

	public function append_extra_catalog_rows( &$rows, $missing_only, $public, $catalog_scope = null, $assigned_ids = null ) {
		if ( ! CX_Sidrena_Plugin::woocommerce_active() ) {
			return;
		}

		$catalog = CX_Sidrena_Catalog::instance();
		if ( null === $catalog_scope ) {
			$extra = $catalog->to_export_rows( $missing_only, $public );
		} else {
			$extra = $catalog->to_export_rows_for( $missing_only, $public, $catalog_scope, array() );
		}

		foreach ( $extra as $row ) {
			if ( $public && isset( $row['id'] ) && '' !== (string) $row['id'] ) {
				$row['id'] = 'd' . $row['id'];
			}
			unset( $row['poslovnica'] );
			$rows[] = $row;
		}
	}

	public function filter_rows_by_ids( $rows, $only_ids ) {
		if ( ! is_array( $only_ids ) ) {
			return $rows;
		}

		$lookup = array();
		foreach ( $only_ids as $id ) {
			$id = preg_replace( '/\D/', '', (string) $id );
			if ( is_string( $id ) && '' !== $id ) {
				$lookup[ $id ] = true;
			}
		}

		if ( array() === $lookup ) {
			return array();
		}

		$out = array();
		foreach ( $rows as $row ) {
			$id = isset( $row['id'] ) ? (string) $row['id'] : '';
			if ( '' !== $id && isset( $lookup[ $id ] ) ) {
				$out[] = $row;
			}
		}

		return $out;
	}

	public function collect_rows_for_ids( $only_ids, $missing_only, $public ) {
		$i18n   = CX_Sidrena_I18n::instance();
		$lookup = array();
		foreach ( $only_ids as $id ) {
			$source = $i18n->source_product_id( (int) absint( $id ) );
			if ( $source > 0 ) {
				$lookup[ (string) $source ] = true;
			}
		}

		if ( array() === $lookup ) {
			return array();
		}

		$meta = CX_Sidrena_Product_Meta::instance();
		$rows = array();
		$seen = array();

		foreach ( array_chunk( array_map( 'intval', array_keys( $lookup ) ), self::META_BATCH ) as $chunk ) {
			update_meta_cache( 'post', $chunk );
			$parents = array();

			foreach ( $chunk as $id ) {
				$product = wc_get_product( $id );
				if ( ! $product ) {
					continue;
				}

				if ( $product->is_type( 'variable' ) || $product->is_type( 'variable-subscription' ) ) {
					$children = $product->get_children();
					if ( ! empty( $children ) ) {
						update_meta_cache( 'post', $children );
					}
					foreach ( $children as $variation_id ) {
						$variation_id = (int) $variation_id;
						if ( isset( $seen[ $variation_id ] ) ) {
							continue;
						}
						$seen[ $variation_id ] = true;
						$variation             = wc_get_product( $variation_id );
						if ( $variation ) {
							$this->maybe_add_row( $rows, $variation, $meta, $missing_only, $public );
						}
					}
					$this->forget_meta( $children );
					continue;
				}

				if ( $product->get_parent_id() ) {
					$parents[] = (int) $product->get_parent_id();
				}
				$product_id = (int) $product->get_id();
				if ( isset( $seen[ $product_id ] ) ) {
					continue;
				}
				$seen[ $product_id ] = true;
				$this->maybe_add_row( $rows, $product, $meta, $missing_only, $public );
			}

			$this->forget_meta( array_merge( $chunk, $parents ) );
		}

		return $rows;
	}

	private function forget_meta( $ids ) {
		if ( array() !== $ids ) {
			wp_cache_delete_multiple( array_map( 'intval', $ids ), 'post_meta' );
		}
	}

	public function maybe_add_row( &$rows, $product, $meta, $missing_only, $public = false ) {
		if ( ! CX_Sidrena_I18n::instance()->is_source_product( $product->get_id() ) ) {
			return;
		}

		if ( $public && ! $this->include_in_public_feed( $product ) ) {
			return;
		}

		$sidrena = $meta->get_price( $product->get_id() );

		if ( $missing_only && '' !== $sidrena ) {
			return;
		}

		$row = array(
			'naziv'           => $this->feed_naziv( $product ),
			'sku'             => $this->sifra( $product ),
			'cijena_redovna'  => (string) $product->get_regular_price(),
			'cijena_akcijska' => (string) $product->get_sale_price(),
			'sidrena_cijena'  => $sidrena,
			'vrsta'           => CX_Sidrena_Product_Fields::is_service( $product ) ? 'usluga' : 'proizvod',
			'sidrena_datum'   => $meta->get_display_date( $product->get_id() ),
		);

		if ( $public ) {
			$row['id']                     = (string) $product->get_id();
			$row['url']                    = (string) get_permalink( $product->get_id() );
			$codes                         = $this->product_codes( $product );
			$row['barkod']                 = $codes['barkod'];
			$row['ean_barkod']             = $codes['ean_barkod'];
			$row['marka']                  = CX_Sidrena_Settings::instance()->product_marka( $product );
			$row['dostupnost']             = $this->product_dostupnost( $product );
			$unit = $meta->unit_price( $product );
			if ( null !== $unit ) {
				$row['neto_kolicina']         = $unit['neto'];
				$row['jedinica_mjere']        = $unit['jm'];
				$row['cijena_jedinice_mjere'] = $this->format_feed_amount( $unit['amount'] );
			} else {
				$row['jedinica_mjere']        = $meta->get_jedinica( $product->get_id() );
				$row['cijena_jedinice_mjere'] = $this->format_feed_amount( $meta->get_price_to_display( $product, $meta->get_jedinica_cijena( $product->get_id() ) ) );
			}
			$row['maloprodajna_cijena']    = $this->format_feed_amount( $meta->get_price_to_display( $product, $this->active_raw_price( $product ) ) );
			$row['naziv_posebnog_oblika']  = $meta->public_oblik_name( $product );
			$row['sidrena_cijena']         = $this->format_feed_amount( $meta->get_price_to_display( $product, $sidrena ) );
		} else {
			$row['woo_id'] = (string) $product->get_id();
		}

		$rows[] = $row;
	}

	public function feed_naziv( $product ) {
		$name = wp_strip_all_tags( $product->get_name() );

		if ( ! $product->is_type( 'variation' ) ) {
			return $name;
		}

		$parent_id = $product->get_parent_id();
		$base      = $parent_id ? wp_strip_all_tags( (string) get_post_field( 'post_title', $parent_id ) ) : '';
		if ( '' === $base ) {
			return $name;
		}

		$suffix = function_exists( 'wc_get_formatted_variation' )
			? trim( wp_strip_all_tags( wc_get_formatted_variation( $product, true, false ) ) )
			: '';

		if ( '' === $suffix ) {
			return $base;
		}

		$found = 1 === preg_match( '//u', $suffix )
			? preg_match( '/(?<![\p{L}\p{N}])(?<!\p{N}[.,])' . preg_quote( $suffix, '/' ) . '(?![\p{L}\p{N}])(?![.,]\p{N})/u', $base )
			: false;
		if ( false === $found ) {
			$found = false !== strpos( $base, $suffix );
		}

		if ( $found ) {
			return $base;
		}

		return $base . ' - ' . $suffix;
	}

	public function sifra( $product ) {
		$sku = (string) $product->get_sku();
		if ( '' !== $sku ) {
			return $sku;
		}

		$code  = 'ID-' . (int) $product->get_id();
		$taken = $this->id_codes_taken();

		return isset( $taken[ strtolower( $code ) ] ) ? '' : $code;
	}

	public function admin_sifra( $product ) {
		if ( ! $product instanceof WC_Product_Variation || '' !== (string) $product->get_sku( 'edit' ) ) {
			return $this->sifra( $product );
		}

		$code  = 'ID-' . (int) $product->get_id();
		$taken = $this->id_codes_taken();

		return isset( $taken[ strtolower( $code ) ] ) ? '' : $code;
	}

	private function id_codes_taken() {
		if ( null !== $this->id_codes_taken ) {
			return $this->id_codes_taken;
		}

		global $wpdb;
		$skus = $wpdb->get_col(
			"SELECT pm.meta_value FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			WHERE pm.meta_key = '_sku' AND LOWER( pm.meta_value ) LIKE 'id-%' AND p.post_type IN ('product','product_variation')
			AND p.post_status NOT IN ('" . implode( "','", CX_Sidrena_Import::NOT_MATCHED ) . "')"
		);
		$this->id_codes_taken = array();
		foreach ( (array) $skus as $sku ) {
			if ( 1 === preg_match( '/^id-\d+$/iD', (string) $sku ) ) {
				$this->id_codes_taken[ strtolower( (string) $sku ) ] = true;
			}
		}

		return $this->id_codes_taken;
	}

	public function product_codes( $product, $ours = null ) {
		$id    = (int) $product->get_id();
		$woo   = method_exists( $product, 'get_global_unique_id' ) ? $this->clean_barcode( $product->get_global_unique_id() ) : '';
		$other = array();
		foreach ( self::OTHER_CODE_KEYS as $key ) {
			$code = $this->clean_barcode( get_post_meta( $id, $key, true ) );
			if ( '' !== $code ) {
				$other[] = $code;
			}
		}

		$ean = '';
		$mine = static function ( $field, $key ) use ( $ours, $id ) {
			return is_array( $ours ) && array_key_exists( $field, $ours ) ? (string) $ours[ $field ] : get_post_meta( $id, $key, true );
		};

		foreach ( array_merge( array( $woo, $this->clean_barcode( $mine( 'ean', self::META_EAN ) ) ), $other ) as $code ) {
			if ( self::is_ean( $code ) ) {
				$ean = $code;
				break;
			}
		}

		$barkod = $this->clean_barcode( $mine( 'barkod', self::META_BARKOD ) );
		if ( '' === $barkod ) {
			foreach ( array_merge( array( $woo ), $other ) as $code ) {
				if ( '' !== $code && ! self::is_ean( $code ) ) {
					$barkod = $code;
					break;
				}
			}
		}
		if ( self::same_number( $barkod, $ean ) ) {
			$barkod = '';
		}

		$codes = apply_filters(
			'sidrena_cijena_product_codes',
			array(
				'barkod'     => $barkod,
				'ean_barkod' => $ean,
			),
			$product
		);

		return array(
			'barkod'     => is_array( $codes ) && isset( $codes['barkod'] ) ? (string) $codes['barkod'] : $barkod,
			'ean_barkod' => is_array( $codes ) && isset( $codes['ean_barkod'] ) ? (string) $codes['ean_barkod'] : $ean,
		);
	}

	public static function is_ean( $code ) {
		return 1 === preg_match( '/^(?:\d{8}|\d{13})$/D', (string) $code );
	}

	public static function same_number( $a, $b ) {
		$a = (string) $a;
		$b = (string) $b;
		if ( '' === $a || '' === $b ) {
			return false;
		}
		if ( ctype_digit( $a ) && ctype_digit( $b ) ) {
			return ltrim( $a, '0' ) === ltrim( $b, '0' );
		}

		return $a === $b;
	}

	public function clean_barcode( $raw ) {
		$value = is_scalar( $raw ) ? preg_replace( '/\s+/', '', (string) $raw ) : '';
		if ( ! is_string( $value ) || '' === $value ) {
			return '';
		}

		return sanitize_text_field( $value );
	}

	public function product_dostupnost( $product ) {
		$value = $product->is_in_stock() ? 'dostupno' : 'nedostupno';

		$value = apply_filters( 'sidrena_cijena_product_dostupnost', $value, $product );

		return 'nedostupno' === $value ? 'nedostupno' : 'dostupno';
	}

	public function active_raw_price( $product ) {
		if ( $product->is_on_sale() ) {
			$sale = (string) $product->get_sale_price();
			if ( '' !== $sale ) {
				return $sale;
			}
		}

		$regular = (string) $product->get_regular_price();
		if ( '' !== $regular ) {
			return $regular;
		}

		return (string) $product->get_price();
	}

	public function format_feed_amount( $amount ) {
		if ( null === $amount || '' === $amount ) {
			return '';
		}

		$decimals = function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2;
		return number_format( (float) $amount, $decimals, '.', '' );
	}

	public function include_in_public_feed( $product ) {
		if ( ! $product instanceof WC_Product || 'publish' !== $product->get_status() ) {
			return false;
		}

		$post = get_post( $product->get_id() );
		if ( $post instanceof WP_Post && '' !== (string) $post->post_password ) {
			return false;
		}

		$parent_id = $product->get_parent_id();
		if ( $parent_id ) {
			$parent_post = get_post( $parent_id );
			if ( ! $parent_post instanceof WP_Post || 'publish' !== $parent_post->post_status || '' !== (string) $parent_post->post_password ) {
				return false;
			}

			$parent = wc_get_product( $parent_id );
			if ( $parent instanceof WC_Product && 'hidden' === $parent->get_catalog_visibility() ) {
				return $product->is_purchasable();
			}

			return true;
		}

		return 'hidden' !== $product->get_catalog_visibility() || $product->is_purchasable();
	}

	public function collect_public_by_scope() {
		$bundle = self::as_visitor(
			function () {
				return CX_Sidrena_I18n::instance()->run_in_default_language(
					function () {
						return $this->collect_public_by_scope_now();
					}
				);
			}
		);

		$bundle['webshop'] = $this->finish_public_rows( $bundle['webshop'] );
		foreach ( $bundle['outlets'] as $oznaka => $rows ) {
			$bundle['outlets'][ $oznaka ] = $this->finish_public_rows( $rows );
		}

		return $bundle;
	}

	private function collect_public_by_scope_now() {
		if ( ! CX_Sidrena_Plugin::woocommerce_active() ) {
			$web     = $this->collect_rows( false, true, null, '' );
			$outlets = array();
			foreach ( CX_Sidrena_Poslovnice::instance()->with_products() as $outlet ) {
				$outlets[ $outlet['oznaka'] ] = $this->collect_rows( false, true, isset( $outlet['products'] ) ? $outlet['products'] : array(), $outlet['oznaka'] );
			}

			return array(
				'webshop' => $web,
				'outlets' => $outlets,
			);
		}

		$woo = $this->collect_woo_rows( false, true );

		$web = $woo;
		$this->append_extra_catalog_rows( $web, false, true, '' );

		$places  = CX_Sidrena_Poslovnice::instance();
		$outlets = array();
		foreach ( $places->with_products() as $outlet ) {
			$ids  = isset( $outlet['products'] ) ? $outlet['products'] : array();
			$mine = 'svi' === $places->dodjela( $outlet ) ? $woo : $this->filter_woo_rows_for_assigned_ids( $woo, $ids );
			$rows = $this->apply_outlet_dostupnost( $mine, $outlet['oznaka'] );
			$this->append_extra_catalog_rows( $rows, false, true, $outlet['oznaka'] );
			$outlets[ $outlet['oznaka'] ] = $rows;
		}

		return array(
			'webshop' => $web,
			'outlets' => $outlets,
		);
	}

	public function filter_woo_rows_for_assigned_ids( $woo_rows, $only_ids ) {
		$expanded = $this->collect_rows_for_ids( $only_ids, false, true );
		$by_id    = array();
		foreach ( $woo_rows as $row ) {
			if ( isset( $row['id'] ) && '' !== (string) $row['id'] ) {
				$by_id[ (string) $row['id'] ] = $row;
			}
		}

		$out = array();
		foreach ( $expanded as $row ) {
			$id = isset( $row['id'] ) ? (string) $row['id'] : '';
			if ( '' !== $id && isset( $by_id[ $id ] ) ) {
				$out[] = $by_id[ $id ];
				continue;
			}

			$out[] = $row;
		}

		return $out;
	}

	public function apply_outlet_dostupnost( $rows, $oznaka ) {
		$map = $this->stock_map_for_source_language( CX_Sidrena_Poslovnice::instance()->stock_map( $oznaka ) );
		foreach ( $rows as $index => $row ) {
			$id = isset( $row['id'] ) ? (string) $row['id'] : '';
			if ( '' === $id || 'd' === $id[0] ) {
				continue;
			}
			$rows[ $index ]['dostupnost'] = CX_Sidrena_Money::dostupnost_from_outlet_map( $id, $map );
		}

		return $rows;
	}

	private function polylang_catalog_lang() {
		if ( ! function_exists( 'pll_default_language' ) ) {
			return '';
		}

		$lang = CX_Sidrena_I18n::instance()->get_default_language();
		return is_string( $lang ) ? $lang : '';
	}

	private function stock_map_for_source_language( $map ) {
		if ( ! is_array( $map ) ) {
			return array();
		}

		$i18n = CX_Sidrena_I18n::instance();
		if ( ! $i18n->uses_post_translations() ) {
			return $map;
		}

		$out = array();
		foreach ( $map as $id => $flag ) {
			$source = $i18n->source_product_id( (int) $id );
			if ( $source <= 0 ) {
				continue;
			}

			$key = (string) $source;
			if ( (string) $id === $key || ! isset( $out[ $key ] ) ) {
				$out[ $key ] = $flag;
			}
		}

		return $out;
	}
}
