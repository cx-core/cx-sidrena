<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Fields {

	public static function product_fields() {
		return array(
			array(
				'post'   => 'sidrena_cijena',
				'setter' => 'set_price',
				'kind'   => 'price',
			),
			array(
				'post'   => 'sidrena_cijena_datum',
				'setter' => 'set_date',
				'kind'   => 'text',
			),
			array(
				'post'   => 'sidrena_naziv_posebnog_oblika',
				'setter' => 'set_oblik',
				'kind'   => 'text',
			),
			array(
				'post'   => 'sidrena_jedinica_mjere',
				'setter' => 'set_jedinica',
				'kind'   => 'text',
			),
			array(
				'post'   => 'sidrena_cijena_jedinice_mjere',
				'setter' => 'set_jedinica_cijena',
				'kind'   => 'price',
			),
			array(
				'post'   => 'sidrena_cijena_cjm',
				'setter' => 'set_cjm_enabled',
				'kind'   => 'checkbox',
			),
			array(
				'post'   => 'sidrena_cijena_cjm_suffix',
				'setter' => 'set_cjm_suffix',
				'kind'   => 'text',
			),
		);
	}

	public static function save_simple( $product ) {
		if ( $product->is_type( 'variable' ) || $product->is_type( 'grouped' ) ) {
			return;
		}

		self::save_change( $product->get_id(), null );
		self::save_posted( $product->get_id(), null );
		self::save_neto( $product->get_id(), null );
	}

	public static function save_variation( $variation_id, $i ) {
		self::save_change( $variation_id, (int) $i );
		self::save_posted( $variation_id, $i );
		self::save_neto( $variation_id, (int) $i );
	}

	private static function save_change( $product_id, $index ) {
		$posted = null === $index
			? ( isset( $_POST['cx_bazna'] ) ? wp_unslash( $_POST['cx_bazna'] ) : null )
			: ( isset( $_POST['cx_bazna_var'][ $index ] ) ? wp_unslash( $_POST['cx_bazna_var'][ $index ] ) : null );
		if ( ! is_array( $posted ) || empty( $posted['open'] ) || ! class_exists( 'CX_Sidrena_History' ) ) {
			return;
		}

		$amount = isset( $posted['amount'] ) ? (string) $posted['amount'] : '';
		$date   = isset( $posted['date'] ) ? trim( sanitize_text_field( (string) $posted['date'] ) ) : '';
		$reason = isset( $posted['reason'] ) ? trim( sanitize_text_field( (string) $posted['reason'] ) ) : '';
		if ( '' === $date && class_exists( 'CX_Sidrena_Dates' ) && '' !== CX_Sidrena_Dates::kept( $product_id ) ) {
			$date = null;
		}
		$result = CX_Sidrena_History::set_bazna( $product_id, $amount, $date, '' !== $reason ? array( 'reason' => $reason ) : array() );

		if ( is_wp_error( $result ) && class_exists( 'WC_Admin_Meta_Boxes' ) ) {
			$product = wc_get_product( $product_id );
			$what    = $product ? wp_strip_all_tags( $product->get_name() ) : '#' . $product_id;
			WC_Admin_Meta_Boxes::add_error( sprintf( __( 'Bazna cijena of %1$s was not changed: %2$s', 'cx-sidrena' ), $what, $result->get_error_message() ) );
		}
	}

	private static function save_neto( $product_id, $index ) {
		$posted = null === $index
			? ( isset( $_POST['cx_neto'] ) ? wp_unslash( $_POST['cx_neto'] ) : null )
			: ( isset( $_POST['cx_neto_var'][ $index ] ) ? wp_unslash( $_POST['cx_neto_var'][ $index ] ) : null );
		if ( ! is_array( $posted ) || ! array_key_exists( 'q', $posted ) ) {
			return;
		}

		$meta     = CX_Sidrena_Product_Meta::instance();
		$quantity = is_scalar( $posted['q'] ) ? trim( str_replace( "\xc2\xa0", ' ', (string) $posted['q'] ) ) : '';
		$unit     = ( isset( $posted['u'] ) && is_scalar( $posted['u'] ) ) ? (string) $posted['u'] : '';
		if ( '' === $quantity ) {
			$meta->set_neto( $product_id, '', '' );
			return;
		}

		if ( '' === $meta->normalize_neto( $quantity ) ) {
			$error = __( 'Net quantity of %s was not saved: enter a number greater than 0, for example 200 or 0.75.', 'cx-sidrena' );
		} elseif ( '' === $meta->normalize_neto_unit( $unit ) ) {
			$error = __( 'Net quantity of %s was not saved: choose g, kg, ml or l.', 'cx-sidrena' );
		} elseif ( ! $meta->set_neto( $product_id, $quantity, $unit ) ) {
			$error = __( 'Net quantity of %s was not saved: enter a number greater than 0, for example 200 or 0.75.', 'cx-sidrena' );
		} else {
			return;
		}

		if ( class_exists( 'WC_Admin_Meta_Boxes' ) ) {
			$product = wc_get_product( $product_id );
			$what    = $product ? wp_strip_all_tags( $product->get_name() ) : '#' . $product_id;
			WC_Admin_Meta_Boxes::add_error( sprintf( $error, $what ) );
		}
	}

	private static function save_posted( $product_id, $index ) {
		$meta   = CX_Sidrena_Product_Meta::instance();
		$cjm_on = ( 'yes' === CX_Sidrena_Settings::instance()->get( 'enable_cjm' ) );

		foreach ( self::product_fields() as $field ) {
			if ( in_array( $field['setter'], array( 'set_price', 'set_date' ), true ) ) {
				continue;
			}

			$needs_cjm = in_array( $field['setter'], array( 'set_cjm_enabled', 'set_cjm_suffix' ), true );
			if ( $needs_cjm && ! $cjm_on ) {
				continue;
			}

			if ( 'checkbox' === $field['kind'] ) {
				$meta->{$field['setter']}( $product_id, self::posted_checkbox( $field['post'], $index ) );
				continue;
			}

			$raw = self::posted_value( $field['post'], $index );

			if ( false === $raw ) {
				continue;
			}

			if ( 'text' === $field['kind'] ) {
				$meta->{$field['setter']}( $product_id, sanitize_text_field( $raw ) );
				continue;
			}

			$meta->{$field['setter']}( $product_id, $raw );
		}
	}

	private static function posted_value( $key, $index ) {
		if ( null === $index ) {
			if ( ! isset( $_POST[ $key ] ) ) {
				return false;
			}

			return wp_unslash( $_POST[ $key ] );
		}

		if ( ! isset( $_POST[ $key ] ) || ! is_array( $_POST[ $key ] ) || ! array_key_exists( $index, $_POST[ $key ] ) ) {
			return false;
		}

		return wp_unslash( $_POST[ $key ][ $index ] );
	}

	private static function posted_checkbox( $key, $index ) {
		if ( null === $index ) {
			return isset( $_POST[ $key ] );
		}

		return isset( $_POST[ $key ] ) && is_array( $_POST[ $key ] ) && isset( $_POST[ $key ][ $index ] );
	}
}
