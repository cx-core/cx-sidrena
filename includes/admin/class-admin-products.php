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
		add_filter( 'post_class', array( $this, 'row_class' ), 10, 3 );
		add_filter( 'bulk_actions-edit-product', array( $this, 'add_exclude_actions' ) );
		add_filter( 'handle_bulk_actions-edit-product', array( $this, 'handle_exclude_action' ), 10, 3 );
		add_action( 'load-edit.php', array( $this, 'maybe_undo_exclude' ) );
		add_action( 'admin_notices', array( $this, 'exclude_notice' ) );
		add_filter( 'removable_query_args', array( $this, 'exclude_query_args' ) );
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
		if ( ! $product || $product->is_type( 'grouped' ) ) {
			echo '&ndash;';
			return;
		}

		$sizes   = $product->is_type( array( 'variable', 'variable-subscription' ) ) ? $product->get_children() : array( $product->get_id() );
		$store   = CX_Sidrena_Product_Meta::instance();
		$amounts = array();
		$dates   = array();
		$lacking = 0;
		foreach ( $sizes as $size_id ) {
			$size = (int) $size_id === (int) $product->get_id() ? $product : wc_get_product( $size_id );
			if ( ! $size || '' === (string) $size->get_regular_price() ) {
				continue;
			}
			$shown = $store->get_price_to_display( $size );
			if ( null === $shown ) {
				$lacking += 1;
				continue;
			}
			$amounts[] = (float) $shown;
			$on        = CX_Sidrena_Dates::date_for( $size->get_id() );
			$dates[ CX_Sidrena_Product_Fields::short_date( (string) $on['date'] ) ] = true;
		}

		$out = array();
		if ( $amounts ) {
			$low   = min( $amounts );
			$high  = max( $amounts );
			$out[] = $low === $high ? wc_price( $low ) : wc_price( $low ) . ' &ndash; ' . wc_price( $high );
			$out[] = '<small class="cx-bazna-col__date">' . esc_html( 1 === count( $dates ) ? (string) key( $dates ) : __( 'several dates', 'cx-sidrena' ) ) . '</small>';
		}
		if ( $lacking ) {
			$out[] = '<span class="cx-chip cx-chip--warn cx-bazna-col--missing"><span aria-hidden="true">! </span>' . esc_html__( 'No bazna cijena', 'cx-sidrena' ) . '</span>';
		}
		if ( $store->is_excluded( (int) $product->get_id() ) ) {
			$out[] = '<span class="cx-chip cx-chip--off">' . esc_html__( 'out of the price list', 'cx-sidrena' ) . '</span>';
		}
		echo $out ? wp_kses_post( implode( '<br>', $out ) ) : '&ndash;';
	}

	public function row_class( $classes, $extra, $post_id ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : false;
		if ( $screen && 'edit-product' === $screen->id && 'product' === get_post_type( (int) $post_id ) && CX_Sidrena_Product_Meta::instance()->is_excluded( (int) $post_id ) ) {
			$classes[] = 'cx-row--out';
		}

		return $classes;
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

	const ATTENTION = 'attention';
	const OUT       = 'out';

	public function render_filter( $post_type, $which = 'top' ) {
		if ( 'product' !== $post_type ) {
			return;
		}
		$now = self::chosen();
		$n   = count( self::excluded_products() );
		echo '<label class="screen-reader-text" for="' . esc_attr( self::FILTER ) . '">' . esc_html__( 'Bazna cijena', 'cx-sidrena' ) . '</label>';
		echo '<select name="' . esc_attr( self::FILTER ) . '" id="' . esc_attr( self::FILTER ) . '">';
		printf( '<option value="">%s</option>', esc_html__( 'Bazna cijena: all', 'cx-sidrena' ) );
		printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( self::ATTENTION ), selected( self::ATTENTION, $now, false ), esc_html__( 'Needs attention', 'cx-sidrena' ) );
		printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( self::OUT ), selected( self::OUT, $now, false ), esc_html( sprintf( __( 'Out of the price list (%d)', 'cx-sidrena' ), $n ) ) );
		echo '</select>';
	}

	private static function chosen() {
		$raw = isset( $_GET[ self::FILTER ] ) ? sanitize_key( wp_unslash( $_GET[ self::FILTER ] ) ) : '';

		return in_array( $raw, array( self::ATTENTION, self::OUT ), true ) ? $raw : '';
	}

	private static function excluded_products() {
		global $wpdb;

		$found = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.meta_value AS mark, IF( p.post_type = 'product_variation', p.post_parent, p.ID ) AS product
				FROM {$wpdb->postmeta} m
				JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type IN ( 'product', 'product_variation' ) AND p.post_status <> 'trash'
				LEFT JOIN {$wpdb->posts} o ON o.ID = p.post_parent
				WHERE m.meta_key = %s AND ( p.post_type = 'product' OR ( o.post_type = 'product' AND o.post_status <> 'trash' ) )",
				CX_Sidrena_Product_Meta::META_EXCLUDE
			),
			ARRAY_A
		);
		$ids = array();
		foreach ( (array) $found as $one ) {
			if ( 'yes' === (string) $one['mark'] ) {
				$ids[ (int) $one['product'] ] = true;
			}
		}

		return array_keys( $ids );
	}

	public function apply_filter( $query ) {
		if ( ! is_admin() || ! $query->is_main_query() || 'product' !== $query->get( 'post_type' ) ) {
			return;
		}
		$now = self::chosen();
		if ( '' === $now ) {
			return;
		}
		$ids = self::ATTENTION === $now ? CX_Sidrena_Admin_Status::instance()->attention_product_ids() : self::excluded_products();
		$found = $query->get( 'post__in' );
		if ( is_array( $found ) && array() !== $found ) {
			$ids = array_values( array_intersect( array_map( 'intval', $ids ), array_map( 'intval', $found ) ) );
		}
		$query->set( 'post__in', $ids ? $ids : array( 0 ) );
	}

	const EXCLUDE_OUT = 'cx_exclude_out';
	const EXCLUDE_IN  = 'cx_exclude_in';

	const DONE_ARGS = array( 'cx_exclude_done', 'cx_exclude_n', 'cx_exclude_skipped' );

	const UNDO_KEY = 'cx_sidrena_exclude_undo_';

	public function add_exclude_actions( $actions ) {
		$actions                      = is_array( $actions ) ? $actions : array();
		$actions[ self::EXCLUDE_OUT ] = __( 'Leave out of the price list', 'cx-sidrena' );
		$actions[ self::EXCLUDE_IN ]  = __( 'Put back in the price list', 'cx-sidrena' );

		return $actions;
	}

	public function handle_exclude_action( $back, $action, $ids ) {
		if ( ! in_array( $action, array( self::EXCLUDE_OUT, self::EXCLUDE_IN ), true ) ) {
			return $back;
		}

		$out     = self::EXCLUDE_OUT === $action;
		$marks   = CX_Sidrena_Product_Meta::instance();
		$was     = array();
		$done    = 0;
		$skipped = 0;
		foreach ( (array) $ids as $id ) {
			$id      = absint( $id );
			$product = $id && current_user_can( 'edit_post', $id ) ? wc_get_product( $id ) : null;
			if ( ! $product || ! $product->is_type( CX_Sidrena_Product_Fields::EXCLUDE_TYPES ) ) {
				$skipped += 1;
				continue;
			}
			++$done;
			$touch = $out ? array( $id ) : array_merge( array( $id ), array_map( 'absint', $product->get_children() ) );
			foreach ( $touch as $one ) {
				$before = $marks->is_excluded( $one );
				if ( $marks->set_excluded( $one, $out ) ) {
					$was[ $one ] = $before;
				}
			}
		}

		$token = '';
		if ( $was ) {
			$token = strtolower( wp_generate_password( 20, false ) );
			set_transient( self::undo_key( $token ), $was, HOUR_IN_SECONDS );
			self::queue_build();
		}

		$back = remove_query_arg( array_merge( self::DONE_ARGS, array( 'cx_exclude_undo' ) ), $back );
		return add_query_arg(
			array(
				'cx_exclude_done'    => $out ? 'out' : 'in',
				'cx_exclude_n'       => $done,
				'cx_exclude_skipped' => $skipped,
				'cx_exclude_undo'    => $token,
			),
			$back
		);
	}

	public function maybe_undo_exclude() {
		if ( ! isset( $_GET['cx_exclude_undo_now'] ) ) {
			return;
		}
		check_admin_referer( 'cx_exclude_undo' );

		$token = sanitize_key( wp_unslash( $_GET['cx_exclude_undo_now'] ) );
		$key   = self::undo_key( $token );
		$saved = '' !== $token ? get_transient( $key ) : false;
		$back  = remove_query_arg( array_merge( self::DONE_ARGS, array( 'cx_exclude_undo', 'cx_exclude_undo_now', '_wpnonce' ) ), wp_get_referer() ? wp_get_referer() : admin_url( 'edit.php?post_type=product' ) );
		if ( ! is_array( $saved ) ) {
			wp_safe_redirect( add_query_arg( 'cx_exclude_done', 'stale', $back ) );
			exit;
		}

		delete_transient( $key );
		$marks   = CX_Sidrena_Product_Meta::instance();
		$changed = false;
		foreach ( $saved as $id => $before ) {
			if ( current_user_can( 'edit_post', (int) $id ) && $marks->set_excluded( (int) $id, (bool) $before ) ) {
				$changed = true;
			}
		}
		if ( $changed ) {
			self::queue_build();
		}

		wp_safe_redirect( add_query_arg( 'cx_exclude_done', 'undone', $back ) );
		exit;
	}

	public function exclude_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : false;
		$done   = isset( $_GET['cx_exclude_done'] ) ? sanitize_key( wp_unslash( $_GET['cx_exclude_done'] ) ) : '';
		if ( ! $screen || 'edit-product' !== $screen->id || ! in_array( $done, array( 'out', 'in', 'undone', 'stale' ), true ) ) {
			return;
		}
		if ( 'stale' === $done ) {
			echo '<div class="notice notice-warning is-dismissible cx-exclude-notice"><p>' . esc_html__( 'Nothing was undone: this Undo link has expired or has already been used.', 'cx-sidrena' ) . '</p></div>';
			return;
		}
		$later = __( 'The price list updates within a minute after the change is saved.', 'cx-sidrena' );
		if ( 'undone' === $done ) {
			echo '<div class="notice notice-info is-dismissible cx-exclude-notice"><p>' . esc_html( __( 'Undone. The products are back as they were before the action.', 'cx-sidrena' ) . ' ' . $later ) . '</p></div>';
			return;
		}

		$n       = isset( $_GET['cx_exclude_n'] ) ? absint( $_GET['cx_exclude_n'] ) : 0;
		$skipped = isset( $_GET['cx_exclude_skipped'] ) ? absint( $_GET['cx_exclude_skipped'] ) : 0;
		$token   = isset( $_GET['cx_exclude_undo'] ) ? sanitize_key( wp_unslash( $_GET['cx_exclude_undo'] ) ) : '';
		$lines = array();
		if ( $n && 'out' === $done ) {
			$lines[] = sprintf( _n( '%d product left out of the price list. It stays for sale, but it will not be in the legal price list.', '%d products left out of the price list. They stay for sale, but they will not be in the legal price list.', $n, 'cx-sidrena' ), $n );
		} elseif ( $n ) {
			$lines[] = sprintf( _n( '%d product put back in the price list.', '%d products put back in the price list.', $n, 'cx-sidrena' ), $n );
		}
		if ( $skipped ) {
			$lines[] = sprintf( __( 'Skipped, as they are not in the price list anyway: %d.', 'cx-sidrena' ), $skipped );
		}
		if ( ! $lines ) {
			return;
		}
		if ( $n ) {
			$lines[] = $later;
		}

		$undo = '';
		if ( '' !== $token && is_array( get_transient( self::undo_key( $token ) ) ) ) {
			$url  = wp_nonce_url( add_query_arg( array( 'post_type' => 'product', 'cx_exclude_undo_now' => $token ), admin_url( 'edit.php' ) ), 'cx_exclude_undo' );
			$undo = ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Undo', 'cx-sidrena' ) . '</a>';
		}

		$kind = 'out' === $done && $n ? 'notice-warning' : 'notice-success';
		echo '<div class="notice ' . esc_attr( $kind ) . ' is-dismissible cx-exclude-notice"><p>' . esc_html( implode( ' ', $lines ) ) . $undo . '</p></div>';
	}

	private static function queue_build() {
		$build = CX_Sidrena_Export::instance();
		$build->queue_public_xml();
	}

	private static function undo_key( $token ) {
		return self::UNDO_KEY . get_current_user_id() . '_' . $token;
	}

	public function exclude_query_args( $args ) {
		return array_merge( is_array( $args ) ? $args : array(), self::DONE_ARGS, array( 'cx_exclude_undo' ) );
	}
}
