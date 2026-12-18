<?php

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/data/class-data-store.php';
require_once __DIR__ . '/data/class-data-transfer.php';

class CX_Sidrena_Catalog {

	const OPTION_KEY = 'cx_sidrena_catalog';

	const BASE_OPTION = 'cx_sidrena_catalog_base';

	const STEP_OPTION = 'cx_sidrena_catalog_base_step';

	const STEP_FACTOR = 15.0;

	const BIG_FACTOR = 8.2;

	const NEED_STEP = 67108864;

	const LOCK_STALE = 300;

	const HISTORY_ID_LIMIT = 2147483646;

	const RETRY_TTL = 900;

	const SERVICE_FROM = '10.09.2026.';

	const TEXT_FIELDS = array( 'naziv', 'sku', 'marka', 'naziv_posebnog_oblika', 'jedinica_mjere' );

	private $step = null;

	private $step_reserve = null;

	private $step_result = '';

	private static $step_shutdown = false;

	private static $instance = null;

	private $batch = null;

	private $cached_all = null;

	private $status_rows = null;

	private $status_bad = null;

	private $last_upsert = array();

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function get( $id ) {
		$wanted = preg_replace( '/\D/', '', (string) $id );
		if ( '' === $wanted || ! is_string( $wanted ) ) {
			return null;
		}

		foreach ( $this->all() as $candidate ) {
			if ( isset( $candidate['id'] ) && $wanted === (string) $candidate['id'] ) {
				return $candidate;
			}
		}

		return null;
	}

	public function all() {
		$rows = $this->cached_all;
		if ( ! is_array( $rows ) ) {
			$read             = CX_Sidrena_Data_Store::stored( 'catalog', true );
			$rows             = $this->rows_from( $read['value'] );
			$this->cached_all = $rows;
		}

		return $rows;
	}

	public function choices() {
		$out  = array();
		$take = static function ( $rows ) use ( &$out ) {
			foreach ( $rows as $row ) {
				$choice_id = $row['id'];
				$label     = '' !== $row['sku'] ? $row['naziv'] . ' (' . $row['sku'] . ')' : $row['naziv'];
				$out[]     = array( 'id' => $choice_id, 'label' => $label );
			}
		};
		$need = array( 'id', 'naziv', 'sku', 'url', 'cijena_redovna', 'cijena_akcijska', 'sidrena_cijena', 'tekst' );
		$read = ! is_array( $this->cached_all ) && CX_Sidrena_Data_Store::each_block(
			'catalog',
			$need,
			function ( $block ) use ( $take ) {
				$take( $this->rows_from( $block ) );
			}
		);
		if ( ! $read ) {
			$out = array();
			$take( $this->all() );
		}

		return $out;
	}

	public function place_names() {
		$out  = array();
		$take = function ( $rows ) use ( &$out ) {
			foreach ( $rows as $row ) {
				$out[] = array( $this->row_poslovnica( $row ), (string) $row['naziv'] );
			}
		};
		$need = array( 'id', 'naziv', 'sku', 'url', 'cijena_redovna', 'cijena_akcijska', 'sidrena_cijena', 'tekst', 'poslovnica' );
		$read = ! is_array( $this->cached_all ) && CX_Sidrena_Data_Store::each_block(
			'catalog',
			$need,
			function ( $block ) use ( $take ) {
				$take( $this->rows_from( $block ) );
			}
		);
		if ( ! $read ) {
			$out = array();
			$take( $this->all() );
		}

		return $out;
	}

	private function rows_from( $stored ) {
		$out = array();
		if ( ! is_array( $stored ) ) {
			return $out;
		}

		foreach ( $stored as $raw ) {
			$kept = is_array( $raw ) ? $this->sanitize_row( $raw, false ) : null;
			if ( null === $kept ) {
				continue;
			}
			$out[] = empty( $raw['tekst'] ) ? $this->legacy_text_fields( $kept ) : $kept;
		}

		return $out;
	}

	public function stored_state() {
		$read = CX_Sidrena_Data_Store::stored( 'catalog' );

		return array(
			'rows' => $this->rows_from( $read['value'] ),
			'sha'  => $read['sha'],
		);
	}

	public function stored_sha() {
		return CX_Sidrena_Data_Store::sha( 'catalog' );
	}

	private function history_state() {
		$stored = CX_Sidrena_Data_Store::stored( 'catalog' )['value'];
		$out    = array();
		foreach ( is_array( $stored ) ? $stored : array() as $row ) {
			$item = is_array( $row ) ? $this->history_item( $row ) : null;
			if ( is_array( $item ) ) {
				$out[ count( $out ) ] = $item;
			}
		}

		return $out;
	}

	private function history_item( $row ) {
		$tidy = $this->sanitize_row( $row, false );
		if ( null === $tidy || '' === $tidy['id'] ) {
			return null;
		}
		$item = array(
			'id'         => $tidy['id'],
			'naziv'      => empty( $row['tekst'] ) ? CX_Sidrena_Money::legacy_text( $tidy['naziv'] ) : $tidy['naziv'],
			'poslovnica' => $tidy['poslovnica'],
		);
		foreach ( CX_Sidrena_History::CATALOG_KEYS as $field ) {
			$item[ $field ] = $tidy[ $field ];
		}

		return $item;
	}

