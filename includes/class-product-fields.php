<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Product_Fields {

	const META_SERVICE = '_cx_sidrena_usluga';

	const SERVICE_FORM = 'cx_sidrena_usluga_form';

	const SERVICE_TYPES = array( 'simple', 'variable' );

	const EXCLUDE_TYPES = array( 'simple', 'external', 'subscription', 'variable', 'variable-subscription' );

	const EXCLUDE_FORM           = 'cx_sidrena_exclude_form';
	const EXCLUDE_BOX            = 'cx_sidrena_exclude';
	const EXCLUDE_VARIATION_FORM = 'cx_sidrena_exclude_variation_form';
	const EXCLUDE_VARIATION_BOX  = 'cx_sidrena_exclude_variation';

	const HISTORY_KEYS = array( '_regular_price', '_sale_price', '_sale_price_dates_from', '_sale_price_dates_to', '_sidrena_cijena', '_sidrena_cijena_datum', '_bazna_najniza30', '_product_deleted' );

	const HISTORY_FIRST = 5;
	const HISTORY_MOST  = 200;

	const HISTORY_ACTION = 'cx_sidrena_product_history';

	const SAVED_WAIT = 120;

	private static $only = null;

	private $last_before = array();

	public static function instance() {
		if ( null === self::$only ) {
			self::$only = new self();
		}

		return self::$only;
	}

	private function __construct() {
		add_action( 'wp_ajax_' . self::HISTORY_ACTION, array( $this, 'history_answer' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'look_before_product' ), 5 );
		add_action( 'woocommerce_process_product_meta', array( $this, 'look_after' ), 99 );
		add_action( 'woocommerce_save_product_variation', array( $this, 'look_before_variation' ), 5, 2 );
		add_action( 'woocommerce_save_product_variation', array( $this, 'look_after' ), 99 );
	}

	public function render_block() {
		$item = (int) get_the_ID();

		echo '<div class="options_group cx-pb">';
		self::block_head();
		$this->render_bazna( $item, null );
		$this->render_unit_label( $item, null );
		$this->render_neto( $item, null );
		$this->render_sale( $item, null );
		$this->render_old_pair( $item, null );
		$product = wc_get_product( $item );
		if ( $product && ! $product->is_type( array( 'variable', 'grouped', 'variable-subscription' ) ) ) {
			$this->render_history( $item );
		}
		echo '</div>';
	}

	public function render_variation_block( $loop, $data, $variation ) {
		$item  = (int) $variation->ID;
		$place = (int) $loop;

		echo '<div class="cx-pb cx-pb--var form-row form-row-full">';
		self::block_head();
		$this->render_bazna( $item, $place );
		$this->render_unit_label( $item, $place );
		$this->render_neto( $item, $place );
		$this->render_sale( $item, $place );
		$this->render_old_pair( $item, $place );
		echo '</div>';
	}

	public function render_variation_history( $loop, $data, $variation ) {
		echo '<div class="cx-pb cx-pb--var cx-pb--tail form-row form-row-full">';
		$this->render_history( (int) $variation->ID );
		echo '</div>';
	}

	private static function block_head() {
		printf(
			'<div class="cx-pb__head"><img src="%s" alt="Cx-sidrena" width="84" height="22" /></div>',
			esc_url( CX_SIDRENA_URL . 'assets/images/cx-sidrena-logo.svg' )
		);
	}

	public function render_bazna( $id, $loop ) {
		$store   = CX_Sidrena_Product_Meta::instance();
		$product = wc_get_product( $id );
		$amount  = trim( (string) $store->get_price( $id ) );
		$has     = '' !== $amount;
		$rule    = CX_Sidrena_Dates::date_for( $id );
		$on      = self::short_date( (string) $rule['date'] );
		$by_rule = self::short_date( (string) $rule['rule_date'] );
		$typed   = trim( (string) $store->get_date( $id ) );
		$base    = null === $loop ? 'cx_bazna' : 'cx_bazna_var[' . (int) $loop . ']';
		$dom     = null === $loop ? 'cx-bazna-p' : 'cx-bazna-v' . (int) $loop;
		$start   = $has ? $amount : ( $product ? (string) $product->get_regular_price() : '' );

		if ( $has ) {
			$title = sprintf( esc_html__( 'Bazna cijena %1$s on %2$s', 'cx-sidrena' ), wc_price( (float) $amount ), esc_html( $on ) );
			$under = esc_html( CX_Sidrena_History::izvor_label( CX_Sidrena_History::izvor( $id ) ) );
			$open  = __( 'Change', 'cx-sidrena' );
		} else {
			$title = esc_html__( 'No bazna cijena.', 'cx-sidrena' );
			$under = self::missing_line( $product, $by_rule );
			$open  = __( 'Enter the bazna cijena', 'cx-sidrena' );
		}
		?>
		<div class="cx-pb__sec cx-bazna<?php echo $has ? '' : ' cx-bazna--missing'; ?>" id="<?php echo esc_attr( $dom ); ?>">
			<div class="cx-pb__top">
				<span class="cx-pb__mark cx-pb__mark--<?php echo $has ? 'ok' : 'warn'; ?>" aria-hidden="true"><?php echo $has ? '&#10003;' : '!'; ?></span>
				<div class="cx-pb__what">
					<strong class="cx-bazna__text"><?php echo wp_kses_post( $title ); ?></strong>
					<?php if ( '' !== $under ) : ?>
						<span class="cx-pb__under"><?php echo wp_kses_post( $under ); ?></span>
					<?php endif; ?>
				</div>
				<button type="button" class="button<?php echo $has ? '' : ' button-primary'; ?> cx-bazna__toggle" aria-expanded="false" aria-controls="<?php echo esc_attr( $dom . '-edit' ); ?>"><?php echo esc_html( $open ); ?></button>
			</div>
			<?php if ( self::take_saved( $id ) ) : ?>
				<p class="cx-pb__saved" role="status"><?php echo esc_html__( 'Saved. The change is in the price history.', 'cx-sidrena' ); ?></p>
			<?php endif; ?>
			<div class="cx-bazna__edit" id="<?php echo esc_attr( $dom . '-edit' ); ?>" hidden>
				<input type="hidden" name="<?php echo esc_attr( $base . '[open]' ); ?>" value="1" disabled />
				<div class="cx-pb__grid">
					<p class="cx-pb__field">
						<label for="<?php echo esc_attr( $dom . '-amount' ); ?>"><?php echo esc_html( __( 'Bazna cijena', 'cx-sidrena' ) . ' (' . get_woocommerce_currency_symbol() . ')' ); ?></label>
						<input type="text" class="short wc_input_price" id="<?php echo esc_attr( $dom . '-amount' ); ?>" name="<?php echo esc_attr( $base . '[amount]' ); ?>" value="<?php echo esc_attr( wc_format_localized_price( $start ) ); ?>" disabled />
					</p>
					<p class="cx-pb__field">
						<label for="<?php echo esc_attr( $dom . '-date' ); ?>"><?php echo esc_html__( 'On the date', 'cx-sidrena' ); ?></label>
						<input type="text" class="short cx-bazna__date" id="<?php echo esc_attr( $dom . '-date' ); ?>" name="<?php echo esc_attr( $base . '[date]' ); ?>" value="<?php echo esc_attr( '' !== $typed ? self::short_date( $typed ) : '' ); ?>" placeholder="<?php echo esc_attr( $by_rule ); ?>" autocomplete="off" disabled />
						<?php  ?>
						<span class="cx-pb__hint"><?php echo esc_html( sprintf( __( 'Empty: the date by the rule (%s).', 'cx-sidrena' ), $by_rule ) ); ?></span>
					</p>
					<p class="cx-pb__field cx-pb__field--wide">
						<label for="<?php echo esc_attr( $dom . '-reason' ); ?>"><?php echo esc_html__( 'Reason', 'cx-sidrena' ); ?> <span class="cx-pb__faint"><?php echo esc_html__( '(optional, kept in the price history)', 'cx-sidrena' ); ?></span></label>
						<input type="text" class="cx-bazna__reason" id="<?php echo esc_attr( $dom . '-reason' ); ?>" name="<?php echo esc_attr( $base . '[reason]' ); ?>" value="" maxlength="200" placeholder="<?php echo esc_attr__( 'e.g. a correction from the supplier’s invoice', 'cx-sidrena' ); ?>" disabled />
					</p>
				</div>
				<p class="cx-pb__actions">
					<button type="button" class="button cx-bazna__cancel"><?php echo esc_html__( 'Cancel', 'cx-sidrena' ); ?></button>
					<button type="button" class="button button-primary cx-bazna__save" data-cx-submit="<?php echo esc_attr( self::submit_button( $id ) ); ?>"><?php echo esc_html__( 'Save', 'cx-sidrena' ); ?></button>
				</p>
			</div>
		</div>
		<?php
	}

	private static function submit_button( $id ) {
		$status = get_post_status( (int) $id );

		return in_array( $status, array( 'publish', 'private', 'future' ), true ) ? 'publish' : 'save-post';
	}

	private static function missing_line( $product, $on ) {
		if ( $product && CX_Sidrena_Dates::fills_on_save( $product ) ) {
			return esc_html( sprintf( __( 'When you save the product, it gets its regular price as the bazna cijena, on %s', 'cx-sidrena' ), $on ) );
		}
		if ( $product && '' !== (string) $product->get_regular_price() ) {
			return esc_html__( 'It is listed on Status under Needs attention.', 'cx-sidrena' )
				. ' <a href="' . esc_url( CX_Sidrena_Admin_Status::url() . '#cx-attention' ) . '">' . esc_html__( 'Open Status', 'cx-sidrena' ) . '</a>';
		}

		return '';
	}

	private static function take_saved( $id ) {
		$key = self::saved_key( $id );
		if ( ! get_transient( $key ) ) {
			return false;
		}
		delete_transient( $key );

		return true;
	}

	private static function saved_key( $id ) {
		return 'cx_sidrena_saved_' . get_current_user_id() . '_' . (int) $id;
	}

	private function render_unit_label( $id, $loop ) {
		if ( 'yes' !== CX_Sidrena_Settings::instance()->get( 'enable_cjm' ) ) {
			return;
		}

		$store = CX_Sidrena_Product_Meta::instance();
		$on    = (bool) $store->is_cjm_enabled( $id );
		$box   = null === $loop ? 'sidrena_cijena_cjm' : 'sidrena_cijena_cjm[' . (int) $loop . ']';
		$box_id = null === $loop ? 'sidrena_cijena_cjm' : 'sidrena_cijena_cjm_' . (int) $loop;
		$unit  = null === $loop ? 'sidrena_cijena_cjm_suffix' : 'sidrena_cijena_cjm_suffix[' . (int) $loop . ']';
		$dom   = null === $loop ? 'cx-unit-p' : 'cx-unit-v' . (int) $loop;
		?>
		<div class="cx-pb__sec cx-unit" role="group" aria-labelledby="<?php echo esc_attr( $dom . '-h' ); ?>">
			<div class="cx-pb__row">
				<span class="cx-pb__label" id="<?php echo esc_attr( $dom . '-h' ); ?>"><?php echo esc_html__( 'Label next to the bazna cijena', 'cx-sidrena' ); ?></span>
				<?php CX_Sidrena_Admin::instance()->render_toggle( $box, $box_id, $on, __( 'Add a unit', 'cx-sidrena' ), 'cx-unit__box' ); ?>
			</div>
			<div class="cx-unit__more"<?php echo $on ? '' : ' hidden'; ?>>
				<p class="cx-pb__field">
					<?php if ( null !== $loop ) : ?>
						<label for="<?php echo esc_attr( $dom . '-u' ); ?>"><?php echo esc_html__( 'Unit in the label', 'cx-sidrena' ); ?></label>
					<?php endif; ?>
					<input type="text" class="short cx-unit__suffix" id="<?php echo esc_attr( $dom . '-u' ); ?>" name="<?php echo esc_attr( $unit ); ?>" value="<?php echo esc_attr( $store->get_cjm_suffix( $id ) ); ?>" placeholder="<?php echo esc_attr__( 'per kg/l', 'cx-sidrena' ); ?>"<?php echo null === $loop ? ' aria-label="' . esc_attr__( 'Unit in the label', 'cx-sidrena' ) . '"' : ''; ?> />
				</p>
				<p class="cx-pb__hint"><?php echo esc_html__( 'Added after the label next to the price, e.g. Bazna cijena per kg/l.', 'cx-sidrena' ); ?></p>
			</div>
		</div>
		<?php
	}

	public function render_neto( $id, $loop ) {
		$store  = CX_Sidrena_Product_Meta::instance();
		$stored = $store->get_neto( $id );
		$unit   = $store->normalize_neto_unit( $stored['jm'] );
		$value  = '' !== trim( $stored['neto'] ) ? wc_format_localized_decimal( trim( $stored['neto'] ) ) : '';
		$name   = null === $loop ? 'cx_neto' : 'cx_neto_var[' . (int) $loop . ']';
		$dom    = 'cx-neto-' . ( null === $loop ? 'p' : 'v' . (int) $loop );
		$status = $this->neto_status( $id );
		$units  = array(
			''   => '—',
			'g'  => 'g',
			'kg' => 'kg',
			'ml' => 'ml',
			'l'  => 'l',
		);
		$goods  = array(
			__( "A price per kg or l is required for food and animal feed, detergents, paints and varnishes (not artists' paints), oils and fluids for engines and motor vehicles, distilled water, and products for the care, washing and cleaning of face, body, hair, teeth and mouth.", 'cx-sidrena' ),
			__( 'For food in a liquid, enter the drained weight. For glazed food, enter the weight without the glaze.', 'cx-sidrena' ),
			__( 'Leave it empty for gift packs and sets, pet treats, cakes, alcoholic drinks up to 100 ml, frozen desserts up to 500 ml, and fruit and vegetables sold by the piece or by the bunch.', 'cx-sidrena' ),
			__( 'Under 50 g or 50 ml, or when the price per kg or l equals the product\'s price, the product page does not show it. The price list still has it.', 'cx-sidrena' ),
		);
		?>
		<div class="cx-pb__sec">
			<div class="cx-neto" id="<?php echo esc_attr( $dom ); ?>" data-stale="<?php echo esc_attr__( 'The new unit price shows after you save.', 'cx-sidrena' ); ?>">
				<p class="cx-pb__field cx-neto__field">
					<label for="<?php echo esc_attr( $dom . '-q' ); ?>"><?php echo esc_html__( 'Net quantity', 'cx-sidrena' ); ?></label>
					<input type="text" inputmode="decimal" class="cx-neto__q" id="<?php echo esc_attr( $dom . '-q' ); ?>" name="<?php echo esc_attr( $name . '[q]' ); ?>" value="<?php echo esc_attr( $value ); ?>" placeholder="200" autocomplete="off" />
					<select class="cx-neto__u" name="<?php echo esc_attr( $name . '[u]' ); ?>" aria-label="<?php echo esc_attr__( 'Unit of the net quantity', 'cx-sidrena' ); ?>">
						<?php foreach ( $units as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>"<?php selected( $unit, $key ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</p>
				<div class="cx-neto__help">
					<p class="description cx-neto__desc"><?php echo esc_html__( 'For goods that must show a price per kg or l. Leave it empty for anything else.', 'cx-sidrena' ); ?></p>
					<details class="cx-neto__more">
						<summary><?php echo esc_html__( 'Which goods, and when to leave it empty', 'cx-sidrena' ); ?></summary>
						<?php foreach ( $goods as $text ) : ?>
							<p><?php echo esc_html( $text ); ?></p>
						<?php endforeach; ?>
					</details>
					<?php if ( '' !== $status ) : ?>
						<p class="description cx-neto-status"><?php echo wp_kses_post( $status ); ?></p>
					<?php endif; ?>
				</div>
			</div>
		</div>
		<?php
	}

	private function neto_status( $id ) {
		$store   = CX_Sidrena_Product_Meta::instance();
		$product = wc_get_product( $id );
		if ( ! $product || null === $store->readable_neto( $id ) ) {
			return '';
		}

		$unit = $store->unit_price( $product );
		if ( null === $unit ) {
			return esc_html__( 'The unit price is worked out once the product has a price.', 'cx-sidrena' ) . $this->pack_sentence( $id, $product );
		}

		$amount = $store->unit_price_html( $unit );
		if ( $unit['page'] ) {
			$text = sprintf( esc_html__( 'Unit price: %s. Shown on the product page and in the price list.', 'cx-sidrena' ), $amount );
		} elseif ( (float) $unit['neto'] < 0.05 ) {
			$text = sprintf( esc_html__( 'Unit price: %s, in the price list only. The product page does not show it under 50 g or 50 ml.', 'cx-sidrena' ), $amount );
		} else {
			$text = sprintf( esc_html__( "Unit price: %s, in the price list only. It equals the product's price, so the product page does not show it.", 'cx-sidrena' ), $amount );
		}

		if ( $product->is_on_sale() && '' !== (string) $product->get_sale_price() ) {
			$text .= ' ' . esc_html__( 'During the sale it is worked out from the sale price.', 'cx-sidrena' );
		}

		return $text . $this->pack_sentence( $id, $product );
	}

	private function pack_sentence( $id, $product ) {
		$store  = CX_Sidrena_Product_Meta::instance();
		$pack   = $store->pack_from_name( $product );
		$stored = $store->readable_neto( $id );
		if ( null === $pack || null === $stored ) {
			return '';
		}

		$parts = explode( '.', $stored['neto'] );
		$whole = (int) $parts[0] * 10000 + (int) str_pad( isset( $parts[1] ) ? $parts[1] : '', 4, '0' );
		$sum   = $whole * $pack['pieces'];
		$total = rtrim( rtrim( intdiv( $sum, 10000 ) . '.' . str_pad( (string) ( $sum % 10000 ), 4, '0', STR_PAD_LEFT ), '0' ), '.' );
		$shown = static function ( $quantity ) use ( $stored ) {
			return wc_format_localized_decimal( $quantity ) . "\xc2\xa0" . $stored['jm'];
		};

		return ' <span class="cx-neto-pack">' . sprintf(
			esc_html__( 'The name has “%1$s”, so it is worked out for the whole pack: %2$s × %3$s = %4$s. Enter the net quantity of one piece, as on its label.', 'cx-sidrena' ),
			esc_html( str_replace( ' ', "\xc2\xa0", $pack['form'] ) ),
			(int) $pack['pieces'],
			esc_html( $shown( $stored['neto'] ) ),
			esc_html( $shown( $total ) )
		) . '</span>';
	}

	private function render_sale( $id, $loop ) {
		$product = wc_get_product( $id );
		if ( ! $product || ! $product->is_on_sale() ) {
			return;
		}

		$low   = function_exists( 'cx_sidrena_n30_prior' ) ? (string) cx_sidrena_n30_prior( $product ) : '';
		$sale  = (string) $product->get_sale_price( 'view' );
		$above = '' !== $low && (float) $sale >= (float) $low;
		$name  = null === $loop ? 'sidrena_naziv_posebnog_oblika' : 'sidrena_naziv_posebnog_oblika[' . (int) $loop . ']';
		$dom   = null === $loop ? 'cx-pb-oblik-p' : 'cx-pb-oblik-v' . (int) $loop;
		$shown = static function ( $price ) use ( $product ) {
			return wc_price( wc_get_price_to_display( $product, array( 'price' => $price ) ) );
		};
		?>
		<div class="cx-pb__sec cx-low">
			<?php if ( '' !== $low ) : ?>
				<div class="cx-pb__top">
					<span class="cx-pb__mark cx-pb__mark--<?php echo $above ? 'warn' : 'info'; ?>" aria-hidden="true"><?php echo $above ? '!' : '%'; ?></span>
					<div class="cx-pb__what">
						<?php  ?>
						<strong><?php echo wp_kses_post( sprintf( esc_html__( 'Lowest price in the 30 days before the discount: %s', 'cx-sidrena' ), $shown( $low ) ) ); ?></strong>
						<span class="cx-pb__under">
							<?php
							if ( $above ) {
								echo wp_kses_post( sprintf( esc_html__( 'The sale price %s is not lower than it. If it is not a reduction, enter it as the regular price.', 'cx-sidrena' ), $shown( $sale ) ) );
							} else {
								echo esc_html__( 'Recorded when the sale started. It does not change while the sale lasts.', 'cx-sidrena' );
							}
							?>
						</span>
					</div>
				</div>
			<?php endif; ?>
			<p class="cx-pb__field cx-pb__oblik">
				<label for="<?php echo esc_attr( $dom ); ?>"><?php echo esc_html__( 'Name of the special form of sale', 'cx-sidrena' ); ?></label>
				<input type="text" class="short" id="<?php echo esc_attr( $dom ); ?>" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( CX_Sidrena_Product_Meta::instance()->get_oblik( $id ) ); ?>" placeholder="<?php echo esc_attr( 'akcija' ); ?>" />
			</p>
			<p class="cx-pb__hint"><?php echo esc_html__( 'While the sale price is on, the price list page says “akcija”. Enter another name if needed, e.g. rasprodaja.', 'cx-sidrena' ); ?></p>
		</div>
		<?php
	}

	private function render_old_pair( $id, $loop ) {
		$how = self::old_pair( $id );
		if ( 'hidden' === $how || 'yes' !== CX_Sidrena_Settings::instance()->get( 'enable_cjm' ) ) {
			return;
		}

		$store = CX_Sidrena_Product_Meta::instance();
		$tail  = null === $loop ? '' : '[' . (int) $loop . ']';
		$dom   = null === $loop ? 'cx-old-p' : 'cx-old-v' . (int) $loop;
		$lock  = 'read-only' === $how ? ' disabled' : '';
		?>
		<div class="cx-pb__sec cx-old">
			<div class="cx-pb__grid">
				<p class="cx-pb__field">
					<label for="<?php echo esc_attr( $dom . '-jm' ); ?>"><?php echo esc_html__( 'Unit of measure', 'cx-sidrena' ); ?></label>
					<input type="text" class="short" id="<?php echo esc_attr( $dom . '-jm' ); ?>" name="<?php echo esc_attr( 'sidrena_jedinica_mjere' . $tail ); ?>" value="<?php echo esc_attr( $store->get_jedinica( $id ) ); ?>" placeholder="kg"<?php echo $lock; ?> />
				</p>
				<p class="cx-pb__field">
					<label for="<?php echo esc_attr( $dom . '-cjm' ); ?>"><?php echo esc_html( __( 'Unit price', 'cx-sidrena' ) . ' (' . get_woocommerce_currency_symbol() . ')' ); ?></label>
					<input type="text" class="short wc_input_price" id="<?php echo esc_attr( $dom . '-cjm' ); ?>" name="<?php echo esc_attr( 'sidrena_cijena_jedinice_mjere' . $tail ); ?>" value="<?php echo esc_attr( wc_format_localized_price( $store->get_jedinica_cijena( $id ) ) ); ?>"<?php echo $lock; ?> />
				</p>
			</div>
			<?php if ( '' !== $lock ) : ?>
				<p class="cx-pb__hint cx-neto-old"><?php echo esc_html__( 'Not used while Net quantity is filled in. Kept, and used again if you clear Net quantity.', 'cx-sidrena' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function old_pair( $id ) {
		$store = CX_Sidrena_Product_Meta::instance();
		if ( null === $store->readable_neto( $id ) ) {
			return 'editable';
		}
		$empty = '' === trim( $store->get_jedinica( $id ) ) && '' === trim( $store->get_jedinica_cijena( $id ) );

		return $empty ? 'hidden' : 'read-only';
	}

	public static function short_date( $date ) {
		$d = DateTime::createFromFormat( '!d.m.Y', rtrim( trim( (string) $date ), '.' ) );

		return $d ? $d->format( 'j.n.Y.' ) : trim( (string) $date );
	}

	private function render_history( $id ) {
		$total = self::history_total( $id );
		$rows  = $total > 0 ? self::history_rows( $id, self::HISTORY_FIRST ) : array();
		?>
		<div class="cx-pb__sec cx-hist" data-cx-item="<?php echo esc_attr( (string) (int) $id ); ?>" data-cx-nonce="<?php echo esc_attr( wp_create_nonce( self::HISTORY_ACTION . '_' . (int) $id ) ); ?>" data-cx-total="<?php echo esc_attr( (string) $total ); ?>">
			<p class="cx-pb__label"><?php echo esc_html__( 'Price history', 'cx-sidrena' ); ?></p>
			<?php if ( ! $rows ) : ?>
				<p class="cx-pb__hint"><?php echo esc_html__( 'No changes yet.', 'cx-sidrena' ); ?></p>
			<?php else : ?>
				<div class="cx-hist__scroll">
					<table class="cx-hist__table">
						<thead>
							<tr>
								<th scope="col"><?php echo esc_html__( 'When', 'cx-sidrena' ); ?></th>
								<th scope="col"><?php echo esc_html__( 'What', 'cx-sidrena' ); ?></th>
								<th scope="col"><?php echo esc_html__( 'Amount', 'cx-sidrena' ); ?></th>
								<th scope="col" class="cx-hist__how"><?php echo esc_html__( 'How', 'cx-sidrena' ); ?></th>
								<th scope="col" class="cx-hist__who"><?php echo esc_html__( 'Who', 'cx-sidrena' ); ?></th>
							</tr>
						</thead>
						<tbody><?php echo self::rows_html( $rows ); ?></tbody>
					</table>
				</div>
				<p class="cx-hist__note" hidden></p>
				<?php if ( $total > self::HISTORY_FIRST ) : ?>
					<?php  ?>
					<p><button type="button" class="button-link cx-hist__all" aria-expanded="false"><?php echo esc_html( sprintf( __( 'Show all (%d)', 'cx-sidrena' ), $total ) ); ?></button></p>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function history_where( $id ) {
		global $wpdb;

		$keys = implode( ', ', array_fill( 0, count( self::HISTORY_KEYS ), '%s' ) );

		return $wpdb->prepare( "( product_id = %d OR parent_id = %d ) AND meta_key IN ( {$keys} )", array_merge( array( (int) $id, (int) $id ), self::HISTORY_KEYS ) );
	}

	private static function history_total( $id ) {
		global $wpdb;

		$table = CX_Sidrena_History::table();
		$where = self::history_where( $id );
		$quiet = $wpdb->suppress_errors( true );
		$count = $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$where}" );
		$wpdb->suppress_errors( $quiet );

		return (int) $count;
	}

	private static function history_rows( $id, $most ) {
		global $wpdb;

		$table = CX_Sidrena_History::table();
		$where = self::history_where( $id );
		$most  = max( 1, min( (int) $most, self::HISTORY_MOST ) );
		$quiet = $wpdb->suppress_errors( true );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$where} ORDER BY id DESC LIMIT %d", $most ), ARRAY_A );
		$wpdb->suppress_errors( $quiet );

		return is_array( $rows ) ? $rows : array();
	}

	private static function rows_html( array $rows ) {
		$out = '';
		foreach ( $rows as $row ) {
			$out .= '<tr>'
				. '<td class="cx-hist__when">' . esc_html( wp_date( 'j.n.Y. H:i', (int) $row['changed_at'] ) ) . '</td>'
				. '<td>' . esc_html( self::what_label( (string) $row['meta_key'] ) ) . '</td>'
				. '<td class="cx-hist__amount">' . wp_kses_post( self::amount_cell( (string) $row['meta_key'], $row['new_value'] ) ) . '</td>'
				. '<td class="cx-hist__how">' . esc_html( self::how_label( (string) $row['source'], (string) $row['note'] ) ) . '</td>'
				. '<td class="cx-hist__who">' . esc_html( self::who_label( (int) $row['user_id'] ) ) . '</td>'
				. '</tr>';
		}

		return $out;
	}

	private static function what_label( $key ) {
		$names = array(
			'_regular_price'          => __( 'Regular price', 'cx-sidrena' ),
			'_sale_price'             => __( 'Sale price', 'cx-sidrena' ),
			'_sale_price_dates_from'  => __( 'Sale start', 'cx-sidrena' ),
			'_sale_price_dates_to'    => __( 'Sale end', 'cx-sidrena' ),
			'_sidrena_cijena'         => __( 'Bazna cijena', 'cx-sidrena' ),
			'_sidrena_cijena_datum'   => __( 'Date of the bazna cijena', 'cx-sidrena' ),
			'_bazna_najniza30'        => __( 'Lowest price in 30 days', 'cx-sidrena' ),
			'_product_deleted'        => __( 'Deleted', 'cx-sidrena' ),
		);

		return isset( $names[ $key ] ) ? $names[ $key ] : $key;
	}

	private static function amount_cell( $key, $value ) {
		$value = null === $value ? '' : trim( (string) $value );
		if ( '' === $value || '_product_deleted' === $key ) {
			return '&ndash;';
		}
		if ( in_array( $key, CX_Sidrena_History::AMOUNT_KEYS, true ) ) {
			return is_numeric( $value ) ? wc_price( (float) $value ) : esc_html( $value );
		}
		if ( '_sale_price_dates_from' === $key || '_sale_price_dates_to' === $key ) {
			return ctype_digit( $value ) ? esc_html( wp_date( 'j.n.Y.', (int) $value ) ) : esc_html( $value );
		}
		if ( '_sidrena_cijena_datum' === $key ) {
			return '<span class="cx-pb__faint">(' . esc_html( self::short_date( $value ) ) . ')</span>';
		}
		return esc_html( $value );
	}

	private static function how_label( $source, $note ) {
		$ways = array(
			'admin'         => __( 'Edit product', 'cx-sidrena' ),
			'quick_edit'    => __( 'Quick Edit', 'cx-sidrena' ),
			'bulk_edit'     => __( 'Bulk Edit', 'cx-sidrena' ),
			'import'        => __( 'Import', 'cx-sidrena' ),
			'status'        => __( 'Status', 'cx-sidrena' ),
			'cli'           => 'WP-CLI',
			'rest'          => 'REST API',
			'wc_csv'        => __( 'WooCommerce CSV import', 'cx-sidrena' ),
			'new_product'   => __( 'New product', 'cx-sidrena' ),
			'take_over'     => __( 'Taken over from the previous plugin', 'cx-sidrena' ),
			'dates'         => __( 'Dates in Settings', 'cx-sidrena' ),
			'sale_schedule' => __( 'Scheduled sale (WooCommerce)', 'cx-sidrena' ),
		);
		$note = trim( $note );
		if ( ! isset( $ways[ $source ] ) ) {
			$way = __( 'Automatically', 'cx-sidrena' );
			if ( preg_match( '/^(plugin|mu-plugin|theme):(.+)$/', $note, $m ) ) {
				$by   = __( 'plugin %s', 'cx-sidrena' );
				$note = sprintf( 'theme' === $m[1] ? __( 'theme %s', 'cx-sidrena' ) : $by, $m[2] );
			}
		} else {
			$way = $ways[ $source ];
		}

		return '' === $note ? $way : $way . ': ' . $note;
	}

	private static function who_label( $user ) {
		$person = $user > 0 ? get_userdata( $user ) : false;

		return $person ? (string) $person->display_name : '–';
	}

	public function history_answer() {
		$id = isset( $_POST['item'] ) ? absint( wp_unslash( $_POST['item'] ) ) : 0;
		if ( $id < 1 || false === check_ajax_referer( self::HISTORY_ACTION . '_' . $id, 'nonce', false ) || ! self::may_read( $id ) ) {
			wp_send_json_error( array( 'html' => '' ), 403 );
		}

		$rows  = self::history_rows( $id, self::HISTORY_MOST );
		$total = self::history_total( $id );
		$note  = '';
		if ( $total > count( $rows ) ) {
			$note = sprintf( __( 'Showing the last %1$d of %2$d.', 'cx-sidrena' ), count( $rows ), $total );
		}
		wp_send_json_success(
			array(
				'html' => self::rows_html( $rows ),
				'note' => $note,
			)
		);
	}

	private static function may_read( $id ) {
		$product = (int) $id;
		if ( 'product_variation' === get_post_type( $product ) ) {
			$product = (int) wp_get_post_parent_id( $product );
		}

		return $product > 0 && 'product' === get_post_type( $product ) && current_user_can( 'edit_post', $product );
	}

	public function look_before_product( $product ) {
		$sent = isset( $_POST['cx_bazna']['open'] ) && '' !== $_POST['cx_bazna']['open'];
		if ( $sent && is_a( $product, 'WC_Product' ) ) {
			$this->last_before[ (int) $product->get_id() ] = self::last_bazna_row( (int) $product->get_id() );
		}
	}

	public function look_before_variation( $variation_id, $i ) {
		$place = (int) $i;
		$sent = isset( $_POST['cx_bazna_var'][ $place ]['open'] ) && '' !== $_POST['cx_bazna_var'][ $place ]['open'];
		if ( $sent ) {
			$this->last_before[ (int) $variation_id ] = self::last_bazna_row( (int) $variation_id );
		}
	}

	public function look_after( $id ) {
		$id = (int) $id;
		if ( ! isset( $this->last_before[ $id ] ) ) {
			return;
		}
		$was = $this->last_before[ $id ];
		unset( $this->last_before[ $id ] );
		if ( self::last_bazna_row( $id, $was ) > $was ) {
			set_transient( self::saved_key( $id ), 1, self::SAVED_WAIT );
		}
	}

	private static function last_bazna_row( $id, $after = null ) {
		global $wpdb;

		$table = CX_Sidrena_History::table();
		$keys  = CX_Sidrena_History::BAZNA_KEYS;
		$sql   = $wpdb->prepare( "SELECT MAX(id) FROM {$table} WHERE product_id = %d AND meta_key IN ( %s, %s )", (int) $id, $keys[0], $keys[1] );
		if ( null !== $after ) {
			$sql .= $wpdb->prepare( ' AND id > %d AND user_id = %d', (int) $after, get_current_user_id() );
		}
		$quiet = $wpdb->suppress_errors( true );
		$last  = $wpdb->get_var( $sql );
		$wpdb->suppress_errors( $quiet );

		return (int) $last;
	}

	public static function is_service( $product ) {
		$size = $product->is_type( 'variation' );
		$id   = $size ? (int) $product->get_parent_id() : (int) $product->get_id();
		if ( $id <= 0 || 'yes' !== get_post_meta( $id, self::META_SERVICE, true ) ) {
			return false;
		}
		$type = $size ? WC_Product_Factory::get_product_type( $id ) : $product->get_type();

		return in_array( $type, self::SERVICE_TYPES, true );
	}

	public function service_type_option( $options ) {
		$options = is_array( $options ) ? $options : array();

		$options[ ltrim( self::META_SERVICE, '_' ) ] = array(
			'id'            => self::META_SERVICE,
			'wrapper_class' => 'show_if_simple show_if_variable',
			'label'         => __( 'Service', 'cx-sidrena' ),
			'description'   => __( 'Tick this if the product is a service (e.g. fitting, repair). It then goes into the services price list, not the goods price list.', 'cx-sidrena' ),
			'default'       => 'no',
		);

		return $options;
	}

	public function render_service_marker() {
		echo '<input type="hidden" name="' . esc_attr( self::SERVICE_FORM ) . '" value="1" />';
	}

	public function save_service_mark( $product ) {
		if ( empty( $_POST[ self::SERVICE_FORM ] ) || ! is_a( $product, 'WC_Product' ) || ! $product->is_type( self::SERVICE_TYPES ) ) {
			return;
		}

		if ( isset( $_POST[ self::META_SERVICE ] ) ) {
			$product->update_meta_data( self::META_SERVICE, 'yes' );
		} else {
			$product->delete_meta_data( self::META_SERVICE );
		}
	}

	public function render_exclude_field() {
		$on    = CX_Sidrena_Product_Meta::instance()->is_excluded( (int) get_the_ID() );
		$shown = 'show_if_' . implode( ' show_if_', self::EXCLUDE_TYPES );

		echo '<div class="options_group cx-exclude ' . esc_attr( $shown ) . '">';
		echo '<input type="hidden" name="' . esc_attr( self::EXCLUDE_FORM ) . '" value="1" />';
		woocommerce_wp_checkbox(
			array(
				'id'                => self::EXCLUDE_BOX,
				'class'             => 'checkbox cx-exclude-box',
				'label'             => __( 'Leave out of the price list', 'cx-sidrena' ),
				'value'             => $on ? 'yes' : 'no',
				'custom_attributes' => array( 'data-cx-was' => $on ? '1' : '0' ),
			)
		);
		echo '<div class="notice notice-warning inline cx-exclude-warning"' . ( $on ? '' : ' hidden' ) . '><p>';
		echo '<span class="show_if_variable show_if_variable-subscription">' . esc_html__( 'Applies to all variations.', 'cx-sidrena' ) . ' </span>';
		echo esc_html__( 'The product stays for sale, but it will not be in the legal price list.', 'cx-sidrena' );
		echo '</p></div>';
		self::render_exclude_later();
		self::render_exclude_cases();
		echo '</div>';
	}

	private static function render_exclude_later() {
		echo '<p class="description cx-exclude-later" hidden>' . esc_html__( 'The price list updates within a minute after the change is saved.', 'cx-sidrena' ) . '</p>';
	}

	private static function render_exclude_cases() {
		echo '<p class="description cx-exclude-cases">' . esc_html__( 'The regulation exempts only some cases: a price set by a special regulation, discounts for particular groups of customers or ways of payment, personalised and dynamic prices, sales from vending machines and on intermediary platforms.', 'cx-sidrena' ) . '</p>';
	}

	public function save_exclude_mark( $product ) {
		if ( empty( $_POST[ self::EXCLUDE_FORM ] ) || ! is_a( $product, 'WC_Product' ) || ! $product->is_type( self::EXCLUDE_TYPES ) ) {
			return;
		}

		if ( isset( $_POST[ self::EXCLUDE_BOX ] ) ) {
			$product->update_meta_data( CX_Sidrena_Product_Meta::META_EXCLUDE, 'yes' );
		} else {
			$product->delete_meta_data( CX_Sidrena_Product_Meta::META_EXCLUDE );
		}
	}

	public function render_variation_exclude( $loop, $data, $variation ) {
		$marks  = CX_Sidrena_Product_Meta::instance();
		$parent = $marks->is_excluded( (int) $variation->post_parent );
		$own    = $marks->is_excluded( (int) $variation->ID );
		$box    = self::EXCLUDE_VARIATION_BOX . '_' . (string) $loop;

		echo '<div class="sidrena-cijena-variation-fields cx-exclude">';
		if ( ! $parent ) {
			echo '<input type="hidden" name="' . esc_attr( self::EXCLUDE_VARIATION_FORM . '[' . (string) $loop . ']' ) . '" value="1" />';
		}
		echo '<p class="form-row form-row-full"><label for="' . esc_attr( $box ) . '">';
		echo '<input type="checkbox" class="checkbox cx-exclude-box" id="' . esc_attr( $box ) . '" name="' . esc_attr( self::EXCLUDE_VARIATION_BOX . '[' . (string) $loop . ']' ) . '" value="yes"';
		echo ( $parent || $own ? ' checked' : '' ) . ( $parent ? ' disabled' : ' data-cx-was="' . ( $own ? '1' : '0' ) . '"' ) . ' /> ';
		echo esc_html__( 'Leave out of the price list', 'cx-sidrena' ) . '</label></p>';
		if ( $parent ) {
			echo '<p class="form-row form-row-full description">' . esc_html__( 'The whole product is left out of the price list (General tab).', 'cx-sidrena' ) . '</p>';
		} else {
			echo '<div class="notice notice-warning inline cx-exclude-warning"' . ( $own ? '' : ' hidden' ) . '><p>';
			echo esc_html__( 'The variation stays for sale, but it will not be in the legal price list.', 'cx-sidrena' );
			echo '</p></div>';
			self::render_exclude_later();
			self::render_exclude_cases();
		}
		echo '</div>';
	}

	public function save_variation_exclude( $variation_id, $i ) {
		if ( empty( $_POST[ self::EXCLUDE_VARIATION_FORM ][ $i ] ) ) {
			return;
		}

		$on = isset( $_POST[ self::EXCLUDE_VARIATION_BOX ][ $i ] );
		if ( CX_Sidrena_Product_Meta::instance()->set_excluded( $variation_id, $on ) && class_exists( 'CX_Sidrena_Export' ) ) {
			$build = CX_Sidrena_Export::instance();
			$build->queue_public_xml();
		}
	}
}
