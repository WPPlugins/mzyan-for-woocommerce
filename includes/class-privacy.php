<?php
/**
 * Privacy: suggested policy text, personal data export and erasure.
 *
 * @package MzyanForWooCommerce
 */

namespace Mzyan\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * What the plugin keeps about a person: the ICE they gave (on their account and their orders), the id of their client
 * record in Mzyan (on their account) and the numbers of their invoices (on their orders). The invoices themselves are
 * kept in Mzyan, as accounting law requires.
 */
final class Privacy {

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'admin_init', array( __CLASS__, 'policy_text' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'add_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'add_eraser' ) );

		// Orders: within WooCommerce's own export and erasure, which follow its setting on erasing order data.
		add_filter( 'woocommerce_privacy_export_order_personal_data', array( __CLASS__, 'export_order' ), 10, 2 );
		add_action( 'woocommerce_privacy_remove_order_personal_data', array( __CLASS__, 'erase_order' ) );
	}

	/**
	 * Suggested text for the site's privacy policy.
	 *
	 * @return void
	 */
	public static function policy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$content  = '<p class="privacy-policy-tutorial">' . esc_html__( 'This shop uses Mzyan for its invoices. Adapt this text to your situation.', 'mzyan-for-woocommerce' ) . '</p>';
		$content .= '<p>' . esc_html__( 'When we invoice an order, we send its details to Mzyan, our invoicing service, so that it creates the invoice: the products, quantities, prices, taxes, discounts and shipping, the payment method and date, and your billing details (name, company and ICE if given, address and e-mail address). When an order is refunded or cancelled, we send what is needed to create the credit note.', 'mzyan-for-woocommerce' ) . '</p>';
		$content .= '<p>' . esc_html__( 'Mzyan may e-mail your invoice to you on our behalf. If you have an account with us, the ICE you give is also kept on it for your next orders.', 'mzyan-for-woocommerce' ) . '</p>';
		$content .= '<p>' . esc_html__( 'Invoices and credit notes are kept for as long as accounting and tax law requires, even if you ask us to delete your account.', 'mzyan-for-woocommerce' ) . '</p>';
		$content .= '<p>' . sprintf(
			/* translators: %s: link to Mzyan's privacy policy. */
			esc_html__( 'Mzyan\'s privacy policy: %s', 'mzyan-for-woocommerce' ),
			'<a href="https://mzyan.com/confidentialite/">https://mzyan.com/confidentialite/</a>'
		) . '</p>';

