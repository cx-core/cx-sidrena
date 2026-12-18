<?php

defined( 'ABSPATH' ) || exit;

final class CX_Sidrena_Admin_Bulk {

	const ANCHOR = 'cx-outlets-import';

	public static function render_block() {
		echo '<div class="cx-pl__old" id="' . esc_attr( self::ANCHOR ) . '">';
		echo '<div class="cx-import cx-ui" id="cx-import">';
		echo '<section class="cx-ui__card cx-ui__intro"><h2>' . esc_html__( 'Import from a file', 'cx-sidrena' ) . '</h2>';
		echo '<p class="cx-ui__lead">' . esc_html__( 'A price list from a CSV or XML file, e.g. the till\'s export. It changes the rows that exist, adds new ones and leaves the rest as they are. It is written straight away, without a preview.', 'cx-sidrena' ) . '</p></section>';
		echo '<div class="cx-ui__panel cx-uvoz" id="cx-bulk"></div>';
		echo '<form id="cx-bulk-template" method="post" action="' . esc_url( CX_Sidrena_Admin::url( 'pricelist' ) ) . '" hidden>';
		self::export_fields( 'export_template' );
		echo '</form>';
		echo '</div>';
		echo '<h3 class="cx-pl__h">' . esc_html__( 'Export', 'cx-sidrena' ) . '</h3><div class="cx-rows">';
		self::download_rows( false, CX_Sidrena_Admin::url( 'pricelist' ) );
		echo '</div></div>';
	}

	public static function download_rows( $with_woo, $action ) {
		$rows = array(
			array( 'export_cjenik', __( 'Price list for editing', 'cx-sidrena' ), __( 'The public price list\'s columns with ID, type and the bazna cijena date, for editing and importing back. The legal price list is the public address, not this file.', 'cx-sidrena' ) ),
			array( 'export_missing', __( 'Products without bazna cijena', 'cx-sidrena' ), __( 'Name, SKU, regular and sale price, with an empty column for the bazna cijena.', 'cx-sidrena' ) ),
		);
		foreach ( $rows as $row ) {
			printf( '<form class="cx-row cx-row--dl" method="post" action="%1$s"><span class="cx-row__lab"><b>%2$s</b><span class="cx-row__desc">%3$s</span></span><span class="cx-row__ctl">', esc_url( $action ), esc_html( $row[1] ), esc_html( $row[2] ) );
			self::export_fields( $row[0] );
			foreach ( array( 'csv' => 'CSV', 'xml' => 'XML' ) as $format => $label ) {
				$aria = sprintf( __( '%1$s, %2$s', 'cx-sidrena' ), $row[1], $label );
				printf( '<button type="submit" class="cx-btn cx-btn--ghost" name="sidrena_cijena_export_format" value="%1$s" aria-label="%2$s">%3$s <span aria-hidden="true">↓</span></button>', esc_attr( $format ), esc_attr( $aria ), esc_html( $label ) );
			}
			echo '</span></form>';
		}
		if ( ! $with_woo ) {
			printf( '<form class="cx-row-form" method="post" action="%s">', esc_url( $action ) );
			self::export_fields( 'export_template' );
			printf(
				'<button type="submit" class="cx-row cx-row--btn"><span class="cx-row__lab"><b>%1$s</b><span class="cx-row__desc">%2$s</span></span><span class="cx-set__chev" aria-hidden="true">↓</span></button></form>',
				esc_html__( 'Import template', 'cx-sidrena' ),
				esc_html__( 'A CSV with the header, one sample product and one sample service (type, date, place of sale).', 'cx-sidrena' )
			);
		}
	}

	private static function export_fields( $what ) {
		printf( '<input type="hidden" name="sidrena_cijena_action" value="%s" />', esc_attr( $what ) );
		printf( '<input type="hidden" name="sidrena_cijena_export_nonce" value="%s" />', esc_attr( wp_create_nonce( 'sidrena_cijena_export' ) ) );
	}

	public static function enqueue() {
		wp_enqueue_style( 'cx-sidrena-admin-import', CX_SIDRENA_URL . 'assets/css/admin-import.css', array( 'sidrena-cijena-admin' ), CX_SIDRENA_VERSION );
		wp_enqueue_script( 'cx-sidrena-admin-bulk', CX_SIDRENA_URL . 'assets/js/admin-bulk.js', array(), CX_SIDRENA_VERSION, true );
		wp_localize_script( 'cx-sidrena-admin-bulk', 'cxBulk', self::script_data() );
	}

	private static function script_data() {
		$places = array();
		foreach ( CX_Sidrena_Poslovnice::instance()->all() as $place ) {
			$name     = '' !== (string) $place['naziv'] ? (string) $place['naziv'] : (string) $place['oznaka'];
			$places[] = array(
				'oznaka' => (string) $place['oznaka'],
				'name'   => $name,
				'label'  => sprintf( __( '%1$s (%2$s)', 'cx-sidrena' ), $name, $place['oznaka'] ),
			);
		}

		return array(
			'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
			'nonce'    => wp_create_nonce( 'sidrena_cijena_import' ),
			'places'   => $places,
			'itemsUrl' => CX_Sidrena_Admin::url( 'pricelist', array( 'section' => 'items' ) ),
			'fields'   => self::fields(),
			't'        => self::texts(),
		);
	}

