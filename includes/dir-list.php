<?php

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'cx_sidrena_dir_list' ) ) {
	function cx_sidrena_dir_list( $dir, $patterns, $only_dirs = false ) {
		$dir = (string) $dir;
		$names = '' !== $dir && is_dir( $dir ) ? @scandir( $dir ) : false;
		if ( ! is_array( $names ) ) {
			return array();
		}
		$prefix = '/' === substr( $dir, -1 ) ? $dir : $dir . '/';
		$flags  = defined( 'FNM_PERIOD' ) ? FNM_PERIOD : 0;
		$out    = array();
		foreach ( (array) $patterns as $pattern ) {
			$hits = array();
			foreach ( $names as $name ) {
				if ( '.' === $name || '..' === $name || ! fnmatch( (string) $pattern, $name, $flags ) ) {
					continue;
				}
				if ( $only_dirs && ! is_dir( $prefix . $name ) ) {
					continue;
				}
				$hits[] = $prefix . $name;
			}
			sort( $hits, SORT_STRING );
			$out = array_merge( $out, $hits );
		}

		return $out;
	}
}

if ( ! function_exists( 'cx_sidrena_dir_list_sub' ) ) {
	function cx_sidrena_dir_list_sub( $dir, $pattern ) {
		$out = array();
		foreach ( cx_sidrena_dir_list( $dir, array( '*' ), true ) as $sub ) {
			$out = array_merge( $out, cx_sidrena_dir_list( $sub, array( $pattern ) ) );
		}
		sort( $out, SORT_STRING );

		return $out;
	}
}
