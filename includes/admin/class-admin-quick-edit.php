<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Admin_Quick_Edit {

	const EXCLUDE_FORM = 'cx_qe_exclude_form';
	const EXCLUDE_BOX  = 'cx_qe_exclude';

	const BULK_DATE = 'cx_be_date';
	const BULK_LIST = 'cx_be_list';

	const VARIABLE_TYPES = array( 'variable', 'variable-subscription' );

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		add_action( 'manage_product_posts_custom_column', array( $this, 'render_row_data' ), 20, 2 );
		add_action( 'woocommerce_product_quick_edit_end', array( $this, 'render_quick' ) );
		add_action( 'woocommerce_product_bulk_edit_end', array( $this, 'render_bulk' ) );
		add_action( 'woocommerce_product_quick_edit_save', array( $this, 'save_quick' ) );
		add_action( 'woocommerce_product_bulk_edit_save', array( $this, 'save_bulk' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	public function render_row_data( $column, $post_id ) {
		if ( CX_Sidrena_Admin_Products::COLUMN !== $column ) {
			return;
		}
		$product = wc_get_product( $post_id );
		if ( ! $product ) {
			return;
		}

		$store = CX_Sidrena_Product_Meta::instance();
		$id    = $product->get_id();
		$data  = array(
			'kind' => self::kind( $product ),
			'name' => wp_strip_all_tags( $product->get_name() ),
			'box'  => $product->is_type( CX_Sidrena_Product_Fields::EXCLUDE_TYPES ) ? '1' : '0',
			'out'  => $store->is_excluded( $id ) ? '1' : '0',
			'edit' => (string) get_edit_post_link( $id, 'raw' ),
		);
		if ( 'simple' === $data['kind'] ) {
			$amount  = trim( $store->get_price( $id ) );
			$own     = trim( $store->get_date( $id ) );
			$rule    = CX_Sidrena_Dates::date_for( $id );
			$neto    = $store->get_neto( $id );
			$regular = trim( (string) $product->get_regular_price() );
			$data   += array(
				'amount'  => '' !== $amount ? wc_format_localized_price( $amount ) : '',
				'date'    => '' !== $own ? CX_Sidrena_Product_Fields::short_date( $own ) : '',
				'rule'    => CX_Sidrena_Product_Fields::short_date( (string) $rule['rule_date'] ),
				'regular' => '' !== $regular ? wc_format_localized_price( $regular ) : '',
				'q'       => '' !== trim( $neto['neto'] ) ? wc_format_localized_decimal( trim( $neto['neto'] ) ) : '',
				'u'       => $store->normalize_neto_unit( $neto['jm'] ),
			);
		}

		echo '<div class="hidden cx-qe-data"';
		foreach ( $data as $key => $value ) {
			echo ' data-' . esc_attr( $key ) . '="' . esc_attr( $value ) . '"';
		}
		echo '></div>';
	}

	private static function kind( $product ) {
		if ( $product->is_type( self::VARIABLE_TYPES ) ) {
			return 'variable';
		}

		return $product->is_type( CX_Sidrena_History::PARENT_TYPES ) ? 'none' : 'simple';
	}

	public function render_quick() {
		$units = array( '' => '—', 'g' => 'g', 'kg' => 'kg', 'ml' => 'ml', 'l' => 'l' );
		?>
		<div class="cx-qe" hidden>
			<h4><?php echo esc_html__( 'Bazna cijena', 'cx-sidrena' ); ?> <span class="cx-qe__new"><?php echo esc_html__( 'new in 0.5', 'cx-sidrena' ); ?></span></h4>
			<div class="cx-qe__simple">
				<input type="hidden" name="cx_bazna[open]" value="1" class="cx-qe__open" disabled />
				<label class="cx-qe__field">
					<span class="title"><?php echo esc_html__( 'Amount', 'cx-sidrena' ) . ' (' . esc_html( get_woocommerce_currency_symbol() ) . ')'; ?></span>
					<span class="input-text-wrap"><input type="text" name="cx_bazna[amount]" class="text cx-qe__amount" inputmode="decimal" autocomplete="off" disabled /></span>
				</label>
				<label class="cx-qe__field">
					<span class="title"><?php echo esc_html__( 'On the date', 'cx-sidrena' ); ?></span>
					<span class="input-text-wrap"><input type="text" name="cx_bazna[date]" class="text cx-qe__date" autocomplete="off" disabled /></span>
				</label>
				<p class="description cx-qe__rule" data-text="<?php echo esc_attr__( 'Empty: the date by the rule (%s).', 'cx-sidrena' ); ?>"></p>
				<label class="cx-qe__field cx-qe__field--wide">
					<span class="title"><?php echo esc_html__( 'Reason for the change (optional, kept in the price history)', 'cx-sidrena' ); ?></span>
					<span class="input-text-wrap"><input type="text" name="cx_bazna[reason]" class="text cx-qe__reason" maxlength="200" autocomplete="off" disabled /></span>
				</label>
				<label class="cx-qe__field">
					<span class="title"><?php echo esc_html__( 'Net quantity', 'cx-sidrena' ); ?></span>
					<span class="input-text-wrap"><input type="text" name="cx_neto[q]" class="text cx-qe__q" inputmode="decimal" autocomplete="off" disabled /></span>
				</label>
				<label class="cx-qe__field">
					<span class="title"><?php echo esc_html__( 'Unit', 'cx-sidrena' ); ?></span>
					<span class="input-text-wrap"><select name="cx_neto[u]" class="cx-qe__u" disabled>
						<?php foreach ( $units as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select></span>
				</label>
			</div>
			<p class="cx-qe__variable"><?php echo esc_html__( 'Variable product: the bazna cijena is on each variation.', 'cx-sidrena' ); ?> <a class="cx-qe__edit" href="#"><?php echo esc_html__( 'Edit variations', 'cx-sidrena' ); ?></a></p>
			<input type="hidden" name="<?php echo esc_attr( self::EXCLUDE_FORM ); ?>" value="1" class="cx-qe__boxform" disabled />
			<label class="cx-qe__boxrow" title="<?php echo esc_attr( self::exempt_help() ); ?>">
				<input type="checkbox" name="<?php echo esc_attr( self::EXCLUDE_BOX ); ?>" value="yes" class="cx-qe__box" disabled />
				<?php echo esc_html__( 'Out of the price list (sold, but not in the legal price list)', 'cx-sidrena' ); ?>
			</label>
		</div>
		<?php
	}

	private static function exempt_help() {
		return __( 'The regulation exempts only some cases: a price set by a special regulation, discounts for particular groups of customers or ways of payment, personalised and dynamic prices, sales from vending machines and on intermediary platforms.', 'cx-sidrena' );
	}

	public function render_bulk() {
		$dates = array();
		foreach ( CX_Sidrena_Dates::CHOICES as $date ) {
			$dates[ $date ] = CX_Sidrena_Product_Fields::short_date( $date );
		}
		$link = CX_Sidrena_Admin::url( 'import', array( 'mode' => 'bazne' ) );
		?>
		<div class="cx-be">
			<h4><?php echo esc_html__( 'Bazna cijena', 'cx-sidrena' ); ?> <span class="cx-qe__new"><?php echo esc_html__( 'new in 0.5', 'cx-sidrena' ); ?></span></h4>
			<label class="cx-qe__field--wide">
				<span class="title"><?php echo esc_html__( 'Date of the bazna cijena', 'cx-sidrena' ); ?></span>
				<span class="input-text-wrap"><select name="<?php echo esc_attr( self::BULK_DATE ); ?>" class="cx-be__date">
					<option value=""><?php echo esc_html__( '— No change —', 'cx-sidrena' ); ?></option>
					<?php foreach ( $dates as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select></span>
			</label>
			<label class="cx-qe__field--wide">
				<span class="title"><?php echo esc_html__( 'Legal price list', 'cx-sidrena' ); ?></span>
				<span class="input-text-wrap"><select name="<?php echo esc_attr( self::BULK_LIST ); ?>" class="cx-be__list">
					<option value=""><?php echo esc_html__( '— No change —', 'cx-sidrena' ); ?></option>
					<option value="out"><?php echo esc_html__( 'Out of the price list', 'cx-sidrena' ); ?></option>
					<option value="in"><?php echo esc_html__( 'Put back in the price list', 'cx-sidrena' ); ?></option>
				</select></span>
			</label>
			<p class="description cx-be__note"><?php echo esc_html__( 'The amount of the bazna cijena is not changed in bulk, as each product has its own. For many amounts at once:', 'cx-sidrena' ); ?> <a href="<?php echo esc_url( $link ); ?>"><?php echo esc_html__( 'Import from a file', 'cx-sidrena' ); ?></a>.</p>
		</div>
		<?php
	}

	public function save_quick( $product ) {
		if ( ! is_a( $product, 'WC_Product' ) ) {
			return;
		}
		CX_Sidrena_Fields::save_quick( $product );

		if ( ! empty( $_POST[ self::EXCLUDE_FORM ] ) && $product->is_type( CX_Sidrena_Product_Fields::EXCLUDE_TYPES ) ) {
			if ( CX_Sidrena_Product_Meta::instance()->set_excluded( $product->get_id(), isset( $_POST[ self::EXCLUDE_BOX ] ) ) ) {
				self::queue_build();
			}
		}
	}

	public function save_bulk( $product ) {
		if ( ! is_a( $product, 'WC_Product' ) ) {
			return;
		}
		$date = isset( $_REQUEST[ self::BULK_DATE ] ) ? sanitize_text_field( wp_unslash( $_REQUEST[ self::BULK_DATE ] ) ) : '';
		$list = isset( $_REQUEST[ self::BULK_LIST ] ) ? sanitize_key( wp_unslash( $_REQUEST[ self::BULK_LIST ] ) ) : '';
		$store = CX_Sidrena_Product_Meta::instance();
		$id    = $product->get_id();

		if ( in_array( $date, CX_Sidrena_Dates::CHOICES, true ) ) {
			$kind  = self::kind( $product );
			$items = 'variable' === $kind ? array_map( 'absint', $product->get_children() ) : ( 'simple' === $kind ? array( $id ) : array() );
			foreach ( $items as $item ) {
				if ( '' === trim( $store->get_price( $item ) ) || $date === $store->get_date( $item ) ) {
					continue;
				}
				$store->set_date( $item, $date );
			}
		}

		if ( in_array( $list, array( 'out', 'in' ), true ) && $product->is_type( CX_Sidrena_Product_Fields::EXCLUDE_TYPES ) ) {
			$out     = 'out' === $list;
			$touch   = $out ? array( $id ) : array_merge( array( $id ), array_map( 'absint', $product->get_children() ) );
			$changed = false;
			foreach ( $touch as $one ) {
				$changed = $store->set_excluded( $one, $out ) || $changed;
			}
			if ( $changed ) {
				self::queue_build();
			}
		}
	}

	private static function queue_build() {
		static $queued = false;
		if ( $queued ) {
			return;
		}
		$queued = true;
		$builds = CX_Sidrena_Export::instance();
		$builds->queue_public_xml();
	}

	public function enqueue() {
		$screen = is_admin() && function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! is_object( $screen ) || 'edit-product' !== $screen->id ) {
			return;
		}
		wp_enqueue_style( 'cx-sidrena-quick-edit', CX_SIDRENA_URL . 'assets/css/admin-quick-edit.css', array(), CX_SIDRENA_VERSION );
		wp_enqueue_script( 'cx-sidrena-quick-edit', CX_SIDRENA_URL . 'assets/js/admin-quick-edit.js', array( 'jquery', 'inline-edit-post' ), CX_SIDRENA_VERSION, true );
		wp_localize_script(
			'cx-sidrena-quick-edit',
			'cxQuickEdit',
			array(
				'amount' => __( 'Enter an amount above zero, e.g. 9.90.', 'cx-sidrena' ),
				'date'   => __( 'The date must be a real date, e.g. 10.9.2026.', 'cx-sidrena' ),
				'neto'   => __( 'Net quantity of %s was not saved: enter a number greater than 0, for example 200 or 0.75.', 'cx-sidrena' ),
				'unit'   => __( 'Net quantity of %s was not saved: choose g, kg, ml or l.', 'cx-sidrena' ),
			)
		);
	}
}
