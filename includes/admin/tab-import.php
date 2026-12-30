<?php

defined( 'ABSPATH' ) || exit;

$dates_saved  = class_exists( 'CX_Sidrena_Dates' ) && CX_Sidrena_Dates::dates_saved();
$settings_url = add_query_arg( array( 'page' => 'sidrena-cijena', 'tab' => 'settings' ), admin_url( 'admin.php' ) );
$template_url = wp_nonce_url( admin_url( 'admin-post.php?action=cx_sidrena_import_template' ), 'cx_sidrena_import_template' );
$uvoz_mode   = isset( $_GET['mode'] ) ? sanitize_key( wp_unslash( $_GET['mode'] ) ) : '';
$uvoz_choice = 'cjenik' === $uvoz_mode || ( isset( $_GET['uvoz'] ) && 'cjenik' === sanitize_key( wp_unslash( $_GET['uvoz'] ) ) ) ? 'cjenik' : 'bazne';
$uvoz_who = CX_Sidrena_Fill::clicked_by();
$uvoz_day = CX_Sidrena_Archive::legal_date( 'j.n.Y.' );
?>
<div class="cx-import cx-ui" id="cx-import" data-choice="<?php echo esc_attr( $uvoz_choice ); ?>" data-who="<?php echo esc_attr( $uvoz_who ); ?>" data-day="<?php echo esc_attr( CX_Sidrena_Archive::legal_date( 'Y-m-d' ) ); ?>">

	<?php ?>
	<p class="cx-import__crumb"><a href="<?php echo esc_url( 'cjenik' === $uvoz_choice ? CX_Sidrena_Admin::url( 'pricelist' ) : CX_Sidrena_Admin_Status::url() ); ?>">‹ <?php echo esc_html( 'cjenik' === $uvoz_choice ? __( 'Price list', 'cx-sidrena' ) : __( 'Status', 'cx-sidrena' ) ); ?></a></p>

	<section class="cx-ui__card cx-ui__intro">
		<h2><?php echo esc_html__( 'Import from a file', 'cx-sidrena' ); ?></h2>
		<?php ?>
		<p class="cx-ui__lead"><?php echo esc_html__( 'Choose a file, look at the changes and confirm. Only then are they written. Prices and stock in WooCommerce stay as they are.', 'cx-sidrena' ); ?></p>
		<div class="cx-ui__seg" role="radiogroup" aria-label="<?php echo esc_attr__( 'What the file holds', 'cx-sidrena' ); ?>">
			<label><input type="radio" name="cx-uvoz-choice" value="bazne" <?php checked( 'bazne', $uvoz_choice ); ?> /><span><?php echo esc_html__( 'Bazna cijene of products', 'cx-sidrena' ); ?></span></label>
			<label><input type="radio" name="cx-uvoz-choice" value="cjenik" <?php checked( 'cjenik', $uvoz_choice ); ?> /><span><?php echo esc_html__( 'Price list from a file', 'cx-sidrena' ); ?></span></label>
		</div>
		<p class="cx-ui__hint" data-hint="bazne"<?php echo 'bazne' === $uvoz_choice ? '' : ' hidden'; ?>><?php echo esc_html__( 'For products whose prices have changed since the day of the bazna cijena.', 'cx-sidrena' ); ?></p>
		<p class="cx-ui__hint" data-hint="cjenik"<?php echo 'cjenik' === $uvoz_choice ? '' : ' hidden'; ?>><?php echo esc_html__( 'The price list of a shop or other place of sale from your till, or the webshop\'s price list of services: goods and services, with their prices.', 'cx-sidrena' ); ?></p>
	</section>

	<div class="cx-ui__panel" data-panel="bazne"<?php echo 'bazne' === $uvoz_choice ? '' : ' hidden'; ?>>

	<ol class="cx-ui__steps" data-steps="bazne" aria-hidden="true">
		<li class="is-on" data-step-of="upload"><span class="n">1</span><span class="cx-ui__steplab"><?php echo esc_html__( 'File', 'cx-sidrena' ); ?></span></li>
		<li data-step-of="preview"><span class="n">2</span><span class="cx-ui__steplab"><?php echo esc_html__( 'Preview', 'cx-sidrena' ); ?></span></li>
		<li data-step-of="confirm"><span class="n">3</span><span class="cx-ui__steplab"><?php echo esc_html__( 'Confirm', 'cx-sidrena' ); ?></span></li>
	</ol>

	<section class="sidrena-cijena-card cx-import__step" data-step="upload">
		<div class="cx-import__head">
			<h2><?php echo esc_html__( 'Import bazna cijene', 'cx-sidrena' ); ?></h2>
			<p><?php echo esc_html__( 'For when the bazna cijene are not today\'s regular prices, or when you set them for a client. Nothing changes until you confirm. Prices and stock are never changed.', 'cx-sidrena' ); ?></p>
		</div>
		<?php if ( ! $dates_saved ) : ?>
			<p class="cx-status__line">
				<?php echo esc_html__( 'Dates are not saved yet. Rows without a date of their own (in the file or on the product) wait for them; the other rows can be imported now.', 'cx-sidrena' ); ?>
				<a href="<?php echo esc_url( $settings_url . '#cx-dates' ); ?>"><?php echo esc_html__( 'Open Settings', 'cx-sidrena' ); ?></a>
			</p>
		<?php endif; ?>
		<form class="cx-import__upload" id="cx-import-upload" enctype="multipart/form-data">
			<div class="cx-ui__drop">
				<label for="cx-import-file"><?php echo esc_html__( 'File (CSV)', 'cx-sidrena' ); ?></label><br />
				<input type="file" id="cx-import-file" name="file" accept=".csv,text/csv" />
			</div>
			<p>
				<button type="submit" class="button button-primary"><?php echo esc_html__( 'Upload', 'cx-sidrena' ); ?></button>
				<a class="button" href="<?php echo esc_url( $template_url ); ?>"><?php echo esc_html__( 'Download template', 'cx-sidrena' ); ?></a>
			</p>
			<p class="description"><?php echo esc_html__( 'Columns: SKU, Product name, Bazna cijena, Date, Lowest price in 30 days. An empty date keeps the product\'s own date; a product without one takes it from Dates in Settings, or the day it was added.', 'cx-sidrena' ); ?></p>
			<?php ?>
			<p class="description"><?php echo esc_html__( 'Optional columns: Brand, EAN and Barcode. Take them from the product, its packaging or your supplier. EAN has 8 or 13 digits; any other code goes in Barcode. An empty cell changes nothing, and a dash (-) removes what you imported before. An EAN (GTIN) or brand set on the product in WooCommerce comes first and is not changed here. A file may have only SKU and these columns; bazna cijene then stay as they are.', 'cx-sidrena' ); ?></p>
			<p class="cx-import__error notice notice-error inline" role="alert" hidden></p>
		</form>
		<?php
		if ( class_exists( 'CX_Sidrena_Sale_Rule' ) ) :
			?>
			<div class="cx-import__sale-rule">
				<?php if ( $dates_saved ) : ?>
					<p><?php echo esc_html__( 'Products on sale without a bazna cijena: download a file with a suggested bazna cijena for each, check it, correct it where needed, then upload it here.', 'cx-sidrena' ); ?></p>
					<p><a class="button" href="<?php echo esc_url( CX_Sidrena_Sale_Rule::url() ); ?>"><?php echo esc_html__( 'Download file for products on sale', 'cx-sidrena' ); ?></a></p>
					<?php ?>
					<p class="notice notice-warning inline cx-import__sale-rule-check"><?php echo esc_html__( 'The suggestion is worked out from today\'s sale and prices. The bazna cijena is the price the product had on its date (Rule column). If it was on sale that day, the bazna cijena is the price before that sale, as the Rule column says, not the sale price. Check this in your own records and correct the file before you upload it.', 'cx-sidrena' ); ?></p>
				<?php else : ?>
					<p class="description"><?php echo esc_html__( 'The file for products on sale without a bazna cijena can be downloaded once Dates are saved in Settings.', 'cx-sidrena' ); ?></p>
				<?php endif; ?>
			</div>
		<?php endif; ?>
	</section>

	<section class="sidrena-cijena-card cx-import__step" data-step="preview" hidden>
		<div class="cx-import__head">
			<h2 class="cx-import__preview-head" tabindex="-1"><?php echo esc_html__( 'Preview', 'cx-sidrena' ); ?></h2>
			<p class="cx-import__file"></p>
		</div>
		<?php ?>
		<p class="cx-ui__hint cx-import__shown-note" hidden></p>
		<div class="cx-status__tiles cx-import__counts" role="group" aria-label="<?php echo esc_attr__( 'Show rows', 'cx-sidrena' ); ?>">
			<?php
			$lists = array(
				'update'    => __( 'Will be updated', 'cx-sidrena' ),
				'not_found' => __( 'Not found', 'cx-sidrena' ),
				'unchanged' => __( 'Unchanged', 'cx-sidrena' ),
				'invalid'   => __( 'Invalid', 'cx-sidrena' ),
			);
			foreach ( $lists as $key => $label ) :
				?>
				<button type="button" class="cx-status__tile cx-import__count" aria-pressed="false" data-list="<?php echo esc_attr( $key ); ?>">
					<span class="cx-status__num">0</span>
					<span class="cx-status__desc"><?php echo esc_html( $label ); ?></span>
				</button>
			<?php endforeach; ?>
		</div>
		<p class="cx-status__line cx-import__nodate" hidden></p>
		<div class="cx-import__scroll"><table class="widefat striped cx-import__table"><thead></thead><tbody></tbody></table></div>
		<p class="cx-import__pages"></p>
	</section>

	<section class="sidrena-cijena-card cx-import__step" data-step="confirm" hidden>
		<?php ?>
		<p class="cx-import__consent"><span id="cx-import-consent-text"><?php echo esc_html( CX_Sidrena_Import::consent_text() ); ?></span>
			<?php
			echo esc_html( preg_replace( '/\.\.$/', '.', sprintf( __( 'Saved with the import: %1$s, %2$s.', 'cx-sidrena' ), $uvoz_who, $uvoz_day ) ) );
			?>
		</p>
		<?php ?>
		<p class="cx-import__same cx-ui__muted" hidden></p>
		<p class="cx-import__error notice notice-error inline" role="alert" hidden></p>
		<p class="cx-import__info notice notice-info inline" role="status" hidden></p>
		<p>
			<button type="button" class="button button-primary cx-import__go"></button>
			<button type="button" class="button cx-import__restart"><?php echo esc_html__( 'Choose another file', 'cx-sidrena' ); ?></button>
		</p>
	</section>

	<?php ?>
	<section class="sidrena-cijena-card cx-import__step" data-step="running" hidden>
		<div class="cx-import__head">
			<h2 class="cx-import__running-head" tabindex="-1"><?php echo esc_html__( 'Import in progress…', 'cx-sidrena' ); ?></h2>
			<p class="cx-import__running-who"></p>
		</div>
		<div class="cx-fill-progress cx-import__progress">
			<p><?php echo esc_html__( 'Importing…', 'cx-sidrena' ); ?> <span class="cx-fill-progress__count"></span></p>
			<progress max="1" value="0"></progress>
			<p class="description"><?php echo esc_html__( 'You may close this page. The work continues, and this bar shows it again when you come back.', 'cx-sidrena' ); ?></p>
		</div>
		<p class="cx-import__error notice notice-error inline" role="alert" hidden></p>
		<?php ?>
		<p class="cx-import__note notice notice-info inline" role="status" hidden></p>
		<p>
			<button type="button" class="button cx-import__resume" hidden><?php echo esc_html__( 'Continue', 'cx-sidrena' ); ?></button>
			<button type="button" class="button cx-import__stop"><?php echo esc_html__( 'Stop import', 'cx-sidrena' ); ?></button>
		</p>
	</section>

	<section class="sidrena-cijena-card cx-import__step" data-step="done" hidden>
		<div class="notice notice-success inline cx-import__result" tabindex="-1"><p></p></div>
		<?php ?>
		<div class="notice notice-warning inline cx-import__stopped" hidden><p></p></div>
		<?php ?>
		<div class="notice notice-warning inline cx-import__waited" hidden>
			<p><span class="cx-import__waited-text"></span>
				<a href="<?php echo esc_url( $settings_url . '#cx-dates' ); ?>"><?php echo esc_html__( 'Open Settings', 'cx-sidrena' ); ?></a></p>
		</div>
		<div class="cx-import__skipped" hidden>
			<p class="cx-import__skipped-head"></p>
			<ul></ul>
		</div>
		<p>
			<a class="button button-primary" href="<?php echo esc_url( CX_Sidrena_Admin_Status::url() ); ?>"><?php echo esc_html__( 'Open Status', 'cx-sidrena' ); ?></a>
			<button type="button" class="button cx-import__restart"><?php echo esc_html__( 'Import another file', 'cx-sidrena' ); ?></button>
		</p>
	</section>

	</div>

	<?php ?>
	<div class="cx-ui__panel cx-uvoz" data-panel="cjenik" id="cx-uvoz"<?php echo 'cjenik' === $uvoz_choice ? '' : ' hidden'; ?>></div>

	<?php ?>
	<section class="sidrena-cijena-card cx-import__history" id="cx-import-history">
		<div class="cx-import__head">
			<h2><?php echo esc_html__( 'History', 'cx-sidrena' ); ?></h2>
			<p><?php echo esc_html__( 'Every confirmed import is kept here: proof for an inspection.', 'cx-sidrena' ); ?></p>
		</div>
		<div class="cx-import__scroll"><table class="widefat striped cx-import__history-table">
			<thead><tr>
				<th scope="col"><?php echo esc_html__( 'Date', 'cx-sidrena' ); ?></th>
				<th scope="col"><?php echo esc_html__( 'What', 'cx-sidrena' ); ?></th>
				<th scope="col"><?php echo esc_html__( 'Imported by', 'cx-sidrena' ); ?></th>
				<th scope="col"><?php echo esc_html__( 'Imported', 'cx-sidrena' ); ?></th>
				<th scope="col"><?php echo esc_html__( 'File', 'cx-sidrena' ); ?></th>
				<th scope="col"><?php echo esc_html__( 'File fingerprint', 'cx-sidrena' ); ?></th>
			</tr></thead>
			<tbody class="cx-import__history-rows"></tbody>
		</table></div>
		<p class="cx-import__pages cx-import__history-pages"></p>
	</section>
</div>
