<?php

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/admin/class-admin-status.php';
require_once __DIR__ . '/admin/class-admin-products.php';

class CX_Sidrena_Admin {

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function admin_body_class( $classes ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && in_array( $screen->id, array( 'woocommerce_page_sidrena-cijena', 'toplevel_page_sidrena-cijena' ), true ) ) {
			$classes .= ' sidrena-cijena-screen';
		} elseif ( isset( $_GET['page'] ) && 'sidrena-cijena' === sanitize_key( wp_unslash( $_GET['page'] ) ) ) {
			$classes .= ' sidrena-cijena-screen';
		}

		return $classes;
	}

	public function hide_footer_thankyou() {
		if ( ! $this->is_settings_screen() ) {
			return;
		}

		echo '<style id="sidrena-cijena-footer-thankyou">#footer-thankyou,#footer-left{display:none!important}</style>';
	}

	public function filter_admin_footer_text( $text ) {
		if ( $this->is_settings_screen() ) {
			return '';
		}

		return $text;
	}

	private function is_settings_screen() {
		if ( isset( $_GET['page'] ) && 'sidrena-cijena' === sanitize_key( wp_unslash( $_GET['page'] ) ) ) {
			return true;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		return $screen && in_array( $screen->id, array( 'woocommerce_page_sidrena-cijena', 'toplevel_page_sidrena-cijena' ), true );
	}

	private function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 60 );
		add_action( 'admin_init', array( $this, 'redirect_old_urls' ), 1 );
		add_action( 'admin_page_access_denied', array( $this, 'redirect_old_check_page' ) );
		add_action( 'admin_init', array( $this, 'handle_settings_save' ) );
		add_action( 'admin_init', array( CX_Sidrena_Admin_Save::instance(), 'handle_export_bazna' ) );
		add_action( 'admin_init', array( $this, 'handle_poslovnice_save' ) );
		add_action( 'admin_init', array( $this, 'handle_catalog_save' ) );
		add_action( 'admin_init', array( CX_Sidrena_Admin_Save::instance(), 'handle_base_retry' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ), 20 );
		add_filter( 'admin_body_class', array( $this, 'admin_body_class' ) );
		add_filter( 'removable_query_args', array( $this, 'removable_query_args' ) );
		add_action( 'admin_head', array( $this, 'hide_footer_thankyou' ) );
		add_action( 'admin_footer', array( $this, 'hide_footer_thankyou' ), 999 );
		add_filter( 'admin_footer_text', array( $this, 'filter_admin_footer_text' ), 999 );
		add_action( 'admin_init', array( $this, 'handle_prefix_choice' ) );

		if ( ! CX_Sidrena_Plugin::woocommerce_active() ) {
			return;
		}

		CX_Sidrena_Admin_Status::instance();

		add_action( 'woocommerce_product_options_pricing', array( $this, 'render_simple_fields' ) );
		add_action( 'woocommerce_variation_options_pricing', array( $this, 'render_variation_fields' ), 10, 3 );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save_simple_fields' ) );
		add_action( 'woocommerce_save_product_variation', array( $this, 'save_variation_fields' ), 10, 2 );
		$fields = CX_Sidrena_Product_Fields::instance();
		add_filter( 'product_type_options', array( $fields, 'service_type_option' ) );
		add_action( 'woocommerce_product_options_general_product_data', array( $fields, 'render_service_marker' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $fields, 'save_service_mark' ) );

		CX_Sidrena_Admin_Products::instance();
	}

	public function register_menu() {
		$cap   = CX_Sidrena_Plugin::manage_capability();
		$title = __( 'Bazna cijena', 'cx-sidrena' );

		if ( CX_Sidrena_Plugin::woocommerce_active() ) {
			add_submenu_page(
				'woocommerce',
				$title,
				$title,
				$cap,
				'sidrena-cijena',
				array( $this, 'render_settings_page' )
			);
			return;
		}

		add_menu_page(
			$title,
			$title,
			$cap,
			'sidrena-cijena',
			array( $this, 'render_settings_page' ),
			'dashicons-tag',
			56
		);
	}

	public function render_settings_page() {
		if ( ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			return;
		}

		$tab      = $this->get_settings_tab();
		$tabs     = $this->get_tabs();
		$settings = CX_Sidrena_Settings::instance();
		$export   = CX_Sidrena_Export::instance();
		$saved_part = isset( $_GET['updated'] ) ? sanitize_key( wp_unslash( $_GET['updated'] ) ) : '';
		$xml_ok    = isset( $_GET['sidrena_xml'] ) && '1' === $_GET['sidrena_xml'];
		$xml_other = $xml_ok ? null : self::xml_notice();
		$multi     = $settings->is_multi_poslovnica();
		$xml_url   = $export->get_public_url();
		?>
		<div class="wrap sidrena-cijena-settings">
			<div class="sidrena-cijena-hero">
				<h1><?php echo esc_html__( 'Bazna cijena', 'cx-sidrena' ); ?></h1>
			</div>

			<nav class="sidrena-cijena-tabs" aria-label="<?php echo esc_attr__( 'Bazna cijena', 'cx-sidrena' ); ?>">
				<?php foreach ( $tabs as $key => $item ) : ?>
					<a
						class="sidrena-cijena-tabs__item<?php echo $tab === $key ? ' is-active' : ''; ?>"
						href="<?php echo esc_url( $this->get_settings_tab_url( $key ) ); ?>"
					>
						<span class="dashicons <?php echo esc_attr( $item['icon'] ); ?>" aria-hidden="true"></span>
						<?php echo esc_html( $item['label'] ); ?>
					</a>
				<?php endforeach; ?>
			</nav>
			<?php
			?>
			<hr class="wp-header-end" />

			<?php $dates_error = self::dates_error_notice(); ?>
			<?php if ( null !== $dates_error ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( $dates_error ); ?></p></div>
			<?php endif; ?>

			<?php
			$oib_notice = self::oib_notice();
			?>
			<?php if ( null !== $oib_notice ) : ?>
				<div class="notice notice-<?php echo esc_attr( $oib_notice[0] ); ?>"><p><?php echo esc_html( $oib_notice[1] ); ?></p></div>
			<?php endif; ?>

			<?php $items_refused = self::items_refused_notice(); ?>
			<?php if ( null !== $items_refused ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( $items_refused ); ?></p></div>
			<?php endif; ?>

			<?php
			foreach ( self::saved_notices( $saved_part ) as $saved_notice ) :
				?>
				<div class="notice notice-<?php echo esc_attr( $saved_notice[0] ); ?> is-dismissible"><p><?php echo esc_html( $saved_notice[1] ); ?></p></div>
			<?php endforeach; ?>

			<?php if ( $xml_ok ) : ?>
				<div class="notice notice-success is-dismissible"><p>
					<?php
					if ( $multi ) {
						echo esc_html__( 'Public outlet price lists have been generated.', 'cx-sidrena' );
					} else {
						echo esc_html__( 'The public price list has been generated.', 'cx-sidrena' );
						echo ' <a href="' . esc_url( $xml_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $xml_url ) . '</a>';
					}
					echo esc_html( self::fallback_text() );
					?>
				</p></div>
			<?php endif; ?>

			<?php if ( null !== $xml_other ) : ?>
				<div class="notice notice-<?php echo esc_attr( $xml_other[0] ); ?> is-dismissible"><p><?php echo esc_html( $xml_other[1] ); ?></p></div>
			<?php endif; ?>

			<?php
			$base_view = self::base_step_view();
			if ( null !== $base_view && ( 'settings' === $tab || 'success' === $base_view[0] ) ) {
				if ( 'success' === $base_view[0] ) {
					printf( '<div class="notice notice-success is-dismissible" id="cx-base-step"><p>%s</p></div>', esc_html( $base_view[1] ) );
				} elseif ( 'info' === $base_view[0] ) {
					printf( '<div class="notice notice-info" id="cx-base-step"><p>%s</p></div>', esc_html( $base_view[1] ) );
				} else {
					printf( '<div class="notice notice-warning" id="cx-base-step"><p>%1$s</p><p>%2$s</p>', esc_html( $base_view[1] ), self::base_retry_button( 'button' ) );
					self::base_retry_form( $tab );
					echo '</div>';
				}
			}
			?>

			<?php do_action( 'sidrena_cijena_settings_notices', $tab ); ?>

			<div class="sidrena-cijena-panels">
				<?php
				if ( 'status' === $tab ) {
					CX_Sidrena_Admin_Status::instance()->render();
				} elseif ( 'settings' === $tab ) {
					include CX_SIDRENA_PATH . 'includes/admin/tab-settings.php';
				} elseif ( 'import' === $tab ) {
					include CX_SIDRENA_PATH . 'includes/admin/tab-import.php';
				} else {
					do_action( 'sidrena_cijena_render_settings_tab', $tab );
				}
				?>
			</div>
		</div>
		<?php
	}

	private function get_tabs() {
		$tabs = array();

		if ( CX_Sidrena_Plugin::woocommerce_active() ) {
			$tabs['status'] = array(
				'label' => __( 'Status', 'cx-sidrena' ),
				'icon'  => 'dashicons-yes-alt',
			);
		}

		if ( apply_filters( 'cx_sidrena_import_available', false ) ) {
			$tabs['import'] = array(
				'label' => __( 'Import', 'cx-sidrena' ),
				'icon'  => 'dashicons-upload',
			);
		}

		$tabs['settings'] = array(
			'label' => __( 'Settings', 'cx-sidrena' ),
			'icon'  => 'dashicons-admin-generic',
		);

		$filtered = apply_filters( 'sidrena_cijena_settings_tabs', $tabs );

		return is_array( $filtered ) ? $filtered : $tabs;
	}

	private function get_settings_tab() {
		$tabs = $this->get_tabs();
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';

		if ( isset( $tabs[ $tab ] ) ) {
			return $tab;
		}

		if ( isset( $_GET['sidrena_xml'] ) ) {
			return 'settings';
		}

		$keys = array_keys( $tabs );
		return isset( $keys[0] ) ? $keys[0] : 'settings';
	}

	const OLD_TABS = array(
		'postavke'   => 'cx-label',
		'javni-xml'  => 'cx-public',
		'proizvodi'  => 'cx-items',
		'poslovnice' => 'cx-outlets',
		'uvoz-izvoz' => 'cx-outlets-import',
	);

	public function redirect_old_urls() {
		if ( ! isset( $_GET['page'], $_GET['tab'] ) || 'sidrena-cijena' !== $_GET['page'] || 'GET' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : 'GET' ) ) {
			return;
		}

		$old = sanitize_key( wp_unslash( $_GET['tab'] ) );
		if ( ! isset( self::OLD_TABS[ $old ] ) ) {
			return;
		}

		$keep = array();
		foreach ( array( 'updated', 'sidrena_xml' ) as $arg ) {
			if ( isset( $_GET[ $arg ] ) ) {
				$keep[ $arg ] = sanitize_key( wp_unslash( $_GET[ $arg ] ) );
			}
		}

		wp_safe_redirect( $this->get_settings_tab_url( $old, $keep ) );
		exit;
	}

	public function redirect_old_check_page() {
		if ( isset( $_GET['page'] ) && 'bazna-provjera' === $_GET['page'] && CX_Sidrena_Plugin::current_user_can_manage() ) {
			wp_safe_redirect( CX_Sidrena_Admin_Status::url() );
			exit;
		}
	}

	private function get_settings_tab_url( $tab, $args = array() ) {
		$anchor = '';
		if ( isset( self::OLD_TABS[ $tab ] ) ) {
			$anchor = '#' . self::OLD_TABS[ $tab ];
			$tab    = 'settings';
		}

		return add_query_arg(
			array_merge(
				array(
					'page' => 'sidrena-cijena',
					'tab'  => $tab,
				),
				$args
			),
			admin_url( 'admin.php' )
		) . $anchor;
	}

	private function catalog_outlet_choices() {
		$out = array();
		foreach ( CX_Sidrena_Poslovnice::instance()->all() as $outlet ) {
			$label = '' !== $outlet['naziv'] ? $outlet['naziv'] : $outlet['oznaka'];
			$out[] = array(
				'oznaka' => $outlet['oznaka'],
				'naziv'  => $label,
			);
		}

		return $out;
	}

	private function render_tab_poslovnice() {
		include CX_SIDRENA_PATH . 'includes/admin/tab-poslovnice.php';
	}

	public function handle_poslovnice_save() {
		CX_Sidrena_Admin_Save::instance()->handle_poslovnice_save();
	}

	public function render_toggle( $name, $id, $checked, $label, $class = '' ) {
		?>
		<label class="sidrena-cijena-toggle" for="<?php echo esc_attr( $id ); ?>">
			<input
				type="checkbox"
				name="<?php echo esc_attr( $name ); ?>"
				id="<?php echo esc_attr( $id ); ?>"
				value="yes"
				class="<?php echo esc_attr( trim( $class ) ); ?>"
				<?php checked( $checked ); ?>
			/>
			<span class="sidrena-cijena-toggle__track" aria-hidden="true"></span>
			<span class="sidrena-cijena-toggle__label"><?php echo esc_html( $label ); ?></span>
		</label>
		<?php
	}

	public function save_icon_html() {
		return '<span class="sidrena-cijena-save-icon" aria-hidden="true"><svg viewBox="0 0 24 24" focusable="false"><path d="M20.5 5.8 18.2 3.5c-.4-.4-.9-.6-1.4-.6H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V7.2c0-.5-.2-1-.5-1.4zM12 19c-1.7 0-3-1.3-3-3s1.3-3 3-3 3 1.3 3 3-1.3 3-3 3zm3-10H6V5h9v4z"/></svg></span>';
	}

	public function render_save_button( $label ) {
		echo '<p class="submit"><button type="submit" class="button button-primary">';
		echo $this->save_icon_html();
		echo esc_html( $label );
		echo '</button></p>';
	}

	public static function saved_notices( $part ) {
		$saved = isset( $_GET['updated'] ) ? sanitize_key( wp_unslash( $_GET['updated'] ) ) : '';
		if ( '' === $saved || $part !== $saved ) {
			return array();
		}
		if ( '1' === $part ) {
			$oib     = self::oib_notice();
			$refused = ( null !== $oib && 'error' === $oib[0] ) || null !== self::dates_error_notice();
			return array( array( 'success', $refused ? __( 'Other settings saved.', 'cx-sidrena' ) : __( 'Settings saved.', 'cx-sidrena' ) ) );
		}
		if ( 'outlets' === $part ) {
			return array( array( 'success', __( 'Outlets saved.', 'cx-sidrena' ) ) );
		}
		if ( 'items' !== $part ) {
			return array();
		}
		$unpub = isset( $_GET['cx_unpub'] ) ? absint( wp_unslash( $_GET['cx_unpub'] ) ) : 0;
		$nobazna = isset( $_GET['cx_nobazna'] ) ? absint( wp_unslash( $_GET['cx_nobazna'] ) ) : 0;
		if ( 0 === $unpub && 0 === $nobazna ) {
			return array(
				array(
					'success',
					CX_Sidrena_Plugin::woocommerce_active() ? __( 'Additional items saved.', 'cx-sidrena' ) : __( 'Products saved.', 'cx-sidrena' ),
				),
			);
		}
		$notices = array();
		if ( $unpub > 0 ) {
			$notices[] = array( 'warning', sprintf( __( 'Saved. Services not in the price list yet, because they have no date or bazna cijena: %d. They are marked in the table.', 'cx-sidrena' ), $unpub ) );
		}
		if ( $nobazna > 0 ) {
			if ( $unpub > 0 ) {
				$nobazna_text = __( 'Products in this table without a bazna cijena: %d. They are in the price list without it. Enter the bazna cijena in the Bazna cijena column.', 'cx-sidrena' );
			} else {
				$nobazna_text = __( 'Saved. Products in this table without a bazna cijena: %d. They are in the price list without it. Enter the bazna cijena in the Bazna cijena column.', 'cx-sidrena' );
			}
			$notices[] = array( 'warning', sprintf( $nobazna_text, $nobazna ) );
		}

		return $notices;
	}

	public static function oib_notice() {
		$flag  = isset( $_GET['cx_oib'] ) ? sanitize_key( wp_unslash( $_GET['cx_oib'] ) ) : '';
		$typed = self::oib_typed();
		switch ( $flag ) {
			case 'refused_oib':
				return array( 'error', sprintf( __( 'The OIB %s was not saved: its check digit does not match. Check the number.', 'cx-sidrena' ), $typed ) );
			case 'refused_digits':
				return array( 'error', __( 'The OIB, MBO or MIBPG was not saved: enter digits only.', 'cx-sidrena' ) );
			case 'warn':
				return array( 'warning', sprintf( __( 'The number %s was saved, but check it: it does not look like an OIB, MBO or MIBPG.', 'cx-sidrena' ), $typed ) );
		}

		return null;
	}

	public static function json_attr( $value ) {
		$json = wp_json_encode( $value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );

		return esc_attr( is_string( $json ) ? $json : '[]' );
	}

	public static function dates_error_notice() {
		if ( ! isset( $_GET['cx_dates_error'] ) ) {
			return null;
		}

		return __( 'Dates were not saved. Choose one of the two dates for every category.', 'cx-sidrena' );
	}

	public static function items_refused_notice() {
		if ( ! isset( $_GET['cx_items_error'] ) ) {
			return null;
		}
		$error = (string) wp_unslash( $_GET['cx_items_error'] );
		if ( 0 === strpos( $error, 'isti:' ) ) {
			return CX_Sidrena_Settings::isti_cjenik_refusal( CX_Sidrena_Settings::instance()->normalize_oznaka( substr( $error, 5 ) ) );
		}
		if ( 'changed' === $error ) {
			return __( 'Nothing was saved, because the items were changed somewhere else after this page was opened, for example by an import or in another browser tab. The page now shows them as they are saved. Make your changes again and save.', 'cx-sidrena' );
		}

		return __( 'Nothing was saved, because the page did not confirm that it had loaded all items, and saving could have deleted the ones it did not show. Your saved items and your price list have not changed. Refresh the page and make your changes again.', 'cx-sidrena' );
	}

	public function removable_query_args( $args ) {
		$args   = is_array( $args ) ? $args : array();
		$args[] = 'cx_items_error';
		$args[] = 'cx_base';
		$args[] = 'cx_base_was';
		$args[] = 'cx_oib';
		$args[] = 'cx_oib_typed';
		$args[] = 'sidrena_xml';
		$args[] = 'cx_updated';
		$args[] = 'cx_dates_error';
		$args[] = CX_Sidrena_Export::FRONT_FALLBACK;

		return $args;
	}

	public static function base_step_view() {
		if ( ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			return null;
		}
		$cat  = CX_Sidrena_Catalog::instance();
		$flag = isset( $_GET['cx_base'] ) ? sanitize_key( wp_unslash( $_GET['cx_base'] ) ) : '';
		if ( $cat->step_running() ) {
			return array( 'info', __( 'The change to the new date is running right now. Refresh the page in a few minutes.', 'cx-sidrena' ), false );
		}
		$table = CX_Sidrena_Plugin::woocommerce_active() ? __( 'Additional items', 'cx-sidrena' ) : __( 'Products', 'cx-sidrena' );
		$state = $cat->step_state();
		if ( null === $state ) {
			$was = isset( $_GET['cx_base_was'] ) ? (string) wp_unslash( $_GET['cx_base_was'] ) : '';
			$now = $cat->base_date();
			if ( in_array( $flag, array( 'asked', 'done', 'changed', 'busy', 'memory', 'died' ), true ) && 0 !== CX_Sidrena_Catalog::ymd( $was ) && CX_Sidrena_Catalog::ymd( $was ) !== CX_Sidrena_Catalog::ymd( $now ) ) {
				return array( 'success', sprintf( __( 'The change to the new date %1$s is done. Products with a bazna cijena in the “%3$s” table that had %2$s kept it, and it is now entered in their row. The date %1$s applies to products with no bazna cijena and no date entered.', 'cx-sidrena' ), CX_Sidrena_Money::customer_date( $now ), CX_Sidrena_Money::customer_date( $was ), $table ), false );
			}
			return null;
		}
		$text = self::base_step_text( $state, $table );
		if ( in_array( $flag, array( 'asked', 'memory', 'died' ), true ) && 'later' !== $cat->step_result() ) {
			$text = __( 'Tried again, without success.', 'cx-sidrena' ) . ' ' . $text;
		}

		return array( 'warning', $text, true );
	}

	private static function base_step_text( $state, $table ) {
		$new = CX_Sidrena_Money::customer_date( (string) $state['date'] );
		$old = rtrim( CX_Sidrena_Money::customer_date( (string) $state['shown'] ), '.' );
		$src = 'dates' === $state['from'] ? __( '“Other goods” in Dates', 'cx-sidrena' ) : __( '“Default reference date” in Settings', 'cx-sidrena' );
		$mb  = static function ( $bytes ) {
			return (int) round( max( 0, (int) $bytes ) / 1048576 );
		};
		if ( 'memory' === $state['status'] ) {
			return sprintf( __( 'The new date %1$s (%2$s) does not apply yet, because there is not enough memory: it needs at least %3$d MB, and the server gives %4$d MB. Until then nothing changes: products with no date entered in the “%5$s” table still have %6$s. Raise WP_MAX_MEMORY_LIMIT in wp-config.php to at least %3$d MB (or ask your hosting), then click “Try again”. When this message is gone, the new date applies.', 'cx-sidrena' ), $new, $src, $mb( $state['need'] ), $mb( $state['have'] ), $table, $old );
		}
		$text = sprintf( __( 'The new date %1$s (%2$s) does not apply yet: the change to it stopped %3$s and did not finish. Nothing has changed: products with no date entered in the “%4$s” table still have %5$s. Click “Try again”. If it stops again, ask your hosting to check the PHP error log for that time.', 'cx-sidrena' ), $new, $src, CX_Sidrena_Archive::legal_when( (int) $state['at'] ), $table, $old );
		if ( $state['peak'] > 0 && $state['have'] > 0 ) {
			$text .= ' ' . sprintf( __( 'The attempt used %1$d of %2$d MB of memory.', 'cx-sidrena' ), $mb( $state['peak'] ), $mb( $state['have'] ) );
		}

		return $text;
	}

	public static function base_retry_form( $tab ) {
		$state = CX_Sidrena_Catalog::instance()->step_state();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin.php?page=sidrena-cijena' ) ) . '" id="cx-base-retry" hidden>';
		wp_nonce_field( 'cx_sidrena_base_retry', 'cx_sidrena_base_retry_nonce', false );
		echo '<input type="hidden" name="sidrena_cijena_action" value="retry_catalog_base" />';
		echo '<input type="hidden" name="cx_tab" value="' . esc_attr( 'status' === $tab ? 'status' : 'settings' ) . '" />';
		echo '<input type="hidden" name="cx_base_was" value="' . esc_attr( null !== $state ? $state['shown'] : '' ) . '" />';
		echo '</form>';
	}

	public static function base_retry_button( $class ) {
		return '<button type="submit" form="cx-base-retry" class="' . esc_attr( $class ) . '">' . esc_html__( 'Try again', 'cx-sidrena' ) . '</button>';
	}

	public static function retry_text() {
		return __( 'It will be tried again automatically in a few minutes.', 'cx-sidrena' );
	}

	public static function fallback_text() {
		if ( ! isset( $_GET[ CX_Sidrena_Export::FRONT_FALLBACK ] ) || '0' !== $_GET[ CX_Sidrena_Export::FRONT_FALLBACK ] ) {
			return '';
		}

		return ' ' . __( "The shop's public pages did not open to a visitor (because of a maintenance or security plugin, for example), so discounts that a plugin gives only to customers may be missing from the price list. If you use such a plugin, generate the price list again once the pages are open.", 'cx-sidrena' );
	}

	public static function xml_notice() {
		$flag = isset( $_GET['sidrena_xml'] ) ? sanitize_key( wp_unslash( $_GET['sidrena_xml'] ) ) : '';
		switch ( $flag ) {
			case '1':
				return array(
					'success',
					( CX_Sidrena_Settings::instance()->is_multi_poslovnica()
						? __( 'Public outlet price lists have been generated.', 'cx-sidrena' )
						: __( 'The public price list has been generated.', 'cx-sidrena' ) ) . self::fallback_text(),
				);
			case '2':
				return array( 'warning', __( 'No additional outlet has products. Below, open Show advanced settings and, in Outlets, choose All published webshop products or at least one product for each outlet.', 'cx-sidrena' ) );
			case 'b2b':
				return array( 'info', CX_Sidrena_Export::b2b_message() );
			case 'nobazna':
				return array( 'error', CX_Sidrena_Export::no_bazna_message() );
			case 'nooib':
				return array( 'error', CX_Sidrena_Export::no_legal_id_message() );
			case 'busy':
				return array( 'info', __( 'The price list is being generated right now. As soon as that is done, it will be generated once more, with what you just saved.', 'cx-sidrena' ) );
			case '0':
				return array( 'error', __( 'The public price list could not be generated. Check uploads folder permissions.', 'cx-sidrena' ) . ' ' . self::retry_text() );
			case 'fail':
				return array( 'error', __( 'The public price list was not generated.', 'cx-sidrena' ) . ' ' . self::retry_text() );
		}

		return null;
	}

	public static function oib_typed() {
		$raw = isset( $_GET['cx_oib_typed'] ) ? (string) wp_unslash( $_GET['cx_oib_typed'] ) : '';
		$raw = sanitize_text_field( $raw );

		return function_exists( 'mb_substr' ) ? mb_substr( $raw, 0, 40, 'UTF-8' ) : substr( $raw, 0, 40 );
	}

	public function render_url_box( $label, $value, $open_url = '', $open_label = '', $open_class = 'button button-primary', $open_icon = 'dashicons-external', $code_id = '' ) {
		?>
		<div class="sidrena-cijena-urlbox">
			<span class="sidrena-cijena-urlbox__label"><?php echo esc_html( $label ); ?></span>
			<code<?php echo '' !== $code_id ? ' id="' . esc_attr( $code_id ) . '"' : ''; ?>><?php echo esc_html( $value ); ?></code>
			<div class="sidrena-cijena-urlbox__actions">
				<button type="button" class="button button-secondary sidrena-cijena-copy" data-copy="<?php echo esc_attr( $value ); ?>">
					<span class="dashicons dashicons-clipboard" aria-hidden="true"></span>
					<?php echo esc_html__( 'Copy', 'cx-sidrena' ); ?>
				</button>
				<?php if ( '' !== $open_url && '' !== $open_label ) : ?>
					<a class="<?php echo esc_attr( $open_class ); ?>" href="<?php echo esc_url( $open_url ); ?>" target="_blank" rel="noopener noreferrer">
						<span class="dashicons <?php echo esc_attr( $open_icon ); ?>" aria-hidden="true"></span>
						<?php echo esc_html( $open_label ); ?>
					</a>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	private function render_tab_proizvodi() {
		include CX_SIDRENA_PATH . 'includes/admin/tab-proizvodi.php';
	}

	private function render_tab_uvoz_izvoz() {
		include CX_SIDRENA_PATH . 'includes/admin/tab-uvoz-izvoz.php';
	}

	private function render_archive_shortcode_docs() {
		$settings = CX_Sidrena_Settings::instance();
		$code     = '[sidrena-arhiva]';
		$this->render_url_box( __( 'Archive shortcode', 'cx-sidrena' ), $code );
		if ( ! $settings->is_multi_poslovnica() ) {
			return;
		}

		$web = CX_Sidrena_Feed_Routes::instance()->webshop_oznaka();
		$this->render_url_box( $web, '[sidrena-arhiva oznaka="' . $web . '"]' );
		foreach ( CX_Sidrena_Poslovnice::instance()->all() as $outlet ) {
			$outlet_code = '[sidrena-arhiva oznaka="' . $outlet['oznaka'] . '"]';
			$outlet_name = '' !== $outlet['naziv'] ? $outlet['naziv'] : $outlet['oznaka'];
			$this->render_url_box( $outlet_name, $outlet_code );
		}
	}

	private function render_cjenik_shortcode_docs( $settings ) {
		$code = '[sidrena-cjenik]';
		$this->render_url_box( __( 'Table shortcode', 'cx-sidrena' ), $code );
		if ( $settings->is_multi_poslovnica() ) {
			foreach ( CX_Sidrena_Poslovnice::instance()->all() as $outlet ) {
				$outlet_code = '[sidrena-cjenik oznaka="' . $outlet['oznaka'] . '"]';
				$outlet_name = '' !== $outlet['naziv'] ? $outlet['naziv'] : $outlet['oznaka'];
				$this->render_url_box( $outlet_name, $outlet_code );
			}
		}
	}

	public function handle_settings_save() {
		CX_Sidrena_Admin_Save::instance()->handle_main_settings_save();
	}

	public function handle_catalog_save() {
		CX_Sidrena_Admin_Save::instance()->handle_catalog_save();
	}

	public function handle_prefix_choice() {
		$use     = isset( $_GET['sidrena_cijena_use_bazna'] );
		$dismiss = isset( $_GET['sidrena_cijena_dismiss_prefix'] );

		if ( ! $use && ! $dismiss ) {
			return;
		}

		if ( ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			return;
		}

		if ( $use ) {
			check_admin_referer( 'sidrena_cijena_use_bazna' );
			CX_Sidrena_Settings::instance()->apply_bazna_prefix();
			delete_option( CX_Sidrena_Settings::PREFIX_CHOICE_OPTION );
		} else {
			check_admin_referer( 'sidrena_cijena_dismiss_prefix' );
			$prefix = trim( (string) CX_Sidrena_Settings::instance()->get( 'prefix' ) );
			update_option( CX_Sidrena_Settings::PREFIX_CHOICE_OPTION, $prefix, false );
		}

		wp_safe_redirect( remove_query_arg( array( 'sidrena_cijena_use_bazna', 'sidrena_cijena_dismiss_prefix', '_wpnonce' ) ) );
		exit;
	}

	public function prefix_advice() {
		$prefix = trim( (string) CX_Sidrena_Settings::instance()->get( 'prefix' ) );
		if ( ! CX_Sidrena_Settings::is_generic_prefix( $prefix ) ) {
			return;
		}

		if ( (string) get_option( CX_Sidrena_Settings::PREFIX_CHOICE_OPTION, '' ) === $prefix ) {
			return;
		}

		$replacement = CX_Sidrena_Settings::bazna_replacement( $prefix );
		$here     = remove_query_arg( array_merge( wp_removable_query_args(), array( 'cx_outlet_error' ) ) );
		$use_url  = wp_nonce_url( add_query_arg( 'sidrena_cijena_use_bazna', '1', $here ), 'sidrena_cijena_use_bazna' );
		$keep_url = wp_nonce_url( add_query_arg( 'sidrena_cijena_dismiss_prefix', '1', $here ), 'sidrena_cijena_dismiss_prefix' );

		echo '<p class="description cx-settings__advice">';
		echo esc_html(
			sprintf(
				__( 'The label next to the price is “%1$s”. Customers may confuse it with the price they pay. The legal name is bazna cijena. Suggested label: %2$s.', 'cx-sidrena' ),
				$prefix,
				$replacement
			)
		);
		echo ' <a href="' . esc_url( $use_url ) . '">' . esc_html( sprintf(  __( 'Set “%s”', 'cx-sidrena' ), $replacement ) ) . '</a>';
		echo ' · <a href="' . esc_url( $keep_url ) . '">' . esc_html__( 'Keep current label', 'cx-sidrena' ) . '</a>';
		echo '</p>';
	}

	private function enqueue_bazna_screens() {
		wp_enqueue_script( 'cx-sidrena-admin-bazna', CX_SIDRENA_URL . 'assets/js/admin-bazna.js', array(), CX_SIDRENA_VERSION, true );
		wp_localize_script(
			'cx-sidrena-admin-bazna',
			'cxBazna',
			array(
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
				'statusNonce' => wp_create_nonce( 'cx_sidrena_status' ),
				'importNonce' => wp_create_nonce( 'cx_sidrena_import' ),
				't'           => array(
					'error'        => __( 'An error occurred. Please try again.', 'cx-sidrena' ),
					'noName'       => __( 'Enter the name of who confirmed.', 'cx-sidrena' ),
					'noConsent'    => __( 'Tick the confirmation.', 'cx-sidrena' ),
					'noFile'       => __( 'Choose a file.', 'cx-sidrena' ),
					'noDate'       => __( 'Enter the date of the confirmation.', 'cx-sidrena' ),
					'reading'      => __( 'Reading the file…', 'cx-sidrena' ),
					'retry'        => __( 'Connection lost. Trying again…', 'cx-sidrena' ),
					'product'      => __( 'Product', 'cx-sidrena' ),
					'sku'          => __( 'SKU', 'cx-sidrena' ),
					'line'         => __( 'Line', 'cx-sidrena' ),
					'nameInFile'   => __( 'Name in the file', 'cx-sidrena' ),
					'now'          => __( 'Now', 'cx-sidrena' ),
					'new'          => __( 'New', 'cx-sidrena' ),
					'bazna'        => __( 'Bazna cijena', 'cx-sidrena' ),
					'reason'       => __( 'Why', 'cx-sidrena' ),
					'none'         => __( 'none', 'cx-sidrena' ),
					'fromCategory' => __( '(from category)', 'cx-sidrena' ),
					'dayAdded'     => __( '(day added)', 'cx-sidrena' ),
					'waits'        => __( 'waits for Dates', 'cx-sidrena' ),
					'empty'        => __( 'Nothing here.', 'cx-sidrena' ),
					'noHistory'    => __( 'No imports yet.', 'cx-sidrena' ),
					'page'         => __( 'Page %1$d of %2$d', 'cx-sidrena' ),
					'prev'         => __( 'Previous', 'cx-sidrena' ),
					'next'         => __( 'Next', 'cx-sidrena' ),
					'confirmedBy'  => __( 'Confirmed by %1$s on %2$s', 'cx-sidrena' ),
					'fingerprint'  => __( 'File fingerprint: %s', 'cx-sidrena' ),
					'count'        => __( 'Products and variations: %d', 'cx-sidrena' ),
					'importN'      => __( 'Import (%d)', 'cx-sidrena' ),
					'imported'     => __( 'Imported: %d.', 'cx-sidrena' ),
					'notImported'  => __( 'Not imported: %d.', 'cx-sidrena' ),
					'noDateRows'   => __( 'Rows that take their date from Dates: %d. They wait until Dates are saved in Settings; the other rows can be imported now.', 'cx-sidrena' ),
					'waited'       => __( 'Not imported (they wait for Dates): %d. Save Dates in Settings, then import the same file again.', 'cx-sidrena' ),
					'lowest'       => __( 'Lowest price in 30 days', 'cx-sidrena' ),
					'runningWho'   => __( 'Confirmed by %1$s, started %2$s.', 'cx-sidrena' ),
					'stopAsk'      => __( 'Stop the import? What is already imported stays; the rest is not imported.', 'cx-sidrena' ),
					'stopped'      => __( 'Stopped. Not imported: %d.', 'cx-sidrena' ),
					'otherDone'    => __( 'The other import has finished. You can import your file now.', 'cx-sidrena' ),
					'openStatus'   => __( 'Open Status', 'cx-sidrena' ),
					'inProgress'   => __( 'In progress', 'cx-sidrena' ),
					'otherRunning' => __( 'Another import is running', 'cx-sidrena' ),
					'stopAskWho'   => __( 'Stop the import (confirmed by %1$s, started %2$s)? What is already imported stays; the rest is not imported.', 'cx-sidrena' ),
					'notStopped'   => __( 'Not stopped yet: some rows are being saved right now. The import goes on; press Stop import again in a moment.', 'cx-sidrena' ),
					'codesHead'    => __( 'Brand · EAN · Barcode', 'cx-sidrena' ),
					'codeLabels'   => array(
						'marka'  => __( 'Brand', 'cx-sidrena' ),
						'ean'    => __( 'EAN', 'cx-sidrena' ),
						'barkod' => __( 'Barcode', 'cx-sidrena' ),
					),
					'codeChange'   => __( '%1$s: %2$s → %3$s', 'cx-sidrena' ),
					'codeKept'     => __( '%1$s: %2$s from WooCommerce stays', 'cx-sidrena' ),
					'noChange'     => __( 'no change', 'cx-sidrena' ),
					'lost'         => __( 'The connection to the shop was lost. The import goes on without this page. Press Continue to show its progress again, or reload the page later.', 'cx-sidrena' ),
					'shownNote'    => __( 'The amounts come from your price list, with VAT, and the table shows them that way. Your shop enters prices without VAT, so the bazna cijena is saved without VAT, and the product page shows it as in this table.', 'cx-sidrena' ),
				),
				'statusUrl'   => CX_Sidrena_Admin_Status::url(),
				'priceFormat' => html_entity_decode( sprintf( get_woocommerce_price_format(), get_woocommerce_currency_symbol(), '%s' ), ENT_QUOTES, 'UTF-8' ),
				'decimal'     => wc_get_price_decimal_separator(),
			)
		);
	}

	public function enqueue_assets( $hook ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$is_product  = $screen && 'product' === $screen->id;
		$is_settings = in_array( $hook, array( 'woocommerce_page_sidrena-cijena', 'toplevel_page_sidrena-cijena' ), true );
		$is_list = $screen && 'edit-product' === $screen->id;

		if ( ! $is_product && ! $is_settings && ! $is_list ) {
			return;
		}

		wp_enqueue_style(
			'sidrena-cijena-admin',
			CX_SIDRENA_URL . 'assets/css/admin.css',
			array(),
			CX_SIDRENA_VERSION
		);

		if ( $is_list ) {
			return;
		}

		$script_deps = array( 'jquery' );
		if ( $is_settings && CX_Sidrena_Plugin::woocommerce_active() ) {
			if ( wp_style_is( 'woocommerce_admin_styles', 'registered' ) ) {
				wp_enqueue_style( 'woocommerce_admin_styles' );
			}
			if ( wp_script_is( 'selectWoo', 'registered' ) ) {
				wp_enqueue_script( 'selectWoo' );
				$script_deps[] = 'selectWoo';
			}
			wp_enqueue_script( 'wc-enhanced-select' );
		}

		wp_enqueue_script(
			'sidrena-cijena-admin',
			CX_SIDRENA_URL . 'assets/js/admin.js',
			$script_deps,
			CX_SIDRENA_VERSION,
			true
		);

		if ( $is_product ) {
			wp_enqueue_script(
				'cx-sidrena-admin-product',
				CX_SIDRENA_URL . 'assets/js/admin-product.js',
				array( 'jquery', 'jquery-ui-datepicker' ),
				CX_SIDRENA_VERSION,
				true
			);
		}

		if ( $is_settings ) {
			$catalog_choices = array();
			if ( ! CX_Sidrena_Plugin::woocommerce_active() ) {
				foreach ( CX_Sidrena_Catalog::instance()->all() as $row ) {
					$label = $row['naziv'];
					if ( '' !== $row['sku'] ) {
						$label .= ' (' . $row['sku'] . ')';
					}
					$catalog_choices[] = array(
						'id'    => $row['id'],
						'label' => $label,
					);
				}
			}

			wp_localize_script(
				'sidrena-cijena-admin',
				'sidrenaCijenaAdmin',
				array(
					'ajaxUrl'            => admin_url( 'admin-ajax.php' ),
					'importNonce'        => wp_create_nonce( 'sidrena_cijena_import' ),
					'importUrl'          => $this->get_settings_tab_url( 'import', array( 'uvoz' => 'cjenik' ) ),
					'productSearchNonce' => wp_create_nonce( 'search-products' ),
					'standalone'         => ! CX_Sidrena_Plugin::woocommerce_active(),
					'istiCjenik'         => CX_Sidrena_Settings::instance()->is_isti_cjenik(),
					'catalogIdPrefix'    => 'd',
					'cjmEnabled'         => CX_Sidrena_Settings::instance()->is_cjm_enabled(),
					'multiPoslovnica'    => CX_Sidrena_Settings::instance()->is_multi_poslovnica(),
					'defaultDate'        => (string) CX_Sidrena_Settings::instance()->get( 'default_date' ),
					'defaultPrefix'      => __( 'Bazna cijena', 'cx-sidrena' ),
					'unsavedConfirm'     => __( 'Your changes in Settings are not saved yet. This button saves only its own section, and those changes will be lost. Continue?', 'cx-sidrena' ),
					'outlets'            => $this->catalog_outlet_choices(),
					'catalogChoices'     => $catalog_choices,
					'productLabels'      => CX_Sidrena_Poslovnice::instance()->product_labels(),
					'i18n'               => array(
						'error'        => __( 'An error occurred. Please try again.', 'cx-sidrena' ),
						'copied'       => __( 'Copied', 'cx-sidrena' ),
						'noFile'       => __( 'Select a CSV or XML file.', 'cx-sidrena' ),
						'analyzing'    => __( 'Reading file…', 'cx-sidrena' ),
						'skuRequired'     => __( 'Select the column/node that contains SKU.', 'cx-sidrena' ),
						'skuOrIdRequired' => __( 'Select the column for SKU or ID.', 'cx-sidrena' ),
						'pageStatus'      => __( 'Page %1$d of %2$d', 'cx-sidrena' ),
						'noImport'     => __( 'Do not import', 'cx-sidrena' ),
						'chooseSku'    => __( 'Select SKU field', 'cx-sidrena' ),
						'importing'    => __( 'Import in progress…', 'cx-sidrena' ),
						'importDone'   => __( 'Import complete.', 'cx-sidrena' ),
						'rowsLabel'    => __( 'rows', 'cx-sidrena' ),
						'updated'      => __( 'updated', 'cx-sidrena' ),
						'skipped'      => __( 'skipped', 'cx-sidrena' ),
						'missing'      => __( 'SKU not found', 'cx-sidrena' ),
						'created'      => __( 'added', 'cx-sidrena' ),
						'importUnpub'  => __( "Services imported but not in the price list yet, because the file has no date or bazna cijena for them: %d. Today's price would be wrong for a service you already offer. Fill in what is missing in the table above; a service goes into the price list when you save.", 'cx-sidrena' ),
						'special'      => __( 'not imported: the retail price is a special form of sale, and the file has no name of that form (column naziv_posebnog_oblika), so it is not known which price it is. Import the price list downloaded from this page.', 'cx-sidrena' ),
						'other'        => __( 'not imported: these rows belong to another price list (another outlet or the webshop) and were left as they were. To change them, import the file into that outlet.', 'cx-sidrena' ),
						'unclear'      => __( 'not imported: a price in the row cannot be read for sure (1.234 can be one thousand two hundred and thirty-four or one point two three four). Nothing in these rows was changed. Write the price with its decimals, e.g. 1234,00 or 1,23, and import the file again.', 'cx-sidrena' ),
						'unclearRow'   => __( 'Row %d', 'cx-sidrena' ),
						'unclearItem'  => __( 'Item %d', 'cx-sidrena' ),
						'addProduct'    => __( 'Add product', 'cx-sidrena' ),
						'duplicate'     => __( 'Duplicate', 'cx-sidrena' ),
						'remove'        => __( 'Remove', 'cx-sidrena' ),
						'addRow'        => __( 'Add row', 'cx-sidrena' ),
						'copyShortcode' => __( 'Copy shortcode', 'cx-sidrena' ),
						'saveForCode'   => __( 'Save price list for shortcode', 'cx-sidrena' ),
						'dostupno'      => __( 'In stock', 'cx-sidrena' ),
						'nedostupno'    => __( 'Out of stock', 'cx-sidrena' ),
						'cjm'           => __( 'CJM', 'cx-sidrena' ),
						'cjmPlaceholder' => __( 'per kg/l', 'cx-sidrena' ),
						'oblikPlaceholder' => 'akcija',
						'jedinicaPlaceholder' => 'kg',
						'datePlaceholder'  => CX_Sidrena_Catalog::instance()->base_date(),
						'todayValue'       => CX_Sidrena_Archive::legal_date( 'd.m.Y.' ),
						'datumHelpRoba'    => sprintf( __( 'If you already offer this product, enter the day you started offering it (for an earlier day, %s). Its bazna cijena is its price on that day.', 'cx-sidrena' ), CX_Sidrena_Money::customer_date( CX_Sidrena_Catalog::instance()->base_date() ) ),
						'vrstaProizvod'    => __( 'Product', 'cx-sidrena' ),
						'vrstaUsluga'      => __( 'Service', 'cx-sidrena' ),
						'upitProductWarn'  => __( 'A product must have a displayed price (ZZP art. 7(1)). Enter it with its price, like your other products.', 'cx-sidrena' ),
						'datumHelpUsluga'  => sprintf( __( 'If you already offer this service, enter the day you started offering it (for an earlier day, %s) and, as the bazna cijena, its price on that day. Without it, the service is not in the price list.', 'cx-sidrena' ), CX_Sidrena_Money::customer_date( CX_Sidrena_Catalog::SERVICE_FROM ) ),
						'unpubRow'         => __( 'Not in the price list: no date or bazna cijena.', 'cx-sidrena' ),
						'badDate'          => __( 'This is not a real date, but it can be saved. Correct it, e.g. 10.9.2026.', 'cx-sidrena' ),
						'noBaznaRow'       => __( 'No bazna cijena.', 'cx-sidrena' ),
						'todayDate'        => CX_Sidrena_Money::customer_date( CX_Sidrena_Archive::legal_date( 'd.m.Y.' ) ),
						'serviceFrom'      => CX_Sidrena_Money::customer_date( CX_Sidrena_Catalog::SERVICE_FROM ),
						'regularPrice'     => __( 'Regular price', 'cx-sidrena' ),
						'webshop'          => __( 'Webshop', 'cx-sidrena' ),
						'rowCount'       => CX_Sidrena_Plugin::woocommerce_active() ? __( '%d items', 'cx-sidrena' ) : __( '%d products', 'cx-sidrena' ),
						'outletName'     => __( 'Name', 'cx-sidrena' ),
						'outletNameHelp' => __( 'Customers see it on this outlet\'s price list page and in the archive. Not included in the file name.', 'cx-sidrena' ),
						'outletOblik'    => __( 'Outlet type', 'cx-sidrena' ),
						'outletOblikHelp' => __( 'Goes into the file name exactly as written, e.g. prodavaonica.', 'cx-sidrena' ),
						'outletAddress'  => __( 'Outlet address', 'cx-sidrena' ),
						'outletAddressHelp' => __( 'Street, number and town, e.g. Ilica 150 Zagreb. Goes into the file name.', 'cx-sidrena' ),
						'outletCode'     => __( 'Outlet label', 'cx-sidrena' ),
						'outletCodeHelp' => __( 'E.g. P-01 or 002: letters without diacritics, digits and hyphens. Goes into the price list address (/sidrena-cijena-P-01.xml) and the file name. Once the outlet publishes its first price list, the label no longer changes.', 'cx-sidrena' ),
						'outletCodeEmpty' => __( 'Next free number', 'cx-sidrena' ),
						'outletCodeLocked' => __( 'This outlet has already published a price list, so its label no longer changes: the address of its price list must stay the same.', 'cx-sidrena' ),
						'outletSeq'      => __( 'Next storage number', 'cx-sidrena' ),
						'outletSeqHelp'  => __( 'Goes up by one with each new price list file. You can raise it, but not lower it.', 'cx-sidrena' ),
						'outletProducts' => __( 'Products', 'cx-sidrena' ),
						'outletAll'      => __( 'All published webshop products', 'cx-sidrena' ),
						'outletPicked'   => __( 'Selected products', 'cx-sidrena' ),
						'outletSearchHelp' => __( 'Search by name or SKU.', 'cx-sidrena' ),
						'outletProductsHelp' => __( 'Checked products move from the webshop\'s price list to this outlet\'s.', 'cx-sidrena' ),
						'outletPrices'   => __( 'This outlet\'s price list uses the webshop\'s prices. If prices at this outlet are different, the price list does not show them correctly.', 'cx-sidrena' ),
						'outletNone'       => __( 'No webshop products', 'cx-sidrena' ),
						'outletNoneHelp'   => __( 'Its price list is only its own items: imported from a file or entered under Additional items.', 'cx-sidrena' ),
						'outletNoneLocked' => __( 'Available once this place has its own price list. Import it first: after the import the place shows only its own items.', 'cx-sidrena' ),
						'outletNoneNew'    => __( 'Available once this place has its own price list. Save the place, then import its price list on the Import tab.', 'cx-sidrena' ),
						'outletPricesWeb'  => __( 'This place\'s price list uses the webshop\'s prices. If prices here are different, import this place\'s price list from a file.', 'cx-sidrena' ),
						'outletPricesImported' => __( 'This place\'s price list was imported from a file on %1$s (items: %2$d). The webshop\'s prices are not used for it.', 'cx-sidrena' ),
						'outletImportLink' => __( 'Import this place\'s price list', 'cx-sidrena' ),
						'outletNoAddress' => __( 'Enter the address. It goes into the official name of this outlet\'s price list file.', 'cx-sidrena' ),
						'outletNoOblik'  => __( 'Enter the type, e.g. prodavaonica. It goes into the official name of this outlet\'s price list file.', 'cx-sidrena' ),
						'outletCodeWebshop' =>  __( 'The webshop already has the label %s. Enter another one, or leave the field empty for the next free number.', 'cx-sidrena' ),
						'outletCodeTaken' =>  __( 'The outlet %2$s already has the label %1$s. Enter another one, or leave the field empty for the next free number.', 'cx-sidrena' ),
						'outletCodeOther' =>  __( 'Another outlet already has the label %s. Enter another one, or leave the field empty for the next free number.', 'cx-sidrena' ),
						'outletCodeArchive' =>  __( 'Old price lists in the archive have the label %s, so this outlet would show them in its archive. Enter another one, or leave the field empty for the next free number.', 'cx-sidrena' ),
						'outletNoProducts' => __( 'Choose at least one product, or All published webshop products.', 'cx-sidrena' ),
						'outletsRefused' => __( 'The outlets are not saved. The reason is next to the outlet below.', 'cx-sidrena' ),
						'outletsRefusedStored' =>  __( 'The outlets are not saved, so you see the state before your changes. Reason: %s', 'cx-sidrena' ),
						'outletsWhyAddress' => __( 'An outlet without an address can\'t be saved, because the address goes into the official name of its price list file.', 'cx-sidrena' ),
						'outletsWhyOblik'   => __( 'An outlet without a type can\'t be saved, because the type goes into the official name of its price list file.', 'cx-sidrena' ),
						'outletsWhyCode'    => __( 'The webshop, another outlet or old price lists in the archive already have the label you entered, or the outlet has published a price list in the meantime, so its label no longer changes.', 'cx-sidrena' ),
						'outletWebCodeTaken' =>  __( 'The outlet %2$s already has the label %1$s. Enter another label for the webshop: the address of the webshop\'s price list has no label, so it stays the same.', 'cx-sidrena' ),
						'outletWebCodeOther' =>  __( 'Another outlet already has the label %s. Enter another label for the webshop: the address of the webshop\'s price list has no label, so it stays the same.', 'cx-sidrena' ),
						'outletWebCodeEmpty' => __( 'An empty field means the label 001.', 'cx-sidrena' ),
						'outletsRefusedFields' => __( 'The outlets are not saved. The reason is next to the marked fields below.', 'cx-sidrena' ),
						'outletsWhyWebCode' => __( 'The label you entered for the webshop is already the label of an outlet.', 'cx-sidrena' ),
						'outletsUnconfirmed' => __( 'The outlets are not saved, because the page did not confirm that it had loaded all outlets, and saving could have deleted the ones it did not show. Your saved outlets have not changed. Refresh the page and make your changes again.', 'cx-sidrena' ),
						'istiRefused'    => __( 'Not saved: %s has its own price list, so the same price list for all places of sale can\'t be turned on. Turn it off and save again.', 'cx-sidrena' ),
						'outletsBusy'    => __( 'The outlets are not saved, because they were also being saved somewhere else at the same moment, for example in another browser tab. Your changes are still here. Click Save outlets again.', 'cx-sidrena' ),
						'searchProducts' => __( 'Search product…', 'cx-sidrena' ),
						'noCatalog'      => __( 'First add products on the Products tab.', 'cx-sidrena' ),
						'chooseOutlet'   => __( 'Select the outlet to import into.', 'cx-sidrena' ),
						'removeOutlet'   => __( 'Remove outlet', 'cx-sidrena' ),
					),
				)
			);

			wp_enqueue_script(
				'sidrena-cijena-admin-catalog',
				CX_SIDRENA_URL . 'assets/js/admin-catalog.js',
				array( 'sidrena-cijena-admin' ),
				CX_SIDRENA_VERSION,
				true
			);
			if ( ! CX_Sidrena_Plugin::woocommerce_active() ) {
				wp_enqueue_script(
					'sidrena-cijena-admin-import',
					CX_SIDRENA_URL . 'assets/js/admin-import.js',
					array( 'sidrena-cijena-admin' ),
					CX_SIDRENA_VERSION,
					true
				);
			}
			wp_enqueue_script(
				'sidrena-cijena-admin-outlets',
				CX_SIDRENA_URL . 'assets/js/admin-outlets.js',
				array( 'sidrena-cijena-admin' ),
				CX_SIDRENA_VERSION,
				true
			);
			if ( CX_Sidrena_Plugin::woocommerce_active() ) {
				$this->enqueue_bazna_screens();
				if ( 'import' === $this->get_settings_tab() ) {
					$this->enqueue_import_screen();
				}
			}
		}
	}

	public static function targets_for_screen( $targets ) {
		if ( ! is_array( $targets ) || ! isset( $targets['places'] ) || ! is_array( $targets['places'] ) ) {
			return $targets;
		}
		foreach ( $targets['places'] as $i => $place ) {
			if ( isset( $place['imported']['at'] ) && is_numeric( $place['imported']['at'] ) ) {
				$targets['places'][ $i ]['imported']['on'] = wp_date( 'j.n.Y.', (int) $place['imported']['at'] );
			}
		}
		return $targets;
	}

	private function enqueue_import_screen() {
		wp_enqueue_style( 'cx-sidrena-admin-import', CX_SIDRENA_URL . 'assets/css/admin-import.css', array( 'sidrena-cijena-admin' ), CX_SIDRENA_VERSION );
		wp_enqueue_script( 'cx-sidrena-admin-uvoz', CX_SIDRENA_URL . 'assets/js/admin-uvoz-cjenika.js', array(), CX_SIDRENA_VERSION, true );

		$bulk        = class_exists( 'CX_Sidrena_Bulk_Import' ) ? CX_Sidrena_Bulk_Import::instance() : null;
		$has_targets = $bulk && method_exists( $bulk, 'targets' );
		$za = isset( $_GET['za'] ) ? preg_replace( '/[^A-Za-z0-9-]/', '', (string) wp_unslash( $_GET['za'] ) ) : '';

		wp_localize_script(
			'cx-sidrena-admin-uvoz',
			'cxUvoz',
			array(
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
				'nonce'       => wp_create_nonce( 'sidrena_cijena_import' ),
				'hasTargets'  => $has_targets,
				'targets'     => $has_targets ? self::targets_for_screen( $bulk->targets() ) : null,
				'za'          => $za,
				'today'       => wp_date( 'Y-m-d' ),
				'outletsUrl'  => $this->get_settings_tab_url( 'settings' ) . '#cx-outlets',
				'templateUrl' => add_query_arg(
					array(
						'action' => 'sidrena_cijena_import_template',
						'nonce'  => wp_create_nonce( 'sidrena_cijena_import' ),
					),
					admin_url( 'admin-ajax.php' )
				),
				'priceFormat' => html_entity_decode( sprintf( get_woocommerce_price_format(), get_woocommerce_currency_symbol(), '%s' ), ENT_QUOTES, 'UTF-8' ),
				'decimal'     => wc_get_price_decimal_separator(),
				't'           => array(
					'error'       => __( 'An error occurred. Please try again.', 'cx-sidrena' ),
					'retry'       => __( 'Connection lost. Trying again…', 'cx-sidrena' ),
					'noFile'      => __( 'Choose a file.', 'cx-sidrena' ),
					'noName'      => __( 'Enter the name of who confirmed.', 'cx-sidrena' ),
					'noConsent'   => __( 'Tick the confirmation.', 'cx-sidrena' ),
					'noDate'      => __( 'Enter the date of the confirmation.', 'cx-sidrena' ),
					'selectFile'  => __( 'Select CSV or XML', 'cx-sidrena' ),
					'orDrop'      => __( 'or drop the file here', 'cx-sidrena' ),
					'upload'      => __( 'Upload', 'cx-sidrena' ),
					'template'    => __( 'Download template', 'cx-sidrena' ),
					'reading'     => __( 'Reading the file…', 'cx-sidrena' ),
					'cancel'      => __( 'Cancel', 'cx-sidrena' ),
					'importing'   => __( 'Importing…', 'cx-sidrena' ),
					'importN'     => __( 'Import (%d)', 'cx-sidrena' ),
					'notImported' => __( 'Not imported: %d.', 'cx-sidrena' ),
					'openList'    => __( 'Open price list', 'cx-sidrena' ),
					'again'       => __( 'Import another file', 'cx-sidrena' ),
					'whoConfirmed' => __( 'Who confirmed this file for the shop. Kept with the import as proof.', 'cx-sidrena' ),
					'confirmedBy' => __( 'Confirmed by', 'cx-sidrena' ),
					'noHistory'   => __( 'No imports yet.', 'cx-sidrena' ),
					'inProgress'  => __( 'In progress', 'cx-sidrena' ),
					'page'        => __( 'Page %1$d of %2$d', 'cx-sidrena' ),
					'prev'        => __( 'Previous', 'cx-sidrena' ),
					'next'        => __( 'Next', 'cx-sidrena' ),
					'fName'       => __( 'Name', 'cx-sidrena' ),
					'fRegular'    => __( 'Regular price', 'cx-sidrena' ),
					'fSku'        => __( 'SKU', 'cx-sidrena' ),
					'fType'       => __( 'Type', 'cx-sidrena' ),
					'fSale'       => __( 'Sale price', 'cx-sidrena' ),
					'fBazna'      => __( 'Bazna cijena', 'cx-sidrena' ),
					'fBaznaDate'  => __( 'Bazna cijena date', 'cx-sidrena' ),
					'fBrand'      => __( 'Brand', 'cx-sidrena' ),
					'fBarcode'    => __( 'Barcode', 'cx-sidrena' ),
					'fUnit'       => __( 'Unit of measure', 'cx-sidrena' ),
					'fUnitPrice'  => __( 'Price per unit', 'cx-sidrena' ),
					'fSpecial'    => __( 'Special form', 'cx-sidrena' ),
					'cLine'       => __( 'Line', 'cx-sidrena' ),
					'cName'       => __( 'Name', 'cx-sidrena' ),
					'cSku'        => __( 'SKU', 'cx-sidrena' ),
					'cType'       => __( 'Type', 'cx-sidrena' ),
					'cBazna'      => __( 'Bazna cijena', 'cx-sidrena' ),
					'cDate'       => __( 'Date', 'cx-sidrena' ),
					'cWhy'        => __( 'Why', 'cx-sidrena' ),
					'lineN'       => __( 'Row %d', 'cx-sidrena' ),
					'tNew'        => __( 'New', 'cx-sidrena' ),
					'tSame'       => __( 'Unchanged', 'cx-sidrena' ),
					'T7'          => __( 'The webshop\'s price list of services that are not products in WooCommerce, for example fitting or engraving.', 'cx-sidrena' ),
					'T8'          => __( '%1$s (%2$s)', 'cx-sidrena' ),
					'T9'          => __( 'This place has no imported price list yet.', 'cx-sidrena' ),
					'T10'         => __( 'This place\'s price list was imported on %1$s (items: %2$d). A new import replaces it.', 'cx-sidrena' ),
					'T10w'        => __( 'The webshop\'s price list has services: %d. A new import replaces them.', 'cx-sidrena' ),
					'T11'         => __( 'Price list for', 'cx-sidrena' ),
					'T11a'        => __( 'Webshop (services only)', 'cx-sidrena' ),
					'T12'         => __( 'Leave this import? Nothing has been written yet.', 'cx-sidrena' ),
					'T13'         => __( 'File', 'cx-sidrena' ),
					'T14'         => __( 'Columns', 'cx-sidrena' ),
					'T15'         => __( 'Preview', 'cx-sidrena' ),
					'T16'         => __( 'Confirm', 'cx-sidrena' ),
					'T17'         => __( 'You have no place of sale yet. For a shop\'s price list, add one in Settings, under Places of sale.', 'cx-sidrena' ),
					'T18'         => __( 'Open Places of sale', 'cx-sidrena' ),
					'T19'         => __( 'The same price list for all places of sale is turned on, so no place has its own price list. If this place has its own prices, turn it off in Settings, under Places of sale.', 'cx-sidrena' ),
					'T22'         => __( 'There are no rows in the file.', 'cx-sidrena' ),
					'T23'         => __( 'Letters such as č, ć and ž can\'t be read in this file. Save it as CSV UTF-8 and upload it again.', 'cx-sidrena' ),
					'T104'        => $bulk ? CX_Sidrena_Bulk_Import::too_many_rows_message() : '',
					'T24'         => __( 'Which column is which?', 'cx-sidrena' ),
					'T25'         => __( 'We picked them from the column names. Check them, then go on.', 'cx-sidrena' ),
					'T26'         => __( '— not imported —', 'cx-sidrena' ),
					'T27'         => __( 'e.g. %s', 'cx-sidrena' ),
					'T28'         => __( 'required', 'cx-sidrena' ),
					'T28b'        => __( 'SKU or row ID required', 'cx-sidrena' ),
					'T29'         => __( 'More columns', 'cx-sidrena' ),
					'T29b'        => __( 'Row ID (d1, d2 …)', 'cx-sidrena' ),
					'T30'         => __( 'Goods: %1$d · Services: %2$d', 'cx-sidrena' ),
					'T31'         => __( 'Without a Type column every row is goods.', 'cx-sidrena' ),
					'T32'         => __( 'Every row is imported as a service, except those marked as goods in the Type column.', 'cx-sidrena' ),
					'T33'         => __( 'Next step', 'cx-sidrena' ),
					'T34'         => __( 'Choose a column for Name, for Regular price, and for SKU or Row ID.', 'cx-sidrena' ),
					'T35'         => __( 'Back', 'cx-sidrena' ),
					'T36'         => __( '%1$s · rows: %2$d', 'cx-sidrena' ),
					'T38'         => __( 'Changed', 'cx-sidrena' ),
					'T39'         => __( 'Waits', 'cx-sidrena' ),
					'T40'         => __( 'Won\'t be imported', 'cx-sidrena' ),
					'T40b'        => __( 'Price', 'cx-sidrena' ),
					'T41'         => __( "Only the webshop's services are imported here. Goods from WooCommerce have their own import (Bazna cijene of products); goods in Additional items are edited there.", 'cx-sidrena' ),
					'T42a'        => __( 'No name.', 'cx-sidrena' ),
					'T42b'        => __( 'No price.', 'cx-sidrena' ),
					'T43'         => __( 'The amount is not clear: %s', 'cx-sidrena' ),
					'T44'         => __( 'goods', 'cx-sidrena' ),
					'T45'         => __( 'service', 'cx-sidrena' ),
					'T46'         => __( '%s (default)', 'cx-sidrena' ),
					'T47'         => __( 'A service without a date or bazna cijena: saved, but not in the price list until it has both.', 'cx-sidrena' ),
					'T47b'        => __( 'Belongs to another place of sale (%s).', 'cx-sidrena' ),
					'T47c'        => __( 'No SKU or row ID: without it, every new import would add this row again.', 'cx-sidrena' ),
					'T47d'        => __( 'The same SKU or row ID as row %d. Only that row is imported.', 'cx-sidrena' ),
					'T47s'        => __( 'The price is a special form of sale (DA), but the row has no name of that form, so it is not known which price it is. If the file has a column with that name, choose it under More columns.', 'cx-sidrena' ),
					'T47n'        => __( 'Goods without a bazna cijena are not imported. Add the bazna cijena and its date to the file.', 'cx-sidrena' ),
					'T48'         => __( 'Will be removed', 'cx-sidrena' ),
					'T48b'        => __( 'Items removed from the price list: %d. The list is in the preview, under Will be removed.', 'cx-sidrena' ),
					'T48c'        => __( 'Not in this file.', 'cx-sidrena' ),
					'T49'         => __( 'No row in this file can be imported. The reasons are in the table.', 'cx-sidrena' ),
					'T49w'        => __( 'This file is not imported: none of its rows would go into the price list, so the waiting services are not saved either. Add their date and bazna cijena to the file, then upload it again.', 'cx-sidrena' ),
					'T52'         => __( 'The price list changed after the preview, so nothing was written. Upload the file again.', 'cx-sidrena' ),
					'T52b'        => __( 'The places of sale changed after the preview, so nothing was written. Upload the file again.', 'cx-sidrena' ),
					'T52c'        => __( 'The import could not be saved, so nothing was written. Upload the file again. If it happens again, tell us.', 'cx-sidrena' ),
					'T53'         => __( 'Imported into the price list of %1$s: %2$d (goods %3$d, services %4$d).', 'cx-sidrena' ),
					'T53b'        => __( 'Removed from the price list: %d.', 'cx-sidrena' ),
					'T53c'        => __( '%s now shows only the items from the file. You can give it the webshop\'s products back in Settings, under Places of sale.', 'cx-sidrena' ),
					'T54'         => __( 'Imported into the webshop\'s price list of services: %d.', 'cx-sidrena' ),
					'T55'         => __( 'Services waiting for a date or bazna cijena: %d. They are not in the price list until they have both: import a file with them, or enter them in Settings, under Additional items.', 'cx-sidrena' ),
					'T56'         => __( 'The price list is published within a few minutes.', 'cx-sidrena' ),
					'T57'         => __( '%1$d of %2$d rows', 'cx-sidrena' ),
					'T59'         => __( 'Keep this page open while the file is read. Nothing has been written yet.', 'cx-sidrena' ),
					'T61'         => __( 'Bazna cijene (webshop)', 'cx-sidrena' ),
					'T62a'        => __( 'Price list: %s', 'cx-sidrena' ),
					'T62b'        => __( 'Services (webshop)', 'cx-sidrena' ),
					'T80'         => __( '%1$s shows the webshop\'s products (%2$d).', 'cx-sidrena' ),
					'T80p'        => __( 'This place shows %d webshop products today. After the import it will show only the items from this file. You can give it the webshop\'s products back in Settings, under Places of sale.', 'cx-sidrena' ),
					'T80c'        => __( 'When you confirm, %1$s stops showing the webshop\'s products (%2$d) and shows only the items from this file.', 'cx-sidrena' ),
					'T80n'        => __( '%s is set to show the webshop\'s products.', 'cx-sidrena' ),
					'T80pn'       => __( 'This place is set to show the webshop\'s products. After the import it will show only the items from this file. You can give it the webshop\'s products back in Settings, under Places of sale.', 'cx-sidrena' ),
					'T80cn'       => __( 'When you confirm, %s stops showing the webshop\'s products and shows only the items from this file.', 'cx-sidrena' ),
					'T20a'        => __( 'Select Excel, CSV or XML', 'cx-sidrena' ),
					'T20n'        => __( 'Upload the export from your till as it is: Excel, CSV or XML. You choose the columns in the next step.', 'cx-sidrena' ),
					'T21n'        => __( 'This Excel file can\'t be read. Open it in Excel, save it as CSV UTF-8 and upload that file.', 'cx-sidrena' ),
					'T21o'        => __( 'This is an OpenDocument (.ods) file, which can\'t be read here. Save it as Excel (.xlsx) or CSV and upload that file.', 'cx-sidrena' ),
					'T21x'        => __( 'Upload an Excel, CSV or XML file.', 'cx-sidrena' ),
					'T25o'        => __( 'We couldn\'t tell the columns from their names. Choose each one by the examples in its list.', 'cx-sidrena' ),
					'T25z'        => __( 'The columns are set as in the last import of this price list. Check them, then go on.', 'cx-sidrena' ),
					'T25r'        => __( 'This file doesn\'t have the same columns as the last import of this price list, so we picked them again. Check them, then go on.', 'cx-sidrena' ),
					'T90'         => __( 'Column names', 'cx-sidrena' ),
					'T90a'        => __( 'in row %1$d: %2$s', 'cx-sidrena' ),
					'T90b'        => __( 'the file has none', 'cx-sidrena' ),
					'T91'         => __( 'The rows above the names are skipped and not saved.', 'cx-sidrena' ),
					'T92'         => __( 'Column %d', 'cx-sidrena' ),
					'T27b'        => __( '%1$s · e.g. %2$s', 'cx-sidrena' ),
					'T98'         => __( 'Start of the file', 'cx-sidrena' ),
					'T98a'        => __( 'is skipped', 'cx-sidrena' ),
					'T98b'        => __( 'column names', 'cx-sidrena' ),
					'T98c'        => __( 'group heading', 'cx-sidrena' ),
					'T99'         => __( 'Only the first sheet is read: %s.', 'cx-sidrena' ),
					'T94'         => __( 'Without a Type column, the items under the heading “%s” are services and the others are goods.', 'cx-sidrena' ),
					'T94w'        => __( 'Without a Type column, the items under the heading “%s” are services. The others are goods and are not imported here.', 'cx-sidrena' ),
					'T96'         => __( 'Without a bazna cijena, goods are not imported. If the bazna cijena is the same as the price, choose the same column as for Regular price.', 'cx-sidrena' ),
					'T96b'        => __( 'Without a bazna cijena, new items take their price as the bazna cijena.', 'cx-sidrena' ),
					'T96c'        => __( 'Without a bazna cijena, new goods with a date in the file are not imported. New items without a date take their price as the bazna cijena and today\'s date.', 'cx-sidrena' ),
					'T97'         => __( 'Without a date column, services wait for their date, and goods take the default date from Settings: %s.', 'cx-sidrena' ),
					'T97d'        => __( 'Without a date column, services wait for their date, and goods take the date of “Other goods” from Dates in Settings: %s.', 'cx-sidrena' ),
					'T97b'        => __( 'Without a date column, new items are dated today.', 'cx-sidrena' ),
					'T93'         => __( 'Group headings (%1$d) are not items and are not imported: %2$s.', 'cx-sidrena' ),
					'T88'         => __( 'New, dated today', 'cx-sidrena' ),
					'T88a'        => __( 'This place has never had these items, and the file has no date for their bazna cijena. Their date is today, %s, and their bazna cijena is the one in the file or, if it has none, the price.', 'cx-sidrena' ),
					'T89'         => __( '%s (from before)', 'cx-sidrena' ),
					'T89d'        => __( '%s (today)', 'cx-sidrena' ),
					'T89a'        => __( 'Back in the price list: %d. They keep their earlier bazna cijena and its date.', 'cx-sidrena' ),
					'T95'         => __( 'Like an existing SKU', 'cx-sidrena' ),
					'T95a'        => __( 'The same as the existing SKU %s, apart from a dot, leading zeros, spaces or letter case. To import it as an item of its own, add its bazna cijena and date to the file.', 'cx-sidrena' ),
					'T95b'        => __( 'SKUs that match existing ones apart from a dot, leading zeros or spaces: %d. These are not imported. If they are the same items, their SKUs were probably changed when the file was saved again in Excel (12.050 → 12050, 0345 → 345): upload the file as your till gave it. If they are different items, add their bazna cijena and date to the file.', 'cx-sidrena' ),
					'W2'          => __( '%s (not a real date)', 'cx-sidrena' ),
					'W3'          => __( 'Items whose date is not a real date (%1$d) will be imported with that date as it is. Their lines in the file: %2$s. You can correct the date there, e.g. 10.9.2026., and upload the file again.', 'cx-sidrena' ),
					'T88b'        => __( 'New items dated today: %1$d. Their bazna cijena is dated %2$s, the day they were first offered. If any of them was offered before, add its bazna cijena and date to the file and upload it again.', 'cx-sidrena' ),
					'T88c'        => __( 'New, dated today: %d.', 'cx-sidrena' ),
					'T95c'        => __( 'SKUs like existing ones are not imported: %d. If they are the same items under a changed SKU, their old SKUs are under Will be removed, and confirming removes them from the price list.', 'cx-sidrena' ),
				),
			)
		);
	}

	public function render_simple_fields() {
		CX_Sidrena_Product_Fields::instance()->render_simple_fields();
	}

	public function render_variation_fields( $loop, $variation_data, $variation ) {
		CX_Sidrena_Product_Fields::instance()->render_variation_fields( $loop, $variation_data, $variation );
	}

	public function save_simple_fields( $product ) {
		CX_Sidrena_Fields::save_simple( $product );
	}

	public function save_variation_fields( $variation_id, $i ) {
		CX_Sidrena_Fields::save_variation( $variation_id, $i );
	}
}
