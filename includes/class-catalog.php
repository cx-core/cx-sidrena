<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Catalog {

	const OPTION_KEY = 'cx_sidrena_catalog';

	const BASE_OPTION = 'cx_sidrena_catalog_base';

	const STEP_OPTION = 'cx_sidrena_catalog_base_step';

	const STEP_FACTOR = 13.7;

	const BIG_FACTOR = 5.9;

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

	private $working = null;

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

	public function all() {
		if ( null !== $this->cached_all ) {
			return $this->cached_all;
		}

		$this->cached_all = $this->rows_from( get_option( self::OPTION_KEY, array() ) );
		return $this->cached_all;
	}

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

	public function stored_state() {
		$raw = $this->stored_raw();

		return array(
			'rows' => $this->rows_from( null === $raw ? array() : maybe_unserialize( $raw ) ),
			'sha'  => hash( 'sha256', null === $raw ? '' : $raw ),
		);
	}

	public function stored_sha() {
		$raw = $this->stored_raw();

		return hash( 'sha256', null === $raw ? '' : $raw );
	}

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

	private function stored_raw() {
		global $wpdb;

		CX_Sidrena_Archive::no_db_cache();
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION_KEY ) );

		return is_string( $raw ) ? $raw : null;
	}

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

	public function is_public_row( $row ) {
		return 'usluga' !== $this->row_vrsta( $row ) || $this->service_state( $row )['publish'];
	}

	public function goods_without_bazna() {
		$n = 0;
		foreach ( $this->all() as $row ) {
			$n += $this->is_goods_without_bazna( $row ) ? 1 : 0;
		}

		return $n;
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

	private function status_rows() {
		global $wpdb;

		if ( null !== $this->cached_all ) {
			return $this->cached_all;
		}
		if ( null !== $this->status_rows ) {
			return $this->status_rows;
		}
		$raw = $this->stored_raw();
		$wpdb->flush();
		$stored = null === $raw ? array() : maybe_unserialize( $raw );
		unset( $raw );
		$keep = array();
		$bad  = array( 'count' => 0, 'first' => array() );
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
		$decoded = json_decode( (string) $json, true );
		if ( ! is_array( $decoded ) ) {
			$decoded = array();
		}

		return $this->save( $decoded, true );
	}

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
				'tekst'           => '1',
			);
			if ( 'usluga' === $item['vrsta'] && ! $this->service_state( $row )['publish'] ) {
				$item['objava'] = 'ne';
			}

			if ( $public ) {
				$legal                    = $this->public_price_fields( $row );
				$item['id']               = $row['id'];
				$item['url']              = $row['url'];
				$item['marka']            = $this->shown_marka( isset( $row['marka'] ) ? $row['marka'] : '' );
				$item['barkod']           = 'usluga' === $item['vrsta'] ? '' : $row['barkod'];
				$item['dostupnost']       = isset( $row['dostupnost'] ) ? $row['dostupnost'] : 'dostupno';
				$item['jedinica_mjere']   = $legal['jedinica_mjere'];
				$item['cijena_jedinice_mjere'] = CX_Sidrena_Money::two_decimals( $legal['cijena_jedinice_mjere'] );
				$item['maloprodajna_cijena']   = CX_Sidrena_Money::two_decimals( $legal['maloprodajna_cijena'] );
				$item['sidrena_cijena']        = CX_Sidrena_Money::two_decimals( $row['sidrena_cijena'] );
				$item['naziv_posebnog_oblika'] = $legal['naziv_posebnog_oblika'];
			}

			$out[] = $item;
		}

		return $out;
	}

	public function begin_batch( $rows = null ) {
		$this->working = is_array( $rows ) ? $rows : $this->all();
	}

	public function batch_rows() {
		return is_array( $this->working ) ? $this->working : array();
	}

	public function drop_batch() {
		$this->working = null;
	}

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
			$row['od_prije'] = 'da';
		}

		$this->working[]   = $row;
		$this->last_upsert = $row;
		return 'created';
	}

	public function last_upsert_row() {
		return $this->last_upsert;
	}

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

		if ( ! array_key_exists( 'barkod', $data ) || '' === $row['barkod'] ) {
			$row['barkod'] = isset( $existing['barkod'] ) ? $existing['barkod'] : '';
		}

		$incoming_stock = ( isset( $data['dostupnost'] ) && '' !== trim( (string) $data['dostupnost'] ) );
		if ( ! $incoming_stock ) {
			$row['dostupnost'] = isset( $existing['dostupnost'] ) ? $existing['dostupnost'] : 'dostupno';
		}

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

		foreach ( array( 'cijena_redovna', 'cijena_akcijska', 'sidrena_cijena', 'cijena_jedinice_mjere' ) as $key ) {
			if ( isset( $existing[ $key ] ) && '' !== $row[ $key ] && CX_Sidrena_Money::same_amount( $row[ $key ], $existing[ $key ] ) ) {
				$row[ $key ] = $existing[ $key ];
			}
		}

		return $row;
	}

	private function shown_marka( $marka ) {
		$marka = trim( (string) $marka );

		return '' !== $marka ? $marka : CX_Sidrena_Money::legacy_text( CX_Sidrena_Settings::instance()->row_marka( '' ) );
	}

	private function normalize_shown( $key, $value ) {
		return 'sidrena_datum' === $key ? $this->normalize_date( $value ) : CX_Sidrena_Money::plain_text( (string) $value );
	}

	public function commit_batch( $queue = true ) {
		if ( ! is_array( $this->working ) ) {
			return;
		}

		$this->save( $this->working, $queue );
		$this->working = null;
	}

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

	public function normalize_price( $price ) {
		return CX_Sidrena_Money::normalize_price_catalog( $price );
	}

	private function sanitize_row( $row, $strict ) {
		$id = isset( $row['id'] ) ? preg_replace( '/\D/', '', (string) $row['id'] ) : '';
		$id = is_string( $id ) ? $id : '';
		$naziv  = isset( $row['naziv'] ) ? CX_Sidrena_Money::plain_text( wp_unslash( (string) $row['naziv'] ) ) : '';
		$sku    = isset( $row['sku'] ) ? CX_Sidrena_Money::plain_text( wp_unslash( (string) $row['sku'] ) ) : '';
		$marka  = isset( $row['marka'] ) ? CX_Sidrena_Money::plain_text( wp_unslash( (string) $row['marka'] ) ) : '';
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
			'dodano'                => 0 !== self::ymd( isset( $row['dodano'] ) ? $row['dodano'] : '' ) ? $this->normalize_date( $row['dodano'] ) : '',
			'bazna_auto'            => ( isset( $row['bazna_auto'] ) && 'yes' === $row['bazna_auto'] ) ? 'yes' : '',
			'od_prije'              => ( isset( $row['od_prije'] ) && 'da' === $row['od_prije'] ) ? 'da' : '',
			'tekst'                 => '1',
		);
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
		return $this->normalize_vrsta( isset( $row['vrsta'] ) ? $row['vrsta'] : '' );
	}

	public function row_poslovnica( $row ) {
		$value = CX_Sidrena_Settings::instance()->normalize_oznaka( isset( $row['poslovnica'] ) ? $row['poslovnica'] : '' );
		if ( 'webshop' === strtolower( $value ) ) {
			return '';
		}

		return $value;
	}

	public function display_date( $row ) {
		if ( 'usluga' === $this->row_vrsta( $row ) ) {
			return $this->service_state( $row )['date'];
		}

		$custom = $this->normalize_date( isset( $row['sidrena_datum'] ) ? $row['sidrena_datum'] : '' );
		if ( '' !== $custom ) {
			return $custom;
		}

		return $this->base_date();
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
		return $this->normalize_date( (string) CX_Sidrena_Settings::instance()->get( 'default_date' ) );
	}

	public static function register() {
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
			$stored = is_array( $stored ) ? $stored : array();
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
				$done = $this->swap_catalog( $stored, $sha );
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
				CX_Sidrena_Export::instance()->queue_public_xml();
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

	private function swap_catalog( $stored, $sha ) {
		global $wpdb;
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
		global $wpdb;
		CX_Sidrena_Archive::no_db_cache();

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT LENGTH(option_value) FROM {$wpdb->options} WHERE option_name = %s", self::OPTION_KEY ) );
	}

	private function forget_cached_catalog() {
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
		if ( '' !== $this->row_poslovnica( $row ) ) {
			return false;
		}

		$id = isset( $row['id'] ) ? (string) $row['id'] : '';
		if ( '' !== $id && isset( $assigned_ids[ $id ] ) ) {
			return false;
		}

		return true;
	}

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

	public function normalize_dostupnost( $value ) {
		return CX_Sidrena_Money::normalize_dostupnost( $value );
	}

	private function next_id( $rows, $stored = array() ) {
		$max = 0;
		foreach ( array_merge( $rows, $stored ) as $row ) {
			$id = isset( $row['id'] ) ? (int) $row['id'] : 0;
			if ( $id > $max ) {
				$max = $id;
			}
		}

		$hist = class_exists( 'CX_Sidrena_History' ) ? CX_Sidrena_History::catalog_max_item() : null;
		if ( null !== $hist ) {
			$digits = ltrim( $hist, '0' );
			if ( ! preg_match( '/^\d+$/', $hist ) || strlen( $digits ) > 10 || (int) $digits > self::HISTORY_ID_LIMIT ) {
				error_log( sprintf( 'CX Sidrena: the manual rows history names id %s, above %d; new rows start at %d.', substr( $hist, 0, 40 ), self::HISTORY_ID_LIMIT, $max + 1 ) );
			} elseif ( (int) $digits > $max ) {
				$max = (int) $digits;
			}
		}

		return $max + 1;
	}
}
