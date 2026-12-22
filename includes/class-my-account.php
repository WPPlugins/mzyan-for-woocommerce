<?php
/**
 * Invoice download in My account.
 *
 * @package MzyanForWooCommerce
 */

namespace Mzyan\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Lets a logged-in customer download the PDF of their own invoices and credit notes. Each download is checked: the
 * nonce of the link, the order belongs to the person (or the person manages orders), the document was issued for that
 * order; and limited to a few per minute, so that nobody can use up the shop's API quota.
 */
final class My_Account {

	const QUERY_ORDER = 'mzyan_wc_document';

	const PER_MINUTE = 10;

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function register() {
		if ( ! Settings::enabled( 'my_account_download' ) ) {
			return;
		}

		add_filter( 'woocommerce_my_account_my_orders_actions', array( __CLASS__, 'order_actions' ), 10, 2 );
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'order_details' ) );
		add_action( 'template_redirect', array( __CLASS__, 'download' ) );
	}

	/**
	 * "Invoice" button in the orders list of My account.
	 *
	 * @param array<string, array<string, string>> $actions Actions.
	 * @param \WC_Order                            $order   Order.
	 * @return array<string, array<string, string>>
	 */
	public static function order_actions( $actions, $order ) {
		if ( $order instanceof \WC_Order ) {
			$documents = Documents::issued( $order );
			if ( isset( $documents['invoice'] ) ) {
				$actions['mzyan_invoice'] = array(
					'url'        => self::url( $order, 'invoice' ),
					'name'       => __( 'Invoice', 'mzyan-for-woocommerce' ),
					/* translators: %s: order number. */
					'aria-label' => sprintf( __( 'Download the invoice of order %s (PDF)', 'mzyan-for-woocommerce' ), $order->get_order_number() ),
				);
			}
		}

		return $actions;
	}

	/**
	 * Links under the order details.
	 *
	 * @param \WC_Order $order Order.
	 * @return void
	 */
	public static function order_details( $order ) {
		if ( ! $order instanceof \WC_Order || ! is_user_logged_in() || ! self::may_download( $order ) ) {
			return;
		}

		$documents = Documents::issued( $order );
		if ( ! $documents ) {
			return;
		}

		echo '<section class="mzyan-wc-documents"><h2>' . esc_html__( 'Invoices', 'mzyan-for-woocommerce' ) . '</h2><ul>';
		foreach ( $documents as $handle => $document ) {
			printf(
				'<li><a href="%1$s">%2$s</a></li>',
				esc_url( self::url( $order, $handle ) ),
				/* translators: %s: document label, e.g. "Invoice FA-2026-0012". */
				esc_html( sprintf( __( 'Download %s (PDF)', 'mzyan-for-woocommerce' ), $document['label'] ) )
			);
		}
		echo '</ul></section>';
	}

	/**
	 * Download link with its nonce.
	 *
	 * @param \WC_Order $order  Order.
	 * @param string    $handle Document handle.
	 * @return string
	 */
	private static function url( \WC_Order $order, $handle ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					self::QUERY_ORDER => $order->get_id(),
					'document'        => $handle,
				),
				wc_get_page_permalink( 'myaccount' )
			),
			'mzyan_wc_document_' . $order->get_id() . '_' . $handle
		);
	}

	/**
	 * Serves a download.
	 *
	 * @return void
	 */
	public static function download() {
		if ( ! isset( $_GET[ self::QUERY_ORDER ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presence check; the nonce is verified below.
			return;
		}

		$order_id = absint( wp_unslash( $_GET[ self::QUERY_ORDER ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified below, with this id in the nonce action.
		$handle   = isset( $_GET['document'] ) ? sanitize_key( wp_unslash( $_GET['document'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified below, with this handle in the nonce action.
		$nonce    = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';

		if ( ! is_user_logged_in() ) {
			auth_redirect();
		}

		if ( ! wp_verify_nonce( $nonce, 'mzyan_wc_document_' . $order_id . '_' . $handle ) ) {
			wp_die( esc_html__( 'This link has expired. Open the order again from your account.', 'mzyan-for-woocommerce' ), '', array( 'response' => 403 ) );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || ! self::may_download( $order ) ) {
			wp_die( esc_html__( 'This document is not available.', 'mzyan-for-woocommerce' ), '', array( 'response' => 404 ) );
		}

		// One download at a time per person, so that parallel requests cannot get past the counter below. Released
		// when the request ends (Documents::stream() and wp_die() stop it).
		$lock = Lock::acquire( 'download-' . get_current_user_id() );
		if ( null === $lock ) {
			wp_die( esc_html__( 'A download is already in progress. Please try again in a moment.', 'mzyan-for-woocommerce' ), '', array( 'response' => 429 ) );
		}
		add_action(
			'shutdown',
			static function () use ( $lock ) {
				Lock::release( $lock );
			}
		);

		if ( ! self::within_limit() ) {
			wp_die( esc_html__( 'Too many downloads. Please try again in a minute.', 'mzyan-for-woocommerce' ), '', array( 'response' => 429 ) );
		}

		Documents::stream( $order, $handle );
	}

	/**
	 * Whether the current person may download this order's documents: the customer, or a person who may edit this
	 * very order.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	private static function may_download( \WC_Order $order ) {
		$user_id = get_current_user_id();

		return $user_id > 0 && ( (int) $order->get_customer_id() === $user_id || ( current_user_can( Admin::CAPABILITY ) && Admin::may_edit( $order ) ) );
	}

	/**
	 * A few downloads per minute and per person (each one asks Mzyan for the PDF, within the shop's API quota). Read
	 * and written under the person's download lock.
	 *
	 * @return bool
	 */
	private static function within_limit() {
		$key   = 'mzyan_wc_dl_' . get_current_user_id();
		$count = (int) get_transient( $key );

		if ( $count >= self::PER_MINUTE ) {
			return false;
		}

		set_transient( $key, $count + 1, MINUTE_IN_SECONDS );

		return true;
	}
}
