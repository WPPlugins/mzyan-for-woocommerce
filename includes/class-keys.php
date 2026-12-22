<?php
/**
 * Idempotency keys.
 *
 * @package MzyanForWooCommerce
 */

namespace Mzyan\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the Idempotency-Key of each write, so that the same step of the same order always carries the same key:
 * repeated after a timeout, it gets Mzyan's first answer back instead of creating a duplicate.
 */
final class Keys {

	const OPTION_SITE = 'mzyan_wc_site_key';

	/**
	 * A random identifier of this shop, created once, so that two shops never share keys.
	 *
	 * @return string
	 */
	public static function site() {
		$key = get_option( self::OPTION_SITE, '' );

		if ( ! is_string( $key ) || 1 !== preg_match( '/^[a-z0-9]{12}$/', $key ) ) {
			$key = strtolower( wp_generate_password( 12, false, false ) );
			update_option( self::OPTION_SITE, $key, false );
		}

		return $key;
	}

	/**
	 * Key of one step.
	 *
	 * @param string                 $step    Step name, e.g. invoice, issue, payment.
	 * @param int|\WC_Abstract_Order $item    Order or refund; or an id, when the payload tells the writes apart.
	 * @param mixed                  $payload What is sent (a different payload needs a different key).
	 * @return string
	 */
	public static function for_step( $step, $item, $payload = null ) {
		$key = 'mzwc-' . self::site() . '-' . preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $step ) ) . '-' . ( $item instanceof \WC_Abstract_Order ? self::order( $item ) : absint( $item ) );

		if ( null !== $payload ) {
			$key .= '-' . substr( hash( 'sha256', (string) wp_json_encode( $payload ) ), 0, 16 );
		}

		return $key;
	}

	/**
	 * An order or a refund: its id, and what tells it apart from another one that had the same id. Restoring a backup
	 * of the shop gives its ids again, while Mzyan remembers a key for 24 hours.
	 *
	 * @param \WC_Abstract_Order $item Order or refund.
	 * @return string
	 */
	private static function order( \WC_Abstract_Order $item ) {
		if ( $item instanceof \WC_Order && '' !== $item->get_order_key() ) {
			// Random, set once at its creation. Only a fingerprint leaves the shop: the key opens the order's pages.
			$tag = substr( hash( 'sha256', $item->get_order_key() ), 0, 12 );
		} else {
			// A refund has no order key: the time it was made, which never changes.
			$created = $item->get_date_created();
			$tag     = $created ? (string) $created->getTimestamp() : '';
		}

		return absint( $item->get_id() ) . ( '' !== $tag ? '.' . $tag : '' );
	}
}
