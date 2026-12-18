<?php

defined( 'ABSPATH' ) || exit;

final class CX_Sidrena_Admin_Setup {

	const ACTION = 'cx_sidrena_setup';

	const KINDS = array( 'tvrtka', 'obrt', 'opg' );

	public static function register() {
		CX_Sidrena_Admin::register_screen( 'setup', '', array( __CLASS__, 'render' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
		$guide = isset( $_GET['page'], $_GET['tab'] ) && 'sidrena-cijena' === $_GET['page'] && 'setup' === $_GET['tab'];
		if ( $guide ) {
			add_action( 'admin_init', array( __CLASS__, 'guide_request' ), 3 );
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ), 21 );
		}
	}

	public static function guide_request() {
		if ( ! CX_Sidrena_Plugin::current_user_can_manage() || ! isset( $_SERVER['REQUEST_METHOD'] ) || 'GET' !== $_SERVER['REQUEST_METHOD'] ) {
			return;
		}
		$asked = isset( $_GET['step'] ) ? sanitize_key( wp_unslash( $_GET['step'] ) ) : '1';
		$step  = self::step( $asked );
		if ( (string) $step !== $asked ) {
			wp_safe_redirect( CX_Sidrena_Admin::url( 'setup', array( 'step' => $step ) ), 302 );
			exit;
		}
		if ( isset( $_GET['cx_built'], $_GET['sidrena_xml'] ) ) {
			$t    = self::texts();
			$flag = sanitize_key( wp_unslash( $_GET['sidrena_xml'] ) );
			$to   = CX_Sidrena_Plugin::woocommerce_active() ? 'status' : 'pricelist';
			$done = '1' === $flag ? $t['donePub'] . CX_Sidrena_Admin::fallback_text() : $t['donePub'];
			CX_Sidrena_Admin::back( $to, array(), in_array( $flag, array( '1', 'busy' ), true ) ? array( 'ok', $done, '' ) : array( 'warn', $t['doneFail'], '' ) );
		}
		if ( CX_Sidrena_Setup::is_open() ) {
			CX_Sidrena_Setup::set( 'later', 1 );
		}
	}

