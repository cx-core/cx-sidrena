<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Product_Fields {

	const META_SERVICE = '_cx_sidrena_usluga';

	const SERVICE_FORM = 'cx_sidrena_usluga_form';

	const SERVICE_TYPES = array( 'simple', 'variable' );

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function render_simple_fields() {
		$product_id = get_the_ID();
		$meta       = CX_Sidrena_Product_Meta::instance();
		$cjm_on     = ( 'yes' === CX_Sidrena_Settings::instance()->get( 'enable_cjm' ) );

		echo '<div class="options_group sidrena-cijena-admin-fields">';

		$this->render_bazna( (int) $product_id, null );

		if ( $cjm_on ) {
			echo '<div class="sidrena-cijena-price-row">';
			$this->render_cjm_controls(
				$product_id,
				'sidrena_cijena_cjm',
				'sidrena_cijena_cjm_suffix',
				$meta->is_cjm_enabled( $product_id ),
				$meta->get_cjm_suffix( $product_id )
			);
			echo '</div>';
		}

		woocommerce_wp_text_input(
			array(
				'id'          => 'sidrena_naziv_posebnog_oblika',
				'name'        => 'sidrena_naziv_posebnog_oblika',
				'label'       => __( 'Name of special form of sale', 'cx-sidrena' ),
				'placeholder' => 'akcija',
				'desc_tip'    => true,
				'description' => __( 'While the sale price is active, the public price list writes “akcija”. Enter another name here (e.g. rasprodaja, sezonsko sniženje) if needed. An empty field means “akcija”. Without an active sale price nothing is published.', 'cx-sidrena' ),
				'value'       => $meta->get_oblik( $product_id ),
			)
		);

		$this->render_neto( (int) $product_id, null );

		$old = self::old_pair( (int) $product_id );
		if ( 'hidden' !== $old ) {
			$off = 'read-only' === $old ? array( 'disabled' => 'disabled' ) : array();
			woocommerce_wp_text_input(
				array(
					'id'                => 'sidrena_jedinica_mjere',
					'name'              => 'sidrena_jedinica_mjere',
					'label'             => __( 'Unit of measure', 'cx-sidrena' ),
					'placeholder'       => 'kg',
					'desc_tip'          => true,
					'description'       => __( 'Unit in the public price list, e.g. kg, l, or pcs. Empty if the product has no unit price.', 'cx-sidrena' ),
					'value'             => $meta->get_jedinica( $product_id ),
					'custom_attributes' => $off,
				)
			);

			woocommerce_wp_text_input(
				array(
					'id'                => 'sidrena_cijena_jedinice_mjere',
					'name'              => 'sidrena_cijena_jedinice_mjere',
					'label'             => __( 'Unit price', 'cx-sidrena' ) . ' (' . get_woocommerce_currency_symbol() . ')',
					'desc_tip'          => true,
					'description'       => __( 'Same format as the regular price. Published alongside the retail price. Empty if not applicable.', 'cx-sidrena' ),
					'value'             => $meta->get_jedinica_cijena( $product_id ),
					'data_type'         => 'price',
					'custom_attributes' => $off,
				)
			);

			if ( 'read-only' === $old ) {
				echo '<p class="form-field cx-neto-old"><span class="description">' . esc_html__( 'Not used while Net quantity is filled in. Kept, and used again if you clear Net quantity.', 'cx-sidrena' ) . '</span></p>';
			}
		}

		echo '</div>';
	}

	private static function old_pair( $id ) {
		$meta = CX_Sidrena_Product_Meta::instance();
		if ( null === $meta->readable_neto( $id ) ) {
			return 'editable';
		}

		return ( '' === trim( $meta->get_jedinica( $id ) ) && '' === trim( $meta->get_jedinica_cijena( $id ) ) ) ? 'hidden' : 'read-only';
	}

	public function render_neto( $id, $loop ) {
		$meta   = CX_Sidrena_Product_Meta::instance();
		$stored = $meta->get_neto( $id );
		$unit   = $meta->normalize_neto_unit( $stored['jm'] );
		$value  = '' !== trim( $stored['neto'] ) ? wc_format_localized_decimal( trim( $stored['neto'] ) ) : '';
		$name   = null === $loop ? 'cx_neto' : 'cx_neto_var[' . (int) $loop . ']';
		$dom    = 'cx-neto-' . ( null === $loop ? 'p' : 'v' . (int) $loop );
		$row    = null === $loop ? 'form-field' : 'form-row form-row-full';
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
		<div class="cx-neto" id="<?php echo esc_attr( $dom ); ?>" data-stale="<?php echo esc_attr__( 'The new unit price shows after you save.', 'cx-sidrena' ); ?>">
			<p class="<?php echo esc_attr( $row ); ?> cx-neto__field">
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
		<?php
	}

	private function neto_status( $id ) {
		$meta    = CX_Sidrena_Product_Meta::instance();
		$product = wc_get_product( $id );
		if ( ! $product || null === $meta->readable_neto( $id ) ) {
			return '';
		}

		$unit = $meta->unit_price( $product );
		if ( null === $unit ) {
			return esc_html__( 'The unit price is worked out once the product has a price.', 'cx-sidrena' ) . $this->pack_sentence( $id, $product );
		}

		$amount = $meta->unit_price_html( $unit );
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
		$meta   = CX_Sidrena_Product_Meta::instance();
		$pack   = $meta->pack_from_name( $product );
		$stored = $meta->readable_neto( $id );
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
			esc_html( $pack['form'] ),
			(int) $pack['pieces'],
			esc_html( $shown( $stored['neto'] ) ),
			esc_html( $shown( $total ) )
		) . '</span>';
	}

	public function render_bazna( $id, $loop ) {
		$meta    = CX_Sidrena_Product_Meta::instance();
		$product = wc_get_product( $id );
		$amount  = $meta->get_price( $id );
		$rule    = CX_Sidrena_Dates::date_for( $id );
		$name    = null === $loop ? 'cx_bazna' : 'cx_bazna_var[' . (int) $loop . ']';
		$dom     = 'cx-bazna-' . ( null === $loop ? 'p' : 'v' . (int) $loop );
		$own     = trim( $meta->get_date( $id ) );

		if ( '' !== trim( $amount ) ) {
			$from  = isset( $rule['from'] ) ? (string) $rule['from'] : '';
			$where = 'added' === $from ? __( '(day added)', 'cx-sidrena' ) : ( in_array( $from, array( 'category', 'other' ), true ) ? __( '(from category)', 'cx-sidrena' ) : '' );
			$parts = array(
				wc_price( (float) $amount ),
				esc_html( self::short_date( (string) $rule['date'] ) ) . ( '' !== $where ? ' <small>' . esc_html( $where ) . '</small>' : '' ),
				esc_html( CX_Sidrena_History::izvor_label( CX_Sidrena_History::izvor( $id ) ) ),
			);
			$text  = implode( ' · ', array_filter( $parts ) );
			$class = 'cx-bazna';
		} elseif ( $product && CX_Sidrena_Dates::fills_on_save( $product ) ) {
			$text  = esc_html__( 'No bazna cijena yet. It will be set from the regular price when you save.', 'cx-sidrena' );
			$class = 'cx-bazna cx-bazna--missing';
		} elseif ( $product && '' !== (string) $product->get_regular_price() ) {
			$text  = esc_html__( 'No bazna cijena. It is listed on Status under Needs attention.', 'cx-sidrena' )
				. ' <a href="' . esc_url( CX_Sidrena_Admin_Status::url() . '#cx-attention' ) . '">' . esc_html__( 'Open Status', 'cx-sidrena' ) . '</a>';
			$class = 'cx-bazna cx-bazna--missing';
		} else {
			$text  = esc_html__( 'No bazna cijena.', 'cx-sidrena' );
			$class = 'cx-bazna cx-bazna--missing';
		}

		$prefill  = '' !== trim( $amount ) ? $amount : ( $product ? (string) $product->get_regular_price() : '' );
		$row_open = null === $loop ? '<p class="form-field %s">' : '<p class="form-row form-row-full %s">';
		?>
		<div class="<?php echo esc_attr( $class ); ?>" id="<?php echo esc_attr( $dom ); ?>">
			<?php printf( $row_open, 'cx-bazna__line' ); ?>
				<label><?php echo esc_html__( 'Bazna cijena', 'cx-sidrena' ); ?></label>
				<span class="cx-bazna__text"><?php echo wp_kses_post( $text ); ?></span>
				<button type="button" class="button-link cx-bazna__toggle" aria-expanded="false" aria-controls="<?php echo esc_attr( $dom . '-edit' ); ?>"><?php echo esc_html__( 'Change', 'cx-sidrena' ); ?></button>
			</p>
			<div class="cx-bazna__edit" id="<?php echo esc_attr( $dom . '-edit' ); ?>" hidden>
				<input type="hidden" name="<?php echo esc_attr( $name . '[open]' ); ?>" value="1" disabled />
				<?php printf( $row_open, 'cx-bazna__field' ); ?>
					<label for="<?php echo esc_attr( $dom . '-amount' ); ?>"><?php echo esc_html__( 'Bazna cijena', 'cx-sidrena' ) . ' (' . esc_html( get_woocommerce_currency_symbol() ) . ')'; ?></label>
					<input type="text" class="short wc_input_price" id="<?php echo esc_attr( $dom . '-amount' ); ?>" name="<?php echo esc_attr( $name . '[amount]' ); ?>" value="<?php echo esc_attr( wc_format_localized_price( $prefill ) ); ?>" disabled />
				</p>
				<?php printf( $row_open, 'cx-bazna__field' ); ?>
					<label for="<?php echo esc_attr( $dom . '-date' ); ?>"><?php echo esc_html__( 'Date', 'cx-sidrena' ); ?></label>
					<input type="text" class="short cx-bazna__date" id="<?php echo esc_attr( $dom . '-date' ); ?>" name="<?php echo esc_attr( $name . '[date]' ); ?>" value="<?php echo esc_attr( '' !== $own ? self::short_date( $own ) : '' ); ?>" placeholder="<?php echo esc_attr( self::short_date( (string) $rule['date'] ) ); ?>" autocomplete="off" disabled />
					<?php  ?>
					<span class="description"><?php echo esc_html( sprintf( __( 'Empty: the date by the rule (%s).', 'cx-sidrena' ), self::short_date( (string) $rule['date'] ) ) ); ?></span>
				</p>
				<?php printf( $row_open, 'cx-bazna__field' ); ?>
					<label for="<?php echo esc_attr( $dom . '-reason' ); ?>"><?php echo esc_html__( 'Reason', 'cx-sidrena' ); ?></label>
					<input type="text" class="short" id="<?php echo esc_attr( $dom . '-reason' ); ?>" name="<?php echo esc_attr( $name . '[reason]' ); ?>" value="" maxlength="200" disabled />
					<span class="description"><?php echo esc_html__( 'Optional. Kept in the price history.', 'cx-sidrena' ); ?></span>
				</p>
			</div>
		</div>
		<?php
	}

	public static function short_date( $date ) {
		$d = DateTime::createFromFormat( '!d.m.Y', rtrim( trim( (string) $date ), '.' ) );

		return $d ? $d->format( 'j.n.Y.' ) : trim( (string) $date );
	}

	public function render_cjm_controls( $product_id, $toggle_name, $suffix_name, $enabled, $suffix ) {
		?>
		<p class="form-field sidrena-cijena-cjm">
			<label for="<?php echo esc_attr( $toggle_name ); ?>"><?php echo esc_html__( 'CJM', 'cx-sidrena' ); ?></label>
			<?php
			CX_Sidrena_Admin::instance()->render_toggle(
				$toggle_name,
				$toggle_name,
				$enabled,
				__( 'Unit price', 'cx-sidrena' ),
				'sidrena-cijena-cjm-toggle'
			);
			?>
			<span class="sidrena-cijena-cjm-suffix" <?php echo $enabled ? '' : 'hidden'; ?>>
				<input type="text" name="<?php echo esc_attr( $suffix_name ); ?>" value="<?php echo esc_attr( $suffix ); ?>" placeholder="<?php echo esc_attr__( 'per kg/l', 'cx-sidrena' ); ?>" />
				<span class="description"><?php echo esc_html__( 'Appended to the prefix: Price per kg/l', 'cx-sidrena' ); ?></span>
			</span>
		</p>
		<?php
	}

	public function render_variation_fields( $loop, $variation_data, $variation ) {
		$meta   = CX_Sidrena_Product_Meta::instance();
		$id     = $variation->ID;
		$cjm_on = ( 'yes' === CX_Sidrena_Settings::instance()->get( 'enable_cjm' ) );
		$cjm    = $meta->is_cjm_enabled( $id );
		?>
		<div class="sidrena-cijena-variation-fields">
			<?php $this->render_bazna( (int) $id, (int) $loop ); ?>
			<?php if ( $cjm_on ) : ?>
				<p class="form-row form-row-full sidrena-cijena-cjm">
					<label><?php echo esc_html__( 'CJM', 'cx-sidrena' ); ?></label>
					<?php
					CX_Sidrena_Admin::instance()->render_toggle(
						'sidrena_cijena_cjm[' . (string) $loop . ']',
						'sidrena_cijena_cjm_' . (string) $loop,
						$cjm,
						__( 'Unit of measure', 'cx-sidrena' ),
						'sidrena-cijena-cjm-toggle'
					);
					?>
				</p>
				<p class="form-row form-row-full sidrena-cijena-cjm-suffix" <?php echo $cjm ? '' : 'hidden'; ?>>
					<label><?php echo esc_html__( 'Prefix CJM suffix', 'cx-sidrena' ); ?></label>
					<input type="text" class="short" name="sidrena_cijena_cjm_suffix[<?php echo esc_attr( (string) $loop ); ?>]" value="<?php echo esc_attr( $meta->get_cjm_suffix( $id ) ); ?>" placeholder="<?php echo esc_attr__( 'per kg/l', 'cx-sidrena' ); ?>" />
				</p>
			<?php endif; ?>
			<p class="form-row form-row-first">
				<label><?php echo esc_html__( 'Name of special form of sale', 'cx-sidrena' ); ?></label>
				<input type="text" class="short" name="sidrena_naziv_posebnog_oblika[<?php echo esc_attr( (string) $loop ); ?>]" value="<?php echo esc_attr( $meta->get_oblik( $id ) ); ?>" placeholder="akcija" />
			</p>
			<?php
			$this->render_neto( (int) $id, (int) $loop );
			$old = self::old_pair( (int) $id );
			$off = 'read-only' === $old ? ' disabled' : '';
			?>
			<?php if ( 'hidden' !== $old ) : ?>
			<p class="form-row form-row-first">
				<label><?php echo esc_html__( 'Unit of measure', 'cx-sidrena' ); ?></label>
				<input type="text" class="short" name="sidrena_jedinica_mjere[<?php echo esc_attr( (string) $loop ); ?>]" value="<?php echo esc_attr( $meta->get_jedinica( $id ) ); ?>" placeholder="kg"<?php echo $off; ?> />
			</p>
			<p class="form-row form-row-last">
				<label><?php echo esc_html__( 'Unit price', 'cx-sidrena' ) . ' (' . esc_html( get_woocommerce_currency_symbol() ) . ')'; ?></label>
				<input type="text" class="short wc_input_price" name="sidrena_cijena_jedinice_mjere[<?php echo esc_attr( (string) $loop ); ?>]" value="<?php echo esc_attr( wc_format_localized_price( $meta->get_jedinica_cijena( $id ) ) ); ?>"<?php echo $off; ?> />
			</p>
				<?php if ( '' !== $off ) : ?>
			<p class="form-row form-row-full description cx-neto-old"><?php echo esc_html__( 'Not used while Net quantity is filled in. Kept, and used again if you clear Net quantity.', 'cx-sidrena' ); ?></p>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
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
}
