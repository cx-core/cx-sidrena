<?php
/**
 * Does WordPress's cron run often enough (CX-SID-70)?
 *
 * Everything we do on a schedule (the morning price list, a build after a change, the jobs of an import) runs from
 * WP-cron, and WP-cron runs only when something calls wp-cron.php: a server cron job (a step of the setup, every
 * 15 minutes; Hrvoje 14.11.) or a visit. A shop with neither stands still at night without anyone seeing it. So every
 * request that runs cron leaves its time here, at most once in 5 minutes (at most 288 a day, also where WooCommerce's
 * own jobs call it every minute), and Status shows a yellow line when the longest pause of the last 24 hours is over
 * an hour (four missed runs of 15 minutes; Hrvoje 3475). Only the times of the last 24 hours are kept, and the option
 * is never autoloaded: no other request reads it (Argus C70-noread).
 *
 * "since" is when recording began: the first run of cron, the first look at it (Status, Settings, wp cx-sidrena
 * check), or the plugin's activation. Before 24 hours of it nothing is judged: a plugin that was off for two days, or
 * a backup with old times activated again, did not see cron, which is not cron's fault (Rook, Argus C70-react).
 *
 * @package CX_Sidrena
 */

defined( 'ABSPATH' ) || exit;

/**
 * Records when WP-cron runs and says how long its longest pause in the last 24 hours was.
 */
final class CX_Sidrena_Cron_Watch {

	/**
	 * array( 'since' => int, 'times' => int[] ): Unix times. Autoload no. Deleted with our other options by
	 * uninstall.php and wp cx-sidrena purge (by its prefix).
	 */
	const OPTION = 'cx_sidrena_cron_seen';

	/** A run is recorded at most once in this. */
	const GAP = 5 * MINUTE_IN_SECONDS;

	/** The window judged, and how long recording must have run before anything is judged. */
	const WINDOW = DAY_IN_SECONDS;

	/** A longest pause over this is yellow on Status (Hrvoje 3475: over 60 minutes). */
	const LATE = HOUR_IN_SECONDS;

	/**
	 * This request has been looked at already.
	 *
	 * @var bool
	 */
	private static $done = false;

	/**
	 * Look at every request twice: on init, and on shutdown for the ones that become cron only later. wp-cron.php
	 * defines DOING_CRON before WordPress loads, but WP-CLI's `wp cron event run` defines it only when it runs an
	 * event, after init (wp-cli/cron-command, run_event()). A request that is not cron reads nothing.
	 */
	public static function register() {
		add_action( 'init', array( __CLASS__, 'on_request' ), 0 );
		add_action( 'shutdown', array( __CLASS__, 'on_request' ), 0 );
	}

	/**
	 * Record this request's time if it runs cron (once a request).
	 */
	public static function on_request() {
		if ( self::$done || ! wp_doing_cron() ) {
			return;
		}
		self::$done = true;
		self::seen();
	}

	/**
	 * Cron ran now: keep the time, unless one was kept in the last 5 minutes.
	 *
	 * @param int|null $now Unix time (tests); null = now.
	 * @return bool Whether a time was added.
	 */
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

	/**
	 * Recording starts again now, with no times (the plugin's activation).
	 *
	 * @param int|null $now Unix time (tests); null = now.
	 */
	public static function restart( $now = null ) {
		self::write( array( 'since' => null === $now ? time() : (int) $now, 'times' => array() ) );
	}

