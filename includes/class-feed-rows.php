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
		$wanted               = array( $missing_only, $public, $only_ids, $catalog_scope );
		$build                = function () use ( $wanted ) {
			$language = CX_Sidrena_I18n::instance();
			return $language->run_in_default_language(
				function () use ( $wanted ) {
					return $this->collect_rows_now( ...$wanted );
				}
			);
		};

		return $public ? $this->finish_public_rows( self::as_visitor( $build ) ) : $build();
	}

	public static function as_visitor( $callback ) {
		$who = get_current_user_id();
		if ( 0 !== $who ) {
			wp_set_current_user( 0 );
		}

		try {
			$result = $callback();
		} finally {
			if ( 0 !== $who ) {
				wp_set_current_user( $who );
			}
		}

		return $result;
	}

	public function finish_public_rows( $rows ) {
		$field = static function ( $row, $key ) {
			return isset( $row[ $key ] ) ? trim( (string) $row[ $key ] ) : '';
		};

		$kept = array();
		foreach ( $rows as $row ) {
			if ( '' === $field( $row, 'maloprodajna_cijena' ) ) {
				continue;
			}

			if ( '' === $field( $row, 'sidrena_cijena' ) ) {
				$row['sidrena_datum'] = '';
			}

			$row['poseban_oblik'] = '' === $field( $row, 'naziv_posebnog_oblika' ) ? 'ne' : 'da';
			$kept[]               = $row;
		}

		return $kept;
	}

	private function collect_rows_now( $missing = false, $public_list = false, $ids = null, $scope = null ) {
		$for_place = is_string( $scope ) && '' !== $scope;
		$woo_on    = CX_Sidrena_Plugin::woocommerce_active();

		if ( $woo_on ) {
			$picked = is_array( $ids );
			$list   = $picked ? $this->collect_rows_for_ids( $ids, $missing, $public_list ) : $this->collect_woo_rows( $missing, $public_list );
			if ( $for_place ) {
				$list = $this->apply_outlet_dostupnost( $list, $scope );
			}
			$this->append_extra_catalog_rows( $list, $missing, $public_list, $scope, $picked ? $ids : null );

			return $list;
		}

		$shown = array();
		if ( $for_place ) {
			$places = CX_Sidrena_Poslovnice::instance();
			$place  = $places->get_by_oznaka( $scope );
			if ( is_array( $place ) && 'svi' === $places->dodjela( $place ) ) {
				$manual = CX_Sidrena_Catalog::instance();
				foreach ( $manual->to_export_rows_for( false, false, '', array_keys( $places->assigned_ids_lookup() ) ) as $own ) {
					$shown[] = (string) $own['id'];
				}
			} elseif ( is_array( $place ) && isset( $place['products'] ) ) {
				$shown = $place['products'];
			}
		} elseif ( '' === $scope ) {
			$shown = array_keys( CX_Sidrena_Poslovnice::instance()->assigned_ids_lookup() );
		}

		$manual = CX_Sidrena_Catalog::instance();
		return $manual->to_export_rows_for( $missing, $public_list, $scope, $shown );
	}

	public function collect_woo_rows( $missing_only, $public ) {
		$helper   = CX_Sidrena_Product_Meta::instance();
		$found    = array();
		$language = $this->polylang_catalog_lang();

		$hook      = 'woocommerce_product_data_store_cpt_get_products_query';
		$pass_lang = static function ( $args, $vars ) {
			$asked = isset( $vars['lang'] ) ? $vars['lang'] : null;
			if ( is_string( $asked ) && '' !== $asked ) {
				$args['lang'] = $asked;
			}

			return $args;
		};

		$size     = CX_Sidrena_Export::BATCH_SIZE;
		$statuses = array( 'publish' );
		if ( ! $public ) {
			array_push( $statuses, 'private', 'draft', 'pending' );
		}
		$ask = array(
			'status'  => $statuses,
			'type'    => array( 'simple', 'variable', 'external', 'subscription', 'variable-subscription' ),
			'limit'   => $size,
			'page'    => 1,
			'return'  => 'ids',
			'orderby' => 'ID',
			'order'   => 'ASC',
		);
		if ( '' !== $language ) {
			$ask['lang'] = $language;
			add_filter( $hook, $pass_lang, 10, 2 );
		}

		try {
			for ( $page = 1; ; $page++ ) {
				$ask['page'] = $page;
				$batch       = wc_get_products( $ask );
				if ( empty( $batch ) ) {
					break;
				}

				foreach ( array_chunk( $batch, self::META_BATCH ) as $chunk ) {
					update_meta_cache( 'post', $chunk );

					foreach ( $chunk as $id ) {
						$item = wc_get_product( $id );
						if ( ! $item ) {
							continue;
						}

						$has_sizes = $item->is_type( 'variable' ) || $item->is_type( 'variable-subscription' );
						if ( ! $has_sizes ) {
							$this->maybe_add_row( $found, $item, $helper, $missing_only, $public );
							continue;
						}

						$kids = $item->get_children();
						if ( ! empty( $kids ) ) {
							update_meta_cache( 'post', $kids );
						}
						foreach ( $kids as $kid ) {
							$size_item = wc_get_product( $kid );
							if ( $size_item ) {
								$this->maybe_add_row( $found, $size_item, $helper, $missing_only, $public );
							}
						}
						$this->forget_meta( $kids );
					}

					$this->forget_meta( $chunk );
				}

				if ( count( $batch ) < $size ) {
					break;
				}
			}

			return $found;
		} finally {
			if ( '' !== $language ) {
				remove_filter( $hook, $pass_lang, 10 );
			}
		}
	}

	public function append_extra_catalog_rows( &$rows, $missing_only, $public, $catalog_scope = null, $assigned_ids = null ) {
		$woo_on = CX_Sidrena_Plugin::woocommerce_active();
		if ( $woo_on ) {
			$manual = CX_Sidrena_Catalog::instance();
			$own    = null === $catalog_scope
				? $manual->to_export_rows( $missing_only, $public )
				: $manual->to_export_rows_for( $missing_only, $public, $catalog_scope, array() );

			foreach ( $own as $item ) {
				if ( $public && isset( $item['id'] ) ) {
					$id = (string) $item['id'];
					if ( '' !== $id ) {
						$item['id'] = 'd' . $item['id'];
					}
				}
				unset( $item['poslovnica'] );
				$rows[] = $item;
			}
		}
	}

	public function filter_rows_by_ids( $rows, $only_ids ) {
		$keep_all = ! is_array( $only_ids );
		if ( $keep_all ) {
			return $rows;
		}

		$digits = array_map(
			static function ( $raw ) {
				return preg_replace( '/\D/', '', (string) $raw );
			},
			$only_ids
		);
		$usable = array_filter(
			$digits,
			static function ( $one ) {
				return is_string( $one ) && '' !== $one;
			}
		);
		if ( array() === $usable ) {
			return array();
		}

		$wanted = array_fill_keys( $usable, true );
		$kept   = array();
		foreach ( $rows as $row ) {
			$own = isset( $row['id'] ) ? (string) $row['id'] : '';
			if ( isset( $wanted[ $own ] ) ) {
				$kept[] = $row;
			}
		}

		return $kept;
	}

	public function collect_rows_for_ids( $only_ids, $missing_only, $public ) {
		$language = CX_Sidrena_I18n::instance();
		$sources  = array();
		foreach ( $only_ids as $picked ) {
			$source = $language->source_product_id( absint( $picked ) );
			if ( 0 < $source ) {
				$sources[ (string) $source ] = true;
			}
		}
		if ( array() === $sources ) {
			return array();
		}

		$helper = CX_Sidrena_Product_Meta::instance();
		$found  = array();
		$done   = array();
		$add    = function ( $item ) use ( &$found, &$done, $helper, $missing_only, $public ) {
			$key = (int) $item->get_id();
			if ( ! isset( $done[ $key ] ) ) {
				$done[ $key ] = true;
				$this->maybe_add_row( $found, $item, $helper, $missing_only, $public );
			}
		};

		foreach ( array_chunk( array_map( 'intval', array_keys( $sources ) ), self::META_BATCH ) as $chunk ) {
			update_meta_cache( 'post', $chunk );
			$also = array();

			foreach ( $chunk as $id ) {
				$item = wc_get_product( $id );
				if ( ! $item ) {
					continue;
				}

				$has_sizes = $item->is_type( 'variable' ) || $item->is_type( 'variable-subscription' );
				if ( $has_sizes ) {
					$kids = $item->get_children();
					if ( ! empty( $kids ) ) {
						update_meta_cache( 'post', $kids );
					}
					foreach ( $kids as $kid ) {
						$kid = (int) $kid;
						if ( isset( $done[ $kid ] ) ) {
							continue;
						}
						$done[ $kid ] = true;
						$size_item    = wc_get_product( $kid );
						if ( $size_item ) {
							$this->maybe_add_row( $found, $size_item, $helper, $missing_only, $public );
						}
					}
					$this->forget_meta( $kids );
				} else {
					if ( $item->get_parent_id() ) {
						$also[] = (int) $item->get_parent_id();
					}
					$add( $item );
				}
			}

			$this->forget_meta( array_merge( $chunk, $also ) );
		}

		return $found;
	}

	private function forget_meta( $ids ) {
		if ( array() !== $ids ) {
			wp_cache_delete_multiple( array_map( 'intval', $ids ), 'post_meta' );
		}
	}

	public function maybe_add_row( &$rows, $product, $meta, $missing_only, $public = false ) {
		$languages = CX_Sidrena_I18n::instance();
		if ( ! $languages->is_source_product( $product->get_id() ) || ( $public && ! $this->include_in_public_feed( $product ) ) ) {
			return;
		}

		$bazna = $meta->get_price( $product->get_id() );
		if ( $missing_only && '' !== $bazna ) {
			return;
		}

		$entry                    = array();
		$entry['naziv']           = $this->feed_naziv( $product );
		$entry['sku']             = $this->sifra( $product );
		$entry['cijena_redovna']  = (string) $product->get_regular_price();
		$entry['cijena_akcijska'] = (string) $product->get_sale_price();
		$entry['sidrena_cijena']  = $bazna;
		$entry['vrsta']           = CX_Sidrena_Product_Fields::is_service( $product ) ? 'usluga' : 'proizvod';
		$entry['sidrena_datum']   = $meta->get_display_date( $product->get_id() );

		if ( ! $public ) {
			$entry['woo_id'] = (string) $product->get_id();
			$rows[]          = $entry;
			return;
		}

		$shown = function ( $raw ) use ( $meta, $product ) {
			return $this->format_feed_amount( $meta->get_price_to_display( $product, $raw ) );
		};

		$entry['id']  = (string) $product->get_id();
		$entry['url'] = (string) get_permalink( $product->get_id() );
		$entry       += $this->product_codes( $product );

		$entry['marka']      = CX_Sidrena_Settings::instance()->product_marka( $product );
		$entry['dostupnost'] = $this->product_dostupnost( $product );

		$unit = $meta->unit_price( $product );
		if ( null === $unit ) {
			$entry['jedinica_mjere']        = $meta->get_jedinica( $product->get_id() );
			$entry['cijena_jedinice_mjere'] = $shown( $meta->get_jedinica_cijena( $product->get_id() ) );
		} else {
			$entry['neto_kolicina']         = $unit['neto'];
			$entry['jedinica_mjere']        = $unit['jm'];
			$entry['cijena_jedinice_mjere'] = $this->format_feed_amount( $unit['amount'] );
		}

		$entry['maloprodajna_cijena']   = $shown( $this->active_raw_price( $product ) );
		$entry['naziv_posebnog_oblika'] = $meta->public_oblik_name( $product );
		$entry['sidrena_cijena']        = $shown( $bazna );

		$rows[] = $entry;
	}

	public function feed_naziv( $product ) {
		$own = wp_strip_all_tags( $product->get_name() );

		$parent = $product->is_type( 'variation' ) ? $product->get_parent_id() : 0;
		$title  = $parent ? wp_strip_all_tags( (string) get_post_field( 'post_title', $parent ) ) : '';
		if ( '' === $title ) {
			return $own;
		}

		$values = '';
		if ( function_exists( 'wc_get_formatted_variation' ) ) {
			$values = trim( wp_strip_all_tags( wc_get_formatted_variation( $product, true, false ) ) );
		}
		if ( '' === $values ) {
			return $title;
		}

		$found = 1 === preg_match( '//u', $values )
			? preg_match( '/(?<![\p{L}\p{N}])(?<!\p{N}[.,])' . preg_quote( $values, '/' ) . '(?![\p{L}\p{N}])(?![.,]\p{N})/u', $title )
			: false;
		if ( false === $found ) {
			$found = false !== strpos( $title, $values );
		}

		return $found ? $title : $title . ' - ' . $values;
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
		$code = is_scalar( $raw ) ? preg_replace( '/\s+/', '', (string) $raw ) : null;

		return is_string( $code ) && '' !== $code ? sanitize_text_field( $code ) : '';
	}

	public function product_dostupnost( $product ) {
		$in_stock = $product->is_in_stock();

		$answer = apply_filters( 'sidrena_cijena_product_dostupnost', $in_stock ? 'dostupno' : 'nedostupno', $product );

		return 'nedostupno' === $answer ? 'nedostupno' : 'dostupno';
	}

	public function active_raw_price( $product ) {
		$now = $product->is_on_sale() ? (string) $product->get_sale_price() : '';
		if ( '' === $now ) {
			$now = (string) $product->get_regular_price();
		}
		if ( '' === $now ) {
			$now = (string) $product->get_price();
		}

		return $now;
	}

	public function format_feed_amount( $amount ) {
		if ( in_array( $amount, array( null, '' ), true ) ) {
			return '';
		}
		$places = function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2;

		return number_format( (float) $amount, $places, '.', '' );
	}

	public function include_in_public_feed( $product ) {
		$listed = $product instanceof WC_Product && 'publish' === $product->get_status();
		if ( $listed ) {
			$own    = get_post( $product->get_id() );
			$listed = ! $own instanceof WP_Post || '' === (string) $own->post_password;
		}
		if ( ! $listed ) {
			return false;
		}

		$parent_id = $product->get_parent_id();
		$marks     = CX_Sidrena_Product_Meta::instance();
		if ( $marks->is_excluded( $product->get_id() ) || ( $parent_id && $marks->is_excluded( $parent_id ) ) ) {
			return false;
		}
		if ( ! $parent_id ) {
			return 'hidden' !== $product->get_catalog_visibility() || $product->is_purchasable();
		}

		$parent_record = get_post( $parent_id );
		$open          = $parent_record instanceof WP_Post && 'publish' === $parent_record->post_status && '' === (string) $parent_record->post_password;
		if ( ! $open ) {
			return false;
		}
		$parent = wc_get_product( $parent_id );

		return $parent instanceof WC_Product && 'hidden' === $parent->get_catalog_visibility() ? $product->is_purchasable() : true;
	}

	public function collect_public_by_scope() {
		$now   = Closure::fromCallable( array( $this, 'collect_public_by_scope_now' ) );
		$lists = self::as_visitor(
			static function () use ( $now ) {
				$language = CX_Sidrena_I18n::instance();
				return $language->run_in_default_language( $now );
			}
		);

		$lists['webshop'] = $this->finish_public_rows( $lists['webshop'] );
		foreach ( $lists['outlets'] as $code => $place_rows ) {
			$lists['outlets'][ $code ] = $this->finish_public_rows( $place_rows );
		}

		return $lists;
	}

	private function collect_public_by_scope_now() {
		$by_place = array();

		$woo_on = CX_Sidrena_Plugin::woocommerce_active();
		if ( ! $woo_on ) {
			$shop = $this->collect_rows( false, true, null, '' );
			foreach ( CX_Sidrena_Poslovnice::instance()->with_products() as $place ) {
				$picked                       = isset( $place['products'] ) ? $place['products'] : array();
				$by_place[ $place['oznaka'] ] = $this->collect_rows( false, true, $picked, $place['oznaka'] );
			}
		} else {
			$all  = $this->collect_woo_rows( false, true );
			$shop = $all;
			$this->append_extra_catalog_rows( $shop, false, true, '' );

			$places = CX_Sidrena_Poslovnice::instance();
			foreach ( $places->with_products() as $place ) {
				$picked = isset( $place['products'] ) ? $place['products'] : array();
				$list   = 'svi' === $places->dodjela( $place ) ? $all : $this->filter_woo_rows_for_assigned_ids( $all, $picked );
				$list   = $this->apply_outlet_dostupnost( $list, $place['oznaka'] );
				$this->append_extra_catalog_rows( $list, false, true, $place['oznaka'] );
				$by_place[ $place['oznaka'] ] = $list;
			}
		}

		return array(
			'webshop' => $shop,
			'outlets' => $by_place,
		);
	}

	public function filter_woo_rows_for_assigned_ids( $woo_rows, $only_ids ) {
		$picked = $this->collect_rows_for_ids( $only_ids, false, true );

		$full = array();
		foreach ( $woo_rows as $full_row ) {
			$key = isset( $full_row['id'] ) ? (string) $full_row['id'] : '';
			if ( '' !== $key ) {
				$full[ $key ] = $full_row;
			}
		}

		$mine = array();
		foreach ( $picked as $row ) {
			$key    = isset( $row['id'] ) ? (string) $row['id'] : '';
			$mine[] = isset( $full[ $key ] ) ? $full[ $key ] : $row;
		}

		return $mine;
	}

	public function apply_outlet_dostupnost( $rows, $oznaka ) {
		$stored = CX_Sidrena_Poslovnice::instance()->stock_map( $oznaka );
		$flags  = $this->stock_map_for_source_language( $stored );

		foreach ( $rows as $at => $row ) {
			$own = isset( $row['id'] ) ? (string) $row['id'] : '';
			if ( '' !== $own && 0 !== strpos( $own, 'd' ) ) {
				$rows[ $at ]['dostupnost'] = CX_Sidrena_Money::dostupnost_from_outlet_map( $own, $flags );
			}
		}

		return $rows;
	}

	private function polylang_catalog_lang() {
		$polylang = function_exists( 'pll_default_language' );
		$default  = $polylang ? CX_Sidrena_I18n::instance()->get_default_language() : '';

		return is_string( $default ) ? $default : '';
	}

	private function stock_map_for_source_language( $flags ) {
		if ( ! is_array( $flags ) ) {
			return array();
		}

		$language = CX_Sidrena_I18n::instance();
		if ( $language->uses_post_translations() ) {
			$by_source = array();
			foreach ( $flags as $id => $flag ) {
				$source = $language->source_product_id( (int) $id );
				$to     = (string) $source;
				if ( $source > 0 && ( (string) $id === $to || ! isset( $by_source[ $to ] ) ) ) {
					$by_source[ $to ] = $flag;
				}
			}
			$flags = $by_source;
		}

		return $flags;
	}
}