	private static function fields() {
		return array(
			array( 'sku', __( 'SKU', 'cx-sidrena' ) ),
			array( 'id', __( 'ID', 'cx-sidrena' ) ),
			array( 'name', __( 'Name', 'cx-sidrena' ) ),
			array( 'url', __( 'URL', 'cx-sidrena' ) ),
			array( 'regular', __( 'Regular price', 'cx-sidrena' ) ),
			array( 'sale', __( 'Sale price', 'cx-sidrena' ) ),
			array( 'sidrena', __( 'Bazna cijena', 'cx-sidrena' ) ),
			array( 'datum', __( 'Bazna cijena date', 'cx-sidrena' ) ),
			array( 'vrsta', __( 'Type', 'cx-sidrena' ) ),
			array( 'poslovnica', __( 'Place of sale', 'cx-sidrena' ) ),
			array( 'jedinica', __( 'Unit of measure', 'cx-sidrena' ) ),
			array( 'jedinica_cijena', __( 'Price per unit', 'cx-sidrena' ) ),
			array( 'marka', __( 'Brand', 'cx-sidrena' ) ),
			array( 'barkod', __( 'Barcode', 'cx-sidrena' ) ),
			array( 'oblik', __( 'Special form', 'cx-sidrena' ) ),
			array( 'cjm', __( 'CJM', 'cx-sidrena' ) ),
			array( 'cjm_suffix', __( 'CJM suffix', 'cx-sidrena' ) ),
			array( 'dostupnost', __( 'Availability', 'cx-sidrena' ) ),
		);
	}

	private static function texts() {
		return array(
			'error'       => __( 'An error occurred. Please try again.', 'cx-sidrena' ),
			'noFile'      => __( 'Upload a CSV or XML file.', 'cx-sidrena' ),
			'into'        => __( 'Import into', 'cx-sidrena' ),
			'choose'      => __( 'Choose…', 'cx-sidrena' ),
			'shop'        => __( 'Webshop', 'cx-sidrena' ),
			'noTarget'    => __( 'Choose the price list to import into.', 'cx-sidrena' ),
			'stepFile'    => __( 'File', 'cx-sidrena' ),
			'stepColumns' => __( 'Columns', 'cx-sidrena' ),
			'stepImport'  => __( 'Import', 'cx-sidrena' ),
			'selectFile'  => __( 'Choose a CSV or XML file', 'cx-sidrena' ),
			'orDrop'      => __( 'or drag a file here', 'cx-sidrena' ),
			'upload'      => __( 'Upload', 'cx-sidrena' ),
			'template'    => __( 'Download template', 'cx-sidrena' ),
			'reading'     => __( 'Reading file…', 'cx-sidrena' ),
			'fileRows'    => __( '%1$s · rows: %2$d', 'cx-sidrena' ),
			'another'     => __( 'Choose another file', 'cx-sidrena' ),
			'which'       => __( 'Which column is which?', 'cx-sidrena' ),
			'picked'      => __( 'We picked them from the column names. Check them, then go on.', 'cx-sidrena' ),
			'notPicked'   => __( 'We couldn\'t tell the columns from their names. Choose each one; the First row column shows what it holds.', 'cx-sidrena' ),
			'colField'    => __( 'In the price list', 'cx-sidrena' ),
			'colFile'     => __( 'Column in the file', 'cx-sidrena' ),
			'colFirst'    => __( 'First row', 'cx-sidrena' ),
			'none'        => __( '— not imported —', 'cx-sidrena' ),
			'matching'    => __( 'An existing row is found by its SKU, or by its ID when there is no SKU. A new row needs a name, a regular price and a bazna cijena. An empty field does not delete what is saved.', 'cx-sidrena' ),
			'go'          => __( 'Import now', 'cx-sidrena' ),
			'goWebshop'   => __( 'Import into the webshop\'s price list', 'cx-sidrena' ),
			'goPlace'     => __( 'Import into the price list of %s', 'cx-sidrena' ),
			'back'        => __( 'Back', 'cx-sidrena' ),
			'importing'   => __( 'Importing…', 'cx-sidrena' ),
			'rowsOf'      => __( '%1$d of %2$d rows', 'cx-sidrena' ),
			'keepOpen'    => __( 'Keep this page open while the import runs. Nothing is written until it ends.', 'cx-sidrena' ),
			'importDone'  => __( 'Import complete.', 'cx-sidrena' ),
			'updated'     => __( 'updated', 'cx-sidrena' ),
			'skipped'     => __( 'skipped', 'cx-sidrena' ),
			'missing'     => __( 'SKU not found', 'cx-sidrena' ),
			'created'     => __( 'added', 'cx-sidrena' ),
			'unpub'       => __( 'Services imported but not in the price list yet, because the file has no date or bazna cijena for them: %d. Today\'s price would be wrong for a service you already offer. Fill in what is missing under Products; a service goes into the price list when you save.', 'cx-sidrena' ),
			'special'     => __( 'not imported: the retail price is a special form of sale, and the file has no name of that form (column naziv_posebnog_oblika), so it is not known which price it is. Import the price list downloaded from this page.', 'cx-sidrena' ),
			'other'       => __( 'not imported: these rows belong to another price list (another place of sale or the webshop) and were left as they were. To change them, import the file into that place.', 'cx-sidrena' ),
			'unclear'     => __( 'not imported: a price in the row cannot be read for sure (1.234 can be one thousand two hundred and thirty-four or one point two three four). Nothing in these rows was changed. Write the price with its decimals, e.g. 1234,00 or 1,23, and import the file again.', 'cx-sidrena' ),
			'unclearRow'  => __( 'Row %d', 'cx-sidrena' ),
			'unclearItem' => __( 'Item %d', 'cx-sidrena' ),
			'published'   => __( 'The price list is published within a few minutes.', 'cx-sidrena' ),
			'again'       => __( 'Import another file', 'cx-sidrena' ),
			'openItems'   => __( 'Open Products', 'cx-sidrena' ),
		);
	}
}
