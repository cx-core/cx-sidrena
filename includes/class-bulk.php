<?php

defined( 'ABSPATH' ) || exit;

final class CX_Sidrena_Bulk {

	const OPTION = 'cx_sidrena_bulk';

	const ITEMS_OPTION = 'cx_sidrena_bulk_items';

	const CRON_HOOK = 'cx_sidrena_bulk_run';

	const STALE = 300;

	const CRON_BUDGET = 20;

	const POLL_BUDGET = 8;

	const POLL_ROWS = 40;

	const MAX_SKIPPED_ROWS = 500;

	const KINDS = array(
		'fill'   => 'CX_Sidrena_Fill',
		'import' => 'CX_Sidrena_Import',
	);

	public static function register() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_cron' ) );
		add_action( 'admin_init', array( __CLASS__, 'keep_going' ) );
	}

	public static function keep_going() {
		if ( self::running() && ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time(), self::CRON_HOOK );
		}
	}

	public static function get() {
		global $wpdb;
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) );
		$job = null === $raw ? null : maybe_unserialize( $raw );

		return is_array( $job ) && ! empty( $job['id'] ) ? $job : null;
	}

	public static function running() {
		$job = self::get();

		return $job && empty( $job['finished'] ) ? $job : null;
	}

	private static function save( array $job ) {
		$job['touched'] = time();
		wp_cache_delete( self::OPTION, 'options' );
		update_option( self::OPTION, $job, false );
	}

	public static function start( array $job, $items = null, $prepare = null ) {
		if ( ! self::lock( 'bulk_start', 30 ) ) {
			return self::running_error();
		}
		try {
			if ( self::running() ) {
				return self::running_error();
			}
			if ( null !== $prepare ) {
				$more = call_user_func( $prepare );
				if ( is_wp_error( $more ) ) {
					return $more;
				}
				$job = array_merge( $job, (array) $more );
			}
			$job = array_merge(
				array(
					'v'            => 1,
					'id'           => strtolower( wp_generate_password( 32, false, false ) ),
					'kind'         => 'fill',
					'via'          => 'status',
					'conf'         => 0,
					'by'           => '',
					'on'           => '',
					'user'         => get_current_user_id(),
					'total'        => 0,
					'pos'          => 0,
					'updated'      => 0,
					'skipped'      => 0,
					'skipped_rows' => array(),
					'in_step'      => false,
					'crash_pos'    => -1,
					'crashes'      => 0,
					'started'      => time(),
					'finished'     => false,
					'finished_at'  => 0,
				),
				$job
			);
			wp_cache_delete( self::ITEMS_OPTION, 'options' );
			if ( null !== $items ) {
				update_option( self::ITEMS_OPTION, array_values( array_map( 'intval', $items ) ), false );
			} else {
				delete_option( self::ITEMS_OPTION );
			}
			self::save( $job );
			if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
				wp_schedule_single_event( time(), self::CRON_HOOK );
			}

			return $job;
		} finally {
			self::unlock( 'bulk_start' );
		}
	}

	private static function running_error() {
		return new WP_Error( 'running', __( 'Another fill or import is running. Wait for it to finish.', 'cx-sidrena' ) );
	}

	public static function items() {
		wp_cache_delete( self::ITEMS_OPTION, 'options' );
		$items = get_option( self::ITEMS_OPTION, array() );

		return is_array( $items ) ? array_map( 'intval', $items ) : array();
	}

	public static function step( $budget, $max_rows = PHP_INT_MAX ) {
		if ( ! CX_Sidrena_Plugin::woocommerce_active() || ! self::running() || ! self::lock( 'bulk_step', self::STALE ) ) {
			return self::get();
		}
		$who = get_current_user_id();
		try {
			$job = self::running();
			if ( ! $job ) {
				return self::get();
			}
			$class = isset( self::KINDS[ $job['kind'] ] ) ? self::KINDS[ $job['kind'] ] : '';
			if ( '' === $class || ! class_exists( $class ) ) {
				return $job;
			}
			if ( function_exists( 'set_time_limit' ) ) {
				set_time_limit( (int) ceil( $budget ) + 60 );
			}
			ignore_user_abort( true );
			if ( ! empty( $job['user'] ) && (int) $job['user'] !== $who ) {
				wp_set_current_user( (int) $job['user'] );
			}

			$rows = call_user_func( array( $class, 'bulk_rows' ), $job );
			if ( ! empty( $job['in_step'] ) ) {
				if ( (int) $job['crash_pos'] === (int) $job['pos'] ) {
					++$job['crashes'];
				} else {
					$job['crash_pos'] = (int) $job['pos'];
					$job['crashes']   = 1;
				}
				if ( $job['crashes'] >= 2 && $job['pos'] < $job['total'] ) {
					$label = ! is_wp_error( $rows ) && isset( $rows[ $job['pos'] ] ) ? self::label( $class, $rows[ $job['pos'] ] ) : '';
					self::skip( $job, $label, __( 'Stopped twice on this row.', 'cx-sidrena' ) );
					++$job['pos'];
					$job['crashes'] = 0;
				}
			}
			$job['in_step'] = true;
			self::save( $job );

			$wrote = false;
			if ( is_wp_error( $rows ) ) {
				while ( $job['pos'] < $job['total'] ) {
					self::skip( $job, '', $rows->get_error_message() );
					++$job['pos'];
				}
			} else {
				$t0 = microtime( true );
				$n  = 0;
				while ( $job['pos'] < $job['total'] && $n < $max_rows && ( 0 === $n || microtime( true ) - $t0 < $budget ) ) {
					$row = isset( $rows[ $job['pos'] ] ) ? $rows[ $job['pos'] ] : null;
					$r   = null === $row ? array( 'result' => 'skipped', 'label' => '', 'message' => '' ) : call_user_func( array( $class, 'bulk_write' ), $job, $row );
					if ( 'updated' === $r['result'] ) {
						++$job['updated'];
						$wrote = $wrote || empty( $r['already'] );
					} else {
						self::skip( $job, (string) $r['label'], (string) $r['message'] );
					}
					++$job['pos'];
					++$n;
					self::save( $job );
				}
			}

			if ( $job['pos'] >= $job['total'] ) {
				$job['finished']    = true;
				$job['finished_at'] = time();
				call_user_func( array( $class, 'bulk_finish' ), $job );
			}
			$job['in_step'] = false;
			self::save( $job );
			if ( $wrote && class_exists( 'CX_Sidrena_Export' ) ) {
				CX_Sidrena_Export::instance()->queue_feed_after_change();
			}
			if ( empty( $job['finished'] ) && ! wp_next_scheduled( self::CRON_HOOK ) ) {
				wp_schedule_single_event( time(), self::CRON_HOOK );
			}

			return $job;
		} finally {
			if ( get_current_user_id() !== $who ) {
				wp_set_current_user( $who );
			}
			self::unlock( 'bulk_step' );
		}
	}

	private static function label( $class, $row ) {
		return method_exists( $class, 'bulk_label' ) ? (string) call_user_func( array( $class, 'bulk_label' ), $row ) : '';
	}

	private static function skip( array &$job, $label, $message ) {
		++$job['skipped'];
		if ( count( $job['skipped_rows'] ) < self::MAX_SKIPPED_ROWS ) {
			$job['skipped_rows'][] = array(
				'sku'     => (string) $label,
				'message' => (string) $message,
			);
		}
	}

	public static function cancel( $by = '' ) {
		if ( ! self::running() ) {
			return new WP_Error( 'not_running', __( 'Nothing is running.', 'cx-sidrena' ) );
		}
		if ( ! self::lock( 'bulk_step', self::STALE ) ) {
			return new WP_Error( 'busy', __( 'A step is being written right now. Try again in a minute.', 'cx-sidrena' ) );
		}
		try {
			$job = self::running();
			if ( ! $job ) {
				return self::get();
			}
			$left = (int) $job['total'] - (int) $job['pos'];
			$job['skipped']     += max( 0, $left );
			$job['pos']          = (int) $job['total'];
			$job['cancelled']    = array(
				'at'   => time(),
				'by'   => (string) $by,
				'left' => max( 0, $left ),
			);
			$job['finished']     = true;
			$job['finished_at']  = time();
			$job['in_step']      = false;
			$class               = isset( self::KINDS[ $job['kind'] ] ) ? self::KINDS[ $job['kind'] ] : '';
			if ( '' !== $class && class_exists( $class ) ) {
				call_user_func( array( $class, 'bulk_finish' ), $job );
			}
			self::save( $job );
			wp_clear_scheduled_hook( self::CRON_HOOK );

			return $job;
		} finally {
			self::unlock( 'bulk_step' );
		}
	}

	public static function run_cron() {
		self::step( self::CRON_BUDGET );
	}

	public static function shape( array $job ) {
		$view = array(
			'job'       => (string) $job['id'],
			'total'     => (int) $job['total'],
			'processed' => (int) $job['pos'],
			'finished'  => ! empty( $job['finished'] ),
		);
		if ( $view['finished'] ) {
			$view['result'] = array(
				'updated'      => (int) $job['updated'],
				'skipped'      => (int) $job['skipped'],
				'skipped_rows' => array_values( (array) $job['skipped_rows'] ),
			);
			if ( ! empty( $job['cancelled'] ) ) {
				$view['result']['cancelled'] = (int) $job['cancelled']['left'];
			}
		}

		return $view;
	}

	private static function lock( $name, $stale ) {
		global $wpdb;
		$opt = 'cx_sidrena_' . $name . '.lock';
		for ( $try = 0; $try < 2; $try++ ) {
			$suppress = $wpdb->suppress_errors( true );
			$ins      = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", $opt, (string) time() ) );
			$wpdb->suppress_errors( $suppress );
			if ( $ins ) {
				return true;
			}
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $opt ) );
			$at  = is_object( $row ) ? (string) $row->option_value : null;
			if ( null === $at ) {
				continue;
			}
			if ( (int) $at > time() - $stale ) {
				return false;
			}
			$took = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) time(), $opt, (string) $at ) );

			return 1 === (int) $took;
		}

		return false;
	}

	private static function unlock( $name ) {
		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => 'cx_sidrena_' . $name . '.lock' ) );
	}
}