	public function save( $rows, $queue = true ) {
		$kept  = array();
		$given = array();
		foreach ( is_array( $rows ) ? $rows : array() as $one ) {
			$clean = is_array( $one ) ? $this->sanitize_row( $one, true ) : null;
			if ( null === $clean ) {
				continue;
			}
			if ( '' !== $clean['id'] ) {
				if ( array_key_exists( $clean['id'], $given ) ) {
					$clean['id'] = '';
				} else {
					$given[ $clean['id'] ] = true;
				}
			}
			$kept[] = $clean;
		}
		$kept = $this->service_rules( $kept );

		$before = $this->history_state();
		$number = 0;
		foreach ( array_keys( $kept ) as $at ) {
			if ( '' !== $kept[ $at ]['id'] ) {
				continue;
			}
			$number            = $number > 0 ? $number + 1 : $this->next_id( $kept, $before );
			$kept[ $at ]['id'] = (string) $number;
		}

		CX_Sidrena_Data_Store::write( 'catalog', $kept );
		$this->cached_all = $kept;
		if ( CX_Sidrena_Data_Store::holds( 'catalog', serialize( $kept ) ) ) {
			CX_Sidrena_History::record_catalog( $before, $kept, $given );
		}
		$build = $queue && class_exists( 'CX_Sidrena_Export' ) ? CX_Sidrena_Export::instance() : null;
		if ( null !== $build ) {
			$build->queue_public_xml();
		}

		return $kept;
	}

	private function service_rules( $rows ) {
		$stored = array();
		$saved  = $this->all();
		foreach ( $saved as $one ) {
			if ( isset( $one['id'] ) && '' !== $one['id'] ) {
				$stored[ $one['id'] ] = $one;
			}
		}
		unset( $saved, $one );
		$today = CX_Sidrena_Archive::legal_date( 'd.m.Y.' );

		foreach ( $rows as $i => $row ) {
			$before = ( '' !== $row['id'] && isset( $stored[ $row['id'] ] ) ) ? $stored[ $row['id'] ] : null;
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
				$own                  = '';
				$row['sidrena_datum'] = '';
			}
			if ( null === $before && 'da' !== $row['od_prije'] && '' === $own ) {
				if ( '' === $row['sidrena_cijena'] || $this->same_amount( $row['sidrena_cijena'], $row['cijena_redovna'] ) ) {
					$row['dodano']         = $today;
					$row['sidrena_cijena'] = $row['cijena_redovna'];
					$row['bazna_auto']     = 'yes';
				} else {
					$row['od_prije'] = 'da';
				}
			} elseif ( null === $before && '' === $row['dodano'] && 'da' !== $row['od_prije'] && '' !== $own ) {
				$row['od_prije'] = 'da';
			} elseif ( null !== $before && 'yes' === $row['bazna_auto'] && $today === $row['dodano'] && '' === $own ) {
				if ( $this->same_amount( $row['sidrena_cijena'], $before['sidrena_cijena'] ) || '' === $row['sidrena_cijena'] ) {
					$row['sidrena_cijena'] = $row['cijena_redovna'];
				} elseif ( ! $this->same_amount( $row['sidrena_cijena'], $row['cijena_redovna'] ) ) {
					$row['bazna_auto'] = '';
					$row['dodano']     = '';
					$row['od_prije']   = 'da';
				}
			} elseif ( null !== $before && 'yes' === $row['bazna_auto'] && ! $this->same_amount( $row['sidrena_cijena'], $before['sidrena_cijena'] ) ) {
				$row['bazna_auto'] = '';
			}
			$rows[ $i ] = $row;
		}

