<?php

defined( 'ABSPATH' ) || exit;

final class CX_Sidrena_History {

	const TABLE         = 'cx_sidrena_history';
	const CONFIRMATIONS = 'cx_sidrena_confirmations';
	const CATALOG       = 'cx_sidrena_catalog_history';

	const DB_VERSION_OPTION = 'cx_sidrena_db_version';

	const SINCE_OPTION = 'cx_sidrena_history_since';

	const CATALOG_SINCE_OPTION = 'cx_sidrena_catalog_history_since';

	const CATALOG_KEYS = array(
		'_regular_price'        => 'cijena_redovna',
		'_sale_price'           => 'cijena_akcijska',
		'_sidrena_cijena'       => 'sidrena_cijena',
		'_sidrena_cijena_datum' => 'sidrena_datum',
	);

	const CHUNK = 500;

	const ERRORS_OPTION = 'cx_sidrena_history_errors';

	const RETRY_ROW  = 'cx_sidrena_schema.retry';
	const RETRY_WAIT = 3600;

	const IZVOR_META = '_cx_sidrena_izvor';

	const DELETED_KEY = '_product_deleted';

	const KEYS = array(
		'_regular_price',
		'_sale_price',
		'_sale_price_dates_from',
		'_sale_price_dates_to',
		'_price',
		'_sidrena_cijena',
		'_sidrena_cijena_datum',
		'_bazna_najniza30',
		'_bazna_najniza30_izvor',
	);

	const AMOUNT_KEYS = array( '_regular_price', '_sale_price', '_price', '_sidrena_cijena', '_bazna_najniza30' );

	const BAZNA_KEYS = array( '_sidrena_cijena', '_sidrena_cijena_datum' );

	const PARENT_TYPES = array( 'variable', 'grouped', 'variable-subscription' );

	const CONTEXT_SOURCES = array(
		'status' => 'status',
		'cli'    => 'cli',
		'import' => 'import',
		'new'    => 'new_product',
		'take_over' => 'take_over',
		'dates'     => 'dates',
		'bulk'      => 'bulk_import',
		'mjesto'    => 'mjesto',
		'usluge'    => 'usluge',
	);

	const KEEP_IZVOR = array( 'take_over', 'dates' );

	const CONFIRMATION_KINDS = array( 'import', 'status', 'cli', 'mjesto', 'usluge' );

	private static $context = array();

	private static $before = array();

	private static $gone = array();

	private static $deleting = array();

	private static $csv = false;

	private static $registered = false;

	public static function register() {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;

		add_action( 'plugins_loaded', array( __CLASS__, 'maybe_install' ), 1 );

		add_action( 'update_post_meta', array( __CLASS__, 'before_update' ), 10, 3 );
		add_action( 'updated_post_meta', array( __CLASS__, 'after_update' ), 10, 4 );
		add_action( 'added_post_meta', array( __CLASS__, 'after_add' ), 10, 4 );
		add_action( 'delete_post_meta', array( __CLASS__, 'before_delete' ), 10, 3 );
		add_action( 'deleted_post_meta', array( __CLASS__, 'after_delete' ), 10, 3 );
		add_action( 'before_delete_post', array( __CLASS__, 'before_delete_post' ), 10, 1 );
		add_action( 'deleted_post', array( __CLASS__, 'after_delete_post' ), 10, 1 );

		add_action( 'woocommerce_product_import_before_process_item', array( __CLASS__, 'csv_start' ) );
		add_action( 'woocommerce_product_import_inserted_product_object', array( __CLASS__, 'csv_end' ), PHP_INT_MAX );
	}

	public static function table() {
		global $wpdb;

		return $wpdb->prefix . self::TABLE;
	}

	public static function confirmations_table() {
		global $wpdb;

		return $wpdb->prefix . self::CONFIRMATIONS;
	}

	public static function catalog_table() {
		global $wpdb;

		return $wpdb->prefix . self::CATALOG;
	}

	public static function maybe_install() {
		if ( (int) get_option( self::DB_VERSION_OPTION, 0 ) >= CX_SIDRENA_DB_VERSION ) {
			return;
		}
		if ( self::retry_waits() ) {
			return;
		}
		self::install();
	}

