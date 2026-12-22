<?php
/**
 * Order to invoice synchronisation.
 *
 * @package MzyanForWooCommerce
 */

namespace Mzyan\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Brings the Mzyan side of an order where the order is: its invoice created, issued and settled, its refunds turned
 * into credit notes, its cancellation reflected. Runs in the background (Action Scheduler), never during the
 * customer's checkout, one job per order at a time.
 *
 * Each step is saved as soon as it succeeds, and each write carries an idempotency key and resends exactly the same
 * body when repeated: whatever fails (timeout, server down, PHP stopped halfway), running the job again continues
 * where it stopped and never creates a second invoice, payment or credit note. An issued invoice is never modified:
 * corrections go through credit notes.
 */
final class Order_Sync {

	const GROUP = 'mzyan-for-woocommerce';

	const HOOK = 'mzyan_wc_sync_order';

	/**
	 * The hourly check of the draft invoices that orders wait on: a person may issue or delete them in Mzyan.
	 */
	const DRAFTS_HOOK = 'mzyan_wc_check_drafts';

	/**
	 * Orders with a draft that a check reads, and queues again, at most (the most recent first).
	 */
	const DRAFTS_LIMIT = 500;

	/**
	 * Pages of Mzyan's draft invoices (100 each) that a check reads at most.
	 */
	const DRAFTS_PAGES = 50;

	/**
	 * Order meta: what a person asked while a job was working on the order (kept apart from the state, which only the
	 * job writes then).
	 */
	const META_REQUEST = '_mzyan_wc_request';

	/**
	 * Waiting times between retries after a temporary failure, in seconds.
	 *
	 * @var array<int, int>
	 */
	const RETRY_DELAYS = array( 60, 300, 900, 3600, 10800, 21600, 43200 );

	/**
	 * Mzyan remembers an idempotency key for 24 hours: a write whose answer was lost is never sent again after this
	 * long, since it could then be done twice.
	 */
	const RESEND_LIMIT = 82800;

	/**
	 * Orders created this long before the shop was connected are not invoiced on their own (an imported history, old
	 * orders completed in bulk): only on demand.
	 */
	const OLD_ORDERS = 604800;

	/**
	 * Errors written by the plugin itself (in its language), not by Mzyan: the network, a pause, an unreadable answer.
	 */
	const OWN_ERRORS = array( 'network_error', 'api_paused', 'missing_key', 'not_a_pdf', 'encoding_failed', 'idempotency_key_invalid', 'invalid_json', 'invalid_response', 'response_too_large', 'non_json_response' );

	/**
	 * What the current job did, for the one order note it adds at its end.
	 *
	 * @var array<string, string>
	 */
	private static $done = array();

