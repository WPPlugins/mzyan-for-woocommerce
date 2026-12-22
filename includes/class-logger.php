<?php
/**
 * Logging through WooCommerce's logger.
 *
 * @package MzyanForWooCommerce
 */

namespace Mzyan\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Writes to WooCommerce > Status > Logs, source "mzyan-for-woocommerce".
 *
 * Messages never contain the API key or customer data: key-shaped strings, e-mail addresses, long numbers and names
 * quoted between « » are masked in case one slips into an error text.
 */
final class Logger {

	const SOURCE = 'mzyan-for-woocommerce';

	/**
	 * Debug message, only when debug logging is on.
	 *
	 * @param string $message Message.
	 * @return void
	 */
	public static function debug( $message ) {
		if ( Settings::enabled( 'debug_log' ) ) {
			self::log( 'debug', $message );
		}
	}

	/**
	 * Information message, only when debug logging is on.
	 *
	 * @param string $message Message.
	 * @return void
	 */
	public static function info( $message ) {
		if ( Settings::enabled( 'debug_log' ) ) {
			self::log( 'info', $message );
		}
	}

	/**
	 * Warning: always written.
	 *
	 * @param string $message Message.
	 * @return void
	 */
	public static function warning( $message ) {
		self::log( 'warning', $message );
	}

	/**
	 * Error: always written.
	 *
	 * @param string $message Message.
	 * @return void
	 */
	public static function error( $message ) {
		self::log( 'error', $message );
	}

	/**
	 * Writes one entry.
	 *
	 * @param string $level   Level.
	 * @param string $message Message.
	 * @return void
	 */
	private static function log( $level, $message ) {
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}

		// One entry per line: a text from Mzyan cannot start a line of its own in the log, and a number cut by a line
		// break is still masked below.
		$message = (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', (string) $message );
		$message = (string) preg_replace( '/mz_(live|test)_[A-Za-z0-9_\-]+/', 'mz_$1_[hidden]', $message );
		// Mzyan's error texts can quote what was sent: no e-mail address or long number (ICE, phone) in the log.
		$message = (string) preg_replace( '/[^\s@<>"\x27]+@[^\s@<>"\x27]+\.[A-Za-z]{2,}/', '[e-mail]', $message );
		// Phone numbers also come as 06-12-34-56-78 or 06/12/34/56/78: from 10 digits with those separators, so that a
		// date (2026-12-11) or an invoice number (FA-2026-00012) stays readable.
		$message = (string) preg_replace( '/\+?\d(?:[ .]?\d){8,}|\+?\d(?:[\/-]?\d){9,}/', '[number]', $message );
		// Mzyan quotes names between « » ("Le client « … » est archivé"): a customer's name stays out of the log.
		$message = (string) preg_replace( '/«.{1,300}?»/s', '«…»', $message );
		wc_get_logger()->log( $level, $message, array( 'source' => self::SOURCE ) );
	}
}
