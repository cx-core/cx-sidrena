<?php
/**
 * Pretty URLs and public HTTP serving for feeds, archive, and HTML cjenik.
 *
 * @package CX_Sidrena
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pretty URLs and public HTTP serving for feeds, archive, and HTML cjenik.
 */
class CX_Sidrena_Feed_Routes {

	/** The cooldown of a visit's build (CX-SID-126, take_row()): one options row, and how long it holds. */
	const COOLDOWN_ROW = 'cx_sidrena_rebuild.cooldown';
	const COOLDOWN     = 900;

	/**
	 * A reader's own build (CX-SID-72, freshen_for_reader()): its turn (one row, "<unix time>" when taken, ":1" added when
	 * its build is over), how long after it the next reader may build, how long a reader waits for a build, how late
	 * 00:05 may be before a reader builds it, and the header of an answer that is not the current price list.
	 */
	const READER_ROW   = 'cx_sidrena_rebuild.reader';
	const READER_GAP   = 60;
	const READER_WAIT  = 20;
	const DAILY_GRACE  = 900;
	const STALE_HEADER = 'X-CX-Sidrena-Stale';

	/**
	 * This request is a GET of the price list's own address whose cookies were dropped at our load (CX-SID-72).
	 *
	 * @var bool
	 */
	private static $stripped = false;

	/**
	 * Singleton.
	 *
	 * @var self|null
	 */
	private static $instance = null;

	/**
	 * At the plugin's load (cx-sidrena.php), before the rest of our plugin and the plugins after it run (CX-SID-72): a GET
	 * of the price list's own address in the current format (the live file of the webshop, a place or services, and the
	 * page /sidrena-cjenik/ with a place's) becomes a visitor's, as the owner's build on the front (CX-SID-210). Its
	 * cookies are emptied for this request only, so nobody is logged in and no plugin prices a customer of its own; the
	 * answer sets no cookie, so the browser keeps its session and cart. The answer of those addresses never depended on
	 * who reads it, so this holds on every such request, not only when its reader builds. Nothing else is touched: the
	 * shop's pages, the archive, the other format's address, admin, AJAX, REST, cron, WP-CLI (Rook 4831).
	 *
	 * Decided from the request alone (no query, no rewrite yet): the path relative to home_url's (a site in a folder),
	 * or the plain permalinks' arguments. A request it does not match is not built in by its reader
	 * (freshen_for_reader()), so a logged-in request never builds (Argus C72-routes).
	 */
	public static function strip_reader_cookies() {
		if ( ! self::is_reader_request() ) {
			return;
		}

		self::$stripped = true;
		$_COOKIE        = array();
		unset( $_SERVER['HTTP_COOKIE'] );
		if ( function_exists( 'header_register_callback' ) ) {
			// Right before the headers go: whatever set a cookie meanwhile (a plugin on init, a session) is not sent.
			header_register_callback(
				static function () {
					header_remove( 'Set-Cookie' );
				}
			);
		}
	}

	/**
	 * Whether this request's cookies were dropped at our load (strip_reader_cookies()).
	 *
	 * @return bool
	 */
	public static function reader_stripped() {
		return self::$stripped;
	}

	/**
	 * A GET of the front, not admin, AJAX, cron, WP-CLI, XML-RPC or REST, for a price list address in the current format.
	 *
	 * @return bool
	 */
	private static function is_reader_request() {
		if ( 'GET' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) ) { // phpcs:ignore WordPress.Security
			return false;
		}
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		if ( isset( $GLOBALS['pagenow'] ) && 'index.php' !== $GLOBALS['pagenow'] ) {
			return false;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput
		if ( isset( $_GET['rest_route'] ) ) {
			return false;
		}
		$format = CX_Sidrena_Settings::instance()->export_format();
		if ( isset( $_GET['sidrena_cijena_xml'] ) ) {
			$ext = isset( $_GET['sidrena_cijena_ext'] ) && is_string( $_GET['sidrena_cijena_ext'] ) ? $_GET['sidrena_cijena_ext'] : $format;
			return $ext === $format;
		}
		if ( isset( $_GET['sidrena_cijena_cjenik'] ) ) {
			return true;
		}
		// phpcs:enable
		$uri  = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : ''; // phpcs:ignore WordPress.Security
		$path = rawurldecode( (string) strtok( str_replace( "\0", '', $uri ), '?' ) );
		$home = untrailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
		if ( '' !== $home ) {
			if ( 0 !== strpos( $path, $home . '/' ) ) {
				return false;
			}
			$path = substr( $path, strlen( $home ) );
		}
		$stem = preg_quote( CX_Sidrena_Export::PUBLIC_STEM, '#' );
		$page = preg_quote( CX_Sidrena_Export::CJENIK_SLUG, '#' );

		return 1 === preg_match( '#^/' . $stem . '(?:-[A-Za-z0-9-]+)?\\.' . $format . '$#', $path )
			|| 1 === preg_match( '#^/' . $page . '(?:/[A-Za-z0-9-]+)?/?$#', $path );
	}

	/**
	 * @return self
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Pretty URLs: /sidrena-cijena.xml|.csv, /arhiva-sidrene-cijene, /sidrena-cjenik
	 */
	public function register_rewrite() {
		add_rewrite_rule( '^' . CX_Sidrena_Export::PUBLIC_STEM . '\\.(xml|csv)$', 'index.php?sidrena_cijena_xml=1&sidrena_cijena_ext=$matches[1]', 'top' );
		// Services (CX-SID-110), before the outlet rule that would read "usluge" as an object code. An outlet whose code
		// really is "usluge" still gets its own file: requested_feed() looks at the outlets first.
		add_rewrite_rule(
			'^' . CX_Sidrena_Export::PUBLIC_STEM . '-usluge(?:-([A-Za-z0-9-]+))?\\.(xml|csv)$',
			'index.php?sidrena_cijena_xml=1&sidrena_cijena_vrsta=usluga&sidrena_cijena_oznaka=$matches[1]&sidrena_cijena_ext=$matches[2]',
			'top'
		);
		add_rewrite_rule(
			'^' . CX_Sidrena_Export::PUBLIC_STEM . '-([A-Za-z0-9-]+)\\.(xml|csv)$',
			'index.php?sidrena_cijena_xml=1&sidrena_cijena_oznaka=$matches[1]&sidrena_cijena_ext=$matches[2]',
			'top'
		);
		add_rewrite_rule( '^' . CX_Sidrena_Export::ARCHIVE_SLUG . '/?$', 'index.php?sidrena_cijena_arhiva=1', 'top' );
		add_rewrite_rule(
			'^' . CX_Sidrena_Export::ARCHIVE_SLUG . '/(.+\\.(xml|csv))$',
			'index.php?sidrena_cijena_arhiva_name=$matches[1]&sidrena_cijena_ext=$matches[2]',
			'top'
		);

		add_rewrite_rule(
			'^' . CX_Sidrena_Export::CJENIK_SLUG . '/([A-Za-z0-9-]+)/?$',
			'index.php?sidrena_cijena_cjenik=1&sidrena_cijena_oznaka=$matches[1]',
			'top'
		);
		add_rewrite_rule( '^' . CX_Sidrena_Export::CJENIK_SLUG . '/?$', 'index.php?sidrena_cijena_cjenik=1', 'top' );
	}

	/**
	 * Rewrite option value including Woo vs standalone mode.
	 *
	 * @return string
	 */
	public static function rewrite_fingerprint() {
		$mode = CX_Sidrena_Plugin::woocommerce_active() ? 'woo' : 'solo';
		$page = CX_Sidrena_Settings::instance()->is_public_cjenik_enabled() ? 'page' : 'nopage';
		return CX_Sidrena_Export::REWRITE_VERSION . '-' . $mode . '-' . $page;
	}

	/**
	 * Flush permalinks once after adding archive routes.
	 */
	public function maybe_flush_rewrites() {
		if ( (string) get_option( CX_Sidrena_Export::REWRITE_OPTION, '' ) === self::rewrite_fingerprint() ) {
			return;
		}

		if ( wp_doing_ajax() || $this->is_api_request() ) {
			return;
		}

		$this->register_rewrite();
		flush_rewrite_rules( false );
		update_option( CX_Sidrena_Export::REWRITE_OPTION, self::rewrite_fingerprint(), false );
	}

	/**
	 * Expose the public XML and archive query vars.
	 *
	 * @param array<int, string> $vars Query vars.
	 * @return array<int, string>
	 */
	public function register_query_var( $vars ) {
		$vars[] = 'sidrena_cijena_xml';
		$vars[] = 'sidrena_cijena_oznaka';
		$vars[] = 'sidrena_cijena_vrsta';
		$vars[] = 'sidrena_cijena_ext';
		$vars[] = 'sidrena_cijena_arhiva';
		$vars[] = 'sidrena_cijena_arhiva_file';
		$vars[] = 'sidrena_cijena_arhiva_name';
		$vars[] = 'sidrena_cijena_cjenik';
		return $vars;
	}

	/**
	 * Public feed hits never build the catalog. A missing file is queued once, and so is a file of an older layout.
	 */
	public function maybe_ensure_public_xml_on_init() {
		if ( $this->is_api_request() ) {
			return;
		}

		$this->schedule_rebuild_if_old_layout();

		if ( is_admin() ) {
			return;
		}

		if ( ! $this->is_public_xml_request() ) {
			return;
		}

		$this->schedule_public_rebuild_if_missing();
	}

	/**
	 * Queue one cron rebuild when the live file for this request is missing.
	 */
	public function schedule_public_rebuild_if_missing() {
		$ext = $this->requested_live_ext();
		if ( $ext !== CX_Sidrena_Feed_Files::instance()->export_format() ) {
			return;
		}

		$oznaka = '';
		if ( CX_Sidrena_Settings::instance()->is_multi_poslovnica() ) {
			$oznaka = $this->served_oznaka( $this->requested_oznaka() );
		}

		if ( file_exists( CX_Sidrena_Feed_Files::instance()->get_public_path( $ext, $oznaka, $this->requested_vrsta() ) ) ) {
			return;
		}

		// A place with nothing to publish has no file and none is coming (CX-SID-74, N4): serve_outlet_feed() says so.
		if ( '' !== $oznaka && $this->outlet_has_nothing( $oznaka ) ) {
			return;
		}

		// A place without services has no services file and none is coming: nothing to build (serve_no_services()).
		if ( $this->has_no_services( $oznaka, $this->requested_vrsta() ) ) {
			return;
		}

		$this->schedule_public_rebuild();
	}

