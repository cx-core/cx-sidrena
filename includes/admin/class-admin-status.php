<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Admin_Status {

	const TAKEOVER_SEEN    = 'cx_sidrena_takeover_seen';
	const ISSUES_URL       = 'https://github.com/cx-core/cx-sidrena/issues/new';
	const BUG_TEMPLATE     = 'bug_report.yml';
	const FEATURE_TEMPLATE = 'feature_request.yml';
	const ENV_FIELD        = 'environment';
	const MAIL             = 'sidrena@cx-core.com';
	const TWO_CAT_OK       = 'cx_sidrena_two_cat_ok';
	const NONCE            = 'cx_sidrena_status';

	const FIX_ROWS = 50;

	const REMIND_ROWS = 10;

	const RECENT_ROWS = 5;

	const FIX_HAND_ROWS = 10;

	const SEEN_DISPLAY = 'cx_sidrena_seen_display';

	const DISPLAY_WIDTHS = array( 1280, 390 );

	const DISPLAY_TTL = 7 * DAY_IN_SECONDS;

	const DEADLINE_HOUR = 11;

	const FIRST_BUILD_LATE = 20 * MINUTE_IN_SECONDS;

	private static $instance = null;

	private $scan = null;

	private $hand = null;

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
		add_action( 'wp_ajax_cx_sidrena_status_outside', array( $this, 'ajax_outside' ) );
	}

	public static function url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => 'sidrena-cijena', 'tab' => 'status' ), $args ), admin_url( 'admin.php' ) );
	}

	public function handle_actions() {
		$owner = CX_Sidrena_Plugin::current_user_can_manage();
		if ( ! $owner ) {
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

		if ( isset( $_POST['cx_sidrena_status_action'] ) && 'n30_on' === $_POST['cx_sidrena_status_action'] ) {
			check_admin_referer( 'cx_sidrena_n30_on', 'cx_sidrena_status_nonce' );
			if ( function_exists( 'cx_sidrena_n30_display_enabled' ) && ! cx_sidrena_n30_display_enabled() ) {
				update_option( 'cx_sidrena_n30_display', 'yes', true );
				$publisher = CX_Sidrena_Export::instance();
				$publisher->queue_public_xml();
			}
			CX_Sidrena_Admin::back( 'status', array(), array( 'ok', __( 'Turned on. Customers on sales see the lowest price in 30 days.', 'cx-sidrena' ), 'cx-row-n30' ) );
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
				FROM {$wpdb->posts} AS p
				LEFT JOIN {$wpdb->posts} par ON par.ID = p.post_parent
				LEFT JOIN {$wpdb->postmeta} pr ON pr.post_id = p.ID AND pr.meta_key = %s
				LEFT JOIN {$wpdb->postmeta} dt ON dt.post_id = p.ID AND dt.meta_key = %s
				LEFT JOIN {$wpdb->postmeta} rp ON rp.post_id = p.ID AND rp.meta_key = '_regular_price'
				WHERE p.post_status = 'publish'
				AND ( ( p.post_type = 'product' AND p.ID NOT IN ( $skip_types ) )
					OR ( p.post_type = 'product_variation' AND par.post_status = 'publish' ) )
				ORDER BY p.ID",
				array( CX_SIDRENA_META_PRICE, CX_SIDRENA_META_DATE )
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
			$job['message'] = sprintf( __( 'Filled in: %d. The new price list is being built.', 'cx-sidrena' ), $n );
			$m = count( CX_Sidrena_Fill::plan()['hand'] );
			if ( $m > 0 ) {
				$job['message'] .= ' ' . sprintf( _n( '%d product on sale is left for you to enter.', '%d products on sale are left for you to enter.', $m, 'cx-sidrena' ), $m );
			}
		}

		return $job;
	}

	public function ajax_fill() {
		$this->ajax_guard();
		if ( ! $this->fill_ready() ) {
			wp_send_json_error( array( 'code' => 'dates_not_saved', 'message' => __( 'Save Dates in Settings first. They set each product\'s date.', 'cx-sidrena' ) ) );
		}
		$all = isset( $_POST['all'] ) && '1' === $_POST['all'];
		$ids = isset( $_POST['ids'] ) ? array_filter( array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_POST['ids'] ) ) ) ) ) : array();
		if ( ! $all && ! $ids ) {
			wp_send_json_error( array( 'code' => 'nothing', 'message' => __( 'Nothing to fill: these products already have a bazna cijena.', 'cx-sidrena' ) ) );
		}
		$shown = isset( $_POST['shown'] ) ? sanitize_key( wp_unslash( $_POST['shown'] ) ) : '';
		if ( ! in_array( $shown, array( 'regular', 'mixed', 'lowest' ), true ) ) {
			$shown = CX_Sidrena_Fill::label_key( CX_Sidrena_Fill::plan( $all ? 'all' : $ids ) );
		}
		$texts   = self::fix_texts();
		$clicked = CX_Sidrena_Fill::clicked( $texts['consent'], self::use_label( $shown ) );
		if ( is_wp_error( $clicked ) ) {
			wp_send_json_error( array( 'code' => $clicked->get_error_code(), 'message' => $clicked->get_error_message() ) );
		}
		$job = CX_Sidrena_Fill::start( $all ? 'all' : $ids, array( 'clicked' => $clicked ) );
		if ( is_wp_error( $job ) ) {
			wp_send_json_error( array( 'code' => $job->get_error_code(), 'message' => $job->get_error_message() ) );
		}
		wp_send_json_success( $this->job_out( $job ) );
	}

	public static function fix_texts() {
		return array(
			'title1'    => self::fix_title( 1 ),
			'why'       => __( 'The bazna cijena is the price the product had on its bazna cijena date, and if it was on sale then, the price the Pravilnik requires for that case. If the regular price has not changed since, it is today\'s regular price.', 'cx-sidrena' ),
			'product'   => __( 'Product', 'cx-sidrena' ),
			'regular'   => __( 'Regular', 'cx-sidrena' ),
			'becomes'   => __( 'Bazna cijena becomes', 'cx-sidrena' ),
			'open'      => __( 'Open', 'cx-sidrena' ),
			'seeAll'    => __( 'See them all in Products', 'cx-sidrena' ),
			'seeAllUrl' => add_query_arg( array( 'post_type' => 'product', 'cx_bazna_filter' => 'attention' ), admin_url( 'edit.php' ) ),
			'use'       => __( 'The price has not changed: use the regular price', 'cx-sidrena' ),
			'import'    => __( 'It has changed: import from a file', 'cx-sidrena' ),
			'useMixed'  => self::use_label( 'mixed' ),
			'useLowest' => self::use_label( 'lowest' ),
			'importBtn' => _x( 'Import from a file', 'button', 'cx-sidrena' ),
			'importLnk' => __( 'Import from a file', 'cx-sidrena' ),
			'changed'   => __( 'Prices have changed? Import from a file', 'cx-sidrena' ),
			'lowNote'   => __( 'lowest price in the 30 days before the sale', 'cx-sidrena' ),
			'handWhy'   => __( 'These products are on sale, and their prices before the sale are not recorded. If a product was on sale on its bazna cijena date too, the Pravilnik requires the lowest price in the 30 days before the sale running on that date began, so the click does not fill it in. Enter it on the product, or import it from a file.', 'cx-sidrena' ),
			'handCell'  => __( 'enter it yourself', 'cx-sidrena' ),
			'importUrl' => CX_Sidrena_Admin::url( 'import', array( 'mode' => 'bazne' ) ),
			'consent'   => CX_Sidrena_Fill::consent_text(),
			'savedWith' => sprintf( __( 'Saved with the price: %s, today.', 'cx-sidrena' ), CX_Sidrena_Fill::clicked_by() ),
			'working'   => __( 'Writing…', 'cx-sidrena' ),
			'barRegular' => self::bar_text( 'regular' ),
			'barMixed'   => self::bar_text( 'mixed' ),
			'barLowest'  => self::bar_text( 'lowest' ),
			'bigNote'   => __( 'You can close the page. The work continues.', 'cx-sidrena' ),
			'close'     => __( 'Close', 'cx-sidrena' ),
		);
	}

	public static function use_label( $key ) {
		if ( 'mixed' === $key ) {
			return __( 'Use the regular price where it has not changed, and the lowest price for food, drinks, cosmetics, cleaning products, toiletries and household products that were on sale on the bazna cijena date', 'cx-sidrena' );
		}
		if ( 'lowest' === $key ) {
			return __( 'Use the lowest price', 'cx-sidrena' );
		}

		return __( 'The price has not changed: use the regular price', 'cx-sidrena' );
	}

	public static function bar_text( $key ) {
		if ( 'regular' === $key ) {
			return __( 'Setting bazna cijena from the regular price…', 'cx-sidrena' );
		}
		if ( 'lowest' === $key ) {
			return __( 'Setting bazna cijena from the lowest price…', 'cx-sidrena' );
		}

		return __( 'Setting bazna cijena from the regular or the lowest price…', 'cx-sidrena' );
	}

	public function running_label() {
		global $wpdb;
		$job = class_exists( 'CX_Sidrena_Bulk' ) ? CX_Sidrena_Bulk::running() : null;
		if ( ! $job || 'fill' !== $job['kind'] || empty( $job['conf'] ) ) {
			return '';
		}
		$table   = CX_Sidrena_History::confirmations_table();
		$consent = (string) $wpdb->get_var( $wpdb->prepare( "SELECT consent FROM {$table} WHERE id = %d", (int) $job['conf'] ) );
		$lines   = explode( "\n", $consent );
		$seen    = trim( (string) end( $lines ) );
		foreach ( array( 'regular', 'mixed', 'lowest' ) as $key ) {
			if ( '' !== $seen && self::use_label( $key ) === $seen ) {
				return $key;
			}
		}

		return '';
	}

	public static function fix_title( $n ) {
		$n = (int) $n;
		return sprintf( _n( '%d product has no bazna cijena', '%d products have no bazna cijena', $n, 'cx-sidrena' ), $n );
	}

	public function fix_row( $id ) {
		$id      = (int) $id;
		$item    = $this->item( $id );
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;
		$reg     = $product ? trim( (string) $product->get_regular_price( 'edit' ) ) : '';
		$amount  = '' !== $reg ? html_entity_decode( wp_strip_all_tags( wc_price( (float) $reg ) ), ENT_QUOTES, 'UTF-8' ) : '';
		$date    = CX_Sidrena_Product_Fields::short_date( CX_Sidrena_Dates::date_for( $id )['date'] );
		$b       = CX_Sidrena_Fill::bazna_for( $id, $product );
		$row     = array(
			'id'      => $id,
			'name'    => $item['name'],
			'regular' => $amount,
			'becomes' => '' !== $date ? sprintf( __( '%1$s on %2$s', 'cx-sidrena' ), $amount, $date ) : $amount,
			'edit'    => $item['edit'],
			'kind'    => $b['kind'],
		);
		if ( 'lowest' === $b['kind'] ) {
			$low            = html_entity_decode( wp_strip_all_tags( wc_price( (float) $b['amount'] ) ), ENT_QUOTES, 'UTF-8' );
			$row['amount']  = $low;
			$row['on']      = '' !== $date ? $date : '';
			$row['becomes'] = '' !== $date ? sprintf( __( '%1$s on %2$s', 'cx-sidrena' ), $low, $date ) : $low;
		} elseif ( 'by_hand' === $b['kind'] ) {
			$row['becomes'] = __( 'enter it yourself', 'cx-sidrena' );
		}

		return $row;
	}

	public function fix_data() {
		$plan = CX_Sidrena_Fill::plan();
		$k    = count( $plan['fill'] );
		$m    = count( $plan['hand'] );
		$n    = $k + $m;
		$more = max( 0, $k - self::FIX_ROWS );
		$rows = array();
		foreach ( array_slice( $plan['fill'], 0, self::FIX_ROWS ) as $id ) {
			$rows[] = $this->fix_row( $id );
		}
		$data = array(
			'n'        => $n,
			'title'    => self::fix_title( $n ),
			'rows'     => $rows,
			'more'     => $more,
			'moreText' => $more > 0 ? sprintf( _n( 'and %d more product', 'and %d more products', $more, 'cx-sidrena' ), $more ) : '',
			'label'    => CX_Sidrena_Fill::label_key( $plan ),
		);
		if ( $m > 0 ) {
			$cap  = $k > 0 ? self::FIX_HAND_ROWS : self::FIX_ROWS;
			$hand = array();
			foreach ( array_slice( $plan['hand'], 0, $cap ) as $id ) {
				$hand[] = $this->fix_row( $id );
			}
			$hmore = max( 0, $m - $cap );
			$data += array(
				'hand'         => $hand,
				'handMore'     => $hmore,
				'handMoreText' => $hmore > 0 ? sprintf( _n( 'and %d more product', 'and %d more products', $hmore, 'cx-sidrena' ), $hmore ) : '',
				'handTitle'    => sprintf( __( 'Enter these yourself (%d)', 'cx-sidrena' ), $m ),
				'clickTitle'   => sprintf( __( 'Filled in by the click (%d)', 'cx-sidrena' ), $k ),
			);
		}

		return $data;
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
		$s = $this->scan();
		if ( null === $this->hand ) {
			$this->hand = $s['missing'] && class_exists( 'CX_Sidrena_Fill' ) ? array_flip( CX_Sidrena_Fill::plan( $s['missing'] )['hand'] ) : array();
		}
		$list = array();
		foreach ( array( 'missing', 'two_cat', 'late', 'n30_reminder' ) as $kind ) {
			foreach ( $s[ $kind ] as $id ) {
				$list[] = array( 'id' => $id, 'problem' => 'missing' === $kind && isset( $this->hand[ $id ] ) ? 'by_hand' : $kind );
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
			case 'by_hand':
				return CX_Sidrena_Fill::by_hand_text();
			case 'two_cat':
				return __( 'Two categories, two dates: using the earlier one.', 'cx-sidrena' );
			case 'late':
				return __( 'Bazna cijena date is later than expected', 'cx-sidrena' );
			default:
				return __( 'The sale price is not lower than the lowest price in the 30 days before the sale. Customers see it as a sale. If it is not a reduction, enter it as the regular price.', 'cx-sidrena' );
		}
	}

	public function feed_time() {
		$last = CX_Sidrena_Export::instance()->get_public_meta();
		if ( is_array( $last ) && ! empty( $last['generated'] ) ) {
			return (int) $last['generated'];
		}

		$folder = (string) CX_Sidrena_Feed_Files::instance()->get_public_dir();
		if ( '' === $folder ) {
			return 0;
		}
		$dir   = trailingslashit( $folder );
		$files = cx_sidrena_dir_list( $dir, array( '*.xml', '*.csv' ) );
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

	public function history_errors_at( $now = null ) {
		$now    = null === $now ? time() : (int) $now;
		$errors = CX_Sidrena_History::errors();
		if ( $errors['count'] < 1 || $errors['at'] < 1 || $errors['at'] <= $now - 30 * DAY_IN_SECONDS ) {
			return null;
		}

		return $errors['at'];
	}

	public function first_build_time( $now = null ) {
		$now       = null === $now ? time() : (int) $now;
		$publisher = CX_Sidrena_Export::instance();
		if ( $publisher->ever_published() || (int) get_option( CX_Sidrena_Export::RETRY_OPTION, 0 ) > 0 ) {
			return 0;
		}
		if ( $publisher->rebuild_running() ) {
			return $now;
		}
		$queued = (int) wp_next_scheduled( CX_Sidrena_Export::GENERATE_HOOK );
		if ( $queued < 1 || $queued < $now - self::FIRST_BUILD_LATE ) {
			return 0;
		}

		return max( $queued, $now );
	}

	public function hero( $now = null ) {
		$opts      = CX_Sidrena_Settings::instance();
		$publisher = CX_Sidrena_Export::instance();
		$b2b       = $opts->is_b2b_only();
		$scan      = $this->scan();
		$n_missing = count( $scan['missing'] );
		$card      = static function ( $kind, $level, $title, $text, $buttons = array() ) {
			return array( 'kind' => $kind, 'level' => $level, 'title' => $title, 'text' => $text, 'buttons' => $buttons );
		};

		if ( $b2b ) {
			if ( $n_missing > 0 ) {
				$title = $scan['with'] < 1 ? __( 'No product has a bazna cijena yet.', 'cx-sidrena' ) : self::fix_title( $n_missing ) . '.';
				return $card( 'attention', 'yellow', $title, CX_Sidrena_Export::b2b_message(), array( 'fix' ) );
			}
			$hides = $this->display_card( $card );
			if ( null !== $hides ) {
				return $hides;
			}
			return $card( 'ok', 'green', __( 'All is in order.', 'cx-sidrena' ), CX_Sidrena_Export::b2b_message() );
		}
		if ( $publisher->waiting_for_legal_id() ) {
			$text = __( 'The Pravilnik requires the price list to be published and the identification number to be in its file name. Until you enter it, no new price list is published.', 'cx-sidrena' );
			if ( $publisher->live_published() ) {
				$text .= ' ' . __( 'The last published price list stays public.', 'cx-sidrena' );
			}
			$title = self::legal_word_is_oib()
				? __( 'The price list is not published: the OIB is missing.', 'cx-sidrena' )
				: __( 'The price list is not published: the registration number is missing.', 'cx-sidrena' );
			return $card( 'oib', 'red', $title, $text, array( 'oib' ) );
		}
		if ( $scan['with'] < 1 && ! $publisher->ever_published() ) {
			$text = sprintf( __( 'The first price list is published once at least one product has a bazna cijena. Until then, the price list\'s address says "%s."', 'cx-sidrena' ), rtrim( CX_Sidrena_Export::not_published_message(), '.' ) );
			return $card( 'nobazna_first', 'red', __( 'The price list is not published: no product has a bazna cijena.', 'cx-sidrena' ), $text, array( 'fix' ) );
		}
		$reason = $this->red_reason( $now );
		if ( null !== $reason ) {
			return $card( 'late_red', 'red', __( 'The public price list was not updated today.', 'cx-sidrena' ), $reason . ' ' . $this->seen_instead( $now, false ), array( 'update' ) );
		}
		$saved = CX_Sidrena_Monitor::state();
		$worst = null !== $saved && isset( $saved['worst'] ) ? (string) $saved['worst'] : '';
		if ( in_array( $worst, CX_Sidrena_Monitor::RED, true ) ) {
			$title = 'stale' === $worst ? __( "Customers don't see today's price list.", 'cx-sidrena' ) : __( "Customers can't open the public price list.", 'cx-sidrena' );
			return $card( 'outside', 'red', $title, $this->outside_line( $saved )['text'], array( 'check', 'tell' ) );
		}
		$place = $this->webshop_word_place();
		if ( null !== $place ) {
			$name = '' !== (string) $place['naziv'] ? (string) $place['naziv'] : (string) $place['oznaka'];
			$title = sprintf( __( 'The items of %s end up in the webshop\'s price list.', 'cx-sidrena' ), $name );
			$text = sprintf( __( 'Place of sale %1$s has the label %2$s, which stands for the webshop. The place has not published a price list yet: give it another label.', 'cx-sidrena' ), $name, strtoupper( CX_Sidrena_Settings::instance()->normalize_oznaka( (string) $place['oznaka'] ) ) );
			return $card( 'webshop', 'red', $title, $text, array( 'label' ) ) + array( 'place' => $place );
		}
		if ( null !== CX_Sidrena_Monitor::late( $now, 8 ) ) {
			return $card( 'late_yellow', 'yellow', __( "Today's price list has not been built yet.", 'cx-sidrena' ), $this->seen_instead( $now, true ), array( 'update' ) );
		}
		$live  = $publisher->live_published();
		$first = $this->first_build_time( $now instanceof DateTimeImmutable ? $now->getTimestamp() : null );
		if ( ! $live && $first < 1 ) {
			return $card( 'nolive', 'yellow', __( 'The public price list is not published.', 'cx-sidrena' ), __( 'Right now there is no price list at the public address. Build it now.', 'cx-sidrena' ), array( 'update' ) );
		}
		$hides = $this->display_card( $card );
		if ( null !== $hides ) {
			return $hides;
		}
		if ( $scan['with'] < 1 ) {
			return $card( 'nobazna', 'red', __( 'The price list is published without a bazna cijena.', 'cx-sidrena' ), __( 'No product has a bazna cijena, so there is none in the price list or on the products.', 'cx-sidrena' ), array( 'fix' ) );
		}
		if ( $n_missing > 0 ) {
			$text = $live ? __( 'Everything else is fine: the price list is published and customers see the bazna cijena.', 'cx-sidrena' ) : __( 'Everything else is fine: the first price list is being made and customers see the bazna cijena.', 'cx-sidrena' );
			return $card( 'attention', 'yellow', self::fix_title( $n_missing ) . '.', $text, array( 'fix' ) );
		}

		return $card( 'ok', 'green', __( 'All is in order.', 'cx-sidrena' ), $this->all_in_order( $now, $scan['with'], $saved ) );
	}

	private function display_card( $card ) {
		$display = $this->display_state();
		if ( ! $display || 'checked' !== $display['state'] || ! $display['missed'] ) {
			return null;
		}

		return $card( 'display', 'yellow', __( 'The theme hides a price on the product page.', 'cx-sidrena' ), self::display_missed_text( $display['missed'] ), array( self::link_button( __( 'View the product', 'cx-sidrena' ), $display['url'], true, true ), 'again' ) );
	}

	private static function display_missed_text( array $missed ) {
		return trim( __( 'On the product page customers do not see the bazna cijena (or the line with the lowest price in 30 days): the theme hides it or draws its own price.', 'cx-sidrena' ) . ' ' . self::display_where( $missed ) );
	}

	public function card_html( array $hero ) {
		$icon = 'green' === $hero['level'] ? '✓' : ( 'grey' === $hero['level'] ? '–' : '!' );
		$html = sprintf( '<section class="cx-card cx-card--%1$s" id="cx-card" data-kind="%2$s" data-level="%1$s" role="status">', esc_attr( $hero['level'] ), esc_attr( $hero['kind'] ) )
			. '<span class="cx-card__ic" aria-hidden="true">' . esc_html( $icon ) . '</span>'
			. '<div class="cx-card__body"><h2 class="cx-card__title">' . esc_html( $hero['title'] ) . '</h2><p class="cx-card__text">' . esc_html( $hero['text'] ) . '</p></div>';
		if ( $hero['buttons'] ) {
			$html .= '<div class="cx-card__buttons">' . $this->buttons_html( $hero['buttons'], true ) . '</div>';
		}

		return $html . '</section>';
	}

	public function buttons_html( array $keys, $main ) {
		$settings = add_query_arg( array( 'page' => 'sidrena-cijena', 'tab' => 'settings' ), admin_url( 'admin.php' ) );
		$cls      = $main ? 'button button-primary' : 'button';
		$out      = '';
		foreach ( $keys as $key ) {
			if ( is_array( $key ) ) {
				$out .= sprintf( '<a class="button%1$s" href="%2$s"%3$s>%4$s</a>', $key['main'] ? ' button-primary' : '', esc_url( $key['url'] ), $key['blank'] ? ' target="_blank" rel="noopener noreferrer"' : '', esc_html( $key['label'] ) );
				continue;
			}
			switch ( $key ) {
				case 'update':
					$out .= '<form method="post" class="cx-update-form" action="' . esc_url( self::url() ) . '">'
						. wp_nonce_field( 'cx_sidrena_update_now', 'cx_sidrena_status_nonce', true, false )
						. '<input type="hidden" name="cx_sidrena_status_action" value="update_now" />'
						. sprintf( '<button type="submit" class="%1$s cx-update-now" data-busy="%2$s">%3$s</button>', esc_attr( $cls ), esc_attr__( 'Building…', 'cx-sidrena' ), esc_html__( 'Update now', 'cx-sidrena' ) )
						. '</form>';
					break;
				case 'open':
					$out .= sprintf( '<a class="button" href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>', esc_url( CX_Sidrena_Export::instance()->get_cjenik_url() ), esc_html__( 'Open price list', 'cx-sidrena' ) );
					break;
				case 'fix':
					$n = count( $this->scan()['missing'] );
					if ( $n > 0 && ! $this->running_fill() ) {
						$out .= sprintf( '<button type="button" class="%1$s cx-fix-all cx-card__fix" data-count="%2$d">%3$s</button>', esc_attr( $cls ), $n, esc_html__( 'Fix the products', 'cx-sidrena' ) );
					}
					break;
				case 'oib':
					$label = self::legal_word_is_oib() ? __( 'Enter the OIB', 'cx-sidrena' ) : __( 'Enter the registration number', 'cx-sidrena' );
					$out  .= sprintf( '<a class="%1$s" href="%2$s">%3$s</a>', esc_attr( $cls ), esc_url( $settings . '#cx-oib-row' ), esc_html( $label ) );
					break;
				case 'label':
					$out .= sprintf( '<a class="%1$s" href="%2$s">%3$s</a>', esc_attr( $cls ), esc_url( $settings . '#cx-outlets' ), esc_html__( 'Change the label', 'cx-sidrena' ) );
					break;
				case 'check':
					$out .= sprintf( '<button type="button" class="button cx-outside-check">%s</button>', esc_html__( 'Check again', 'cx-sidrena' ) );
					break;
				case 'again':
					$out .= sprintf( '<button type="button" class="button cx-display__again">%s</button>', esc_html__( 'Check again', 'cx-sidrena' ) );
					break;
				case 'tell':
					$out .= sprintf( '<a class="button cx-tell-link" href="%1$s">%2$s</a>', esc_url( self::report_links()['bug']['url'] ), esc_html__( 'Tell us', 'cx-sidrena' ) );
					break;
			}
		}

		return $out;
	}

	private function seen_instead( $now, $morning ) {
		$feed      = $this->feed_time();
		$ts        = $now instanceof DateTimeImmutable ? $now->getTimestamp() : time();
		$yesterday = $feed > 0 && CX_Sidrena_Archive::legal_date( 'Y-m-d', $feed ) === CX_Sidrena_Archive::legal_date( 'Y-m-d', $ts - DAY_IN_SECONDS );
		$when      = $feed > 0 ? CX_Sidrena_Archive::legal_when( $feed, $ts ) : '';
		if ( $morning ) {
			if ( $feed < 1 ) {
				return __( 'The morning build at 00:05 did not run, so right now there is no price list at the public address. Build it now.', 'cx-sidrena' );
			}
			return $yesterday
				? __( "The morning build at 00:05 did not run, so customers see yesterday's price list. Build it now. If prices have changed, the Pravilnik requires a new price list by 11:00 at the latest.", 'cx-sidrena' )
				: sprintf( __( 'The morning build at 00:05 did not run, so customers see the price list published %s. Build it now. If prices have changed, the Pravilnik requires a new price list by 11:00 at the latest.', 'cx-sidrena' ), $when );
		}
		if ( $feed < 1 ) {
			return __( 'Right now there is no price list at the public address.', 'cx-sidrena' );
		}

		return $yesterday
			? __( "Customers and inspectors see yesterday's price list.", 'cx-sidrena' )
			: sprintf( __( 'Customers and inspectors see the price list published %s.', 'cx-sidrena' ), $when );
	}

	private function all_in_order( $now, $with, $saved ) {
		$count = 1 === (int) $with ? __( 'The only product has a bazna cijena.', 'cx-sidrena' ) : sprintf( _n( 'All %d products have a bazna cijena.', 'All %d products have a bazna cijena.', (int) $with, 'cx-sidrena' ), (int) $with );
		if ( ! CX_Sidrena_Export::instance()->live_published() ) {
			return $count . ' ' . __( 'The first price list is being made.', 'cx-sidrena' );
		}
		$when = CX_Sidrena_Archive::legal_when( $this->feed_time(), $now instanceof DateTimeImmutable ? $now->getTimestamp() : null );
		switch ( null !== $saved && isset( $saved['worst'] ) ? (string) $saved['worst'] : '' ) {
			case 'ok':
				$pub = sprintf( __( 'The price list was published %s and customers can open it.', 'cx-sidrena' ), $when );
				break;
			case 'cache':
				$pub = sprintf( __( 'The price list was published %s and customers can open it, with one warning below.', 'cx-sidrena' ), $when );
				break;
			case 'none':
			case 'away':
				$pub = sprintf( __( 'The price list was published %s, but this time we could not check it from outside; the reason is below.', 'cx-sidrena' ), $when );
				break;
			default:
				$pub = sprintf( __( 'The price list was published %s, but we have not checked it from outside yet.', 'cx-sidrena' ), $when );
		}

		return $count . ' ' . $pub;
	}

	public static function legal_word_is_oib() {
		return 'tvrtka' === CX_Sidrena_Settings::instance()->legal_kind();
	}

	public function webshop_word_place() {
		$opts = CX_Sidrena_Settings::instance();
		if ( $opts->is_isti_cjenik() ) {
			return null;
		}
		$places = CX_Sidrena_Poslovnice::instance();
		foreach ( $places->all() as $row ) {
			if ( 'webshop' === strtolower( $opts->normalize_oznaka( (string) $row['oznaka'] ) ) && ! $places->is_row_published( $row ) ) {
				return $row;
			}
		}

		return null;
	}

	public function published_row( $now = null ) {
		$publisher = CX_Sidrena_Export::instance();
		if ( CX_Sidrena_Settings::instance()->is_b2b_only() ) {
			return null;
		}
		$off   = __( 'The public price list is not published', 'cx-sidrena' );
		$row   = static function ( $level, $title, $text, $buttons = array() ) {
			return array( 'level' => $level, 'title' => $title, 'text' => $text, 'buttons' => $buttons );
		};
		$hero  = $this->hero( $now );
		if ( 'oib' === $hero['kind'] ) {
			return $row(
				'red',
				$off,
				self::legal_word_is_oib()
					? __( 'Waiting for the OIB. Until then, no price change is public.', 'cx-sidrena' )
					: __( 'Waiting for the registration number. Until then, no price change is public.', 'cx-sidrena' )
			);
		}
		if ( 'nobazna_first' === $hero['kind'] ) {
			return $row( 'red', $off, sprintf( __( 'Waiting for the first bazna cijena. Until then, the price list\'s address says "%s."', 'cx-sidrena' ), rtrim( CX_Sidrena_Export::not_published_message(), '.' ) ) );
		}
		$reason = $this->red_reason( $now );
		if ( null !== $reason ) {
			return $row( 'red', rtrim( __( 'The public price list was not updated today.', 'cx-sidrena' ), '.' ), $reason . ' ' . $this->seen_instead( $now, false ), array( 'update' ) );
		}
		if ( null !== CX_Sidrena_Monitor::late( $now, 8 ) ) {
			return $row( 'yellow', rtrim( __( "Today's price list has not been built yet.", 'cx-sidrena' ), '.' ), $this->seen_instead( $now, true ), array( 'update' ) );
		}
		$feed = $this->feed_time();
		$ts   = $now instanceof DateTimeImmutable ? $now->getTimestamp() : time();
		if ( ! $publisher->live_published() ) {
			if ( $this->first_build_time( $ts ) > 0 ) {
				return $row( 'grey', __( 'The first price list is being built…', 'cx-sidrena' ), '' );
			}
			return $row( 'yellow', rtrim( __( 'The public price list is not published.', 'cx-sidrena' ), '.' ), __( 'Right now there is no price list at the public address. Build it now.', 'cx-sidrena' ), array( 'update' ) );
		}
		$when  = CX_Sidrena_Archive::legal_when( $feed, $ts );
		$parts = array( mb_strtoupper( mb_substr( $when, 0, 1 ) ) . mb_substr( $when, 1 ) );
		$meta  = $publisher->get_public_meta();
		$lists = 1 + ( isset( $meta['outlets'] ) && is_array( $meta['outlets'] ) ? count( $meta['outlets'] ) : 0 );
		$parts[] = sprintf( _n( '%d price list', '%d price lists', $lists, 'cx-sidrena' ), $lists );
		$next    = 'yes' === CX_Sidrena_Settings::instance()->get( 'daily_xml' ) ? (int) $publisher->get_next_daily_timestamp() : 0;
		if ( $next > 0 ) {
			$parts[] = CX_Sidrena_Archive::legal_date( 'Y-m-d', $next ) === CX_Sidrena_Archive::legal_date( 'Y-m-d', $ts + DAY_IN_SECONDS )
				? sprintf( __( 'next tomorrow at %s', 'cx-sidrena' ), CX_Sidrena_Archive::legal_date( 'H:i', $next ) )
				: sprintf( __( 'next: %s', 'cx-sidrena' ), CX_Sidrena_Archive::legal_date( 'j.n.Y. H:i', $next ) );
		}

		return $row( 'green', __( 'The public price list is published', 'cx-sidrena' ), implode( ' · ', $parts ), array( 'update', 'open' ) );
	}

	public function outside_row() {
		if ( CX_Sidrena_Settings::instance()->is_b2b_only() || ! CX_Sidrena_Export::instance()->live_published() ) {
			return null;
		}
		$saved = CX_Sidrena_Monitor::state();
		$out   = null !== $saved && isset( $saved['worst'] )
			? $this->outside_line( $saved ) + array( 'checked' => true )
			: array( 'level' => 'grey', 'text' => __( 'The public price list has not been checked from outside yet.', 'cx-sidrena' ), 'tell' => false, 'checked' => false );
		$out['pending'] = '';
		if ( null !== $saved && isset( $saved['pending'] ) && is_array( $saved['pending'] ) ) {
			$done = count( (array) ( $saved['pending']['items'] ?? array() ) );
			$all  = $done + count( (array) ( $saved['pending']['todo'] ?? array() ) );
			$out['pending'] = sprintf( __( 'Checked %1$d of %2$d price lists. The others are checked in the next pass.', 'cx-sidrena' ), $done, $all );
		}

		return $out;
	}

	public function outside_line( array $saved ) {
		$worst = (string) $saved['worst'];
		$item  = array();
		foreach ( (array) ( $saved['items'] ?? array() ) as $one ) {
			if ( is_array( $one ) && ( $one['outcome'] ?? '' ) === $worst ) {
				$item = $one;
				break;
			}
		}
		$web   = CX_Sidrena_Feed_Files::instance()->get_public_url( '', '' );
		$query = (string) wp_parse_url( $web, PHP_URL_QUERY );
		$path  = (string) wp_parse_url( $web, PHP_URL_PATH ) . ( '' !== $query ? '?' . $query : '' );
		$name  = ( $item['path'] ?? '' ) === $path ? __( 'Webshop', 'cx-sidrena' ) : (string) ( $saved['name'] ?? '' );
		$red   = in_array( $worst, CX_Sidrena_Monitor::RED, true );
		$level = 'ok' === $worst ? 'green' : ( $red ? 'red' : 'yellow' );
		switch ( $worst ) {
			case 'ok':
				$text = sprintf( __( 'Checked %s: customers can open the public price list.', 'cx-sidrena' ), CX_Sidrena_Archive::legal_when( (int) ( $saved['checked'] ?? 0 ) ) );
				break;
			case 'err':
				$text = sprintf( __( "Customers can't open the public price list of %1\$s: its address answers with error %2\$d.", 'cx-sidrena' ), $name, (int) ( $item['status'] ?? 0 ) );
				break;
			case 'login':
				$text = sprintf( __( "Customers can't open the public price list of %s: the site asks for a login or blocks visitors (maintenance mode, a security plugin or password protection).", 'cx-sidrena' ), $name );
				break;
			case 'page':
				$text = sprintf( __( "Customers can't open the public price list of %s: its address opens a page instead of the price list.", 'cx-sidrena' ), $name );
				break;
			case 'stale':
				$text = sprintf( __( 'Customers see a different price list of %s than the one published, usually an older one kept by something in front of the site (a cache or a CDN).', 'cx-sidrena' ), $name );
				break;
			case 'cache':
				$text = '' !== (string) ( $item['cache_control'] ?? '' )
					? sprintf( __( 'The public price list of %1$s is sent with Cache-Control: %2$s, so a cache may show customers an older price list.', 'cx-sidrena' ), $name, (string) $item['cache_control'] )
					: sprintf( __( 'The public price list of %s is sent without a Cache-Control header, so a cache may show customers an older price list.', 'cx-sidrena' ), $name );
				break;
			case 'away':
				$text = '' !== (string) ( $item['host'] ?? '' )
					? sprintf( __( 'The public price list of %1$s was not checked from outside: its address redirects to %2$s, and the check does not follow a redirect to another address.', 'cx-sidrena' ), $name, (string) $item['host'] )
					: sprintf( __( 'The public price list of %s was not checked from outside: its address redirects to another address, and the check does not follow it.', 'cx-sidrena' ), $name );
				break;
			default:
				$why = (string) ( $item['reason'] ?? 'net' );
				if ( 'redirects' === $why ) {
					$text = sprintf( __( 'The public price list of %s was not checked from outside: its address redirects more than 3 times.', 'cx-sidrena' ), $name );
				} elseif ( 'changed' === $why ) {
					$text = __( 'The public price list was not checked from outside: it was being updated during the check.', 'cx-sidrena' );
				} else {
					$text = __( 'The public price list was not checked from outside: this server could not open its own address.', 'cx-sidrena' );
				}
		}

		return array( 'level' => $level, 'text' => $text, 'tell' => $red || in_array( $worst, array( 'cache', 'away' ), true ) );
	}

	public function ajax_outside() {
		$this->ajax_guard();
		if ( CX_Sidrena_Settings::instance()->is_b2b_only() || ! CX_Sidrena_Export::instance()->live_published() ) {
			wp_send_json_error( array( 'code' => 'not_published', 'message' => __( 'The price list is not published yet', 'cx-sidrena' ) ) );
		}
		$before  = CX_Sidrena_Monitor::state();
		$was     = null !== $before ? (string) ( $before['worst'] ?? '' ) : '';
		$was_red = 'stale' !== $was && in_array( $was, CX_Sidrena_Monitor::RED, true );
		$after   = CX_Sidrena_Monitor::check_outside();
		$worst   = (string) ( $after['worst'] ?? '' );
		$row     = $this->outside_row();
		if ( null !== $row && '' !== $row['pending'] ) {
			$message = $row['pending'];
		} elseif ( 'ok' === $worst ) {
			$message = __( 'Checked: customers can open the public price list.', 'cx-sidrena' );
		} elseif ( 'stale' === $worst ) {
			$message = __( "Checked: customers don't see today's price list.", 'cx-sidrena' );
		} elseif ( in_array( $worst, CX_Sidrena_Monitor::RED, true ) ) {
			$message = $was_red ? __( "Checked: customers still can't open the price list.", 'cx-sidrena' ) : __( "Checked: customers can't open the price list.", 'cx-sidrena' );
		} else {
			$message = __( 'Checked.', 'cx-sidrena' );
		}
		wp_send_json_success( array( 'message' => $message, 'worst' => $worst ) );
	}

	private static function law_row( $id, $level, $title, $text, $buttons = array() ) {
		return array( 'id' => $id, 'level' => $level, 'title' => $title, 'text' => $text, 'buttons' => $buttons );
	}

	private static function link_button( $label, $url, $main = false, $blank = false ) {
		return array( 'label' => $label, 'url' => $url, 'main' => $main, 'blank' => $blank );
	}

	private static function settings_at( $anchor ) {
		return add_query_arg( array( 'page' => 'sidrena-cijena', 'tab' => 'settings' ), admin_url( 'admin.php' ) ) . '#' . $anchor;
	}

	public function setup_row() {
		$state = CX_Sidrena_Setup::state();
		if ( ! in_array( $state['state'], array( 'open', 'later' ), true ) ) {
			return null;
		}

		return array( 'url' => CX_Sidrena_Admin::url( 'setup', array( 'step' => max( 1, (int) $state['step'] ) ) ) );
	}

	public function reminder_rows() {
		return $this->problem_rows( array( 'n30_reminder' ), self::REMIND_ROWS );
	}

	public function recent_changes( $now = null ) {
		global $wpdb;
		$now  = null === $now ? time() : (int) $now;
		$rows = array();
		$add  = static function ( $at, $icon, $title, $detail ) use ( &$rows ) {
			$rows[] = array( 'at' => (int) $at, 'icon' => $icon, 'title' => $title, 'detail' => $detail );
		};

		$table    = CX_Sidrena_History::confirmations_table();
		$suppress = $wpdb->suppress_errors( true );
		$confs    = $wpdb->get_results( $wpdb->prepare( "SELECT id, kind, finished_at, confirmed_by, updated, unchanged FROM {$table} WHERE finished_at IS NOT NULL ORDER BY id DESC LIMIT %d", self::RECENT_ROWS ), ARRAY_A );
		$wpdb->suppress_errors( $suppress );
		$targets = class_exists( 'CX_Sidrena_Bulk_Import' ) ? get_option( CX_Sidrena_Bulk_Import::TARGETS_OPTION, array() ) : array();
		$targets = is_array( $targets ) ? $targets : array();
		foreach ( is_array( $confs ) ? $confs : array() as $c ) {
			$n  = (int) $c['updated'];
			$by = (string) $c['confirmed_by'];
			switch ( (string) $c['kind'] ) {
				case 'status':
				case 'cli':
					$how = 'cli' === $c['kind'] ? 'WP-CLI' : __( 'Fix the products', 'cx-sidrena' );
					$add( $c['finished_at'], '＋', sprintf( _n( 'Bazna cijena for %d product', 'Bazna cijena for %d products', $n, 'cx-sidrena' ), $n ), '' !== $by ? $how . ' · ' . $by : $how );
					break;
				case 'import':
					$add( $c['finished_at'], '⇪', sprintf( __( 'Import of bazna cijena values: %d', 'cx-sidrena' ), $n ), $by );
					break;
				case 'mjesto':
				case 'usluge':
					$n     = $n + (int) $c['unchanged'];
					$t     = isset( $targets[ (string) $c['id'] ] ) && is_array( $targets[ (string) $c['id'] ] ) ? $targets[ (string) $c['id'] ] : array();
					$place = 'usluge' === $c['kind'] ? __( 'Webshop', 'cx-sidrena' ) : ( isset( $t['naziv'] ) && '' !== (string) $t['naziv'] ? (string) $t['naziv'] : ( isset( $t['oznaka'] ) ? (string) $t['oznaka'] : '' ) );
					$title = sprintf( __( 'Price list from a file: %s', 'cx-sidrena' ), $place );
					$add( $c['finished_at'], '⇪', $title, sprintf( __( 'written %d', 'cx-sidrena' ), $n ) );
					break;
			}
		}

		$hist     = CX_Sidrena_History::table();
		$suppress = $wpdb->suppress_errors( true );
		$one      = $wpdb->get_results( $wpdb->prepare( "SELECT product_id, new_value, changed_at, note FROM {$hist} WHERE ref IS NULL AND meta_key = %s AND new_value <> '' ORDER BY id DESC LIMIT %d", CX_SIDRENA_META_PRICE, self::RECENT_ROWS ), ARRAY_A );
		foreach ( is_array( $one ) ? $one : array() as $h ) {
			$day    = $wpdb->get_var( $wpdb->prepare( "SELECT new_value FROM {$hist} WHERE product_id = %d AND changed_at = %d AND meta_key = %s ORDER BY id DESC LIMIT 1", (int) $h['product_id'], (int) $h['changed_at'], CX_SIDRENA_META_DATE ) );
			$amount = is_numeric( $h['new_value'] ) && function_exists( 'wc_price' ) ? html_entity_decode( wp_strip_all_tags( wc_price( (float) $h['new_value'] ) ), ENT_QUOTES, 'UTF-8' ) : (string) $h['new_value'];
			$detail = null !== $day && '' !== (string) $day ? sprintf( __( '%1$s on %2$s', 'cx-sidrena' ), $amount, (string) $day ) : $amount;
			if ( '' !== (string) $h['note'] ) {
				$detail .= ' · ' . (string) $h['note'];
			}
			$add( $h['changed_at'], '✎', sprintf( __( 'Bazna cijena: %s', 'cx-sidrena' ), (string) get_post_field( 'post_title', (int) $h['product_id'], 'raw' ) ), $detail );
		}
		$wpdb->suppress_errors( $suppress );

		$store  = CX_Sidrena_Archive::instance();
		$folder = $store->get_archive_dir();
		$built  = array();
		if ( '' !== $folder && is_dir( $folder ) && function_exists( 'cx_sidrena_dir_list' ) ) {
			$ctx = $store->owner_context();
			foreach ( cx_sidrena_dir_list( trailingslashit( $folder ), array( '*.xml', '*.csv' ) ) as $path ) {
				$name = basename( $path );
				$p    = $store->parse_name( $name );
				if ( null === $p || (int) $p['pohrana'] < 1 ) {
					continue;
				}
				$o = $store->file_owner( $name, $ctx );
				if ( 'legacy' === $o['owner'] ) {
					continue;
				}
				$key = $o['owner'] . ':' . $o['code'] . ':' . (int) $p['pohrana'];
				$at  = $store->archive_file_timestamp( $name, $path );
				if ( ! isset( $built[ $key ] ) || $built[ $key ]['at'] < $at ) {
					$built[ $key ] = array( 'at' => $at, 'owner' => $o, 'pohrana' => (int) $p['pohrana'] );
				}
			}
			uasort(
				$built,
				static function ( $a, $b ) {
					return $b['at'] <=> $a['at'];
				}
			);
			$places = CX_Sidrena_Poslovnice::instance();
			foreach ( array_slice( $built, 0, self::RECENT_ROWS ) as $b ) {
				if ( 'webshop' === $b['owner']['owner'] ) {
					$where = __( 'Webshop', 'cx-sidrena' );
				} elseif ( 'all' === $b['owner']['owner'] ) {
					$where = __( 'The same price list for all places of sale', 'cx-sidrena' );
				} else {
					$row   = $places->get_by_oznaka( $b['owner']['code'] );
					$where = is_array( $row ) && '' !== (string) $row['naziv'] ? (string) $row['naziv'] : $b['owner']['code'];
				}
				$add( $b['at'], '↻', __( 'New price list published', 'cx-sidrena' ), sprintf( __( 'storage number %1$d · %2$s', 'cx-sidrena' ), $b['pohrana'], $where ) );
			}
		}

		usort(
			$rows,
			static function ( $a, $b ) {
				return $b['at'] <=> $a['at'];
			}
		);
		$rows = array_slice( $rows, 0, self::RECENT_ROWS );
		foreach ( $rows as $i => $r ) {
			$rows[ $i ]['when'] = self::recent_when( $r['at'], $now );
		}

		return $rows;
	}

	private static function recent_when( $at, $now ) {
		$day = CX_Sidrena_Archive::legal_date( 'Y-m-d', $at );
		if ( CX_Sidrena_Archive::legal_date( 'Y-m-d', $now ) === $day ) {
			return sprintf( __( 'today at %s', 'cx-sidrena' ), CX_Sidrena_Archive::legal_date( 'H:i', $at ) );
		}
		$yesterday = new DateTime( '@' . $now );
		$yesterday->setTimezone( CX_Sidrena_Archive::legal_timezone() );
		$yesterday->modify( '-1 day' );
		if ( $yesterday->format( 'Y-m-d' ) === $day ) {
			return sprintf( __( 'yesterday at %s', 'cx-sidrena' ), CX_Sidrena_Archive::legal_date( 'H:i', $at ) );
		}

		return CX_Sidrena_Archive::legal_date( 'j.n.Y.', $at );
	}

	public function legal_row() {
		$opts = CX_Sidrena_Settings::instance();
		if ( $opts->is_b2b_only() ) {
			return null;
		}
		$title = self::legal_word_is_oib() ? __( 'The OIB in the price list\'s name', 'cx-sidrena' ) : __( 'The registration number in the price list\'s name', 'cx-sidrena' );
		$to    = self::settings_at( 'cx-oib-row' );
		$id    = $opts->legal_id();
		if ( '' === $id ) {
			return self::law_row( 'cx-row-legal', 'red', $title, __( 'Not entered.', 'cx-sidrena' ), array( self::link_button( _x( 'Enter', 'button: the number', 'cx-sidrena' ), $to, true ) ) );
		}
		$kind  = $opts->legal_kind();
		$words = array(
			'tvrtka' => _x( 'Company', 'kind of trader', 'cx-sidrena' ),
			'obrt'   => __( 'Craft', 'cx-sidrena' ),
			'opg'    => __( 'Family farm', 'cx-sidrena' ),
		);
		$number = 'tvrtka' === $kind ? 'OIB ' . $id : sprintf( __( 'registration number %s', 'cx-sidrena' ), $id );
		$addr   = trim( (string) $opts->get( 'file_adresa', '' ) );
		$parts  = array( $words[ $kind ], $number, '' !== $addr ? $addr : $opts->default_file_address() );

		return self::law_row( 'cx-row-legal', 'green', $title, implode( ' · ', $parts ), array( self::link_button( __( 'Change', 'cx-sidrena' ), $to ) ) );
	}

	public function bazna_row() {
		$s    = $this->scan();
		$text = count( $s['missing'] ) > 0 || $s['total'] < 1
			? sprintf( _n( '%1$d of %2$d product has a bazna cijena.', '%1$d of %2$d products have a bazna cijena.', $s['total'], 'cx-sidrena' ), $s['with'], $s['total'] )
			: sprintf( _n( 'All %d products have a bazna cijena.', 'All %d products have a bazna cijena.', $s['total'], 'cx-sidrena' ), $s['total'] );
		$out = CX_Sidrena_Product_Meta::instance()->excluded_count();
		if ( $out > 0 ) {
			$text .= ' ' . sprintf( __( 'Left out of the price list: %d.', 'cx-sidrena' ), $out );
		}
		if ( $s['late'] ) {
			$text .= ' ' . sprintf( _n( 'For %d product the bazna cijena date is later than expected.', 'For %d products the bazna cijena date is later than expected.', count( $s['late'] ), 'cx-sidrena' ), count( $s['late'] ) );
		}
		if ( $s['two_cat'] ) {
			$text .= ' ' . sprintf( _n( '%d product has two categories with different dates, so the earlier one is used.', '%d products have two categories with different dates, so the earlier one is used.', count( $s['two_cat'] ), 'cx-sidrena' ), count( $s['two_cat'] ) );
		}
		$title = __( 'A bazna cijena on every product', 'cx-sidrena' );
		if ( ! $s['missing'] && ! $s['two_cat'] && ! $s['late'] ) {
			return self::law_row( 'cx-row-bazna', 'green', $title, $text, array( self::link_button( __( 'List', 'cx-sidrena' ), admin_url( 'edit.php?post_type=product' ) ) ) );
		}
		$yellow = $s['missing'] || $s['late'];

		return self::law_row( 'cx-row-bazna', $yellow ? 'yellow' : 'green', $title, $text );
	}

	public function display_row( $display ) {
		if ( ! $display ) {
			return null;
		}
		$title = __( 'The customer sees the bazna cijena', 'cx-sidrena' );
		$again = 'again';
		if ( 'checked' === $display['state'] && $display['missed'] ) {
			$text = self::display_missed_text( $display['missed'] );

			return self::law_row( 'cx-row-display', 'yellow', $title, $text, array( self::link_button( __( 'View the product', 'cx-sidrena' ), $display['url'], false, true ), $again ) );
		}
		if ( $display['seen'] ) {
			$seen = get_option( self::SEEN_DISPLAY, array() );
			$at   = is_array( $seen ) && ! empty( $seen['at'] ) ? (int) $seen['at'] : time();
			$name = (string) get_post_field( 'post_title', (int) $display['product'], 'raw' );
			$text = sprintf( __( 'Checked %1$s on the page of the product %2$s', 'cx-sidrena' ), CX_Sidrena_Archive::legal_when( $at ), $name );

			return self::law_row( 'cx-row-display', 'green', $title, $text, array( $again ) );
		}
		if ( 'unchecked' === $display['state'] ) {
			return self::law_row( 'cx-row-display', 'grey', $title, __( 'What customers see on a product page was not checked: the page could not be opened here.', 'cx-sidrena' ), array( $again ) );
		}
		if ( 'none' === $display['state'] ) {
			return self::law_row( 'cx-row-display', 'busy', $title, __( 'Checking what customers see on a product page…', 'cx-sidrena' ) );
		}

		return null;
	}

	public function cjenik_twice_row() {
		if ( 'no' === CX_Sidrena_Settings::instance()->get( 'cjenik_link' ) ) {
			return null;
		}
		$seen = get_option( self::SEEN_DISPLAY, null );
		$ctx  = $this->display_context();
		if ( ! is_array( $seen ) || ! isset( $seen['theme'], $seen['template'], $seen['state'] ) || $seen['theme'] !== $ctx['theme'] || $seen['template'] !== $ctx['template'] || 'checked' !== $seen['state'] ) {
			return null;
		}
		$twice = false;
		foreach ( self::DISPLAY_WIDTHS as $w ) {
			$twice = $twice || ( isset( $seen['widths'][ $w ]['cjenik'] ) && true === $seen['widths'][ $w ]['cjenik'] );
		}
		if ( ! $twice ) {
			return null;
		}

		return self::law_row( 'cx-row-x-cjenik', 'yellow', '', __( "Your shop's pages have two links to the price list: the one Cx-sidrena adds at the bottom and another one. If both lead to the public price list, you can turn off Cx-sidrena's. If the other one leads elsewhere, change it or remove it.", 'cx-sidrena' ), array( self::link_button( __( 'Open Settings', 'cx-sidrena' ), CX_Sidrena_Admin::url( 'settings', array( 'section' => 'basic' ) ) . '#cx-set-f-cx_cjenik_link' ) ) );
	}

	public function n30_off() {
		return CX_Sidrena_Plugin::woocommerce_active() && function_exists( 'cx_sidrena_n30_display_enabled' ) && ! cx_sidrena_n30_display_enabled()
			&& ! ( class_exists( 'CX_Sidrena_Compat' ) && CX_Sidrena_Compat::lowest_price_plugin_active() );
	}

	public function n30_row() {
		if ( ! function_exists( 'cx_sidrena_n30_display_enabled' ) ) {
			return null;
		}
		$title = __( 'The lowest price in 30 days on sales', 'cx-sidrena' );
		if ( $this->n30_off() ) {
			return self::law_row( 'cx-row-n30', 'yellow', $title, __( 'Turned off: customers on sales do not see the lowest price in 30 days.', 'cx-sidrena' ), array( 'n30on' ) );
		}
		$n = (int) $this->scan()['on_sale'];
		$text = sprintf( _n( '%d product is on sale, the line with the lowest price is on', '%d products are on sale, the line with the lowest price is on', $n, 'cx-sidrena' ), $n );

		return self::law_row( 'cx-row-n30', 'green', $title, $text, array( self::link_button( __( 'Appearance', 'cx-sidrena' ), self::settings_at( 'cx-n30' ) ) ) );
	}

	public function places_row() {
		$opts = CX_Sidrena_Settings::instance();
		if ( $opts->is_b2b_only() ) {
			return null;
		}
		$title  = __( 'A price list for each place of sale', 'cx-sidrena' );
		$to     = self::settings_at( 'cx-outlets' );
		$places = CX_Sidrena_Poslovnice::instance();
		if ( $opts->is_isti_cjenik() ) {
			return self::law_row( 'cx-row-places', 'green', $title, __( 'The same price list for all places of sale is on: the webshop and every place of sale publish one price list.', 'cx-sidrena' ), array( self::link_button( __( 'Price list', 'cx-sidrena' ), self::settings_at( 'cx-isti-cjenik' ) ) ) );
		}
		$names = array( __( 'Webshop', 'cx-sidrena' ) );
		foreach ( $places->all() as $row ) {
			$name = self::place_name( $row );
			$code = strtoupper( $opts->normalize_oznaka( (string) $row['oznaka'] ) );
			if ( 'WEBSHOP' === $code ) {
				if ( ! $places->is_row_published( $row ) ) {
					$text = sprintf( __( 'Place of sale %1$s has the label %2$s, which stands for the webshop, so its own items, imported or entered by hand, end up in the webshop\'s price list. %1$s has not published a price list yet: give it another label.', 'cx-sidrena' ), $name, $code );

					return self::law_row( 'cx-row-places', 'red', $title, $text, array( self::link_button( __( 'Change the label', 'cx-sidrena' ), $to, true ) ) );
				}
				$text = sprintf( __( 'Place of sale %1$s has the label %2$s, which stands for the webshop, so its own items, imported or entered by hand, end up in the webshop\'s price list. %1$s has already published a price list, so its label no longer changes here. Tell us and we will correct it.', 'cx-sidrena' ), $name, $code );

				return self::law_row( 'cx-row-places', 'red', $title, $text, array( 'tell' ) );
			}
			$names[] = $name;
		}

		return self::law_row( 'cx-row-places', 'green', $title, implode( ' · ', $names ), array( self::link_button( __( 'Price list', 'cx-sidrena' ), $to ) ) );
	}

	public static function public_links() {
		$opts = CX_Sidrena_Settings::instance();
		if ( $opts->is_b2b_only() ) {
			return array();
		}
		$ff     = CX_Sidrena_Feed_Files::instance();
		$routes = CX_Sidrena_Feed_Routes::instance();
		$out    = array();
		$files  = static function ( $name, $oznaka ) use ( &$out, $ff, $routes ) {
			$out[] = array( 'name' => $name, 'url' => $ff->get_public_url( '', $oznaka ), 'copy' => true );
			if ( $routes->scope_has_both( $oznaka ) ) {
				$out[] = array( 'name' => $name . ' · ' . __( 'Services', 'cx-sidrena' ), 'url' => $ff->get_public_url( '', $oznaka, 'usluga' ), 'copy' => true );
			}
		};
		$files( __( 'Webshop', 'cx-sidrena' ), '' );
		if ( ! $opts->is_isti_cjenik() ) {
			$places = CX_Sidrena_Poslovnice::instance();
			foreach ( $places->all() as $row ) {
				if ( $places->is_row_published( $row ) ) {
					$files( self::place_name( $row ), (string) $row['oznaka'] );
				}
			}
		}
		$out[] = array( 'name' => __( 'Price list page', 'cx-sidrena' ), 'url' => $ff->get_cjenik_url(), 'copy' => false );
		$out[] = array( 'name' => __( 'Archive', 'cx-sidrena' ), 'url' => $ff->get_archive_url(), 'copy' => false );

		return $out;
	}

	private static function place_name( array $row ) {
		return '' !== (string) $row['naziv'] ? (string) $row['naziv'] : (string) $row['oznaka'];
	}

	public function extra_rows() {
		$opts  = CX_Sidrena_Settings::instance();
		$rows  = array();
		$items = self::settings_at( 'cx-items' );
		if ( $this->address_missing() ) {
			$rows[] = self::law_row( 'cx-row-x-address', 'yellow', '', __( 'Shop address is missing. The price list file is named after the web address.', 'cx-sidrena' ), array( self::link_button( __( 'Open Settings', 'cx-sidrena' ), self::settings_at( 'cx-public' ) ) ) );
		}
		$lines = array();
		$unpub = CX_Sidrena_Catalog::instance()->unpublished_services();
		if ( count( $unpub ) > 3 ) {
			$lines[] = sprintf( __( 'Services not in the price list because they have no date or bazna cijena: %d.', 'cx-sidrena' ), count( $unpub ) );
		} else {
			foreach ( $unpub as $one ) {
				if ( 'no_bazna' === $one['reason'] ) {
					$lines[] = sprintf( __( 'Service %1$s is not in the price list because it has no bazna cijena. Enter its price on %2$s as the bazna cijena.', 'cx-sidrena' ), $one['naziv'], rtrim( CX_Sidrena_Money::customer_date( $one['date'] ), '.' ) );
				} elseif ( 'no_date' === $one['reason'] ) {
					$lines[] = sprintf( __( 'Service %s is not in the price list because its bazna cijena has no date. Enter the day the bazna cijena is from.', 'cx-sidrena' ), $one['naziv'] );
				} else {
					$lines[] = sprintf( __( 'Service %s is not in the price list because it has no date and no bazna cijena. Enter the day you started offering it (10.9.2026. for any day before) and its price on that day.', 'cx-sidrena' ), $one['naziv'] );
				}
			}
		}
		$bad = CX_Sidrena_Catalog::instance()->bad_dates();
		if ( $bad['count'] > 3 ) {
			$lines[] = sprintf( __( 'Items in the price list whose date is not a real date: %d. Correct them in the table.', 'cx-sidrena' ), $bad['count'] );
		} else {
			foreach ( $bad['first'] as $one ) {
				$lines[] = 'usluga' === $one['vrsta']
					? sprintf( __( 'Service %1$s is in the price list, but its date is not a real date: %2$s. Correct it to the day you started offering it, e.g. 10.9.2026.', 'cx-sidrena' ), $one['naziv'], $one['date'] )
					: sprintf( __( 'Product %1$s is in the price list, but its date is not a real date: %2$s. Correct it to the day you started offering it, e.g. 10.9.2026.', 'cx-sidrena' ), $one['naziv'], $one['date'] );
			}
		}
		foreach ( $lines as $i => $line ) {
			$rows[] = self::law_row( 'cx-row-x-items-' . ( $i + 1 ), 'yellow', '', $line, array( self::link_button( __( 'Additional items', 'cx-sidrena' ), $items ) ) );
		}
		$upit = CX_Sidrena_Upit::instance()->count_products();
		if ( $upit > 0 ) {
			$rows[] = self::law_row( 'cx-row-x-upit', 'yellow', '', sprintf( __( 'Products without a displayed price, in Services with price by agreement: %d.', 'cx-sidrena' ), $upit ), array( self::link_button( __( 'Additional items', 'cx-sidrena' ), self::settings_at( 'cx-upit' ) ) ) );
		}
		if ( ! $opts->is_isti_cjenik() ) {
			foreach ( CX_Sidrena_Poslovnice::instance()->problems() as $i => $place ) {
				$rows[] = $this->place_problem_row( $place, $i + 1 );
			}
		}
		if ( $this->own_badge_theme() ) {
			$rows[] = self::law_row( 'cx-row-x-badge', 'yellow', '', __( 'Your theme shows its own discount percentage. Cx-sidrena cannot check how it is calculated.', 'cx-sidrena' ), array( self::link_button( __( 'Hide it', 'cx-sidrena' ), self::settings_at( 'cx-badge' ) ), 'tell' ) );
		}
		if ( $this->vat_off() ) {
			$rows[] = self::law_row( 'cx-row-x-vat', 'yellow', '', __( 'The shop shows prices without VAT. The law requires the retail price to include taxes, so the bazna cijena and the price list include VAT, and the price next to the bazna does not. Turn on showing prices with VAT.', 'cx-sidrena' ), array( self::link_button( __( 'Open the tax settings', 'cx-sidrena' ), admin_url( 'admin.php?page=wc-settings&tab=tax' ) ) ) );
		}
		$late = $this->cron_late();
		if ( null !== $late ) {
			$rows[] = self::law_row( 'cx-cron-late', 'yellow', '', CX_Sidrena_Cron_Watch::late_text( $late ), array( self::link_button( __( 'Open Settings', 'cx-sidrena' ), self::settings_at( 'cx-advanced' ) ) ) );
		}
		$hist_at = $this->history_errors_at();
		if ( null !== $hist_at ) {
			$rows[] = self::law_row( 'cx-row-x-history', 'yellow', '', sprintf( __( 'Some changes were not recorded in the price history, the last one %s. Prices are not affected.', 'cx-sidrena' ), CX_Sidrena_Archive::legal_when( $hist_at ) ), array( 'tell' ) );
		}

		return $rows;
	}

	public function vat_off() {
		return function_exists( 'wc_tax_enabled' ) && wc_tax_enabled() && 'incl' !== get_option( 'woocommerce_tax_display_shop', 'excl' )
			&& class_exists( 'WC_Tax' ) && array() !== (array) WC_Tax::get_base_tax_rates();
	}

	private function place_problem_row( array $place, $n ) {
		$red  = in_array( $place['type'], array( 'same_code_webshop', 'same_code_pair' ), true );
		$tell = 'same_code_pair' === $place['type'] && $place['locked'];
		switch ( $place['type'] ) {
			case 'no_address':
				$text = sprintf( __( "Place of sale %s has no address, so that part of its price list's file name is empty. Enter the address.", 'cx-sidrena' ), $place['naziv'] );
				break;
			case 'no_kind':
				$text = sprintf( __( "Place of sale %s has no type, so that part of its price list's file name is empty. Enter the type, e.g. prodavaonica.", 'cx-sidrena' ), $place['naziv'] );
				break;
			case 'no_both':
				$text = sprintf( __( "Place of sale %s has no address and no type, so those parts of its price list's file name are empty. Enter both.", 'cx-sidrena' ), $place['naziv'] );
				break;
			case 'same_code_webshop':
				$text = $place['locked']
					? sprintf( __( "Place of sale %1\$s has the label %2\$s, which the webshop also has, so their price lists share one archive and one storage number. %1\$s has already published a price list, so its label no longer changes: give the webshop another label in Places of sale. The address of the webshop's price list stays the same.", 'cx-sidrena' ), $place['naziv'], $place['oznaka'] )
					: sprintf( __( 'Place of sale %1$s has the label %2$s, which the webshop also has, so their price lists share one archive and one storage number. %1$s has not published a price list yet: give it another label in Places of sale. The webshop keeps %2$s.', 'cx-sidrena' ), $place['naziv'], $place['oznaka'] );
				break;
			case 'same_code_pair':
				$text = $place['locked']
					? sprintf( __( 'Places of sale %1$s and %2$s have the labels %3$s and %4$s, which differ only in letter case, so their price lists share one archive and one storage number. Both have already published price lists, so their labels no longer change here. Tell us and we will correct it.', 'cx-sidrena' ), $place['naziv'], $place['naziv2'], $place['oznaka'], $place['oznaka2'] )
					: sprintf( __( 'Places of sale %1$s and %2$s have the labels %3$s and %4$s, which differ only in letter case, so their price lists share one archive and one storage number. %2$s has not published a price list yet: give it another label in Places of sale.', 'cx-sidrena' ), $place['naziv'], $place['naziv2'], $place['oznaka'], $place['oznaka2'] );
				break;
			default:
				$text = sprintf( __( 'Place of sale %s has no products, so it has no price list.', 'cx-sidrena' ), $place['naziv'] );
		}

		return self::law_row( 'cx-row-x-place-' . (int) $n, $red ? 'red' : 'yellow', '', $text, array( $tell ? 'tell' : self::link_button( __( 'Price list', 'cx-sidrena' ), self::settings_at( 'cx-outlets' ) ) ) );
	}

	public function row_html( $row, $toggle = '' ) {
		if ( ! is_array( $row ) ) {
			return '';
		}
		$ff    = CX_Sidrena_Feed_Files::instance();
		$level = (string) $row['level'];
		$icon  = 'green' === $level ? '✓' : ( 'grey' === $level ? '–' : ( 'busy' === $level ? '…' : '!' ) );
		$title = '' !== $row['title'] ? '<span class="cx-row__title">' . $ff->text_html( $row['title'], true ) . '</span>' : '';
		$desc  = '' !== $row['text'] ? '<span class="cx-row__desc">' . $ff->text_html( $row['text'], true ) . '</span>' : '';
		$lab   = '' !== $toggle
			? sprintf( '<button type="button" class="cx-row__lab cx-row__toggle" aria-expanded="false" aria-controls="%1$s">%2$s%3$s</button>', esc_attr( $toggle ), $title, $desc )
			: '<div class="cx-row__lab">' . $title . $desc . '</div>';
		$ctl   = '';
		foreach ( $row['buttons'] as $b ) {
			if ( is_array( $b ) ) {
				$ctl .= sprintf( '<a class="button%1$s" href="%2$s"%3$s>%4$s</a>', $b['main'] ? ' button-primary' : '', esc_url( $b['url'] ), $b['blank'] ? ' target="_blank" rel="noopener noreferrer"' : '', esc_html( $b['label'] ) );
			} elseif ( 'again' === $b ) {
				$ctl .= sprintf( '<button type="button" class="button cx-display__again">%s</button>', esc_html__( 'Check again', 'cx-sidrena' ) );
			} elseif ( 'tell' === $b ) {
				$ctl .= sprintf( '<a class="button cx-tell-link" href="%1$s">%2$s</a>', esc_url( self::report_links()['bug']['url'] ), esc_html__( 'Tell us', 'cx-sidrena' ) );
			} elseif ( 'n30on' === $b ) {
				$ctl .= '<form method="post" class="cx-n30-form" action="' . esc_url( self::url() ) . '">'
					. wp_nonce_field( 'cx_sidrena_n30_on', 'cx_sidrena_status_nonce', true, false )
					. '<input type="hidden" name="cx_sidrena_status_action" value="n30_on" />'
					. '<button type="submit" class="button button-primary">' . esc_html__( 'Turn on', 'cx-sidrena' ) . '</button></form>';
			}
		}
		if ( '' !== $toggle ) {
			$ctl .= '<span class="cx-row__chev" aria-hidden="true">›</span>';
		}

		return sprintf(
			'<div class="cx-row cx-row--%1$s" id="%2$s" data-level="%1$s"%3$s><span class="cx-row__ic" aria-hidden="true">%4$s</span>%5$s<div class="cx-row__ctl">%6$s</div></div>',
			esc_attr( $level ),
			esc_attr( (string) $row['id'] ),
			'busy' === $level ? ' aria-busy="true"' : '',
			esc_html( $icon ),
			$lab,
			$ctl
		);
	}

	public function address_missing() {
		if ( '' !== trim( (string) CX_Sidrena_Settings::instance()->get( 'file_adresa', '' ) ) ) {
			return false;
		}
		$store = array( 'woocommerce_store_address', 'woocommerce_store_address_2', 'woocommerce_store_postcode', 'woocommerce_store_city' );

		return array() === array_filter( array_map( 'trim', array_map( 'strval', array_map( 'get_option', $store ) ) ), 'strlen' );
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

	public function takeover_view() {
		$done = $this->takeover();
		if ( null === $done ) {
			return null;
		}
		$off = array();
		if ( ! empty( $done['off'] ) && is_array( $done['off'] ) ) {
			foreach ( $done['off'] as $name ) {
				$off[] = CX_Sidrena_Migration::shown_name( (string) $name );
			}
			$off = array_values( array_unique( $off ) );
		}
		$from  = $off ? implode( ', ', $off ) : ( isset( $done['od'] ) && 'brendigo' === $done['od'] ? 'BAZNA – Bazne cijene i cjenici' : 'Sidrena i bazna cijena' );
		$marks = null;
		if ( isset( $done['oznake'] ) && is_array( $done['oznake'] ) ) {
			$marks = empty( $done['oznake']['gotovo'] ) ? 'running' : self::marks_rows( $done['oznake'] );
		}

		return array(
			'from'    => $from,
			'off'     => implode( ', ', $off ),
			'options' => isset( $done['options'] ) ? (int) $done['options'] : 0,
			'files'   => isset( $done['files'] ) ? (int) $done['files'] : 0,
			'marks'   => $marks,
		);
	}

	private static function marks_rows( array $state ) {
		$what    = array(
			'iskljucenje' => _x( 'Leave out of the price list', 'a mark moved from products', 'cx-sidrena' ),
			'neto'        => __( 'Net quantity', 'cx-sidrena' ),
			'vrsta'       => __( 'Kind (goods or service)', 'cx-sidrena' ),
			'ean'         => _x( 'EAN', 'a mark moved from products', 'cx-sidrena' ),
			'barkod'      => __( 'Barcode', 'cx-sidrena' ),
		);
		$reasons = array(
			'nejasno'       => __( 'unclear number (e.g. 1.500)', 'cx-sidrena' ),
			'nije_ean'      => __( 'not an EAN', 'cx-sidrena' ),
			'mjesovito'     => __( 'only some variations are services', 'cx-sidrena' ),
			'samo_roditelj' => __( 'not set on its variations', 'cx-sidrena' ),
			'virtualni'     => __( 'virtual, kind not set', 'cx-sidrena' ),
			'ne_cita'       => __( 'not written like 250 g', 'cx-sidrena' ),
			'odbijeno'      => __( 'invalid quantity', 'cx-sidrena' ),
			'roditelj'      => __( 'on a product with variations', 'cx-sidrena' ),
		);
		$rows = array();
		$any  = false;
		foreach ( $what as $key => $label ) {
			$counts = isset( $state[ $key ] ) && is_array( $state[ $key ] ) ? $state[ $key ] : array();
			$not    = array();
			foreach ( $reasons as $reason => $text ) {
				if ( ! empty( $counts[ $reason ] ) ) {
					$not[] = (int) $counts[ $reason ] . ' (' . $text . ')';
				}
			}
			$moved  = isset( $counts['preneseno'] ) ? (int) $counts['preneseno'] : 0;
			$kept   = isset( $counts['preskoceno'] ) ? (int) $counts['preskoceno'] : 0;
			$any    = $any || $moved || $kept || $not;
			$rows[] = array( 'what' => $label, 'moved' => $moved, 'kept' => $kept, 'not' => $not ? implode( ', ', $not ) : '–' );
		}

		return $any ? $rows : array();
	}

	public static function environment( $sep = "\n" ) {
		$theme = wp_get_theme();
		$lines = array(
			'Cx-sidrena ' . CX_SIDRENA_VERSION,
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
		$body  = rawurlencode( "\n\n" . self::report_data() );
		$links = array();
		foreach ( self::report_kinds() as $key => $kind ) {
			$links[ $key ] = array(
				'url'   => 'mailto:' . self::MAIL . '?subject=' . rawurlencode( $kind['subject'] ) . '&body=' . $body,
				'label' => $kind['label'],
			);
		}

		return $links;
	}

	private static function report_kinds() {
		$hint = __( 'E.g. I click Refresh now and nothing happens.', 'cx-sidrena' );

		return array(
			'bug'     => array(
				'label'   => __( 'Report a bug', 'cx-sidrena' ),
				'segment' => __( "Something doesn't work", 'cx-sidrena' ),
				'title'   => __( "Tell us what doesn't work", 'cx-sidrena' ),
				'subject' => __( "Cx-sidrena: something doesn't work", 'cx-sidrena' ),
				'hint'    => $hint,
			),
			'feature' => array(
				'label'   => __( 'Suggest a feature', 'cx-sidrena' ),
				'segment' => __( 'Suggestion', 'cx-sidrena' ),
				'title'   => __( 'Suggest an improvement', 'cx-sidrena' ),
				'subject' => __( 'Cx-sidrena: suggestion', 'cx-sidrena' ),
				'hint'    => __( 'What would you like Cx-sidrena to do?', 'cx-sidrena' ),
			),
			'mail'    => array(
				'label'   => __( 'Email us', 'cx-sidrena' ),
				'segment' => __( 'Question', 'cx-sidrena' ),
				'title'   => __( 'Write to us', 'cx-sidrena' ),
				'subject' => __( 'Cx-sidrena: question', 'cx-sidrena' ),
				'hint'    => $hint,
			),
		);
	}

	public static function report_data() {
		static $data = null;
		if ( null !== $data ) {
			return $data;
		}
		$lines = array( self::environment() );
		$pill  = CX_Sidrena_Admin::pill();
		if ( is_array( $pill ) ) {
			$lines[] = sprintf( __( 'Status: %s', 'cx-sidrena' ), $pill[1] );
		}
		$lines[] = sprintf( __( 'Shop: %s', 'cx-sidrena' ), home_url() );
		$data    = implode( "\n", $lines );

		return $data;
	}

	public static function report_sheet() {
		$links = self::report_links();
		$kinds = self::report_kinds();
		foreach ( $kinds as $key => $kind ) {
			$kinds[ $key ]['url'] = $links[ $key ]['url'];
		}

		return array(
			'mail'  => self::MAIL,
			'data'  => self::report_data(),
			'kinds' => $kinds,
			'texts' => array(
				'field'   => __( 'What happened?', 'cx-sidrena' ),
				'with'    => __( 'This goes with your message, so you do not have to look anything up:', 'cx-sidrena' ),
				'from'    => __( 'It is sent from your e-mail address, to sidrena@cx-core.com.', 'cx-sidrena' ),
				'open'    => __( 'Open in your e-mail program', 'cx-sidrena' ),
				'empty'   => __( 'Write one sentence, then send.', 'cx-sidrena' ),
				'ready'   => __( 'The message is ready in your e-mail program.', 'cx-sidrena' ),
				'readyTo' => __( 'Send it from there, to sidrena@cx-core.com. We reply to the address you send it from.', 'cx-sidrena' ),
				'done'    => __( 'Done', 'cx-sidrena' ),
				'close'   => __( 'Close', 'cx-sidrena' ),
			),
		);
	}

	public function plugin_row_meta( $links, $file ) {
		if ( plugin_basename( CX_SIDRENA_FILE ) === $file ) {
			foreach ( self::report_kinds() as $key => $kind ) {
				$to      = add_query_arg( array( 'page' => 'sidrena-cijena', 'cx_tell' => $key ), admin_url( 'admin.php' ) );
				$links[] = '<a href="' . esc_url( $to ) . '">' . esc_html( $kind['label'] ) . '</a>';
			}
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
					'title'    => __( 'The customer sees the bazna cijena', 'cx-sidrena' ),
					'checking' => __( 'Checking what customers see on a product page…', 'cx-sidrena' ),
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
					'cjenik'  => $bool( $r, 'cjenik' ),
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
				'row'    => $this->row_html( $this->display_row( $this->display_state() ) ),
				'card'   => $this->card_html( $this->hero() ),
				'cjenik' => $this->row_html( $this->cjenik_twice_row() ),
			)
		);
	}

	public function problem_rows( array $kinds = array(), $limit = 0 ) {
		$rows = array();
		$more = 0;
		foreach ( $this->problems() as $p ) {
			if ( $kinds && ! in_array( $p['problem'], $kinds, true ) ) {
				continue;
			}
			if ( $limit > 0 && count( $rows ) >= $limit ) {
				$more++;
				continue;
			}
			$rows[] = array_merge( $p, $this->item( $p['id'] ) );
		}

		return array( 'rows' => $rows, 'more' => $more );
	}
}
