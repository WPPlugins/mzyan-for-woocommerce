<?php
/**
 * A problem found in the shop's data before anything is sent to Mzyan.
 *
 * @package MzyanForWooCommerce
 */

namespace Mzyan\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * An order that cannot become an invoice as it is (unsupported tax, totals that do not match…). Never retried on its
 * own: the merchant fixes the cause, then retries from the order screen.
 */
final class Sync_Error extends \Exception {

	/**
	 * Stable code.
	 *
	 * @var string
	 */
	private $error_code;

	/**
	 * Constructor.
	 *
	 * @param string $error_code Stable code.
	 * @param string $message    Message for the merchant.
	 */
	public function __construct( $error_code, $message ) {
		parent::__construct( (string) $message );
		$this->error_code = (string) $error_code;
	}

	/**
	 * Stable code.
	 *
	 * @return string
	 */
	public function error_code() {
		return $this->error_code;
	}
}
