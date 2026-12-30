<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Admin_Settings {

	const SECTIONS = array( 'basic', 'appearance', 'advanced' );

	public static function register() {
		foreach ( array_merge( array( '' ), self::SECTIONS ) as $section ) {
			CX_Sidrena_Admin::register_screen( 'settings', $section, array( __CLASS__, 'render' ) );
		}
		$here = isset( $_GET['page'], $_GET['tab'] ) && 'sidrena-cijena' === $_GET['page'] && 'settings' === $_GET['tab'];
		if ( $here ) {
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ), 21 );
		}
	}

	public static function part( $section ) {
		return in_array( $section, self::SECTIONS, true ) ? $section : 'basic';
	}

	public static function enqueue() {
		if ( false === CX_Sidrena_Plugin::current_user_can_manage() ) {
			return;
		}
		CX_Sidrena_Admin_Setup::enqueue();
		wp_enqueue_style( 'cx-sidrena-admin-settings', CX_SIDRENA_URL . 'assets/css/admin-settings.css', array( 'cx-sidrena-admin-ui' ), CX_SIDRENA_VERSION );
		wp_enqueue_script( 'cx-sidrena-admin-settings', CX_SIDRENA_URL . 'assets/js/admin-settings.js', array( 'cx-sidrena-admin-ui' ), CX_SIDRENA_VERSION, true );
		wp_add_inline_script( 'cx-sidrena-admin-settings', 'window.cxSettings = ' . wp_json_encode( self::script_data(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';', 'before' );
	}

	private static function script_data() {
		$part  = self::part( isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '' );
		$links = CX_Sidrena_Admin_Status::report_links();
		$data  = array(
			'ajax'  => admin_url( 'admin-ajax.php' ),
			'mail'  => array(
				'action' => CX_Sidrena_Monitor::TEST_ACTION,
				'nonce'  => wp_create_nonce( CX_Sidrena_Monitor::TEST_ACTION ),
			),
			'tell'  => isset( $links['bug']['url'] ) ? (string) $links['bug']['url'] : '',
			'texts' => array(
				'sending'  => __( 'Sending…', 'cx-sidrena' ),
				'ok'       => __( "✓ Sent to %1\$s at %2\$s. If it doesn't arrive in a few minutes, check the spam folder too.", 'cx-sidrena' ),
				'fail'     => __( 'The mail did not go out: WordPress could not send it. The site usually needs a plugin for sending mail (SMTP), e.g. WP Mail SMTP.', 'cx-sidrena' ),
				'failTell' => __( 'Tell us if you need help.', 'cx-sidrena' ),
				'wait'     => __( 'Wait half a minute, then try again.', 'cx-sidrena' ),
				'close'    => __( 'Close', 'cx-sidrena' ),
				'sample'   => __( 'Sample email', 'cx-sidrena' ),
				'late'     => __( 'Price list not published', 'cx-sidrena' ),
				'outside'  => __( "Customers can't open it", 'cx-sidrena' ),
				'from'     => __( 'From', 'cx-sidrena' ),
				'to'       => __( 'To', 'cx-sidrena' ),
				'subject'  => __( 'Subject', 'cx-sidrena' ),
				'note'     => __( 'Your WordPress sends it, not us. If the site has a plugin for sending mail (SMTP), the mail goes through it and from the address set there.', 'cx-sidrena' ),
			),
		);
		if ( 'basic' === $part ) {
			$data['samples'] = array(
				'late'    => CX_Sidrena_Monitor::sample( 'late' ),
				'outside' => CX_Sidrena_Monitor::sample( 'outside' ),
			);
			$data['goesTo'] = CX_Sidrena_Monitor::goes_to_lines();
		}

		return $data;
	}

	public static function render( $section = '' ) {
		$part   = self::part( $section );
		$labels = array(
			'basic'      => __( 'Basic', 'cx-sidrena' ),
			'appearance' => __( 'Appearance', 'cx-sidrena' ),
			'advanced'   => __( 'Advanced', 'cx-sidrena' ),
		);
		echo '<div class="cx-set" id="cx-set">';
		echo '<nav class="cx-set__side" aria-label="' . esc_attr__( 'Settings', 'cx-sidrena' ) . '"><ul class="cx-set__menu">';
		foreach ( $labels as $key => $label ) {
			printf(
				'<li><a class="cx-set__link%1$s" href="%2$s"%3$s>%4$s</a></li>',
				$key === $part ? ' is-on' : '',
				esc_url( CX_Sidrena_Admin::url( 'settings', array( 'section' => $key ) ) ),
				$key === $part ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</ul><p class="cx-set__about">' . esc_html__( 'Basic is what the legal price list needs. Appearance is what customers see.', 'cx-sidrena' ) . '</p></nav>';
		echo '<div class="cx-set__body">';
		call_user_func( array( __CLASS__, 'part_' . $part ) );
		echo '</div></div>';
	}

	private static function form_open( $part ) {
		printf( '<form method="post" action="%1$s" class="cx-set__form" id="cx-set-%2$s" data-cx-form novalidate>', esc_url( CX_Sidrena_Admin::url( 'settings', array( 'section' => $part ) ) ), esc_attr( $part ) );
		wp_nonce_field( 'cx_sidrena_settings', 'cx_sidrena_settings_nonce' );
		echo '<input type="hidden" name="sidrena_cijena_action" value="save_main_settings" />';
		echo '<input type="hidden" name="cx_part" value="' . esc_attr( $part ) . '" />';
	}

	private static function form_close() {
		echo '<div class="cx-savebar" hidden><span class="cx-savebar__text">' . esc_html__( 'You have unsaved changes.', 'cx-sidrena' ) . '</span>';
		echo '<button type="button" class="cx-btn" data-cx-discard>' . esc_html__( 'Discard', 'cx-sidrena' ) . '</button>';
		echo '<button type="submit" class="cx-btn cx-btn--pri">' . esc_html__( 'Save', 'cx-sidrena' ) . '</button></div>';
		echo '</form>';
	}

	private static function part_basic() {
		$t    = CX_Sidrena_Admin_Setup::texts();
		$shop = CX_Sidrena_Settings::instance();
		$typed  = CX_Sidrena_Admin::oib_typed();
		$asked  = isset( $_GET['cx_kind'] ) ? CX_Sidrena_Settings::clean_legal_kind( sanitize_key( wp_unslash( $_GET['cx_kind'] ) ) ) : '';
		$mon_in = isset( $_GET['cx_mon_typed'] ) ? sanitize_text_field( wp_unslash( $_GET['cx_mon_typed'] ) ) : null;
		$kind   = '' !== $asked ? $asked : $shop->legal_kind();
		$number = '' !== $typed ? $typed : (string) $shop->get( 'file_oib', '' );
		self::form_open( 'basic' );
		if ( '' !== trim( (string) $shop->get( 'file_adresa', '' ) ) ) {
			$t['addressHint'] = __( 'Street and town, for the name of the price list file.', 'cx-sidrena' );
		}

		echo '<h3 class="cx-set__h">' . esc_html__( 'Shop', 'cx-sidrena' ) . '</h3><div class="cx-card cx-set__card" id="cx-set-oib-row">';
		self::shop_notice();
		echo '<input type="hidden" name="cx_kind_shown" value="' . esc_attr( $kind ) . '" />';
		CX_Sidrena_Admin_Setup::shop_fields( $t, $kind, $number );
		echo '</div>';

		if ( CX_Sidrena_Plugin::woocommerce_active() && class_exists( 'CX_Sidrena_Dates' ) ) {
			$busy = false !== get_option( CX_Sidrena_Dates::PROGRESS_OPTION, false );
			echo '<h3 class="cx-set__h" id="cx-set-dates">' . esc_html__( 'Bazna cijena dates', 'cx-sidrena' ) . '</h3><div class="cx-card cx-set__card">';
			if ( $busy ) {
				echo '<p class="cx-wz__busy" id="cx-wz-busy">' . esc_html( $t['busy'] ) . ' ' . esc_html__( 'You can change the dates once this is finished. Refresh the page in a minute.', 'cx-sidrena' ) . '</p>';
				echo '<fieldset disabled class="cx-set__busy">';
			}
			CX_Sidrena_Admin_Setup::dates_table( $t, CX_Sidrena_Dates::rows(), CX_Sidrena_Dates::state() );
			if ( $busy ) {
				echo '</fieldset>';
			}
			echo '<p class="cx-wz__hint">' . esc_html__( 'Applies to products that get a bazna cijena from now on. Products that have one keep their date.', 'cx-sidrena' ) . '</p></div>';
		}

		echo '<h3 class="cx-set__h">' . esc_html__( 'On the shop', 'cx-sidrena' ) . '</h3><div class="cx-rows">';
		self::switch_row( 'cx_cjenik_link', 'no' !== $shop->get( 'cjenik_link' ), __( 'The "Cjenik" link at the bottom of every page', 'cx-sidrena' ), __( 'So inspectors and price comparison services find your price list more easily.', 'cx-sidrena' ) );
		echo '</div>';

		self::notifications( $mon_in );
		self::form_close();
	}

	private static function shop_notice() {
		$number = CX_Sidrena_Admin::oib_notice();
		if ( null !== $number ) {
			printf( '<p class="cx-wz__msg is-%1$s cx-set__said">%2$s</p>', 'warning' === $number[0] ? 'warn' : 'bad', esc_html( $number[1] ) );
		}
		if ( isset( $_GET['cx_built'] ) ) {
			$ok   = isset( $_GET['sidrena_xml'] ) && '1' === sanitize_key( wp_unslash( $_GET['sidrena_xml'] ) );
			$said = $ok ? array( 'ok', __( 'Saved. The price list is published.', 'cx-sidrena' ) . CX_Sidrena_Admin::fallback_text() ) : CX_Sidrena_Admin::xml_notice();
			if ( null !== $said ) {
				$tone = array(
					'ok'      => ' is-ok',
					'success' => ' is-ok',
					'error'   => ' is-bad',
					'warning' => ' is-warn',
				);
				printf( '<p class="cx-wz__msg%1$s cx-set__said" role="status">%2$s</p>', esc_attr( isset( $tone[ $said[0] ] ) ? $tone[ $said[0] ] : '' ), esc_html( $said[1] ) );
			}
		}
	}

	private static function switch_row( $name, $on, $label, $desc, $id = '' ) {
		$field = 'cx-set-f-' . sanitize_html_class( $name );
		printf( '<div class="cx-row"%s>', '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '' );
		printf( '<div class="cx-row__lab"><label for="%1$s"><b>%2$s</b></label>%3$s</div>', esc_attr( $field ), esc_html( $label ), '' !== $desc ? '<div class="cx-row__desc">' . esc_html( $desc ) . '</div>' : '' );
		printf( '<div class="cx-row__ctl"><input type="checkbox" class="cx-set__tg" role="switch" id="%1$s" name="%2$s" value="yes"%3$s /></div>', esc_attr( $field ), esc_attr( $name ), checked( $on, true, false ) );
		echo '</div>';
	}

	private static function notifications( $typed ) {
		$on   = 'no' !== get_option( CX_Sidrena_Monitor::MAIL_OPTION, 'yes' );
		$own  = (string) get_option( CX_Sidrena_Monitor::MAIL_TO_OPTION, '' );
		$addr = null !== $typed ? $typed : ( '' !== $own ? $own : (string) get_option( 'admin_email', '' ) );
		echo '<h3 class="cx-set__h" id="cx-set-mon">' . esc_html__( 'Notifications', 'cx-sidrena' ) . ' <span class="cx-set__new">' . esc_html__( 'new in 0.5', 'cx-sidrena' ) . '</span></h3>';
		echo '<input type="hidden" name="cx_mon_present" value="1" /><div class="cx-rows">';
		self::switch_row( 'cx_mon_mail', $on, __( "Mail when the price list isn't published or customers can't open it", 'cx-sidrena' ), __( 'At most one mail a day, at 08:00 when the morning price list was not built.', 'cx-sidrena' ) );
		echo '<div class="cx-set__mon"' . ( $on ? '' : ' hidden' ) . '>';
		echo '<div class="cx-row cx-row--top" id="cx-set-mon-to"><div class="cx-row__lab"><label for="cx-set-mon-addr"><b>' . esc_html__( 'To address', 'cx-sidrena' ) . '</b></label><div class="cx-row__desc">' . esc_html__( "The default is the site administrator's address. If an agency runs the site, enter yours.", 'cx-sidrena' ) . '</div></div>';
		printf( '<div class="cx-row__ctl cx-set__col"><input class="cx-in" type="email" inputmode="email" id="cx-set-mon-addr" name="cx_mon_to" value="%1$s" />', esc_attr( $addr ) );
		echo '<p class="cx-wz__msg' . ( null !== $typed ? ' is-bad' : '' ) . '" id="cx-set-mon-msg" aria-live="polite">' . ( null !== $typed ? esc_html( CX_Sidrena_Monitor::bad_address_text() ) : '' ) . '</p></div></div>';
		echo '<div class="cx-row cx-row--top"><div class="cx-row__lab"><b>' . esc_html__( 'Sent by', 'cx-sidrena' ) . '</b><div class="cx-row__desc">';
		echo esc_html( sprintf( __( '%s, your WordPress. If the site sends mail through a plugin (SMTP), then through it.', 'cx-sidrena' ), CX_Sidrena_Monitor::from_address() ) );
		echo '</div><p class="cx-set__test" id="cx-set-test" aria-live="polite"></p></div>';
		echo '<div class="cx-row__ctl cx-set__btns"><button type="button" class="cx-btn" id="cx-set-test-btn">' . esc_html__( 'Send a test email', 'cx-sidrena' ) . '</button>';
		echo '<button type="button" class="cx-btn cx-btn--ghost" id="cx-set-sample-btn">' . esc_html__( 'Sample email', 'cx-sidrena' ) . '</button></div></div>';
		echo '</div></div>';
	}

	private static function part_appearance() {
		$t        = CX_Sidrena_Admin_Setup::texts();
		$shop     = CX_Sidrena_Settings::instance();
		$with_woo = CX_Sidrena_Plugin::woocommerce_active();
		$color    = $shop->line_color();
		self::form_open( 'appearance' );
		echo '<div class="cx-set__cols"><div class="cx-set__main">';
		echo '<h3 class="cx-set__h">' . esc_html__( 'The bazna cijena line', 'cx-sidrena' ) . '</h3><div class="cx-rows">';

		echo '<div class="cx-row cx-row--top" id="cx-set-prefix-row"><div class="cx-row__lab"><label for="cx-set-prefix"><b>' . esc_html__( 'Label', 'cx-sidrena' ) . '</b></label><div class="cx-row__desc">' . esc_html__( 'The date is added by itself.', 'cx-sidrena' ) . '</div>';
		CX_Sidrena_Admin::instance()->prefix_advice();
		echo '</div>';
		printf( '<div class="cx-row__ctl"><input class="cx-in" type="text" id="cx-set-prefix" name="sidrena_cijena_prefix" value="%s" /></div></div>', esc_attr( (string) $shop->get( 'prefix', '' ) ) );

		echo '<div class="cx-row"><div class="cx-row__lab"><span id="cx-set-date-label"><b>' . esc_html__( 'Date', 'cx-sidrena' ) . '</b></span></div><div class="cx-row__ctl"><div class="cx-seg" role="radiogroup" aria-labelledby="cx-set-date-label">';
		foreach ( array( 'plain' => '10.9.2026.', 'parens' => '(10.9.2026.)' ) as $k => $label ) {
			printf( '<label class="cx-seg__item%1$s"><input type="radio" name="sidrena_cijena_date_style" value="%2$s"%3$s /> %4$s</label>', $k === $shop->get( 'date_style' ) ? ' is-on' : '', esc_attr( $k ), checked( $k, $shop->get( 'date_style' ), false ), esc_html( $label ) );
		}
		echo '</div></div></div>';

		echo '<div class="cx-row cx-row--top"><div class="cx-row__lab"><span id="cx-set-color-label"><b>' . esc_html__( 'Colour', 'cx-sidrena' ) . '</b></span><div class="cx-row__desc">' . esc_html__( 'Also applies to the lowest-price line on products on sale.', 'cx-sidrena' ) . '</div>';
		echo '<p class="cx-settings__color-warn" id="cx-line-color-warn" hidden>' . esc_html__( 'Hard to read on a white background.', 'cx-sidrena' ) . '</p></div>';
		echo '<div class="cx-row__ctl cx-set__btns"><div class="cx-seg" role="radiogroup" aria-labelledby="cx-set-color-label">';
		foreach ( array( 'theme' => __( "Shop's text colour", 'cx-sidrena' ), 'own' => __( 'Own colour', 'cx-sidrena' ) ) as $k => $label ) {
			$on = ( 'own' === $k ) === ( '' !== $color );
			printf( '<label class="cx-seg__item%1$s"><input type="radio" name="cx_line_color_mode" value="%2$s"%3$s /> %4$s</label>', $on ? ' is-on' : '', esc_attr( $k ), checked( $on, true, false ), esc_html( $label ) );
		}
		printf( '</div><input type="color" name="cx_line_color" id="cx_line_color" value="%1$s" aria-label="%2$s"%3$s /></div></div>', esc_attr( '' !== $color ? $color : '#666666' ), esc_attr__( 'Own colour', 'cx-sidrena' ), '' !== $color ? '' : ' hidden' );

		self::switch_row( 'sidrena_cijena_enable_tooltip', 'yes' === $shop->get( 'enable_tooltip' ), __( 'Explanation when the customer hovers over it', 'cx-sidrena' ), __( 'A short text about what the bazna cijena is.', 'cx-sidrena' ) );
		printf(
			'<div class="cx-row cx-row--top cx-set__tip"%1$s><div class="cx-row__lab"><label for="cx-set-tooltip"><b>%2$s</b></label></div><div class="cx-row__ctl"><textarea class="cx-in cx-set__area" rows="4" id="cx-set-tooltip" name="sidrena_cijena_tooltip">%3$s</textarea></div></div>',
			'yes' === $shop->get( 'enable_tooltip' ) ? '' : ' hidden',
			esc_html__( 'Text of the explanation', 'cx-sidrena' ),
			esc_textarea( self::tooltip_shown( (string) $shop->get( 'tooltip', '' ) ) )
		);
		echo '</div>';

		if ( $with_woo ) {
			echo '<h3 class="cx-set__h">' . esc_html__( 'Sales', 'cx-sidrena' ) . '</h3><div class="cx-rows">';
			if ( class_exists( 'CX_Sidrena_Badge' ) ) {
				$badge = CX_Sidrena_Badge::mode();
				echo '<div class="cx-row cx-row--top"><div class="cx-row__lab"><span id="cx-set-badge-label"><b>' . esc_html__( 'Badge on the product', 'cx-sidrena' ) . '</b></span><div class="cx-row__desc">' . esc_html( $t['badgeHint'] ) . '</div></div><div class="cx-row__ctl"><div class="cx-seg" role="radiogroup" aria-labelledby="cx-set-badge-label">';
				foreach ( array( 'percent' => '−12 %', 'akcija' => $t['akcija'], 'hide' => $t['hide'] ) as $k => $label ) {
					printf( '<label class="cx-seg__item%1$s"><input type="radio" name="cx_discount_badge" value="%2$s"%3$s /> %4$s</label>', $k === $badge ? ' is-on' : '', esc_attr( $k ), checked( $k, $badge, false ), esc_html( $label ) );
				}
				echo '</div></div></div>';
			}
			if ( function_exists( 'cx_sidrena_n30_display_enabled' ) ) {
				$other = class_exists( 'CX_Sidrena_Compat' ) && CX_Sidrena_Compat::lowest_price_plugin_active();
				echo '<input type="hidden" name="cx_n30_present" value="1" />';
				self::switch_row( 'cx_n30_display', cx_sidrena_n30_display_enabled(), $t['n30'], $other ? __( 'Another plugin shows the lowest price in 30 days, so this choice does not change what customers see. It applies once that plugin is turned off.', 'cx-sidrena' ) : $t['n30Hint'] );
			}
			echo '</div>';
		}
		echo '<p class="cx-wz__hint cx-set__foot">' . esc_html__( 'The label is translated with the shop\'s language (WPML, Polylang).', 'cx-sidrena' ) . '</p>';
		echo '</div>';
		if ( $with_woo && class_exists( 'CX_Sidrena_Preview' ) ) {
			echo '<div class="cx-set__pv"><div id="cx-set-preview" class="cx-wz__preview"></div></div>';
		}
		echo '</div>';
		self::form_close();
	}

	const CLI = array( 'status', 'check', 'fill', 'import', 'job', 'history', 'archive', 'dates', 'export-bazna', 'sale-rule', 'n30', 'purge' );

	private static function part_advanced() {
		$shop     = CX_Sidrena_Settings::instance();
		$with_woo = CX_Sidrena_Plugin::woocommerce_active();
		self::form_open( 'advanced' );

		echo '<h3 class="cx-set__h">' . esc_html__( 'Public price list', 'cx-sidrena' ) . '</h3><div class="cx-rows">';
		$format = 'csv' === $shop->get( 'export_format' ) ? 'csv' : 'xml';
		echo '<div class="cx-row"><div class="cx-row__lab"><span id="cx-set-format-label"><b>' . esc_html__( 'File format', 'cx-sidrena' ) . '</b></span><div class="cx-row__desc">' . esc_html__( 'The archive keeps the format each price list was made in.', 'cx-sidrena' ) . '</div></div><div class="cx-row__ctl"><div class="cx-seg" role="radiogroup" aria-labelledby="cx-set-format-label">';
		foreach ( array( 'xml' => 'XML', 'csv' => 'CSV' ) as $k => $label ) {
			printf( '<label class="cx-seg__item%1$s"><input type="radio" name="sidrena_cijena_public_format" value="%2$s"%3$s /> %4$s</label>', $k === $format ? ' is-on' : '', esc_attr( $k ), checked( $k, $format, false ), esc_html( $label ) );
		}
		echo '</div></div></div>';
		self::switch_row( 'cx_feed_dostupnost', 'yes' === $shop->get( 'feed_dostupnost' ), __( 'Availability column on the price list page', 'cx-sidrena' ), __( 'In stock / out of stock. No longer required.', 'cx-sidrena' ) );
		self::switch_row( 'cx_sidrena_daily_xml', 'yes' === $shop->get( 'daily_xml' ), __( 'A new price list every morning at 00:05', 'cx-sidrena' ), __( 'WordPress makes it on the first visit after 00:05. For the exact time: a server cron every 15 minutes.', 'cx-sidrena' ) );
		echo '</div>';

		echo '<h3 class="cx-set__h">' . esc_html__( 'Display in the theme', 'cx-sidrena' ) . '</h3><div class="cx-rows">';
		if ( $with_woo ) {
			self::switch_row( 'sidrena_cijena_auto_display', $shop->is_auto_display_enabled(), __( 'Show the bazna cijena below the price by itself', 'cx-sidrena' ), __( 'Turn it off if the theme shows it with a shortcode.', 'cx-sidrena' ) );
		}
		echo '<div class="cx-row cx-row--top"><div class="cx-row__lab"><b>' . esc_html__( 'Price list and archive on your site', 'cx-sidrena' ) . '</b><div class="cx-row__desc">' . esc_html__( 'In the page editor: the blocks "Cjenik" and "Arhiva cjenika", with a choice of place of sale. In older themes the shortcodes.', 'cx-sidrena' ) . '</div></div><div class="cx-row__ctl cx-set__btns">';
		foreach ( array( '[sidrena-cijena]', '[sidrena-cjenik]', '[sidrena-arhiva]' ) as $code ) {
			printf( '<button type="button" class="cx-btn cx-btn--ghost cx-set__code" data-cx-copy="%1$s"><code>%1$s</code></button>', esc_attr( $code ) );
		}
		echo '</div></div>';
		echo '<div class="cx-row cx-row--top"><div class="cx-row__lab"><label for="cx-set-brand"><b>' . esc_html__( 'Brand in the price list', 'cx-sidrena' ) . '</b></label><div class="cx-row__desc">' . esc_html( __( "From a product taxonomy, or one name for all. A variation without a term takes its parent's brand.", 'cx-sidrena' ) . ( $with_woo ? ' ' . __( 'With "No taxonomy" chosen and "One name for all" empty, WooCommerce\'s brands (product_brand) are used.', 'cx-sidrena' ) : '' ) ) . '</div></div><div class="cx-row__ctl cx-set__col">';
		if ( $with_woo ) {
			echo '<select class="cx-in" id="cx-set-brand" name="sidrena_cijena_brand_taxonomy"><option value="">' . esc_html__( 'No taxonomy', 'cx-sidrena' ) . '</option>';
			foreach ( $shop->brand_taxonomy_choices() as $tax => $tax_label ) {
				printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $tax ), selected( (string) $shop->get( 'brand_taxonomy' ), $tax, false ), esc_html( $tax_label ) );
			}
			echo '</select>';
		}
		printf( '<input class="cx-in" type="text" id="%1$s" name="sidrena_cijena_brand_manual" value="%2$s" placeholder="%3$s" aria-label="%3$s" />', $with_woo ? 'cx-set-brand-manual' : 'cx-set-brand', esc_attr( (string) $shop->get( 'brand_manual' ) ), esc_attr__( 'One name for all', 'cx-sidrena' ) );
		echo '</div></div>';
		self::switch_row( 'sidrena_cijena_enable_cjm', $shop->is_cjm_enabled(), __( 'Unit price from the previous plugin', 'cx-sidrena' ), __( 'Only for shops that entered it by hand. The new way is the net quantity on the product.', 'cx-sidrena' ) );
		printf(
			'<div class="cx-row"><div class="cx-row__lab"><label for="cx-set-default-date"><b>%1$s</b></label><div class="cx-row__desc">%2$s</div></div><div class="cx-row__ctl"><input class="cx-in" type="text" id="cx-set-default-date" name="sidrena_cijena_default_date" value="%3$s" placeholder="10.09.2026." /></div></div>',
			esc_html__( 'Date for items outside WooCommerce without a date', 'cx-sidrena' ),
			esc_html__( 'Items of the price list you enter or import here, when they have no date of their own.', 'cx-sidrena' ),
			esc_attr( (string) $shop->get( 'default_date' ) )
		);
		echo '</div>';
		self::form_close();

		self::tools();
		self::system();
	}

	private static function tools() {
		$with_woo = CX_Sidrena_Plugin::woocommerce_active();
		$here     = CX_Sidrena_Admin::url( 'settings', array( 'section' => 'advanced' ) );
		$link     = static function ( $href, $title, $desc, $chev ) {
			printf( '<a class="cx-row cx-set__go" href="%1$s"><span class="cx-row__lab"><b>%2$s</b><span class="cx-row__desc">%3$s</span></span><span class="cx-set__chev" aria-hidden="true">%4$s</span></a>', esc_url( $href ), esc_html( $title ), esc_html( $desc ), esc_html( $chev ) );
		};
		echo '<h3 class="cx-set__h">' . esc_html__( 'Tools', 'cx-sidrena' ) . '</h3><div class="cx-rows">';
		if ( $with_woo ) {
			$link( CX_Sidrena_Admin::url( 'import', array( 'mode' => 'bazne' ) ), __( 'Import bazna cijene', 'cx-sidrena' ), __( 'CSV or Excel, with a confirmation. The import history is the proof for the inspection.', 'cx-sidrena' ), '›' );
			$link( CX_Sidrena_Admin::url( 'import', array( 'mode' => 'cjenik' ) ), __( 'Price list from a file', 'cx-sidrena' ), __( "The price list of a place of sale, or services from the till.", 'cx-sidrena' ), '›' );
			$link( wp_nonce_url( CX_Sidrena_Admin::url( 'settings', array( 'cx_export_bazna' => '1' ) ), 'cx_sidrena_export_bazna' ), __( 'Export bazna cijene', 'cx-sidrena' ), __( 'In the form Import reads back.', 'cx-sidrena' ), '↓' );
		} else {
			$link( CX_Sidrena_Admin::url( 'pricelist' ) . '#' . CX_Sidrena_Admin_Bulk::ANCHOR, __( 'Price list from a file', 'cx-sidrena' ), __( "The webshop's or a place's price list from a CSV or XML file.", 'cx-sidrena' ), '›' );
		}
		CX_Sidrena_Admin_Bulk::download_rows( $with_woo, $here );
		$link( CX_Sidrena_Admin::url( 'setup', array( 'step' => 1 ) ), __( 'Setup guide', 'cx-sidrena' ), __( 'Three steps from the OIB to the look. Nothing changes until you save.', 'cx-sidrena' ), '›' );
		echo '</div>';
	}

	private static function system() {
		echo '<h3 class="cx-set__h">' . esc_html__( 'System', 'cx-sidrena' ) . '</h3><div class="cx-rows">';
		$up   = class_exists( 'CX_Sidrena_Updates' ) ? CX_Sidrena_Updates::status() : null;
		$line = null === $up ? '' : ( '' !== $up['available']
			? sprintf( __( 'Version %s is available.', 'cx-sidrena' ), $up['available'] )
			: ( $up['last_check'] > 0
				? sprintf( __( 'Up to date · last check %s', 'cx-sidrena' ), CX_Sidrena_Archive::legal_when( $up['last_check'] ) )
				: __( 'Not checked yet.', 'cx-sidrena' ) ) );
		printf( '<div class="cx-row"><div class="cx-row__lab"><b>Cx-sidrena %1$s</b><div class="cx-row__desc">%2$s</div>%3$s</div></div>', esc_html( CX_SIDRENA_VERSION ), esc_html( $line ), null === $up ? '' : '<div class="cx-row__desc">' . esc_html( sprintf(  __( 'Updates: %s.', 'cx-sidrena' ), $up['text'] ) ) . '</div>' );

		if ( class_exists( 'CX_Sidrena_Cron_Watch' ) ) {
			$late = CX_Sidrena_Cron_Watch::late();
			printf(
				'<div class="cx-row cx-row--top"><span class="cx-dot cx-dot--%1$s" aria-hidden="true"></span><div class="cx-row__lab"><b>%2$s</b><div class="cx-row__desc">%3$s %4$s</div></div></div>',
				null === $late ? 'ok' : 'warn',
				esc_html__( 'Scheduled tasks', 'cx-sidrena' ),
				esc_html( CX_Sidrena_Cron_Watch::summary() ),
				esc_html( null === $late ? __( 'WP-Cron runs on visits; for the exact time we recommend a server cron every 15 minutes.', 'cx-sidrena' ) : CX_Sidrena_Cron_Watch::late_text( $late ) )
			);
		}

		$out   = CX_Sidrena_Monitor::state();
		$worst = null !== $out ? (string) ( $out['worst'] ?? '' ) : '';
		$when  = null !== $out && ! empty( $out['checked'] )
			? sprintf( __( 'Last: %s.', 'cx-sidrena' ), CX_Sidrena_Archive::legal_when( (int) $out['checked'] ) )
			: __( 'Not checked yet.', 'cx-sidrena' );
		printf(
			'<div class="cx-row cx-row--top"><span class="cx-dot cx-dot--%1$s" aria-hidden="true"></span><div class="cx-row__lab"><b>%2$s</b> <span class="cx-set__new">%3$s</span><div class="cx-row__desc">%4$s %5$s</div></div><div class="cx-row__ctl"><a class="cx-btn cx-btn--ghost" href="%6$s">%7$s</a></div></div>',
			in_array( $worst, CX_Sidrena_Monitor::RED, true ) ? 'bad' : 'ok',
			esc_html__( 'Check from outside', 'cx-sidrena' ),
			esc_html__( 'new in 0.5', 'cx-sidrena' ),
			esc_html__( 'Every hour the site opens its public price list as a customer.', 'cx-sidrena' ),
			esc_html( $when ),
			esc_url( CX_Sidrena_Admin::url( 'status' ) ),
			esc_html__( 'Status', 'cx-sidrena' )
		);

		echo '<details class="cx-row cx-set__cli"><summary class="cx-row__lab"><b>WP-CLI</b><span class="cx-row__desc"><code>wp cx-sidrena status · check · fill · import · history · …</code></span></summary><ul class="cx-set__cmds">';
		foreach ( self::CLI as $cmd ) {
			echo '<li><code>wp cx-sidrena ' . esc_html( $cmd ) . '</code></li>';
		}
		echo '</ul></details>';
		echo '<div class="cx-row"><div class="cx-row__lab"><b>' . esc_html__( 'Going back to 0.4.x', 'cx-sidrena' ) . '</b><div class="cx-row__desc">' . esc_html__( 'Additional items and services by agreement are also written where 0.4.x keeps them. If you go back, 0.4.x has them as you left them in 0.5.', 'cx-sidrena' ) . '</div></div></div>';
		echo '<div class="cx-row"><div class="cx-row__lab"><b>' . esc_html__( 'Removing the plugin', 'cx-sidrena' ) . '</b><div class="cx-row__desc">' . esc_html__( 'Bazna cijene and the price list archive stay.', 'cx-sidrena' ) . '</div></div></div>';
		echo '</div>';
	}

	public static function saved( $part, $dates, $oib_flag, $oib_typed, $queued, $first ) {
		$args = array( 'section' => $part );
		$bad  = null;
		if ( 'basic' === $part ) {
			$bad = self::save_notifications();
		}
		if ( is_wp_error( $dates ) ) {
			$near = 'cx-set-dates';
			$data = $dates->get_error_data();
			if ( is_array( $data ) && isset( $data['term'] ) ) {
				$near = 'cx-wz-row-' . ( 0 === (int) $data['term'] ? 'other' : (int) $data['term'] );
			}
			CX_Sidrena_Admin::back( 'settings', $args, array( 'bad', $dates->get_error_message(), $near ) );
		}
		if ( '' !== $oib_flag ) {
			$typed = function_exists( 'mb_substr' ) ? mb_substr( $oib_typed, 0, 40, 'UTF-8' ) : substr( $oib_typed, 0, 40 );
			$args += array( 'cx_oib' => $oib_flag, 'cx_oib_typed' => $typed );
			CX_Sidrena_Admin::back( 'settings', $args, array( 'warn', self::oib_line( $oib_flag ), 'cx-set-oib-row' ) );
		}
		if ( null !== $bad ) {
			$args['cx_mon_typed'] = function_exists( 'mb_substr' ) ? mb_substr( $bad, 0, 120, 'UTF-8' ) : substr( $bad, 0, 120 );
			CX_Sidrena_Admin::back( 'settings', $args, array( 'warn', __( 'Saved, except the notification address.', 'cx-sidrena' ), 'cx-set-mon-to' ) );
		}
		if ( 'basic' === $part && $first && '' !== CX_Sidrena_Settings::instance()->legal_id() ) {
			$back  = CX_Sidrena_Admin::url( 'settings', array( 'section' => 'basic', 'cx_built' => '1' ) );
			$front = CX_Sidrena_Export::front_build_url( $back, 'sidrena_xml' );
			if ( '' !== $front ) {
				wp_safe_redirect( $front );
				exit;
			}
			wp_safe_redirect( add_query_arg( 'sidrena_xml', CX_Sidrena_Export::instance()->owner_build(), $back ) );
			exit;
		}
		if ( 'appearance' === $part ) {
			$text = __( 'Saved. Customers see the new look at once.', 'cx-sidrena' );
		} elseif ( $queued ) {
			$text = __( 'Saved. The price list is refreshed within a minute.', 'cx-sidrena' );
		} else {
			$text = __( 'Saved.', 'cx-sidrena' );
		}
		CX_Sidrena_Admin::back( 'settings', $args, array( 'ok', $text, '' ) );
	}

	private static function save_notifications() {
		if ( ! isset( $_POST['cx_mon_present'] ) ) {
			return null;
		}
		$on  = isset( $_POST['cx_mon_mail'] );
		$now = 'no' !== get_option( CX_Sidrena_Monitor::MAIL_OPTION, 'yes' );
		if ( $on !== $now ) {
			update_option( CX_Sidrena_Monitor::MAIL_OPTION, $on ? 'yes' : 'no', false );
		}
		if ( ! $on || ! isset( $_POST['cx_mon_to'] ) ) {
			return null;
		}
		$typed = sanitize_text_field( wp_unslash( $_POST['cx_mon_to'] ) );
		$done = CX_Sidrena_Monitor::set_mail_to( $typed );

		return is_wp_error( $done ) ? $typed : null;
	}

	public static function tooltip_shown( $saved ) {
		return CX_Sidrena_Settings::OLD_DEFAULT_TOOLTIP === $saved ? CX_Sidrena_Settings::DEFAULT_TOOLTIP : $saved;
	}

	private static function oib_line( $flag ) {
		return 'warn' === $flag ? __( 'Saved. Check the number.', 'cx-sidrena' ) : __( 'Saved, except the number.', 'cx-sidrena' );
	}
}
