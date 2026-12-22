<?php
/**
 * Administration: order screen, orders list, actions.
 *
 * @package MzyanForWooCommerce
 */

namespace Mzyan\WooCommerce;

use Automattic\WooCommerce\Utilities\OrderUtil;

defined( 'ABSPATH' ) || exit;

/**
 * What the merchant sees and does in WooCommerce's administration. Every action checks a nonce and a capability.
 */
final class Admin {

	const CAPABILITY = 'edit_shop_orders';

	/**
	 * Issuing despite Mzyan's tax warnings is a decision for whoever runs the shop.
	 */
	const CONFIRM_CAPABILITY = 'manage_woocommerce';

	/**
	 * Background job of a large bulk action (a batch of order ids).
	 */
	const BULK_HOOK = 'mzyan_wc_bulk_invoice';

	/**
	 * Orders handled within the request; beyond, the bulk action is left to background jobs of this size.
	 */
	const BULK_BATCH = 50;

	/**
	 * Order statuses never invoiced from a button: not paid, failed, abandoned, cancelled or refunded.
	 */
	const NOT_INVOICEABLE = array( 'pending', 'failed', 'checkout-draft', 'cancelled', 'refunded', 'trash', 'auto-draft' );

	/**
	 * A job still waiting after this long has probably been lost.
	 */
	const STUCK_AFTER = 15 * MINUTE_IN_SECONDS;

	/**
	 * Cached number of orders in error.
	 */
	const TRANSIENT_ERRORS = 'mzyan_wc_error_count';

