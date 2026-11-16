<?php

defined( 'ABSPATH' ) || exit;

final class CX_Sidrena_Migration {

	const DONE_OPTION = 'cx_sidrena_migrated';

	const NOTICE_OPTION = 'cx_sidrena_notice';

	const N30_DISPLAY_OPTION = 'cx_sidrena_n30_display';

	const DISPLAY_OPTION = 'cx_sidrena_display_ours';

	const DISPLAY_GROUPS = array(
		'label'   => array( 'prefix', 'date_style', 'i18n.prefix' ),
		'tooltip' => array( 'enable_tooltip', 'tooltip', 'i18n.tooltip' ),
	);

	const MJDD_MAIN  = 'sidrena-cijena.php';
	const ADDON_MAIN = 'bazna-dodatak.php';

	const FOREIGN_CRON = array( 'sidrena_cijena_daily_xml', 'sidrena_cijena_generate_xml', 'sidrena_cijena_snapshot_batch', 'bazna_n30_seed' );

	const MJDD_DIR = 'sidrena-cijena';

	public static function register() {
		add_action( 'plugins_loaded', array( __CLASS__, 'on_load' ), 0 );
		add_action( 'plugins_loaded', array( __CLASS__, 'maybe_switch_display' ), 2 );
		add_action( 'activated_plugin', array( __CLASS__, 'on_activated' ), 10, 1 );
		add_action( 'admin_notices', array( __CLASS__, 'show_notice' ) );
	}

	public static function on_load() {
		if ( false === get_option( self::DONE_OPTION, false ) ) {
			self::copy_from_mjdd();
		}

		$conflicts = self::active_conflicts();
		if ( ! $conflicts ) {
			return;
		}

		remove_action( 'plugins_loaded', array( 'Sidrena_Cijena_Plugin', 'init' ) );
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
		foreach ( self::FOREIGN_CRON as $hook ) {
			wp_unschedule_hook( $hook );
		}

		CX_Sidrena_Export::instance()->register_rewrite();
		flush_rewrite_rules();
		update_option( CX_Sidrena_Export::REWRITE_OPTION, CX_Sidrena_Export::rewrite_fingerprint(), false );

		$names = array();
		foreach ( $off as $file ) {
			$names[] = self::plugin_name( $file );
		}

		if ( 'took_over' === $why ) {
			$done = get_option( self::DONE_OPTION, array() );
			if ( is_array( $done ) && $done ) {
				$done['off'] = $names;
				update_option( self::DONE_OPTION, $done, true );
			}
			if ( ! empty( $done['options'] ) || ! empty( $done['files'] ) || $names ) {
				$msg = sprintf(
					__( 'CX Sidrena has taken over the settings (%1$d) and the price list and archive files (%2$d) from the MJDD Sidrena i bazna cijena plugin. Bazna cijena values, dates and price history on products stay as they are. Switched off: %3$s.', 'cx-sidrena' ),
					isset( $done['options'] ) ? (int) $done['options'] : 0,
					isset( $done['files'] ) ? (int) $done['files'] : 0,
					$names ? implode( ', ', $names ) : __( 'nothing', 'cx-sidrena' )
				);
				self::add_notice( $msg, 'info' );
			}
		} elseif ( $names ) {
			self::add_notice(
				sprintf(
					__( 'Switched off: %s. CX Sidrena does the same, and two such plugins switched on together would show prices twice.', 'cx-sidrena' ),
					implode( ', ', $names )
				),
				'warning'
			);
		}
	}

	public static function copy_from_mjdd() {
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
		if ( ! $rows && ! self::mjdd_dir_present() ) {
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
			'mjdd_at' => self::mjdd_at( $done, $first ),
			'off'     => isset( $done['off'] ) && is_array( $done['off'] ) ? $done['off'] : array(),
		);
		if ( ! empty( $done['fresh'] ) ) {
			$marker['fresh'] = true;
		}
		update_option( self::DONE_OPTION, $marker, true );

		if ( $settings ) {
			self::switch_display();
		}

		return true;
	}

	private static function mjdd_at( array $done, $first ) {
		if ( $first ) {
			return time();
		}
		if ( isset( $done['mjdd_at'] ) ) {
			return (int) $done['mjdd_at'];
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
		$ours     = get_option( CX_Sidrena_Settings::OPTION_KEY, array() );
		$ours     = is_array( $ours ) ? $ours : array();
		$defaults = CX_Sidrena_Settings::defaults();
		$switched = array();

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
				} else {
					$ours[ $f ] = $defaults[ $f ];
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

	private static function taken_display( $fingerprint ) {
		global $wpdb;

		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'sidrena_cijena_settings' ) );
		if ( null !== $raw && md5( (string) $raw ) === $fingerprint ) {
			$mjdd = maybe_unserialize( $raw );
			if ( is_array( $mjdd ) ) {
				return $mjdd;
			}
		}

		return array(
			'prefix'         => 'Bazna cijena',
			'date_style'     => 'parens',
			'enable_tooltip' => 'yes',
			'tooltip'        => CX_Sidrena_Settings::DEFAULT_TOOLTIP,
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
			$v = CX_Sidrena_Settings::DEFAULT_TOOLTIP;
		}

		return is_string( $v ) ? trim( $v ) : $v;
	}

	private static function copy_files() {
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return 0;
		}
		$from = trailingslashit( $uploads['basedir'] ) . self::MJDD_DIR;
		$to   = CX_Sidrena_Feed_Files::instance()->get_public_dir();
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
				$subs = scandir( $src );
				foreach ( is_array( $subs ) ? $subs : array() as $sub ) {
					if ( '.' !== $sub && '..' !== $sub && is_file( $src . '/' . $sub ) ) {
						$count += self::copy_one( $src . '/' . $sub, $dst . '/' . $sub, false );
					}
				}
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

	private static function keep_counter( $mjdd, $ours ) {
		if ( is_array( $mjdd ) && is_array( $ours ) && isset( $ours['file_pohrana'] ) ) {
			$mjdd['file_pohrana'] = max( absint( $ours['file_pohrana'] ), isset( $mjdd['file_pohrana'] ) ? absint( $mjdd['file_pohrana'] ) : 0 );
		}

		return $mjdd;
	}

	private static function keep_outlet_counters( $mjdd, $ours ) {
		if ( ! is_array( $mjdd ) || ! is_array( $ours ) ) {
			return $mjdd;
		}
		$have = array();
		foreach ( $ours as $row ) {
			if ( is_array( $row ) && isset( $row['id'], $row['pohrana'] ) ) {
				$have[ (string) $row['id'] ] = absint( $row['pohrana'] );
			}
		}
		foreach ( $mjdd as $i => $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) && isset( $have[ (string) $row['id'] ] ) ) {
				$mjdd[ $i ]['pohrana'] = max( $have[ (string) $row['id'] ], isset( $row['pohrana'] ) ? absint( $row['pohrana'] ) : 0 );
			}
		}

		return $mjdd;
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

	private static function mjdd_data_present() {
		return false !== get_option( 'sidrena_cijena_settings', false ) || self::mjdd_dir_present();
	}

	private static function mjdd_dir_present() {
		$uploads = wp_upload_dir( null, false );

		return empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) && is_dir( trailingslashit( $uploads['basedir'] ) . self::MJDD_DIR );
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
		return in_array( basename( $file ), array( self::MJDD_MAIN, self::ADDON_MAIN ), true );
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
		if ( '' === $dir ) {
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
}
