<?php

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/admin/class-admin-status.php';
require_once __DIR__ . '/admin/class-admin-products.php';
require_once __DIR__ . '/admin/class-admin-quick-edit.php';
require_once __DIR__ . '/admin/class-admin-settings.php';
require_once __DIR__ . '/admin/class-admin-pricelist.php';
require_once __DIR__ . '/admin/class-admin-bulk.php';

class CX_Sidrena_Admin {

	private static $instance = null;

	private static $screens = array();

	const FLASH = 'cx_sidrena_flash';

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function admin_body_class( $classes ) {
		return $this->on_plugin_screen() ? $classes . ' sidrena-cijena-screen' : $classes;
	}

	public function hide_footer_thankyou() {
		if ( $this->on_plugin_screen() ) {
			print( '<style id="sidrena-cijena-footer-thankyou">#footer-thankyou,#footer-left{display:none!important}</style>' );
		}
	}

	public function filter_admin_footer_text( $text ) {
		return $this->on_plugin_screen() ? '' : $text;
	}

	const SCREEN_IDS = array( 'woocommerce_page_sidrena-cijena', 'toplevel_page_sidrena-cijena' );

	private static function arg( $name ) {
		return array_key_exists( $name, $_GET ) && is_scalar( $_GET[ $name ] ) ? sanitize_key( wp_unslash( (string) $_GET[ $name ] ) ) : '';
	}

	private function on_plugin_screen() {
		if ( 'sidrena-cijena' === self::arg( 'page' ) ) {
			return true;
		}
		$current = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		return is_object( $current ) && in_array( $current->id, self::SCREEN_IDS, true );
	}

	private function __construct() {
		$save = CX_Sidrena_Admin_Save::instance();
		$hook = static function ( $rows ) {
			foreach ( $rows as $row ) {
				add_filter( $row[0], $row[1], isset( $row[2] ) ? $row[2] : 10, isset( $row[3] ) ? $row[3] : 1 );
			}
		};
		$hook(
			array(
				array( 'admin_menu', array( $this, 'register_menu' ), 60 ),
				array( 'admin_init', array( $this, 'redirect_old_urls' ), 1 ),
				array( 'admin_page_access_denied', array( $this, 'redirect_old_check_page' ) ),
				array( 'admin_init', array( $this, 'handle_settings_save' ) ),
				array( 'admin_init', array( $save, 'handle_export_bazna' ) ),
				array( 'admin_init', array( $this, 'handle_poslovnice_save' ) ),
				array( 'admin_init', array( $this, 'handle_catalog_save' ) ),
				array( 'admin_init', array( $save, 'handle_base_retry' ) ),
				array( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ), 20 ),
				array( 'admin_body_class', array( $this, 'admin_body_class' ) ),
				array( 'removable_query_args', array( $this, 'removable_query_args' ) ),
				array( 'admin_head', array( $this, 'hide_footer_thankyou' ) ),
				array( 'admin_footer', array( $this, 'hide_footer_thankyou' ), 999 ),
				array( 'admin_footer_text', array( $this, 'filter_admin_footer_text' ), 999 ),
				array( 'admin_init', array( $this, 'handle_prefix_choice' ) ),
				array( 'admin_post_' . CX_Sidrena_Admin_Save::KEPT_MONTH, array( $save, 'handle_kept_month' ) ),
			)
		);
		CX_Sidrena_Admin_Settings::register();
		CX_Sidrena_Admin_Pricelist::register();
		$woo_on = CX_Sidrena_Plugin::woocommerce_active();
		if ( ! $woo_on ) {
			return;
		}

