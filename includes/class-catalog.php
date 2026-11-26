<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Catalog {

	const OPTION_KEY = 'cx_sidrena_catalog';

	const SERVICE_FROM = '10.09.2026.';

	const TEXT_FIELDS = array( 'naziv', 'sku', 'marka', 'naziv_posebnog_oblika', 'jedinica_mjere' );

	private static $instance = null;

	private $working = null;

	private $cached_all = null;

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

		$next = $this->next_id( $clean );
		foreach ( $clean as $index => $item ) {
			if ( '' === $item['id'] ) {
				$clean[ $index ]['id'] = (string) $next;
				++$next;
			}
		}

		update_option( self::OPTION_KEY, $clean, false );
		$this->cached_all = $clean;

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
		foreach ( $this->all() as $row ) {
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
				$item['barkod']           = '';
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

		return $this->normalize_date( (string) CX_Sidrena_Settings::instance()->get( 'default_date' ) );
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

	private function next_id( $rows ) {
		$max = 0;
		foreach ( $rows as $row ) {
			$id = isset( $row['id'] ) ? (int) $row['id'] : 0;
			if ( $id > $max ) {
				$max = $id;
			}
		}

		return $max + 1;
	}
}
