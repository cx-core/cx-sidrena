<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Upit {

	const OPTION_KEY = 'cx_sidrena_upit';

	private static $instance = null;

	private $cached_all = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function all() {
		if ( null !== $this->cached_all ) {
			return $this->cached_all;
		}

		$stored = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $stored ) ) {
			$this->cached_all = array();
			return $this->cached_all;
		}

		$out = array();
		foreach ( $stored as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$clean = $this->sanitize_row( $row );
			if ( null !== $clean ) {
				if ( empty( $row['tekst'] ) ) {
					$clean['naziv']     = CX_Sidrena_Money::legacy_text( $clean['naziv'] );
					$clean['kriteriji'] = CX_Sidrena_Money::legacy_text( $clean['kriteriji'] );
				}
				$out[] = $clean;
			}
		}

		$this->cached_all = $out;
		return $this->cached_all;
	}

	public function for_oznaka( $oznaka ) {
		$oznaka = $this->row_poslovnica( array( 'poslovnica' => $oznaka ) );
		if ( '' === $oznaka && ! CX_Sidrena_Settings::instance()->is_multi_poslovnica() ) {
			return $this->all();
		}

		$out = array();
		foreach ( $this->all() as $row ) {
			if ( $this->row_poslovnica( $row ) === $oznaka ) {
				$out[] = $row;
			}
		}

		return $out;
	}

	public function save( $rows, $queue = true ) {
		$clean    = array();
		$used_ids = array();

		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}

				$item = $this->sanitize_row( $row );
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

	public function save_from_json( $json ) {
		$decoded = json_decode( (string) $json, true );
		if ( ! is_array( $decoded ) ) {
			$decoded = array();
		}

		return $this->save( $decoded, true );
	}

	public static function row_vrsta( $row ) {
		$value = is_array( $row ) && isset( $row['vrsta'] ) ? strtolower( trim( (string) $row['vrsta'] ) ) : '';

		return in_array( $value, array( 'proizvod', 'roba', 'product' ), true ) ? 'proizvod' : 'usluga';
	}

	public function count_products() {
		$n = 0;
		foreach ( $this->all() as $row ) {
			$n += 'proizvod' === $row['vrsta'] ? 1 : 0;
		}

		return $n;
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
		$oznaka = $this->row_poslovnica( array( 'poslovnica' => $oznaka ) );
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

	public function row_poslovnica( $row ) {
		$value = CX_Sidrena_Settings::instance()->normalize_oznaka( isset( $row['poslovnica'] ) ? $row['poslovnica'] : '' );
		if ( 'webshop' === strtolower( $value ) ) {
			return '';
		}

		return $value;
	}

	private function sanitize_row( $row ) {
		$id = isset( $row['id'] ) ? preg_replace( '/\D/', '', (string) $row['id'] ) : '';
		$id = is_string( $id ) ? $id : '';

		$naziv = isset( $row['naziv'] ) ? CX_Sidrena_Money::plain_text( wp_unslash( (string) $row['naziv'] ) ) : '';
		$naziv = is_string( $naziv ) ? $naziv : '';

		$kriteriji = isset( $row['kriteriji'] ) ? CX_Sidrena_Money::plain_text( wp_unslash( (string) $row['kriteriji'] ) ) : '';
		$kriteriji = is_string( $kriteriji ) ? $kriteriji : '';

		if ( '' === $naziv || '' === $kriteriji ) {
			return null;
		}

		return array(
			'id'         => $id,
			'naziv'      => $naziv,
			'kriteriji'  => $kriteriji,
			'poslovnica' => $this->row_poslovnica( $row ),
			'vrsta'      => self::row_vrsta( $row ),
			'tekst'      => '1',
		);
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
