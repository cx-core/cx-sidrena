<?php

defined( 'ABSPATH' ) || exit;

final class CX_Sidrena_Migration {

	const DONE_OPTION = 'cx_sidrena_migrated';

	const TAKEN_AT_KEY = 'mjdd_at';

	const NOTICE_OPTION = 'cx_sidrena_notice';

	const N30_DISPLAY_OPTION = 'cx_sidrena_n30_display';

	const DISPLAY_OPTION = 'cx_sidrena_display_ours';

	const DISPLAY_GROUPS = array(
		'label'   => array( 'prefix', 'date_style', 'i18n.prefix' ),
		'tooltip' => array( 'enable_tooltip', 'tooltip', 'i18n.tooltip' ),
	);

	const PREVIOUS_MAIN = 'sidrena-cijena.php';
	const ADDON_MAIN    = 'bazna-dodatak.php';

	const PREVIOUS_SLUG = 'mjdd-sidrena-cijena';

	private const BRENDIGO_MAIN = 'brendigo-sidrena-cijena.php';

	const FOREIGN_CRON = array( 'sidrena_cijena_daily_xml', 'sidrena_cijena_generate_xml', 'sidrena_cijena_snapshot_batch', 'bazna_n30_seed' );

	private const BRENDIGO_CRON = array( 'sidrena_cijena_automation_health', 'brendigo_sidrena_history_seed_batch', 'brendigo_sidrena_manual_history_seed_batch', 'bazna_license_periodic_check' );

	private const MARK_KEYS = array(
		'iskljucenje' => array( '_sidrena_iskljuci_javni', '_brendigo_sidrena_cjenik_visibility', '_cjenik_visibility_override' ),
		'neto'        => array( '_sidrena_neto_kolicina', '_bazna_neto_kolicina' ),
		'vrsta'       => array( '_sidrena_vrsta' ),
		'ean'         => array( '_bazna_ean_barkod' ),
		'barkod'      => array( '_brendigo_sidrena_barcode' ),
	);

	private const MARKS_HOOK = 'cx_sidrena_oznake';

	private const MARKS_LOCK = 'cx_sidrena_oznake.lock';

	private const MARKS_STALE = 600;

	private const MARKS_BATCH = 500;

	const PREVIOUS_DIR = 'sidrena-cijena';

	public static function register() {
		add_action( 'plugins_loaded', array( __CLASS__, 'on_load' ), 0 );
		add_action( 'plugins_loaded', array( __CLASS__, 'maybe_switch_display' ), 2 );
		add_action( 'activated_plugin', array( __CLASS__, 'on_activated' ), 10, 1 );
		add_action( 'admin_notices', array( __CLASS__, 'show_notice' ) );
		add_action( 'load-plugins.php', array( __CLASS__, 'one_notice' ) );
	}

	public static function on_load() {
		if ( false === get_option( self::DONE_OPTION, false ) ) {
			self::copy_from_previous();
		}
		self::marks_on_load();

		$conflicts = self::active_conflicts();
		if ( ! $conflicts ) {
			return;
		}

		remove_action( 'plugins_loaded', array( 'Sidrena_Cijena_Plugin', 'init' ) );
		remove_action( 'plugins_loaded', array( 'Brendigo_Sidrena_Cijena_Plugin', 'init' ) );
		foreach ( $conflicts as $file ) {
			if ( self::ADDON_MAIN === basename( $file ) ) {
				self::remove_callbacks_from_dir( WP_PLUGIN_DIR . '/' . dirname( $file ) );
			}
		}
		add_action( 'wp_loaded', array( __CLASS__, 'resolve_refused' ) );
	}

	public static function on_activated( $plugin ) {
		CX_Sidrena_Plugin::load_textdomain();

		$ours = plugin_basename( CX_SIDRENA_FILE );
		if ( $plugin === $ours ) {
			self::resolve( 'took_over' );
			return;
		}
		if ( self::is_conflict( $plugin ) && in_array( $ours, (array) get_option( 'active_plugins', array() ), true ) ) {
			self::resolve( 'refused' );
		}
	}

	public static function resolve_refused() {
		self::resolve( 'refused' );
	}

