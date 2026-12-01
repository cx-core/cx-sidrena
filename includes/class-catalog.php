<?php
/**
 * Standalone product catalog when WooCommerce is not active.
 *
 * @package CX_Sidrena
 */

defined( 'ABSPATH' ) || exit;

/**
 * Repeater-backed product list used for XML/CSV and the public HTML cjenik.
 */
class CX_Sidrena_Catalog {

	const OPTION_KEY = 'cx_sidrena_catalog';

	/** The base date goods rows without their own date show, and where it was taken from (CX-SID-136, base_date()). */
	const BASE_OPTION = 'cx_sidrena_catalog_base';

	/**
	 * A step that took no new base (CX-SID-136, return 1): why ('memory': it would not fit, nothing written; 'died': it
	 * started and did not finish), for which base and catalog, and the memory it needed and had. Read by Status and our
	 * screens; the step does not try again by itself for the same thing (reconcile_base()).
	 */
	const STEP_OPTION = 'cx_sidrena_catalog_base_step';

	/**
	 * Real memory the step takes for each byte of the stored catalog, with its history: the largest ratio measured on
	 * PHP-FPM 8.4 (10.9, 5,000 to 60,000 rows with Croatian letters, the fresh first admin request after the update) and
	 * 25 % more. Over what is in use (in_use()), a reused worker measured up to 13.1, about 4.5 % under it (return 2). A
	 * host can change the estimate with the filter cx_sidrena_catalog_base_memory.
	 */
	const STEP_FACTOR = 13.7;

	/**
	 * Of that, what PHP takes outside the blocks a worker keeps from earlier requests (allocations over 2 MB: the
	 * catalog's text, its serialized copy, the query), per byte of the stored catalog: the largest ratio measured on
	 * PHP-FPM 8.4 (4.67, 5,000 to 40,000 rows with Croatian letters, on a worker keeping 256 MiB) and 25 % more (return
	 * 3, Argus GEH). It counts on top of real memory, kept blocks included.
	 */
	const BIG_FACTOR = 5.9;

	/** NEED, a memory limit as the owner sets it, is rounded up to a multiple of this (Norman M, Rook 5249 1). */
	const NEED_STEP = 67108864;

	/** A step's lock older than this (seconds) is one that did not finish. */
	const LOCK_STALE = 300;

	/**
	 * The highest id of the manual rows' history that a new row's id starts above (CX-SID-238, Rook 5693): a new id stays a
	 * whole number everywhere (32-bit PHP, the bigint column, d<id>). Above it, the history is not used and a line is logged.
	 */
	const HISTORY_ID_LIMIT = 2147483646;

	/**
	 * "Try again" waits this long (seconds) for the admin request that takes it (CX-SID-136 return 2, Rook 5286 (1)): a
	 * click whose page was closed before any admin page of the owner came does not try hours later.
	 */
	const RETRY_TTL = 900;

	/**
	 * The reference day of a service offered before it (1583 art. 3(1), CX-SID-130): its date is this day or a later one.
	 */
	const SERVICE_FROM = '10.09.2026.';

	/**
	 * The text fields of a row, stored as typed since CX-SID-142 (CX_Sidrena_Money::plain_text()).
	 */
	const TEXT_FIELDS = array( 'naziv', 'sku', 'marka', 'naziv_posebnog_oblika', 'jedinica_mjere' );

	/**
	 * The step at work in this request (reconcile_base()): key, print, rule, shown, need, have, the catalog's size, the
	 * retry it leaves for the admin (0: none); null when none.
	 *
	 * @var array<int, mixed>|null
	 */
	private $step = null;

	/**
	 * Memory held during the step and freed for its shutdown.
	 *
	 * @var string|null
	 */
	private $step_reserve = null;

	/**
	 * How the last reconcile_base() of this request ended: done, memory, died, busy (another request is at it), later
	 * (not in this worker now, nothing kept: GEH) or changed (the rows were written meanwhile); '' before one.
	 *
	 * @var string
	 */
	private $step_result = '';

	/**
	 * Whether the step's shutdown is registered in this request.
	 *
	 * @var bool
	 */
	private static $step_shutdown = false;

	/**
	 * Singleton.
	 *
	 * @var self|null
	 */
	private static $instance = null;

	/**
	 * In-memory rows during a batch upsert.
	 *
	 * @var array<int, array<string, string>>|null
	 */
	private $working = null;

	/**
	 * Request-cached rows.
	 *
	 * @var array<int, array<string, string>>|null
	 */
	private $cached_all = null;

	/**
	 * The stored services Status asks about, when all() is not loaded (status_rows(): CX-SID-243).
	 *
	 * @var array<int, array<string, string>>|null
	 */
	private $status_rows = null;

	/**
	 * What Status says about dates that are not real dates, from status_rows()'s one read (bad_dates(): CX-SID-244).
	 *
	 * @var array{count: int, first: array<int, array{naziv: string, vrsta: string, date: string, id: string}>}|null
	 */
	private $status_bad = null;

