<?php
/**
 * What the plugin remembers about an order's invoice.
 *
 * @package MzyanForWooCommerce
 */

namespace Mzyan\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * The invoice of an order as stored in the order's meta data (HPOS and classic storage alike).
 */
final class Order_State {

	const META = '_mzyan_wc_invoice';

	const META_STATE = '_mzyan_wc_state';

	/**
	 * States.
	 */
	const QUEUED  = 'queued';
	const DRAFT   = 'draft';
	const ISSUED  = 'issued';
	const REVIEW  = 'review';
	const ERROR   = 'error';
	const RETRY   = 'retry';
	const DELETED = 'deleted';
	const SKIPPED = 'skipped';
	const VOID    = 'void';

	/**
	 * Stored state of an order, with every key present.
	 *
	 * @param \WC_Order $order Order.
	 * @return array<string, mixed>
	 */
	public static function get( \WC_Order $order ) {
		$state = $order->get_meta( self::META, true );

		if ( ! is_array( $state ) || ( ! empty( $state['order_id'] ) && (int) $state['order_id'] !== (int) $order->get_id() ) ) {
			// None yet, or copied from another order with its meta data (a renewal, a duplicated order): that invoice is
			// not this order's.
			return self::blank();
		}

		return array_merge( self::blank(), $state );
	}

	/**
	 * Saves the state.
	 *
	 * @param \WC_Order            $order Order.
	 * @param array<string, mixed> $state State.
	 * @return void
	 */
	public static function save( \WC_Order $order, array $state ) {
		$stored              = self::get( $order );
		$state['order_id']   = (int) $order->get_id();
		$state['updated_at'] = $stored['updated_at'];
		if ( $stored === $state ) {
			// Unchanged: saving the order would only run every hook on it (webhooks, other plugins) for nothing.
			return;
		}

		$state['updated_at'] = time();
		$order->update_meta_data( self::META, $state );
		$order->update_meta_data( self::META_STATE, (string) $state['state'] );
		$order->save();

		if ( ( self::ERROR === $stored['state'] ) !== ( self::ERROR === $state['state'] ) ) {
			// The notice counting the orders in error is right at once, not when its cache expires.
			delete_transient( Admin::TRANSIENT_ERRORS );
		}
	}

	/**
	 * Whether the order has an invoice in Mzyan (draft or issued).
	 *
	 * @param array<string, mixed> $state State.
	 * @return bool
	 */
	public static function has_invoice( array $state ) {
		return '' !== (string) $state['invoice_id'];
	}

	/**
	 * Clears the current invoice so that a new one can be created, keeping a trace of the earlier one.
	 *
	 * @param array<string, mixed> $state State.
	 * @return array<string, mixed>
	 */
	public static function start_over( array $state ) {
		$fresh = self::blank();

		$previous = (array) $state['previous'];
		if ( '' !== (string) $state['invoice_id'] ) {
			$previous[] = array(
				'invoice_id'   => $state['invoice_id'],
				'number'       => $state['number'],
				'status'       => $state['status'],
				'credit_notes' => $state['credit_notes'],
				'at'           => time(),
			);
		}

		$fresh['order_id']   = $state['order_id'];
		$fresh['org']        = $state['org'];
		$fresh['client_id']  = $state['client_id'];
		$fresh['currency']   = $state['currency'];
		$fresh['generation'] = (int) $state['generation'] + 1;
		$fresh['previous']   = $previous;
		$fresh['noted']      = array();

		return $fresh;
	}

	/**
	 * Empty state.
	 *
	 * @return array<string, mixed>
	 */
	private static function blank() {
		return array(
			'order_id'         => 0,
			'state'            => '',
			'org'              => '',
			'client_id'        => '',
			'invoice_id'       => '',
			'number'           => '',
			'status'           => '',
			'issued'           => false,
			'issued_on'        => '',
			'difference'       => 0,
			'currency'         => '',
			'generation'       => 1,
			'refusals'         => 0,
			'pending'          => null,
			'due_on'           => '',
			'body_hash'        => '',
			'foreign'          => false,
			'deleting'         => false,
			'payment'          => array(),
			'sent'             => false,
			'confirm_warnings' => false,
			'manual'           => false,
			'attempts'         => 0,
			'last_error'       => array(),
			'credit_notes'     => array(),
			'previous'         => array(),
			'void'             => false,
			'cancel_credit'    => array(),
			'version'          => '',
			'our_version'      => '',
			'noted'            => array(),
			'updated_at'       => 0,
		);
	}
}