	private static function resolve( $why ) {
		if ( ! function_exists( 'deactivate_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$off = self::active_conflicts();
		if ( $off ) {
			deactivate_plugins( $off, true );
		}
		foreach ( array_merge( self::FOREIGN_CRON, self::BRENDIGO_CRON ) as $hook ) {
			wp_unschedule_hook( $hook );
		}

		CX_Sidrena_Export::instance()->register_rewrite();
		flush_rewrite_rules();
		$routes = CX_Sidrena_Export::rewrite_fingerprint();
		update_option( CX_Sidrena_Export::REWRITE_OPTION, $routes, false );

		$names = array();
		foreach ( $off as $file ) {
			$names[] = self::plugin_name( $file );
		}
		$shown = array_values( array_unique( array_map( array( __CLASS__, 'shown_name' ), $names ) ) );

		if ( 'took_over' === $why ) {
			$brendigo = false !== get_option( 'brendigo_sidrena_cijena_migration_version', false );
			foreach ( $off as $file ) {
				$brendigo = $brendigo || self::BRENDIGO_MAIN === basename( $file );
			}
			$done = get_option( self::DONE_OPTION, array() );
			if ( is_array( $done ) && $done ) {
				$done['off'] = $names;
				if ( $brendigo ) {
					$done['od'] = 'brendigo';
				}
				update_option( self::DONE_OPTION, $done, true );
			}
			if ( ! empty( $done['options'] ) || ! empty( $done['files'] ) || $names ) {
				$from = $shown ? implode( ', ', $shown ) : ( $brendigo ? 'BAZNA – Bazne cijene i cjenici' : 'Sidrena i bazna cijena' );
				$msg = sprintf( __( 'Cx-sidrena has taken over the data of the plugin “%s”.', 'cx-sidrena' ), $from ) . ' ' . sprintf(
					__( 'Settings: %1$d. Price list and archive files: %2$d. Bazna cijena values, dates and price history on products stay as they are, and the public price list stays at the same address.', 'cx-sidrena' ),
					isset( $done['options'] ) ? (int) $done['options'] : 0,
					isset( $done['files'] ) ? (int) $done['files'] : 0
				);
				if ( $shown ) {
					$msg .= ' ' . sprintf( __( 'Switched off: %s. Cx-sidrena does the same, and two such plugins switched on together would show prices twice.', 'cx-sidrena' ), implode( ', ', $shown ) );
				}
				self::add_notice( $msg, 'info' );
			}
		} elseif ( $names ) {
			self::add_notice(
				sprintf(
					__( 'Switched off: %s. Cx-sidrena does the same, and two such plugins switched on together would show prices twice.', 'cx-sidrena' ),
					implode( ', ', $shown )
				),
				'warning'
			);
		}
	}

	public static function copy_from_previous() {
		global $wpdb;

		$done  = get_option( self::DONE_OPTION, array() );
		$done  = is_array( $done ) ? $done : array();
		$fp    = isset( $done['fp'] ) && is_array( $done['fp'] ) ? $done['fp'] : array();
		$first = array() === $done;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name = %s",
				$wpdb->esc_like( 'sidrena_cijena_' ) . '%',
				'bazna_n30_seeded'
			)
		);
		if ( ! $rows && ! self::previous_dir_present() ) {
			if ( $first ) {
				update_option(
					self::DONE_OPTION,
					array(
						'at'      => time(),
						'first'   => time(),
						'fresh'   => true,
						'options' => 0,
						'files'   => 0,
						'fp'      => array(),
						'oznake'  => self::marks_zero(),
					),
					true
				);
				if ( false === get_option( self::N30_DISPLAY_OPTION, false ) ) {
					update_option( self::N30_DISPLAY_OPTION, 'yes', true );
				}
			}
			return false;
		}

		$copied   = 0;
		$settings = false;
		foreach ( (array) $rows as $row ) {
			$name = (string) $row->option_name;
			$hash = md5( (string) $row->option_value );
			$ours = 'bazna_n30_seeded' === $name ? 'cx_sidrena_n30_seeded' : 'cx_sidrena_' . substr( $name, strlen( 'sidrena_cijena_' ) );
			if ( isset( $fp[ $name ] ) ) {
				if ( $fp[ $name ] === $hash ) {
					continue;
				}
			} elseif ( false !== get_option( $ours, false ) ) {
				continue;
			}
			$fp[ $name ] = $hash;

			if ( 'bazna_n30_seeded' === $name ) {
				if ( 'running' !== $row->option_value ) {
					update_option( 'cx_sidrena_n30_seeded', maybe_unserialize( $row->option_value ), false );
				}
				$copied++;
				continue;
			}

			$value = maybe_unserialize( $row->option_value );
			if ( CX_Sidrena_Settings::OPTION_KEY === $ours ) {
				$settings = true;
				$value    = self::keep_counter( $value, get_option( $ours, array() ) );
			} elseif ( CX_Sidrena_Poslovnice::OPTION_KEY === $ours ) {
				$value = self::keep_outlet_counters( $value, get_option( $ours, array() ) );
			}
			update_option( $ours, $value, self::autoload_flag( (string) $row->autoload ) );
			$copied++;
		}

		$files = self::copy_files();

		if ( false === get_option( self::N30_DISPLAY_OPTION, false ) ) {
			update_option( self::N30_DISPLAY_OPTION, self::addon_active() ? 'yes' : 'no', true );
		}

		$marker = array(
			'at'      => time(),
			'first'   => $first ? time() : ( isset( $done['first'] ) ? (int) $done['first'] : time() ),
			'options' => $copied,
			'files'   => $files,
			'fp'      => $fp,
			self::TAKEN_AT_KEY => self::taken_over_at( $done, $first ),
			'off'     => isset( $done['off'] ) && is_array( $done['off'] ) ? $done['off'] : array(),
		);
		if ( ! empty( $done['fresh'] ) ) {
			$marker['fresh'] = true;
		}
		if ( isset( $done['oznake'] ) ) {
			$marker['oznake'] = $done['oznake'];
		}
		update_option( self::DONE_OPTION, $marker, true );

		if ( $settings ) {
			self::switch_display();
		}

		self::marks_first();

		return true;
	}

