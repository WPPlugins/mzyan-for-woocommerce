<?php
/**
 * The Mzyan documents of an order: links and PDF downloads.
 *
 * @package MzyanForWooCommerce
 */

namespace Mzyan\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the invoice and credit notes of an order and streams their PDF. Only documents recorded on the order can be
 * asked for, by their place on it (never by an id coming from the browser).
 */
final class Documents {

	/**
	 * Issued documents of an order, by handle.
	 *
	 * @param \WC_Order $order Order.
	 * @return array<string, array{type: string, id: string, number: string, label: string}>
	 */
	public static function issued( \WC_Order $order ) {
		$state = Order_State::get( $order );
		$out   = array();

		if ( $state['issued'] && '' !== $state['invoice_id'] ) {
			$out['invoice'] = array(
				'type'   => 'invoices',
				'id'     => (string) $state['invoice_id'],
				'number' => (string) $state['number'],
				/* translators: %s: invoice number. */
				'label'  => sprintf( __( 'Invoice %s', 'mzyan-for-woocommerce' ), $state['number'] ),
			);
		}

		$notes = (array) $state['credit_notes'];
		if ( ! empty( $state['cancel_credit'] ) ) {
			$notes['cancel'] = $state['cancel_credit'];
		}

		foreach ( $notes as $handle => $note ) {
			if ( is_array( $note ) && isset( $note['status'], $note['id'] ) && 'issued' === $note['status'] && '' !== (string) $note['id'] ) {
				$number                     = isset( $note['number'] ) ? (string) $note['number'] : '';
				$out[ 'credit-' . $handle ] = array(
					'type'   => 'credit-notes',
					'id'     => (string) $note['id'],
					'number' => $number,
					/* translators: %s: credit note number. */
					'label'  => sprintf( __( 'Credit note %s', 'mzyan-for-woocommerce' ), $number ),
				);
			}
		}

		return $out;
	}

	/**
	 * Address of a document in Mzyan.
	 *
	 * @param string $id Document id.
	 * @return string
	 */
	public static function app_url( $id ) {
		return 'https://app.mzyan.com/documents/' . rawurlencode( (string) $id );
	}

	/**
	 * Sends the PDF of one of the order's documents to the browser, then stops.
	 *
	 * @param \WC_Order $order  Order.
	 * @param string    $handle Handle from issued().
	 * @return void
	 */
	public static function stream( \WC_Order $order, $handle ) {
		$documents = self::issued( $order );
		if ( ! isset( $documents[ $handle ] ) ) {
			wp_die( esc_html__( 'This document is not available.', 'mzyan-for-woocommerce' ), '', array( 'response' => 404 ) );
		}

		$document = $documents[ $handle ];

		try {
			$pdf = ( new Api_Client() )->pdf( '/' . $document['type'] . '/' . rawurlencode( $document['id'] ) . '/pdf' );
		} catch ( Api_Error $error ) {
			Logger::warning( sprintf( 'Order %d: PDF of %s not available: %s', $order->get_id(), $handle, $error->full_message() ) );
			wp_die( esc_html__( 'The document could not be downloaded from Mzyan. Please try again later.', 'mzyan-for-woocommerce' ), '', array( 'response' => 502 ) );
		}

		// Only letters, digits, dots, dashes and underscores in the header (the number comes from Mzyan), and at most
		// its last 120 characters, which keep ".pdf".
		$name     = '' !== $document['number'] ? $document['number'] . '.pdf' : $pdf['filename'];
		$filename = sanitize_file_name( (string) substr( (string) preg_replace( '/[^A-Za-z0-9._-]+/', '-', $name ), -120 ) );

		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Length: ' . strlen( $pdf['body'] ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Cache-Control: private, no-store, max-age=0' );

		echo $pdf['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A PDF file checked to be one (Api_Client::pdf), sent as a download.
		exit;
	}
}
