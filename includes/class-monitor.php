<?php

defined( 'ABSPATH' ) || exit;

final class CX_Sidrena_Monitor {

	const HOOK = 'cx_sidrena_monitor';

	const OPTION = 'cx_sidrena_monitor';

	const PER_PASS = 20;

	const TIMEOUT = 5;

	const BUDGET = 20;

	const REDIRECTS = 3;

	const KEEP = 200;

	const ORDER = array( 'login', 'err', 'page', 'stale', 'cache', 'away', 'none', 'ok' );

	const RED = array( 'login', 'err', 'page', 'stale' );

	const MAIL_OPTION = 'cx_sidrena_monitor_mail';

	const MAILED_OPTION = 'cx_sidrena_monitor_mailed';

	const LATE_TRANSIENT = 'cx_sidrena_monitor_late';

	const MAIL_TO_OPTION = 'cx_sidrena_monitor_to';

	const TEST_ACTION = 'cx_sidrena_test_mail';

	const TEST_GAP = 30;

	const MAIL_HOUR = 8;

	const MAIL_TRIES = 3;

	public static function register() {
		add_action(
			'init',
			static function () {
				if ( false === wp_next_scheduled( self::HOOK ) ) {
					wp_schedule_event( time(), 'hourly', self::HOOK );
				}
			}
		);
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notice' ) );
		add_action( 'wp_ajax_' . self::TEST_ACTION, array( __CLASS__, 'ajax_test_mail' ) );
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
	}

	public static function mail_to() {
		$own = trim( (string) get_option( self::MAIL_TO_OPTION, '' ) );

		return '' !== $own && is_email( $own ) ? $own : (string) get_option( 'admin_email', '' );
	}

	public static function set_mail_to( $address ) {
		$addr = trim( sanitize_text_field( (string) $address ) );
		if ( '' === $addr || 0 === strcasecmp( $addr, trim( (string) get_option( 'admin_email', '' ) ) ) ) {
			delete_option( self::MAIL_TO_OPTION );
			return true;
		}
		if ( ! is_email( $addr ) ) {
			return new WP_Error( 'cx_sidrena_mail_to', self::bad_address_text() );
		}
		update_option( self::MAIL_TO_OPTION, $addr, false );

		return true;
	}

	public static function bad_address_text() {
		return __( 'Enter a valid email address, e.g. name@domain.hr.', 'cx-sidrena' );
	}

	public static function goes_to_lines() {
		$admin = (string) get_option( 'admin_email', '' );
		$lines = CX_Sidrena_Plugin::in_shop_locale(
			static function () use ( $admin ) {
				return array( self::goes_to( $admin ), self::goes_to( $admin . '.' ) );
			}
		);

		return array(
			'admin'      => $lines[0],
			'own'        => $lines[1],
			'adminEmail' => $admin,
		);
	}

	private static function goes_to( $to ) {
		return 0 === strcasecmp( trim( (string) $to ), trim( (string) get_option( 'admin_email', '' ) ) )
			? __( "This message goes to the site's administrator email address.", 'cx-sidrena' )
			: __( 'This message goes to the address entered in Cx-sidrena, Settings → Basic → Notifications.', 'cx-sidrena' );
	}

	public static function sample( $kind, $to = '' ) {
		$to   = '' !== trim( (string) $to ) ? trim( (string) $to ) : self::mail_to();
		$mail = CX_Sidrena_Plugin::in_shop_locale(
			static function () use ( $kind, $to ) {
				if ( 'outside' === $kind ) {
					$row = sprintf( __( '%1$s: %2$s', 'cx-sidrena' ), __( 'Webshop', 'cx-sidrena' ), self::red_text( array( 'outcome' => 'login' ) ) );

					return self::outside_text( array( $row ), $to );
				}

				return self::late_text( __( 'Scheduled tasks did not run.', 'cx-sidrena' ), count( self::addresses() ) > 1, CX_Sidrena_Admin_Status::instance()->feed_time(), $to );
			}
		);

		return array(
			'from'    => self::from_line(),
			'to'      => $to,
			'subject' => $mail[0],
			'body'    => $mail[1],
		);
	}

	public static function from_address() {
		$host = wp_parse_url( network_home_url(), PHP_URL_HOST );
		$host = is_string( $host ) && 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : (string) $host;

		return (string) apply_filters( 'wp_mail_from', 'wordpress@' . $host );
	}