	private static function taken_over_at( array $done, $first ) {
		if ( $first ) {
			return time();
		}
		if ( isset( $done[ self::TAKEN_AT_KEY ] ) ) {
			return (int) $done[ self::TAKEN_AT_KEY ];
		}
		return empty( $done['fresh'] ) && ! empty( $done['fp'] ) && ! empty( $done['first'] ) ? (int) $done['first'] : 0;
	}

	public static function maybe_switch_display() {
		if ( false !== get_option( self::DISPLAY_OPTION, false ) ) {
			return;
		}
		$done = get_option( self::DONE_OPTION, false );
		if ( ! is_array( $done ) ) {
			return;
		}
		if ( ! empty( $done['fresh'] ) || empty( $done['fp']['sidrena_cijena_settings'] ) ) {
			update_option( self::DISPLAY_OPTION, array( 'at' => time(), 'how' => 'nothing taken' ), false );
			return;
		}
		self::switch_display( self::taken_display( $done['fp']['sidrena_cijena_settings'] ) );
	}

	private static function switch_display( $taken = null ) {
		$raw      = get_option( CX_Sidrena_Settings::OPTION_KEY, array() );
		$ours     = is_array( $raw ) ? $raw : array();
		$defaults = CX_Sidrena_Settings::defaults();
		$switched = array();
		$tip_on = null === $taken && self::previous_tooltip_shown( $raw );

		foreach ( self::DISPLAY_GROUPS as $group => $fields ) {
			if ( null !== $taken ) {
				$same = true;
				foreach ( $fields as $f ) {
					if ( self::display_value( $ours, $f, $defaults ) !== self::display_value( $taken, $f, $defaults ) ) {
						$same = false;
					}
				}
				if ( ! $same ) {
					continue;
				}
			}
			foreach ( $fields as $f ) {
				if ( 0 === strpos( $f, 'i18n.' ) ) {
					$ours['i18n']                    = isset( $ours['i18n'] ) && is_array( $ours['i18n'] ) ? $ours['i18n'] : array();
					$ours['i18n'][ substr( $f, 5 ) ] = $defaults['i18n'][ substr( $f, 5 ) ];
				} elseif ( 'enable_tooltip' === $f && $tip_on ) {
					$ours[ $f ] = 'yes';
				} else {
					$ours[ $f ] = 'tooltip' === $f ? CX_Sidrena_Settings::OLD_DEFAULT_TOOLTIP : $defaults[ $f ];
				}
			}
			$switched[] = $group;
		}

		if ( $switched ) {
			update_option( CX_Sidrena_Settings::OPTION_KEY, $ours );
			CX_Sidrena_Settings::instance()->flush();
		}
		update_option(
			self::DISPLAY_OPTION,
			array(
				'at'       => time(),
				'how'      => null === $taken ? 'take-over' : 'update',
				'switched' => $switched,
			),
			false
		);
	}

	private static function previous_tooltip_shown( $theirs ) {
		$theirs = is_array( $theirs ) ? $theirs : array();
		if ( array_key_exists( 'enable_tooltip', $theirs ) && 'yes' !== $theirs['enable_tooltip'] ) {
			return false;
		}
		if ( ! array_key_exists( 'tooltip', $theirs ) ) {
			return true;
		}

		return is_scalar( $theirs['tooltip'] ) && '' !== trim( (string) $theirs['tooltip'] );
	}

