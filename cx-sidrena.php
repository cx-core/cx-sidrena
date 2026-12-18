<?php
/**
 * Plugin Name: Cx-sidrena
 * Plugin URI: https://sidrena.cx-core.com
 * Description: Bazna cijena (sidrena cijena) for Croatian WooCommerce shops, with the lowest price in the 30 days before a sale and a public pricelist.
 * Version: 0.5.0
 * Author: Cx-core
 * Author URI: https://cx-core.com
 * Text Domain: cx-sidrena
 * Domain Path: /languages
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * WC requires at least: 7.9
 * WC tested up to: 11.3
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Update URI: https://github.com/cx-core/cx-sidrena
 */

use Automattic\WooCommerce\Utilities\FeaturesUtil;

defined( 'ABSPATH' ) || exit;

define( 'CX_SIDRENA_VERSION', '0.5.0' );
define( 'CX_SIDRENA_DB_VERSION', 2 );
define( 'CX_SIDRENA_FILE', __FILE__ );
define( 'CX_SIDRENA_PATH', plugin_dir_path( __FILE__ ) );
define( 'CX_SIDRENA_URL', plugin_dir_url( __FILE__ ) );
define( 'CX_SIDRENA_META_PRICE', '_sidrena_cijena' );
define( 'CX_SIDRENA_META_DATE', '_sidrena_cijena_datum' );
define( 'CX_SIDRENA_META_CJM', '_sidrena_cijena_cjm' );
define( 'CX_SIDRENA_META_CJM_SUFFIX', '_sidrena_cijena_cjm_suffix' );
define( 'CX_SIDRENA_META_OBLIK', '_sidrena_naziv_posebnog_oblika' );
define( 'CX_SIDRENA_META_JEDINICA', '_sidrena_jedinica_mjere' );
define( 'CX_SIDRENA_META_JEDINICA_CIJENA', '_sidrena_cijena_jedinice_mjere' );

require_once __DIR__ . '/includes/dir-list.php';
require_once __DIR__ . '/includes/class-plugin.php';
require_once __DIR__ . '/includes/class-migration.php';
require_once __DIR__ . '/includes/class-history.php';
require_once __DIR__ . '/includes/class-dates.php';
require_once __DIR__ . '/includes/class-bulk.php';
require_once __DIR__ . '/includes/class-fill.php';
require_once __DIR__ . '/includes/class-import.php';
require_once __DIR__ . '/includes/class-sale-rule.php';

CX_Sidrena_Export::front_build_early();
CX_Sidrena_Feed_Routes::strip_reader_cookies();
CX_Sidrena_Cron_Ping::early();
CX_Sidrena_History::register();
CX_Sidrena_Dates::register();
CX_Sidrena_Catalog::register();
CX_Sidrena_Bulk::register();
CX_Sidrena_Migration::register();

require_once __DIR__ . '/includes/class-updates.php';
CX_Sidrena_Updates::register();

register_activation_hook( CX_SIDRENA_FILE, array( CX_Sidrena_Plugin::class, 'activate' ) );
register_deactivation_hook( CX_SIDRENA_FILE, array( CX_Sidrena_Plugin::class, 'deactivate' ) );

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( FeaturesUtil::class ) ) {
			FeaturesUtil::declare_compatibility( 'custom_order_tables', CX_SIDRENA_FILE, true );
		}
	}
);

add_action( 'plugins_loaded', array( CX_Sidrena_Plugin::class, 'init' ) );

if ( ! function_exists( 'sidrena_cijena' ) ) {
	function sidrena_cijena( $product = null ) {
		if ( class_exists( 'CX_Sidrena_Frontend' ) ) {
			$line = CX_Sidrena_Frontend::instance()->get_html_for_context( $product );
			echo wp_kses_post( $line );
		}
	}
}
