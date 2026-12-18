<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Import_Parse {

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function parse_csv( $contents ) {
		$text  = (string) preg_replace( '/^\xEF\xBB\xBF/', '', $contents );
		$split = preg_split( '/\r\n|\r|\n/', $text );
		if ( false === $split ) {
			return new WP_Error( 'csv', __( 'Could not read this CSV file.', 'cx-sidrena' ) );
		}
		$texted = array();
		foreach ( $split as $one ) {
			if ( '' !== trim( (string) $one ) ) {
				$texted[] = $one;
			}
		}
		if ( ! isset( $texted[1] ) ) {
			return new WP_Error( 'csv', __( 'A CSV needs a row of column names and at least one row of data.', 'cx-sidrena' ) );
		}

		$sep = $this->detect_delimiter( $texted[0] );
		$names = $this->unique_fields( str_getcsv( $texted[0], $sep, '"', '\\' ) );
		$read  = array();
		$limit = CX_Sidrena_Bulk_Import::MAX_ROWS;
		foreach ( array_slice( $texted, 1 ) as $one ) {
			$cells = str_getcsv( $one, $sep, '"', '\\' );
			if ( count( $read ) >= $limit ) {
				if ( array() !== $this->filled( $cells ) ) {
					return $this->too_many_rows();
				}
				continue;
			}
			$item = array();
			foreach ( $names as $at => $name ) {
				$item[ $name ] = isset( $cells[ $at ] ) ? trim( (string) $cells[ $at ] ) : '';
			}
			$read[] = $item;
		}
		if ( array() === $read ) {
			return new WP_Error( 'csv', __( 'This CSV has no rows that can be imported.', 'cx-sidrena' ) );
		}

		return array(
			'fields' => $names,
			'rows'   => $read,
		);
	}

	public function parse_csv_table( $contents, $redak = null, $known = null, $kept = null ) {
		$contents = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $contents );
		$all      = preg_split( '/\r\n|\r|\n/', (string) $contents );
		if ( ! is_array( $all ) ) {
			return new WP_Error( 'csv', __( 'Could not read this CSV file.', 'cx-sidrena' ) );
		}
		$lines = array();
		foreach ( $all as $i => $line ) {
			if ( '' !== trim( (string) $line ) ) {
				$lines[ $i + 1 ] = (string) $line;
			}
		}
		unset( $all, $contents );

		$guess_delim = $this->most_used_delimiter( array_slice( $lines, 0, 50 ) );
		$split       = function ( $n, $delim ) use ( &$lines ) {
			return isset( $lines[ $n ] ) ? $this->cells( $lines[ $n ], $delim ) : array();
		};
		$names_at    = function ( $row ) use ( &$lines, $split, $guess_delim ) {
			if ( 0 === $row ) {
				$width = 0;
				foreach ( array_keys( $lines ) as $n ) {
					$width = max( $width, count( $split( $n, $guess_delim ) ) );
				}
				return $this->unique_fields( array_fill( 0, $width, '' ) );
			}
			$cells = isset( $lines[ $row ] ) ? $split( $row, $this->detect_delimiter( $lines[ $row ] ) ) : array();
			return $this->filled( $cells ) ? $this->unique_fields( $cells ) : null;
		};
		$first       = function ( $take = null ) use ( &$lines, $split, $guess_delim ) {
			$out = array();
			foreach ( array_keys( $lines ) as $n ) {
				$cells = $split( $n, $guess_delim );
				if ( $this->filled( $cells ) ) {
					$out[ $n ] = $cells;
					if ( null === $take ? count( $out ) > self::GUESS_ROWS + 2 : count( $out ) >= $take ) {
						break;
					}
				}
			}
			return $out;
		};
		$pick = $this->pick_names_row( $redak, $kept, $names_at, $first, $known );
		if ( 'guess' === $pick['source'] ) {
			$at     = (int) $pick['row'];
			$sep    = $at > 0 && isset( $lines[ $at ] ) ? $this->detect_delimiter( $lines[ $at ] ) : $guess_delim;
			$row_of = function ( $n ) use ( &$lines, $sep ) {
				return isset( $lines[ $n ] ) ? $this->cells( $lines[ $n ], $sep ) : array();
			};
			if ( $this->over_limit_below( $lines, $at, $row_of ) ) {
				$found = $this->most_known_names_row( $first( self::GUESS_ROWS + CX_Sidrena_Import_Excel::EXTRA_ROWS ), $known );
				if ( $found > $at ) {
					$pick['row'] = $found;
				}
			}
		}

		$delim = $pick['row'] > 0 && isset( $lines[ $pick['row'] ] ) ? $this->detect_delimiter( $lines[ $pick['row'] ] ) : $guess_delim;
		$width = null;
		if ( $pick['row'] > 0 && isset( $lines[ $pick['row'] ] ) ) {
			$width = count( $split( $pick['row'], $delim ) );
		}

		return $this->table( $lines, $pick, $width, $delim );
	}

	public function parse_grid( &$grid, $redak = null, $known = null, $kept = null ) {
		$width = 0;
		foreach ( $grid as $cells ) {
			foreach ( $cells as $col => $text ) {
				if ( $col >= $width && '' !== trim( (string) $text ) ) {
					$width = (int) $col + 1;
				}
			}
		}
		$row_cells = static function ( $cells ) use ( $width ) {
			$out = array();
			for ( $c = 0; $c < $width; $c++ ) {
				$out[] = isset( $cells[ $c ] ) ? trim( (string) $cells[ $c ] ) : '';
			}
			return $out;
		};
		$names_at  = function ( $row ) use ( &$grid, $row_cells, $width ) {
			if ( 0 === $row ) {
				return $this->unique_fields( array_fill( 0, $width, '' ) );
			}
			$cells = isset( $grid[ $row ] ) ? $row_cells( $grid[ $row ] ) : array();
			return $this->filled( $cells ) ? $this->unique_fields( $cells ) : null;
		};
		$first     = function ( $take = null ) use ( &$grid, $row_cells ) {
			$out = array();
			foreach ( $grid as $n => $cells ) {
				$cells = $row_cells( $cells );
				if ( $this->filled( $cells ) ) {
					$out[ $n ] = $cells;
					if ( null === $take ? count( $out ) > self::GUESS_ROWS + 2 : count( $out ) >= $take ) {
						break;
					}
				}
			}
			return $out;
		};
		$pick = $this->pick_names_row( $redak, $kept, $names_at, $first, $known );
		if ( 'guess' === $pick['source'] ) {
			$at     = (int) $pick['row'];
			$row_of = static function ( $n ) use ( &$grid ) {
				return isset( $grid[ $n ] ) ? (array) $grid[ $n ] : array();
			};
			if ( $this->over_limit_below( $grid, $at, $row_of ) ) {
				$found = $this->most_known_names_row( $first( self::GUESS_ROWS + CX_Sidrena_Import_Excel::EXTRA_ROWS ), $known );
				if ( $found > $at ) {
					$pick['row'] = $found;
				}
			}
		}

		return $this->table( $grid, $pick, $width, null );
	}

	const GUESS_ROWS = 10;

	private function pick_names_row( $redak, $kept, $names_at, $first, $known ) {
		if ( null !== $redak ) {
			return array( 'row' => (int) $redak, 'source' => 'chosen', 'saved' => 'none', 'chosen' => true );
		}
		$saved = 'none';
		if ( is_array( $kept ) && isset( $kept['redak'], $kept['fields'] ) && is_array( $kept['fields'] ) ) {
			$there = $names_at( (int) $kept['redak'] );
			if ( null !== $there && array_values( $kept['fields'] ) === $there ) {
				return array( 'row' => (int) $kept['redak'], 'source' => 'saved', 'saved' => 'applied', 'chosen' => false );
			}
			$saved = 'different';
		}
		foreach ( is_array( $kept ) && isset( $kept['also'] ) && is_array( $kept['also'] ) ? $kept['also'] : array() as $i => $one ) {
			if ( is_array( $one ) && isset( $one['redak'], $one['fields'] ) && is_array( $one['fields'] ) && (int) $one['redak'] > 0 ) {
				$there = $names_at( (int) $one['redak'] );
				if ( null !== $there && array_values( $one['fields'] ) === $there ) {
					return array( 'row' => (int) $one['redak'], 'source' => 'saved', 'saved' => 'header', 'chosen' => false, 'also' => $i );
				}
			}
		}

		return array( 'row' => $this->guess_names_row( $first(), $known ), 'source' => 'guess', 'saved' => $saved, 'chosen' => false );
	}

	public function guess_names_row( $first, $known ) {
		$nums = array_keys( $first );
		if ( ! $nums ) {
			return 1;
		}
		$top  = array_slice( $nums, 0, self::GUESS_ROWS );
		$best = 0;
		$most = 0;
		foreach ( $top as $n ) {
			$cells = $this->filled( $first[ $n ] );
			if ( null === $known || $this->has_amount_or_date( $cells ) ) {
				continue;
			}
			$k = 0;
			foreach ( $cells as $cell ) {
				if ( call_user_func( $known, $cell ) ) {
					++$k;
				}
			}
			if ( $k > $most ) {
				$most = $k;
				$best = $n;
			}
		}
		if ( $most > 0 ) {
			return $best;
		}
		foreach ( $top as $i => $n ) {
			$cells = $this->filled( $first[ $n ] );
			if ( count( $cells ) < 2 || $this->has_amount_or_date( $cells ) ) {
				continue;
			}
			for ( $j = $i + 1, $max = count( $nums ); $j < $max; $j++ ) {
				$next = $this->filled( $first[ $nums[ $j ] ] );
				if ( 1 === count( $next ) && ! $this->has_amount_or_date( $next ) ) {
					continue;
				}
				if ( $this->has_amount( $next ) ) {
					return $n;
				}
				break;
			}
		}
		if ( count( $nums ) >= 2 && $this->has_amount( $this->filled( $first[ $nums[0] ] ) )
			&& array_keys( $this->filled( $first[ $nums[0] ] ) ) === array_keys( $this->filled( $first[ $nums[1] ] ) ) ) {
			return 0;
		}

		return $nums[0];
	}

	private function over_limit_below( &$src, $row, $row_of ) {
		$limit = CX_Sidrena_Bulk_Import::MAX_ROWS;
		if ( count( $src ) <= $limit || ( $row > 0 && array() === $this->filled( $row_of( $row ) ) ) ) {
			return false;
		}
		$below = 0;
		foreach ( array_keys( $src ) as $n ) {
			if ( $n > $row && array() !== $this->filled( $row_of( $n ) ) && ++$below > $limit ) {
				return true;
			}
		}

		return false;
	}

	private function most_known_names_row( $rows, $known ) {
		$best = 0;
		$top  = 0;
		if ( null === $known ) {
			return 0;
		}
		foreach ( $rows as $n => $cells ) {
			$cells = $this->filled( $cells );
			if ( $this->has_amount_or_date( $cells ) ) {
				continue;
			}
			$hits = 0;
			foreach ( $cells as $cell ) {
				if ( call_user_func( $known, $cell ) ) {
					++$hits;
				}
			}
			if ( $hits > $top ) {
				$top  = $hits;
				$best = (int) $n;
			}
		}

		return $best;
	}

	private function table( &$src, $pick, $width, $delim ) {
		$row    = (int) $pick['row'];
		$cells  = function ( $n ) use ( &$src, $delim ) {
			if ( ! isset( $src[ $n ] ) ) {
				return array();
			}
			if ( null !== $delim ) {
				return $this->cells( $src[ $n ], $delim );
			}
			$c = array_map(
				static function ( $t ) {
					return trim( (string) $t );
				},
				$src[ $n ]
			);
			ksort( $c );
			return $c;
		};
		$last   = 0;
		foreach ( array_keys( $src ) as $n ) {
			if ( $n > $row && ( null !== $delim || $this->filled( $src[ $n ] ) ) ) {
				$last = $n;
			}
		}
		$bad = new WP_Error( $pick['chosen'] ? 'bad_row' : 'csv', $pick['chosen'] ? __( 'This is not a valid file.', 'cx-sidrena' ) : __( 'A CSV needs a row of column names and at least one row of data.', 'cx-sidrena' ) );
		if ( $row < 0 || ( $row > 0 && ! $this->filled( $cells( $row ) ) ) || 0 === $last ) {
			$src = array();
			return $bad;
		}
		if ( null === $width ) {
			$width = 0;
			foreach ( array_keys( $src ) as $n ) {
				$width = max( $width, count( $cells( $n ) ) );
			}
		}
		$pad = static function ( $c ) use ( $width ) {
			$out = array();
			for ( $i = 0; $i < $width; $i++ ) {
				$out[] = isset( $c[ $i ] ) ? (string) $c[ $i ] : '';
			}
			return $out;
		};
		$fields = $this->unique_fields( $row > 0 ? $pad( $cells( $row ) ) : array_fill( 0, $width, '' ) );

		$lo      = $row > 5 ? $row - 4 : 1;
		$hi      = $row > 0 ? $row + 4 : 5;
		$head    = array();
		$options = array();
		$to      = max( $row, 1 ) + 3;
		for ( $n = $lo; $n <= min( $hi, max( $last, $row ) ); $n++ ) {
			$c      = $cells( $n );
			$head[] = array( $n, $this->filled( $c ) ? array_map( array( $this, 'cut' ), $pad( $c ) ) : null );
		}
		foreach ( array_keys( $src ) as $n ) {
			if ( $n > $to ) {
				break;
			}
			$c = $this->filled( $cells( $n ) );
			if ( $c ) {
				$options[] = array( $n, array_map( array( $this, 'cut' ), array_slice( array_values( $c ), 0, 3 ) ) );
			}
		}
		if ( count( $options ) > 10 ) {
			$options = array_slice( $options, 0, 10 );
			if ( $row > 0 && ! in_array( $row, array_column( $options, 0 ), true ) ) {
				$options[9] = array( $row, array_map( array( $this, 'cut' ), array_slice( array_values( $this->filled( $cells( $row ) ) ), 0, 3 ) ) );
			}
		}

		$rows  = array();
		$lines = array();
		$prev  = null;
		foreach ( array_keys( $src ) as $n ) {
			if ( $n <= $row ) {
				unset( $src[ $n ] );
				continue;
			}
			$c = $cells( $n );
			unset( $src[ $n ] );
			if ( ! $this->filled( $c ) ) {
				continue;
			}
			if ( CX_Sidrena_Bulk_Import::MAX_ROWS <= count( $rows ) ) {
				$src = array();
				return $this->too_many_rows();
			}
			$item = array();
			foreach ( $fields as $index => $field ) {
				$item[ $field ] = isset( $c[ $index ] ) ? (string) $c[ $index ] : '';
			}
			if ( null === $prev || $n !== $prev + 1 ) {
				$lines[] = array( count( $rows ), $n );
			}
			$prev   = $n;
			$rows[] = $item;
		}
		$src = array();
		if ( 0 === count( $rows ) ) {
			return $bad;
		}

		return array(
			'fields'  => $fields,
			'rows'    => $rows,
			'lines'   => $lines,
			'header'  => array(
				'row'    => $row,
				'source' => $pick['source'],
			),
			'saved'   => $pick['saved'],
			'head'    => $head,
			'options' => $options,
			'width'   => $width,
		) + ( isset( $pick['also'] ) ? array( 'also' => (int) $pick['also'] ) : array() );
	}

	public static function line_of( $lines, $i ) {
		$lo = 0;
		$hi = count( $lines ) - 1;
		$at = -1;
		while ( $lo <= $hi ) {
			$mid = (int) ( ( $lo + $hi ) / 2 );
			if ( (int) $lines[ $mid ][0] <= $i ) {
				$at = $mid;
				$lo = $mid + 1;
			} else {
				$hi = $mid - 1;
			}
		}

		return $at < 0 ? $i + 1 : (int) $lines[ $at ][1] + ( $i - (int) $lines[ $at ][0] );
	}

	public function heading_of( $row, $code_fields, $price_fields ) {
		$text  = '';
		$field = '';
		foreach ( (array) $row as $f => $v ) {
			$v = trim( (string) $v );
			if ( '' === $v ) {
				continue;
			}
			if ( '' !== $text ) {
				return '';
			}
			$text  = $v;
			$field = (string) $f;
		}
		if ( '' === $text || $this->is_amount( $text ) || $this->is_date( $text ) || in_array( $field, $price_fields, true ) ) {
			return '';
		}
		if ( in_array( $field, $code_fields, true ) && ! preg_match( '/\s/u', $text ) && preg_match( '/\d/', $text ) ) {
			return '';
		}

		return $text;
	}

	public function is_services_heading( $text ) {
		return (bool) preg_match( '/^uslug[ae]$/iu', trim( (string) $text ) );
	}

	public function is_amount( $text ) {
		$t = preg_replace( '/^(?:€|EUR)\s*|\s*(?:€|EUR)$/iu', '', trim( (string) $text ) );
		$t = trim( (string) $t );

		return '' !== $t && ( (bool) preg_match( '/^[+-]?(?:\d{1,3}(?:[ .\x{00A0}]\d{3})+|\d+)(?:[.,]\d+)?$/u', $t )
			|| (bool) preg_match( '/^[+-]?\d{1,3}(?:,\d{3})+(?:\.\d+)?$/', $t ) );
	}

	public function is_date( $text ) {
		return (bool) preg_match( '/^\d{1,2}\.\s?\d{1,2}\.\s?\d{4}\.?$/', trim( (string) $text ) );
	}

	private function has_amount( $cells ) {
		foreach ( $cells as $c ) {
			if ( $this->is_amount( $c ) ) {
				return true;
			}
		}
		return false;
	}

	private function has_amount_or_date( $cells ) {
		foreach ( $cells as $c ) {
			if ( $this->is_amount( $c ) || $this->is_date( $c ) ) {
				return true;
			}
		}
		return false;
	}

	private function too_many_rows() {
		return new WP_Error( 'too_many_rows', CX_Sidrena_Bulk_Import::too_many_rows_message() );
	}

	private function filled( $cells ) {
		$out = array();
		foreach ( (array) $cells as $i => $c ) {
			$c = trim( (string) $c );
			if ( '' !== $c ) {
				$out[ $i ] = $c;
			}
		}
		return $out;
	}

	private function cells( $line, $delim ) {
		return array_map( 'trim', str_getcsv( (string) $line, $delim, '"', '\\' ) );
	}

	private function cut( $text ) {
		$text = (string) $text;
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $text, 0, 200, 'UTF-8' );
		}
		return strlen( $text ) > 200 ? (string) preg_replace( '/^(.{200}).*$/us', '$1', $text ) : $text;
	}

	private function most_used_delimiter( $lines ) {
		$count = array( ';' => 0, ',' => 0, "\t" => 0 );
		foreach ( $lines as $line ) {
			foreach ( array_keys( $count ) as $d ) {
				$count[ $d ] += substr_count( (string) $line, $d );
			}
		}
		$best = ';';
		foreach ( $count as $d => $n ) {
			if ( $n > $count[ $best ] ) {
				$best = $d;
			}
		}

		return $best;
	}

	public function parse_xml( $contents ) {
		$has_simplexml = function_exists( 'simplexml_load_string' );
		if ( ! $has_simplexml ) {
			return new WP_Error( 'xml', __( 'This server can\'t read XML: the PHP extension SimpleXML is missing. Upload a CSV, or ask your host to turn SimpleXML on.', 'cx-sidrena' ) );
		}

		$was  = libxml_use_internal_errors( true );
		$root = simplexml_load_string( $contents, 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $was );
		if ( false === $root ) {
			return new WP_Error( 'xml', __( 'This is not a valid XML file.', 'cx-sidrena' ) );
		}

		$records = $this->find_xml_items( $root );
		if ( array() === $records ) {
			return new WP_Error( 'xml', __( 'No list of products was found in this XML.', 'cx-sidrena' ) );
		}

		$seen  = array();
		$table = array();
		$limit = CX_Sidrena_Bulk_Import::MAX_ROWS;
		foreach ( $records as $record ) {
			if ( count( $table ) >= $limit ) {
				foreach ( $record->children() as $cell ) {
					if ( '' !== $cell->getName() && '' !== trim( (string) $cell ) ) {
						return $this->too_many_rows();
					}
				}
				continue;
			}
			$item = array();
			foreach ( $record->children() as $cell ) {
				$col = $cell->getName();
				if ( '' !== $col ) {
					$seen[ $col ] = true;
					$item[ $col ] = trim( (string) $cell );
				}
			}
			if ( array() !== $item ) {
				$table[] = $item;
			}
		}

		$columns = array_keys( $seen );
		if ( array() === $columns || array() === $table ) {
			return new WP_Error( 'xml', __( 'This XML has no fields that could be used as columns.', 'cx-sidrena' ) );
		}
		foreach ( $table as $at => $item ) {
			foreach ( $columns as $col ) {
				if ( ! isset( $item[ $col ] ) ) {
					$table[ $at ][ $col ] = '';
				}
			}
		}

		return array(
			'fields' => $columns,
			'rows'   => $table,
		);
	}

	public function find_xml_items( $xml ) {
		$kids  = array();
		$count = array();
		foreach ( $xml->children() as $kid ) {
			$kids[] = $kid;
			$tag    = $kid->getName();
			$count[ $tag ] = isset( $count[ $tag ] ) ? $count[ $tag ] + 1 : 1;
		}
		if ( array() === $kids ) {
			return array();
		}
		if ( 1 === count( $count ) && reset( $count ) > 1 ) {
			return $kids;
		}
		if ( array() === array_diff( array_keys( $count ), array( 'proizvod', 'usluga' ) ) && array_sum( $count ) > 1 ) {
			return $kids;
		}
		if ( 1 === count( $kids ) ) {
			return $this->find_xml_items( $kids[0] );
		}

		arsort( $count );
		$most = array_key_first( $count );
		if ( ! $most || $count[ $most ] < 2 ) {
			return $kids;
		}

		return array_values(
			array_filter(
				$kids,
				static function ( $kid ) use ( $most ) {
					return $kid->getName() === $most;
				}
			)
		);
	}

	public function unique_fields( $headers ) {
		$list = array();
		foreach ( $headers as $place => $cell ) {
			$wanted = trim( (string) $cell );
			$wanted = '' !== $wanted ? $wanted : 'stupac_' . ( $place + 1 );
			$final  = $wanted;
			$suffix = 1;
			while ( in_array( $final, $list, true ) ) {
				++$suffix;
				$final = $wanted . '_' . $suffix;
			}
			$list[] = $final;
		}

		return $list;
	}

	public function detect_delimiter( $header ) {
		$tally = array();
		foreach ( array( ';', ',', "\t" ) as $sep ) {
			$tally[ $sep ] = substr_count( $header, $sep );
		}
		arsort( $tally );
		$top = array_key_first( $tally );

		return $tally[ $top ] > 0 ? $top : ';';
	}

	public function guess_sku_field( $fields ) {
		$names = array( 'sku', 'sifra', 'šifra', 'sifra_artikla', 'article', 'artikl', 'product_sku', 'productsku' );
		foreach ( $fields as $col ) {
			$key = str_replace( array( ' ', '-', '.' ), '_', strtolower( remove_accents( (string) $col ) ) );
			if ( in_array( $key, $names, true ) ) {
				return $col;
			}
		}

		return '';
	}

	public function guess_named_field( $fields, $needles ) {
		foreach ( $fields as $col ) {
			$key = str_replace( array( ' ', '-', '.' ), '_', strtolower( remove_accents( (string) $col ) ) );
			if ( in_array( $key, $needles, true ) ) {
				return $col;
			}
		}

		return '';
	}

	public function normalize_encoding( $contents ) {
		$valid = function_exists( 'wp_is_valid_utf8' ) ? wp_is_valid_utf8( $contents )
			: ( function_exists( 'mb_check_encoding' ) ? mb_check_encoding( $contents, 'UTF-8' ) : false !== preg_match( '//u', $contents ) );
		if ( $valid || ! function_exists( 'iconv' ) ) {
			return $contents;
		}

		$tries = 1 === preg_match( '/[\x80-\x9F]/', $contents ) ? array( 'CP1250' ) : array( 'ISO-8859-2', 'CP1250' );
		foreach ( $tries as $from ) {
			$utf8 = @iconv( $from, 'UTF-8', $contents );
			if ( false !== $utf8 ) {
				return $utf8;
			}
		}

		return $contents;
	}
}
