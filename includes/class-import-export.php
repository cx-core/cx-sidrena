<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Import_Export {

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		add_filter( 'woocommerce_product_export_column_names', array( $this, 'export_columns' ) );
		add_filter( 'woocommerce_product_export_product_default_columns', array( $this, 'export_columns' ) );
		add_filter( 'woocommerce_product_export_product_column_sidrena_cijena', array( $this, 'export_price' ), 10, 2 );
		add_filter( 'woocommerce_product_export_product_column_sidrena_cijena_datum', array( $this, 'export_date' ), 10, 2 );
		add_filter( 'woocommerce_product_export_product_column_sidrena_cijena_cjm', array( $this, 'export_cjm' ), 10, 2 );
		add_filter( 'woocommerce_product_export_product_column_sidrena_cijena_cjm_suffix', array( $this, 'export_cjm_suffix' ), 10, 2 );
		add_filter( 'woocommerce_product_export_product_column_sidrena_naziv_posebnog_oblika', array( $this, 'export_oblik' ), 10, 2 );
		add_filter( 'woocommerce_product_export_product_column_sidrena_jedinica_mjere', array( $this, 'export_jedinica' ), 10, 2 );
		add_filter( 'woocommerce_product_export_product_column_sidrena_cijena_jedinice_mjere', array( $this, 'export_jedinica_cijena' ), 10, 2 );
		add_filter( 'woocommerce_csv_product_import_mapping_options', array( $this, 'import_options' ) );
		add_filter( 'woocommerce_csv_product_import_mapping_default_columns', array( $this, 'import_default_columns' ) );
		add_filter( 'woocommerce_product_import_pre_insert_product_object', array( $this, 'import_values' ), 10, 2 );
	}

	public function export_columns( $columns ) {
		$columns['sidrena_cijena']            = __( 'Sidrena cijena', 'cx-sidrena' );
		$columns['sidrena_cijena_datum']      = __( 'Sidrena cijena date', 'cx-sidrena' );
		$columns['sidrena_cijena_cjm']                 = __( 'Sidrena cijena CJM', 'cx-sidrena' );
		$columns['sidrena_cijena_cjm_suffix']          = __( 'Sidrena cijena CJM suffix', 'cx-sidrena' );
		$columns['sidrena_naziv_posebnog_oblika']      = __( 'Name of special form of sale', 'cx-sidrena' );
		$columns['sidrena_jedinica_mjere']             = __( 'Unit of measure', 'cx-sidrena' );
		$columns['sidrena_cijena_jedinice_mjere']      = __( 'Unit price', 'cx-sidrena' );
		return $columns;
	}

	public function export_price( $value, $product ) {
		return CX_Sidrena_Product_Meta::instance()->get_price( $product->get_id() );
	}

	public function export_date( $value, $product ) {
		return CX_Sidrena_Product_Meta::instance()->get_date( $product->get_id() );
	}

	public function export_cjm( $value, $product ) {
		return CX_Sidrena_Product_Meta::instance()->is_cjm_enabled( $product->get_id() ) ? 'yes' : 'no';
	}

	public function export_cjm_suffix( $value, $product ) {
		return CX_Sidrena_Product_Meta::instance()->get_cjm_suffix( $product->get_id() );
	}

	public function export_oblik( $value, $product ) {
		return CX_Sidrena_Product_Meta::instance()->get_oblik( $product->get_id() );
	}

	public function export_jedinica( $value, $product ) {
		return CX_Sidrena_Product_Meta::instance()->get_jedinica( $product->get_id() );
	}

	public function export_jedinica_cijena( $value, $product ) {
		return CX_Sidrena_Product_Meta::instance()->get_jedinica_cijena( $product->get_id() );
	}

	public function import_options( $options ) {
		$options['sidrena_cijena']            = __( 'Sidrena cijena', 'cx-sidrena' );
		$options['sidrena_cijena_datum']      = __( 'Sidrena cijena date', 'cx-sidrena' );
		$options['sidrena_cijena_cjm']        = __( 'Sidrena cijena CJM', 'cx-sidrena' );
		$options['sidrena_cijena_cjm_suffix']     = __( 'Sidrena cijena CJM suffix', 'cx-sidrena' );
		$options['sidrena_naziv_posebnog_oblika'] = __( 'Name of special form of sale', 'cx-sidrena' );
		$options['sidrena_jedinica_mjere']        = __( 'Unit of measure', 'cx-sidrena' );
		$options['sidrena_cijena_jedinice_mjere'] = __( 'Unit price', 'cx-sidrena' );
		return $options;
	}

	public function import_default_columns( $columns ) {
		$columns[ __( 'Sidrena cijena', 'cx-sidrena' ) ]            = 'sidrena_cijena';
		$columns[ __( 'Sidrena cijena date', 'cx-sidrena' ) ]      = 'sidrena_cijena_datum';
		$columns[ __( 'Sidrena cijena CJM', 'cx-sidrena' ) ]        = 'sidrena_cijena_cjm';
		$columns[ __( 'Sidrena cijena CJM suffix', 'cx-sidrena' ) ] = 'sidrena_cijena_cjm_suffix';
		$columns['Sidrena cijena']                                     = 'sidrena_cijena';
		$columns['Sidrena cijena datum']                               = 'sidrena_cijena_datum';
		$columns['Sidrena cijena CJM']                                 = 'sidrena_cijena_cjm';
		$columns['Sidrena cijena CJM dodatak']                         = 'sidrena_cijena_cjm_suffix';
		$columns[ __( 'Name of special form of sale', 'cx-sidrena' ) ] = 'sidrena_naziv_posebnog_oblika';
		$columns[ __( 'Unit of measure', 'cx-sidrena' ) ]                = 'sidrena_jedinica_mjere';
		$columns[ __( 'Unit price', 'cx-sidrena' ) ]      = 'sidrena_cijena_jedinice_mjere';
		$columns['Naziv posebnog oblika prodaje'] = 'sidrena_naziv_posebnog_oblika';
		$columns['Jedinica mjere']                = 'sidrena_jedinica_mjere';
		$columns['Cijena za jedinicu mjere']      = 'sidrena_cijena_jedinice_mjere';
		$columns['Sidrena cijena date']          = 'sidrena_cijena_datum';
		$columns['Sidrena cijena CJM suffix']    = 'sidrena_cijena_cjm_suffix';
		$columns['Name of special form of sale'] = 'sidrena_naziv_posebnog_oblika';
		$columns['Unit of measure']              = 'sidrena_jedinica_mjere';
		$columns['Unit price']                   = 'sidrena_cijena_jedinice_mjere';
		return $columns;
	}

	public function import_values( $product, $data ) {
		$meta = CX_Sidrena_Product_Meta::instance();

		if ( isset( $data['sidrena_cijena'] ) ) {
			$price = $meta->normalize_price( $data['sidrena_cijena'] );
			if ( '' !== $price ) {
				$product->update_meta_data( CX_SIDRENA_META_PRICE, $price );
			}
		}

		if ( isset( $data['sidrena_cijena_datum'] ) ) {
			$date = sanitize_text_field( (string) $data['sidrena_cijena_datum'] );
			if ( '' !== $date ) {
				$product->update_meta_data( CX_SIDRENA_META_DATE, $date );
			}
		}

		foreach ( isset( $data['meta_data'] ) ? (array) $data['meta_data'] : array() as $m ) {
			if ( isset( $m['key'], $m['value'] ) && self::is_ours( (string) $m['key'] ) && '' === trim( (string) $m['value'] ) ) {
				self::keep_stored( $product, $m['key'] );
			}
		}

		$cjm = self::cell( $data, 'sidrena_cijena_cjm' );
		if ( null !== $cjm ) {
			if ( 'yes' === strtolower( $cjm ) ) {
				$product->update_meta_data( CX_SIDRENA_META_CJM, 'yes' );
			} else {
				$product->delete_meta_data( CX_SIDRENA_META_CJM );
			}
		}

		$suffix = self::cell( $data, 'sidrena_cijena_cjm_suffix' );
		if ( '' === $suffix ) {
			$product->delete_meta_data( CX_SIDRENA_META_CJM_SUFFIX );
		} elseif ( null !== $suffix ) {
			$product->update_meta_data( CX_SIDRENA_META_CJM_SUFFIX, $suffix );
		}

		$name = self::cell( $data, 'sidrena_naziv_posebnog_oblika' );
		if ( '' === $name ) {
			$product->delete_meta_data( CX_SIDRENA_META_OBLIK );
		} elseif ( null !== $name ) {
			$product->update_meta_data( CX_SIDRENA_META_OBLIK, $name );
		}

		$unit = self::cell( $data, 'sidrena_jedinica_mjere' );
		if ( '' === $unit ) {
			$product->delete_meta_data( CX_SIDRENA_META_JEDINICA );
		} elseif ( null !== $unit ) {
			$product->update_meta_data( CX_SIDRENA_META_JEDINICA, $unit );
		}

		$unit_price = self::cell( $data, 'sidrena_cijena_jedinice_mjere' );
		if ( '' === $unit_price ) {
			$product->delete_meta_data( CX_SIDRENA_META_JEDINICA_CIJENA );
		} elseif ( null !== $unit_price ) {
			$read = CX_Sidrena_Money::read_amount( $unit_price );
			if ( '' === $read['error'] && '' !== $read['value'] ) {
				$product->update_meta_data( CX_SIDRENA_META_JEDINICA_CIJENA, $read['value'] );
			}
		}

		return $product;
	}

	private static function cell( $data, $key ) {
		if ( ! isset( $data[ $key ] ) ) {
			return null;
		}

		$value = sanitize_text_field( (string) $data[ $key ] );
		if ( '' === $value ) {
			return null;
		}

		return '-' === $value ? '' : $value;
	}

	private static function is_ours( $key ) {
		foreach ( array( '_sidrena_', '_bazna_', '_cx_sidrena_' ) as $prefix ) {
			if ( 0 === strpos( $key, $prefix ) ) {
				return true;
			}
		}

		return false;
	}

	private static function keep_stored( $product, $key ) {
		$id = (int) $product->get_id();
		if ( $id > 0 && metadata_exists( 'post', $id, $key ) ) {
			$product->update_meta_data( $key, get_post_meta( $id, $key, true ) );
		} else {
			$product->delete_meta_data( $key );
		}
	}
}
