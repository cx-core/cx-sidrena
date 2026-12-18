<?php

defined( 'ABSPATH' ) || exit;

final class CX_Sidrena_Robots {

	const PRIORITY = 100000;

	public static function register() {
		add_filter( 'robots_txt', array( __CLASS__, 'filter' ), self::PRIORITY );
	}

	public static function filter( $output, $public = null ) {
		if ( ! is_string( $output ) ) {
			return $output;
		}
		$ours = array();
		foreach ( self::paths() as $path ) {
			$ours[] = 'Allow: ' . $path;
		}
		if ( '' === $output ) {
			return "User-agent: *\n" . implode( "\n", $ours ) . "\n";
		}
		$lines = self::split( $output );
		$count = count( $lines );
		$first = null;
		foreach ( $lines as $i => $line ) {
			if ( 'User-agent: *' === $line[0] ) {
				$first = $i;
				break;
			}
		}
		if ( null === $first ) {
			return ( "\n" === substr( $output, -1 ) ? $output : $output . "\n" ) . "\nUser-agent: *\n" . implode( "\n", $ours ) . "\n";
		}
		$last = $first;
		for ( $i = $first + 1; $i < $count; $i++ ) {
			if ( self::is_agent( $lines[ $i ][0] ) ) {
				$last = $i;
			} elseif ( '' !== trim( $lines[ $i ][0] ) && '#' !== substr( ltrim( $lines[ $i ][0] ), 0, 1 ) ) {
				break;
			}
		}
		$have = array();
		for ( $i = $last + 1; $i < $count && ! self::is_agent( $lines[ $i ][0] ); $i++ ) {
			$have[] = $lines[ $i ][0];
		}
		$missing = array_values( array_diff( $ours, $have ) );
		if ( ! $missing ) {
			return $output;
		}
		$end = $lines[ $last ][1];
		$add = '' === $end ? "\n" . implode( "\n", $missing ) : implode( $end, $missing ) . $end;
		$at  = 0;
		for ( $i = 0; $i <= $last; $i++ ) {
			$at += strlen( $lines[ $i ][0] ) + strlen( $lines[ $i ][1] );
		}
		return substr( $output, 0, $at ) . $add . substr( $output, $at );
	}

	public static function physical_file() {
		$file = rtrim( function_exists( 'get_home_path' ) ? get_home_path() : ABSPATH, '/' ) . '/robots.txt';
		if ( ! file_exists( $file ) ) {
			return null;
		}
		$paths = self::paths();
		$text  = is_file( $file ) && is_readable( $file ) ? file_get_contents( $file ) : false;
		if ( ! is_string( $text ) ) {
			return array( 'file' => $file, 'readable' => false, 'allowed' => array_fill_keys( $paths, false ) );
		}
		$rules   = self::rules( $text );
		$allowed = array();
		foreach ( $paths as $path ) {
			$allowed[ $path ] = self::allows( $rules, $path );
		}
		return array( 'file' => $file, 'readable' => true, 'allowed' => $allowed );
	}

	private static function rules( $text ) {
		$groups     = array();
		$after_rule = true;
		foreach ( preg_split( '/\r\n|\r|\n/', preg_replace( '/^(\xEF\xBB\xBF)+/', '', $text ) ) as $line ) {
			$hash  = strpos( $line, '#' );
			$line  = trim( false === $hash ? $line : substr( $line, 0, $hash ) );
			$colon = strpos( $line, ':' );
			if ( false === $colon ) {
				continue;
			}
			$key   = strtolower( trim( substr( $line, 0, $colon ) ) );
			$value = trim( substr( $line, $colon + 1 ) );
			if ( 'user-agent' === $key ) {
				if ( $after_rule ) {
					$groups[]   = array( 'agents' => array(), 'rules' => array() );
					$after_rule = false;
				}
				$groups[ count( $groups ) - 1 ]['agents'][] = strtolower( $value );
			} elseif ( ( 'allow' === $key || 'disallow' === $key ) && $groups ) {
				$groups[ count( $groups ) - 1 ]['rules'][] = array( 'allow' === $key, $value );
				$after_rule = true;
			}
		}
		$rules = array();
		foreach ( $groups as $group ) {
			if ( in_array( '*', $group['agents'], true ) ) {
				$rules = array_merge( $rules, $group['rules'] );
			}
		}
		return $rules;
	}

	private static function allows( $rules, $path ) {
		$best = null;
		foreach ( $rules as $rule ) {
			if ( '' === $rule[1] ) {
				continue;
			}
			$anchor  = '$' === substr( $rule[1], -1 );
			$pattern = str_replace( '\\*', '.*', preg_quote( $anchor ? substr( $rule[1], 0, -1 ) : $rule[1], '#' ) );
			if ( 1 === preg_match( '#^' . $pattern . ( $anchor ? '$#' : '#' ), $path ) ) {
				$length = strlen( $rule[1] );
				if ( null === $best || $length > $best[0] || ( $length === $best[0] && $rule[0] ) ) {
					$best = array( $length, $rule[0] );
				}
			}
		}
		return null === $best || $best[1];
	}

	private static function paths() {
		$home = rtrim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
		return array(
			$home . '/' . CX_Sidrena_Export::CJENIK_SLUG . '/',
			$home . '/' . CX_Sidrena_Export::ARCHIVE_SLUG . '/',
			$home . '/' . CX_Sidrena_Export::PUBLIC_STEM,
		);
	}

	private static function split( $text ) {
		$parts = preg_split( '/(\r\n|\n)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$lines = array();
		for ( $i = 0, $n = count( $parts ); $i < $n; $i += 2 ) {
			$end = isset( $parts[ $i + 1 ] ) ? $parts[ $i + 1 ] : '';
			if ( '' !== $parts[ $i ] || '' !== $end ) {
				$lines[] = array( $parts[ $i ], $end );
			}
		}
		return $lines;
	}

	private static function is_agent( $line ) {
		return 1 === preg_match( '/^\s*user-agent\s*:/i', $line );
	}
}
