<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Poslovnice {

	const OPTION_KEY = 'cx_sidrena_poslovnice';

	private static $instance = null;

	private $cached_all = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function all() {
		if ( null !== $this->cached_all ) {
			return $this->cached_all;
		}

		$stored = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $stored ) ) {
			$this->cached_all = array();
			return $this->cached_all;
		}

		$out = array();
		foreach ( $stored as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$clean = $this->sanitize_row( $row );
			if ( null !== $clean ) {
				$out[] = $clean;
			}
		}

		$this->cached_all = $this->unique_oznake( $out );
		return $this->cached_all;
	}

	public function get_by_oznaka( $oznaka ) {
		$oznaka = CX_Sidrena_Settings::instance()->normalize_oznaka( $oznaka );
		if ( '' === $oznaka ) {
			return null;
		}

		foreach ( $this->all() as $row ) {
			if ( $row['oznaka'] === $oznaka ) {
				return $row;
			}
		}

		return null;
	}

	public function with_products() {
		$out = array();
		foreach ( $this->all() as $row ) {
			if ( ! empty( $row['products'] ) || CX_Sidrena_Catalog::instance()->to_export_rows_for( false, false, $row['oznaka'], $row['products'] ) ) {
				$out[] = $row;
			}
		}

		return $out;
	}

	public function assigned_ids_lookup() {
		$ids = array();
		foreach ( $this->all() as $row ) {
			foreach ( $row['products'] as $product_id ) {
				$ids[ (string) $product_id ] = true;
			}
		}

		return $ids;
	}

	public function save( $rows ) {
		$clean    = array();
		$used_ids = array();

		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}

				$item = $this->sanitize_row( $row );
				if ( null === $item ) {
					continue;
				}

				if ( '' !== $item['id'] && isset( $used_ids[ $item['id'] ] ) ) {
					$item['id'] = '';
				}

				$clean[] = $item;
				if ( '' !== $item['id'] ) {
					$used_ids[ $item['id'] ] = true;
				}
			}
		}

		$clean = $this->unique_oznake( $clean );
		$next  = $this->next_id( $clean );
		foreach ( $clean as $index => $item ) {
			if ( '' === $item['id'] ) {
				$clean[ $index ]['id'] = 'p' . $next;
				++$next;
			}
		}

		update_option( self::OPTION_KEY, $clean, false );
		$this->cached_all = $clean;

		return $clean;
	}

	public function save_from_json( $json ) {
		$decoded = json_decode( (string) $json, true );
		if ( ! is_array( $decoded ) ) {
			$decoded = array();
		}

		return $this->save( $decoded );
	}

	public function set_pohrana( $id, $pohrana ) {
		$id      = preg_replace( '/[^a-z0-9]/i', '', (string) $id );
		$pohrana = CX_Sidrena_Settings::instance()->sanitize_pohrana( $pohrana );
		$rows    = $this->all();

		foreach ( $rows as $index => $row ) {
			if ( $row['id'] === $id ) {
				$rows[ $index ]['pohrana'] = $pohrana;
			}
		}

		$this->save( $rows );
	}

	public function product_labels() {
		$ids = array();
		foreach ( $this->all() as $row ) {
			foreach ( $row['products'] as $product_id ) {
				$ids[ (string) $product_id ] = true;
			}
		}

		$labels = array();
		foreach ( array_keys( $ids ) as $product_id ) {
			$labels[ $product_id ] = $this->product_label( $product_id );
		}

		return $labels;
	}

	public function product_label( $product_id ) {
		$product_id = (string) $product_id;

		if ( CX_Sidrena_Plugin::woocommerce_active() && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( absint( $product_id ) );
			if ( $product ) {
				return wp_strip_all_tags( $product->get_name() );
			}

			return '#' . $product_id;
		}

		$row = CX_Sidrena_Catalog::instance()->get( $product_id );
		if ( ! is_array( $row ) ) {
			return '#' . $product_id;
		}

		$label = $row['naziv'];
		if ( '' !== $row['sku'] ) {
			$label .= ' (' . $row['sku'] . ')';
		}

		return $label;
	}

	private function sanitize_row( $row ) {
		$settings = CX_Sidrena_Settings::instance();
		$naziv    = isset( $row['naziv'] ) ? sanitize_text_field( (string) $row['naziv'] ) : '';
		$adresa   = isset( $row['adresa'] ) ? sanitize_text_field( (string) $row['adresa'] ) : '';
		$oblik    = isset( $row['oblik'] ) ? sanitize_text_field( (string) $row['oblik'] ) : '';
		$products = $this->sanitize_products( isset( $row['products'] ) ? $row['products'] : array() );

		if ( '' === $naziv && '' === $adresa && array() === $products && '' === $oblik ) {
			return null;
		}

		$id = isset( $row['id'] ) ? strtolower( (string) $row['id'] ) : '';
		$id = preg_replace( '/[^a-z0-9]/', '', $id );
		if ( ! is_string( $id ) || ! preg_match( '/^p\d+$/', $id ) ) {
			$id = '';
		}

		$oznaka = $settings->normalize_oznaka( isset( $row['oznaka'] ) ? $row['oznaka'] : '' );
		if ( '' === $oznaka ) {
			$oznaka = '001';
		}

		return array(
			'id'       => $id,
			'naziv'    => $naziv,
			'oblik'    => $oblik,
			'adresa'   => $adresa,
			'oznaka'   => $oznaka,
			'pohrana'  => $settings->sanitize_pohrana( isset( $row['pohrana'] ) ? $row['pohrana'] : 1 ),
			'products' => $products,
			'stock'    => $this->sanitize_stock( isset( $row['stock'] ) ? $row['stock'] : array() ),
		);
	}

	public function set_product_dostupnost( $oznaka, $product_id, $flag ) {
		$oznaka     = CX_Sidrena_Settings::instance()->normalize_oznaka( $oznaka );
		$product_id = (string) absint( $product_id );
		if ( '' === $oznaka || '0' === $product_id ) {
			return;
		}

		$ids = array( $product_id );
		if ( CX_Sidrena_Plugin::woocommerce_active() && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( (int) $product_id );
			if ( $product && ( $product->is_type( 'variable' ) || $product->is_type( 'variable-subscription' ) ) ) {
				foreach ( $product->get_children() as $child_id ) {
					$child_id = (string) absint( $child_id );
					if ( '0' !== $child_id ) {
						$ids[] = $child_id;
					}
				}
			}
		}

		$flag = '' !== trim( (string) $flag ) ? CX_Sidrena_Money::normalize_dostupnost( $flag ) : '';
		$rows = $this->all();
		foreach ( $rows as $index => $row ) {
			if ( $row['oznaka'] !== $oznaka ) {
				continue;
			}

			$products = isset( $row['products'] ) && is_array( $row['products'] ) ? $row['products'] : array();
			if ( ! in_array( $product_id, $products, true ) ) {
				$products[] = $product_id;
			}
			$rows[ $index ]['products'] = $products;

			if ( '' === $flag ) {
				continue;
			}

			$stock = isset( $row['stock'] ) && is_array( $row['stock'] ) ? $row['stock'] : array();
			foreach ( $ids as $id ) {
				$stock[ $id ] = $flag;
			}
			$rows[ $index ]['stock'] = $stock;
		}

		$this->save( $rows );
	}

	public function stock_map( $oznaka ) {
		$outlet = $this->get_by_oznaka( $oznaka );
		if ( ! is_array( $outlet ) || empty( $outlet['stock'] ) || ! is_array( $outlet['stock'] ) ) {
			return array();
		}

		return $outlet['stock'];
	}

	private function sanitize_products( $raw ) {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$out  = array();
		$seen = array();
		foreach ( $raw as $id ) {
			$id = preg_replace( '/\D/', '', (string) $id );
			if ( ! is_string( $id ) || '' === $id || '0' === $id || isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$out[]       = $id;
		}

		return $out;
	}

	private function sanitize_stock( $raw ) {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$out = array();
		foreach ( $raw as $id => $flag ) {
			$id = preg_replace( '/\D/', '', (string) $id );
			if ( ! is_string( $id ) || '' === $id || '0' === $id ) {
				continue;
			}
			$out[ $id ] = CX_Sidrena_Money::normalize_dostupnost( $flag );
		}

		return $out;
	}

	private function unique_oznake( $rows ) {
		$used = array();

		foreach ( $rows as $index => $row ) {
			$oznaka = (string) $row['oznaka'];
			$guard  = 0;
			while ( isset( $used[ $oznaka ] ) && $guard < 1000 ) {
				if ( ctype_digit( $oznaka ) ) {
					$oznaka = str_pad( (string) ( (int) $oznaka + 1 ), strlen( $oznaka ), '0', STR_PAD_LEFT );
				} else {
					$oznaka .= '2';
				}
				++$guard;
			}
			$rows[ $index ]['oznaka'] = $oznaka;
			$used[ $oznaka ]          = true;
		}

		return $rows;
	}

	private function next_id( $rows ) {
		$max = 0;
		foreach ( $rows as $row ) {
			if ( preg_match( '/^p(\d+)$/', (string) $row['id'], $match ) ) {
				$max = max( $max, (int) $match[1] );
			}
		}

		return $max + 1;
	}
}