	private static function taken_display( $fingerprint ) {
		global $wpdb;

		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'sidrena_cijena_settings' ) );
		if ( null !== $raw && md5( (string) $raw ) === $fingerprint ) {
			$theirs = maybe_unserialize( $raw );
			if ( is_array( $theirs ) ) {
				return $theirs;
			}
		}

		return array(
			'prefix'         => 'Bazna cijena',
			'date_style'     => 'parens',
			'enable_tooltip' => 'yes',
			'tooltip'        => CX_Sidrena_Settings::OLD_DEFAULT_TOOLTIP,
			'i18n'           => array(
				'prefix'  => array(),
				'tooltip' => array(),
			),
		);
	}

	private static function display_value( array $settings, $field, array $defaults ) {
		if ( 0 === strpos( $field, 'i18n.' ) ) {
			$sub = substr( $field, 5 );
			$v   = isset( $settings['i18n'][ $sub ] ) && is_array( $settings['i18n'][ $sub ] ) ? array_filter( $settings['i18n'][ $sub ], 'strlen' ) : array();
			ksort( $v );
			return $v;
		}
		$v = array_key_exists( $field, $settings ) ? $settings[ $field ] : $defaults[ $field ];
		if ( 'prefix' === $field ) {
			$v = CX_Sidrena_Settings::strip_date_from_prefix( (string) $v );
		}
		if ( 'tooltip' === $field && CX_Sidrena_Settings::PREVIOUS_TOOLTIP === $v ) {
			$v = CX_Sidrena_Settings::OLD_DEFAULT_TOOLTIP;
		}

		return is_string( $v ) ? trim( $v ) : $v;
	}

	private static function copy_files() {
		$from = self::previous_dir();
		if ( '' === $from ) {
			return 0;
		}
		$to = CX_Sidrena_Feed_Files::instance()->get_public_dir();
		if ( ! is_dir( $from ) || '' === $to || ! wp_mkdir_p( $to ) ) {
			return 0;
		}

		$items = scandir( $from );
		if ( ! is_array( $items ) ) {
			return 0;
		}
		$count = 0;
		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item || 'imports' === $item ) {
				continue;
			}
			$src = $from . '/' . $item;
			$dst = $to . '/' . $item;
			if ( is_file( $src ) ) {
				$count += self::copy_one( $src, $dst, true );
			} elseif ( is_dir( $src ) && wp_mkdir_p( $dst ) ) {
				$count += self::copy_tree( $src, $dst, false, is_link( $src ) );
			}
		}

		return $count;
	}

	private static function copy_tree( $src, $dst, $deeper, $flat = false ) {
		$count = 0;
		$subs  = scandir( $src );
		foreach ( is_array( $subs ) ? $subs : array() as $sub ) {
			$from = $src . '/' . $sub;
			if ( '.' === $sub || '..' === $sub || ( $deeper && is_link( $from ) ) ) {
				continue;
			}
			if ( is_file( $from ) ) {
				if ( wp_mkdir_p( $dst ) ) {
					$count += self::copy_one( $from, $dst . '/' . $sub, false );
				}
			} elseif ( ! $flat && ! is_link( $from ) && is_dir( $from ) ) {
				$count += self::copy_tree( $from, $dst . '/' . $sub, true );
			}
		}

		return $count;
	}

	private static function copy_one( $src, $dst, $overwrite ) {
		if ( ! $overwrite && file_exists( $dst ) ) {
			return 0;
		}
		if ( ! copy( $src, $dst ) ) {
			return 0;
		}
		$mtime = filemtime( $src );
		if ( $mtime ) {
			touch( $dst, $mtime );
		}

		return 1;
	}

	private static function keep_counter( $theirs, $ours ) {
		if ( is_array( $theirs ) && is_array( $ours ) && isset( $ours['file_pohrana'] ) ) {
			$theirs['file_pohrana'] = max( absint( $ours['file_pohrana'] ), isset( $theirs['file_pohrana'] ) ? absint( $theirs['file_pohrana'] ) : 0 );
		}

		return $theirs;
	}

	private static function keep_outlet_counters( $theirs, $ours ) {
		if ( ! is_array( $theirs ) || ! is_array( $ours ) ) {
			return $theirs;
		}
		$have = array();
		foreach ( $ours as $row ) {
			if ( is_array( $row ) && isset( $row['id'], $row['pohrana'] ) ) {
				$have[ (string) $row['id'] ] = absint( $row['pohrana'] );
			}
		}
		foreach ( $theirs as $i => $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) && isset( $have[ (string) $row['id'] ] ) ) {
				$theirs[ $i ]['pohrana'] = max( $have[ (string) $row['id'] ], isset( $row['pohrana'] ) ? absint( $row['pohrana'] ) : 0 );
			}
		}

		return $theirs;
	}

	private static function autoload_flag( $autoload ) {
		if ( in_array( $autoload, array( 'yes', 'on', 'auto-on' ), true ) ) {
			return true;
		}
		if ( in_array( $autoload, array( 'no', 'off', 'auto-off' ), true ) ) {
			return false;
		}

		return null;
	}

	private static function previous_dir_present() {
		$dir = self::previous_dir();

		return '' !== $dir && is_dir( $dir );
	}

	private static function previous_dir() {
		$up = wp_get_upload_dir();
		if ( empty( $up['basedir'] ) || ! empty( $up['error'] ) ) {
			return '';
		}

		return trailingslashit( $up['basedir'] ) . self::PREVIOUS_DIR;
	}

	public static function active_conflicts() {
		$out = array();
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			if ( self::is_conflict( (string) $file ) ) {
				$out[] = (string) $file;
			}
		}

		return $out;
	}

	private static function is_conflict( $file ) {
		return in_array( basename( $file ), array( self::PREVIOUS_MAIN, self::ADDON_MAIN, self::BRENDIGO_MAIN ), true );
	}

	private static function addon_active() {
		foreach ( self::active_conflicts() as $file ) {
			if ( self::ADDON_MAIN === basename( $file ) ) {
				return true;
			}
		}

		return false;
	}

	private static function remove_callbacks_from_dir( $dir ) {
		global $wp_filter;

		$dir = wp_normalize_path( untrailingslashit( (string) realpath( $dir ) ) );
		if ( 0 === strlen( $dir ) ) {
			return;
		}
		foreach ( array_keys( (array) $wp_filter ) as $hook ) {
			if ( ! $wp_filter[ $hook ] instanceof WP_Hook ) {
				continue;
			}
			foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $cb ) {
					$file = self::callback_file( $cb['function'] );
					$real = '' !== $file ? realpath( $file ) : false;
					if ( '' !== $file && dirname( wp_normalize_path( $real ? $real : $file ) ) === $dir ) {
						remove_filter( $hook, $cb['function'], $priority );
					}
				}
			}
		}
	}

	private static function callback_file( $fn ) {
		try {
			if ( $fn instanceof Closure || ( is_string( $fn ) && function_exists( $fn ) ) ) {
				$ref = new ReflectionFunction( $fn );
			} elseif ( is_array( $fn ) && 2 === count( $fn ) && method_exists( $fn[0], $fn[1] ) ) {
				$ref = new ReflectionMethod( $fn[0], $fn[1] );
			} else {
				return '';
			}
		} catch ( ReflectionException $e ) {
			return '';
		}
		$file = $ref->getFileName();

		return is_string( $file ) ? $file : '';
	}

	public static function shown_name( $name ) {
		return false !== stripos( (string) $name, 'MJDD' ) ? 'Sidrena i bazna cijena' : (string) $name;
	}

	private static function plugin_name( $file ) {
		$path = WP_PLUGIN_DIR . '/' . $file;
		if ( function_exists( 'get_plugin_data' ) && is_file( $path ) ) {
			$data = get_plugin_data( $path, false, false );
			if ( ! empty( $data['Name'] ) ) {
				return (string) $data['Name'];
			}
		}

		return $file;
	}

	private static function add_notice( $text, $type ) {
		$all   = get_option( self::NOTICE_OPTION, array() );
		$all   = is_array( $all ) ? $all : array();
		$all[] = array(
			'text' => $text,
			'type' => $type,
		);
		update_option( self::NOTICE_OPTION, $all, false );

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			if ( 'warning' === $type ) {
				WP_CLI::warning( $text );
			} else {
				WP_CLI::log( $text );
			}
		}
	}

	public static function show_notice() {
		if ( ! class_exists( 'CX_Sidrena_Plugin' ) || ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			return;
		}
		$all = get_option( self::NOTICE_OPTION, array() );
		if ( ! is_array( $all ) || ! $all ) {
			return;
		}
		delete_option( self::NOTICE_OPTION );
		foreach ( $all as $n ) {
			printf(
				'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
				'warning' === ( isset( $n['type'] ) ? $n['type'] : '' ) ? 'warning' : 'info',
				esc_html( isset( $n['text'] ) ? (string) $n['text'] : '' )
			);
		}
	}

	public static function one_notice() {
		if ( ! isset( $_GET['activate'] ) || is_network_admin() ) {
			return;
		}
		if ( ! class_exists( 'CX_Sidrena_Plugin' ) || ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			return;
		}
		$all = get_option( self::NOTICE_OPTION, array() );
		foreach ( is_array( $all ) ? $all : array() as $n ) {
			if ( isset( $n['type'] ) && 'warning' === $n['type'] ) {
				unset( $_GET['activate'] );
				return;
			}
		}
	}

	private static function marks_zero() {
		$state           = self::marks_new();
		$state['kraj']   = $state['pocetak'];
		$state['do']     = array(
			'prolaz' => 2,
			'id'     => 0,
		);
		$state['gotovo'] = true;

		return $state;
	}

	private static function marks_new() {
		return array(
			'pocetak'     => time(),
			'kraj'        => 0,
			'do'          => array(
				'prolaz' => 1,
				'id'     => 0,
			),
			'gotovo'      => false,
			'iskljucenje' => array(
				'preneseno'  => 0,
				'preskoceno' => 0,
				'roditelj'   => 0,
			),
			'neto'        => array(
				'preneseno'  => 0,
				'preskoceno' => 0,
				'nejasno'    => 0,
				'ne_cita'    => 0,
				'odbijeno'   => 0,
			),
			'vrsta'       => array(
				'preneseno'     => 0,
				'preskoceno'    => 0,
				'mjesovito'     => 0,
				'samo_roditelj' => 0,
				'virtualni'     => 0,
			),
			'ean'         => array(
				'preneseno'  => 0,
				'preskoceno' => 0,
				'nije_ean'   => 0,
			),
			'barkod'      => array(
				'preneseno'  => 0,
				'preskoceno' => 0,
			),
		);
	}

	private static function marks_finished( $done ) {
		return is_array( $done ) && isset( $done['oznake'] ) && is_array( $done['oznake'] ) && ! empty( $done['oznake']['gotovo'] );
	}

	private static function marks_save( array $state ) {
		$done = get_option( self::DONE_OPTION, array() );
		if ( ! is_array( $done ) ) {
			return;
		}
		$done['oznake'] = $state;
		update_option( self::DONE_OPTION, $done, true );
	}

	private static function marks_on_load() {
		$done = get_option( self::DONE_OPTION, false );
		if ( ! is_array( $done ) || self::marks_finished( $done ) ) {
			return;
		}
		if ( ! empty( $done['fresh'] ) ) {
			self::marks_save( self::marks_zero() );
			return;
		}
		if ( has_action( 'wp_loaded', array( __CLASS__, 'marks_batch' ) ) ) {
			return;
		}
		add_action( self::MARKS_HOOK, array( __CLASS__, 'marks_batch' ) );
		if ( CX_Sidrena_Plugin::woocommerce_active() && false === wp_next_scheduled( self::MARKS_HOOK ) ) {
			wp_schedule_single_event( time(), self::MARKS_HOOK );
		}
	}

	private static function marks_first() {
		if ( did_action( 'wp_loaded' ) ) {
			self::marks_batch();
			return;
		}
		$done = get_option( self::DONE_OPTION, false );
		if ( ! is_array( $done ) || self::marks_finished( $done ) ) {
			return;
		}
		if ( ! empty( $done['fresh'] ) || ! self::marks_any() ) {
			self::marks_save( self::marks_zero() );
			return;
		}
		add_action( 'wp_loaded', array( __CLASS__, 'marks_batch' ) );
	}

	private static function marks_any() {
		global $wpdb;
		$keys = call_user_func_array( 'array_merge', array_values( self::MARK_KEYS ) );

		return null !== $wpdb->get_var(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key IN (" . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ') LIMIT 1',
				$keys
			)
		);
	}

	public static function marks_batch() {
		$done = get_option( self::DONE_OPTION, false );
		if ( ! is_array( $done ) || self::marks_finished( $done ) || ! CX_Sidrena_Plugin::woocommerce_active() ) {
			return;
		}
		if ( ! empty( $done['fresh'] ) ) {
			self::marks_save( self::marks_zero() );
			return;
		}
		if ( ! class_exists( 'CX_Sidrena_Product_Meta', false ) ) {
			require_once __DIR__ . '/class-product-meta.php';
		}
		if ( ! self::marks_lock() ) {
			return;
		}

		$state = isset( $done['oznake'] ) && is_array( $done['oznake'] ) ? array_replace_recursive( self::marks_new(), $done['oznake'] ) : self::marks_new();
		$pass  = 2 === (int) $state['do']['prolaz'] ? 2 : 1;
		$ids   = self::marks_ids( $pass, (int) $state['do']['id'] );
		if ( 1 === $pass && ! $ids ) {
			$pass        = 2;
			$state['do'] = array(
				'prolaz' => 2,
				'id'     => 0,
			);
			$ids         = self::marks_ids( 2, 0 );
		}
		$wrote = 0;
		foreach ( $ids as $id ) {
			$wrote += 1 === $pass ? self::marks_exclude( $id, $state ) : self::marks_rest( $id, $state );
		}
		$more = true;
		if ( count( $ids ) === self::MARKS_BATCH ) {
			$state['do']['id'] = (int) end( $ids );
		} elseif ( 1 === $pass ) {
			$state['do'] = array(
				'prolaz' => 2,
				'id'     => 0,
			);
		} else {
			$state['vrsta']['virtualni'] = self::marks_virtual();
			$state['do']['id']           = $ids ? (int) end( $ids ) : (int) $state['do']['id'];
			$state['kraj']               = time();
			$state['gotovo']             = true;
			$more                        = false;
		}
		self::marks_save( $state );
		self::marks_unlock();

		if ( $more && false === wp_next_scheduled( self::MARKS_HOOK ) ) {
			if ( ! has_action( self::MARKS_HOOK, array( __CLASS__, 'marks_batch' ) ) ) {
				add_action( self::MARKS_HOOK, array( __CLASS__, 'marks_batch' ) );
			}
			wp_schedule_single_event( time(), self::MARKS_HOOK );
		}
		if ( $wrote ) {
			$build = CX_Sidrena_Export::instance();
			$build->queue_public_xml();
		}
	}

	private static function marks_ids( $pass, $after ) {
		global $wpdb;
		$keys = 1 === $pass ? self::MARK_KEYS['iskljucenje'] : array_merge( self::MARK_KEYS['neto'], self::MARK_KEYS['vrsta'], self::MARK_KEYS['ean'], self::MARK_KEYS['barkod'] );
		$args = array_merge( $keys, array( $after, self::MARKS_BATCH ) );

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key IN (" . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ') AND post_id > %d ORDER BY post_id LIMIT %d',
				$args
			)
		);

		return array_map( 'intval', (array) $ids );
	}

	private static function marks_exclude( $id, array &$state ) {
		$own = (string) get_post_meta( $id, '_brendigo_sidrena_cjenik_visibility', true );
		if ( '' === $own ) {
			$own = (string) get_post_meta( $id, '_cjenik_visibility_override', true );
		}
		if ( 'yes' !== get_post_meta( $id, '_sidrena_iskljuci_javni', true ) && 'exclude' !== $own ) {
			return 0;
		}
		if ( 'product' === get_post_type( $id ) && 'variable' === WC_Product_Factory::get_product_type( $id ) ) {
			$state['iskljucenje']['roditelj']++;
			return 0;
		}
		$fields = CX_Sidrena_Product_Meta::instance();
		if ( $fields->is_excluded( $id ) ) {
			$state['iskljucenje']['preskoceno']++;
			return 0;
		}
		$fields->set_excluded( $id, true );
		$state['iskljucenje']['preneseno']++;

		return 1;
	}

	private static function marks_rest( $id, array &$state ) {
		$wrote = self::marks_neto( $id, $state ) + self::marks_vrsta( $id, $state );

		$ean = (string) get_post_meta( $id, '_bazna_ean_barkod', true );
		if ( '' !== $ean ) {
			if ( ! CX_Sidrena_Feed_Rows::is_ean( $ean ) ) {
				$state['ean']['nije_ean']++;
			} elseif ( '' !== (string) get_post_meta( $id, CX_Sidrena_Feed_Rows::META_EAN, true ) ) {
				$state['ean']['preskoceno']++;
			} else {
				update_post_meta( $id, CX_Sidrena_Feed_Rows::META_EAN, $ean );
				$state['ean']['preneseno']++;
				$wrote++;
			}
		}

		$code = CX_Sidrena_Feed_Rows::instance()->clean_barcode( get_post_meta( $id, '_brendigo_sidrena_barcode', true ) );
		if ( '' !== $code ) {
			if ( '' !== (string) get_post_meta( $id, CX_Sidrena_Feed_Rows::META_BARKOD, true ) ) {
				$state['barkod']['preskoceno']++;
			} else {
				update_post_meta( $id, CX_Sidrena_Feed_Rows::META_BARKOD, $code );
				$state['barkod']['preneseno']++;
				$wrote++;
			}
		}

		return $wrote;
	}

	private static function marks_neto( $id, array &$state ) {
		$text = '';
		foreach ( self::MARK_KEYS['neto'] as $key ) {
			$text = trim( (string) get_post_meta( $id, $key, true ) );
			if ( '' !== $text ) {
				break;
			}
		}
		if ( '' === $text ) {
			return 0;
		}
		$fields = CX_Sidrena_Product_Meta::instance();
		$ours = $fields->get_neto( $id );
		if ( '' !== $ours['neto'] || '' !== $ours['jm'] ) {
			$state['neto']['preskoceno']++;
			return 0;
		}
		$text = trim( str_replace( "\xc2\xa0", ' ', $text ) );
		if ( ! preg_match( '/^(\d+(?:[.,]\d+)?)\s*(g|kg|ml|l)$/iD', $text, $m ) ) {
			$state['neto']['ne_cita']++;
			return 0;
		}
		if ( preg_match( '/^\d+\.\d{3}$/D', $m[1] ) ) {
			$state['neto']['nejasno']++;
			return 0;
		}
		if ( ! $fields->set_neto( $id, $m[1], $m[2] ) ) {
			$state['neto']['odbijeno']++;
			return 0;
		}
		$state['neto']['preneseno']++;

		return 1;
	}

	private static function marks_vrsta( $id, array &$state ) {
		global $wpdb;
		$raw = get_post_meta( $id, '_sidrena_vrsta', true );
		if ( '' === $raw || ! is_scalar( $raw ) ) {
			return 0;
		}
		$service = static function ( $value ) {
			$value = str_replace( array( ' ', '_', '-' ), '', strtolower( sanitize_text_field( (string) $value ) ) );
			return in_array( $value, array( 'usluga', 'usluge', 'service', 'services' ), true );
		};

		$type   = get_post_type( $id );
		$target = $id;
		if ( 'product_variation' === $type ) {
			$target = (int) wp_get_post_parent_id( $id );
			$sizes = $wpdb->get_results( $wpdb->prepare( "SELECT p.ID, m.meta_value FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_sidrena_vrsta' WHERE p.post_parent = %d AND p.post_type = 'product_variation' ORDER BY p.ID", $target ) );
			$first = 0;
			$all   = true;
			$some  = false;
			foreach ( (array) $sizes as $row ) {
				$has   = null !== $row->meta_value && '' !== $row->meta_value;
				$first = ( $has && 0 === $first ) ? (int) $row->ID : $first;
				$yes   = $has && $service( $row->meta_value );
				$all   = $all && $yes;
				$some  = $some || $yes;
			}
			if ( $first !== $id ) {
				return 0;
			}
			if ( ! $all ) {
				$state['vrsta']['mjesovito'] += $some ? 1 : 0;
				return 0;
			}
		} elseif ( 'product' !== $type || ! $service( $raw ) ) {
			return 0;
		} elseif ( 'variable' === WC_Product_Factory::get_product_type( $id ) ) {
			$keyed = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_sidrena_vrsta' WHERE p.post_parent = %d AND p.post_type = 'product_variation'", $id ) );
			$state['vrsta']['samo_roditelj'] += 0 === (int) $keyed ? 1 : 0;
			return 0;
		}

		if ( ! in_array( WC_Product_Factory::get_product_type( $target ), CX_Sidrena_Product_Fields::SERVICE_TYPES, true ) ) {
			return 0;
		}
		if ( '' !== (string) get_post_meta( $target, CX_Sidrena_Product_Fields::META_SERVICE, true ) ) {
			$state['vrsta']['preskoceno']++;
			return 0;
		}
		update_post_meta( $target, CX_Sidrena_Product_Fields::META_SERVICE, 'yes' );
		$state['vrsta']['preneseno']++;

		return 1;
	}

	private static function marks_virtual() {
		global $wpdb;
		if ( null === $wpdb->get_var( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sidrena_vrsta' LIMIT 1" ) ) {
			return 0;
		}
		$ids = $wpdb->get_col( "SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} v ON v.post_id = p.ID AND v.meta_key = '_virtual' AND v.meta_value = 'yes' LEFT JOIN {$wpdb->postmeta} k ON k.post_id = p.ID AND k.meta_key = '_sidrena_vrsta' WHERE p.post_type = 'product' AND ( k.meta_id IS NULL OR k.meta_value = '' )" );
		$n   = 0;
		foreach ( (array) $ids as $pid ) {
			$n += 'simple' === WC_Product_Factory::get_product_type( (int) $pid ) ? 1 : 0;
		}

		return $n;
	}

	private static function marks_lock() {
		global $wpdb;
		for ( $try = 0; $try < 2; $try++ ) {
			$suppress = $wpdb->suppress_errors( true );
			$ins      = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", self::MARKS_LOCK, (string) time() ) );
			$wpdb->suppress_errors( $suppress );
			if ( $ins ) {
				return true;
			}
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::MARKS_LOCK ) );
			$at  = is_object( $row ) ? (string) $row->option_value : null;
			if ( null === $at ) {
				continue;
			}
			if ( (int) $at > time() - self::MARKS_STALE ) {
				return false;
			}
			$took = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) time(), self::MARKS_LOCK, $at ) );

			return 1 === (int) $took;
		}

		return false;
	}

	private static function marks_unlock() {
		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => self::MARKS_LOCK ) );
	}
}