	public static function enqueue() {
		if ( false === CX_Sidrena_Plugin::current_user_can_manage() ) {
			return;
		}
		$deps = array( 'cx-sidrena-admin-ui' );
		if ( CX_Sidrena_Plugin::woocommerce_active() && class_exists( 'CX_Sidrena_Preview' ) ) {
			CX_Sidrena_Preview::enqueue();
			$deps[] = 'cx-sidrena-admin-preview';
		}
		wp_enqueue_style( 'cx-sidrena-admin-setup', CX_SIDRENA_URL . 'assets/css/admin-setup.css', array( 'cx-sidrena-admin-ui' ), CX_SIDRENA_VERSION );
		wp_enqueue_script( 'cx-sidrena-admin-setup', CX_SIDRENA_URL . 'assets/js/admin-setup.js', $deps, CX_SIDRENA_VERSION, true );
		$data = array(
			'ajax'      => admin_url( 'admin-ajax.php' ),
			'action'    => CX_Sidrena_Setup::PREVIEW_NONCE,
			'nonce'     => wp_create_nonce( CX_Sidrena_Setup::PREVIEW_NONCE ),
			'texts'     => self::texts(),
			'food'      => CX_Sidrena_Dates::CLASS_FOOD,
			'otherDate' => CX_Sidrena_Dates::CLASS_OTHER,
			'today'     => CX_Sidrena_Archive::legal_date( 'd.m.Y.' ),
			'early'     => array(
				'text' => __( 'The earliest bazna cijena date for these goods is %s.', 'cx-sidrena' ),
			),
			'future'    => __( 'The date cannot be later than today.', 'cx-sidrena' ),
		);
		wp_add_inline_script( 'cx-sidrena-admin-setup', 'window.cxSetup = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';', 'before' );
	}

	public static function render( $section = '' ) {
		unset( $section );
		$step  = self::step( isset( $_GET['step'] ) ? sanitize_key( wp_unslash( $_GET['step'] ) ) : '1' );
		$t     = self::texts();
		$steps = self::steps();
		echo '<div class="cx-wz" id="cx-setup" data-step="' . esc_attr( (string) $step ) . '">';
		echo '<div class="cx-head cx-wz__head">';
		echo '<h1 class="cx-head__title"><img class="cx-head__logo" src="' . esc_url( CX_SIDRENA_URL . 'assets/images/cx-sidrena-logo.svg' ) . '" alt="Cx-sidrena" width="175" height="46" /></h1>';
		echo '<span class="cx-wz__title"><b>' . esc_html( $t['title'] ) . '</b><span class="cx-head__ver">' . esc_html( $t['sub'] ) . '</span></span>';
		echo '<form class="cx-wz__exit" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		self::hidden( 'exit', $step );
		echo '<button type="submit" class="cx-btn cx-btn--ghost" id="cx-wz-exit">' . esc_html( $t['exit'] ) . '</button></form>';
		echo '</div>';
		if ( count( $steps ) > 1 ) {
			$bar = '';
			foreach ( $steps as $i => $n ) {
				$cls  = $n === $step ? ' is-on' : ( $n < $step ? ' is-done' : '' );
				$bar .= sprintf( '<li class="cx-wz__step%1$s"><span class="cx-wz__n">%2$s</span>%3$s</li>', esc_attr( $cls ), $n < $step ? '✓' : esc_html( (string) ( $i + 1 ) ), esc_html( $t[ 'step' . $n ] ) );
			}
			echo '<ol class="cx-wz__steps">' . $bar . '</ol>';
		}
		if ( 1 === $step ) {
			self::step_one( $t );
		} elseif ( 2 === $step ) {
			self::step_two( $t );
		} else {
			self::step_three( $t );
		}
		echo '</div>';
	}

	private static function step_one( array $t ) {
		$shop   = CX_Sidrena_Settings::instance();
		$typed  = CX_Sidrena_Admin::oib_typed();
		$asked  = isset( $_GET['cx_kind'] ) ? CX_Sidrena_Settings::clean_legal_kind( sanitize_key( wp_unslash( $_GET['cx_kind'] ) ) ) : '';
		$kind   = '' !== $asked ? $asked : $shop->legal_kind();
		$number = '' !== $typed ? $typed : (string) $shop->get( 'file_oib', '' );
		$next   = CX_Sidrena_Plugin::woocommerce_active() ? $t['next'] : self::finish_label();
		echo '<div class="cx-card cx-wz__card"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="cx-wz-form-1" novalidate>';
		self::hidden( '1', 1 );
		echo '<button type="submit" class="cx-wz__enter" tabindex="-1" aria-hidden="true">' . esc_html( $next ) . '</button>';
		echo '<input type="hidden" name="cx_kind_shown" value="' . esc_attr( $kind ) . '" />';
		echo '<h2>' . esc_html( $t['h1'] ) . '</h2><p class="cx-wz__lead">' . esc_html( $t['lead1'] ) . '</p>';
		self::shop_fields( $t, $kind, $number );
		echo '<div class="cx-wz__foot">';
		echo '<button type="submit" class="cx-btn cx-btn--ghost" name="cx_skip" value="1" formnovalidate id="cx-wz-skip">' . esc_html( $t['skip'] ) . '</button>';
		echo '<span class="cx-wz__sp"></span>';
		echo '<button type="submit" class="cx-btn cx-btn--pri" id="cx-wz-next">' . esc_html( $next ) . '</button>';
		echo '</div></form></div>';
		echo '<p class="cx-wz__later">' . esc_html( $t['later1'] ) . '</p>';
	}

	private static function step_two( array $t ) {
		$rows    = CX_Sidrena_Dates::rows();
		$state   = CX_Sidrena_Dates::state();
		$busy    = false !== get_option( CX_Sidrena_Dates::PROGRESS_OPTION, false );
		$missing = CX_Sidrena_Fill::candidates( 'all' );
		$all     = self::units_count();
		echo '<div class="cx-card cx-wz__card"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="cx-wz-form-2" novalidate>';
		self::hidden( '2', 2 );
		echo '<h2>' . esc_html( $t['h2'] ) . '</h2><p class="cx-wz__lead">' . esc_html( $t['lead2'] ) . '</p>';
		if ( $busy ) {
			echo '<p class="cx-wz__busy" id="cx-wz-busy">' . esc_html( $t['busy'] ) . '</p>';
		}
		self::dates_table( $t, $rows, $state );
		if ( $missing ) {
			$has = max( 0, $all - count( $missing ) );
			$plan = CX_Sidrena_Fill::plan( 'all' );
			$hand = CX_Sidrena_Fill::guide_line( count( $plan['hand'] ) );
			echo '<h3 class="cx-wz__q">' . esc_html( $t['changed'] ) . '</h3>';
			echo '<p class="cx-wz__lead">' . esc_html( sprintf( __( '%1$d of %2$d products already have a bazna cijena.', 'cx-sidrena' ), $has, $all ) ) . '</p>';
			foreach ( array( 'nisu', 'jesu', 'kasnije' ) as $k ) {
				printf( '<label class="cx-wz__choice"><input type="radio" name="cx_bazne" value="%1$s" /><span><b>%2$s</b><span class="cx-wz__sub">%3$s</span>', esc_attr( $k ), esc_html( $t[ $k ] ), esc_html( 'nisu' === $k ? self::fill_list( $plan['fill'] ) : $t[ $k . 'Sub' ] ) );
				if ( 'nisu' === $k && '' !== $hand ) {
					echo '<span class="cx-wz__sub cx-wz__hand" id="cx-wz-hand">' . esc_html( $hand ) . '</span>';
				}
				if ( 'nisu' === $k ) {
					echo '<span class="cx-wz__consent" id="cx-wz-consent">' . esc_html( $t['consent2'] ) . ' ' . esc_html( sprintf( $t['savedWith'], CX_Sidrena_Fill::clicked_by() ) ) . '</span>';
				}
				echo '</span></label>';
			}
		} else {
			echo '<p class="cx-wz__ok">' . esc_html( $t['allHave'] ) . '</p>';
		}
		echo '<div class="cx-wz__foot"><a class="cx-btn" href="' . esc_url( CX_Sidrena_Admin::url( 'setup', array( 'step' => 1 ) ) ) . '">' . esc_html( $t['back'] ) . '</a><span class="cx-wz__sp"></span>';
		echo '<button type="submit" class="cx-btn cx-btn--pri" id="cx-wz-next">' . esc_html( $t['next'] ) . '</button></div></form></div>';
	}

	public static function shop_fields( array $t, $kind, $number ) {
		$shop = CX_Sidrena_Settings::instance();
		echo '<div class="cx-wz__field"><span class="cx-wz__label" id="cx-wz-kind-label">' . esc_html( $t['runBy'] ) . '</span>';
		echo '<div class="cx-seg cx-wz__kinds" role="radiogroup" aria-labelledby="cx-wz-kind-label">';
		foreach ( self::KINDS as $k ) {
			printf(
				'<label class="cx-seg__item%1$s"><input type="radio" name="cx_legal_kind" value="%2$s"%3$s /> %4$s</label>',
				$k === $kind ? ' is-on' : '',
				esc_attr( $k ),
				checked( $k, $kind, false ),
				esc_html( $t[ $k ] )
			);
		}
		echo '</div></div>';
		echo '<div class="cx-wz__field" id="cx-wz-oib-row"><label class="cx-wz__label" for="cx-wz-oib">' . esc_html( $t[ 'label_' . $kind ] ) . '</label>';
		printf(
			'<input class="cx-in" type="text" id="cx-wz-oib" name="cx_file_oib" value="%1$s" inputmode="numeric" autocomplete="off" placeholder="%2$s" />',
			esc_attr( $number ),
			esc_attr( 'opg' === $kind ? '' : $t[ 'ph_' . $kind ] )
		);
		echo '<div class="cx-wz__msg" id="cx-wz-oib-msg" aria-live="polite"></div>';
		echo '<div class="cx-wz__hint" id="cx-wz-oib-hint"' . ( 'obrt' === $kind ? '' : ' hidden' ) . '>' . esc_html( $t['hint_obrt'] ) . '</div></div>';
		echo '<div class="cx-wz__field"><label class="cx-wz__label" for="cx-wz-adresa">' . esc_html( $t['address'] ) . '</label>';
		printf(
			'<input class="cx-in cx-in--wide" type="text" id="cx-wz-adresa" name="cx_file_adresa" value="%1$s" placeholder="%2$s" />',
			esc_attr( (string) $shop->get( 'file_adresa', '' ) ),
			esc_attr( $shop->default_file_address() )
		);
		echo '<div class="cx-wz__hint">' . esc_html( $t['addressHint'] ) . '</div></div>';
		echo '<div class="cx-wz__file"><div class="cx-wz__file-label">' . esc_html( $t['fileBox'] ) . '</div>';
		echo '<div class="cx-wz__file-name" id="cx-wz-fname">' . esc_html( CX_Sidrena_Archive::instance()->legal_filename() ) . '</div></div>';
	}

	public static function dates_table( array $t, array $rows, array $state ) {
		$choices = array( CX_Sidrena_Dates::CLASS_OTHER, CX_Sidrena_Dates::CLASS_FOOD );
		echo '<table class="cx-wz__dates"><thead><tr><th scope="col">' . esc_html( $t['category'] ) . '</th><th scope="col">' . esc_html( $t['products'] ) . '</th><th scope="col">' . esc_html( $t['dateCol'] ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$id      = (int) $r['term_id'];
			$other   = 0 === $id;
			$name    = $other ? __( 'Other goods', 'cx-sidrena' ) : (string) $r['name'];
			$key     = $other ? 'other' : (string) $id;
			$own     = ! empty( $r['drugi'] );
			$class   = $own ? (string) $r['razred'] : ( in_array( $r['date'], $choices, true ) ? (string) $r['date'] : CX_Sidrena_Dates::CLASS_OTHER );
			$class   = $other ? CX_Sidrena_Dates::CLASS_OTHER : $class;
			$suggest = ! $other && ! empty( $r['set'] ) && in_array( $state['state'], array( 'none', 'suggested' ), true );
			$follows = ! $other && empty( $r['set'] ) && (int) $r['parent'] > 0;
			printf( '<tr class="cx-wz__row" id="cx-wz-row-%1$s" data-key="%1$s" data-parent="%2$s" data-class="%3$s" data-follow="%4$s">', esc_attr( $key ), esc_attr( (string) ( $other ? '' : (int) $r['parent'] ) ), esc_attr( $class ), $follows ? '1' : '0' );
			printf( '<th scope="row" style="padding-left:%1$dpx">%2$s%3$s</th>', 12 + 22 * (int) $r['depth'], esc_html( $name ), $suggest ? ' <span class="cx-wz__tag">' . esc_html( $t['suggested'] ) . '</span>' : '' );
			echo '<td class="cx-wz__count">' . esc_html( (string) (int) $r['count'] ) . '</td><td><div class="cx-seg cx-wz__dateseg">';
			foreach ( $choices as $c ) {
				printf(
					'<label class="cx-seg__item%1$s"><input type="radio" name="cx_pick[%2$s]" value="%3$s"%4$s /> %5$s</label>',
					! $own && $c === $r['date'] ? ' is-on' : '',
					esc_attr( $key ),
					esc_attr( $c ),
					checked( ! $own && $c === $r['date'], true, false ),
					esc_html( CX_Sidrena_Money::customer_date( $c ) )
				);
			}
			printf( '<label class="cx-seg__item%1$s"><input type="radio" name="cx_pick[%2$s]" value="drugi"%3$s /> %4$s</label>', $own ? ' is-on' : '', esc_attr( $key ), checked( $own, true, false ), esc_html( $t['ownDate'] ) );
			echo '</div>';
			printf(
				'<div class="cx-wz__own"%1$s><input class="cx-in" type="text" name="cx_own[%2$s]" value="%3$s" placeholder="%4$s" aria-label="%5$s" /><input type="hidden" name="cx_razred[%2$s]" value="%6$s" /><div class="cx-wz__hint">%7$s</div><div class="cx-wz__msg" aria-live="polite"></div></div>',
				$own ? '' : ' hidden',
				esc_attr( $key ),
				esc_attr( $own ? CX_Sidrena_Money::customer_date( (string) $r['date'] ) : '' ),
				esc_attr( $t['ownPh'] ),
				esc_attr( $t['ownDate'] ),
				esc_attr( $class ),
				esc_html( $t['ownHelp'] )
			);
			echo '</td></tr>';
		}
		echo '</tbody></table><p class="cx-wz__hint">' . esc_html( $t['under2'] ) . '</p>';
	}

	private static function step_three( array $t ) {
		$shop  = CX_Sidrena_Settings::instance();
		$badge = class_exists( 'CX_Sidrena_Badge' ) ? CX_Sidrena_Badge::mode() : 'akcija';
		$n30   = function_exists( 'cx_sidrena_n30_display_enabled' ) && cx_sidrena_n30_display_enabled();
		$has   = '' !== $shop->legal_id();
		$word  = in_array( $shop->legal_kind(), array( 'obrt', 'opg' ), true ) ? $t['wordMb'] : $t['wordOib'];
		$bazne = isset( $_GET['bazne'] ) && 'uvoz' === $_GET['bazne'];
		echo '<div class="cx-card cx-wz__card cx-wz__card--wide"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="cx-wz-form-3" novalidate>';
		self::hidden( '3', 3 );
		if ( $bazne ) {
			echo '<input type="hidden" name="cx_bazne" value="uvoz" />';
		}
		echo '<h2>' . esc_html( $t['h3'] ) . '</h2><p class="cx-wz__lead">' . esc_html( $t['lead3'] ) . '</p><div class="cx-wz__cols"><div>';
		echo '<div class="cx-wz__field"><label class="cx-wz__label" for="cx-wz-prefix">' . esc_html( $t['label'] ) . '</label>';
		printf( '<input class="cx-in" type="text" id="cx-wz-prefix" name="cx_prefix" value="%s" />', esc_attr( (string) $shop->get( 'prefix', '' ) ) );
		echo '<div class="cx-wz__hint">' . esc_html( $t['labelHint'] ) . '</div></div>';
		echo '<div class="cx-wz__field"><span class="cx-wz__label">' . esc_html( $t['badge'] ) . '</span><div class="cx-seg">';
		foreach ( array( 'percent' => $t['percent'], 'akcija' => $t['akcija'], 'hide' => $t['hide'] ) as $k => $label ) {
			printf( '<label class="cx-seg__item%1$s"><input type="radio" name="cx_badge" value="%2$s"%3$s /> %4$s</label>', $k === $badge ? ' is-on' : '', esc_attr( $k ), checked( $k, $badge, false ), esc_html( $label ) );
		}
		echo '</div><div class="cx-wz__hint">' . esc_html( $t['badgeHint'] ) . '</div></div>';
		echo '<div class="cx-wz__field"><span class="cx-wz__label">' . esc_html( $t['n30'] ) . '</span><input type="hidden" name="cx_n30_present" value="1" />';
		printf( '<label class="cx-wz__switch"><input type="checkbox" name="cx_n30" value="1" id="cx-wz-n30"%1$s /> %2$s</label>', checked( $n30, true, false ), esc_html( $t['n30Show'] ) );
		echo '<div class="cx-wz__hint">' . esc_html( $t['n30Hint'] ) . '</div></div>';
		echo '<p class="cx-wz__hint">' . esc_html( $t['more3'] ) . '</p></div>';
		echo '<div id="cx-wz-preview" class="cx-wz__preview"></div></div>';
		echo '<div class="cx-wz__foot"><a class="cx-btn" href="' . esc_url( CX_Sidrena_Admin::url( 'setup', array( 'step' => self::step( 2 ) === 2 ? 2 : 1 ) ) ) . '">' . esc_html( $t['back'] ) . '</a><span class="cx-wz__sp"></span>';
		echo '<span class="cx-wz__note">' . esc_html( $has ? $t['then'] : sprintf( $t['whenId'], $word ) ) . '</span>';
		echo '<button type="submit" class="cx-btn cx-btn--pri" id="cx-wz-finish">' . esc_html( self::finish_label() ) . '</button></div></form></div>';
	}

	private static function finish_label() {
		return __( 'Finish setup', 'cx-sidrena' );
	}

	private static function units_count() {
		global $wpdb;
		$grouping = "SELECT tr.object_id FROM {$wpdb->term_relationships} tr
			JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_type'
			JOIN {$wpdb->terms} t ON t.term_id = tt.term_id AND t.slug IN ('variable','grouped')";
		$n = $wpdb->get_var(
			"SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p
			LEFT JOIN {$wpdb->posts} par ON par.ID = p.post_parent
			JOIN {$wpdb->postmeta} reg ON reg.post_id = p.ID AND reg.meta_key = '_regular_price' AND TRIM( reg.meta_value ) <> ''
			WHERE p.post_status = 'publish'
			AND ( ( p.post_type = 'product' AND p.ID NOT IN ( $grouping ) )
				OR ( p.post_type = 'product_variation' AND par.post_status = 'publish' ) )"
		);

		return (int) $n;
	}

	private static function fill_list( array $ids ) {
		$parts = array();
		foreach ( array_slice( $ids, 0, 10 ) as $id ) {
			$product = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;
			if ( $product ) {
				$amount  = CX_Sidrena_Fill::bazna_for( $id, $product )['amount'];
				$price   = html_entity_decode( wp_strip_all_tags( wc_price( (float) $amount ) ), ENT_QUOTES, 'UTF-8' );
				$parts[] = $product->get_name() . ' ' . $price;
			}
		}

		return implode( ' · ', $parts ) . ( count( $ids ) > 10 ? ' …' : '' );
	}

	private static function hidden( $what, $step ) {
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
		echo '<input type="hidden" name="cx_step" value="' . esc_attr( (string) $what ) . '" />';
		echo '<input type="hidden" name="cx_at" value="' . esc_attr( (string) $step ) . '" />';
		wp_nonce_field( self::ACTION, 'cx_setup_nonce', false );
	}

	public static function handle() {
		if ( false === CX_Sidrena_Plugin::current_user_can_manage() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'default' ), '', array( 'response' => 403 ) );
		}
		$what  = isset( $_POST['cx_step'] ) ? sanitize_key( wp_unslash( $_POST['cx_step'] ) ) : '';
		$at    = self::step( isset( $_POST['cx_at'] ) ? sanitize_key( wp_unslash( $_POST['cx_at'] ) ) : '1' );
		$nonce = isset( $_POST['cx_setup_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['cx_setup_nonce'] ) ) : '';
		$kind  = isset( $_POST['cx_legal_kind'] ) ? CX_Sidrena_Settings::clean_legal_kind( sanitize_key( wp_unslash( $_POST['cx_legal_kind'] ) ) ) : '';
		$raw   = isset( $_POST['cx_file_oib'] ) ? sanitize_text_field( wp_unslash( $_POST['cx_file_oib'] ) ) : '';
		$skip  = isset( $_POST['cx_skip'] );
		$t = self::texts();
		if ( ! wp_verify_nonce( $nonce, self::ACTION ) ) {
			$args = array( 'step' => $at );
			if ( '1' === $what && ! $skip ) {
				$args['cx_oib_typed'] = self::cut( $raw );
				$args['cx_kind']      = $kind;
			}
			CX_Sidrena_Admin::back( 'setup', $args, array( 'bad', $t['expired'], 'cx-wz-oib-row' ) );
		}
		if ( 'exit' === $what ) {
			self::later( $at );
			wp_safe_redirect( self::first_screen(), 302 );
			exit;
		}
		if ( '1' === $what ) {
			self::save_one( $t, $kind, $raw, $skip );
		}
		if ( '2' === $what ) {
			self::save_two( $t );
		}
		self::finish( $t );
	}

	private static function save_one( array $t, $kind, $raw, $skip ) {
		$next = self::next( 1 );
		if ( $skip ) {
			self::later( 0 === $next ? 1 : $next );
			wp_safe_redirect( 0 === $next ? self::first_screen() : CX_Sidrena_Admin::url( 'setup', array( 'step' => $next ) ), 302 );
			exit;
		}
		$shop  = CX_Sidrena_Settings::instance();
		$check = CX_Sidrena_Settings::check_legal_id( $raw, '' !== $kind ? $kind : ( $shop->legal_kind_chosen() ? $shop->legal_kind() : '' ) );
		if ( CX_Sidrena_Settings::LEGAL_ID_REFUSED === $check['status'] ) {
			$why = array(
				'digits'      => $t['digits'],
				'oib'         => $t['oibBad'],
				'oib_fizicka' => $t['fizicka'],
			);
			CX_Sidrena_Admin::back(
				'setup',
				array( 'step' => 1, 'cx_oib_typed' => self::cut( $raw ), 'cx_kind' => $kind ),
				array( 'bad', isset( $why[ $check['reason'] ] ) ? $why[ $check['reason'] ] : $t['oibBad'], 'cx-wz-oib-row' )
			);
		}
		$adresa  = isset( $_POST['cx_file_adresa'] ) ? sanitize_text_field( wp_unslash( $_POST['cx_file_adresa'] ) ) : (string) $shop->get( 'file_adresa', '' );
		$shown = isset( $_POST['cx_kind_shown'] ) ? CX_Sidrena_Settings::clean_legal_kind( sanitize_key( wp_unslash( $_POST['cx_kind_shown'] ) ) ) : '';
		$chosen = '' !== $kind && ( $shop->legal_kind_chosen() || $kind !== $shown || 'done' !== CX_Sidrena_Setup::state()['state'] );
		$same   = CX_Sidrena_Settings::clean_legal_id( $raw ) === CX_Sidrena_Settings::clean_legal_id( (string) $shop->get( 'file_oib', '' ) )
			&& $adresa === (string) $shop->get( 'file_adresa', '' )
			&& ( ! $chosen || ( $shop->legal_kind_chosen() && $kind === $shop->legal_kind() ) );
		if ( ! $same ) {
			$payload = array(
				'file_oib'    => $raw,
				'file_adresa' => $adresa,
			);
			if ( $chosen ) {
				$payload[ CX_Sidrena_Settings::LEGAL_KIND_KEY ] = $kind;
			}
			$shop->save( $payload );
		}
		if ( 0 === $next ) {
			self::finish( $t );
		}
		self::later( $next );
		wp_safe_redirect( CX_Sidrena_Admin::url( 'setup', array( 'step' => $next ) ), 302 );
		exit;
	}

	public static function dates_from_post() {
		$pick = isset( $_POST['cx_pick'] ) && is_array( $_POST['cx_pick'] ) ? wp_unslash( $_POST['cx_pick'] ) : array();
		$own  = isset( $_POST['cx_own'] ) && is_array( $_POST['cx_own'] ) ? wp_unslash( $_POST['cx_own'] ) : array();
		$cls  = isset( $_POST['cx_razred'] ) && is_array( $_POST['cx_razred'] ) ? wp_unslash( $_POST['cx_razred'] ) : array();
		$dates  = array();
		$razred = array();
		foreach ( $pick as $key => $value ) {
			$key   = 'other' === $key ? 'other' : (string) absint( $key );
			$value = sanitize_text_field( (string) $value );
			if ( 'drugi' === $value ) {
				$typed = isset( $own[ $key ] ) ? trim( sanitize_text_field( (string) $own[ $key ] ) ) : '';
				if ( '' === $typed ) {
					return $key;
				}
				$value = $typed;
				$given = isset( $cls[ $key ] ) ? sanitize_text_field( (string) $cls[ $key ] ) : '';
				if ( 'other' !== $key && in_array( $given, array( CX_Sidrena_Dates::CLASS_FOOD, CX_Sidrena_Dates::CLASS_OTHER ), true ) ) {
					$razred[ $key ] = $given;
				}
			}
			if ( 'other' === $key ) {
				$_POST['cx_dates_other'] = $value;
			} else {
				$dates[ $key ] = $value;
			}
		}
		$_POST['cx_dates']  = $dates;
		$_POST['cx_razred'] = $razred;

		return null;
	}

	private static function save_two( array $t ) {
		if ( ! in_array( 2, self::steps(), true ) ) {
			wp_safe_redirect( CX_Sidrena_Admin::url( 'setup', array( 'step' => 3 ) ), 302 );
			exit;
		}
		$args = array( 'step' => 3 );
		if ( false === get_option( CX_Sidrena_Dates::PROGRESS_OPTION, false ) ) {
			$empty = self::dates_from_post();
			if ( null !== $empty ) {
				CX_Sidrena_Admin::back( 'setup', array( 'step' => 2 ), array( 'bad', $t['ownEmpty'], 'cx-wz-row-' . $empty ) );
			}
			$bazne = isset( $_POST['cx_bazne'] ) ? sanitize_key( wp_unslash( $_POST['cx_bazne'] ) ) : '';
			if ( isset( $_POST['cx_dates_other'] ) ) {
				$saved = CX_Sidrena_Admin_Save::instance()->save_dates();
				if ( is_wp_error( $saved ) ) {
					$near = 'cx-wz-dates';
					$data = $saved->get_error_data();
					if ( is_array( $data ) && isset( $data['term'] ) ) {
						$near = 'cx-wz-row-' . ( 0 === (int) $data['term'] ? 'other' : (int) $data['term'] );
					}
					CX_Sidrena_Admin::back( 'setup', array( 'step' => 2 ), array( 'bad', $saved->get_error_message(), $near ) );
				}
			}
			if ( 'nisu' === $bazne && CX_Sidrena_Fill::candidates( 'all' ) ) {
				$job = CX_Sidrena_Fill::start( 'all', array( 'clicked' => CX_Sidrena_Fill::clicked( $t['consent2'], $t['nisu'] ), 'via' => 'status' ) );
				if ( is_wp_error( $job ) && 'nothing' !== $job->get_error_code() ) {
					self::later( 3 );
					CX_Sidrena_Admin::back( 'setup', $args, array( 'warn', $job->get_error_message(), '' ) );
				}
			}
			if ( 'jesu' === $bazne ) {
				$args['bazne'] = 'uvoz';
			}
		}
		self::later( 3 );
		wp_safe_redirect( CX_Sidrena_Admin::url( 'setup', $args ), 302 );
		exit;
	}

	private static function finish( array $t ) {
		$shop = CX_Sidrena_Settings::instance();
		if ( CX_Sidrena_Plugin::woocommerce_active() && isset( $_POST['cx_n30_present'] ) ) {
			$payload = array();
			$prefix  = isset( $_POST['cx_prefix'] ) ? sanitize_text_field( wp_unslash( $_POST['cx_prefix'] ) ) : (string) $shop->get( 'prefix', '' );
			if ( $prefix !== (string) $shop->get( 'prefix', '' ) ) {
				$payload['prefix'] = $prefix;
			}
			if ( isset( $_POST['cx_badge'] ) && class_exists( 'CX_Sidrena_Badge' ) ) {
				$badge  = sanitize_key( wp_unslash( $_POST['cx_badge'] ) );
				$stored = (string) $shop->get( CX_Sidrena_Badge::SETTING, '' );
				if ( in_array( $badge, CX_Sidrena_Badge::MODES, true ) && $badge !== $stored && ( '' !== $stored || CX_Sidrena_Badge::default_mode() !== $badge ) ) {
					$payload[ CX_Sidrena_Badge::SETTING ] = $badge;
				}
			}
			if ( $payload ) {
				$shop->save( $payload );
			}
			$n30 = isset( $_POST['cx_n30'] );
			if ( function_exists( 'cx_sidrena_n30_display_enabled' ) && cx_sidrena_n30_display_enabled() !== $n30 ) {
				update_option( 'cx_sidrena_n30_display', $n30 ? 'yes' : 'no', true );
			}
		}
		$bazne = isset( $_POST['cx_bazne'] ) && 'uvoz' === $_POST['cx_bazne'];
		if ( 'done' !== CX_Sidrena_Setup::state()['state'] ) {
			CX_Sidrena_Setup::set( 'done', self::step( 3 ) );
		}
		$has  = '' !== $shop->legal_id();
		$word = in_array( $shop->legal_kind(), array( 'obrt', 'opg' ), true ) ? $t['wordMb'] : $t['wordOib'];
		if ( $bazne && CX_Sidrena_Plugin::woocommerce_active() && CX_Sidrena_Fill::candidates( 'all' ) ) {
			if ( $has ) {
				$publisher = CX_Sidrena_Export::instance();
				$publisher->queue_public_xml();
			}
			CX_Sidrena_Admin::back( 'import', array( 'mode' => 'bazne' ), array( 'ok', $t['doneImport'], '' ) );
		}
		if ( ! $has ) {
			CX_Sidrena_Admin::back( CX_Sidrena_Plugin::woocommerce_active() ? 'status' : 'pricelist', array(), array( 'warn', sprintf( $t['doneWaits'], $word ), '' ) );
		}
		$back  = CX_Sidrena_Admin::url( 'setup', array( 'step' => self::step( 3 ), 'cx_built' => '1' ) );
		$front = CX_Sidrena_Export::front_build_url( $back, 'sidrena_xml' );
		if ( '' !== $front ) {
			wp_safe_redirect( $front );
			exit;
		}
		wp_safe_redirect( add_query_arg( 'sidrena_xml', CX_Sidrena_Export::instance()->owner_build(), $back ) );
		exit;
	}

	private static function first_screen() {
		return CX_Sidrena_Admin::url( CX_Sidrena_Plugin::woocommerce_active() ? 'status' : 'pricelist' );
	}

	private static function cut( $raw ) {
		return function_exists( 'mb_substr' ) ? mb_substr( (string) $raw, 0, 40, 'UTF-8' ) : substr( (string) $raw, 0, 40 );
	}

	public static function texts() {
		return array(
			'title'        => __( 'Setup', 'cx-sidrena' ),
			'sub'          => sprintf( __( 'Cx-sidrena %s · first start', 'cx-sidrena' ), CX_SIDRENA_VERSION ),
			'exit'         => __( "Exit, I'll continue later", 'cx-sidrena' ),
			'step1'        => __( 'Shop', 'cx-sidrena' ),
			'step2'        => __( 'Dates and bazna cijena', 'cx-sidrena' ),
			'step3'        => __( 'How customers see it', 'cx-sidrena' ),
			'next'         => __( 'Next step', 'cx-sidrena' ),
			'back'         => __( 'Back', 'cx-sidrena' ),
			'skip'         => __( 'Skip for now', 'cx-sidrena' ),
			'h1'           => __( 'Whose price list is this?', 'cx-sidrena' ),
			'lead1'        => __( 'Under the Pravilnik o načinu objave cjenika proizvoda, the name of every price list file must contain your identification number and the address of the place of sale. Without it, the price list is not published.', 'cx-sidrena' ),
			'runBy'        => __( 'The shop is run by', 'cx-sidrena' ),
			'tvrtka'       => __( 'Company (d.o.o., j.d.o.o.)', 'cx-sidrena' ),
			'obrt'         => __( 'Craft', 'cx-sidrena' ),
			'opg'          => __( 'Family farm', 'cx-sidrena' ),
			'label_tvrtka' => __( "Company's OIB", 'cx-sidrena' ),
			'label_obrt'   => __( 'Registration number of the craft (MBO)', 'cx-sidrena' ),
			'label_opg'    => __( 'Registration number of the family farm (MIBPG)', 'cx-sidrena' ),
			'ph_tvrtka'    => __( '11 digits', 'cx-sidrena' ),
			'ph_obrt'      => __( '8 digits', 'cx-sidrena' ),
			'hint_obrt'    => __( 'It is on the extract from the Craft Register, and you can also find it at pretrazivac-obrta.gov.hr.', 'cx-sidrena' ),
			'address'      => __( 'Address of the place of sale', 'cx-sidrena' ),
			'addressHint'  => __( 'Taken from the WooCommerce settings. Street and town.', 'cx-sidrena' ),
			'fileBox'      => __( "This is what today's price list file will be called", 'cx-sidrena' ),
			'later1'       => __( 'You can change all of this later in Settings → Basic.', 'cx-sidrena' ),
			'digits'       => __( 'Enter digits only.', 'cx-sidrena' ),
			'oibOk'        => __( '✓ The check digit is correct.', 'cx-sidrena' ),
			'oibBad'       => __( 'The check digit does not match. Check the number.', 'cx-sidrena' ),
			'oibLen'       => __( 'An OIB has 11 digits.', 'cx-sidrena' ),
			'mboOk'        => __( '✓ The registration number has 8 digits.', 'cx-sidrena' ),
			'mboBad'       => __( 'The registration number of a craft has 8 digits, but the check digit does not match. Check the number.', 'cx-sidrena' ),
			'mboLen'       => __( 'The registration number of a craft has 8 digits.', 'cx-sidrena' ),
			'fizicka'      => __( 'This is an OIB. For a trader who is a natural person, the Pravilnik requires the registration number, not the OIB.', 'cx-sidrena' ),
			'mibpgOk'      => __( '✓ The number is entered.', 'cx-sidrena' ),
			'mibpgLen'     => __( 'Check the registration number.', 'cx-sidrena' ),
			'needOib'      => __( 'Enter the OIB, or click “Skip for now”.', 'cx-sidrena' ),
			'needMb'       => __( 'Enter the registration number, or click “Skip for now”.', 'cx-sidrena' ),
			'expired'      => __( 'The page was open too long. Check what you entered and click again.', 'cx-sidrena' ),
			'h2'           => __( 'On which day is your bazna cijena?', 'cx-sidrena' ),
			'lead2'        => __( 'For food, drinks, cosmetics, cleaning products, toiletries and household products it is 2.5.2025., for other goods and services 10.9.2026. We suggested the date from the name of the category. Check it.', 'cx-sidrena' ),
			'busy'         => __( 'The dates are being taken from your data…', 'cx-sidrena' ),
			'category'     => __( 'Category', 'cx-sidrena' ),
			'products'     => __( 'Products', 'cx-sidrena' ),
			'dateCol'      => __( 'Date of the bazna cijena', 'cx-sidrena' ),
			'suggested'    => __( 'suggested', 'cx-sidrena' ),
			'ownDate'      => __( 'Another date', 'cx-sidrena' ),
			'ownPh'        => __( 'e.g. 1.12.2026.', 'cx-sidrena' ),
			'ownHelp'      => __( 'E.g. the day you started selling this category.', 'cx-sidrena' ),
			'ownOk'        => __( '✓ Products of this category: %s', 'cx-sidrena' ),
			'ownForm'      => __( 'Enter the date like this: 1.12.2026.', 'cx-sidrena' ),
			'ownEmpty'     => __( 'Enter a date or choose one of those offered.', 'cx-sidrena' ),
			'under2'       => __( 'A product added to the shop after that date gets the day it was added. If you started offering it on another day, change the date on the product. A category you offer only from later: Another date.', 'cx-sidrena' ),
			'changed'      => __( 'Have the prices changed since that day?', 'cx-sidrena' ),
			'nisu'         => __( 'No. The bazna cijena is today\'s regular price.', 'cx-sidrena' ),
			'jesu'         => __( 'Yes. I will import the bazna cijena values from a file.', 'cx-sidrena' ),
			'jesuSub'      => __( 'After the guide, Import opens: a template, a preview of every change and a confirmation before anything is written.', 'cx-sidrena' ),
			'kasnije'      => __( 'I will decide later.', 'cx-sidrena' ),
			'kasnijeSub'   => __( 'The products stay on Status.', 'cx-sidrena' ),
			'consent2'     => __( 'By this choice you confirm, on behalf of the shop owner, that each product\'s regular price was its price on its bazna cijena date, and for a product that was on sale then, the price the Pravilnik requires for that case.', 'cx-sidrena' ),
			'savedWith'    => __( 'Saved with the price: %s, today.', 'cx-sidrena' ),
			'allHave'      => __( '✓ Every product already has a bazna cijena.', 'cx-sidrena' ),
			'h3'           => __( 'This is how customers see your prices', 'cx-sidrena' ),
			'lead3'        => __( 'The preview is a real product from your shop, with your theme. Change what you like and see at once how it looks.', 'cx-sidrena' ),
			'label'        => __( 'Label next to the bazna cijena', 'cx-sidrena' ),
			'labelHint'    => __( 'The date is added by itself, for each product.', 'cx-sidrena' ),
			'badge'        => __( 'Badge on a product on sale', 'cx-sidrena' ),
			'percent'      => __( 'Percent', 'cx-sidrena' ),
			'akcija'       => __( '“Akcija”', 'cx-sidrena' ),
			'hide'         => __( 'No badge', 'cx-sidrena' ),
			'badgeHint'    => __( 'The percent is counted from the regular price.', 'cx-sidrena' ),
			'n30'          => __( 'Lowest price in the 30 days before the discount', 'cx-sidrena' ),
			'n30Show'      => __( 'Show on products on sale', 'cx-sidrena' ),
			'n30Hint'      => __( 'The law requires it for goods on sale, except for perishable goods and goods that expire soon.', 'cx-sidrena' ),
			'more3'        => __( 'The colour, the date format and the explanation next to the price are in Settings → Appearance.', 'cx-sidrena' ),
			'then'         => __( 'Then we build the first price list.', 'cx-sidrena' ),
			'whenId'       => __( 'The price list is built once you enter %s.', 'cx-sidrena' ),
			'wordOib'      => __( 'the OIB', 'cx-sidrena' ),
			'wordMb'       => __( 'the registration number', 'cx-sidrena' ),
			'donePub'      => __( 'Setup is finished. The price list is published.', 'cx-sidrena' ),
			'doneWaits'    => __( 'Setup is saved. The price list waits for %s.', 'cx-sidrena' ),
			'doneImport'   => __( 'Setup is finished. Now import the bazna cijena values.', 'cx-sidrena' ),
			'doneFail'     => __( 'Setup is finished, but the price list was not built. Status says why.', 'cx-sidrena' ),
		);
	}

	public static function steps() {
		if ( false === CX_Sidrena_Plugin::woocommerce_active() ) {
			return array( 1 );
		}

		return 'done' === CX_Sidrena_Setup::state()['state'] ? array( 1, 3 ) : array( 1, 2, 3 );
	}

	public static function step( $asked ) {
		$steps = self::steps();
		$n     = max( 1, min( 3, (int) $asked ) );
		foreach ( $steps as $s ) {
			if ( $s >= $n ) {
				return $s;
			}
		}

		return (int) end( $steps );
	}

	private static function next( $n ) {
		foreach ( self::steps() as $s ) {
			if ( $s > $n ) {
				return $s;
			}
		}

		return 0;
	}

	private static function later( $step ) {
		if ( in_array( CX_Sidrena_Setup::state()['state'], array( 'open', 'later' ), true ) ) {
			CX_Sidrena_Setup::set( 'later', (int) $step );
		}
	}
}
