<?php
/**
 * Cron without a cron (CX-SID-223): what WordPress's cron is waiting for is started by whoever is on the shop anyway.
 *
 * Many shops have no working cron: no server cron job, and the request WordPress sends to itself from a page view is
 * refused by the hosting (S14: HTTP 400). Then the build after a change, the morning file, the tick (71) and every other
 * plugin's scheduled job wait for nothing. So:
 *
 * - A visitor's browser, at most once in 15 minutes for the whole shop, asks the shop's front to run cron
 *   (home_url('/?cx_sidrena_ping=1'); ping 1). Its page carries a small script that reads a marker file in uploads (the
 *   time the last cron request started) and the server's Date of that answer, and pings only when the last cron request
 *   is 15 minutes old or more. The page itself stays as it was: no PHP for the decision, the same in a page cache.
 * - Ping 1 runs only the price list's jobs (the build, 00:05, the tick), first, before any other plugin's job, then says
 *   "More" (X-CX-Sidrena-More: 1) when other jobs are due, and the browser asks once more, at wp-cron.php
 *   (site_url('wp-cron.php?cx_sidrena_ping=2'); ping 2): WordPress runs those in its own order, in a request of their own
 *   with the whole memory limit. On PHP-FPM and LiteSpeed wp-cron.php sends its answer before WordPress loads
 *   (wp-cron.php:27-30), so ping 1, which must answer "More", is on the front.
 * - The daily address (home_url('/?cx_sidrena_ping=day')), called once a day by our own server: our jobs only (the
 *   00:05 build when it is due, a queued build, the tick), never another plugin's.
 * - One job of WooCommerce's runs there too, before our build, when it is due: woocommerce_scheduled_sales (Rook 4990,
 *   5001). Below WooCommerce 11.1 it is what writes a scheduled sale into the price the shop charges, while our build reads
 *   the sale's dates, so a build before it says the sale price the shop does not charge yet. It is a WP-Cron event
 *   (WooCommerce 7.x) or an Action Scheduler action (10.x, 11.x; S14's 10.3.8); both forms run, nothing else of either.
 *   The products it saves are in the build that follows in the same request, so they queue none of their own; when no
 *   build of ours follows, the build their change queued runs in that request. Either way the price list is what the
 *   shop charges when the request ends.
 *
 * Every limit is held by the server, not by the script: ping 1 is turned away at our plugin's load when the marker says a
 * cron request started less than 15 minutes ago, or the last ping 1 did; ping 2 only within 60 s of ping 1's "More"; the
 * daily address once in 15 minutes. A ping turned away ends at our plugin's load (before the plugins after ours and
 * before the theme), writes nothing and answers a few bytes.
 *
 * One ping at a time: our own row (LOCK) taken with INSERT IGNORE, or taken over when older than LOCK_STALE (a ping
 * that died). Only while a ping holds it does it touch WordPress's lock doing_cron, the way WordPress keeps it then
 * (set_transient: an options row, or the object cache when there is one), and gives wp-cron.php that value
 * ($doing_wp_cron), so wp-cron.php runs under it. A doing_cron left by a page view's request to itself that never
 * arrived (nobody named in the marker owns it) is taken over after 2 s; one that a running cron request owns is not.
 *
 * Ping 2 that dies (another plugin's job ends the request, often before shutdown can say so) is seen by the next ping 1:
 * a ping 2 that started more than P2_DEAD ago and never said it ended counts as failed. After a failure ping 2 waits
 * an hour, after the second and later ones six hours; a clean ping 2 ends the wait. Ping 1 keeps running our jobs.
 *
 * Neither ping sends or keeps a cookie: the browser asks with credentials 'omit', the cookies of the request are
 * emptied here and no Set-Cookie leaves. The answers are never kept by a page cache (no-store, DONOTCACHEPAGE,
 * LiteSpeed's no-cache).
 *
 * The owner's background build: while the price list is out of date (CHANGE_FIRST) and a build is due, an admin page of
 * a user who manages our plugin asks for a one-off token and fetches the front build of CX-SID-210 (as a visitor, no
 * cookies, the redirect back not followed). One per run of changes (TURN).
 *
 * @package CX_Sidrena
 */

defined( 'ABSPATH' ) || exit;

/**
 * The visitor's ping, the daily address and the owner's background build.
 */
final class CX_Sidrena_Cron_Ping {

	/** The query parameter: 1 (ping 1, front), 2 (ping 2, wp-cron.php), day (the daily address, front). */
	const PARAM = 'cx_sidrena_ping';

