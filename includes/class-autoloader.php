<?php
/**
 * Class autoloader.
 *
 * @package MzyanForWooCommerce
 */

namespace Mzyan\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Loads the plugin's classes on demand: Mzyan\WooCommerce\Order_Sync lives in includes/class-order-sync.php.
 */
final class Autoloader {

	/**
	 * Registers the autoloader.
	 *
	 * @return void
	 */
	public static function register() {
		spl_autoload_register( array( __CLASS__, 'load' ) );
	}

	/**
	 * Loads one class of this plugin, and nothing else.
	 *
	 * @param string $class_name Fully qualified class name.
	 * @return void
	 */
	public static function load( $class_name ) {
		$prefix = __NAMESPACE__ . '\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}

		$relative = substr( $class_name, strlen( $prefix ) );
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $relative ) ) {
			return;
		}

		$file = MZYAN_WC_PATH . 'includes/class-' . str_replace( '_', '-', strtolower( $relative ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
}