		return $rows;
	}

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

		$has_bazna = '' !== $bazna;
		$has_date  = '' !== $date;
		if ( $has_date ) {
			$reason = $has_bazna ? '' : 'no_bazna';
		} else {
			$reason = $has_bazna ? 'no_date' : 'neither';
		}

		return array(
			'publish' => '' === $reason,
			'date'    => $date,
			'reason'  => $reason,
		);
	}

	public function is_public_row( $row ) {
		return 'usluga' !== $this->row_vrsta( $row ) || $this->service_state( $row )['publish'];
	}

	public function goods_without_bazna() {
		return count( array_filter( $this->all(), array( $this, 'is_goods_without_bazna' ) ) );
	}

	public function is_goods_without_bazna( $row ) {
		return 'usluga' !== $this->row_vrsta( $row ) && '' === trim( isset( $row['sidrena_cijena'] ) ? (string) $row['sidrena_cijena'] : '' );
	}

	public function unpublished_services() {
		$out = array();
		foreach ( $this->status_rows() as $row ) {
			if ( 'usluga' !== $this->row_vrsta( $row ) ) {
				continue;
			}
			$state = $this->service_state( $row );
			if ( $state['publish'] ) {
				continue;
			}
			$shown = '' === $state['date'] ? $this->normalize_date( $row['sidrena_datum'] ) : $state['date'];
			$out[] = array( 'naziv' => $row['naziv'], 'reason' => $state['reason'], 'date' => $shown, 'id' => $row['id'] );
		}

		return $out;
	}

	public function bad_dates() {
		if ( is_array( $this->cached_all ) ) {
			$bad = array( 'count' => 0, 'first' => array() );
			foreach ( $this->cached_all as $row ) {
				$this->add_bad_date( $bad, $row );
			}

			return $bad;
		}
		$this->status_rows();

		return $this->status_bad;
	}

	private function add_bad_date( &$bad, $row ) {
		if ( CX_Sidrena_Money::is_real_date( $row['sidrena_datum'] ) || ! $this->is_public_row( $row ) ) {
			return;
		}
		++$bad['count'];
		if ( count( $bad['first'] ) >= 4 ) {
			return;
		}
		$kind           = $this->row_vrsta( $row );
		$bad['first'][] = array( 'naziv' => $row['naziv'], 'vrsta' => $kind, 'date' => rtrim( $row['sidrena_datum'], '.' ), 'id' => $row['id'] );
	}

	private function status_rows() {
		if ( is_array( $this->cached_all ) ) {
			$loaded = $this->cached_all;
			return $loaded;
		}
		if ( null !== $this->status_rows ) {
			return $this->status_rows;
		}
		$stored = CX_Sidrena_Data_Store::stored( 'catalog' )['value'];
		$keep   = array();
		$bad    = array( 'count' => 0, 'first' => array() );
		foreach ( is_array( $stored ) ? $stored : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$service = 'usluga' === $this->row_vrsta( $row );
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

	private function later_date( $a, $b ) {
		return self::ymd( $a ) >= self::ymd( $b ) ? $this->normalize_date( $a ) : $this->normalize_date( $b );
	}

	public static function ymd( $date ) {
		if ( preg_match( '/^\s*(\d{1,2})\.\s*(\d{1,2})\.\s*(\d{4})\.?\s*$/', (string) $date, $m ) ) {
			return (int) $m[3] * 10000 + (int) $m[2] * 100 + (int) $m[1];
		}

		return 0;
	}

	private function same_amount( $a, $b ) {
		$a = trim( (string) $a );
		$b = trim( (string) $b );
		if ( '' === $a || '' === $b ) {
			return $a === $b;
		}

		return abs( (float) $a - (float) $b ) < 0.005;
	}

	public function save_from_json( $json ) {
		$list = json_decode( (string) $json, true );

		return $this->save( is_array( $list ) ? $list : array(), true );
	}

	public function move_poslovnica( $from, $to ) {
		if ( '' === $from || $from === $to ) {
			return;
		}
		$list  = $this->all();
		$old   = self::place_key( $from );
		$moved = 0;
		foreach ( array_keys( $list ) as $at ) {
			if ( self::place_key( $this->row_poslovnica( $list[ $at ] ) ) === $old ) {
				$list[ $at ]['poslovnica'] = $to;
				++$moved;
			}
		}
		if ( $moved > 0 ) {
			$this->save( $list, true );
		}
	}

	public function delete_for_poslovnica( $oznaka ) {
		$code  = CX_Sidrena_Settings::instance()->normalize_oznaka( $oznaka );
		$saved = $this->all();
		if ( '' === $code ) {
			return $saved;
		}
		$gone = self::place_key( $code );
		$left = array_values(
			array_filter(
				$saved,
				function ( $one ) use ( $gone ) {
					return self::place_key( $this->row_poslovnica( $one ) ) !== $gone;
				}
			)
		);

		return $this->save( $left, true );
	}

	public function split_places( $codes ) {
		$read = CX_Sidrena_Data_Store::read_to_replace( 'catalog' );
		if ( null === $read ) {
			return null;
		}
		$keys = array();
		foreach ( $codes as $one ) {
			$code = CX_Sidrena_Settings::instance()->normalize_oznaka( $one );
			if ( '' !== $code ) {
				$keys[ self::place_key( $code ) ] = true;
			}
		}
		$split = array(
			'read' => $read,
			'gone' => array(),
			'left' => array(),
		);
		$at = 0;
		foreach ( $read['value'] as $row ) {
			if ( is_array( $row ) && isset( $keys[ self::place_key( $this->row_poslovnica( $row ) ) ] ) ) {
				$split['gone'][ $at ] = $row;
			} else {
				$split['left'][] = $row;
			}
			++$at;
		}
		$split['read']['value'] = null;

		return $split;
	}

	public function write_left( $rows, $read ) {
		$done = CX_Sidrena_Data_Store::replace( 'catalog', $rows, $read );
		$this->forget_cached_catalog();

		return $done;
	}

	public function record_removed( $gone, $code ) {
		$old = array();
		foreach ( $gone as $row ) {
			$item = is_array( $row ) ? $this->history_item( $row ) : null;
			if ( is_array( $item ) ) {
				$old[] = $item;
			}
		}
		if ( array() === $old ) {
			return;
		}
		CX_Sidrena_History::with(
			array( 'reason' => 'outlet:' . $code ),
			static function () use ( $old ) {
				CX_Sidrena_History::record_catalog( $old, array(), array() );
			}
		);
	}

	private static function place_key( $code ) {
		return class_exists( 'CX_Sidrena_Poslovnice' ) ? CX_Sidrena_Poslovnice::code_key( (string) $code ) : (string) $code;
	}

	public function to_export_rows( $missing_only = false, $public = false ) {
		$list = array();
		foreach ( $this->all() as $one ) {
			if ( $missing_only && '' !== $one['sidrena_cijena'] ) {
				continue;
			}
			$kind  = $this->row_vrsta( $one );
			$entry = array(
				'id'              => $one['id'],
				'naziv'           => $one['naziv'],
				'sku'             => $one['sku'],
				'cijena_redovna'  => $one['cijena_redovna'],
				'cijena_akcijska' => $one['cijena_akcijska'],
				'sidrena_cijena'  => $one['sidrena_cijena'],
				'vrsta'           => $kind,
			);
			$entry['sidrena_datum'] = $this->display_date( $one );
			$entry['poslovnica']    = $this->row_poslovnica( $one );
			$entry['tekst']         = '1';
			if ( 'usluga' === $kind && ! $this->service_state( $one )['publish'] ) {
				$entry['objava'] = 'ne';
			}
			if ( true === (bool) $public ) {
				$legal = $this->public_price_fields( $one );
				$entry['url']                   = $one['url'];
				$entry['marka']                 = $this->shown_marka( $one['marka'] ?? '' );
				$entry['barkod']                = 'usluga' === $kind ? '' : $one['barkod'];
				$entry['dostupnost']            = $one['dostupnost'] ?? 'dostupno';
				$entry['jedinica_mjere']        = $legal['jedinica_mjere'];
				$entry['cijena_jedinice_mjere'] = CX_Sidrena_Money::two_decimals( $legal['cijena_jedinice_mjere'] );
				$entry['maloprodajna_cijena']   = CX_Sidrena_Money::two_decimals( $legal['maloprodajna_cijena'] );
				$entry['sidrena_cijena']        = CX_Sidrena_Money::two_decimals( $one['sidrena_cijena'] );
				$entry['naziv_posebnog_oblika'] = $legal['naziv_posebnog_oblika'];
			}
			$list[] = $entry;
		}

		return $list;
	}

	public function begin_batch( $rows = null ) {
		$this->batch = is_array( $rows ) ? $rows : $this->all();
	}

	public function batch_rows() {
		return is_array( $this->batch ) ? $this->batch : array();
	}

	public function drop_batch() {
		$this->batch = null;
	}

	public function upsert_working_row( $data ) {
		if ( ! is_array( $this->batch ) ) {
			$this->begin_batch( null );
		}

		$in = array();
		foreach ( array( 'id', 'naziv', 'sku', 'marka', 'barkod', 'url', 'cijena_redovna', 'cijena_akcijska', 'sidrena_cijena', 'dostupnost', 'cjm', 'cjm_suffix', 'naziv_posebnog_oblika', 'jedinica_mjere', 'cijena_jedinice_mjere', 'vrsta', 'sidrena_datum', 'poslovnica' ) as $field ) {
			$in[ $field ] = isset( $data[ $field ] ) ? $data[ $field ] : '';
		}
		if ( '' === trim( (string) $in['dostupnost'] ) ) {
			$in['dostupnost'] = '';
		}
		$new  = $this->sanitize_row( $in, false );
		$said = null === $new ? 'skipped' : '';
		$list = null === $new ? '' : $new['poslovnica'];
		$at   = null;

		if ( '' === $said && '' !== $new['id'] ) {
			foreach ( $this->batch as $old ) {
				if ( isset( $old['id'] ) && (string) $old['id'] === $new['id'] && $this->row_poslovnica( $old ) !== $list ) {
					$said = 'other';
					break;
				}
			}
		}
		if ( '' === $said && '' !== $new['sku'] ) {
			foreach ( $this->batch as $i => $old ) {
				if ( isset( $old['sku'] ) && (string) $old['sku'] === $new['sku'] && $this->row_poslovnica( $old ) === $list ) {
					$at = $i;
					break;
				}
			}
		}
		if ( '' === $said && null === $at && '' !== $new['id'] ) {
			foreach ( $this->batch as $i => $old ) {
				if ( isset( $old['id'] ) && (string) $old['id'] === $new['id'] ) {
					$at = $i;
					break;
				}
			}
		}

		if ( null !== $at ) {
			$old                = $this->batch[ $at ];
			$new                = $this->fill_blanks( $new, $old, $data );
			$new['id']          = $old['id'];
			$this->batch[ $at ] = $new;
			$this->last_upsert  = $new;
			$said               = 'updated';
		} elseif ( '' === $said ) {
			$service = 'usluga' === $new['vrsta'];
			if ( '' === $new['naziv'] || '' === $new['cijena_redovna'] || ( ! $service && '' === $new['sidrena_cijena'] ) ) {
				$said = 'skipped';
			} else {
				if ( $service ) {
					$new['od_prije'] = 'da';
				}
				$this->batch[]     = $new;
				$this->last_upsert = $new;
				$said              = 'created';
			}
		}

		return $said;
	}

	public function last_upsert_row() {
		return $this->last_upsert;
	}

	private function fill_blanks( $row, $existing, $data ) {
		$stored = static function ( $key, $none = '' ) use ( $existing ) {
			return isset( $existing[ $key ] ) ? $existing[ $key ] : $none;
		};
		$sent   = static function ( $key ) use ( $data ) {
			return array_key_exists( $key, $data );
		};
		$out    = $row;

		foreach ( array( 'naziv', 'url', 'cijena_redovna', 'cijena_akcijska', 'sidrena_cijena' ) as $key ) {
			if ( '' === $out[ $key ] ) {
				$out[ $key ] = $stored( $key );
			}
		}
		if ( ! $sent( 'marka' ) || '' === $out['marka'] ) {
			$out['marka'] = $stored( 'marka' );
		}
		if ( ! $sent( 'barkod' ) || '' === $out['barkod'] ) {
			$out['barkod'] = $stored( 'barkod' );
		}
		if ( ! isset( $data['dostupnost'] ) || '' === trim( (string) $data['dostupnost'] ) ) {
			$out['dostupnost'] = $stored( 'dostupnost', 'dostupno' );
		}
		foreach ( array( 'dodano', 'bazna_auto', 'od_prije' ) as $key ) {
			$out[ $key ] = $stored( $key );
		}
		foreach ( array( 'cjm', 'cjm_suffix', 'naziv_posebnog_oblika', 'jedinica_mjere', 'cijena_jedinice_mjere', 'poslovnica' ) as $key ) {
			if ( ! $sent( $key ) ) {
				$out[ $key ] = $stored( $key );
			}
		}
		if ( ! $sent( 'vrsta' ) || '' === $out['vrsta'] ) {
			$out['vrsta'] = $stored( 'vrsta', 'proizvod' );
		}
		if ( ! $sent( 'sidrena_datum' ) || '' === $out['sidrena_datum'] ) {
			$out['sidrena_datum'] = $stored( 'sidrena_datum' );
		}

		$shown = $this->public_price_fields( $existing );
		$now   = array(
			'marka'                 => $this->shown_marka( $stored( 'marka' ) ),
			'naziv_posebnog_oblika' => $shown['naziv_posebnog_oblika'],
			'sidrena_datum'         => $this->display_date( $existing ),
		);
		foreach ( $now as $key => $value ) {
			if ( $sent( $key ) && '' !== $value && $this->normalize_shown( $key, $value ) === $out[ $key ] ) {
				$out[ $key ] = $stored( $key );
			}
		}

		foreach ( array( 'cijena_redovna', 'cijena_akcijska', 'sidrena_cijena', 'cijena_jedinice_mjere' ) as $key ) {
			if ( isset( $existing[ $key ] ) && '' !== $out[ $key ] && CX_Sidrena_Money::same_amount( $out[ $key ], $existing[ $key ] ) ) {
				$out[ $key ] = $existing[ $key ];
			}
		}

		return $out;
	}

	private function shown_marka( $marka ) {
		$own = trim( (string) $marka );
		if ( '' === $own ) {
			return CX_Sidrena_Money::legacy_text( CX_Sidrena_Settings::instance()->row_marka( '' ) );
		}

		return $own;
	}

	private function normalize_shown( $key, $value ) {
		return 'sidrena_datum' === $key ? $this->normalize_date( $value ) : CX_Sidrena_Money::plain_text( (string) $value );
	}

	public function commit_batch( $queue = true ) {
		if ( is_array( $this->batch ) ) {
			$this->save( $this->batch, $queue );
			$this->batch = null;
		}
	}

	public function format_amount( $raw ) {
		$written = trim( (string) $raw );
		if ( '' === $written ) {
			return '-';
		}
		$amount = $this->normalize_price( $written );

		return is_numeric( $amount ) ? number_format( (float) $amount, 2, ',', '.' ) . ' €' : $written;
	}

	public function normalize_price( $price ) {
		return CX_Sidrena_Money::normalize_price_catalog( $price );
	}

	private function sanitize_row( $input, $whole ) {
		$digits = isset( $input['id'] ) ? preg_replace( '/\D/', '', (string) $input['id'] ) : '';
		$out    = array( 'id' => is_string( $digits ) ? $digits : '' );
		$kinds = array(
			'naziv'                 => 'text',
			'sku'                   => 'text',
			'marka'                 => 'text',
			'barkod'                => 'code',
			'url'                   => 'link',
			'cijena_redovna'        => 'amount',
			'cijena_akcijska'       => 'amount',
			'sidrena_cijena'        => 'amount',
			'dostupnost'            => 'stock',
			'cjm'                   => 'yes',
			'cjm_suffix'            => 'line',
			'naziv_posebnog_oblika' => 'text',
			'jedinica_mjere'        => 'text',
			'cijena_jedinice_mjere' => 'amount',
		);
		foreach ( $kinds as $field => $kind ) {
			$given = isset( $input[ $field ] ) ? $input[ $field ] : null;
			if ( null === $given ) {
				$out[ $field ] = 'stock' === $kind ? 'dostupno' : '';
				continue;
			}
			switch ( $kind ) {
				case 'text':
					$value = CX_Sidrena_Money::plain_text( wp_unslash( (string) $given ) );
					break;
				case 'code':
					$value = (string) preg_replace( '/\s+/', '', CX_Sidrena_Money::plain_text( wp_unslash( (string) $given ) ) );
					break;
				case 'link':
					$value = esc_url_raw( trim( (string) $given ), array( 'http', 'https' ) );
					break;
				case 'amount':
					$value = $this->normalize_price( $given );
					break;
				case 'stock':
					$value = '' === trim( (string) $given ) ? 'dostupno' : $this->normalize_dostupnost( $given );
					break;
				case 'yes':
					$word  = strtolower( trim( sanitize_text_field( wp_unslash( (string) $given ) ) ) );
					$value = in_array( $word, array( 'yes', '1', 'true' ), true ) ? 'yes' : '';
					break;
				default:
					$value = sanitize_text_field( wp_unslash( (string) $given ) );
			}
			$out[ $field ] = is_string( $value ) ? $value : '';
		}
		$out['vrsta']         = $this->normalize_vrsta( $input['vrsta'] ?? '' );
		$out['sidrena_datum'] = $this->normalize_date( $input['sidrena_datum'] ?? '' );
		$out['poslovnica']    = $this->row_poslovnica( $input );

		if ( $whole ) {
			$enough = '' !== $out['naziv'] && '' !== $out['cijena_redovna'];
		} else {
			$enough = '' !== $out['naziv'] . $out['sku'] . $out['url'] . $out['cijena_redovna'] . $out['cijena_akcijska'] . $out['sidrena_cijena'];
		}
		if ( ! $enough ) {
			return null;
		}

		$out['dodano']     = 0 === self::ymd( $input['dodano'] ?? '' ) ? '' : $this->normalize_date( $input['dodano'] );
		$out['bazna_auto'] = 'yes' === ( $input['bazna_auto'] ?? null ) ? 'yes' : '';
		$out['od_prije']   = 'da' === ( $input['od_prije'] ?? null ) ? 'da' : '';
		$out['tekst'] = '1';

		return $out;
	}

	private function legacy_text_fields( $row ) {
		foreach ( self::TEXT_FIELDS as $key ) {
			if ( isset( $row[ $key ] ) ) {
				$row[ $key ] = CX_Sidrena_Money::legacy_text( $row[ $key ] );
			}
		}

		return $row;
	}

	public function normalize_vrsta( $value ) {
		return CX_Sidrena_Money::normalize_vrsta( $value );
	}

	public function row_vrsta( $row ) {
		return $this->normalize_vrsta( $row['vrsta'] ?? '' );
	}

	public function row_poslovnica( $row ) {
		$code = CX_Sidrena_Settings::instance()->normalize_oznaka( $row['poslovnica'] ?? '' );

		return 'webshop' === strtolower( $code ) ? '' : $code;
	}

	public function display_date( $row ) {
		if ( 'usluga' === $this->row_vrsta( $row ) ) {
			return $this->service_state( $row )['date'];
		}
		$own = $this->normalize_date( $row['sidrena_datum'] ?? '' );

		return '' === $own ? $this->base_date() : $own;
	}

	public function base_date() {
		$known = $this->known_base();

		return null !== $known ? $known['date'] : $this->settings_base();
	}

	public function base_source() {
		$known = $this->known_base();

		return null !== $known ? $known['from'] : 'settings';
	}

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

	private function settings_rule() {
		return array(
			'date' => $this->settings_base(),
			'from' => 'settings',
		);
	}

	private function settings_base() {
		$typed = CX_Sidrena_Settings::instance()->get( 'default_date' );

		return $this->normalize_date( (string) $typed );
	}

	public static function register() {
		CX_Sidrena_Data_Store::register();
		CX_Sidrena_Data_Transfer::register();
		add_action( 'update_option_' . CX_Sidrena_Settings::OPTION_KEY, array( __CLASS__, 'on_settings_change' ), 5, 2 );
		add_action( 'add_option_' . CX_Sidrena_Settings::OPTION_KEY, array( __CLASS__, 'on_option_change' ), 5, 0 );
		add_action( 'update_option_' . CX_Sidrena_Dates::OPTION, array( __CLASS__, 'on_option_change' ), 5, 0 );
		add_action( 'add_option_' . CX_Sidrena_Dates::OPTION, array( __CLASS__, 'on_option_change' ), 5, 0 );
		add_action( 'init', array( __CLASS__, 'on_init' ), 100, 0 );
		add_action( 'activated_plugin', array( __CLASS__, 'on_woocommerce_switched' ), 10, 1 );
		add_action( 'deactivated_plugin', array( __CLASS__, 'on_woocommerce_switched' ), 10, 1 );
	}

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

	public static function on_option_change() {
		CX_Sidrena_Settings::instance()->flush();
		if ( did_action( 'init' ) && self::may_reconcile() ) {
			self::instance()->reconcile_base();
		}
	}

	public static function on_init() {
		if ( self::may_reconcile() ) {
			self::instance()->reconcile_base();
		}
	}

	private static function may_reconcile() {
		if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return true;
		}

		return is_admin() && function_exists( 'wp_get_current_user' ) && CX_Sidrena_Plugin::current_user_can_manage();
	}

	public function reconcile_base( $rule = null, $retry = false ) {
		global $wpdb;
		$known = $this->known_base();
		$shown = null !== $known ? $known['date'] : $this->settings_base();
		$rule  = is_array( $rule ) ? $rule : $this->base_rule();
		if ( $shown === $rule['date'] ) {
			if ( null === $known || $known['from'] !== $rule['from'] ) {
				update_option( self::BASE_OPTION, $rule, true );
			}
			$this->clear_step();
			$this->step_result = 'done';
			return 0;
		}

		$held = $this->lock_row();
		if ( null !== $held ) {
			$p = explode( "\n", $held );
			if ( (int) $p[0] > time() - self::LOCK_STALE ) {
				$this->step_result = 'busy';
				return -1;
			}
			if ( 1 === (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::BASE_OPTION . '.lock', $held ) ) && count( $p ) >= 8 ) {
				$this->put_step( 'died', $p[1], $p[2], array( 'date' => $p[3], 'from' => $p[4] ), $p[5], (int) $p[6], (int) $p[7], 'lock', 0, (int) substr( (string) strrchr( $p[2], '|' ), 1 ) );
				$this->step_result = 'died';
				return -1;
			}
		}

		wp_raise_memory_limit( 'admin' );
		$size  = $this->stored_size();
		$limit = (int) wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		$key   = $rule['date'] . '|' . $rule['from'] . '|' . $shown . '|' . $limit;
		$print = $key . '|' . $size;
		$state = $this->step_state();
		$asked = null !== $state && $state['retry'] > 0 && $state['retry'] >= time() - self::RETRY_TTL;
		$owner = is_admin() && ! wp_doing_ajax() && ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI );
		$retry = $retry || ( $asked && $owner );
		$keep  = $asked && ! $retry ? $state['retry'] : 0;
		if ( ! $retry && null !== $state && ( 'died' === $state['status'] ? $state['key'] === $key : $state['print'] === $print ) ) {
			$this->step_result = $state['status'];
			return -1;
		}
		$estimate = (int) apply_filters( 'cx_sidrena_catalog_base_memory', (int) ceil( $size * self::STEP_FACTOR ), $size );
		$big   = (int) ceil( $size * self::BIG_FACTOR );
		$total = self::in_use() + max( 0, $estimate, $big );
		$same  = null !== $state && $state['key'] === $key;
		$peak  = $same ? $state['peak'] : 0;
		$oom   = $same && false !== strpos( $state['error'], 'Allowed memory size' ) ? $state['error'] : '';
		$size0 = $same && $state['size0'] > 0 ? $state['size0'] : 0;
		$scale = $size0 > 0 ? $size / $size0 : 1;
		if ( $peak > 0 ) {
			$total = max( $total, (int) ceil( $peak * 1.1 * $scale ) );
		}
		if ( '' !== $oom && $limit > 0 ) {
			$whole = $size0 <= 0 || 10 * $size > 9 * $size0;
			$total = max( $total, (int) ceil( ( $limit + 1 ) * ( $whole ? max( 1, $scale ) : $scale ) ) );
		}
		$need = (int) ( ceil( $total / self::NEED_STEP ) * self::NEED_STEP );
		if ( $limit >= 0 && $total > $limit ) {
			$this->put_step( 'memory', $key, $print, $rule, $shown, $need, $limit, $oom, $peak, $size0, $keep );
			$this->step_result = 'memory';
			return -1;
		}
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
		$this->step_reserve = str_repeat( ' ', 262144 );
		try {
			$table = CX_Sidrena_Data_Store::stored_table( 'catalog' );
			if ( false === $table ) {
				$this->step_result = 'changed';
				return -1;
			}
			if ( is_array( $table ) ) {
				$stored = $table['value'];
				$sha    = $table['pointer'];
				$table  = true;
			} else {
				$table = false;
				CX_Sidrena_Archive::no_db_cache();
				$hash     = self::db_hash( 'option_value' );
				$suppress = $wpdb->suppress_errors( true );
				$got      = $wpdb->get_row( $wpdb->prepare( "SELECT option_value, {$hash} FROM {$wpdb->options} WHERE option_name = %s", self::OPTION_KEY ), ARRAY_N );
				$wpdb->suppress_errors( $suppress );
				$err = self::short_error( (string) $wpdb->last_error );
				$wpdb->flush();
				if ( null === $got && '' !== $err ) {
					$this->put_step( 'died', $key, $print, $rule, $shown, $need, $limit, $err, 0, $size, $keep );
					$this->step_result = 'died';
					return -1;
				}
				$raw    = is_array( $got ) ? (string) $got[0] : null;
				$sha    = is_array( $got ) ? (string) $got[1] : '';
				$got    = null;
				$stored = null === $raw ? array() : maybe_unserialize( $raw );
				$raw    = null;
				if ( ! is_array( $stored ) ) {
					$stored = array();
				}
			}
			$given  = array();
			$follow = 0;
			foreach ( $stored as $i => $row ) {
				$clean = is_array( $row ) ? $this->sanitize_row( $row, false ) : null;
				if ( null === $clean || '' === $clean['id'] || 'usluga' === $clean['vrsta'] || '' !== $clean['sidrena_datum'] ) {
					continue;
				}
				if ( '' === $clean['sidrena_cijena'] || '' === $shown ) {
					++$follow;
					continue;
				}
				$stored[ $i ]['sidrena_datum'] = $shown;
				$given[ $i ]                   = $clean['id'];
			}
			if ( $given ) {
				$done = $this->swap_catalog( $stored, $sha, $table );
				if ( true !== $done ) {
					if ( 'changed' === $done ) {
						$this->step_result = 'changed';
					} else {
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
				$build = CX_Sidrena_Export::instance();
				$build->queue_public_xml();
			}
			update_option( self::BASE_OPTION, $rule, true );
			$this->clear_step();
			$this->step_result = 'done';
		} catch ( Throwable $e ) {
			$this->put_step( 'died', $key, $print, $rule, $shown, $need, $limit, $e->getMessage(), 0, $size, $keep );
			$this->step_result = 'died';
			return -1;
		} finally {
			$this->step_reserve = null;
			$this->step         = null;
			$this->unlock();
		}

		return count( $given );
	}

	private function swap_catalog( $stored, $sha, $table = false ) {
		global $wpdb;
		if ( $table ) {
			return CX_Sidrena_Data_Store::swap( 'catalog', $stored, $sha );
		}
		$sql      = "UPDATE {$wpdb->options} SET option_value = '" . esc_sql( maybe_serialize( $stored ) ) . "' WHERE option_name = '" . esc_sql( self::OPTION_KEY ) . "' AND " . self::db_hash( 'option_value' ) . " = '" . esc_sql( $sha ) . "'";
		$errors   = isset( $GLOBALS['EZSQL_ERROR'] ) && is_array( $GLOBALS['EZSQL_ERROR'] ) ? count( $GLOBALS['EZSQL_ERROR'] ) : 0;
		$suppress = $wpdb->suppress_errors( true );
		$done     = $wpdb->query( $sql );
		$wpdb->suppress_errors( $suppress );
		$sql = null;
		$err = self::short_error( (string) $wpdb->last_error );
		$wpdb->flush();
		if ( isset( $GLOBALS['EZSQL_ERROR'] ) && is_array( $GLOBALS['EZSQL_ERROR'] ) && count( $GLOBALS['EZSQL_ERROR'] ) > $errors ) {
			array_splice( $GLOBALS['EZSQL_ERROR'], $errors );
		}
		if ( 1 === (int) $done ) {
			return true;
		}
		if ( false === $done ) {
			return '' !== $err ? $err : 'error';
		}
		CX_Sidrena_Archive::no_db_cache();
		$now = $wpdb->get_var( $wpdb->prepare( 'SELECT ' . self::db_hash( 'option_value' ) . " FROM {$wpdb->options} WHERE option_name = %s", self::OPTION_KEY ) );

		return (string) $now !== $sha ? 'changed' : 'cas';
	}

	private static function db_hash( $column ) {
		return defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE ? "MD5({$column})" : "SHA2({$column}, 256)";
	}

	private static function short_error( $error ) {
		return substr( trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $error ) ) ), 0, 300 );
	}

	public function step_result() {
		return $this->step_result;
	}

	public function step_running() {
		$held = $this->lock_row();

		return null !== $held && (int) explode( "\n", $held )[0] > time() - self::LOCK_STALE;
	}

	private function lock_row() {
		global $wpdb;
		CX_Sidrena_Archive::no_db_cache();
		$held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::BASE_OPTION . '.lock' ) );

		return is_string( $held ) ? $held : null;
	}

	private function stored_size() {
		CX_Sidrena_Archive::no_db_cache();

		return CX_Sidrena_Data_Store::bytes( 'catalog' );
	}

	private function forget_cached_catalog() {
		CX_Sidrena_Data_Store::forget();
		$this->cached_all  = null;
		$this->status_rows = null;
		$this->status_bad  = null;
		wp_cache_delete( self::OPTION_KEY, 'options' );
		$all = wp_cache_get( 'alloptions', 'options' );
		if ( is_array( $all ) && isset( $all[ self::OPTION_KEY ] ) ) {
			unset( $all[ self::OPTION_KEY ] );
			wp_cache_set( 'alloptions', $all, 'options' );
		}
	}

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

	private static function in_use() {
		return (int) ( ceil( memory_get_usage( false ) / 2097152 ) * 2097152 ) + 2097152;
	}

	public function ask_retry() {
		$s = get_option( self::STEP_OPTION, false );
		if ( ! is_array( $s ) || null === $this->step_state() || $this->step_running() ) {
			return false;
		}
		$s['retry'] = time();
		update_option( self::STEP_OPTION, $s, true );

		return true;
	}

	private function clear_step() {
		if ( false !== get_option( self::STEP_OPTION, false ) ) {
			delete_option( self::STEP_OPTION );
		}
	}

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

	private function lock( $key, $print, $rule, $shown, $need, $have ) {
		global $wpdb;
		$value    = implode( "\n", array( time(), $key, $print, $rule['date'], $rule['from'], $shown, (int) $need, (int) $have ) );
		$suppress = $wpdb->suppress_errors( true );
		$ins      = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", self::BASE_OPTION . '.lock', $value ) );
		$wpdb->suppress_errors( $suppress );

		return (bool) $ins;
	}

	private function unlock() {
		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => self::BASE_OPTION . '.lock' ) );
	}

	public function normalize_date( $date ) {
		return CX_Sidrena_Money::normalize_date( $date );
	}

	public function belongs_to_webshop( $row, $assigned_ids = array() ) {
		$own_place = $this->row_poslovnica( $row );
		$own_id    = '' === $own_place ? (string) ( $row['id'] ?? '' ) : '';

		return '' === $own_place && ( '' === $own_id || ! isset( $assigned_ids[ $own_id ] ) );
	}

	public function belongs_to_outlet( $row, $oznaka, $assigned_ids = array() ) {
		$code = CX_Sidrena_Settings::instance()->normalize_oznaka( $oznaka );
		$own_place = $this->row_poslovnica( $row );
		if ( '' === $code ) {
			$on_web = $this->belongs_to_webshop( $row, $assigned_ids );
			return $on_web;
		}
		if ( self::place_key( $own_place ) === self::place_key( $code ) ) {
			return true;
		}
		$own_id = (string) ( $row['id'] ?? '' );

		return '' === $own_place && '' !== $own_id && isset( $assigned_ids[ $own_id ] );
	}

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
				$digits = preg_replace( '/\D/', '', (string) $id );
				if ( is_string( $digits ) && '' !== $digits ) {
					$out[ $digits ] = true;
				}
			}
			return $out;
		};
		$taken = $ids( array_keys( $places->assigned_ids_lookup() ) );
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

	public function to_export_rows_for( $missing_only, $public, $oznaka, $assigned_ids = array() ) {
		$picked = array();
		foreach ( $assigned_ids as $given ) {
			$digits = preg_replace( '/\D/', '', (string) $given );
			if ( is_string( $digits ) && '' !== $digits ) {
				$picked[ $digits ] = true;
			}
		}
		$all = $this->to_export_rows( $missing_only, $public );
		if ( ! isset( $oznaka ) ) {
			return $all;
		}
		$web = '' === $oznaka;
		if ( $web ) {
			$fits = function ( $entry ) use ( $picked ) {
				return $this->belongs_to_webshop( $entry, $picked );
			};
		} else {
			$fits = function ( $entry ) use ( $picked, $oznaka ) {
				return $this->belongs_to_outlet( $entry, $oznaka, $picked );
			};
		}

		return array_values( array_filter( $all, $fits ) );
	}

	public function public_price_fields( $row ) {
		$sale    = trim( (string) ( $row['cijena_akcijska'] ?? '' ) );
		$regular = (string) ( $row['cijena_redovna'] ?? '' );
		$form    = trim( (string) ( $row['naziv_posebnog_oblika'] ?? '' ) );
		if ( '' === $sale ) {
			$retail = $regular;
			$named  = '';
		} else {
			$retail = $sale;
			$named  = '' === $form ? 'akcija' : $form;
		}

		return array(
			'maloprodajna_cijena'   => $retail,
			'naziv_posebnog_oblika' => $named,
			'jedinica_mjere'        => (string) ( $row['jedinica_mjere'] ?? '' ),
			'cijena_jedinice_mjere' => (string) ( $row['cijena_jedinice_mjere'] ?? '' ),
		);
	}

	public function normalize_dostupnost( $value ) {
		return CX_Sidrena_Money::normalize_dostupnost( $value );
	}

	private function next_id( $rows, $stored = array() ) {
		$limit = self::HISTORY_ID_LIMIT;
		$top   = 0;
		$new   = 0;
		foreach ( array( $rows, $stored ) as $part => $group ) {
			foreach ( $group as $one ) {
				$id = isset( $one['id'] ) ? (int) $one['id'] : 0;
				if ( $id > $top && $id <= $limit ) {
					$top = $id;
				}
				if ( 0 === $part && ( ! isset( $one['id'] ) || '' === $one['id'] ) ) {
					++$new;
				}
			}
		}

		$hist  = class_exists( 'CX_Sidrena_History' ) ? CX_Sidrena_History::catalog_max_item() : null;
		$asked = 0;
		$wrong = false;
		if ( null !== $hist ) {
			$digits = ltrim( $hist, '0' );
			$wrong  = ! preg_match( '/^\d+$/', $hist ) || strlen( $digits ) > 10 || (int) $digits > $limit;
			$asked  = $wrong ? $limit : (int) $digits;
			if ( ! $wrong && $asked > $top ) {
				$top = $asked;
			}
		}

		$need  = max( 1, $new );
		$first = $top + 1;
		if ( $top + $need > $limit ) {
			$taken = array();
			foreach ( array( $rows, $stored ) as $group ) {
				foreach ( $group as $one ) {
					$taken[ isset( $one['id'] ) ? (int) $one['id'] : 0 ] = true;
				}
			}
			$first = 0;
			$run   = 0;
			for ( $try = $limit; $try > 0 && 0 === $first; --$try ) {
				$free = ! isset( $taken[ $try ] ) && ( $try > $asked || array() === CX_Sidrena_History::catalog_rows( $try, 1 ) );
				$run  = $free ? $run + 1 : 0;
				if ( $run === $need ) {
					$first = $try;
				}
			}
			if ( 0 === $first ) {
				$first = $top + 1;
			}
		}
		if ( $wrong ) {
			error_log( sprintf( 'CX Sidrena: the manual rows history names id %s, above %d; new rows start at %d.', substr( $hist, 0, 40 ), self::HISTORY_ID_LIMIT, $first ) );
		}

		return $first;
	}
}