	private static function retry_waits() {
		global $wpdb;

		$failed = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::RETRY_ROW ) );
		if ( null === $failed ) {
			return false;
		}
		$at = (int) $failed;

		return $at <= time() && $at > time() - self::RETRY_WAIT;
	}

	private static function retry_later() {
		global $wpdb;

		$now = (string) time();
		$set = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", $now, self::RETRY_ROW ) );
		if ( ! $set ) {
			$suppress = $wpdb->suppress_errors( true );
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", self::RETRY_ROW, $now ) );
			$wpdb->suppress_errors( $suppress );
		}
	}

	public static function install() {
		global $wpdb;

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		$collate = $wpdb->get_charset_collate();
		$history = self::table();
		$confirm = self::confirmations_table();
		$catalog = self::catalog_table();

		$sql = array(
			"CREATE TABLE {$history} (
id bigint(20) unsigned NOT NULL auto_increment,
product_id bigint(20) unsigned NOT NULL,
parent_id bigint(20) unsigned NOT NULL default 0,
meta_key varchar(64) NOT NULL default '',
old_value text NULL,
new_value text NULL,
changed_at bigint(20) unsigned NOT NULL,
source varchar(20) NOT NULL default '',
user_id bigint(20) unsigned NOT NULL default 0,
ref bigint(20) unsigned NULL,
note varchar(255) NOT NULL default '',
PRIMARY KEY  (id),
KEY product_changed (product_id,changed_at),
KEY changed_at (changed_at),
KEY ref (ref)
) {$collate};",
			"CREATE TABLE {$confirm} (
id bigint(20) unsigned NOT NULL auto_increment,
kind varchar(20) NOT NULL default '',
started_at bigint(20) unsigned NOT NULL,
finished_at bigint(20) unsigned NULL,
user_id bigint(20) unsigned NOT NULL default 0,
confirmed_by varchar(100) NOT NULL default '',
confirmed_on varchar(10) NOT NULL default '',
consent text NOT NULL,
file_name varchar(255) NOT NULL default '',
file_sha256 varchar(64) NOT NULL default '',
total int(10) unsigned NOT NULL default 0,
updated int(10) unsigned NOT NULL default 0,
unchanged int(10) unsigned NOT NULL default 0,
not_found int(10) unsigned NOT NULL default 0,
invalid int(10) unsigned NOT NULL default 0,
skipped int(10) unsigned NOT NULL default 0,
PRIMARY KEY  (id),
KEY started_at (started_at)
) {$collate};",
			"CREATE TABLE {$catalog} (