	/**
	 * After an update that changes the columns of the public files (CX-SID-109: the order of the Pravilnik o cjeniku),
	 * the live file would keep the old ones until 00:05. A shop that has published under another layout gets one
	 * background rebuild on the next page view, front or admin. The build stores the new layout, so it happens once;
	 * the archive keeps its files, and a build with the same content adds none (CX_Sidrena_Archive::publish()).
	 * Nothing built yet: the missing file is queued as before (schedule_public_rebuild_if_missing()).
	 */
	public function schedule_rebuild_if_old_layout() {
		$meta = CX_Sidrena_Export::instance()->get_public_meta();
		if ( empty( $meta['generated'] ) ) {
			return;
		}

		if ( isset( $meta['layout'] ) && CX_Sidrena_Export::FEED_LAYOUT === $meta['layout'] ) {
			return;
		}

		$this->schedule_public_rebuild();
	}

	/**
	 * Schedule a single background rebuild. Repeat visits wait out the cooldown.
	 */
	public function schedule_public_rebuild() {
		if ( CX_Sidrena_Settings::instance()->is_b2b_only() ) {
			return; // nothing is published (CX-SID-28)
		}

		// The first price list waits for the first bazna (CX-SID-68): a visit would only queue a build that publishes
		// nothing, every 15 minutes. The ways a bazna gets in queue the build themselves. The same without an OIB or MBO
		// (CX-SID-159): saving it queues the build.
		if ( CX_Sidrena_Export::instance()->awaiting_bazna() || CX_Sidrena_Export::instance()->waiting_for_legal_id() ) {
			return;
		}

		// Within the cooldown: nothing written and no DONOTCACHEDB, so the visit keeps a database query cache (Rook, 2925).
		$held = $this->row_value( self::COOLDOWN_ROW );
		if ( $this->row_holds( $held, self::COOLDOWN ) || CX_Sidrena_Export::instance()->rebuild_running() ) {
			return;
		}

		if ( '' !== $this->take_row( self::COOLDOWN_ROW, $held ) ) {
			CX_Sidrena_Export::instance()->queue_public_xml();
		}
	}

	/**
	 * A row such as the cooldown of a visit's build (CX-SID-126): one options row, autoload no, "<unix time it was
	 * taken>", read and written with $wpdb straight, as the rebuild lock (CX-SID-119). It was a transient; on a shop with W3 Total Cache's
	 * object-cache.php and its object cache off a transient lives one request only (CX-SID-124), so no visit ever saw a
	 * cooldown: each one after a build queued the next, and pulled a failed build's retry (5/15/60 min) to 5 s.
	 *
	 * Read with get_row(), not get_var(): get_var() gives null for an empty value too, and a row holding '' would then
	 * look missing for ever: INSERT IGNORE never takes a row that is there, so no visit would queue a build again.
	 *
	 * The reader's turn (CX-SID-72) is a row of the same kind.
	 *
	 * @param string $row COOLDOWN_ROW or READER_ROW.
	 * @return string|null The row's value, or null when there is none.
	 */
	private function row_value( $row ) {
		global $wpdb;

		$found = $wpdb->get_row( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $row ) ); // phpcs:ignore WordPress.DB

