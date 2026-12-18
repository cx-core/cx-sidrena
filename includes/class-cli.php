<?php
/**
 * WP-CLI: status, confirmed fill and import of bazna cijene, the sale rule and the export, Dates, history, purge.
 *
 * @package CX_Sidrena
 */

defined( 'ABSPATH' ) || exit;

/**
 * The plugin's WP-CLI commands: wp cx-sidrena status, fill, import, history, dates, downgrade-check and the rest.
 */
class CX_Sidrena_CLI {

	/**
	 * Fill the bazna cijena from the regular price, for every product and variation that has none, with the client's
	 * confirmation.
	 *
	 * Without --confirmed-by it only counts, and says what is missing; nothing is written. With it, the confirmation
	 * text is printed and the fill runs to the end: the bazna is the regular price, the date is the product's own date
	 * or the one from Dates in Settings (never today's on an old product), and the source on each product is
	 * "WP-CLI, confirmed by <name> on <date>". A bazna that is already there is never changed. Waits until Dates in
	 * Settings are saved (after a move from the previous plugin they count as saved).
	 *
	 * ## OPTIONS
	 *
	 * [--confirmed-by=<name>]
	 * : Who confirmed, on behalf of the shop owner, that the regular prices are the bazna cijene.
	 *
	 * [--confirmed-on=<Y-m-d>]
	 * : The day they confirmed. Default today.
	 *
	 * [--dry-run]
	 * : Only count.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp cx-sidrena fill --dry-run
	 *     $ wp cx-sidrena fill --confirmed-by="Ana Horvat"
	 *
	 * @when after_wp_load
	 * @param string[]                  $args       None.
	 * @param array<string,string|bool> $assoc_args --confirmed-by, --confirmed-on, --dry-run.
	 */
	public function fill( $args, $assoc_args ) {
		unset( $args );
		self::need_woo();
		$by    = trim( (string) WP_CLI\Utils\get_flag_value( $assoc_args, 'confirmed-by', '' ) );
		$on    = trim( (string) WP_CLI\Utils\get_flag_value( $assoc_args, 'confirmed-on', '' ) );
		$dry   = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );
		$plan  = CX_Sidrena_Fill::plan();
		$ids   = $plan['fill'];
		$saved = CX_Sidrena_Dates::dates_saved();
		WP_CLI::log( sprintf( 'Without a bazna cijena (with a regular price): %d.', count( $ids ) + count( $plan['hand'] ) ) );
		if ( $plan['hand'] ) {
			WP_CLI::log( sprintf( __( 'Left out, on sale (enter them yourself): %d.', 'cx-sidrena' ), count( $plan['hand'] ) ) );
		}
		if ( ! $saved ) {
			WP_CLI::log( 'Dates in Settings are not saved yet. They set each product\'s date.' );
		}
		if ( $dry || '' === $by ) {
			if ( ! $dry ) {
				WP_CLI::log( 'Nothing written. To fill, add --confirmed-by="<name of who confirmed>".' );
			}
			WP_CLI::success( sprintf( 'Would fill: %d.', $saved ? count( $ids ) : 0 ) );
			return;
		}
		if ( ! $saved ) {
			WP_CLI::error( 'Save Dates in Settings first. They set each product\'s date.' );
		}
		if ( ! $ids ) {
			WP_CLI::success( $plan['hand'] ? 'Filled: 0. Skipped: 0.' : 'Nothing to fill. Every product with a regular price has a bazna cijena.' );
			return;
		}
		WP_CLI::log( 'Confirmation: ' . CX_Sidrena_Fill::consent_text( 'cli' ) );
		$job = CX_Sidrena_Fill::start(
			'all',
			array(
				'confirmed_by' => $by,
				'confirmed_on' => $on,
				'consent'      => CX_Sidrena_Fill::consent_text( 'cli' ),
				'via'          => 'cli',
			)
		);
		if ( is_wp_error( $job ) ) {
			WP_CLI::error( $job->get_error_message() );
		}
		$r = self::run_job();
		WP_CLI::success( sprintf( 'Filled: %d. Skipped: %d.', (int) $r['updated'], (int) $r['skipped'] ) );
	}

	/**
	 * Import bazna cijene from a CSV, with the client's confirmation (the same as the Import tab).
	 *
	 * Without --confirmed-by it shows the preview (what would change, what was not found, invalid rows) and writes
	 * nothing. With it, the rows are written: only the bazna, its date, its source and the starting lowest price in 30
	 * days, never the regular or sale price or the stock. Columns: SKU (or ID), Product name, Bazna cijena, Date, Lowest
	 * price in 30 days.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : The CSV.
	 *
	 * [--confirmed-by=<name>]
	 * : Who confirmed the prices, on behalf of the shop owner.
	 *
	 * [--confirmed-on=<Y-m-d>]
	 * : The day they confirmed. Default today.
	 *
	 * [--format=<format>]
	 * : Preview as table or csv. Default table.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cx-sidrena import bazne.csv
	 *     wp cx-sidrena import bazne.csv --confirmed-by="Ana Horvat" --confirmed-on=2026-11-14
	 *
	 * @when after_wp_load
	 * @param string[]             $args       The CSV file.
	 * @param array<string,string> $assoc_args --confirmed-by, --confirmed-on, --format.
	 */
	public function import( $args, $assoc_args ) {
		self::need_woo();
		$file = isset( $args[0] ) ? (string) $args[0] : '';
		if ( '' === $file || ! is_readable( $file ) ) {
			WP_CLI::error( sprintf( 'Cannot read %s.', $file ) );
		}
		$p = CX_Sidrena_Import::read( (string) file_get_contents( $file ), basename( $file ) );
		if ( is_wp_error( $p ) ) {
			WP_CLI::error( $p->get_error_message() );
		}
		$c = $p['counts'];
		WP_CLI::log( sprintf( 'File %s, sha256 %s', $p['name'], $p['sha256'] ) );
		WP_CLI::log( sprintf( 'Will be updated: %d (waiting for Dates: %d). Unchanged: %d. Not found: %d. Invalid: %d.', $c['update'], CX_Sidrena_Dates::dates_saved() ? 0 : $c['no_date'], $c['unchanged'], $c['not_found'], $c['invalid'] ) );
		$items = array();
		foreach ( $p['lists']['update'] as $r ) {
			$items[] = array(
				'line'      => $r['line'],
				'sku'       => $r['sku'],
				'now'       => $r['now'] ? $r['now']['bazna'] . ' ' . $r['now']['date'] : '-',
				'new'       => $r['new'] ? $r['new']['bazna'] . ' ' . $r['new']['date'] : '-',
				'date_from' => $r['new'] && isset( $r['new']['date_from'] ) ? $r['new']['date_from'] : '',
				'lowest'    => $r['lowest'] ? $r['lowest']['new'] : '',
				'codes'     => isset( $r['codes'] ) ? implode( '; ', array_map( array( __CLASS__, 'code_change' ), $r['codes'] ) ) : '',
			);
		}
		foreach ( $p['lists']['not_found'] as $r ) {
			$items[] = array( 'line' => $r['line'], 'sku' => $r['sku'], 'now' => '', 'new' => 'NOT FOUND', 'date_from' => '', 'lowest' => '', 'codes' => '' );
		}
		foreach ( $p['lists']['invalid'] as $r ) {
			$items[] = array( 'line' => $r['line'], 'sku' => $r['sku'], 'now' => '', 'new' => 'INVALID: ' . $r['message'], 'date_from' => '', 'lowest' => '', 'codes' => '' );
		}
		if ( $items ) {
			usort(
				$items,
				static function ( $a, $b ) {
					return $a['line'] - $b['line'];
				}
			);
			$format = isset( $assoc_args['format'] ) && 'csv' === $assoc_args['format'] ? 'csv' : 'table';
			WP_CLI\Utils\format_items( $format, $items, array_merge( array( 'line', 'sku', 'now', 'new', 'date_from', 'lowest' ), ! empty( $p['has_codes'] ) ? array( 'codes' ) : array() ) );
		}
		$by = trim( (string) WP_CLI\Utils\get_flag_value( $assoc_args, 'confirmed-by', '' ) );
		if ( '' === $by ) {
			WP_CLI::success( 'Preview only, nothing written. To import, add --confirmed-by="<name of who confirmed>".' );
			return;
		}
		$token = CX_Sidrena_Import::store( $p );
		if ( is_wp_error( $token ) ) {
			WP_CLI::error( $token->get_error_message() );
		}
		WP_CLI::log( 'Confirmation: ' . CX_Sidrena_Import::consent_text( $p, false ) );
		$r = CX_Sidrena_Import::confirm(
			$token,
			array(
				'sha256'       => $p['sha256'],
				'consent'      => '1',
				'confirmed_by' => $by,
				'confirmed_on' => (string) WP_CLI\Utils\get_flag_value( $assoc_args, 'confirmed-on', '' ),
			)
		);
		if ( is_wp_error( $r ) ) {
			WP_CLI::error( $r->get_error_message() );
		}
		$done = self::run_job();
		WP_CLI::success( sprintf( 'Imported: %d. Skipped: %d. Import %d, file fingerprint %s.', (int) $done['updated'], (int) $done['skipped'], (int) $r['import_id'], substr( $p['sha256'], 0, 8 ) ) );
	}

	/**
	 * One code change of the Import preview for the CLI's table: 'ean: - -> 3850012345678'.
	 *
	 * @param array{0:string,1:string,2:string} $c Field, now, after.
	 * @return string
	 */
	public static function code_change( $c ) {
		return $c[0] . ': ' . ( '' !== $c[1] ? $c[1] : '-' ) . ' -> ' . ( '' !== $c[2] ? $c[2] : '-' );
	}

	/**
	 * The running fill or import: show it, or stop it (what was written stays).
	 *
	 * ## OPTIONS
	 *
	 * [<action>]
	 * : status (default) or cancel.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cx-sidrena job
	 *     wp cx-sidrena job cancel
	 *
	 * @when after_wp_load
	 * @param string[]             $args       status or cancel.
	 * @param array<string,string> $assoc_args None.
	 */
	public function job( $args, $assoc_args ) {
		unset( $assoc_args );
		$what = isset( $args[0] ) ? (string) $args[0] : 'status';
		$job  = CX_Sidrena_Bulk::get();
		if ( 'cancel' === $what ) {
			$r = CX_Sidrena_Bulk::cancel( 'WP-CLI' );
			if ( is_wp_error( $r ) ) {
				WP_CLI::error( $r->get_error_message() );
			}
			WP_CLI::success( sprintf( 'Stopped. Written: %d. Not written: %d.', (int) $r['updated'], isset( $r['cancelled']['left'] ) ? (int) $r['cancelled']['left'] : 0 ) );
			return;
		}
		if ( ! $job ) {
			WP_CLI::success( 'No fill or import yet.' );
			return;
		}
		WP_CLI::log(
			sprintf(
				'%s %s, confirmed by %s on %s: %d / %d, written %d, skipped %d%s.',
				$job['kind'],
				empty( $job['finished'] ) ? 'running' : ( empty( $job['cancelled'] ) ? 'finished' : 'stopped' ),
				$job['by'],
				$job['on'],
				(int) $job['pos'],
				(int) $job['total'],
				(int) $job['updated'],
				(int) $job['skipped'],
				empty( $job['finished'] ) ? sprintf( ', last step %ds ago', time() - (int) ( isset( $job['touched'] ) ? $job['touched'] : $job['started'] ) ) : ''
			)
		);
	}

	/**
	 * The sale rule on the reference day: a file for `import` with a suggested bazna cijena for every product that is
	 * on sale now and has none (02.05.2025. = the lowest price in the 30 days before the sale, 10.09.2026. and a
	 * product added later = the regular price). A product that has a bazna is never in it. Writes nothing to products.
	 * Needs Dates in Settings saved.
	 *
	 * ## OPTIONS
	 *
	 * [--out=<file>]
	 * : Write the CSV to this file. Without it, the CSV goes to the output.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cx-sidrena sale-rule --out=akcije.csv
	 *
	 * @subcommand sale-rule
	 * @when after_wp_load
	 * @param string[]             $args       None.
	 * @param array<string,string> $assoc_args --out.
	 */
	public function sale_rule( $args, $assoc_args ) {
		unset( $args );
		self::need_woo();
		$rows = CX_Sidrena_Sale_Rule::rows();
		if ( is_wp_error( $rows ) ) {
			WP_CLI::error( $rows->get_error_message() );
		}
		$none    = count( array_filter( $rows, static function ( $r ) { return '' === $r['rule']; } ) );
		$to_file = self::write_out( CX_Sidrena_Sale_Rule::csv( $rows ), $assoc_args );
		if ( count( $rows ) > $none ) {
			WP_CLI::warning( 'The suggested bazna cijena is worked out from today\'s sale and prices. The bazna cijena is the price the product had on its date (Rule column); if it was on sale that day, the price before that sale, as the Rule column says, not the sale price. Check this in your own records before you import the file.' );
		}
		if ( $to_file ) {
			WP_CLI::success( sprintf( 'On sale without a bazna cijena: %d (no rule for the date: %d). Nothing written to products.', count( $rows ), $none ) );
		}
	}

	/**
	 * Export the bazna cijene (SKU, ID, name, bazna, date, lowest price in 30 days), in the shape `import` reads back.
	 *
	 * ## OPTIONS
	 *
	 * [--out=<file>]
	 * : Write the CSV to this file. Without it, the CSV goes to the output.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cx-sidrena export-bazna --out=bazna.csv
	 *
	 * @subcommand export-bazna
	 * @when after_wp_load
	 * @param string[]             $args       None.
	 * @param array<string,string> $assoc_args --out.
	 */
	public function export_bazna( $args, $assoc_args ) {
		unset( $args );
		self::need_woo();
		$rows = CX_Sidrena_Import::export_rows();
		if ( self::write_out( CX_Sidrena_Import::export_csv( $rows ), $assoc_args ) ) {
			WP_CLI::success( sprintf( 'Rows: %d.', count( $rows ) ) );
		}
	}

	/**
	 * The archive of published price lists: the public files (the current ones, and those replaced in the last 15 days)
	 * and the kept ones.
	 *
	 * ## OPTIONS
	 *
	 * [<action>]
	 * : list (default) or get.
	 * ---
	 * default: list
	 * options:
	 *   - list
	 *   - get
	 * ---
	 *
	 * [<name>]
	 * : For get: the file's name, as list shows it.
	 *
	 * [--kept]
	 * : list: the kept files (no longer public) instead of the public ones.
	 *
	 * [--out=<file>]
	 * : get: write the file there. Without it, the file goes to the output.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cx-sidrena archive
	 *     wp cx-sidrena archive list --kept
	 *     wp cx-sidrena archive get "webshop_Ilica 1 Zagreb_001_12_01.10.2026_07:45.xml" --out=cjenik.xml
	 *
	 * @when after_wp_load
	 * @param string[]                  $args       list or get, and for get the file's name.
	 * @param array<string,string|bool> $assoc_args --kept, --out.
	 */
	public function archive( $args, $assoc_args ) {
		$arch   = CX_Sidrena_Archive::instance();
		$action = isset( $args[0] ) ? $args[0] : 'list';
		if ( 'get' === $action ) {
			$name = isset( $args[1] ) ? (string) $args[1] : '';
			$body = $arch->read_kept( $name );
			if ( is_wp_error( $body ) ) {
				$clean = $arch->sanitize_archive_name( $name );
				$path  = '' !== $clean ? trailingslashit( $arch->get_archive_dir() ) . $clean : '';
				$body  = '' !== $path && is_file( $path ) ? file_get_contents( $path ) : $body;
			}
			if ( ! is_string( $body ) ) {
				WP_CLI::error( 'No archive file of that name.' );
			}
			$out = isset( $assoc_args['out'] ) ? (string) $assoc_args['out'] : '';
			if ( '' === $out ) {
				CX_Sidrena_Page_Cache::raw_response();
				echo $body;
				return;
			}
			if ( false === file_put_contents( $out, $body ) ) {
				WP_CLI::error( 'Could not write ' . $out );
			}
			WP_CLI::success( sprintf( '%s (%d bytes, sha256 %s)', $out, strlen( $body ), hash( 'sha256', $body ) ) );
			return;
		}

		$kept  = ! empty( $assoc_args['kept'] );
		$files = $kept ? $arch->kept_files() : $arch->public_files();
		$rows  = array();
		foreach ( $files as $file ) {
			$rows[] = array(
				'name'  => $file['name'],
				'time'  => $file['stamp'] ? CX_Sidrena_Archive::legal_date( 'd.m.Y. H:i', $file['stamp'] ) : '',
				'bytes' => (int) $file['bytes'],
			);
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'name', 'time', 'bytes' ) );
		WP_CLI::log( sprintf( '%s: %d. Kept for %s.', $kept ? 'Kept' : 'Public (current, and replaced in the last 15 days)', count( $rows ), 0 === CX_Sidrena_Archive::keep_days() ? 'ever' : CX_Sidrena_Archive::keep_days() . ' days' ) );
	}

	/**
	 * A CSV to --out, or to the output.
	 *
	 * Without --out the output is the file and nothing else, byte for byte as the admin's download: `wp
	 * cx-sidrena export-bazna > bazna.csv` used to end with an empty line and "Success: ...", which the import read as a
	 * product not found. So the file is echoed as it is (log() adds a line break and says nothing under --quiet), and the
	 * caller prints its success line only when the file went to --out, as `wp db export -` does.
	 *
	 * @param string               $csv        The file.
	 * @param array<string,string> $assoc_args --out.
	 * @return bool Whether it went to --out.
	 */
	private static function write_out( $csv, $assoc_args ) {
		$out = isset( $assoc_args['out'] ) ? (string) $assoc_args['out'] : '';
		if ( '' === $out ) {
			echo $csv;
			return false;
		}
		if ( false === file_put_contents( $out, $csv ) ) {
			WP_CLI::error( sprintf( 'Cannot write %s.', $out ) );
		}
		WP_CLI::log( sprintf( 'Written to %s.', $out ) );
		return true;
	}

	/**
	 * Run the started job to its end here, with a line every step.
	 *
	 * @return array<string,mixed> The job.
	 */
	private static function run_job() {
		$job = CX_Sidrena_Bulk::running();
		while ( $job && empty( $job['finished'] ) ) {
			$before = (int) $job['pos'];
			$job    = CX_Sidrena_Bulk::step( CX_Sidrena_Bulk::CRON_BUDGET );
			if ( ! $job ) {
				break;
			}
			WP_CLI::log( sprintf( '%d / %d', (int) $job['pos'], (int) $job['total'] ) );
			if ( empty( $job['finished'] ) && (int) $job['pos'] === $before ) {
				sleep( 2 );
			}
		}

		return $job ? $job : array( 'updated' => 0, 'skipped' => 0 );
	}

	/**
	 * Ends the command with an error when WooCommerce is not active. The command is registered only with WooCommerce,
	 * so this guards a call from code (tests call the methods directly).
	 */
	private static function need_woo() {
		if ( ! CX_Sidrena_Plugin::woocommerce_active() ) {
			WP_CLI::error( 'Cx-sidrena needs WooCommerce for this command.' );
		}
	}

	/**
	 * How many products and variations have a bazna cijena, and how many still need one.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp cx-sidrena status
	 *     eligible=120 (products/variations with a regular price)
	 *
	 * @when after_wp_load
	 * @param string[]             $args       None.
	 * @param array<string,string> $assoc_args None.
	 */
	public function status( $args, $assoc_args ) {
		unset( $args, $assoc_args );
		self::need_woo();

		$count = CX_Sidrena_Activator::catalog_stats();
		$lines = array(
			'eligible' => ' (products/variations with a regular price)',
			'filled'   => '',
			'missing'  => '',
		);
		foreach ( $lines as $name => $what ) {
			WP_CLI::log( sprintf( '%s=%d%s', $name, $count[ $name ], $what ) );
		}
		WP_CLI::success( sprintf( '%d of %d eligible items have a sidrena cijena.', $count['filled'], $count['eligible'] ) );
	}

	/**
	 * Dates of bazna cijena per product category, and their state (suggested, taken from the previous plugin's data, saved).
	 *
	 * A category without its own date follows its parent; products in no category are Other goods. Read only: the
	 * Dates are saved in Settings.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table or csv. Default table.
	 *
	 * [<id>]
	 * : A product or variation: show its date and where it comes from instead.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cx-sidrena dates
	 *     wp cx-sidrena dates 123
	 *
	 * @when after_wp_load
	 * @param string[]             $args       A product or variation id, or none.
	 * @param array<string,string> $assoc_args --format.
	 */
	public function dates( $args, $assoc_args ) {
		CX_Sidrena_Dates::maybe_setup();
		if ( ! empty( $args[0] ) ) {
			$d = CX_Sidrena_Dates::date_for( (int) $args[0] );
			WP_CLI::log( sprintf( 'date=%s from=%s rule=%s (%s) two_categories=%s', $d['date'], $d['from'], $d['rule_date'], $d['rule_from'], $d['two_categories'] ? 'yes' : 'no' ) );
			return;
		}
		$s = CX_Sidrena_Dates::state();
		WP_CLI::log( sprintf( 'state=%s%s', $s['state'], $s['on'] ? sprintf( ' (%s, %s)', $s['by'], wp_date( 'Y-m-d H:i', $s['on'] ) ) : '' ) );
		$items = array();
		foreach ( CX_Sidrena_Dates::rows() as $r ) {
			$items[] = array(
				'category' => str_repeat( '  ', $r['depth'] ) . ( 0 === $r['term_id'] ? 'Other goods' : $r['name'] ),
				'id'       => $r['term_id'],
				'products' => $r['count'],
				'date'     => $r['date'],
				'set'      => $r['set'] ? 'yes' : 'follows ' . ( 'other' === $r['inherited_from'] ? 'Other goods' : $r['inherited_from'] ),
			);
		}
		$format = isset( $assoc_args['format'] ) && 'csv' === $assoc_args['format'] ? 'csv' : 'table';
		WP_CLI\Utils\format_items( $format, $items, array( 'category', 'id', 'products', 'date', 'set' ) );
	}

	/**
	 * Price history of a product or variation: every change of its prices, with time, source and user.
	 *
	 * A product's own rows and those of its variations. Old and new value empty = there was none / it was deleted.
	 * A manual row of the price list (Products, Additional items, a place's file) is d<id>, as in the shortcode and the
	 * admin download: its rows from the table of the manual rows, with its name and place at each change.
	 *
	 * ## OPTIONS
	 *
	 * <id-or-sku>
	 * : Product or variation ID, or SKU, or d<id> for a manual row.
	 *
	 * [--format=<format>]
	 * : table or csv. Default table.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cx-sidrena history 123
	 *     wp cx-sidrena history MAJ-B --format=csv
	 *     wp cx-sidrena history d12
	 *
	 * @when after_wp_load
	 * @param string[]             $args       An id, a SKU, or d<id> of a manual row.
	 * @param array<string,string> $assoc_args --format.
	 */
	public function history( $args, $assoc_args ) {
		$key = isset( $args[0] ) ? trim( (string) $args[0] ) : '';
		if ( preg_match( '/^d(\d+)$/i', $key, $m ) ) {
			$this->catalog_history( (int) $m[1], $assoc_args );
			return;
		}
		$id  = ctype_digit( $key ) ? (int) $key : 0;
		if ( $id < 1 || ! in_array( get_post_type( $id ), array( 'product', 'product_variation' ), true ) ) {
			$id = '' !== $key && function_exists( 'wc_get_product_id_by_sku' ) ? (int) wc_get_product_id_by_sku( $key ) : 0;
		}
		if ( $id <= 0 ) {
			WP_CLI::error( sprintf( 'No product or variation with ID or SKU "%s".', $key ) );
		}

		$izvor = CX_Sidrena_History::izvor( $id );
		WP_CLI::log( sprintf( 'Bazna cijena source: %s', 'none' === $izvor['type'] ? '-' : CX_Sidrena_History::izvor_label( $izvor ) ) );

		$items = array();
		foreach ( CX_Sidrena_History::rows( $id ) as $row ) {
			$user    = (int) $row['user_id'] > 0 ? get_userdata( (int) $row['user_id'] ) : false;
			$items[] = array(
				'changed'    => wp_date( 'Y-m-d H:i:s', (int) $row['changed_at'] ),
				'product_id' => (int) $row['product_id'],
				'key'        => $row['meta_key'],
				'old'        => null === $row['old_value'] ? '' : $row['old_value'],
				'new'        => null === $row['new_value'] ? '' : $row['new_value'],
				'source'     => $row['source'],
				'user'       => $user ? $user->user_login : '',
				'ref'        => null === $row['ref'] ? '' : (string) $row['ref'],
				'note'       => $row['note'],
			);
		}
		$format = isset( $assoc_args['format'] ) && 'csv' === $assoc_args['format'] ? 'csv' : 'table';
		if ( ! $items ) {
			WP_CLI::log( 'No changes recorded.' );
			return;
		}
		WP_CLI\Utils\format_items( $format, $items, array_keys( $items[0] ) );
	}

	/**
	 * history d<id>: the price history of one manual row, oldest first.
	 *
	 * @param int                  $item_id    Manual row id.
	 * @param array<string,string> $assoc_args The history command's --format.
	 */
	private function catalog_history( $item_id, $assoc_args ) {
		$row = CX_Sidrena_Catalog::instance()->get( (string) $item_id );
		WP_CLI::log( sprintf( 'Manual row d%d: %s', $item_id, null === $row ? 'not in the price list now' : $row['naziv'] ) );
		$since = (int) get_option( CX_Sidrena_History::CATALOG_SINCE_OPTION, 0 );
		if ( $since > 0 ) {
			WP_CLI::log( sprintf( 'Changes of manual rows recorded since %s', wp_date( 'Y-m-d H:i:s', $since ) ) );
		}

		$items = array();
		foreach ( CX_Sidrena_History::catalog_rows( $item_id ) as $r ) {
			$user    = (int) $r['user_id'] > 0 ? get_userdata( (int) $r['user_id'] ) : false;
			$items[] = array(
				'changed' => wp_date( 'Y-m-d H:i:s', (int) $r['changed_at'] ),
				'item'    => 'd' . (int) $r['item_id'],
				'naziv'   => (string) $r['naziv'],
				'place'   => '' === (string) $r['poslovnica'] ? 'webshop' : (string) $r['poslovnica'],
				'key'     => $r['meta_key'],
				'old'     => null === $r['old_value'] ? '' : $r['old_value'],
				'new'     => null === $r['new_value'] ? '' : $r['new_value'],
				'source'  => $r['source'],
				'user'    => $user ? $user->user_login : '',
				'ref'     => null === $r['ref'] ? '' : (string) $r['ref'],
				'note'    => $r['note'],
			);
		}
		$format = isset( $assoc_args['format'] ) && 'csv' === $assoc_args['format'] ? 'csv' : 'table';
		if ( ! $items ) {
			WP_CLI::log( 'No changes recorded.' );
			return;
		}
		WP_CLI\Utils\format_items( $format, $items, array_keys( $items[0] ) );
	}

	/**
	 * Before going back from 0.5 to 0.4.x: what 0.4.x will have and what it will not keep (readme, "Going back to 0.4.x").
	 *
	 * Reads only. Additional items and Services with price by agreement: 0.5 writes them where 0.4.x reads them too on every
	 * save; this checks that they are the same rows. Then what every save of Settings on 0.4.x changes: who runs the shop,
	 * and the categories with a date of their own in Dates. The price list your customers see does not change.
	 *
	 * ## OPTIONS
	 *
	 * [--sync]
	 * : Where 0.4.x would show older Additional items or Services than 0.5, write them again from 0.5's, as a save does.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cx-sidrena downgrade-check
	 *     wp cx-sidrena downgrade-check --sync
	 *
	 * @subcommand downgrade-check
	 * @when after_wp_load
	 * @param string[]                  $args       None.
	 * @param array<string,string|bool> $assoc_args --sync.
	 */
	public function downgrade_check( $args, $assoc_args ) {
		unset( $args );
		$sync  = ! empty( $assoc_args['sync'] );
		$names = array(
			'catalog' => 'Additional items',
			'upit'    => 'Services with price by agreement',
		);
		$stale = 0;
		foreach ( $names as $list => $name ) {
			$m = CX_Sidrena_Data_Store::mirror( $list );
			if ( 'stale' === $m['state'] && $sync ) {
				$done = CX_Sidrena_Data_Store::mirror_sync( $list );
				WP_CLI::log( true === $done ? sprintf( '%1$s: written again for 0.4.x from 0.5\'s rows (%2$d).', $name, $m['rows_05'] ) : sprintf( '%s: could not be written again; nothing changed.', $name ) );
				$m = CX_Sidrena_Data_Store::mirror( $list );
			}
			$said = array(
				'option'  => '%1$s: 0.4.x and 0.5 read the same rows (%2$d).',
				'same'    => '%1$s: 0.4.x has the same rows as 0.5 (%2$d).',
				'outside' => '%1$s: changed outside Cx-sidrena after its last save; 0.4.x and 0.5 both show that (%2$d rows).',
				'stale'   => '%1$s: 0.4.x would show an older list (%3$d rows) than 0.5 (%2$d rows).',
			);
			WP_CLI::log( sprintf( $said[ $m['state'] ], $name, $m['rows_05'], $m['rows_04'] ) );
			$stale += 'stale' === $m['state'] ? 1 : 0;
		}

		$shop = CX_Sidrena_Settings::instance();
		if ( $shop->legal_kind_chosen() && $shop->legal_kind() !== $shop->derived_legal_kind() ) {
			WP_CLI::log( sprintf( 'Who runs the shop: you chose "%1$s". 0.4.x does not keep it; back on 0.5 it is worked out from the number again ("%2$s") until you choose it in Settings, Basic.', $shop->legal_kind(), $shop->derived_legal_kind() ) );
		}
		$own = class_exists( 'CX_Sidrena_Dates' ) ? CX_Sidrena_Dates::categories_with_own_date() : array();
		if ( $own ) {
			$list = array();
			foreach ( $own as $term => $date ) {
				$t      = get_term( $term );
				$list[] = ( $t && ! is_wp_error( $t ) ? $t->name : '#' . $term ) . ' ' . $date;
			}
			$line = sprintf( 'Dates: categories with a date of their own (%1$d): %2$s. On 0.4.x, every save of Settings gives each of them the date of its parent category or of Other goods and drops its choice of 2.5.2025. or 10.9.2026. Back on 0.5, set them again in Settings, Basic, Dates.', count( $own ), implode( ', ', $list ) );
			WP_CLI::log( str_replace( '.. On 0.4.x', '. On 0.4.x', $line ) );
		}

		if ( $stale ) {
			WP_CLI::warning( 'Not yet: run wp cx-sidrena downgrade-check --sync first.' );
			return;
		}
		WP_CLI::success( 'You can go back to 0.4.x. The price list your customers see stays the same.' );
	}

	/**
	 * Delete all Cx-sidrena data and deactivate the plugin.
	 *
	 * Deletes our settings, the manual pricelist, outlets, the live public price list, and our scheduled jobs.
	 * Product meta is never deleted: bazna, date, price history and the lowest price stay on every product (they are
	 * the evidence for an inspection, and the previous plugin reads the same fields). Neither are the price history tables, the
	 * source of every bazna and the archive of published price lists (the shop must keep it). This replaces the old
	 * admin button.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cx-sidrena purge
	 *
	 * @when after_wp_load
	 * @param string[]                  $args       None.
	 * @param array<string,string|bool> $assoc_args --yes.
	 */
	public function purge( $args, $assoc_args ) {
		unset( $args );

		WP_CLI::confirm( 'Delete all Cx-sidrena settings and the live public pricelist, and deactivate the plugin? Bazna prices on products and the archive of published price lists stay.', $assoc_args );

		CX_Sidrena_Plugin::purge_all_data();

		if ( ! function_exists( 'deactivate_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$this_plugin = plugin_basename( CX_SIDRENA_FILE );
		deactivate_plugins( $this_plugin );

		WP_CLI::success( 'Cx-sidrena data deleted and the plugin deactivated. Product meta was not touched.' );
	}
}
