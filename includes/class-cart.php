<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Cart {

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		add_filter( 'rest_request_after_callbacks', array( $this, 'filter_response' ), 20, 3 );
		add_filter( 'woocommerce_hydration_request_after_callbacks', array( $this, 'filter_response' ), 20, 3 );
	}

	public function filter_response( $response, $handler, $request ) {
		if ( ! $response instanceof WP_HTTP_Response || ! $request instanceof WP_REST_Request ) {
			return $response;
		}

		$route    = $request->get_route();
		$products = self::carries_products( $route );
		if ( ! $products && ! self::carries_cart( $route ) ) {
			return $response;
		}

		if ( class_exists( 'CX_Sidrena_Compat' ) && CX_Sidrena_Compat::lowest_price_plugin_active() ) {
			return $response;
		}

		$data = $response->get_data();
		if ( ! is_array( $data ) ) {
			return $response;
		}

		$response->set_data( $products ? self::one_price_products( $data ) : self::one_price( $data ) );

		return $response;
	}

	public static function carries_products( $route ) {
		return (bool) preg_match( '#^/wc/store(?:/v\d+)?/products(?:/(?!(?:collection-data|attributes|categories|tags|brands|reviews)(?:/|$))[^/]+)?/?$#', (string) $route );
	}

	public static function one_price_products( array $data ) {
		if ( isset( $data['id'], $data['prices'] ) ) {
			return self::one_price_product( $data );
		}

		if ( $data && array_keys( $data ) === range( 0, count( $data ) - 1 ) ) {
			foreach ( $data as $i => $product ) {
				$data[ $i ] = self::one_price_product( $product );
			}
		}

		return $data;
	}

	private static function one_price_product( $product ) {
		if ( ! is_array( $product ) || ! isset( $product['prices'] ) ) {
			return $product;
		}

		$was_object = is_object( $product['prices'] );
		$prices     = (array) $product['prices'];
		if ( ! isset( $prices['price'] ) ) {
			return $product;
		}

		$on_sale = ! empty( $product['on_sale'] ) || ( isset( $prices['regular_price'] ) && (string) $prices['regular_price'] !== (string) $prices['price'] );
		if ( ! $on_sale ) {
			return $product;
		}

		foreach ( array( 'regular_price', 'sale_price' ) as $key ) {
			if ( array_key_exists( $key, $prices ) ) {
				$prices[ $key ] = $prices['price'];
			}
		}
		$product['prices'] = $was_object ? (object) $prices : $prices;
		if ( array_key_exists( 'on_sale', $product ) ) {
			$product['on_sale'] = false;
		}

		return $product;
	}

	public static function carries_cart( $route ) {
		return (bool) preg_match( '#^/wc/store(?:/v\d+)?/(?:cart|checkout)(?:/|$)#', (string) $route );
	}

	public static function one_price( array $data ) {
		$data = self::one_price_cart( $data );

		if ( isset( $data['__experimentalCart'] ) ) {
			$data['__experimentalCart'] = self::one_price_cart( $data['__experimentalCart'] );
		}

		if ( isset( $data['data'] ) && is_array( $data['data'] ) && isset( $data['data']['cart'] ) ) {
			$data['data']['cart'] = self::one_price_cart( $data['data']['cart'] );
		}

		if ( isset( $data['key'], $data['prices'] ) ) {
			return self::one_price_item( $data );
		}

		if ( $data && array_keys( $data ) === range( 0, count( $data ) - 1 ) ) {
			foreach ( $data as $i => $item ) {
				$data[ $i ] = self::one_price_item( $item );
			}
		}

		return $data;
	}

	private static function one_price_cart( $cart ) {
		$was_object = $cart instanceof stdClass;
		if ( ! is_array( $cart ) && ! $was_object ) {
			return $cart;
		}

		$cart = (array) $cart;
		foreach ( array( 'items', 'cross_sells' ) as $list ) {
			if ( isset( $cart[ $list ] ) && is_array( $cart[ $list ] ) ) {
				foreach ( $cart[ $list ] as $i => $line ) {
					$cart[ $list ][ $i ] = self::one_price_item( $line );
				}
			}
		}

		return $was_object ? (object) $cart : $cart;
	}

	private static function one_price_item( $item ) {
		if ( ! is_array( $item ) || ! isset( $item['prices'] ) ) {
			return $item;
		}

		$was_object = is_object( $item['prices'] );
		$prices     = (array) $item['prices'];

		if ( isset( $prices['price'] ) && array_key_exists( 'regular_price', $prices ) ) {
			$prices['regular_price'] = $prices['price'];
		}

		if ( isset( $prices['raw_prices'] ) ) {
			$raw_was_object = is_object( $prices['raw_prices'] );
			$raw            = (array) $prices['raw_prices'];
			if ( isset( $raw['price'] ) && array_key_exists( 'regular_price', $raw ) ) {
				$raw['regular_price'] = $raw['price'];
			}
			$prices['raw_prices'] = $raw_was_object ? (object) $raw : $raw;
		}

		$item['prices'] = $was_object ? (object) $prices : $prices;

		return $item;
	}
}
