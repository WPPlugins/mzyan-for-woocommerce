<?php
/**
 * WooCommerce payment gateways and Mzyan payment methods.
 *
 * @package MzyanForWooCommerce
 */

namespace Mzyan\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Says how an order was paid, in Mzyan's words, and what Mzyan needs to record that payment.
 */
final class Payment_Methods {

	/**
	 * Mzyan's payment methods the merchant can pick for a gateway.
	 *
	 * @return array<string, string> value => label
	 */
	public static function choices() {
		return array(
			''            => __( 'Do not record the payment', 'mzyan-for-woocommerce' ),
			'especes'     => __( 'Cash', 'mzyan-for-woocommerce' ),
			'carte'       => __( 'Card', 'mzyan-for-woocommerce' ),
			'virement'    => __( 'Bank transfer', 'mzyan-for-woocommerce' ),
			'cheque'      => __( 'Cheque', 'mzyan-for-woocommerce' ),
			'prelevement' => __( 'Direct debit', 'mzyan-for-woocommerce' ),
			'effet'       => __( 'Bill of exchange', 'mzyan-for-woocommerce' ),
		);
	}

	/**
	 * Method suggested for a gateway before the merchant chooses.
	 *
	 * @param string $gateway_id Gateway id.
	 * @return string
	 */
	public static function default_for( $gateway_id ) {
		$known = array(
			'cod'    => 'especes',
			'bacs'   => 'virement',
			'cheque' => 'cheque',
		);

		return isset( $known[ $gateway_id ] ) ? $known[ $gateway_id ] : 'carte';
	}

	/**
	 * Method for a gateway: the merchant's choice, or the suggestion.
	 *
	 * @param string $gateway_id Gateway id.
	 * @return string Empty: do not record payments made with it.
	 */
	public static function for_gateway( $gateway_id ) {
		$gateway_id = (string) $gateway_id;
		if ( '' === $gateway_id ) {
			return '';
		}

		$map = Settings::get( 'gateway_methods' );
		if ( is_array( $map ) && array_key_exists( $gateway_id, $map ) ) {
			$method = (string) $map[ $gateway_id ];

			return array_key_exists( $method, self::choices() ) ? $method : '';
		}

		return self::default_for( $gateway_id );
	}

	/**
	 * Method of an order.
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 */
	public static function for_order( \WC_Order $order ) {
		return self::for_gateway( $order->get_payment_method() );
	}

	/**
	 * What Mzyan needs, beyond the amount and the date, to record this payment.
	 *
	 * Mzyan requires, for a bank-routed payment, a reference and the bank account it reached (the conditions of the
	 * stamp duty exemption). Nothing is made up: when the plugin cannot know them, it says so and leaves the
	 * payment to be recorded in Mzyan.
	 *
	 * @param \WC_Order            $order      Order.
	 * @param string               $method     Mzyan method.
	 * @param array<string, mixed> $connection Connection details.
	 * @return array{fields: array<string, string>, reason: string} reason is empty when the payment can be recorded.
	 */
	public static function particulars( \WC_Order $order, $method, array $connection ) {
		$fields = array();

		if ( in_array( $method, array( 'especes', 'carte' ), true ) ) {
			$transaction = (string) $order->get_transaction_id();
			if ( '' !== $transaction ) {
				$fields['reference'] = mb_substr( $transaction, 0, 60 );
			}

			return array(
				'fields' => $fields,
				'reason' => '',
			);
		}

		if ( in_array( $method, array( 'cheque', 'effet' ), true ) ) {
			return array(
				'fields' => array(),
				'reason' => __( 'Mzyan needs the cheque or bill number and the bank: record this payment in Mzyan.', 'mzyan-for-woocommerce' ),
			);
		}

		// Transfer or direct debit: the reference is the one the customer used (the transaction id, or the order number
		// WooCommerce asks to quote), and the account is the business's receiving account.
		$transaction         = (string) $order->get_transaction_id();
		$fields['reference'] = mb_substr( '' !== $transaction ? $transaction : $order->get_order_number(), 0, 60 );

		$accounts = isset( $connection['bank_accounts'] ) && is_array( $connection['bank_accounts'] ) ? $connection['bank_accounts'] : array();
		if ( empty( $accounts ) ) {
			return array(
				'fields' => array(),
				'reason' => __( 'Mzyan needs the bank of this transfer and your business has no bank account in Mzyan: record this payment in Mzyan.', 'mzyan-for-woocommerce' ),
			);
		}

		$chosen = (string) Settings::get( 'bank_account' );
		$ids    = wp_list_pluck( $accounts, 'id' );
		if ( '' === $chosen || ! in_array( $chosen, $ids, true ) ) {
			$chosen = '';
			foreach ( $accounts as $account ) {
				if ( ! empty( $account['is_default'] ) ) {
					$chosen = (string) $account['id'];
				}
			}
			if ( '' === $chosen && 1 === count( $accounts ) ) {
				$chosen = (string) $accounts[0]['id'];
			}
		}

		if ( '' === $chosen ) {
			return array(
				'fields' => array(),
				'reason' => __( 'Choose the bank account that receives transfers in WooCommerce > Settings > Integration > Mzyan.', 'mzyan-for-woocommerce' ),
			);
		}

		$fields['bank_account_id'] = $chosen;

		return array(
			'fields' => $fields,
			'reason' => '',
		);
	}
}