	/**
	 * Query variable of the orders list filter.
	 */
	const FILTER_VAR = 'mzyan_wc_state';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'plugin_action_links_' . plugin_basename( MZYAN_WC_FILE ), array( __CLASS__, 'action_links' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'styles' ) );
		add_action( 'admin_post_mzyan_wc_order', array( __CLASS__, 'order_action' ) );
		add_action( 'admin_post_mzyan_wc_pdf', array( __CLASS__, 'download' ) );
		add_action( 'admin_post_mzyan_wc_disconnect', array( __CLASS__, 'disconnect' ) );
		add_action( 'admin_post_mzyan_wc_confirm_site', array( __CLASS__, 'confirm_site' ) );
		add_action( 'admin_post_mzyan_wc_check_key', array( __CLASS__, 'check_key' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );

		// Orders list, with HPOS and with the classic storage.
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( __CLASS__, 'add_column' ) );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( __CLASS__, 'render_column' ), 10, 2 );
		add_filter( 'manage_edit-shop_order_columns', array( __CLASS__, 'add_column' ) );
		add_action( 'manage_shop_order_posts_custom_column', array( __CLASS__, 'render_column' ), 10, 2 );

		add_filter( 'bulk_actions-woocommerce_page_wc-orders', array( __CLASS__, 'add_bulk_action' ) );
		add_filter( 'handle_bulk_actions-woocommerce_page_wc-orders', array( __CLASS__, 'handle_bulk_action' ), 10, 3 );
		add_filter( 'bulk_actions-edit-shop_order', array( __CLASS__, 'add_bulk_action' ) );
		add_filter( 'handle_bulk_actions-edit-shop_order', array( __CLASS__, 'handle_bulk_action' ), 10, 3 );

		add_action( 'woocommerce_order_list_table_restrict_manage_orders', array( __CLASS__, 'render_filter' ), 10, 2 );
		add_action( 'restrict_manage_posts', array( __CLASS__, 'render_filter' ), 10, 2 );
		add_filter( 'woocommerce_order_list_table_prepare_items_query_args', array( __CLASS__, 'filter_orders_query' ) );
		add_filter( 'request', array( __CLASS__, 'filter_posts_query' ) );
	}

	/**
	 * "Settings" link on the Plugins screen.
	 *
	 * @param array<int|string, string> $links Links.
	 * @return array<int|string, string>
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::settings_url() ) . '">' . esc_html__( 'Settings', 'mzyan-for-woocommerce' ) . '</a>' );

		return $links;
	}

	/**
	 * Address of the settings screen.
	 *
	 * @return string
	 */
	public static function settings_url() {
		return admin_url( 'admin.php?page=wc-settings&tab=integration&section=mzyan' );
	}

	/**
	 * Stylesheet, on the screens that need it only.
	 *
	 * @return void
	 */
	public static function styles() {
		$screen = get_current_screen();
		if ( ! $screen ) {
			return;
		}

		$screens = array( 'woocommerce_page_wc-settings', 'woocommerce_page_wc-orders', 'shop_order', 'edit-shop_order' );
		if ( in_array( $screen->id, $screens, true ) ) {
			wp_enqueue_style( 'mzyan-for-woocommerce-admin', MZYAN_WC_URL . 'assets/css/admin.css', array(), MZYAN_WC_VERSION );
		}
	}

	/**
	 * The "Mzyan" box of the order screen.
	 *
	 * @return void
	 */
	public static function add_meta_box() {
		$screen = class_exists( OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled() ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';

		add_meta_box( 'mzyan-for-woocommerce', __( 'Mzyan', 'mzyan-for-woocommerce' ), array( __CLASS__, 'render_meta_box' ), $screen, 'side', 'high' );
	}

	/**
	 * Content of the box.
	 *
	 * @param \WP_Post|\WC_Order $post_or_order Order (HPOS) or its post (classic storage).
	 * @return void
	 */
	public static function render_meta_box( $post_or_order ) {
		$order = $post_or_order instanceof \WP_Post ? wc_get_order( $post_or_order->ID ) : $post_or_order;
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		if ( ! Account::is_connected() ) {
			printf(
				'<p>%1$s <a href="%2$s">%3$s</a></p>',
				esc_html__( 'Mzyan is not connected.', 'mzyan-for-woocommerce' ),
				esc_url( self::settings_url() ),
				esc_html__( 'Connect it', 'mzyan-for-woocommerce' )
			);
			return;
		}

		$state = Order_State::get( $order );
		echo '<div class="mzyan-wc-box">';
		echo '<p class="mzyan-wc-state">' . esc_html( self::state_text( $state ) ) . '</p>';

		if ( '' !== $state['invoice_id'] ) {
			printf(
				'<p><a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s<span class="screen-reader-text"> %3$s</span></a></p>',
				esc_url( Documents::app_url( $state['invoice_id'] ) ),
				esc_html__( 'Open in Mzyan', 'mzyan-for-woocommerce' ),
				/* translators: Accessibility text for a link that opens in a new browser tab. */
				esc_html__( '(opens in a new tab)', 'mzyan-for-woocommerce' )
			);
		}

		$documents = Documents::issued( $order );
		if ( $documents ) {
			echo '<ul class="mzyan-wc-documents">';
			foreach ( $documents as $handle => $document ) {
				printf(
					'<li><a href="%1$s">%2$s</a></li>',
					esc_url( self::action_url( 'mzyan_wc_pdf', $order, array( 'document' => $handle ) ) ),
					/* translators: %s: document label, e.g. "Invoice FA-2026-0012". */
					esc_html( sprintf( __( '%s (PDF)', 'mzyan-for-woocommerce' ), $document['label'] ) )
				);
			}
			echo '</ul>';
		}

		if ( ! empty( $state['payment']['reason'] ) && empty( $state['payment']['done'] ) ) {
			echo '<p class="mzyan-wc-note">' . esc_html( $state['payment']['reason'] ) . '</p>';
		}

		if ( ! empty( $state['last_error']['message'] ) && in_array( $state['state'], array( Order_State::ERROR, Order_State::RETRY, Order_State::REVIEW ), true ) ) {
			echo '<p class="mzyan-wc-error">' . esc_html( $state['last_error']['message'] ) . '</p>';
		}

		if ( Order_State::REVIEW === $state['state'] && ! current_user_can( self::CONFIRM_CAPABILITY ) ) {
			echo '<p class="mzyan-wc-note">' . esc_html__( 'A shop manager must confirm this invoice.', 'mzyan-for-woocommerce' ) . '</p>';
		}

		if ( '' === $state['invoice_id'] && '' === $state['state'] && ! self::may_invoice( $order ) ) {
			echo '<p class="mzyan-wc-note">' . esc_html__( 'Orders awaiting payment, failed, cancelled or refunded are not invoiced.', 'mzyan-for-woocommerce' ) . '</p>';
		}

		foreach ( self::buttons( $order, $state ) as $do => $label ) {
			printf(
				'<p><a class="button%1$s" href="%2$s">%3$s</a></p>',
				'confirm' === $do ? ' button-primary' : '',
				esc_url( self::action_url( 'mzyan_wc_order', $order, array( 'do' => $do ) ) ),
				esc_html( $label )
			);
		}

		echo '</div>';
	}

	/**
	 * Buttons offered for the order's situation.
	 *
	 * @param \WC_Order            $order Order.
	 * @param array<string, mixed> $state State.
	 * @return array<string, string> action => label
	 */
	private static function buttons( \WC_Order $order, array $state ) {
		$retry = array( 'retry' => __( 'Try again now', 'mzyan-for-woocommerce' ) );

		if ( in_array( $state['state'], array( Order_State::ERROR, Order_State::RETRY ), true ) || self::is_stuck( $state ) ) {
			return $retry;
		}

		if ( Order_State::REVIEW === $state['state'] ) {
			if ( ! current_user_can( self::CONFIRM_CAPABILITY ) ) {
				return array();
			}

			// Without an invoice yet, what is confirmed is the client found by the order's ICE: the invoice then follows the
			// settings (a draft until the order is paid, when invoices are issued automatically).
			return array(
				'confirm' => '' === $state['invoice_id']
					? __( 'Confirm the client', 'mzyan-for-woocommerce' )
					: __( 'Confirm and issue', 'mzyan-for-woocommerce' ),
			);
		}

		if ( in_array( $state['state'], array( Order_State::QUEUED, Order_State::DRAFT, Order_State::ISSUED ), true ) ) {
			return array();
		}

		return '' === $state['invoice_id'] && self::may_invoice( $order ) ? array( 'create' => __( 'Create the invoice', 'mzyan-for-woocommerce' ) ) : array();
	}

	/**
	 * Whether a person may ask for this order's invoice: never for an order that is not paid, failed, abandoned,
	 * cancelled or refunded, whose invoice would be issued for nothing (an issued invoice cannot be deleted).
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	private static function may_invoice( \WC_Order $order ) {
		return ! in_array( $order->get_status(), self::NOT_INVOICEABLE, true );
	}

	/**
	 * Whether the order has been waiting for its job for too long (the job was lost: deleted, or failed fatally).
	 *
	 * @param array<string, mixed> $state State.
	 * @return bool
	 */
	private static function is_stuck( array $state ) {
		return Order_State::QUEUED === $state['state'] && time() - (int) $state['updated_at'] > self::STUCK_AFTER;
	}

	/**
	 * The order's situation in words.
	 *
	 * @param array<string, mixed> $state State.
	 * @param string               $where 'box' (order screen, where the reason follows) or 'list' (orders list).
	 * @return string
	 */
	public static function state_text( array $state, $where = 'box' ) {
		switch ( $state['state'] ) {
			case Order_State::QUEUED:
				return self::is_stuck( $state )
					? __( 'Waiting to be sent to Mzyan for more than 15 minutes.', 'mzyan-for-woocommerce' )
					: __( 'Being sent to Mzyan…', 'mzyan-for-woocommerce' );
			case Order_State::RETRY:
				return __( 'Mzyan could not be reached; the plugin will try again automatically.', 'mzyan-for-woocommerce' );
			case Order_State::ERROR:
				return 'list' === $where
					? __( 'Not invoiced: open the order to see why.', 'mzyan-for-woocommerce' )
					: __( 'Not invoiced: see the reason below.', 'mzyan-for-woocommerce' );
			case Order_State::REVIEW:
				return '' === $state['invoice_id']
					? __( 'On hold: a person must confirm the Mzyan client before the invoice is made.', 'mzyan-for-woocommerce' )
					: __( 'Draft invoice: Mzyan asks a person to confirm before issuing it.', 'mzyan-for-woocommerce' );
			case Order_State::DRAFT:
				return 'draft' !== Settings::get( 'issue_mode' ) && empty( $state['noted']['subscription'] )
					? __( 'Draft invoice in Mzyan, issued once the order is paid or completed.', 'mzyan-for-woocommerce' )
					: __( 'Draft invoice in Mzyan, to check and issue there.', 'mzyan-for-woocommerce' );
			case Order_State::ISSUED:
				$status = self::invoice_status( (string) $state['status'] );
				if ( '' === $status ) {
					return sprintf(
						/* translators: %s: invoice number. */
						__( 'Invoice %s issued.', 'mzyan-for-woocommerce' ),
						$state['number']
					);
				}
				return sprintf(
					/* translators: 1: invoice number, 2: invoice status, e.g. "paid". */
					__( 'Invoice %1$s: %2$s.', 'mzyan-for-woocommerce' ),
					$state['number'],
					$status
				);
			case Order_State::VOID:
				return __( 'Cancelled in Mzyan (draft deleted or invoice credited).', 'mzyan-for-woocommerce' );
			case Order_State::DELETED:
				return __( 'The draft invoice was deleted in Mzyan.', 'mzyan-for-woocommerce' );
			case Order_State::SKIPPED:
				return __( 'Nothing to invoice: the order total is 0, or it is fully refunded.', 'mzyan-for-woocommerce' );
			default:
				return __( 'No Mzyan invoice yet.', 'mzyan-for-woocommerce' );
		}
	}

	/**
	 * The plugin's own words for an invoice status code of the API (never the API's label, which is in the language of
	 * the Mzyan business). Empty for a code the plugin does not know.
	 *
	 * @param string $code Status code (brouillon, emis, envoye, partiellement_paye, paye, annule).
	 * @return string
	 */
	private static function invoice_status( $code ) {
		switch ( $code ) {
			case 'brouillon':
				return _x( 'draft', 'invoice status', 'mzyan-for-woocommerce' );
			case 'emis':
				return _x( 'issued', 'invoice status', 'mzyan-for-woocommerce' );
			case 'envoye':
				return _x( 'sent', 'invoice status', 'mzyan-for-woocommerce' );
			case 'partiellement_paye':
				return _x( 'partially paid', 'invoice status', 'mzyan-for-woocommerce' );
			case 'paye':
				return _x( 'paid', 'invoice status', 'mzyan-for-woocommerce' );
			case 'annule':
				return _x( 'cancelled', 'invoice status', 'mzyan-for-woocommerce' );
			default:
				return '';
		}
	}

	/**
	 * Address of an action on an order, with its nonce: for one order, and for the action asked for ("do"), so that
	 * the nonce of one button cannot be used for another.
	 *
	 * @param string                $action admin-post action.
	 * @param \WC_Order             $order  Order.
	 * @param array<string, string> $args   More arguments.
	 * @return string
	 */
	private static function action_url( $action, \WC_Order $order, array $args = array() ) {
		$url = add_query_arg(
			array_merge(
				array(
					'action'   => $action,
					'order_id' => $order->get_id(),
				),
				$args
			),
			admin_url( 'admin-post.php' )
		);

		return wp_nonce_url( $url, $action . ( isset( $args['do'] ) ? '_' . $args['do'] : '' ) . '_' . $order->get_id() );
	}

	/**
	 * The order of an action, once its nonce and the person's rights on this order are checked.
	 *
	 * @param string $action Nonce action, without the order id.
	 * @return \WC_Order
	 */
	private static function checked_order( $action ) {
		$order_id = isset( $_GET['order_id'] ) ? absint( wp_unslash( $_GET['order_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified on the next line, with this id in the nonce action.
		check_admin_referer( $action . '_' . $order_id );

		if ( ! current_user_can( self::CAPABILITY ) ) {
			self::forbidden();
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			wp_die( esc_html__( 'This order does not exist.', 'mzyan-for-woocommerce' ), '', array( 'response' => 404 ) );
		}

		if ( ! self::may_edit( $order ) ) {
			self::forbidden();
		}

		return $order;
	}

	/**
	 * Whether the person may edit this very order, as WooCommerce checks it for its order screen: with the classic
	 * storage, a role allowed to edit its own orders only is not allowed to edit others'. With HPOS, WooCommerce gives
	 * the same answer for its orders.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	public static function may_edit( \WC_Order $order ) {
		if ( current_user_can( 'manage_woocommerce' ) ) {
			return true;
		}

		$type = get_post_type_object( $order->get_type() );

		return $type && current_user_can( $type->cap->edit_post, $order->get_id() );
	}

	/**
	 * Stops with "not allowed".
	 *
	 * @return void
	 */
	private static function forbidden() {
		wp_die( esc_html__( 'You are not allowed to do this.', 'mzyan-for-woocommerce' ), '', array( 'response' => 403 ) );
	}

	/**
	 * Create, retry or confirm, from the order screen.
	 *
	 * @return void
	 */
	public static function order_action() {
		$do = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checked against the list below, then verified in checked_order(), its nonce action naming it.
		if ( ! in_array( $do, array( 'create', 'retry', 'confirm' ), true ) ) {
			self::forbidden();
		}

		$order = self::checked_order( 'mzyan_wc_order_' . $do );
		$state = Order_State::get( $order );

		if ( 'confirm' === $do && ! current_user_can( self::CONFIRM_CAPABILITY ) ) {
			self::forbidden();
		}

		if ( 'create' === $do && '' === $state['invoice_id'] && self::may_invoice( $order ) ) {
			// A new invoice after one deleted or cancelled in Mzyan: decided under the order's lock (Order_Sync), on the
			// state as the jobs left it.
			Order_Sync::queue( $order->get_id(), false, true, true );
		} elseif ( 'retry' === $do ) {
			Order_Sync::queue( $order->get_id() );
		} elseif ( 'confirm' === $do && Order_State::REVIEW === $state['state'] ) {
			Order_Sync::queue( $order->get_id(), true );
		}

		delete_transient( self::TRANSIENT_ERRORS );

		wp_safe_redirect( $order->get_edit_order_url() );
		exit;
	}

	/**
	 * PDF of an invoice or a credit note, from the order screen.
	 *
	 * @return void
	 */
	public static function download() {
		$order  = self::checked_order( 'mzyan_wc_pdf' );
		$handle = isset( $_GET['document'] ) ? sanitize_key( wp_unslash( $_GET['document'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified in checked_order().

		Documents::stream( $order, $handle );
	}

	/**
	 * Forgets the API key and what was learnt about the business.
	 *
	 * @return void
	 */
	public static function disconnect() {
		check_admin_referer( 'mzyan_wc_disconnect' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			self::forbidden();
		}

		if ( ! Settings::key_from_constant() ) {
			Settings::save_api_key( '' );
			Stock_Sync::schedule();
			Order_Sync::schedule_drafts_check();
		}

		wp_safe_redirect( self::settings_url() );
		exit;
	}

	/**
	 * "This is my live site": invoicing resumes from this address.
	 *
	 * @return void
	 */
	public static function confirm_site() {
		check_admin_referer( 'mzyan_wc_confirm_site' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			self::forbidden();
		}

		Account::confirm_site(); // Also queues the orders left waiting again (Plugin::schedule_resume()).

		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : self::settings_url() );
		exit;
	}

	/**
	 * "Check again": asks Mzyan whether it accepts the saved key now (after it was refused).
	 *
	 * @return void
	 */
	public static function check_key() {
		check_admin_referer( 'mzyan_wc_check_key' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			self::forbidden();
		}

		$result = 'ok';
		try {
			// A new connection with the saved key clears the refusal, and queues the orders left waiting again.
			Account::connect();
			if ( 'organisation_suspended' === Account::auth_problem() ) {
				// Mzyan answers /me even for a suspended business: only another call shows that the suspension is over.
				( new Api_Client() )->get( '/invoices', array( 'limit' => 1 ) );
			}
		} catch ( Api_Error $error ) {
			Account::flag_auth_problem( $error );
			$result = $error->is_temporary() ? 'unreachable' : 'refused';
		}

		if ( 'ok' === $result && '' !== Account::auth_problem() ) {
			$result = 'refused';
		}

		$back = wp_get_referer();
		wp_safe_redirect( add_query_arg( 'mzyan_wc_check', $result, $back ? $back : self::settings_url() ) );
		exit;
	}

	/**
	 * Column of the orders list.
	 *
	 * @param array<string, string> $columns Columns.
	 * @return array<string, string>
	 */
	public static function add_column( $columns ) {
		$out = array();
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'order_status' === $key ) {
				$out['mzyan_invoice'] = __( 'Mzyan', 'mzyan-for-woocommerce' );
			}
		}
		if ( ! isset( $out['mzyan_invoice'] ) ) {
			$out['mzyan_invoice'] = __( 'Mzyan', 'mzyan-for-woocommerce' );
		}

		return $out;
	}

	/**
	 * Cell of the column.
	 *
	 * @param string             $column      Column.
	 * @param int|\WC_Order|null $post_or_order Order or its id.
	 * @return void
	 */
	public static function render_column( $column, $post_or_order ) {
		if ( 'mzyan_invoice' !== $column ) {
			return;
		}

		$order = $post_or_order instanceof \WC_Order ? $post_or_order : wc_get_order( $post_or_order );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$state = Order_State::get( $order );
		$alert = in_array( $state['state'], array( Order_State::ERROR, Order_State::REVIEW ), true ) || self::is_stuck( $state );
		$class = $alert ? 'mzyan-wc-cell mzyan-wc-cell-alert' : 'mzyan-wc-cell';

		switch ( $state['state'] ) {
			case Order_State::ISSUED:
				$text = $state['number'];
				break;
			case Order_State::DRAFT:
				$text = __( 'Draft', 'mzyan-for-woocommerce' );
				break;
			case Order_State::QUEUED:
			case Order_State::RETRY:
				$text = __( 'Pending', 'mzyan-for-woocommerce' );
				break;
			case Order_State::ERROR:
				$text = __( 'Error', 'mzyan-for-woocommerce' );
				break;
			case Order_State::REVIEW:
				$text = __( 'To confirm', 'mzyan-for-woocommerce' );
				break;
			case Order_State::VOID:
				$text = __( 'Cancelled', 'mzyan-for-woocommerce' );
				break;
			default:
				$text = '–';
		}

		// The title is for the mouse only: keyboard and screen reader users get the same words in the text itself.
		$words = self::state_text( $state, 'list' );
		printf(
			'<span class="%1$s" title="%2$s"><span aria-hidden="true">%3$s</span><span class="screen-reader-text">%4$s</span></span>',
			esc_attr( $class ),
			esc_attr( $words ),
			esc_html( $text ),
			esc_html( $words )
		);
	}

	/**
	 * Bulk action of the orders list.
	 *
	 * @param array<string, string> $actions Actions.
	 * @return array<string, string>
	 */
	public static function add_bulk_action( $actions ) {
		if ( Account::is_connected() ) {
			$actions['mzyan_wc_invoice'] = __( 'Create Mzyan invoices', 'mzyan-for-woocommerce' );
		}

		return $actions;
	}

	/**
	 * Queues the selected orders (WordPress or WooCommerce checked the list's nonce before). A large selection is left
	 * to background jobs, so that a slow host does not stop the request halfway.
	 *
	 * @param string          $redirect_to Address to go back to.
	 * @param string          $action      Action.
	 * @param array<int, int> $ids         Order ids.
	 * @return string
	 */
	public static function handle_bulk_action( $redirect_to, $action, $ids ) {
		if ( 'mzyan_wc_invoice' !== $action ) {
			return $redirect_to;
		}

		$redirect_to = remove_query_arg( array( 'mzyan_wc_queued', 'mzyan_wc_skipped', 'mzyan_wc_later' ), $redirect_to );

		if ( ! current_user_can( self::CAPABILITY ) || ! Account::is_connected() ) {
			return $redirect_to;
		}

		$ids      = array_values( array_unique( array_filter( array_map( 'absint', (array) $ids ) ) ) );
		$selected = count( $ids );

		// Only the orders this person may edit, checked now (the background jobs run without them). The lists'
		// bulk actions do not check each order.
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			$ids = array_values(
				array_filter(
					$ids,
					static function ( $order_id ) {
						$order = wc_get_order( $order_id );
						return $order instanceof \WC_Order && self::may_edit( $order );
					}
				)
			);
		}

		if ( count( $ids ) > self::BULK_BATCH && Plugin::scheduler_ready() ) {
			foreach ( array_chunk( $ids, self::BULK_BATCH ) as $batch ) {
				as_enqueue_async_action( self::BULK_HOOK, array( 'ids' => $batch ), Order_Sync::GROUP );
			}

			return add_query_arg(
				array(
					'mzyan_wc_later'   => count( $ids ),
					'mzyan_wc_skipped' => $selected - count( $ids ),
				),
				$redirect_to
			);
		}

		$queued = self::invoice_orders( $ids );

		return add_query_arg(
			array(
				'mzyan_wc_queued'  => $queued,
				'mzyan_wc_skipped' => $selected - $queued,
			),
			$redirect_to
		);
	}

	/**
	 * Background job of a large bulk action.
	 *
	 * @param array<int, int> $ids Order ids.
	 * @return void
	 */
	public static function bulk_invoice_job( $ids ) {
		if ( Account::is_connected() ) {
			self::invoice_orders( array_map( 'absint', (array) $ids ) );
		}
	}

	/**
	 * Queues the invoice of each order that may have one and has none yet.
	 *
	 * @param array<int, int> $ids Order ids.
	 * @return int Orders queued.
	 */
	private static function invoice_orders( array $ids ) {
		$queued = 0;

		foreach ( $ids as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof \WC_Order || ! self::may_invoice( $order ) ) {
				continue;
			}
			$state = Order_State::get( $order );
			if ( '' !== $state['invoice_id'] ) {
				continue;
			}
			Order_Sync::queue( (int) $order_id, false, true, true ); // A new start, decided under the lock (see order_action()).
			++$queued;
		}

		if ( $queued ) {
			delete_transient( self::TRANSIENT_ERRORS );
		}

		return $queued;
	}

	/**
	 * "Mzyan" filter above the orders list.
	 *
	 * @param string $type  Order type (HPOS) or post type (classic storage).
	 * @param string $which Above or below the list.
	 * @return void
	 */
	public static function render_filter( $type, $which = 'top' ) {
		if ( 'shop_order' !== $type || 'top' !== $which || ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$current = self::requested_filter();

		printf(
			'<label for="mzyan-wc-filter" class="screen-reader-text">%1$s</label><select name="%2$s" id="mzyan-wc-filter"><option value="">%3$s</option><option value="%4$s"%5$s>%6$s</option></select>',
			esc_html__( 'Filter by Mzyan invoice', 'mzyan-for-woocommerce' ),
			esc_attr( self::FILTER_VAR ),
			esc_html__( 'Mzyan: all', 'mzyan-for-woocommerce' ),
			esc_attr( Order_State::ERROR ),
			selected( $current, Order_State::ERROR, false ),
			esc_html__( 'Mzyan: errors', 'mzyan-for-woocommerce' )
		);
	}

	/**
	 * The state asked for by the list filter, or an empty string.
	 *
	 * @return string
	 */
	private static function requested_filter() {
		$value = isset( $_GET[ self::FILTER_VAR ] ) ? sanitize_key( wp_unslash( $_GET[ self::FILTER_VAR ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A filter of a list: reads only, changes nothing.

		return Order_State::ERROR === $value ? $value : '';
	}

	/**
	 * Applies the filter to the orders list (HPOS).
	 *
	 * @param array<string, mixed> $args Arguments of wc_get_orders().
	 * @return array<string, mixed>
	 */
	public static function filter_orders_query( $args ) {
		$state = self::requested_filter();
		if ( '' === $state || ( isset( $args['type'] ) && 'shop_order' !== $args['type'] ) || ! current_user_can( self::CAPABILITY ) ) {
			return $args;
		}

		$args['meta_query']   = isset( $args['meta_query'] ) && is_array( $args['meta_query'] ) ? $args['meta_query'] : array(); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Only when the merchant asks for this filter.
		$args['meta_query'][] = self::state_clause( $state );

		return $args;
	}

	/**
	 * Applies the filter to the orders list (classic storage).
	 *
	 * @param array<string, mixed> $vars Query variables.
	 * @return array<string, mixed>
	 */
	public static function filter_posts_query( $vars ) {
		global $pagenow;

		$state = self::requested_filter();
		if ( '' === $state || 'edit.php' !== $pagenow || ! isset( $vars['post_type'] ) || 'shop_order' !== $vars['post_type'] || ! current_user_can( self::CAPABILITY ) ) {
			return $vars;
		}

		$vars['meta_query']   = isset( $vars['meta_query'] ) && is_array( $vars['meta_query'] ) ? $vars['meta_query'] : array(); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Only when the merchant asks for this filter.
		$vars['meta_query'][] = self::state_clause( $state );

		return $vars;
	}

	/**
	 * Meta query clause on the order's state.
	 *
	 * @param string $state State.
	 * @return array<string, string>
	 */
	private static function state_clause( $state ) {
		return array(
			'key'   => Order_State::META_STATE,
			'value' => $state,
		);
	}

	/**
	 * Address of the orders list, filtered on a state.
	 *
	 * @param string $state State.
	 * @return string
	 */
	private static function orders_url( $state ) {
		if ( class_exists( OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled() ) {
			return add_query_arg(
				array(
					'page'           => 'wc-orders',
					self::FILTER_VAR => $state,
				),
				admin_url( 'admin.php' )
			);
		}

		return add_query_arg(
			array(
				'post_type'      => 'shop_order',
				self::FILTER_VAR => $state,
			),
			admin_url( 'edit.php' )
		);
	}

	/**
	 * Number of orders in error, counted at most every 10 minutes.
	 *
	 * @return int
	 */
	private static function error_count() {
		$count = get_transient( self::TRANSIENT_ERRORS );
		if ( false !== $count ) {
			return (int) $count;
		}

		// The short form of a meta query: the classic order storage ignores a 'meta_query' given to wc_get_orders().
		$result = wc_get_orders(
			array(
				'type'       => 'shop_order',
				'limit'      => 1,
				'paginate'   => true,
				'return'     => 'ids',
				'meta_key'   => Order_State::META_STATE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Counted at most every 10 minutes.
				'meta_value' => Order_State::ERROR, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Counted at most every 10 minutes.
			)
		);
		$count  = is_object( $result ) && isset( $result->total ) ? (int) $result->total : 0;

		set_transient( self::TRANSIENT_ERRORS, $count, 10 * MINUTE_IN_SECONDS );

		return $count;
	}

	/**
	 * Notices: the result of a bulk action, and what stops invoicing (on WooCommerce's screens, for shop managers).
	 *
	 * @return void
	 */
	public static function notices() {
		self::bulk_notice();

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		self::check_notice();

		if ( ! self::on_woocommerce_screen() || ! Account::has_key() ) {
			return;
		}

		if ( Account::site_moved() ) {
			self::site_moved_notice();
		} elseif ( Account::key_unreadable() ) {
			self::notice(
				'error',
				__( 'Mzyan for WooCommerce cannot read the saved API key: the security keys of this site changed. Invoicing is paused and orders are kept waiting until you enter the key again.', 'mzyan-for-woocommerce' ),
				array( __( 'Enter the key again', 'mzyan-for-woocommerce' ) => self::settings_url() )
			);
		} elseif ( '' !== Account::auth_problem() ) {
			self::notice(
				'error',
				self::auth_problem_text( Account::auth_problem() ),
				array(
					__( 'Check again', 'mzyan-for-woocommerce' ) => wp_nonce_url( admin_url( 'admin-post.php?action=mzyan_wc_check_key' ), 'mzyan_wc_check_key' ),
					__( 'Open the settings', 'mzyan-for-woocommerce' ) => self::settings_url(),
				)
			);
		}

		if ( self::on_orders_screen() && self::requested_filter() !== Order_State::ERROR ) {
			$count = self::error_count();
			if ( $count > 0 ) {
				self::notice(
					'warning',
					sprintf(
						/* translators: %d: number of orders. */
						_n( '%d order could not be invoiced in Mzyan.', '%d orders could not be invoiced in Mzyan.', $count, 'mzyan-for-woocommerce' ),
						$count
					),
					array( __( 'See these orders', 'mzyan-for-woocommerce' ) => self::orders_url( Order_State::ERROR ) )
				);
			}
		}
	}

	/**
	 * Why Mzyan refuses the key, in the plugin's words.
	 *
	 * @param string $code Code noted by Account::flag_auth_problem().
	 * @return string
	 */
	private static function auth_problem_text( $code ) {
		switch ( $code ) {
			case 'account_blocked':
				return __( 'Mzyan for WooCommerce: the Mzyan user account of this API key is blocked. Invoicing is paused and orders are kept waiting.', 'mzyan-for-woocommerce' );
			case 'membership_inactive':
				return __( 'Mzyan for WooCommerce: the Mzyan user of this API key no longer belongs to the business. Invoicing is paused and orders are kept waiting until you save a key of a current member.', 'mzyan-for-woocommerce' );
			case 'organisation_suspended':
				return __( 'Mzyan for WooCommerce: the Mzyan business account is suspended. Invoicing is paused and orders are kept waiting until it is settled in Mzyan.', 'mzyan-for-woocommerce' );
			case 'ip_not_allowed':
				return __( 'Mzyan for WooCommerce: this API key is limited to other IP addresses than this site\'s. Invoicing is paused and orders are kept waiting until the key allows this site\'s address in Mzyan.', 'mzyan-for-woocommerce' );
			default:
				return __( 'Mzyan for WooCommerce: Mzyan refuses the API key (missing, revoked or expired). Invoicing is paused and orders are kept waiting until you save a valid key.', 'mzyan-for-woocommerce' );
		}
	}

	/**
	 * The site's address changed since it was connected: a copy must not invoice in the live site's books.
	 *
	 * @return void
	 */
	private static function site_moved_notice() {
		$resume = array(
			__( 'This is my live site — resume', 'mzyan-for-woocommerce' ) => wp_nonce_url( admin_url( 'admin-post.php?action=mzyan_wc_confirm_site' ), 'mzyan_wc_confirm_site' ),
		);

		if ( Settings::key_from_constant() ) {
			// "Disconnect" cannot forget a key written in wp-config.php: the copy keeps it until it is removed there.
			self::notice(
				'warning',
				__( 'Mzyan for WooCommerce: this site\'s address or environment type is not the one it was connected to Mzyan with, so it looks like a copy (staging or backup). Invoicing is paused on this copy, so that it does not create invoices in your Mzyan books. If it is a copy, remove MZYAN_WC_API_KEY from its wp-config.php file. Resume only if this is your live site.', 'mzyan-for-woocommerce' ),
				$resume,
				false
			);
			return;
		}

		self::notice(
			'warning',
			__( 'Mzyan for WooCommerce: this site\'s address or environment type is not the one it was connected to Mzyan with, so it looks like a copy (staging or backup). Invoicing is paused on this copy, so that it does not create invoices in your Mzyan books. If this is your live site, resume; if it is a copy, disconnect it.', 'mzyan-for-woocommerce' ),
			array_merge( $resume, array( __( 'Disconnect', 'mzyan-for-woocommerce' ) => wp_nonce_url( admin_url( 'admin-post.php?action=mzyan_wc_disconnect' ), 'mzyan_wc_disconnect' ) ) )
		);
	}

	/**
	 * Prints a notice with its buttons.
	 *
	 * @param string                $type    warning or error.
	 * @param string                $message Text.
	 * @param array<string, string> $buttons label => address.
	 * @param bool                  $main    Whether the first button is the main action (shown as such).
	 * @return void
	 */
	private static function notice( $type, $message, array $buttons, $main = true ) {
		$links = array();
		foreach ( $buttons as $label => $url ) {
			$links[] = sprintf( '<a class="button%1$s" href="%2$s">%3$s</a>', $main && ! $links ? ' button-primary' : '', esc_url( $url ), esc_html( (string) $label ) );
		}

		printf(
			'<div class="notice notice-%1$s"><p>%2$s</p><p>%3$s</p></div>',
			esc_attr( $type ),
			esc_html( $message ),
			wp_kses(
				implode( ' ', $links ),
				array(
					'a' => array(
						'class' => true,
						'href'  => true,
					),
				)
			)
		);
	}

	/**
	 * Whether the current screen is one of WooCommerce's.
	 *
	 * @return bool
	 */
	private static function on_woocommerce_screen() {
		$screen = get_current_screen();

		return $screen && function_exists( 'wc_get_screen_ids' ) && in_array( $screen->id, wc_get_screen_ids(), true );
	}

	/**
	 * Whether the current screen is the orders list, an order, or the plugin's settings: where the orders in error
	 * concern the person.
	 *
	 * @return bool
	 */
	private static function on_orders_screen() {
		$screen = get_current_screen();
		if ( ! $screen ) {
			return false;
		}

		if ( 'woocommerce_page_wc-settings' === $screen->id ) {
			return isset( $_GET['section'] ) && 'mzyan' === sanitize_key( wp_unslash( $_GET['section'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only tells which screen this is.
		}

		// HPOS: the list and the order share one screen; classic storage: one each.
		return in_array( $screen->id, array( 'woocommerce_page_wc-orders', 'edit-shop_order', 'shop_order' ), true );
	}

	/**
	 * Result of "Check again".
	 *
	 * @return void
	 */
	private static function check_notice() {
		$result = isset( $_GET['mzyan_wc_check'] ) ? sanitize_key( wp_unslash( $_GET['mzyan_wc_check'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only a result to show, nothing is changed.

		if ( 'ok' === $result ) {
			printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html__( 'Mzyan accepts the API key again: invoicing resumes.', 'mzyan-for-woocommerce' ) );
		} elseif ( 'refused' === $result ) {
			printf( '<div class="notice notice-error is-dismissible"><p>%s</p></div>', esc_html__( 'Mzyan still refuses the API key.', 'mzyan-for-woocommerce' ) );
		} elseif ( 'unreachable' === $result ) {
			printf( '<div class="notice notice-warning is-dismissible"><p>%s</p></div>', esc_html__( 'Mzyan could not be reached. Try again in a few minutes.', 'mzyan-for-woocommerce' ) );
		}
	}

	/**
	 * Result of the bulk action.
	 *
	 * @return void
	 */
	private static function bulk_notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only counts to show, nothing is changed.
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$messages = array();

		if ( isset( $_GET['mzyan_wc_later'] ) ) {
			$count      = absint( wp_unslash( $_GET['mzyan_wc_later'] ) );
			$messages[] = sprintf(
				/* translators: %d: number of orders. */
				_n( '%d order will be checked and invoiced in Mzyan in the background.', '%d orders will be checked and invoiced in Mzyan in the background.', $count, 'mzyan-for-woocommerce' ),
				$count
			);
		}

		if ( isset( $_GET['mzyan_wc_queued'] ) ) {
			$count      = absint( wp_unslash( $_GET['mzyan_wc_queued'] ) );
			$messages[] = sprintf(
				/* translators: %d: number of orders. */
				_n( '%d order is being invoiced in Mzyan.', '%d orders are being invoiced in Mzyan.', $count, 'mzyan-for-woocommerce' ),
				$count
			);
		}

		$skipped = isset( $_GET['mzyan_wc_skipped'] ) ? absint( wp_unslash( $_GET['mzyan_wc_skipped'] ) ) : 0;
		if ( $skipped > 0 ) {
			$messages[] = sprintf(
				/* translators: %d: number of orders. */
				_n( '%d order was left out: already invoiced, awaiting payment, failed, cancelled or refunded, or not yours to edit.', '%d orders were left out: already invoiced, awaiting payment, failed, cancelled or refunded, or not yours to edit.', $skipped, 'mzyan-for-woocommerce' ),
				$skipped
			);
		}
		// phpcs:enable

		if ( $messages ) {
			printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html( implode( ' ', $messages ) ) );
		}
	}
}
