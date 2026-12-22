<?php
/**
 * Plugin Name:          Mzyan for WooCommerce
 * Description:          Turns your WooCommerce orders into Mzyan invoices and your refunds into credit notes, for businesses in Morocco.
 * Version:              1.0.0
 * Requires at least:    7.0
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * Author:               Mzyan
 * Author URI:           https://mzyan.com/
 * License:              GPLv2 or later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          mzyan-for-woocommerce
 * WC requires at least: 11.2
 * WC tested up to:      11.3
 *
 * @package MzyanForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

define( 'MZYAN_WC_VERSION', '1.0.0' );
define( 'MZYAN_WC_FILE', __FILE__ );
define( 'MZYAN_WC_PATH', plugin_dir_path( __FILE__ ) );
define( 'MZYAN_WC_URL', plugin_dir_url( __FILE__ ) );

require_once MZYAN_WC_PATH . 'includes/class-autoloader.php';
\Mzyan\WooCommerce\Autoloader::register();

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', MZYAN_WC_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', MZYAN_WC_FILE, true );
		}
	}
);

add_action( 'plugins_loaded', array( \Mzyan\WooCommerce\Plugin::class, 'boot' ), 20 );
register_activation_hook( __FILE__, array( \Mzyan\WooCommerce\Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \Mzyan\WooCommerce\Plugin::class, 'deactivate' ) );