		wp_add_privacy_policy_content( 'Mzyan for WooCommerce', wp_kses_post( wpautop( $content, false ) ) );
	}

	/**
	 * Registers the exporter.
	 *
	 * @param array<string, array<string, mixed>> $exporters Exporters.
	 * @return array<string, array<string, mixed>>
	 */
	public static function add_exporter( $exporters ) {
		$exporters['mzyan-for-woocommerce'] = array(
			'exporter_friendly_name' => __( 'Mzyan for WooCommerce', 'mzyan-for-woocommerce' ),
			'callback'               => array( __CLASS__, 'export' ),
		);

		return $exporters;
	}

	/**
	 * Registers the eraser.
	 *
	 * @param array<string, array<string, mixed>> $erasers Erasers.
	 * @return array<string, array<string, mixed>>
	 */
	public static function add_eraser( $erasers ) {
		$erasers['mzyan-for-woocommerce'] = array(
			'eraser_friendly_name' => __( 'Mzyan for WooCommerce', 'mzyan-for-woocommerce' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);

		return $erasers;
	}

	/**
	 * Meta keys of the ICE on a customer account: the classic checkout's field, then the Checkout block's.
	 *
	 * @return array<int, string>
	 */
	private static function customer_ice_keys() {
		return array( Checkout_Fields::CLASSIC_FIELD, '_wc_other/' . Checkout_Fields::BLOCK_FIELD );
	}

	/**
	 * Meta keys of the ICE on an order: the classic checkout's field, then the Checkout block's.
	 *
	 * @return array<int, string>
	 */
	private static function order_ice_keys() {
		return array( '_' . Checkout_Fields::CLASSIC_FIELD, '_wc_other/' . Checkout_Fields::BLOCK_FIELD );
	}

	/**
	 * Exports a person's ICE and the link between them and their Mzyan client record.
	 *
	 * @param string $email E-mail address.
	 * @param int    $page  Page.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public static function export( $email, $page = 1 ) {
		unset( $page );
		$user   = get_user_by( 'email', $email );
		$data   = array();
		$values = array();

		if ( $user ) {
			foreach ( self::customer_ice_keys() as $key ) {
				$ice = get_user_meta( $user->ID, $key, true );
				if ( is_scalar( $ice ) && '' !== (string) $ice ) {
					$values[] = array(
						'name'  => __( 'ICE', 'mzyan-for-woocommerce' ),
						'value' => sanitize_text_field( (string) $ice ),
					);
				}
			}

			$map = get_user_meta( $user->ID, Client_Resolver::USER_META, true );
			if ( is_array( $map ) ) {
				foreach ( $map as $client ) {
					$values[] = array(
						'name'  => __( 'Mzyan client record', 'mzyan-for-woocommerce' ),
						'value' => sanitize_text_field( (string) $client ),
					);
				}
			}

			if ( $values ) {
				$data[] = array(
					'group_id'    => 'mzyan-for-woocommerce',
					'group_label' => __( 'Mzyan', 'mzyan-for-woocommerce' ),
					'item_id'     => 'mzyan-customer-' . $user->ID,
					'data'        => $values,
				);
			}
		}

		return array(
			'data' => $data,
			'done' => true,
		);
	}

	/**
	 * Erases a person's ICE and the link between them and their Mzyan client record. Their client record and invoices
	 * in Mzyan are not touched: the invoices are kept as the law requires.
	 *
	 * @param string $email E-mail address.
	 * @param int    $page  Page.
	 * @return array{items_removed: bool, items_retained: bool, messages: array<int, string>, done: bool}
	 */
	public static function erase( $email, $page = 1 ) {
		unset( $page );
		$user    = get_user_by( 'email', $email );
		$removed = false;

		if ( $user ) {
			foreach ( array_merge( self::customer_ice_keys(), array( Client_Resolver::USER_META ) ) as $key ) {
				if ( '' !== get_user_meta( $user->ID, $key, true ) && delete_user_meta( $user->ID, $key ) ) {
					$removed = true;
				}
			}
		}

		return array(
			'items_removed'  => $removed,
			'items_retained' => true,
			'messages'       => array(
				__( 'Mzyan: this request does not change the customer\'s client record in Mzyan; handle it in Mzyan. Invoices and credit notes stay in Mzyan.', 'mzyan-for-woocommerce' ),
			),
			'done'           => true,
		);
	}

	/**
	 * Adds the ICE and the invoice number to WooCommerce's export of an order.
	 *
	 * @param array<int, array<string, string>> $personal_data Name and value pairs.
	 * @param \WC_Order                         $order         Order.
	 * @return array<int, array<string, string>>
	 */
	public static function export_order( $personal_data, $order ) {
		if ( ! $order instanceof \WC_Order ) {
			return $personal_data;
		}

		foreach ( self::order_ice_keys() as $key ) {
			$ice = $order->get_meta( $key );
			if ( is_scalar( $ice ) && '' !== (string) $ice ) {
				$personal_data[] = array(
					'name'  => __( 'ICE', 'mzyan-for-woocommerce' ),
					'value' => sanitize_text_field( (string) $ice ),
				);
				break;
			}
		}

		$state = Order_State::get( $order );
		if ( '' !== (string) $state['number'] ) {
			$personal_data[] = array(
				'name'  => __( 'Mzyan invoice number', 'mzyan-for-woocommerce' ),
				'value' => sanitize_text_field( (string) $state['number'] ),
			);
		}

		return (array) $personal_data;
	}

	/**
	 * Removes the ICE from an order whose personal data WooCommerce erases, and the text of its last error, which can
	 * quote the ICE or a name. The link to its invoice stays: the invoice is kept in Mzyan, as the law requires.
	 *
	 * @param \WC_Order $order Order.
	 * @return void
	 */
	public static function erase_order( $order ) {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$changed = false;
		foreach ( self::order_ice_keys() as $key ) {
			if ( '' !== (string) $order->get_meta( $key ) ) {
				$order->delete_meta_data( $key );
				$changed = true;
			}
		}

		$state = Order_State::get( $order );
		if ( isset( $state['last_error']['message'] ) && '' !== $state['last_error']['message'] ) {
			$state['last_error']['message'] = '';
			Order_State::save( $order, $state ); // Saves the order, with the ICE removed above.
		} elseif ( $changed ) {
			$order->save();
		}
	}
}