	/**
	 * Our state, one row, autoload no, JSON: p1 (the last ping 1's start), more (when ping 1 said "More"), p2_open (a ping
	 * 2 that started and did not say it ended), fails (failed ping 2s in a row), p2_next (no ping 2 before), day (the last
	 * daily call). Written only by the request that holds LOCK.
	 */
	const STATE = 'cx_sidrena_ping_state';

	/** One ping at a time: "<time>:<what>:<random>", autoload no. */
	const LOCK = 'cx_sidrena_ping.lock';

	/** The owner's background build, one per run of changes: the CHANGE_FIRST it was taken for. Autoload no. */
	const TURN = 'cx_sidrena_bg_turn';

	/** A cron request at most once in this, for ping 1 and the daily address. */
	const GAP = 900;

	/** Ping 2 only this long after ping 1's "More". */
	const MORE_TTL = 60;

	/** A ping 2 that started this long ago and did not say it ended died. */
	const P2_DEAD = 600;

	/** The wait after a failed ping 2: the first, then every later one. */
	const BACKOFF = array( HOUR_IN_SECONDS, 6 * HOUR_IN_SECONDS );

	/** Our lock left by a ping that died is taken over after this. */
	const LOCK_STALE = 600;

	/** A doing_cron nobody owns is taken over only when at least this old (a page view's request may still arrive). */
	const UNOWNED_GRACE = 2;

	/** WordPress's own lock timeout (WP_CRON_LOCK_TIMEOUT). */
	const CRON_LOCK = 60;

	/** The price list's jobs, which ping 1 runs first. */
	const OURS = array( CX_Sidrena_Export::GENERATE_HOOK, CX_Sidrena_Export::DAILY_HOOK, CX_Sidrena_Export::TICK_HOOK );

	/** WooCommerce's daily job that applies scheduled sales, run before our build when due (Rook 4990, 5001). */
	const SALES = 'woocommerce_scheduled_sales';

	/** At most this many of its due Action Scheduler actions in one request. */
	const SALES_AS_MAX = 5;

	/**
	 * '1', '2' or 'day' while this request is a ping that runs; '' otherwise.
	 *
	 * @var string
	 */
	private static $mode = '';

	/**
	 * Our LOCK's value while this request holds it.
	 *
	 * @var string
	 */
	private static $mine = '';

	/**
	 * The doing_cron value this request set; '' when none.
	 *
	 * @var string
	 */
	private static $cron = '';

