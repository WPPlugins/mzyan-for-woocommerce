<?php
/**
 * Refunds and cancellations.
 *
 * @package MzyanForWooCommerce
 */

namespace Mzyan\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * What a refund or a cancellation becomes in Mzyan.
 *
 * - Before the invoice is issued, the draft is simply brought in line with the order (or deleted when nothing is
 *   left to invoice).
 * - Once it is issued, an invoice is never changed: each refund becomes a credit note on it, and a cancellation a
 *   credit note for what remains.
 */
final class Refund_Sync {

	/**
	 * Ids of the order's refunds, oldest first.
	 *
	 * @param \WC_Order $order Order.
	 * @return array<int, int>
	 */
	public static function refund_ids( \WC_Order $order ) {
		$ids = array();
		foreach ( $order->get_refunds() as $refund ) {
			$ids[] = (int) $refund->get_id();
		}
		sort( $ids );

		return $ids;
	}

	/**
	 * What makes a draft's content in an invoice body: what bringing it in line with the order changes.
	 *
	 * @param array<string, mixed> $body Invoice body.
	 * @return array<string, mixed>
	 */
	public static function draft_fields( array $body ) {
		$fields = array(
			'lines' => isset( $body['lines'] ) ? $body['lines'] : array(),
			'notes' => isset( $body['notes'] ) ? $body['notes'] : '',
		);
		if ( isset( $body['exemption_reason'] ) ) {
			$fields['exemption_reason'] = $body['exemption_reason'];
		}

		return $fields;
	}

	/**
	 * Fingerprint of a draft's content.
	 *
	 * @param array<string, mixed> $fields From draft_fields().
	 * @return string
	 */
	public static function draft_hash( array $fields ) {
		return md5( (string) wp_json_encode( $fields ) );
	}

	/**
	 * Brings a draft invoice in line with the order (refunds made since, a setting corrected since), and dates it of
	 * the day it is issued. A draft a person changed in Mzyan is never overwritten.
	 *
	 * @param \WC_Order            $order      Order.
	 * @param array<string, mixed> $state      State.
	 * @param array<string, mixed> $connection Connection details.
	 * @param Api_Client           $api        API client.
	 * @param bool                 $issuing    Whether it is issued next.
	 * @return array<string, mixed>
	 * @throws Api_Error When Mzyan refuses or cannot be reached (a Sync_Error goes through when the order cannot be
	 *                   invoiced as it is).
	 */
	public static function update_draft( \WC_Order $order, array $state, array $connection, Api_Client $api, $issuing ) {
		$new = array_values( array_diff( self::refund_ids( $order ), array_map( 'intval', array_keys( (array) $state['credit_notes'] ) ) ) );

		if ( $new && Amounts::to_minor( (float) $order->get_total() - (float) $order->get_total_refunded() ) <= 0 ) {
			return self::delete_draft( $order, $state, $api, __( 'Draft invoice deleted: the order is fully refunded.', 'mzyan-for-woocommerce' ) );
		}

		if ( ! empty( $state['foreign'] ) ) {
			return self::leave_refunds( $order, $state, $new );
		}

		$built  = ( new Invoice_Builder( $order, $connection, Account::meta(), new Product_Resolver( $api, $connection ) ) )->invoice( $state['client_id'] );
		$fields = self::draft_fields( $built['body'] );
		$hash   = self::draft_hash( $fields );
		$body   = $hash !== $state['body_hash'] ? $fields : array();

		$today = Order_Sync::business_date( time(), $connection );
		if ( $issuing && '' !== $state['issued_on'] && $state['issued_on'] < $today ) {
			// Issued today, so dated today: Mzyan keeps invoices in date order, and asks about a date long past.
			$body['issued_on'] = $today;
			if ( '' !== $state['due_on'] ) {
				$term           = (int) ( new \DateTimeImmutable( $state['issued_on'] ) )->diff( new \DateTimeImmutable( $state['due_on'] ) )->format( '%r%a' );
				$body['due_on'] = ( new \DateTimeImmutable( $today ) )->modify( '+' . max( 0, $term ) . ' days' )->format( 'Y-m-d' );
			}
		}

		if ( ! $body ) {
			foreach ( $new as $refund_id ) {
				$state['credit_notes'][ $refund_id ] = array( 'status' => 'included' );
			}
			return $state;
		}

		try {
			// If-Match: changed only if nobody changed it in Mzyan since the plugin's last write.
			$response = $api->patch(
				'/invoices/' . rawurlencode( $state['invoice_id'] ),
				$body,
				Order_Sync::key( 'draft', $state, $order, $body ),
				(string) $state['our_version']
			);
		} catch ( Api_Error $error ) {
			if ( 412 !== $error->status() ) {
				throw $error;
			}

			// Someone changed the draft in Mzyan: their work is kept, and the plugin no longer changes this draft.
			$state['foreign'] = true;
			return self::leave_refunds( $order, $state, $new );
		}

		$state                = Order_Sync::absorb_invoice( $state, isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : array() );
		$state['our_version'] = $state['version'];
		$state['body_hash']   = $hash;
		$state['difference']  = $built['difference'];
		foreach ( $new as $refund_id ) {
			$state['credit_notes'][ $refund_id ] = array( 'status' => 'included' );
		}
		Order_State::save( $order, $state );

		if ( $new ) {
			Order_Sync::done( 'draft_refund', __( 'Draft invoice updated with the refund.', 'mzyan-for-woocommerce' ) );
		}

		return $state;
	}

