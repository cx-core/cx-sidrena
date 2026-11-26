<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Import_Excel {

	const MAX_COLS = 1024;

	const MAX_SHEET_BYTES = 67108864;

	const MAX_PART_BYTES = 4194304;

	const MAX_TOTAL_BYTES = 134217728;

	const INFLATE_STEP = 8192;

	const EXTRA_ROWS = 50;

	private static $instance = null;

	private $inflated = 0;

	private $mem0 = 0;

	private $mem_limit = 0;

	private $date1904 = false;

	private $formats = array();

	private $xf_format = array();

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public static function container( $contents ) {
		if ( 0 === strncmp( (string) $contents, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1", 8 ) ) {
			return 'ole';
		}
		if ( 0 === strncmp( (string) $contents, "PK\x03\x04", 4 ) || 0 === strncmp( (string) $contents, "PK\x05\x06", 4 ) ) {
			return 'zip';
		}

		return '';
	}

	public static function xlsx_readable() {
		$can = function_exists( 'inflate_init' ) && function_exists( 'inflate_add' ) && function_exists( 'inflate_get_status' ) && function_exists( 'xml_parser_create' );

		return (bool) apply_filters( 'cx_sidrena_excel_readable', $can );
	}

	public function read( $contents, $max_rows ) {
		$this->inflated  = 0;
		$this->date1904  = false;
		$this->formats   = array();
		$this->xf_format = array();
		$this->mem0      = memory_get_usage( true );
		$this->mem_limit = self::bytes( (string) ini_get( 'memory_limit' ) );
		$max_rows        = max( 1, (int) $max_rows ) + self::EXTRA_ROWS;

		try {
			$box = self::container( $contents );
			if ( 'ole' === $box ) {
				$out = $this->read_xls( (string) $contents, $max_rows );
			} elseif ( 'zip' === $box ) {
				$out = $this->read_zip( (string) $contents, $max_rows );
			} else {
				throw new CX_Sidrena_Excel_Error( 'other' );
			}
		} catch ( CX_Sidrena_Excel_Error $e ) {
			return new WP_Error( $e->getMessage(), $e->getMessage() );
		}

		if ( empty( $out['rows'] ) ) {
			return new WP_Error( 'empty', 'empty' );
		}
		$out['more'] = count( $out['rows'] ) > $max_rows;

		return $out;
	}

	private function room() {
		if ( $this->mem_limit <= 0 ) {
			return;
		}
		$now = memory_get_usage( true );
		if ( $now + (int) ( 0.6 * max( 0, $now - $this->mem0 ) ) + 8388608 > $this->mem_limit ) {
			throw new CX_Sidrena_Excel_Error( 'xls' );
		}
	}

	private static function bytes( $v ) {
		$v = trim( $v );
		if ( '' === $v || '-1' === $v ) {
			return 0;
		}
		$n    = (int) $v;
		$unit = strtolower( substr( $v, -1 ) );
		$mult = array(
			'k' => 1024,
			'm' => 1048576,
			'g' => 1073741824,
		);

		return $n * ( isset( $mult[ $unit ] ) ? $mult[ $unit ] : 1 );
	}

	private function read_xls( $d, $max_rows ) {
		$ole = $this->ole_open( $d );
		$hit = null;
		foreach ( array( 'workbook', 'book' ) as $want ) {
			foreach ( $ole['entries'] as $entry ) {
				if ( 2 === $entry['type'] && $want === strtolower( $entry['name'] ) ) {
					$hit = $entry;
					break 2;
				}
			}
		}
		if ( null === $hit ) {
			foreach ( $ole['entries'] as $entry ) {
				if ( in_array( strtolower( $entry['name'] ), array( 'encryptedpackage', 'encryptioninfo' ), true ) ) {
					throw new CX_Sidrena_Excel_Error( 'xls' );
				}
			}
			throw new CX_Sidrena_Excel_Error( 'other' );
		}

		return $this->read_biff( $this->ole_stream( $ole, $hit ), $max_rows );
	}

	private function ole_open( $d ) {
		$len = strlen( $d );
		if ( $len < 512 ) {
			throw new CX_Sidrena_Excel_Error( 'xls' );
		}
		$h      = unpack( 'vminor/vmajor/vorder/vsshift/vmshift', substr( $d, 24, 10 ) );
		$sshift = (int) $h['sshift'];
		if ( 0xFFFE !== (int) $h['order'] || ! ( ( 3 === (int) $h['major'] && 9 === $sshift ) || ( 4 === (int) $h['major'] && 12 === $sshift ) ) || 6 !== (int) $h['mshift'] ) {
			throw new CX_Sidrena_Excel_Error( 'xls' );
		}
		$ss = 1 << $sshift;
		$v  = unpack( 'Vnfat/Vdir/Vx/Vcutoff/Vminifat/Vnminifat/Vdifat/Vndifat', substr( $d, 44, 32 ) );
		if ( 4096 !== (int) $v['cutoff'] || $len <= $ss ) {
			throw new CX_Sidrena_Excel_Error( 'xls' );
		}
		$nsect = (int) ceil( ( $len - $ss ) / $ss );

		$fat_ids = array();
		$head    = array_values( unpack( 'V109', substr( $d, 76, 436 ) ) );
		$nfat    = (int) $v['nfat'];
		if ( $nfat < 1 || $nfat > $nsect ) {
			throw new CX_Sidrena_Excel_Error( 'xls' );
		}
		for ( $i = 0; $i < 109 && count( $fat_ids ) < $nfat; $i++ ) {
			$fat_ids[] = (int) $head[ $i ];
		}
		$sid  = (int) $v['difat'];
		$seen = array();
		$per  = (int) ( $ss / 4 ) - 1;
		for ( $n = 0; count( $fat_ids ) < $nfat; $n++ ) {
			if ( $n >= (int) $v['ndifat'] || $sid >= $nsect || isset( $seen[ $sid ] ) ) {
				throw new CX_Sidrena_Excel_Error( 'xls' );
			}
			$seen[ $sid ] = true;
			$ids          = array_values( unpack( 'V' . ( $per + 1 ), $this->sector( $d, $sid, $ss ) ) );
			for ( $i = 0; $i < $per && count( $fat_ids ) < $nfat; $i++ ) {
				$fat_ids[] = (int) $ids[ $i ];
			}
			$sid = (int) $ids[ $per ];
		}
		$fat = array();
		foreach ( $fat_ids as $fid ) {
			if ( $fid >= $nsect ) {
				throw new CX_Sidrena_Excel_Error( 'xls' );
			}
			foreach ( unpack( 'V' . ( $ss / 4 ), $this->sector( $d, $fid, $ss ) ) as $next ) {
				$fat[] = (int) $next;
			}
		}

		$ole = array(
			'd'      => $d,
			'ss'     => $ss,
			'nsect'  => $nsect,
			'fat'    => $fat,
			'minifat_start' => (int) $v['minifat'],
			'entries' => array(),
			'root'   => null,
		);

		$dir = $this->chain_bytes( $ole, (int) $v['dir'], null );
		for ( $p = 0; $p + 128 <= strlen( $dir ); $p += 128 ) {
			$nl   = unpack( 'v', substr( $dir, $p + 64, 2 ) )[1];
			$type = ord( $dir[ $p + 66 ] );
			if ( 0 === $type || $nl < 2 || $nl > 64 ) {
				continue;
			}
			$name = (string) $this->utf16( substr( $dir, $p, $nl - 2 ) );
			$se   = unpack( 'Vstart/Vsize', substr( $dir, $p + 116, 8 ) );
			$e    = array(
				'name'  => $name,
				'type'  => $type,
				'start' => (int) $se['start'],
				'size'  => (int) $se['size'],
			);
			if ( 5 === $type && null === $ole['root'] ) {
				$ole['root'] = $e;
			}
			$ole['entries'][] = $e;
		}

		return $ole;
	}

	private function sector( $d, $sid, $ss ) {
		$s = substr( $d, ( $sid + 1 ) * $ss, $ss );

		return str_pad( (string) $s, $ss, "\0" );
	}

	private function chain_bytes( $ole, $start, $size ) {
		$out  = '';
		$sid  = $start;
		$seen = array();
		while ( 0xFFFFFFFE !== $sid ) {
			if ( $sid >= $ole['nsect'] || isset( $seen[ $sid ] ) || ! isset( $ole['fat'][ $sid ] ) ) {
				throw new CX_Sidrena_Excel_Error( 'xls' );
			}
			$seen[ $sid ] = true;
			$out         .= $this->sector( $ole['d'], $sid, $ole['ss'] );
			if ( null !== $size && strlen( $out ) >= $size ) {
				break;
			}
			$sid = $ole['fat'][ $sid ];
		}
		if ( null !== $size ) {
			if ( strlen( $out ) < $size ) {
				throw new CX_Sidrena_Excel_Error( 'xls' );
			}
			$out = substr( $out, 0, $size );
		}

		return $out;
	}

	private function ole_stream( $ole, $entry ) {
		$size = (int) $entry['size'];
		if ( $size > strlen( $ole['d'] ) ) {
			throw new CX_Sidrena_Excel_Error( 'xls' );
		}
		if ( $size >= 4096 ) {
			return $this->chain_bytes( $ole, (int) $entry['start'], $size );
		}
		if ( null === $ole['root'] ) {
			throw new CX_Sidrena_Excel_Error( 'xls' );
		}
		$mini    = $this->chain_bytes( $ole, (int) $ole['root']['start'], (int) $ole['root']['size'] );
		$minifat = array();
		foreach ( str_split( $this->chain_bytes( $ole, $ole['minifat_start'], null ), 4 ) as $four ) {
			if ( 4 === strlen( $four ) ) {
				$minifat[] = unpack( 'V', $four )[1];
			}
		}
		$out  = '';
		$sid  = (int) $entry['start'];
		$seen = array();
		while ( strlen( $out ) < $size ) {
			if ( isset( $seen[ $sid ] ) || ! isset( $minifat[ $sid ] ) || ( $sid + 1 ) * 64 > strlen( $mini ) ) {
				throw new CX_Sidrena_Excel_Error( 'xls' );
			}
			$seen[ $sid ] = true;
			$out         .= substr( $mini, $sid * 64, 64 );
			$sid          = (int) $minifat[ $sid ];
		}

		return substr( $out, 0, $size );
	}

	private function read_biff( $s, $max_rows ) {
		$recs = $this->biff_records( $s, 0 );
		if ( empty( $recs ) || 0x0809 !== $recs[0][0] || strlen( $recs[0][1] ) < 4 ) {
			throw new CX_Sidrena_Excel_Error( 'xls' );
		}
		$version = unpack( 'v', substr( $recs[0][1], 0, 2 ) )[1];
		if ( 0x0500 !== $version && 0x0600 !== $version ) {
			throw new CX_Sidrena_Excel_Error( 'xls' );
		}
		$biff8    = 0x0600 === $version;
		$codepage = $biff8 ? 1200 : 1250;
		$sheets   = array();
		$sst      = array();
		for ( $i = 1, $n = count( $recs ); $i < $n; $i++ ) {
			list( $type, $b ) = $recs[ $i ];
			if ( 0x000A === $type ) {
				break;
			}
			switch ( $type ) {
				case 0x002F:
					throw new CX_Sidrena_Excel_Error( 'xls' );
				case 0x0042:
					if ( strlen( $b ) >= 2 ) {
						$codepage = unpack( 'v', $b )[1];
					}
					break;
				case 0x0022:
					$this->date1904 = strlen( $b ) >= 2 && 1 === unpack( 'v', $b )[1];
					break;
				case 0x041E:
					if ( strlen( $b ) >= 3 ) {
						$id  = unpack( 'v', $b )[1];
						$pos = 2;
						$this->formats[ $id ] = $biff8 ? $this->biff8_string( $b, $pos, 2 ) : $this->biff5_string( $b, $pos, 1, $codepage );
					}
					break;
				case 0x00E0:
					if ( strlen( $b ) >= 4 ) {
						$this->xf_format[] = unpack( 'v', substr( $b, 2, 2 ) )[1];
					}
					break;
				case 0x0085:
					if ( strlen( $b ) >= 8 ) {
						$pos      = 6;
						$sheets[] = array(
							'pos'    => unpack( 'V', $b )[1],
							'hidden' => 0 !== ( ord( $b[4] ) & 3 ),
							'kind'   => ord( $b[5] ),
							'name'   => $biff8 ? $this->biff8_string( $b, $pos, 1 ) : $this->biff5_string( $b, $pos, 1, $codepage ),
						);
					}
					break;
				case 0x00FC:
					$parts = array( $b );
					while ( $i + 1 < $n && 0x003C === $recs[ $i + 1 ][0] ) {
						$parts[] = $recs[ ++$i ][1];
					}
					$sst = $this->biff8_sst( $parts );
					break;
			}
		}

		$work  = array();
		$first = null;
		foreach ( $sheets as $sheet ) {
			if ( 0 === $sheet['kind'] ) {
				$work[] = $sheet;
				if ( null === $first && ! $sheet['hidden'] ) {
					$first = $sheet;
				}
			}
		}
		if ( null === $first ) {
			$first = isset( $work[0] ) ? $work[0] : null;
		}
		if ( null === $first ) {
			throw new CX_Sidrena_Excel_Error( 'xls' );
		}

		return array(
			'rows'   => $this->biff_sheet( $s, (int) $first['pos'], $biff8, $codepage, $sst, $max_rows ),
			'sheets' => array(
				'count' => count( $work ),
				'first' => (string) $first['name'],
			),
		);
	}

	private function biff_records( $s, $from ) {
		$out   = array();
		$len   = strlen( $s );
		$pos   = $from;
		$depth = 0;
		while ( $pos + 4 <= $len ) {
			$h    = unpack( 'vtype/vsize', substr( $s, $pos, 4 ) );
			$type = (int) $h['type'];
			$size = (int) $h['size'];
			if ( $pos + 4 + $size > $len ) {
				throw new CX_Sidrena_Excel_Error( 'xls' );
			}
			if ( in_array( $type, array( 0x0809, 0x0409, 0x0209, 0x0009 ), true ) ) {
				++$depth;
			}
			if ( $depth > 0 ) {
				$out[] = array( $type, (string) substr( $s, $pos + 4, $size ) );
			}
			$pos += 4 + $size;
			if ( 0x000A === $type && --$depth <= 0 ) {
				return $out;
			}
		}
		if ( empty( $out ) ) {
			return $out;
		}

		throw new CX_Sidrena_Excel_Error( 'xls' );
	}

	private function biff_sheet( $s, $at, $biff8, $codepage, $sst, $max_rows ) {
		if ( $at < 0 || $at + 4 > strlen( $s ) ) {
			throw new CX_Sidrena_Excel_Error( 'xls' );
		}
		$recs = $this->biff_records( $s, $at );
		if ( empty( $recs ) || 0x0809 !== $recs[0][0] ) {
			throw new CX_Sidrena_Excel_Error( 'xls' );
		}
		$rows    = array();
		$pending = null;
		$depth   = 0;
		foreach ( $recs as $rec ) {
			list( $type, $b ) = $rec;
			$len = strlen( $b );
			if ( 0x0809 === $type ) {
				++$depth;
			} elseif ( 0x000A === $type ) {
				--$depth;
			}
			if ( $depth > 1 ) {
				continue;
			}
			if ( $len < 6 && 0x0207 !== $type ) {
				continue;
			}
			switch ( $type ) {
				case 0x0204:
				case 0x00D6:
					$c   = unpack( 'vrow/vcol', $b );
					$pos = 6;
					$this->put( $rows, $c['row'], $c['col'], $biff8 ? $this->biff8_string( $b, $pos, 2 ) : $this->biff5_string( $b, $pos, 2, $codepage ) );
					break;
				case 0x00FD:
					if ( $len >= 10 ) {
						$c = unpack( 'vrow/vcol/vxf/Visst', $b );
						if ( ! isset( $sst[ $c['isst'] ] ) ) {
							throw new CX_Sidrena_Excel_Error( 'xls' );
						}
						$this->put( $rows, $c['row'], $c['col'], $sst[ $c['isst'] ] );
					}
					break;
				case 0x0203:
					if ( $len >= 14 ) {
						$c = unpack( 'vrow/vcol/vxf', $b );
						$this->put( $rows, $c['row'], $c['col'], $this->show_number( unpack( 'e', substr( $b, 6, 8 ) )[1], $c['xf'] ) );
					}
					break;
				case 0x027E:
					if ( $len >= 10 ) {
						$c = unpack( 'vrow/vcol/vxf/Vrk', $b );
						$this->put( $rows, $c['row'], $c['col'], $this->show_number( $this->rk( (int) $c['rk'] ), $c['xf'] ) );
					}
					break;
				case 0x00BD:
					$c = unpack( 'vrow/vcol', $b );
					for ( $k = 0, $count = (int) ( ( $len - 6 ) / 6 ); $k < $count; $k++ ) {
						$x = unpack( 'vxf/Vrk', substr( $b, 4 + 6 * $k, 6 ) );
						$this->put( $rows, $c['row'], $c['col'] + $k, $this->show_number( $this->rk( (int) $x['rk'] ), $x['xf'] ) );
					}
					break;
				case 0x0205:
					if ( $len >= 8 ) {
						$c = unpack( 'vrow/vcol/vxf/Cvalue/Cerror', $b );
						$this->put( $rows, $c['row'], $c['col'], $c['error'] ? $this->error_text( $c['value'] ) : ( $c['value'] ? 'ISTINA' : 'LAŽ' ) );
					}
					break;
				case 0x0006:
					if ( $len >= 14 ) {
						$c = unpack( 'vrow/vcol/vxf', $b );
						if ( "\xFF\xFF" === substr( $b, 12, 2 ) ) {
							$kind = ord( $b[6] );
							if ( 0 === $kind ) {
								$pending = $c;
							} elseif ( 1 === $kind ) {
								$this->put( $rows, $c['row'], $c['col'], ord( $b[8] ) ? 'ISTINA' : 'LAŽ' );
							} elseif ( 2 === $kind ) {
								$this->put( $rows, $c['row'], $c['col'], $this->error_text( ord( $b[8] ) ) );
							}
						} else {
							$this->put( $rows, $c['row'], $c['col'], $this->show_number( unpack( 'e', substr( $b, 6, 8 ) )[1], $c['xf'] ) );
						}
					}
					break;
				case 0x0207:
					if ( null !== $pending ) {
						$pos = 0;
						$this->put( $rows, $pending['row'], $pending['col'], $biff8 ? $this->biff8_string( $b, $pos, 2 ) : $this->biff5_string( $b, $pos, 2, $codepage ) );
						$pending = null;
					}
					break;
			}
			if ( count( $rows ) > $max_rows ) {
				break;
			}
			if ( 0 === count( $rows ) % 256 ) {
				$this->room();
			}
		}

		$this->order_rows( $rows );

		return $rows;
	}

	private function put( &$rows, $row, $col, $text ) {
		$text = (string) $text;
		if ( '' === trim( $text ) || $col >= self::MAX_COLS || $col < 0 || $row < 0 ) {
			return;
		}
		$rows[ $row + 1 ][ (int) $col ] = $text;
	}

	private function order_rows( &$rows ) {
		$prev = -1;
		foreach ( array_keys( $rows ) as $n ) {
			if ( $n <= $prev ) {
				ksort( $rows, SORT_NUMERIC );
				return;
			}
			$prev = $n;
		}
	}

	private function rk( $v ) {
		if ( $v & 2 ) {
			$n = ( $v >> 2 ) & 0x3FFFFFFF;
			if ( $n & 0x20000000 ) {
				$n -= 0x40000000;
			}
			$num = (float) $n;
		} else {
			$num = unpack( 'e', pack( 'V', 0 ) . pack( 'V', $v & 0xFFFFFFFC ) )[1];
		}

		return ( $v & 1 ) ? $num / 100 : $num;
	}

	private function error_text( $code ) {
		$map = array(
			0x00 => '#NULL!',
			0x07 => '#DIV/0!',
			0x0F => '#VALUE!',
			0x17 => '#REF!',
			0x1D => '#NAME?',
			0x24 => '#NUM!',
			0x2A => '#N/A',
		);

		return isset( $map[ $code ] ) ? $map[ $code ] : '#N/A';
	}

	private function biff5_string( $b, &$pos, $lenbytes, $codepage ) {
		if ( $pos + $lenbytes > strlen( $b ) ) {
			throw new CX_Sidrena_Excel_Error( 'xls' );
		}
		$n    = 1 === $lenbytes ? ord( $b[ $pos ] ) : unpack( 'v', substr( $b, $pos, 2 ) )[1];
		$pos += $lenbytes;
		$raw  = (string) substr( $b, $pos, $n );
		$pos += $n;

		return $this->decode8( $raw, $codepage );
	}

	private function biff8_string( $b, &$pos, $lenbytes ) {
		if ( $pos + $lenbytes + 1 > strlen( $b ) ) {
			throw new CX_Sidrena_Excel_Error( 'xls' );
		}
		$n     = 1 === $lenbytes ? ord( $b[ $pos ] ) : unpack( 'v', substr( $b, $pos, 2 ) )[1];
		$pos  += $lenbytes;
		$flags = ord( $b[ $pos++ ] );
		$runs  = 0;
		$ext   = 0;
		if ( $flags & 8 ) {
			$runs = unpack( 'v', substr( $b, $pos, 2 ) )[1];
			$pos += 2;
		}
		if ( $flags & 4 ) {
			$ext  = unpack( 'V', substr( $b, $pos, 4 ) )[1];
			$pos += 4;
		}
		$wide = $flags & 1;
		$raw  = (string) substr( $b, $pos, $wide ? 2 * $n : $n );
		$pos += strlen( $raw ) + 4 * $runs + $ext;

		return $wide ? $this->utf16( $raw ) : $this->latin1( $raw );
	}

	private function biff8_sst( $parts ) {
		$out = array();
		$pi  = 0;
		$cur = $parts[0];
		$pos = 8;
		if ( strlen( $cur ) < 8 ) {
			throw new CX_Sidrena_Excel_Error( 'xls' );
		}
		$unique = unpack( 'V', substr( $cur, 4, 4 ) )[1];
		$next   = function () use ( &$pi, &$cur, &$pos, $parts ) {
			++$pi;
			if ( ! isset( $parts[ $pi ] ) ) {
				throw new CX_Sidrena_Excel_Error( 'xls' );
			}
			$cur = $parts[ $pi ];
			$pos = 0;
		};
		$take   = function ( $n ) use ( &$cur, &$pos, $next ) {
			$got = '';
			while ( strlen( $got ) < $n ) {
				if ( $pos >= strlen( $cur ) ) {
					$next();
				}
				$piece = (string) substr( $cur, $pos, $n - strlen( $got ) );
				$got  .= $piece;
				$pos  += strlen( $piece );
			}

			return $got;
		};
		for ( $k = 0; $k < $unique; $k++ ) {
			if ( $pos >= strlen( $cur ) ) {
				$next();
			}
			$head  = $take( 3 );
			$n     = unpack( 'v', $head )[1];
			$flags = ord( $head[2] );
			$runs  = ( $flags & 8 ) ? unpack( 'v', $take( 2 ) )[1] : 0;
			$ext   = ( $flags & 4 ) ? unpack( 'V', $take( 4 ) )[1] : 0;
			$wide  = $flags & 1;
			$text  = '';
			$left  = $n;
			while ( $left > 0 ) {
				if ( $pos >= strlen( $cur ) ) {
					$next();
					$wide = ord( $cur[0] ) & 1;
					$pos  = 1;
				}
				$avail = (int) ( ( strlen( $cur ) - $pos ) / ( $wide ? 2 : 1 ) );
				$count = min( $avail, $left );
				if ( $count < 1 ) {
					throw new CX_Sidrena_Excel_Error( 'xls' );
				}
				$raw   = (string) substr( $cur, $pos, $wide ? 2 * $count : $count );
				$text .= $wide ? $this->utf16( $raw ) : $this->latin1( $raw );
				$pos  += strlen( $raw );
				$left -= $count;
			}
			$skip = 4 * $runs + $ext;
			if ( $skip > 0 ) {
				$take( $skip );
			}
			$out[] = $text;
		}

		return $out;
	}

	private function decode8( $raw, $codepage ) {
		if ( '' === $raw || ! preg_match( '/[\x80-\xFF]/', $raw ) ) {
			return $raw;
		}
		$map = array(
			367   => 'ASCII',
			1250  => 'CP1250',
			1251  => 'CP1251',
			1252  => 'CP1252',
			1257  => 'CP1257',
			10000 => 'MACINTOSH',
			32768 => 'MACINTOSH',
			32769 => 'CP1252',
		);
		$enc = isset( $map[ $codepage ] ) ? $map[ $codepage ] : 'CP1250';
		if ( function_exists( 'iconv' ) ) {
			$out = @iconv( $enc, 'UTF-8//IGNORE', $raw );
			if ( is_string( $out ) ) {
				return $out;
			}
		}

		return $this->latin1( $raw );
	}

	private function latin1( $raw ) {
		if ( ! preg_match( '/[\x80-\xFF]/', $raw ) ) {
			return $raw;
		}
		$out = '';
		for ( $i = 0, $n = strlen( $raw ); $i < $n; $i++ ) {
			$out .= self::utf8_char( ord( $raw[ $i ] ) );
		}

		return $out;
	}

	private function utf16( $raw ) {
		$out   = '';
		$units = array_values( (array) unpack( 'v*', strlen( $raw ) % 2 ? substr( $raw, 0, -1 ) : $raw ) );
		for ( $i = 0, $n = count( $units ); $i < $n; $i++ ) {
			$u = $units[ $i ];
			if ( $u >= 0xD800 && $u <= 0xDBFF && isset( $units[ $i + 1 ] ) && $units[ $i + 1 ] >= 0xDC00 && $units[ $i + 1 ] <= 0xDFFF ) {
				$u = 0x10000 + ( ( $u - 0xD800 ) << 10 ) + ( $units[ ++$i ] - 0xDC00 );
			} elseif ( $u >= 0xD800 && $u <= 0xDFFF ) {
				$u = 0xFFFD;
			}
			$out .= self::utf8_char( $u );
		}

		return $out;
	}

	private static function utf8_char( $cp ) {
		if ( $cp < 0x80 ) {
			return chr( $cp );
		}
		if ( $cp < 0x800 ) {
			return chr( 0xC0 | ( $cp >> 6 ) ) . chr( 0x80 | ( $cp & 0x3F ) );
		}
		if ( $cp < 0x10000 ) {
			return chr( 0xE0 | ( $cp >> 12 ) ) . chr( 0x80 | ( ( $cp >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $cp & 0x3F ) );
		}

		return chr( 0xF0 | ( $cp >> 18 ) ) . chr( 0x80 | ( ( $cp >> 12 ) & 0x3F ) ) . chr( 0x80 | ( ( $cp >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $cp & 0x3F ) );
	}

	private function read_zip( $d, $max_rows ) {
		$zip = $this->zip_index( $d );
		if ( isset( $zip['mimetype'] ) ) {
			$type = 0 === $zip['mimetype']['method'] ? (string) substr( $d, $this->zip_data_at( $d, $zip['mimetype'] ), 80 ) : '';
			if ( 0 === strpos( $type, 'application/vnd.oasis.opendocument.spreadsheet' ) ) {
				throw new CX_Sidrena_Excel_Error( 'ods' );
			}
			if ( 0 === strpos( $type, 'application/vnd.oasis.opendocument' ) ) {
				throw new CX_Sidrena_Excel_Error( 'other' );
			}
		}
		$book = '';
		foreach ( array_keys( $zip ) as $name ) {
			if ( preg_match( '#(^|/)workbook\.xml$#', $name ) ) {
				$book = $name;
				break;
			}
		}
		if ( '' === $book ) {
			throw new CX_Sidrena_Excel_Error( isset( $zip['content.xml'] ) && isset( $zip['meta.xml'] ) ? 'ods' : 'other' );
		}
		if ( ! self::xlsx_readable() ) {
			throw new CX_Sidrena_Excel_Error( 'xls' );
		}

		foreach ( $this->rels( $d, $zip, '_rels/.rels', '' ) as $rel ) {
			if ( '/officedocument' === substr( strtolower( $rel['type'] ), -15 ) && isset( $zip[ $rel['target'] ] ) ) {
				$book = $rel['target'];
				break;
			}
		}
		$dir    = false !== strrpos( $book, '/' ) ? substr( $book, 0, strrpos( $book, '/' ) + 1 ) : '';
		$wbrels = $this->rels( $d, $zip, $dir . '_rels/' . basename( $book ) . '.rels', $dir );

		$sheets = array();
		$this->xml_run(
			$this->part( $d, $zip, $book, self::MAX_PART_BYTES ),
			function ( $name, $attrs ) use ( &$sheets ) {
				if ( 'workbookPr' === $name && isset( $attrs['date1904'] ) ) {
					$this->date1904 = in_array( strtolower( (string) $attrs['date1904'] ), array( '1', 'true' ), true );
				}
				if ( 'sheet' === $name ) {
					$sheets[] = array(
						'name'   => isset( $attrs['name'] ) ? (string) $attrs['name'] : '',
						'hidden' => isset( $attrs['state'] ) && 'visible' !== (string) $attrs['state'],
						'rid'    => isset( $attrs['id'] ) ? (string) $attrs['id'] : '',
					);
				}
			}
		);
		$first = null;
		foreach ( $sheets as $sheet ) {
			if ( ! $sheet['hidden'] ) {
				$first = $sheet;
				break;
			}
		}
		if ( null === $first && $sheets ) {
			$first = $sheets[0];
		}
		$target = '';
		$styles = '';
		$shared = '';
		foreach ( $wbrels as $id => $rel ) {
			$type = strtolower( $rel['type'] );
			if ( null !== $first && $id === $first['rid'] ) {
				$target = $rel['target'];
			}
			if ( '/styles' === substr( $type, -7 ) ) {
				$styles = $rel['target'];
			}
			if ( '/sharedstrings' === substr( $type, -14 ) ) {
				$shared = $rel['target'];
			}
		}
		if ( null === $first || '' === $target || ! isset( $zip[ $target ] ) ) {
			throw new CX_Sidrena_Excel_Error( 'xls' );
		}

		if ( '' !== $styles && isset( $zip[ $styles ] ) ) {
			$this->xlsx_styles( $this->part( $d, $zip, $styles, self::MAX_PART_BYTES ) );
		}
		$strings = ( '' !== $shared && isset( $zip[ $shared ] ) ) ? $this->xlsx_shared( $d, $zip, $shared ) : array();

		return array(
			'rows'   => $this->xlsx_sheet( $d, $zip, $target, $strings, $max_rows ),
			'sheets' => array(
				'count' => count( $sheets ),
				'first' => (string) $first['name'],
			),
		);
	}

	private function zip_index( $d ) {
		$len  = strlen( $d );
		$from = max( 0, $len - 65557 );
		$at   = strrpos( (string) substr( $d, $from ), "PK\x05\x06" );
		if ( false === $at || $from + $at + 22 > $len ) {
			throw new CX_Sidrena_Excel_Error( 'xls' );
		}
		$eocd = $from + $at;
		$e    = unpack( 'vdisk/vcddisk/vhere/ventries/Vsize/Voffset', substr( $d, $eocd + 4, 16 ) );
		if ( 0xFFFF === $e['entries'] || 0xFFFFFFFF === $e['size'] || 0xFFFFFFFF === $e['offset'] || 0 !== $e['disk'] || 0 !== $e['cddisk']
			|| ( $eocd >= 20 && "PK\x06\x07" === substr( $d, $eocd - 20, 4 ) ) ) {
			throw new CX_Sidrena_Excel_Error( 'xls' );
		}
		$out = array();
		$p   = (int) $e['offset'];
		for ( $i = 0; $i < $e['entries']; $i++ ) {
			if ( $p + 46 > $len || "PK\x01\x02" !== substr( $d, $p, 4 ) ) {
				throw new CX_Sidrena_Excel_Error( 'xls' );
			}
			$c    = unpack( 'vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnlen/vxlen/vclen/vdisk/vint/Vext/Vlho', substr( $d, $p + 8, 38 ) );
			$name = (string) substr( $d, $p + 46, $c['nlen'] );
			$xtra = (string) substr( $d, $p + 46 + $c['nlen'], $c['xlen'] );
			$p   += 46 + $c['nlen'] + $c['xlen'] + $c['clen'];
			if ( 0xFFFFFFFF === $c['csize'] || 0xFFFFFFFF === $c['usize'] || 0xFFFFFFFF === $c['lho'] || self::has_zip64( $xtra ) ) {
				throw new CX_Sidrena_Excel_Error( 'xls' );
			}
			$key = strtolower( ltrim( str_replace( '\\', '/', $name ), '/' ) );
			if ( '' === $key || isset( $out[ $key ] ) ) {
				continue;
			}
			$out[ $key ] = array(
				'flags'  => (int) $c['flags'],
				'method' => (int) $c['method'],
				'csize'  => (int) $c['csize'],
				'usize'  => (int) $c['usize'],
				'lho'    => (int) $c['lho'],
			);
		}

		return $out;
	}

	private function zip_data_at( $d, $entry ) {
		$lho = $entry['lho'];
		if ( $lho + 30 > strlen( $d ) || "PK\x03\x04" !== substr( $d, $lho, 4 ) ) {
			throw new CX_Sidrena_Excel_Error( 'xls' );
		}
		$l    = unpack( 'vnlen/vxlen', substr( $d, $lho + 26, 4 ) );
		$from = $lho + 30 + $l['nlen'] + $l['xlen'];
		if ( $from + $entry['csize'] > strlen( $d ) || self::has_zip64( (string) substr( $d, $lho + 30 + $l['nlen'], $l['xlen'] ) ) ) {
			throw new CX_Sidrena_Excel_Error( 'xls' );
		}

		return $from;
	}

	private static function has_zip64( $extra ) {
		for ( $i = 0; $i + 4 <= strlen( $extra ); ) {
			$h = unpack( 'vid/vsize', substr( $extra, $i, 4 ) );
			if ( 0x0001 === $h['id'] ) {
				return true;
			}
			$i += 4 + $h['size'];
		}

		return false;
	}

	private function zip_each( $d, $entry, $limit, $sink ) {
		if ( $entry['flags'] & 1 ) {
			throw new CX_Sidrena_Excel_Error( 'xls' );
		}
		$from = $this->zip_data_at( $d, $entry );
		$size = $entry['csize'];
		$made = 0;
		$give = function ( $piece ) use ( &$made, $limit, $sink ) {
			$made           += strlen( $piece );
			$this->inflated += strlen( $piece );
			if ( $made > $limit || $this->inflated > self::MAX_TOTAL_BYTES ) {
				throw new CX_Sidrena_Excel_Error( 'xls' );
			}
			if ( '' !== $piece ) {
				$sink( $piece );
			}
		};
		if ( 0 === $entry['method'] ) {
			if ( $size !== $entry['usize'] ) {
				throw new CX_Sidrena_Excel_Error( 'xls' );
			}
			for ( $o = 0; $o < $size; $o += 65536 ) {
				$give( (string) substr( $d, $from + $o, min( 65536, $size - $o ) ) );
			}
			return;
		}
		if ( 8 !== $entry['method'] ) {
			throw new CX_Sidrena_Excel_Error( 'xls' );
		}
		$ctx = inflate_init( ZLIB_ENCODING_RAW );
		if ( false === $ctx ) {
			throw new CX_Sidrena_Excel_Error( 'xls' );
		}
		$ended = false;
		for ( $o = 0; $o < $size && ! $ended; $o += self::INFLATE_STEP ) {
			$out = @inflate_add( $ctx, (string) substr( $d, $from + $o, min( self::INFLATE_STEP, $size - $o ) ), ZLIB_SYNC_FLUSH );
			if ( false === $out ) {
				throw new CX_Sidrena_Excel_Error( 'xls' );
			}
			$give( $out );
			$ended = ZLIB_STREAM_END === inflate_get_status( $ctx );
		}
		if ( ! $ended ) {
			throw new CX_Sidrena_Excel_Error( 'xls' );
		}
	}

	private function part( $d, $zip, $name, $limit ) {
		if ( ! isset( $zip[ $name ] ) ) {
			throw new CX_Sidrena_Excel_Error( 'xls' );
		}
		$out = '';
		$this->zip_each(
			$d,
			$zip[ $name ],
			$limit,
			function ( $piece ) use ( &$out ) {
				$out .= $piece;
			}
		);

		return $out;
	}

	private function rels( $d, $zip, $name, $base ) {
		$name = strtolower( $name );
		if ( ! isset( $zip[ $name ] ) ) {
			return array();
		}
		$out = array();
		$this->xml_run(
			$this->part( $d, $zip, $name, self::MAX_PART_BYTES ),
			function ( $el, $attrs ) use ( &$out, $base ) {
				if ( 'Relationship' !== $el || ! isset( $attrs['Id'], $attrs['Target'] ) ) {
					return;
				}
				if ( isset( $attrs['TargetMode'] ) && 'external' === strtolower( (string) $attrs['TargetMode'] ) ) {
					return;
				}
				$out[ (string) $attrs['Id'] ] = array(
					'type'   => isset( $attrs['Type'] ) ? (string) $attrs['Type'] : '',
					'target' => self::part_name( (string) $attrs['Target'], $base ),
				);
			}
		);

		return $out;
	}

	private static function part_name( $target, $base ) {
		$target = rawurldecode( str_replace( '\\', '/', $target ) );
		$path   = '/' === substr( $target, 0, 1 ) ? substr( $target, 1 ) : $base . $target;
		$out    = array();
		foreach ( explode( '/', $path ) as $seg ) {
			if ( '' === $seg || '.' === $seg ) {
				continue;
			}
			if ( '..' === $seg ) {
				array_pop( $out );
				continue;
			}
			$out[] = $seg;
		}

		return strtolower( implode( '/', $out ) );
	}

	private function xlsx_styles( $xml ) {
		$in_xfs = false;
		$this->xml_run(
			$xml,
			function ( $el, $attrs, $path ) use ( &$in_xfs ) {
				if ( 'numFmt' === $el && isset( $attrs['numFmtId'], $attrs['formatCode'] ) ) {
					$this->formats[ (int) $attrs['numFmtId'] ] = (string) $attrs['formatCode'];
				}
				if ( 'xf' === $el && 'cellXfs' === $path ) {
					$this->xf_format[] = isset( $attrs['numFmtId'] ) ? (int) $attrs['numFmtId'] : 0;
				}
			}
		);
	}

	private function xlsx_shared( $d, $zip, $name ) {
		$out   = array();
		$buf   = null;
		$depth = array();
		$x     = $this->xml_start(
			function ( $el ) use ( &$buf, &$depth ) {
				$depth[] = $el;
				if ( 'si' === $el ) {
					$buf = '';
				}
			},
			function ( $el ) use ( &$out, &$buf, &$depth ) {
				array_pop( $depth );
				if ( 'si' === $el ) {
					$out[] = self::unescape( (string) $buf );
					$buf   = null;
				}
			},
			function ( $text ) use ( &$buf, &$depth ) {
				if ( null !== $buf && 't' === end( $depth ) && ! in_array( 'rPh', $depth, true ) ) {
					$buf .= $text;
				}
			}
		);
		$this->zip_each(
			$d,
			$zip[ $name ],
			self::MAX_SHEET_BYTES,
			function ( $piece ) use ( &$x ) {
				$this->xml_feed( $x, $piece, false );
			}
		);
		$this->xml_feed( $x, '', true );

		return $out;
	}

	private function xlsx_sheet( $d, $zip, $name, $strings, $max_rows ) {
		$rows  = array();
		$row   = 0;
		$col   = -1;
		$cell  = null;
		$depth = array();
		$x     = $this->xml_start(
			function ( $el, $attrs ) use ( &$rows, &$row, &$col, &$cell, &$depth ) {
				$depth[] = $el;
				if ( 'row' === $el ) {
					$row = isset( $attrs['r'] ) && (int) $attrs['r'] > 0 ? (int) $attrs['r'] : $row + 1;
					$col = -1;
					if ( 0 === $row % 256 ) {
						$this->room();
					}
				} elseif ( 'c' === $el ) {
					$col  = isset( $attrs['r'] ) ? self::column( (string) $attrs['r'], $col + 1 ) : $col + 1;
					$cell = array(
						't' => isset( $attrs['t'] ) ? (string) $attrs['t'] : 'n',
						's' => isset( $attrs['s'] ) ? (int) $attrs['s'] : 0,
						'v' => '',
						'i' => '',
					);
				}
			},
			function ( $el ) use ( &$rows, &$row, &$col, &$cell, &$depth, $strings, $max_rows ) {
				array_pop( $depth );
				if ( 'c' === $el && null !== $cell ) {
					$text = $this->xlsx_cell( $cell, $strings );
					if ( '' !== trim( $text ) && $col >= 0 && $col < self::MAX_COLS && $row > 0 ) {
						$rows[ $row ][ $col ] = $text;
						if ( count( $rows ) > $max_rows ) {
							throw new CX_Sidrena_Excel_Stop();
						}

					}
					$cell = null;
				}
			},
			function ( $text ) use ( &$cell, &$depth ) {
				if ( null === $cell ) {
					return;
				}
				$top = end( $depth );
				if ( 'v' === $top ) {
					$cell['v'] .= $text;
				} elseif ( 't' === $top && in_array( 'is', $depth, true ) && ! in_array( 'rPh', $depth, true ) ) {
					$cell['i'] .= $text;
				}
			}
		);
		try {
			$this->zip_each(
				$d,
				$zip[ $name ],
				self::MAX_SHEET_BYTES,
				function ( $piece ) use ( &$x ) {
					$this->xml_feed( $x, $piece, false );
				}
			);
			$this->xml_feed( $x, '', true );
		} catch ( CX_Sidrena_Excel_Stop $stop ) {
			unset( $stop );
		}

		$this->order_rows( $rows );

		return $rows;
	}

	private function xlsx_cell( $cell, $strings ) {
		$v = trim( (string) $cell['v'] );
		switch ( $cell['t'] ) {
			case 's':
				if ( '' === $v ) {
					return '';
				}
				if ( ! ctype_digit( $v ) || ! isset( $strings[ (int) $v ] ) ) {
					throw new CX_Sidrena_Excel_Error( 'xls' );
				}
				return $strings[ (int) $v ];
			case 'inlineStr':
				return self::unescape( (string) $cell['i'] );
			case 'str':
				return self::unescape( (string) $cell['v'] );
			case 'b':
				return '' === $v ? '' : ( '1' === $v || 'true' === strtolower( $v ) ? 'ISTINA' : 'LAŽ' );
			case 'e':
				return $v;
			case 'd':
				$serial = self::iso_serial( $v, $this->date1904 );
				return null === $serial ? $v : $this->show_number( $serial, $cell['s'] );
			default:
				if ( '' === $v ) {
					return '';
				}
				if ( ! is_numeric( $v ) ) {
					return $v;
				}
				return $this->show_number( (float) $v, $cell['s'] );
		}
	}

	private static function column( $ref, $fallback ) {
		if ( ! preg_match( '/^\$?([A-Za-z]{1,3})/', $ref, $m ) ) {
			return $fallback;
		}
		$n = 0;
		foreach ( str_split( strtoupper( $m[1] ) ) as $ch ) {
			$n = $n * 26 + ( ord( $ch ) - 64 );
		}

		return $n - 1;
	}

	private static function unescape( $text ) {
		if ( false === strpos( $text, '_x' ) ) {
			return $text;
		}

		return (string) preg_replace_callback(
			'/_x([0-9A-Fa-f]{4})_/',
			function ( $m ) {
				return self::utf8_char( hexdec( $m[1] ) );
			},
			$text
		);
	}

	private static function iso_serial( $iso, $date1904 ) {
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})(?:T(\d{2}):(\d{2})(?::(\d{2}))?)?/', $iso, $m ) ) {
			return null;
		}
		$days = ( gmmktime( 0, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1] ) - gmmktime( 0, 0, 0, 12, 30, 1899 ) ) / 86400;
		if ( $date1904 ) {
			$days -= 1462;
		} elseif ( $days < 61 ) {
			--$days;
		}
		$secs = isset( $m[4] ) ? (int) $m[4] * 3600 + (int) $m[5] * 60 + ( isset( $m[6] ) ? (int) $m[6] : 0 ) : 0;

		return $days + $secs / 86400;
	}

	private function xml_run( $xml, $on_start ) {
		$stack = array();
		$x     = $this->xml_start(
			function ( $el, $attrs ) use ( &$stack, $on_start ) {
				$on_start( $el, $attrs, (string) end( $stack ) );
				$stack[] = $el;
			},
			function () use ( &$stack ) {
				array_pop( $stack );
			},
			null
		);
		$this->xml_feed( $x, $xml, true );
	}

	private function xml_start( $start, $end, $text ) {
		$p = xml_parser_create( 'UTF-8' );
		xml_parser_set_option( $p, XML_OPTION_CASE_FOLDING, 0 );
		xml_parser_set_option( $p, XML_OPTION_SKIP_WHITE, 0 );
		xml_parser_set_option( $p, XML_OPTION_TARGET_ENCODING, 'UTF-8' );
		$local = function ( $name ) {
			$at = strrpos( $name, ':' );
			return false === $at ? $name : substr( $name, $at + 1 );
		};
		xml_set_element_handler(
			$p,
			function ( $parser, $name, $attrs ) use ( $start, $local ) {
				unset( $parser );
				$plain = array();
				foreach ( $attrs as $k => $val ) {
					$lk = $local( $k );
					if ( ! isset( $plain[ $lk ] ) ) {
						$plain[ $lk ] = $val;
					}
				}
				$start( $local( $name ), $plain );
			},
			function ( $parser, $name ) use ( $end, $local ) {
				unset( $parser );
				$end( $local( $name ) );
			}
		);
		if ( null !== $text ) {
			xml_set_character_data_handler(
				$p,
				function ( $parser, $data ) use ( $text ) {
					unset( $parser );
					$text( $data );
				}
			);
		}

		return array(
			'p'    => $p,
			'tail' => '',
		);
	}

	private function xml_feed( &$x, $piece, $final ) {
		$look = $x['tail'] . $piece;
		if ( false !== stripos( $look, '<!DOCTYPE' ) || false !== stripos( $look, '<!ENTITY' ) ) {
			throw new CX_Sidrena_Excel_Error( 'xls' );
		}
		$x['tail'] = (string) substr( $look, -8 );
		if ( ! xml_parse( $x['p'], $piece, $final ) ) {
			throw new CX_Sidrena_Excel_Error( 'xls' );
		}
	}

	public function show_number( $v, $xf ) {
		$id   = isset( $this->xf_format[ $xf ] ) ? (int) $this->xf_format[ $xf ] : 0;
		$code = isset( $this->formats[ $id ] ) ? $this->formats[ $id ] : self::builtin_format( $id );

		return self::format_number( (float) $v, $id, $code, $this->date1904 );
	}

	public static function builtin_format( $id ) {
		$map = array(
			0  => 'General',
			1  => '0',
			2  => '0.00',
			3  => '#,##0',
			4  => '#,##0.00',
			5  => '#,##0',
			6  => '#,##0',
			7  => '#,##0.00',
			8  => '#,##0.00',
			9  => '0%',
			10 => '0.00%',
			11 => '0.00E+00',
			12 => '# ?/?',
			13 => '# ??/??',
			14 => 'DATE14',
			15 => 'd-mmm-yy',
			16 => 'd-mmm',
			17 => 'mmm-yy',
			18 => 'h:mm AM/PM',
			19 => 'h:mm:ss AM/PM',
			20 => 'h:mm',
			21 => 'h:mm:ss',
			22 => 'DATE22',
			37 => '#,##0 ;(#,##0)',
			38 => '#,##0 ;(#,##0)',
			39 => '#,##0.00;(#,##0.00)',
			40 => '#,##0.00;(#,##0.00)',
			41 => '#,##0',
			42 => '#,##0',
			43 => '#,##0.00',
			44 => '#,##0.00',
			45 => 'mm:ss',
			46 => '[h]:mm:ss',
			47 => 'mmss.0',
			48 => '##0.0E+0',
			49 => '@',
		);

		return isset( $map[ $id ] ) ? $map[ $id ] : 'General';
	}

	public static function format_number( $v, $id, $code, $date1904 ) {
		if ( 14 === $id || 'DATE14' === $code ) {
			$out = self::date_text( $v, $date1904, false );
			return null === $out ? self::general( $v ) : $out;
		}
		if ( 22 === $id || 'DATE22' === $code ) {
			$out = self::date_text( $v, $date1904, true );
			return null === $out ? self::general( $v ) : $out;
		}
		$sections = self::sections( (string) $code );
		$sec      = $sections[0];
		$sign     = $v < 0 ? '-' : '';
		$abs      = abs( $v );
		if ( $v < 0 && isset( $sections[1] ) && '' !== trim( $sections[1] ) ) {
			$sec  = $sections[1];
			$sign = '';
		} elseif ( 0.0 === (float) $v && isset( $sections[2] ) ) {
			$sec = $sections[2];
		}
		$tokens = self::tokens( $sec );
		if ( null === $tokens ) {
			return self::general( $v );
		}
		$kind = self::kind( $tokens );
		if ( 'date' === $kind ) {
			$out = self::date_tokens( $tokens, $v, $date1904 );
			return null === $out ? self::general( $v ) : $out;
		}
		if ( 'general' === $kind ) {
			$out = '';
			foreach ( $tokens as $t ) {
				$out .= 'G' === $t[0] ? self::general( $abs ) : ( 'L' === $t[0] ? $t[1] : '' );
			}
			return $sign . $out;
		}
		if ( 'number' === $kind ) {
			$out = self::number_tokens( $tokens, $abs );
			return null === $out ? self::general( $v ) : $sign . $out;
		}
		if ( 'text' === $kind ) {
			$out = '';
			foreach ( $tokens as $t ) {
				$out .= '@' === $t[0] ? self::general( $abs ) : ( 'L' === $t[0] ? $t[1] : '' );
			}
			return $sign . $out;
		}

		return self::general( $v );
	}

	private static function sections( $code ) {
		$out   = array();
		$cur   = '';
		$quote = false;
		$brack = false;
		for ( $i = 0, $n = strlen( $code ); $i < $n; $i++ ) {
			$ch = $code[ $i ];
			if ( '\\' === $ch && ! $quote && $i + 1 < $n ) {
				$cur .= $ch . $code[ ++$i ];
				continue;
			}
			if ( '"' === $ch && ! $brack ) {
				$quote = ! $quote;
			} elseif ( '[' === $ch && ! $quote ) {
				$brack = true;
			} elseif ( ']' === $ch && ! $quote ) {
				$brack = false;
			} elseif ( ';' === $ch && ! $quote && ! $brack ) {
				$out[] = $cur;
				$cur   = '';
				continue;
			}
			$cur .= $ch;
		}
		$out[] = $cur;

		return $out;
	}

	private static function tokens( $sec ) {
		$out = array();
		$n   = strlen( $sec );
		$i   = 0;
		while ( $i < $n ) {
			$ch = $sec[ $i ];
			if ( '"' === $ch ) {
				$end = strpos( $sec, '"', $i + 1 );
				$end = false === $end ? $n : $end;
				$out[] = array( 'L', (string) substr( $sec, $i + 1, $end - $i - 1 ) );
				$i     = $end + 1;
				continue;
			}
			if ( '\\' === $ch ) {
				$len   = $i + 1 < $n ? self::char_len( $sec, $i + 1 ) : 0;
				$out[] = array( 'L', (string) substr( $sec, $i + 1, $len ) );
				$i    += 1 + $len;
				continue;
			}
			if ( '_' === $ch ) {
				$out[] = array( 'L', ' ' );
				$i    += 1 + ( $i + 1 < $n ? self::char_len( $sec, $i + 1 ) : 0 );
				continue;
			}
			if ( '*' === $ch ) {
				$i += 1 + ( $i + 1 < $n ? self::char_len( $sec, $i + 1 ) : 0 );
				continue;
			}
			if ( '[' === $ch ) {
				$end = strpos( $sec, ']', $i );
				if ( false === $end ) {
					return null;
				}
				$in = (string) substr( $sec, $i + 1, $end - $i - 1 );
				$i  = $end + 1;
				if ( preg_match( '/^(Red|Black|Blue|Cyan|Green|Magenta|White|Yellow|Color\s*\d+)$/i', $in ) ) {
					continue;
				}
				if ( '$' === substr( $in, 0, 1 ) ) {
					$sym = substr( $in, 1 );
					$cut = strpos( (string) $sym, '-' );
					$sym = false === $cut ? $sym : substr( $sym, 0, $cut );
					if ( '' !== (string) $sym ) {
						$out[] = array( 'L', (string) $sym );
					}
					continue;
				}
				$out[] = array( 'X', $in );
				continue;
			}
			if ( 0 === strncasecmp( (string) substr( $sec, $i, 7 ), 'General', 7 ) ) {
				$out[] = array( 'G', 'General' );
				$i    += 7;
				continue;
			}
			if ( 0 === strncasecmp( (string) substr( $sec, $i, 5 ), 'AM/PM', 5 ) ) {
				$out[] = array( 'D', 'am/pm' );
				$i    += 5;
				continue;
			}
			if ( 0 === strncasecmp( (string) substr( $sec, $i, 3 ), 'A/P', 3 ) ) {
				$out[] = array( 'D', 'a/p' );
				$i    += 3;
				continue;
			}
			if ( false !== strpos( 'yYmMdDhHsS', $ch ) ) {
				$j = $i;
				while ( $j < $n && strtolower( $sec[ $j ] ) === strtolower( $ch ) ) {
					++$j;
				}
				$out[] = array( 'D', strtolower( (string) substr( $sec, $i, $j - $i ) ) );
				$i     = $j;
				continue;
			}
			if ( ( 'E' === $ch || 'e' === $ch ) && $i + 1 < $n && ( '+' === $sec[ $i + 1 ] || '-' === $sec[ $i + 1 ] ) ) {
				$out[] = array( 'X', 'E' );
				$i    += 2;
				continue;
			}
			if ( '0' === $ch || '#' === $ch || '?' === $ch ) {
				$out[] = array( '0', $ch );
				++$i;
				continue;
			}
			if ( ',' === $ch || '.' === $ch || '%' === $ch || '@' === $ch || '/' === $ch ) {
				$out[] = array( $ch, $ch );
				++$i;
				continue;
			}
			if ( ctype_digit( $ch ) ) {
				$out[] = array( 'X', $ch );
				++$i;
				continue;
			}
			$len   = self::char_len( $sec, $i );
			$out[] = array( 'L', (string) substr( $sec, $i, $len ) );
			$i    += $len;
		}

		return $out;
	}

	private static function char_len( $s, $i ) {
		$o = ord( $s[ $i ] );

		return $o < 0x80 ? 1 : ( $o >= 0xF0 ? 4 : ( $o >= 0xE0 ? 3 : 2 ) );
	}

	private static function kind( $tokens ) {
		$has = array();
		foreach ( $tokens as $t ) {
			$has[ $t[0] ] = true;
		}
		if ( isset( $has['X'] ) ) {
			return 'unknown';
		}
		if ( isset( $has['D'] ) ) {
			return isset( $has['0'] ) || isset( $has['G'] ) || isset( $has['%'] ) ? 'unknown' : 'date';
		}
		if ( isset( $has['/'] ) ) {
			return 'unknown';
		}
		if ( isset( $has['G'] ) ) {
			return isset( $has['0'] ) ? 'unknown' : 'general';
		}
		if ( isset( $has['0'] ) ) {
			return 'number';
		}
		if ( isset( $has['@'] ) ) {
			return 'text';
		}

		return 'unknown';
	}

	private static function number_tokens( $tokens, $abs ) {
		$first = null;
		$last  = null;
		foreach ( $tokens as $k => $t ) {
			if ( '0' === $t[0] ) {
				if ( null === $first ) {
					$first = $k;
				}
				$last = $k;
			}
		}
		$int_min  = 0;
		$dec_min  = 0;
		$dec_max  = 0;
		$group    = false;
		$point    = false;
		$percent  = 0;
		$prefix   = '';
		$suffix   = '';
		foreach ( $tokens as $k => $t ) {
			if ( '%' === $t[0] ) {
				++$percent;
			}
			if ( $k < $first ) {
				$prefix .= 'L' === $t[0] || '%' === $t[0] ? $t[1] : '';
				continue;
			}
			if ( $k > $last ) {
				if ( '.' === $t[0] && ! $point ) {
					$point = true;
					continue;
				}
				if ( ',' === $t[0] ) {
					return null;
				}
				$suffix .= 'L' === $t[0] || '%' === $t[0] || '.' === $t[0] ? $t[1] : '';
				continue;
			}
			switch ( $t[0] ) {
				case '0':
					if ( $point ) {
						++$dec_max;
						if ( '0' === $t[1] ) {
							$dec_min = $dec_max;
						}
					} elseif ( '0' === $t[1] ) {
						++$int_min;
					}
					break;
				case ',':
					if ( $point ) {
						return null;
					}
					$group = true;
					break;
				case '.':
					if ( $point ) {
						return null;
					}
					$point = true;
					break;
				default:
					return null;
			}
		}
		list( $int, $frac ) = self::round_plain( self::plain( $abs * pow( 100, $percent ) ), $dec_max );
		$int                = ltrim( $int, '0' );
		while ( strlen( $frac ) > $dec_min && '0' === substr( $frac, -1 ) ) {
			$frac = substr( $frac, 0, -1 );
		}
		if ( strlen( $int ) < $int_min ) {
			$int = str_repeat( '0', $int_min - strlen( $int ) ) . $int;
		}
		if ( $group && strlen( $int ) > 3 ) {
			$int = strrev( implode( '.', str_split( strrev( $int ), 3 ) ) );
		}
		$num = $int . ( '' !== $frac ? ',' . $frac : '' );
		if ( '' === $num ) {
			$num = '0';
		}

		return $prefix . $num . $suffix;
	}

	public static function general( $v ) {
		if ( 0.0 === (float) $v ) {
			return '0';
		}

		return ( $v < 0 ? '-' : '' ) . str_replace( '.', ',', self::plain( abs( $v ) ) );
	}

	private static function plain( $x ) {
		$s = ltrim( strtoupper( sprintf( '%.15G', abs( $x ) ) ), '+' );
		if ( false !== strpos( $s, 'E' ) ) {
			list( $mant, $exp ) = explode( 'E', $s );
			$bits   = explode( '.', $mant );
			$digits = $bits[0] . ( isset( $bits[1] ) ? $bits[1] : '' );
			$at     = strlen( $bits[0] ) + (int) $exp;
			if ( $at <= 0 ) {
				$s = '0.' . str_repeat( '0', -$at ) . $digits;
			} elseif ( $at >= strlen( $digits ) ) {
				$s = $digits . str_repeat( '0', $at - strlen( $digits ) );
			} else {
				$s = substr( $digits, 0, $at ) . '.' . substr( $digits, $at );
			}
		}
		if ( false !== strpos( $s, '.' ) ) {
			$s = rtrim( rtrim( $s, '0' ), '.' );
		}

		return '' === $s ? '0' : $s;
	}

	private static function round_plain( $s, $dec ) {
		$bits = explode( '.', $s, 2 );
		$int  = $bits[0];
		$frac = isset( $bits[1] ) ? $bits[1] : '';
		if ( strlen( $frac ) <= $dec ) {
			return array( $int, str_pad( $frac, $dec, '0' ) );
		}
		$keep = $int . substr( $frac, 0, $dec );
		if ( (int) $frac[ $dec ] >= 5 ) {
			$digits = str_split( $keep );
			for ( $k = count( $digits ) - 1; $k >= 0; $k-- ) {
				if ( '9' === $digits[ $k ] ) {
					$digits[ $k ] = '0';
					continue;
				}
				$digits[ $k ] = (string) ( (int) $digits[ $k ] + 1 );
				break;
			}
			$keep = ( $k < 0 ? '1' : '' ) . implode( '', $digits );
		}

		return array( (string) substr( $keep, 0, strlen( $keep ) - $dec ), $dec > 0 ? (string) substr( $keep, -$dec ) : '' );
	}

	private static function date_parts( $v, $date1904 ) {
		if ( $v < 0 || $v >= 2958466 ) {
			return null;
		}
		$days = (int) floor( $v );
		$secs = (int) round( ( $v - $days ) * 86400 );
		if ( $secs >= 86400 ) {
			++$days;
			$secs -= 86400;
		}
		if ( $date1904 ) {
			$ts = gmmktime( 0, 0, 0, 1, 1, 1904 ) + $days * 86400;
		} elseif ( 60 === $days ) {
			return array( 1900, 2, 29, intdiv( $secs, 3600 ), intdiv( $secs % 3600, 60 ), $secs % 60 );
		} else {
			$ts = gmmktime( 0, 0, 0, 12, 30, 1899 ) + ( $days < 60 ? $days + 1 : $days ) * 86400;
		}

		return array( (int) gmdate( 'Y', $ts ), (int) gmdate( 'n', $ts ), (int) gmdate( 'j', $ts ), intdiv( $secs, 3600 ), intdiv( $secs % 3600, 60 ), $secs % 60 );
	}

	private static function date_text( $v, $date1904, $time ) {
		$p = self::date_parts( $v, $date1904 );
		if ( null === $p ) {
			return null;
		}

		return sprintf( '%02d.%02d.%04d.', $p[2], $p[1], $p[0] ) . ( $time ? sprintf( ' %02d:%02d', $p[3], $p[4] ) : '' );
	}

	private static function date_tokens( $tokens, $v, $date1904 ) {
		$parts = array();
		foreach ( $tokens as $k => $t ) {
			if ( 'D' === $t[0] ) {
				$parts[] = $k;
			}
		}
		$minute = array();
		foreach ( $parts as $i => $k ) {
			if ( 'm' !== $tokens[ $k ][1][0] || strlen( $tokens[ $k ][1] ) > 2 ) {
				continue;
			}
			$prev = $i > 0 ? $tokens[ $parts[ $i - 1 ] ][1][0] : '';
			$next = isset( $parts[ $i + 1 ] ) ? $tokens[ $parts[ $i + 1 ] ][1][0] : '';
			if ( 'h' === $prev || 's' === $next ) {
				$minute[ $k ] = true;
			}
		}
		$has = array();
		foreach ( $parts as $k ) {
			$c = $tokens[ $k ][1][0];
			if ( 'm' === $c && isset( $minute[ $k ] ) ) {
				$c = 'n';
			}
			$has[ $c ] = true;
		}
		if ( isset( $has['y'], $has['m'], $has['d'] ) ) {
			return self::date_text( $v, $date1904, isset( $has['h'] ) );
		}
		$p = self::date_parts( $v, $date1904 );
		if ( null === $p ) {
			return null;
		}
		$ampm = isset( $has['a'] );
		$out  = '';
		foreach ( $tokens as $k => $t ) {
			if ( 'L' === $t[0] || '.' === $t[0] || ',' === $t[0] ) {
				$out .= $t[1];
				continue;
			}
			if ( '/' === $t[0] ) {
				$out .= '.';
				continue;
			}
			if ( 'D' !== $t[0] ) {
				return null;
			}
			$w = $t[1];
			switch ( $w[0] ) {
				case 'y':
					$out .= strlen( $w ) > 2 ? sprintf( '%04d', $p[0] ) : sprintf( '%02d', $p[0] % 100 );
					break;
				case 'd':
					if ( strlen( $w ) > 2 ) {
						return null;
					}
					$out .= 2 === strlen( $w ) ? sprintf( '%02d', $p[2] ) : (string) $p[2];
					break;
				case 'm':
					if ( isset( $minute[ $k ] ) ) {
						$out .= 2 === strlen( $w ) ? sprintf( '%02d', $p[4] ) : (string) $p[4];
					} elseif ( strlen( $w ) > 2 ) {
						return null;
					} else {
						$out .= 2 === strlen( $w ) ? sprintf( '%02d', $p[1] ) : (string) $p[1];
					}
					break;
				case 'h':
					$h    = $ampm ? ( 0 === $p[3] % 12 ? 12 : $p[3] % 12 ) : $p[3];
					$out .= strlen( $w ) > 1 ? sprintf( '%02d', $h ) : (string) $h;
					break;
				case 's':
					$out .= strlen( $w ) > 1 ? sprintf( '%02d', $p[5] ) : (string) $p[5];
					break;
				case 'a':
					$out .= $p[3] < 12 ? ( 'a/p' === $w ? 'A' : 'AM' ) : ( 'a/p' === $w ? 'P' : 'PM' );
					break;
				default:
					return null;
			}
		}

		return $out;
	}
}

class CX_Sidrena_Excel_Error extends Exception {
}

class CX_Sidrena_Excel_Stop extends Exception {
}
