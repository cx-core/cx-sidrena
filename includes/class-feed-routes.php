<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Feed_Routes {

	const COOLDOWN_ROW = 'cx_sidrena_rebuild.cooldown';
	const COOLDOWN     = 900;

	const READER_ROW   = 'cx_sidrena_rebuild.reader';
	const READER_GAP   = 60;
	const READER_WAIT  = 20;
	const DAILY_GRACE  = 900;
	const STALE_HEADER = 'X-CX-Sidrena-Stale';

	private static $stripped = false;

	private static $instance = null;

	public static function strip_reader_cookies() {
		if ( ! self::is_reader_request() ) {
			return;
		}

		self::$stripped = true;
		$_COOKIE        = array();
		unset( $_SERVER['HTTP_COOKIE'] );
		if ( function_exists( 'header_register_callback' ) ) {
			header_register_callback(
				static function () {
					header_remove( 'Set-Cookie' );
				}
			);
		}
	}

	public static function reader_stripped() {
		return self::$stripped;
	}

	private static function is_reader_request() {
		if ( 'GET' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) ) {
			return false;
		}
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		if ( isset( $GLOBALS['pagenow'] ) && 'index.php' !== $GLOBALS['pagenow'] ) {
			return false;
		}
		if ( isset( $_GET['rest_route'] ) ) {
			return false;
		}
		$format = CX_Sidrena_Settings::instance()->export_format();
		if ( isset( $_GET['sidrena_cijena_xml'] ) ) {
			$ext = isset( $_GET['sidrena_cijena_ext'] ) && is_string( $_GET['sidrena_cijena_ext'] ) ? $_GET['sidrena_cijena_ext'] : $format;
			return $ext === $format;
		}
		if ( isset( $_GET['sidrena_cijena_cjenik'] ) ) {
			return true;
		}
		$uri  = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '';
		$path = rawurldecode( (string) strtok( str_replace( "\0", '', $uri ), '?' ) );
		$home = untrailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
		if ( '' !== $home ) {
			if ( 0 !== strpos( $path, $home . '/' ) ) {
				return false;
			}
			$path = '/' . substr( $path, strlen( $home ) + 1 );
		}
		$stem = preg_quote( CX_Sidrena_Export::PUBLIC_STEM, '#' );
		$page = preg_quote( CX_Sidrena_Export::CJENIK_SLUG, '#' );

		return 1 === preg_match( '#^/' . $stem . '(?:-[A-Za-z0-9-]+)?\\.' . $format . '$#', $path )
			|| 1 === preg_match( '#^/' . $page . '(?:/[A-Za-z0-9-]+)?/?$#', $path );
	}

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function register_rewrite() {
		$code  = '([A-Za-z0-9-]+)';
		$ext   = '\\.(xml|csv)';
		$file  = CX_Sidrena_Export::PUBLIC_STEM;
		$arch  = CX_Sidrena_Export::ARCHIVE_SLUG;
		$page  = CX_Sidrena_Export::CJENIK_SLUG;
		$query = static function ( array $args ) {
			$pairs = array();
			foreach ( $args as $var => $value ) {
				$pairs[] = 'sidrena_cijena_' . $var . '=' . $value;
			}
			return 'index.php?' . implode( '&', $pairs );
		};
		$rules = array(
			array( $file . $ext . '$', array( 'xml' => '1', 'ext' => '$matches[1]' ) ),
			array( $file . '-usluge(?:-' . $code . ')?' . $ext . '$', array( 'xml' => '1', 'vrsta' => 'usluga', 'oznaka' => '$matches[1]', 'ext' => '$matches[2]' ) ),
			array( $file . '-' . $code . $ext . '$', array( 'xml' => '1', 'oznaka' => '$matches[1]', 'ext' => '$matches[2]' ) ),
			array( $arch . '/?$', array( 'arhiva' => '1' ) ),
			array( $arch . '/(.+' . $ext . ')$', array( 'arhiva_name' => '$matches[1]', 'ext' => '$matches[2]' ) ),
			array( $page . '/' . $code . '/?$', array( 'cjenik' => '1', 'oznaka' => '$matches[1]' ) ),
			array( $page . '/?$', array( 'cjenik' => '1' ) ),
		);
		foreach ( $rules as $rule ) {
			add_rewrite_rule( '^' . $rule[0], $query( $rule[1] ), 'top' );
		}
	}

	public static function rewrite_fingerprint() {
		return implode(
			'-',
			array(
				CX_Sidrena_Export::REWRITE_VERSION,
				CX_Sidrena_Plugin::woocommerce_active() ? 'woo' : 'solo',
				CX_Sidrena_Settings::instance()->is_public_cjenik_enabled() ? 'page' : 'nopage',
			)
		);
	}

	public function maybe_flush_rewrites() {
		$stored = (string) get_option( CX_Sidrena_Export::REWRITE_OPTION, '' );
		$wanted = self::rewrite_fingerprint();
		if ( $stored !== $wanted && ! wp_doing_ajax() && ! $this->is_api_request() ) {
			$this->register_rewrite();
			flush_rewrite_rules( false );
			update_option( CX_Sidrena_Export::REWRITE_OPTION, $wanted, false );
		}
	}

	public function register_query_var( $vars ) {
		foreach ( array( 'xml', 'oznaka', 'vrsta', 'ext', 'arhiva', 'arhiva_file', 'arhiva_name', 'cjenik' ) as $var ) {
			$vars[] = 'sidrena_cijena_' . $var;
		}
		return $vars;
	}

	public function maybe_ensure_public_xml_on_init() {
		if ( $this->is_api_request() ) {
			return;
		}
		$this->schedule_rebuild_if_old_layout();
		if ( ! is_admin() && $this->is_public_xml_request() ) {
			$this->schedule_public_rebuild_if_missing();
		}
	}

	public function schedule_public_rebuild_if_missing() {
		$format = $this->requested_live_ext();
		if ( CX_Sidrena_Feed_Files::instance()->export_format() !== $format ) {
			return;
		}
		$place = CX_Sidrena_Settings::instance()->is_multi_poslovnica() ? $this->served_oznaka( $this->requested_oznaka() ) : '';
		if ( file_exists( CX_Sidrena_Feed_Files::instance()->get_public_path( $format, $place, $this->requested_vrsta() ) ) ) {
			return;
		}
		$none_coming = ( '' !== $place && $this->outlet_has_nothing( $place ) ) || $this->has_no_services( $place, $this->requested_vrsta() );
		if ( ! $none_coming ) {
			$this->schedule_public_rebuild();
		}
	}

	public function schedule_rebuild_if_old_layout() {
		$published = CX_Sidrena_Export::instance()->get_public_meta();
		$built     = ! empty( $published['generated'] );
		$current   = isset( $published['layout'] ) && CX_Sidrena_Export::FEED_LAYOUT === $published['layout'];
		if ( $built && ! $current ) {
			$this->schedule_public_rebuild();
		}
	}

	public function schedule_public_rebuild() {
		if ( CX_Sidrena_Settings::instance()->is_b2b_only() ) {
			return;
		}
		$build = CX_Sidrena_Export::instance();

		if ( $build->awaiting_bazna() || $build->waiting_for_legal_id() ) {
			return;
		}

		$held = $this->row_value( self::COOLDOWN_ROW );
		if ( $this->row_holds( $held, self::COOLDOWN ) || $build->rebuild_running() ) {
			return;
		}
		if ( '' !== $this->take_row( self::COOLDOWN_ROW, $held ) ) {
			$build->queue_public_xml();
		}
	}

	private function row_value( $row ) {
		global $wpdb;

		$found = $wpdb->get_row( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $row ) );

		return is_object( $found ) ? (string) $found->option_value : null;
	}

	private function row_holds( $held, $seconds ) {
		if ( null === $held ) {
			return false;
		}
		$at = (int) $held;

		return $at <= time() && $at > time() - $seconds;
	}

	private function take_row( $row, $held ) {
		global $wpdb;

		$now = (string) time();
		if ( null === $held ) {
			$suppress = $wpdb->suppress_errors( true );
			$took     = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", $row, $now ) );
			$wpdb->suppress_errors( $suppress );
		} else {
			$took = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $now, $row, $held ) );
		}

		return 1 === (int) $took ? $now : '';
	}

	public function freshen_for_reader() {
		$build = CX_Sidrena_Export::instance();
		if ( CX_Sidrena_Settings::instance()->is_b2b_only() || $build->waiting_for_legal_id() ) {
			return false;
		}

		CX_Sidrena_Archive::no_db_cache();
		$until = microtime( true ) + self::READER_WAIT;
		$built = false;
		while ( true ) {
			$st = $this->reader_state();
			$this->meta_as_read( $st['meta'] );
			$running = null !== $st['lock'] && (int) $st['lock'] > time() - CX_Sidrena_Export::REBUILD_STALE;
			$turn    = $this->row_holds( $st['reader'], self::READER_GAP );
			$pending = $turn && ! $this->turn_done( $st['reader'] );
			if ( ! $running && ! $pending ) {
				if ( ! $this->reader_stale( $st ) ) {
					return false;
				}
				if ( $built || $turn || ! $this->reader_may_build( $st ) ) {
					break;
				}
				$mine = $this->take_row( self::READER_ROW, $st['reader'] );
				if ( '' !== $mine ) {
					$this->reader_build();
					$this->finish_turn( $mine );
					$built = true;
					continue;
				}
			}
			if ( microtime( true ) >= $until ) {
				break;
			}
			usleep( 500000 );
		}

		if ( ! headers_sent() ) {
			header( self::STALE_HEADER . ': 1' );
		}

		return true;
	}

	private function meta_as_read( $raw ) {
		if ( null === $raw ) {
			return false;
		}
		$build = CX_Sidrena_Export::instance();
		if ( maybe_unserialize( $raw ) === $build->get_public_meta() ) {
			return false;
		}
		$build->forget_cached_meta();

		return true;
	}

	private function meta_row() {
		global $wpdb;

		CX_Sidrena_Archive::no_db_cache();
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", CX_Sidrena_Export::PUBLIC_OPTION ) );

		return null === $raw ? null : (string) $raw;
	}

	private function reader_state() {
		global $wpdb;

		$names = array(
			'lock'   => CX_Sidrena_Export::REBUILD_LOCK_ROW,
			'first'  => CX_Sidrena_Export::CHANGE_FIRST,
			'fails'  => CX_Sidrena_Export::RETRY_OPTION,
			'took'   => CX_Sidrena_Export::TOOK_ROW,
			'reader' => self::READER_ROW,
			'meta'   => CX_Sidrena_Export::PUBLIC_OPTION,
		);
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN ( %s, %s, %s, %s, %s, %s )", array_values( $names ) ) );
		$by    = array();
		foreach ( (array) $rows as $row ) {
			$by[ (string) $row->option_name ] = (string) $row->option_value;
		}
		$out = array();
		foreach ( $names as $key => $name ) {
			$out[ $key ] = isset( $by[ $name ] ) ? $by[ $name ] : null;
		}

		return $out;
	}

	private function reader_stale( $st ) {
		if ( null !== $st['first'] || (int) $st['fails'] > 0 ) {
			return true;
		}
		$every_morning = 'yes' === CX_Sidrena_Settings::instance()->get( 'daily_xml' );
		if ( ! $every_morning ) {
			return false;
		}
		$run = ( new DateTimeImmutable( 'now', CX_Sidrena_Archive::legal_timezone() ) )
			->setTime( CX_Sidrena_Export::DAILY_HOUR, CX_Sidrena_Export::DAILY_MINUTE )
			->getTimestamp();
		if ( time() < $run + self::DAILY_GRACE ) {
			return false;
		}
		$published = CX_Sidrena_Export::instance()->get_public_meta();
		$built_at  = isset( $published['generated'] ) ? (int) $published['generated'] : 0;

		return $built_at < $run;
	}

	private function reader_may_build( $st ) {
		return self::$stripped && (int) $st['fails'] < 1 && null !== $st['took'] && ctype_digit( $st['took'] ) && (int) $st['took'] <= self::READER_WAIT;
	}

	private function turn_done( $held ) {
		return null !== $held && ':1' === substr( $held, -2 );
	}

	private function finish_turn( $mine ) {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $mine . ':1', self::READER_ROW, $mine ) );
	}

	private function reader_build() {
		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 );
		}
		wp_raise_memory_limit( 'admin' );
		$level = ob_get_level();
		ob_start();
		try {
			CX_Sidrena_Export::instance()->regenerate_public_xml();
		} catch ( Throwable $e ) {
			unset( $e );
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
		}
	}

	public function is_api_request() {
		$api = wp_doing_ajax() || wp_doing_cron()
			|| ( function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request() )
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ( function_exists( 'wp_is_json_request' ) && wp_is_json_request() )
			|| isset( $_GET['rest_route'] );
		if ( $api ) {
			return true;
		}

		$uri = '';
		if ( isset( $_SERVER['REQUEST_URI'] ) ) {
			$uri = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) );
		}
		return is_string( $uri ) && is_int( strpos( $uri, '/wp-json/' ) );
	}

	public function maybe_serve_public_xml() {
		$not_a_visit = is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST );
		if ( $not_a_visit ) {
			return;
		}

		$shop     = CX_Sidrena_Settings::instance();
		$b2b_stop = function () use ( $shop ) {
			if ( $shop->is_b2b_only() ) {
				$this->serve_b2b_not_published();
			}
		};

		$list_page = $this->is_cjenik_request();
		if ( $list_page ) {
			$b2b_stop();
			return $this->serve_cjenik_page();
		}
		$wanted = $this->get_requested_archive_file();
		if ( is_array( $wanted ) ) {
			$this->serve_archive_file( $wanted['name'] );
			return;
		}
		$archive_page = $this->is_archive_request();
		if ( $archive_page ) {
			return $this->serve_archive_page();
		}
		if ( $this->is_public_xml_request() ) {
			$b2b_stop();
			$format = $this->requested_live_ext();
			$code   = $this->served_oznaka( $this->requested_oznaka() );
			$kind   = $this->requested_vrsta();
			$places = $shop->is_multi_poslovnica();
			if ( '' !== $code && ! $places ) {
				status_header( 404 );
				nocache_headers();
				CX_Sidrena_Page_Cache::no_cache();
				header( 'Content-Type: text/plain; charset=utf-8' );
				echo esc_html__( 'The price list of this place of sale is not turned on.', 'cx-sidrena' );
				exit;
			}

			$this->redirect_old_format( $format, $code, $kind );
			if ( '' !== $code ) {
				$this->serve_outlet_feed( $code, $format, $kind );
				return;
			}

			$live = CX_Sidrena_Feed_Files::instance()->get_public_path( $format, '', $kind );
			if ( ! file_exists( $live ) ) {
				$this->serve_no_services( '', $kind );
				$this->serve_missing_public_feed( $format );
			}
			$this->freshen_live( $format );
			$this->serve_live_file( $live, '', $kind, $format );
		}
	}

	private function freshen_live( $ext ) {
		if ( CX_Sidrena_Feed_Files::instance()->export_format() === $ext ) {
			$this->freshen_for_reader();
		}
	}

	public function served_oznaka( $oznaka ) {
		if ( '' !== $oznaka && CX_Sidrena_Settings::instance()->is_isti_cjenik() && is_array( CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $oznaka ) ) ) {
			return '';
		}

		return $oznaka;
	}

	public function scope_meta( $oznaka ) {
		$place = '' !== $oznaka;
		$built = $place ? CX_Sidrena_Archive::instance()->get_outlet_meta( $oznaka ) : CX_Sidrena_Export::instance()->get_public_meta();
		$own   = ! $place && isset( $built['webshop'] ) && is_array( $built['webshop'] );

		return $own ? $built['webshop'] : $built;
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
			return $this->serve_missing_public_feed( $ext );
		}

		$name = $this->live_download_name( $oznaka, $vrsta, $ext, hash( 'sha256', $body ), $outlet );
		CX_Sidrena_Feed_Files::instance()->send_live_body( $body, $name, $ext );
	}

	public function live_download_name( $oznaka, $vrsta, $ext, $sha, $outlet = null ) {
		$name = $this->current_file_name( $oznaka, $vrsta, $ext, $sha );
		if ( '' !== $name ) {
			return $name;
		}
		if ( $this->meta_as_read( $this->meta_row() ) ) {
			$name = $this->current_file_name( $oznaka, $vrsta, $ext, $sha );
			if ( '' !== $name ) {
				return $name;
			}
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
		if ( '' !== $name ) {
			$pretty = CX_Sidrena_Archive::instance()->archive_name_allows_pretty_path( $name )
				&& '' !== (string) get_option( 'permalink_structure' );
			$target = $pretty
				? home_url( sprintf( '/%s/%s', CX_Sidrena_Export::ARCHIVE_SLUG, rawurlencode( $name ) ) )
				: home_url( '/' ) . '?sidrena_cijena_arhiva_name=' . rawurlencode( $name );
			nocache_headers();
			wp_safe_redirect( $target, 302, 'Cx-sidrena' );
			exit;
		}
	}

	public function redirect_old_format( $ext, $oznaka, $vrsta = 'proizvod' ) {
		$feeds  = CX_Sidrena_Feed_Files::instance();
		$now    = $feeds->export_format();
		$exists = static function ( $format ) use ( $feeds, $oznaka, $vrsta ) {
			return file_exists( $feeds->get_public_path( $format, $oznaka, $vrsta ) );
		};

		$lead_to = '';
		if ( $ext !== $now ) {
			$lead_to = $exists( $now ) ? $now : '';
		} else {
			$before = 'csv' === $now ? 'xml' : 'csv';
			if ( ! $exists( $now ) && $exists( $before ) ) {
				$lead_to = $before;
				$this->schedule_public_rebuild();
			}
		}
		if ( '' === $lead_to ) {
			return;
		}

		$this->redirect_to_file( $oznaka, $vrsta, $lead_to );
		nocache_headers();
		wp_safe_redirect( $feeds->get_public_url( $lead_to, $oznaka, $vrsta ), 302, 'Cx-sidrena' );
		exit;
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
		if ( 'usluga' === $vrsta ) {
			$built = $this->scope_meta( $oznaka );
			$kinds = isset( $built['vrste'] ) ? $built['vrste'] : null;
			return is_array( $kinds ) && ! isset( $kinds['usluga'] );
		}
		return false;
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
		$no_list = CX_Sidrena_Export::instance()->awaiting_bazna() || CX_Sidrena_Export::instance()->waiting_for_legal_id();
		if ( ! $no_list && CX_Sidrena_Feed_Files::instance()->export_format() === $ext ) {
			$this->schedule_public_rebuild();
		}
		status_header( $no_list ? 404 : 503 );
		if ( $no_list ) {
			nocache_headers();
		}
		header( 'Content-Type: text/plain; charset=utf-8' );
		if ( $no_list ) {
			echo esc_html( CX_Sidrena_Export::not_published_message() );
		} else {
			header( 'Retry-After: ' . 2 * MINUTE_IN_SECONDS );
			echo esc_html__( 'The price list is being prepared. Check back in a few minutes.', 'cx-sidrena' );
		}
		exit;
	}

	public function is_public_xml_request() {
		if ( isset( $_GET['sidrena_cijena_xml'] ) || ( function_exists( 'get_query_var' ) && get_query_var( 'sidrena_cijena_xml' ) ) ) {
			return true;
		}
		$live = '#^/' . preg_quote( CX_Sidrena_Export::PUBLIC_STEM, '#' ) . '(?:-[A-Za-z0-9-]+)?\\.(xml|csv)$#';
		return 1 === preg_match( $live, $this->get_request_path() );
	}

	public function requested_live_ext() {
		$named = $this->ext_from_request();
		if ( '' !== $named ) {
			return $named;
		}
		$live = '#^/' . preg_quote( CX_Sidrena_Export::PUBLIC_STEM, '#' ) . '(?:-[A-Za-z0-9-]+)?\\.(xml|csv)$#';
		return preg_match( $live, $this->get_request_path(), $hit ) ? $hit[1] : CX_Sidrena_Feed_Files::instance()->export_format();
	}

	public function requested_oznaka() {
		$feed = $this->requested_feed();
		return $feed['oznaka'];
	}

	public function requested_vrsta() {
		return $this->requested_feed()['vrsta'];
	}

	public function requested_feed() {
		$shop   = CX_Sidrena_Settings::instance();
		$asked  = $this->get_request_path();
		$start  = '#^/' . preg_quote( CX_Sidrena_Export::PUBLIC_STEM, '#' );

		if ( preg_match( $start . '-usluge(?:-([A-Za-z0-9-]+))?\\.(xml|csv)$#', $asked, $hit ) ) {
			$code     = (string) ( $hit[1] ?? '' );
			$place    = '' === $code ? 'usluge' : 'usluge-' . $code;
			$is_place = $shop->is_multi_poslovnica() && is_array( CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $place ) );
			return array(
				'oznaka' => $shop->normalize_oznaka( $is_place ? $place : $code ),
				'vrsta'  => $is_place ? 'proizvod' : 'usluga',
			);
		}
		if ( preg_match( $start . '-([A-Za-z0-9-]+)\\.(xml|csv)$#', $asked, $hit ) ) {
			return array( 'oznaka' => $shop->normalize_oznaka( $hit[1] ), 'vrsta' => 'proizvod' );
		}

		$arg  = static function ( $var, $as_text ) {
			if ( isset( $_GET[ $var ] ) ) {
				return wp_unslash( $_GET[ $var ] );
			}
			if ( ! function_exists( 'get_query_var' ) ) {
				return null;
			}
			$value = get_query_var( $var );
			return $as_text ? (string) $value : $value;
		};
		$code = $arg( 'sidrena_cijena_oznaka', false );
		$kind = $arg( 'sidrena_cijena_vrsta', true );
		$kind = null === $kind ? '' : sanitize_key( $kind );

		return array(
			'oznaka' => $shop->normalize_oznaka( is_string( $code ) ? $code : '' ),
			'vrsta'  => 'usluga' === $kind ? 'usluga' : 'proizvod',
		);
	}

	public function serve_poslovnice_directory() {
		status_header( 404 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo esc_html__( 'The price list is published separately for each place of sale.', 'cx-sidrena' ) . "\n";
		$places = CX_Sidrena_Poslovnice::instance()->with_products();
		foreach ( $places as $place ) {
			$label = '' === $place['naziv'] ? $place['oznaka'] : $place['naziv'];
			printf( "%s\n", esc_html( sprintf( '%s %s', $label, CX_Sidrena_Feed_Files::instance()->get_public_url( '', $place['oznaka'] ) ) ) );
		}
		exit;
	}

	public function serve_outlet_feed( $oznaka, $ext, $vrsta = 'proizvod' ) {
		$place = CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $oznaka );
		if ( is_array( $place ) ) {
			$live = CX_Sidrena_Feed_Files::instance()->get_public_path( $ext, $oznaka, $vrsta );
			if ( ! file_exists( $live ) ) {
				$this->serve_outlet_nothing( $place );
				$this->serve_no_services( $oznaka, $vrsta );
				return $this->serve_missing_public_feed( $ext );
			}
			$this->freshen_live( $ext );
			$this->serve_live_file( $live, $oznaka, $vrsta, $ext, $place );
			return;
		}

		status_header( 404 );
		nocache_headers();
		CX_Sidrena_Page_Cache::no_cache();
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo esc_html__( 'The place of sale has no published price list.', 'cx-sidrena' );
		exit;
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
		$arch  = CX_Sidrena_Archive::instance();
		$last  = $arch->get_outlet_meta( $outlet['oznaka'] );
		$file  = isset( $last['filename'] ) ? $last['filename'] : null;
		$named = is_string( $file ) && ! in_array( $file, array( '', '0' ), true ) ? $arch->sanitize_archive_name( $file ) : '';
		if ( '' !== $named ) {
			return $named;
		}
		$when = empty( $last['generated'] ) ? 0 : (int) $last['generated'];

		return $arch->legal_filename( $ext, $when, 0, $outlet );
	}

	public function ext_from_request() {
		$format = static function ( $value ) {
			$value = sanitize_key( $value );
			return ( 'xml' === $value || 'csv' === $value ) ? $value : '';
		};
		$ext    = isset( $_GET['sidrena_cijena_ext'] ) ? $format( wp_unslash( $_GET['sidrena_cijena_ext'] ) ) : '';
		if ( '' === $ext && function_exists( 'get_query_var' ) ) {
			$ext = $format( (string) get_query_var( 'sidrena_cijena_ext' ) );
		}
		return $ext;
	}

	public function is_archive_request() {
		return isset( $_GET['sidrena_cijena_arhiva'] )
			|| ( function_exists( 'get_query_var' ) && get_query_var( 'sidrena_cijena_arhiva' ) )
			|| $this->get_request_path() === '/' . CX_Sidrena_Export::ARCHIVE_SLUG;
	}

	public function is_cjenik_request() {
		if ( isset( $_GET['sidrena_cijena_cjenik'] ) || ( function_exists( 'get_query_var' ) && get_query_var( 'sidrena_cijena_cjenik' ) ) ) {
			return true;
		}
		$page = '#^/' . preg_quote( CX_Sidrena_Export::CJENIK_SLUG, '#' ) . '(?:\z|/[A-Za-z0-9-]+$)#';
		return 1 === preg_match( $page, $this->get_request_path() );
	}

	public function get_requested_archive_file() {
		$archives = CX_Sidrena_Archive::instance();
		$file     = '';
		$address = '#^/' . preg_quote( CX_Sidrena_Export::ARCHIVE_SLUG, '#' ) . '/(.+\\.(xml|csv))$#';
		if ( preg_match( $address, $this->get_raw_request_path(), $hit ) ) {
			$file = $archives->sanitize_archive_name( $hit[1] );
		}

		$by_name = '' === $file;
		if ( $by_name && isset( $_GET['sidrena_cijena_arhiva_name'] ) ) {
			$file = $archives->sanitize_archive_name( wp_unslash( $_GET['sidrena_cijena_arhiva_name'] ) );
		} elseif ( $by_name && function_exists( 'get_query_var' ) ) {
			$file = $archives->sanitize_archive_name( (string) get_query_var( 'sidrena_cijena_arhiva_name' ) );
		}

		if ( '' === $file ) {
			if ( isset( $_GET['sidrena_cijena_arhiva_file'] ) ) {
				$day = sanitize_text_field( wp_unslash( $_GET['sidrena_cijena_arhiva_file'] ) );
			} else {
				$day = function_exists( 'get_query_var' ) ? (string) get_query_var( 'sidrena_cijena_arhiva_file' ) : null;
			}
			$day = null === $day ? '' : $archives->sanitize_archive_date( $day );
			$format = $this->ext_from_request();
			if ( '' !== $day ) {
				$file = $archives->sanitize_archive_name( sprintf( '%s_%s.%s', CX_Sidrena_Export::PUBLIC_STEM, $day, '' === $format ? 'xml' : $format ) );
			}
		}

		return '' === $file ? null : array( 'name' => $file );
	}

	public function get_raw_request_path() {
		$path = '';
		$uri  = wp_unslash( $_SERVER['REQUEST_URI'] ?? '' );
		if ( is_string( $uri ) ) {
			$path = untrailingslashit( rawurldecode( (string) wp_parse_url( str_replace( "\0", '', $uri ), PHP_URL_PATH ) ) );
			$site = untrailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
			$path = preg_replace( '#^' . preg_quote( $site, '#' ) . '#', '', $path );
		}
		return '' !== $path ? $path : '/';
	}

	public function get_request_path() {
		$uri = '';
		if ( isset( $_SERVER['REQUEST_URI'] ) ) {
			$uri = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) );
		}
		$path = untrailingslashit( (string) wp_parse_url( $uri, PHP_URL_PATH ) );
		$site = untrailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
		$path = preg_replace( '#^' . preg_quote( $site, '#' ) . '#', '', $path );
		return '' !== $path ? $path : '/';
	}

	public function serve_archive_file( $name ) {
		$archives = CX_Sidrena_Archive::instance();
		$file     = $archives->sanitize_archive_name( $name );
		if ( '' !== $file ) {
			$path = trailingslashit( $archives->get_archive_dir() ) . $file;
			if ( file_exists( $path ) && $archives->is_public( $file ) ) {
				CX_Sidrena_Feed_Files::instance()->send_public_file( $path, $file, strtolower( (string) pathinfo( $file, PATHINFO_EXTENSION ) ) );
				return;
			}
		}

		status_header( 404 );
		CX_Sidrena_Page_Cache::no_cache();
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo esc_html__( 'The requested price list is not in the archive.', 'cx-sidrena' );
		exit;
	}

	public function serve_archive_page() {
		$rows      = CX_Sidrena_Archive::instance()->public_files();
		$shop_name = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$title     = __( 'Price list archive', 'cx-sidrena' );

		$can_nocache = function_exists( 'nocache_headers' );
		if ( $can_nocache ) {
			nocache_headers();
		}
		CX_Sidrena_Page_Cache::no_cache();
		foreach ( array( 'Content-Type: text/html; charset=utf-8', 'X-Robots-Tag: noindex, follow' ) as $field ) {
			header( $field );
		}

		printf(
			'<!DOCTYPE html><html lang="hr"><head><meta charset="utf-8" /><meta name="viewport" content="width=device-width, initial-scale=1" /><title>%s</title>',
			esc_html( $title )
		);
		wp_register_style(
			'cx-sidrena-arhiva',
			CX_SIDRENA_URL . 'assets/css/archive.css',
			array(),
			CX_SIDRENA_VERSION
		);
		wp_print_styles( 'cx-sidrena-arhiva' );
		$up = '';
		if ( ! CX_Sidrena_Settings::instance()->is_b2b_only() ) {
			$up = sprintf(
				'<p class="archive-kicker"><a href="%1$s"><span aria-hidden="true">&larr; </span>%2$s</a></p>',
				esc_url( CX_Sidrena_Feed_Files::instance()->get_cjenik_url() ),
				esc_html__( 'Price list', 'cx-sidrena' )
			);
		}
		echo '</head><body><main>' . $up . '<h1>' . esc_html( $title ) . '</h1>';
		$daily = 'yes' === CX_Sidrena_Settings::instance()->get( 'daily_xml' );
		$each  = CX_Sidrena_Settings::instance()->is_multi_poslovnica() && ! CX_Sidrena_Settings::instance()->is_isti_cjenik();
		if ( $daily && $each ) {
			$intro = __( 'Current price lists, and those a newer one replaced in the last 15 days. A new file is made at each price change and every day after midnight, for each place of sale separately.', 'cx-sidrena' );
		} elseif ( $daily ) {
			$intro = __( 'Current price lists, and those a newer one replaced in the last 15 days. A new file is made at each price change and every day after midnight.', 'cx-sidrena' );
		} elseif ( $each ) {
			$intro = __( 'Current price lists, and those a newer one replaced in the last 15 days. A new file is made at each price change, for each place of sale separately.', 'cx-sidrena' );
		} else {
			$intro = __( 'Current price lists, and those a newer one replaced in the last 15 days. A new file is made at each price change.', 'cx-sidrena' );
		}
		echo '<p>' . esc_html( $shop_name ) . ' - ' . esc_html( $intro ) . '</p>';

		if ( empty( $rows ) && ( CX_Sidrena_Export::instance()->awaiting_bazna() || CX_Sidrena_Export::instance()->waiting_for_legal_id() ) ) {
			echo '<p class="empty">' . esc_html( __( 'The archive has no price lists yet.', 'cx-sidrena' ) . ' ' . CX_Sidrena_Export::not_published_message() ) . '</p>';
		} elseif ( empty( $rows ) ) {
			echo '<p class="empty">' . esc_html(
				$daily
					? __( 'The archive is still empty. The first price list will appear here after midnight or at the first price change.', 'cx-sidrena' )
					: __( 'The archive is still empty. The first price list will appear here at the first price change.', 'cx-sidrena' )
			) . '</p>';
		} elseif ( CX_Sidrena_Settings::instance()->is_multi_poslovnica() || $this->has_services_files( $rows ) ) {
			$this->render_archive_groups( $rows );
		} else {
			$this->render_archive_file_items( $rows );
		}

		printf(
			'<p class="back"><a href="%1$s">%2$s</a></p>%3$s</main></body></html>',
			esc_url( home_url( '/' ) ),
			esc_html(
				sprintf(
					__( 'Back to %s', 'cx-sidrena' ),
					$shop_name
				)
			),
			$this->brand_html()
		);
		exit;
	}

	public function cjenik_requested_oznaka() {
		$own = preg_match( '#^/' . preg_quote( CX_Sidrena_Export::CJENIK_SLUG, '#' ) . '/([A-Za-z0-9-]+)$#', $this->get_request_path(), $part );

		return $own ? CX_Sidrena_Settings::instance()->normalize_oznaka( $part[1] ) : $this->requested_oznaka();
	}

	public function webshop_oznaka() {
		$opts = CX_Sidrena_Settings::instance();
		$code = $opts->normalize_oznaka( $opts->get( 'file_oznaka', '001' ) );
		if ( '' === $code ) {
			$code = '001';
		}

		return $code;
	}

	public function webshop_label() {
		return __( 'Online shop', 'cx-sidrena' );
	}

	private function render_archive_file_items( $rows ) {
		$list = '';
		foreach ( $rows as $row ) {
			$dated = isset( $row['date'] ) ? $row['date'] : '';
			$made  = isset( $row['stamp'] ) ? (int) $row['stamp'] : CX_Sidrena_Archive::instance()->archive_date_timestamp( $dated );
			$when  = $made ? CX_Sidrena_Archive::legal_date( 'd.m.Y. H:i', $made ) : (string) $dated;
			$list .= sprintf(
				'<li><a href="%2$s">%1$s</a><span>%3$s</span></li>',
				esc_html( isset( $row['name'] ) ? (string) $row['name'] : '' ),
				esc_url( isset( $row['url'] ) ? (string) $row['url'] : '' ),
				esc_html( $when )
			);
		}
		echo '<ol>' . $list . '</ol>';
	}

	private function render_archive_groups( $rows ) {
		$store  = CX_Sidrena_Archive::instance();
		$ctx    = $store->owner_context();
		$groups = array();
		$usluge = array();
		foreach ( $rows as $row ) {
			$o     = $store->file_owner( isset( $row['name'] ) ? (string) $row['name'] : '', $ctx );
			$owner = 'legacy' === $o['owner'] || 'webshop' === $o['owner'] ? $o['owner'] : $o['owner'] . ':' . $o['code'];
			$key   = $owner;
			if ( 'legacy' !== $owner && 'usluga' === $o['vrsta'] ) {
				$usluge[ $owner ] = true;
				$key             .= '|usluga';
			}
			$groups[ $key ][] = $row;
		}

		$order = array( 'all:' . CX_Sidrena_Archive::ALL_PLACES, 'webshop' );
		foreach ( CX_Sidrena_Poslovnice::instance()->all() as $place ) {
			$order[] = 'place:' . $place['oznaka'];
		}
		$owners = array();
		foreach ( array_keys( $groups ) as $key ) {
			$owner = explode( '|', (string) $key, 2 )[0];
			if ( 'legacy' !== $owner ) {
				$owners[ $owner ] = true;
			}
			if ( 'legacy' !== $owner && ! in_array( $owner, $order, true ) ) {
				$order[] = $owner;
			}
		}
		array_push( $order, 'legacy' );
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
				if ( empty( $groups[ $key ] ) ) {
					continue;
				}
				$heading = $this->archive_group_heading( $owner, $seen );
				if ( isset( $usluge[ $owner ] ) && $one_place ) {
					$heading = $key === $owner ? __( 'Goods', 'cx-sidrena' ) : __( 'Services', 'cx-sidrena' );
				} elseif ( isset( $usluge[ $owner ] ) ) {
					$heading = sprintf( $key === $owner ? __( '%s - goods', 'cx-sidrena' ) : __( '%s - services', 'cx-sidrena' ), $heading );
				}
				echo '<h2>' . CX_Sidrena_Feed_Files::instance()->text_html( $heading, true ) . '</h2>';
				$this->render_archive_file_items( $groups[ $key ] );
			}
		}
	}

	private function has_services_files( $rows ) {
		$store = CX_Sidrena_Archive::instance();
		foreach ( $rows as $row ) {
			$parts = $store->parse_name( isset( $row['name'] ) ? (string) $row['name'] : '' );
			if ( null !== $parts && 'usluga' === $parts['vrsta'] ) {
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
		$own = $this->webshop_oznaka();
		if ( 'webshop' === $owner ) {
			return $seen['collision'] ? sprintf(  __( '%s (webshop)', 'cx-sidrena' ), $own ) : $own;
		}

		list( $kind, $code ) = explode( ':', $owner, 2 );
		$place               = CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $code );
		if ( ! is_array( $place ) ) {
			return $code;
		}
		$name = trim( (string) ( $place['naziv'] ?? '' ) );
		if ( 'oznaka' === $kind && '' !== $name ) {
			return sprintf( __( '%1$s (webshop or %2$s)', 'cx-sidrena' ), $code, $name );
		}
		if ( 'oznaka' === $kind ) {
			return sprintf( __( '%s (webshop or place of sale)', 'cx-sidrena' ), $code );
		}
		if ( '' === $name && ( $code === $own || isset( $seen['neutral'][ $code ] ) ) ) {
			return sprintf( __( '%s (place of sale)', 'cx-sidrena' ), $code );
		}

		return $this->outlet_label( $place );
	}

	private function cjenik_page_written( $oznaka ) {
		$path = CX_Sidrena_Feed_Files::instance()->get_cjenik_html_path( $oznaka );

		return '' !== $path && is_readable( $path ) && filesize( $path ) > 0;
	}

	public function serve_cjenik_page() {
		$opts  = CX_Sidrena_Settings::instance();
		$code  = $this->served_oznaka( $this->cjenik_requested_oznaka() );
		$one   = $opts->is_isti_cjenik();
		$place = '' === $code ? null : CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $code );

		if ( '' !== $code && ! is_array( $place ) ) {
			$this->serve_cjenik_empty_page();
			return;
		}
		if ( is_array( $place ) && ! CX_Sidrena_Poslovnice::instance()->has_offer( $place ) ) {
			status_header( 404 );
			$this->serve_cjenik_empty_page( __( 'This place of sale has no products in its price list yet.', 'cx-sidrena' ) );
			return;
		}

		$snap = null;
		if ( $this->cjenik_page_written( $code ) ) {
			$this->freshen_for_reader();
			$snap = CX_Sidrena_Feed_Files::instance()->read_cjenik_snapshot( $code );
		}
		if ( null === $snap ) {
			$this->schedule_public_rebuild();
			$this->serve_cjenik_pending_page();
			return;
		}

		$count      = (int) $snap['count'];
		$shop_name  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$title      = __( 'Price list', 'cx-sidrena' );
		$scope_name = is_array( $place ) ? $this->outlet_label( $place ) : ( $opts->is_multi_poslovnica() && ! $one ? $this->webshop_label() : '' );
		$button     = 'csv' === CX_Sidrena_Feed_Files::instance()->export_format() ? __( 'Download CSV', 'cx-sidrena' ) : __( 'Download XML', 'cx-sidrena' );
		$built      = CX_Sidrena_Export::instance()->get_public_meta();
		if ( '' !== $code && isset( $built['outlets'][ $code ] ) && is_array( $built['outlets'][ $code ] ) ) {
			$built = $built['outlets'][ $code ];
		}
		$moment = ! empty( $built['published'] ) ? (int) $built['published'] : ( ! empty( $built['generated'] ) ? (int) $built['generated'] : 0 );
		$when   = $moment ? CX_Sidrena_Archive::legal_date( 'd.m.Y. H:i', $moment ) : CX_Sidrena_Archive::legal_date( 'd.m.Y.' );

		header( 'Content-Type: text/html; charset=utf-8' );
		nocache_headers();
		CX_Sidrena_Page_Cache::no_cache();

		printf(
			'<!DOCTYPE html><html lang="hr"><head><meta charset="utf-8" /><meta name="viewport" content="width=device-width, initial-scale=1" /><title>%1$s</title><meta name="description" content="%2$s" />',
			esc_html( $shop_name . ' - ' . $title ),
			esc_attr( sprintf(  __( '%s: current price list with bazna cijena', 'cx-sidrena' ), $shop_name ) )
		);
		wp_register_style(
			'cx-sidrena-cjenik',
			CX_SIDRENA_URL . 'assets/css/cjenik.css',
			array(),
			CX_SIDRENA_VERSION
		);
		wp_print_styles( 'cx-sidrena-cjenik' );
		echo '</head><body><main><header class="cjenik-hero">';
		$this->render_kicker_link( home_url( '/' ), $shop_name );

		$hero = '<h1>' . esc_html( $title ) . '</h1>';
		if ( '' !== $scope_name ) {
			$hero .= '<p>' . CX_Sidrena_Feed_Files::instance()->text_html( $scope_name, true ) . '</p>';
		}
		if ( ! is_array( $place ) || CX_Sidrena_Poslovnice::instance()->has_rows( $place ) ) {
			$hero .= sprintf(
				'<p class="cjenik-meta">%s</p>',
				esc_html(
					sprintf(
						__( 'Updated %1$s · Items: %2$d', 'cx-sidrena' ),
						$when,
						$count
					)
				)
			);
		}
		echo $hero . '<div class="cjenik-actions">';
		$this->render_cjenik_downloads( $code, $button );
		printf( '<a class="cjenik-btn cjenik-btn--ghost" href="%s">%s</a>', esc_url( CX_Sidrena_Feed_Files::instance()->get_archive_url() ), esc_html__( 'Archive', 'cx-sidrena' ) );
		$this->render_cjenik_scope_links( $code );
		echo '</div>' . $this->brand_html();
		printf(
			'</header>%1$s<p class="back"><a href="%2$s">%3$s</a></p></main>',
			str_replace( CX_Sidrena_Export::CJENIK_DOM_TOKEN, 'sidrena-cjenik-1', $snap['html'] ),
			esc_url( home_url( '/' ) ),
			esc_html(
				sprintf(
					__( 'Back to %s', 'cx-sidrena' ),
					$shop_name
				)
			)
		);
		CX_Sidrena_Frontend::print_cjenik_search_script();
		CX_Sidrena_Frontend::print_cjenik_fit_script();
		echo '</body></html>';
		exit;
	}

	private function render_kicker_link( $url, $shop ) {
		$label = '' !== trim( $shop ) ? $shop : (string) wp_parse_url( $url, PHP_URL_HOST );
		echo '<p class="cjenik-kicker"><a href="' . esc_url( $url ) . '" aria-label="' . esc_attr(
			sprintf(
				__( 'Back to %s', 'cx-sidrena' ),
				$label
			)
		) . '"><span aria-hidden="true">&larr; </span>' . esc_html( $label ) . '</a></p>';
	}

	private function outlet_label( $place ) {
		$label = trim( isset( $place['naziv'] ) ? (string) $place['naziv'] : '' );
		if ( '' === $label && isset( $place['oznaka'] ) ) {
			$label = (string) $place['oznaka'];
		}

		return $label;
	}

	private function render_cjenik_downloads( $code, $button ) {
		$opts = CX_Sidrena_Settings::instance();
		if ( ! $opts->is_multi_poslovnica() || $opts->is_isti_cjenik() ) {
			$this->render_scope_downloads( '', $button, '' );
			return;
		}

		if ( '' !== $code ) {
			$place = CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $code );
			if ( ! is_array( $place ) ) {
				$this->render_scope_downloads( $code, $button, ' - ' . $code );
			} elseif ( CX_Sidrena_Poslovnice::instance()->has_rows( $place ) ) {
				$this->render_scope_downloads( $code, $button, ' - ' . $this->outlet_label( $place ) );
			}
			return;
		}

		$this->render_scope_downloads( '', $button, ' - ' . $this->webshop_label() );
		foreach ( CX_Sidrena_Poslovnice::instance()->with_products() as $place ) {
			$this->render_scope_downloads( $place['oznaka'], $button, ' - ' . $this->outlet_label( $place ) );
		}
	}

	public function scope_has_both( $oznaka ) {
		$built = $this->scope_meta( $oznaka );
		if ( ! isset( $built['vrste']['usluga'], $built['vrste']['proizvod'] ) ) {
			return false;
		}
		return ! isset( $built['main'] ) || 'usluga' !== $built['main'];
	}

	private function render_scope_downloads( $oznaka, $feed_lbl, $suffix ) {
		$feeds = CX_Sidrena_Feed_Files::instance();
		if ( ! $this->scope_has_both( $oznaka ) ) {
			echo '<a class="cjenik-btn" href="' . esc_url( $feeds->get_public_url( '', $oznaka ) ) . '">' . $feeds->text_html( $feed_lbl . $suffix, true ) . '</a>';
			return;
		}

		$csv   = 'csv' === $feeds->export_format();
		$goods = $csv ? __( 'Download goods CSV', 'cx-sidrena' ) : __( 'Download goods XML', 'cx-sidrena' );
		$serv  = $csv ? __( 'Download services CSV', 'cx-sidrena' ) : __( 'Download services XML', 'cx-sidrena' );
		echo '<a class="cjenik-btn" href="' . esc_url( $feeds->get_public_url( '', $oznaka ) ) . '">' . $feeds->text_html( $goods . $suffix, true ) . '</a>';
		echo '<a class="cjenik-btn" href="' . esc_url( $feeds->get_public_url( '', $oznaka, 'usluga' ) ) . '">' . $feeds->text_html( $serv . $suffix, true ) . '</a>';
	}

	private function render_cjenik_scope_links( $here ) {
		$opts = CX_Sidrena_Settings::instance();
		if ( $opts->is_multi_poslovnica() && ! $opts->is_isti_cjenik() ) {
			$feed = CX_Sidrena_Feed_Files::instance();
			if ( '' !== $here ) {
				printf( '<a class="cjenik-btn cjenik-btn--ghost" href="%s">%s</a>', esc_url( $feed->get_cjenik_url() ), esc_html( $this->webshop_label() ) );
			}
			foreach ( CX_Sidrena_Poslovnice::instance()->with_pages() as $place ) {
				if ( $here !== $place['oznaka'] ) {
					printf( '<a class="cjenik-btn cjenik-btn--ghost" href="%s">%s</a>', esc_url( $feed->get_cjenik_url( $place['oznaka'] ) ), $feed->text_html( $this->outlet_label( $place ), true ) );
				}
			}
		}
	}

	public function serve_cjenik_empty_page( $message = '' ) {
		$shop_name = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$title     = __( 'Price list', 'cx-sidrena' );

		header( 'Content-Type: text/html; charset=utf-8' );
		nocache_headers();
		CX_Sidrena_Page_Cache::no_cache();

		printf(
			'<!DOCTYPE html><html lang="hr"><head><meta charset="utf-8" /><meta name="viewport" content="width=device-width, initial-scale=1" /><title>%s</title>',
			esc_html( $shop_name . ' - ' . $title )
		);
		wp_register_style(
			'cx-sidrena-cjenik',
			CX_SIDRENA_URL . 'assets/css/cjenik.css',
			array(),
			CX_SIDRENA_VERSION
		);
		wp_print_styles( 'cx-sidrena-cjenik' );
		printf( '</head><body><main class="cjenik-note"><h1>%s</h1>', esc_html( $title ) );
		printf(
			'<p class="empty">%s</p>',
			esc_html( '' === $message ? __( 'There is nothing in this price list.', 'cx-sidrena' ) : $message )
		);
		printf(
			'<p class="back"><a href="%1$s">%2$s</a></p>%3$s</main></body></html>',
			esc_url( CX_Sidrena_Feed_Files::instance()->get_cjenik_url() ),
			esc_html__( 'Price list', 'cx-sidrena' ),
			$this->brand_html()
		);
		exit;
	}

	public function serve_cjenik_pending_page() {
		$shop_name = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$title     = __( 'Price list', 'cx-sidrena' );
		if ( CX_Sidrena_Export::instance()->awaiting_bazna() || CX_Sidrena_Export::instance()->waiting_for_legal_id() ) {
			$text = CX_Sidrena_Export::not_published_message();
		} else {
			$text = __( 'The price list is being prepared. Check back in a few minutes.', 'cx-sidrena' );
		}

		foreach ( array( 'Content-Type: text/html; charset=utf-8', 'Cache-Control: no-store' ) as $field ) {
			header( $field );
		}
		CX_Sidrena_Page_Cache::no_cache();

		printf(
			'<!DOCTYPE html><html lang="hr"><head><meta charset="utf-8" /><meta name="viewport" content="width=device-width, initial-scale=1" /><title>%s</title>',
			esc_html( $shop_name . ' - ' . $title )
		);
		wp_register_style(
			'cx-sidrena-cjenik',
			CX_SIDRENA_URL . 'assets/css/cjenik.css',
			array(),
			CX_SIDRENA_VERSION
		);
		wp_print_styles( 'cx-sidrena-cjenik' );
		printf(
			'</head><body><main class="cjenik-note"><h1>%1$s</h1><p>%2$s</p>',
			esc_html( $title ),
			esc_html( $text )
		);
		printf(
			'<p><a href="%1$s">%2$s</a></p>%3$s</main></body></html>',
			esc_url( home_url( '/' ) ),
			esc_html(
				sprintf(
					__( 'Back to %s', 'cx-sidrena' ),
					$shop_name
				)
			),
			$this->brand_html()
		);
		exit;
	}

	private function brand_html() {
		$img = CX_SIDRENA_URL . 'assets/images/';

		return sprintf(
			'<a class="cjenik-brand" href="%1$s"><picture><source srcset="%2$s" media="(prefers-color-scheme: dark)" /><img src="%3$s" alt="Cx-sidrena" width="129" height="34" /></picture><span>sidrena.cx-core.com</span></a>',
			esc_url( 'https://sidrena.cx-core.com/' ),
			esc_url( $img . 'cx-sidrena-logo-tamno.svg' ),
			esc_url( $img . 'cx-sidrena-logo.svg' )
		);
	}
}
