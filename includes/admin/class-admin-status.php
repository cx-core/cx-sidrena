<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Admin_Status {

	const PER_PAGE         = 50;
	const TAKEOVER_SEEN    = 'cx_sidrena_takeover_seen';
	const ISSUES_URL       = 'https://github.com/cx-core/cx-sidrena/issues/new';
	const BUG_TEMPLATE     = 'bug_report.yml';
	const FEATURE_TEMPLATE = 'feature_request.yml';
	const ENV_FIELD        = 'environment';
	const MAIL             = 'sidrena@cx-core.com';
	const TWO_CAT_OK       = 'cx_sidrena_two_cat_ok';
	const NONCE            = 'cx_sidrena_status';

	const SEEN_DISPLAY = 'cx_sidrena_seen_display';

	const DISPLAY_WIDTHS = array( 1280, 390 );

	const DISPLAY_TTL = 7 * DAY_IN_SECONDS;

	const DEADLINE_HOUR = 11;

	const FIRST_BUILD_LATE = 20 * MINUTE_IN_SECONDS;

	private static $instance = null;

	private $scan = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		add_action( 'admin_init', array( $this, 'handle_actions' ) );
		add_filter( 'plugin_row_meta', array( $this, 'plugin_row_meta' ), 10, 2 );
		add_action( 'wp_ajax_cx_sidrena_status_fill', array( $this, 'ajax_fill' ) );
		add_action( 'wp_ajax_cx_sidrena_status_progress', array( $this, 'ajax_progress' ) );
		add_action( 'wp_ajax_cx_sidrena_two_cat_ok', array( $this, 'ajax_two_cat_ok' ) );
		add_action( 'wp_ajax_cx_sidrena_display_seen', array( $this, 'ajax_display_seen' ) );
	}

	public static function url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => 'sidrena-cijena', 'tab' => 'status' ), $args ), admin_url( 'admin.php' ) );
	}

	public function handle_actions() {
		if ( ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			return;
		}

		if ( isset( $_POST['cx_sidrena_status_action'] ) && 'update_now' === $_POST['cx_sidrena_status_action'] ) {
			check_admin_referer( 'cx_sidrena_update_now', 'cx_sidrena_status_nonce' );
			$front = CX_Sidrena_Export::front_build_url( self::url(), 'cx_updated' );
			if ( '' !== $front ) {
				wp_safe_redirect( $front );
				exit;
			}
			wp_safe_redirect( add_query_arg( 'cx_updated', CX_Sidrena_Export::instance()->owner_build(), self::url() ) );
			exit;
		}

		if ( isset( $_GET['cx_sidrena_takeover_seen'] ) ) {
			check_admin_referer( 'cx_sidrena_takeover_seen' );
			$done = get_option( 'cx_sidrena_migrated', array() );
			update_option( self::TAKEOVER_SEEN, is_array( $done ) && isset( $done['at'] ) ? (int) $done['at'] : 1, false );
			wp_safe_redirect( self::url() );
			exit;
		}
	}

	public function scan() {
		if ( null !== $this->scan ) {
			return $this->scan;
		}

		global $wpdb;
		$ref_txt = (string) CX_Sidrena_Settings::instance()->get( 'default_date' );
		$ref     = DateTime::createFromFormat( '!d.m.Y', rtrim( trim( $ref_txt ), '.' ), wp_timezone() );
		$ref_end = $ref ? ( clone $ref )->modify( '+1 day' )->format( 'Y-m-d H:i:s' ) : '1970-01-01 00:00:00';

		$skip_types = "SELECT tr.object_id FROM {$wpdb->term_relationships} tr
			JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_type'
			JOIN {$wpdb->terms} t ON t.term_id = tt.term_id AND t.slug IN ('variable','grouped')";
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_type, p.post_parent, p.post_date, p.post_title,
					pr.meta_value AS bazna, dt.meta_value AS datum, rp.meta_value AS redovna
				FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->posts} par ON par.ID = p.post_parent
				LEFT JOIN {$wpdb->postmeta} pr ON pr.post_id = p.ID AND pr.meta_key = %s
				LEFT JOIN {$wpdb->postmeta} dt ON dt.post_id = p.ID AND dt.meta_key = %s
				LEFT JOIN {$wpdb->postmeta} rp ON rp.post_id = p.ID AND rp.meta_key = '_regular_price'
				WHERE p.post_status = 'publish'
				AND ( ( p.post_type = 'product' AND p.ID NOT IN ( $skip_types ) )
					OR ( p.post_type = 'product_variation' AND par.post_status = 'publish' ) )
				ORDER BY p.ID",
				CX_SIDRENA_META_PRICE,
				CX_SIDRENA_META_DATE
			)
		);

		$out = array( 'total' => 0, 'with' => 0, 'missing' => array(), 'late' => array(), 'n30_reminder' => array(), 'on_sale' => 0, 'rows' => array() );
		$by_rule = class_exists( 'CX_Sidrena_Dates' ) && method_exists( 'CX_Sidrena_Dates', 'rule_date' );
		$dated   = array();
		foreach ( (array) $rows as $r ) {
			if ( '' !== trim( (string) $r->redovna ) && '' !== trim( (string) $r->bazna ) && '' !== trim( (string) $r->datum ) ) {
				$dated[] = $r;
			}
		}
		if ( $by_rule && $dated ) {
			$ids = array_map( 'intval', wp_list_pluck( $dated, 'ID' ) );
			$all = array_values( array_unique( array_merge( $ids, array_map( 'intval', array_filter( wp_list_pluck( $dated, 'post_parent' ) ) ) ) ) );
			_prime_post_caches( $all, false, false );
			update_object_term_cache( $all, array( 'product', 'product_variation' ) );
		}
		foreach ( (array) $rows as $r ) {
			if ( '' === trim( (string) $r->redovna ) ) {
				continue;
			}
			$id                  = (int) $r->ID;
			$out['rows'][ $id ]  = $r;
			$out['total']++;
			if ( '' === trim( (string) $r->bazna ) ) {
				$out['missing'][] = $id;
				continue;
			}
			$out['with']++;
			$own = trim( (string) $r->datum );
			if ( '' !== $own && $by_rule && function_exists( 'cx_sidrena_check_parse_date' ) ) {
				$own_date  = cx_sidrena_check_parse_date( $own );
				$rule_date = cx_sidrena_check_parse_date( (string) CX_Sidrena_Dates::rule_date( $id ) );
				if ( null === $own_date || ( null !== $rule_date && $own_date > $rule_date ) ) {
					$out['late'][] = $id;
				}
			} elseif ( '' !== $own && $r->post_date < $ref_end && function_exists( 'cx_sidrena_check_parse_date' ) ) {
				$own_date = cx_sidrena_check_parse_date( $own );
				if ( null === $own_date || $own_date > $ref ) {
					$out['late'][] = $id;
				}
			}
		}

		if ( function_exists( 'wc_get_product_ids_on_sale' ) && function_exists( 'cx_sidrena_n30_prior' ) ) {
			$remind = class_exists( 'CX_Sidrena_Compat' ) && ! CX_Sidrena_Compat::lowest_price_plugin_active();
			$parent = 0;
			foreach ( wc_get_product_ids_on_sale() as $sid ) {
				$sid = (int) $sid;
				if ( ! isset( $out['rows'][ $sid ] ) ) {
					continue;
				}
				$of = (int) $out['rows'][ $sid ]->post_parent;
				if ( $parent && $of !== $parent ) {
					self::forget_meta( $parent );
				}
				$parent  = $of;
				$product = wc_get_product( $sid );
				if ( $product && $product->is_on_sale() ) {
					$out['on_sale']++;
					$low = $remind ? (string) cx_sidrena_n30_prior( $product ) : '';
					if ( '' !== $low && (float) $product->get_sale_price() >= (float) $low ) {
						$out['n30_reminder'][] = $sid;
					}
				}
				self::forget_meta( $sid );
			}
			if ( $parent ) {
				self::forget_meta( $parent );
			}
		}

		$out['two_cat'] = array();
		if ( class_exists( 'CX_Sidrena_Dates' ) && method_exists( 'CX_Sidrena_Dates', 'two_categories' ) ) {
			$two            = CX_Sidrena_Dates::two_categories( 1, PHP_INT_MAX );
			$out['two_cat'] = array_values( array_diff( array_map( 'intval', $two['ids'] ), self::two_cat_kept() ) );
		}

		$this->scan = $out;

		return $out;
	}

	public static function two_cat_kept() {
		$ids = get_option( self::TWO_CAT_OK, array() );

		return is_array( $ids ) ? array_map( 'intval', $ids ) : array();
	}

	private static function forget_meta( $id ) {
		wp_cache_delete( (int) $id, 'post_meta' );
	}

	public function fill_ready() {
		return class_exists( 'CX_Sidrena_Fill' ) && class_exists( 'CX_Sidrena_Dates' ) && CX_Sidrena_Dates::dates_saved();
	}

	public function running_fill() {
		return class_exists( 'CX_Sidrena_Fill' ) ? CX_Sidrena_Fill::current() : null;
	}

	private function ajax_guard() {
		if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) || ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			wp_send_json_error( array( 'code' => 'forbidden', 'message' => __( 'You are not allowed to do this.', 'cx-sidrena' ) ), 403 );
		}
	}

	private function job_out( array $job ) {
		if ( ! empty( $job['finished'] ) ) {
			$n = isset( $job['result']['updated'] ) ? (int) $job['result']['updated'] : 0;
			$job['message'] = sprintf( __( 'Bazna cijena set from the regular price. Products and variations: %d.', 'cx-sidrena' ), $n );
		}

		return $job;
	}

	public function ajax_fill() {
		$this->ajax_guard();
		if ( ! $this->fill_ready() ) {
			wp_send_json_error( array( 'code' => 'dates_not_saved', 'message' => __( 'Save Dates in Settings first. They set each product\'s date.', 'cx-sidrena' ) ) );
		}
		$all  = isset( $_POST['all'] ) && '1' === $_POST['all'];
		$ids  = isset( $_POST['ids'] ) ? array_filter( array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_POST['ids'] ) ) ) ) ) : array();
		$name = isset( $_POST['confirmed_by'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['confirmed_by'] ) ) ) : '';
		$ok   = isset( $_POST['consent'] ) && '1' === $_POST['consent'];
		if ( '' === $name ) {
			wp_send_json_error( array( 'code' => 'no_name', 'message' => __( 'Enter the name of who confirmed.', 'cx-sidrena' ) ) );
		}
		if ( ! $ok ) {
			wp_send_json_error( array( 'code' => 'no_consent', 'message' => __( 'Tick the confirmation.', 'cx-sidrena' ) ) );
		}
		if ( ! $all && ! $ids ) {
			wp_send_json_error( array( 'code' => 'nothing', 'message' => __( 'Nothing to fill: these products already have a bazna cijena.', 'cx-sidrena' ) ) );
		}
		$job = CX_Sidrena_Fill::start(
			$all ? 'all' : $ids,
			array(
				'confirmed_by' => $name,
				'confirmed_on' => wp_date( 'Y-m-d' ),
				'consent'      => CX_Sidrena_Fill::consent_text(),
			)
		);
		if ( is_wp_error( $job ) ) {
			wp_send_json_error( array( 'code' => $job->get_error_code(), 'message' => $job->get_error_message() ) );
		}
		wp_send_json_success( $this->job_out( $job ) );
	}

	public function ajax_progress() {
		$this->ajax_guard();
		$id  = isset( $_POST['job'] ) ? sanitize_text_field( wp_unslash( $_POST['job'] ) ) : '';
		$job = class_exists( 'CX_Sidrena_Fill' ) ? CX_Sidrena_Fill::progress( $id ) : null;
		if ( ! $job ) {
			wp_send_json_error( array( 'code' => 'not_found', 'message' => __( 'This fill is not running any more. Reload the page.', 'cx-sidrena' ) ) );
		}
		wp_send_json_success( $this->job_out( $job ) );
	}

	public function ajax_two_cat_ok() {
		$this->ajax_guard();
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		if ( $id && 'product' === get_post_type( $id ) ) {
			$kept = self::two_cat_kept();
			if ( ! in_array( $id, $kept, true ) ) {
				$kept[] = $id;
				update_option( self::TWO_CAT_OK, $kept, false );
			}
		}
		wp_send_json_success( array( 'id' => $id ) );
	}

	public function problems() {
		$s    = $this->scan();
		$list = array();
		foreach ( array( 'missing', 'two_cat', 'late', 'n30_reminder' ) as $kind ) {
			foreach ( $s[ $kind ] as $id ) {
				$list[] = array( 'id' => $id, 'problem' => $kind );
			}
		}

		return $list;
	}

	public function attention_product_ids() {
		$s   = $this->scan();
		$ids = array();
		foreach ( $this->problems() as $p ) {
			$r      = isset( $s['rows'][ $p['id'] ] ) ? $s['rows'][ $p['id'] ] : null;
			$parent = $r && 'product_variation' === $r->post_type ? (int) $r->post_parent : (int) $p['id'];
			$ids[ $parent ] = true;
		}

		return array_keys( $ids );
	}

	public function attention_count() {
		$ids = array();
		foreach ( $this->problems() as $p ) {
			$ids[ $p['id'] ] = true;
		}

		return count( $ids );
	}

	public static function problem_text( $kind ) {
		switch ( $kind ) {
			case 'missing':
				return __( 'No bazna cijena', 'cx-sidrena' );
			case 'two_cat':
				return __( 'Two categories, two dates: using the earlier one.', 'cx-sidrena' );
			case 'late':
				return __( 'Bazna cijena date is later than expected', 'cx-sidrena' );
			default:
				return __( 'The sale price is not lower than the lowest price in the 30 days before the sale. Customers see it as a sale. If it is not a reduction, enter it as the regular price.', 'cx-sidrena' );
		}
	}

	public function feed_time() {
		$meta = CX_Sidrena_Export::instance()->get_public_meta();
		if ( is_array( $meta ) && ! empty( $meta['generated'] ) ) {
			return (int) $meta['generated'];
		}

		$dir = CX_Sidrena_Feed_Files::instance()->get_public_dir();
		if ( '' === $dir ) {
			return 0;
		}
		$dir   = trailingslashit( $dir );
		$files = array_merge( glob( $dir . '*.xml' ) ?: array(), glob( $dir . '*.csv' ) ?: array() );
		$files = array_filter( $files, function ( $f ) { return false === strpos( basename( $f ), 'arhiv' ); } );

		return $files ? (int) max( array_map( 'filemtime', $files ) ) : 0;
	}

	public function red_reason( $now = null ) {
		$s = $this->scan();
		if ( $s['with'] < 1 || 'yes' !== CX_Sidrena_Settings::instance()->get( 'daily_xml' ) || CX_Sidrena_Settings::instance()->is_b2b_only() ) {
			return null;
		}
		if ( CX_Sidrena_Export::instance()->waiting_for_legal_id() ) {
			return null;
		}

		$tz   = CX_Sidrena_Archive::legal_timezone();
		$now  = $now instanceof DateTimeImmutable ? $now->setTimezone( $tz ) : new DateTimeImmutable( 'now', $tz );
		$run  = $now->setTime( CX_Sidrena_Export::DAILY_HOUR, CX_Sidrena_Export::DAILY_MINUTE );
		$due  = $run->setTime( self::DEADLINE_HOUR, 0 );
		$feed = $this->feed_time();
		if ( $now < $due || $feed >= $run->getTimestamp() ) {
			return null;
		}
		if ( $this->first_build_time( $now->getTimestamp() ) > 0 ) {
			return null;
		}

		return __( 'Scheduled tasks did not run.', 'cx-sidrena' );
	}

	public function cron_late( $now = null ) {
		if ( CX_Sidrena_Settings::instance()->is_b2b_only() || $this->scan()['with'] < 1 ) {
			return null;
		}

		return CX_Sidrena_Cron_Watch::late( $now );
	}

	public function first_build_time( $now = null ) {
		$now    = null === $now ? time() : (int) $now;
		$export = CX_Sidrena_Export::instance();
		if ( $export->ever_published() || (int) get_option( CX_Sidrena_Export::RETRY_OPTION, 0 ) > 0 ) {
			return 0;
		}
		if ( $export->rebuild_running() ) {
			return $now;
		}
		$queued = (int) wp_next_scheduled( CX_Sidrena_Export::GENERATE_HOOK );
		if ( $queued < 1 || $queued < $now - self::FIRST_BUILD_LATE ) {
			return 0;
		}

		return max( $queued, $now );
	}

	public function address_missing() {
		if ( '' !== trim( (string) CX_Sidrena_Settings::instance()->get( 'file_adresa', '' ) ) ) {
			return false;
		}
		foreach ( array( 'woocommerce_store_address', 'woocommerce_store_address_2', 'woocommerce_store_postcode', 'woocommerce_store_city' ) as $key ) {
			if ( '' !== trim( (string) get_option( $key, '' ) ) ) {
				return false;
			}
		}

		return true;
	}

	public function own_badge_theme() {
		return class_exists( 'CX_Sidrena_Badge' ) && 'own' === CX_Sidrena_Badge::seen_theme_mode() && 'hide' !== CX_Sidrena_Badge::mode();
	}

	public function takeover() {
		$done = get_option( 'cx_sidrena_migrated', array() );
		if ( ! is_array( $done ) || ! empty( $done['fresh'] ) || ( empty( $done['options'] ) && empty( $done['files'] ) && empty( $done['off'] ) ) ) {
			return null;
		}
		if ( (int) get_option( self::TAKEOVER_SEEN, 0 ) === (int) ( isset( $done['at'] ) ? $done['at'] : 1 ) ) {
			return null;
		}

		return $done;
	}

	public static function environment( $sep = "\n" ) {
		$theme = wp_get_theme();
		$lines = array(
			'CX Sidrena ' . CX_SIDRENA_VERSION,
			'WordPress ' . get_bloginfo( 'version' ),
			'WooCommerce ' . ( defined( 'WC_VERSION' ) ? WC_VERSION : '-' ),
			'PHP ' . PHP_VERSION,
			'Theme ' . $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ),
		);
		if ( $theme->parent() ) {
			$lines[] = 'Parent theme ' . $theme->parent()->get( 'Name' ) . ' ' . $theme->parent()->get( 'Version' );
		}

		return implode( $sep, $lines );
	}

	public static function report_links() {
		$env  = self::environment( ', ' );
		$mail = self::environment();

		return array(
			'bug'     => array(
				'url'   => self::ISSUES_URL . '?template=' . self::BUG_TEMPLATE . '&' . self::ENV_FIELD . '=' . rawurlencode( $env ),
				'label' => __( 'Report a bug', 'cx-sidrena' ),
			),
			'feature' => array(
				'url'   => self::ISSUES_URL . '?template=' . self::FEATURE_TEMPLATE . '&' . self::ENV_FIELD . '=' . rawurlencode( $env ),
				'label' => __( 'Suggest a feature', 'cx-sidrena' ),
			),
			'mail'    => array(
				'url'   => 'mailto:' . self::MAIL . '?subject=' . rawurlencode( 'CX Sidrena' ) . '&body=' . rawurlencode( "\n\n" . $mail ),
				'label' => __( 'Email us', 'cx-sidrena' ),
			),
		);
	}

	public function plugin_row_meta( $links, $file ) {
		if ( plugin_basename( CX_SIDRENA_FILE ) !== $file ) {
			return $links;
		}

		foreach ( self::report_links() as $link ) {
			$links[] = '<a href="' . esc_url( $link['url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $link['label'] ) . '</a>';
		}

		return $links;
	}

	private function item( $id ) {
		$s   = $this->scan();
		$r   = isset( $s['rows'][ $id ] ) ? $s['rows'][ $id ] : null;
		$pid = $r && (int) $r->post_parent ? (int) $r->post_parent : $id;
		$name = $r ? (string) $r->post_title : ( '' !== (string) get_post_field( 'post_title', $id ) ? (string) get_post_field( 'post_title', $id ) : '#' . $id );
		if ( $r && 'product_variation' === $r->post_type ) {
			$v    = wc_get_product( $id );
			$name = $v ? wp_strip_all_tags( $v->get_name() ) : $name;
		}

		return array( 'name' => $name, 'edit' => (string) get_edit_post_link( $pid, 'raw' ) );
	}

	public function render() {
		$status  = $this;
		$display = $this->display_state();
		if ( $display ) {
			$this->enqueue_display_check( $display );
		}
		include CX_SIDRENA_PATH . 'includes/admin/tab-status.php';
	}

	public function display_target() {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return null;
		}
		$pick = null;
		$args = array(
			'post_status'    => 'publish',
			'posts_per_page' => 40,
			'fields'         => 'ids',
			'has_password'   => false,
			'orderby'        => 'ID',
			'order'          => 'DESC',
			'no_found_rows'  => true,
			'meta_query'     => array( array( 'key' => CX_SIDRENA_META_PRICE, 'value' => '', 'compare' => '!=' ) ),
		);
		$ids  = get_posts( array_merge( $args, array( 'post_type' => 'product', 'tax_query' => array( array( 'taxonomy' => 'product_type', 'field' => 'slug', 'terms' => array( 'simple' ) ) ) ) ) );
		$front = class_exists( 'CX_Sidrena_Frontend' ) ? CX_Sidrena_Frontend::instance() : null;
		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product || ! $product->is_visible() || '' === (string) $product->get_price() ) {
				continue;
			}
			$state = $front ? $front->sale_state( $product ) : null;
			if ( $state && 'sale' === $state['kind'] ) {
				return array( 'id' => (int) $id, 'url' => (string) get_permalink( $id ), 'sale' => true );
			}
			if ( null === $pick ) {
				$pick = array( 'id' => (int) $id, 'url' => (string) get_permalink( $id ), 'sale' => false );
			}
		}
		if ( null === $pick && $front ) {
			$tried = array();
			foreach ( get_posts( array_merge( $args, array( 'post_type' => 'product_variation' ) ) ) as $vid ) {
				$parent = wp_get_post_parent_id( $vid );
				if ( ! $parent || isset( $tried[ $parent ] ) ) {
					continue;
				}
				$tried[ $parent ] = true;
				$p                = wc_get_product( $parent );
				if ( $p && 'publish' === get_post_status( $parent ) && $p->is_visible() && '' === (string) get_post_field( 'post_password', $parent )
					&& '' !== $front->get_html_for_product( $p ) ) {
					$pick = array( 'id' => (int) $parent, 'url' => (string) get_permalink( $parent ), 'sale' => false );
					break;
				}
			}
		}

		return $pick;
	}

	private function display_context() {
		$theme  = wp_get_theme();
		$parent = $theme->parent();

		return array(
			'theme'         => (string) get_stylesheet(),
			'template'      => (string) get_template(),
			'theme_version' => (string) $theme->get( 'Version' ) . ( $parent ? '/' . (string) $parent->get( 'Version' ) : '' ),
			'plugin'        => (string) CX_SIDRENA_VERSION,
		);
	}

	public static function display_missed( array $widths, $line ) {
		$out = array();
		foreach ( self::DISPLAY_WIDTHS as $w ) {
			$r = isset( $widths[ $w ] ) && is_array( $widths[ $w ] ) ? $widths[ $w ] : null;
			if ( ! $r ) {
				continue;
			}
			if ( ( $line && empty( $r['line'] ) ) || ( ! empty( $r['caption'] ) && false === $r['struck'] ) ) {
				$out[] = $w;
			}
		}

		return $out;
	}

	public static function display_seen( array $widths, array $missed ) {
		if ( $missed ) {
			return false;
		}
		foreach ( self::DISPLAY_WIDTHS as $w ) {
			if ( empty( $widths[ $w ] ) || ! is_array( $widths[ $w ] ) || true !== ( $widths[ $w ]['line'] ?? null ) ) {
				return false;
			}
		}

		return true;
	}

	public function display_state() {
		$target = $this->display_target();
		if ( ! $target ) {
			return null;
		}
		$ctx  = $this->display_context();
		$seen = get_option( self::SEEN_DISPLAY, null );
		$same = is_array( $seen ) && isset( $seen['theme'], $seen['template'] ) && $seen['theme'] === $ctx['theme'] && $seen['template'] === $ctx['template'];
		$due  = ! $same || ! isset( $seen['theme_version'], $seen['plugin'], $seen['at'] ) || $seen['theme_version'] !== $ctx['theme_version']
			|| $seen['plugin'] !== $ctx['plugin'] || time() - (int) $seen['at'] > self::DISPLAY_TTL;
		$state  = $same && isset( $seen['state'] ) ? (string) $seen['state'] : 'none';
		$missed = $same && 'checked' === $state && isset( $seen['missed'] ) && is_array( $seen['missed'] ) ? array_map( 'intval', $seen['missed'] ) : array();
		$pid    = $same && ! empty( $seen['product'] ) ? (int) $seen['product'] : (int) $target['id'];
		$widths = $same && 'checked' === $state && isset( $seen['widths'] ) && is_array( $seen['widths'] ) ? $seen['widths'] : array();

		return array(
			'target'  => $target,
			'due'     => $due,
			'state'   => $state,
			'missed'  => $missed,
			'seen'    => 'checked' === $state && self::display_seen( $widths, $missed ),
			'product' => $pid,
			'url'     => (string) get_permalink( $pid ),
		);
	}

	public static function display_where( array $missed ) {
		if ( array( 390 ) === array_values( $missed ) ) {
			return __( 'Only on a phone.', 'cx-sidrena' );
		}
		if ( array( 1280 ) === array_values( $missed ) ) {
			return __( 'Only on a computer.', 'cx-sidrena' );
		}

		return '';
	}

	private function enqueue_display_check( array $display ) {
		wp_enqueue_script( 'cx-sidrena-display-check', CX_SIDRENA_URL . 'assets/js/admin-display-check.js', array(), CX_SIDRENA_VERSION, true );
		wp_localize_script(
			'cx-sidrena-display-check',
			'cxDisplayCheck',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::NONCE ),
				'url'     => $display['target']['url'],
				'product' => (int) $display['target']['id'],
				'sale'    => (bool) $display['target']['sale'],
				'due'     => (bool) $display['due'],
				'widths'  => self::DISPLAY_WIDTHS,
				't'       => array(
					'phone'    => __( 'Only on a phone.', 'cx-sidrena' ),
					'computer' => __( 'Only on a computer.', 'cx-sidrena' ),
				),
			)
		);
	}

	public function ajax_display_seen() {
		$this->ajax_guard();
		$target = $this->display_target();
		if ( ! $target ) {
			wp_send_json_error( array( 'code' => 'nothing', 'message' => __( 'No product has a bazna cijena yet.', 'cx-sidrena' ) ) );
		}
		$state  = isset( $_POST['state'] ) && 'checked' === $_POST['state'] ? 'checked' : 'unchecked';
		$raw    = isset( $_POST['widths'] ) ? json_decode( wp_unslash( (string) $_POST['widths'] ), true ) : null;
		$reason = isset( $_POST['reason'] ) ? sanitize_key( wp_unslash( $_POST['reason'] ) ) : '';
		$widths = array();
		$bool   = static function ( $r, $k ) {
			return ! empty( $r[ $k ] ) && true === $r[ $k ];
		};
		if ( 'checked' === $state ) {
			foreach ( self::DISPLAY_WIDTHS as $w ) {
				$r = is_array( $raw ) && isset( $raw[ $w ] ) && is_array( $raw[ $w ] ) ? $raw[ $w ] : null;
				if ( ! $r ) {
					$state  = 'unchecked';
					$reason = 'incomplete';
					break;
				}
				$widths[ $w ] = array(
					'found'   => $bool( $r, 'found' ),
					'line'    => $bool( $r, 'line' ),
					'caption' => $bool( $r, 'caption' ),
					'struck'  => array_key_exists( 'struck', $r ) && is_bool( $r['struck'] ) ? $r['struck'] : null,
				);
			}
		}
		$line   = CX_Sidrena_Settings::instance()->is_auto_display_enabled();
		$missed = 'checked' === $state ? self::display_missed( $widths, $line ) : array();
		update_option(
			self::SEEN_DISPLAY,
			array_merge(
				$this->display_context(),
				array(
					'at'      => time(),
					'product' => (int) $target['id'],
					'state'   => $state,
					'reason'  => 'checked' === $state ? '' : $reason,
					'widths'  => 'checked' === $state ? $widths : array(),
					'line'    => $line,
					'missed'  => $missed,
				)
			),
			false
		);
		wp_send_json_success(
			array(
				'state'  => $state,
				'missed' => $missed,
				'seen'   => 'checked' === $state && self::display_seen( $widths, $missed ),
				'where'  => self::display_where( $missed ),
				'url'    => (string) get_permalink( $target['id'] ),
			)
		);
	}

	public function page_of_problems( $page ) {
		$all   = $this->problems();
		$pages = max( 1, (int) ceil( count( $all ) / self::PER_PAGE ) );
		$page  = min( max( 1, (int) $page ), $pages );
		$rows  = array();
		foreach ( array_slice( $all, ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE ) as $p ) {
			$rows[] = array_merge( $p, $this->item( $p['id'] ) );
		}

		return array( 'rows' => $rows, 'pages' => $pages, 'page' => $page );
	}
}