		return is_object( $found ) ? (string) $found->option_value : null;
	}

	/**
	 * Whether a row taken at $held still holds for $seconds. A time ahead of now (the clock was set back) does not hold.
	 *
	 * @param string|null $held    row_value().
	 * @param int         $seconds How long it holds.
	 * @return bool
	 */
	private function row_holds( $held, $seconds ) {
		if ( null === $held ) {
			return false;
		}
		$at = (int) $held;

		return $at <= time() && $at > time() - $seconds;
	}

	/**
	 * Take the cooldown: only the request whose own write changed the row gets it, so of many visits at once one queues
	 * the build. INSERT IGNORE when there was no row, else an UPDATE that only succeeds while the row still holds what
	 * was read. The decision is the write's result, never a read (Argus U1): a SELECT on a public visit may come from a
	 * database query cache (W3 Total Cache, 180 s on S10), but writes are never cached there and each one empties its
	 * options group, so a cached read is only older than the row: the write then misses and this visit queues nothing.
	 *
	 * @param string      $row  COOLDOWN_ROW or READER_ROW.
	 * @param string|null $held The value read (row_value()).
	 * @return string The value written when this request took it, else ''.
	 */
	private function take_row( $row, $held ) {
		global $wpdb;

		$now = (string) time();
		if ( null === $held ) {
			$suppress = $wpdb->suppress_errors( true );
			$took     = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", $row, $now ) ); // phpcs:ignore WordPress.DB
			$wpdb->suppress_errors( $suppress );
		} else {
			$took = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $now, $row, $held ) ); // phpcs:ignore WordPress.DB
		}

		return 1 === (int) $took ? $now : '';
	}

	/**
	 * Before a price list address in the current format answers with its live file or page (CX-SID-72): when the price
	 * list is out of date, its reader gets the new one, built in this request, or the previous one, whole, with
	 * STALE_HEADER. Hrvoje 14.11.: a reader never gets the old price list when it can be helped, and the archive file of
	 * the change is made at once (the build archives what it publishes).
	 *
	 * Out of date: a build was queued since the last one started (CX_Sidrena_Export::CHANGE_FIRST), failed builds wait for
	 * their retry, or 00:05 on the legal clock passed more than DAILY_GRACE ago with no build since (cron does not run).
	 * A build running in another request: the reader waits for it, at most READER_WAIT seconds. Otherwise the reader builds,
	 * only when all hold: its cookies were dropped at our load (a visitor's build, never a logged-in one's; Argus U3),
	 * no failed builds wait for their retry (CX-SID-119), the last whole build took at most READER_WAIT seconds
	 * (CX_Sidrena_Export::TOOK_ROW), and it takes the readers' turn (READER_ROW: one reader in READER_GAP seconds; the
	 * write decides, as the visit's cooldown of CX-SID-126). Readers that lost the turn wait for that build.
	 *
	 * The price list's meta (the archive name of the live file, the time a page shows) is taken as the state read found
	 * it (meta_as_read(), 72 return 1), not as this request loaded it before it looked. The caller reads the file or the
	 * page after this.
	 *
	 * The state is read past a database query cache (DONOTCACHEDB, only on these addresses; Rook, 72 option (a)): one
	 * SELECT of our rows; nothing is written while the price list is current.
	 *
	 * @return bool True when the answer is not the current price list (the header is sent).
	 */
	public function freshen_for_reader() {
		$export = CX_Sidrena_Export::instance();
		if ( CX_Sidrena_Settings::instance()->is_b2b_only() || $export->waiting_for_legal_id() ) {
			return false; // nothing is built there (CX-SID-28, 159): the answer as before
		}

		CX_Sidrena_Archive::no_db_cache();
		$until = microtime( true ) + self::READER_WAIT;
		$built = false;
		while ( true ) {
			$st = $this->reader_state();
			$this->meta_as_read( $st['meta'] ); // before reader_stale(), whose 00:05 case reads the meta's 'generated'
			$running = null !== $st['lock'] && (int) $st['lock'] > time() - CX_Sidrena_Export::REBUILD_STALE;
			$turn    = $this->row_holds( $st['reader'], self::READER_GAP );
			$pending = $turn && ! $this->turn_done( $st['reader'] );
			if ( ! $running && ! $pending ) {
				if ( ! $this->reader_stale( $st ) ) {
					return false;
				}
				if ( $built || $turn || ! $this->reader_may_build( $st ) ) {
					break;
				}
				$mine = $this->take_row( self::READER_ROW, $st['reader'] );
				if ( '' !== $mine ) {
					$this->reader_build();
					$this->finish_turn( $mine );
					$built = true;
					continue;
				}
				// Another reader took the turn between our read and our write: wait for its build.
			}
			if ( microtime( true ) >= $until ) {
				break;
			}
			usleep( 500000 );
		}

		if ( ! headers_sent() ) {
			header( self::STALE_HEADER . ': 1' );
		}

		return true;
	}

	/**
	 * The price list's meta as the state read found it (72, return 1). This request's copy was loaded with WordPress's
	 * options, before the reader looked: a build in another worker that ended since (while the reader waited for it, or
	 * just before its first look, the fix's pair: 3 of 20 readers) left the new files with the old copy, so the answer
	 * named the new file with the address's own name, and a page gave the previous price list's time. When the copy is
	 * not what the database holds, it is dropped (CX_Sidrena_Export::forget_cached_meta()) and read again. The meta is
	 * read in the state's one query, with the lock: no build was between its files and its meta at that instant (a build
	 * writes both while it holds the lock), so the file read right after has the bytes the meta names. A copy that is
	 * current is kept, so a reader of a current price list costs no query more.
	 *
	 * @param string|null $raw The meta's row as the database holds it (null: no row, nothing done).
	 * @return bool The copy was dropped (it was not the database's).
	 */
	private function meta_as_read( $raw ) {
		if ( null === $raw ) {
			return false;
		}
		$export = CX_Sidrena_Export::instance();
		if ( maybe_unserialize( $raw ) === $export->get_public_meta() ) {
			return false;
		}
		$export->forget_cached_meta();

		return true;
	}

	/**
	 * The meta's row read from the database now, past a query cache (live_download_name()).
	 *
	 * @return string|null
	 */
	private function meta_row() {
		global $wpdb;

		CX_Sidrena_Archive::no_db_cache();
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", CX_Sidrena_Export::PUBLIC_OPTION ) ); // phpcs:ignore WordPress.DB

		return null === $raw ? null : (string) $raw;
	}

	/**
	 * Our rows the reader decides on, in one query: the rebuild lock, the run of changes, failed builds, how long the
	 * last build took, the readers' turn, and the price list's meta (meta_as_read()). Each null when there is none.
	 *
	 * @return array{lock:?string, first:?string, fails:?string, took:?string, reader:?string, meta:?string}
	 */
	private function reader_state() {
		global $wpdb;

		$names = array(
			'lock'   => CX_Sidrena_Export::REBUILD_LOCK_ROW,
			'first'  => CX_Sidrena_Export::CHANGE_FIRST,
			'fails'  => CX_Sidrena_Export::RETRY_OPTION,
			'took'   => CX_Sidrena_Export::TOOK_ROW,
			'reader' => self::READER_ROW,
			'meta'   => CX_Sidrena_Export::PUBLIC_OPTION,
		);
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN ( %s, %s, %s, %s, %s, %s )", array_values( $names ) ) ); // phpcs:ignore WordPress.DB
		$by    = array();
		foreach ( (array) $rows as $row ) {
			$by[ (string) $row->option_name ] = (string) $row->option_value;
		}
		$out = array();
		foreach ( $names as $key => $name ) {
			$out[ $key ] = isset( $by[ $name ] ) ? $by[ $name ] : null;
		}

		return $out;
	}

	/**
	 * Whether the live price list may not be the current one (freshen_for_reader()).
	 *
	 * @param array<string, ?string> $st reader_state().
	 * @return bool
	 */
	private function reader_stale( $st ) {
		if ( null !== $st['first'] || (int) $st['fails'] > 0 ) {
			return true;
		}
		if ( 'yes' !== CX_Sidrena_Settings::instance()->get( 'daily_xml' ) ) {
			return false;
		}
		// Today's 00:05 on the legal clock, as Status's red banner (CX-SID-70): the build of the morning has not run.
		$run = ( new DateTimeImmutable( 'now', CX_Sidrena_Archive::legal_timezone() ) )
			->setTime( CX_Sidrena_Export::DAILY_HOUR, CX_Sidrena_Export::DAILY_MINUTE )
			->getTimestamp();
		if ( time() < $run + self::DAILY_GRACE ) {
			return false;
		}
		$meta = CX_Sidrena_Export::instance()->get_public_meta();

		return ( isset( $meta['generated'] ) ? (int) $meta['generated'] : 0 ) < $run;
	}

	/**
	 * Whether this reader may build (freshen_for_reader()), the readers' turn aside.
	 *
	 * @param array<string, ?string> $st reader_state().
	 * @return bool
	 */
	private function reader_may_build( $st ) {
		return self::$stripped && (int) $st['fails'] < 1 && null !== $st['took'] && ctype_digit( $st['took'] ) && (int) $st['took'] <= self::READER_WAIT;
	}

	/**
	 * @param string|null $held The readers' turn row.
	 * @return bool Its build is over ("<time>:1").
	 */
	private function turn_done( $held ) {
		return null !== $held && ':1' === substr( $held, -2 );
	}

	/**
	 * The turn's build is over: only our own value is changed (a reader 60 s later may have taken it again).
	 *
	 * @param string $mine The value take_row() wrote.
	 */
	private function finish_turn( $mine ) {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $mine . ':1', self::READER_ROW, $mine ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * The reader's build: the build cron runs (the lock, the fingerprint, the archive, the page caches), to its end also
	 * when the reader goes away, with the memory an admin build had (as CX-SID-210's front build), and nothing it prints
	 * reaches the answer. A failure leaves the previous files and queues its retry (CX-SID-119).
	 */
	private function reader_build() {
		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions
		}
		wp_raise_memory_limit( 'admin' );
		$level = ob_get_level();
		ob_start();
		try {
			CX_Sidrena_Export::instance()->regenerate_public_xml();
		} catch ( Throwable $e ) {
			unset( $e ); // the build turns its own failures into a WP_Error; anything else leaves the previous files
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
		}
	}

	/**
	 * REST/AJAX/JSON requests. REST_REQUEST is not set yet during init.
	 *
	 * @return bool
	 */
	public function is_api_request() {
		if ( wp_doing_ajax() || wp_doing_cron() ) {
			return true;
		}

		if ( function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request() ) {
			return true;
		}

		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return true;
		}

		if ( function_exists( 'wp_is_json_request' ) && wp_is_json_request() ) {
			return true;
		}

		if ( isset( $_GET['rest_route'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return true;
		}

		$uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		return is_string( $uri ) && false !== strpos( $uri, '/wp-json/' );
	}

	/**
	 * Serve public XML, archive index, or an archived file.
	 */
	public function maybe_serve_public_xml() {
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}

		if ( $this->is_cjenik_request() ) {
			if ( CX_Sidrena_Settings::instance()->is_b2b_only() ) {
				$this->serve_b2b_not_published();
			}
			$this->serve_cjenik_page();
			return;
		}

		$archive = $this->get_requested_archive_file();
		if ( null !== $archive ) {
			$this->serve_archive_file( $archive['name'] );
			return;
		}

		if ( $this->is_archive_request() ) {
			$this->serve_archive_page();
			return;
		}

		if ( ! $this->is_public_xml_request() ) {
			return;
		}

		if ( CX_Sidrena_Settings::instance()->is_b2b_only() ) {
			$this->serve_b2b_not_published();
		}

		$ext    = $this->requested_live_ext();
		$oznaka = $this->served_oznaka( $this->requested_oznaka() );
		$vrsta  = $this->requested_vrsta();
		$multi  = CX_Sidrena_Settings::instance()->is_multi_poslovnica();

		if ( $multi ) {
			$this->redirect_old_format( $ext, $oznaka, $vrsta );
			if ( '' === $oznaka ) {
				$path = CX_Sidrena_Feed_Files::instance()->get_public_path( $ext, '', $vrsta );
				if ( ! file_exists( $path ) ) {
					$this->serve_no_services( '', $vrsta );
					$this->serve_missing_public_feed( $ext );
				}
				$this->freshen_live( $ext );
				$this->serve_live_file( $path, '', $vrsta, $ext );
				return;
			}
			$this->serve_outlet_feed( $oznaka, $ext, $vrsta );
			return;
		}

		if ( '' !== $oznaka ) {
			status_header( 404 );
			CX_Sidrena_Page_Cache::no_cache(); // an answer that there is no file is never kept (CX-SID-141, Rook 4477)
			header( 'Content-Type: text/plain; charset=utf-8' );
			echo esc_html__( 'The outlet price list is not enabled.', 'cx-sidrena' );
			exit;
		}

		$this->redirect_old_format( $ext, '', $vrsta );

		$path = CX_Sidrena_Feed_Files::instance()->get_public_path( $ext, '', $vrsta );

		if ( ! file_exists( $path ) ) {
			$this->serve_no_services( '', $vrsta );
			$this->serve_missing_public_feed( $ext );
		}

		$this->freshen_live( $ext );
		$this->serve_live_file( $path, '', $vrsta, $ext );
	}

	/**
	 * A live file in the current format is about to be served: its reader may freshen it (CX-SID-72). The other format's
	 * address is a redirect (serve_live_file()) and reads no state.
	 *
	 * @param string $ext Requested xml|csv.
	 */
	private function freshen_live( $ext ) {
		if ( CX_Sidrena_Feed_Files::instance()->export_format() === $ext ) {
			$this->freshen_for_reader();
		}
	}

	/**
	 * The scope whose file and page an address gives (CX-SID-113): while one price list is published for all places of
	 * sale (art. 6(4) of NN 132/2026-1584), every place's address gives it, the webshop's file under its own name, so a
	 * sign or a QR code in a shop goes on working. A code no place has stays as it is (its 404).
	 *
	 * @param string $oznaka Requested code, empty for the webshop.
	 * @return string
	 */
	public function served_oznaka( $oznaka ) {
		if ( '' !== $oznaka && CX_Sidrena_Settings::instance()->is_isti_cjenik() && is_array( CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $oznaka ) ) ) {
			return '';
		}

		return $oznaka;
	}

	/**
	 * The meta of a scope's last build: the webshop's (also with outlets) or an outlet's.
	 *
	 * @param string $oznaka Outlet code, empty for the webshop.
	 * @return array<string, mixed>
	 */
	public function scope_meta( $oznaka ) {
		if ( '' !== $oznaka ) {
			return CX_Sidrena_Archive::instance()->get_outlet_meta( $oznaka );
		}
		$meta = CX_Sidrena_Export::instance()->get_public_meta();

		return isset( $meta['webshop'] ) && is_array( $meta['webshop'] ) ? $meta['webshop'] : $meta;
	}

	/**
	 * Archive file name now at an address: the main one (goods, or services in a shop of services) or the services
	 * one. Empty when the last build named none in that format (before CX-SID-110, or a format not built yet), and when
	 * the live file is not that file: something else wrote it since (a move back to MJDD and over again copies MJDD's
	 * files), and the address then serves what is there, as before 110, until our next build.
	 *
	 * @param string $oznaka Outlet code, empty for the webshop.
	 * @param string $vrsta  proizvod (main address) or usluga.
	 * @param string $ext    xml|csv.
	 * @param string $sha    sha256 of the live file's bytes as read for sending (CX-SID-163); '' = read the file now.
	 * @return string
	 */
	public function current_file_name( $oznaka, $vrsta, $ext, $sha = '' ) {
		$meta = $this->scope_meta( $oznaka );
		$name = 'usluga' === $vrsta
			? ( isset( $meta['vrste']['usluga']['filename'] ) ? (string) $meta['vrste']['usluga']['filename'] : '' )
			: ( isset( $meta['vrste'] ) && isset( $meta['filename'] ) ? (string) $meta['filename'] : '' );
		$arch = CX_Sidrena_Archive::instance();
		$name = $arch->sanitize_archive_name( $name );
		if ( '' === $name || strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) ) !== $ext ) {
			return '';
		}

		$file = trailingslashit( $arch->get_archive_dir() ) . $name;
		if ( '' !== $sha ) {
			return is_file( $file ) && hash_file( 'sha256', $file ) === $sha ? $name : '';
		}
		$live = CX_Sidrena_Feed_Files::instance()->get_public_path( $ext, $oznaka, $vrsta );
		if ( ! is_file( $file ) || ! is_file( $live ) || filesize( $file ) !== filesize( $live ) || hash_file( 'sha256', $file ) !== hash_file( 'sha256', $live ) ) {
			return '';
		}

		return $name;
	}

	/**
	 * A stable address answers with its live file itself, 200 (CX-SID-163; NN 132/2026-1584 art. 6(2): the changed
	 * price list is published at the same URL), not a 302 to the archive file as since CX-SID-110. The file is read once
	 * and named from those bytes, so a build that replaces it meanwhile (copy_atomic renames) can never pair one file's
	 * content with another's name. Not cached anywhere: the same address has a new file after each change.
	 *
	 * @param string                    $path   Live file.
	 * @param string                    $oznaka Outlet code, empty for the webshop.
	 * @param string                    $vrsta  proizvod (main address) or usluga.
	 * @param string                    $ext    xml|csv.
	 * @param array<string, mixed>|null $outlet The outlet, for an outlet's address.
	 */
	public function serve_live_file( $path, $oznaka, $vrsta, $ext, $outlet = null ) {
		if ( CX_Sidrena_Feed_Files::instance()->export_format() !== $ext ) {
			// The old format's address before the first build in the new one (redirect_old_format() returned): its file
			// is still the price list, and the address stays the 302 to its archive file it was (Rook, CX-SID-163 L5).
			// Here, not in redirect_old_format(), so it comes after the 404 of an unknown place and of a missing file,
			// as before 163.
			$this->redirect_to_file( $oznaka, $vrsta, $ext );
		}

		$body = @file_get_contents( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $body ) {
			$this->serve_missing_public_feed( $ext ); // gone since file_exists(): as if it had not been there
		}

		$name = $this->live_download_name( $oznaka, $vrsta, $ext, hash( 'sha256', $body ), $outlet );
		CX_Sidrena_Feed_Files::instance()->send_live_body( $body, $name, $ext );
	}

	/**
	 * The name a stable address gives its file (Content-Disposition; art. 6(3)): the archive file with the same bytes
	 * (current_file_name()). Otherwise, as before 163, the last build's name of that file (services: the services file's,
	 * never the goods file's), but only when no archive file of that name holds other bytes: a live file someone else
	 * wrote (a move back to MJDD and over again) is never passed off as one of ours (Argus L6). Then the address's own
	 * name, which claims nothing. Before those, when the bytes are not the file the meta names, the meta is read once
	 * more from the database (CX-SID-72 return 1: a build in another worker that ended since).
	 *
	 * @param string                    $oznaka Outlet code, empty for the webshop.
	 * @param string                    $vrsta  proizvod (main address) or usluga.
	 * @param string                    $ext    xml|csv.
	 * @param string                    $sha    sha256 of the bytes being sent.
	 * @param array<string, mixed>|null $outlet The outlet, for an outlet's address.
	 * @return string
	 */
	public function live_download_name( $oznaka, $vrsta, $ext, $sha, $outlet = null ) {
		$name = $this->current_file_name( $oznaka, $vrsta, $ext, $sha );
		if ( '' !== $name ) {
			return $name;
		}
		// The bytes are not the file this request's meta names (72 return 1; Argus, Addendum 5; Rook): a build in another
		// worker may have ended after the reader's state read and before its file read, so the meta it took is the
		// previous one. Read once more from the database, only here: a current read costs nothing more.
		if ( $this->meta_as_read( $this->meta_row() ) ) {
			$name = $this->current_file_name( $oznaka, $vrsta, $ext, $sha );
			if ( '' !== $name ) {
				return $name;
			}
		}

		$arch = CX_Sidrena_Archive::instance();
		if ( 'usluga' === $vrsta ) {
			$meta = $this->scope_meta( $oznaka );
			$name = isset( $meta['vrste']['usluga']['filename'] ) ? $arch->sanitize_archive_name( (string) $meta['vrste']['usluga']['filename'] ) : '';
		} elseif ( is_array( $outlet ) ) {
			$name = $this->outlet_download_name( $outlet, $ext );
		} else {
			$name = $arch->published_filename( $ext );
		}

		$file = '' !== $name ? trailingslashit( $arch->get_archive_dir() ) . $name : '';
		if ( '' === $name || file_exists( $file ) ) {
			// Here an archive file of that name is never these bytes: current_file_name() would have named it.
			$name = CX_Sidrena_Export::PUBLIC_STEM . ( 'usluga' === $vrsta ? '-usluge' : '' ) . ( '' !== $oznaka ? '-' . $oznaka : '' ) . '.' . $ext;
		}

		return $name;
	}

	/**
	 * The old format's address (redirect_old_format()) answers 302 to the current file with its legal name (CX-SID-110,
	 * art. 6(3)), one hop; so does it while its own file is still the price list, before the first build in the new
	 * format (serve_live_file()). The stable address itself serves its file since CX-SID-163. No cache: a
	 * kept 302 would lead to yesterday's price list. The name has spaces and may have letters with diacritics, so it is
	 * encoded. Nothing to point at: back to the caller.
	 *
	 * @param string $oznaka Outlet code, empty for the webshop.
	 * @param string $vrsta  proizvod (main address) or usluga.
	 * @param string $ext    xml|csv.
	 */
	public function redirect_to_file( $oznaka, $vrsta, $ext ) {
		$name = $this->current_file_name( $oznaka, $vrsta, $ext );
		if ( '' === $name ) {
			return;
		}

		$arch = CX_Sidrena_Archive::instance();
		$to   = $arch->archive_name_allows_pretty_path( $name ) && '' !== (string) get_option( 'permalink_structure' )
			? home_url( '/' . CX_Sidrena_Export::ARCHIVE_SLUG . '/' . rawurlencode( $name ) )
			: home_url( '/' ) . '?sidrena_cijena_arhiva_name=' . rawurlencode( $name );
		nocache_headers();
		wp_safe_redirect( $to, 302, 'CX Sidrena' );
		exit;
	}

	/**
	 * A format change, at the price list's address. The format the shop no longer publishes: 302 to the current one,
	 * once that file exists; its own file is gone after the first build in the new format (remove_other_format_live),
	 * and the address a bot or an inspector kept leads to the current price list. Until that build, the old file is
	 * still the price list: the old address serves it and the new one redirects to it, so neither answers 503 in
	 * between (Argus I2, CX-SID-27; the Settings save queues that build, CX_Sidrena_Admin_Save).
	 *
	 * @param string $ext    Requested xml|csv.
	 * @param string $oznaka Requested outlet code, empty for the webshop.
	 */
	public function redirect_old_format( $ext, $oznaka, $vrsta = 'proizvod' ) {
		$ff      = CX_Sidrena_Feed_Files::instance();
		$current = $ff->export_format();
		$other   = 'csv' === $current ? 'xml' : 'csv';
		if ( $ext !== $current ) {
			if ( file_exists( $ff->get_public_path( $current, $oznaka, $vrsta ) ) ) {
				$this->redirect_to_file( $oznaka, $vrsta, $current ); // one hop, straight to the file (CX-SID-110)
				wp_safe_redirect( $ff->get_public_url( $current, $oznaka, $vrsta ), 302, 'CX Sidrena' );
				exit;
			}
			return; // the new format is not built yet: this file is still the price list
		}

		if ( ! file_exists( $ff->get_public_path( $current, $oznaka, $vrsta ) ) && file_exists( $ff->get_public_path( $other, $oznaka, $vrsta ) ) ) {
			$this->schedule_public_rebuild();
			$this->redirect_to_file( $oznaka, $vrsta, $other );
			wp_safe_redirect( $ff->get_public_url( $other, $oznaka, $vrsta ), 302, 'CX Sidrena' );
			exit;
		}
	}

	/**
	 * 404 for the live price list and the HTML page of a shop that sells only to businesses (CX-SID-28): there is no
	 * price list and none is coming, so not 503 with Retry-After. The archive's addresses keep answering (CX-SID-27).
	 */
	public function serve_b2b_not_published() {
		status_header( 404 );
		nocache_headers();
		CX_Sidrena_Page_Cache::no_cache(); // our price list page's answer too, and no file is coming (CX-SID-141)
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo esc_html__( 'This shop sells only to businesses and publishes no price list.', 'cx-sidrena' );
		exit;
	}

	/**
	 * Whether a request for the services file of a place is for a file that does not exist and is not coming: the
	 * place's last build was under 110 (its meta lists its kinds) and had no services.
	 *
	 * @param string $oznaka Outlet code, empty for the webshop.
	 * @param string $vrsta  The requested kind.
	 * @return bool
	 */
	public function has_no_services( $oznaka, $vrsta ) {
		if ( 'usluga' !== $vrsta ) {
			return false;
		}
		$meta = $this->scope_meta( $oznaka );

		return isset( $meta['vrste'] ) && is_array( $meta['vrste'] ) && ! isset( $meta['vrste']['usluga'] );
	}

	/**
	 * 404 at the services address of a place whose last build (since CX-SID-110) had no services: there is no such file
	 * and none is coming until the place gets one, so not 503 with Retry-After, and no build is queued (Argus, as the B2B
	 * answer). Before the place's first build under 110 it is not known yet: the caller goes on to the 503.
	 *
	 * @param string $oznaka Outlet code, empty for the webshop.
	 * @param string $vrsta  The requested kind; only usluga is answered here.
	 */
	public function serve_no_services( $oznaka, $vrsta ) {
		if ( ! $this->has_no_services( $oznaka, $vrsta ) ) {
			return;
		}

		status_header( 404 );
		nocache_headers();
		CX_Sidrena_Page_Cache::no_cache(); // an answer that there is no file is never kept (CX-SID-141, Rook 4477)
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo esc_html__( 'There are no services in this price list.', 'cx-sidrena' );
		exit;
	}

	/**
	 * 503 a missing live feed. Rebuild is queued, never run inside this request. 404 while the first price list waits
	 * for the first bazna, or for the OIB or MBO (CX-SID-159).
	 *
	 * @param string $ext xml|csv.
	 */
	public function serve_missing_public_feed( $ext ) {
		// Never kept by a page cache: the file comes with the first bazna or the next build (CX-SID-141, Rook 4477).
		CX_Sidrena_Page_Cache::no_cache();
		// Before the first bazna there is no price list, and none comes in two minutes: 404, not 503 (CX-SID-68). Nor
		// without an OIB or MBO (CX-SID-159).
		if ( CX_Sidrena_Export::instance()->awaiting_bazna() || CX_Sidrena_Export::instance()->waiting_for_legal_id() ) {
			status_header( 404 );
			nocache_headers();
			header( 'Content-Type: text/plain; charset=utf-8' );
			echo esc_html( CX_Sidrena_Export::not_published_message() );
			exit;
		}

		if ( $ext === CX_Sidrena_Feed_Files::instance()->export_format() ) {
			$this->schedule_public_rebuild();
		}

		status_header( 503 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Retry-After: 120' );
		echo esc_html__( 'The public price list has not been generated yet.', 'cx-sidrena' );
		exit;
	}

	/**
	 * Whether the current request is the public XML feed.
	 *
	 * @return bool
	 */
	public function is_public_xml_request() {
		if ( isset( $_GET['sidrena_cijena_xml'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return true;
		}

		if ( function_exists( 'get_query_var' ) && get_query_var( 'sidrena_cijena_xml' ) ) {
			return true;
		}

		$path = $this->get_request_path();

		return (bool) preg_match( '#^/' . preg_quote( CX_Sidrena_Export::PUBLIC_STEM, '#' ) . '(?:-[A-Za-z0-9-]+)?\\.(xml|csv)$#', $path );
	}

	/**
	 * Extension for the live feed request.
	 *
	 * @return string
	 */
	public function requested_live_ext() {
		$from_query = $this->ext_from_request();
		if ( '' !== $from_query ) {
			return $from_query;
		}

		$path = $this->get_request_path();
		if ( preg_match( '#^/' . preg_quote( CX_Sidrena_Export::PUBLIC_STEM, '#' ) . '(?:-[A-Za-z0-9-]+)?\\.(xml|csv)$#', $path, $match ) ) {
			return $match[1];
		}

		return CX_Sidrena_Feed_Files::instance()->export_format();
	}

	/**
	 * Object code from /sidrena-cijena-{oznaka}.xml or the query argument.
	 *
	 * @return string
	 */
	public function requested_oznaka() {
		return $this->requested_feed()['oznaka'];
	}

	/**
	 * proizvod (the main address) or usluga (sidrena-cijena-usluge[-oznaka]), CX-SID-110.
	 *
	 * @return string
	 */
	public function requested_vrsta() {
		return $this->requested_feed()['vrsta'];
	}

	/**
	 * Which file the request is for. /sidrena-cijena-usluge[-X].xml is services (of the webshop, or of outlet X),
	 * unless outlets are on and one has the code "usluge[-X]": a shop that had that address keeps it (Argus 4).
	 *
	 * @return array{oznaka:string,vrsta:string}
	 */
	public function requested_feed() {
		$settings = CX_Sidrena_Settings::instance();
		$path     = $this->get_request_path();
		$stem     = preg_quote( CX_Sidrena_Export::PUBLIC_STEM, '#' );
		if ( preg_match( '#^/' . $stem . '-usluge(?:-([A-Za-z0-9-]+))?\\.(xml|csv)$#', $path, $match ) ) {
			$suffix = isset( $match[1] ) ? (string) $match[1] : '';
			$outlet = 'usluge' . ( '' !== $suffix ? '-' . $suffix : '' );
			if ( $settings->is_multi_poslovnica() && is_array( CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $outlet ) ) ) {
				return array( 'oznaka' => $settings->normalize_oznaka( $outlet ), 'vrsta' => 'proizvod' );
			}
			return array( 'oznaka' => $settings->normalize_oznaka( $suffix ), 'vrsta' => 'usluga' );
		}
		if ( preg_match( '#^/' . $stem . '-([A-Za-z0-9-]+)\\.(xml|csv)$#', $path, $match ) ) {
			return array( 'oznaka' => $settings->normalize_oznaka( $match[1] ), 'vrsta' => 'proizvod' );
		}

		$raw   = '';
		$vrsta = '';
		if ( isset( $_GET['sidrena_cijena_oznaka'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$raw = wp_unslash( $_GET['sidrena_cijena_oznaka'] );
		} elseif ( function_exists( 'get_query_var' ) ) {
			$raw = get_query_var( 'sidrena_cijena_oznaka' );
		}
		if ( isset( $_GET['sidrena_cijena_vrsta'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$vrsta = sanitize_key( wp_unslash( $_GET['sidrena_cijena_vrsta'] ) );
		} elseif ( function_exists( 'get_query_var' ) ) {
			$vrsta = sanitize_key( (string) get_query_var( 'sidrena_cijena_vrsta' ) );
		}

		return array(
			'oznaka' => $settings->normalize_oznaka( is_string( $raw ) ? $raw : '' ),
			'vrsta'  => 'usluga' === $vrsta ? 'usluga' : 'proizvod',
		);
	}

	/**
	 * Plain-text list when the single-shop URL is opened in multi-outlet mode.
	 */
	public function serve_poslovnice_directory() {
		status_header( 404 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo esc_html__( 'The price list is published per outlet.', 'cx-sidrena' ) . "\n";
		foreach ( CX_Sidrena_Poslovnice::instance()->with_products() as $outlet ) {
			$name = '' !== $outlet['naziv'] ? $outlet['naziv'] : $outlet['oznaka'];
			echo esc_html( $name . ' ' . CX_Sidrena_Feed_Files::instance()->get_public_url( '', $outlet['oznaka'] ) ) . "\n";
		}
		exit;
	}

	/**
	 * Stream one outlet's live feed.
	 *
	 * @param string $oznaka Object code.
	 * @param string $ext    xml|csv.
	 */
	public function serve_outlet_feed( $oznaka, $ext, $vrsta = 'proizvod' ) {
		$outlet = CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $oznaka );
		if ( ! is_array( $outlet ) ) {
			status_header( 404 );
			CX_Sidrena_Page_Cache::no_cache(); // an answer that there is no file is never kept (CX-SID-141, Rook 4477)
			header( 'Content-Type: text/plain; charset=utf-8' );
			echo esc_html__( 'The outlet has no published price list.', 'cx-sidrena' );
			exit;
		}

		$path = CX_Sidrena_Feed_Files::instance()->get_public_path( $ext, $oznaka, $vrsta );
		if ( ! file_exists( $path ) ) {
			$this->serve_outlet_nothing( $outlet );
			$this->serve_no_services( $oznaka, $vrsta );
			$this->serve_missing_public_feed( $ext );
		}

		$this->freshen_live( $ext );
		$this->serve_live_file( $path, $oznaka, $vrsta, $ext, $outlet );
	}

	/**
	 * Whether a place exists but has nothing to publish: no products and no rows of its own (CX-SID-74, N4).
	 *
	 * @param string $oznaka Code.
	 * @return bool
	 */
	public function outlet_has_nothing( $oznaka ) {
		$places = CX_Sidrena_Poslovnice::instance();
		$outlet = $places->get_by_oznaka( $oznaka );

		return is_array( $outlet ) && ! $places->has_rows( $outlet );
	}

	/**
	 * A place with nothing to publish: 404 with the reason, not cached, and no build queued. Before CX-SID-74 the
	 * address answered 503 "not generated yet" for ever and every visit queued a build (N4).
	 *
	 * @param array<string, mixed> $outlet Place.
	 */
	public function serve_outlet_nothing( $outlet ) {
		if ( CX_Sidrena_Poslovnice::instance()->has_rows( $outlet ) ) {
			return;
		}

		status_header( 404 );
		nocache_headers();
		CX_Sidrena_Page_Cache::no_cache(); // an answer that there is no file is never kept (CX-SID-141, Rook 4477)
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo esc_html__( 'This place of sale has no products in its price list yet.', 'cx-sidrena' );
		exit;
	}

	/**
	 * Download name for an outlet feed: last archive name, or the next legal name.
	 *
	 * @param array<string, mixed> $outlet Outlet.
	 * @param string               $ext    xml|csv.
	 * @return string
	 */
	public function outlet_download_name( $outlet, $ext ) {
		$meta = CX_Sidrena_Archive::instance()->get_outlet_meta( $outlet['oznaka'] );
		if ( ! empty( $meta['filename'] ) && is_string( $meta['filename'] ) ) {
			$name = CX_Sidrena_Archive::instance()->sanitize_archive_name( $meta['filename'] );
			if ( '' !== $name ) {
				return $name;
			}
		}

		$stamp = ! empty( $meta['generated'] ) ? (int) $meta['generated'] : 0;
		return CX_Sidrena_Archive::instance()->legal_filename( $ext, $stamp, 0, $outlet );
	}

	/**
	 * xml|csv from query string or rewrite var.
	 *
	 * @return string
	 */
	public function ext_from_request() {
		if ( isset( $_GET['sidrena_cijena_ext'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$raw = sanitize_key( wp_unslash( $_GET['sidrena_cijena_ext'] ) );
			if ( in_array( $raw, array( 'xml', 'csv' ), true ) ) {
				return $raw;
			}
		}

		if ( function_exists( 'get_query_var' ) ) {
			$raw = sanitize_key( (string) get_query_var( 'sidrena_cijena_ext' ) );
			if ( in_array( $raw, array( 'xml', 'csv' ), true ) ) {
				return $raw;
			}
		}

		return '';
	}

	/**
	 * Whether the current request is the archive HTML index.
	 *
	 * @return bool
	 */
	public function is_archive_request() {
		if ( isset( $_GET['sidrena_cijena_arhiva'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return true;
		}

		if ( function_exists( 'get_query_var' ) && get_query_var( 'sidrena_cijena_arhiva' ) ) {
			return true;
		}

		return '/' . CX_Sidrena_Export::ARCHIVE_SLUG === $this->get_request_path();
	}

	/**
	 * Whether the current request is the standalone HTML pricelist.
	 *
	 * @return bool
	 */
	public function is_cjenik_request() {
		if ( isset( $_GET['sidrena_cijena_cjenik'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return true;
		}

		if ( function_exists( 'get_query_var' ) && get_query_var( 'sidrena_cijena_cjenik' ) ) {
			return true;
		}

		$path = $this->get_request_path();
		$slug = '/' . CX_Sidrena_Export::CJENIK_SLUG;
		if ( $path === $slug ) {
			return true;
		}

		return (bool) preg_match( '#^' . preg_quote( $slug, '#' ) . '/[A-Za-z0-9-]+$#', $path );
	}

	/**
	 * Requested archive file basename.
	 *
	 * @return array{name:string}|null
	 */
	public function get_requested_archive_file() {
		$name = '';
		$path = $this->get_raw_request_path();
		if ( preg_match( '#^/' . preg_quote( CX_Sidrena_Export::ARCHIVE_SLUG, '#' ) . '/(.+\\.(xml|csv))$#', $path, $match ) ) {
			$name = CX_Sidrena_Archive::instance()->sanitize_archive_name( $match[1] );
		}

		if ( '' === $name && isset( $_GET['sidrena_cijena_arhiva_name'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$name = CX_Sidrena_Archive::instance()->sanitize_archive_name( wp_unslash( $_GET['sidrena_cijena_arhiva_name'] ) );
		} elseif ( '' === $name && function_exists( 'get_query_var' ) ) {
			$name = CX_Sidrena_Archive::instance()->sanitize_archive_name( (string) get_query_var( 'sidrena_cijena_arhiva_name' ) );
		}

		if ( '' === $name ) {
			$date = '';
			if ( isset( $_GET['sidrena_cijena_arhiva_file'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$date = CX_Sidrena_Archive::instance()->sanitize_archive_date( sanitize_text_field( wp_unslash( $_GET['sidrena_cijena_arhiva_file'] ) ) );
			} elseif ( function_exists( 'get_query_var' ) ) {
				$date = CX_Sidrena_Archive::instance()->sanitize_archive_date( (string) get_query_var( 'sidrena_cijena_arhiva_file' ) );
			}

			$ext = $this->ext_from_request();
			if ( '' !== $date ) {
				$name = CX_Sidrena_Archive::instance()->sanitize_archive_name( CX_Sidrena_Export::PUBLIC_STEM . '_' . $date . '.' . ( '' !== $ext ? $ext : 'xml' ) );
			}
		}

		if ( '' === $name ) {
			return null;
		}

		return array(
			'name' => $name,
		);
	}

	/**
	 * Request path relative to the site home, without a trailing slash.
	 *
	 * @return string
	 */
	public function get_raw_request_path() {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		if ( ! is_string( $uri ) ) {
			return '/';
		}

		$uri  = str_replace( "\0", '', $uri );
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$path = rawurldecode( $path );
		$path = untrailingslashit( $path );
		$home = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$home = untrailingslashit( $home );

		if ( '' !== $home && 0 === strpos( $path, $home ) ) {
			$path = substr( $path, strlen( $home ) );
		}

		return '' === $path ? '/' : $path;
	}

	/**
	 * Request path without the query string, relative to the site.
	 *
	 * @return string
	 */
	public function get_request_path() {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$path = untrailingslashit( $path );
		$home = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$home = untrailingslashit( $home );

		if ( '' !== $home && 0 === strpos( $path, $home ) ) {
			$path = substr( $path, strlen( $home ) );
		}

		return '' === $path ? '/' : $path;
	}

	/**
	 * Stream one archived feed file.
	 *
	 * @param string $name Basename.
	 */
	public function serve_archive_file( $name ) {
		$name = CX_Sidrena_Archive::instance()->sanitize_archive_name( $name );
		$path = '' !== $name ? trailingslashit( CX_Sidrena_Archive::instance()->get_archive_dir() ) . $name : '';
		$ext  = '' !== $name ? strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) ) : 'xml';

		// No longer public (replaced more than 15 days ago, CX-SID-158), also before the move has put it away (CX-SID-27).
		if ( '' === $name || ! file_exists( $path ) || ! CX_Sidrena_Archive::instance()->is_public( $name ) ) {
			status_header( 404 );
			CX_Sidrena_Page_Cache::no_cache(); // an answer that there is no file is never kept (CX-SID-141, Rook 4477)
			header( 'Content-Type: text/plain; charset=utf-8' );
			echo esc_html__( 'Archive price list not found.', 'cx-sidrena' );
			exit;
		}

		CX_Sidrena_Feed_Files::instance()->send_public_file( $path, $name, $ext );
	}

	/**
	 * Simple public HTML listing of archived XML files.
	 */
	public function serve_archive_page() {
		$files = CX_Sidrena_Archive::instance()->public_files();
		$shop  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$title = __( 'Sidrena cijena archive', 'cx-sidrena' );

		if ( function_exists( 'nocache_headers' ) ) {
			nocache_headers();
		}
		CX_Sidrena_Page_Cache::no_cache(); // our page: never kept by a page cache (CX-SID-141)

		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex, follow' );

		echo '<!DOCTYPE html><html lang="hr"><head><meta charset="utf-8" />';
		echo '<meta name="viewport" content="width=device-width, initial-scale=1" />';
		echo '<title>' . esc_html( $title ) . '</title>';
		wp_register_style(
			'mjdd-sidrena-cijena-archive',
			CX_SIDRENA_URL . 'assets/css/archive.css',
			array(),
			CX_SIDRENA_VERSION
		);
		wp_print_styles( 'mjdd-sidrena-cijena-archive' );
		echo '</head><body><main>';
		// Back to the price list the Archive button came from, at the top (CX-SID-86, B). A shop that sells only to
		// businesses has no price list (its address answers 404), so no link there: only the bottom one to the shop.
		if ( ! CX_Sidrena_Settings::instance()->is_b2b_only() ) {
			echo '<p class="archive-kicker"><a href="' . esc_url( CX_Sidrena_Feed_Files::instance()->get_cjenik_url() ) . '"><span aria-hidden="true">&larr; </span>' . esc_html__( 'Price list', 'cx-sidrena' ) . '</a></p>';
		}
		echo '<h1>' . esc_html( $title ) . '</h1>';
		echo '<p>' . esc_html( $shop ) . ' - ' . esc_html(
			CX_Sidrena_Settings::instance()->is_multi_poslovnica() && ! CX_Sidrena_Settings::instance()->is_isti_cjenik()
				? __( 'Current price lists, and those a newer one replaced in the last 15 days. A new file is made at each price change and every morning, for each outlet separately.', 'cx-sidrena' )
				: __( 'Current price lists, and those a newer one replaced in the last 15 days. A new file is made at each price change and every morning.', 'cx-sidrena' )
		) . '</p>';

		if ( empty( $files ) && ( CX_Sidrena_Export::instance()->awaiting_bazna() || CX_Sidrena_Export::instance()->waiting_for_legal_id() ) ) {
			// Before the first bazna neither the morning nor a price change makes a file (CX-SID-68; proposal 2837 quoted
			// this text wrongly, fixed by Rook's (a)): no promise, the page's sentence instead. The same without an OIB
			// or MBO (CX-SID-159).
			echo '<p class="empty">' . esc_html( __( 'The archive is empty.', 'cx-sidrena' ) . ' ' . CX_Sidrena_Export::not_published_message() ) . '</p>';
		} elseif ( empty( $files ) ) {
			echo '<p class="empty">' . esc_html__( 'The archive is still empty. The first price list will appear here the next morning or at the first price change.', 'cx-sidrena' ) . '</p>';
		} elseif ( CX_Sidrena_Settings::instance()->is_multi_poslovnica() || $this->has_services_files( $files ) ) {
			// One shop with goods and services: their files under their own headings, as each outlet's (CX-SID-110).
			$this->render_archive_groups( $files );
		} else {
			echo '<ol>';
			$this->render_archive_file_items( $files );
			echo '</ol>';
		}

		echo '<p class="back"><a href="' . esc_url( home_url( '/' ) ) . '">';
		echo esc_html(
			sprintf(
				/* translators: %s: site title */
				__( 'Back to %s', 'cx-sidrena' ),
				$shop
			)
		);
		echo '</a></p>';

		echo '</main></body></html>';
		exit;
	}

	/**
	 * Object code for this HTML cjenik request. Empty is the webshop page.
	 *
	 * The XML path parser stays in requested_oznaka(). This route reads the
	 * cjenik path or the query var set by the rewrite.
	 *
	 * @return string
	 */
	public function cjenik_requested_oznaka() {
		$path = $this->get_request_path();
		$slug = '/' . CX_Sidrena_Export::CJENIK_SLUG;
		if ( preg_match( '#^' . preg_quote( $slug, '#' ) . '/([A-Za-z0-9-]+)$#', $path, $match ) ) {
			return CX_Sidrena_Settings::instance()->normalize_oznaka( $match[1] );
		}

		return $this->requested_oznaka();
	}

	/**
	 * Webshop object code: file names, the archive's headings (CX-SID-143/152), the admin.
	 *
	 * @return string
	 */
	public function webshop_oznaka() {
		$settings = CX_Sidrena_Settings::instance();
		$oznaka   = $settings->normalize_oznaka( $settings->get( 'file_oznaka', '001' ) );

		return '' !== $oznaka ? $oznaka : '001';
	}

	/**
	 * What a visitor of the public price list sees for the webshop next to the places' names: under the title of its page,
	 * on its download buttons and on the link back to it (CX-SID-204, Norman T100). Its code belongs in the file names,
	 * not here: "001" told a customer nothing where a place shows "Prodavaonica Samobor".
	 *
	 * @return string
	 */
	public function webshop_label() {
		return __( 'Online shop', 'cx-sidrena' );
	}

	/**
	 * One list item per archive file.
	 *
	 * @param array<int, array<string, mixed>> $files Archive rows.
	 */
	private function render_archive_file_items( $files ) {
		foreach ( $files as $file ) {
			$stamp = isset( $file['stamp'] ) ? (int) $file['stamp'] : CX_Sidrena_Archive::instance()->archive_date_timestamp( isset( $file['date'] ) ? $file['date'] : '' );
			$label = $stamp ? CX_Sidrena_Archive::legal_date( 'd.m.Y. H:i', $stamp ) : ( isset( $file['date'] ) ? (string) $file['date'] : '' );
			$name  = isset( $file['name'] ) ? (string) $file['name'] : '';
			$url   = isset( $file['url'] ) ? (string) $file['url'] : '';
			echo '<li><a href="' . esc_url( $url ) . '">' . esc_html( $name ) . '</a>';
			echo '<span>' . esc_html( $label ) . '</span></li>';
		}
	}

	/**
	 * Archive index grouped by owner (CX-SID-143): the webshop, the outlets, then codes nobody has (or files either could
	 * have written), then older names. Whose a file is: CX_Sidrena_Archive::file_owner().
	 *
	 * @param array<int, array<string, mixed>> $files Archive rows, newest first.
	 */
	private function render_archive_groups( $files ) {
		$archive = CX_Sidrena_Archive::instance();
		$ctx     = $archive->owner_context();
		$buckets = array();
		$usluge  = array(); // owners that also have files of services (CX-SID-110)
		foreach ( $files as $file ) {
			$o     = $archive->file_owner( isset( $file['name'] ) ? (string) $file['name'] : '', $ctx );
			$owner = 'legacy' === $o['owner'] || 'webshop' === $o['owner'] ? $o['owner'] : $o['owner'] . ':' . $o['code'];
			$key   = $owner;
			if ( 'legacy' !== $owner && 'usluga' === $o['vrsta'] ) {
				$usluge[ $owner ] = true;
				$key             .= '|usluga';
			}
			if ( ! isset( $buckets[ $key ] ) ) {
				$buckets[ $key ] = array();
			}
			$buckets[ $key ][] = $file;
		}

		// The price list of all places of sale first (CX-SID-113): while it is on, it is the current one.
		$order = array( 'all:' . CX_Sidrena_Archive::ALL_PLACES, 'webshop' );
		foreach ( CX_Sidrena_Poslovnice::instance()->all() as $outlet ) {
			$order[] = 'place:' . $outlet['oznaka'];
		}
		// The order lists owners; an owner's services are the key 'owner|usluga' and go right after its goods (Norman 110-4:
		// that key in the order listed them a second time, under the key itself as the heading).
		$owners = array();
		foreach ( array_keys( $buckets ) as $key ) {
			$owner = explode( '|', (string) $key, 2 )[0];
			if ( 'legacy' !== $owner ) {
				$owners[ $owner ] = true;
			}
			if ( 'legacy' !== $owner && ! in_array( $owner, $order, true ) ) {
				$order[] = $owner;
			}
		}
		$order[] = 'legacy';
		// One place (no outlets, files of one owner): its headings are just Goods and Services, the code says nothing
		// to a visitor there (Norman 110-5).
		$one_place = ! CX_Sidrena_Settings::instance()->is_multi_poslovnica() && count( $owners ) <= 1;
		// What the headings need to tell equal codes apart (CX-SID-152): whether a place has the webshop's code, and the
		// codes with a neutral group on this page.
		$seen = array(
			'collision' => is_array( CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $this->webshop_oznaka() ) ),
			'neutral'   => array(),
		);
		foreach ( array_keys( $owners ) as $owner ) {
			if ( 0 === strpos( (string) $owner, 'oznaka:' ) ) {
				$seen['neutral'][ substr( (string) $owner, 7 ) ] = true;
			}
		}

		foreach ( $order as $owner ) {
			foreach ( array( $owner, $owner . '|usluga' ) as $key ) {
				if ( empty( $buckets[ $key ] ) ) {
					continue;
				}
				$heading = $this->archive_group_heading( $owner, $seen );
				if ( isset( $usluge[ $owner ] ) && $one_place ) {
					$heading = $key === $owner ? __( 'Goods', 'cx-sidrena' ) : __( 'Services', 'cx-sidrena' );
				} elseif ( isset( $usluge[ $owner ] ) ) {
					/* translators: %s: the shop or outlet. */
					$heading = sprintf( $key === $owner ? __( '%s - goods', 'cx-sidrena' ) : __( '%s - services', 'cx-sidrena' ), $heading );
				}
				echo '<h2>' . CX_Sidrena_Feed_Files::instance()->text_html( $heading, true ) . '</h2>'; // a place's name as typed (CX-SID-142)
				echo '<ol>';
				$this->render_archive_file_items( $buckets[ $key ] );
				echo '</ol>';
			}
		}
	}

	/**
	 * Whether any of these archive files is a file of services (CX-SID-110).
	 *
	 * @param array<int, array<string, mixed>> $files Archive rows.
	 * @return bool
	 */
	private function has_services_files( $files ) {
		$archive = CX_Sidrena_Archive::instance();
		foreach ( $files as $file ) {
			$p = $archive->parse_name( isset( $file['name'] ) ? (string) $file['name'] : '' );
			if ( null !== $p && 'usluga' === $p['vrsta'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Heading for one archive group: the webshop's code, a place's name, the code alone (a code nobody has, CX-SID-143),
	 * or "Older files". No two headings of the page are the same bare code (CX-SID-152, Norman 3429/3460, Kai 3431/3465):
	 * while a place has the webshop's code the webshop's heading says "(webshop)"; a place without a name says
	 * "(outlet)" while it has the webshop's code or a neutral group is under its code; the neutral group (files either
	 * could have written, decision e of 143) under a code a place has says it is the webshop's or that place's.
	 *
	 * @param string $owner webshop | place:<code> | oznaka:<code> | legacy.
	 * @param array  $seen  collision: a place has the webshop's code; neutral: code => true, a neutral group is on the page.
	 * @return string
	 */
	private function archive_group_heading( $owner, $seen ) {
		if ( 'legacy' === $owner ) {
			return __( 'Older files', 'cx-sidrena' );
		}
		if ( 0 === strpos( $owner, 'all:' ) ) {
			return __( 'The same price list for all places of sale', 'cx-sidrena' ); // T73 (CX-SID-113)
		}
		$web = $this->webshop_oznaka();
		if ( 'webshop' === $owner && $seen['collision'] ) {
			/* translators: %s: object code. */
			return sprintf( __( '%s (webshop)', 'cx-sidrena' ), $web );
		}
		if ( 'webshop' === $owner ) {
			return $web;
		}

		list( $kind, $code ) = explode( ':', $owner, 2 );
		$outlet              = CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $code );
		if ( ! is_array( $outlet ) ) {
			return $code; // a code nobody has
		}
		$name = isset( $outlet['naziv'] ) ? trim( (string) $outlet['naziv'] ) : '';
		if ( 'oznaka' === $kind && '' !== $name ) {
			/* translators: 1: object code, 2: the outlet's name. */
			return sprintf( __( '%1$s (webshop or %2$s)', 'cx-sidrena' ), $code, $name );
		}
		if ( 'oznaka' === $kind ) {
			/* translators: %s: object code. */
			return sprintf( __( '%s (webshop or outlet)', 'cx-sidrena' ), $code );
		}
		if ( '' === $name && ( $code === $web || isset( $seen['neutral'][ $code ] ) ) ) {
			/* translators: %s: object code. */
			return sprintf( __( '%s (outlet)', 'cx-sidrena' ), $code );
		}

		return $this->outlet_label( $outlet );
	}

	/**
	 * A scope's page file is there as read_cjenik_snapshot() wants it (readable, not empty), not read yet.
	 *
	 * @param string $oznaka Outlet code, empty for the full catalog.
	 * @return bool
	 */
	private function cjenik_page_written( $oznaka ) {
		$path = CX_Sidrena_Feed_Files::instance()->get_cjenik_html_path( $oznaka );

		return '' !== $path && is_readable( $path ) && filesize( $path ) > 0;
	}

	/**
	 * Public HTML pricelist. Standalone catalogs always have it; Woo shops only when the setting is on.
	 */
	public function serve_cjenik_page() {
		$settings = CX_Sidrena_Settings::instance();
		$oznaka   = $this->served_oznaka( $this->cjenik_requested_oznaka() );
		$outlet   = null;
		$isti     = $settings->is_isti_cjenik(); // one price list for all places (CX-SID-113): no place's own buttons

		if ( '' !== $oznaka ) {
			$outlet = CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $oznaka );
			if ( ! is_array( $outlet ) ) {
				$this->serve_cjenik_empty_page();
				return;
			}
			if ( ! CX_Sidrena_Poslovnice::instance()->has_offer( $outlet ) ) {
				// Nothing to publish (CX-SID-74, N4): the reason, not "being prepared" for ever with a build each visit.
				// Rows by agreement alone are a page without a file (CX-SID-145): the build writes its HTML.
				status_header( 404 );
				// Not cached (Norman 3177 MAY 5, Argus): a visitor sees the price list as soon as the place has products.
				$this->serve_cjenik_empty_page( __( 'This place of sale has no products in its price list yet.', 'cx-sidrena' ), true );
				return;
			}
		}

		// Out of date: its reader may build it, or wait for a build in another worker (CX-SID-72), and the page is read
		// after that, as the file is. Read before it, a reader that waited for another worker's build gave the previous
		// table (Argus, 72 return 1). Whether there is a page at all is known before: a missing one stays as it was.
		$snapshot = null;
		if ( $this->cjenik_page_written( $oznaka ) ) {
			$this->freshen_for_reader();
			$snapshot = CX_Sidrena_Feed_Files::instance()->read_cjenik_snapshot( $oznaka );
		}
		if ( null === $snapshot ) {
			$this->schedule_public_rebuild();
			$this->serve_cjenik_pending_page();
			return;
		}

		$count     = (int) $snapshot['count'];
		$shop      = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$title     = __( 'Price list', 'cx-sidrena' );
		$scope     = is_array( $outlet ) ? $this->outlet_label( $outlet ) : ( $settings->is_multi_poslovnica() && ! $isti ? $this->webshop_label() : '' );
		$format    = CX_Sidrena_Feed_Files::instance()->export_format();
		$feed_lbl  = 'csv' === $format ? __( 'Download CSV', 'cx-sidrena' ) : __( 'Download XML', 'cx-sidrena' );
		$generated = CX_Sidrena_Export::instance()->get_public_meta();
		if ( '' !== $oznaka && isset( $generated['outlets'][ $oznaka ] ) && is_array( $generated['outlets'][ $oznaka ] ) ) {
			$generated = $generated['outlets'][ $oznaka ];
		}
		// The moment of the file this page shows, as in its name (a build that found nothing changed keeps it), on
		// the legal clock in the Croatian form: a site on UTC with English formats showed "November 15, 2026 2:30 pm".
		$when      = ! empty( $generated['published'] ) ? (int) $generated['published'] : ( ! empty( $generated['generated'] ) ? (int) $generated['generated'] : 0 );
		$stamp     = $when
			? CX_Sidrena_Archive::legal_date( 'd.m.Y. H:i', $when )
			: CX_Sidrena_Archive::legal_date( 'd.m.Y.' );

		header( 'Content-Type: text/html; charset=utf-8' );
		// Not kept by a browser or a CDN either (CX-SID-72, G13): before 72 'public, max-age=300' let a browser show a
		// price list five minutes old. Never kept by a page cache: the page changes at every build (CX-SID-141).
		nocache_headers();
		CX_Sidrena_Page_Cache::no_cache();

		echo '<!DOCTYPE html><html lang="hr"><head><meta charset="utf-8" />';
		echo '<meta name="viewport" content="width=device-width, initial-scale=1" />';
		echo '<title>' . esc_html( $shop . ' - ' . $title ) . '</title>';
		echo '<meta name="description" content="' . esc_attr( sprintf( /* translators: %s shop name */ __( 'Current price list with sidrena cijena: %s', 'cx-sidrena' ), $shop ) ) . '" />';
		wp_register_style(
			'mjdd-sidrena-cijena-cjenik',
			CX_SIDRENA_URL . 'assets/css/cjenik.css',
			array(),
			CX_SIDRENA_VERSION
		);
		wp_print_styles( 'mjdd-sidrena-cijena-cjenik' );
		echo '</head><body><main>';
		echo '<header class="cjenik-hero">';
		// The shop's name is the way back to the shop, at the top (CX-SID-86): on a phone the only other one is at the
		// bottom, under every row (~59.000 px on 390 px with 174 products). The bottom one stays.
		$this->render_kicker_link( home_url( '/' ), $shop );
		echo '<h1>' . esc_html( $title ) . '</h1>';
		if ( '' !== $scope ) {
			echo '<p>' . CX_Sidrena_Feed_Files::instance()->text_html( $scope, true ) . '</p>'; // a place's name as typed (CX-SID-142)
		}
		// No single bazna date under the title (CX-SID-79): since CX-SID-21 each product has its own (by category, or the
		// day it was added), and it is in its row. The old line showed MJDD's one reference date above rows with others.
		// A place with only rows by agreement has no file, so no time of one and no count (CX-SID-145, Norman N1): the
		// line would show today and "0 products" above its list.
		if ( ! is_array( $outlet ) || CX_Sidrena_Poslovnice::instance()->has_rows( $outlet ) ) {
			echo '<p class="cjenik-meta">' . esc_html(
				sprintf(
					/* translators: 1: datetime, 2: count */
					__( 'Updated %1$s · %2$d products', 'cx-sidrena' ),
					$stamp,
					$count
				)
			) . '</p>';
		}
		echo '<div class="cjenik-actions">';
		$this->render_cjenik_downloads( $oznaka, $feed_lbl );
		echo '<a class="cjenik-btn cjenik-btn--ghost" href="' . esc_url( CX_Sidrena_Feed_Files::instance()->get_archive_url() ) . '">' . esc_html__( 'Archive', 'cx-sidrena' ) . '</a>';
		$this->render_cjenik_scope_links( $oznaka );
		echo '</div>';
		echo '</header>';
		echo str_replace( CX_Sidrena_Export::CJENIK_DOM_TOKEN, 'sidrena-cjenik-1', $snapshot['html'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- snapshot is escaped when the feed is generated.

		echo '<p class="back"><a href="' . esc_url( home_url( '/' ) ) . '">';
		echo esc_html(
			sprintf(
				/* translators: %s: site title */
				__( 'Back to %s', 'cx-sidrena' ),
				$shop
			)
		);
		echo '</a></p>';
		echo '</main>';
		// The search and the pages (CX-SID-111), then a table where it fits, cards where it does not (CX-SID-104);
		// without them, the first page of rows and cjenik.css alone.
		CX_Sidrena_Frontend::print_cjenik_search_script();
		CX_Sidrena_Frontend::print_cjenik_fit_script();
		echo '</body></html>';
		exit;
	}

	/**
	 * The kicker over the price list's title as the link back to the shop: '← NAME' (CX-SID-86, Norman 4913). The
	 * screen reader hears "Back to NAME" (the bottom link's text), not the arrow. A shop with no name gets its host,
	 * so the link is never empty and so never invisible.
	 *
	 * @param string $url  Where it leads: the shop's home.
	 * @param string $shop The shop's name, decoded.
	 */
	private function render_kicker_link( $url, $shop ) {
		$label = '' !== trim( $shop ) ? $shop : (string) wp_parse_url( $url, PHP_URL_HOST );
		echo '<p class="cjenik-kicker"><a href="' . esc_url( $url ) . '" aria-label="' . esc_attr(
			sprintf(
				/* translators: %s: site title */
				__( 'Back to %s', 'cx-sidrena' ),
				$label
			)
		) . '"><span aria-hidden="true">&larr; </span>' . esc_html( $label ) . '</a></p>';
	}

	/**
	 * Visible name for one outlet row.
	 *
	 * @param array<string, mixed> $outlet Outlet row.
	 * @return string
	 */
	private function outlet_label( $outlet ) {
		$name = isset( $outlet['naziv'] ) ? trim( (string) $outlet['naziv'] ) : '';
		if ( '' !== $name ) {
			return $name;
		}

		return isset( $outlet['oznaka'] ) ? (string) $outlet['oznaka'] : '';
	}

	/**
	 * Download buttons for the table on this page.
	 *
	 * The webshop page lists the webshop feed first, then each outlet feed.
	 * An outlet page lists only that outlet's feed.
	 *
	 * @param string $oznaka   Empty for the webshop page.
	 * @param string $feed_lbl Preuzmi XML or Preuzmi CSV.
	 */
	private function render_cjenik_downloads( $oznaka, $feed_lbl ) {
		$settings = CX_Sidrena_Settings::instance();

		if ( ! $settings->is_multi_poslovnica() || $settings->is_isti_cjenik() ) {
			$this->render_scope_downloads( '', $feed_lbl, '' );
			return;
		}

		if ( '' === $oznaka ) {
			$this->render_scope_downloads( '', $feed_lbl, ' - ' . $this->webshop_label() );
			foreach ( CX_Sidrena_Poslovnice::instance()->with_products() as $outlet ) {
				$this->render_scope_downloads( $outlet['oznaka'], $feed_lbl, ' - ' . $this->outlet_label( $outlet ) );
			}
			return;
		}

		$outlet = CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $oznaka );
		if ( is_array( $outlet ) && ! CX_Sidrena_Poslovnice::instance()->has_rows( $outlet ) ) {
			return; // only rows by agreement: no file to download (CX-SID-145)
		}
		$name = is_array( $outlet ) ? $this->outlet_label( $outlet ) : $oznaka;
		$this->render_scope_downloads( $oznaka, $feed_lbl, ' - ' . $name );
	}

	/**
	 * Whether a place's last build published goods and services in two files (CX-SID-110). A place of services only
	 * has them at the main address: one file.
	 *
	 * @param string $oznaka Outlet code, empty for the webshop.
	 * @return bool
	 */
	public function scope_has_both( $oznaka ) {
		$meta = $this->scope_meta( $oznaka );

		return isset( $meta['vrste']['usluga'] ) && isset( $meta['vrste']['proizvod'] ) && ( ! isset( $meta['main'] ) || 'usluga' !== $meta['main'] );
	}

	/**
	 * A place's download buttons. Goods and services: a pair, goods first ("Download goods XML", "Download services XML");
	 * otherwise the one button as before (Norman, CX-SID-110).
	 *
	 * @param string $oznaka   Outlet code, empty for the webshop.
	 * @param string $feed_lbl "Download XML" or "Download CSV".
	 * @param string $suffix   " - <place>" with outlets, else empty.
	 */
	private function render_scope_downloads( $oznaka, $feed_lbl, $suffix ) {
		$files = CX_Sidrena_Feed_Files::instance();
		if ( ! $this->scope_has_both( $oznaka ) ) {
			echo '<a class="cjenik-btn" href="' . esc_url( $files->get_public_url( '', $oznaka ) ) . '">' . $files->text_html( $feed_lbl . $suffix, true ) . '</a>';
			return;
		}

		$csv   = 'csv' === $files->export_format();
		$goods = $csv ? __( 'Download goods CSV', 'cx-sidrena' ) : __( 'Download goods XML', 'cx-sidrena' );
		$serv  = $csv ? __( 'Download services CSV', 'cx-sidrena' ) : __( 'Download services XML', 'cx-sidrena' );
		echo '<a class="cjenik-btn" href="' . esc_url( $files->get_public_url( '', $oznaka ) ) . '">' . $files->text_html( $goods . $suffix, true ) . '</a>';
		echo '<a class="cjenik-btn" href="' . esc_url( $files->get_public_url( '', $oznaka, 'usluga' ) ) . '">' . $files->text_html( $serv . $suffix, true ) . '</a>';
	}

	/**
	 * Links to the other HTML cjenik pages when more than one scope exists.
	 *
	 * @param string $current Empty for the webshop page.
	 */
	private function render_cjenik_scope_links( $current ) {
		$settings = CX_Sidrena_Settings::instance();
		if ( ! $settings->is_multi_poslovnica() || $settings->is_isti_cjenik() ) {
			return;
		}

		$files = CX_Sidrena_Feed_Files::instance();
		if ( '' !== $current ) {
			echo '<a class="cjenik-btn cjenik-btn--ghost" href="' . esc_url( $files->get_cjenik_url() ) . '">' . esc_html( $this->webshop_label() ) . '</a>';
		}

		// Every place with a page, also one with only rows by agreement (CX-SID-145).
		foreach ( CX_Sidrena_Poslovnice::instance()->with_pages() as $outlet ) {
			if ( $outlet['oznaka'] === $current ) {
				continue;
			}
			echo '<a class="cjenik-btn cjenik-btn--ghost" href="' . esc_url( $files->get_cjenik_url( $outlet['oznaka'] ) ) . '">' . $files->text_html( $this->outlet_label( $outlet ), true ) . '</a>';
		}
	}

	/**
	 * Unknown outlet code, or a place with nothing to publish. Does not fall back to the webshop table.
	 *
	 * @param string $message  The text, by default "The price list is empty.".
	 * @param bool   $no_cache Not cached (a place that will have a price list soon).
	 */
	public function serve_cjenik_empty_page( $message = '', $no_cache = false ) {
		$shop  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$title = __( 'Price list', 'cx-sidrena' );

		header( 'Content-Type: text/html; charset=utf-8' );
		if ( $no_cache ) {
			nocache_headers();
		} else {
			header( 'Cache-Control: public, max-age=300' );
		}
		CX_Sidrena_Page_Cache::no_cache(); // our page: never kept by a page cache (CX-SID-141)

		echo '<!DOCTYPE html><html lang="hr"><head><meta charset="utf-8" />';
		echo '<meta name="viewport" content="width=device-width, initial-scale=1" />';
		echo '<title>' . esc_html( $shop . ' - ' . $title ) . '</title>';
		wp_register_style(
			'mjdd-sidrena-cijena-cjenik',
			CX_SIDRENA_URL . 'assets/css/cjenik.css',
			array(),
			CX_SIDRENA_VERSION
		);
		wp_print_styles( 'mjdd-sidrena-cijena-cjenik' );
		echo '</head><body><main>';
		echo '<h1>' . esc_html( $title ) . '</h1>';
		echo '<p class="empty">' . esc_html( '' !== $message ? $message : __( 'The price list is empty.', 'cx-sidrena' ) ) . '</p>';
		echo '<p class="back"><a href="' . esc_url( CX_Sidrena_Feed_Files::instance()->get_cjenik_url() ) . '">' . esc_html__( 'Price list', 'cx-sidrena' ) . '</a></p>';
		echo '</main></body></html>';
		exit;
	}

	/**
	 * Short page while the HTML snapshot is still being generated, or while the first price list waits for the first
	 * bazna (CX-SID-68: then it is not being prepared, it is not published yet) or for the OIB or MBO (CX-SID-159).
	 */
	public function serve_cjenik_pending_page() {
		$shop  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$title = __( 'Price list', 'cx-sidrena' );
		$text  = CX_Sidrena_Export::instance()->awaiting_bazna() || CX_Sidrena_Export::instance()->waiting_for_legal_id()
			? CX_Sidrena_Export::not_published_message()
			: __( 'The price list is being prepared. Refresh the page in a few minutes.', 'cx-sidrena' );

		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'Cache-Control: no-store' );
		// A page cache read no-store as nothing and kept "not published yet" after the first build (CX-SID-141).
		CX_Sidrena_Page_Cache::no_cache();

		echo '<!DOCTYPE html><html lang="hr"><head><meta charset="utf-8" />';
		echo '<meta name="viewport" content="width=device-width, initial-scale=1" />';
		echo '<title>' . esc_html( $shop . ' - ' . $title ) . '</title>';
		echo '</head><body><main>';
		echo '<h1>' . esc_html( $title ) . '</h1>';
		echo '<p>' . esc_html( $text ) . '</p>';
		echo '<p><a href="' . esc_url( home_url( '/' ) ) . '">' . esc_html(
			sprintf(
				/* translators: %s: site title */
				__( 'Back to %s', 'cx-sidrena' ),
				$shop
			)
		) . '</a></p>';
		echo '</main></body></html>';
		exit;
	}
}
