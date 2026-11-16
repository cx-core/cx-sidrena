<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Admin_Products {

	const COLUMN = 'cx_bazna';
	const FILTER = 'cx_bazna_filter';

	private static $instance = null;

	private $primed = false;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		add_filter( 'manage_edit-product_columns', array( $this, 'add_column' ), 20 );
		add_action( 'manage_product_posts_custom_column', array( $this, 'render_column' ), 10, 2 );
		add_action( 'restrict_manage_posts', array( $this, 'render_filter' ), 20, 2 );
		add_action( 'pre_get_posts', array( $this, 'apply_filter' ) );
	}

	public function add_column( $columns ) {
		unset( $columns['sidrena_cijena'] );
		$out = array();
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'price' === $key ) {
				$out[ self::COLUMN ] = __( 'Bazna cijena', 'cx-sidrena' );
			}
		}
		if ( ! isset( $out[ self::COLUMN ] ) ) {
			$out[ self::COLUMN ] = __( 'Bazna cijena', 'cx-sidrena' );
		}

		return $out;
	}

	public function render_column( $column, $post_id ) {
		if ( self::COLUMN !== $column ) {
			return;
		}
		$this->prime();
		$product = wc_get_product( $post_id );
		if ( ! $product ) {
			echo '&ndash;';
			return;
		}

		$items = $product->is_type( array( 'variable', 'variable-subscription' ) ) ? $product->get_children() : array( $product->get_id() );
		if ( $product->is_type( 'grouped' ) ) {
			echo '&ndash;';
			return;
		}

		$meta    = CX_Sidrena_Product_Meta::instance();
		$amounts = array();
		$dates   = array();
		$without = 0;
		foreach ( $items as $id ) {
			$item = $id === $product->get_id() ? $product : wc_get_product( $id );
			if ( ! $item || '' === (string) $item->get_regular_price() ) {
				continue;
			}
			$shown = $meta->get_price_to_display( $item );
			if ( null === $shown ) {
				$without++;
				continue;
			}
			$amounts[] = (float) $shown;
			$rule      = CX_Sidrena_Dates::date_for( $item->get_id() );
			$dates[ CX_Sidrena_Product_Fields::short_date( (string) $rule['date'] ) ] = true;
		}

		if ( ! $amounts ) {
			if ( $without ) {
				echo '<span class="cx-bazna-col--missing" title="' . esc_attr__( 'No bazna cijena', 'cx-sidrena' ) . '">&mdash;</span>';
			} else {
				echo '&ndash;';
			}
			return;
		}

		$min = min( $amounts );
		$max = max( $amounts );
		echo wp_kses_post( $min === $max ? wc_price( $min ) : wc_price( $min ) . ' &ndash; ' . wc_price( $max ) );
		$date = 1 === count( $dates ) ? (string) key( $dates ) : __( 'several dates', 'cx-sidrena' );
		echo '<br><small class="cx-bazna-col__date">' . esc_html( $date ) . '</small>';
		if ( $without ) {
			echo '<br><small class="cx-bazna-col--missing">' . esc_html( sprintf( __( 'Without bazna: %d', 'cx-sidrena' ), $without ) ) . '</small>';
		}
	}

	private function prime() {
		if ( $this->primed ) {
			return;
		}
		$this->primed = true;
		global $wp_query, $wpdb;
		$ids = $wp_query && ! empty( $wp_query->posts ) ? array_map( 'intval', wp_list_pluck( $wp_query->posts, 'ID' ) ) : array();
		if ( ! $ids ) {
			return;
		}
		$in       = implode( ',', $ids );
		$children = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product_variation' AND post_parent IN ( {$in} )" );
		$children = array_map( 'intval', (array) $children );
		if ( $children ) {
			_prime_post_caches( $children, false, true );
		}
		update_meta_cache( 'post', array_merge( $ids, $children ) );
	}

	public function render_filter( $post_type, $which = 'top' ) {
		if ( 'product' !== $post_type ) {
			return;
		}
		$current = isset( $_GET[ self::FILTER ] ) ? sanitize_key( wp_unslash( $_GET[ self::FILTER ] ) ) : '';
		?>
		<label class="screen-reader-text" for="<?php echo esc_attr( self::FILTER ); ?>"><?php echo esc_html__( 'Bazna cijena', 'cx-sidrena' ); ?></label>
		<select name="<?php echo esc_attr( self::FILTER ); ?>" id="<?php echo esc_attr( self::FILTER ); ?>">
			<option value=""><?php echo esc_html__( 'Bazna cijena: all', 'cx-sidrena' ); ?></option>
			<option value="attention" <?php selected( 'attention', $current ); ?>><?php echo esc_html__( 'Bazna cijena: needs attention', 'cx-sidrena' ); ?></option>
		</select>
		<?php
	}

	public function apply_filter( $query ) {
		if ( ! is_admin() || ! $query->is_main_query() || 'product' !== $query->get( 'post_type' ) ) {
			return;
		}
		$current = isset( $_GET[ self::FILTER ] ) ? sanitize_key( wp_unslash( $_GET[ self::FILTER ] ) ) : '';
		if ( 'attention' !== $current ) {
			return;
		}
		$ids = CX_Sidrena_Admin_Status::instance()->attention_product_ids();
		$before = $query->get( 'post__in' );
		if ( is_array( $before ) && array() !== $before ) {
			$ids = array_values( array_intersect( array_map( 'intval', $ids ), array_map( 'intval', $before ) ) );
		}
		$query->set( 'post__in', $ids ? $ids : array( 0 ) );
	}
}
