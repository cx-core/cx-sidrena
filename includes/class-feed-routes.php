<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Feed_Routes {

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function register_rewrite() {
		add_rewrite_rule( '^' . CX_Sidrena_Export::PUBLIC_STEM . '\\.(xml|csv)$', 'index.php?sidrena_cijena_xml=1&sidrena_cijena_ext=$matches[1]', 'top' );
		add_rewrite_rule(
			'^' . CX_Sidrena_Export::PUBLIC_STEM . '-usluge(?:-([A-Za-z0-9-]+))?\\.(xml|csv)$',
			'index.php?sidrena_cijena_xml=1&sidrena_cijena_vrsta=usluga&sidrena_cijena_oznaka=$matches[1]&sidrena_cijena_ext=$matches[2]',
			'top'
		);
		add_rewrite_rule(
			'^' . CX_Sidrena_Export::PUBLIC_STEM . '-([A-Za-z0-9-]+)\\.(xml|csv)$',
			'index.php?sidrena_cijena_xml=1&sidrena_cijena_oznaka=$matches[1]&sidrena_cijena_ext=$matches[2]',
			'top'
		);
		add_rewrite_rule( '^' . CX_Sidrena_Export::ARCHIVE_SLUG . '/?$', 'index.php?sidrena_cijena_arhiva=1', 'top' );
		add_rewrite_rule(
			'^' . CX_Sidrena_Export::ARCHIVE_SLUG . '/(.+\\.(xml|csv))$',
			'index.php?sidrena_cijena_arhiva_name=$matches[1]&sidrena_cijena_ext=$matches[2]',
			'top'
		);

		add_rewrite_rule(
			'^' . CX_Sidrena_Export::CJENIK_SLUG . '/([A-Za-z0-9-]+)/?$',
			'index.php?sidrena_cijena_cjenik=1&sidrena_cijena_oznaka=$matches[1]',
			'top'
		);
		add_rewrite_rule( '^' . CX_Sidrena_Export::CJENIK_SLUG . '/?$', 'index.php?sidrena_cijena_cjenik=1', 'top' );
	}

	public static function rewrite_fingerprint() {
		$mode = CX_Sidrena_Plugin::woocommerce_active() ? 'woo' : 'solo';
		$page = CX_Sidrena_Settings::instance()->is_public_cjenik_enabled() ? 'page' : 'nopage';
		return CX_Sidrena_Export::REWRITE_VERSION . '-' . $mode . '-' . $page;
	}

	public function maybe_flush_rewrites() {
		if ( (string) get_option( CX_Sidrena_Export::REWRITE_OPTION, '' ) === self::rewrite_fingerprint() ) {
			return;
		}

		if ( wp_doing_ajax() || $this->is_api_request() ) {
			return;
		}

		$this->register_rewrite();
		flush_rewrite_rules( false );
		update_option( CX_Sidrena_Export::REWRITE_OPTION, self::rewrite_fingerprint(), false );
	}

	public function register_query_var( $vars ) {
		$vars[] = 'sidrena_cijena_xml';
		$vars[] = 'sidrena_cijena_oznaka';
		$vars[] = 'sidrena_cijena_vrsta';
		$vars[] = 'sidrena_cijena_ext';
		$vars[] = 'sidrena_cijena_arhiva';
		$vars[] = 'sidrena_cijena_arhiva_file';
		$vars[] = 'sidrena_cijena_arhiva_name';
		$vars[] = 'sidrena_cijena_cjenik';
		return $vars;
	}

	public function maybe_ensure_public_xml_on_init() {
		if ( $this->is_api_request() ) {
			return;
		}

		$this->schedule_rebuild_if_old_layout();

		if ( is_admin() ) {
			return;
		}

		if ( ! $this->is_public_xml_request() ) {
			return;
		}

		$this->schedule_public_rebuild_if_missing();
	}

	public function schedule_public_rebuild_if_missing() {
		$ext = $this->requested_live_ext();
		if ( $ext !== CX_Sidrena_Feed_Files::instance()->export_format() ) {
			return;
		}

		$oznaka = '';
		if ( CX_Sidrena_Settings::instance()->is_multi_poslovnica() ) {
			$oznaka = $this->served_oznaka( $this->requested_oznaka() );
		}

		if ( file_exists( CX_Sidrena_Feed_Files::instance()->get_public_path( $ext, $oznaka, $this->requested_vrsta() ) ) ) {
			return;
		}

		if ( '' !== $oznaka && $this->outlet_has_nothing( $oznaka ) ) {
			return;
		}

		if ( $this->has_no_services( $oznaka, $this->requested_vrsta() ) ) {
			return;
		}

		$this->schedule_public_rebuild();
	}

	public function schedule_rebuild_if_old_layout() {
		$meta = CX_Sidrena_Export::instance()->get_public_meta();
		if ( empty( $meta['generated'] ) ) {
			return;
		}

		if ( isset( $meta['layout'] ) && CX_Sidrena_Export::FEED_LAYOUT === $meta['layout'] ) {
			return;
		}

		$this->schedule_public_rebuild();
	}

	public function schedule_public_rebuild() {
		if ( CX_Sidrena_Settings::instance()->is_b2b_only() ) {
			return;
		}

		if ( CX_Sidrena_Export::instance()->awaiting_bazna() || CX_Sidrena_Export::instance()->waiting_for_legal_id() ) {
			return;
		}

		if ( get_transient( CX_Sidrena_Export::REBUILD_COOLDOWN ) || CX_Sidrena_Export::instance()->rebuild_running() ) {
			return;
		}

		CX_Sidrena_Export::instance()->queue_public_xml();
		set_transient( CX_Sidrena_Export::REBUILD_COOLDOWN, 1, 15 * MINUTE_IN_SECONDS );
	}

	public function is_api_request() {
		if ( wp_doing_ajax() || wp_doing_cron() ) {
			return true;
		}

		if ( function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request() ) {
			return true;
		}

		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return true;
		}

		if ( function_exists( 'wp_is_json_request' ) && wp_is_json_request() ) {
			return true;
		}

		if ( isset( $_GET['rest_route'] ) ) {
			return true;
		}

		$uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		return is_string( $uri ) && false !== strpos( $uri, '/wp-json/' );
	}

	public function maybe_serve_public_xml() {
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}

		if ( $this->is_cjenik_request() ) {
			if ( CX_Sidrena_Settings::instance()->is_b2b_only() ) {
				$this->serve_b2b_not_published();
			}
			$this->serve_cjenik_page();
			return;
		}

		$archive = $this->get_requested_archive_file();
		if ( null !== $archive ) {
			$this->serve_archive_file( $archive['name'] );
			return;
		}

		if ( $this->is_archive_request() ) {
			$this->serve_archive_page();
			return;
		}

		if ( ! $this->is_public_xml_request() ) {
			return;
		}

		if ( CX_Sidrena_Settings::instance()->is_b2b_only() ) {
			$this->serve_b2b_not_published();
		}

		$ext    = $this->requested_live_ext();
		$oznaka = $this->served_oznaka( $this->requested_oznaka() );
		$vrsta  = $this->requested_vrsta();
		$multi  = CX_Sidrena_Settings::instance()->is_multi_poslovnica();

		if ( $multi ) {
			$this->redirect_old_format( $ext, $oznaka, $vrsta );
			if ( '' === $oznaka ) {
				$path = CX_Sidrena_Feed_Files::instance()->get_public_path( $ext, '', $vrsta );
				if ( ! file_exists( $path ) ) {
					$this->serve_no_services( '', $vrsta );
					$this->serve_missing_public_feed( $ext );
				}
				$this->serve_live_file( $path, '', $vrsta, $ext );
				return;
			}
			$this->serve_outlet_feed( $oznaka, $ext, $vrsta );
			return;
		}

		if ( '' !== $oznaka ) {
			status_header( 404 );
			CX_Sidrena_Page_Cache::no_cache();
			header( 'Content-Type: text/plain; charset=utf-8' );
			echo esc_html__( 'The outlet price list is not enabled.', 'cx-sidrena' );
			exit;
		}

		$this->redirect_old_format( $ext, '', $vrsta );

		$path = CX_Sidrena_Feed_Files::instance()->get_public_path( $ext, '', $vrsta );

		if ( ! file_exists( $path ) ) {
			$this->serve_no_services( '', $vrsta );
			$this->serve_missing_public_feed( $ext );
		}

		$this->serve_live_file( $path, '', $vrsta, $ext );
	}

	public function served_oznaka( $oznaka ) {
		if ( '' !== $oznaka && CX_Sidrena_Settings::instance()->is_isti_cjenik() && is_array( CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $oznaka ) ) ) {
			return '';
		}

		return $oznaka;
	}

	public function scope_meta( $oznaka ) {
		if ( '' !== $oznaka ) {
			return CX_Sidrena_Archive::instance()->get_outlet_meta( $oznaka );
		}
		$meta = CX_Sidrena_Export::instance()->get_public_meta();

		return isset( $meta['webshop'] ) && is_array( $meta['webshop'] ) ? $meta['webshop'] : $meta;
	}

	public function current_file_name( $oznaka, $vrsta, $ext, $sha = '' ) {
		$meta = $this->scope_meta( $oznaka );
		$name = 'usluga' === $vrsta
			? ( isset( $meta['vrste']['usluga']['filename'] ) ? (string) $meta['vrste']['usluga']['filename'] : '' )
			: ( isset( $meta['vrste'] ) && isset( $meta['filename'] ) ? (string) $meta['filename'] : '' );
		$arch = CX_Sidrena_Archive::instance();
		$name = $arch->sanitize_archive_name( $name );
		if ( '' === $name || strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) ) !== $ext ) {
			return '';
		}

		$file = trailingslashit( $arch->get_archive_dir() ) . $name;
		if ( '' !== $sha ) {
			return is_file( $file ) && hash_file( 'sha256', $file ) === $sha ? $name : '';
		}
		$live = CX_Sidrena_Feed_Files::instance()->get_public_path( $ext, $oznaka, $vrsta );
		if ( ! is_file( $file ) || ! is_file( $live ) || filesize( $file ) !== filesize( $live ) || hash_file( 'sha256', $file ) !== hash_file( 'sha256', $live ) ) {
			return '';
		}

		return $name;
	}

	public function serve_live_file( $path, $oznaka, $vrsta, $ext, $outlet = null ) {
		if ( CX_Sidrena_Feed_Files::instance()->export_format() !== $ext ) {
			$this->redirect_to_file( $oznaka, $vrsta, $ext );
		}

		$body = @file_get_contents( $path );
		if ( false === $body ) {
			$this->serve_missing_public_feed( $ext );
		}

		$name = $this->live_download_name( $oznaka, $vrsta, $ext, hash( 'sha256', $body ), $outlet );
		CX_Sidrena_Feed_Files::instance()->send_live_body( $body, $name, $ext );
	}

	public function live_download_name( $oznaka, $vrsta, $ext, $sha, $outlet = null ) {
		$name = $this->current_file_name( $oznaka, $vrsta, $ext, $sha );
		if ( '' !== $name ) {
			return $name;
		}

		$arch = CX_Sidrena_Archive::instance();
		if ( 'usluga' === $vrsta ) {
			$meta = $this->scope_meta( $oznaka );
			$name = isset( $meta['vrste']['usluga']['filename'] ) ? $arch->sanitize_archive_name( (string) $meta['vrste']['usluga']['filename'] ) : '';
		} elseif ( is_array( $outlet ) ) {
			$name = $this->outlet_download_name( $outlet, $ext );
		} else {
			$name = $arch->published_filename( $ext );
		}

		$file = '' !== $name ? trailingslashit( $arch->get_archive_dir() ) . $name : '';
		if ( '' === $name || file_exists( $file ) ) {
			$name = CX_Sidrena_Export::PUBLIC_STEM . ( 'usluga' === $vrsta ? '-usluge' : '' ) . ( '' !== $oznaka ? '-' . $oznaka : '' ) . '.' . $ext;
		}

		return $name;
	}

	public function redirect_to_file( $oznaka, $vrsta, $ext ) {
		$name = $this->current_file_name( $oznaka, $vrsta, $ext );
		if ( '' === $name ) {
			return;
		}

		$arch = CX_Sidrena_Archive::instance();
		$to   = $arch->archive_name_allows_pretty_path( $name ) && '' !== (string) get_option( 'permalink_structure' )
			? home_url( '/' . CX_Sidrena_Export::ARCHIVE_SLUG . '/' . rawurlencode( $name ) )
			: home_url( '/' ) . '?sidrena_cijena_arhiva_name=' . rawurlencode( $name );
		nocache_headers();
		wp_safe_redirect( $to, 302, 'CX Sidrena' );
		exit;
	}

	public function redirect_old_format( $ext, $oznaka, $vrsta = 'proizvod' ) {
		$ff      = CX_Sidrena_Feed_Files::instance();
		$current = $ff->export_format();
		$other   = 'csv' === $current ? 'xml' : 'csv';
		if ( $ext !== $current ) {
			if ( file_exists( $ff->get_public_path( $current, $oznaka, $vrsta ) ) ) {
				$this->redirect_to_file( $oznaka, $vrsta, $current );
				wp_safe_redirect( $ff->get_public_url( $current, $oznaka, $vrsta ), 302, 'CX Sidrena' );
				exit;
			}
			return;
		}

		if ( ! file_exists( $ff->get_public_path( $current, $oznaka, $vrsta ) ) && file_exists( $ff->get_public_path( $other, $oznaka, $vrsta ) ) ) {
			$this->schedule_public_rebuild();
			$this->redirect_to_file( $oznaka, $vrsta, $other );
			wp_safe_redirect( $ff->get_public_url( $other, $oznaka, $vrsta ), 302, 'CX Sidrena' );
			exit;
		}
	}

	public function serve_b2b_not_published() {
		status_header( 404 );
		nocache_headers();
		CX_Sidrena_Page_Cache::no_cache();
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo esc_html__( 'This shop sells only to businesses and publishes no price list.', 'cx-sidrena' );
		exit;
	}

	public function has_no_services( $oznaka, $vrsta ) {
		if ( 'usluga' !== $vrsta ) {
			return false;
		}
		$meta = $this->scope_meta( $oznaka );

		return isset( $meta['vrste'] ) && is_array( $meta['vrste'] ) && ! isset( $meta['vrste']['usluga'] );
	}

	public function serve_no_services( $oznaka, $vrsta ) {
		if ( ! $this->has_no_services( $oznaka, $vrsta ) ) {
			return;
		}

		status_header( 404 );
		nocache_headers();
		CX_Sidrena_Page_Cache::no_cache();
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo esc_html__( 'There are no services in this price list.', 'cx-sidrena' );
		exit;
	}

	public function serve_missing_public_feed( $ext ) {
		CX_Sidrena_Page_Cache::no_cache();
		if ( CX_Sidrena_Export::instance()->awaiting_bazna() || CX_Sidrena_Export::instance()->waiting_for_legal_id() ) {
			status_header( 404 );
			nocache_headers();
			header( 'Content-Type: text/plain; charset=utf-8' );
			echo esc_html( CX_Sidrena_Export::not_published_message() );
			exit;
		}

		if ( $ext === CX_Sidrena_Feed_Files::instance()->export_format() ) {
			$this->schedule_public_rebuild();
		}

		status_header( 503 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Retry-After: 120' );
		echo esc_html__( 'The public price list has not been generated yet.', 'cx-sidrena' );
		exit;
	}

	public function is_public_xml_request() {
		if ( isset( $_GET['sidrena_cijena_xml'] ) ) {
			return true;
		}

		if ( function_exists( 'get_query_var' ) && get_query_var( 'sidrena_cijena_xml' ) ) {
			return true;
		}

		$path = $this->get_request_path();

		return (bool) preg_match( '#^/' . preg_quote( CX_Sidrena_Export::PUBLIC_STEM, '#' ) . '(?:-[A-Za-z0-9-]+)?\\.(xml|csv)$#', $path );
	}

	public function requested_live_ext() {
		$from_query = $this->ext_from_request();
		if ( '' !== $from_query ) {
			return $from_query;
		}

		$path = $this->get_request_path();
		if ( preg_match( '#^/' . preg_quote( CX_Sidrena_Export::PUBLIC_STEM, '#' ) . '(?:-[A-Za-z0-9-]+)?\\.(xml|csv)$#', $path, $match ) ) {
			return $match[1];
		}

		return CX_Sidrena_Feed_Files::instance()->export_format();
	}

	public function requested_oznaka() {
		return $this->requested_feed()['oznaka'];
	}

	public function requested_vrsta() {
		return $this->requested_feed()['vrsta'];
	}

	public function requested_feed() {
		$settings = CX_Sidrena_Settings::instance();
		$path     = $this->get_request_path();
		$stem     = preg_quote( CX_Sidrena_Export::PUBLIC_STEM, '#' );
		if ( preg_match( '#^/' . $stem . '-usluge(?:-([A-Za-z0-9-]+))?\\.(xml|csv)$#', $path, $match ) ) {
			$suffix = isset( $match[1] ) ? (string) $match[1] : '';
			$outlet = 'usluge' . ( '' !== $suffix ? '-' . $suffix : '' );
			if ( $settings->is_multi_poslovnica() && is_array( CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $outlet ) ) ) {
				return array( 'oznaka' => $settings->normalize_oznaka( $outlet ), 'vrsta' => 'proizvod' );
			}
			return array( 'oznaka' => $settings->normalize_oznaka( $suffix ), 'vrsta' => 'usluga' );
		}
		if ( preg_match( '#^/' . $stem . '-([A-Za-z0-9-]+)\\.(xml|csv)$#', $path, $match ) ) {
			return array( 'oznaka' => $settings->normalize_oznaka( $match[1] ), 'vrsta' => 'proizvod' );
		}

		$raw   = '';
		$vrsta = '';
		if ( isset( $_GET['sidrena_cijena_oznaka'] ) ) {
			$raw = wp_unslash( $_GET['sidrena_cijena_oznaka'] );
		} elseif ( function_exists( 'get_query_var' ) ) {
			$raw = get_query_var( 'sidrena_cijena_oznaka' );
		}
		if ( isset( $_GET['sidrena_cijena_vrsta'] ) ) {
			$vrsta = sanitize_key( wp_unslash( $_GET['sidrena_cijena_vrsta'] ) );
		} elseif ( function_exists( 'get_query_var' ) ) {
			$vrsta = sanitize_key( (string) get_query_var( 'sidrena_cijena_vrsta' ) );
		}

		return array(
			'oznaka' => $settings->normalize_oznaka( is_string( $raw ) ? $raw : '' ),
			'vrsta'  => 'usluga' === $vrsta ? 'usluga' : 'proizvod',
		);
	}

	public function serve_poslovnice_directory() {
		status_header( 404 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo esc_html__( 'The price list is published per outlet.', 'cx-sidrena' ) . "\n";
		foreach ( CX_Sidrena_Poslovnice::instance()->with_products() as $outlet ) {
			$name = '' !== $outlet['naziv'] ? $outlet['naziv'] : $outlet['oznaka'];
			echo esc_html( $name . ' ' . CX_Sidrena_Feed_Files::instance()->get_public_url( '', $outlet['oznaka'] ) ) . "\n";
		}
		exit;
	}

	public function serve_outlet_feed( $oznaka, $ext, $vrsta = 'proizvod' ) {
		$outlet = CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $oznaka );
		if ( ! is_array( $outlet ) ) {
			status_header( 404 );
			CX_Sidrena_Page_Cache::no_cache();
			header( 'Content-Type: text/plain; charset=utf-8' );
			echo esc_html__( 'The outlet has no published price list.', 'cx-sidrena' );
			exit;
		}

		$path = CX_Sidrena_Feed_Files::instance()->get_public_path( $ext, $oznaka, $vrsta );
		if ( ! file_exists( $path ) ) {
			$this->serve_outlet_nothing( $outlet );
			$this->serve_no_services( $oznaka, $vrsta );
			$this->serve_missing_public_feed( $ext );
		}

		$this->serve_live_file( $path, $oznaka, $vrsta, $ext, $outlet );
	}

	public function outlet_has_nothing( $oznaka ) {
		$places = CX_Sidrena_Poslovnice::instance();
		$outlet = $places->get_by_oznaka( $oznaka );

		return is_array( $outlet ) && ! $places->has_rows( $outlet );
	}

	public function serve_outlet_nothing( $outlet ) {
		if ( CX_Sidrena_Poslovnice::instance()->has_rows( $outlet ) ) {
			return;
		}

		status_header( 404 );
		nocache_headers();
		CX_Sidrena_Page_Cache::no_cache();
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo esc_html__( 'This place of sale has no products in its price list yet.', 'cx-sidrena' );
		exit;
	}

	public function outlet_download_name( $outlet, $ext ) {
		$meta = CX_Sidrena_Archive::instance()->get_outlet_meta( $outlet['oznaka'] );
		if ( ! empty( $meta['filename'] ) && is_string( $meta['filename'] ) ) {
			$name = CX_Sidrena_Archive::instance()->sanitize_archive_name( $meta['filename'] );
			if ( '' !== $name ) {
				return $name;
			}
		}

		$stamp = ! empty( $meta['generated'] ) ? (int) $meta['generated'] : 0;
		return CX_Sidrena_Archive::instance()->legal_filename( $ext, $stamp, 0, $outlet );
	}

	public function ext_from_request() {
		if ( isset( $_GET['sidrena_cijena_ext'] ) ) {
			$raw = sanitize_key( wp_unslash( $_GET['sidrena_cijena_ext'] ) );
			if ( in_array( $raw, array( 'xml', 'csv' ), true ) ) {
				return $raw;
			}
		}

		if ( function_exists( 'get_query_var' ) ) {
			$raw = sanitize_key( (string) get_query_var( 'sidrena_cijena_ext' ) );
			if ( in_array( $raw, array( 'xml', 'csv' ), true ) ) {
				return $raw;
			}
		}

		return '';
	}

	public function is_archive_request() {
		if ( isset( $_GET['sidrena_cijena_arhiva'] ) ) {
			return true;
		}

		if ( function_exists( 'get_query_var' ) && get_query_var( 'sidrena_cijena_arhiva' ) ) {
			return true;
		}

		return '/' . CX_Sidrena_Export::ARCHIVE_SLUG === $this->get_request_path();
	}

	public function is_cjenik_request() {
		if ( isset( $_GET['sidrena_cijena_cjenik'] ) ) {
			return true;
		}

		if ( function_exists( 'get_query_var' ) && get_query_var( 'sidrena_cijena_cjenik' ) ) {
			return true;
		}

		$path = $this->get_request_path();
		$slug = '/' . CX_Sidrena_Export::CJENIK_SLUG;
		if ( $path === $slug ) {
			return true;
		}

		return (bool) preg_match( '#^' . preg_quote( $slug, '#' ) . '/[A-Za-z0-9-]+$#', $path );
	}

	public function get_requested_archive_file() {
		$name = '';
		$path = $this->get_raw_request_path();
		if ( preg_match( '#^/' . preg_quote( CX_Sidrena_Export::ARCHIVE_SLUG, '#' ) . '/(.+\\.(xml|csv))$#', $path, $match ) ) {
			$name = CX_Sidrena_Archive::instance()->sanitize_archive_name( $match[1] );
		}

		if ( '' === $name && isset( $_GET['sidrena_cijena_arhiva_name'] ) ) {
			$name = CX_Sidrena_Archive::instance()->sanitize_archive_name( wp_unslash( $_GET['sidrena_cijena_arhiva_name'] ) );
		} elseif ( '' === $name && function_exists( 'get_query_var' ) ) {
			$name = CX_Sidrena_Archive::instance()->sanitize_archive_name( (string) get_query_var( 'sidrena_cijena_arhiva_name' ) );
		}

		if ( '' === $name ) {
			$date = '';
			if ( isset( $_GET['sidrena_cijena_arhiva_file'] ) ) {
				$date = CX_Sidrena_Archive::instance()->sanitize_archive_date( sanitize_text_field( wp_unslash( $_GET['sidrena_cijena_arhiva_file'] ) ) );
			} elseif ( function_exists( 'get_query_var' ) ) {
				$date = CX_Sidrena_Archive::instance()->sanitize_archive_date( (string) get_query_var( 'sidrena_cijena_arhiva_file' ) );
			}

			$ext = $this->ext_from_request();
			if ( '' !== $date ) {
				$name = CX_Sidrena_Archive::instance()->sanitize_archive_name( CX_Sidrena_Export::PUBLIC_STEM . '_' . $date . '.' . ( '' !== $ext ? $ext : 'xml' ) );
			}
		}

		if ( '' === $name ) {
			return null;
		}

		return array(
			'name' => $name,
		);
	}

	public function get_raw_request_path() {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		if ( ! is_string( $uri ) ) {
			return '/';
		}

		$uri  = str_replace( "\0", '', $uri );
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$path = rawurldecode( $path );
		$path = untrailingslashit( $path );
		$home = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$home = untrailingslashit( $home );

		if ( '' !== $home && 0 === strpos( $path, $home ) ) {
			$path = substr( $path, strlen( $home ) );
		}

		return '' === $path ? '/' : $path;
	}

	public function get_request_path() {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$path = untrailingslashit( $path );
		$home = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$home = untrailingslashit( $home );

		if ( '' !== $home && 0 === strpos( $path, $home ) ) {
			$path = substr( $path, strlen( $home ) );
		}

		return '' === $path ? '/' : $path;
	}

	public function serve_archive_file( $name ) {
		$name = CX_Sidrena_Archive::instance()->sanitize_archive_name( $name );
		$path = '' !== $name ? trailingslashit( CX_Sidrena_Archive::instance()->get_archive_dir() ) . $name : '';
		$ext  = '' !== $name ? strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) ) : 'xml';

		if ( '' === $name || ! file_exists( $path ) || ! CX_Sidrena_Archive::instance()->is_public( $name ) ) {
			status_header( 404 );
			CX_Sidrena_Page_Cache::no_cache();
			header( 'Content-Type: text/plain; charset=utf-8' );
			echo esc_html__( 'Archive price list not found.', 'cx-sidrena' );
			exit;
		}

		CX_Sidrena_Feed_Files::instance()->send_public_file( $path, $name, $ext );
	}

	public function serve_archive_page() {
		$files = CX_Sidrena_Archive::instance()->public_files();
		$shop  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$title = __( 'Sidrena cijena archive', 'cx-sidrena' );

		if ( function_exists( 'nocache_headers' ) ) {
			nocache_headers();
		}
		CX_Sidrena_Page_Cache::no_cache();

		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex, follow' );

		echo '<!DOCTYPE html><html lang="hr"><head><meta charset="utf-8" />';
		echo '<meta name="viewport" content="width=device-width, initial-scale=1" />';
		echo '<title>' . esc_html( $title ) . '</title>';
		wp_register_style(
			'mjdd-sidrena-cijena-archive',
			CX_SIDRENA_URL . 'assets/css/archive.css',
			array(),
			CX_SIDRENA_VERSION
		);
		wp_print_styles( 'mjdd-sidrena-cijena-archive' );
		echo '</head><body><main>';
		echo '<h1>' . esc_html( $title ) . '</h1>';
		echo '<p>' . esc_html( $shop ) . ' - ' . esc_html(
			CX_Sidrena_Settings::instance()->is_multi_poslovnica() && ! CX_Sidrena_Settings::instance()->is_isti_cjenik()
				? __( 'Current price lists, and those a newer one replaced in the last 15 days. A new file is made at each price change and every morning, for each outlet separately.', 'cx-sidrena' )
				: __( 'Current price lists, and those a newer one replaced in the last 15 days. A new file is made at each price change and every morning.', 'cx-sidrena' )
		) . '</p>';

		if ( empty( $files ) && ( CX_Sidrena_Export::instance()->awaiting_bazna() || CX_Sidrena_Export::instance()->waiting_for_legal_id() ) ) {
			echo '<p class="empty">' . esc_html( __( 'The archive is empty.', 'cx-sidrena' ) . ' ' . CX_Sidrena_Export::not_published_message() ) . '</p>';
		} elseif ( empty( $files ) ) {
			echo '<p class="empty">' . esc_html__( 'The archive is still empty. The first price list will appear here the next morning or at the first price change.', 'cx-sidrena' ) . '</p>';
		} elseif ( CX_Sidrena_Settings::instance()->is_multi_poslovnica() || $this->has_services_files( $files ) ) {
			$this->render_archive_groups( $files );
		} else {
			echo '<ol>';
			$this->render_archive_file_items( $files );
			echo '</ol>';
		}

		echo '<p class="back"><a href="' . esc_url( home_url( '/' ) ) . '">';
		echo esc_html(
			sprintf(
				__( 'Back to %s', 'cx-sidrena' ),
				$shop
			)
		);
		echo '</a></p>';

		echo '</main></body></html>';
		exit;
	}

	public function cjenik_requested_oznaka() {
		$path = $this->get_request_path();
		$slug = '/' . CX_Sidrena_Export::CJENIK_SLUG;
		if ( preg_match( '#^' . preg_quote( $slug, '#' ) . '/([A-Za-z0-9-]+)$#', $path, $match ) ) {
			return CX_Sidrena_Settings::instance()->normalize_oznaka( $match[1] );
		}

		return $this->requested_oznaka();
	}

	public function webshop_oznaka() {
		$settings = CX_Sidrena_Settings::instance();
		$oznaka   = $settings->normalize_oznaka( $settings->get( 'file_oznaka', '001' ) );

		return '' !== $oznaka ? $oznaka : '001';
	}

	public function webshop_label() {
		return __( 'Online shop', 'cx-sidrena' );
	}

	private function render_archive_file_items( $files ) {
		foreach ( $files as $file ) {
			$stamp = isset( $file['stamp'] ) ? (int) $file['stamp'] : CX_Sidrena_Archive::instance()->archive_date_timestamp( isset( $file['date'] ) ? $file['date'] : '' );
			$label = $stamp ? CX_Sidrena_Archive::legal_date( 'd.m.Y. H:i', $stamp ) : ( isset( $file['date'] ) ? (string) $file['date'] : '' );
			$name  = isset( $file['name'] ) ? (string) $file['name'] : '';
			$url   = isset( $file['url'] ) ? (string) $file['url'] : '';
			echo '<li><a href="' . esc_url( $url ) . '">' . esc_html( $name ) . '</a>';
			echo '<span>' . esc_html( $label ) . '</span></li>';
		}
	}

	private function render_archive_groups( $files ) {
		$archive = CX_Sidrena_Archive::instance();
		$ctx     = $archive->owner_context();
		$buckets = array();
		$usluge  = array();
		foreach ( $files as $file ) {
			$o     = $archive->file_owner( isset( $file['name'] ) ? (string) $file['name'] : '', $ctx );
			$owner = 'legacy' === $o['owner'] || 'webshop' === $o['owner'] ? $o['owner'] : $o['owner'] . ':' . $o['code'];
			$key   = $owner;
			if ( 'legacy' !== $owner && 'usluga' === $o['vrsta'] ) {
				$usluge[ $owner ] = true;
				$key             .= '|usluga';
			}
			if ( ! isset( $buckets[ $key ] ) ) {
				$buckets[ $key ] = array();
			}
			$buckets[ $key ][] = $file;
		}

		$order = array( 'all:' . CX_Sidrena_Archive::ALL_PLACES, 'webshop' );
		foreach ( CX_Sidrena_Poslovnice::instance()->all() as $outlet ) {
			$order[] = 'place:' . $outlet['oznaka'];
		}
		$owners = array();
		foreach ( array_keys( $buckets ) as $key ) {
			$owner = explode( '|', (string) $key, 2 )[0];
			if ( 'legacy' !== $owner ) {
				$owners[ $owner ] = true;
			}
			if ( 'legacy' !== $owner && ! in_array( $owner, $order, true ) ) {
				$order[] = $owner;
			}
		}
		$order[] = 'legacy';
		$one_place = ! CX_Sidrena_Settings::instance()->is_multi_poslovnica() && count( $owners ) <= 1;
		$seen = array(
			'collision' => is_array( CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $this->webshop_oznaka() ) ),
			'neutral'   => array(),
		);
		foreach ( array_keys( $owners ) as $owner ) {
			if ( 0 === strpos( (string) $owner, 'oznaka:' ) ) {
				$seen['neutral'][ substr( (string) $owner, 7 ) ] = true;
			}
		}

		foreach ( $order as $owner ) {
			foreach ( array( $owner, $owner . '|usluga' ) as $key ) {
				if ( empty( $buckets[ $key ] ) ) {
					continue;
				}
				$heading = $this->archive_group_heading( $owner, $seen );
				if ( isset( $usluge[ $owner ] ) && $one_place ) {
					$heading = $key === $owner ? __( 'Goods', 'cx-sidrena' ) : __( 'Services', 'cx-sidrena' );
				} elseif ( isset( $usluge[ $owner ] ) ) {
					$heading = sprintf( $key === $owner ? __( '%s - goods', 'cx-sidrena' ) : __( '%s - services', 'cx-sidrena' ), $heading );
				}
				echo '<h2>' . CX_Sidrena_Feed_Files::instance()->text_html( $heading, true ) . '</h2>';
				echo '<ol>';
				$this->render_archive_file_items( $buckets[ $key ] );
				echo '</ol>';
			}
		}
	}

	private function has_services_files( $files ) {
		$archive = CX_Sidrena_Archive::instance();
		foreach ( $files as $file ) {
			$p = $archive->parse_name( isset( $file['name'] ) ? (string) $file['name'] : '' );
			if ( null !== $p && 'usluga' === $p['vrsta'] ) {
				return true;
			}
		}

		return false;
	}

	private function archive_group_heading( $owner, $seen ) {
		if ( 'legacy' === $owner ) {
			return __( 'Older files', 'cx-sidrena' );
		}
		if ( 0 === strpos( $owner, 'all:' ) ) {
			return __( 'The same price list for all places of sale', 'cx-sidrena' );
		}
		$web = $this->webshop_oznaka();
		if ( 'webshop' === $owner && $seen['collision'] ) {
			return sprintf( __( '%s (webshop)', 'cx-sidrena' ), $web );
		}
		if ( 'webshop' === $owner ) {
			return $web;
		}

		list( $kind, $code ) = explode( ':', $owner, 2 );
		$outlet              = CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $code );
		if ( ! is_array( $outlet ) ) {
			return $code;
		}
		$name = isset( $outlet['naziv'] ) ? trim( (string) $outlet['naziv'] ) : '';
		if ( 'oznaka' === $kind && '' !== $name ) {
			return sprintf( __( '%1$s (webshop or %2$s)', 'cx-sidrena' ), $code, $name );
		}
		if ( 'oznaka' === $kind ) {
			return sprintf( __( '%s (webshop or outlet)', 'cx-sidrena' ), $code );
		}
		if ( '' === $name && ( $code === $web || isset( $seen['neutral'][ $code ] ) ) ) {
			return sprintf( __( '%s (outlet)', 'cx-sidrena' ), $code );
		}

		return $this->outlet_label( $outlet );
	}

	public function serve_cjenik_page() {
		$settings = CX_Sidrena_Settings::instance();
		$oznaka   = $this->served_oznaka( $this->cjenik_requested_oznaka() );
		$outlet   = null;
		$isti     = $settings->is_isti_cjenik();

		if ( '' !== $oznaka ) {
			$outlet = CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $oznaka );
			if ( ! is_array( $outlet ) ) {
				$this->serve_cjenik_empty_page();
				return;
			}
			if ( ! CX_Sidrena_Poslovnice::instance()->has_offer( $outlet ) ) {
				status_header( 404 );
				$this->serve_cjenik_empty_page( __( 'This place of sale has no products in its price list yet.', 'cx-sidrena' ), true );
				return;
			}
		}

		$snapshot = CX_Sidrena_Feed_Files::instance()->read_cjenik_snapshot( $oznaka );
		if ( null === $snapshot ) {
			$this->schedule_public_rebuild();
			$this->serve_cjenik_pending_page();
			return;
		}

		$count     = (int) $snapshot['count'];
		$shop      = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$title     = __( 'Price list', 'cx-sidrena' );
		$scope     = is_array( $outlet ) ? $this->outlet_label( $outlet ) : ( $settings->is_multi_poslovnica() && ! $isti ? $this->webshop_label() : '' );
		$format    = CX_Sidrena_Feed_Files::instance()->export_format();
		$feed_lbl  = 'csv' === $format ? __( 'Download CSV', 'cx-sidrena' ) : __( 'Download XML', 'cx-sidrena' );
		$generated = CX_Sidrena_Export::instance()->get_public_meta();
		if ( '' !== $oznaka && isset( $generated['outlets'][ $oznaka ] ) && is_array( $generated['outlets'][ $oznaka ] ) ) {
			$generated = $generated['outlets'][ $oznaka ];
		}
		$when      = ! empty( $generated['published'] ) ? (int) $generated['published'] : ( ! empty( $generated['generated'] ) ? (int) $generated['generated'] : 0 );
		$stamp     = $when
			? CX_Sidrena_Archive::legal_date( 'd.m.Y. H:i', $when )
			: CX_Sidrena_Archive::legal_date( 'd.m.Y.' );

		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'Cache-Control: public, max-age=300' );
		CX_Sidrena_Page_Cache::no_cache();

		echo '<!DOCTYPE html><html lang="hr"><head><meta charset="utf-8" />';
		echo '<meta name="viewport" content="width=device-width, initial-scale=1" />';
		echo '<title>' . esc_html( $shop . ' - ' . $title ) . '</title>';
		echo '<meta name="description" content="' . esc_attr( sprintf(  __( 'Current price list with sidrena cijena: %s', 'cx-sidrena' ), $shop ) ) . '" />';
		wp_register_style(
			'mjdd-sidrena-cijena-cjenik',
			CX_SIDRENA_URL . 'assets/css/cjenik.css',
			array(),
			CX_SIDRENA_VERSION
		);
		wp_print_styles( 'mjdd-sidrena-cijena-cjenik' );
		echo '</head><body><main>';
		echo '<header class="cjenik-hero">';
		echo '<p class="cjenik-kicker">' . esc_html( $shop ) . '</p>';
		echo '<h1>' . esc_html( $title ) . '</h1>';
		if ( '' !== $scope ) {
			echo '<p>' . CX_Sidrena_Feed_Files::instance()->text_html( $scope, true ) . '</p>';
		}
		if ( ! is_array( $outlet ) || CX_Sidrena_Poslovnice::instance()->has_rows( $outlet ) ) {
			echo '<p class="cjenik-meta">' . esc_html(
				sprintf(
					__( 'Updated %1$s · %2$d products', 'cx-sidrena' ),
					$stamp,
					$count
				)
			) . '</p>';
		}
		echo '<div class="cjenik-actions">';
		$this->render_cjenik_downloads( $oznaka, $feed_lbl );
		echo '<a class="cjenik-btn cjenik-btn--ghost" href="' . esc_url( CX_Sidrena_Feed_Files::instance()->get_archive_url() ) . '">' . esc_html__( 'Archive', 'cx-sidrena' ) . '</a>';
		$this->render_cjenik_scope_links( $oznaka );
		echo '</div>';
		echo '</header>';
		echo str_replace( CX_Sidrena_Export::CJENIK_DOM_TOKEN, 'sidrena-cjenik-1', $snapshot['html'] );

		echo '<p class="back"><a href="' . esc_url( home_url( '/' ) ) . '">';
		echo esc_html(
			sprintf(
				__( 'Back to %s', 'cx-sidrena' ),
				$shop
			)
		);
		echo '</a></p>';
		echo '</main>';
		CX_Sidrena_Frontend::print_cjenik_search_script();
		CX_Sidrena_Frontend::print_cjenik_fit_script();
		echo '</body></html>';
		exit;
	}

	private function outlet_label( $outlet ) {
		$name = isset( $outlet['naziv'] ) ? trim( (string) $outlet['naziv'] ) : '';
		if ( '' !== $name ) {
			return $name;
		}

		return isset( $outlet['oznaka'] ) ? (string) $outlet['oznaka'] : '';
	}

	private function render_cjenik_downloads( $oznaka, $feed_lbl ) {
		$settings = CX_Sidrena_Settings::instance();

		if ( ! $settings->is_multi_poslovnica() || $settings->is_isti_cjenik() ) {
			$this->render_scope_downloads( '', $feed_lbl, '' );
			return;
		}

		if ( '' === $oznaka ) {
			$this->render_scope_downloads( '', $feed_lbl, ' - ' . $this->webshop_label() );
			foreach ( CX_Sidrena_Poslovnice::instance()->with_products() as $outlet ) {
				$this->render_scope_downloads( $outlet['oznaka'], $feed_lbl, ' - ' . $this->outlet_label( $outlet ) );
			}
			return;
		}

		$outlet = CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $oznaka );
		if ( is_array( $outlet ) && ! CX_Sidrena_Poslovnice::instance()->has_rows( $outlet ) ) {
			return;
		}
		$name = is_array( $outlet ) ? $this->outlet_label( $outlet ) : $oznaka;
		$this->render_scope_downloads( $oznaka, $feed_lbl, ' - ' . $name );
	}

	public function scope_has_both( $oznaka ) {
		$meta = $this->scope_meta( $oznaka );

		return isset( $meta['vrste']['usluga'] ) && isset( $meta['vrste']['proizvod'] ) && ( ! isset( $meta['main'] ) || 'usluga' !== $meta['main'] );
	}

	private function render_scope_downloads( $oznaka, $feed_lbl, $suffix ) {
		$files = CX_Sidrena_Feed_Files::instance();
		if ( ! $this->scope_has_both( $oznaka ) ) {
			echo '<a class="cjenik-btn" href="' . esc_url( $files->get_public_url( '', $oznaka ) ) . '">' . $files->text_html( $feed_lbl . $suffix, true ) . '</a>';
			return;
		}

		$csv   = 'csv' === $files->export_format();
		$goods = $csv ? __( 'Download goods CSV', 'cx-sidrena' ) : __( 'Download goods XML', 'cx-sidrena' );
		$serv  = $csv ? __( 'Download services CSV', 'cx-sidrena' ) : __( 'Download services XML', 'cx-sidrena' );
		echo '<a class="cjenik-btn" href="' . esc_url( $files->get_public_url( '', $oznaka ) ) . '">' . $files->text_html( $goods . $suffix, true ) . '</a>';
		echo '<a class="cjenik-btn" href="' . esc_url( $files->get_public_url( '', $oznaka, 'usluga' ) ) . '">' . $files->text_html( $serv . $suffix, true ) . '</a>';
	}

	private function render_cjenik_scope_links( $current ) {
		$settings = CX_Sidrena_Settings::instance();
		if ( ! $settings->is_multi_poslovnica() || $settings->is_isti_cjenik() ) {
			return;
		}

		$files = CX_Sidrena_Feed_Files::instance();
		if ( '' !== $current ) {
			echo '<a class="cjenik-btn cjenik-btn--ghost" href="' . esc_url( $files->get_cjenik_url() ) . '">' . esc_html( $this->webshop_label() ) . '</a>';
		}

		foreach ( CX_Sidrena_Poslovnice::instance()->with_pages() as $outlet ) {
			if ( $outlet['oznaka'] === $current ) {
				continue;
			}
			echo '<a class="cjenik-btn cjenik-btn--ghost" href="' . esc_url( $files->get_cjenik_url( $outlet['oznaka'] ) ) . '">' . $files->text_html( $this->outlet_label( $outlet ), true ) . '</a>';
		}
	}

	public function serve_cjenik_empty_page( $message = '', $no_cache = false ) {
		$shop  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$title = __( 'Price list', 'cx-sidrena' );

		header( 'Content-Type: text/html; charset=utf-8' );
		if ( $no_cache ) {
			nocache_headers();
		} else {
			header( 'Cache-Control: public, max-age=300' );
		}
		CX_Sidrena_Page_Cache::no_cache();

		echo '<!DOCTYPE html><html lang="hr"><head><meta charset="utf-8" />';
		echo '<meta name="viewport" content="width=device-width, initial-scale=1" />';
		echo '<title>' . esc_html( $shop . ' - ' . $title ) . '</title>';
		wp_register_style(
			'mjdd-sidrena-cijena-cjenik',
			CX_SIDRENA_URL . 'assets/css/cjenik.css',
			array(),
			CX_SIDRENA_VERSION
		);
		wp_print_styles( 'mjdd-sidrena-cijena-cjenik' );
		echo '</head><body><main>';
		echo '<h1>' . esc_html( $title ) . '</h1>';
		echo '<p class="empty">' . esc_html( '' !== $message ? $message : __( 'The price list is empty.', 'cx-sidrena' ) ) . '</p>';
		echo '<p class="back"><a href="' . esc_url( CX_Sidrena_Feed_Files::instance()->get_cjenik_url() ) . '">' . esc_html__( 'Price list', 'cx-sidrena' ) . '</a></p>';
		echo '</main></body></html>';
		exit;
	}

	public function serve_cjenik_pending_page() {
		$shop  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$title = __( 'Price list', 'cx-sidrena' );
		$text  = CX_Sidrena_Export::instance()->awaiting_bazna() || CX_Sidrena_Export::instance()->waiting_for_legal_id()
			? CX_Sidrena_Export::not_published_message()
			: __( 'The price list is being prepared. Refresh the page in a few minutes.', 'cx-sidrena' );

		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'Cache-Control: no-store' );
		CX_Sidrena_Page_Cache::no_cache();

		echo '<!DOCTYPE html><html lang="hr"><head><meta charset="utf-8" />';
		echo '<meta name="viewport" content="width=device-width, initial-scale=1" />';
		echo '<title>' . esc_html( $shop . ' - ' . $title ) . '</title>';
		echo '</head><body><main>';
		echo '<h1>' . esc_html( $title ) . '</h1>';
		echo '<p>' . esc_html( $text ) . '</p>';
		echo '<p><a href="' . esc_url( home_url( '/' ) ) . '">' . esc_html(
			sprintf(
				__( 'Back to %s', 'cx-sidrena' ),
				$shop
			)
		) . '</a></p>';
		echo '</main></body></html>';
		exit;
	}
}
