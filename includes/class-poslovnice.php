<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Poslovnice {

	const OPTION_KEY = 'cx_sidrena_poslovnice';

	private static $instance = null;

	private $cached_all;

	private $published = null;

	private $published_parts = array();

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function all() {
		$known = $this->cached_all;
		if ( is_array( $known ) ) {
			return $known;
		}
		$option = get_option( self::OPTION_KEY, array() );
		$places = array();
		foreach ( is_array( $option ) ? $option : array() as $kept ) {
			$place = is_array( $kept ) ? $this->sanitize_row( $kept ) : null;
			if ( is_array( $place ) ) {
				$places[] = self::as_typed( $place, $kept );
			}
		}
		$known            = $this->unique_oznake( $places );
		$this->cached_all = $known;

		return $known;
	}

	public function get_by_oznaka( $oznaka ) {
		$code = CX_Sidrena_Settings::instance()->normalize_oznaka( $oznaka );
		if ( '' !== $code ) {
			foreach ( $this->all() as $place ) {
				if ( $code === $place['oznaka'] ) {
					return $place;
				}
			}
		}

		return null;
	}

	public function with_products() {
		return array_values( array_filter( $this->all(), array( $this, 'has_rows' ) ) );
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
		return array_values( array_filter( $this->all(), array( $this, 'has_offer' ) ) );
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
			foreach ( cx_sidrena_dir_list( trailingslashit( $dir ), array( '*' ) ) as $path ) {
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

		$opts    = CX_Sidrena_Settings::instance();
		$webshop = $opts->normalize_oznaka( (string) $opts->get( 'file_oznaka', '001' ) ) ?: '001';
		if ( $code !== $webshop ) {
			return true;
		}

		$oblik  = $opts->sanitize_file_part( isset( $row['oblik'] ) ? $row['oblik'] : '', '' );
		$adresa = $opts->sanitize_file_part( isset( $row['adresa'] ) ? $row['adresa'] : '', '' );
		if ( '' === $oblik || '' === $adresa ) {
			return true;
		}
		$web_adresa = $opts->sanitize_file_part( $opts->get( 'file_adresa', '' ), '' );
		if ( '' === $web_adresa ) {
			$web_adresa = $opts->sanitize_file_part( $opts->default_file_address(), 'webshop' );
		}
		$web_pair = $opts->sanitize_file_part( $opts->get( 'file_oblik', 'webshop' ), 'webshop' ) . "\0" . $web_adresa;
		foreach ( array_keys( $this->published_parts[ $code ] ) as $pair ) {
			if ( $pair !== $web_pair || $pair === $oblik . "\0" . $adresa ) {
				return true;
			}
		}

		return false;
	}

	public function form_rows() {
		$rows = array();
		foreach ( $this->all() as $place ) {
			$place['dodjela']    = $this->dodjela( $place );
			$place['objavljeno'] = $this->is_row_published( $place );
			unset( $place['stock'] );
			$rows[] = $place;
		}

		return $rows;
	}

	public function problems() {
		$opts    = CX_Sidrena_Settings::instance();
		$webshop = self::code_key( $opts->normalize_oznaka( (string) $opts->get( 'file_oznaka', '001' ) ) ?: '001' );
		$places  = $this->all();
		$name    = static function ( $row ) {
			return '' !== $row['naziv'] ? $row['naziv'] : $row['oznaka'];
		};

		$found = array();
		foreach ( $places as $i => $row ) {
			$one     = array( 'naziv' => $name( $row ), 'oznaka' => $row['oznaka'] );
			$address = '' !== trim( (string) $row['adresa'] );
			$kind    = '' !== trim( (string) $row['oblik'] );
			if ( ! $address || ! $kind ) {
				$found[] = array( 'type' => $address ? 'no_kind' : ( $kind ? 'no_address' : 'no_both' ) ) + $one;
			}
			if ( self::code_key( $row['oznaka'] ) === $webshop ) {
				$found[] = array( 'type' => 'same_code_webshop', 'locked' => $this->is_row_published( $row ) ) + $one;
			}
			foreach ( $places as $j => $other ) {
				if ( $j <= $i || self::code_key( $other['oznaka'] ) !== self::code_key( $row['oznaka'] ) ) {
					continue;
				}
				$a = $this->is_row_published( $row );
				$b = $this->is_row_published( $other );
				list( $first, $second ) = ( $a || ! $b ) ? array( $row, $other ) : array( $other, $row );
				$found[] = array(
					'type'    => 'same_code_pair',
					'naziv'   => $name( $first ),
					'oznaka'  => $first['oznaka'],
					'naziv2'  => $name( $second ),
					'oznaka2' => $second['oznaka'],
					'locked'  => $a && $b,
				);
			}
			if ( ! $this->has_offer( $row ) ) {
				$found[] = array( 'type' => 'nothing' ) + $one;
			}
		}

		return $found;
	}

	public function assigned_ids_lookup() {
		$picked = array();
		foreach ( $this->all() as $place ) {
			if ( 'svi' !== $this->dodjela( $place ) ) {
				$picked += array_fill_keys( array_map( 'strval', $place['products'] ), true );
			}
		}

		return $picked;
	}

	public function save( $rows ) {
		$written = $this->clean_rows( $rows );
		update_option( self::OPTION_KEY, $written, false );
		$this->cached_all = $written;

		return $written;
	}

	private function clean_rows( $rows ) {
		$places = array();
		$ids    = array();
		foreach ( is_array( $rows ) ? $rows : array() as $given ) {
			$place = is_array( $given ) ? $this->sanitize_row( $given ) : null;
			if ( null === $place ) {
				continue;
			}
			if ( '' !== $place['id'] ) {
				if ( isset( $ids[ $place['id'] ] ) ) {
					$place['id'] = '';
				} else {
					$ids[ $place['id'] ] = true;
				}
			}
			$places[] = $place;
		}
		$places = $this->unique_oznake( $places );
		$number = $this->next_id( $places );
		foreach ( array_keys( $places ) as $at ) {
			if ( '' === $places[ $at ]['id'] ) {
				$places[ $at ]['id'] = 'p' . $number++;
			}
		}

		return $places;
	}

	public function save_from_json( $json ) {
		$list = json_decode( (string) $json, true );

		return $this->save( is_array( $list ) ? $list : array() );
	}

	public function save_from_form( $posted, $loaded, $webshop ) {
		$posted = is_array( $posted ) ? array_values( $posted ) : array();
		for ( $try = 0; $try < 2; $try++ ) {
			$fresh = $this->read_fresh();
			$plan  = $this->plan_form_save( $posted, $loaded, $webshop, $fresh['rows'] );
			if ( is_wp_error( $plan ) ) {
				return $plan;
			}
			$written = $this->clean_rows( $plan['rows'] );
			if ( $this->write_if_unchanged( $written, $fresh['raw'] ) ) {
				$this->cached_all = $written;
				return array(
					'saved'   => $written,
					'deleted' => $plan['deleted'],
					'renamed' => $plan['renamed'],
				);
			}
		}

		return new WP_Error( 'cx_outlet_error', 'zauzeto' );
	}

	public function plan_from_form( $posted, $loaded, $webshop ) {
		$posted = is_array( $posted ) ? array_values( $posted ) : array();
		$fresh  = $this->read_fresh();
		$plan   = $this->plan_form_save( $posted, $loaded, $webshop, $fresh['rows'] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}

		return array(
			'written' => $this->clean_rows( $plan['rows'] ),
			'raw'     => $fresh['raw'],
			'deleted' => $plan['deleted'],
			'renamed' => $plan['renamed'],
		);
	}

	public function write_plan( $plan ) {
		if ( ! $this->write_if_unchanged( $plan['written'], $plan['raw'] ) ) {
			return false;
		}
		$this->cached_all = $plan['written'];

		return true;
	}

	public function form_empties( $posted ) {
		$stored = $this->read_fresh()['rows'];
		if ( array() === $stored ) {
			return false;
		}
		$ids = array();
		foreach ( $stored as $place ) {
			if ( '' !== $place['id'] ) {
				$ids[ $place['id'] ] = true;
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
		$typed = $clean;
		if ( empty( $raw['tekst'] ) ) {
			$typed['naziv'] = CX_Sidrena_Money::legacy_text( (string) $clean['naziv'] );
		}

		return $typed;
	}

	private function plan_form_save( $posted, $loaded, $webshop, $stored ) {
		$opts  = CX_Sidrena_Settings::instance();
		$known = array();
		foreach ( $stored as $place ) {
			if ( '' !== $place['id'] ) {
				$known[ $place['id'] ] = $place;
			}
		}
		$shown = array();
		if ( is_array( $loaded ) ) {
			foreach ( $loaded as $id ) {
				$shown[ strtolower( (string) $id ) ] = true;
			}
		} else {
			$shown = array_fill_keys( array_keys( $known ), true );
		}

		$web_new = $opts->normalize_oznaka( $webshop ) ?: '001';
		$web_old = $opts->normalize_oznaka( (string) $opts->get( 'file_oznaka', '001' ) ) ?: '001';
		$taken   = array( self::code_key( $web_new ) => 'webshop' );
		$sent  = array();
		foreach ( $posted as $raw ) {
			$id = is_array( $raw ) && isset( $raw['id'] ) ? strtolower( preg_replace( '/[^a-z0-9]/i', '', (string) $raw['id'] ) ) : '';
			if ( '' === $id || ! isset( $known[ $id ] ) ) {
				continue;
			}
			$sent[ $id ] = true;
			$typed       = $opts->normalize_oznaka( isset( $raw['oznaka'] ) ? $raw['oznaka'] : '' );
			if ( '' !== $typed && self::code_key( $typed ) === self::code_key( $known[ $id ]['oznaka'] ) ) {
				$taken[ self::code_key( $typed ) ] = 'unchanged';
			}
		}
		foreach ( $stored as $place ) {
			if ( '' !== $place['id'] && ! isset( $sent[ $place['id'] ] ) && ! isset( $shown[ $place['id'] ] ) ) {
				$taken[ self::code_key( $place['oznaka'] ) ] = 'kept';
			}
		}
		foreach ( array_keys( $this->published_oznake() ) as $code ) {
			if ( ! isset( $taken[ self::code_key( $code ) ] ) ) {
				$taken[ self::code_key( $code ) ] = 'arhiva';
			}
		}

		$errors = array();
		$plan   = array();
		foreach ( $posted as $n => $raw ) {
			if ( ! is_array( $raw ) ) {
				continue;
			}
			$id      = isset( $raw['id'] ) ? strtolower( preg_replace( '/[^a-z0-9]/i', '', (string) $raw['id'] ) ) : '';
			$before  = isset( $known[ $id ] ) ? $known[ $id ] : null;
			$name    = isset( $raw['naziv'] ) ? CX_Sidrena_Money::plain_text( (string) $raw['naziv'] ) : '';
			$kind    = isset( $raw['oblik'] ) ? trim( sanitize_text_field( (string) $raw['oblik'] ) ) : '';
			$address = isset( $raw['adresa'] ) ? trim( sanitize_text_field( (string) $raw['adresa'] ) ) : '';
			$typed   = $opts->normalize_oznaka( isset( $raw['oznaka'] ) ? $raw['oznaka'] : '' );
			if ( null === $before && '' === $name && '' === $address && '' === $typed && empty( $raw['products'] ) ) {
				continue;
			}
			if ( '' === $address ) {
				$errors[] = 'adresa:' . $n;
			}
			if ( '' === $kind ) {
				$errors[] = 'vrsta:' . $n;
			}

			$place_code = $typed;
			if ( null !== $before && '' !== $typed && self::code_key( $typed ) === self::code_key( $before['oznaka'] ) ) {
				$place_code = $before['oznaka'];
			} elseif ( null !== $before && $this->is_row_published( $before ) ) {
				$errors[] = 'oznaka:' . $n;
			} elseif ( '' !== $typed ) {
				$place_code = strtoupper( $typed );
				$key        = self::code_key( $place_code );
				if ( 'webshop' === strtolower( $typed ) ) {
					$errors[] = 'rijec:' . $n;
				} elseif ( isset( $taken[ $key ] ) ) {
					$errors[] = ( 'arhiva' === $taken[ $key ] ? 'arhiva:' : 'oznaka:' ) . $n;
				}
				$taken[ $key ] = $n;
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

			$plan[] = array(
				'id'       => null !== $before ? $id : '',
				'naziv'    => $name,
				'oblik'    => $kind,
				'adresa'   => $address,
				'oznaka'   => $place_code,
				'pohrana'  => isset( $raw['pohrana'] ) ? $raw['pohrana'] : ( null !== $before ? $before['pohrana'] : 1 ),
				'products' => $products,
				'stock'    => null !== $before ? $before['stock'] : array(),
				'dodjela'  => $dodjela,
			);
		}

		$deleted = array();
		foreach ( $stored as $place ) {
			if ( '' === $place['id'] || isset( $sent[ $place['id'] ] ) ) {
				continue;
			}
			if ( isset( $shown[ $place['id'] ] ) ) {
				$deleted[] = $place['oznaka'];
				continue;
			}
			$plan[] = $place;
		}

		if ( self::code_key( $web_new ) !== self::code_key( $web_old ) ) {
			foreach ( $plan as $row ) {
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
		foreach ( $plan as $i => $row ) {
			if ( '' !== $row['oznaka'] ) {
				continue;
			}
			while ( isset( $taken[ str_pad( (string) $next, 3, '0', STR_PAD_LEFT ) ] ) ) {
				++$next;
			}
			$plan[ $i ]['oznaka'] = str_pad( (string) $next, 3, '0', STR_PAD_LEFT );
			$taken[ $plan[ $i ]['oznaka'] ] = 'new';
		}

		$renamed = array();
		foreach ( $plan as $row ) {
			if ( '' !== $row['id'] && isset( $known[ $row['id'] ] ) && $known[ $row['id'] ]['oznaka'] !== $row['oznaka'] && isset( $sent[ $row['id'] ] ) ) {
				$renamed[ $known[ $row['id'] ]['oznaka'] ] = $row['oznaka'];
			}
		}

		return array(
			'rows'    => $plan,
			'deleted' => $deleted,
			'renamed' => $renamed,
		);
	}

	public function first_with_own_rows() {
		$codes  = array();
		$manual = CX_Sidrena_Catalog::instance();
		foreach ( $manual->all() as $row ) {
			$codes[ $manual->row_poslovnica( $row ) ] = true;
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
			$place = is_array( $row ) ? $this->sanitize_row( $row ) : null;
			if ( null !== $place ) {
				$rows[] = self::as_typed( $place, $row );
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
		$picked = array();
		foreach ( $this->all() as $place ) {
			$picked += array_fill_keys( array_map( 'strval', $place['products'] ), true );
		}
		$named = array();
		foreach ( array_keys( $picked ) as $id ) {
			$named[ $id ] = $this->product_label( $id );
		}

		return $named;
	}

	public function product_label( $product_id ) {
		$id = (string) $product_id;
		if ( ! CX_Sidrena_Plugin::woocommerce_active() || ! function_exists( 'wc_get_product' ) ) {
			$manual = CX_Sidrena_Catalog::instance()->get( $id );
			if ( ! is_array( $manual ) ) {
				return '#' . $id;
			}
			return '' === $manual['sku'] ? $manual['naziv'] : $manual['naziv'] . ' (' . $manual['sku'] . ')';
		}
		$item = wc_get_product( absint( $id ) );

		return $item ? wp_strip_all_tags( $item->get_name() ) : '#' . $id;
	}

	private function sanitize_row( $row ) {
		$opts  = CX_Sidrena_Settings::instance();
		$text  = static function ( $key ) use ( $row ) {
			return isset( $row[ $key ] ) ? sanitize_text_field( (string) $row[ $key ] ) : '';
		};
		$name  = isset( $row['naziv'] ) ? CX_Sidrena_Money::plain_text( (string) $row['naziv'] ) : '';
		$where = $text( 'adresa' );
		$kind  = $text( 'oblik' );
		$picks = $this->sanitize_products( $row['products'] ?? array() );
		if ( '' === $name . $where . $kind && array() === $picks ) {
			return null;
		}
		$id = preg_replace( '/[^a-z0-9]/', '', strtolower( (string) ( $row['id'] ?? '' ) ) );
		if ( ! is_string( $id ) || 1 !== preg_match( '/^p[0-9]+$/', $id ) ) {
			$id = '';
		}
		$code = $opts->normalize_oznaka( $row['oznaka'] ?? '' );

		return array(
			'id'       => $id,
			'naziv'    => $name,
			'tekst'    => '1',
			'oblik'    => $kind,
			'adresa'   => $where,
			'oznaka'   => '' !== $code ? $code : '001',
			'pohrana'  => $opts->sanitize_pohrana( $row['pohrana'] ?? 1 ),
			'products' => $picks,
			'stock'    => $this->sanitize_stock( $row['stock'] ?? array() ),
			'dodjela'  => $this->dodjela( $row ),
		);
	}

	public function stock_map( $oznaka ) {
		$place = $this->get_by_oznaka( $oznaka );

		return is_array( $place ) && isset( $place['stock'] ) && is_array( $place['stock'] ) ? $place['stock'] : array();
	}

	private function sanitize_products( $raw ) {
		$picked = array();
		foreach ( is_array( $raw ) ? $raw : array() as $one ) {
			$digits = preg_replace( '/\D/', '', (string) $one );
			if ( is_string( $digits ) && '' !== $digits && '0' !== $digits && ! isset( $picked[ $digits ] ) ) {
				$picked[ $digits ] = $digits;
			}
		}

		return array_values( $picked );
	}

	private function sanitize_stock( $raw ) {
		$flags = array();
		foreach ( is_array( $raw ) ? $raw : array() as $key => $flag ) {
			$digits = preg_replace( '/\D/', '', (string) $key );
			if ( is_string( $digits ) && '' !== $digits && '0' !== $digits ) {
				$flags[ $digits ] = CX_Sidrena_Money::normalize_dostupnost( $flag );
			}
		}

		return $flags;
	}

	private function unique_oznake( $rows ) {
		$taken = array();
		foreach ( array_keys( $rows ) as $at ) {
			$code = (string) $rows[ $at ]['oznaka'];
			for ( $tries = 0; $tries < 1000 && isset( $taken[ $code ] ); $tries++ ) {
				$code = ctype_digit( $code ) ? str_pad( (string) ( 1 + (int) $code ), strlen( $code ), '0', STR_PAD_LEFT ) : $code . '2';
			}
			$rows[ $at ]['oznaka'] = $code;
			$taken[ $code ]        = true;
		}

		return $rows;
	}

	private function next_id( $rows ) {
		$numbers = array( 0 );
		foreach ( $rows as $place ) {
			$id = (string) $place['id'];
			if ( 1 === preg_match( '/^p([0-9]+)$/', $id, $hit ) ) {
				$numbers[] = (int) $hit[1];
			}
		}

		return 1 + max( $numbers );
	}
}
