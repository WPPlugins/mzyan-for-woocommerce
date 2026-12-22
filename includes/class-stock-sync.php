<?php
/**
 * Stock levels from Mzyan.
 *
 * @package MzyanForWooCommerce
 */

namespace Mzyan\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * When chosen, makes Mzyan the reference for stock: every 15 minutes, the stock of each WooCommerce product that
 * manages its own stock and whose SKU is a Mzyan article reference becomes Mzyan's stock, less what the shop's orders
 * not yet invoiced in Mzyan already took.
 *
 * WooCommerce lowers its stock when an order is placed, Mzyan when the invoice is issued. In between, both are right
 * in their own way; counting those orders makes them agree.
 *
 * A pass reads Mzyan's articles 100 at a time, one background job per page, so that a large catalogue never makes a
 * long job. For each page, the orders are read before Mzyan's levels and again after the shop's stock: a product whose
 * orders moved in between (an order placed, cancelled, refunded or invoiced meanwhile) is left for the next pass, as
 * the figures read may not agree. The change is applied as an increase or a decrease (an atomic update), so that a sale
 * made while the job runs is never overwritten.
 */
final class Stock_Sync {

	const HOOK = 'mzyan_wc_stock_sync';

	/**
	 * The next page of a pass (its argument: Mzyan's cursor).
	 */
	const PAGE_HOOK = 'mzyan_wc_stock_sync_page';

	const INTERVAL = 15 * MINUTE_IN_SECONDS;

	const OPTION_STATUS = 'mzyan_wc_stock_status';

	/**
	 * The pass under way: the page it is at, and what it did so far.
	 */
	const OPTION_PASS = 'mzyan_wc_stock_pass';

	const PAGE_SIZE = 100;

	/**
	 * Pages of one pass at most (100,000 articles): a safety against a cursor that would never end.
	 */
	const MAX_PAGES = 1000;

	/**
	 * Orders still to invoice that a page reads at most. Beyond, the stock is left as it is (only a part of them would
	 * be deducted).
	 */
	const MAX_ORDERS = 2000;