	/**
	 * Refunds made on a draft that a person changed in Mzyan: left to them, said on the order.
	 *
	 * @param \WC_Order            $order   Order.
	 * @param array<string, mixed> $state   State.
	 * @param array<int, int>      $refunds Refund ids not handled yet.
	 * @return array<string, mixed>
	 */
	private static function leave_refunds( \WC_Order $order, array $state, array $refunds ) {
		foreach ( $refunds as $refund_id ) {
			$state['credit_notes'][ $refund_id ] = array( 'status' => 'manual' );
		}
		Order_State::save( $order, $state );

		if ( $refunds ) {
			$order->add_order_note( __( 'Mzyan: the draft invoice was changed in Mzyan, so the plugin did not change it. Deduct this refund from the draft in Mzyan before issuing it.', 'mzyan-for-woocommerce' ) );
		}

		return $state;
	}

	/**
	 * Turns each refund not handled yet into a credit note on the issued invoice.
	 *
	 * @param \WC_Order            $order      Order.
	 * @param array<string, mixed> $state      State.
	 * @param array<string, mixed> $connection Connection details.
	 * @param Api_Client           $api        API client.
	 * @return array<string, mixed>
	 * @throws Api_Error When Mzyan refuses or cannot be reached.
	 * @throws Sync_Error When a refund cannot be written as a credit note.
	 */
	public static function credit_notes( \WC_Order $order, array $state, array $connection, Api_Client $api ) {
		$open = array();
		foreach ( self::refund_ids( $order ) as $refund_id ) {
			$status = isset( $state['credit_notes'][ $refund_id ]['status'] ) ? $state['credit_notes'][ $refund_id ]['status'] : '';
			if ( ! in_array( $status, array( 'included', 'issued', 'covered', 'manual', 'draft' ), true ) ) {
				$open[] = $refund_id;
			}
		}

		foreach ( $open as $index => $refund_id ) {
			$refund = wc_get_order( $refund_id );
			if ( ! $refund instanceof \WC_Order_Refund ) {
				continue;
			}

			$is_last = ( count( $open ) - 1 === $index ) && Amounts::to_minor( (float) $order->get_total() - (float) $order->get_total_refunded() ) <= 0;
			$state   = self::credit_note( $order, $state, $connection, $api, $refund, $is_last );

			if ( Order_State::REVIEW === $state['state'] || Order_Sync::stopped( $state ) ) {
				// Waiting for a person (the next refunds wait too, in order), or the invoice was cancelled in Mzyan.
				return $state;
			}
		}

		return $state;
	}

