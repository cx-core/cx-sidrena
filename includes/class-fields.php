<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Fields {

	public static function product_fields() {
		$list = array();
		foreach ( array(
			'sidrena_cijena'                => array( 'set_price', 'price' ),
			'sidrena_cijena_datum'          => array( 'set_date', 'text' ),
			'sidrena_naziv_posebnog_oblika' => array( 'set_oblik', 'text' ),
			'sidrena_jedinica_mjere'        => array( 'set_jedinica', 'text' ),
			'sidrena_cijena_jedinice_mjere' => array( 'set_jedinica_cijena', 'price' ),
			'sidrena_cijena_cjm'            => array( 'set_cjm_enabled', 'checkbox' ),
			'sidrena_cijena_cjm_suffix'     => array( 'set_cjm_suffix', 'text' ),
		) as $name => $how ) {
			$list[] = array(
				'post'   => $name,
				'setter' => $how[0],
				'kind'   => $how[1],
			);
		}

		return $list;
	}

	public static function save_simple( $product ) {
		foreach ( array( 'variable', 'grouped' ) as $holder ) {
			if ( $product->is_type( $holder ) ) {
				return;
			}
		}

		$id = $product->get_id();
		self::save_change( $id, null );
		self::save_free_fields( $id, null );
		self::save_neto( $id, null );
	}

	public static function save_quick( $product ) {
		if ( $product->is_type( CX_Sidrena_History::PARENT_TYPES ) ) {
			return;
		}

		$id = $product->get_id();
		$posted = isset( $_POST['cx_bazna'] ) ? wp_unslash( $_POST['cx_bazna'] ) : null;
		if ( is_array( $posted ) && isset( $posted['amount'] ) && is_scalar( $posted['amount'] ) && '' !== trim( (string) $posted['amount'] ) ) {
			self::save_change( $id, null, false );
		}
		self::save_neto( $id, null, false );
	}

	public static function save_variation( $variation_id, $i ) {
		$place = (int) $i;
		self::save_change( $variation_id, $place );
		self::save_free_fields( $variation_id, $i );
		self::save_neto( $variation_id, $place );
	}

	private static function save_change( $product_id, $index, $report = true ) {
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

		if ( $report && is_wp_error( $result ) && class_exists( 'WC_Admin_Meta_Boxes' ) ) {
			$product = wc_get_product( $product_id );
			$what    = $product ? wp_strip_all_tags( $product->get_name() ) : '#' . $product_id;
			WC_Admin_Meta_Boxes::add_error( sprintf( __( 'Bazna cijena of %1$s was not changed: %2$s', 'cx-sidrena' ), $what, $result->get_error_message() ) );
		}
	}

	private static function save_neto( $product_id, $index, $report = true ) {
		$posted = null === $index
			? ( isset( $_POST['cx_neto'] ) ? wp_unslash( $_POST['cx_neto'] ) : null )
			: ( isset( $_POST['cx_neto_var'][ $index ] ) ? wp_unslash( $_POST['cx_neto_var'][ $index ] ) : null );
		if ( ! is_array( $posted ) || ! array_key_exists( 'q', $posted ) ) {
			return;
		}

		$meta     = self::meta();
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

		if ( $report && class_exists( 'WC_Admin_Meta_Boxes' ) ) {
			$product = wc_get_product( $product_id );
			$what    = $product ? wp_strip_all_tags( $product->get_name() ) : '#' . $product_id;
			WC_Admin_Meta_Boxes::add_error( sprintf( $error, $what ) );
		}
	}

	private static function save_free_fields( $product_id, $index ) {
		$meta     = self::meta();
		$unit_box = 'yes' === CX_Sidrena_Settings::instance()->get( 'enable_cjm' );
		$change   = array( 'set_price', 'set_date' );
		$unit     = array( 'set_cjm_enabled', 'set_cjm_suffix' );

		foreach ( self::product_fields() as $entry ) {
			$setter = $entry['setter'];
			if ( in_array( $setter, $change, true ) || ( ! $unit_box && in_array( $setter, $unit, true ) ) ) {
				continue;
			}

			$box               = 'checkbox' === $entry['kind'];
			list( $sent, $in ) = self::read( $entry['post'], $index, $box );
			if ( $box ) {
				$meta->$setter( $product_id, $sent );
			} elseif ( $sent ) {
				$meta->$setter( $product_id, 'text' === $entry['kind'] ? sanitize_text_field( $in ) : $in );
			}
		}
	}

	private static function read( $name, $index, $box ) {
		$all = isset( $_POST[ $name ] ) ? $_POST[ $name ] : null;
		if ( null === $index ) {
			return array( null !== $all, null === $all ? null : wp_unslash( $all ) );
		}
		if ( ! is_array( $all ) ) {
			return array( false, null );
		}

		$there = $box ? isset( $all[ $index ] ) : array_key_exists( $index, $all );
		return array( $there, $there ? wp_unslash( $all[ $index ] ) : null );
	}

	private static function meta() {
		return CX_Sidrena_Product_Meta::instance();
	}
}
