<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Money {

	public static function normalize_price_catalog( $price ) {
		if ( ! isset( $price ) ) {
			return '';
		}
		$kept = self::amount_chars( self::without_gaps( sanitize_text_field( wp_unslash( (string) $price ) ) ) );
		if ( in_array( $kept, array( '', '-', '.', ',' ), true ) ) {
			return '';
		}
		if ( 1 === preg_match( '/^-?\d{1,3}(?:\.\d{3})+,\d+$/', $kept ) ) {
			$kept = strtr( str_replace( '.', '', $kept ), ',', '.' );
		} else {
			$kept = self::comma_as_point( $kept );
		}

		return is_numeric( $kept ) ? $kept : '';
	}

	public static function read_amount( $raw ) {
		$cell = (string) $raw;
		if ( 1 === preg_match( '/\d\s*[eE]\s*[+\-]?\s*\d/u', $cell ) ) {
			return self::amount_read( '', 'unreadable' );
		}
		$kept = self::amount_chars( $cell );
		if ( 1 !== preg_match( '/\d/', $kept ) ) {
			return self::amount_read( '', '' );
		}
		$minus = '-' === substr( $kept, 0, 1 ) ? '-' : '';
		$body  = '' === $minus ? $kept : (string) substr( $kept, 1 );

		if ( 1 === preg_match( '/^\d+$/', $body ) ) {
			return self::amount_read( $minus . self::whole( $body ), '' );
		}
		if ( 1 === preg_match( '/^(\d*)[.,](\d+)$/', $body, $one ) ) {
			$looks_like_thousands = '' !== $one[1] && strlen( $one[1] ) <= 3 && '0' !== $one[1][0] && 3 === strlen( $one[2] );
			return $looks_like_thousands
				? self::amount_read( '', 'unclear' )
				: self::amount_read( $minus . self::whole( $one[1] ) . '.' . $one[2], '' );
		}
		foreach ( array( '/^(\d{1,3}(?:\.\d{3})+),(\d+)$/', '/^(\d{1,3}(?:,\d{3})+)\.(\d+)$/' ) as $grouped ) {
			if ( 1 === preg_match( $grouped, $body, $two ) ) {
				return self::amount_read( $minus . self::whole( str_replace( array( '.', ',' ), '', $two[1] ) ) . '.' . $two[2], '' );
			}
		}

		return self::amount_read( '', 'unreadable' );
	}

	public static function same_amount( $a, $b ) {
		$first = self::plain_amount( $a );
		if ( '' === $first ) {
			return false;
		}

		return self::plain_amount( $b ) === $first;
	}

	public static function two_decimals( $amount ) {
		$plain = self::plain_amount( $amount );
		if ( '' === $plain ) {
			return (string) $amount;
		}
		$point = strpos( $plain, '.' );
		if ( false === $point ) {
			return $plain . '.00';
		}
		$decimals = strlen( $plain ) - $point - 1;

		return $decimals >= 2 ? $plain : $plain . '0';
	}

	public static function normalize_price_woo( $price ) {
		if ( ! isset( $price ) ) {
			return '';
		}
		$text = self::without_gaps( wc_clean( wp_unslash( (string) $price ) ) );
		if ( '' === $text ) {
			return '';
		}
		$text = self::comma_as_point( $text );
		if ( ! function_exists( 'wc_format_decimal' ) ) {
			return $text;
		}
		$decimal = wc_format_decimal( $text );

		return null === $decimal || false === $decimal ? '' : (string) $decimal;
	}

	public static function normalize_date( $date ) {
		return self::one_final_dot( trim( sanitize_text_field( wp_unslash( (string) $date ) ) ) );
	}

	public static function is_real_date( $date ) {
		$text = (string) preg_replace( '/^[ \t\n\x0B\f\r]+|[ \t\n\x0B\f\r]+$/', '', (string) $date );
		if ( '' === $text ) {
			return true;
		}
		if ( 1 !== preg_match( '/^(\d{1,2})\.[ \t\n\x0B\f\r]*(\d{1,2})\.[ \t\n\x0B\f\r]*(\d{4})$/', rtrim( $text, '.' ), $part ) ) {
			return false;
		}

		return checkdate( (int) $part[2], (int) $part[1], (int) $part[3] );
	}

	public static function normalize_date_display( $date ) {
		return self::one_final_dot( trim( (string) $date ) );
	}

	public static function customer_date( $date ) {
		$text = trim( (string) $date );
		if ( 1 !== preg_match( '/^(\d{1,2})\.\s?(\d{1,2})\.\s?(\d{4})\.?$/', $text, $part ) ) {
			return $text;
		}

		return sprintf( '%d.%d.%s.', (int) $part[1], (int) $part[2], $part[3] );
	}

	public static function normalize_vrsta( $value ) {
		return in_array( self::word( $value ), array( 'usluga', 'usluge', 'service', 'services' ), true ) ? 'usluga' : 'proizvod';
	}

	public static function normalize_dostupnost( $value ) {
		return in_array( self::word( $value ), array( 'nedostupno', 'nedostupan', 'ne', 'no', 'out', 'outofstock', '0', 'false' ), true ) ? 'nedostupno' : 'dostupno';
	}

	public static function dostupnost_from_outlet_map( $product_id, $map ) {
		$digits = preg_replace( '/\D/', '', (string) $product_id );
		$listed = is_string( $digits ) && '' !== $digits && is_array( $map ) && isset( $map[ $digits ] );

		return $listed ? self::normalize_dostupnost( $map[ $digits ] ) : 'nedostupno';
	}

	public static function plain_text( $value ) {
		if ( is_array( $value ) || is_object( $value ) ) {
			return '';
		}
		$text   = wp_check_invalid_utf8( (string) $value );
		$keeper = '';
		if ( false !== strpos( $text, '<' ) ) {
			$keeper = self::unused_mark( $text );
			$text   = wp_strip_all_tags( self::park_lone_brackets( $text, $keeper ), false );
		}
		$text = trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', $text ) );

		$dropped = false;
		while ( 1 === preg_match( '/%[a-f0-9]{2}/i', $text, $octet ) ) {
			$text    = str_replace( $octet[0], '', $text );
			$dropped = true;
		}
		if ( $dropped ) {
			$text = trim( (string) preg_replace( '/ +/', ' ', $text ) );
		}

		return '' === $keeper ? $text : str_replace( $keeper, '<', $text );
	}

	public static function legacy_text( $text ) {
		$text  = (string) $text;
		$start = strpos( $text, '&lt;' );
		if ( false === $start ) {
			return $text;
		}

		return substr( $text, 0, $start ) . wp_specialchars_decode( substr( $text, $start ), ENT_QUOTES );
	}

	private static function amount_chars( $text ) {
		$kept = preg_replace( '/[^\d,.\-]/u', '', $text );

		return is_string( $kept ) ? $kept : '';
	}

	private static function without_gaps( $text ) {
		return str_replace( array( ' ', "\u{00A0}" ), '', $text );
	}

	private static function comma_as_point( $text ) {
		return false !== strpos( $text, ',' ) && false === strpos( $text, '.' ) ? strtr( $text, ',', '.' ) : $text;
	}

	private static function amount_read( $value, $error ) {
		return array(
			'value' => $value,
			'error' => $error,
		);
	}

	private static function whole( $digits ) {
		$left = ltrim( (string) $digits, '0' );

		return '' === $left ? '0' : $left;
	}

	private static function plain_amount( $amount ) {
		if ( 1 !== preg_match( '/^(-?)(\d*)(?:\.(\d*))?$/', trim( (string) $amount ), $part ) ) {
			return '';
		}
		$decimals = isset( $part[3] ) ? rtrim( $part[3], '0' ) : '';
		if ( '' === $part[2] && ! isset( $part[3][0] ) ) {
			return '';
		}
		$units = self::whole( $part[2] );
		$sign  = '0' === $units && '' === $decimals ? '' : $part[1];

		return $sign . $units . ( '' === $decimals ? '' : '.' . $decimals );
	}

	private static function one_final_dot( $text ) {
		return '' === $text ? '' : rtrim( $text, '.' ) . '.';
	}

	private static function word( $value ) {
		return str_replace( array( ' ', '_', '-' ), '', strtolower( sanitize_text_field( wp_unslash( (string) $value ) ) ) );
	}

	private static function unused_mark( $text ) {
		$mark = "\u{E000}";
		while ( false !== strpos( $text, $mark ) ) {
			$mark .= "\u{E001}";
		}

		return $mark;
	}

	private static function park_lone_brackets( $text, $mark ) {
		$out = '';
		$len = strlen( $text );
		for ( $i = 0; $i < $len; $i++ ) {
			$char = $text[ $i ];
			if ( '<' === $char ) {
				$next = strcspn( $text, '<>', $i + 1 );
				$char = ( $i + 1 + $next < $len && '>' === $text[ $i + 1 + $next ] ) ? '<' : $mark;
			}
			$out .= $char;
		}

		return $out;
	}
}
