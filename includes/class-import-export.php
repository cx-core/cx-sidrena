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
		$filters = array(
			array( 'woocommerce_product_export_column_names', 'export_columns', 1 ),
			array( 'woocommerce_product_export_product_default_columns', 'export_columns', 1 ),
		);
		$per_column = array(
			'sidrena_cijena'                => 'export_price',
			'sidrena_cijena_datum'          => 'export_date',
			'sidrena_cijena_cjm'            => 'export_cjm',
			'sidrena_cijena_cjm_suffix'     => 'export_cjm_suffix',
			'sidrena_naziv_posebnog_oblika' => 'export_oblik',
			'sidrena_jedinica_mjere'        => 'export_jedinica',
			'sidrena_cijena_jedinice_mjere' => 'export_jedinica_cijena',
		);
		foreach ( $per_column as $column => $method ) {
			$filters[] = array( 'woocommerce_product_export_product_column_' . $column, $method, 2 );
		}
		$filters[] = array( 'woocommerce_csv_product_import_mapping_options', 'import_options', 1 );
		$filters[] = array( 'woocommerce_csv_product_import_mapping_default_columns', 'import_default_columns', 1 );
		$filters[] = array( 'woocommerce_product_import_pre_insert_product_object', 'import_values', 2 );
		foreach ( $filters as $f ) {
			add_filter( $f[0], array( $this, $f[1] ), 10, $f[2] );
		}
	}

	public function export_columns( $columns ) {
		$ours = array(
			'sidrena_cijena'                => __( 'Sidrena cijena', 'cx-sidrena' ),
			'sidrena_cijena_datum'          => __( 'Sidrena cijena date', 'cx-sidrena' ),
			'sidrena_cijena_cjm'            => __( 'Sidrena cijena CJM', 'cx-sidrena' ),
			'sidrena_cijena_cjm_suffix'     => __( 'Sidrena cijena CJM suffix', 'cx-sidrena' ),
			'sidrena_naziv_posebnog_oblika' => __( 'Sale name in the price list', 'cx-sidrena' ),
			'sidrena_jedinica_mjere'        => __( 'Unit of measure', 'cx-sidrena' ),
			'sidrena_cijena_jedinice_mjere' => __( 'Unit price', 'cx-sidrena' ),
		);
		foreach ( $ours as $id => $name ) {
			$columns[ $id ] = $name;
		}
		return $columns;
	}

	public function export_price( $value, $product ) {
		$fields = CX_Sidrena_Product_Meta::instance();

		return $fields->get_price( $product->get_id() );
	}

	public function export_date( $value, $product ) {
		$fields = CX_Sidrena_Product_Meta::instance();

		return $fields->get_date( $product->get_id() );
	}

	public function export_cjm( $value, $product ) {
		$fields = CX_Sidrena_Product_Meta::instance();
		$on     = $fields->is_cjm_enabled( $product->get_id() );

		return $on ? 'yes' : 'no';
	}

	public function export_cjm_suffix( $value, $product ) {
		$fields = CX_Sidrena_Product_Meta::instance();

		return $fields->get_cjm_suffix( $product->get_id() );
	}

	public function export_oblik( $value, $product ) {
		$fields = CX_Sidrena_Product_Meta::instance();

		return $fields->get_oblik( $product->get_id() );
	}

	public function export_jedinica( $value, $product ) {
		$fields = CX_Sidrena_Product_Meta::instance();

		return $fields->get_jedinica( $product->get_id() );
	}

	public function export_jedinica_cijena( $value, $product ) {
		$fields = CX_Sidrena_Product_Meta::instance();

		return $fields->get_jedinica_cijena( $product->get_id() );
	}

	public function import_options( $options ) {
		$ours = array(
			'sidrena_cijena'                => __( 'Sidrena cijena', 'cx-sidrena' ),
			'sidrena_cijena_datum'          => __( 'Sidrena cijena date', 'cx-sidrena' ),
			'sidrena_cijena_cjm'            => __( 'Sidrena cijena CJM', 'cx-sidrena' ),
			'sidrena_cijena_cjm_suffix'     => __( 'Sidrena cijena CJM suffix', 'cx-sidrena' ),
			'sidrena_naziv_posebnog_oblika' => __( 'Sale name in the price list', 'cx-sidrena' ),
			'sidrena_jedinica_mjere'        => __( 'Unit of measure', 'cx-sidrena' ),
			'sidrena_cijena_jedinice_mjere' => __( 'Unit price', 'cx-sidrena' ),
		);
		foreach ( $ours as $field => $name ) {
			$options[ $field ] = $name;
		}
		return $options;
	}

	public function import_default_columns( $columns ) {
		$names = array(
			array( __( 'Sidrena cijena', 'cx-sidrena' ), 'sidrena_cijena' ),
			array( __( 'Sidrena cijena date', 'cx-sidrena' ), 'sidrena_cijena_datum' ),
			array( __( 'Sidrena cijena CJM', 'cx-sidrena' ), 'sidrena_cijena_cjm' ),
			array( __( 'Sidrena cijena CJM suffix', 'cx-sidrena' ), 'sidrena_cijena_cjm_suffix' ),
			array( 'Sidrena cijena', 'sidrena_cijena' ),
			array( 'Sidrena cijena datum', 'sidrena_cijena_datum' ),
			array( 'Sidrena cijena CJM', 'sidrena_cijena_cjm' ),
			array( 'Sidrena cijena CJM dodatak', 'sidrena_cijena_cjm_suffix' ),
			array( 'Sidrena cijena CJM nastavak', 'sidrena_cijena_cjm_suffix' ),
			array( __( 'Sale name in the price list', 'cx-sidrena' ), 'sidrena_naziv_posebnog_oblika' ),
			array( __( 'Unit of measure', 'cx-sidrena' ), 'sidrena_jedinica_mjere' ),
			array( __( 'Unit price', 'cx-sidrena' ), 'sidrena_cijena_jedinice_mjere' ),
			array( 'Naziv posebnog oblika prodaje', 'sidrena_naziv_posebnog_oblika' ),
			array( 'Naziv sniženja u cjeniku', 'sidrena_naziv_posebnog_oblika' ),
			array( 'Jedinica mjere', 'sidrena_jedinica_mjere' ),
			array( 'Cijena za jedinicu mjere', 'sidrena_cijena_jedinice_mjere' ),
			array( 'Sidrena cijena date', 'sidrena_cijena_datum' ),
			array( 'Sidrena cijena CJM suffix', 'sidrena_cijena_cjm_suffix' ),
			array( 'Name of special form of sale', 'sidrena_naziv_posebnog_oblika' ),
			array( 'Sale name in the price list', 'sidrena_naziv_posebnog_oblika' ),
			array( 'Unit of measure', 'sidrena_jedinica_mjere' ),
			array( 'Unit price', 'sidrena_cijena_jedinice_mjere' ),
		);
		foreach ( $names as $n ) {
			$columns[ $n[0] ] = $n[1];
		}
		return $columns;
	}

	public function import_values( $product, $data ) {
		$fields = CX_Sidrena_Product_Meta::instance();
		$put = static function ( $key, $text ) use ( $product ) {
			if ( '' === $text ) {
				$product->delete_meta_data( $key );
			} else {
				$product->update_meta_data( $key, $text );
			}
		};

		$meta_cells = array();
		foreach ( isset( $data['meta_data'] ) ? (array) $data['meta_data'] : array() as $m ) {
			if ( isset( $m['key'], $m['value'] ) && self::is_ours( (string) $m['key'] ) ) {
				$meta_cells[ (string) $m['key'] ] = trim( (string) $m['value'] );
				if ( '' === $meta_cells[ (string) $m['key'] ] ) {
					self::keep_stored( $product, $m['key'] );
				}
			}
		}

		$ours         = isset( $data['sidrena_cijena'] ) ? trim( (string) $data['sidrena_cijena'] ) : '';
		$cell         = ( '' === $ours || '-' === $ours ) && isset( $meta_cells[ CX_SIDRENA_META_PRICE ] ) ? $meta_cells[ CX_SIDRENA_META_PRICE ] : $ours;
		$read         = CX_Sidrena_Money::read_amount( $cell );
		$bazna_unread = '' !== $read['error'] || ( '' === $read['value'] && '' !== $cell && '-' !== $cell );
		if ( ! $bazna_unread && '' !== $read['value'] ) {
			$product->update_meta_data( CX_SIDRENA_META_PRICE, $fields->normalize_price( $read['value'] ) );
		} elseif ( isset( $meta_cells[ CX_SIDRENA_META_PRICE ] ) && '' !== $meta_cells[ CX_SIDRENA_META_PRICE ] ) {
			self::keep_stored( $product, CX_SIDRENA_META_PRICE );
		}
		if ( $bazna_unread && isset( $meta_cells[ CX_SIDRENA_META_DATE ] ) && '' !== $meta_cells[ CX_SIDRENA_META_DATE ] ) {
			self::keep_stored( $product, CX_SIDRENA_META_DATE );
		}

		$day = ! $bazna_unread && isset( $data['sidrena_cijena_datum'] ) ? sanitize_text_field( (string) $data['sidrena_cijena_datum'] ) : '';
		if ( '' !== $day ) {
			$product->update_meta_data( CX_SIDRENA_META_DATE, $day );
		}

		$texts = array(
			'sidrena_cijena_cjm'            => CX_SIDRENA_META_CJM,
			'sidrena_cijena_cjm_suffix'     => CX_SIDRENA_META_CJM_SUFFIX,
			'sidrena_naziv_posebnog_oblika' => CX_SIDRENA_META_OBLIK,
			'sidrena_jedinica_mjere'        => CX_SIDRENA_META_JEDINICA,
		);
		foreach ( $texts as $column => $key ) {
			$text = self::cell( $data, $column );
			if ( null === $text ) {
				continue;
			}
			if ( CX_SIDRENA_META_CJM === $key ) {
				$text = 'yes' === strtolower( $text ) ? 'yes' : '';
			}
			$put( $key, $text );
		}

		$unit_price = self::cell( $data, 'sidrena_cijena_jedinice_mjere' );
		$meta_unit  = isset( $meta_cells[ CX_SIDRENA_META_JEDINICA_CIJENA ] ) ? $meta_cells[ CX_SIDRENA_META_JEDINICA_CIJENA ] : '';
		if ( null === $unit_price && '' !== $meta_unit ) {
			$unit_price = self::cell( array( 'meta' => $meta_unit ), 'meta' );
		}
		$unit_store = $unit_price;
		if ( null !== $unit_store && '' !== $unit_store ) {
			$read       = CX_Sidrena_Money::read_amount( $unit_store );
			$unit_store = '' === $read['error'] && '' !== $read['value'] ? $read['value'] : null;
		}
		if ( null !== $unit_store ) {
			$put( CX_SIDRENA_META_JEDINICA_CIJENA, $unit_store );
		} elseif ( '' !== $meta_unit ) {
			self::keep_stored( $product, CX_SIDRENA_META_JEDINICA_CIJENA );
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