id bigint(20) unsigned NOT NULL auto_increment,
item_id bigint(20) unsigned NOT NULL,
poslovnica varchar(191) NOT NULL default '',
naziv text NULL,
meta_key varchar(64) NOT NULL default '',
old_value text NULL,
new_value text NULL,
changed_at bigint(20) unsigned NOT NULL,
source varchar(20) NOT NULL default '',
user_id bigint(20) unsigned NOT NULL default 0,
ref bigint(20) unsigned NULL,
note varchar(255) NOT NULL default '',
PRIMARY KEY  (id),
KEY item_changed (item_id,changed_at),
KEY changed_at (changed_at),
KEY ref (ref)
) {$collate};",
		);

		$suppress = $wpdb->suppress_errors( true );
		dbDelta( $sql );
		$ok = self::table_exists( $history ) && self::table_exists( $confirm ) && self::table_exists( $catalog );
		$wpdb->suppress_errors( $suppress );

		if ( ! $ok ) {
			self::fail( 'schema: ' . $wpdb->last_error );
			self::retry_later();
			return false;
		}

		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::RETRY_ROW ) );
		update_option( self::DB_VERSION_OPTION, CX_SIDRENA_DB_VERSION, true );
		if ( ! get_option( self::SINCE_OPTION ) ) {
			update_option( self::SINCE_OPTION, time(), false );
		}
		if ( ! get_option( self::CATALOG_SINCE_OPTION ) ) {
			update_option( self::CATALOG_SINCE_OPTION, time(), false );
		}

		return true;
	}

	public static function activate() {
		self::install();
		update_option( self::SINCE_OPTION, time(), false );
	}

	private static function table_exists( $table ) {
		global $wpdb;

		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	public static function with( array $context, $fn ) {
		self::$context[] = $context;
		try {
			return call_user_func( $fn );
		} finally {
			array_pop( self::$context );
		}
	}

	private static function context() {
		$top = end( self::$context );

		return is_array( $top ) ? $top : array();
	}

	public static function csv_start() {
		self::$csv = true;
	}

	public static function csv_end() {
		self::$csv = false;
	}

	private static function in_csv_row() {
		if ( ! self::$csv ) {
			return false;
		}
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
			if ( isset( $frame['function'], $frame['class'] ) && 'process_item' === $frame['function'] && is_a( $frame['class'], 'WC_Product_Importer', true ) ) {
				return true;
			}
		}
		self::$csv = false;

		return false;
	}

	private static function source() {
		$context = self::context();
		$note    = isset( $context['reason'] ) ? (string) $context['reason'] : '';
		$type    = isset( $context['type'] ) ? (string) $context['type'] : '';

		if ( array_key_exists( $type, self::CONTEXT_SOURCES ) ) {
			$source = self::CONTEXT_SOURCES[ $type ];
		} elseif ( doing_action( 'woocommerce_scheduled_sales' ) || doing_action( 'wc_product_start_scheduled_sale' ) || doing_action( 'wc_product_end_scheduled_sale' ) ) {
			$source = 'sale_schedule';
		} elseif ( self::in_csv_row() ) {
			$source = 'wc_csv';
		} elseif ( doing_action( 'woocommerce_product_bulk_and_quick_edit' ) ) {
			$source = empty( $_REQUEST['woocommerce_quick_edit'] ) ? 'bulk_edit' : 'quick_edit';
		} elseif ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			$source = 'rest';
		} elseif ( defined( 'WP_CLI' ) && WP_CLI ) {
			$source = 'cli';
		} elseif ( wp_doing_cron() ) {
			$source = 'cron';
		} elseif ( is_admin() ) {
			$source = 'admin';
		} else {
			$source = 'other';
		}

		if ( '' === $note && ( 'cron' === $source || 'other' === $source ) ) {
			$note = self::caller();
		}

		return array(
			'source'  => $source,
			'note'    => $note,
			'context' => $context,
		);
	}

	private static function caller() {
		$dirs = array(
			'plugin'    => wp_normalize_path( WP_PLUGIN_DIR ) . '/',
			'mu-plugin' => wp_normalize_path( WPMU_PLUGIN_DIR ) . '/',
			'theme'     => wp_normalize_path( get_theme_root() ) . '/',
		);
		$skip = array( dirname( plugin_basename( CX_SIDRENA_FILE ) ), 'woocommerce' );

		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
			if ( empty( $frame['file'] ) ) {
				continue;
			}
			$file = wp_normalize_path( $frame['file'] );
			foreach ( $dirs as $kind => $dir ) {
				if ( 0 !== strpos( $file, $dir ) ) {
					continue;
				}
				$slug = strtok( substr( $file, strlen( $dir ) ), '/' );
				if ( false !== $slug && ! in_array( $slug, $skip, true ) ) {
					return $kind . ':' . $slug;
				}
			}
		}

		return '';
	}

	private static function tracked( $key ) {
		static $keys = null;
		if ( null === $keys ) {
			$keys = array_flip( self::KEYS );
		}

		return is_string( $key ) && isset( $keys[ $key ] );
	}

	public static function before_update( $meta_id, $object_id, $meta_key ) {
		if ( ! self::tracked( $meta_key ) || ! self::is_product( $object_id ) ) {
			return;
		}
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		$old      = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_id = %d", $meta_id ) );
		$wpdb->suppress_errors( $suppress );

		self::$before[ (int) $meta_id ] = $old;
	}

	public static function after_update( $meta_id, $object_id, $meta_key, $value ) {
		if ( ! self::tracked( $meta_key ) ) {
			return;
		}
		$meta_id = (int) $meta_id;
		$old     = array_key_exists( $meta_id, self::$before ) ? self::$before[ $meta_id ] : null;
		unset( self::$before[ $meta_id ] );
		self::record( $object_id, $meta_key, $old, $value );
	}

	public static function after_add( $meta_id, $object_id, $meta_key, $value ) {
		if ( self::tracked( $meta_key ) ) {
			self::record( $object_id, $meta_key, null, $value );
		}
	}

	public static function before_delete( $meta_ids, $object_id, $meta_key ) {
		if ( ! self::tracked( $meta_key ) || ! $meta_ids ) {
			return;
		}
		global $wpdb;

		$ids      = implode( ',', array_map( 'intval', (array) $meta_ids ) );
		$suppress = $wpdb->suppress_errors( true );
		$rows     = $wpdb->get_results( "SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_id IN ({$ids})" );
		$wpdb->suppress_errors( $suppress );

		foreach ( (array) $rows as $row ) {
			self::$gone[ (int) $row->meta_id ] = array( (int) $row->post_id, $row->meta_value );
		}
	}

	public static function after_delete( $meta_ids, $object_id, $meta_key ) {
		if ( ! self::tracked( $meta_key ) ) {
			return;
		}
		foreach ( (array) $meta_ids as $meta_id ) {
			$meta_id = (int) $meta_id;
			if ( isset( self::$gone[ $meta_id ] ) ) {
				list( $post_id, $old ) = self::$gone[ $meta_id ];
				unset( self::$gone[ $meta_id ] );
				self::record( $post_id, $meta_key, $old, null );
			}
		}
	}

	public static function before_delete_post( $post_id ) {
		$post_id = (int) $post_id;
		if ( ! self::is_product( $post_id ) ) {
			return;
		}
		$parent                     = self::is_parent( $post_id );
		self::$deleting[ $post_id ] = true;
		if ( $parent ) {
			return;
		}

		try {
			global $wpdb;
			$in       = "'" . implode( "','", array_map( 'esc_sql', self::KEYS ) ) . "'";
			$suppress = $wpdb->suppress_errors( true );
			$rows     = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key IN ({$in}) ORDER BY meta_id", $post_id ) );
			$wpdb->suppress_errors( $suppress );

			$last = array();
			foreach ( (array) $rows as $row ) {
				if ( null !== self::value( $row->meta_value ) ) {
					$last[ $row->meta_key ] = $row->meta_value;
				}
			}
			$src = self::source();
			self::insert_rows(
				array(
					self::row( $post_id, self::DELETED_KEY, $last ? wp_json_encode( $last ) : null, null, $src ),
				)
			);
		} catch ( Throwable $e ) {
			self::fail( $e->getMessage() );
		}
	}

	public static function after_delete_post( $post_id ) {
		unset( self::$deleting[ (int) $post_id ] );
	}

	private static function record( $post_id, $key, $old, $new ) {
		$post_id = (int) $post_id;
		if ( $post_id < 1 || isset( self::$deleting[ $post_id ] ) ) {
			return;
		}

		try {
			if ( ! self::is_product( $post_id ) ) {
				return;
			}
			if ( 'product' === get_post_type( $post_id ) && self::is_parent( $post_id ) ) {
				return;
			}
			$old = self::value( $old );
			$new = self::value( $new );
			if ( self::same( $key, $old, $new ) ) {
				return;
			}

			$src = self::source();
			self::insert_rows( array( self::row( $post_id, $key, $old, $new, $src ) ) );

			if ( in_array( $key, self::BAZNA_KEYS, true ) ) {
				self::refresh_izvor( $post_id, $key, $src );
			}
		} catch ( Throwable $e ) {
			self::fail( $e->getMessage() );
		}
	}

	public static function record_direct( $key, array $changes ) {
		if ( ! self::tracked( $key ) || ! $changes ) {
			return;
		}
		try {
			$src  = self::source();
			$rows = array();
			foreach ( $changes as $post_id => $pair ) {
				$old = self::value( $pair[0] );
				$new = self::value( $pair[1] );
				if ( ! self::same( $key, $old, $new ) ) {
					$rows[] = self::row( (int) $post_id, $key, $old, $new, $src );
				}
			}
			foreach ( array_chunk( $rows, 500 ) as $chunk ) {
				self::insert_rows( $chunk );
			}
			if ( in_array( $key, self::BAZNA_KEYS, true ) ) {
				foreach ( array_keys( $changes ) as $post_id ) {
					self::refresh_izvor( (int) $post_id, $key, $src );
				}
			}
		} catch ( Throwable $e ) {
			self::fail( $e->getMessage() );
		}
	}

	public static function record_catalog( array $old, array $new, array $given ) {
		try {
			$src    = self::source();
			$now    = time();
			$user   = get_current_user_id();
			$lists  = CX_Sidrena_Catalog::instance()->history_lists();
			$stored = array();
			foreach ( $old as $row ) {
				if ( is_array( $row ) && isset( $row['id'] ) && '' !== (string) $row['id'] ) {
					$stored[ (string) $row['id'] ] = $row;
				}
			}

			$rows = array();
			$ok   = true;
			$push = static function ( array $row ) use ( &$rows, &$ok ) {
				$rows[] = $row;
				if ( count( $rows ) >= self::CHUNK ) {
					$ok   = self::insert_catalog_rows( $rows );
					$rows = array();
				}

				return $ok;
			};
			foreach ( $stored as $id => $row ) {
				if ( isset( $given[ $id ] ) ) {
					continue;
				}
				$last = array();
				foreach ( self::CATALOG_KEYS as $key => $field ) {
					$v = self::value( isset( $row[ $field ] ) ? $row[ $field ] : null );
					if ( null !== $v ) {
						$last[ $key ] = $v;
					}
				}
				if ( ! $push( self::catalog_row( $id, $row, self::DELETED_KEY, $last ? wp_json_encode( $last ) : null, null, $src, $now, $user, $lists ) ) ) {
					return;
				}
			}
			foreach ( $new as $row ) {
				if ( ! is_array( $row ) || ! isset( $row['id'] ) || '' === (string) $row['id'] ) {
					continue;
				}
				$id  = (string) $row['id'];
				$was = isset( $given[ $id ], $stored[ $id ] ) ? $stored[ $id ] : null;
				foreach ( self::CATALOG_KEYS as $key => $field ) {
					$o = null === $was ? null : self::value( isset( $was[ $field ] ) ? $was[ $field ] : null );
					$n = self::value( isset( $row[ $field ] ) ? $row[ $field ] : null );
					if ( ! self::same( $key, $o, $n ) && ! $push( self::catalog_row( $id, $row, $key, $o, $n, $src, $now, $user, $lists ) ) ) {
						return;
					}
				}
			}
			self::insert_catalog_rows( $rows );
		} catch ( Throwable $e ) {
			self::fail( $e->getMessage() );
		}
	}

	private static function catalog_row( $id, $row, $key, $old, $new, $src, $now, $user, $lists ) {
		$context = $src['context'];
		$cut     = static function ( $text, $n ) {
			return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $n ) : substr( $text, 0, $n );
		};

		return array(
			'item_id'    => (int) $id,
			'poslovnica' => $cut( (string) $lists( $row ), 191 ),
			'naziv'      => isset( $row['naziv'] ) ? (string) $row['naziv'] : '',
			'meta_key'   => $key,
			'old_value'  => $old,
			'new_value'  => $new,
			'changed_at' => $now,
			'source'     => $src['source'],
			'user_id'    => $user,
			'ref'        => ! empty( $context['ref'] ) ? (int) $context['ref'] : null,
			'note'       => $cut( $src['note'], 255 ),
		);
	}

	private static function insert_catalog_rows( array $rows ) {
		global $wpdb;
		if ( ! $rows ) {
			return true;
		}

		$values = array();
		foreach ( $rows as $r ) {
			$values[] = '(' . implode(
				',',
				array(
					$wpdb->prepare( '%d,%s,%s,%s', $r['item_id'], $r['poslovnica'], $r['naziv'], $r['meta_key'] ),
					null === $r['old_value'] ? 'NULL' : $wpdb->prepare( '%s', $r['old_value'] ),
					null === $r['new_value'] ? 'NULL' : $wpdb->prepare( '%s', $r['new_value'] ),
					$wpdb->prepare( '%d,%s,%d', $r['changed_at'], $r['source'], $r['user_id'] ),
					null === $r['ref'] ? 'NULL' : $wpdb->prepare( '%d', $r['ref'] ),
					$wpdb->prepare( '%s', $r['note'] ),
				)
			) . ')';
		}

		$table    = self::catalog_table();
		$suppress = $wpdb->suppress_errors( true );
		$done     = $wpdb->query( "INSERT INTO {$table} (item_id,poslovnica,naziv,meta_key,old_value,new_value,changed_at,source,user_id,ref,note) VALUES " . implode( ',', $values ) );
		$wpdb->suppress_errors( $suppress );

		if ( false === $done ) {
			self::fail( 'catalog: ' . $wpdb->last_error );
			return false;
		}

		return true;
	}

	private static function row( $post_id, $key, $old, $new, $src ) {
		$context = $src['context'];

		return array(
			'product_id' => $post_id,
			'parent_id'  => 'product_variation' === get_post_type( $post_id ) ? (int) wp_get_post_parent_id( $post_id ) : 0,
			'meta_key'   => $key,
			'old_value'  => $old,
			'new_value'  => $new,
			'changed_at' => time(),
			'source'     => $src['source'],
			'user_id'    => get_current_user_id(),
			'ref'        => ! empty( $context['ref'] ) ? (int) $context['ref'] : null,
			'note'       => function_exists( 'mb_substr' ) ? mb_substr( $src['note'], 0, 255 ) : substr( $src['note'], 0, 255 ),
		);
	}

	private static function insert_rows( array $rows ) {
		global $wpdb;
		if ( ! $rows ) {
			return;
		}

		$values = array();
		foreach ( $rows as $r ) {
			$values[] = '(' . implode(
				',',
				array(
					$wpdb->prepare( '%d,%d,%s', $r['product_id'], $r['parent_id'], $r['meta_key'] ),
					null === $r['old_value'] ? 'NULL' : $wpdb->prepare( '%s', $r['old_value'] ),
					null === $r['new_value'] ? 'NULL' : $wpdb->prepare( '%s', $r['new_value'] ),
					$wpdb->prepare( '%d,%s,%d', $r['changed_at'], $r['source'], $r['user_id'] ),
					null === $r['ref'] ? 'NULL' : $wpdb->prepare( '%d', $r['ref'] ),
					$wpdb->prepare( '%s', $r['note'] ),
				)
			) . ')';
		}

		$table    = self::table();
		$suppress = $wpdb->suppress_errors( true );
		$done     = $wpdb->query( "INSERT INTO {$table} (product_id,parent_id,meta_key,old_value,new_value,changed_at,source,user_id,ref,note) VALUES " . implode( ',', $values ) );
		$wpdb->suppress_errors( $suppress );

		if ( false === $done ) {
			self::fail( 'insert: ' . $wpdb->last_error );
		}
	}

	private static function fail( $message ) {
		$errors = get_option( self::ERRORS_OPTION, array() );
		$errors = is_array( $errors ) ? $errors : array();
		update_option(
			self::ERRORS_OPTION,
			array(
				'count' => ( isset( $errors['count'] ) ? (int) $errors['count'] : 0 ) + 1,
				'last'  => substr( trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $message ) ) ), 0, 300 ),
				'at'    => time(),
			),
			false
		);
		if ( class_exists( 'CX_Sidrena_Plugin' ) ) {
			CX_Sidrena_Plugin::log_exception( new RuntimeException( 'history: ' . $message ) );
		}
	}

	public static function errors() {
		$errors = get_option( self::ERRORS_OPTION, array() );
		$errors = is_array( $errors ) ? $errors : array();

		return array(
			'count' => isset( $errors['count'] ) ? (int) $errors['count'] : 0,
			'last'  => isset( $errors['last'] ) ? (string) $errors['last'] : '',
			'at'    => isset( $errors['at'] ) ? (int) $errors['at'] : 0,
		);
	}

	private static function value( $value ) {
		if ( null === $value || false === $value ) {
			return null;
		}
		if ( ! is_scalar( $value ) ) {
			$value = maybe_serialize( $value );
		}
		$value = (string) $value;

		return '' === trim( $value ) ? null : $value;
	}

	private static function same( $key, $a, $b ) {
		if ( null === $a || null === $b ) {
			return $a === $b;
		}
		$a = trim( $a );
		$b = trim( $b );
		if ( $a === $b ) {
			return true;
		}
		if ( in_array( $key, self::AMOUNT_KEYS, true ) && self::is_amount( $a ) && self::is_amount( $b ) ) {
			return self::canonical_amount( $a ) === self::canonical_amount( $b );
		}

		return false;
	}

	private static function is_amount( $v ) {
		return 1 === preg_match( '/^-?\d+(\.\d+)?$/', $v );
	}

	private static function canonical_amount( $v ) {
		$neg = '-' === $v[0];
		$v   = ltrim( $v, '-' );
		if ( false !== strpos( $v, '.' ) ) {
			$v = rtrim( rtrim( $v, '0' ), '.' );
		}
		$v = ltrim( $v, '0' );
		if ( '' === $v || '.' === $v[0] ) {
			$v = '0' . $v;
		}

		return ( $neg && '0' !== $v ? '-' : '' ) . $v;
	}

	private static function is_product( $post_id ) {
		$type = get_post_type( (int) $post_id );

		return 'product' === $type || 'product_variation' === $type;
	}

	private static function is_parent( $post_id ) {
		$terms = get_the_terms( (int) $post_id, 'product_type' );
		if ( ! is_array( $terms ) ) {
			return false;
		}
		foreach ( $terms as $term ) {
			if ( in_array( $term->slug, self::PARENT_TYPES, true ) ) {
				return true;
			}
		}

		return false;
	}

	private static function refresh_izvor( $post_id, $key, $src ) {
		if ( isset( $src['context']['type'] ) && in_array( $src['context']['type'], self::KEEP_IZVOR, true ) ) {
			return;
		}
		$price = get_post_meta( $post_id, CX_SIDRENA_META_PRICE, true );
		if ( '' === trim( (string) $price ) ) {
			delete_post_meta( $post_id, self::IZVOR_META );
			return;
		}

		$context = $src['context'];
		$prev    = get_post_meta( $post_id, self::IZVOR_META, true );
		$prev    = is_array( $prev ) ? $prev : array();
		$type    = isset( $context['type'] ) && array_key_exists( (string) $context['type'], self::CONTEXT_SOURCES ) ? (string) $context['type'] : 'changed';
		$user    = wp_get_current_user();

		if ( isset( $context['date_from'] ) ) {
			$date_from = (string) $context['date_from'];
		} elseif ( CX_SIDRENA_META_DATE === $key ) {
			$date_from = '' !== trim( (string) get_post_meta( $post_id, CX_SIDRENA_META_DATE, true ) ) ? 'own'
				: ( class_exists( 'CX_Sidrena_Dates' ) ? CX_Sidrena_Dates::date_for( $post_id )['rule_from'] : '' );
		} else {
			$date_from = isset( $prev['date_from'] ) ? (string) $prev['date_from'] : '';
		}

		update_post_meta(
			$post_id,
			self::IZVOR_META,
			array(
				'type'      => $type,
				'at'        => time(),
				'by'        => isset( $context['by'] ) && '' !== (string) $context['by'] ? (string) $context['by'] : ( $user->exists() ? (string) $user->display_name : '' ),
				'user'      => (int) $user->ID,
				'login'     => $user->exists() ? (string) $user->user_login : '',
				'ref'       => ! empty( $context['ref'] ) ? (int) $context['ref'] : 0,
				'reason'    => isset( $context['reason'] ) ? (string) $context['reason'] : '',
				'via'       => (string) $src['source'],
				'date_from' => $date_from,
				'on'        => isset( $context['on'] ) ? (string) $context['on'] : '',
			)
		);
	}

	public static function izvor( $post_id ) {
		$post_id = (int) $post_id;
		$empty   = array(
			'type'      => 'none',
			'at'        => 0,
			'by'        => '',
			'user'      => 0,
			'login'     => '',
			'ref'       => 0,
			'reason'    => '',
			'via'       => '',
			'date_from' => '',
			'on'        => '',
		);
		if ( '' === trim( (string) get_post_meta( $post_id, CX_SIDRENA_META_PRICE, true ) ) ) {
			return $empty;
		}
		$stored = get_post_meta( $post_id, self::IZVOR_META, true );
		if ( is_array( $stored ) && ! empty( $stored['type'] ) ) {
			return array_merge( $empty, array_intersect_key( $stored, $empty ) );
		}

		$since   = self::taken_over_since();
		$created = (int) get_post_time( 'U', true, $post_id );
		$empty['type'] = ( $since > 0 && $created > 0 && $created < $since ) ? 'previous' : 'before';

		return $empty;
	}

	public static function taken_over_since() {
		$done = get_option( 'cx_sidrena_migrated', array() );
		if ( ! is_array( $done ) ) {
			return 0;
		}
		if ( ! empty( $done[ CX_Sidrena_Migration::TAKEN_AT_KEY ] ) ) {
			return (int) $done[ CX_Sidrena_Migration::TAKEN_AT_KEY ];
		}
		if ( empty( $done['fresh'] ) && ! empty( $done['fp'] ) && ! empty( $done['first'] ) ) {
			return (int) $done['first'];
		}

		return 0;
	}

	public static function izvor_label( array $izvor ) {
		$type = isset( $izvor['type'] ) ? (string) $izvor['type'] : 'none';
		$by   = isset( $izvor['by'] ) ? (string) $izvor['by'] : '';
		$on   = ! empty( $izvor['at'] ) ? wp_date( 'j.n.Y.', (int) $izvor['at'] ) : '';
		if ( in_array( $type, self::CONFIRMATION_KINDS, true ) && ! empty( $izvor['on'] ) && preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', (string) $izvor['on'], $m ) ) {
			$on = sprintf( '%d.%d.%d.', (int) $m[3], (int) $m[2], (int) $m[1] );
		}

		switch ( $type ) {
			case 'import':
				return sprintf( __( 'Import, confirmed by %1$s on %2$s', 'cx-sidrena' ), $by, $on );
			case 'status':
				return sprintf( __( 'Status, confirmed by %1$s on %2$s', 'cx-sidrena' ), $by, $on );
			case 'cli':
				return sprintf( __( 'WP-CLI, confirmed by %1$s on %2$s', 'cx-sidrena' ), $by, $on );
			case 'new':
				return sprintf( __( 'New product, first price on %s', 'cx-sidrena' ), $on );
			case 'changed':
				return self::changed_label( $izvor, $on );
			case 'previous':
				return __( 'Taken over from the previous plugin', 'cx-sidrena' );
			case 'before':
				return __( 'Set before history started', 'cx-sidrena' );
		}

		return '';
	}

	private static function changed_label( array $izvor, $on ) {
		$via   = isset( $izvor['via'] ) ? (string) $izvor['via'] : '';
		$login = isset( $izvor['login'] ) ? (string) $izvor['login'] : '';
		$by    = isset( $izvor['by'] ) && '' !== (string) $izvor['by'] ? (string) $izvor['by'] : $login;

		if ( 'rest' === $via ) {
			return sprintf( __( 'Changed through the REST API (user %1$s) on %2$s', 'cx-sidrena' ), $login, $on );
		}
		if ( 'wc_csv' === $via ) {
			return sprintf( __( 'Changed by a WooCommerce CSV import (user %1$s) on %2$s', 'cx-sidrena' ), $login, $on );
		}
		if ( '' === $by ) {
			return 'cli' === $via ? sprintf( __( 'Changed through WP-CLI on %s', 'cx-sidrena' ), $on ) : sprintf( __( 'Changed automatically on %s', 'cx-sidrena' ), $on );
		}

		return sprintf( __( 'Changed by %1$s on %2$s', 'cx-sidrena' ), $by, $on );
	}

	public static function set_bazna( $post_id, $price, $date, array $context = array() ) {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( (int) $post_id ) : null;
		if ( ! $product ) {
			return new WP_Error( 'not_found', __( 'Product not found.', 'cx-sidrena' ) );
		}
		if ( $product->is_type( self::PARENT_TYPES ) ) {
			return new WP_Error( 'variable_parent', __( 'Set the bazna cijena on each variation.', 'cx-sidrena' ) );
		}
		$meta   = CX_Sidrena_Product_Meta::instance();
		$amount = $meta->normalize_price( $price );
		if ( '' === $amount || ! is_numeric( $amount ) || (float) $amount <= 0 ) {
			return new WP_Error( 'bad_price', __( 'The bazna cijena must be an amount above zero.', 'cx-sidrena' ) );
		}
		$stored_date = null;
		if ( null !== $date && '' !== trim( (string) $date ) ) {
			$stored_date = self::parse_date( (string) $date );
			if ( '' === $stored_date ) {
				return new WP_Error( 'bad_date', __( 'The date must be a real date, e.g. 10.9.2026.', 'cx-sidrena' ) );
			}
		}

		$id = $product->get_id();
		self::with(
			$context,
			static function () use ( $meta, $id, $amount, $stored_date, $date ) {
				$meta->set_price( $id, $amount );
				if ( null !== $stored_date ) {
					$meta->set_date( $id, $stored_date );
				} elseif ( null !== $date ) {
					$meta->set_date( $id, '' );
				}
			}
		);

		return true;
	}

	public static function parse_date( $date ) {
		$shape = '/^\s*(?<d>\d{1,2})\.\s*(?<m>\d{1,2})\.\s*(?<y>\d{4})\.?\s*$/';
		if ( 1 !== preg_match( $shape, $date, $part ) ) {
			return '';
		}
		$day   = (int) $part['d'];
		$month = (int) $part['m'];
		$year  = (int) $part['y'];

		return checkdate( $month, $day, $year ) ? sprintf( '%02d.%02d.%04d.', $day, $month, $year ) : '';
	}

	public static function start_confirmation( array $c ) {
		global $wpdb;

		$kind = isset( $c['kind'] ) ? (string) $c['kind'] : '';
		$by   = isset( $c['confirmed_by'] ) ? trim( (string) $c['confirmed_by'] ) : '';
		$on   = isset( $c['confirmed_on'] ) ? (string) $c['confirmed_on'] : '';
		$text = isset( $c['consent'] ) ? trim( (string) $c['consent'] ) : '';
		if ( ! in_array( $kind, self::CONFIRMATION_KINDS, true ) ) {
			return new WP_Error( 'bad_kind', 'Unknown confirmation kind.' );
		}
		if ( '' === $by || ( function_exists( 'mb_strlen' ) ? mb_strlen( $by ) : strlen( $by ) ) > 100 ) {
			return new WP_Error( 'no_name', __( 'Enter the name of who confirmed.', 'cx-sidrena' ) );
		}
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $on, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return new WP_Error( 'bad_date', __( 'The date must be a real date, e.g. 10.9.2026.', 'cx-sidrena' ) );
		}
		if ( '' === $text ) {
			return new WP_Error( 'no_consent', __( 'The confirmation text is missing.', 'cx-sidrena' ) );
		}

		$suppress = $wpdb->suppress_errors( true );
		$ok       = $wpdb->insert(
			self::confirmations_table(),
			array(
				'kind'         => $kind,
				'started_at'   => time(),
				'user_id'      => get_current_user_id(),
				'confirmed_by' => $by,
				'confirmed_on' => $on,
				'consent'      => $text,
				'file_name'    => isset( $c['file_name'] ) ? (string) $c['file_name'] : '',
				'file_sha256'  => isset( $c['file_sha256'] ) ? (string) $c['file_sha256'] : '',
				'total'        => isset( $c['total'] ) ? absint( $c['total'] ) : 0,
			),
			array( '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%d' )
		);
		$wpdb->suppress_errors( $suppress );

		if ( ! $ok ) {
			self::fail( 'confirmation: ' . $wpdb->last_error );
			return new WP_Error( 'db', __( 'The confirmation could not be saved, so nothing was written.', 'cx-sidrena' ) );
		}

		return (int) $wpdb->insert_id;
	}

	public static function drop_unfinished_confirmation( $id ) {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		$n        = $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::confirmations_table() . ' WHERE id = %d AND finished_at IS NULL', (int) $id ) );
		$wpdb->suppress_errors( $suppress );

		return 1 === (int) $n;
	}

	public static function finish_confirmation( $id, array $counts ) {
		global $wpdb;

		$data = array( 'finished_at' => time() );
		foreach ( array( 'updated', 'unchanged', 'not_found', 'invalid', 'skipped' ) as $k ) {
			if ( isset( $counts[ $k ] ) ) {
				$data[ $k ] = absint( $counts[ $k ] );
			}
		}
		$suppress = $wpdb->suppress_errors( true );
		$ok       = $wpdb->update( self::confirmations_table(), $data, array( 'id' => (int) $id ) );
		$wpdb->suppress_errors( $suppress );
		if ( false === $ok ) {
			self::fail( 'confirmation: ' . $wpdb->last_error );
		}

		return false !== $ok;
	}

	public static function confirmations( $page = 1, $per_page = 20, $kind = '' ) {
		global $wpdb;

		$table    = self::confirmations_table();
		$per_page = max( 1, (int) $per_page );
		$offset   = ( max( 1, (int) $page ) - 1 ) * $per_page;
		$where    = in_array( $kind, self::CONFIRMATION_KINDS, true ) ? $wpdb->prepare( ' WHERE kind = %s', $kind ) : '';
		$suppress = $wpdb->suppress_errors( true );
		$rows     = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table}{$where} ORDER BY id DESC LIMIT %d OFFSET %d", $per_page, $offset ), ARRAY_A );
		$total    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}{$where}" );
		$wpdb->suppress_errors( $suppress );

		return array(
			'rows'  => is_array( $rows ) ? $rows : array(),
			'total' => $total,
		);
	}

	public static function rows( $post_id, $limit = 0 ) {
		global $wpdb;

		$table    = self::table();
		$post_id  = (int) $post_id;
		$sql      = $wpdb->prepare( "SELECT * FROM {$table} WHERE product_id = %d OR parent_id = %d ORDER BY id DESC", $post_id, $post_id );
		$sql     .= $limit > 0 ? $wpdb->prepare( ' LIMIT %d', (int) $limit ) : '';
		$suppress = $wpdb->suppress_errors( true );
		$rows     = $wpdb->get_results( $sql, ARRAY_A );
		$wpdb->suppress_errors( $suppress );

		return is_array( $rows ) ? array_reverse( $rows ) : array();
	}

	public static function catalog_max_item() {
		global $wpdb;

		$keys     = array_merge( array_keys( self::CATALOG_KEYS ), array( self::DELETED_KEY ) );
		$in       = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		$table    = self::catalog_table();
		$suppress = $wpdb->suppress_errors( true );
		$args     = array_merge( $keys, array( CX_Sidrena_Catalog::HISTORY_ID_LIMIT ) );
		$max      = $wpdb->get_var( $wpdb->prepare( "SELECT item_id FROM {$table} WHERE meta_key IN ({$in}) AND item_id <= %d ORDER BY item_id DESC LIMIT 1", $args ) );
		$err      = (string) $wpdb->last_error;
		$wpdb->suppress_errors( $suppress );
		if ( '' !== $err || null === $max ) {
			return null;
		}

		return (string) $max;
	}

	public static function catalog_rows( $item_id, $limit = 0 ) {
		global $wpdb;

		$table    = self::catalog_table();
		$sql      = $wpdb->prepare( "SELECT * FROM {$table} WHERE item_id = %d ORDER BY id DESC", (int) $item_id );
		$sql     .= $limit > 0 ? $wpdb->prepare( ' LIMIT %d', (int) $limit ) : '';
		$suppress = $wpdb->suppress_errors( true );
		$rows     = $wpdb->get_results( $sql, ARRAY_A );
		$wpdb->suppress_errors( $suppress );

		return is_array( $rows ) ? array_reverse( $rows ) : array();
	}
}