		CX_Sidrena_Admin_Status::instance();
		$product = CX_Sidrena_Product_Fields::instance();
		$hook(
			array(
				array( 'woocommerce_product_options_pricing', array( $product, 'render_block' ) ),
				array( 'woocommerce_variation_options_pricing', array( $product, 'render_variation_block' ), 10, 3 ),
				array( 'woocommerce_variation_options_pricing', array( $product, 'render_variation_history' ), 12, 3 ),
				array( 'woocommerce_admin_process_product_object', array( 'CX_Sidrena_Fields', 'save_simple' ) ),
				array( 'woocommerce_save_product_variation', array( 'CX_Sidrena_Fields', 'save_variation' ), 10, 2 ),
				array( 'product_type_options', array( $product, 'service_type_option' ) ),
				array( 'woocommerce_product_options_general_product_data', array( $product, 'render_service_marker' ) ),
				array( 'woocommerce_admin_process_product_object', array( $product, 'save_service_mark' ) ),
				array( 'woocommerce_product_options_general_product_data', array( $product, 'render_exclude_field' ) ),
				array( 'woocommerce_admin_process_product_object', array( $product, 'save_exclude_mark' ) ),
				array( 'woocommerce_variation_options_pricing', array( $product, 'render_variation_exclude' ), 11, 3 ),
				array( 'woocommerce_save_product_variation', array( $product, 'save_variation_exclude' ), 10, 2 ),
			)
		);
		CX_Sidrena_Admin_Products::instance();
		CX_Sidrena_Admin_Quick_Edit::instance();
	}

	public function register_menu() {
		$name = 'Cx-sidrena';
		$item   = array( $name, $name, CX_Sidrena_Plugin::manage_capability(), 'sidrena-cijena', array( $this, 'render_settings_page' ) );
		$woo_on = CX_Sidrena_Plugin::woocommerce_active();
		call_user_func_array(
			$woo_on ? 'add_submenu_page' : 'add_menu_page',
			$woo_on ? array_merge( array( 'woocommerce' ), $item ) : array_merge( $item, array( 'dashicons-tag', 56 ) )
		);
	}

	public function render_settings_page() {
		$allowed = CX_Sidrena_Plugin::current_user_can_manage();
		if ( ! $allowed ) {
			return;
		}
		$tab = $this->current_tab();
		echo '<div class="wrap sidrena-cijena-settings cx-ui">';
		if ( 'setup' !== $tab || ! self::has_screen( 'setup' ) ) {
			$this->render_header( $tab );
		}
		echo '<hr class="wp-header-end" />';
		$note = self::flash( $tab );
		if ( null !== $note && '' !== $note['text'] ) {
			printf( '<p class="cx-flash cx-flash--%1$s" data-anchor="%2$s">%3$s</p>', esc_attr( $note['kind'] ), esc_attr( $note['anchor'] ), esc_html( $note['text'] ) );
		}
		foreach ( $this->old_notices( $tab ) as $box ) {
			printf( '<div class="notice notice-%1$s%2$s"%3$s>%4$s</div>', esc_attr( $box[0] ), $box[1] ? ' is-dismissible' : '', '' !== $box[2] ? ' id="' . esc_attr( $box[2] ) . '"' : '', $box[3] );
			if ( 'cx-base-step' === $box[2] && 'warning' === $box[0] ) {
				self::base_retry_form( $tab );
			}
		}
		do_action( 'sidrena_cijena_settings_notices', $tab );
		echo '<div class="sidrena-cijena-panels">';
		$this->render_screen( $tab );
		echo '</div></div>';
	}

	private function old_notices( $tab ) {
		$p     = static function ( $text ) {
			return '<p>' . esc_html( $text ) . '</p>';
		};
		$boxes = array();
		$own   = 'settings' === $tab && self::has_screen( 'settings' );
		$dates = $own ? null : self::dates_error_notice();
		if ( null !== $dates ) {
			$boxes[] = array( 'error', false, '', $p( $dates ) );
		}
		$number = $own ? null : self::oib_notice();
		if ( null !== $number ) {
			$boxes[] = array( $number[0], false, '', $p( $number[1] ) );
		}
		$refused = self::items_refused_notice();
		if ( null !== $refused ) {
			$boxes[] = array( 'error', false, '', $p( $refused ) );
		}
		foreach ( self::saved_notices( self::arg( 'updated' ) ) as $said ) {
			$boxes[] = array( $said[0], true, '', $p( $said[1] ) );
		}
		$built = '1' === self::arg( 'sidrena_xml' ) && ! $own;
		if ( $built ) {
			$address = CX_Sidrena_Export::instance()->get_public_url();
			$body    = CX_Sidrena_Settings::instance()->is_multi_poslovnica()
				? esc_html__( 'The public price lists of the places of sale have been generated.', 'cx-sidrena' )
				: esc_html__( 'The public price list has been built.', 'cx-sidrena' ) . sprintf( ' <a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>', esc_url( $address ), esc_html( $address ) );
			$boxes[] = array( 'success', true, '', '<p>' . $body . esc_html( self::fallback_text() ) . '</p>' );
		} else {
			$other = $own ? null : self::xml_notice();
			if ( null !== $other ) {
				$boxes[] = array( $other[0], true, '', $p( $other[1] ) );
			}
		}
		$step = self::base_step_view();
		if ( null !== $step && ( 'success' === $step[0] || in_array( $tab, array( 'settings', 'pricelist' ), true ) ) ) {
			$body    = 'warning' === $step[0] ? $p( $step[1] ) . '<p>' . self::base_retry_button( 'button' ) . '</p>' : $p( $step[1] );
			$boxes[] = array( $step[0], 'success' === $step[0], 'cx-base-step', $body );
		}

		return $boxes;
	}

	private function known_tabs() {
		$known  = array();
		$woo_on = CX_Sidrena_Plugin::woocommerce_active();
		if ( $woo_on ) {
			$known['status'] = array( 'label' => __( 'Status', 'cx-sidrena' ), 'icon' => 'dashicons-yes-alt' );
		}
		if ( apply_filters( 'cx_sidrena_import_available', false ) ) {
			$known['import'] = array( 'label' => __( 'Import', 'cx-sidrena' ), 'icon' => 'dashicons-upload' );
		}
		$known['settings'] = array( 'label' => __( 'Settings', 'cx-sidrena' ), 'icon' => 'dashicons-admin-generic' );
		$all = apply_filters( 'sidrena_cijena_settings_tabs', $known );

		return is_array( $all ) ? $all : $known;
	}

	private function current_tab() {
		$asked = self::arg( 'tab' );
		if ( in_array( $asked, array( 'pricelist', 'setup' ), true ) || ( '' !== $asked && array_key_exists( $asked, $this->known_tabs() ) ) ) {
			return $asked;
		}
		if ( array_key_exists( 'sidrena_xml', $_GET ) ) {
			return 'settings';
		}
		$first = array_keys( $this->segments() );

		return (string) reset( $first );
	}

	const OLD_TABS = array(
		'postavke'   => 'cx-label',
		'javni-xml'  => 'cx-public',
		'proizvodi'  => 'cx-items',
		'poslovnice' => 'cx-outlets',
		'uvoz-izvoz' => 'cx-outlets-import',
	);

	const OLD_ANCHORS = array(
		'settings' => array(
			'cx-label'          => array( 'settings', 'appearance', array() ),
			'cx-badge'          => array( 'settings', 'appearance', array() ),
			'cx-n30'            => array( 'settings', 'appearance', array() ),
			'cx-dates'          => array( 'settings', 'basic', array() ),
			'cx-oib-row'        => array( 'settings', 'basic', array() ),
			'cx-public'         => array( 'pricelist', '', array() ),
			'cx-kept'           => array( 'pricelist', '', array() ),
			'cx-outlets'        => array( 'pricelist', '', array() ),
			'cx-isti-cjenik'    => array( 'pricelist', '', array() ),
			'cx-items'          => array( 'pricelist', 'items', array( 'outlet' => 'webshop' ) ),
			'cx-upit'           => array( 'pricelist', 'items', array( 'outlet' => 'webshop' ) ),
			'cx-outlets-import' => array( 'import', '', array( 'mode' => 'cjenik' ) ),
			'cx-options'        => array( 'settings', 'advanced', array() ),
			'cx-advanced'       => array( 'settings', 'advanced', array() ),
		),
		'status'   => array(
			'cx-attention' => array( 'status', '', array() ),
		),
	);

	private function anchor_map() {
		$here = $this->current_tab();
		$out  = array();
		if ( ! isset( self::OLD_ANCHORS[ $here ] ) ) {
			return $out;
		}
		$moved = 'settings' === $here && self::has_screen( 'settings' );
		foreach ( self::OLD_ANCHORS[ $here ] as $id => $to ) {
			if ( ! self::has_screen( $to[0], $to[1] ) && ! self::has_screen( $to[0] ) ) {
				if ( $moved && in_array( $to[0], array( 'pricelist', 'import' ), true ) ) {
					$out[ $id ] = add_query_arg( 'tab', 'pricelist', remove_query_arg( 'section' ) ) . '#' . $id;
				}
				continue;
			}
			$args = $to[2];
			if ( '' !== $to[1] ) {
				$args = array_merge( array( 'section' => $to[1] ), $args );
			}
			$out[ $id ] = self::url( $to[0], $args );
		}

		return $out;
	}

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

		return self::url( $tab, $args ) . $anchor;
	}

	public static function register_screen( $tab, $section, $callback ) {
		self::$screens[ sanitize_key( $tab ) ][ sanitize_key( $section ) ] = $callback;
	}

	public static function has_screen( $tab, $section = '' ) {
		return isset( self::$screens[ $tab ][ $section ] );
	}

	public static function url( $tab, $args = array() ) {
		$base = array( 'page' => 'sidrena-cijena', 'tab' => $tab );

		return add_query_arg( array_merge( $base, $args ), admin_url( 'admin.php' ) );
	}

	public static function back( $tab, $args = array(), $flash = null ) {
		$user = get_current_user_id();
		if ( $user > 0 && is_array( $flash ) && isset( $flash[1] ) && '' !== (string) $flash[1] ) {
			$kind = isset( $flash[0] ) ? (string) $flash[0] : '';
			$near = isset( $flash[2] ) ? (string) $flash[2] : '';
			$note = array(
				'kind'   => in_array( $kind, array( 'ok', 'warn', 'bad' ), true ) ? $kind : 'ok',
				'text'   => (string) $flash[1],
				'anchor' => 1 === preg_match( '/^[a-z0-9-]{1,64}$/', $near ) ? $near : '',
				'tab'    => (string) $tab,
				'time'   => time(),
			);
			update_user_meta( $user, self::FLASH, $note );
		}
		$query = array();
		foreach ( (array) $args as $name => $value ) {
			$query[ $name ] = rawurlencode( (string) $value );
		}
		wp_safe_redirect( self::url( $tab, $query ), 302 );
		exit;
	}

	public static function flash( $tab ) {
		$user = get_current_user_id();
		$note = $user > 0 ? get_user_meta( $user, self::FLASH, true ) : '';
		if ( ! is_array( $note ) ) {
			return null;
		}
		$fresh = isset( $note['time'] ) && time() - (int) $note['time'] <= 10 * MINUTE_IN_SECONDS;
		$mine  = isset( $note['tab'] ) && ( (string) $tab === (string) $note['tab'] || '' === (string) $note['tab'] );
		if ( $fresh && ! $mine ) {
			return null;
		}
		delete_user_meta( $user, self::FLASH );
		if ( ! $fresh ) {
			return null;
		}

		return array(
			'kind'   => isset( $note['kind'] ) ? (string) $note['kind'] : 'ok',
			'text'   => isset( $note['text'] ) ? (string) $note['text'] : '',
			'anchor' => isset( $note['anchor'] ) ? (string) $note['anchor'] : '',
		);
	}

	private function segments() {
		$segs              = CX_Sidrena_Plugin::woocommerce_active() ? array( 'status' => __( 'Status', 'cx-sidrena' ) ) : array();
		$segs['pricelist'] = __( 'Price list', 'cx-sidrena' );
		$segs['settings']  = __( 'Settings', 'cx-sidrena' );
		foreach ( $this->known_tabs() as $key => $item ) {
			if ( ! in_array( $key, array( 'status', 'import', 'settings' ), true ) ) {
				$segs[ $key ] = is_array( $item ) && isset( $item['label'] ) ? (string) $item['label'] : (string) $key;
			}
		}

		return $segs;
	}

	private function active_segment( $tab ) {
		$segs = $this->segments();
		if ( array_key_exists( $tab, $segs ) ) {
			return (string) $tab;
		}
		if ( 'import' === $tab ) {
			$mode = isset( $_GET['mode'] ) ? sanitize_key( wp_unslash( $_GET['mode'] ) ) : '';
			$uvoz = isset( $_GET['uvoz'] ) ? sanitize_key( wp_unslash( $_GET['uvoz'] ) ) : '';
			if ( 'cjenik' !== $mode && 'cjenik' !== $uvoz && isset( $segs['status'] ) ) {
				return 'status';
			}
		}

		return isset( $segs['status'] ) && 'import' !== $tab ? 'status' : 'pricelist';
	}

	public static function pill( $now = null ) {
		if ( ! CX_Sidrena_Plugin::woocommerce_active() || CX_Sidrena_Settings::instance()->is_b2b_only() ) {
			return null;
		}
		$publisher = CX_Sidrena_Export::instance();
		if ( $publisher->waiting_for_legal_id() ) {
			return array( 'bad', __( 'The price list is not being published', 'cx-sidrena' ) );
		}
		$status = CX_Sidrena_Admin_Status::instance();
		if ( null !== $status->red_reason( $now ) ) {
			return array( 'bad', __( "Today's price list was not updated", 'cx-sidrena' ) );
		}
		$saved = CX_Sidrena_Monitor::state();
		$worst = null !== $saved && isset( $saved['worst'] ) ? (string) $saved['worst'] : '';
		if ( in_array( $worst, CX_Sidrena_Monitor::RED, true ) ) {
			return array( 'bad', 'stale' === $worst ? __( 'Customers see an old price list', 'cx-sidrena' ) : __( "Customers can't open the price list", 'cx-sidrena' ) );
		}
		if ( null !== CX_Sidrena_Monitor::late( $now, 8 ) ) {
			return array( 'warn', __( "Today's price list has not been built yet", 'cx-sidrena' ) );
		}
		$ts        = $now instanceof DateTimeImmutable ? $now->getTimestamp() : null;
		$meta      = $publisher->get_public_meta();
		$generated = isset( $meta['generated'] ) ? (int) $meta['generated'] : 0;
		if ( $generated > 0 && ! $publisher->live_published() && $status->first_build_time( $ts ) < 1 ) {
			return array( 'warn', _x( 'The public price list is not published', 'status pill', 'cx-sidrena' ) );
		}
		if ( $generated < 1 ) {
			if ( $status->first_build_time( $ts ) > 0 ) {
				return array( 'off', __( 'The first price list is being built…', 'cx-sidrena' ) );
			}
			return array( 'off', __( 'The price list is not published yet', 'cx-sidrena' ) );
		}
		$today = CX_Sidrena_Archive::legal_date( 'Y-m-d', $generated ) === CX_Sidrena_Archive::legal_date( 'Y-m-d', $ts );

		return array( $today ? 'ok' : 'off', sprintf( __( 'Price list published %s', 'cx-sidrena' ), CX_Sidrena_Archive::legal_when( $generated, $ts ) ) );
	}

	private function render_header( $tab ) {
		$active = $this->active_segment( $tab );
		$pill   = self::pill();
		$import = isset( $this->known_tabs()['import'] ) && ! self::has_screen( 'status' ) && ! self::has_screen( 'pricelist' );
		?>
		<div class="cx-head">
			<h1 class="cx-head__title"><img class="cx-head__logo" src="<?php echo esc_url( CX_SIDRENA_URL . 'assets/images/cx-sidrena-logo.svg' ); ?>" alt="Cx-sidrena" width="175" height="46" /></h1>
			<span class="cx-head__ver">
				<?php
				echo esc_html( sprintf( __( 'Bazna cijena and price list · %s', 'cx-sidrena' ), CX_SIDRENA_VERSION ) );
				?>
			</span>
			<nav class="cx-seg cx-head__seg" aria-label="Cx-sidrena">
				<?php foreach ( $this->segments() as $key => $label ) : ?>
					<a class="cx-seg__item<?php echo $active === $key ? ' is-on' : ''; ?>" href="<?php echo esc_url( self::url( $key ) ); ?>"<?php echo $active === $key ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
				<?php if ( $import ) : ?>
					<a class="cx-seg__item cx-seg__item--extra" href="<?php echo esc_url( self::url( 'import' ) ); ?>"><?php echo esc_html__( 'Import', 'cx-sidrena' ); ?></a>
				<?php endif; ?>
			</nav>
			<?php if ( null !== $pill ) : ?>
				<span class="cx-pill cx-pill--<?php echo esc_attr( $pill[0] ); ?> cx-head__pill"><span class="cx-dot" aria-hidden="true"></span><?php echo esc_html( $pill[1] ); ?></span>
			<?php endif; ?>
		</div>
		<?php
	}

	private function render_screen( $tab ) {
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
		$screen  = null;
		if ( isset( self::$screens[ $tab ][ $section ] ) ) {
			$screen = self::$screens[ $tab ][ $section ];
		} elseif ( isset( self::$screens[ $tab ][''] ) ) {
			$screen = self::$screens[ $tab ][''];
		}
		if ( null !== $screen ) {
			call_user_func( $screen, $section );
			return;
		}

		$with_woo = CX_Sidrena_Plugin::woocommerce_active();
		if ( 'status' === $tab || ( 'setup' === $tab && $with_woo ) ) {
			CX_Sidrena_Admin_Status::instance()->render();
		} elseif ( 'import' === $tab ) {
			include CX_SIDRENA_PATH . 'includes/admin/tab-import.php';
		} else {
			do_action( 'sidrena_cijena_render_settings_tab', $tab );
		}
	}

	public function handle_poslovnice_save() {
		CX_Sidrena_Admin_Save::instance()->save_places();
	}

	public function render_toggle( $name, $id, $checked, $label, $class = '' ) {
		printf(
			'<label class="sidrena-cijena-toggle" for="%1$s"><input type="checkbox" name="%2$s" id="%1$s" value="yes" class="%3$s"%4$s /><span class="sidrena-cijena-toggle__track" aria-hidden="true"></span><span class="sidrena-cijena-toggle__label">%5$s</span></label>',
			esc_attr( $id ),
			esc_attr( $name ),
			esc_attr( trim( $class ) ),
			checked( $checked, true, false ),
			esc_html( $label )
		);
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
			return array( array( 'success', __( 'Places of sale saved.', 'cx-sidrena' ) ) );
		}
		if ( 'items' !== $part ) {
			return array();
		}
		$unpub = isset( $_GET['cx_unpub'] ) ? absint( wp_unslash( $_GET['cx_unpub'] ) ) : 0;
		$nobazna = isset( $_GET['cx_nobazna'] ) ? absint( wp_unslash( $_GET['cx_nobazna'] ) ) : 0;

		return self::items_saved( $unpub, $nobazna );
	}

	public static function items_saved( $unpub, $nobazna ) {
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
				return array( 'error', __( 'The OIB or registration number was not saved: enter digits only.', 'cx-sidrena' ) );
			case 'refused_fizicka':
				return array( 'error', __( 'This is an OIB. For a trader who is a natural person, the Pravilnik requires the registration number, not the OIB.', 'cx-sidrena' ) );
			case 'warn':
				return array( 'warning', sprintf( __( 'The number %s was saved, but check it: it does not look like an OIB or a registration number.', 'cx-sidrena' ), $typed ) );
		}

		return null;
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

		return self::items_refused_text( (string) wp_unslash( $_GET['cx_items_error'] ) );
	}

	public static function items_refused_text( $error ) {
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
		$args[] = 'cx_tell';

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
		$src = 'dates' === $state['from'] ? __( '“Other goods” in Dates', 'cx-sidrena' ) : __( '“Date for items outside WooCommerce without a date” in Settings', 'cx-sidrena' );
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
						? __( 'The public price lists of the places of sale have been generated.', 'cx-sidrena' )
						: __( 'The public price list has been built.', 'cx-sidrena' ) ) . self::fallback_text(),
				);
			case '2':
				return array( 'warning', __( 'No additional place of sale has products. Below, open Show advanced settings and, in Places of sale, choose All published webshop products or at least one product for each place.', 'cx-sidrena' ) );
			case 'b2b':
				return array( 'info', CX_Sidrena_Export::b2b_message() );
			case 'nobazna':
				return array( 'error', CX_Sidrena_Export::no_bazna_message() );
			case 'nooib':
				return array( 'error', CX_Sidrena_Export::no_legal_id_message() );
			case 'busy':
				return array( 'info', __( 'The price list is being generated right now. As soon as that is done, it will be generated once more, with what you just saved.', 'cx-sidrena' ) );
			case '0':
				return array( 'error', __( 'The public price list was not built: a file could not be written. Check that WordPress may write to the uploads folder.', 'cx-sidrena' ) . ' ' . self::retry_text() );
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

	public function handle_settings_save() {
		CX_Sidrena_Admin_Save::instance()->handle_main_settings_save();
	}

	public function handle_catalog_save() {
		CX_Sidrena_Admin_Save::instance()->save_items();
	}

	private const PREFIX_LINKS = array( 'sidrena_cijena_use_bazna', 'sidrena_cijena_dismiss_prefix' );

	private static function current_label() {
		return trim( (string) CX_Sidrena_Settings::instance()->get( 'prefix' ) );
	}

	public function handle_prefix_choice() {
		$clicked = array_values(
			array_filter(
				self::PREFIX_LINKS,
				static function ( $link ) {
					return isset( $_GET[ $link ] );
				}
			)
		);
		if ( array() === $clicked ) {
			return;
		}

		if ( ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			return;
		}

		check_admin_referer( $clicked[0] );
		$use = self::PREFIX_LINKS[0] === $clicked[0];
		if ( ! $use ) {
			update_option( CX_Sidrena_Settings::PREFIX_CHOICE_OPTION, self::current_label(), false );
		} else {
			$shop = CX_Sidrena_Settings::instance();
			$shop->apply_bazna_prefix();
			delete_option( CX_Sidrena_Settings::PREFIX_CHOICE_OPTION );
		}

		if ( self::has_screen( 'settings' ) && 'settings' === self::arg( 'tab' ) ) {
			$said = $use
				? sprintf( __( 'Saved. The label is now “%s”.', 'cx-sidrena' ), (string) CX_Sidrena_Settings::instance()->get( 'prefix' ) )
				: __( 'Saved. The current label stays.', 'cx-sidrena' );
			self::back( 'settings', array( 'section' => 'appearance' ), array( 'ok', $said, 'cx-set-prefix-row' ) );
		}
		wp_safe_redirect( remove_query_arg( array( 'sidrena_cijena_use_bazna', 'sidrena_cijena_dismiss_prefix', '_wpnonce' ) ) );
		exit;
	}

	public function prefix_advice() {
		$label = self::current_label();
		if ( ! CX_Sidrena_Settings::is_generic_prefix( $label ) || (string) get_option( CX_Sidrena_Settings::PREFIX_CHOICE_OPTION, '' ) === $label ) {
			return;
		}

		$offer = CX_Sidrena_Settings::bazna_replacement( $label );
		$here  = remove_query_arg( array_merge( wp_removable_query_args(), array( 'cx_outlet_error' ) ) );
		$words = array(
			sprintf(  __( 'Set “%s”', 'cx-sidrena' ), $offer ),
			__( 'Keep current label', 'cx-sidrena' ),
		);
		$links = array();
		foreach ( self::PREFIX_LINKS as $i => $link ) {
			$to      = wp_nonce_url( add_query_arg( $link, '1', $here ), $link );
			$links[] = sprintf( '<a href="%s">%s</a>', esc_url( $to ), esc_html( $words[ $i ] ) );
		}
		$advice = sprintf(
			__( 'The label next to the price is “%1$s”. Customers may confuse it with the price they pay. The legal name is bazna cijena. Suggested label: %2$s.', 'cx-sidrena' ),
			$label,
			$offer
		);
		echo '<p class="description cx-settings__advice">' . esc_html( $advice ) . ' ' . implode( ' · ', $links ) . '</p>';
	}

	private function enqueue_bazna_screens() {
		$deps = array();
		if ( 'status' === $this->current_tab() && class_exists( 'CX_Sidrena_Preview' ) ) {
			CX_Sidrena_Preview::enqueue();
			$deps[] = 'cx-sidrena-admin-preview';
		}
		wp_enqueue_script( 'cx-sidrena-admin-bazna', CX_SIDRENA_URL . 'assets/js/admin-bazna.js', $deps, CX_SIDRENA_VERSION, true );
		wp_enqueue_style( 'cx-sidrena-admin-status', CX_SIDRENA_URL . 'assets/css/admin-status.css', array( 'cx-sidrena-admin-ui' ), CX_SIDRENA_VERSION );
		wp_localize_script(
			'cx-sidrena-admin-bazna',
			'cxBazna',
			array(
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
				'statusNonce' => wp_create_nonce( 'cx_sidrena_status' ),
				'importNonce' => wp_create_nonce( 'cx_sidrena_import' ),
				'fix'         => CX_Sidrena_Admin_Status::fix_texts(),
				'outside'     => array( 'checking' => __( 'Opening the public price list as a customer…', 'cx-sidrena' ) ),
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
					'noDateRows'   => __( 'Rows without a date of their own (in the file or on the product): %d. They wait until Dates are saved in Settings; the other rows can be imported now.', 'cx-sidrena' ),
					'waited'       => __( 'Not imported (they wait for Dates): %d. Save Dates in Settings, then import the same file again.', 'cx-sidrena' ),
					'lowest'       => __( 'Lowest price in 30 days', 'cx-sidrena' ),
					'runningWho'   => __( 'Confirmed by %1$s, started %2$s.', 'cx-sidrena' ),
					'stopAsk'      => __( 'Stop the import? What is already imported stays; the rest is not imported.', 'cx-sidrena' ),
					'stopped'      => __( 'Stopped. Not imported: %d.', 'cx-sidrena' ),
					'otherDone'    => __( 'The other import has finished. You can import your file now.', 'cx-sidrena' ),
					'openStatus'   => __( 'Open Status', 'cx-sidrena' ),
					'fillRunning'  => __( 'Another fill or import is running. Wait for it to finish.', 'cx-sidrena' ),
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
		$current = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id      = is_object( $current ) ? (string) $current->id : '';
		$ours    = in_array( $hook, self::SCREEN_IDS, true );
		if ( ! $ours && ! in_array( $id, array( 'product', 'edit-product' ), true ) ) {
			return;
		}
		wp_enqueue_style( 'sidrena-cijena-admin', CX_SIDRENA_URL . 'assets/css/admin.css', array(), CX_SIDRENA_VERSION );
		if ( in_array( $id, array( 'product', 'edit-product' ), true ) ) {
			wp_enqueue_style( 'cx-sidrena-admin-product', CX_SIDRENA_URL . 'assets/css/admin-product.css', array( 'sidrena-cijena-admin' ), CX_SIDRENA_VERSION );
		}
		if ( 'edit-product' === $id ) {
			$this->enqueue_list_script();
		}
		if ( 'edit-product' === $id && ! $ours ) {
			return;
		}
		$woo_on = CX_Sidrena_Plugin::woocommerce_active();
		$needs  = array( 'jquery' );
		if ( $ours ) {
			wp_enqueue_style( 'cx-sidrena-admin-ui', CX_SIDRENA_URL . 'assets/css/admin-ui.css', array( 'sidrena-cijena-admin' ), CX_SIDRENA_VERSION );
			wp_enqueue_script( 'cx-sidrena-admin-ui', CX_SIDRENA_URL . 'assets/js/admin-ui.js', array(), CX_SIDRENA_VERSION, true );
			$ui = array(
				'copied'  => __( 'Copied', 'cx-sidrena' ),
				'anchors' => (object) $this->anchor_map(),
				'tell'    => CX_Sidrena_Admin_Status::report_sheet(),
				'open'    => in_array( self::arg( 'cx_tell' ), array( 'bug', 'feature', 'mail' ), true ) ? self::arg( 'cx_tell' ) : '',
			);
			wp_localize_script( 'cx-sidrena-admin-ui', 'cxUi', $ui );
		}
		if ( $ours && $woo_on ) {
			$has_css = wp_style_is( 'woocommerce_admin_styles', 'registered' );
			$has_box = wp_script_is( 'selectWoo', 'registered' );
			if ( $has_css ) {
				wp_enqueue_style( 'woocommerce_admin_styles' );
			}
			if ( $has_box ) {
				wp_enqueue_script( 'selectWoo' );
				$needs[] = 'selectWoo';
			}
			wp_enqueue_script( 'wc-enhanced-select' );
		}
		wp_enqueue_script( 'sidrena-cijena-admin', CX_SIDRENA_URL . 'assets/js/admin.js', $needs, CX_SIDRENA_VERSION, true );
		if ( 'product' === $id ) {
			$this->enqueue_product_script();
		}
		if ( ! $ours ) {
			return;
		}
		$this->enqueue_pricelist_screen();
		if ( $woo_on ) {
			$this->enqueue_bazna_screens();
			if ( 'import' === $this->current_tab() ) {
				$this->enqueue_import_screen();
			}
		}
	}

	private function enqueue_list_script() {
		wp_enqueue_script( 'cx-sidrena-admin-product-list', CX_SIDRENA_URL . 'assets/js/admin-product-list.js', array( 'jquery' ), CX_SIDRENA_VERSION, true );
		wp_localize_script(
			'cx-sidrena-admin-product-list',
			'cxProductList',
			array(
				'ours'   => array( CX_Sidrena_Admin_Products::EXCLUDE_OUT, CX_Sidrena_Admin_Products::EXCLUDE_IN ),
				'tick'   => __( 'First tick the products in the list (the box on the left).', 'cx-sidrena' ),
				'choose' => __( 'Choose what to do with the ticked products.', 'cx-sidrena' ),
			)
		);
	}

	private function enqueue_product_script() {
		$src = CX_SIDRENA_URL . 'assets/js/admin-product.js';
		wp_enqueue_script( 'cx-sidrena-admin-product', $src, array( 'jquery', 'jquery-ui-datepicker' ), CX_SIDRENA_VERSION, true );
		wp_localize_script(
			'cx-sidrena-admin-product',
			'cxProduct',
			array(
				'ajax'   => admin_url( 'admin-ajax.php' ),
				'action' => CX_Sidrena_Product_Fields::HISTORY_ACTION,
				'all'    => __( 'Show all (%d)', 'cx-sidrena' ),
				'less'   => __( 'Show less', 'cx-sidrena' ),
				'failed' => __( 'The price history could not be loaded. Reload the page and try again.', 'cx-sidrena' ),
			)
		);
	}

	private function enqueue_pricelist_screen() {
		wp_localize_script(
			'sidrena-cijena-admin',
			'sidrenaCijenaAdmin',
			array(
				'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
				'defaultPrefix'  => __( 'Bazna cijena', 'cx-sidrena' ),
				'unsavedConfirm' => __( 'Your changes in Settings are not saved yet. This button saves only its own section, and those changes will be lost. Continue?', 'cx-sidrena' ),
			)
		);
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
		if ( ! CX_Sidrena_Plugin::woocommerce_active() && 'pricelist' === $this->current_tab() && '' === $section ) {
			CX_Sidrena_Admin_Bulk::enqueue();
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
				'who'         => CX_Sidrena_Fill::clicked_by(),
				'day'         => CX_Sidrena_Archive::legal_date( 'j.n.Y.' ),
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
					'selectFile'  => __( 'Choose a CSV or XML file', 'cx-sidrena' ),
					'orDrop'      => __( 'or drag a file here', 'cx-sidrena' ),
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
					'histNew'     => __( 'new or changed %d', 'cx-sidrena' ),
					'histRemoved' => __( 'removed %d', 'cx-sidrena' ),
					'histStopped' => __( 'Stopped. Not imported: %d.', 'cx-sidrena' ),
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
					'T17'         => __( 'You have no place of sale yet. For a shop\'s price list, add one in Price list → Places of sale.', 'cx-sidrena' ),
					'T18'         => __( 'Open Places of sale', 'cx-sidrena' ),
					'T19'         => __( 'The same price list for all places of sale is turned on, so no place has its own price list. If a place has its own prices, turn off the same price list in Price list → Places of sale.', 'cx-sidrena' ),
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
					'T53c'        => __( '%s now shows only the items from the file. You can give it the webshop\'s products back in Price list → Places of sale.', 'cx-sidrena' ),
					'T54'         => __( 'Imported into the webshop\'s price list of services: %d.', 'cx-sidrena' ),
					'T55'         => __( 'Services waiting for a date or bazna cijena: %d. They are not in the price list until they have both: import a file with them, or enter them in Price list.', 'cx-sidrena' ),
					'T56'         => __( 'The price list is published within a few minutes.', 'cx-sidrena' ),
					'T57'         => __( '%1$d of %2$d rows', 'cx-sidrena' ),
					'T59'         => __( 'Keep this page open while the file is read. Nothing has been written yet.', 'cx-sidrena' ),
					'T61'         => __( 'Bazna cijene (webshop)', 'cx-sidrena' ),
					'T62a'        => __( 'Price list: %s', 'cx-sidrena' ),
					'T62b'        => __( 'Services (webshop)', 'cx-sidrena' ),
					'T80'         => __( '%1$s shows the webshop\'s products (%2$d).', 'cx-sidrena' ),
					'T80p'        => __( 'This place shows %d webshop products today. After the import it will show only the items from this file. You can give it the webshop\'s products back in Price list → Places of sale.', 'cx-sidrena' ),
					'T80c'        => __( 'When you confirm, %1$s stops showing the webshop\'s products (%2$d) and shows only the items from this file.', 'cx-sidrena' ),
					'T80n'        => __( '%s is set to show the webshop\'s products.', 'cx-sidrena' ),
					'T80pn'       => __( 'This place is set to show the webshop\'s products. After the import it will show only the items from this file. You can give it the webshop\'s products back in Price list → Places of sale.', 'cx-sidrena' ),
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
					'T97s'        => __( 'Without a date column, services wait for their date.', 'cx-sidrena' ),
					'razLegend'   => __( 'Goods without a date in this file are:', 'cx-sidrena' ),
					'razOther'    => __( 'Other goods (from 10.9.2026.)', 'cx-sidrena' ),
					'razFood'     => __( 'Food, drinks, cosmetics, cleaning products, toiletries, household products (from 2.5.2025.)', 'cx-sidrena' ),
					'razFrom'     => __( 'Offered from', 'cx-sidrena' ),
					'razNote'     => __( 'Goods without a date in the file get this date. If an item is offered from another day, write that day in its Date column, but not earlier than 2.5.2025. for food, drinks, cosmetics, cleaning products, toiletries and household products, nor earlier than 10.9.2026. for other goods.', 'cx-sidrena' ),
					'W4'          => __( 'Items with a bazna cijena date earlier than the earliest date of their group: %1$d (rows in the file: %2$s). They will be imported with the file’s date. The earliest date is 2.5.2025 for food, drinks, cosmetics, cleaning products, toiletries and household products, and 10.9.2026 for other goods and services. If a date is wrong, correct it in the file before you confirm.', 'cx-sidrena' ),
					'T93'         => __( 'Group headings (%1$d) are not items and are not imported: %2$s.', 'cx-sidrena' ),
					'T88'         => __( 'New, dated today', 'cx-sidrena' ),
					'T88a'        => __( 'This place has never had these items, and the file has no date for their bazna cijena. Their date is today, %s, and their bazna cijena is the one in the file or, if it has none, the price.', 'cx-sidrena' ),
					'T89'         => __( '%s (from before)', 'cx-sidrena' ),
					'T89d'        => __( '%s (today)', 'cx-sidrena' ),
					'T89a'        => __( 'Back in the price list: %d. They keep their earlier bazna cijena and its date.', 'cx-sidrena' ),
					'T95'         => __( 'Like an existing SKU', 'cx-sidrena' ),
					'T95a'        => __( 'The same as the existing SKU %s, apart from a dot, leading zeros, spaces or letter case.', 'cx-sidrena' ),
					'T95n'        => __( 'To import one of them as an item of its own, add its bazna cijena and date to the file.', 'cx-sidrena' ),
					'T95b'        => __( 'SKUs that match existing ones apart from a dot, leading zeros or spaces: %d. These are not imported. If they are the same items, their SKUs were probably changed when the file was saved again in Excel (12.050 → 12050, 0345 → 345): upload the file as your till gave it. If they are different items, add their bazna cijena and date to the file.', 'cx-sidrena' ),
					'W2'          => __( '%s (not a real date)', 'cx-sidrena' ),
					'W3'          => __( 'Items whose date is not a real date (%1$d) will be imported with that date as it is. Their lines in the file: %2$s. You can correct the date there, e.g. 10.9.2026., and upload the file again.', 'cx-sidrena' ),
					'T88b'        => __( 'New items dated today: %1$d. Their bazna cijena is dated %2$s, the day they were first offered. If any of them was offered before, add its bazna cijena and date to the file and upload it again.', 'cx-sidrena' ),
					'T88c'        => __( 'New, dated today: %d.', 'cx-sidrena' ),
					'T95c'        => __( 'SKUs like existing ones are not imported: %d. If they are the same items under a changed SKU, their old SKUs are under Will be removed, and confirming removes them from the price list.', 'cx-sidrena' ),
					'G1'          => __( '%1$s %% of the items would leave the price list (%2$s of %3$s).', 'cx-sidrena' ),
					'G2'          => __( 'That usually happens when the wrong export from the till is chosen. Check the “Will be removed” list. If the file is right, confirm below.', 'cx-sidrena' ),
					'G3'          => __( 'new %1$s · price changed %2$s · removed %3$s · unchanged %4$s', 'cx-sidrena' ),
					'G4'          => __( 'Saved with the import: %1$s, %2$s.', 'cx-sidrena' ),
					'G5'          => __( 'The file and its fingerprint are kept in the Import history.', 'cx-sidrena' ),
					'another'     => __( 'Choose another file', 'cx-sidrena' ),
				),
			)
		);
	}
}