	public static function from_line() {
		$from = self::from_address();
		$name = (string) apply_filters( 'wp_mail_from_name', 'WordPress' );

		return '' !== $name ? $name . ' <' . $from . '>' : $from;
	}

	public static function ajax_test_mail() {
		if ( ! check_ajax_referer( self::TEST_ACTION, 'nonce', false ) || ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			wp_send_json_error( array( 'code' => 'denied' ), 403 );
		}
		$to = isset( $_POST['to'] ) ? sanitize_text_field( wp_unslash( $_POST['to'] ) ) : '';
		wp_send_json_success( self::test_mail( $to, get_current_user_id() ) );
	}

	public static function test_mail( $to, $user ) {
		$to     = trim( (string) $to );
		$to     = '' !== $to ? $to : self::mail_to();
		$answer = array(
			'result' => 'bad',
			'to'     => $to,
			'at'     => '',
			'text'   => '',
		);
		if ( ! is_email( $to ) ) {
			$answer['text'] = self::bad_address_text();
			return $answer;
		}
		$key = 'cx_sidrena_test_mail_' . (int) $user;
		if ( false !== get_transient( $key ) ) {
			$answer['result'] = 'wait';
			return $answer;
		}
		set_transient( $key, time(), self::TEST_GAP );
		$mail = CX_Sidrena_Plugin::in_shop_locale(
			static function () {
				return array(
					sprintf( __( '[%s] Cx-sidrena: test email', 'cx-sidrena' ), self::site_name() ),
					sprintf( __( 'This is a test email from Cx-sidrena on %s. If you got it, notifications reach this address.', 'cx-sidrena' ), home_url() ),
				);
			}
		);
		$sent             = wp_mail( $to, $mail[0], $mail[1], array( 'Content-Type: text/plain; charset=UTF-8' ) );
		$answer['result'] = $sent ? 'ok' : 'fail';
		$answer['at']     = CX_Sidrena_Archive::legal_date( 'H:i', time() );

		return $answer;
	}

	public static function run() {
		if ( ! self::watched() || self::build_first() ) {
			return;
		}
		if ( self::due( time() ) ) {
			self::check_outside();
		}
		self::mail( time() );
	}

	public static function state() {
		$saved = get_option( self::OPTION, null );

		return is_array( $saved ) ? $saved : null;
	}

	public static function late( $now = null, $hour = 8 ) {
		$status = CX_Sidrena_Admin_Status::instance();
		$s      = $status->scan();
		if ( $s['with'] < 1 || 'yes' !== CX_Sidrena_Settings::instance()->get( 'daily_xml' ) || CX_Sidrena_Settings::instance()->is_b2b_only() ) {
			return null;
		}
		if ( CX_Sidrena_Export::instance()->waiting_for_legal_id() ) {
			return null;
		}

		$tz   = CX_Sidrena_Archive::legal_timezone();
		$now  = $now instanceof DateTimeImmutable ? $now->setTimezone( $tz ) : new DateTimeImmutable( 'now', $tz );
		$run  = $now->setTime( CX_Sidrena_Export::DAILY_HOUR, CX_Sidrena_Export::DAILY_MINUTE );
		$due  = $run->setTime( (int) $hour, 0 );
		$feed = $status->feed_time();
		if ( $now < $due || $feed >= $run->getTimestamp() ) {
			return null;
		}
		if ( $status->first_build_time( $now->getTimestamp() ) > 0 ) {
			return null;
		}

		return __( 'Scheduled tasks did not run.', 'cx-sidrena' );
	}

	public static function admin_notice() {
		self::notice( null );
	}

	private static function notice( $now ) {
		if ( ! CX_Sidrena_Plugin::woocommerce_active() || ! self::publishes() || ! CX_Sidrena_Plugin::current_user_can_manage() || self::on_status() ) {
			return;
		}
		$texts = array();
		if ( self::late_now( $now instanceof DateTimeImmutable ? $now : null ) ) {
			$texts[] = __( 'Cx-sidrena: the public price list was not updated today.', 'cx-sidrena' );
		}
		$saved = self::state();
		$worst = null !== $saved ? (string) ( $saved['worst'] ?? '' ) : '';
		if ( in_array( $worst, self::RED, true ) ) {
			$texts[] = 'stale' === $worst
				? __( 'Cx-sidrena: customers see an older public price list.', 'cx-sidrena' )
				: __( "Cx-sidrena: customers can't open the public price list.", 'cx-sidrena' );
		}
		foreach ( $texts as $text ) {
			printf(
				'<div class="notice notice-error"><p>%s <a href="%s">%s</a></p></div>',
				esc_html( $text ),
				esc_url( CX_Sidrena_Admin_Status::url() ),
				esc_html__( 'Open Status', 'cx-sidrena' )
			);
		}
	}