	/**
	 * Amount due on each invoice, as read during the current job (minor units).
	 *
	 * @var array<string, int>
	 */
	private static $due = array();

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status_changed' ), 20, 3 );
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'on_payment_complete' ), 20, 1 );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'on_refunded' ), 20, 1 );
		add_action( self::HOOK, array( __CLASS__, 'run' ), 10, 1 );
		add_action( 'action_scheduler_failed_execution', array( __CLASS__, 'on_job_stopped' ), 10, 1 );
		add_action( 'action_scheduler_unexpected_shutdown', array( __CLASS__, 'on_job_stopped' ), 10, 1 );
		add_action( 'action_scheduler_failed_action', array( __CLASS__, 'on_job_stopped' ), 10, 1 );
		add_action( self::DRAFTS_HOOK, array( __CLASS__, 'check_drafts' ), 10, 0 );
		// The hourly check is kept in line once a day (Action Scheduler's hook for this), after an activation, an update
		// or a new connection (Plugin::resume()), and when a job leaves an order with a draft. Nothing runs on the
		// shop's pages.
		add_action( 'action_scheduler_ensure_recurring_actions', array( __CLASS__, 'schedule_drafts_check' ), 10, 0 );
		add_action( Plugin::RESUME_HOOK, array( __CLASS__, 'schedule_drafts_check' ), 10, 0 );
	}

	/**
	 * An order changed status.
	 *
	 * @param int    $order_id Order id.
	 * @param string $from     Previous status (without "wc-").
	 * @param string $to       New status (without "wc-").
	 * @return void
	 */
	public static function on_status_changed( $order_id, $from, $to ) {
		unset( $from );

		// Even when the saved key cannot be read any more: the order waits, and goes once the key is entered again.
		if ( ! Account::has_key() ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$triggers = (array) Settings::get( 'trigger_statuses' );
		if ( in_array( 'wc-' . $to, $triggers, true ) ) {
			if ( ! self::is_followed( $order ) && ( self::predates_connection( $order ) || self::other_currency( $order ) ) ) {
				return;
			}
			self::queue( $order_id );
			return;
		}

		if ( 'cancelled' === $to ) {
			if ( Settings::enabled( 'cancelled_orders' ) && self::is_followed( $order ) ) {
				self::queue( $order_id );
			}
			return;
		}

		// Paid (WooCommerce sets the date paid as the status changes) or completed: its invoice was waiting for this.
		if ( ( 'completed' === $to || null !== $order->get_date_paid() ) && self::waits_for_payment( $order ) ) {
			self::queue( $order_id );
		}
	}

	/**
	 * A payment was completed. Its status change has already queued the order, unless the status stayed the same.
	 *
	 * @param int $order_id Order id.
	 * @return void
	 */
	public static function on_payment_complete( $order_id ) {
		if ( ! Account::has_key() ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( $order instanceof \WC_Order && null !== $order->get_date_paid() && self::waits_for_payment( $order ) && ! self::due( self::waiting( array( 'order_id' => (int) $order_id ) ) ) ) {
			self::queue( $order_id );
		}
	}

	/**
	 * Whether the order's invoice waits for the order to be paid: a draft kept until then, or an issued invoice (asked
	 * for by a person) whose payment is not recorded yet.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	private static function waits_for_payment( \WC_Order $order ) {
		$state = Order_State::get( $order );
		if ( ! Order_State::has_invoice( $state ) ) {
			return false;
		}

		if ( $state['issued'] ) {
			return Order_State::ISSUED === $state['state'] && empty( $state['payment'] ) && Settings::enabled( 'record_payments' );
		}

		return Order_State::DRAFT === $state['state'] && 'draft' !== Settings::get( 'issue_mode' );
	}

	/**
	 * A refund was made.
	 *
	 * @param int $order_id Order id.
	 * @return void
	 */
	public static function on_refunded( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( Account::has_key() && $order instanceof \WC_Order && self::is_followed( $order ) ) {
			self::queue( $order_id );
		}
	}

	/**
	 * Queues the job of an order.
	 *
	 * @param int  $order_id Order id.
	 * @param bool $confirm  Confirmed by a person: Mzyan's warnings, or the client found by the order's ICE.
	 * @param bool $manual   Asked by a person: invoice the order whatever its status (except cancelled).
	 * @param bool $restart  Asked by a person: a new invoice when the earlier one was deleted or cancelled in Mzyan
	 *                       (decided under the lock, on the state as the jobs left it).
	 * @return void
	 */
	public static function queue( $order_id, $confirm = false, $manual = false, $restart = false ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$lock = Lock::acquire( 'order-' . (int) $order_id );
		if ( null === $lock ) {
			// A job is working on this order: writing its state now could undo the steps it is saving. The request
			// waits apart, for the job queued below.
			$request = $order->get_meta( self::META_REQUEST, true );
			$request = is_array( $request ) ? $request : array();
			$order->update_meta_data(
				self::META_REQUEST,
				array(
					'confirm' => $confirm || ! empty( $request['confirm'] ),
					'manual'  => $manual || ! empty( $request['manual'] ),
					'restart' => $restart || ! empty( $request['restart'] ),
				)
			);
			$order->save_meta_data();
		} else {
			try {
				// Read under the lock, from the database: a job may have just saved its steps.
				$order->read_meta_data( true );
				self::take_request( $order, $confirm, $manual, true, $restart );
			} finally {
				Lock::release( $lock );
			}
		}

		self::enqueue( array( 'order_id' => (int) $order_id ) );
	}

	/**
	 * Action Scheduler job.
	 *
	 * @param int $order_id Order id.
	 * @return void
	 */
	public static function run( $order_id ) {
		self::with_lock(
			(int) $order_id,
			static function ( \WC_Order $order ) {
				$state = self::take_request( $order, false, false, false );

				if ( ! self::paused( $order, $state ) ) {
					self::reconcile( $order );
				}
			}
		);

		// An order left waiting on a draft invoice: the hourly check follows it.
		$order = wc_get_order( (int) $order_id );
		if ( $order instanceof \WC_Order && self::has_draft( Order_State::get( $order ) ) ) {
			self::schedule_drafts_check( true );
		}
	}

	/**
	 * Keeps the hourly check of the drafts in line: there while the shop is connected and an order waits on a draft
	 * invoice, removed otherwise.
	 *
	 * @param bool $known_draft An order is known to wait on a draft (no need to look for one).
	 * @return void
	 */
	public static function schedule_drafts_check( $known_draft = false ) {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}

		$scheduled = as_has_scheduled_action( self::DRAFTS_HOOK, array(), self::GROUP );
		if ( $scheduled && $known_draft ) {
			return;
		}

		$wanted = Account::is_connected() && ( $known_draft || self::orders_with_drafts() );
		if ( $wanted && ! $scheduled ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, HOUR_IN_SECONDS, self::DRAFTS_HOOK, array(), self::GROUP, true );
		} elseif ( ! $wanted && $scheduled ) {
			as_unschedule_all_actions( self::DRAFTS_HOOK, array(), self::GROUP );
		}
	}

	/**
	 * The hourly check: an order whose draft invoice a person issued, deleted or cancelled in Mzyan goes back to its
	 * job, which records it (and, once issued, records the payment and sends the invoice, as set), instead of waiting
	 * for the order's next change.
	 *
	 * @return void
	 */
	public static function check_drafts() {
		if ( Account::is_connected() ) {
			self::requeue_gone_drafts( self::orders_with_drafts() );
		}
		// With no order left on a draft, the daily check removes this job.
	}

	/**
	 * Whether the order waits on its draft invoice (left as a draft, a confirmation to give, an error to correct),
	 * which a person can issue or delete in Mzyan meanwhile.
	 *
	 * @param array<string, mixed> $state State.
	 * @return bool
	 */
	public static function has_draft( array $state ) {
		return Order_State::has_invoice( $state ) && ! $state['issued'] && in_array( $state['state'], array( Order_State::DRAFT, Order_State::REVIEW, Order_State::ERROR ), true );
	}

	/**
	 * The orders that wait on a draft invoice, the most recent first, DRAFTS_LIMIT at most.
	 *
	 * @return array<int, string> Order id => draft invoice id.
	 */
	private static function orders_with_drafts() {
		// The short form of a meta query: the classic order storage ignores a 'meta_query' given to wc_get_orders().
		$orders = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'limit'        => self::DRAFTS_LIMIT,
				'orderby'      => 'ID',
				'order'        => 'DESC',
				'meta_key'     => Order_State::META_STATE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Background job, once an hour; the state meta is a short scalar.
				'meta_value'   => array( Order_State::DRAFT, Order_State::REVIEW, Order_State::ERROR ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- As above.
				'meta_compare' => 'IN',
			)
		);

		$drafts = array();
		foreach ( (array) $orders as $order ) {
			if ( $order instanceof \WC_Order ) {
				$state = Order_State::get( $order );
				if ( self::has_draft( $state ) ) {
					$drafts[ $order->get_id() ] = (string) $state['invoice_id'];
				}
			}
		}

		return $drafts;
	}

	/**
	 * Queues again the orders whose draft invoice is no longer among Mzyan's drafts (issued, deleted or cancelled
	 * there): their job reads it and records what became of it. Mzyan's drafts are read as one list, 100 at a time;
	 * never one request per order. Also called by the stock update, for the orders it deducts.
	 *
	 * @param array<int, string> $drafts Order id => draft invoice id.
	 * @return void
	 */
	public static function requeue_gone_drafts( array $drafts ) {
		if ( ! $drafts || ! Account::is_connected() || Account::site_moved() || '' !== Account::auth_problem() ) {
			return;
		}

		$api    = new Api_Client();
		$still  = array();
		$cursor = '';
		try {
			for ( $page = 0; $page < self::DRAFTS_PAGES; $page++ ) {
				$query = array(
					'status' => 'brouillon',
					'limit'  => 100,
				);
				if ( '' !== $cursor ) {
					$query['cursor'] = $cursor;
				}

				$response = $api->get( '/invoices', $query );
				if ( ! isset( $response['data'] ) || ! is_array( $response['data'] ) ) {
					return; // Not a list: no draft can be said to be gone.
				}
				foreach ( $response['data'] as $row ) {
					if ( is_array( $row ) && isset( $row['id'] ) ) {
						$still[ (string) $row['id'] ] = true;
					}
				}

				$cursor = isset( $response['meta']['next_cursor'] ) && is_string( $response['meta']['next_cursor'] ) ? $response['meta']['next_cursor'] : '';
				if ( '' === $cursor ) {
					break;
				}
			}
		} catch ( Api_Error $error ) {
			Account::flag_auth_problem( $error );
			Logger::warning( 'Drafts: the draft invoices could not be read: ' . $error->full_message() );
			return;
		}

		if ( '' !== $cursor ) {
			// Not all read: no draft can be said to be gone.
			Logger::info( sprintf( 'Drafts: more than %d draft invoices in Mzyan, not checked.', self::DRAFTS_PAGES * 100 ) );
			return;
		}

		$gone = array();
		foreach ( $drafts as $order_id => $invoice_id ) {
			if ( ! isset( $still[ (string) $invoice_id ] ) ) {
				$gone[] = (int) $order_id;
			}
		}
		foreach ( array_slice( $gone, 0, self::DRAFTS_LIMIT ) as $order_id ) {
			self::queue( $order_id );
		}
	}

	/**
	 * A job of this plugin stopped without finishing (time or memory limit of the server): it is tried again later,
	 * like a temporary failure, instead of leaving the order waiting for ever.
	 *
	 * @param int $action_id Action Scheduler action id.
	 * @return void
	 */
	public static function on_job_stopped( $action_id ) {
		if ( ! class_exists( '\ActionScheduler' ) ) {
			return;
		}

		$action = \ActionScheduler::store()->fetch_action( (int) $action_id );
		$args   = $action->get_args();
		if ( self::HOOK !== $action->get_hook() || empty( $args['order_id'] ) ) {
			return;
		}

		self::fail( (int) $args['order_id'], 'job_stopped', __( 'The background job stopped before its end (a time or memory limit of the server).', 'mzyan-for-woocommerce' ), true );
	}

	/**
	 * Whether the plugin already deals with this order (it has, or is creating, an invoice).
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	private static function is_followed( \WC_Order $order ) {
		$state = Order_State::get( $order );

		return Order_State::has_invoice( $state ) || ! empty( $state['pending'] ) || '' !== $state['state'];
	}

	/**
	 * Whether the order was created well before the shop was connected to Mzyan (left to the merchant's choice).
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	private static function predates_connection( \WC_Order $order ) {
		$since   = Account::connected_since();
		$created = $order->get_date_created();

		return $since > 0 && $created && $created->getTimestamp() < $since - self::OLD_ORDERS;
	}

	/**
	 * Whether the order is in a currency the plugin does not invoice; if so, says why on the order, once.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	private static function other_currency( \WC_Order $order ) {
		$connection = Settings::connection();
		$books      = isset( $connection['currency'] ) ? strtoupper( (string) $connection['currency'] ) : 'MAD';
		$currency   = strtoupper( (string) $order->get_currency() );
		if ( $currency === $books ) {
			return false;
		}

		$message = sprintf(
			/* translators: 1: order currency, 2: currency of the business's books. */
			__( 'This order is in %1$s and your Mzyan business keeps its books in %2$s. An invoice in another currency needs the official exchange rate of its date: create it in Mzyan.', 'mzyan-for-woocommerce' ),
			$currency,
			$books
		);

		$state               = Order_State::get( $order );
		$state['state']      = Order_State::ERROR;
		$state['last_error'] = self::error_entry( 'foreign_currency', $message, false );
		/* translators: %s: reason. */
		self::note_once( $order, $state, 'error_foreign_currency', sprintf( __( 'Mzyan: the order could not be brought up to date in Mzyan. %s', 'mzyan-for-woocommerce' ), $message ) );
		Order_State::save( $order, $state );

		return true;
	}

	/**
	 * Applies what was asked for the order (by this call and while a job was running).
	 *
	 * @param \WC_Order $order   Order.
	 * @param bool      $confirm Confirm Mzyan's warnings.
	 * @param bool      $manual  Invoice it whatever its status.
	 * @param bool      $queued  Called when the order is queued (not by its job): a new start, attempts counted anew.
	 * @param bool      $restart A new invoice, if the earlier one was deleted or cancelled in Mzyan.
	 * @return array<string, mixed> State.
	 */
	private static function take_request( \WC_Order $order, $confirm, $manual, $queued, $restart = false ) {
		$state   = Order_State::get( $order );
		$request = $order->get_meta( self::META_REQUEST, true );
		$asked   = $confirm || $manual;

		if ( is_array( $request ) ) {
			$confirm = $confirm || ! empty( $request['confirm'] );
			$manual  = $manual || ! empty( $request['manual'] );
			$restart = $restart || ! empty( $request['restart'] );
			$asked   = true;
			$queued  = true;
			$order->delete_meta_data( self::META_REQUEST );
			$order->save_meta_data();
		}

		// On the state read under the lock: an invoice a job made since the person's click is kept, never cleared.
		if ( $restart && '' === $state['invoice_id'] && in_array( $state['state'], array( Order_State::VOID, Order_State::DELETED ), true ) ) {
			$state = Order_State::start_over( $state );
		}

		if ( $confirm ) {
			$state['confirm_warnings'] = true;
		}
		if ( $manual ) {
			$state['manual'] = true;
		}
		// A retry planned after a temporary failure keeps counting its attempts (the waits grow, then it stops).
		if ( ( $asked && ( $manual || ! self::stopped( $state ) ) ) || ( $queued && in_array( $state['state'], array( '', Order_State::ERROR, Order_State::RETRY, Order_State::REVIEW ), true ) ) ) {
			$state['state']    = Order_State::QUEUED;
			$state['attempts'] = 0;
		}
		Order_State::save( $order, $state );

		return $state;
	}

	/**
	 * Whether nothing may be sent to Mzyan for now (a copy of the shop, a refused key); the order then waits in the
	 * queue, said once on it, and goes when the merchant has settled it.
	 *
	 * @param \WC_Order            $order Order.
	 * @param array<string, mixed> $state State.
	 * @return bool
	 */
	private static function paused( \WC_Order $order, array $state ) {
		if ( Account::site_moved() ) {
			$note = __( 'Mzyan: on hold. This site\'s address or environment type is not the one connected to Mzyan (a copy of the shop?), so nothing is sent to Mzyan from it until this is settled in WooCommerce > Settings > Integration > Mzyan.', 'mzyan-for-woocommerce' );
		} elseif ( '' !== Account::auth_problem() ) {
			$note = __( 'Mzyan: on hold until the connection to Mzyan works again (see WooCommerce > Settings > Integration > Mzyan). The order is sent then, on its own.', 'mzyan-for-woocommerce' );
		} else {
			return false;
		}

		$state['state'] = Order_State::QUEUED;
		self::note_once( $order, $state, 'paused', $note );
		Order_State::save( $order, $state );

		return true;
	}

	/**
	 * Everything an order needs, from where it stopped.
	 *
	 * @param \WC_Order $order Order.
	 * @return void
	 * @throws Api_Error When Mzyan refuses or cannot be reached.
	 * @throws Sync_Error When the order cannot be invoiced as it is.
	 */
	public static function reconcile( \WC_Order $order ) {
		$connection = Account::current();
		$state      = self::state_for( $order, $connection );
		$api        = new Api_Client();
		$status     = 'wc-' . $order->get_status();
		$triggers   = (array) Settings::get( 'trigger_statuses' );
		$wanted     = in_array( $status, $triggers, true ) || ! empty( $state['manual'] );

		if ( self::stopped( $state ) ) {
			// Deleted or cancelled by a person in Mzyan: never made again behind their back. "Create the invoice"
			// starts over.
			return;
		}

		if ( 'wc-cancelled' === $status ) {
			if ( Settings::enabled( 'cancelled_orders' ) ) {
				Refund_Sync::cancel( $order, $state, $api );
			}
			return;
		}

		if ( ! empty( $state['void'] ) && $wanted ) {
			// Cancelled, then taken up again: a new invoice, the earlier one stays (deleted or credited) in Mzyan.
			$state = Order_State::start_over( $state );
		}

		if ( Order_State::has_invoice( $state ) && ! $state['issued'] ) {
			// A draft can have been issued, deleted or cancelled in Mzyan since: look before touching it.
			$state = self::refresh_draft( $order, $state, $api );
			if ( null === $state ) {
				return;
			}
		}

		if ( ! Order_State::has_invoice( $state ) ) {
			if ( empty( $state['pending']['body'] ) ) {
				if ( ! $wanted ) {
					// The order changed again before its turn came: nothing to invoice.
					Order_State::save( $order, self::settled( $state, '' ) );
					return;
				}
				if ( Amounts::to_minor( (float) $order->get_total() - (float) $order->get_total_refunded() ) <= 0 ) {
					$state = self::settled( $state, Order_State::SKIPPED );
					self::note_once(
						$order,
						$state,
						'nothing_to_invoice',
						(float) $order->get_total_refunded() > 0
							? __( 'Mzyan: nothing to invoice, the order is fully refunded.', 'mzyan-for-woocommerce' )
							: __( 'Mzyan: nothing to invoice, the order total is 0.', 'mzyan-for-woocommerce' )
					);
					Order_State::save( $order, $state );
					return;
				}
			}

			$state = self::create_draft( $order, $state, $connection, $api );
			if ( ! Order_State::has_invoice( $state ) ) {
				return; // Its client waits for a person's confirmation.
			}
		}

		if ( ! $state['issued'] ) {
			// An order not paid yet (cash on delivery before delivery, a bank transfer on hold) keeps a draft: issued
			// once it is paid or completed, unless a person asked for its invoice.
			$draft_mode = 'draft' === Settings::get( 'issue_mode' );
			$issuing    = ! $draft_mode && ( null !== $order->get_date_paid() || 'wc-completed' === $status || ! empty( $state['manual'] ) );
			$state      = Refund_Sync::update_draft( $order, $state, $connection, $api, $issuing );
			if ( ! Order_State::has_invoice( $state ) ) {
				return;
			}

			if ( ! $issuing ) {
				if ( ! $draft_mode && isset( self::$done['draft'] ) ) {
					self::done( 'unpaid', __( 'It will be issued once the order is paid or completed.', 'mzyan-for-woocommerce' ) );
				}
				Order_State::save( $order, self::settled( $state, Order_State::DRAFT ) );
				return;
			}

			$state = self::issue( $order, $state, $api );
			if ( ! $state['issued'] || self::stopped( $state ) ) {
				return;
			}
		}

		if ( Settings::enabled( 'credit_notes' ) ) {
			$state = Refund_Sync::credit_notes( $order, $state, $connection, $api );
			if ( self::stopped( $state ) ) {
				return;
			}
		}

		$state = self::record_payment( $order, $state, $connection, $api );
		if ( self::stopped( $state ) ) {
			return;
		}
		$state = self::send( $order, $state, $api );

		// A credit note waiting for a person's confirmation keeps the order in review.
		Order_State::save( $order, self::settled( $state, Order_State::REVIEW === $state['state'] ? Order_State::REVIEW : Order_State::ISSUED ) );
	}

	/**
	 * The state of an order brought up to date: no error left, the same error noted again should it come back.
	 *
	 * @param array<string, mixed> $state State.
	 * @param string               $name  State name.
	 * @return array<string, mixed>
	 */
	public static function settled( array $state, $name ) {
		$state['state']            = $name;
		$state['attempts']         = 0;
		$state['confirm_warnings'] = false;
		if ( Order_State::REVIEW !== $name ) {
			$state['last_error'] = array();
			foreach ( array_keys( (array) $state['noted'] ) as $subject ) {
				if ( 0 === strpos( (string) $subject, 'error_' ) || 'paused' === $subject || 'retry' === $subject ) {
					unset( $state['noted'][ $subject ] );
				}
			}
		}

		return $state;
	}

	/**
	 * Whether the order's invoice was deleted or cancelled by a person in Mzyan, so that the plugin leaves it alone.
	 * (A VOID state of the plugin's own, after the order was cancelled, keeps "void" set.)
	 *
	 * @param array<string, mixed> $state State.
	 * @return bool
	 */
	public static function stopped( array $state ) {
		return Order_State::DELETED === $state['state'] || ( Order_State::VOID === $state['state'] && empty( $state['void'] ) );
	}

	/**
	 * Leaves the order's invoice to Mzyan, where a person deleted, cancelled or took it over. A new one is only made
	 * when someone asks for it ("Create the invoice").
	 *
	 * @param \WC_Order            $order Order.
	 * @param array<string, mixed> $state State.
	 * @param string               $name  DELETED or VOID.
	 * @param string               $note  Order note.
	 * @return array<string, mixed>
	 */
	public static function leave_to_mzyan( \WC_Order $order, array $state, $name, $note ) {
		$state          = Order_State::start_over( $state );
		$state['state'] = $name;
		Order_State::save( $order, $state );
		$order->add_order_note( esc_html( $note ) );

		return $state;
	}

	/**
	 * Whether the invoice just read was cancelled in Mzyan; if so, it is left there (said in a note), and the job
	 * stops.
	 *
	 * @param \WC_Order            $order Order.
	 * @param array<string, mixed> $state State (updated).
	 * @return bool
	 */
	public static function cancelled_in_mzyan( \WC_Order $order, array &$state ) {
		if ( 'annule' !== $state['status'] ) {
			return false;
		}

		$state = self::leave_to_mzyan(
			$order,
			$state,
			Order_State::VOID,
			/* translators: %s: invoice number. */
			sprintf( __( 'Mzyan: invoice %s was cancelled in Mzyan, so the plugin leaves it there. Use "Create the invoice" on this order to make a new one.', 'mzyan-for-woocommerce' ), $state['number'] )
		);

		return true;
	}

	/**
	 * Idempotency key of a step of this order's current invoice. A new key after each refusal (refused, nothing was
	 * done: the next attempt must really run, not get that refusal again from Mzyan's memory); the same key after a
	 * temporary failure, since the request may have been done.
	 *
	 * @param string               $step    Step name.
	 * @param array<string, mixed> $state   State.
	 * @param \WC_Abstract_Order   $item    Order or refund.
	 * @param mixed                $payload What is sent, when it can change.
	 * @return string
	 */
	public static function key( $step, array $state, \WC_Abstract_Order $item, $payload = null ) {
		return Keys::for_step( $step . (int) $state['generation'] . 'r' . (int) $state['refusals'], $item, $payload );
	}

	/**
	 * Adds to the note that ends the current job.
	 *
	 * @param string $subject What it is about (a later piece on the same subject replaces it).
	 * @param string $text    A sentence.
	 * @return void
	 */
	public static function done( $subject, $text ) {
		self::$done[ $subject ] = $text;
	}

	/**
	 * What the current job did, emptied.
	 *
	 * @return array<string, string>
	 */
	private static function take_done() {
		$done       = self::$done;
		self::$done = array();

		return $done;
	}

	/**
	 * Reads a draft invoice again: issued, cancelled, deleted or set to a subscription in Mzyan meanwhile.
	 *
	 * @param \WC_Order            $order Order.
	 * @param array<string, mixed> $state State.
	 * @param Api_Client           $api   API client.
	 * @return array<string, mixed>|null Null when the job has nothing more to do.
	 * @throws Api_Error When Mzyan cannot be reached.
	 */
	private static function refresh_draft( \WC_Order $order, array $state, Api_Client $api ) {
		try {
			$invoice = self::fetch_invoice( $state['invoice_id'], $api );
		} catch ( Api_Error $error ) {
			if ( 404 !== $error->status() ) {
				throw $error;
			}

			if ( ! empty( $state['deleting'] ) ) {
				// Deleted by the plugin itself, the answer lost: finished the same way.
				Refund_Sync::delete_draft( $order, $state, $api, __( 'Draft invoice deleted: the order is fully refunded.', 'mzyan-for-woocommerce' ) );
				return null;
			}

			// Deleted in Mzyan by someone: respected, never recreated behind their back.
			if ( '' !== $state['number'] ) {
				/* translators: %s: invoice number. */
				$note = sprintf( __( 'Mzyan: the draft invoice %s was deleted in Mzyan. Use "Create the invoice" on this order to create a new one.', 'mzyan-for-woocommerce' ), $state['number'] );
			} else {
				$note = __( 'Mzyan: the draft invoice was deleted in Mzyan. Use "Create the invoice" on this order to create a new one.', 'mzyan-for-woocommerce' );
			}
			self::leave_to_mzyan( $order, $state, Order_State::DELETED, $note );
			return null;
		}

		$state = self::absorb_invoice( $state, $invoice );
		if ( self::cancelled_in_mzyan( $order, $state ) ) {
			return null;
		}

		if ( $state['issued'] ) {
			// Issued by a person in Mzyan: the refunds already reflected in its lines stay so.
			/* translators: %s: invoice number. */
			self::note_once( $order, $state, 'issued_in_mzyan', sprintf( __( 'Mzyan: invoice %s was issued in Mzyan.', 'mzyan-for-woocommerce' ), $state['number'] ) );
			Order_State::save( $order, $state );
			return $state;
		}

		if ( ! empty( $invoice['recurring_plan'] ) ) {
			// Set to "Invoice as a subscription" in Mzyan: issuing it would start a subscription, a person's choice.
			$state = self::settled( $state, Order_State::DRAFT );
			self::note_once( $order, $state, 'subscription', __( 'Mzyan: the draft invoice is set to be invoiced as a subscription in Mzyan, so the plugin does not issue it. Issue it in Mzyan.', 'mzyan-for-woocommerce' ) );
			Order_State::save( $order, $state );
			return null;
		}

		return $state;
	}

	/**
	 * Creates the client (when needed) and the draft invoice. Also lets a Sync_Error through when the order cannot be
	 * invoiced.
	 *
	 * @param \WC_Order            $order      Order.
	 * @param array<string, mixed> $state      State.
	 * @param array<string, mixed> $connection Connection details.
	 * @param Api_Client           $api        API client.
	 * @return array<string, mixed> Without an invoice when its client waits for a person's confirmation (REVIEW).
	 * @throws Api_Error When Mzyan refuses.
	 * @throws Sync_Error When the creation cannot be confirmed any more.
	 */
	private static function create_draft( \WC_Order $order, array $state, array $connection, Api_Client $api ) {
		$clients  = new Client_Resolver( $api, $connection );
		$products = new Product_Resolver( $api, $connection );

		$retried = false;
		while ( true ) {
			if ( empty( $state['pending']['body'] ) ) {
				// Built first: an order that cannot be invoiced leaves nothing behind in Mzyan, not even a client.
				$built = ( new Invoice_Builder( $order, $connection, Account::meta(), $products ) )->invoice( $state['client_id'] );
				if ( '' === $state['client_id'] ) {
					try {
						// Without a client yet, a person's confirmation is about the client found by the order's ICE.
						$state['client_id'] = $clients->resolve( $order, ! empty( $state['confirm_warnings'] ) );
					} catch ( Sync_Error $error ) {
						if ( 'ice_to_confirm' !== $error->error_code() ) {
							throw $error;
						}
						$state['state']      = Order_State::REVIEW;
						$state['last_error'] = self::error_entry( $error->error_code(), $error->getMessage(), false );
						self::note_once( $order, $state, 'review_client', 'Mzyan: ' . $error->getMessage() );
						Order_State::save( $order, $state );
						return $state;
					}
					// Used for the client only: Mzyan's warnings when issuing are for a person to see and confirm.
					$state['confirm_warnings']  = false;
					$built['body']['client_id'] = $state['client_id'];
				}

				$state['pending']    = array(
					'body'    => $built['body'],
					'key'     => self::key( 'invoice', $state, $order ),
					'refunds' => Refund_Sync::refund_ids( $order ),
					'at'      => time(),
				);
				$state['difference'] = $built['difference'];
				// Saved BEFORE sending: if the answer is lost, the same body goes again with the same key.
				Order_State::save( $order, $state );
			} elseif ( ! self::resendable( $state['pending'] ) ) {
				// Sent more than a day ago, its answer never received: Mzyan no longer remembers the key, so sending it
				// again could create a second invoice. A person checks.
				$state['pending'] = null;
				++$state['generation'];
				Order_State::save( $order, $state );
				throw new Sync_Error( 'creation_unconfirmed', __( 'Mzyan did not confirm the creation of this order\'s invoice for more than a day. Check in Mzyan whether a draft invoice was created for it: if so, delete that draft, then use "Try again now".', 'mzyan-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
			}

			try {
				$response = $api->post( '/invoices', $state['pending']['body'], $state['pending']['key'] );
			} catch ( Api_Error $error ) {
				$fields = array_keys( $error->field_errors() );

				if ( ! $retried && 422 === $error->status() && in_array( 'client_id', $fields, true ) ) {
					$retried = true;
					// The client was archived or deleted in Mzyan: find or create it again.
					$clients->forget( $order, $state['client_id'] );
					$state['client_id'] = '';
					$state['pending']   = null;
					++$state['generation'];
					continue;
				}

				if ( ! $retried && 422 === $error->status() && self::touches_products( $fields ) ) {
					$retried = true;
					// An article was archived in Mzyan: look the products up again.
					foreach ( $order->get_items() as $item ) {
						if ( $item instanceof \WC_Order_Item_Product && $item->get_product() ) {
							$products->forget( $item->get_product() );
						}
					}
					$state['pending'] = null;
					++$state['generation'];
					continue;
				}

				if ( ! $error->is_temporary() ) {
					// Refused, so nothing was created: the next attempt rebuilds the invoice from the order as it will
					// be then (the merchant may have corrected it), under a new key.
					$state['pending'] = null;
					++$state['generation'];
					Order_State::save( $order, $state );
				}

				throw $error;
			}

			$data  = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : array();
			$state = self::absorb_invoice( $state, $data );
			if ( ! Order_State::has_invoice( $state ) ) {
				throw new Api_Error( __( 'Mzyan did not return the new invoice.', 'mzyan-for-woocommerce' ), 502, 'invalid_response' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
			}
			$state['our_version'] = $state['version'];
			$state['body_hash']   = Refund_Sync::draft_hash( Refund_Sync::draft_fields( $state['pending']['body'] ) );

			foreach ( (array) $state['pending']['refunds'] as $refund_id ) {
				// Refunds made before the invoice: already deducted from its lines.
				$state['credit_notes'][ (int) $refund_id ] = array( 'status' => 'included' );
			}
			$state['pending'] = null;
			$state['state']   = Order_State::DRAFT;
			Order_State::save( $order, $state );

			self::done( 'draft', __( 'Draft invoice created.', 'mzyan-for-woocommerce' ) );
			if ( 0 !== (int) $state['difference'] ) {
				self::done(
					'rounding',
					sprintf(
						/* translators: %s: rounding difference, e.g. 0.01 MAD. */
						__( 'Rounding difference with the order: %s (Mzyan computes VAT on prices excluding tax to the centime).', 'mzyan-for-woocommerce' ),
						Amounts::format( (int) $state['difference'], (string) $state['currency'] )
					)
				);
			}

			return $state;
		}
	}

	/**
	 * Issues the draft invoice.
	 *
	 * @param \WC_Order            $order Order.
	 * @param array<string, mixed> $state State.
	 * @param Api_Client           $api   API client.
	 * @return array<string, mixed>
	 * @throws Api_Error When Mzyan refuses for a reason other than a warning to confirm.
	 */
	private static function issue( \WC_Order $order, array $state, Api_Client $api ) {
		$confirm = ! empty( $state['confirm_warnings'] );

		try {
			$response = $api->post(
				'/invoices/' . rawurlencode( $state['invoice_id'] ) . '/issue',
				$confirm ? array( 'confirm_warnings' => true ) : array(),
				self::key( 'issue' . ( $confirm ? 'c' : '' ), $state, $order )
			);
			$data     = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : array();

			if ( isset( $data['object'] ) && 'invoice' !== $data['object'] ) {
				// Set to "Invoice as a subscription" in Mzyan just before: issuing it started that subscription.
				return self::leave_to_mzyan( $order, $state, Order_State::DELETED, __( 'Mzyan: the draft invoice was set to be invoiced as a subscription in Mzyan, so issuing it started that subscription. Its invoices are made in Mzyan.', 'mzyan-for-woocommerce' ) );
			}

			$state = self::absorb_invoice( $state, $data );
		} catch ( Api_Error $error ) {
			if ( 409 === $error->status() && 'issue_warnings' === $error->error_code() ) {
				// Mzyan asks a person to confirm (a date in a declared period, for instance): never confirmed blindly.
				/* translators: %s: Mzyan's warnings. */
				$text                = sprintf( __( 'The invoice is still a draft: Mzyan asks to confirm before issuing it (Mzyan: %s). Check it, then use "Confirm and issue".', 'mzyan-for-woocommerce' ), self::words( $error ) );
				$state['state']      = Order_State::REVIEW;
				$state['last_error'] = self::error_entry( $error->error_code(), $text, false );
				self::note_once( $order, $state, 'review', 'Mzyan: ' . $text );
				Order_State::save( $order, $state );
				return $state;
			}

			if ( 'document_not_draft' !== $error->error_code() ) {
				throw $error;
			}

			// Already issued, in Mzyan or by an earlier attempt whose answer was lost.
			$state = self::refresh_invoice( $state, $api );
			if ( self::cancelled_in_mzyan( $order, $state ) ) {
				return $state;
			}
		}

		if ( $state['issued'] ) {
			$state['confirm_warnings'] = false;
			Order_State::save( $order, $state );
			unset( self::$done['draft'] );
			/* translators: %s: invoice number. */
			self::done( 'issued', sprintf( __( 'Invoice %s issued.', 'mzyan-for-woocommerce' ), $state['number'] ) );
		}

		return $state;
	}

	/**
	 * Records the payment of a paid order on its invoice.
	 *
	 * @param \WC_Order            $order      Order.
	 * @param array<string, mixed> $state      State.
	 * @param array<string, mixed> $connection Connection details.
	 * @param Api_Client           $api        API client.
	 * @return array<string, mixed>
	 * @throws Api_Error When Mzyan cannot be reached.
	 */
	private static function record_payment( \WC_Order $order, array $state, array $connection, Api_Client $api ) {
		// The date paid, not the status: cash on delivery is only paid once delivered, whatever the trigger. Only on an
		// issued invoice.
		$date_paid = $order->get_date_paid();
		if ( ! $state['issued'] || ! empty( $state['payment']['done'] ) || ! empty( $state['payment']['held'] ) || ! Settings::enabled( 'record_payments' ) || ! $date_paid ) {
			return $state;
		}

		$method = Payment_Methods::for_order( $order );
		if ( '' === $method ) {
			return $state;
		}

		if ( empty( $state['payment']['body'] ) ) {
			$particulars = Payment_Methods::particulars( $order, $method, $connection );
			if ( '' !== $particulars['reason'] ) {
				$state['payment'] = array(
					'done'   => false,
					'reason' => $particulars['reason'],
				);
				self::note_once( $order, $state, 'payment_reason', __( 'Mzyan: payment not recorded.', 'mzyan-for-woocommerce' ) . ' ' . $particulars['reason'] );
				Order_State::save( $order, $state );
				return $state;
			}

			if ( ! isset( self::$due[ $state['invoice_id'] ] ) ) {
				$state = self::refresh_invoice( $state, $api );
				if ( self::cancelled_in_mzyan( $order, $state ) ) {
					return $state;
				}
			}
			$due    = isset( self::$due[ $state['invoice_id'] ] ) ? self::$due[ $state['invoice_id'] ] : 0;
			$paid   = Amounts::to_minor( (float) $order->get_total() - (float) $order->get_total_refunded() );
			$amount = min( $due, $paid );

			if ( $amount <= 0 ) {
				$state['payment'] = array(
					'done'   => true,
					'amount' => 0,
				);
				return $state;
			}

			$paid_on = self::business_date( $date_paid->getTimestamp(), $connection );
			if ( '' !== $state['issued_on'] && $paid_on < $state['issued_on'] ) {
				// Paid before the invoice was issued: recorded on the invoice date.
				$paid_on = $state['issued_on'];
			}

			$state['payment'] = array(
				'done'   => false,
				'amount' => $amount,
				'method' => $method,
				'body'   => array_merge(
					array(
						'amount'  => Amounts::decimal( $amount ),
						'method'  => $method,
						'paid_on' => $paid_on,
						'note'    => mb_substr(
							sprintf(
								/* translators: 1: order number, 2: payment gateway title. */
								__( 'Online order #%1$s, paid by %2$s', 'mzyan-for-woocommerce' ),
								$order->get_order_number(),
								Invoice_Builder::plain_text( $order->get_payment_method_title() )
							),
							0,
							500
						),
					),
					$particulars['fields']
				),
				'key'    => self::key( 'payment', $state, $order ),
				'at'     => time(),
			);
			// Saved BEFORE sending: if the answer is lost, the same body goes again with the same key.
			Order_State::save( $order, $state );
		} elseif ( ! self::resendable( $state['payment'] ) ) {
			// Its answer lost for more than a day: Mzyan no longer remembers the key. A person checks.
			$state['payment'] = array(
				'done'   => false,
				'held'   => true,
				'reason' => __( 'Mzyan did not confirm this payment for more than a day: check on the invoice in Mzyan whether it was recorded, and record it there if not.', 'mzyan-for-woocommerce' ),
			);
			self::note_once( $order, $state, 'payment_held', __( 'Mzyan: payment not recorded.', 'mzyan-for-woocommerce' ) . ' ' . $state['payment']['reason'] );
			Order_State::save( $order, $state );
			return $state;
		}

		try {
			$api->post( '/invoices/' . rawurlencode( $state['invoice_id'] ) . '/payments', $state['payment']['body'], $state['payment']['key'] );
		} catch ( Api_Error $error ) {
			if ( $error->is_temporary() ) {
				throw $error;
			}

			// Refused (a declared period to confirm, an amount beyond the balance…): the invoice stays issued, and the
			// payment is left for the merchant, with Mzyan's reason. A later job tries again, under a new key.
			++$state['refusals'];
			$state['payment'] = array(
				'done'   => false,
				'reason' => self::reason( $error ),
			);
			self::note_once(
				$order,
				$state,
				'payment_refused',
				/* translators: %s: Mzyan's reason. */
				sprintf( __( 'Mzyan: payment not recorded: %s', 'mzyan-for-woocommerce' ), self::reason( $error ) )
			);
			Order_State::save( $order, $state );
			return $state;
		}

		$amount           = (int) $state['payment']['amount'];
		$state['payment'] = array(
			'done'   => true,
			'amount' => $amount,
			'method' => $state['payment']['method'],
		);
		unset( self::$due[ $state['invoice_id'] ] );
		Order_State::save( $order, $state );
		/* translators: %s: amount. */
		self::done( 'payment', sprintf( __( 'Payment of %s recorded.', 'mzyan-for-woocommerce' ), Amounts::format( $amount, (string) $state['currency'] ) ) );

		return $state;
	}

	/**
	 * Has Mzyan e-mail the issued invoice to the customer, when chosen (never a draft).
	 *
	 * @param \WC_Order            $order Order.
	 * @param array<string, mixed> $state State.
	 * @param Api_Client           $api   API client.
	 * @return array<string, mixed>
	 * @throws Api_Error When Mzyan cannot be reached, while retries are left.
	 */
	private static function send( \WC_Order $order, array $state, Api_Client $api ) {
		if ( ! $state['issued'] || $state['sent'] || ! Settings::enabled( 'send_email' ) ) {
			return $state;
		}

		$email = (string) $order->get_billing_email();
		$body  = is_email( $email ) ? array( 'to' => array( $email ) ) : array();

		try {
			$api->post( '/invoices/' . rawurlencode( $state['invoice_id'] ) . '/send', $body, self::key( 'send', $state, $order ) );
			$state['sent'] = true;
			/* translators: %s: e-mail address. */
			self::done( 'sent', sprintf( __( 'Invoice e-mailed to %s.', 'mzyan-for-woocommerce' ), $email ) );
		} catch ( Api_Error $error ) {
			if ( $error->is_temporary() && (int) $state['attempts'] < count( self::RETRY_DELAYS ) ) {
				// Mail server or Mzyan busy: tried again later, like any temporary failure.
				throw $error;
			}

			// Not sending is not a reason to undo the rest: noted once, the invoice is there.
			$state['sent'] = true;
			/* translators: %s: Mzyan's reason. */
			self::note_once( $order, $state, 'send_failed', sprintf( __( 'Mzyan: the invoice could not be e-mailed (Mzyan: %s). Send it from Mzyan if needed.', 'mzyan-for-woocommerce' ), self::words( $error ) ) );
		}

		return $state;
	}

	/**
	 * Runs the job of an order under a lock, and turns failures into a saved state, a note and, when temporary, a
	 * retry.
	 *
	 * @param int      $order_id Order id.
	 * @param callable $work     Work on the order.
	 * @return void
	 */
	private static function with_lock( $order_id, callable $work ) {
		$lock = Lock::acquire( 'order-' . $order_id );
		if ( null === $lock ) {
			// Another job is working on this order: come back shortly.
			self::schedule( $order_id, 30 );
			return;
		}

		self::$done = array();
		self::$due  = array();
		$failure    = null;

		try {
			// Read under the lock, from the database: the job that held it may have just saved its steps.
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof \WC_Order ) {
				return;
			}
			$order->read_meta_data( true );

			try {
				$work( $order );
			} catch ( Sync_Error $error ) {
				$failure = array( $error->error_code(), $error->getMessage(), false, 0 );
			} catch ( Api_Error $error ) {
				if ( $error->is_authentication_problem() ) {
					// The key itself is refused: every order would fail the same way. On hold, said once, and tried
					// again later (or as soon as the merchant has settled it).
					Account::flag_auth_problem( $error );
					$failure = array( 'paused', self::reason( $error ), true, HOUR_IN_SECONDS );
				} else {
					$failure = array( '' !== $error->error_code() ? $error->error_code() : 'http_' . $error->status(), self::reason( $error ), $error->is_temporary(), $error->retry_after() );
				}
			} catch ( \Throwable $error ) {
				Logger::error( sprintf( 'Order %d: unexpected error: %s in %s:%d', (int) $order_id, $error->getMessage(), $error->getFile(), $error->getLine() ) );
				$failure = array( 'unexpected', __( 'Unexpected error, see WooCommerce > Status > Logs (mzyan-for-woocommerce).', 'mzyan-for-woocommerce' ), false, 0 );
			}

			$done = self::take_done();
			if ( $done ) {
				$order->add_order_note( esc_html( 'Mzyan: ' . implode( ' ', $done ) ) );
			}

			if ( null !== $failure ) {
				self::fail( $order_id, $failure[0], $failure[1], $failure[2], $failure[3] );
			}
		} finally {
			Lock::release( $lock );
		}
	}

	/**
	 * Saves a failure; retries it later when it is temporary.
	 *
	 * @param int    $order_id    Order id.
	 * @param string $code        Error code.
	 * @param string $message     Message.
	 * @param bool   $temporary   Whether retrying can succeed.
	 * @param int    $retry_after Seconds Mzyan asked to wait.
	 * @return void
	 */
	private static function fail( $order_id, $code, $message, $temporary, $retry_after = 0 ) {
		// Read again: the work may have saved steps before failing.
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$state = Order_State::get( $order );

		if ( 'api_paused' === $code ) {
			// Mzyan was unreachable a moment ago and calls wait a little: not an attempt of this order, said by the
			// first failure already.
			$state['state']      = Order_State::RETRY;
			$state['last_error'] = self::error_entry( $code, $message, true );
			Order_State::save( $order, $state );
			self::schedule( $order_id, max( (int) $retry_after, 1 ) );
			return;
		}

		if ( 'paused' === $code ) {
			$state['state']      = Order_State::QUEUED;
			$state['last_error'] = self::error_entry( $code, $message, true );
			self::note_once( $order, $state, 'paused', __( 'Mzyan: on hold until the connection to Mzyan works again (see WooCommerce > Settings > Integration > Mzyan). The order is sent then, on its own.', 'mzyan-for-woocommerce' ) );
			Order_State::save( $order, $state );
			Logger::warning( sprintf( 'Order %d: on hold, the API key is refused [%s]', $order_id, $code ) );
			self::schedule( $order_id, (int) $retry_after );
			return;
		}

		$attempts = (int) $state['attempts'] + 1;
		$retry    = $temporary && $attempts <= count( self::RETRY_DELAYS );

		$state['attempts']   = $attempts;
		$state['last_error'] = self::error_entry( $code, $message, $retry );
		$state['state']      = $retry ? Order_State::RETRY : Order_State::ERROR;
		if ( ! $temporary ) {
			// Refused: the next attempt is a new request, not this refusal again from Mzyan's memory.
			++$state['refusals'];
		}

		// The code only: the message can name a Mzyan client (a person, for a sole trader). It stays in the order's
		// private note.
		Logger::warning( sprintf( 'Order %d: not brought up to date in Mzyan [%s], %s', $order_id, $code, $retry ? 'tried again later' : 'waits for the merchant' ) );

		if ( $retry ) {
			self::schedule( $order_id, min( max( (int) $retry_after, self::RETRY_DELAYS[ $attempts - 1 ] ), DAY_IN_SECONDS ) );
			/* translators: %s: reason. */
			self::note_once( $order, $state, 'retry', sprintf( __( 'Mzyan: temporary failure, the plugin will try again automatically. %s', 'mzyan-for-woocommerce' ), $message ) );
		} else {
			/* translators: %s: reason. */
			self::note_once( $order, $state, 'error_' . $code, sprintf( __( 'Mzyan: the order could not be brought up to date in Mzyan. %s', 'mzyan-for-woocommerce' ), $message ) );
		}

		Order_State::save( $order, $state );
	}

	/**
	 * What to tell the merchant about a refusal of Mzyan: what to do, when the plugin knows, then Mzyan's own words.
	 *
	 * @param Api_Error $error Error.
	 * @return string
	 */
	public static function reason( Api_Error $error ) {
		switch ( $error->error_code() ) {
			case 'exemption_reason_missing':
				$hint = __( 'A line is at 0 % VAT and Mzyan needs the reason printed on the invoice: choose it in WooCommerce > Settings > Integration > Mzyan ("Reason for 0 % VAT"), then use "Try again now".', 'mzyan-for-woocommerce' );
				break;
			case 'out_of_sequence':
				$hint = __( 'Mzyan numbers invoices in date order and a later invoice already exists: set the draft invoice\'s date to today in Mzyan, then use "Try again now".', 'mzyan-for-woocommerce' );
				break;
			case 'insufficient_stock':
				$hint = __( 'Mzyan does not have enough stock of an article of this invoice: correct the stock in Mzyan, then use "Try again now".', 'mzyan-for-woocommerce' );
				break;
			case 'plan_limit_reached':
				$hint = __( 'The documents included in your Mzyan plan are used up: change the plan in Mzyan, then use "Try again now".', 'mzyan-for-woocommerce' );
				break;
			case 'organisation_identity_incomplete':
				$hint = __( 'Your business details in Mzyan are incomplete for an invoice: complete them in Mzyan, then use "Try again now".', 'mzyan-for-woocommerce' );
				break;
			case 'client_identity_incomplete':
				$hint = __( 'The customer\'s details in Mzyan are incomplete for an invoice: complete the client in Mzyan, then use "Try again now".', 'mzyan-for-woocommerce' );
				break;
			case 'idempotency_key_reused':
				$hint = __( 'Mzyan received two different requests under the same reference. First check in Mzyan whether this order already has an invoice: if one is issued, the order is invoiced, do not try again; a draft one, delete it. Then use "Try again now": the plugin sends a new request.', 'mzyan-for-woocommerce' );
				break;
			case 'declared_period_confirmation_required':
				$hint = __( 'The date falls in a VAT period already declared in Mzyan: record it there, where a person can confirm it.', 'mzyan-for-woocommerce' );
				break;
			case 'scope_missing':
				$hint = sprintf(
					/* translators: %s: what the key may not do, e.g. "issue and send invoices, record payments". */
					__( 'The Mzyan API key does not allow this (%s): give it this permission in Mzyan, then use "Try again now".', 'mzyan-for-woocommerce' ),
					Account::permission_label( (string) $error->extra( 'required_scope' ) )
				);
				break;
			case 'forbidden':
				$hint = __( 'The Mzyan API key does not allow this: check its permissions in WooCommerce > Settings > Integration > Mzyan.', 'mzyan-for-woocommerce' );
				break;
			default:
				$hint = '';
				if ( ! in_array( $error->error_code(), self::OWN_ERRORS, true ) ) {
					// Mzyan's own words (in French): introduced in the plugin's language, like the codes above.
					$hint = $error->is_temporary()
						? __( 'Mzyan could not handle the request for now.', 'mzyan-for-woocommerce' )
						: __( 'Mzyan refused the request: correct what it says, then use "Try again now".', 'mzyan-for-woocommerce' );
				}
		}

		$text = self::words( $error );
		if ( '' !== $hint ) {
			/* translators: 1: what to do, 2: Mzyan's own message. */
			$text = sprintf( __( '%1$s (Mzyan: %2$s)', 'mzyan-for-woocommerce' ), $hint, $text );
		}

		return mb_substr( $text, 0, 500 );
	}

	/**
	 * Mzyan's own words about an error, 500 characters at most. Kept as they are ("quantity < 1" included): every place
	 * that shows them escapes them.
	 *
	 * @param Api_Error $error Error.
	 * @return string
	 */
	public static function words( Api_Error $error ) {
		return mb_substr( trim( $error->full_message() ), 0, 500 );
	}

	/**
	 * Whether a write whose answer was lost may still be sent again (Mzyan still remembers its key).
	 *
	 * @param array<string, mixed> $pending What was sent, with when ("at").
	 * @return bool
	 */
	public static function resendable( array $pending ) {
		return empty( $pending['at'] ) || (int) $pending['at'] + self::RESEND_LIMIT > time();
	}

	/**
	 * State for the current business; refuses to mix two businesses when the key was changed.
	 *
	 * @param \WC_Order            $order      Order.
	 * @param array<string, mixed> $connection Connection details.
	 * @return array<string, mixed>
	 * @throws Sync_Error When the invoice belongs to another Mzyan business.
	 */
	public static function state_for( \WC_Order $order, array $connection ) {
		$state = Order_State::get( $order );

		if ( '' === $state['org'] ) {
			$state['org']      = (string) $connection['id'];
			$state['currency'] = strtoupper( (string) $order->get_currency() );
		} elseif ( $state['org'] !== (string) $connection['id'] ) {
			throw new Sync_Error( 'other_business', __( 'This order was invoiced in another Mzyan business than the one connected now. Reconnect that business\'s key to manage it.', 'mzyan-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
		}

		return $state;
	}

	/**
	 * Copies what matters of an invoice returned by the API into the state.
	 *
	 * @param array<string, mixed> $state   State.
	 * @param array<string, mixed> $invoice Invoice.
	 * @return array<string, mixed>
	 */
	public static function absorb_invoice( array $state, array $invoice ) {
		if ( empty( $invoice['id'] ) ) {
			return $state;
		}

		// Each value kept to its expected length: what the order keeps (and shows) does not grow with the answer.
		$state['invoice_id'] = (string) $invoice['id'];
		$state['number']     = isset( $invoice['number'] ) ? mb_substr( (string) $invoice['number'], 0, 64 ) : (string) $state['number'];
		$state['status']     = isset( $invoice['status'] ) ? substr( sanitize_key( (string) $invoice['status'] ), 0, 32 ) : (string) $state['status'];
		$state['issued']     = isset( $invoice['is_draft'] ) ? ! $invoice['is_draft'] : (bool) $state['issued'];
		$state['issued_on']  = isset( $invoice['issued_on'] ) && is_string( $invoice['issued_on'] ) ? substr( $invoice['issued_on'], 0, 10 ) : (string) $state['issued_on'];
		$state['due_on']     = isset( $invoice['due_on'] ) && is_string( $invoice['due_on'] ) ? substr( $invoice['due_on'], 0, 10 ) : '';
		$state['currency']   = isset( $invoice['currency'] ) ? substr( strtoupper( (string) $invoice['currency'] ), 0, 3 ) : (string) $state['currency'];
		$state['version']    = isset( $invoice['version'] ) ? substr( (string) $invoice['version'], 0, 64 ) : (string) $state['version'];
		if ( isset( $invoice['amount_due_minor'] ) ) {
			self::$due[ $state['invoice_id'] ] = (int) $invoice['amount_due_minor'];
		}

		return $state;
	}

	/**
	 * The invoice's balance is no longer the one read (a credit note was issued on it).
	 *
	 * @param string $invoice_id Invoice id.
	 * @return void
	 */
	public static function forget_due( $invoice_id ) {
		unset( self::$due[ (string) $invoice_id ] );
	}

	/**
	 * Reads the invoice again.
	 *
	 * @param array<string, mixed> $state State.
	 * @param Api_Client           $api   API client.
	 * @return array<string, mixed>
	 * @throws Api_Error When Mzyan refuses.
	 */
	public static function refresh_invoice( array $state, Api_Client $api ) {
		return self::absorb_invoice( $state, self::fetch_invoice( $state['invoice_id'], $api ) );
	}

	/**
	 * GET /invoices/{id}.
	 *
	 * @param string     $invoice_id Invoice id.
	 * @param Api_Client $api        API client.
	 * @return array<string, mixed>
	 * @throws Api_Error When Mzyan refuses, or answers without the invoice.
	 */
	public static function fetch_invoice( $invoice_id, Api_Client $api ) {
		$response = $api->get( '/invoices/' . rawurlencode( (string) $invoice_id ) );

		if ( ! isset( $response['data'] ) || ! is_array( $response['data'] ) || empty( $response['data']['id'] ) || ! isset( $response['data']['total_ttc_minor'] ) ) {
			// Never read as an invoice of 0: its balance would look settled.
			throw new Api_Error( __( 'Mzyan did not return the invoice.', 'mzyan-for-woocommerce' ), 502, 'invalid_response' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
		}

		return $response['data'];
	}

	/**
	 * Adds an order note only once per subject, so that retries do not flood the order. The caller saves the state.
	 *
	 * @param \WC_Order            $order   Order.
	 * @param array<string, mixed> $state   State (updated).
	 * @param string               $subject Subject key.
	 * @param string               $note    Note.
	 * @return void
	 */
	public static function note_once( \WC_Order $order, array &$state, $subject, $note ) {
		if ( ! empty( $state['noted'][ $subject ] ) ) {
			return;
		}

		$state['noted'][ $subject ] = time();
		// Plain text, escaped: a name with < or & (a product, a client) is kept as it is, not cut by the HTML filter.
		$order->add_order_note( esc_html( $note ) );
	}

	/**
	 * An error entry for the state.
	 *
	 * @param string $code      Code.
	 * @param string $message   Message.
	 * @param bool   $temporary Whether it will be retried.
	 * @return array<string, mixed>
	 */
	public static function error_entry( $code, $message, $temporary ) {
		return array(
			'code'      => (string) $code,
			'message'   => mb_substr( (string) $message, 0, 500 ), // Escaped where it is shown.
			'temporary' => (bool) $temporary,
			'at'        => time(),
		);
	}

	/**
	 * A date (Y-m-d) in the business's time zone.
	 *
	 * @param int                  $timestamp  Unix time.
	 * @param array<string, mixed> $connection Connection details.
	 * @return string
	 */
	public static function business_date( $timestamp, array $connection ) {
		try {
			$zone = new \DateTimeZone( ! empty( $connection['timezone'] ) ? (string) $connection['timezone'] : 'Africa/Casablanca' );
		} catch ( \Exception $e ) {
			$zone = wp_timezone();
		}

		return ( new \DateTimeImmutable( '@' . (int) $timestamp ) )->setTimezone( $zone )->format( 'Y-m-d' );
	}

	/**
	 * Queues the job of an order now, unless one is already due.
	 *
	 * @param array<string, int> $args Arguments (order_id).
	 * @return void
	 */
	private static function enqueue( array $args ) {
		$waiting = self::waiting( $args );
		if ( self::due( $waiting ) ) {
			return; // A job is due now: it will see this change too.
		}

		if ( $waiting ) {
			// Only a retry planned for later: the job is needed now.
			as_unschedule_all_actions( self::HOOK, $args, self::GROUP );
		}

		// Not "unique": the job may be running right now (it may have passed the step this change concerns); this one
		// follows it, and the lock keeps them apart.
		as_enqueue_async_action( self::HOOK, $args, self::GROUP );
	}

	/**
	 * Whether one of these waiting jobs is due now (not a retry planned for later).
	 *
	 * @param array<int, \ActionScheduler_Action> $waiting From waiting().
	 * @return bool
	 */
	private static function due( array $waiting ) {
		foreach ( $waiting as $action ) {
			$schedule = $action->get_schedule();
			$date     = method_exists( $schedule, 'get_date' ) ? $schedule->get_date() : null;
			if ( null === $date || $date->getTimestamp() <= time() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The order's jobs waiting to run (not the one running).
	 *
	 * @param array<string, int> $args Job arguments.
	 * @return array<int, \ActionScheduler_Action>
	 */
	private static function waiting( array $args ) {
		return as_get_scheduled_actions(
			array(
				'hook'     => self::HOOK,
				'args'     => $args,
				'group'    => self::GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 10,
			)
		);
	}

	/**
	 * Schedules the job of an order later, unless one is already waiting.
	 *
	 * @param int $order_id Order id.
	 * @param int $delay    Seconds.
	 * @return void
	 */
	private static function schedule( $order_id, $delay ) {
		$args = array( 'order_id' => (int) $order_id );

		// Called from the running job itself (a retry, a busy lock): only a job WAITING to run makes this one useless.
		if ( self::waiting( $args ) ) {
			return;
		}

		as_schedule_single_action( time() + max( 1, (int) $delay ), self::HOOK, $args, self::GROUP );
	}

	/**
	 * Whether field errors are about the articles of the lines.
	 *
	 * @param array<int, string> $fields Field names.
	 * @return bool
	 */
	private static function touches_products( array $fields ) {
		foreach ( $fields as $field ) {
			if ( 1 === preg_match( '/^lines\.\d+\.(product_id|tva_rate)$/', $field ) ) {
				return true;
			}
		}

		return false;
	}
}