	/**
	 * Orders older than this (in days) are no longer deducted.
	 */
	const ORDER_DAYS = 120;

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( self::PAGE_HOOK, array( __CLASS__, 'run_page' ) );
		// The recurring job comes back if it was lost: once a day (Action Scheduler's hook for this), and after an
		// activation, an update or a new connection (Plugin::resume()). Saving the settings and disconnecting call
		// schedule() too. Nothing runs on the shop's pages.
		add_action( 'action_scheduler_ensure_recurring_actions', array( __CLASS__, 'schedule' ) );
		add_action( Plugin::RESUME_HOOK, array( __CLASS__, 'schedule' ), 10, 0 );
	}

	/**
	 * Keeps the recurring job in line with the setting.
	 *
	 * @return void
	 */
	public static function schedule() {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}

		$scheduled = as_has_scheduled_action( self::HOOK, array(), Order_Sync::GROUP );

		if ( self::wanted() ) {
			if ( ! $scheduled ) {
				as_schedule_recurring_action( time() + MINUTE_IN_SECONDS, self::INTERVAL, self::HOOK, array(), Order_Sync::GROUP, true );
			}
			return;
		}

		if ( $scheduled ) {
			as_unschedule_all_actions( self::HOOK, array(), Order_Sync::GROUP );
		}
		if ( false !== get_option( self::OPTION_PASS, false ) ) {
			as_unschedule_all_actions( self::PAGE_HOOK, array(), Order_Sync::GROUP );
			delete_option( self::OPTION_PASS );
		}
	}

	/**
	 * The recurring job: starts a pass, unless one is still going through the pages.
	 *
	 * @return void
	 */
	public static function run() {
		if ( ! self::wanted() ) {
			return;
		}

		$lock = Lock::acquire( 'stock' );
		if ( null === $lock ) {
			return;
		}

		try {
			if ( is_array( get_option( self::OPTION_PASS ) ) && as_has_scheduled_action( self::PAGE_HOOK, null, Order_Sync::GROUP ) ) {
				return; // The pass under way has pages left. One whose next page was lost starts again.
			}

			self::step(
				array(
					'cursor'    => '',
					'page'      => 0,
					'updated'   => 0,
					'unchanged' => 0,
					'unmatched' => 0,
					'conflicts' => 0,
					'deferred'  => 0,
				)
			);
		} finally {
			Lock::release( $lock );
		}
	}

	/**
	 * The job of one page of a pass.
	 *
	 * @param string $cursor Mzyan's cursor of the page.
	 * @return void
	 */
	public static function run_page( $cursor = '' ) {
		if ( ! self::wanted() ) {
			return;
		}

		$lock = Lock::acquire( 'stock' );
		if ( null === $lock ) {
			// Another stock job is running: this page comes back shortly.
			as_schedule_single_action( time() + 30, self::PAGE_HOOK, array( 'cursor' => (string) $cursor ), Order_Sync::GROUP );
			return;
		}

		try {
			$pass = get_option( self::OPTION_PASS );
			if ( is_array( $pass ) && isset( $pass['cursor'] ) && (string) $cursor === (string) $pass['cursor'] && '' !== (string) $cursor ) {
				self::step( $pass );
			}
			// Otherwise a page already done, or of a pass that ended: nothing to do.
		} finally {
			Lock::release( $lock );
		}
	}

	/**
	 * Whether the stock is to follow Mzyan: not on a copy of the shop (staging), until it is confirmed as the live site.
	 *
	 * @return bool
	 */
	private static function wanted() {
		return Settings::enabled( 'stock_sync' ) && Account::is_connected() && ! Account::site_moved();
	}

	/**
	 * Does one page, then queues the next one or ends the pass.
	 *
	 * @param array<string, mixed> $pass The pass.
	 * @return void
	 */
	private static function step( array $pass ) {
		try {
			$next = self::page( $pass, new Api_Client() );
		} catch ( Api_Error $error ) {
			self::finish( $pass, $error->full_message() );
			Logger::warning( 'Stock: ' . $error->full_message() );
			return;
		} catch ( Sync_Error $error ) {
			self::finish( $pass, $error->getMessage() );
			Logger::warning( 'Stock: ' . $error->getMessage() );
			return;
		} catch ( \Throwable $error ) {
			self::finish( $pass, __( 'Unexpected error, see WooCommerce > Status > Logs (mzyan-for-woocommerce).', 'mzyan-for-woocommerce' ) );
			Logger::error( sprintf( 'Stock: unexpected error: %s in %s:%d', $error->getMessage(), $error->getFile(), $error->getLine() ) );
			return;
		}

		$pass['page'] = (int) $pass['page'] + 1;

		if ( '' !== $next && $pass['page'] < self::MAX_PAGES ) {
			$pass['cursor'] = $next;
			update_option( self::OPTION_PASS, $pass, false );
			as_enqueue_async_action( self::PAGE_HOOK, array( 'cursor' => $next ), Order_Sync::GROUP );
			return;
		}

		if ( '' !== $next ) {
			Logger::warning( sprintf( 'Stock: stopped after %d pages; the articles after them were not read.', self::MAX_PAGES ) );
		}
		self::finish( $pass, '' );
	}

	/**
	 * Ends the pass and keeps what it did, for the settings screen.
	 *
	 * @param array<string, mixed> $pass  The pass.
	 * @param string               $error Why it stopped, or ''.
	 * @return void
	 */
	private static function finish( array $pass, $error ) {
		delete_option( self::OPTION_PASS );

		$status = array( 'at' => time() );
		foreach ( array( 'updated', 'unchanged', 'unmatched', 'conflicts', 'deferred' ) as $key ) {
			$status[ $key ] = (int) $pass[ $key ];
		}
		if ( '' !== $error ) {
			$status['error'] = $error;
		}
		update_option( self::OPTION_STATUS, $status, false );

		if ( '' === $error ) {
			Logger::info( sprintf( 'Stock: %d products updated, %d already right, %d left for the next pass (orders moving), %d without a WooCommerce product, %d references matching several products.', $status['updated'], $status['unchanged'], $status['deferred'], $status['unmatched'], $status['conflicts'] ) );
		}
	}

	/**
	 * Reads one page of Mzyan's stock and applies it.
	 *
	 * @param array<string, mixed> $pass The pass (its counts are added to).
	 * @param Api_Client           $api  API client.
	 * @return string The next page's cursor, or ''.
	 * @throws Api_Error When Mzyan refuses or cannot be reached.
	 * @throws Sync_Error When too many orders wait for their invoice.
	 */
	private static function page( array &$pass, Api_Client $api ) {
		// 1. The orders, before Mzyan's figures.
		$first = self::pending();
		if ( '' === (string) $pass['cursor'] ) {
			// A draft issued in Mzyan meanwhile is deducted here and by Mzyan: its order's job records it soon. Meanwhile
			// the error, if any, is on the low side.
			Order_Sync::requeue_gone_drafts( $first['drafts'] );
		}

		// 2. One page of Mzyan's stock, by reference (case ignored, as WooCommerce does for a SKU).
		$query = array( 'limit' => self::PAGE_SIZE );
		if ( '' !== (string) $pass['cursor'] ) {
			$query['cursor'] = (string) $pass['cursor'];
		}
		$response = $api->get( '/stock/items', $query );
		$next     = isset( $response['meta']['next_cursor'] ) && is_string( $response['meta']['next_cursor'] ) ? $response['meta']['next_cursor'] : '';

		$levels     = array();
		$references = array();
		foreach ( isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : array() as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['reference'], $row['stock_total'] ) || '' === trim( (string) $row['reference'] ) || ( isset( $row['is_active'] ) && ! $row['is_active'] ) ) {
				continue;
			}
			$key = strtolower( (string) $row['reference'] );
			if ( array_key_exists( $key, $levels ) ) {
				$levels[ $key ] = null; // Two references that the shop cannot tell apart.
				continue;
			}
			$levels[ $key ]     = Amounts::to_thousandths( $row['stock_total'] );
			$references[ $key ] = (string) $row['reference'];
		}

		// 3. The shop's products and their stock now; a product is loaded only when its stock has to change.
		$found      = self::products( $references );
		$candidates = array();
		foreach ( $levels as $key => $level ) {
			if ( null === $level || ( isset( $found[ $key ] ) && count( $found[ $key ] ) > 1 ) ) {
				++$pass['conflicts'];
				continue;
			}
			$product_id = isset( $found[ $key ] ) ? (int) array_key_first( $found[ $key ] ) : 0;
			$stock      = $product_id ? $found[ $key ][ $product_id ] : null;
			if ( null === $stock ) {
				++$pass['unmatched']; // No product with this SKU, or one that does not manage its stock.
				continue;
			}

			$product = null;
			if ( self::change( $level, $first, $product_id, $stock ) ) {
				wp_cache_delete( $product_id, 'post_meta' );
				$product = wc_get_product( $product_id );
				// A variation that takes its parent's stock answers "parent", not true; a variable product's own stock
				// is shared by its variations, whose orders are counted by variation.
				if ( ! $product instanceof \WC_Product || true !== $product->get_manage_stock() || $product->is_type( 'variable' ) ) {
					++$pass['unmatched'];
					continue;
				}
				$stock = (float) $product->get_stock_quantity();
			}

			$candidates[ $product_id ] = array(
				'level'   => $level,
				'stock'   => $stock,
				'product' => $product,
			);
		}

		// 4. The orders again: a product whose orders moved meanwhile waits for the next pass.
		$second = $candidates ? self::pending() : $first;

		foreach ( $candidates as $product_id => $candidate ) {
			$lines = isset( $first['lines'][ $product_id ] ) ? $first['lines'][ $product_id ] : '';
			if ( ( isset( $second['lines'][ $product_id ] ) ? $second['lines'][ $product_id ] : '' ) !== $lines ) {
				++$pass['deferred'];
				continue;
			}

			$change = self::change( $candidate['level'], $second, $product_id, $candidate['stock'] );
			if ( 0 === $change || ! $candidate['product'] instanceof \WC_Product ) {
				++$pass['unchanged'];
				continue;
			}

			wc_update_product_stock( $candidate['product'], abs( $change ) / 1000, $change > 0 ? 'increase' : 'decrease' );
			++$pass['updated'];
		}

		return $next;
	}

	/**
	 * What to add to the shop's stock (thousandths, negative to take away): Mzyan's level less the orders still to
	 * invoice, never below zero, in the shop's unit of stock (whole units unless the shop allows decimals).
	 *
	 * @param int                  $level      Mzyan's level, in thousandths.
	 * @param array<string, mixed> $pending    From pending().
	 * @param int                  $product_id Product or variation id.
	 * @param float                $stock      The shop's stock now.
	 * @return int
	 */
	private static function change( $level, array $pending, $product_id, $stock ) {
		$taken  = isset( $pending['quantities'][ $product_id ] ) ? (int) $pending['quantities'][ $product_id ] : 0;
		$target = wc_stock_amount( max( 0, (int) $level - $taken ) / 1000 );

		return Amounts::to_thousandths( $target ) - Amounts::to_thousandths( wc_stock_amount( $stock ) );
	}

	/**
	 * The shop's products whose SKU is one of these references, case ignored (as Product_Resolver links an order line),
	 * with the stock of WooCommerce's lookup table: one query for the page.
	 *
	 * @param array<string, string> $references Reference in lower case => reference.
	 * @return array<string, array<int, float|null>> Reference in lower case => product id => stock (null: not managed
	 *   by the product).
	 */
	private static function products( array $references ) {
		global $wpdb;

		if ( ! $references ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One query for 100 SKUs where wc_get_product_id_by_sku() makes 100; read fresh on purpose (the stock moves).
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT lookup.product_id, lookup.sku, lookup.stock_quantity FROM {$wpdb->wc_product_meta_lookup} AS lookup INNER JOIN {$wpdb->posts} AS posts ON posts.ID = lookup.product_id WHERE posts.post_type IN ( 'product', 'product_variation' ) AND posts.post_status != 'trash' AND lookup.sku IN ( " . implode( ', ', array_fill( 0, count( $references ), '%s' ) ) . ' )',
				array_values( $references )
			),
			ARRAY_A
		);

		$found = array();
		foreach ( (array) $rows as $row ) {
			// The database also takes accents and trailing spaces as equal: only the case is ignored here.
			$key = strtolower( trim( (string) $row['sku'] ) );
			if ( isset( $references[ $key ] ) ) {
				$found[ $key ][ (int) $row['product_id'] ] = null === $row['stock_quantity'] ? null : (float) $row['stock_quantity'];
			}
		}

		return $found;
	}

	/**
	 * What the shop's orders took from its stock and Mzyan has not counted yet: the orders of the last 120 days, and
	 * since the connection, whose invoice is not issued; for each line, what WooCommerce really took (it lowers it when
	 * a refund puts items back in stock, and removes it when a cancellation does).
	 *
	 * An order whose invoice was cancelled in Mzyan (VOID) counts again while WooCommerce still holds its stock, as
	 * Mzyan put the stock back; cancelled or refunded in WooCommerce, it gave its stock back and is left out, like any
	 * order in those statuses.
	 *
	 * The orders whose invoice is issued (by far the most) are left out by the queries themselves; the others are read
	 * 200 at a time.
	 *
	 * @return array{quantities: array<int, int>, lines: array<int, string>, drafts: array<int, string>} Thousandths by
	 *   product or variation id; the lines counted for each (to see a change); the draft invoice of the orders waiting
	 *   on one.
	 * @throws Sync_Error When more than MAX_ORDERS orders wait for their invoice.
	 */
	private static function pending() {
		self::forget_cached();

		$excluded = array( 'pending', 'failed', 'cancelled', 'refunded', 'checkout-draft' );
		$statuses = array();
		foreach ( array_keys( wc_get_order_statuses() ) as $status ) {
			$status = 0 === strpos( $status, 'wc-' ) ? substr( $status, 3 ) : $status;
			if ( ! in_array( $status, $excluded, true ) ) {
				$statuses[] = $status;
			}
		}

		// The orders with no state yet, then those whose invoice is not issued: two queries in the short form of a meta
		// query, as the classic order storage ignores a 'meta_query' given to wc_get_orders(). In this order, an order
		// given its first state in between is in both (a state is never removed), and is counted once.
		$query = array(
			'type'         => 'shop_order',
			'status'       => $statuses,
			'date_created' => '>=' . max( Account::connected_since(), time() - self::ORDER_DAYS * DAY_IN_SECONDS ),
			'limit'        => self::MAX_ORDERS + 1,
			'orderby'      => 'ID',
			'order'        => 'DESC',
			'return'       => 'ids',
			'meta_key'     => Order_State::META_STATE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Background job; leaves out the invoiced orders.
			'meta_compare' => 'NOT EXISTS',
		);
		$ids   = (array) wc_get_orders( $query );

		$query['meta_value']   = array( Order_State::ISSUED, Order_State::SKIPPED ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- As above.
		$query['meta_compare'] = 'NOT IN';
		$ids                   = array_unique( array_merge( $ids, (array) wc_get_orders( $query ) ) );

		if ( count( $ids ) > self::MAX_ORDERS ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
			throw new Sync_Error(
				'too_many_orders',
				/* translators: %d: number of orders. */
				sprintf( __( 'More than %d orders wait for their invoice in Mzyan: the stock was not updated, as they could not all be deducted.', 'mzyan-for-woocommerce' ), self::MAX_ORDERS )
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$pending = array(
			'quantities' => array(),
			'lines'      => array(),
			'drafts'     => array(),
		);

		// 200 at a time, each read with a few queries (orders, their meta, lines and lines' meta together).
		foreach ( array_chunk( (array) $ids, 200 ) as $batch => $chunk ) {
			if ( $batch > 0 ) {
				self::forget_cached(); // Keeps the memory flat.
			}

			$orders = wc_get_orders(
				array(
					'type'     => 'shop_order',
					'post__in' => $chunk,
					'limit'    => count( $chunk ),
				)
			);

			foreach ( (array) $orders as $order ) {
				if ( ! $order instanceof \WC_Order || ! $order->get_order_stock_reduced() ) {
					continue;
				}

				$state = Order_State::get( $order );
				if ( $state['issued'] || Order_State::SKIPPED === $state['state'] ) {
					continue;
				}
				if ( Order_Sync::has_draft( $state ) ) {
					$pending['drafts'][ $order->get_id() ] = (string) $state['invoice_id'];
				}

				foreach ( $order->get_items() as $item_id => $item ) {
					if ( ! $item instanceof \WC_Order_Item_Product ) {
						continue;
					}
					$taken = Amounts::to_thousandths( $item->get_meta( '_reduced_stock', true ) );
					if ( $taken <= 0 ) {
						continue;
					}
					$product_id                           = $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();
					$pending['quantities'][ $product_id ] = ( isset( $pending['quantities'][ $product_id ] ) ? $pending['quantities'][ $product_id ] : 0 ) + $taken;
					$pending['lines'][ $product_id ]      = ( isset( $pending['lines'][ $product_id ] ) ? $pending['lines'][ $product_id ] : '' ) . $order->get_id() . ':' . $item_id . ':' . $taken . ' ';
				}
			}
		}

		return $pending;
	}

	/**
	 * Forgets what this request keeps in memory of orders and products: a background job runs after others in the same
	 * request, which may have read them before another request changed them.
	 *
	 * @return void
	 */
	private static function forget_cached() {
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}
}