	/**
	 * The credit note of one refund, continuing from the last step done.
	 *
	 * @param \WC_Order            $order      Order.
	 * @param array<string, mixed> $state      State.
	 * @param array<string, mixed> $connection Connection details.
	 * @param Api_Client           $api        API client.
	 * @param \WC_Order_Refund     $refund     Refund.
	 * @param bool                 $whole_rest Whether this refund completes a full refund of the order.
	 * @return array<string, mixed>
	 * @throws Api_Error When Mzyan refuses or cannot be reached.
	 * @throws Sync_Error When the refund cannot be written as a credit note.
	 */
	private static function credit_note( \WC_Order $order, array $state, array $connection, Api_Client $api, \WC_Order_Refund $refund, $whole_rest ) {
		$refund_id = (int) $refund->get_id();
		$record    = isset( $state['credit_notes'][ $refund_id ] ) && is_array( $state['credit_notes'][ $refund_id ] ) ? $state['credit_notes'][ $refund_id ] : array();
		$record    = array_merge(
			array(
				'status'  => '',
				'id'      => '',
				'number'  => '',
				'whole'   => false,
				'version' => '',
			),
			$record
		);
		$invoice   = null;

		if ( '' === $record['id'] ) {
			$invoice = Order_Sync::fetch_invoice( $state['invoice_id'], $api );
			$state   = Order_Sync::absorb_invoice( $state, $invoice );
			if ( Order_Sync::cancelled_in_mzyan( $order, $state ) ) {
				return $state;
			}
			$remaining = (int) $invoice['total_ttc_minor'] - Amounts::to_minor( isset( $invoice['credited'] ) ? $invoice['credited'] : 0 );

			if ( $remaining <= 0 ) {
				$record['status']                    = 'covered';
				$state['credit_notes'][ $refund_id ] = $record;
				Order_State::save( $order, $state );
				/* translators: %d: refund id. */
				Order_Sync::done( 'credit_' . $refund_id, sprintf( __( 'Refund #%d needs no credit note, the invoice is already fully credited.', 'mzyan-for-woocommerce' ), $refund_id ) );
				return $state;
			}

			$built = null;
			try {
				$built = ( new Invoice_Builder( $order, $connection, Account::meta() ) )->refund( $refund, $invoice );
			} catch ( Sync_Error $error ) {
				if ( ! $whole_rest ) {
					throw $error;
				}
				// The last refund can always credit what remains, with the lines Mzyan copies from the invoice.
			}
			if ( $built ) {
				// Never more than what remains to credit (a rounding centime on the last refund, for instance). For the
				// whole rest, the lines Mzyan copies can sum a centime or two short of it: the plugin's own lines are
				// used then, but only when they make exactly what remains.
				$whole_rest = $whole_rest ? $built['expected']['ttc'] !== $remaining : $built['expected']['ttc'] >= $remaining;
			}

			$response = $api->post(
				'/invoices/' . rawurlencode( $state['invoice_id'] ) . '/credit-notes',
				array( 'confirm' => true ),
				Order_Sync::key( 'credit', $state, $refund )
			);
			$note     = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : array();
			if ( empty( $note['id'] ) ) {
				throw new Api_Error( __( 'Mzyan did not return the new credit note.', 'mzyan-for-woocommerce' ), 502, 'invalid_response' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
			}

			$record['id']      = (string) $note['id'];
			$record['version'] = isset( $note['version'] ) ? (string) $note['version'] : '';
			$record['whole']   = (bool) $whole_rest;
			$record['status']  = 'created';
			if ( ! $whole_rest && $built ) {
				$record['lines'] = $built['lines'];
			}
			$state['credit_notes'][ $refund_id ] = $record;
			Order_State::save( $order, $state );
		}

		if ( 'created' === $record['status'] && ! $record['whole'] ) {
			try {
				$response = self::patch_lines( $api, $state, $record, $refund );
			} catch ( Api_Error $error ) {
				if ( 412 !== $error->status() ) {
					throw $error;
				}

				// Changed in Mzyan before the plugin set its lines: never issued as it is (it may credit everything).
				/* translators: %d: refund id. */
				$text = sprintf( __( 'The draft credit note of refund #%d was changed in Mzyan before the plugin could set its lines. Check it in Mzyan, then use "Confirm and issue".', 'mzyan-for-woocommerce' ), $refund_id );

				$record['status']                    = 'review';
				$state['credit_notes'][ $refund_id ] = $record;
				$state['state']                      = Order_State::REVIEW;
				$state['last_error']                 = Order_Sync::error_entry( $error->error_code(), $text, false );
				Order_Sync::note_once( $order, $state, 'credit_changed_' . $refund_id, 'Mzyan: ' . $text );
				Order_State::save( $order, $state );
				return $state;
			}
			unset( $record['lines'] );
			$record['status']                    = 'lines';
			$record['version']                   = isset( $response['data']['version'] ) ? (string) $response['data']['version'] : '';
			$state['credit_notes'][ $refund_id ] = $record;
			Order_State::save( $order, $state );
		}

		if ( 'draft' === Settings::get( 'issue_mode' ) ) {
			$record['status']                    = 'draft';
			$state['credit_notes'][ $refund_id ] = $record;
			Order_State::save( $order, $state );
			/* translators: %d: refund id. */
			Order_Sync::done( 'credit_' . $refund_id, sprintf( __( 'Draft credit note created for refund #%d. Issue it in Mzyan.', 'mzyan-for-woocommerce' ), $refund_id ) );
			return $state;
		}

		$state['credit_notes'][ $refund_id ] = self::issue_credit_note( $order, $state, $api, $record, 'credit_issue', $refund, $invoice );
		Order_State::save( $order, $state );

		return $state;
	}

	/**
	 * Sets the lines of a draft credit note (If-Match: only if nobody changed it in Mzyan since its creation).
	 *
	 * @param Api_Client           $api       API client.
	 * @param array<string, mixed> $state     State.
	 * @param array<string, mixed> $record    Credit note record, with its lines.
	 * @param \WC_Order_Refund     $refund    Refund.
	 * @return array<string, mixed>|null Answer.
	 * @throws Api_Error When Mzyan refuses (412: changed in Mzyan) or cannot be reached.
	 */
	private static function patch_lines( Api_Client $api, array $state, array $record, \WC_Order_Refund $refund ) {
		$path = '/credit-notes/' . rawurlencode( $record['id'] );
		$body = array( 'lines' => $record['lines'] );

		// The same lines without their articles: what is sent once more when an article was archived in Mzyan since.
		$bare = array(
			'lines' => array_map(
				static function ( $line ) {
					unset( $line['product_id'] );
					return $line;
				},
				$record['lines']
			),
		);

		try {
			return $api->patch( $path, $body, Order_Sync::key( 'credit_lines', $state, $refund, $body ), $record['version'] );
		} catch ( Api_Error $error ) {
			$articles = false;
			foreach ( array_keys( $error->field_errors() ) as $field ) {
				$articles = $articles || 1 === preg_match( '/^lines\.\d+\.product_id$/', (string) $field );
			}
			if ( 422 !== $error->status() || ! $articles || $bare === $body ) {
				throw $error;
			}
		}

		return $api->patch( $path, $bare, Order_Sync::key( 'credit_lines', $state, $refund, $bare ), $record['version'] );
	}

	/**
	 * Issues a credit note.
	 *
	 * @param \WC_Order                 $order   Order.
	 * @param array<string, mixed>      $state   State (updated: in review when Mzyan asks a person).
	 * @param Api_Client                $api     API client.
	 * @param array<string, mixed>      $record  Credit note record.
	 * @param string                    $step    Step of its key: credit_issue (a refund) or cancel_issue.
	 * @param \WC_Abstract_Order        $item    The refund, or the order for a cancellation.
	 * @param array<string, mixed>|null $invoice The invoice as read before this credit note, when read in this job.
	 * @return array<string, mixed> The record.
	 * @throws Api_Error When Mzyan refuses or cannot be reached.
	 */
	private static function issue_credit_note( \WC_Order $order, array &$state, Api_Client $api, array $record, $step, \WC_Abstract_Order $item, $invoice ) {
		// A person's confirmation is for the credit note waiting for it.
		$confirm = ! empty( $state['confirm_warnings'] ) && 'review' === $record['status'];

		try {
			$response = $api->post(
				'/credit-notes/' . rawurlencode( $record['id'] ) . '/issue',
				$confirm ? array( 'confirm_warnings' => true ) : array(),
				Order_Sync::key( $step . ( $confirm ? 'c' : '' ), $state, $item )
			);
		} catch ( Api_Error $error ) {
			if ( 'document_not_draft' === $error->error_code() ) {
				// Issued already, by an earlier attempt whose answer was lost or by a person.
				$response = $api->get( '/credit-notes/' . rawurlencode( $record['id'] ) );
			} elseif ( 'issue_warnings' === $error->error_code() || in_array( $error->error_code(), array( 'credit_note_refused', 'action_refused' ), true ) ) {
				// Mzyan asks a person to confirm, or refuses it as it is (more than what is left to credit at a rate):
				// the credit note stays a draft in Mzyan, for a person to check.
				$refused = 'issue_warnings' !== $error->error_code();
				if ( $refused ) {
					++$state['refusals'];
				}
				if ( $refused ) {
					/* translators: %s: Mzyan's reason. */
					$text = sprintf( __( 'The credit note stays a draft in Mzyan, which refuses to issue it as it is (Mzyan: %s). Correct it in Mzyan, then use "Confirm and issue".', 'mzyan-for-woocommerce' ), Order_Sync::words( $error ) );
				} else {
					/* translators: %s: Mzyan's warnings. */
					$text = sprintf( __( 'The credit note is still a draft: Mzyan asks to confirm before issuing it (Mzyan: %s). Check it, then use "Confirm and issue".', 'mzyan-for-woocommerce' ), Order_Sync::words( $error ) );
				}
				$record['status']    = 'review';
				$state['state']      = Order_State::REVIEW;
				$state['last_error'] = Order_Sync::error_entry( $error->error_code(), $text, false );
				Order_Sync::note_once( $order, $state, ( $refused ? 'credit_refused_' : 'credit_review_' ) . $item->get_id(), 'Mzyan: ' . $text );
				return $record;
			} else {
				throw $error;
			}
		}

		$note                      = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : array();
		$record['status']          = 'issued';
		$record['number']          = isset( $note['number'] ) ? (string) $note['number'] : '';
		$record['total_ttc']       = isset( $note['total_ttc_minor'] ) ? (int) $note['total_ttc_minor'] : 0;
		$state['confirm_warnings'] = false;
		if ( Order_State::REVIEW === $state['state'] ) {
			$state['state'] = Order_State::QUEUED;
		}
		Order_Sync::forget_due( $state['invoice_id'] );

		$amount = Amounts::format( (int) $record['total_ttc'], (string) $state['currency'] );
		if ( 'cancel_issue' === $step ) {
			/* translators: 1: credit note number, 2: amount. */
			Order_Sync::done( 'cancel', sprintf( __( 'The order is cancelled; credit note %1$s of %2$s issued.', 'mzyan-for-woocommerce' ), $record['number'], $amount ) );
		} else {
			/* translators: 1: credit note number, 2: amount, 3: refund id. */
			Order_Sync::done( 'credit_' . $item->get_id(), sprintf( __( 'Credit note %1$s of %2$s issued for refund #%3$d.', 'mzyan-for-woocommerce' ), $record['number'], $amount, $item->get_id() ) );
		}

		self::note_overpayment( $state, $api, $invoice, (int) $record['total_ttc'] );

		return $record;
	}

	/**
	 * A cancelled order: its draft invoice deleted, or its issued invoice credited for what remains.
	 *
	 * @param \WC_Order            $order Order.
	 * @param array<string, mixed> $state State.
	 * @param Api_Client           $api   API client.
	 * @return void
	 * @throws Api_Error When Mzyan refuses or cannot be reached.
	 * @throws Sync_Error When the creation of its invoice cannot be confirmed any more.
	 */
	public static function cancel( \WC_Order $order, array $state, Api_Client $api ) {
		if ( ! empty( $state['void'] ) ) {
			return;
		}

		if ( ! Order_State::has_invoice( $state ) ) {
			if ( ! empty( $state['pending']['body'] ) ) {
				if ( ! Order_Sync::resendable( $state['pending'] ) ) {
					$state['pending'] = null;
					++$state['generation'];
					Order_State::save( $order, $state );
					throw new Sync_Error( 'creation_unconfirmed', __( 'Mzyan did not confirm the creation of this cancelled order\'s invoice for more than a day. Check in Mzyan whether a draft invoice was created for it, and delete it if so.', 'mzyan-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
				}

				// Its creation was under way and its answer lost: the invoice may exist. The same key tells.
				try {
					$response = $api->post( '/invoices', $state['pending']['body'], $state['pending']['key'] );
					$state    = Order_Sync::absorb_invoice( $state, isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : array() );
				} catch ( Api_Error $error ) {
					if ( $error->is_temporary() ) {
						throw $error;
					}
				}
				$state['pending'] = null;
			}

			if ( ! Order_State::has_invoice( $state ) ) {
				Order_State::save( $order, Order_Sync::settled( $state, '' ) );
				return;
			}
		}

		try {
			$invoice = Order_Sync::fetch_invoice( $state['invoice_id'], $api );
		} catch ( Api_Error $error ) {
			if ( 404 !== $error->status() ) {
				throw $error;
			}

			// Already gone: deleted by the plugin (its answer lost) or by a person. Nothing is left to cancel.
			$state         = Order_State::start_over( $state );
			$state['void'] = true;
			Order_State::save( $order, Order_Sync::settled( $state, Order_State::VOID ) );
			Order_Sync::done( 'cancel', __( 'The order is cancelled; its draft invoice no longer exists in Mzyan.', 'mzyan-for-woocommerce' ) );
			return;
		}
		$state = Order_Sync::absorb_invoice( $state, $invoice );

		if ( 'annule' === $state['status'] ) {
			// Cancelled in Mzyan too: nothing left to do.
			$state['void'] = true;
			Order_State::save( $order, Order_Sync::settled( $state, Order_State::VOID ) );
			return;
		}

		if ( ! $state['issued'] ) {
			self::delete_draft( $order, $state, $api, __( 'Draft invoice deleted: the order is cancelled.', 'mzyan-for-woocommerce' ) );
			return;
		}

		$remaining = (int) $invoice['total_ttc_minor'] - Amounts::to_minor( isset( $invoice['credited'] ) ? $invoice['credited'] : 0 );
		$record    = isset( $state['cancel_credit'] ) && is_array( $state['cancel_credit'] ) ? $state['cancel_credit'] : array();

		if ( empty( $record['id'] ) ) {
			if ( $remaining <= 0 ) {
				$state['void'] = true;
				Order_State::save( $order, Order_Sync::settled( $state, Order_State::VOID ) );
				return;
			}

			$response = $api->post(
				'/invoices/' . rawurlencode( $state['invoice_id'] ) . '/credit-notes',
				array( 'confirm' => true ),
				Order_Sync::key( 'cancel', $state, $order )
			);
			$note     = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : array();
			if ( empty( $note['id'] ) ) {
				throw new Api_Error( __( 'Mzyan did not return the new credit note.', 'mzyan-for-woocommerce' ), 502, 'invalid_response' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
			}

			$record                 = array(
				'id'     => (string) $note['id'],
				'status' => 'created',
				'whole'  => true,
			);
			$state['cancel_credit'] = $record;
			Order_State::save( $order, $state );
		}

		if ( 'draft' === Settings::get( 'issue_mode' ) ) {
			$state['cancel_credit']['status'] = 'draft';
			$state['void']                    = true;
			Order_State::save( $order, Order_Sync::settled( $state, Order_State::VOID ) );
			Order_Sync::done( 'cancel', __( 'The order is cancelled; a draft credit note for the whole invoice was created. Issue it in Mzyan.', 'mzyan-for-woocommerce' ) );
			return;
		}

		if ( 'issued' !== $record['status'] ) {
			// Its own key, per order: two cancelled orders never share one.
			$state['cancel_credit'] = self::issue_credit_note( $order, $state, $api, $record, 'cancel_issue', $order, $invoice );
			if ( Order_State::REVIEW === $state['state'] ) {
				Order_State::save( $order, $state );
				return;
			}
		}

		$state['void'] = true;
		Order_State::save( $order, Order_Sync::settled( $state, Order_State::VOID ) );
	}

	/**
	 * Deletes a draft invoice the plugin created.
	 *
	 * @param \WC_Order            $order Order.
	 * @param array<string, mixed> $state State.
	 * @param Api_Client           $api   API client.
	 * @param string               $done  Sentence for the order note.
	 * @return array<string, mixed>
	 * @throws Api_Error When Mzyan refuses or cannot be reached.
	 */
	public static function delete_draft( \WC_Order $order, array $state, Api_Client $api, $done ) {
		if ( empty( $state['deleting'] ) ) {
			// Remembered first: if the answer is lost, the draft found gone next time is known to be this deletion.
			$state['deleting'] = true;
			Order_State::save( $order, $state );
		}

		try {
			$api->delete( '/invoices/' . rawurlencode( $state['invoice_id'] ), Order_Sync::key( 'delete', $state, $order ) );
		} catch ( Api_Error $error ) {
			if ( 404 !== $error->status() ) {
				throw $error;
			}
		}

		$state         = Order_State::start_over( $state );
		$state['void'] = true;
		$state         = Order_Sync::settled( $state, Order_State::VOID );
		Order_State::save( $order, $state );
		Order_Sync::done( 'deleted', $done );

		return $state;
	}

	/**
	 * Tells the merchant when a credit note leaves the customer with an overpayment to give back in Mzyan.
	 *
	 * @param array<string, mixed>      $state   State.
	 * @param Api_Client                $api     API client.
	 * @param array<string, mixed>|null $invoice The invoice as read before the credit note, when read in this job.
	 * @param int                       $credit  Total of the credit note (minor units).
	 * @return void
	 */
	private static function note_overpayment( array $state, Api_Client $api, $invoice, $credit ) {
		if ( null === $invoice ) {
			try {
				$invoice = Order_Sync::fetch_invoice( $state['invoice_id'], $api );
				$credit  = 0; // Read after the credit note: already counted.
			} catch ( Api_Error $error ) {
				return;
			}
		}

		$excess = Amounts::to_minor( isset( $invoice['paid'] ) ? $invoice['paid'] : 0 ) + Amounts::to_minor( isset( $invoice['credited'] ) ? $invoice['credited'] : 0 ) + $credit - (int) $invoice['total_ttc_minor'];
		if ( $excess > 0 ) {
			Order_Sync::done(
				'overpayment',
				sprintf(
					/* translators: 1: amount, 2: invoice number. */
					__( 'Invoice %2$s was already paid, so Mzyan now shows an overpayment of %1$s. Once the customer has been refunded, record that refund on the invoice in Mzyan.', 'mzyan-for-woocommerce' ),
					Amounts::format( $excess, (string) $state['currency'] ),
					$state['number']
				)
			);
		}
	}
}
