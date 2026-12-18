<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Admin_Pricelist {

	const PAGE = 50;

	const NAME_ACTION = 'cx_sidrena_outlet_name';

	const CARD_ACTION = 'cx_sidrena_pricelist_card';

	public static function register() {
		CX_Sidrena_Admin::register_screen( 'pricelist', 'items', array( __CLASS__, 'render_items' ) );
		CX_Sidrena_Admin::register_screen( 'pricelist', 'outlet', array( __CLASS__, 'render_outlet' ) );
		CX_Sidrena_Admin::register_screen( 'pricelist', '', array( __CLASS__, 'render_card' ) );
		add_action( 'wp_ajax_' . self::NAME_ACTION, array( __CLASS__, 'ajax_file_name' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_card' ) );
		$here = isset( $_GET['page'], $_GET['tab'] ) && 'sidrena-cijena' === $_GET['page'] && 'pricelist' === $_GET['tab'];
		if ( $here ) {
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ), 21 );
		}
	}

	public static function enqueue() {
		if ( false === CX_Sidrena_Plugin::current_user_can_manage() ) {
			return;
		}
		wp_enqueue_style( 'cx-sidrena-admin-setup', CX_SIDRENA_URL . 'assets/css/admin-setup.css', array( 'cx-sidrena-admin-ui' ), CX_SIDRENA_VERSION );
		wp_enqueue_style( 'cx-sidrena-admin-pricelist', CX_SIDRENA_URL . 'assets/css/admin-pricelist.css', array( 'cx-sidrena-admin-setup' ), CX_SIDRENA_VERSION );
		wp_enqueue_script( 'cx-sidrena-admin-pricelist', CX_SIDRENA_URL . 'assets/js/admin-pricelist.js', array( 'cx-sidrena-admin-ui' ), CX_SIDRENA_VERSION, true );
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
		if ( in_array( $section, array( 'items', 'outlet' ), true ) ) {
			wp_add_inline_script( 'cx-sidrena-admin-pricelist', 'window.cxPricelist = ' . wp_json_encode( 'outlet' === $section ? self::outlet_texts() : self::items_texts(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';', 'before' );
		}
	}

	public static function places() {
		$out = array( '' => __( 'Webshop', 'cx-sidrena' ) );
		if ( ! CX_Sidrena_Settings::instance()->is_multi_poslovnica() ) {
			return $out;
		}
		foreach ( CX_Sidrena_Poslovnice::instance()->all() as $place ) {
			$code         = (string) $place['oznaka'];
			$out[ $code ] = '' !== (string) $place['naziv'] ? (string) $place['naziv'] : $code;
		}

		return $out;
	}

	public static function asked_place() {
		$asked = isset( $_GET['outlet'] ) ? (string) wp_unslash( $_GET['outlet'] ) : '';
		foreach ( array_keys( self::places() ) as $code ) {
			if ( '' !== $code && CX_Sidrena_Poslovnice::code_key( $code ) === CX_Sidrena_Poslovnice::code_key( $asked ) ) {
				return (string) $code;
			}
		}

		return '';
	}

	public static function import_url( $place ) {
		$code = '' !== $place ? $place : 'webshop';

		return CX_Sidrena_Admin::url( 'import', array( 'mode' => 'cjenik', 'outlet' => $code, 'uvoz' => 'cjenik', 'za' => $code ) );
	}

	public static function render_items( $section = '' ) {
		unset( $section );
		$with_woo = CX_Sidrena_Plugin::woocommerce_active();
		$places   = self::places();
		$place    = self::asked_place();
		$sha      = CX_Sidrena_Catalog::instance()->stored_sha();

		echo '<div class="cx-pl" id="cx-pl-items">';
		printf( '<p class="cx-pl__crumb"><a href="%1$s">‹ %2$s</a></p>', esc_url( CX_Sidrena_Admin::url( 'pricelist' ) ), esc_html__( 'Price list', 'cx-sidrena' ) );
		echo '<div class="cx-card cx-pl__card">';
		echo '<h2 class="cx-pl__title">' . esc_html( $with_woo ? __( 'Additional items', 'cx-sidrena' ) : __( 'Products', 'cx-sidrena' ) ) . '</h2>';
		echo '<p class="cx-pl__lead">' . esc_html( $with_woo ? __( 'Services and products that are not in WooCommerce, e.g. delivery or made to order. They go into the legal price list of the place you choose.', 'cx-sidrena' ) : __( 'Each row is an item of the public price list (file and page).', 'cx-sidrena' ) ) . '</p>';

		printf( '<form method="post" action="%1$s" class="cx-pl__form" id="cx-pl-form" data-cx-form novalidate>', esc_url( CX_Sidrena_Admin::url( 'pricelist', array( 'section' => 'items' ) ) ) );
		wp_nonce_field( 'sidrena_cijena_save_catalog', 'sidrena_cijena_catalog_nonce' );
		echo '<input type="hidden" name="sidrena_cijena_action" value="save_catalog" />';
		echo '<input type="hidden" name="cx_screen" value="items" />';
		printf( '<input type="hidden" name="cx_outlet" id="cx-pl-outlet" value="%s" />', esc_attr( $place ) );
		printf( '<input type="hidden" name="sidrena_cijena_catalog_sha" value="%s" />', esc_attr( $sha ) );
		foreach ( array( 'sidrena_cijena_catalog_json', 'sidrena_cijena_upit_json', 'sidrena_cijena_catalog_loaded', 'sidrena_cijena_catalog_cleared', 'sidrena_cijena_upit_cleared' ) as $name ) {
			printf( '<input type="hidden" name="%1$s" id="cx-pl-%2$s" value="" />', esc_attr( $name ), esc_attr( str_replace( array( 'sidrena_cijena_', '_' ), array( '', '-' ), $name ) ) );
		}

		if ( count( $places ) > 1 ) {
			echo '<div class="cx-pl__bar"><span class="cx-pl__barlab" id="cx-pl-seg-label">' . esc_html__( 'Price list', 'cx-sidrena' ) . '</span>';
			echo '<div class="cx-seg cx-pl__seg" role="tablist" aria-labelledby="cx-pl-seg-label">';
			foreach ( $places as $code => $name ) {
				printf(
					'<button type="button" class="cx-seg__item%1$s" role="tab" aria-selected="%2$s" data-cx-place="%3$s">%4$s <span class="cx-pl__n" data-cx-count="%3$s"></span></button>',
					$code === $place ? ' is-on' : '',
					$code === $place ? 'true' : 'false',
					esc_attr( $code ),
					CX_Sidrena_Feed_Files::instance()->text_html( $name, true )
				);
			}
			echo '</div>';
			if ( $with_woo ) {
				printf( '<a class="cx-pl__import" id="cx-pl-import" href="%1$s">%2$s</a>', esc_url( self::import_url( $place ) ), esc_html_x( 'Import from a file', 'button', 'cx-sidrena' ) );
			}
			echo '</div>';
		} elseif ( $with_woo ) {
			printf( '<div class="cx-pl__bar"><span class="cx-pl__sp"></span><a class="cx-pl__import" href="%1$s">%2$s</a></div>', esc_url( self::import_url( '' ) ), esc_html_x( 'Import from a file', 'button', 'cx-sidrena' ) );
		}

		echo '<div class="cx-wz__msg is-bad cx-pl__off" id="cx-pl-load-error" role="alert" hidden></div>';

		echo '<div class="cx-pl__find"><input type="search" class="cx-in" id="cx-pl-search" placeholder="' . esc_attr__( 'Search for an item…', 'cx-sidrena' ) . '" aria-label="' . esc_attr__( 'Search for an item', 'cx-sidrena' ) . '" hidden /></div>';
		echo '<div class="tscroll cx-pl__scroll"><table class="cx-pl__t" id="cx-pl-items-table"><thead><tr>';
		foreach ( array( __( 'Name', 'cx-sidrena' ), __( 'Kind', 'cx-sidrena' ), __( 'Price (€)', 'cx-sidrena' ), __( 'Sale (€)', 'cx-sidrena' ), __( 'Bazna (€)', 'cx-sidrena' ), __( 'Date of bazna', 'cx-sidrena' ) ) as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '<th scope="col"><span class="screen-reader-text">' . esc_html_x( 'More', 'row button', 'cx-sidrena' ) . '</span></th>';
		echo '<th scope="col"><span class="screen-reader-text">' . esc_html__( 'Delete', 'cx-sidrena' ) . '</span></th></tr></thead><tbody></tbody></table></div>';
		echo '<p class="cx-pl__more"><button type="button" class="cx-btn cx-btn--ghost" id="cx-pl-more" hidden></button></p>';
		echo '<p><button type="button" class="cx-btn" id="cx-pl-add">＋ ' . esc_html( $with_woo ? __( 'Add item', 'cx-sidrena' ) : __( 'Add product', 'cx-sidrena' ) ) . '</button></p>';

		echo '<h3 class="cx-pl__h">' . esc_html__( 'Services with price by agreement', 'cx-sidrena' ) . '</h3>';
		echo '<p class="cx-pl__sub">' . esc_html__( 'For services whose price is set case by case. They are shown only on the price list page, under the price list; the price list file does not have them. A service with a known price goes in the table above.', 'cx-sidrena' ) . '</p>';
		echo '<div class="tscroll cx-pl__scroll"><table class="cx-pl__t" id="cx-pl-upit-table"><thead><tr><th scope="col">' . esc_html__( 'Name', 'cx-sidrena' ) . '</th><th scope="col">' . esc_html__( 'How the price is set', 'cx-sidrena' ) . '</th><th scope="col"><span class="screen-reader-text">' . esc_html__( 'Delete', 'cx-sidrena' ) . '</span></th></tr></thead><tbody></tbody></table></div>';
		echo '<p><button type="button" class="cx-btn" id="cx-pl-upit-add">＋ ' . esc_html__( 'Add a service by agreement', 'cx-sidrena' ) . '</button></p>';

		echo '<div class="cx-savebar" hidden><span class="cx-savebar__text">' . esc_html__( 'You have unsaved changes.', 'cx-sidrena' ) . '</span>';
		echo '<button type="button" class="cx-btn" data-cx-discard>' . esc_html__( 'Discard', 'cx-sidrena' ) . '</button>';
		echo '<button type="submit" class="cx-btn cx-btn--pri" id="cx-pl-save">' . esc_html__( 'Save items', 'cx-sidrena' ) . '</button></div>';
		echo '</form></div></div>';

		self::rows_script();
	}

	private static function asked_outlet( $rows ) {
		$asked = isset( $_GET['outlet'] ) ? (string) wp_unslash( $_GET['outlet'] ) : '';
		foreach ( $rows as $i => $row ) {
			if ( '' !== $asked && (string) $row['oznaka'] === $asked ) {
				return array( 'kind' => 'place', 'at' => $i );
			}
		}
		if ( 'new' === strtolower( $asked ) || 'webshop' === strtolower( $asked ) ) {
			return array( 'kind' => strtolower( $asked ), 'at' => -1 );
		}
		foreach ( $rows as $i => $row ) {
			if ( '' !== $asked && CX_Sidrena_Poslovnice::code_key( $row['oznaka'] ) === CX_Sidrena_Poslovnice::code_key( $asked ) ) {
				return array( 'kind' => 'place', 'at' => $i );
			}
		}

		return array( 'kind' => 'webshop', 'at' => -1 );
	}

	private static function next_code( $rows ) {
		$opts  = CX_Sidrena_Settings::instance();
		$taken = array( CX_Sidrena_Poslovnice::code_key( $opts->normalize_oznaka( (string) $opts->get( 'file_oznaka', '001' ) ) ?: '001' ) => true );
		foreach ( $rows as $row ) {
			$taken[ CX_Sidrena_Poslovnice::code_key( $row['oznaka'] ) ] = true;
		}
		foreach ( array_keys( CX_Sidrena_Poslovnice::instance()->published_oznake() ) as $code ) {
			$taken[ CX_Sidrena_Poslovnice::code_key( $code ) ] = true;
		}
		$next = 2;
		while ( isset( $taken[ str_pad( (string) $next, 3, '0', STR_PAD_LEFT ) ] ) ) {
			++$next;
		}

		return str_pad( (string) $next, 3, '0', STR_PAD_LEFT );
	}

	private static function names_by_place( $rows ) {
		$known = array();
		foreach ( $rows as $row ) {
			$known[ CX_Sidrena_Poslovnice::code_key( $row['oznaka'] ) ] = true;
		}
		$out  = array();
		$take = static function ( $code, $name ) use ( &$out, $known ) {
			$key           = CX_Sidrena_Poslovnice::code_key( $code );
			$key           = isset( $known[ $key ] ) ? $key : '';
			$out[ $key ][] = (string) $name;
		};
		foreach ( CX_Sidrena_Catalog::instance()->place_names() as $one ) {
			$take( $one[0], $one[1] );
		}
		$upit = CX_Sidrena_Upit::instance();
		foreach ( $upit->all() as $one ) {
			$take( $upit->row_poslovnica( $one ), isset( $one['naziv'] ) ? $one['naziv'] : '' );
		}

		return $out;
	}

	public static function render_outlet( $section = '' ) {
		unset( $section );
		$with_woo = CX_Sidrena_Plugin::woocommerce_active();
		$shop     = CX_Sidrena_Settings::instance();
		$places   = CX_Sidrena_Poslovnice::instance();
		CX_Sidrena_Archive::no_db_cache();
		$rows   = $places->form_rows();
		$asked  = self::asked_outlet( $rows );
		$kind   = $asked['kind'];
		$place  = 'place' === $kind ? $rows[ $asked['at'] ] : null;
		$loaded = array();
		foreach ( $rows as $i => $row ) {
			$rows[ $i ]['vlastiti'] = $places->has_offer( array_merge( $row, array( 'dodjela' => 'odabrani', 'products' => array() ) ) );
			if ( '' !== $row['id'] ) {
				$loaded[] = $row['id'];
			}
		}
		$imported = null;
		if ( null !== $place && $with_woo && class_exists( 'CX_Sidrena_Bulk_Import' ) ) {
			$targets = CX_Sidrena_Admin::targets_for_screen( CX_Sidrena_Bulk_Import::instance()->targets() );
			foreach ( isset( $targets['places'] ) && is_array( $targets['places'] ) ? $targets['places'] : array() as $target ) {
				if ( isset( $target['oznaka'] ) && (string) $target['oznaka'] === (string) $place['oznaka'] && isset( $target['imported'] ) ) {
					$imported = $target['imported'];
				}
			}
		}
		$web_code = $shop->normalize_oznaka( (string) $shop->get( 'file_oznaka', '001' ) ) ?: '001';
		$next     = self::next_code( $rows );
		if ( 'webshop' === $kind ) {
			$pohrana = (int) CX_Sidrena_Archive::instance()->next_pohrana( $web_code );
			$values  = array( 'oblik' => (string) $shop->get( 'file_oblik', 'webshop' ), 'oznaka' => (string) $shop->get( 'file_oznaka', '001' ) );
		} elseif ( null !== $place ) {
			$pohrana = (int) CX_Sidrena_Archive::instance()->next_pohrana( $place['oznaka'], $place );
			$values  = $place;
		} else {
			$pohrana = 1;
			$values  = array( 'naziv' => '', 'oblik' => '', 'adresa' => '', 'oznaka' => '', 'dodjela' => 'svi', 'products' => array() );
		}
		$names  = null === $place && 'webshop' !== $kind ? array() : self::names_by_place( $rows );
		$key    = null !== $place ? CX_Sidrena_Poslovnice::code_key( $place['oznaka'] ) : '';
		$own    = isset( $names[ $key ] ) ? $names[ $key ] : array();
		$locked = null !== $place && ! empty( $place['objavljeno'] );
		$code   = 'webshop' === $kind ? 'webshop' : ( null !== $place ? (string) $place['oznaka'] : 'new' );
		$title  = 'webshop' === $kind ? __( 'Webshop', 'cx-sidrena' ) : ( null !== $place ? ( '' !== (string) $place['naziv'] ? (string) $place['naziv'] : (string) $place['oznaka'] ) : __( 'New place of sale', 'cx-sidrena' ) );
		$mode   = 'svi' === ( $values['dodjela'] ?? 'svi' ) ? 'svi' : ( ! empty( $values['products'] ) || ! $with_woo ? 'odabrani' : 'datoteka' );

		$page = array(
			'places'   => $rows,
			'at'       => $asked['at'],
			'kind'     => $kind,
			'web'      => $web_code,
			'next'     => $next,
			'archive'  => array_map( 'strval', array_keys( $places->published_oznake() ) ),
			'own'      => count( $own ),
			'labels'   => $with_woo ? $places->product_labels() : (object) array(),
			'choices'  => $with_woo ? array() : CX_Sidrena_Catalog::instance()->choices(),
		);
		$json = wp_json_encode( $page, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );

		echo '<div class="cx-pl cx-pl--outlet" id="cx-pl-outlet">';
		printf( '<p class="cx-pl__crumb"><a href="%1$s">‹ %2$s</a></p>', esc_url( CX_Sidrena_Admin::url( 'pricelist' ) ), esc_html__( 'Price list', 'cx-sidrena' ) );
		printf( '<form method="post" action="%1$s" class="cx-pl__form" id="cx-pl-oform" data-cx-form>', esc_url( CX_Sidrena_Admin::url( 'pricelist', array( 'section' => 'outlet', 'outlet' => $code ) ) ) );
		wp_nonce_field( 'sidrena_cijena_save_poslovnice', 'sidrena_cijena_poslovnice_nonce' );
		echo '<input type="hidden" name="sidrena_cijena_action" value="save_poslovnice" />';
		echo '<input type="hidden" name="cx_screen" value="outlet" />';
		printf( '<input type="hidden" name="cx_outlet" value="%s" />', esc_attr( $code ) );
		echo '<input type="hidden" name="sidrena_cijena_poslovnice_json" id="cx-pl-o-json" value="" />';
		printf( '<input type="hidden" name="sidrena_cijena_poslovnice_loaded" value="%s" />', esc_attr( (string) wp_json_encode( $loaded ) ) );
		echo '<input type="hidden" name="sidrena_cijena_poslovnice_ok" id="cx-pl-o-ok" value="" />';
		echo '<input type="hidden" name="sidrena_cijena_poslovnice_cleared" id="cx-pl-o-cleared" value="" />';

		echo '<div class="cx-card cx-pl__card cx-pl__ocard">';
		echo '<h2 class="cx-pl__title">' . CX_Sidrena_Feed_Files::instance()->text_html( $title, true ) . '</h2>';
		echo '<p class="cx-pl__lead">' . esc_html(
			'webshop' === $kind
				? __( 'The webshop\'s price list is at the permanent address /sidrena-cijena.xml. It has all published products and the additional items that are not assigned to another place of sale.', 'cx-sidrena' )
				: __( 'The Pravilnik requires a price list for each place of sale, unless the price list is the same at every place. Each place has its own public price list at a permanent address and its own archive.', 'cx-sidrena' )
		) . '</p>';
		echo '<div class="cx-wz__msg is-bad cx-pl__off" id="cx-pl-o-unread" role="alert" hidden>' . wp_kses(
			sprintf(
				esc_html__( 'The places of sale did not load, so they cannot be edited or saved here right now. Your saved places and their price lists have not changed. Refresh the page. If this message comes back, %1$stell us%2$s.', 'cx-sidrena' ),
				'<a href="' . esc_url( CX_Sidrena_Admin_Status::report_links()['bug']['url'] ) . '" target="_blank" rel="noopener noreferrer">',
				'</a>'
			),
			array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) )
		) . '</div>';

		echo '<div class="cx-pl__fgrid">';
		if ( 'webshop' !== $kind ) {
			self::field( 'naziv', __( 'Name', 'cx-sidrena' ), (string) $values['naziv'], __( 'Customers see it on this place\'s price list page and in the archive. Not included in the file name.', 'cx-sidrena' ), '' );
		}
		self::field( 'oblik', __( 'Type of the place of sale', 'cx-sidrena' ), (string) $values['oblik'], 'webshop' === $kind ? __( 'Goes into the file name exactly as written, e.g. webshop.', 'cx-sidrena' ) : __( 'Goes into the file name exactly as written, e.g. prodavaonica.', 'cx-sidrena' ), 'webshop' === $kind ? 'sidrena_cijena_file_oblik' : '' );
		if ( 'webshop' !== $kind ) {
			self::field( 'adresa', __( 'Address of the place of sale', 'cx-sidrena' ), (string) $values['adresa'], __( 'Street, number and town, e.g. Ilica 150 Zagreb. Goes into the file name.', 'cx-sidrena' ), '' );
		}
		self::field(
			'oznaka',
			__( 'Label of the place of sale', 'cx-sidrena' ),
			(string) $values['oznaka'],
			$locked ? __( 'This place has already published a price list, so its label no longer changes: the address of its price list must stay the same.', 'cx-sidrena' ) : ( 'webshop' === $kind
				? __( 'Letters without diacritics, digits and hyphens. Goes into the file name. Empty: 001.', 'cx-sidrena' )
				: __( 'Letters without diacritics, digits and hyphens. Goes into the file name and the price list\'s address. Empty: the next free number.', 'cx-sidrena' ) ),
			'webshop' === $kind ? 'sidrena_cijena_file_oznaka' : '',
			$locked,
			'new' === $kind ? $next : ''
		);
		printf(
			'<div class="cx-wz__field"><label class="cx-wz__label" for="cx-pl-o-pohrana">%1$s</label><input class="cx-in cx-pl__num" type="number" id="cx-pl-o-pohrana"%2$s min="%3$d" step="1" value="%3$d" /><div class="cx-wz__hint">%4$s</div></div>',
			esc_html__( 'Next storage number', 'cx-sidrena' ),
			'webshop' === $kind ? ' name="sidrena_cijena_file_pohrana"' : '',
			(int) max( 1, $pohrana ),
			esc_html__( 'Goes up by one with each new price list file. You can raise it, but not lower it.', 'cx-sidrena' )
		);
		echo '</div>';
		$draft = 'webshop' === $kind ? null : array_merge( $values, array( 'oznaka' => '' !== (string) $values['oznaka'] ? $values['oznaka'] : $next ) );
		echo '<div class="cx-wz__file"><div class="cx-wz__file-label">' . esc_html__( 'This is what the next price list file of goods will be called', 'cx-sidrena' ) . '</div>';
		echo '<div class="cx-wz__file-name" id="cx-pl-o-fname" aria-live="polite">' . esc_html( CX_Sidrena_Archive::instance()->legal_filename( '', 0, max( 1, $pohrana ), $draft ) ) . '</div></div>';

		if ( 'webshop' !== $kind ) {
			self::choices( $mode, $with_woo, null !== $place ? (string) $place['oznaka'] : '', $imported, count( $own ) );
		}
		if ( 'new' !== $kind ) {
			self::own_items( $own, 'webshop' === $kind ? 'webshop' : (string) $place['oznaka'] );
		}
		if ( null !== $place ) {
			printf(
				'<p class="cx-pl__remove"><button type="button" class="cx-pl__danger" id="cx-pl-o-remove">%1$s</button> <span class="cx-pl__faint">· %2$s</span></p>',
				esc_html__( 'Remove place of sale', 'cx-sidrena' ),
				esc_html__( 'its additional items are deleted too; the archive of its price lists stays', 'cx-sidrena' )
			);
		}
		echo '</div>';

		echo '<div id="cx-pl-o-errs"></div>';
		$new = 'new' === $kind;
		echo '<div class="cx-savebar"' . ( $new ? '' : ' hidden' ) . '><span class="cx-savebar__text">' . esc_html( $new ? __( 'The new place is not saved yet.', 'cx-sidrena' ) : __( 'You have unsaved changes.', 'cx-sidrena' ) ) . '</span>';
		if ( $new ) {
			printf( '<a class="cx-btn" href="%1$s">%2$s</a>', esc_url( CX_Sidrena_Admin::url( 'pricelist' ) ), esc_html__( 'Cancel', 'cx-sidrena' ) );
		} else {
			echo '<button type="button" class="cx-btn" data-cx-discard>' . esc_html__( 'Discard', 'cx-sidrena' ) . '</button>';
		}
		echo '<button type="submit" class="cx-btn cx-btn--pri" id="cx-pl-o-save">' . esc_html__( 'Save', 'cx-sidrena' ) . '</button></div>';
		echo '</form></div>';
		echo '<script type="application/json" id="cx-pl-o-data">' . ( is_string( $json ) ? $json : '!' ) . '</script>';
	}

	private static function field( $key, $label, $value, $help, $name, $readonly = false, $holder = '' ) {
		printf(
			'<div class="cx-wz__field cx-pl__field--%1$s"><label class="cx-wz__label" for="cx-pl-o-%1$s">%2$s</label><input class="cx-in" type="text" id="cx-pl-o-%1$s"%3$s value="%4$s"%5$s%6$s aria-describedby="cx-pl-o-%1$s-help" /><div class="cx-wz__msg is-bad" id="cx-pl-o-%1$s-msg" aria-live="polite" hidden></div><div class="cx-wz__hint" id="cx-pl-o-%1$s-help">%7$s</div></div>',
			esc_attr( $key ),
			esc_html( $label ),
			'' !== $name ? ' name="' . esc_attr( $name ) . '"' : '',
			esc_attr( $value ),
			$readonly ? ' readonly' : '',
			'' !== $holder ? ' placeholder="' . esc_attr( $holder ) . '"' : '',
			esc_html( $help )
		);
	}

	private static function choices( $mode, $with_woo, $code, $imported, $own = 0 ) {
		echo '<h3 class="cx-pl__h">' . esc_html__( 'What is in this place\'s price list', 'cx-sidrena' ) . '</h3>';
		echo '<div class="cx-pl__choices" role="radiogroup">';
		$list = array(
			'svi'      => array( __( 'All published webshop products', 'cx-sidrena' ), __( 'The webshop\'s prices. For a place that sells everything the webshop does, at the same prices.', 'cx-sidrena' ) ),
			'odabrani' => array( __( 'Selected webshop products', 'cx-sidrena' ), __( 'Only the products you select here, at the webshop\'s prices.', 'cx-sidrena' ) ),
		);
		if ( $with_woo ) {
			$list['datoteka'] = array( __( 'Its own price list from a file', 'cx-sidrena' ), __( 'This place\'s prices from the till. The webshop\'s products are not included.', 'cx-sidrena' ) );
		}
		foreach ( $list as $key => $text ) {
			printf(
				'<div class="cx-wz__choice cx-pl__choice" data-cx-mode="%1$s"><label class="cx-pl__chlab"><input type="radio" name="cx_pl_mode" value="%1$s"%2$s /> <span><b>%3$s</b><span class="cx-wz__sub">%4$s</span></span></label>',
				esc_attr( $key ),
				checked( $key, $mode, false ),
				esc_html( $text[0] ),
				esc_html( $text[1] )
			);
			if ( 'odabrani' === $key ) {
				echo '<div class="cx-pl__extra" data-cx-extra="odabrani"' . ( 'odabrani' === $mode ? '' : ' hidden' ) . '><div class="cx-pl__chips" id="cx-pl-o-chips"></div>';
				printf( '<input type="search" class="cx-in" id="cx-pl-o-find" autocomplete="off" placeholder="%1$s" aria-label="%1$s" />', esc_attr__( 'Search for a product by name or SKU…', 'cx-sidrena' ) );
				echo '<div class="cx-pl__sugg" id="cx-pl-o-sugg" hidden></div><div class="cx-wz__msg is-bad" id="cx-pl-o-pick-msg" hidden></div></div>';
			}
			if ( 'datoteka' === $key ) {
				echo '<div class="cx-pl__extra cx-wz__file cx-pl__file" data-cx-extra="datoteka"' . ( 'datoteka' === $mode ? '' : ' hidden' ) . '>';
				if ( is_array( $imported ) && isset( $imported['on'] ) ) {
					$items = isset( $imported['items'] ) ? (int) $imported['items'] : 0;
					echo '<b>' . esc_html( sprintf( _n( 'Imported %1$s: %2$d item', 'Imported %1$s: %2$d items', $items, 'cx-sidrena' ), (string) $imported['on'], $items ) ) . '</b>';
					printf( ' <a class="cx-btn cx-btn--pri" href="%1$s">%2$s</a>', esc_url( self::import_url( $code ) ), esc_html__( 'Import a new price list', 'cx-sidrena' ) );
				} elseif ( $own > 0 ) {
					echo '<span>' . esc_html( sprintf( __( 'No price list has been imported from the till yet. For now, this place\'s price list is its additional items (%d).', 'cx-sidrena' ), $own ) ) . '</span>';
					printf( ' <a class="cx-btn cx-btn--pri" href="%1$s">%2$s</a>', esc_url( self::import_url( $code ) ), esc_html__( 'Import the place\'s price list', 'cx-sidrena' ) );
				} else {
					echo '<span>' . esc_html__( 'This place\'s price list has not been imported yet. Until you import it, the place has no price list.', 'cx-sidrena' ) . '</span>';
					if ( '' !== $code ) {
						printf( ' <a class="cx-btn cx-btn--pri" href="%1$s">%2$s</a>', esc_url( self::import_url( $code ) ), esc_html__( 'Import the place\'s price list', 'cx-sidrena' ) );
					}
				}
				echo '</div>';
			}
			echo '</div>';
		}
		echo '</div>';
	}

	private static function own_items( $names, $code ) {
		echo '<h3 class="cx-pl__h">' . esc_html__( 'Additional items of this place', 'cx-sidrena' ) . '</h3>';
		$shown = array_slice( $names, 0, 20 );
		$line  = array() === $names ? esc_html__( 'No additional items', 'cx-sidrena' ) : implode(
			', ',
			array_map(
				static function ( $name ) {
					return CX_Sidrena_Feed_Files::instance()->text_html( $name, true );
				},
				$shown
			)
		) . ( count( $names ) > count( $shown ) ? ', …' : '' );
		printf(
			'<a class="cx-pl__link" id="cx-pl-o-items" href="%1$s"><span><b>%2$s</b><span class="cx-wz__sub">%3$s</span></span><span class="cx-pl__chev" aria-hidden="true">›</span></a>',
			esc_url( CX_Sidrena_Admin::url( 'pricelist', array( 'section' => 'items', 'outlet' => $code ) ) ),
			$line,
			esc_html__( 'Services and products that are not in WooCommerce, e.g. photocopying or delivery', 'cx-sidrena' )
		);
	}

	public static function ajax_file_name() {
		if ( ! check_ajax_referer( self::NAME_ACTION, 'nonce', false ) || ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			wp_send_json_error( array( 'code' => 'denied' ), 403 );
		}
		$text = static function ( $key ) {
			return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		};
		$pohrana = max( 1, (int) $text( 'pohrana' ) );
		if ( '1' === $text( 'webshop' ) ) {
			$draft = array(
				'file_oblik'  => $text( 'oblik' ),
				'file_oznaka' => $text( 'oznaka' ),
			);
			$name  = CX_Sidrena_Settings::instance()->with_draft(
				$draft,
				static function () use ( $pohrana ) {
					return CX_Sidrena_Archive::instance()->legal_filename( '', 0, $pohrana );
				}
			);
		} else {
			$row  = array(
				'oblik'  => $text( 'oblik' ),
				'adresa' => $text( 'adresa' ),
				'oznaka' => $text( 'oznaka' ),
			);
			$name = CX_Sidrena_Archive::instance()->legal_filename( '', 0, $pohrana, $row );
		}
		wp_send_json_success( array( 'file_name' => (string) $name ) );
	}

	private static function rows_script() {
		$flags   = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
		$store   = CX_Sidrena_Catalog::instance();
		$state   = $store->stored_state();
		echo '<script type="application/json" id="cx-pl-rows">[';
		$first = true;
		foreach ( $state['rows'] as $row ) {
			$extra = array(
				'neobjavljeno' => ! $store->is_public_row( $row ),
				'bez_bazne'    => $store->is_goods_without_bazna( $row ),
			);
			if ( 'usluga' === $store->row_vrsta( $row ) && ! $extra['neobjavljeno'] ) {
				$extra['datum_usluge'] = CX_Sidrena_Money::customer_date( $store->service_state( $row )['date'] );
			}
			$one = wp_json_encode( $row + $extra, $flags );
			echo ( $first ? '' : ',' ) . ( is_string( $one ) ? $one : '!' );
			$first = false;
		}
		unset( $state );
		echo ']</script>';
		$upit = wp_json_encode( array_values( CX_Sidrena_Upit::instance()->all() ), $flags );
		echo '<script type="application/json" id="cx-pl-upit">' . ( is_string( $upit ) ? $upit : '!' ) . '</script>';
	}

	private static function outlet_texts() {
		return array(
			'ajax'     => admin_url( 'admin-ajax.php' ),
			'nameAct'  => self::NAME_ACTION,
			'nameKey'  => wp_create_nonce( self::NAME_ACTION ),
			'woo'      => CX_Sidrena_Plugin::woocommerce_active(),
			'findKey'  => wp_create_nonce( 'search-products' ),
			'texts'    => array(
				'word'       =>  __( 'A place of sale can\'t have the label %s, because that word stands for the webshop. Enter another one, or leave the field empty for the next free number.', 'cx-sidrena' ),
				'taken'      =>  __( 'Another place of sale already has the label %s. Enter another one, or leave the field empty for the next free number.', 'cx-sidrena' ),
				'webTaken'   =>  __( 'The webshop already has the label %s. Enter another one, or leave the field empty for the next free number.', 'cx-sidrena' ),
				'archive'    =>  __( 'Old price lists in the archive have the label %s, so this place of sale would show them in its archive. Enter another one, or leave the field empty for the next free number.', 'cx-sidrena' ),
				'placeTaken' =>  __( 'Another place of sale already has the label %s. Enter another label for the webshop: the address of the webshop\'s price list has no label, so it stays the same.', 'cx-sidrena' ),
				'noName'     => __( 'Enter the name of the place.', 'cx-sidrena' ),
				'noAddress'  => __( 'Enter the address. It goes into the official name of this place\'s price list file.', 'cx-sidrena' ),
				'noOblik'    => __( 'Enter the type, e.g. prodavaonica. It goes into the official name of this place\'s price list file.', 'cx-sidrena' ),
				'noProducts' => __( 'Choose at least one product, or All published webshop products.', 'cx-sidrena' ),
				'noMatch'    => __( 'No such product.', 'cx-sidrena' ),
				'unpick'     => __( 'Remove', 'cx-sidrena' ),
				'askTitle'   => __( 'Remove %s?', 'cx-sidrena' ),
				'askNoList'  => __( 'The place will no longer have a public price list.', 'cx-sidrena' ),
				'askItems'   => __( 'Its additional items are deleted too (%d).', 'cx-sidrena' ),
				'askArchive' => __( 'The archive of its price lists stays public for 15 days, and stored as long as set under Keeping.', 'cx-sidrena' ),
				'askOk'      => __( 'Remove place', 'cx-sidrena' ),
				'cancel'     => __( 'Cancel', 'cx-sidrena' ),
			),
		);
	}

	private static function items_texts() {
		$with_woo = CX_Sidrena_Plugin::woocommerce_active();

		return array(
			'page'      => self::PAGE,
			'today'     => CX_Sidrena_Archive::legal_date( 'd.m.Y.' ),
			'todayShow' => CX_Sidrena_Money::customer_date( CX_Sidrena_Archive::legal_date( 'd.m.Y.' ) ),
			'baseDate'  => CX_Sidrena_Money::customer_date( CX_Sidrena_Catalog::instance()->base_date() ),
			'cjm'       => CX_Sidrena_Settings::instance()->is_cjm_enabled(),
			'codeId'    => 'd',
			'texts'     => array(
				'name'       => __( 'Name', 'cx-sidrena' ),
				'how'        => __( 'How the price is set', 'cx-sidrena' ),
				'need'       => __( 'Enter the name and the price. A row without them is not saved.', 'cx-sidrena' ),
				'goods'      => __( 'goods', 'cx-sidrena' ),
				'service'    => __( 'service', 'cx-sidrena' ),
				'delete'     => __( 'Delete', 'cx-sidrena' ),
				'empty'      => __( 'This price list has no additional items.', 'cx-sidrena' ),
				'emptyUpit'  => __( 'No services by agreement.', 'cx-sidrena' ),
				'noMatch'    => __( 'No item matches the search.', 'cx-sidrena' ),
				'more'       => __( 'Show %d more', 'cx-sidrena' ),
				'shown'      => __( 'Showing %1$d of %2$d', 'cx-sidrena' ),
				'newHelp'    => __( 'A new row gets today\'s date. If you have offered the item from before, enter 10.9.2026. (for food, drinks, cosmetics, cleaning products, toiletries and household products 2.5.2025.) or a later day from which you offer it.', 'cx-sidrena' ),
				'newHelpSvc' => sprintf( __( 'If you already offer this service, enter the day you started offering it (for an earlier day, %s) and, as the bazna cijena, its price on that day. Without it, the service is not in the price list.', 'cx-sidrena' ), CX_Sidrena_Money::customer_date( CX_Sidrena_Catalog::SERVICE_FROM ) ),
				'badDate'    => __( 'This is not a real date, but it can be saved. Correct it, e.g. 10.9.2026.', 'cx-sidrena' ),
				'unpub'      => __( 'Not in the price list: no date or bazna cijena.', 'cx-sidrena' ),
				'noBazna'    => __( 'No bazna cijena.', 'cx-sidrena' ),
				'regular'    => __( 'Regular price', 'cx-sidrena' ),
				'moreRow'    => _x( 'More', 'row button', 'cx-sidrena' ),
				'sku'        => __( 'SKU', 'cx-sidrena' ),
				'brand'      => __( 'Brand', 'cx-sidrena' ),
				'barcode'    => __( 'Barcode', 'cx-sidrena' ),
				'unit'       => __( 'Unit of measure', 'cx-sidrena' ),
				'unitPrice'  => __( 'Price per unit', 'cx-sidrena' ),
				'oblik'      => __( 'Special form', 'cx-sidrena' ),
				'stock'      => __( 'Availability', 'cx-sidrena' ),
				'inStock'    => __( 'In stock', 'cx-sidrena' ),
				'outStock'   => __( 'Out of stock', 'cx-sidrena' ),
				'url'        => __( 'URL', 'cx-sidrena' ),
				'cjmUnit'    => __( 'Label next to the bazna cijena', 'cx-sidrena' ),
				'cjmBox'     => __( 'Add a unit', 'cx-sidrena' ),
				'cjmAria'    => __( 'Unit in the label', 'cx-sidrena' ),
				'cjmPh'      => __( 'per kg/l', 'cx-sidrena' ),
				'code'       => __( 'Shortcode', 'cx-sidrena' ),
				'copy'       => __( 'Copy', 'cx-sidrena' ),
				'codeLater'  => __( 'The shortcode appears once the price list is saved.', 'cx-sidrena' ),
				'unread'     => $with_woo ? __( 'The items did not load, so they cannot be edited or saved here right now. Your saved items and your price list have not changed. Refresh the page.', 'cx-sidrena' ) : __( 'The products did not load, so they cannot be edited or saved here right now. Your saved products and your price list have not changed. Refresh the page.', 'cx-sidrena' ),
			),
		);
	}

	public static function render_card( $section = '' ) {
		unset( $section );
		$with_woo = CX_Sidrena_Plugin::woocommerce_active();
		$shop     = CX_Sidrena_Settings::instance();
		$places   = CX_Sidrena_Poslovnice::instance();
		$rows     = $places->all();
		$isti     = $shop->is_isti_cjenik();

		echo '<div class="cx-pl cx-pl--card" id="cx-pl-card">';
		self::card_said();
		self::hero( $with_woo, $isti );
		echo '<div class="cx-pl__cols">';

		echo '<div class="cx-pl__col">';
		echo '<h3 class="cx-pl__h">' . esc_html__( 'Places of sale', 'cx-sidrena' ) . '</h3>';
		self::places_rows( $rows, $with_woo );
		if ( array() !== $rows ) {
			self::isti_row( $isti );
		}
		echo '</div>';

		echo '<div class="cx-pl__col">';
		echo '<h3 class="cx-pl__h">' . esc_html( $with_woo ? __( 'Items that are not in WooCommerce', 'cx-sidrena' ) : __( 'Products', 'cx-sidrena' ) ) . '</h3>';
		self::items_rows( $with_woo );
		echo '</div>';
		echo '</div>';

		self::address_rows();

		echo '<h3 class="cx-pl__h" id="cx-pl-older">' . esc_html__( 'Older price lists', 'cx-sidrena' ) . '</h3>';
		self::older_rows();

		if ( ! $with_woo ) {
			CX_Sidrena_Admin_Bulk::render_block();
		}
		echo '</div>';
	}

	private static function card_said() {
		$flag = isset( $_GET['cx_updated'] ) ? sanitize_key( wp_unslash( $_GET['cx_updated'] ) ) : null;
		if ( null === $flag ) {
			return;
		}
		switch ( $flag ) {
			case '1':
				$said = array( 'ok', __( 'The price list has been built and published.', 'cx-sidrena' ) . CX_Sidrena_Admin::fallback_text() );
				break;
			case 'b2b':
				$said = array( 'ok', CX_Sidrena_Export::b2b_message() );
				break;
			case 'nobazna':
				$said = array( 'bad', CX_Sidrena_Export::no_bazna_message() );
				break;
			case 'nooib':
				$said = array( 'bad', CX_Sidrena_Export::no_legal_id_message() );
				break;
			case 'busy':
				$said = array( 'ok', __( 'The price list is being generated right now. As soon as that is done, it will be generated once more.', 'cx-sidrena' ) );
				break;
			case '0':
				$said = array( 'bad', __( 'The public price list was not built: a file could not be written. Check that WordPress may write to the uploads folder.', 'cx-sidrena' ) . ' ' . CX_Sidrena_Admin::retry_text() );
				break;
			default:
				$said = array( 'bad', __( 'The public price list was not generated.', 'cx-sidrena' ) . ' ' . CX_Sidrena_Admin::retry_text() );
		}
		printf( '<p class="cx-flash cx-flash--%1$s" data-anchor="cx-pl-hero">%2$s</p>', esc_attr( $said[0] ), esc_html( $said[1] ) );
	}

	private static function hero( $with_woo, $isti ) {
		$publisher = CX_Sidrena_Export::instance();
		$card      = null;
		if ( $with_woo ) {
			$status = CX_Sidrena_Admin_Status::instance();
			$card   = $status->hero();
			if ( in_array( $card['kind'], array( 'ok', 'attention', 'display' ), true ) && ! CX_Sidrena_Settings::instance()->is_b2b_only() ) {
				$card = $status->published_row();
				$card = null !== $card && 'green' !== $card['level'] ? $card : null;
			}
		} elseif ( $publisher->waiting_for_legal_id() ) {
			$card = self::oib_card();
		}
		$buttons = array();
		if ( null === $card ) {
			$meta = $publisher->get_public_meta();
			$when = isset( $meta['generated'] ) ? (int) $meta['generated'] : 0;
			if ( $when > 0 && $publisher->live_published() ) {
				$lists = 1 + ( isset( $meta['outlets'] ) && is_array( $meta['outlets'] ) ? count( $meta['outlets'] ) : 0 );
				$parts = array( self::upper_first( CX_Sidrena_Archive::legal_when( $when ) ) );
				$parts[] = $isti ? __( 'the same price list for all places of sale', 'cx-sidrena' ) : sprintf( _n( '%d price list', '%d price lists', $lists, 'cx-sidrena' ), $lists );
				$next    = 'yes' === CX_Sidrena_Settings::instance()->get( 'daily_xml' ) ? (int) $publisher->get_next_daily_timestamp() : 0;
				if ( $next > 0 ) {
					$parts[] = CX_Sidrena_Archive::legal_date( 'Y-m-d', $next ) === CX_Sidrena_Archive::legal_date( 'Y-m-d', time() + DAY_IN_SECONDS )
						? sprintf( __( 'next tomorrow at %s', 'cx-sidrena' ), CX_Sidrena_Archive::legal_date( 'H:i', $next ) )
						: sprintf( __( 'next: %s', 'cx-sidrena' ), CX_Sidrena_Archive::legal_date( 'j.n.Y. H:i', $next ) );
				}
				$card = array( 'level' => 'green', 'title' => __( 'The public price list is published', 'cx-sidrena' ), 'text' => implode( ' · ', $parts ), 'buttons' => array( 'update', 'page' ) );
			} else {
				$card = array( 'level' => 'grey', 'title' => __( 'The price list is not published yet', 'cx-sidrena' ), 'text' => '', 'buttons' => array( 'update' ) );
			}
		}
		foreach ( $card['buttons'] as $key ) {
			$buttons[] = in_array( $key, array( 'update', 'page', 'oib', 'label' ), true ) ? $key : ( 'open' === $key ? 'page' : 'status' );
		}
		$buttons = array_values( array_unique( $buttons ) );
		$icon    = 'green' === $card['level'] ? '✓' : ( 'grey' === $card['level'] ? '–' : '!' );
		printf( '<section class="cx-card cx-pl__hero cx-pl__hero--%1$s" id="cx-pl-hero" data-level="%1$s" role="status">', esc_attr( $card['level'] ) );
		printf( '<span class="cx-pl__hero-ic" aria-hidden="true">%s</span>', esc_html( $icon ) );
		echo '<div class="cx-pl__hero-body"><h2 class="cx-pl__hero-title">' . esc_html( $card['title'] ) . '</h2>';
		if ( '' !== $card['text'] ) {
			echo '<p class="cx-pl__hero-text">' . esc_html( $card['text'] ) . '</p>';
		}
		echo '</div>';
		if ( array() !== $buttons ) {
			echo '<div class="cx-pl__hero-btns">';
			foreach ( $buttons as $i => $key ) {
				self::hero_button( $key, 0 === $i && 'green' !== $card['level'], isset( $card['place'] ) ? $card['place'] : null );
			}
			echo '</div>';
		}
		echo '</section>';
	}

	private static function hero_button( $key, $main, $place ) {
		$cls = $main ? 'cx-btn cx-btn--pri' : 'cx-btn';
		switch ( $key ) {
			case 'update':
				printf( '<form method="post" class="cx-update-form" action="%s">', esc_url( CX_Sidrena_Admin::url( 'pricelist' ) ) );
				wp_nonce_field( self::CARD_ACTION, 'cx_sidrena_pricelist_nonce' );
				echo '<input type="hidden" name="cx_pl_action" value="update" />';
				printf( '<button type="submit" class="%1$s cx-update-now" data-busy="%2$s">%3$s</button></form>', esc_attr( $cls ), esc_attr__( 'Building…', 'cx-sidrena' ), esc_html__( 'Update now', 'cx-sidrena' ) );
				return;
			case 'page':
				printf( '<a class="cx-btn cx-btn--pri" href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>', esc_url( CX_Sidrena_Feed_Files::instance()->get_cjenik_url() ), esc_html__( 'Open the price list page', 'cx-sidrena' ) );
				return;
			case 'oib':
				$label = CX_Sidrena_Admin_Status::legal_word_is_oib() ? __( 'Enter the OIB', 'cx-sidrena' ) : __( 'Enter the registration number', 'cx-sidrena' );
				printf( '<a class="%1$s" href="%2$s">%3$s</a>', esc_attr( $cls ), esc_url( CX_Sidrena_Admin::url( 'settings', array( 'section' => 'basic' ) ) ), esc_html( $label ) );
				return;
			case 'label':
				$code = is_array( $place ) ? (string) $place['oznaka'] : 'webshop';
				printf( '<a class="%1$s" href="%2$s">%3$s</a>', esc_attr( $cls ), esc_url( CX_Sidrena_Admin::url( 'pricelist', array( 'section' => 'outlet', 'outlet' => $code ) ) ), esc_html__( 'Change the label', 'cx-sidrena' ) );
				return;
			default:
				printf( '<a class="%1$s" href="%2$s">%3$s</a>', esc_attr( $cls ), esc_url( CX_Sidrena_Admin_Status::url() ), esc_html__( 'Open Status', 'cx-sidrena' ) );
		}
	}

	private static function oib_card() {
		$text = __( 'The Pravilnik requires the price list to be published and the identification number to be in its file name. Until you enter it, no new price list is published.', 'cx-sidrena' );
		if ( CX_Sidrena_Export::instance()->live_published() ) {
			$text .= ' ' . __( 'The last published price list stays public.', 'cx-sidrena' );
		}
		$title = CX_Sidrena_Admin_Status::legal_word_is_oib()
			? __( 'The price list is not published: the OIB is missing.', 'cx-sidrena' )
			: __( 'The price list is not published: the registration number is missing.', 'cx-sidrena' );

		return array( 'kind' => 'oib', 'level' => 'red', 'title' => $title, 'text' => $text, 'buttons' => array( 'oib' ) );
	}

	private static function upper_first( $text ) {
		if ( ! function_exists( 'mb_substr' ) ) {
			return ucfirst( $text );
		}

		return mb_strtoupper( mb_substr( $text, 0, 1, 'UTF-8' ), 'UTF-8' ) . mb_substr( $text, 1, null, 'UTF-8' );
	}

	private static function places_rows( $rows, $with_woo ) {
		$shop   = CX_Sidrena_Settings::instance();
		$places = CX_Sidrena_Poslovnice::instance();
		$names  = self::names_by_place( $rows );
		$bad    = array();
		foreach ( $places->problems() as $problem ) {
			foreach ( array( 'oznaka', 'oznaka2' ) as $key ) {
				if ( isset( $problem[ $key ] ) ) {
					$bad[ CX_Sidrena_Poslovnice::code_key( $problem[ $key ] ) ] = true;
				}
			}
		}
		$imported = array();
		if ( $with_woo && class_exists( 'CX_Sidrena_Bulk_Import' ) ) {
			$targets = CX_Sidrena_Admin::targets_for_screen( CX_Sidrena_Bulk_Import::instance()->targets() );
			foreach ( isset( $targets['places'] ) && is_array( $targets['places'] ) ? $targets['places'] : array() as $target ) {
				if ( isset( $target['oznaka'], $target['imported']['on'] ) ) {
					$imported[ CX_Sidrena_Poslovnice::code_key( $target['oznaka'] ) ] = $target['imported'];
				}
			}
		}
		$web = $shop->normalize_oznaka( (string) $shop->get( 'file_oznaka', '001' ) ) ?: '001';
		$isti = $shop->is_isti_cjenik();

		echo '<div class="cx-rows cx-pl__places" id="cx-pl-places">';
		self::place_row( __( 'Webshop', 'cx-sidrena' ), $web, __( 'all published products', 'cx-sidrena' ), isset( $names[''] ) ? count( $names[''] ) : 0, false, 'webshop' );
		foreach ( $rows as $row ) {
			$key = CX_Sidrena_Poslovnice::code_key( $row['oznaka'] );
			if ( $isti ) {
				$what = __( 'the same price list as the webshop', 'cx-sidrena' );
			} elseif ( 'svi' === (string) $row['dodjela'] ) {
				$what = __( 'all published webshop products', 'cx-sidrena' );
			} elseif ( ! empty( $row['products'] ) || ! $with_woo ) {
				$n = count( (array) $row['products'] );
				$what = sprintf( _n( '%d selected product', '%d selected products', $n, 'cx-sidrena' ), $n );
			} elseif ( isset( $imported[ $key ] ) ) {
				$n = isset( $imported[ $key ]['items'] ) ? (int) $imported[ $key ]['items'] : 0;
				$what = sprintf( _n( 'price list from the till, imported %1$s (%2$d item)', 'price list from the till, imported %1$s (%2$d items)', $n, 'cx-sidrena' ), (string) $imported[ $key ]['on'], $n );
			} elseif ( ! $places->has_offer( $row ) ) {
				$what = __( 'no price list yet', 'cx-sidrena' );
			} else {
				$what = __( 'own price list, not imported yet', 'cx-sidrena' );
			}
			$word = 'WEBSHOP' === strtoupper( $shop->normalize_oznaka( (string) $row['oznaka'] ) ) && ! $places->is_row_published( $row );
			$name = '' !== (string) $row['naziv'] ? (string) $row['naziv'] : (string) $row['oznaka'];
			self::place_row( $name, (string) $row['oznaka'], $what, isset( $names[ $key ] ) ? count( $names[ $key ] ) : 0, ! $isti && ( isset( $bad[ $key ] ) || $word ), (string) $row['oznaka'] );
		}
		printf( '<div class="cx-row"><a class="cx-pl__add" href="%1$s">＋ %2$s</a></div>', esc_url( CX_Sidrena_Admin::url( 'pricelist', array( 'section' => 'outlet', 'outlet' => 'new' ) ) ), esc_html__( 'Add place of sale', 'cx-sidrena' ) );
		echo '</div>';
	}

	private static function place_row( $name, $code, $what, $own, $bad, $to ) {
		$line = sprintf( __( 'Label %1$s · %2$s', 'cx-sidrena' ), $code, $what );
		if ( $own > 0 ) {
			$line .= ' · ' . sprintf( __( 'additional items: %d', 'cx-sidrena' ), $own );
		}
		printf( '<a class="cx-row cx-pl__place" href="%s">', esc_url( CX_Sidrena_Admin::url( 'pricelist', array( 'section' => 'outlet', 'outlet' => $to ) ) ) );
		printf( '<span class="cx-pl__mark%1$s" aria-hidden="true">%2$s</span>', $bad ? ' is-bad' : '', $bad ? '!' : '✓' );
		echo '<span class="cx-row__lab"><b>' . CX_Sidrena_Feed_Files::instance()->text_html( $name, true ) . '</b>';
		if ( $bad ) {
			echo '<span class="screen-reader-text">' . esc_html__( 'Needs attention', 'cx-sidrena' ) . '</span>';
		}
		echo '<span class="cx-row__desc">' . esc_html( $line ) . '</span></span>';
		echo '<span class="cx-pl__chev" aria-hidden="true">›</span></a>';
	}

	private static function isti_row( $isti ) {
		printf( '<form method="post" class="cx-row cx-pl__isti" id="cx-pl-isti" action="%s">', esc_url( CX_Sidrena_Admin::url( 'pricelist' ) ) );
		wp_nonce_field( self::CARD_ACTION, 'cx_sidrena_pricelist_nonce' );
		echo '<input type="hidden" name="cx_pl_action" value="isti" />';
		printf(
			'<button type="submit" class="cx-tg" role="switch" aria-checked="%1$s" aria-labelledby="cx-pl-isti-lab" name="cx_isti" value="%2$s"></button>',
			$isti ? 'true' : 'false',
			$isti ? 'no' : 'yes'
		);
		echo '<span class="cx-row__lab"><b id="cx-pl-isti-lab">' . esc_html__( 'The same price list for all places of sale', 'cx-sidrena' ) . '</b>';
		echo '<span class="cx-row__desc">' . esc_html__( 'Only if every place applies the same price list as the webshop. Then one price list is published, with ZA_SVA_PRODAJNA_MJESTA in its name.', 'cx-sidrena' ) . '</span></span>';
		echo '</form>';
	}

	private static function items_rows( $with_woo ) {
		$items = CX_Sidrena_Admin::url( 'pricelist', array( 'section' => 'items', 'outlet' => 'webshop' ) );
		$row   = static function ( $href, $title, $desc, $count ) {
			printf( '<a class="cx-row cx-pl__place" href="%s"><span class="cx-row__lab"><b>%s</b>', esc_url( $href ), esc_html( $title ) );
			echo '' !== $desc ? '<span class="cx-row__desc">' . esc_html( $desc ) . '</span>' : '';
			echo '</span>' . ( null !== $count ? '<span class="cx-pl__faint">' . (int) $count . '</span>' : '' ) . '<span class="cx-pl__chev" aria-hidden="true">›</span></a>';
		};
		echo '<div class="cx-rows" id="cx-pl-items-rows">';
		$n_items = count( CX_Sidrena_Catalog::instance()->place_names() );
		$n_upit  = count( CX_Sidrena_Upit::instance()->all() );
		if ( $with_woo ) {
			$row( $items, __( 'Additional items', 'cx-sidrena' ), __( 'Services and products that are not sold in the webshop, e.g. delivery or made to order', 'cx-sidrena' ), $n_items );
		} else {
			$row( $items, __( 'Products', 'cx-sidrena' ), '', $n_items );
		}
		$row( $items . '#cx-pl-upit-table', __( 'Services with price by agreement', 'cx-sidrena' ), __( 'Only on the price list page, under the price list', 'cx-sidrena' ), $n_upit );
		if ( $with_woo ) {
			$row( self::import_url( '' ), __( 'Price list from a file', 'cx-sidrena' ), __( "The till's export as it is: Excel, CSV or XML", 'cx-sidrena' ), null );
		} else {
			$row( '#' . CX_Sidrena_Admin_Bulk::ANCHOR, __( 'Price list from a file', 'cx-sidrena' ), __( "The webshop's or a place's price list from a CSV or XML file.", 'cx-sidrena' ), null );
		}
		echo '</div>';
	}

	private static function address_rows() {
		$links = CX_Sidrena_Admin_Status::public_links();
		if ( array() === $links ) {
			return;
		}
		echo '<h3 class="cx-pl__h">' . esc_html__( 'Addresses', 'cx-sidrena' ) . '</h3><div class="cx-rows" id="cx-pl-addresses">';
		foreach ( $links as $link ) {
			echo '<div class="cx-row"><span class="cx-row__lab"><b>' . CX_Sidrena_Feed_Files::instance()->text_html( $link['name'], true ) . '</b>';
			echo '<span class="cx-row__desc cx-pl__url">' . esc_html( $link['url'] ) . '</span></span><span class="cx-row__ctl">';
			printf( '<button type="button" class="cx-btn" data-cx-copy="%1$s" data-cx-toast="%2$s">%3$s</button>', esc_attr( $link['url'] ), esc_attr( sprintf( __( 'Copied: %s. Paste it to the inspection or to a price comparison service.', 'cx-sidrena' ), $link['url'] ) ), esc_html__( 'Copy', 'cx-sidrena' ) );
			printf( '<a class="cx-btn" href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a></span></div>', esc_url( $link['url'] ), esc_html__( 'Open', 'cx-sidrena' ) );
		}
		echo '</div>';
	}

	private static function older_rows() {
		$days = CX_Sidrena_Archive::keep_days();
		$opts = array(
			30   => __( '30 days (minimum)', 'cx-sidrena' ),
			365  => __( '1 year', 'cx-sidrena' ),
			730  => __( '2 years', 'cx-sidrena' ),
			1095 => __( '3 years', 'cx-sidrena' ),
			1461 => __( '4 years (recommended)', 'cx-sidrena' ),
			1826 => __( '5 years', 'cx-sidrena' ),
			3652 => __( '10 years', 'cx-sidrena' ),
			0    => __( 'Forever', 'cx-sidrena' ),
		);
		if ( ! isset( $opts[ $days ] ) ) {
			$opts = array( $days => sprintf( __( '%d days', 'cx-sidrena' ), $days ) ) + $opts;
		}
		echo '<div class="cx-rows" id="cx-kept">';
		printf( '<form method="post" class="cx-row" id="cx-pl-keep" action="%s">', esc_url( CX_Sidrena_Admin::url( 'pricelist' ) ) );
		wp_nonce_field( self::CARD_ACTION, 'cx_sidrena_pricelist_nonce' );
		echo '<input type="hidden" name="cx_pl_action" value="keep" />';
		echo '<span class="cx-row__lab"><label for="cx-pl-keep-days"><b>' . esc_html__( 'Keeping', 'cx-sidrena' ) . '</b></label>';
		echo '<span class="cx-row__desc">' . esc_html__( 'A price list stops being public 15 days after a new one replaces it. It then stays stored on your server, out of public reach.', 'cx-sidrena' ) . '</span></span>';
		echo '<span class="cx-row__ctl"><select class="cx-in" id="cx-pl-keep-days" name="cx_archive_keep_days" onchange="this.form.submit()">';
		foreach ( $opts as $value => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( (string) $value ), selected( $days, $value, false ), esc_html( $label ) );
		}
		echo '</select></span></form>';
		foreach ( CX_Sidrena_Archive::instance()->kept_months() as $ym => $files ) {
			$per  = array();
			$kind = array();
			foreach ( $files as $file ) {
				$parsed = CX_Sidrena_Archive::instance()->parse_name( (string) $file['name'] );
				$vrsta  = is_array( $parsed ) && isset( $parsed['vrsta'] ) ? (string) $parsed['vrsta'] : 'proizvod';
				$owner  = ( is_array( $parsed ) && isset( $parsed['oznaka'] ) ? (string) $parsed['oznaka'] : '' ) . '|' . $vrsta;
				$per[ $owner ]   = ( isset( $per[ $owner ] ) ? $per[ $owner ] : 0 ) + 1;
				$kind[ $vrsta ] = true;
			}
			$n     = max( $per );
			$stamp = (int) $files[0]['stamp'];
			$month = $stamp > 0 ? self::upper_first( wp_date( _x( 'F Y', 'month of older price lists', 'cx-sidrena' ), $stamp, CX_Sidrena_Archive::legal_timezone() ) ) : (string) $ym;
			$line = sprintf( _n( '%d price list per place', '%d price lists per place', $n, 'cx-sidrena' ), $n );
			$line .= ' · ' . ( isset( $kind['proizvod'], $kind['usluga'] ) ? __( 'goods and services', 'cx-sidrena' ) : ( isset( $kind['usluga'] ) ? __( 'services', 'cx-sidrena' ) : __( 'goods', 'cx-sidrena' ) ) );
			printf( '<div class="cx-row"><span class="cx-row__lab"><b>%1$s</b><span class="cx-row__desc">%2$s</span></span>', esc_html( $month ), esc_html( $line ) );
			printf( '<span class="cx-row__ctl"><a class="cx-btn" href="%1$s">%2$s</a></span></div>', esc_url( CX_Sidrena_Admin_Save::kept_month_url( (string) $ym ) ), esc_html__( 'Download', 'cx-sidrena' ) );
		}
		echo '</div>';
	}

	public static function handle_card() {
		if ( ! isset( $_POST['cx_pl_action'] ) || ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			return;
		}
		check_admin_referer( self::CARD_ACTION, 'cx_sidrena_pricelist_nonce' );
		$what = sanitize_key( wp_unslash( $_POST['cx_pl_action'] ) );
		$back = CX_Sidrena_Admin::url( 'pricelist' );
		if ( 'update' === $what ) {
			$front = CX_Sidrena_Export::front_build_url( $back, 'cx_updated' );
			if ( '' !== $front ) {
				wp_safe_redirect( $front );
				exit;
			}
			wp_safe_redirect( add_query_arg( 'cx_updated', CX_Sidrena_Export::instance()->owner_build(), $back ) );
			exit;
		}
		$opts = CX_Sidrena_Settings::instance();
		if ( 'keep' === $what && isset( $_POST['cx_archive_keep_days'] ) ) {
			$opts->save( array( 'archive_keep_days' => (int) $_POST['cx_archive_keep_days'] ) );
			CX_Sidrena_Admin::back( 'pricelist', array(), array( 'ok', __( 'Saved.', 'cx-sidrena' ), 'cx-pl-keep' ) );
		}
		if ( 'isti' !== $what ) {
			return;
		}
		$want = isset( $_POST['cx_isti'] ) && 'yes' === $_POST['cx_isti'] ? 'yes' : 'no';
		$was = $opts->is_isti_cjenik();
		if ( 'yes' === $want && ! $was ) {
			$own = CX_Sidrena_Poslovnice::instance()->first_with_own_rows();
			if ( null !== $own ) {
				$name = '' !== (string) $own['naziv'] ? (string) $own['naziv'] : (string) $own['oznaka'];
				CX_Sidrena_Admin::back( 'pricelist', array(), array( 'bad', sprintf( __( 'Not turned on: %s has additional items of its own, so its price list is not the same as the webshop\'s. The same price list can be turned on once no place has items of its own.', 'cx-sidrena' ), $name ), 'cx-pl-isti' ) );
			}
		}
		$want = $opts->is_multi_poslovnica() ? $want : 'no';
		if ( $want !== (string) $opts->get( 'isti_cjenik', 'no' ) ) {
			$opts->save( array( 'isti_cjenik' => $want ) );
		}
		if ( $was !== $opts->is_isti_cjenik() ) {
			CX_Sidrena_Archive::instance()->mark_switch( ! $was );
			$build = CX_Sidrena_Export::instance();
			$build->queue_public_xml();
		}
		$said = 'yes' === $want ? __( 'On: one price list for all places of sale.', 'cx-sidrena' ) : __( 'Off: each place of sale has its own price list.', 'cx-sidrena' );
		CX_Sidrena_Admin::back( 'pricelist', array(), array( 'ok', $said, 'cx-pl-isti' ) );
	}
}