	public static function check_outside( $now = null ) {
		$now       = null === $now ? time() : (int) $now;
		$published = (int) ( CX_Sidrena_Export::instance()->get_public_meta()['generated'] ?? 0 );
		$saved     = self::state() ?? array();
		$where     = self::addresses();
		$work      = isset( $saved['pending'] ) && is_array( $saved['pending'] ) ? $saved['pending'] : null;
		if ( null === $work || (int) ( $work['generated'] ?? -1 ) !== $published ) {
			$work = array(
				'generated' => $published,
				'todo'      => array_keys( $where ),
				'items'     => array(),
			);
		}
		if ( self::seconds_left() < self::TIMEOUT ) {
			return $saved;
		}

		$measured = 0;
		while ( $work['todo'] && $measured < self::PER_PASS ) {
			$path = (string) reset( $work['todo'] );
			$item = self::measure( $path, $where[ $path ] ?? null );
			if ( null === $item ) {
				break;
			}
			array_shift( $work['todo'] );
			$work['items'][] = $item;
			++$measured;
			$saved['pending'] = $work;
			update_option( self::OPTION, $saved, false );
		}

		if ( ! $work['todo'] ) {
			$worst = 'ok';
			$name  = '';
			foreach ( $work['items'] as $item ) {
				if ( array_search( $item['outcome'], self::ORDER, true ) < array_search( $worst, self::ORDER, true ) ) {
					$worst = $item['outcome'];
					$name  = self::list_name( $where[ $item['path'] ] ?? null );
				}
			}
			$saved = array(
				'checked'   => $now,
				'generated' => (int) $work['generated'],
				'worst'     => $worst,
				'name'      => $name,
				'items'     => $work['items'],
			);
			update_option( self::OPTION, $saved, false );
		}

		return $saved;
	}

	private static function watched() {
		$opt = CX_Sidrena_Settings::instance();
		if ( ! CX_Sidrena_Plugin::woocommerce_active() || CX_Sidrena_Admin_Status::instance()->scan()['with'] < 1 ) {
			return false;
		}
		if ( 'yes' !== $opt->get( 'daily_xml' ) || $opt->is_b2b_only() ) {
			return false;
		}

		return ! CX_Sidrena_Export::instance()->waiting_for_legal_id();
	}

	private static function publishes() {
		$opt = CX_Sidrena_Settings::instance();

		return 'yes' === $opt->get( 'daily_xml' ) && ! $opt->is_b2b_only() && ! CX_Sidrena_Export::instance()->waiting_for_legal_id();
	}

	private static function build_first() {
		$now = time();
		foreach ( array( CX_Sidrena_Export::DAILY_HOOK, CX_Sidrena_Export::GENERATE_HOOK ) as $hook ) {
			$at = wp_next_scheduled( $hook );
			if ( false !== $at && $at <= $now ) {
				return true;
			}
		}

		return CX_Sidrena_Export::instance()->rebuild_running();
	}

	private static function due( $now ) {
		$saved = self::state();
		if ( null === $saved || ! empty( $saved['pending'] ) ) {
			return true;
		}
		$published = (int) ( CX_Sidrena_Export::instance()->get_public_meta()['generated'] ?? 0 );

		return $published > (int) ( $saved['generated'] ?? 0 ) || (int) ( $saved['checked'] ?? 0 ) < $now - DAY_IN_SECONDS
			|| 'ok' !== ( $saved['worst'] ?? '' );
	}

	private static function addresses() {
		$outlets = CX_Sidrena_Export::instance()->get_public_meta()['outlets'] ?? array();
		$codes   = array_merge( array( '' ), array_map( 'strval', array_keys( is_array( $outlets ) ? $outlets : array() ) ) );
		$out     = array();
		foreach ( $codes as $code ) {
			$url   = CX_Sidrena_Feed_Files::instance()->get_public_url( '', $code );
			$query = (string) wp_parse_url( $url, PHP_URL_QUERY );

			$out[ (string) wp_parse_url( $url, PHP_URL_PATH ) . ( '' !== $query ? '?' . $query : '' ) ] = $code;
		}

		return $out;
	}

	private static function list_name( $code ) {
		if ( '' === $code ) {
			return 'Webshop';
		}
		$place = null === $code ? null : CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $code );