	/**
	 * The row upsert_working_row() wrote last (CX-SID-130: the import counts services that wait).
	 *
	 * @var array<string, string>
	 */
	private $last_upsert = array();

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
	 * One stored row by numeric id.
	 *
	 * @param mixed $id Row id.
	 * @return array<string, string>|null
	 */
	public function get( $id ) {
		$id = preg_replace( '/\D/', '', (string) $id );
		if ( ! is_string( $id ) || '' === $id ) {
			return null;
		}

		foreach ( $this->all() as $row ) {
			if ( isset( $row['id'] ) && (string) $row['id'] === $id ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * All stored rows.
	 *
	 * @return array<int, array<string, string>>
	 */
	public function all() {
		if ( null !== $this->cached_all ) {
			return $this->cached_all;
		}

		$this->cached_all = $this->rows_from( get_option( self::OPTION_KEY, array() ) );
		return $this->cached_all;
	}

	/**
	 * The rows of a stored value, as all() gives them.
	 *
	 * @param mixed $stored The option's value.
	 * @return array<int, array<string, string>>
	 */
	private function rows_from( $stored ) {
		$out = array();
		foreach ( is_array( $stored ) ? $stored : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$clean = $this->sanitize_row( $row, false );
			if ( null !== $clean ) {
				$out[] = empty( $row['tekst'] ) ? $this->legacy_text_fields( $clean ) : $clean;
			}
		}

		return $out;
	}

	/**
	 * The catalog as stored in the table now, past every cache: its rows (as all() gives them) and the sha256 of the
	 * stored value (CX-SID-139). The Products / Additional items form shows these rows and carries the hash, and its Save
	 * writes only while the hash is still the stored one: a page loaded before an import, a save in another tab or a
	 * removed place never writes its old list over them. Rows and hash come from one read, so the page never shows rows
	 * of another moment than its hash. The hash is the one the import compares (CX_Sidrena_Bulk_Import::catalog_sha()).
	 *
	 * @return array{rows: array<int, array<string, string>>, sha: string}
	 */
	public function stored_state() {
		$raw = $this->stored_raw();

		return array(
			'rows' => $this->rows_from( null === $raw ? array() : maybe_unserialize( $raw ) ),
			'sha'  => hash( 'sha256', null === $raw ? '' : $raw ),
		);
	}

	/**
	 * The sha256 of the catalog as stored in the table now, past every cache (stored_state()'s hash).
	 *
	 * @return string
	 */
	public function stored_sha() {
		$raw = $this->stored_raw();

		return hash( 'sha256', null === $raw ? '' : $raw );
	}

	/**
	 * The stored rows as the price history compares them (CX-SID-135): past every cache, as stored_state() reads them, but
	 * only the id, the name, the place and the recorded fields (CX_Sidrena_History::CATALOG_KEYS), each as all() gives it.
	 * A save of a place's 25,000 rows holds this next to the rows it writes; whole rows were 46 MB more there.
	 *
	 * @return array<int, array<string, string>>
	 */
	private function history_state() {
		$raw    = $this->stored_raw();
		$stored = null === $raw ? array() : maybe_unserialize( $raw );
		unset( $raw );
		$out = array();
		foreach ( is_array( $stored ) ? $stored : array() as $row ) {
			$item = is_array( $row ) ? $this->history_item( $row ) : null;
			if ( null !== $item ) {
				$out[] = $item;
			}
		}

		return $out;
	}

	/**
	 * One stored row as the price history reads it (id, name, place and the recorded fields), null without an id.
	 *
	 * @param array<string, mixed> $row Stored row.
	 * @return array<string, string>|null
	 */
	private function history_item( $row ) {
		$clean = $this->sanitize_row( $row, false );
		if ( null === $clean || '' === $clean['id'] ) {
			return null;
		}
		$item = array(
			'id'         => $clean['id'],
			'naziv'      => empty( $row['tekst'] ) ? CX_Sidrena_Money::legacy_text( $clean['naziv'] ) : $clean['naziv'],
			'poslovnica' => $clean['poslovnica'],
		);
		foreach ( CX_Sidrena_History::CATALOG_KEYS as $field ) {
			$item[ $field ] = $clean[ $field ];
		}

		return $item;
	}

	/**
	 * The option's value in the table, not from the object cache (null: no row).
	 *
	 * @return string|null
	 */
	private function stored_raw() {
		global $wpdb;

		CX_Sidrena_Archive::no_db_cache();
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION_KEY ) ); // phpcs:ignore WordPress.DB

		return is_string( $raw ) ? $raw : null;
	}

	/**
	 * Persist rows and optionally queue a public feed rebuild. Every change of a row's prices goes into the price history
	 * (CX-SID-135), once the table has what was written: the rows before are read past every cache, the ids this save
	 * gives are new rows.
	 *
	 * @param mixed $rows  Raw rows.
	 * @param bool  $queue Queue XML/CSV regenerate.
	 * @return array<int, array<string, string>>
	 */
	public function save( $rows, $queue = true ) {
		$clean   = array();
		$used_ids = array();

		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}

				$item = $this->sanitize_row( $row, true );
				if ( null === $item ) {
					continue;
				}

				if ( isset( $used_ids[ $item['id'] ] ) ) {
					$item['id'] = '';
				}

				$clean[] = $item;
				if ( '' !== $item['id'] ) {
					$used_ids[ $item['id'] ] = true;
				}
			}
		}

		$clean = $this->service_rules( $clean );

		// The rows before, read past every cache (for the price history, CX-SID-135), before the new rows get their ids:
		// a stored row's id is never given to a new row (CX-SID-238).
		$before = $this->history_state();
		$next   = null;
		foreach ( $clean as $index => $item ) {
			if ( '' === $item['id'] ) {
				$next                  = null === $next ? $this->next_id( $clean, $before ) : $next;
				$clean[ $index ]['id'] = (string) $next;
				++$next;
			}
		}

		update_option( self::OPTION_KEY, $clean, false );
		$this->cached_all = $clean;
		if ( $this->stored_raw() === maybe_serialize( $clean ) ) {
			CX_Sidrena_History::record_catalog( $before, $clean, $used_ids );
		}

		if ( $queue && class_exists( 'CX_Sidrena_Export' ) ) {
			CX_Sidrena_Export::instance()->queue_public_xml();
		}

		return $clean;
	}

	/**
	 * The bazna cijena and the date of a service (CX-SID-130; 1583 art. 3(1) al. 3-4 and 3(4)-(5); Kai 3104).
	 * - A row keeps what only the plugin writes (dodano, bazna_auto) from its stored self, by id: the form never sends it.
	 * - A really new service (a new row, not offered from before, no date of its own or today's: the form starts a new
	 *   row with today's date, CX-SID-232): dodano is today and its bazna is today's regular price, also when it is on sale
	 *   today; until the end of that day a corrected regular price moves it. Today's date is not kept as its own: the row
	 *   is stored as CX-SID-130's "No" was. Is a bazna typed that is not the regular price, it says the service is older:
	 *   it is kept, and the row waits for its date (od_prije), never overwritten.
	 * - A service offered from before (a new row with another date of its own, a row of a bulk import, or od_prije from a
	 *   page with CX-SID-130's question) has no dodano: it needs its own date and its price on that day before it is
	 *   published (service_state()).
	 * Goods rows are not touched here.
	 *
	 * @param array<int, array<string, string>> $rows Clean rows.
	 * @return array<int, array<string, string>>
	 */
	private function service_rules( $rows ) {
		$stored = array();
		foreach ( $this->all() as $row ) {
			if ( isset( $row['id'] ) && '' !== $row['id'] ) {
				$stored[ $row['id'] ] = $row;
			}
		}
		$today = CX_Sidrena_Archive::legal_date( 'd.m.Y.' );

		foreach ( $rows as $i => $row ) {
			$before = ( '' !== $row['id'] && isset( $stored[ $row['id'] ] ) ) ? $stored[ $row['id'] ] : null;
			// Written only here, never taken from a post (Argus 3209: a hand-made request set them): a stored row keeps
			// its own; a new row starts without them (od_prije, the form's answer for a new row, stays).
			foreach ( array( 'dodano', 'bazna_auto', 'od_prije' ) as $key ) {
				if ( null !== $before ) {
					$row[ $key ] = isset( $before[ $key ] ) ? $before[ $key ] : '';
				} elseif ( 'od_prije' !== $key ) {
					$row[ $key ] = '';
				}
			}
			if ( 'usluga' !== $row['vrsta'] ) {
				$rows[ $i ] = $row;
				continue;
			}

			$own = $this->normalize_date( $row['sidrena_datum'] );
			if ( null === $before && 'da' !== $row['od_prije'] && '' !== $own && self::ymd( $own ) === self::ymd( $today ) ) {
				// CX-SID-232: today's date in a new row is the date the form starts it with (or typed): new to the offer.
				$own                  = '';
				$row['sidrena_datum'] = '';
			}
			if ( null === $before && 'da' !== $row['od_prije'] && '' === $own ) {
				// New, and new to the offer: today.
				if ( '' === $row['sidrena_cijena'] || $this->same_amount( $row['sidrena_cijena'], $row['cijena_redovna'] ) ) {
					$row['dodano']         = $today;
					$row['sidrena_cijena'] = $row['cijena_redovna'];
					$row['bazna_auto']     = 'yes';
				} else {
					$row['od_prije'] = 'da'; // its own bazna: an earlier day (Kai U2), the date is asked for
				}
			} elseif ( null === $before && '' === $row['dodano'] && 'da' !== $row['od_prije'] && '' !== $own ) {
				$row['od_prije'] = 'da'; // a new row with its own date: offered since then
			} elseif ( null !== $before && 'yes' === $row['bazna_auto'] && $today === $row['dodano'] && '' === $own ) {
				// The day it was added: the bazna follows a corrected regular price, unless the owner typed another one.
				if ( $this->same_amount( $row['sidrena_cijena'], $before['sidrena_cijena'] ) || '' === $row['sidrena_cijena'] ) {
					$row['sidrena_cijena'] = $row['cijena_redovna'];
				} elseif ( ! $this->same_amount( $row['sidrena_cijena'], $row['cijena_redovna'] ) ) {
					$row['bazna_auto'] = '';
					$row['dodano']     = '';
					$row['od_prije']   = 'da';
				}
			} elseif ( null !== $before && 'yes' === $row['bazna_auto'] && ! $this->same_amount( $row['sidrena_cijena'], $before['sidrena_cijena'] ) ) {
				$row['bazna_auto'] = ''; // the owner changed it later: his
			}
			$rows[ $i ] = $row;
		}

		return $rows;
	}

	/**
	 * Whether a service is published, its date, and why not (CX-SID-130). A service that is not published is not in the
	 * price list file nor on its page (Kai B: the plugin does not know a price on an earlier day, so it never makes one up).
	 * - own date: published with its bazna; the date is never before SERVICE_FROM;
	 * - offered from before without its own date: not published (no_date, or neither without a bazna);
	 * - new (dodano): published from that day with the bazna the plugin took;
	 * - a row from before 0.3.0 (no dodano, no answer): SERVICE_FROM, published with its bazna.
	 * Never the default date of goods nor 2.5.2025. (that is for goods only).
	 *
	 * @param array<string, string> $row Row.
	 * @return array{publish: bool, date: string, reason: string} reason: '' | no_bazna | no_date | neither.
	 */
	public function service_state( $row ) {
		$own   = $this->normalize_date( isset( $row['sidrena_datum'] ) ? $row['sidrena_datum'] : '' );
		$bazna = isset( $row['sidrena_cijena'] ) ? trim( (string) $row['sidrena_cijena'] ) : '';
		$from  = isset( $row['dodano'] ) ? (string) $row['dodano'] : '';
		$early = isset( $row['od_prije'] ) && 'da' === $row['od_prije'];

		if ( '' !== $own ) {
			$date = $this->later_date( $own, self::SERVICE_FROM );
		} elseif ( $early ) {
			$date = '';
		} elseif ( '' !== $from ) {
			$date = $this->later_date( $from, self::SERVICE_FROM );
		} else {
			$date = self::SERVICE_FROM;
		}

		if ( '' === $date ) {
			$reason = '' === $bazna ? 'neither' : 'no_date';
		} else {
			$reason = '' === $bazna ? 'no_bazna' : '';
		}

		return array(
			'publish' => '' === $reason,
			'date'    => $date,
			'reason'  => $reason,
		);
	}

	/**
	 * Whether a row is shown to customers at all (the price list, [sidrena-cijena id="dX"]): goods always, a service only
	 * when published (CX-SID-130).
	 *
	 * @param array<string, string> $row Row.
	 * @return bool
	 */
	public function is_public_row( $row ) {
		return 'usluga' !== $this->row_vrsta( $row ) || $this->service_state( $row )['publish'];
	}

	/**
	 * Goods rows without a bazna cijena (CX-SID-133): in the price list without it, said after saving.
	 *
	 * @return int
	 */
	public function goods_without_bazna() {
		$n = 0;
		foreach ( $this->all() as $row ) {
			$n += $this->is_goods_without_bazna( $row ) ? 1 : 0;
		}

		return $n;
	}

	/**
	 * A goods row without a bazna cijena (CX-SID-133): counted after saving and marked in its row (Rook 3273).
	 *
	 * @param array<string, string> $row Stored row.
	 * @return bool
	 */
	public function is_goods_without_bazna( $row ) {
		return 'usluga' !== $this->row_vrsta( $row ) && '' === trim( isset( $row['sidrena_cijena'] ) ? (string) $row['sidrena_cijena'] : '' );
	}

	/**
	 * Services that are not published, with why (Status, the save's message; CX-SID-130). From status_rows().
	 *
	 * @return array<int, array{naziv: string, reason: string, date: string, id: string}>
	 */
	public function unpublished_services() {
		$out = array();
		foreach ( $this->status_rows() as $row ) {
			if ( 'usluga' !== $this->row_vrsta( $row ) ) {
				continue;
			}
			$state = $this->service_state( $row );
			if ( ! $state['publish'] ) {
				$out[] = array(
					'naziv'  => $row['naziv'],
					'reason' => $state['reason'],
					'date'   => '' !== $state['date'] ? $state['date'] : $this->normalize_date( $row['sidrena_datum'] ),
					'id'     => $row['id'],
				);
			}
		}

		return $out;
	}

	/**
	 * Rows in the price list whose own date is not a real date (CX-SID-244, Status's E3): goods, and services that are
	 * published (one that is not keeps its line of unpublished_services()). Their number and the first four in the
	 * catalog's order, each with the stored date without its final dot: E3 names up to three and only counts more. Nothing
	 * else of those rows is kept, so a catalog whose every date is such (a till writing 2026-09-10) costs Status no more
	 * memory than one without (Argus SHOULD-1: a normalized copy of every such row was 65 MB more on 55,000 rows).
	 * From status_rows()'s one read, or from all() when this request already has it.
	 *
	 * @return array{count: int, first: array<int, array{naziv: string, vrsta: string, date: string, id: string}>}
	 */
	public function bad_dates() {
		if ( null !== $this->cached_all ) {
			$bad = array( 'count' => 0, 'first' => array() );
			foreach ( $this->cached_all as $row ) {
				$this->add_bad_date( $bad, $row );
			}

			return $bad;
		}
		$this->status_rows();

		return $this->status_bad;
	}

	/**
	 * Counts one clean row (as all() gives it) into bad_dates()'s answer when its own date is not a real date and it is in
	 * the price list; the first four are kept.
	 *
	 * @param array{count: int, first: array<int, array<string, string>>} $bad The answer so far.
	 * @param array<string, string>                                        $row Row.
	 */
	private function add_bad_date( &$bad, $row ) {
		if ( CX_Sidrena_Money::is_real_date( $row['sidrena_datum'] ) || ! $this->is_public_row( $row ) ) {
			return;
		}
		++$bad['count'];
		if ( count( $bad['first'] ) < 4 ) {
			$bad['first'][] = array(
				'naziv' => $row['naziv'],
				'vrsta' => $this->row_vrsta( $row ),
				'date'  => rtrim( $row['sidrena_datum'], '.' ),
				'id'    => $row['id'],
			);
		}
	}

	/**
	 * The rows Status asks about: all()'s when this request already has them (the save's message: save() leaves them),
	 * otherwise only the stored services, each as all() gives it, in their order (CX-SID-243). They are read once past the
	 * options cache, as stored_state() reads, and kept for this request; nothing else of the catalog is: all() leaves the
	 * whole catalog in the options cache and a normalized copy of every row, and on a big manual catalog (55,000 rows: a
	 * 301 MB peak) Status ran out of memory at 256M only to find its few services. The same pass gives bad_dates() its
	 * answer (CX-SID-244): a row whose own date is not a real date is normalized alone, counted and let go. Here the other
	 * rows go before any is normalized: the peak is the stored value while it is unserialized.
	 *
	 * @return array<int, array<string, string>>
	 */
	private function status_rows() {
		global $wpdb;

		if ( null !== $this->cached_all ) {
			return $this->cached_all;
		}
		if ( null !== $this->status_rows ) {
			return $this->status_rows;
		}
		$raw = $this->stored_raw();
		$wpdb->flush(); // $wpdb's own copies of that row (its last result) go now, before the value is unserialized
		$stored = null === $raw ? array() : maybe_unserialize( $raw );
		unset( $raw );
		$keep = array();
		$bad  = array( 'count' => 0, 'first' => array() );
		foreach ( is_array( $stored ) ? $stored : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$service = 'usluga' === $this->row_vrsta( $row );
			// The raw date is enough to pass over a goods row: a date real before sanitizing is real after it. Any other
			// row is judged on its clean row, as all() gives it (rows_from() takes each row on its own).
			if ( ! $service && CX_Sidrena_Money::is_real_date( isset( $row['sidrena_datum'] ) && is_scalar( $row['sidrena_datum'] ) ? $row['sidrena_datum'] : '' ) ) {
				continue;
			}
			foreach ( $this->rows_from( array( $row ) ) as $clean ) {
				if ( $service ) {
					$keep[] = $clean;
				}
				$this->add_bad_date( $bad, $clean );
			}
		}
		unset( $stored, $row, $clean );
		$this->status_rows = $keep;
		$this->status_bad  = $bad;

		return $this->status_rows;
	}

	/**
	 * The later of two dates d.m.Y.
	 *
	 * @param string $a Date.
	 * @param string $b Date.
	 * @return string
	 */
	private function later_date( $a, $b ) {
		return self::ymd( $a ) >= self::ymd( $b ) ? $this->normalize_date( $a ) : $this->normalize_date( $b );
	}

	/**
	 * A date d.m.Y. as a number YYYYMMDD, 0 when it is not one.
	 *
	 * @param string $date Date.
	 * @return int
	 */
	public static function ymd( $date ) {
		if ( preg_match( '/^\s*(\d{1,2})\.\s*(\d{1,2})\.\s*(\d{4})\.?\s*$/', (string) $date, $m ) ) {
			return (int) $m[3] * 10000 + (int) $m[2] * 100 + (int) $m[1];
		}

		return 0;
	}

	/**
	 * Two stored amounts that are the same amount (12.5 and 12.50).
	 *
	 * @param string $a Amount.
	 * @param string $b Amount.
	 * @return bool
	 */
	private function same_amount( $a, $b ) {
		$a = trim( (string) $a );
		$b = trim( (string) $b );
		if ( '' === $a || '' === $b ) {
			return $a === $b;
		}

		return abs( (float) $a - (float) $b ) < 0.005;
	}

	/**
	 * Decode JSON posted from the repeater and save.
	 *
	 * @param string $json Raw JSON.
	 * @return array<int, array<string, string>>
	 */
	public function save_from_json( $json ) {
		$decoded = json_decode( (string) $json, true );
		if ( ! is_array( $decoded ) ) {
			$decoded = array();
		}

		return $this->save( $decoded, true );
	}

	/**
	 * Move the rows of one place to its new code (CX-SID-74: a place renamed before it published, or its code written in
	 * capitals). Exact codes: the rows of another place are never touched.
	 *
	 * @param string $from Old code.
	 * @param string $to   New code.
	 */
	public function move_poslovnica( $from, $to ) {
		if ( '' === $from || $from === $to ) {
			return;
		}

		$rows = $this->all();
		$moved = false;
		foreach ( $rows as $i => $row ) {
			if ( $this->row_poslovnica( $row ) === $from ) {
				$rows[ $i ]['poslovnica'] = $to;
				$moved                    = true;
			}
		}
		if ( $moved ) {
			$this->save( $rows, true );
		}
	}

	/**
	 * Drop manual rows that belong to one outlet.
	 *
	 * @param string $oznaka Outlet code.
	 * @return array<int, array<string, string>>
	 */
	public function delete_for_poslovnica( $oznaka ) {
		$oznaka = CX_Sidrena_Settings::instance()->normalize_oznaka( $oznaka );
		if ( '' === $oznaka ) {
			return $this->all();
		}

		$keep = array();
		foreach ( $this->all() as $row ) {
			if ( $this->row_poslovnica( $row ) !== $oznaka ) {
				$keep[] = $row;
			}
		}

		return $this->save( $keep, true );
	}

	/**
	 * Rows for XML/CSV export.
	 *
	 * @param bool $missing_only Only rows without sidrena price.
	 * @param bool $public       Include id and url.
	 * @return array<int, array<string, string>>
	 */
	public function to_export_rows( $missing_only = false, $public = false ) {
		$out = array();

		foreach ( $this->all() as $row ) {
			if ( $missing_only && '' !== $row['sidrena_cijena'] ) {
				continue;
			}

			$item = array(
				'id'              => $row['id'],
				'naziv'           => $row['naziv'],
				'sku'             => $row['sku'],
				'cijena_redovna'  => $row['cijena_redovna'],
				'cijena_akcijska' => $row['cijena_akcijska'],
				'sidrena_cijena'  => $row['sidrena_cijena'],
				'vrsta'           => $this->row_vrsta( $row ),
				'sidrena_datum'   => $this->display_date( $row ),
				'poslovnica'      => $this->row_poslovnica( $row ),
				// Its text is as typed (CX-SID-142): the files and the page escape it whole, also a typed '&amp;'.
				'tekst'           => '1',
			);
			// A service that is not published yet (CX-SID-130): the admin's download keeps it, the public build drops it.
			if ( 'usluga' === $item['vrsta'] && ! $this->service_state( $row )['publish'] ) {
				$item['objava'] = 'ne';
			}

			if ( $public ) {
				$legal                    = $this->public_price_fields( $row );
				$item['id']               = $row['id'];
				$item['url']              = $row['url'];
				$item['marka']            = $this->shown_marka( isset( $row['marka'] ) ? $row['marka'] : '' );
				// CX-SID-134: goods only (1584 art. 3(2)); a service has no such column (art. 3(3)) and its page row and search
				// stay as they were. Split into barkod / ean_barkod by CX_Sidrena_Feed_Files::row_codes().
				$item['barkod']           = 'usluga' === $item['vrsta'] ? '' : $row['barkod'];
				$item['dostupnost']       = isset( $row['dostupnost'] ) ? $row['dostupnost'] : 'dostupno';
				$item['jedinica_mjere']   = $legal['jedinica_mjere'];
				// The amounts of the files with two decimals, as WooCommerce's rows have them (CX-SID-116): zeros added,
				// never rounded. What is stored stays as it is.
				$item['cijena_jedinice_mjere'] = CX_Sidrena_Money::two_decimals( $legal['cijena_jedinice_mjere'] );
				$item['maloprodajna_cijena']   = CX_Sidrena_Money::two_decimals( $legal['maloprodajna_cijena'] );
				$item['sidrena_cijena']        = CX_Sidrena_Money::two_decimals( $row['sidrena_cijena'] );
				$item['naziv_posebnog_oblika'] = $legal['naziv_posebnog_oblika'];
			}

			$out[] = $item;
		}

		return $out;
	}

	/**
	 * Start a batch upsert (one option write at commit).
	 *
	 * @param array<int, array<string, string>>|null $rows Rows to go on from, or null for the stored catalog.
	 */
	public function begin_batch( $rows = null ) {
		// A bulk import keeps its working copy between its requests (CX-SID-124): it goes on from there.
		$this->working = is_array( $rows ) ? $rows : $this->all();
	}

	/**
	 * The batch's rows as they stand, without writing them (the bulk import keeps them in its job until the end).
	 *
	 * @return array<int, array<string, string>>
	 */
	public function batch_rows() {
		return is_array( $this->working ) ? $this->working : array();
	}

	/**
	 * Forget the batch without writing it.
	 */
	public function drop_batch() {
		$this->working = null;
	}

	/**
	 * Insert or update one imported row by SKU, then by catalog id, otherwise append; a row of another price list is left
	 * alone (CX-SID-164).
	 *
	 * @param array<string, string> $data Sanitized-ish fields.
	 * @return string updated|created|skipped|other
	 */
	public function upsert_working_row( $data ) {
		if ( ! is_array( $this->working ) ) {
			$this->begin_batch();
		}

		$row = $this->sanitize_row(
			array(
				'id'              => isset( $data['id'] ) ? $data['id'] : '',
				'naziv'           => isset( $data['naziv'] ) ? $data['naziv'] : '',
				'sku'             => isset( $data['sku'] ) ? $data['sku'] : '',
				'marka'           => isset( $data['marka'] ) ? $data['marka'] : '',
				'barkod'          => isset( $data['barkod'] ) ? $data['barkod'] : '',
				'url'             => isset( $data['url'] ) ? $data['url'] : '',
				'cijena_redovna'        => isset( $data['cijena_redovna'] ) ? $data['cijena_redovna'] : '',
				'cijena_akcijska'       => isset( $data['cijena_akcijska'] ) ? $data['cijena_akcijska'] : '',
				'sidrena_cijena'        => isset( $data['sidrena_cijena'] ) ? $data['sidrena_cijena'] : '',
				'dostupnost'            => ( isset( $data['dostupnost'] ) && '' !== trim( (string) $data['dostupnost'] ) ) ? $data['dostupnost'] : '',
				'cjm'                   => isset( $data['cjm'] ) ? $data['cjm'] : '',
				'cjm_suffix'            => isset( $data['cjm_suffix'] ) ? $data['cjm_suffix'] : '',
				'naziv_posebnog_oblika' => isset( $data['naziv_posebnog_oblika'] ) ? $data['naziv_posebnog_oblika'] : '',
				'jedinica_mjere'        => isset( $data['jedinica_mjere'] ) ? $data['jedinica_mjere'] : '',
				'cijena_jedinice_mjere' => isset( $data['cijena_jedinice_mjere'] ) ? $data['cijena_jedinice_mjere'] : '',
				'vrsta'                 => isset( $data['vrsta'] ) ? $data['vrsta'] : '',
				'sidrena_datum'         => isset( $data['sidrena_datum'] ) ? $data['sidrena_datum'] : '',
				'poslovnica'            => isset( $data['poslovnica'] ) ? $data['poslovnica'] : '',
			),
			false
		);

		if ( null === $row ) {
			return 'skipped';
		}

		$sku    = $row['sku'];
		$target = $row['poslovnica'];
		// An import writes only the price list chosen on its form (CX-SID-164). The admin's download has the rows of every
		// place with their id and without their place, so a row whose id is another place's (or the webshop's) row is
		// that row: it stays as it is, and is neither moved here nor matched by its SKU onto a row of this price list.
		$match_id = $row['id'];
		if ( '' !== $match_id ) {
			foreach ( $this->working as $existing ) {
				if ( isset( $existing['id'] ) && (string) $existing['id'] === $match_id && $this->row_poslovnica( $existing ) !== $target ) {
					return 'other';
				}
			}
		}

		if ( '' !== $sku ) {
			foreach ( $this->working as $index => $existing ) {
				if ( isset( $existing['sku'] ) && (string) $existing['sku'] === $sku && $this->row_poslovnica( $existing ) === $target ) {
					$row = $this->fill_blanks( $row, $existing, $data );

					$row['id']                 = $existing['id'];
					$this->working[ $index ] = $row;
					$this->last_upsert       = $row;
					return 'updated';
				}
			}
		}

		if ( '' !== $match_id ) {
			foreach ( $this->working as $index => $existing ) {
				if ( isset( $existing['id'] ) && (string) $existing['id'] === $match_id ) {
					$row = $this->fill_blanks( $row, $existing, $data );

					$row['id']                = $existing['id'];
					$this->working[ $index ] = $row;
					$this->last_upsert       = $row;
					return 'updated';
				}
			}
		}

		$service = 'usluga' === $row['vrsta'];
		if ( '' === $row['naziv'] || '' === $row['cijena_redovna'] || ( '' === $row['sidrena_cijena'] && ! $service ) ) {
			return 'skipped';
		}
		if ( $service ) {
			// A file does not say the service is new: today's price would be wrong for one offered from before (Kai U1).
			// It waits for its date and bazna (service_state()) unless the file has both.
			$row['od_prije'] = 'da';
		}

		$this->working[]   = $row;
		$this->last_upsert = $row;
		return 'created';
	}

	/**
	 * The row upsert_working_row() wrote last.
	 *
	 * @return array<string, string>
	 */
	public function last_upsert_row() {
		return $this->last_upsert;
	}

	/**
	 * Keep stored values when the import left a field empty.
	 *
	 * @param array<string, string> $row      Sanitized incoming row.
	 * @param array<string, string> $existing Stored row.
	 * @param array<string, string> $data     Raw mapped import fields.
	 * @return array<string, string>
	 */
	private function fill_blanks( $row, $existing, $data ) {
		$empty_keep = array( 'naziv', 'url', 'cijena_redovna', 'cijena_akcijska', 'sidrena_cijena' );
		foreach ( $empty_keep as $key ) {
			if ( '' === $row[ $key ] && isset( $existing[ $key ] ) ) {
				$row[ $key ] = $existing[ $key ];
			}
		}

		if ( ! array_key_exists( 'marka', $data ) ) {
			$row['marka'] = isset( $existing['marka'] ) ? $existing['marka'] : '';
		} elseif ( '' === $row['marka'] && isset( $existing['marka'] ) ) {
			$row['marka'] = $existing['marka'];
		}

		// CX-SID-134: a file without the column, an empty cell, or a code Excel turned into a number (the import leaves
		// it out) keeps the stored code, as the brand. A file never removes a barcode.
		if ( ! array_key_exists( 'barkod', $data ) || '' === $row['barkod'] ) {
			$row['barkod'] = isset( $existing['barkod'] ) ? $existing['barkod'] : '';
		}

		$incoming_stock = ( isset( $data['dostupnost'] ) && '' !== trim( (string) $data['dostupnost'] ) );
		if ( ! $incoming_stock ) {
			$row['dostupnost'] = isset( $existing['dostupnost'] ) ? $existing['dostupnost'] : 'dostupno';
		}

		// What only the plugin writes stays (CX-SID-130).
		foreach ( array( 'dodano', 'bazna_auto', 'od_prije' ) as $key ) {
			$row[ $key ] = isset( $existing[ $key ] ) ? $existing[ $key ] : '';
		}

		$key_if_absent = array( 'cjm', 'cjm_suffix', 'naziv_posebnog_oblika', 'jedinica_mjere', 'cijena_jedinice_mjere', 'poslovnica' );
		foreach ( $key_if_absent as $key ) {
			if ( ! array_key_exists( $key, $data ) ) {
				$row[ $key ] = isset( $existing[ $key ] ) ? $existing[ $key ] : '';
			}
		}

		if ( ! array_key_exists( 'vrsta', $data ) || '' === $row['vrsta'] ) {
			$row['vrsta'] = isset( $existing['vrsta'] ) ? $existing['vrsta'] : 'proizvod';
		}

		if ( ! array_key_exists( 'sidrena_datum', $data ) ) {
			$row['sidrena_datum'] = isset( $existing['sidrena_datum'] ) ? $existing['sidrena_datum'] : '';
		} elseif ( '' === $row['sidrena_datum'] && isset( $existing['sidrena_datum'] ) ) {
			$row['sidrena_datum'] = $existing['sidrena_datum'];
		}

		// A value that is what the row shows now, not what it stores (CX-SID-110, Argus 110-D): the downloaded price list
		// writes the shown brand (the default when the row has none), the shown name of a sale ("akcija" when the row
		// has none of its own) and the shown date (the default date when the row has none). Read back unchanged, the row
		// keeps what it stored, so it still follows the default when that changes.
		$shown = $this->public_price_fields( $existing );
		$same  = array(
			'marka'                 => $this->shown_marka( isset( $existing['marka'] ) ? $existing['marka'] : '' ),
			'naziv_posebnog_oblika' => $shown['naziv_posebnog_oblika'],
			'sidrena_datum'         => $this->display_date( $existing ),
		);
		foreach ( $same as $key => $value ) {
			if ( array_key_exists( $key, $data ) && '' !== $value && $row[ $key ] === $this->normalize_shown( $key, $value ) ) {
				$row[ $key ] = isset( $existing[ $key ] ) ? $existing[ $key ] : '';
			}
		}

		// An amount that is the same amount as the stored one keeps the stored text (CX-SID-116): Excel saves 23,50 as
		// 23.5 and 19,00 as 19, and the price list must not get a new version when no price changed.
		foreach ( array( 'cijena_redovna', 'cijena_akcijska', 'sidrena_cijena', 'cijena_jedinice_mjere' ) as $key ) {
			if ( isset( $existing[ $key ] ) && '' !== $row[ $key ] && CX_Sidrena_Money::same_amount( $row[ $key ], $existing[ $key ] ) ) {
				$row[ $key ] = $existing[ $key ];
			}
		}

		return $row;
	}

	/**
	 * The brand a manual row shows: its own, else the shop-wide one (CX_Sidrena_Settings::row_marka()). That one is a
	 * setting, stored by sanitize_text_field(), so it is read as typed, as the row's own text is (CX-SID-142).
	 *
	 * @param string $marka The row's own brand.
	 * @return string
	 */
	private function shown_marka( $marka ) {
		$marka = trim( (string) $marka );

		return '' !== $marka ? $marka : CX_Sidrena_Money::legacy_text( CX_Sidrena_Settings::instance()->row_marka( '' ) );
	}

	/**
	 * A shown value as sanitize_row() would store it, so the two compare.
	 *
	 * @param string $key   Field.
	 * @param string $value Shown value.
	 * @return string
	 */
	private function normalize_shown( $key, $value ) {
		return 'sidrena_datum' === $key ? $this->normalize_date( $value ) : CX_Sidrena_Money::plain_text( (string) $value );
	}

	/**
	 * Write the batch and optionally queue the public feed.
	 *
	 * @param bool $queue Queue regenerate.
	 */
	public function commit_batch( $queue = true ) {
		if ( ! is_array( $this->working ) ) {
			return;
		}

		$this->save( $this->working, $queue );
		$this->working = null;
	}

	/**
	 * Format a stored amount for the public HTML table.
	 *
	 * @param string $raw Stored decimal.
	 * @return string
	 */
	public function format_amount( $raw ) {
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return '-';
		}

		$normalized = $this->normalize_price( $raw );
		if ( '' === $normalized || ! is_numeric( $normalized ) ) {
			return $raw;
		}

		return number_format( (float) $normalized, 2, ',', '.' ) . ' €';
	}

	/**
	 * Normalize a price string to a Woo-like decimal (dot separator).
	 *
	 * @param mixed $price Raw value.
	 * @return string
	 */
	public function normalize_price( $price ) {
		return CX_Sidrena_Money::normalize_price_catalog( $price );
	}

	/**
	 * Sanitize one catalog row.
	 *
	 * @param array<string, mixed> $row   Raw row.
	 * @param bool                 $strict Drop incomplete rows.
	 * @return array<string, string>|null
	 */
	private function sanitize_row( $row, $strict ) {
		$id = isset( $row['id'] ) ? preg_replace( '/\D/', '', (string) $row['id'] ) : '';
		$id = is_string( $id ) ? $id : '';
		// Text as typed (CX-SID-142): every output escapes it.
		$naziv  = isset( $row['naziv'] ) ? CX_Sidrena_Money::plain_text( wp_unslash( (string) $row['naziv'] ) ) : '';
		$sku    = isset( $row['sku'] ) ? CX_Sidrena_Money::plain_text( wp_unslash( (string) $row['sku'] ) ) : '';
		$marka  = isset( $row['marka'] ) ? CX_Sidrena_Money::plain_text( wp_unslash( (string) $row['marka'] ) ) : '';
		// CX-SID-134: the row's one code (1584 art. 3(2): barkod, EAN barkod), as typed but without its spaces (packaging
		// prints '3 850000 000001'). Its column is decided where it is shown (CX_Sidrena_Feed_Files::row_codes()).
		$barkod = isset( $row['barkod'] ) ? (string) preg_replace( '/\s+/', '', CX_Sidrena_Money::plain_text( wp_unslash( (string) $row['barkod'] ) ) ) : '';
		$url    = isset( $row['url'] ) ? esc_url_raw( trim( (string) $row['url'] ), array( 'http', 'https' ) ) : '';
		$reg         = isset( $row['cijena_redovna'] ) ? $this->normalize_price( $row['cijena_redovna'] ) : '';
		$sale        = isset( $row['cijena_akcijska'] ) ? $this->normalize_price( $row['cijena_akcijska'] ) : '';
		$sidrena     = isset( $row['sidrena_cijena'] ) ? $this->normalize_price( $row['sidrena_cijena'] ) : '';
		$dostupnost  = ( isset( $row['dostupnost'] ) && '' !== trim( (string) $row['dostupnost'] ) ) ? $this->normalize_dostupnost( $row['dostupnost'] ) : '';
		$cjm_raw     = isset( $row['cjm'] ) ? strtolower( trim( sanitize_text_field( wp_unslash( (string) $row['cjm'] ) ) ) ) : '';
		$cjm         = in_array( $cjm_raw, array( 'yes', '1', 'true' ), true ) ? 'yes' : '';
		$cjm_suffix  = isset( $row['cjm_suffix'] ) ? sanitize_text_field( wp_unslash( (string) $row['cjm_suffix'] ) ) : '';
		$cjm_suffix  = is_string( $cjm_suffix ) ? $cjm_suffix : '';
		$oblik       = isset( $row['naziv_posebnog_oblika'] ) ? CX_Sidrena_Money::plain_text( wp_unslash( (string) $row['naziv_posebnog_oblika'] ) ) : '';
		$jedinica    = isset( $row['jedinica_mjere'] ) ? CX_Sidrena_Money::plain_text( wp_unslash( (string) $row['jedinica_mjere'] ) ) : '';
		$jed_cijena  = isset( $row['cijena_jedinice_mjere'] ) ? $this->normalize_price( $row['cijena_jedinice_mjere'] ) : '';
		$vrsta       = $this->normalize_vrsta( isset( $row['vrsta'] ) ? $row['vrsta'] : '' );
		$datum       = $this->normalize_date( isset( $row['sidrena_datum'] ) ? $row['sidrena_datum'] : '' );
		$poslovnica  = $this->row_poslovnica( $row );
		$oblik       = is_string( $oblik ) ? $oblik : '';
		$jedinica    = is_string( $jedinica ) ? $jedinica : '';

		$naziv = is_string( $naziv ) ? $naziv : '';
		$sku   = is_string( $sku ) ? $sku : '';
		$marka = is_string( $marka ) ? $marka : '';
		$url   = is_string( $url ) ? $url : '';
		$id    = is_string( $id ) ? $id : '';

		// A row without a bazna is kept (CX-SID-133): goods on offer are in the price list with their price, the bazna
		// column empty until it is entered, as a WooCommerce product without one; a service gets it from CX-SID-130.
		if ( $strict && ( '' === $naziv || '' === $reg ) ) {
			return null;
		}

		if ( ! $strict && '' === $naziv && '' === $sku && '' === $url && '' === $reg && '' === $sale && '' === $sidrena ) {
			return null;
		}

		if ( '' === $dostupnost ) {
			$dostupnost = 'dostupno';
		}

		return array(
			'id'              => $id,
			'naziv'           => $naziv,
			'sku'             => $sku,
			'marka'           => $marka,
			'barkod'          => $barkod,
			'url'             => $url,
			'cijena_redovna'  => $reg,
			'cijena_akcijska' => $sale,
			'sidrena_cijena'  => $sidrena,
			'dostupnost'            => $dostupnost,
			'cjm'                   => $cjm,
			'cjm_suffix'            => $cjm_suffix,
			'naziv_posebnog_oblika' => $oblik,
			'jedinica_mjere'        => $jedinica,
			'cijena_jedinice_mjere' => $jed_cijena,
			'vrsta'                 => $vrsta,
			'sidrena_datum'         => $datum,
			'poslovnica'            => $poslovnica,
			// CX-SID-130, written only by the plugin: the day a new service was added, whether its bazna was taken by
			// the plugin, and whether it is offered from before (the form's answer, or a bulk import).
			'dodano'                => 0 !== self::ymd( isset( $row['dodano'] ) ? $row['dodano'] : '' ) ? $this->normalize_date( $row['dodano'] ) : '',
			'bazna_auto'            => ( isset( $row['bazna_auto'] ) && 'yes' === $row['bazna_auto'] ) ? 'yes' : '',
			'od_prije'              => ( isset( $row['od_prije'] ) && 'da' === $row['od_prije'] ) ? 'da' : '',
			// CX-SID-142: the text fields are stored as typed. A stored row without it is from before 0.3.0 (all()).
			'tekst'                 => '1',
		);
	}

	/**
	 * The text fields of a row stored before 0.3.0 (sanitize_text_field()'s entities), as the owner typed them
	 * (CX-SID-142). Saved again, the row keeps them as text.
	 *
	 * @param array<string, string> $row Clean row.
	 * @return array<string, string>
	 */
	private function legacy_text_fields( $row ) {
		foreach ( self::TEXT_FIELDS as $key ) {
			if ( isset( $row[ $key ] ) ) {
				$row[ $key ] = CX_Sidrena_Money::legacy_text( $row[ $key ] );
			}
		}

		return $row;
	}

	/**
	 * proizvod or usluga. Anything else becomes proizvod.
	 *
	 * @param mixed $value Raw.
	 * @return string
	 */
	public function normalize_vrsta( $value ) {
		return CX_Sidrena_Money::normalize_vrsta( $value );
	}

	/**
	 * Stored row type.
	 *
	 * @param array<string, string> $row Row.
	 * @return string
	 */
	public function row_vrsta( $row ) {
		return $this->normalize_vrsta( isset( $row['vrsta'] ) ? $row['vrsta'] : '' );
	}

	/**
	 * Outlet code on a catalog row. Empty is the webshop.
	 *
	 * @param array<string, string> $row Row.
	 * @return string
	 */
	public function row_poslovnica( $row ) {
		$value = CX_Sidrena_Settings::instance()->normalize_oznaka( isset( $row['poslovnica'] ) ? $row['poslovnica'] : '' );
		if ( 'webshop' === strtolower( $value ) ) {
			return '';
		}

		return $value;
	}

	/**
	 * Date shown for a catalog row: override, otherwise shop default.
	 *
	 * @param array<string, string> $row Row.
	 * @return string
	 */
	public function display_date( $row ) {
		// A service: its own rule (CX-SID-130), never the default date of goods.
		if ( 'usluga' === $this->row_vrsta( $row ) ) {
			return $this->service_state( $row )['date'];
		}

		$custom = $this->normalize_date( isset( $row['sidrena_datum'] ) ? $row['sidrena_datum'] : '' );
		if ( '' !== $custom ) {
			return $custom;
		}

		return $this->base_date();
	}

	/**
	 * The date goods rows without a date of their own show (CX-SID-136): the base date they were last given. Until the
	 * plugin has given one (an update to 0.4.1, before its first admin or cron request), the default date from Settings,
	 * as before. A new base (base_rule()) is taken only by reconcile_base(), after the rows with a bazna kept this one.
	 *
	 * @return string "10.09.2026.", or '' when Settings have no date.
	 */
	public function base_date() {
		$known = $this->known_base();

		return null !== $known ? $known['date'] : $this->settings_base();
	}

	/**
	 * Where base_date() was taken from (CX-SID-136): dates (Other goods in Dates) or settings. Stored with the date, so a
	 * sentence that names it (T97, T97d) never disagrees with the date it shows (Norman, TEXTS.md a).
	 *
	 * @return string
	 */
	public function base_source() {
		$known = $this->known_base();

		return null !== $known ? $known['from'] : 'settings';
	}

	/**
	 * @return array{date: string, from: string}|null The stored base, or null before the plugin took one.
	 */
	private function known_base() {
		$known = get_option( self::BASE_OPTION, false );
		if ( ! is_array( $known ) || ! isset( $known['date'] ) ) {
			return null;
		}

		return array(
			'date' => (string) $known['date'],
			'from' => isset( $known['from'] ) && 'dates' === $known['from'] ? 'dates' : 'settings',
		);
	}

	/**
	 * The base date the rule gives a goods row without its own date (CX-SID-136, rule 21 as for a WooCommerce product,
	 * CX_Sidrena_Dates::rule_for()): with WooCommerce, once the Dates are set up, their Other goods (a row has no
	 * category, as a product without one); otherwise the default date from Settings.
	 *
	 * @return array{date: string, from: string}
	 */
	public function base_rule() {
		if ( CX_Sidrena_Plugin::woocommerce_active() && class_exists( 'CX_Sidrena_Dates' ) ) {
			$dates = CX_Sidrena_Dates::get();
			if ( $dates ) {
				return array(
					'date' => $this->normalize_date( $dates['other'] ),
					'from' => 'dates',
				);
			}
		}

		return $this->settings_rule();
	}

	/**
	 * @return array{date: string, from: string} The rule without WooCommerce: the default date in Settings.
	 */
	private function settings_rule() {
		return array(
			'date' => $this->settings_base(),
			'from' => 'settings',
		);
	}

	/**
	 * @return string The default date from Settings, as rows showed it before CX-SID-136.
	 */
	private function settings_base() {
		return $this->normalize_date( (string) CX_Sidrena_Settings::instance()->get( 'default_date' ) );
	}

	/**
	 * Hook up (CX-SID-136): a new base date is taken in the request that writes Settings or the Dates, before CX-SID-71
	 * queues the build (priority 10), and on the first admin, cron or WP-CLI request after anything else changed the rule
	 * (an update, WooCommerce switched on or off). Customers' requests only read base_date(), so until then they see the
	 * date as it was.
	 */
	public static function register() {
		add_action( 'update_option_' . CX_Sidrena_Settings::OPTION_KEY, array( __CLASS__, 'on_settings_change' ), 5, 2 );
		add_action( 'add_option_' . CX_Sidrena_Settings::OPTION_KEY, array( __CLASS__, 'on_option_change' ), 5, 0 );
		add_action( 'update_option_' . CX_Sidrena_Dates::OPTION, array( __CLASS__, 'on_option_change' ), 5, 0 );
		add_action( 'add_option_' . CX_Sidrena_Dates::OPTION, array( __CLASS__, 'on_option_change' ), 5, 0 );
		// After the Dates are set up (CX_Sidrena_Dates::maybe_setup(), init 99).
		add_action( 'init', array( __CLASS__, 'on_init' ), 100, 0 );
		// WooCommerce switched on or off moves the base between Settings and Other goods (Rook, Argus Q2): in that request.
		add_action( 'activated_plugin', array( __CLASS__, 'on_woocommerce_switched' ), 10, 1 );
		add_action( 'deactivated_plugin', array( __CLASS__, 'on_woocommerce_switched' ), 10, 1 );
	}

	/**
	 * WooCommerce activated or deactivated (CX-SID-136): the rows with a bazna keep the date they showed in the same
	 * request, also through WP-CLI. Not asked who it is: only privileged code switches a plugin. On deactivation
	 * WooCommerce is still loaded in this request, so the rule is the one without it. WooCommerce's folder deleted without
	 * deactivating fires neither; the next admin, cron or WP-CLI request (on_init) takes the base then.
	 *
	 * @param string $plugin Plugin basename.
	 */
	public static function on_woocommerce_switched( $plugin ) {
		$woo = defined( 'WC_PLUGIN_FILE' ) ? plugin_basename( WC_PLUGIN_FILE ) : 'woocommerce/woocommerce.php';
		if ( (string) $plugin !== $woo && 'woocommerce/woocommerce.php' !== (string) $plugin ) {
			return;
		}
		CX_Sidrena_Settings::instance()->flush();
		if ( doing_action( 'deactivated_plugin' ) ) {
			self::instance()->reconcile_base( self::instance()->settings_rule() );
		} else {
			self::instance()->reconcile_base();
		}
	}

	/**
	 * Settings written. Before the plugin first gave a base date, the rows showed the default date the old value had.
	 *
	 * @param mixed $old Old value.
	 */
	public static function on_settings_change( $old ) {
		CX_Sidrena_Settings::instance()->flush();
		if ( false === get_option( self::BASE_OPTION, false ) ) {
			$was = is_array( $old ) && isset( $old['default_date'] ) && '' !== trim( (string) $old['default_date'] ) ? (string) $old['default_date'] : CX_Sidrena_Settings::defaults()['default_date'];
			add_option(
				self::BASE_OPTION,
				array(
					'date' => self::instance()->normalize_date( $was ),
					'from' => 'settings',
				),
				'',
				true
			);
		}
		self::on_option_change();
	}

	/**
	 * Settings or the Dates written.
	 */
	public static function on_option_change() {
		CX_Sidrena_Settings::instance()->flush();
		if ( did_action( 'init' ) && self::may_reconcile() ) {
			self::instance()->reconcile_base();
		}
	}

	/**
	 * init: the rule may have changed without either option being written.
	 */
	public static function on_init() {
		if ( self::may_reconcile() ) {
			self::instance()->reconcile_base();
		}
	}

	/**
	 * Who writes the rows when the base date changes: the shop's manager in admin, cron or WP-CLI, never a customer's
	 * request (as the Dates' take-over, CX_Sidrena_Dates::maybe_setup()). Until then base_date() keeps the date shown.
	 *
	 * @return bool
	 */
	private static function may_reconcile() {
		if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return true;
		}

		return is_admin() && function_exists( 'wp_get_current_user' ) && CX_Sidrena_Plugin::current_user_can_manage();
	}

	/**
	 * Take the base date the rule gives now (CX-SID-136, step 4 and 5 of 3893): first every goods row with a bazna and
	 * no date of its own gets the date it shows as its own, as products do before new Dates are saved (CX-SID-21), so
	 * no date of a bazna moves by itself; a row without a bazna follows the new date. Then, last, the new base: a step
	 * that stops anywhere before leaves every row showing the date it showed (Norman D, Rook t8).
	 *
	 * Only that field of those rows is written, into the stored value as it is (nothing else of a row is cleaned or
	 * changed), in one compare-and-swap of the option's row against the hash the database gave with the value (Rook
	 * 5244 a, 5246 Q4: both hashes are the database's, so it also holds on a latin1 wp_options), and its price history
	 * goes in parts of CHUNK rows (CX-SID-135).
	 *
	 * The step never takes a request down (Argus B1, Rook 5237): it starts only when the memory it needs fits in the
	 * memory limit after wp_raise_memory_limit(): what is in use now plus the stored catalog's size times STEP_FACTOR
	 * (read without loading it), and at least 1.1 times the peak of an attempt that died for the same thing (Rook 5249
	 * 3). Its big allocations (BIG_FACTOR) must also fit beside the real memory of this worker; when only that does not
	 * fit, this request leaves it to the next one and keeps nothing ('later', return 3). When it does not fit, nothing
	 * is written and no new base is taken, so every row keeps the date it shows. The
	 * step's state (STEP_OPTION) tells the owner, and the step is not tried again by itself until something it depends
	 * on changed (the new base, the catalog's size, the memory limit) or the owner asks for it ($retry, the button). An
	 * attempt that did not finish is kept as 'died' by its shutdown, by the database's refusal of the write (Rook 5246
	 * Q3), or, when not even the shutdown ran, by the next request that finds its lock older than 5 minutes; then only a
	 * new base or another memory limit, or the button, tries it again.
	 *
	 * @param array{date: string, from: string}|null $rule  The rule to take (null: base_rule()).
	 * @param bool                                    $retry The owner asked for it (the button): try once more.
	 * @return int Rows given their date; -1 when it was not done (step_result() says why).
	 */
	public function reconcile_base( $rule = null, $retry = false ) {
		global $wpdb;
		$known = $this->known_base();
		$shown = null !== $known ? $known['date'] : $this->settings_base();
		$rule  = is_array( $rule ) ? $rule : $this->base_rule();
		if ( $shown === $rule['date'] ) {
			if ( null === $known || $known['from'] !== $rule['from'] ) {
				update_option( self::BASE_OPTION, $rule, true ); // the same date, from elsewhere (T97d): no row moves
			}
			$this->clear_step(); // nothing waits any more
			$this->step_result = 'done';
			return 0;
		}

		// Another request is at it; or one was and did not finish, and its shutdown did not run (killed): kept as 'died'
		// and released, never taken over, so that attempt is not repeated by itself (Argus D2).
		$held = $this->lock_row();
		if ( null !== $held ) {
			$p = explode( "\n", $held );
			if ( (int) $p[0] > time() - self::LOCK_STALE ) {
				$this->step_result = 'busy';
				return -1;
			}
			// Only the request that removes this very row keeps it (two may find it at once).
			if ( 1 === (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::BASE_OPTION . '.lock', $held ) ) && count( $p ) >= 8 ) { // phpcs:ignore WordPress.DB
				$this->put_step( 'died', $p[1], $p[2], array( 'date' => $p[3], 'from' => $p[4] ), $p[5], (int) $p[6], (int) $p[7], 'lock', 0, (int) substr( (string) strrchr( $p[2], '|' ), 1 ) );
				$this->step_result = 'died';
				return -1;
			}
		}

		// The rows are read and written whole, as an admin build does (class-export.php).
		wp_raise_memory_limit( 'admin' );
		$size  = $this->stored_size();
		$limit = (int) wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		$key   = $rule['date'] . '|' . $rule['from'] . '|' . $shown . '|' . $limit;
		$print = $key . '|' . $size;
		$state = $this->step_state();
		// "Try again" (CX-SID-136 return 2, Rook 5277): the click only asks; the step runs here, in an ordinary admin request
		// the owner looks at, on init 100 as without a click (Argus B2: the click's own POST holds more memory at
		// admin_init). Cron, WP-CLI and admin-ajax (the heartbeat) leave it for that request (Rook 5286 (2)); after
		// RETRY_TTL nobody takes it (5286 (1)). Taken by the first request that reads it, whatever comes of it, so a reload
		// does not try again.
		$asked = null !== $state && $state['retry'] > 0 && $state['retry'] >= time() - self::RETRY_TTL;
		$owner = is_admin() && ! wp_doing_ajax() && ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI );
		$retry = $retry || ( $asked && $owner );
		$keep  = $asked && ! $retry ? $state['retry'] : 0; // a retry this request does not take stays in what it writes
		if ( ! $retry && null !== $state && ( 'died' === $state['status'] ? $state['key'] === $key : $state['print'] === $print ) ) {
			$this->step_result = $state['status'];
			return -1; // tried for the same thing and it did not go through: not again by itself
		}
		/**
		 * The memory (bytes) the step needs on top of what is in use, for a stored catalog of this size (CX-SID-136).
		 *
		 * @param int $need Bytes: the size times STEP_FACTOR (never taken below the size times BIG_FACTOR).
		 * @param int $size The stored catalog's size in bytes.
		 */
		$estimate = (int) apply_filters( 'cx_sidrena_catalog_base_memory', (int) ceil( $size * self::STEP_FACTOR ), $size );
		// Its big allocations (return 3): never less, whatever a filter says; they need room on top of real memory too.
		$big   = (int) ceil( $size * self::BIG_FACTOR );
		$total = self::in_use() + max( 0, $estimate, $big );
		// What an attempt for the same thing (the same base, the date shown, the memory limit: the key) taught: kept with
		// the state, also through every later 'memory' and a click (Rook t11 (1), 5286 (3)), and scaled by the catalog's
		// size then (S0) and now (S1), so one row more is not a new start (Argus V7f, Rook 5276) and a catalog much smaller
		// may try. At least 1.1 times its peak (Rook 5249 3); and when it ran out of memory, more than the limit, as the
		// peak does not count the allocation that failed (pg1: 231 MB at 256M, Rook t9, t11). A time-out, a database error
		// or a stale lock say nothing about memory. A higher limit is another key: the estimate decides there.
		$same  = null !== $state && $state['key'] === $key;
		$peak  = $same ? $state['peak'] : 0;
		$oom   = $same && false !== strpos( $state['error'], 'Allowed memory size' ) ? $state['error'] : '';
		$size0 = $same && $state['size0'] > 0 ? $state['size0'] : 0;
		$scale = $size0 > 0 ? $size / $size0 : 1;
		if ( $peak > 0 ) {
			$total = max( $total, (int) ceil( $peak * 1.1 * $scale ) );
		}
		// The limit it died at is scaled down only for a catalog much smaller (S1 <= 0.9 x S0, Rook 5298): a few bytes
		// less would bring it below the limit, an attempt and a 500 (Argus r3).
		if ( '' !== $oom && $limit > 0 ) {
			$whole = $size0 <= 0 || 10 * $size > 9 * $size0;
			$total = max( $total, (int) ceil( ( $limit + 1 ) * ( $whole ? max( 1, $scale ) : $scale ) ) );
		}
		// NEED as the owner sets it (Norman M, Rook 5249 1): a memory limit, up to a multiple of 64 MB.
		$need = (int) ( ceil( $total / self::NEED_STEP ) * self::NEED_STEP );
		if ( $limit >= 0 && $total > $limit ) {
			$this->put_step( 'memory', $key, $print, $rule, $shown, $need, $limit, $oom, $peak, $size0, $keep );
			$this->step_result = 'memory';
			return -1;
		}
		// It would fit, but not in this worker now: the blocks it kept from an earlier request (real memory) leave too little
		// room for the big allocations, which PHP takes outside them (Argus GEH, Rook t4: at 30,900 rows a worker at real
		// 204 MB and in use 8.4 died at 240). Not tried here and nothing kept: the next request tries; a retry stays.
		if ( $limit > 0 && memory_get_usage( true ) + $big > $limit ) {
			$this->step_result = 'later';
			return -1;
		}
		if ( ! $this->lock( $key, $print, $rule, $shown, $need, $limit ) ) {
			$this->step_result = 'busy';
			return -1;
		}
		$this->step = array( $key, $print, $rule, $shown, $need, $limit, $size, $keep );
		if ( ! self::$step_shutdown ) {
			self::$step_shutdown = true;
			register_shutdown_function( array( __CLASS__, 'on_step_shutdown' ) );
		}
		$this->step_reserve = str_repeat( ' ', 262144 ); // room for the shutdown to write 'died' after a memory error
		try {
			// The value and its hash in one read, both from the database (Rook 5246 Q4). One full copy at a time where it
			// can be (Rook 5237 (4)): wpdb keeps its last result, so the text would stay beside the array; flushed.
			CX_Sidrena_Archive::no_db_cache();
			$hash     = self::db_hash( 'option_value' );
			$suppress = $wpdb->suppress_errors( true );
			$got      = $wpdb->get_row( $wpdb->prepare( "SELECT option_value, {$hash} FROM {$wpdb->options} WHERE option_name = %s", self::OPTION_KEY ), ARRAY_N ); // phpcs:ignore WordPress.DB
			$wpdb->suppress_errors( $suppress );
			$err = self::short_error( (string) $wpdb->last_error );
			$wpdb->flush();
			if ( null === $got && '' !== $err ) {
				// Not read (its packet size, for one): never taken for an empty catalog, which would move every row.
				$this->put_step( 'died', $key, $print, $rule, $shown, $need, $limit, $err, 0, $size, $keep );
				$this->step_result = 'died';
				return -1;
			}
			$raw    = is_array( $got ) ? (string) $got[0] : null;
			$sha    = is_array( $got ) ? (string) $got[1] : '';
			$got    = null;
			$stored = null === $raw ? array() : maybe_unserialize( $raw );
			$raw    = null;
			$stored = is_array( $stored ) ? $stored : array();
			$given  = array();
			$follow = 0;
			foreach ( $stored as $i => $row ) {
				$clean = is_array( $row ) ? $this->sanitize_row( $row, false ) : null;
				if ( null === $clean || '' === $clean['id'] || 'usluga' === $clean['vrsta'] || '' !== $clean['sidrena_datum'] ) {
					continue;
				}
				if ( '' === $clean['sidrena_cijena'] || '' === $shown ) {
					++$follow; // shows the new date
					continue;
				}
				$stored[ $i ]['sidrena_datum'] = $shown;
				$given[ $i ]                   = $clean['id'];
			}
			if ( $given ) {
				$done = $this->swap_catalog( $stored, $sha );
				if ( true !== $done ) {
					if ( 'changed' === $done ) {
						$this->step_result = 'changed'; // written meanwhile (a save, an import): never over it; next request
					} else {
						// The database did not take it (an error, its packet size, or no row changed under the same hash):
						// kept, not repeated by itself (Rook 5246 Q3).
						$this->put_step( 'died', $key, $print, $rule, $shown, $need, $limit, $done, 0, $size, $keep );
						$this->step_result = 'died';
					}
					return -1;
				}
				$this->forget_cached_catalog();
				CX_Sidrena_History::with(
					array( 'type' => 'dates' ),
					function () use ( $stored, $given ) {
						foreach ( array_chunk( $given, CX_Sidrena_History::CHUNK, true ) as $part ) {
							$old = array();
							$new = array();
							foreach ( $part as $i => $id ) {
								$item = $this->history_item( $stored[ $i ] );
								$new[] = $item;
								$item['sidrena_datum'] = '';
								$old[] = $item;
							}
							CX_Sidrena_History::record_catalog( $old, $new, array_fill_keys( array_values( $part ), true ) );
						}
					}
				);
			}
			if ( $follow > 0 && class_exists( 'CX_Sidrena_Export' ) ) {
				CX_Sidrena_Export::instance()->queue_public_xml(); // rows without a bazna show the new date
			}
			// Last (Rook t8): until here every row shows the date it showed.
			update_option( self::BASE_OPTION, $rule, true );
			$this->clear_step();
			$this->step_result = 'done';
		} catch ( Throwable $e ) {
			// Never the request's end (Rook 5237 (1)): kept as an attempt that did not finish. The catalog is written
			// whole or not at all; its history may then be partial (a known limit, docs/changes/CX-SID-136.md).
			$this->put_step( 'died', $key, $print, $rule, $shown, $need, $limit, $e->getMessage(), 0, $size, $keep );
			$this->step_result = 'died';
			return -1;
		} finally {
			// Every way out but a fatal error (on_step_shutdown() then).
			$this->step_reserve = null;
			$this->step         = null;
			$this->unlock();
		}

		return count( $given );
	}

	/**
	 * The compare-and-swap of the stored catalog (Rook 5244 a, 5246): one UPDATE against the hash the database gave with
	 * the value that was read. Nothing is read back. The query is built by hand, not by prepare(), which would hold the
	 * value, its escaped copy and the query at once; errors are not printed (wpdb would print and log the whole query).
	 *
	 * @param array<int, mixed> $stored The rows to write.
	 * @param string            $sha    SHA2(option_value, 256) as read.
	 * @return true|string True when written; 'changed' when someone wrote meanwhile (the database's hash differs now);
	 *                     else what went wrong (the database's error, or 'cas' for no row changed under the same hash).
	 */
	private function swap_catalog( $stored, $sha ) {
		global $wpdb;
		$sql      = "UPDATE {$wpdb->options} SET option_value = '" . esc_sql( maybe_serialize( $stored ) ) . "' WHERE option_name = '" . esc_sql( self::OPTION_KEY ) . "' AND " . self::db_hash( 'option_value' ) . " = '" . esc_sql( $sha ) . "'";
		$errors   = isset( $GLOBALS['EZSQL_ERROR'] ) && is_array( $GLOBALS['EZSQL_ERROR'] ) ? count( $GLOBALS['EZSQL_ERROR'] ) : 0;
		$suppress = $wpdb->suppress_errors( true );
		$done     = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB
		$wpdb->suppress_errors( $suppress );
		$sql = null;
		$err = self::short_error( (string) $wpdb->last_error );
		$wpdb->flush(); // its last query is the catalog's text too
		if ( isset( $GLOBALS['EZSQL_ERROR'] ) && is_array( $GLOBALS['EZSQL_ERROR'] ) && count( $GLOBALS['EZSQL_ERROR'] ) > $errors ) {
			array_splice( $GLOBALS['EZSQL_ERROR'], $errors ); // wpdb keeps every failed query, this one is the catalog
		}
		if ( 1 === (int) $done ) {
			return true;
		}
		if ( false === $done ) {
			return '' !== $err ? $err : 'error';
		}
		CX_Sidrena_Archive::no_db_cache();
		$now = $wpdb->get_var( $wpdb->prepare( 'SELECT ' . self::db_hash( 'option_value' ) . " FROM {$wpdb->options} WHERE option_name = %s", self::OPTION_KEY ) ); // phpcs:ignore WordPress.DB

		return (string) $now !== $sha ? 'changed' : 'cas';
	}

	/**
	 * The database's hash of a column, for the compare-and-swap: SHA2(…, 256) of its bytes as stored (Rook 5246 Q4). The
	 * SQLite Database Integration (WordPress Playground, some hosts) has no SHA2, only MD5, computed there as well; the
	 * read and the write use the same one, so the comparison stays the database's.
	 *
	 * @param string $column Column.
	 * @return string SQL.
	 */
	private static function db_hash( $column ) {
		return defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE ? "MD5({$column})" : "SHA2({$column}, 256)";
	}

	/**
	 * A database error as the step keeps it: text only, short (some drivers give HTML with the query in it).
	 *
	 * @param string $error The error.
	 * @return string
	 */
	private static function short_error( $error ) {
		return substr( trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $error ) ) ), 0, 300 );
	}

	/**
	 * How the last reconcile_base() of this request ended (the button's answer): done | memory | died | busy | later | changed.
	 *
	 * @return string
	 */
	public function step_result() {
		return $this->step_result;
	}

	/**
	 * Whether a base date step is at work in another request right now (its lock is younger than 5 minutes).
	 *
	 * @return bool
	 */
	public function step_running() {
		$held = $this->lock_row();

		return null !== $held && (int) explode( "\n", $held )[0] > time() - self::LOCK_STALE;
	}

	/**
	 * The lock row as stored, past every cache, or null.
	 *
	 * @return string|null
	 */
	private function lock_row() {
		global $wpdb;
		CX_Sidrena_Archive::no_db_cache();
		$held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::BASE_OPTION . '.lock' ) ); // phpcs:ignore WordPress.DB

		return is_string( $held ) ? $held : null;
	}

	/**
	 * The stored catalog's size in bytes, read in the database (the catalog is not loaded for it).
	 *
	 * @return int
	 */
	private function stored_size() {
		global $wpdb;
		CX_Sidrena_Archive::no_db_cache();

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT LENGTH(option_value) FROM {$wpdb->options} WHERE option_name = %s", self::OPTION_KEY ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * After the compare-and-swap, which went past update_option(): the next read, here and in a persistent object cache
	 * (Rook 5244 c), is the frozen catalog.
	 */
	private function forget_cached_catalog() {
		$this->cached_all  = null;
		$this->status_rows = null;
		$this->status_bad  = null;
		wp_cache_delete( self::OPTION_KEY, 'options' );
		$all = wp_cache_get( 'alloptions', 'options' );
		if ( is_array( $all ) && isset( $all[ self::OPTION_KEY ] ) ) { // a catalog stored autoloaded by an older version
			unset( $all[ self::OPTION_KEY ] );
			wp_cache_set( 'alloptions', $all, 'options' );
		}
	}

	/**
	 * The step's state (STEP_OPTION), or null when nothing waits. need and have are memory limits in bytes (Norman M):
	 * need the one the step would go through with, have the one it had.
	 *
	 * size0 is the catalog's size when an attempt died (0: unknown), retry the time "Try again" was clicked (0: none).
	 *
	 * @return array{status: string, key: string, print: string, date: string, from: string, shown: string, need: int, have: int, at: int, peak: int, error: string, size0: int, retry: int}|null
	 */
	public function step_state() {
		$s = get_option( self::STEP_OPTION, false );
		if ( ! is_array( $s ) || ! isset( $s['status'], $s['key'], $s['print'] ) || ! in_array( $s['status'], array( 'memory', 'died' ), true ) ) {
			return null;
		}

		return array(
			'status' => (string) $s['status'],
			'key'    => (string) $s['key'],
			'print'  => (string) $s['print'],
			'date'   => isset( $s['date'] ) ? (string) $s['date'] : '',
			'from'   => isset( $s['from'] ) && 'dates' === $s['from'] ? 'dates' : 'settings',
			'shown'  => isset( $s['shown'] ) ? (string) $s['shown'] : '',
			'need'   => isset( $s['need'] ) ? (int) $s['need'] : 0,
			'have'   => isset( $s['have'] ) ? (int) $s['have'] : 0,
			'at'     => isset( $s['at'] ) ? (int) $s['at'] : 0,
			'peak'   => isset( $s['peak'] ) ? (int) $s['peak'] : 0,
			'error'  => isset( $s['error'] ) ? (string) $s['error'] : '',
			'size0'  => isset( $s['size0'] ) ? (int) $s['size0'] : 0,
			'retry'  => isset( $s['retry'] ) ? (int) $s['retry'] : 0,
		);
	}

	/**
	 * Keep why the step took no new base.
	 *
	 * @param string                            $status memory | died.
	 * @param string                            $key    The base, the date shown and the memory limit.
	 * @param string                            $print  $key and the catalog's size.
	 * @param array{date: string, from: string} $rule   The base it would take.
	 * @param string                            $shown  The date the rows show.
	 * @param int                               $need   The memory limit it would go through with (bytes).
	 * @param int                               $have   The memory limit it had (bytes; -1: none).
	 * @param string                            $error  What stopped it, when known.
	 * @param int                               $peak   Peak memory, when known.
	 * @param int                               $size0  The catalog's size when an attempt died (0: unknown).
	 * @param int                               $retry  A "Try again" not taken yet (its time; 0: none).
	 */
	private function put_step( $status, $key, $print, $rule, $shown, $need, $have, $error = '', $peak = 0, $size0 = 0, $retry = 0 ) {
		update_option(
			self::STEP_OPTION,
			array(
				'status' => $status,
				'key'    => $key,
				'print'  => $print,
				'date'   => $rule['date'],
				'from'   => $rule['from'],
				'shown'  => $shown,
				'need'   => (int) $need,
				'have'   => (int) $have,
				'at'     => time(),
				'peak'   => (int) $peak,
				'error'  => substr( $error, 0, 300 ),
				'size0'  => (int) $size0,
				'retry'  => (int) $retry,
			),
			true
		);
	}

	/**
	 * The memory this request holds, for the step's guard (CX-SID-136 return 2, Rook 5288): what is in use, up to 2 MiB,
	 * plus 2 MiB, not PHP's real figure. A PHP-FPM worker keeps the memory blocks of its previous request for the next one
	 * and memory_get_usage( true ) counts them (pg1, PHP 8.4: real 74 MB, in use 1.5 MB at the start of an admin page
	 * after Status; gc_mem_caches() does not release them, php-wasm 8.4 too), so the guard refused what fitted (Argus
	 * B2). Those blocks are used again before PHP takes more, so they do not count against the limit. STEP_FACTOR is the
	 * real peak's growth over this figure: at most 10.9 on a fresh worker, 13.1 on a reused one (k/out-2, k/out-3).
	 *
	 * @return int Bytes.
	 */
	private static function in_use() {
		return (int) ( ceil( memory_get_usage( false ) / 2097152 ) * 2097152 ) + 2097152;
	}

	/**
	 * "Try again" clicked (CX-SID-136 return 2): the next ordinary admin request tries once (reconcile_base()). Nothing when
	 * nothing waits or a step is at work right now (Rc: the click does nothing then).
	 *
	 * @return bool A retry is asked.
	 */
	public function ask_retry() {
		$s = get_option( self::STEP_OPTION, false );
		if ( ! is_array( $s ) || null === $this->step_state() || $this->step_running() ) {
			return false;
		}
		$s['retry'] = time();
		update_option( self::STEP_OPTION, $s, true );

		return true;
	}

	/**
	 * Nothing waits.
	 */
	private function clear_step() {
		if ( false !== get_option( self::STEP_OPTION, false ) ) {
			delete_option( self::STEP_OPTION );
		}
	}

	/**
	 * The request ended while the step was at it (a fatal error: memory, time): kept as 'died', the lock released.
	 */
	public static function on_step_shutdown() {
		$self = self::instance();
		if ( null === $self->step ) {
			return;
		}
		$self->step_reserve = null;
		list( $key, $print, $rule, $shown, $need, $have, $size, $keep ) = $self->step;
		$self->step = null;
		$e          = error_get_last();
		$self->put_step( 'died', $key, $print, $rule, $shown, $need, $have, is_array( $e ) ? (string) $e['message'] : '', memory_get_peak_usage( true ), $size, $keep );
		$self->unlock();
	}

	/**
	 * One reconcile_base() at a time (as CX_Sidrena_Dates::lock(): a row in the options table, INSERT IGNORE lets one
	 * request win). The row says when and for what, so a request that finds it stale can keep it as 'died'.
	 *
	 * @param string                            $key   The step's key.
	 * @param string                            $print The step's print.
	 * @param array{date: string, from: string} $rule  The base it would take.
	 * @param string                            $shown The date the rows show.
	 * @param int                               $need  The memory limit it goes with.
	 * @param int                               $have  The memory limit it has.
	 * @return bool
	 */
	private function lock( $key, $print, $rule, $shown, $need, $have ) {
		global $wpdb;
		$value    = implode( "\n", array( time(), $key, $print, $rule['date'], $rule['from'], $shown, (int) $need, (int) $have ) );
		$suppress = $wpdb->suppress_errors( true );
		$ins      = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", self::BASE_OPTION . '.lock', $value ) ); // phpcs:ignore WordPress.DB
		$wpdb->suppress_errors( $suppress );

		return (bool) $ins;
	}

	/**
	 * Release reconcile_base()'s lock.
	 */
	private function unlock() {
		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => self::BASE_OPTION . '.lock' ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Trailing period on a Croatian date, or empty.
	 *
	 * @param mixed $date Raw.
	 * @return string
	 */
	public function normalize_date( $date ) {
		return CX_Sidrena_Money::normalize_date( $date );
	}

	/**
	 * Whether a catalog row belongs on the webshop feed.
	 *
	 * Empty poslovnica, unless the row id is assigned to a physical outlet.
	 *
	 * @param array<string, string> $row           Row.
	 * @param array<string, bool>   $assigned_ids  Catalog ids picked on outlet cards.
	 * @return bool
	 */
	public function belongs_to_webshop( $row, $assigned_ids = array() ) {
		if ( '' !== $this->row_poslovnica( $row ) ) {
			return false;
		}

		$id = isset( $row['id'] ) ? (string) $row['id'] : '';
		if ( '' !== $id && isset( $assigned_ids[ $id ] ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Whether a catalog row belongs on one outlet feed.
	 *
	 * @param array<string, string> $row          Row.
	 * @param string                $oznaka       Outlet code.
	 * @param array<string, bool>   $assigned_ids Ids picked on that outlet card.
	 * @return bool
	 */
	public function belongs_to_outlet( $row, $oznaka, $assigned_ids = array() ) {
		$oznaka = CX_Sidrena_Settings::instance()->normalize_oznaka( $oznaka );
		if ( '' === $oznaka ) {
			return $this->belongs_to_webshop( $row, $assigned_ids );
		}

		if ( $this->row_poslovnica( $row ) === $oznaka ) {
			return true;
		}

		$id = isset( $row['id'] ) ? (string) $row['id'] : '';

		return '' !== $id && isset( $assigned_ids[ $id ] ) && '' === $this->row_poslovnica( $row );
	}

	/**
	 * In which price lists a manual row is, for its price history (CX-SID-237): the rule the build uses
	 * (collect_rows_now(), belongs_to_webshop(), belongs_to_outlet()), worked out once for the places as they are now.
	 * The answer for a row is what the history's poslovnica column gets:
	 * - a row with its own poslovnica: that field, as before (it is in that place's list only);
	 * - without WooCommerce, a row of the webshop picked on a place's card, or a row of the webshop while a place has all
	 *   of the webshop's rows (dodjela 'svi'): those places' codes in the places' order, separated by commas, with
	 *   'webshop' first when the row is also in the webshop's list (a code is never 'webshop': normalize_oznaka());
	 * - otherwise (only the webshop's list; with WooCommerce, where a place picks WooCommerce products and a manual row
	 *   is a place's only by its own field, CX-SID-74 N2; one price list for all places, CX-SID-113): the field, as before.
	 * At most 191 characters, the column's size: whole codes only, the rest counted as ",+N".
	 *
	 * @return callable(array<string, string>): string
	 */
	public function history_lists() {
		$field = static function ( $row ) {
			return isset( $row['poslovnica'] ) ? (string) $row['poslovnica'] : '';
		};
		if ( CX_Sidrena_Plugin::woocommerce_active() || ! class_exists( 'CX_Sidrena_Poslovnice' ) || CX_Sidrena_Settings::instance()->is_isti_cjenik() ) {
			return $field;
		}
		$places   = CX_Sidrena_Poslovnice::instance();
		$ids      = static function ( $list ) {
			$out = array();
			foreach ( (array) $list as $id ) {
				$id = preg_replace( '/\D/', '', (string) $id );
				if ( is_string( $id ) && '' !== $id ) {
					$out[ $id ] = true;
				}
			}
			return $out;
		};
		$taken = $ids( array_keys( $places->assigned_ids_lookup() ) ); // picked on a card: off the webshop's list
		$cards = array();
		foreach ( $places->all() as $place ) {
			$code = CX_Sidrena_Settings::instance()->normalize_oznaka( isset( $place['oznaka'] ) ? $place['oznaka'] : '' );
			if ( '' !== $code ) {
				$cards[] = array( $code, 'svi' === $places->dodjela( $place ), $ids( isset( $place['products'] ) ? $place['products'] : array() ) );
			}
		}
		$self = $this;

		return static function ( $row ) use ( $self, $field, $taken, $cards ) {
			if ( ! is_array( $row ) || '' !== $self->row_poslovnica( $row ) ) {
				return $field( $row );
			}
			$id    = isset( $row['id'] ) ? (string) preg_replace( '/\D/', '', (string) $row['id'] ) : '';
			$web   = $self->belongs_to_webshop( $row, $taken );
			$codes = array();
			foreach ( $cards as $card ) {
				if ( $card[1] ? $web : ( '' !== $id && isset( $card[2][ $id ] ) ) ) {
					$codes[] = $card[0];
				}
			}
			if ( ! $codes ) {
				return $field( $row );
			}
			if ( $web ) {
				array_unshift( $codes, 'webshop' );
			}

			return self::codes_within( $codes, 191 );
		};
	}

	/**
	 * Codes joined by commas within $max characters: whole codes only, those left out counted as ",+N" (CX-SID-237).
	 *
	 * @param array<int, string> $codes Codes.
	 * @param int                $max   Characters.
	 * @return string
	 */
	public static function codes_within( $codes, $max ) {
		$all = implode( ',', $codes );
		if ( strlen( $all ) <= $max ) {
			return $all;
		}
		for ( $keep = count( $codes ) - 1; $keep >= 0; $keep-- ) {
			$text = implode( ',', array_slice( $codes, 0, $keep ) );
			$text = ( '' === $text ? '' : $text . ',' ) . '+' . ( count( $codes ) - $keep );
			if ( strlen( $text ) <= $max ) {
				return $text;
			}
		}

		return '+' . count( $codes );
	}

	/**
	 * Catalog rows for one public feed.
	 *
	 * @param bool               $missing_only Empty sidrena only.
	 * @param bool               $public       Public columns.
	 * @param string|null        $oznaka       null = all, '' = webshop, code = outlet.
	 * @param array<int, string> $assigned_ids Outlet picker ids.
	 * @return array<int, array<string, string>>
	 */
	public function to_export_rows_for( $missing_only, $public, $oznaka, $assigned_ids = array() ) {
		$lookup = array();
		foreach ( $assigned_ids as $id ) {
			$id = preg_replace( '/\D/', '', (string) $id );
			if ( is_string( $id ) && '' !== $id ) {
				$lookup[ $id ] = true;
			}
		}

		$out = array();
		foreach ( $this->to_export_rows( $missing_only, $public ) as $row ) {
			if ( null === $oznaka ) {
				$out[] = $row;
				continue;
			}

			$match = ( '' === $oznaka )
				? $this->belongs_to_webshop( $row, $lookup )
				: $this->belongs_to_outlet( $row, $oznaka, $lookup );
			if ( $match ) {
				$out[] = $row;
			}
		}

		return $out;
	}

	/**
	 * Legal price columns for one manual row. Sale price wins; empty override becomes "akcija".
	 *
	 * @param array<string, string> $row Stored row.
	 * @return array<string, string>
	 */
	public function public_price_fields( $row ) {
		$sale     = isset( $row['cijena_akcijska'] ) ? trim( (string) $row['cijena_akcijska'] ) : '';
		$regular  = isset( $row['cijena_redovna'] ) ? (string) $row['cijena_redovna'] : '';
		$on_sale  = '' !== $sale;
		$override = isset( $row['naziv_posebnog_oblika'] ) ? trim( (string) $row['naziv_posebnog_oblika'] ) : '';

		return array(
			'maloprodajna_cijena'    => $on_sale ? $sale : $regular,
			'naziv_posebnog_oblika'  => $on_sale ? ( '' !== $override ? $override : 'akcija' ) : '',
			'jedinica_mjere'         => isset( $row['jedinica_mjere'] ) ? (string) $row['jedinica_mjere'] : '',
			'cijena_jedinice_mjere'  => isset( $row['cijena_jedinice_mjere'] ) ? (string) $row['cijena_jedinice_mjere'] : '',
		);
	}

	/**
	 * Legal availability flag stored on a catalog row.
	 *
	 * @param mixed $value Raw value.
	 * @return string dostupno|nedostupno
	 */
	public function normalize_dostupnost( $value ) {
		return CX_Sidrena_Money::normalize_dostupnost( $value );
	}

	/**
	 * Next unused numeric id: above every row being saved, every row stored before the save (one deleted in it too) and
	 * every manual row the price history names (CX-SID-238).
	 *
	 * @param array<int, array<string, string>> $rows   Rows.
	 * @param array<int, array<string, string>> $stored The rows stored before the save.
	 * @return int
	 */
	private function next_id( $rows, $stored = array() ) {
		$max = 0;
		foreach ( array_merge( $rows, $stored ) as $row ) {
			$id = isset( $row['id'] ) ? (int) $row['id'] : 0;
			if ( $id > $max ) {
				$max = $id;
			}
		}

		// CX-SID-238: an id the manual rows' history has is never given again, so 'history d<id>' never mixes two rows
		// (the history stays after uninstall and purge, the catalog does not). Any such id counts, however far above the
		// catalog: a row made before 135 has no history, so the gap says nothing (Argus MUST-1/2, Rook 5693). Only an id
		// that is not a whole number up to HISTORY_ID_LIMIT is not used: the rule above, and a line in the PHP log.
		$hist = class_exists( 'CX_Sidrena_History' ) ? CX_Sidrena_History::catalog_max_item() : null;
		if ( null !== $hist ) {
			$digits = ltrim( $hist, '0' );
			if ( ! preg_match( '/^\d+$/', $hist ) || strlen( $digits ) > 10 || (int) $digits > self::HISTORY_ID_LIMIT ) {
				error_log( sprintf( 'CX Sidrena: the manual rows history names id %s, above %d; new rows start at %d.', substr( $hist, 0, 40 ), self::HISTORY_ID_LIMIT, $max + 1 ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			} elseif ( (int) $digits > $max ) {
				$max = (int) $digits;
			}
		}

		return $max + 1;
	}
}
