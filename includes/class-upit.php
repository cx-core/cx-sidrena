<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Upit {

	const OPTION_KEY = 'cx_sidrena_upit';

	private static $instance = null;

	private $cached_all;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function all() {
		$rows = $this->cached_all;
		if ( ! is_array( $rows ) ) {
			$rows = array();
			$read = CX_Sidrena_Data_Store::stored( 'upit', true );
			foreach ( is_array( $read['value'] ) ? $read['value'] : array() as $stored ) {
				$clean = is_array( $stored ) ? $this->sanitize_row( $stored ) : null;
				if ( null === $clean ) {
					continue;
				}
				if ( empty( $stored['tekst'] ) ) {
					$clean['naziv']     = CX_Sidrena_Money::legacy_text( $clean['naziv'] );
					$clean['kriteriji'] = CX_Sidrena_Money::legacy_text( $clean['kriteriji'] );
				}
				$rows[] = $clean;
			}
			$this->cached_all = $rows;
		}

		return $rows;
	}

	public function for_oznaka( $oznaka ) {
		$code  = $this->row_poslovnica( array( 'poslovnica' => $oznaka ) );
		$every = '' === $code && ! CX_Sidrena_Settings::instance()->is_multi_poslovnica();
		$list  = $this->all();
		if ( $every ) {
			return $list;
		}
		$want = self::place_key( $code );
		$mine = array();
		foreach ( $list as $one ) {
			if ( self::place_key( $this->row_poslovnica( $one ) ) === $want ) {
				$mine[] = $one;
			}
		}

		return $mine;
	}

	public function save( $rows, $queue = true ) {
		$kept  = array();
		$taken = array();
		foreach ( is_array( $rows ) ? $rows : array() as $one ) {
			$clean = is_array( $one ) ? $this->sanitize_row( $one ) : null;
			if ( null === $clean ) {
				continue;
			}
			if ( '' !== $clean['id'] ) {
				if ( array_key_exists( $clean['id'], $taken ) ) {
					$clean['id'] = '';
				} else {
					$taken[ $clean['id'] ] = true;
				}
			}
			$kept[] = $clean;
		}
		$number = $this->next_id( $kept ) - 1;
		foreach ( array_keys( $kept ) as $at ) {
			if ( '' === $kept[ $at ]['id'] ) {
				$kept[ $at ]['id'] = (string) ++$number;
			}
		}

		CX_Sidrena_Data_Store::write( 'upit', $kept );
		$this->cached_all = $kept;
		$build            = $queue && class_exists( 'CX_Sidrena_Export' ) ? CX_Sidrena_Export::instance() : null;
		if ( null !== $build ) {
			$build->queue_public_xml();
		}

		return $kept;
	}

	public function save_from_json( $posted ) {
		$list = json_decode( (string) $posted, true );

		return $this->save( is_array( $list ) ? $list : array(), true );
	}

	public static function row_vrsta( $row ) {
		$value = is_array( $row ) && isset( $row['vrsta'] ) ? strtolower( trim( (string) $row['vrsta'] ) ) : '';

		return in_array( $value, array( 'proizvod', 'roba', 'product' ), true ) ? 'proizvod' : 'usluga';
	}

	public function count_products() {
		return count( array_keys( array_column( $this->all(), 'vrsta' ), 'proizvod', true ) );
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
		$code  = $this->row_poslovnica( array( 'poslovnica' => $oznaka ) );
		$saved = $this->all();
		if ( '' === $code ) {
			return $saved;
		}
		$gone = self::place_key( $code );
		$left = array();
		foreach ( $saved as $one ) {
			if ( self::place_key( $this->row_poslovnica( $one ) ) !== $gone ) {
				$left[] = $one;
			}
		}

		return $this->save( $left, true );
	}

	public function split_places( $codes ) {
		$read = CX_Sidrena_Data_Store::read_to_replace( 'upit' );
		if ( null === $read ) {
			return null;
		}
		$keys = array();
		foreach ( $codes as $one ) {
			$code = $this->row_poslovnica( array( 'poslovnica' => $one ) );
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
		$done             = CX_Sidrena_Data_Store::replace( 'upit', $rows, $read );
		$this->cached_all = null;

		return $done;
	}

	public function row_poslovnica( $row ) {
		$code = CX_Sidrena_Settings::instance()->normalize_oznaka( $row['poslovnica'] ?? '' );

		return 'webshop' === strtolower( $code ) ? '' : $code;
	}

	private static function place_key( $code ) {
		return class_exists( 'CX_Sidrena_Poslovnice' ) ? CX_Sidrena_Poslovnice::code_key( (string) $code ) : (string) $code;
	}

	private function sanitize_row( $input ) {
		$digits = isset( $input['id'] ) ? preg_replace( '/\D/', '', (string) $input['id'] ) : '';
		$texts  = array();
		foreach ( array( 'naziv', 'kriteriji' ) as $field ) {
			$typed           = isset( $input[ $field ] ) ? CX_Sidrena_Money::plain_text( wp_unslash( (string) $input[ $field ] ) ) : '';
			$texts[ $field ] = is_string( $typed ) ? $typed : '';
		}
		if ( in_array( '', $texts, true ) ) {
			return null;
		}

		return array(
			'id'         => is_string( $digits ) ? $digits : '',
			'naziv'      => $texts['naziv'],
			'kriteriji'  => $texts['kriteriji'],
			'poslovnica' => $this->row_poslovnica( $input ),
			'vrsta'      => self::row_vrsta( $input ),
			'tekst'      => '1',
		);
	}

	private function next_id( $kept ) {
		$ids = array( 0 );
		foreach ( $kept as $one ) {
			$ids[] = isset( $one['id'] ) ? (int) $one['id'] : 0;
		}

		return 1 + max( $ids );
	}
}
