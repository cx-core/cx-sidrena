<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Money {

	public static function normalize_price_catalog( $price ) {
		if ( null === $price ) {
			return '';
		}

		$price = sanitize_text_field( wp_unslash( (string) $price ) );
		$price = str_replace( array( ' ', "\xc2\xa0" ), '', $price );
		$price = preg_replace( '/[^\d,.\-]/u', '', $price );

		if ( ! is_string( $price ) || '' === $price || '-' === $price || '.' === $price || ',' === $price ) {
			return '';
		}

		if ( preg_match( '/^-?\d{1,3}(\.\d{3})+,\d+$/', $price ) ) {
			$price = str_replace( '.', '', $price );
			$price = str_replace( ',', '.', $price );
		} elseif ( false !== strpos( $price, ',' ) && false === strpos( $price, '.' ) ) {
			$price = str_replace( ',', '.', $price );
		}

		if ( ! is_numeric( $price ) ) {
			return '';
		}

		return (string) $price;
	}

	public static function read_amount( $raw ) {
		$raw = (string) $raw;
		if ( preg_match( '/\d\s*[eE]\s*[+\-]?\s*\d/u', $raw ) ) {
			return array( 'value' => '', 'error' => 'unreadable' );
		}

		$s = preg_replace( '/[^\d,.\-]/u', '', $raw );
		$s = is_string( $s ) ? $s : '';
		if ( ! preg_match( '/\d/', $s ) ) {
			return array( 'value' => '', 'error' => '' );
		}

		$sign = '';
		if ( '-' === substr( $s, 0, 1 ) ) {
			$sign = '-';
			$s    = substr( $s, 1 );
		}

		if ( preg_match( '/^\d+$/', $s ) ) {
			return array( 'value' => $sign . self::int_part( $s ), 'error' => '' );
		}

		if ( preg_match( '/^(\d*)[.,](\d+)$/', $s, $m ) ) {
			$thousands = 3 === strlen( $m[2] ) && '' !== $m[1] && strlen( $m[1] ) <= 3 && '0' !== $m[1][0];
			if ( $thousands ) {
				return array( 'value' => '', 'error' => 'unclear' );
			}

			return array( 'value' => $sign . self::int_part( $m[1] ) . '.' . $m[2], 'error' => '' );
		}

		if ( preg_match( '/^(\d{1,3}(?:\.\d{3})+),(\d+)$/', $s, $m ) || preg_match( '/^(\d{1,3}(?:,\d{3})+)\.(\d+)$/', $s, $m ) ) {
			return array( 'value' => $sign . self::int_part( str_replace( array( '.', ',' ), '', $m[1] ) ) . '.' . $m[2], 'error' => '' );
		}

		return array( 'value' => '', 'error' => 'unreadable' );
	}

	private static function int_part( $digits ) {
		$t = ltrim( (string) $digits, '0' );

		return '' === $t ? '0' : $t;
	}

	public static function same_amount( $a, $b ) {
		$ca = self::canonical( $a );

		return '' !== $ca && self::canonical( $b ) === $ca;
	}

	public static function two_decimals( $amount ) {
		$c = self::canonical( $amount );
		if ( '' === $c ) {
			return (string) $amount;
		}

		$parts = explode( '.', $c );
		$frac  = isset( $parts[1] ) ? $parts[1] : '';
		if ( strlen( $frac ) > 2 ) {
			return $c;
		}

		return $parts[0] . '.' . str_pad( $frac, 2, '0' );
	}

	private static function canonical( $amount ) {
		if ( ! preg_match( '/^(-?)(\d*)(?:\.(\d*))?$/', trim( (string) $amount ), $m ) || ( '' === $m[2] && ( ! isset( $m[3] ) || '' === $m[3] ) ) ) {
			return '';
		}

		$frac = isset( $m[3] ) ? rtrim( $m[3], '0' ) : '';
		$int  = self::int_part( $m[2] );
		$sign = ( '0' === $int && '' === $frac ) ? '' : $m[1];

		return $sign . $int . ( '' !== $frac ? '.' . $frac : '' );
	}

	public static function normalize_price_woo( $price ) {
		if ( null === $price ) {
			return '';
		}

		$price = wc_clean( wp_unslash( (string) $price ) );
		$price = str_replace( array( ' ', "\xc2\xa0" ), '', $price );

		if ( '' === $price ) {
			return '';
		}

		if ( false !== strpos( $price, ',' ) && false === strpos( $price, '.' ) ) {
			$price = str_replace( ',', '.', $price );
		}

		if ( function_exists( 'wc_format_decimal' ) ) {
			$formatted = wc_format_decimal( $price );
			return ( false === $formatted || null === $formatted ) ? '' : (string) $formatted;
		}

		return $price;
	}

	public static function normalize_date( $date ) {
		$date = sanitize_text_field( wp_unslash( (string) $date ) );
		$date = trim( $date );
		if ( '' === $date ) {
			return '';
		}

		return rtrim( $date, '.' ) . '.';
	}

	public static function is_real_date( $date ) {
		$date = (string) preg_replace( '/^[ \t\n\x0B\f\r]+|[ \t\n\x0B\f\r]+$/', '', (string) $date );
		if ( '' === $date ) {
			return true;
		}
		if ( ! preg_match( '/^(\d{1,2})\.[ \t\n\x0B\f\r]*(\d{1,2})\.[ \t\n\x0B\f\r]*(\d{4})$/', rtrim( $date, '.' ), $m ) ) {
			return false;
		}

		return checkdate( (int) $m[2], (int) $m[1], (int) $m[3] );
	}

	public static function normalize_date_display( $date ) {
		$date = trim( (string) $date );
		if ( '' === $date ) {
			return '';
		}

		return rtrim( $date, '.' ) . '.';
	}

	public static function customer_date( $date ) {
		$date = trim( (string) $date );
		if ( preg_match( '/^(\d{1,2})\.\s?(\d{1,2})\.\s?(\d{4})\.?$/', $date, $m ) ) {
			return (int) $m[1] . '.' . (int) $m[2] . '.' . $m[3] . '.';
		}

		return $date;
	}

	public static function normalize_vrsta( $value ) {
		$value = strtolower( sanitize_text_field( wp_unslash( (string) $value ) ) );
		$value = str_replace( array( ' ', '_', '-' ), '', $value );

		if ( in_array( $value, array( 'usluga', 'service', 'services', 'usluge' ), true ) ) {
			return 'usluga';
		}

		return 'proizvod';
	}

	public static function normalize_dostupnost( $value ) {
		$value = strtolower( sanitize_text_field( wp_unslash( (string) $value ) ) );
		$value = str_replace( array( ' ', '_', '-' ), '', $value );

		if ( in_array( $value, array( 'nedostupno', 'nedostupan', 'outofstock', 'out', 'no', 'ne', '0', 'false' ), true ) ) {
			return 'nedostupno';
		}

		return 'dostupno';
	}

	public static function dostupnost_from_outlet_map( $product_id, $map ) {
		$id = preg_replace( '/\D/', '', (string) $product_id );
		if ( ! is_string( $id ) || '' === $id || ! is_array( $map ) || ! isset( $map[ $id ] ) ) {
			return 'nedostupno';
		}

		return self::normalize_dostupnost( $map[ $id ] );
	}

	public static function plain_text( $value ) {
		if ( is_array( $value ) || is_object( $value ) ) {
			return '';
		}

		$text = wp_check_invalid_utf8( (string) $value );
		$mark = '';
		if ( false !== strpos( $text, '<' ) ) {
			$mark = "\u{E000}";
			while ( false !== strpos( $text, $mark ) ) {
				$mark .= "\u{E001}";
			}
			$text = (string) preg_replace_callback(
				'%<[^>]*?((?=<)|>|$)%',
				static function ( $m ) use ( $mark ) {
					return false === strpos( $m[0], '>' ) ? $mark . substr( $m[0], 1 ) : $m[0];
				},
				$text
			);
			$text = wp_strip_all_tags( $text, false );
		}

		$text = (string) preg_replace( '/[\r\n\t ]+/', ' ', $text );
		$text = trim( $text );

		$found = false;
		while ( preg_match( '/%[a-f0-9]{2}/i', $text, $match ) ) {
			$text  = str_replace( $match[0], '', $text );
			$found = true;
		}
		if ( $found ) {
			$text = trim( (string) preg_replace( '/ +/', ' ', $text ) );
		}

		return '' !== $mark ? str_replace( $mark, '<', $text ) : $text;
	}

	public static function legacy_text( $text ) {
		$text = (string) $text;
		$at   = strpos( $text, '&lt;' );
		if ( false === $at ) {
			return $text;
		}

		return substr( $text, 0, $at ) . wp_specialchars_decode( substr( $text, $at ), ENT_QUOTES );
	}
}
