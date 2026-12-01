<?php

defined( 'ABSPATH' ) || exit;

final class CX_Sidrena_Cron_Watch {

	const OPTION = 'cx_sidrena_cron_seen';

	const GAP = 5 * MINUTE_IN_SECONDS;

	const WINDOW = DAY_IN_SECONDS;

	const LATE = HOUR_IN_SECONDS;

	private static $done = false;

	public static function register() {
		add_action( 'init', array( __CLASS__, 'on_request' ), 0 );
		add_action( 'shutdown', array( __CLASS__, 'on_request' ), 0 );
	}

	public static function on_request() {
		if ( self::$done || ! wp_doing_cron() ) {
			return;
		}
		self::$done = true;
		self::seen();
	}

	public static function seen( $now = null ) {
		$now  = null === $now ? time() : (int) $now;
		$data = self::read( $now );
		if ( $data['times'] && max( $data['times'] ) > $now - self::GAP ) {
			return false;
		}
		$data['times'][] = $now;
		if ( $data['since'] < 1 ) {
			$data['since'] = $now;
		}
		self::write( $data );

		return true;
	}

	public static function restart( $now = null ) {
		self::write( array( 'since' => null === $now ? time() : (int) $now, 'times' => array() ) );
	}

	public static function state( $now = null ) {
		$now  = null === $now ? time() : (int) $now;
		$data = self::read( $now );
		if ( $data['since'] < 1 ) {
			$data['since'] = $now;
			self::write( $data );
		}

		$from   = max( $data['since'], $now - self::WINDOW );
		$points = array( $from );
		foreach ( $data['times'] as $t ) {
			if ( $t >= $from ) {
				$points[] = $t;
			}
		}
		$points[] = $now;
		$longest  = 0;
		for ( $i = 1, $n = count( $points ); $i < $n; $i++ ) {
			$longest = max( $longest, $points[ $i ] - $points[ $i - 1 ] );
		}

		return array(
			'since'   => $data['since'],
			'last'    => $data['times'] ? max( $data['times'] ) : 0,
			'longest' => $longest,
			'full'    => $data['since'] <= $now - self::WINDOW,
		);
	}

	public static function late( $now = null ) {
		$s = self::state( $now );
		if ( ! $s['full'] || $s['longest'] <= self::LATE ) {
			return null;
		}

		return array( 'longest' => $s['longest'], 'none' => $s['last'] < 1 );
	}

	public static function late_text( $late ) {
		if ( ! empty( $late['none'] ) ) {
			return __( 'Scheduled tasks did not run in the last 24 hours, so the price list is not updated on its own. Set up a server cron job every 15 minutes.', 'cx-sidrena' );
		}
		return sprintf( __( 'Scheduled tasks did not run for %s in a row in the last 24 hours, so the price list may not be updated on time. Set up a server cron job every 15 minutes.', 'cx-sidrena' ), self::duration( (int) $late['longest'] ) );
	}

	public static function summary( $now = null ) {
		$now = null === $now ? time() : (int) $now;
		$s   = self::state( $now );
		if ( ! $s['full'] ) {
			$since = CX_Sidrena_Archive::legal_when( $s['since'], $now );
			return $s['last']
				? sprintf( __( 'Last run: %1$s. Recording since %2$s; the longest pause shows after 24 hours.', 'cx-sidrena' ), CX_Sidrena_Archive::legal_when( $s['last'], $now ), $since )
				: sprintf( __( 'Last run: none yet. Recording since %s.', 'cx-sidrena' ), $since );
		}
		if ( ! $s['last'] ) {
			return __( 'Last run: none in the last 24 hours.', 'cx-sidrena' );
		}

		return sprintf( __( 'Last run: %1$s. Longest pause in the last 24 hours: %2$s.', 'cx-sidrena' ), CX_Sidrena_Archive::legal_when( $s['last'], $now ), self::duration( $s['longest'] ) );
	}

	public static function duration( $seconds ) {
		if ( $seconds < 2 * HOUR_IN_SECONDS ) {
			return sprintf( __( '%d min', 'cx-sidrena' ), intdiv( max( 0, $seconds ), MINUTE_IN_SECONDS ) );
		}
		return sprintf( __( '%d h', 'cx-sidrena' ), intdiv( $seconds, HOUR_IN_SECONDS ) );
	}

	private static function read( $now ) {
		$raw   = get_option( self::OPTION, array() );
		$raw   = is_array( $raw ) ? $raw : array();
		$times = array();
		foreach ( isset( $raw['times'] ) && is_array( $raw['times'] ) ? $raw['times'] : array() as $t ) {
			if ( is_numeric( $t ) && (int) $t > $now - self::WINDOW && (int) $t <= $now ) {
				$times[] = (int) $t;
			}
		}
		sort( $times );
		$since = isset( $raw['since'] ) && is_numeric( $raw['since'] ) ? (int) $raw['since'] : 0;

		return array( 'since' => ( $since > 0 && $since <= $now ) ? $since : 0, 'times' => $times );
	}

	private static function write( $data ) {
		update_option( self::OPTION, array( 'since' => (int) $data['since'], 'times' => array_values( array_map( 'intval', $data['times'] ) ) ), false );
	}
}