	/**
	 * At the plugin's load (cx-sidrena.php), before the plugins after ours load: the pings, and the marker of every cron
	 * request. Everything else: nothing here but one isset().
	 */
	public static function early() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- a ping carries no data; the server decides alone
		$what = isset( $_GET[ self::PARAM ] ) && is_string( $_GET[ self::PARAM ] ) ? $_GET[ self::PARAM ] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		// phpcs:enable
		$cron = defined( 'DOING_CRON' ) && DOING_CRON;
		if ( $cron ) {
			if ( '2' === $what && self::is_get() ) {
				self::ping2();
				return;
			}
			// A plain cron request (a server cron job, an arrived spawn, wp-cron.php with any other parameter): as on 0.4,
			// in WordPress's order. It only leaves its start in the marker, and who owns doing_cron.
			self::mark_plain();
			return;
		}
		if ( ( '1' === $what || 'day' === $what ) && self::is_front_get() ) {
			self::front( $what );
		}
	}

	/**
	 * Ping 1 or the daily address, on the front.
	 *
	 * @param string $what '1' or 'day'.
	 */
	private static function front( $what ) {
		self::quiet_answer();
		$now   = time();
		$state = self::state();
		if ( '1' === $what ) {
			list( $start ) = self::marker();
			if ( ( $start > 0 && $start > $now - self::GAP ) || (int) $state['p1'] > $now - self::GAP ) {
				self::leave( 'later' );
			}
		} elseif ( (int) $state['day'] > $now - self::GAP ) {
			self::leave( 'later' );
		}
		if ( ! self::take_lock( $what ) ) {
			self::leave( 'busy' );
		}
		// Read again under the lock: a ping that held it a moment ago may have just run.
		$state = self::state();
		if ( '1' === $what ? (int) $state['p1'] > $now - self::GAP : (int) $state['day'] > $now - self::GAP ) {
			self::release_lock();
			self::leave( 'later' );
		}
		if ( ! self::take_cron() ) {
			self::release_lock();
			self::leave( 'busy' );
		}

		if ( '1' === $what ) {
			$state['p1'] = $now;
			// A ping 2 that started long ago and never said it ended died: count it, and wait before the next.
			if ( (int) $state['p2_open'] > 0 && (int) $state['p2_open'] < $now - self::P2_DEAD ) {
				$state['fails']   = (int) $state['fails'] + 1;
				$wait             = 1 === $state['fails'] ? self::BACKOFF[0] : self::BACKOFF[1];
				$state['p2_next'] = $now + $wait;
				$state['p2_open'] = 0;
			}
			self::mark( $now, self::$cron );
		} else {
			$state['day'] = $now;
			list( $start ) = self::marker();
			self::mark( $start, self::$cron );
		}
		self::save_state( $state );

		self::$mode = $what;
		if ( ! defined( 'DOING_CRON' ) ) {
			define( 'DOING_CRON', true ); // the plugins after ours see a cron request; spawn_cron() returns
		}
		// After WooCommerce's init and wp_loaded's own work (a discount plugin sets itself up there), before parse_request,
		// the template and "Coming soon".
		add_action( 'wp_loaded', array( __CLASS__, 'run_front' ), PHP_INT_MAX - 10 );
		// A request that dies before run_front() ends still gives the locks back.
		register_shutdown_function( array( __CLASS__, 'shutdown_front' ) );
	}

	/**
	 * wp_loaded on ping 1 or the daily address: our jobs, then the answer.
	 */
	public static function run_front() {
		ignore_user_abort( true );
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'cron' );
		}
		ob_start();
		$ran = array();
		try {
			if ( 'day' === self::$mode ) {
				$ran = self::run_day();
			} else {
				$ran = self::run_ours();
			}
		} finally {
			while ( ob_get_level() > 0 ) {
				ob_end_clean();
			}
		}

		$more = false;
		if ( '1' === self::$mode ) {
			$state = self::state();
			if ( self::others_due() && time() >= (int) $state['p2_next'] ) {
				$state['more'] = time();
				self::save_state( $state );
				$more = true;
			}
		}
		self::release_cron();
		self::release_lock();
		self::$mode = '';
		if ( $more && ! headers_sent() ) {
			header( 'X-CX-Sidrena-More: 1' );
		}
		self::leave( ( $more ? 'more' : 'ok' ) . ' ' . count( $ran ) );
	}

	/**
	 * At the end of a front ping that did not reach its answer (a fatal error in our job): the locks.
	 */
	public static function shutdown_front() {
		if ( '' === self::$mode ) {
			return;
		}
		self::release_cron();
		self::release_lock();
	}

	/**
	 * Ping 1: the price list's due jobs, as WordPress runs an event (rescheduled if recurring, unscheduled, then run).
	 *
	 * @return string[] The hooks run.
	 */
	private static function run_ours() {
		$build = false;
		foreach ( (array) wp_get_ready_cron_jobs() as $hooks ) {
			$build = $build || isset( $hooks[ CX_Sidrena_Export::GENERATE_HOOK ] ) || isset( $hooks[ CX_Sidrena_Export::DAILY_HOOK ] );
		}
		$queued = wp_next_scheduled( CX_Sidrena_Export::GENERATE_HOOK );
		$ran    = self::run_sales( $build );
		$sales  = array() !== $ran;
		foreach ( (array) wp_get_ready_cron_jobs() as $ts => $hooks ) {
			foreach ( (array) $hooks as $hook => $events ) {
				if ( ! in_array( $hook, self::OURS, true ) ) {
					continue;
				}
				foreach ( (array) $events as $event ) {
					self::run_event( $ts, $hook, $event );
					$ran[] = $hook;
				}
			}
		}
		// No build of ours was due, and WooCommerce's job queued one (its products changed): that build now, so the price
		// list is what the shop charges from this request on, not after the next ping.
		$next = wp_next_scheduled( CX_Sidrena_Export::GENERATE_HOOK );
		if ( $sales && ! $build && $next && $next !== $queued && self::run_queued_build() ) {
			$ran[] = CX_Sidrena_Export::GENERATE_HOOK;
		}

		return $ran;
	}

	/**
	 * The daily address: 00:05 when it is due, a queued build at once, and the tick (a build at once when it finds a
	 * change). Never another plugin's job.
	 *
	 * @return string[] What ran.
	 */
	private static function run_day() {
		// A build follows here when 00:05 is due or a build is queued (run at once below, whenever it is due).
		$build = (bool) wp_next_scheduled( CX_Sidrena_Export::GENERATE_HOOK );
		foreach ( (array) wp_get_ready_cron_jobs() as $hooks ) {
			$build = $build || isset( $hooks[ CX_Sidrena_Export::DAILY_HOOK ] );
		}
		$ran = self::run_sales( $build );
		foreach ( (array) wp_get_ready_cron_jobs() as $ts => $hooks ) {
			if ( isset( $hooks[ CX_Sidrena_Export::DAILY_HOOK ] ) ) {
				foreach ( (array) $hooks[ CX_Sidrena_Export::DAILY_HOOK ] as $event ) {
					self::run_event( $ts, CX_Sidrena_Export::DAILY_HOOK, $event );
					$ran[] = CX_Sidrena_Export::DAILY_HOOK;
				}
			}
		}
		if ( self::run_queued_build() ) {
			$ran[] = CX_Sidrena_Export::GENERATE_HOOK;
		}
		CX_Sidrena_Export::instance()->run_tick();
		$ran[] = CX_Sidrena_Export::TICK_HOOK;
		if ( self::run_queued_build() ) {
			$ran[] = CX_Sidrena_Export::GENERATE_HOOK;
		}

		return $ran;
	}

	/**
	 * A queued build, whenever it is due: run now.
	 *
	 * @return bool Whether one ran.
	 */
	private static function run_queued_build() {
		$ts = wp_next_scheduled( CX_Sidrena_Export::GENERATE_HOOK );
		if ( ! $ts ) {
			return false;
		}
		wp_unschedule_event( $ts, CX_Sidrena_Export::GENERATE_HOOK );
		do_action( CX_Sidrena_Export::GENERATE_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- our own hook

		return true;
	}

	/**
	 * WooCommerce's woocommerce_scheduled_sales, when it is due: a WP-Cron event as wp-cron.php runs it, and its due
	 * Action Scheduler actions (at most SALES_AS_MAX) as Action Scheduler's own queue does: claimed, so its runner does
	 * not take them at the same time, run by its runner (process_action: still pending, run, marked done, the next one of
	 * a recurring action scheduled), the claim released. Nothing else of either.
	 *
	 * @param bool $build_follows Our build runs next in this request: the products the job saves queue no build.
	 * @return string[] The hooks run (one entry per event or action).
	 */
	private static function run_sales( $build_follows ) {
		$ran = array();
		$run = static function () use ( &$ran ) {
			foreach ( (array) wp_get_ready_cron_jobs() as $ts => $hooks ) {
				if ( isset( $hooks[ self::SALES ] ) ) {
					foreach ( (array) $hooks[ self::SALES ] as $event ) {
						self::run_event( $ts, self::SALES, $event );
						$ran[] = self::SALES;
					}
				}
			}
			if ( ! class_exists( 'ActionScheduler' ) || ! method_exists( 'ActionScheduler', 'is_initialized' ) || ! ActionScheduler::is_initialized() ) {
				return;
			}
			$store = ActionScheduler::store();
			try {
				$claim = $store->stake_claim( self::SALES_AS_MAX, null, array( self::SALES ) );
			} catch ( Throwable $e ) {
				return; // the queue's tables cannot be written now: its own runner does it later, as before
			}
			try {
				foreach ( (array) $claim->get_actions() as $id ) {
					ActionScheduler::runner()->process_action( $id, 'CX Sidrena' );
					$ran[] = self::SALES;
				}
			} finally {
				$store->release_claim( $claim );
			}
		};
		if ( $build_follows ) {
			CX_Sidrena_Export::instance()->without_change_queue( $run );
		} else {
			$run();
		}

		return $ran;
	}

	/**
	 * One cron event, as wp-cron.php runs it.
	 *
	 * @param int    $ts    Its time.
	 * @param string $hook  Its hook.
	 * @param array  $event Its entry in the cron array.
	 */
	private static function run_event( $ts, $hook, $event ) {
		$args = isset( $event['args'] ) ? (array) $event['args'] : array();
		if ( ! empty( $event['schedule'] ) ) {
			wp_reschedule_event( $ts, $event['schedule'], $hook, $args );
		}
		wp_unschedule_event( $ts, $hook, $args );
		do_action_ref_array( $hook, $args ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- the event's own hook
	}

	/**
	 * Whether another job than ours is due (ours just ran, so anything left is someone else's or our other jobs).
	 *
	 * @return bool
	 */
	private static function others_due() {
		return (bool) wp_get_ready_cron_jobs();
	}

	/**
	 * Ping 2 at our load in wp-cron.php: only within MORE_TTL of ping 1's "More", outside a back-off, with our lock.
	 * WordPress then runs every due event in its own order, under the doing_cron value set here.
	 */
	private static function ping2() {
		$now   = time();
		$state = self::state();
		if ( (int) $state['more'] < $now - self::MORE_TTL || $now < (int) $state['p2_next'] ) {
			self::stop_cron_request();
		}
		if ( ! self::take_lock( '2' ) ) {
			self::stop_cron_request();
		}
		$state = self::state();
		if ( (int) $state['more'] < $now - self::MORE_TTL || $now < (int) $state['p2_next'] || ! self::take_cron() ) {
			self::release_lock();
			self::stop_cron_request();
		}
		// "More" is spent: one ping 2 for it.
		$state['more']    = 0;
		$state['p2_open'] = $now;
		self::save_state( $state );
		self::mark( $now, self::$cron );
		self::$mode = '2';
		$GLOBALS['doing_wp_cron'] = self::$cron; // wp-cron.php runs under this value and deletes it at its end
		self::strip_cookies();
		register_shutdown_function( array( __CLASS__, 'shutdown_ping2' ) );
	}

	/**
	 * The end of ping 2: a clean end says so (the back-off is over); a fatal error leaves p2_open for the next ping 1.
	 */
	public static function shutdown_ping2() {
		if ( '2' !== self::$mode ) {
			return;
		}
		$err = error_get_last();
		if ( ! ( $err && in_array( $err['type'], array( E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR ), true ) ) ) {
			$state            = self::state();
			$state['p2_open'] = 0;
			$state['fails']   = 0;
			$state['p2_next'] = 0;
			self::save_state( $state );
		}
		self::release_lock();
		self::$mode = '';
	}

	/**
	 * A plain cron request: its start in the marker, and the doing_cron it owns (an arrived spawn names it in its URL;
	 * wp-cron.php called from outside sets it later, recorded by owned_lock()).
	 */
	private static function mark_plain() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput
		$spawned = isset( $_GET['doing_wp_cron'] ) && is_string( $_GET['doing_wp_cron'] ) ? (string) $_GET['doing_wp_cron'] : '';
		list( , $owner ) = self::marker();
		self::mark( time(), '' !== $spawned ? $spawned : $owner );
		add_action( version_compare( $GLOBALS['wp_version'], '6.8', '>=' ) ? 'set_transient' : 'setted_transient', array( __CLASS__, 'owned_lock' ), 10, 2 );
	}

	/**
	 * set_transient in a plain cron request: when it is doing_cron, this request owns it.
	 *
	 * @param string $transient Name.
	 * @param mixed  $value     Value.
	 */
	public static function owned_lock( $transient, $value ) {
		if ( 'doing_cron' === $transient && is_scalar( $value ) ) {
			list( $start ) = self::marker();
			self::mark( $start, (string) $value );
		}
	}

	// ------------------------------------------------------------------ locks

	/**
	 * Our lock: inserted when there is none, taken over when it is older than LOCK_STALE.
	 *
	 * @param string $what For the record.
	 * @return bool
	 */
	private static function take_lock( $what ) {
		global $wpdb;

		self::no_db_cache();
		$mine     = time() . ':' . $what . ':' . self::random(); // pluggable.php (wp_generate_password) is not loaded yet
		$suppress = $wpdb->suppress_errors( true );
		$ins      = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", self::LOCK, $mine ) ); // phpcs:ignore WordPress.DB
		$wpdb->suppress_errors( $suppress );
		if ( 1 === (int) $ins ) {
			self::$mine = $mine;
			return true;
		}
		$held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK ) ); // phpcs:ignore WordPress.DB
		if ( ! is_string( $held ) || (int) $held > time() - self::LOCK_STALE ) {
			return false;
		}
		$took = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $mine, self::LOCK, $held ) ); // phpcs:ignore WordPress.DB
		if ( 1 !== (int) $took ) {
			return false;
		}
		self::$mine = $mine;

		return true;
	}

	/**
	 * Our lock given back (only our own value).
	 */
	private static function release_lock() {
		global $wpdb;

		if ( '' === self::$mine ) {
			return;
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::LOCK, self::$mine ) ); // phpcs:ignore WordPress.DB
		self::$mine = '';
	}

	/**
	 * WordPress's doing_cron, while we hold our lock: free or older than CRON_LOCK: ours; held by nobody named in the
	 * marker and at least UNOWNED_GRACE old: taken over; owned by a running cron request: not.
	 *
	 * @return bool Whether this request now holds it.
	 */
	private static function take_cron() {
		$held = self::doing_cron();
		$now  = microtime( true );
		if ( null !== $held && (float) $held + self::CRON_LOCK > $now ) {
			list( , $owner ) = self::marker();
			if ( $held === $owner ) {
				return false;
			}
			$age = $now - (float) $held;
			if ( $age < self::UNOWNED_GRACE ) {
				// A page view's request to the site itself may still be arriving: it names itself in the marker.
				usleep( (int) ( ( self::UNOWNED_GRACE - max( 0, $age ) ) * 1000000 ) );
				list( , $owner ) = self::marker();
				$held             = self::doing_cron();
				if ( null !== $held && $held === $owner ) {
					return false;
				}
			}
		}
		$value = sprintf( '%.22F', microtime( true ) );
		set_transient( 'doing_cron', $value );
		self::$cron = $value;

		return true;
	}

	/**
	 * doing_cron given back, if it is still ours.
	 */
	private static function release_cron() {
		if ( '' === self::$cron ) {
			return;
		}
		if ( self::doing_cron() === self::$cron ) {
			delete_transient( 'doing_cron' );
		}
		self::$cron = '';
	}

	/**
	 * doing_cron as wp-cron.php reads it (_get_cron_lock()): from the object cache when there is one, else its row.
	 *
	 * @return string|null
	 */
	private static function doing_cron() {
		global $wpdb;

		if ( wp_using_ext_object_cache() ) {
			$value = wp_cache_get( 'doing_cron', 'transient', true );
			return false === $value || null === $value ? null : (string) $value;
		}
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", '_transient_doing_cron' ) ); // phpcs:ignore WordPress.DB

		return is_string( $value ) ? $value : null;
	}

	// ------------------------------------------------------------------ state and marker

	/**
	 * Our state, read from the table (never a cached copy).
	 *
	 * @return array{p1:int, more:int, p2_open:int, fails:int, p2_next:int, day:int}
	 */
	private static function state() {
		global $wpdb;

		self::no_db_cache();
		$raw  = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::STATE ) ); // phpcs:ignore WordPress.DB
		$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
		$out  = array( 'p1' => 0, 'more' => 0, 'p2_open' => 0, 'fails' => 0, 'p2_next' => 0, 'day' => 0 );
		foreach ( array_keys( $out ) as $k ) {
			if ( is_array( $data ) && isset( $data[ $k ] ) && is_numeric( $data[ $k ] ) ) {
				$out[ $k ] = (int) $data[ $k ];
			}
		}

		return $out;
	}

	/**
	 * Our state written (by the holder of our lock only).
	 *
	 * @param array $state The state.
	 */
	private static function save_state( $state ) {
		global $wpdb;

		$value = wp_json_encode( $state );
		$n     = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", $value, self::STATE ) ); // phpcs:ignore WordPress.DB
		if ( 0 === (int) $n && null === $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s", self::STATE ) ) ) { // phpcs:ignore WordPress.DB
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", self::STATE, $value ) ); // phpcs:ignore WordPress.DB
		}
	}

	/**
	 * The marker's path: uploads/cx-sidrena/cron, a file without an extension (a CDN keeps files by their extension; the
	 * approved proposal 4896).
	 *
	 * @return string '' when uploads has no folder.
	 */
	public static function marker_path() {
		// Read at our plugin's load, before our classes are set up: the uploads folder as CX_Sidrena_Feed_Files has it.
		$up = wp_upload_dir( null, false );

		return empty( $up['basedir'] ) || ! empty( $up['error'] ) ? '' : trailingslashit( $up['basedir'] ) . 'cx-sidrena/cron';
	}

	/**
	 * Our queries of this request not from a database query cache (W3TC's dbcache; as CX_Sidrena_Archive::no_db_cache()).
	 */
	private static function no_db_cache() {
		if ( ! defined( 'DONOTCACHEDB' ) ) {
			define( 'DONOTCACHEDB', true );
		}
	}

	/**
	 * @return string 12 random letters and digits (pluggable.php is not loaded at our plugin's load).
	 */
	private static function random() {
		try {
			return bin2hex( random_bytes( 6 ) );
		} catch ( Exception $e ) {
			return (string) mt_rand( 100000, 999999 ) . (string) mt_rand( 100000, 999999 );
		}
	}

	/**
	 * The marker's address for the visitor's script.
	 *
	 * @return string
	 */
	private static function marker_url() {
		$up = wp_upload_dir( null, false );

		return empty( $up['baseurl'] ) ? '' : trailingslashit( $up['baseurl'] ) . 'cx-sidrena/cron';
	}

	/**
	 * The marker: the start of the last cron request, and the doing_cron value a running cron request owns.
	 *
	 * @return array{0:int, 1:string}
	 */
	private static function marker() {
		$path = self::marker_path();
		if ( '' === $path ) {
			return array( 0, '' );
		}
		clearstatcache( true, $path );
		$raw = is_file( $path ) ? (string) file_get_contents( $path ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$p   = explode( ' ', trim( $raw ) . ' ', 2 );

		return array( ctype_digit( $p[0] ) ? (int) $p[0] : 0, trim( (string) $p[1] ) );
	}

	/**
	 * The marker written whole (a reader never sees half of it). A shop whose uploads cannot be written has no marker:
	 * the script then sends nothing (docs).
	 *
	 * @param int    $start The start.
	 * @param string $owner The owner.
	 */
	public static function mark( $start, $owner ) {
		$path = self::marker_path();
		if ( '' === $path ) {
			return;
		}
		$dir = dirname( $path );
		if ( ! is_dir( $dir ) ) {
			if ( ! wp_mkdir_p( $dir ) ) {
				return;
			}
			// As CX_Sidrena_Feed_Files::ensure_dir_index(): our folder never lists its files.
			@file_put_contents( $dir . '/index.php', "<?php\n// Silence.\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		}
		$tmp = $dir . '/.cron.tmp-' . self::random();
		if ( false !== @file_put_contents( $tmp, (int) $start . ' ' . preg_replace( '/[^0-9.]/', '', (string) $owner ) ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			@rename( $tmp, $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		}
	}

	/**
	 * A marker that says "never ran", when there is none (activation, an admin page after an update): the first
	 * visitor then pings.
	 */
	public static function ensure_marker() {
		$path = self::marker_path();
		if ( '' !== $path && ! is_file( $path ) ) {
			self::mark( 1, '' );
		}
	}

	/**
	 * The marker and its folder gone (deactivation, purge, uninstall): a page cached with our script then sends nothing.
	 */
	public static function delete_marker() {
		$path = self::marker_path();
		if ( '' === $path ) {
			return;
		}
		foreach ( array_merge( array( $path ), glob( dirname( $path ) . '/.cron.tmp-*' ) ?: array() ) as $file ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
	}

	// ------------------------------------------------------------------ the answer

	/**
	 * A ping's answer: no cookies in, no cookie out, never kept by a cache, the theme never drawn.
	 */
	private static function quiet_answer() {
		self::strip_cookies();
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		if ( ! headers_sent() ) {
			header( 'Cache-Control: no-cache, must-revalidate, max-age=0, no-store, private' );
			header( 'X-LiteSpeed-Cache-Control: no-cache' );
			header( 'X-Robots-Tag: noindex' );
			header( 'Content-Type: text/plain; charset=utf-8' );
		}
	}

	/**
	 * This request's cookies emptied (the browser keeps its own) and no Set-Cookie sent.
	 */
	private static function strip_cookies() {
		$_COOKIE = array();
		unset( $_SERVER['HTTP_COOKIE'] );
		if ( function_exists( 'header_register_callback' ) ) {
			header_register_callback(
				static function () {
					header_remove( 'Set-Cookie' );
				}
			);
		}
	}

	/**
	 * The answer, and the end of the request.
	 *
	 * @param string $body A few bytes.
	 */
	private static function leave( $body ) {
		if ( ! headers_sent() ) {
			header_remove( 'Set-Cookie' );
			status_header( 200 );
		}
		echo esc_html( $body ); // phpcs:ignore WordPress.Security.EscapeOutput -- plain text, escaped
		exit;
	}

	/**
	 * A cron request that is not ours to run: it ends here (on FPM its answer was already sent by wp-cron.php).
	 */
	private static function stop_cron_request() {
		exit;
	}

	/**
	 * A GET of the front's index.php (not admin, AJAX, REST, XML-RPC, WP-CLI, login).
	 *
	 * @return bool
	 */
	private static function is_front_get() {
		if ( ! self::is_get() || is_admin() || wp_doing_ajax() || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}

		return ! isset( $GLOBALS['pagenow'] ) || 'index.php' === $GLOBALS['pagenow'];
	}

	/**
	 * @return bool
	 */
	private static function is_get() {
		return 'GET' === ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ); // phpcs:ignore WordPress.Security
	}

	// ------------------------------------------------------------------ the pages' scripts

	/**
	 * Hooks of a normal request: the visitor's script on the front's pages, the owner's on admin pages.
	 */
	public static function register() {
		add_action( 'wp_footer', array( __CLASS__, 'visitor_script' ), 99 );
		add_action( 'admin_footer', array( __CLASS__, 'owner_script' ) );
		add_action( 'wp_ajax_cx_sidrena_bg', array( __CLASS__, 'owner_ajax' ) );
		add_action( 'admin_init', array( __CLASS__, 'ensure_marker' ) );
	}

	/**
	 * wp_footer: the visitor's script. The same for every visitor and every time (a page cache keeps it as is): two
	 * addresses and the 15 minutes; no nonce, nothing about the visitor.
	 */
	public static function visitor_script() {
		if ( is_admin() || is_feed() || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
			return;
		}
		$marker = self::marker_url();
		if ( '' === $marker ) {
			return;
		}
		$js = '(function(){var m=' . wp_json_encode( $marker ) . ',p=' . wp_json_encode( home_url( '/?' . self::PARAM . '=1' ) ) . ',q=' . wp_json_encode( site_url( 'wp-cron.php?' . self::PARAM . '=2' ) ) . ',g=' . (int) self::GAP . ',o={cache:"no-store",credentials:"omit",keepalive:true};'
			. 'function ping(){fetch(p,o).then(function(r){if(r.headers.get("X-CX-Sidrena-More"))fetch(q,o).catch(function(){});}).catch(function(){});}'
			. 'function go(){fetch(m+"?"+Date.now(),{cache:"no-store",credentials:"omit"}).then(function(r){if(!r.ok)return;var d=Date.parse(r.headers.get("Date")||"");return r.text().then(function(t){var l=parseInt(t,10);if(d>0&&l>0&&d/1000-l>=g)ping();});}).catch(function(){});}'
			. 'if(document.readyState==="complete")setTimeout(go,300);else addEventListener("load",function(){setTimeout(go,300);});})();';
		if ( function_exists( 'wp_print_inline_script_tag' ) ) {
			wp_print_inline_script_tag( $js, array( 'id' => 'cx-sidrena-cron' ) );
		} else {
			echo '<script id="cx-sidrena-cron">' . $js . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput -- built from wp_json_encode
		}
	}

	/**
	 * admin_footer: while the price list is out of date and a build is queued, the owner's page waits until it is due
	 * and asks for the background build.
	 */
	public static function owner_script() {
		// The queued build first: the cron array is loaded already, so an admin page with nothing queued asks the database
		// nothing (CX-SID-71's C71t-plain: the dashboard reads no row of the run of changes; r223-okd-A).
		$next = wp_next_scheduled( CX_Sidrena_Export::GENERATE_HOOK );
		if ( ! $next || ! CX_Sidrena_Plugin::current_user_can_manage() || ! is_numeric( get_option( CX_Sidrena_Export::CHANGE_FIRST, false ) ) ) {
			return;
		}
		$wait = max( 0, (int) $next - time() );
		$js   = '(function(){var a=' . wp_json_encode( admin_url( 'admin-ajax.php' ) ) . ',n=' . wp_json_encode( wp_create_nonce( 'cx_sidrena_bg' ) ) . ',t=0;'
			. 'function ask(){t++;var f=new FormData();f.append("action","cx_sidrena_bg");f.append("n",n);fetch(a,{method:"POST",body:f,credentials:"same-origin"}).then(function(r){return r.json();}).then(function(j){if(j&&j.url){fetch(j.url,{credentials:"omit",redirect:"manual",cache:"no-store",keepalive:true}).catch(function(){});}else if(j&&j.wait>0&&t<5){setTimeout(ask,j.wait*1000+500);}}).catch(function(){});}'
			. 'setTimeout(ask,' . ( $wait * 1000 + 500 ) . ');})();';
		if ( function_exists( 'wp_print_inline_script_tag' ) ) {
			wp_print_inline_script_tag( $js, array( 'id' => 'cx-sidrena-bg' ) );
		} else {
			echo '<script id="cx-sidrena-bg">' . $js . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput -- built from wp_json_encode
		}
	}

	/**
	 * The owner's page asks: a front build address (210's token), once per run of changes, only when a build is due.
	 */
	public static function owner_ajax() {
		check_ajax_referer( 'cx_sidrena_bg', 'n' );
		if ( ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			wp_send_json( array( 'url' => '' ) );
		}
		$first = get_option( CX_Sidrena_Export::CHANGE_FIRST, false );
		$next  = wp_next_scheduled( CX_Sidrena_Export::GENERATE_HOOK );
		if ( ! is_numeric( $first ) || ! $next ) {
			wp_send_json( array( 'url' => '' ) );
		}
		if ( (int) $next > time() + 1 ) {
			wp_send_json( array( 'url' => '', 'wait' => (int) $next - time() ) );
		}
		if ( ! self::take_turn( (string) (int) $first ) ) {
			wp_send_json( array( 'url' => '' ) );
		}
		wp_send_json( array( 'url' => CX_Sidrena_Export::front_build_url( admin_url( 'index.php' ), 'cx_updated' ) ) );
	}

	/**
	 * One background build per run of changes: the turn row takes this run's CHANGE_FIRST, once.
	 *
	 * @param string $first The run's CHANGE_FIRST.
	 * @return bool
	 */
	private static function take_turn( $first ) {
		global $wpdb;

		self::no_db_cache();
		$suppress = $wpdb->suppress_errors( true );
		$ins      = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", self::TURN, $first ) ); // phpcs:ignore WordPress.DB
		$wpdb->suppress_errors( $suppress );
		if ( 1 === (int) $ins ) {
			return true;
		}
		$old = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::TURN ) ); // phpcs:ignore WordPress.DB
		if ( ! is_string( $old ) || $old === $first ) {
			return false;
		}

		return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $first, self::TURN, $old ) ); // phpcs:ignore WordPress.DB
	}
}