		return is_array( $place ) ? ( '' !== (string) $place['naziv'] ? (string) $place['naziv'] : (string) $code ) : (string) $code;
	}

	private static function mail( $now ) {
		$to = self::mail_to();
		if ( 'no' === get_option( self::MAIL_OPTION, 'yes' ) || ! is_email( $to ) ) {
			return;
		}
		CX_Sidrena_Export::instance()->forget_cached_meta();
		$day    = CX_Sidrena_Archive::legal_date( 'Y-m-d', $now );
		$mailed = get_option( self::MAILED_OPTION, array() );
		$mailed = is_array( $mailed ) ? $mailed : array();
		$mails  = CX_Sidrena_Plugin::in_shop_locale(
			static function () use ( $now, $day, $mailed, $to ) {
				$out = array();
				foreach ( array( 'late', 'outside' ) as $kind ) {
					if ( $day === ( $mailed[ $kind ]['done'] ?? '' ) ) {
						continue;
					}
					$mail = 'late' === $kind ? self::late_mail( $now, $to ) : self::outside_mail( $to );
					if ( null !== $mail ) {
						$out[ $kind ] = $mail;
					}
				}

				return $out;
			}
		);
		foreach ( $mails as $kind => $mail ) {
			$was   = isset( $mailed[ $kind ] ) && is_array( $mailed[ $kind ] ) ? $mailed[ $kind ] : array();
			$fails = $day === ( $was['tried'] ?? '' ) ? (int) ( $was['fails'] ?? 0 ) : 0;
			$sent  = wp_mail( $to, $mail[0], $mail[1], array( 'Content-Type: text/plain; charset=UTF-8' ) );
			$fails = $sent ? $fails : $fails + 1;
			$mailed[ $kind ] = array(
				'done'  => $sent || $fails >= self::MAIL_TRIES ? $day : (string) ( $was['done'] ?? '' ),
				'tried' => $day,
				'fails' => $fails,
			);
			update_option( self::MAILED_OPTION, $mailed, false );
		}
	}

	private static function late_mail( $now, $to ) {
		$reason = self::late( new DateTimeImmutable( '@' . $now ), self::MAIL_HOUR );
		if ( null === $reason ) {
			return null;
		}

		return self::late_text( $reason, count( self::addresses() ) > 1, CX_Sidrena_Admin_Status::instance()->feed_time(), $to );
	}

	private static function late_text( $reason, $many, $feed, $to ) {
		$first = $many
			?  __( "Today's price lists on %s were not published.", 'cx-sidrena' )
			:  __( "Today's price list on %s was not published.", 'cx-sidrena' );
		$lines = array(
			sprintf( $first, home_url() ),
			sprintf(
				__( 'Reason: %s', 'cx-sidrena' ),
				$reason
			),
		);
		if ( $feed > 0 ) {
			$lines[] = sprintf(
				__( 'Until then, customers and inspectors see what was last published, on %s.', 'cx-sidrena' ),
				CX_Sidrena_Archive::legal_date( 'j.n.Y. H:i', $feed )
			);
		}
		$lines[] = __( 'What to do: open Status and click Update now.', 'cx-sidrena' );
		$lines[] = CX_Sidrena_Admin_Status::url();
		$lines[] = __( 'If that does not help, tell us:', 'cx-sidrena' );
		$lines[] = CX_Sidrena_Admin_Status::MAIL;
		$lines[] = self::goes_to( $to );

		$subject = $many
			?  __( '[%s] The price lists were not published today', 'cx-sidrena' )
			:  __( '[%s] The price list was not published today', 'cx-sidrena' );

		return array( sprintf( $subject, self::site_name() ), implode( "\n", $lines ) );
	}

	private static function outside_mail( $to ) {
		$saved = self::state();
		if ( null === $saved || ! in_array( $saved['worst'] ?? '', self::RED, true ) ) {
			return null;
		}
		$where = self::addresses();
		$rows  = array();
		foreach ( (array) ( $saved['items'] ?? array() ) as $item ) {
			if ( ! is_array( $item ) || ! in_array( $item['outcome'] ?? '', self::RED, true ) ) {
				continue;
			}
			$code = $where[ $item['path'] ?? '' ] ?? null;
			$name = null === $code ? (string) ( $item['path'] ?? '' ) : ( '' === $code ? __( 'Webshop', 'cx-sidrena' ) : self::list_name( $code ) );
			$rows[] = sprintf(
				__( '%1$s: %2$s', 'cx-sidrena' ),
				$name,
				self::red_text( $item )
			);
		}

		return self::outside_text( $rows, $to );
	}

	private static function outside_text( array $rows, $to ) {
		$many  = count( $rows ) > 1;
		$first = $many
			?  __( "Customers can't open these public price lists on %s:", 'cx-sidrena' )
			:  __( "Customers can't open this public price list on %s:", 'cx-sidrena' );
		$lines = array_merge( array( sprintf( $first, home_url() ) ), $rows );
		$lines[] = __( 'Details on Status:', 'cx-sidrena' );
		$lines[] = CX_Sidrena_Admin_Status::url();
		$lines[] = __( "If you can't fix it yourself, tell us:", 'cx-sidrena' );
		$lines[] = CX_Sidrena_Admin_Status::MAIL;
		$lines[] = self::goes_to( $to );

		$subject = $many
			?  __( "[%s] Customers can't open the price lists", 'cx-sidrena' )
			:  __( "[%s] Customers can't open the price list", 'cx-sidrena' );

		return array( sprintf( $subject, self::site_name() ), implode( "\n", $lines ) );
	}

	private static function red_text( array $item ) {
		switch ( $item['outcome'] ) {
			case 'err':
				return sprintf( __( 'The address of the price list answers with error %d.', 'cx-sidrena' ), (int) ( $item['status'] ?? 0 ) );
			case 'login':
				return __( 'The site asks for a login or blocks visitors (maintenance mode, a security plugin or password protection).', 'cx-sidrena' );
			case 'page':
				return __( 'The address of the price list opens a page instead of the price list.', 'cx-sidrena' );
			default:
				return __( 'Customers see a different price list than the one published, usually an older one kept by something in front of the site (a cache or a CDN).', 'cx-sidrena' );
		}
	}

	private static function site_name() {
		return wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
	}

	private static function late_now( $now ) {
		$status = CX_Sidrena_Admin_Status::instance();
		$tz     = CX_Sidrena_Archive::legal_timezone();
		$at     = $now instanceof DateTimeImmutable ? $now->setTimezone( $tz ) : new DateTimeImmutable( 'now', $tz );
		$run    = $at->setTime( CX_Sidrena_Export::DAILY_HOUR, CX_Sidrena_Export::DAILY_MINUTE );
		if ( $at < $run->setTime( CX_Sidrena_Admin_Status::DEADLINE_HOUR, 0 ) || $status->feed_time() >= $run->getTimestamp() ) {
			return false;
		}
		$late = get_transient( self::LATE_TRANSIENT );
		if ( ! is_string( $late ) ) {
			$late = (string) $status->red_reason( $now );
			set_transient( self::LATE_TRANSIENT, $late, 10 * MINUTE_IN_SECONDS );
		}

		return '' !== $late;
	}

	private static function on_status() {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		$xml  = isset( $_GET['sidrena_xml'] );
		if ( 'sidrena-cijena' !== $page ) {
			return false;
		}

		if ( in_array( $tab, array( 'status', 'setup' ), true ) ) {
			return true;
		}
		if ( $xml || in_array( $tab, array( 'pricelist', 'settings', 'import' ), true ) ) {
			return false;
		}
		$others = '' !== $tab ? apply_filters( 'sidrena_cijena_settings_tabs', array() ) : array();

		return ! ( is_array( $others ) && array_key_exists( $tab, $others ) );
	}

	private static function seconds_left() {
		return self::BUDGET - timer_float();
	}

	private static function measure( $path, $code ) {
		$url  = home_url( $path );
		$file = null === $code ? '' : CX_Sidrena_Feed_Files::instance()->get_public_path( '', $code );
		$item = array( 'path' => $path );
		$live  = self::live( $file );
		$got   = self::fetch( $url );
		if ( null === $got ) {
			return null;
		}
		$item += array(
			'outcome'       => $got['outcome'],
			'status'        => $got['status'],
			'cache_control' => $got['cache_control'],
		);
		if ( '' !== $got['reason'] ) {
			$item['reason'] = $got['reason'];
		}
		if ( '' !== $got['host'] ) {
			$item['host'] = $got['host'];
		}
		if ( null !== $got['body'] ) {
			if ( self::live( $file ) !== $live ) {
				$item['outcome'] = 'none';
				$item['reason']  = 'changed';
			} else {
				$item['outcome'] = self::rate( $got['body'], $got['cache_control_sent'], $got['cache_control_whole'], $live, 'csv' === strtolower( (string) pathinfo( $file, PATHINFO_EXTENSION ) ) );
			}
		}

		return $item;
	}

	private static function live( $file ) {
		if ( '' === $file || ! is_readable( $file ) ) {
			return array( '', '' );
		}
		$body = (string) file_get_contents( $file );

		return array( hash( 'sha256', $body ), self::first_line( $body ) );
	}

	private static function fetch( $url ) {
		$home = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		$done = array(
			'status'              => 0,
			'cache_control'       => '',
			'cache_control_sent'  => false,
			'cache_control_whole' => '',
			'reason'              => '',
			'host'                => '',
			'body'                => null,
		);
		for ( $hop = 0; ; $hop++ ) {
			if ( self::seconds_left() < self::TIMEOUT ) {
				return null;
			}
			$answer = wp_remote_get(
				$url,
				array(
					'timeout'     => self::TIMEOUT,
					'redirection' => 0,
					'cookies'     => array(),
				)
			);
			if ( is_wp_error( $answer ) ) {
				return array( 'outcome' => 'none', 'reason' => 'net' ) + $done;
			}
			$status = (int) wp_remote_retrieve_response_code( $answer );
			$cc     = wp_remote_retrieve_header( $answer, 'cache-control' );
			$cc     = is_array( $cc ) ? implode( ', ', $cc ) : (string) $cc;
			$done   = array(
				'status'              => $status,
				'cache_control'       => mb_substr( $cc, 0, self::KEEP ),
				'cache_control_sent'  => '' !== wp_remote_retrieve_header( $answer, 'cache-control' ),
				'cache_control_whole' => $cc,
			) + $done;
			$to     = (string) wp_remote_retrieve_header( $answer, 'location' );
			if ( in_array( $status, array( 301, 302, 303, 307, 308 ), true ) && '' !== $to ) {
				$next   = WP_Http::make_absolute_url( $to, $url );
				$scheme = strtolower( (string) wp_parse_url( $next, PHP_URL_SCHEME ) );
				$host   = strtolower( (string) wp_parse_url( $next, PHP_URL_HOST ) );
				if ( $hop >= self::REDIRECTS ) {
					return array( 'outcome' => 'none', 'reason' => 'redirects' ) + $done;
				}
				if ( $host !== $home || ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
					return array( 'outcome' => 'away', 'host' => mb_substr( $host, 0, self::KEEP ) ) + $done;
				}
				if ( 'wp-login.php' === basename( (string) wp_parse_url( $next, PHP_URL_PATH ) ) ) {
					return array( 'outcome' => 'login' ) + $done;
				}
				$url = $next;
				continue;
			}
			if ( 401 === $status || 403 === $status ) {
				return array( 'outcome' => 'login' ) + $done;
			}
			if ( 200 !== $status ) {
				return array( 'outcome' => 'err' ) + $done;
			}

			return array(
				'outcome' => '',
				'body'    => (string) wp_remote_retrieve_body( $answer ),
			) + $done;
		}
	}

	private static function rate( $body, $cc_sent, $cc, array $live, $csv ) {
		$start = ltrim( preg_replace( '/^\xEF\xBB\xBF/', '', $body ) );
		$ours  = $csv
			? '' !== $live[1] && self::first_line( $body ) === $live[1]
			: 1 === preg_match( '/^<\?xml[^>]*\?>\s*<cjenik[\s>\/]/', $start );
		if ( ! $ours ) {
			return 'page';
		}
		if ( hash( 'sha256', $body ) !== $live[0] ) {
			return 'stale';
		}

		return self::may_keep( $cc_sent, $cc ) ? 'cache' : 'ok';
	}

	private static function may_keep( $sent, $cc ) {
		if ( ! $sent ) {
			return true;
		}
		$keep = false;
		foreach ( explode( ',', strtolower( $cc ) ) as $part ) {
			$part  = trim( $part );
			$name  = trim( strtok( $part, '=' ) );
			$value = (int) trim( (string) substr( $part, strlen( $name ) + 1 ), " \t\"" );
			if ( in_array( $name, array( 'no-store', 'no-cache', 'private' ), true ) ) {
				return false;
			}
			if ( 'public' === $name || ( in_array( $name, array( 'max-age', 's-maxage' ), true ) && $value > 0 ) ) {
				$keep = true;
			}
		}

		return $keep;
	}

	private static function first_line( $text ) {
		$text = preg_replace( '/^\xEF\xBB\xBF/', '', $text );

		return rtrim( strtok( $text . "\n", "\n" ), "\r" );
	}
}
