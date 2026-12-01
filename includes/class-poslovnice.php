<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Poslovnice {

	const OPTION_KEY = 'cx_sidrena_poslovnice';

	private static $instance = null;

	private $cached_all = null;

	private $published = null;

	private $published_parts = array();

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
				$out[] = self::as_typed( $clean, $row );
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
			if ( $this->has_rows( $row ) ) {
				$out[] = $row;
			}
		}

		return $out;
	}

	public function has_rows( $row ) {
		if ( 'svi' === $this->dodjela( $row ) || ! empty( $row['products'] ) ) {
			return true;
		}

		return array() !== CX_Sidrena_Catalog::instance()->to_export_rows_for( false, false, $row['oznaka'], array() );
	}

	public function has_offer( $row ) {
		return $this->has_rows( $row ) || array() !== CX_Sidrena_Upit::instance()->for_oznaka( (string) $row['oznaka'] );
	}

	public function with_pages() {
		$out = array();
		foreach ( $this->all() as $row ) {
			if ( $this->has_offer( $row ) ) {
				$out[] = $row;
			}
		}

		return $out;
	}

	public function dodjela( $row ) {
		return ( is_array( $row ) && isset( $row['dodjela'] ) && 'svi' === $row['dodjela'] ) ? 'svi' : 'odabrani';
	}

	public static function code_key( $oznaka ) {
		return strtoupper( (string) $oznaka );
	}

	public function published_oznake() {
		if ( null !== $this->published ) {
			return $this->published;
		}

		$arch  = CX_Sidrena_Archive::instance();
		$names = array();
		foreach ( array( $arch->get_archive_dir(), $arch->kept_dir() ) as $dir ) {
			if ( '' === (string) $dir || ! is_dir( $dir ) ) {
				continue;
			}
			foreach ( glob( trailingslashit( $dir ) . '*' ) ?: array() as $path ) {
				$name = basename( $path );
				if ( '.gz' === substr( $name, -3 ) ) {
					$name = substr( $name, 0, -3 );
				}
				if ( preg_match( '/\.(xml|csv)$/', $name ) ) {
					$names[] = $name;
				}
			}
		}

		$out   = array();
		$parts = array();
		foreach ( $names as $name ) {
			$p = $arch->parse_name( $name );
			if ( null !== $p && '' !== (string) $p['oznaka'] ) {
				$out[ (string) $p['oznaka'] ] = true;
				$parts[ (string) $p['oznaka'] ][ $p['oblik'] . "\0" . $p['adresa'] ] = true;
			}
		}
		$this->published       = $out;
		$this->published_parts = $parts;

		return $out;
	}

	public function is_row_published( $row ) {
		$code = isset( $row['oznaka'] ) ? (string) $row['oznaka'] : '';
		$this->published_oznake();
		if ( '' === $code || ! isset( $this->published_parts[ $code ] ) ) {
			return false;
		}

		$settings = CX_Sidrena_Settings::instance();
		$webshop  = $settings->normalize_oznaka( (string) $settings->get( 'file_oznaka', '001' ) ) ?: '001';
		if ( $code !== $webshop ) {
			return true;
		}

		$oblik  = $settings->sanitize_file_part( isset( $row['oblik'] ) ? $row['oblik'] : '', '' );
		$adresa = $settings->sanitize_file_part( isset( $row['adresa'] ) ? $row['adresa'] : '', '' );
		if ( '' === $oblik || '' === $adresa ) {
			return true;
		}
		$web_adresa = $settings->sanitize_file_part( $settings->get( 'file_adresa', '' ), '' );
		if ( '' === $web_adresa ) {
			$web_adresa = $settings->sanitize_file_part( $settings->default_file_address(), 'webshop' );
		}
		$web_pair = $settings->sanitize_file_part( $settings->get( 'file_oblik', 'webshop' ), 'webshop' ) . "\0" . $web_adresa;
		foreach ( array_keys( $this->published_parts[ $code ] ) as $pair ) {
			if ( $pair !== $web_pair || $pair === $oblik . "\0" . $adresa ) {
				return true;
			}
		}

		return false;
	}

	public function form_rows() {
		$out = array();
		foreach ( $this->all() as $row ) {
			$row['dodjela']    = $this->dodjela( $row );
			$row['objavljeno'] = $this->is_row_published( $row );
			unset( $row['stock'] );
			$out[] = $row;
		}

		return $out;
	}

	public function problems() {
		$settings = CX_Sidrena_Settings::instance();
		$webshop  = self::code_key( $settings->normalize_oznaka( (string) $settings->get( 'file_oznaka', '001' ) ) ?: '001' );
		$rows     = $this->all();
		$name     = static function ( $row ) {
			return '' !== $row['naziv'] ? $row['naziv'] : $row['oznaka'];
		};

		$out = array();
		foreach ( $rows as $i => $row ) {
			$one     = array( 'naziv' => $name( $row ), 'oznaka' => $row['oznaka'] );
			$address = '' !== trim( (string) $row['adresa'] );
			$kind    = '' !== trim( (string) $row['oblik'] );
			if ( ! $address || ! $kind ) {
				$out[] = array( 'type' => $address ? 'no_kind' : ( $kind ? 'no_address' : 'no_both' ) ) + $one;
			}
			if ( self::code_key( $row['oznaka'] ) === $webshop ) {
				$out[] = array( 'type' => 'same_code_webshop', 'locked' => $this->is_row_published( $row ) ) + $one;
			}
			foreach ( $rows as $j => $other ) {
				if ( $j <= $i || self::code_key( $other['oznaka'] ) !== self::code_key( $row['oznaka'] ) ) {
					continue;
				}
				$a = $this->is_row_published( $row );
				$b = $this->is_row_published( $other );
				list( $first, $second ) = ( $a || ! $b ) ? array( $row, $other ) : array( $other, $row );
				$out[] = array(
					'type'    => 'same_code_pair',
					'naziv'   => $name( $first ),
					'oznaka'  => $first['oznaka'],
					'naziv2'  => $name( $second ),
					'oznaka2' => $second['oznaka'],
					'locked'  => $a && $b,
				);
			}
			if ( ! $this->has_offer( $row ) ) {
				$out[] = array( 'type' => 'nothing' ) + $one;
			}
		}

		return $out;
	}

	public function assigned_ids_lookup() {
		$ids = array();
		foreach ( $this->all() as $row ) {
			if ( 'svi' === $this->dodjela( $row ) ) {
				continue;
			}
			foreach ( $row['products'] as $product_id ) {
				$ids[ (string) $product_id ] = true;
			}
		}

		return $ids;
	}

	public function save( $rows ) {
		$clean = $this->clean_rows( $rows );

		update_option( self::OPTION_KEY, $clean, false );
		$this->cached_all = $clean;

		return $clean;
	}

	private function clean_rows( $rows ) {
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

		return $clean;
	}

	public function save_from_json( $json ) {
		$decoded = json_decode( (string) $json, true );
		if ( ! is_array( $decoded ) ) {
			$decoded = array();
		}

		return $this->save( $decoded );
	}

	public function save_from_form( $posted, $loaded, $webshop ) {
		$posted = is_array( $posted ) ? array_values( $posted ) : array();
		for ( $try = 0; $try < 2; $try++ ) {
			$fresh = $this->read_fresh();
			$plan  = $this->plan_form_save( $posted, $loaded, $webshop, $fresh['rows'] );
			if ( is_wp_error( $plan ) ) {
				return $plan;
			}
			$clean = $this->clean_rows( $plan['rows'] );
			if ( $this->write_if_unchanged( $clean, $fresh['raw'] ) ) {
				$this->cached_all = $clean;
				return array(
					'saved'   => $clean,
					'deleted' => $plan['deleted'],
					'renamed' => $plan['renamed'],
				);
			}
		}

		return new WP_Error( 'cx_outlet_error', 'zauzeto' );
	}

	public function form_empties( $posted ) {
		$stored = $this->read_fresh()['rows'];
		if ( array() === $stored ) {
			return false;
		}
		$ids = array();
		foreach ( $stored as $row ) {
			if ( '' !== $row['id'] ) {
				$ids[ $row['id'] ] = true;
			}
		}
		foreach ( is_array( $posted ) ? $posted : array() as $raw ) {
			if ( ! is_array( $raw ) ) {
				continue;
			}
			$id = isset( $raw['id'] ) ? strtolower( preg_replace( '/[^a-z0-9]/i', '', (string) $raw['id'] ) ) : '';
			if ( '' !== $id && isset( $ids[ $id ] ) ) {
				return false;
			}
			foreach ( array( 'naziv', 'adresa', 'oznaka' ) as $key ) {
				if ( isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) && '' !== trim( (string) $raw[ $key ] ) ) {
					return false;
				}
			}
			if ( ! empty( $raw['products'] ) ) {
				return false;
			}
		}

		return true;
	}

	private static function as_typed( $clean, $raw ) {
		if ( empty( $raw['tekst'] ) ) {
			$clean['naziv'] = CX_Sidrena_Money::legacy_text( (string) $clean['naziv'] );
		}

		return $clean;
	}

	private function plan_form_save( $posted, $loaded, $webshop, $stored ) {
		$settings = CX_Sidrena_Settings::instance();
		$by_id    = array();
		foreach ( $stored as $row ) {
			if ( '' !== $row['id'] ) {
				$by_id[ $row['id'] ] = $row;
			}
		}
		$shown = array();
		if ( is_array( $loaded ) ) {
			foreach ( $loaded as $id ) {
				$shown[ strtolower( (string) $id ) ] = true;
			}
		} else {
			$shown = array_fill_keys( array_keys( $by_id ), true );
		}

		$web_new = $settings->normalize_oznaka( $webshop ) ?: '001';
		$web_old = $settings->normalize_oznaka( (string) $settings->get( 'file_oznaka', '001' ) ) ?: '001';
		$taken   = array( self::code_key( $web_new ) => 'webshop' );
		$sent  = array();
		foreach ( $posted as $raw ) {
			$id = is_array( $raw ) && isset( $raw['id'] ) ? strtolower( preg_replace( '/[^a-z0-9]/i', '', (string) $raw['id'] ) ) : '';
			if ( '' === $id || ! isset( $by_id[ $id ] ) ) {
				continue;
			}
			$sent[ $id ] = true;
			$typed       = $settings->normalize_oznaka( isset( $raw['oznaka'] ) ? $raw['oznaka'] : '' );
			if ( '' !== $typed && self::code_key( $typed ) === self::code_key( $by_id[ $id ]['oznaka'] ) ) {
				$taken[ self::code_key( $typed ) ] = 'unchanged';
			}
		}
		foreach ( $stored as $row ) {
			if ( '' !== $row['id'] && ! isset( $sent[ $row['id'] ] ) && ! isset( $shown[ $row['id'] ] ) ) {
				$taken[ self::code_key( $row['oznaka'] ) ] = 'kept';
			}
		}
		foreach ( array_keys( $this->published_oznake() ) as $code ) {
			if ( ! isset( $taken[ self::code_key( $code ) ] ) ) {
				$taken[ self::code_key( $code ) ] = 'arhiva';
			}
		}

		$errors = array();
		$out    = array();
		foreach ( $posted as $n => $raw ) {
			if ( ! is_array( $raw ) ) {
				continue;
			}
			$id     = isset( $raw['id'] ) ? strtolower( preg_replace( '/[^a-z0-9]/i', '', (string) $raw['id'] ) ) : '';
			$before = isset( $by_id[ $id ] ) ? $by_id[ $id ] : null;
			$naziv  = isset( $raw['naziv'] ) ? CX_Sidrena_Money::plain_text( (string) $raw['naziv'] ) : '';
			$oblik  = isset( $raw['oblik'] ) ? trim( sanitize_text_field( (string) $raw['oblik'] ) ) : '';
			$adresa = isset( $raw['adresa'] ) ? trim( sanitize_text_field( (string) $raw['adresa'] ) ) : '';
			$typed  = $settings->normalize_oznaka( isset( $raw['oznaka'] ) ? $raw['oznaka'] : '' );
			if ( null === $before && '' === $naziv && '' === $adresa && '' === $typed && empty( $raw['products'] ) ) {
				continue;
			}
			if ( '' === $adresa ) {
				$errors[] = 'adresa:' . $n;
			}
			if ( '' === $oblik ) {
				$errors[] = 'vrsta:' . $n;
			}

			$oznaka = $typed;
			if ( null !== $before && '' !== $typed && self::code_key( $typed ) === self::code_key( $before['oznaka'] ) ) {
				$oznaka = $before['oznaka'];
			} elseif ( null !== $before && $this->is_row_published( $before ) ) {
				$errors[] = 'oznaka:' . $n;
			} elseif ( '' !== $typed ) {
				$oznaka = strtoupper( $typed );
				if ( isset( $taken[ self::code_key( $oznaka ) ] ) ) {
					$errors[] = ( 'arhiva' === $taken[ self::code_key( $oznaka ) ] ? 'arhiva:' : 'oznaka:' ) . $n;
				}
				$taken[ self::code_key( $oznaka ) ] = $n;
			}

			$dodjela = $this->dodjela( $raw );
			$keep    = null !== $before ? $before['products'] : array();
			if ( 'svi' === $dodjela ) {
				$products = $keep;
			} elseif ( ! array_key_exists( 'products_loaded', $raw ) ) {
				$products = null !== $before ? $keep : $this->sanitize_products( isset( $raw['products'] ) ? $raw['products'] : array() );
			} else {
				$now      = $this->sanitize_products( isset( $raw['products'] ) ? $raw['products'] : array() );
				$was      = $this->sanitize_products( $raw['products_loaded'] );
				$products = array_values( array_diff( $keep, array_diff( $was, $now ) ) );
				foreach ( array_diff( $now, $was ) as $add ) {
					if ( ! in_array( $add, $products, true ) ) {
						$products[] = $add;
					}
				}
			}

			$out[] = array(
				'id'       => null !== $before ? $id : '',
				'naziv'    => $naziv,
				'oblik'    => $oblik,
				'adresa'   => $adresa,
				'oznaka'   => $oznaka,
				'pohrana'  => isset( $raw['pohrana'] ) ? $raw['pohrana'] : ( null !== $before ? $before['pohrana'] : 1 ),
				'products' => $products,
				'stock'    => null !== $before ? $before['stock'] : array(),
				'dodjela'  => $dodjela,
			);
		}

		$deleted = array();
		foreach ( $stored as $row ) {
			if ( '' === $row['id'] || isset( $sent[ $row['id'] ] ) ) {
				continue;
			}
			if ( isset( $shown[ $row['id'] ] ) ) {
				$deleted[] = $row['oznaka'];
				continue;
			}
			$out[] = $row;
		}

		if ( self::code_key( $web_new ) !== self::code_key( $web_old ) ) {
			foreach ( $out as $row ) {
				if ( '' !== (string) $row['oznaka'] && self::code_key( $row['oznaka'] ) === self::code_key( $web_new ) ) {
					$errors[] = 'oznaka:webshop';
					break;
				}
			}
		}

		if ( array() !== $errors ) {
			return new WP_Error( 'cx_outlet_error', implode( '|', $errors ) );
		}

		$next = 2;
		foreach ( $out as $i => $row ) {
			if ( '' !== $row['oznaka'] ) {
				continue;
			}
			while ( isset( $taken[ str_pad( (string) $next, 3, '0', STR_PAD_LEFT ) ] ) ) {
				++$next;
			}
			$out[ $i ]['oznaka'] = str_pad( (string) $next, 3, '0', STR_PAD_LEFT );
			$taken[ $out[ $i ]['oznaka'] ] = 'new';
		}

		$renamed = array();
		foreach ( $out as $row ) {
			if ( '' !== $row['id'] && isset( $by_id[ $row['id'] ] ) && $by_id[ $row['id'] ]['oznaka'] !== $row['oznaka'] && isset( $sent[ $row['id'] ] ) ) {
				$renamed[ $by_id[ $row['id'] ]['oznaka'] ] = $row['oznaka'];
			}
		}

		return array(
			'rows'    => $out,
			'deleted' => $deleted,
			'renamed' => $renamed,
		);
	}

	public function first_with_own_rows() {
		$codes   = array();
		$catalog = CX_Sidrena_Catalog::instance();
		foreach ( $catalog->all() as $row ) {
			$codes[ $catalog->row_poslovnica( $row ) ] = true;
		}
		$upit = CX_Sidrena_Upit::instance();
		foreach ( $upit->all() as $row ) {
			$codes[ $upit->row_poslovnica( $row ) ] = true;
		}
		foreach ( $this->read_fresh()['rows'] as $row ) {
			if ( '' !== (string) $row['oznaka'] && isset( $codes[ (string) $row['oznaka'] ] ) ) {
				return $row;
			}
		}

		return null;
	}

	public function carries_web_products( $row ) {
		return 'svi' === $this->dodjela( $row ) || ! empty( $row['products'] );
	}

	public function import_fingerprint( $oznaka ) {
		$fresh = $this->read_fresh();
		foreach ( $fresh['rows'] as $row ) {
			if ( self::code_key( $row['oznaka'] ) === self::code_key( $oznaka ) ) {
				$products = array_map( 'strval', (array) $row['products'] );
				sort( $products );
				return array(
					'fingerprint' => hash( 'sha256', (string) wp_json_encode( array( (string) $row['id'], (string) $row['oznaka'], $this->dodjela( $row ), $products ) ) ),
					'raw'         => $fresh['raw'],
					'row'         => $row,
				);
			}
		}

		return array(
			'fingerprint' => null,
			'raw'         => $fresh['raw'],
			'row'         => null,
		);
	}

	public function switch_to_own_rows( $oznaka, $raw ) {
		$fresh = $this->read_fresh();
		if ( null === $raw || $fresh['raw'] !== $raw ) {
			return false;
		}
		$rows  = $fresh['rows'];
		$found = false;
		foreach ( $rows as $i => $row ) {
			if ( self::code_key( $row['oznaka'] ) === self::code_key( $oznaka ) ) {
				$rows[ $i ]['dodjela']  = 'odabrani';
				$rows[ $i ]['products'] = array();
				$found                  = true;
			}
		}
		if ( ! $found || ! $this->write_if_unchanged( $rows, $raw ) ) {
			return false;
		}
		$this->cached_all = null;

		return maybe_serialize( $rows );
	}

	public function undo_switch( $before, $after ) {
		global $wpdb;

		$done = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $before, self::OPTION_KEY, $after ) );
		wp_cache_delete( self::OPTION_KEY, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		$this->cached_all = null;

		return 1 === (int) $done;
	}

	private function read_fresh() {
		global $wpdb;

		CX_Sidrena_Archive::no_db_cache();
		$raw   = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION_KEY ) );
		$value = null === $raw ? array() : maybe_unserialize( $raw );
		$rows  = array();
		foreach ( is_array( $value ) ? $value : array() as $row ) {
			$clean = is_array( $row ) ? $this->sanitize_row( $row ) : null;
			if ( null !== $clean ) {
				$rows[] = self::as_typed( $clean, $row );
			}
		}

		return array(
			'rows' => $this->unique_oznake( $rows ),
			'raw'  => null === $raw ? null : (string) $raw,
		);
	}

	private function write_if_unchanged( $rows, $raw ) {
		global $wpdb;

		$value = maybe_serialize( $rows );
		if ( $value === $raw ) {
			return true;
		}
		if ( null === $raw ) {
			$done = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", self::OPTION_KEY, $value ) );
		} else {
			$done = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $value, self::OPTION_KEY, $raw ) );
		}
		wp_cache_delete( self::OPTION_KEY, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		return 1 === (int) $done;
	}

	public function set_pohrana( $id, $pohrana ) {
		return CX_Sidrena_Archive::instance()->raise_pohrana( (string) $id, $pohrana );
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
		$naziv    = isset( $row['naziv'] ) ? CX_Sidrena_Money::plain_text( (string) $row['naziv'] ) : '';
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
			'tekst'    => '1',
			'oblik'    => $oblik,
			'adresa'   => $adresa,
			'oznaka'   => $oznaka,
			'pohrana'  => $settings->sanitize_pohrana( isset( $row['pohrana'] ) ? $row['pohrana'] : 1 ),
			'products' => $products,
			'stock'    => $this->sanitize_stock( isset( $row['stock'] ) ? $row['stock'] : array() ),
			'dodjela'  => $this->dodjela( $row ),
		);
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