	/**
	 * What is known now. The first look starts recording, so a shop whose cron never runs is judged after 24 hours too.
	 *
	 * @param int|null $now Unix time (tests); null = now.
	 * @return array since, last (0 = no run in the last 24 hours), longest (seconds), full (recorded for 24 hours).
	 */
	public static function state( $now = null ) {
		$now  = null === $now ? time() : (int) $now;
		$data = self::read( $now );
		if ( $data['since'] < 1 ) {
			$data['since'] = $now;
			self::write( $data );
		}

		// The pauses between the start of the window (or of recording, when later), every run in it, and now: a pause
		// that goes on until now counts too, and one that began before the window counts from its start.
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

	/**
	 * The longest pause, when it is over an hour and recording has run for 24 hours; else null.
	 *
	 * @param int|null $now Unix time (tests); null = now.
	 * @return array|null longest (seconds), none (no run in the last 24 hours).
	 */
	public static function late( $now = null ) {
		$s = self::state( $now );
		if ( ! $s['full'] || $s['longest'] <= self::LATE ) {
			return null;
		}

		return array( 'longest' => $s['longest'], 'none' => $s['last'] < 1 );
	}

	/**
	 * Status's yellow line.
	 *
	 * @param array $late What late() gave.
	 * @return string
	 */
	public static function late_text( $late ) {
		// Norman's T107 and T106 (ux/work/cx-sid-70/TEXTS.md).
		if ( ! empty( $late['none'] ) ) {
			return __( 'Scheduled tasks did not run in the last 24 hours, so the price list is not updated on its own. Set up a server cron job every 15 minutes.', 'cx-sidrena' );
		}
		/* translators: %s: how long, e.g. 75 min or 6 h */
		return sprintf( __( 'Scheduled tasks did not run for %s in a row in the last 24 hours, so the price list may not be updated on time. Set up a server cron job every 15 minutes.', 'cx-sidrena' ), self::duration( (int) $late['longest'] ) );
	}

	/**
	 * The "Scheduled tasks" row of Settings and of wp cx-sidrena check, before its sentence about how cron is started:
	 * the last run and the longest pause, times on the legal clock as every price list time (CX-SID-59). Norman's
	 * T110-T113, the same start in every state. Only the last 24 hours of runs are kept, so after them there is no last
	 * run to name (T113).
	 *
	 * @param int|null $now Unix time (tests); null = now.
	 * @return string
	 */
	public static function summary( $now = null ) {
		$now = null === $now ? time() : (int) $now;
		$s   = self::state( $now );
		if ( ! $s['full'] ) {
			$since = CX_Sidrena_Archive::legal_when( $s['since'], $now );
			return $s['last']
				/* translators: 1: date and time of the last run, 2: date and time recording began */
				? sprintf( __( 'Last run: %1$s. Recording since %2$s; the longest pause shows after 24 hours.', 'cx-sidrena' ), CX_Sidrena_Archive::legal_when( $s['last'], $now ), $since )
				/* translators: %s: date and time recording began */
				: sprintf( __( 'Last run: none yet. Recording since %s.', 'cx-sidrena' ), $since );
		}
		if ( ! $s['last'] ) {
			return __( 'Last run: none in the last 24 hours.', 'cx-sidrena' );
		}

		/* translators: 1: date and time, 2: how long, e.g. 15 min or 6 h */
		return sprintf( __( 'Last run: %1$s. Longest pause in the last 24 hours: %2$s.', 'cx-sidrena' ), CX_Sidrena_Archive::legal_when( $s['last'], $now ), self::duration( $s['longest'] ) );
	}

	/**
	 * A pause in whole minutes under two hours ("75 min"), in whole hours from two ("6 h"), rounded down, so "did not run
	 * for 6 h" is always true (Norman's T108, T109).
	 *
	 * @param int $seconds Seconds.
	 * @return string
	 */
	public static function duration( $seconds ) {
		if ( $seconds < 2 * HOUR_IN_SECONDS ) {
			/* translators: %d: minutes */
			return sprintf( __( '%d min', 'cx-sidrena' ), intdiv( max( 0, $seconds ), MINUTE_IN_SECONDS ) );
		}
		/* translators: %d: hours */
		return sprintf( __( '%d h', 'cx-sidrena' ), intdiv( $seconds, HOUR_IN_SECONDS ) );
	}

	/**
	 * The option as it should be, whatever is stored: the times of the last 24 hours, none in the future (a time ahead
	 * of the clock would stop recording), sorted; since 0 when missing or in the future.
	 *
	 * @param int $now Unix time.
	 * @return array since, times.
	 */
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

	/**
	 * Store, never autoloaded.
	 *
	 * @param array $data since, times.
	 */
	private static function write( $data ) {
		update_option( self::OPTION, array( 'since' => (int) $data['since'], 'times' => array_values( array_map( 'intval', $data['times'] ) ) ), false );
	}
}
