<?php
/**
 * Turns a WooCommerce order (or a refund) into Mzyan invoice lines.
 *
 * @package MzyanForWooCommerce
 */

namespace Mzyan\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the lines of an invoice or of a credit note from WooCommerce's own figures.
 *
 * Mzyan stores unit prices excluding VAT to the centime and computes VAT once per rate, on the sum of the lines.
 * WooCommerce keeps more decimals and rounds VAT line by line. The builder starts from what the customer paid: it
 * shares that amount between the VAT rates, finds for each rate the base whose VAT brings it to that amount, shares
 * the base between the lines, then writes each line (unit price, discount) so that it lands on its share. A line that
 * cannot land on it to the centime (a quantity of several units whose price excluding VAT has more decimals) leaves
 * its centimes to another line of the same rate, or is written as two lines whose unit prices are a centime apart.
 */
final class Invoice_Builder {

	const MAX_LINES = 500;

	/**
	 * Order.
	 *
	 * @var \WC_Order
	 */
	private $order;

	/**
	 * Connection details (Account::current()).
	 *
	 * @var array<string, mixed>
	 */
	private $connection;

	/**
	 * API vocabulary (Account::meta()).
	 *
	 * @var array<string, mixed>
	 */
	private $meta;

	/**
	 * Finds the Mzyan article of a product, or null to send lines without articles.
	 *
	 * @var Product_Resolver|null
	 */
	private $products;

	/**
	 * Percent of each tax rate as the order recorded it (rate id => percent), read once.
	 *
	 * @var array<int, float>|null
	 */
	private $rate_percents = null;

	/**
	 * Products given away that could not be priced, for the invoice note.
	 *
	 * @var array<int, string>
	 */
	private $gifts = array();

	/**
	 * Constructor.
	 *
	 * @param \WC_Order             $order      Order.
	 * @param array<string, mixed>  $connection Connection details.
	 * @param array<string, mixed>  $meta       API vocabulary.
	 * @param Product_Resolver|null $products   Article finder.
	 */
	public function __construct( \WC_Order $order, array $connection, array $meta, $products = null ) {
		$this->order      = $order;
		$this->connection = $connection;
		$this->meta       = $meta;
		$this->products   = $products;
	}

	/**
	 * The body of POST /invoices (or PATCH of a draft), with the totals Mzyan will compute.
	 *
	 * @param string $client_id Mzyan client id.
	 * @return array{body: array<string, mixed>, expected: array<string, mixed>, target_ttc: int, difference: int}
	 * @throws Sync_Error When the order cannot be invoiced as it is.
	 */
	public function invoice( $client_id ) {
		$currency = $this->currency();
		$built    = $this->order_items();
		$target   = $this->order_target( $built );
		$lines    = $this->write( $built['items'], $this->shares_by_rate( $built['items'], $target ) );

		if ( empty( $lines ) ) {
			throw new Sync_Error( 'nothing_to_invoice', __( 'This order has nothing left to invoice (no line with an amount).', 'mzyan-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
		}

		$expected   = Amounts::totals( $lines, $this->policy() );
		$difference = $target - $expected['ttc'];
		$this->assert_close( $difference, count( $lines ), $target, $expected['ttc'] );

		$body = array(
			'client_id' => (string) $client_id,
			'currency'  => $currency,
			'lines'     => array_map( array( $this, 'api_line' ), $lines ),
			'notes'     => $this->note(),
		);

		if ( $this->charges_tva() ) {
			$body['tva_mode'] = 'with';
		}

		$reason = $this->exemption_reason( $lines );
		if ( '' !== $reason ) {
			$body['exemption_reason'] = $reason;
		}

		$method = Payment_Methods::for_order( $this->order );
		if ( '' !== $method ) {
			$body['payment_method'] = $method;
		}

		return array(
			'body'       => $body,
			'expected'   => $expected,
			'target_ttc' => $target,
			'difference' => $difference,
		);
	}

	/**
	 * Lines of a credit note for one WooCommerce refund: exactly the amount refunded, rate by rate within what is left
	 * to credit on the invoice (Mzyan refuses a credit note that takes more from a VAT rate than the invoice has left).
	 *
	 * @param \WC_Order_Refund     $refund  Refund.
	 * @param array<string, mixed> $invoice The Mzyan invoice (GET /invoices/{id}): its VAT breakdown, credited amount and lines.
	 * @return array{lines: array<int, array<string, mixed>>, expected: array<string, mixed>, target_ttc: int}
	 * @throws Sync_Error When the refund cannot be written as a credit note.
	 */
	public function refund( \WC_Order_Refund $refund, array $invoice ) {
		$items  = $this->refund_items( $refund, isset( $invoice['lines'] ) && is_array( $invoice['lines'] ) ? $invoice['lines'] : array() );
		$target = Amounts::to_minor( abs( (float) $refund->get_amount() ) );
		$plan   = $this->credit_shares( $items, $target, $this->left_by_rate( $invoice, $refund ) );

		// An item of a rate with nothing left to credit leaves its amount to the other rates (in the plan's rest).
		$items = array_values(
			array_filter(
				$items,
				static function ( $item ) use ( $plan ) {
					return ! empty( $plan['shares'][ $item['rate'] ] );
				}
			)
		);

		// An amount refunded without items, or beyond what their rate has left: its own line at each rate it goes to.
		foreach ( $plan['rest'] as $rate => $ttc_minor ) {
			$ht      = $this->charges_tva() ? $ttc_minor / ( 1 + $rate / 10000 ) : $ttc_minor;
			$items[] = $this->item(
				/* translators: %s: order number. */
				sprintf( __( 'Refund on order #%s', 'mzyan-for-woocommerce' ), $this->order->get_order_number() ),
				1,
				array(
					'ht'          => $ht / 100,
					'subtotal_ht' => $ht / 100,
					'ttc'         => $ttc_minor / 100,
				),
				$rate,
				array(
					'id'        => null,
					'reference' => '',
				)
			);
		}

		$lines = $this->write( $items, $plan['shares'] );
		if ( empty( $lines ) ) {
			throw new Sync_Error( 'empty_refund', __( 'This refund has no amount to credit.', 'mzyan-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
		}

		$expected = Amounts::totals( $lines, $this->policy() );
		$this->assert_close( $target - $expected['ttc'], count( $lines ), $target, $expected['ttc'] );

		return array(
			'lines'      => array_map( array( $this, 'api_line' ), $lines ),
			'expected'   => $expected,
			'target_ttc' => $target,
		);
	}

	/**
	 * The order's lines, net of what was already refunded on them.
	 *
	 * @return array{items: array<int, array<string, mixed>>, refunded_on_items: float}
	 * @throws Sync_Error When a line cannot be invoiced.
	 */
	private function order_items() {
		$items     = array();
		$on_items  = 0.0;
		$wc_items  = $this->order->get_items( array( 'line_item', 'shipping', 'fee' ) );
		$item_type = '';

		foreach ( $wc_items as $item_id => $item ) {
			if ( ! self::is_line( $item ) ) {
				continue;
			}
			$item_type    = $item->get_type();
			$quantity     = (float) $item->get_quantity();
			$total        = (float) $item->get_total();
			$tax          = (float) $item->get_total_tax();
			$is_product   = $item instanceof \WC_Order_Item_Product;
			$subtotal     = $is_product ? (float) $item->get_subtotal() : $total;
			$subtotal_tax = $is_product ? (float) $item->get_subtotal_tax() : $tax;

			if ( 'line_item' === $item_type ) {
				$refunded_qty = abs( (float) $this->order->get_qty_refunded_for_item( $item_id ) );
				if ( $refunded_qty > 0 && $quantity > 0 ) {
					$subtotal     *= ( $quantity - $refunded_qty ) / $quantity;
					$subtotal_tax *= ( $quantity - $refunded_qty ) / $quantity;
				}
				$quantity      -= $refunded_qty;
				$refunded_total = (float) $this->order->get_total_refunded_for_item( $item_id );
				$refunded_tax   = $this->tax_refunded( $item, 'line_item' );
			} else {
				$refunded_total = (float) $this->order->get_total_refunded_for_item( $item_id, $item_type );
				$refunded_tax   = $this->tax_refunded( $item, $item_type );
			}
			$total    -= $refunded_total;
			$tax      -= $refunded_tax;
			$on_items += $refunded_total + $refunded_tax;

			if ( 'fee' === $item_type && $total < -0.004 ) {
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
				throw new Sync_Error(
					'negative_fee',
					/* translators: %s: fee name. */
					sprintf( __( 'The order has a negative fee ("%s"). A Mzyan invoice cannot have a negative line: turn it into a coupon, or invoice this order manually.', 'mzyan-for-woocommerce' ), $item->get_name() )
				);
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}

			if ( 'line_item' === $item_type && $quantity <= 0 ) {
				continue;
			}

			$rate    = $this->rate_of_item( $item );
			$product = $is_product ? $item->get_product() : null;
			$amounts = $this->excluding_tax( $total, $tax, $rate, $subtotal, $subtotal_tax );

			if ( $amounts['ht'] <= 0.004 && $amounts['subtotal_ht'] <= 0.004 ) {
				// Free line: a free shipping method or fee is simply left out; a product given away keeps its line at
				// its regular price with a 100 % discount, so that Mzyan's stock follows.
				if ( 'line_item' === $item_type ) {
					$regular = Amounts::to_minor( $this->regular_price_excluding_tax( $product, $rate ) );
					if ( $regular > 0 ) {
						$gift          = $this->item( $this->designation( $item ), $quantity, $amounts, $rate, $this->link( $product ) );
						$gift['fixed'] = array(
							array(
								'unit'        => $regular,
								'thousandths' => $gift['thousandths'],
								'bps'         => 10000,
								'net'         => 0,
							),
						);
						$items[]       = $gift;
					} else {
						$this->gifts[] = sprintf( '%1$s × %2$s', $item->get_name(), wc_stock_amount( $quantity ) );
					}
				}
				continue;
			}

			$items[] = $this->item( $this->designation( $item ), 'line_item' === $item_type ? $quantity : 1, $amounts, $rate, $this->link( $product ) );
		}

		return array(
			'items'             => $items,
			'refunded_on_items' => $on_items,
		);
	}

	/**
	 * What the customer paid for what is left to invoice: the order total less its refunds, in minor units.
	 *
	 * @param array{items: array<int, array<string, mixed>>, refunded_on_items: float} $built Order items.
	 * @return int
	 * @throws Sync_Error When the order's total is not the sum of its lines, or nothing is left to invoice.
	 */
	private function order_target( array $built ) {
		$refunded = Amounts::to_minor( (float) $this->order->get_total_refunded() );
		$target   = Amounts::to_minor( (float) $this->order->get_total() ) - $refunded;
		$listed   = 0.0;
		$priced   = 0;
		foreach ( $built['items'] as $item ) {
			if ( null === $item['fixed'] ) {
				$listed += $item['paid'];
				++$priced;
			}
		}

		// Refunds of an amount, not of items, are deducted from the lines as well.
		$unattributed = $refunded - Amounts::to_minor( $built['refunded_on_items'] );
		$from_lines   = Amounts::to_minor( $listed ) - $unattributed;
		$this->assert_close( $target - $from_lines, count( $built['items'] ), $target, $from_lines );

		if ( $priced > 0 && $target <= 0 && $refunded > 0 ) {
			throw new Sync_Error( 'nothing_to_invoice', __( 'This order has nothing left to invoice (no line with an amount).', 'mzyan-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
		}

		return max( 0, $target );
	}

	/**
	 * An amount shared between the VAT rates of the lines, in proportion to what the customer paid at each rate.
	 *
	 * @param array<int, array<string, mixed>> $items  Items.
	 * @param int                              $target Amount, minor units.
	 * @return array<int, int> rate (bps) => amount including VAT
	 */
	private function shares_by_rate( array $items, $target ) {
		$weights = array();
		foreach ( $items as $item ) {
			if ( null === $item['fixed'] ) {
				$weights[ $item['rate'] ] = ( isset( $weights[ $item['rate'] ] ) ? $weights[ $item['rate'] ] : 0.0 ) + max( 0.0, $item['paid'] );
			}
		}

		return $weights ? Amounts::allocate( $target, $weights ) : array();
	}

	/**
	 * The refunded items of a refund.
	 *
	 * @param \WC_Order_Refund                 $refund        Refund.
	 * @param array<int, array<string, mixed>> $invoice_lines Lines of the Mzyan invoice, to credit the same articles.
	 * @return array<int, array<string, mixed>>
	 * @throws Sync_Error When an item has a VAT rate Mzyan does not accept.
	 */
	private function refund_items( \WC_Order_Refund $refund, array $invoice_lines ) {
		$items = array();

		foreach ( $refund->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $refund_item ) {
			$original_id = (int) $refund_item->get_meta( '_refunded_item_id' );
			$original    = $original_id ? $this->order->get_item( $original_id ) : null;
			if ( ! self::is_line( $refund_item ) || ! self::is_line( $original ) ) {
				continue;
			}

			$total = abs( (float) $refund_item->get_total() );
			$tax   = abs( (float) $refund_item->get_total_tax() );
			if ( $total <= 0 && $tax <= 0 ) {
				continue;
			}

			$quantity    = abs( (float) $refund_item->get_quantity() );
			$rate        = $this->rate_of_item( $original );
			$designation = $this->designation( $original );
			$product     = $original instanceof \WC_Order_Item_Product ? $original->get_product() : null;
			$link        = array(
				'id'        => null,
				'reference' => $product instanceof \WC_Product ? (string) $product->get_sku() : '',
			);

			// The article of the invoice line it comes from, so that the credit note returns the units Mzyan's stock let
			// out, like a credit note copied from the invoice. Not for an amount refunded without units.
			foreach ( $invoice_lines as $line ) {
				if ( is_array( $line ) && isset( $line['designation'], $line['tva_rate'] ) && (string) $line['designation'] === $designation && (int) $line['tva_rate'] === $rate ) {
					$link['reference'] = isset( $line['reference'] ) ? (string) $line['reference'] : $link['reference'];
					$link['id']        = $quantity > 0 && ! empty( $line['product_id'] ) ? (string) $line['product_id'] : null;
					break;
				}
			}

			$items[] = $this->item( $designation, $quantity > 0 ? $quantity : 1, $this->excluding_tax( $total, $tax, $rate, $total, $tax ), $rate, $link );
		}

		return $items;
	}

	/**
	 * What is left to credit at each VAT rate of the invoice, including VAT, in minor units: the invoice's breakdown
	 * less what the order's earlier refunds took, rate by rate, as their credit notes were written. Credit notes made
	 * in Mzyan by a person are not known rate by rate: what is left then shrinks to the invoice's balance in proportion.
	 *
	 * @param array<string, mixed> $invoice Mzyan invoice.
	 * @param \WC_Order_Refund     $current The refund being credited.
	 * @return array<int, int> rate (bps) => amount, empty when the invoice has no breakdown
	 */
	private function left_by_rate( array $invoice, \WC_Order_Refund $current ) {
		$left = array();
		if ( isset( $invoice['tva_breakdown'] ) && is_array( $invoice['tva_breakdown'] ) ) {
			foreach ( $invoice['tva_breakdown'] as $row ) {
				if ( is_array( $row ) && isset( $row['rate'] ) ) {
					$rate          = (int) $row['rate'];
					$left[ $rate ] = ( isset( $left[ $rate ] ) ? $left[ $rate ] : 0 ) + Amounts::to_minor( isset( $row['base'] ) ? $row['base'] : 0 ) + Amounts::to_minor( isset( $row['tva'] ) ? $row['tva'] : 0 );
				}
			}
		}
		if ( ! $left ) {
			return array();
		}

		$state   = Order_State::get( $this->order );
		$records = isset( $state['credit_notes'] ) && is_array( $state['credit_notes'] ) ? $state['credit_notes'] : array();
		$earlier = array();
		foreach ( $this->order->get_refunds() as $refund ) {
			if ( $refund->get_id() < $current->get_id() ) {
				$earlier[ (int) $refund->get_id() ] = $refund;
			}
		}
		ksort( $earlier );

		foreach ( $earlier as $refund_id => $refund ) {
			$record = isset( $records[ $refund_id ] ) && is_array( $records[ $refund_id ] ) ? $records[ $refund_id ] : array();
			$status = isset( $record['status'] ) ? (string) $record['status'] : '';
			if ( in_array( $status, array( '', 'included', 'covered', 'manual' ), true ) ) {
				continue;
			}
			if ( ! empty( $record['whole'] ) ) {
				// Credited for all that was left.
				$left = array_map( 'intval', array_fill_keys( array_keys( $left ), 0 ) );
				continue;
			}
			$taken = $this->credit_shares( $this->refund_items( $refund, array() ), Amounts::to_minor( abs( (float) $refund->get_amount() ) ), $left );
			foreach ( $taken['shares'] as $rate => $amount ) {
				if ( isset( $left[ $rate ] ) ) {
					$left[ $rate ] = max( 0, $left[ $rate ] - $amount );
				}
			}
		}

		$balance = (int) ( isset( $invoice['total_ttc_minor'] ) ? $invoice['total_ttc_minor'] : 0 ) - Amounts::to_minor( isset( $invoice['credited'] ) ? $invoice['credited'] : 0 );
		if ( array_sum( $left ) > max( 0, $balance ) ) {
			$left = Amounts::allocate( max( 0, $balance ), $left );
		}

		return $left;
	}

	/**
	 * What a credit note takes at each VAT rate: each refunded item at its own rate, within what is left there; the
	 * rest (an amount refunded without items, or beyond what a rate has left) where room is left, in proportion.
	 *
	 * @param array<int, array<string, mixed>> $items  Refunded items.
	 * @param int                              $target Amount refunded, minor units.
	 * @param array<int, int>                  $left   What is left to credit at each rate; empty when unknown.
	 * @return array{shares: array<int, int>, rest: array<int, int>}
	 */
	private function credit_shares( array $items, $target, array $left ) {
		$own = array();
		foreach ( $items as $item ) {
			$own[ $item['rate'] ] = ( isset( $own[ $item['rate'] ] ) ? $own[ $item['rate'] ] : 0.0 ) + $item['paid'];
		}

		$take = array();
		foreach ( $own as $rate => $amount ) {
			$amount        = Amounts::to_minor( $amount );
			$take[ $rate ] = $left ? min( $amount, isset( $left[ $rate ] ) ? max( 0, $left[ $rate ] ) : 0 ) : $amount;
		}

		$taken = array_sum( $take );
		if ( $taken > 0 && ( $target <= $taken || $target - $taken <= count( $items ) ) ) {
			// The items alone: less than them when a smaller amount was refunded, or a rounding centime more.
			return array(
				'shares' => Amounts::allocate( $target, $take ),
				'rest'   => array(),
			);
		}

		$room = array();
		foreach ( $left as $rate => $amount ) {
			$room[ $rate ] = max( 0, $amount - ( isset( $take[ $rate ] ) ? $take[ $rate ] : 0 ) );
		}
		if ( array_sum( $room ) <= 0 ) {
			$room = array_sum( $take ) > 0 ? $take : ( $left ? $left : array( $this->charges_tva() ? (int) $this->connection['default_tva_rate'] : 0 => 1 ) );
		}

		$rest   = array_filter( Amounts::allocate( max( 0, $target - $taken ), $room ) );
		$shares = $take;
		foreach ( $rest as $rate => $amount ) {
			$shares[ $rate ] = ( isset( $shares[ $rate ] ) ? $shares[ $rate ] : 0 ) + $amount;
		}

		return array(
			'shares' => $shares,
			'rest'   => $rest,
		);
	}

	/**
	 * Excluding-VAT amounts of a line, and what the customer paid for it.
	 *
	 * @param float $total        Line total after discounts, as WooCommerce stores it.
	 * @param float $tax          Line tax.
	 * @param int   $rate         VAT rate in basis points.
	 * @param float $subtotal     Line total before discounts.
	 * @param float $subtotal_tax Tax of the line before discounts.
	 * @return array{ht: float, subtotal_ht: float, ttc: float}
	 */
	private function excluding_tax( $total, $tax, $rate, $subtotal, $subtotal_tax ) {
		if ( ! $this->charges_tva() ) {
			// A business without VAT invoices what the customer paid.
			return array(
				'ht'          => $total + $tax,
				'subtotal_ht' => $subtotal + $subtotal_tax,
				'ttc'         => $total + $tax,
			);
		}

		if ( wc_tax_enabled() ) {
			return array(
				'ht'          => $total,
				'subtotal_ht' => $subtotal,
				'ttc'         => $total + $tax,
			);
		}

		// WooCommerce does not compute taxes: its prices are what the customer pays, VAT included.
		$divisor = 1 + $rate / 10000;

		return array(
			'ht'          => $total / $divisor,
			'subtotal_ht' => $subtotal / $divisor,
			'ttc'         => $total,
		);
	}

	/**
	 * Regular price of a product, excluding VAT, for a line given away.
	 *
	 * @param \WC_Product|null $product Product.
	 * @param int              $rate    VAT rate in basis points.
	 * @return float
	 */
	private function regular_price_excluding_tax( $product, $rate ) {
		if ( ! $product instanceof \WC_Product ) {
			return 0.0;
		}

		$regular = (float) $product->get_regular_price();
		if ( $regular <= 0 ) {
			return 0.0;
		}

		if ( ! $this->charges_tva() ) {
			return wc_tax_enabled() ? (float) wc_get_price_including_tax( $product, array( 'price' => $regular ) ) : $regular;
		}

		if ( wc_tax_enabled() ) {
			return (float) wc_get_price_excluding_tax( $product, array( 'price' => $regular ) );
		}

		return $regular / ( 1 + $rate / 10000 );
	}

	/**
	 * VAT rate of an order item, in basis points.
	 *
	 * @param \WC_Order_Item_Product|\WC_Order_Item_Shipping|\WC_Order_Item_Fee $item Item.
	 * @return int
	 * @throws Sync_Error When the item has several taxes or a rate Mzyan does not know.
	 */
	private function rate_of_item( $item ) {
		if ( ! $this->charges_tva() ) {
			return 0;
		}

		if ( ! wc_tax_enabled() ) {
			$product = $item instanceof \WC_Order_Item_Product ? $item->get_product() : null;
			$rate    = $this->products && $product ? $this->products->tva_rate( $product ) : null;

			return $this->accepted_rate( null === $rate ? (int) $this->connection['default_tva_rate'] : (int) $rate, $item );
		}

		$taxes = $item->get_taxes();
		$rates = array();
		foreach ( array( 'total', 'subtotal' ) as $kind ) {
			if ( empty( $taxes[ $kind ] ) || ! is_array( $taxes[ $kind ] ) ) {
				continue;
			}
			foreach ( $taxes[ $kind ] as $rate_id => $amount ) {
				if ( '' === $amount || null === $amount ) {
					continue;
				}
				$rates[ (int) $rate_id ] = (int) round( $this->rate_percent( (int) $rate_id ) * 100 );
			}
		}

		$distinct = array_values( array_unique( $rates ) );
		if ( count( $distinct ) > 1 ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
			throw new Sync_Error(
				'several_taxes',
				/* translators: %s: item name. */
				sprintf( __( '"%s" has several taxes. A Mzyan invoice line has one VAT rate: keep a single tax rate per tax class.', 'mzyan-for-woocommerce' ), $item->get_name() )
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return $this->accepted_rate( empty( $distinct ) ? 0 : (int) $distinct[0], $item );
	}

	/**
	 * Percent of a tax rate as it was when the order was placed: the order keeps it on its tax lines, so that a rate
	 * changed or deleted since (a new VAT law) does not change an old order or its refunds. Orders older than
	 * WooCommerce 3.7 do not have it: the rate is then read from the tax table.
	 *
	 * @param int $rate_id WooCommerce tax rate id.
	 * @return float
	 */
	private function rate_percent( $rate_id ) {
		if ( null === $this->rate_percents ) {
			$this->rate_percents = array();
			foreach ( $this->order->get_items( 'tax' ) as $tax ) {
				if ( $tax instanceof \WC_Order_Item_Tax && null !== $tax->get_rate_percent() && '' !== $tax->get_rate_percent() ) {
					$this->rate_percents[ (int) $tax->get_rate_id() ] = (float) $tax->get_rate_percent();
				}
			}
		}

		return isset( $this->rate_percents[ $rate_id ] ) ? $this->rate_percents[ $rate_id ] : (float) \WC_Tax::get_rate_percent_value( $rate_id );
	}

	/**
	 * Checks a rate against Mzyan's list.
	 *
	 * @param int                                                               $rate Rate in basis points.
	 * @param \WC_Order_Item_Product|\WC_Order_Item_Shipping|\WC_Order_Item_Fee $item Item, for the message.
	 * @return int
	 * @throws Sync_Error When Mzyan does not accept this rate.
	 */
	private function accepted_rate( $rate, $item ) {
		$accepted = isset( $this->meta['tva_rates'] ) && is_array( $this->meta['tva_rates'] ) ? array_map( 'intval', $this->meta['tva_rates'] ) : array( 0, 1000, 2000 );
		if ( ! in_array( 0, $accepted, true ) ) {
			$accepted[] = 0;
		}

		if ( ! in_array( (int) $rate, $accepted, true ) ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
			throw new Sync_Error(
				'unsupported_rate',
				sprintf(
					/* translators: 1: item name, 2: VAT rate, 3: accepted rates. */
					__( '"%1$s" is taxed at %2$s %%, a VAT rate Mzyan does not accept (accepted: %3$s).', 'mzyan-for-woocommerce' ),
					$item->get_name(),
					wc_format_localized_decimal( (string) ( $rate / 100 ) ),
					implode(
						', ',
						array_map(
							static function ( $bps ) {
								return wc_format_localized_decimal( (string) ( $bps / 100 ) ) . ' %'; },
							$accepted
						)
					)
				)
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return (int) $rate;
	}

	/**
	 * Tax refunded on one item, all rates together.
	 *
	 * @param \WC_Order_Item_Product|\WC_Order_Item_Shipping|\WC_Order_Item_Fee $item Item.
	 * @param string                                                            $type line_item, shipping or fee.
	 * @return float
	 */
	private function tax_refunded( $item, $type ) {
		$taxes = $item->get_taxes();
		$sum   = 0.0;

		if ( ! empty( $taxes['total'] ) && is_array( $taxes['total'] ) ) {
			foreach ( array_keys( $taxes['total'] ) as $rate_id ) {
				$sum += (float) $this->order->get_tax_refunded_for_item( $item->get_id(), (int) $rate_id, $type );
			}
		}

		return $sum;
	}

	/**
	 * An item to write: what WooCommerce says of one line.
	 *
	 * @param string                                           $designation Line text.
	 * @param float                                            $quantity    Quantity.
	 * @param array{ht: float, subtotal_ht: float, ttc: float} $amounts Amounts (excluding_tax()).
	 * @param int                                              $rate        VAT rate in basis points.
	 * @param array{id: string|null, reference: string}        $link        Mzyan article and reference.
	 * @return array<string, mixed>
	 */
	private function item( $designation, $quantity, array $amounts, $rate, array $link ) {
		return array(
			'designation' => $designation,
			'thousandths' => max( 1, Amounts::to_thousandths( $quantity ) ),
			'ideal'       => (float) $amounts['ht'],
			'gross'       => max( (float) $amounts['ht'], (float) $amounts['subtotal_ht'] ),
			'discounted'  => (float) $amounts['subtotal_ht'] - (float) $amounts['ht'] > 0.005,
			'paid'        => (float) $amounts['ttc'],
			'rate'        => (int) $rate,
			'product_id'  => $link['id'],
			'reference'   => $link['reference'],
			'fixed'       => null,
		);
	}

	/**
	 * The Mzyan article of a product (when articles are looked up), and the reference to print.
	 *
	 * @param \WC_Product|null $product Product.
	 * @return array{id: string|null, reference: string}
	 */
	private function link( $product ) {
		if ( $this->products && $product instanceof \WC_Product ) {
			$link = $this->products->resolve( $product );

			return array(
				'id'        => isset( $link['id'] ) && '' !== (string) $link['id'] ? (string) $link['id'] : null,
				'reference' => isset( $link['reference'] ) ? (string) $link['reference'] : '',
			);
		}

		return array(
			'id'        => null,
			'reference' => $product instanceof \WC_Product ? (string) $product->get_sku() : '',
		);
	}

	/**
	 * The lines of the items, each VAT rate landing on its share to the centime.
	 *
	 * @param array<int, array<string, mixed>> $items  Items.
	 * @param array<int, int>                  $shares rate (bps) => amount including VAT, minor units.
	 * @return array<int, array<string, mixed>>
	 * @throws Sync_Error When there are too many lines.
	 */
	private function write( array $items, array $shares ) {
		$bases  = $this->bases( $shares );
		$groups = array();
		foreach ( $items as $index => $item ) {
			if ( null === $item['fixed'] ) {
				$groups[ $item['rate'] ][ $index ] = max( 0.0, $item['ideal'] );
			}
		}

		$parts = array();
		foreach ( $groups as $rate => $weights ) {
			$parts += $this->fit( $items, Amounts::allocate( isset( $bases[ $rate ] ) ? $bases[ $rate ] : 0, $weights ) );
		}

		$lines = array();
		foreach ( $items as $index => $item ) {
			foreach ( null !== $item['fixed'] ? $item['fixed'] : ( isset( $parts[ $index ] ) ? $parts[ $index ] : array() ) as $part ) {
				$lines[] = array(
					'designation'  => $item['designation'],
					'thousandths'  => (int) $part['thousandths'],
					'unit_minor'   => (int) $part['unit'],
					'discount_bps' => (int) $part['bps'],
					'rate_bps'     => (int) $item['rate'],
					'product_id'   => $item['product_id'],
					'reference'    => (string) $item['reference'],
				);
			}
		}

		if ( count( $lines ) > self::MAX_LINES ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
			throw new Sync_Error(
				'too_many_lines',
				sprintf(
					/* translators: %d: maximum number of lines. */
					_n( 'A Mzyan invoice has at most %d line.', 'A Mzyan invoice has at most %d lines.', self::MAX_LINES, 'mzyan-for-woocommerce' ),
					self::MAX_LINES
				)
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return $lines;
	}

	/**
	 * The base excluding VAT of each rate whose VAT, as Mzyan computes it, brings it to the rate's share.
	 *
	 * Mzyan rounds the VAT of a base to the centime, so some amounts are out of reach at a rate (at 20 %, one amount
	 * in six: 0.03, 0.09…). The rates then share the centimes differently (a centime more at one rate, a centime less
	 * at another), so that the invoice still totals what was paid; with a single rate, it stays a centime under.
	 *
	 * @param array<int, int> $shares rate (bps) => amount including VAT, minor units.
	 * @return array<int, int> rate (bps) => base
	 */
	private function bases( array $shares ) {
		// The amounts each rate can reach around its share: offset (centimes) => base.
		$options = array();
		foreach ( $shares as $rate => $ttc ) {
			$ttc              = (int) $ttc;
			$options[ $rate ] = array();
			foreach ( $ttc > 0 ? array( 0, -1, 1, -2, 2 ) : array( 0 ) as $offset ) {
				list( $base, $reached ) = $this->base_for( $ttc + $offset, (int) $rate );
				if ( $reached === $ttc + $offset ) {
					$options[ $rate ][ $offset ] = $base;
				}
			}
			if ( ! $options[ $rate ] ) {
				list( $base, $reached )              = $this->base_for( $ttc, (int) $rate );
				$options[ $rate ][ $reached - $ttc ] = $base;
			}
		}

		// Every combination (a few rates, a few offsets each). The best: the invoice's total, else the closest under
		// it; then the fewest centimes moved; then moved to 0 % rather than to a rate with VAT.
		$combos = array(
			array(
				'rank'  => array( 0, 0, 0 ),
				'bases' => array(),
			),
		);
		foreach ( $options as $rate => $choices ) {
			$next = array();
			foreach ( $combos as $combo ) {
				foreach ( $choices as $offset => $base ) {
					$rank           = $combo['rank'];
					$rank[0]       += $offset;
					$rank[1]       += abs( $offset );
					$rank[2]       += 0 !== $offset && 0 !== $rate ? 1 : 0;
					$bases          = $combo['bases'];
					$bases[ $rate ] = $base;
					$next[]         = array(
						'rank'  => $rank,
						'bases' => $bases,
					);
				}
			}
			$combos = $next;
		}

		$best = null;
		foreach ( $combos as $combo ) {
			$key = array( 0 === $combo['rank'][0] ? 0 : ( $combo['rank'][0] < 0 ? 1 : 2 ), abs( $combo['rank'][0] ), $combo['rank'][1], $combo['rank'][2] );
			if ( null === $best || $key < $best[0] ) {
				$best = array( $key, $combo['bases'] );
			}
		}

		return null === $best ? array() : $best[1];
	}

	/**
	 * The base excluding VAT whose total including VAT is $ttc at this rate, or the closest one under it.
	 *
	 * @param int $ttc  Amount including VAT, minor units.
	 * @param int $rate VAT rate in basis points.
	 * @return array{0: int, 1: int} base, and the amount including VAT it gives
	 */
	private function base_for( $ttc, $rate ) {
		if ( $ttc <= 0 || 0 === $rate ) {
			return array( max( 0, $ttc ), max( 0, $ttc ) );
		}

		$policy = $this->policy();
		$guess  = intdiv( $ttc * 10000, 10000 + $rate );
		$below  = array( 0, 0 );
		$lowest = max( 0, $guess - 2 );
		for ( $base = $guess + 2; $base >= $lowest; $base-- ) {
			$reached = $base + Amounts::divide( $base * $rate, 10000, $policy );
			if ( $reached === $ttc ) {
				return array( $base, $reached );
			}
			if ( $reached < $ttc && $reached > $below[1] ) {
				$below = array( $base, $reached );
			}
		}

		return $below;
	}

	/**
	 * Writes the items of one rate on their shares of the base. A line of several units whose unit price cannot land
	 * on its share (it would need more than two decimals) is written as two lines whose unit prices are a centime
	 * apart. The centimes still missing (a centime here and there) go to one line of the rate that can take them: a
	 * line with a discount or of a single unit; failing that, the lines that missed are split too.
	 *
	 * @param array<int, array<string, mixed>> $items  All items.
	 * @param array<int, int>                  $shares item index => share of the base, minor units.
	 * @return array<int, array<int, array{unit: int, thousandths: int, bps: int, net: int}>> item index => parts
	 */
	private function fit( array $items, array $shares ) {
		$parts = array();
		$miss  = array();
		foreach ( $shares as $index => $share ) {
			$part            = $this->single( $items[ $index ], $share );
			$parts[ $index ] = null === $part ? array() : array( $part );
			$miss[ $index ]  = $share - ( null === $part ? 0 : $part['net'] );
		}

		foreach ( array( 2, 1 ) as $round ) {
			foreach ( $miss as $index => $gap ) {
				if ( abs( $gap ) >= $round && 1 === count( $parts[ $index ] ) ) {
					$split = $this->split( $items[ $index ], $shares[ $index ] );
					if ( null !== $split ) {
						$parts[ $index ] = $split;
						$miss[ $index ]  = 0;
					}
				}
			}
			if ( 2 === $round && 0 === $this->absorb( $items, $parts, array_sum( $miss ), true ) ) {
				return $parts;
			}
		}
		$this->absorb( $items, $parts, array_sum( $miss ), false );

		return $parts;
	}

	/**
	 * Gives $rest centimes to one line of the rate that can take them exactly: a discounted line first, then a line of
	 * a single unit, the largest first. When $modest, by a centime per line of the rate at most, and 1 % of the line.
	 *
	 * @param array<int, array<string, mixed>>                                               $items  All items.
	 * @param array<int, array<int, array{unit: int, thousandths: int, bps: int, net: int}>> $parts  Parts so far (changed).
	 * @param int                                                                            $rest   Centimes to place.
	 * @param bool                                                                           $modest Only where that changes the line little.
	 * @return int Centimes left.
	 */
	private function absorb( array $items, array &$parts, $rest, $modest ) {
		if ( 0 === $rest ) {
			return 0;
		}

		$candidates = array();
		foreach ( $parts as $index => $item_parts ) {
			if ( 1 === count( $item_parts ) && ( $item_parts[0]['bps'] > 0 || 1000 === $item_parts[0]['thousandths'] ) ) {
				$candidates[ $index ] = array( $item_parts[0]['bps'] > 0 ? 0 : 1, -$item_parts[0]['net'] );
			}
		}
		asort( $candidates );

		foreach ( array_keys( $candidates ) as $index ) {
			$net  = $parts[ $index ][0]['net'];
			$want = $net + $rest;
			if ( $want <= 0 || ( $modest && ( abs( $rest ) * 100 > $net || abs( $rest ) > count( $parts ) ) ) ) {
				continue;
			}
			$part = $this->single( $items[ $index ], $want );
			if ( null !== $part && $part['net'] === $want ) {
				$parts[ $index ] = array( $part );
				return 0;
			}
		}

		return $rest;
	}

	/**
	 * The single line closest to $target: the unit price before discounts and the discount that land on it when the
	 * line has a discount, else the unit price.
	 *
	 * @param array<string, mixed> $item   Item.
	 * @param int                  $target Line total excluding VAT, minor units.
	 * @return array{unit: int, thousandths: int, bps: int, net: int}|null
	 */
	private function single( array $item, $target ) {
		$policy      = $this->policy();
		$thousandths = (int) $item['thousandths'];
		$gross       = Amounts::to_minor( $item['gross'] );
		$candidates  = array();

		if ( $this->shows_discount( $item, $target ) ) {
			$unit    = Amounts::divide( $gross * 1000, $thousandths, 'half_up' );
			$rank    = $item['discounted'] ? 0 : 2;
			$natural = $gross > $target ? ( $gross - $target ) * 10000 / $gross : 0;
			foreach ( array( 0, -1, 1, -2, 2 ) as $step ) {
				$price = $unit + $step;
				$full  = $price > 0 ? Amounts::line_net( $price, $thousandths, 0, $policy ) : 0;
				if ( $full <= 0 || $full < $target ) {
					continue;
				}
				$raw  = ( $full - $target ) * 10000 / $full;
				$last = min( 10000, (int) ceil( $raw ) + 1 );
				for ( $bps = max( 0, (int) floor( $raw ) - 1 ); $bps <= $last; $bps++ ) {
					$net          = Amounts::line_net( $price, $thousandths, $bps, $policy );
					$candidates[] = array( abs( $net - $target ), $rank + 2 * abs( $step ), abs( $bps - $natural ), $price, $net, $bps );
				}
			}
		}

		if ( $target > 0 ) {
			$exact = $target * 1000 / $thousandths;
			foreach ( array_unique( array( (int) floor( $exact ), (int) round( $exact ), (int) ceil( $exact ) ) ) as $price ) {
				if ( $price > 0 ) {
					$net          = Amounts::line_net( $price, $thousandths, 0, $policy );
					$candidates[] = array( abs( $net - $target ), $item['discounted'] || (int) round( $exact ) !== $price ? 1 : 0, 0, $price, $net, 0 );
				}
			}
		}

		if ( ! $candidates ) {
			return null;
		}

		usort(
			$candidates,
			static function ( $a, $b ) {
				return array( $a[0], $a[1], $a[2] ) <=> array( $b[0], $b[1], $b[2] );
			}
		);

		return array(
			'unit'        => (int) $candidates[0][3],
			'thousandths' => $thousandths,
			'bps'         => (int) $candidates[0][5],
			'net'         => (int) $candidates[0][4],
		);
	}

	/**
	 * Two lines whose unit prices are a centime apart (with the same discount), totalling $target exactly: for a
	 * quantity of several units whose price excluding VAT has more decimals than a price can have.
	 *
	 * @param array<string, mixed> $item   Item.
	 * @param int                  $target Line total excluding VAT, minor units.
	 * @return array<int, array{unit: int, thousandths: int, bps: int, net: int}>|null
	 */
	private function split( array $item, $target ) {
		$thousandths = (int) $item['thousandths'];
		if ( $thousandths < 2000 || 0 !== $thousandths % 1000 || $target <= 0 ) {
			return null;
		}

		$policy = $this->policy();
		$count  = intdiv( $thousandths, 1000 );
		$part   = static function ( $unit, $units, $bps ) use ( $policy ) {
			return array(
				'unit'        => $unit,
				'thousandths' => $units * 1000,
				'bps'         => $bps,
				'net'         => Amounts::line_net( $unit, $units * 1000, $bps, $policy ),
			);
		};

		// Without a discount: some units a centime dearer than the others.
		$low   = intdiv( $target, $count );
		$more  = $target - $low * $count;
		$plain = $low > 0 && $more > 0 ? array( $part( $low + 1, $more, 0 ), $part( $low, $count - $more, 0 ) ) : null;
		if ( ! $this->shows_discount( $item, $target ) ) {
			return $plain;
		}

		$unit = Amounts::divide( Amounts::to_minor( $item['gross'] ) * 1000, $thousandths, 'half_up' );
		foreach ( array( $unit, $unit + 1 ) as $high ) {
			$full = Amounts::line_net( $high, $thousandths, 0, $policy );
			if ( $high < 2 || $full < $target ) {
				continue;
			}
			$raw  = ( $full - $target ) * 10000 / $full;
			$last = min( 9999, (int) ceil( $raw ) + 1 );
			for ( $bps = max( 0, (int) floor( $raw ) - 1 ); $bps <= $last; $bps++ ) {
				$all_low = Amounts::line_net( $high - 1, $thousandths, $bps, $policy );
				$guess   = (int) round( ( $target - $all_low ) * 10000 / ( 10000 - $bps ) );
				$most    = min( $count - 1, $guess + 2 );
				for ( $units = max( 1, $guess - 2 ); $units <= $most; $units++ ) {
					$high_part = $part( $high, $units, $bps );
					$low_part  = $part( $high - 1, $count - $units, $bps );
					if ( $high_part['net'] + $low_part['net'] === $target ) {
						return array( $high_part, $low_part );
					}
				}
			}
		}

		// A discount too small to be written on so many units (a hundredth of a percent is worth more than a centime).
		return $plain;
	}

	/**
	 * Whether a line is written with a discount: WooCommerce discounted it, or it is credited or invoiced for clearly
	 * less than its price (beyond the rounding of its units), or its unit price excluding VAT is under a centime (a
	 * price cannot be: a centime less the discount then).
	 *
	 * @param array<string, mixed> $item   Item.
	 * @param int                  $target Line total excluding VAT, minor units.
	 * @return bool
	 */
	private function shows_discount( array $item, $target ) {
		$gap = Amounts::to_minor( $item['gross'] ) - $target;

		return ( $gap > 0 && ( $item['discounted'] || $gap > max( 1, (int) ceil( $item['thousandths'] / 1000 ) ) ) )
			|| ( $target > 0 && $target * 1000 < (int) $item['thousandths'] );
	}

	/**
	 * A line in the API's words.
	 *
	 * @param array<string, mixed> $line Internal line.
	 * @return array<string, mixed>
	 */
	private function api_line( array $line ) {
		$out = array(
			'designation' => $line['designation'],
			'description' => '',
			'quantity'    => Amounts::quantity( $line['thousandths'] ),
			'unit_price'  => Amounts::decimal( $line['unit_minor'] ),
			'discount'    => 0 === $line['discount_bps'] ? '0' : Amounts::decimal( $line['discount_bps'] ),
			'tva_rate'    => (int) $line['rate_bps'],
			'reference'   => mb_substr( (string) $line['reference'], 0, 60 ),
		);

		if ( ! empty( $line['product_id'] ) ) {
			$out['product_id'] = (string) $line['product_id'];
		}

		return $out;
	}

	/**
	 * Line text: the item name WooCommerce shows, with the shipping method or fee named as such.
	 *
	 * @param \WC_Order_Item_Product|\WC_Order_Item_Shipping|\WC_Order_Item_Fee $item Item.
	 * @return string
	 */
	private function designation( $item ) {
		$name = self::plain_text( $item->get_name() );

		if ( $item instanceof \WC_Order_Item_Shipping ) {
			/* translators: %s: shipping method name. */
			$name = sprintf( __( 'Shipping: %s', 'mzyan-for-woocommerce' ), '' !== $name ? $name : __( 'delivery', 'mzyan-for-woocommerce' ) );
		}

		if ( '' === $name ) {
			$name = __( 'Item', 'mzyan-for-woocommerce' );
		}

		return mb_substr( $name, 0, 190 );
	}

	/**
	 * Refuses an invoice whose total would not be what the customer paid (beyond one centime per line).
	 *
	 * @param int $difference WooCommerce total minus Mzyan total, minor units.
	 * @param int $line_count Number of lines.
	 * @param int $target     WooCommerce total.
	 * @param int $computed   Mzyan total.
	 * @return void
	 * @throws Sync_Error When the gap is too large.
	 */
	private function assert_close( $difference, $line_count, $target, $computed ) {
		if ( abs( $difference ) <= max( 1, $line_count ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
		throw new Sync_Error(
			'totals_mismatch',
			sprintf(
				/* translators: 1: amount paid in WooCommerce, 2: total Mzyan would compute. */
				__( 'The invoice would total %2$s while the order totals %1$s. Check the order\'s taxes and fees, then try again.', 'mzyan-for-woocommerce' ),
				Amounts::format( $target, $this->currency() ),
				Amounts::format( $computed, $this->currency() )
			)
		);
		// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
	}

	/**
	 * Exemption mention for lines at 0 % in a business that charges VAT.
	 *
	 * @param array<int, array<string, mixed>> $lines Lines.
	 * @return string
	 * @throws Sync_Error When a line is at 0 %, no mention is known and invoices are issued: Mzyan would refuse to issue it.
	 */
	private function exemption_reason( array $lines ) {
		if ( ! $this->charges_tva() ) {
			return '';
		}

		$has_zero = false;
		foreach ( $lines as $line ) {
			if ( 0 === (int) $line['rate_bps'] ) {
				$has_zero = true;
				break;
			}
		}
		if ( ! $has_zero ) {
			return '';
		}

		$code    = (string) Settings::get( 'exemption_reason' );
		$allowed = isset( $this->connection['exemption_options'] ) && is_array( $this->connection['exemption_options'] ) ? $this->connection['exemption_options'] : array();
		if ( '' === $code || ( $allowed && ! in_array( $code, $allowed, true ) ) ) {
			$code = isset( $this->connection['exemption_default'] ) ? (string) $this->connection['exemption_default'] : '';
		}

		$mention = '' !== $code && isset( $this->meta['exemption_reasons'][ $code ]['mention'] ) ? trim( (string) $this->meta['exemption_reasons'][ $code ]['mention'] ) : '';
		if ( '' === $mention && 'draft' !== Settings::get( 'issue_mode' ) ) {
			// Mzyan would refuse to issue it. A draft is accepted without a reason, which the merchant adds in Mzyan.
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
			throw new Sync_Error(
				'exemption_missing',
				__( 'This order has a line at 0 % VAT, and Mzyan prints the reason for it on the invoice. Choose a "Reason for 0 % VAT" in WooCommerce > Settings > Integration > Mzyan, then try again.', 'mzyan-for-woocommerce' )
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return mb_substr( $mention, 0, 190 );
	}

	/**
	 * Note printed on the invoice.
	 *
	 * @return string
	 */
	private function note() {
		$template = trim( (string) Settings::get( 'invoice_note' ) );
		if ( '' === $template ) {
			/* translators: {order_number} is replaced by the order number. Keep it as is. */
			$template = __( 'Online order #{order_number}', 'mzyan-for-woocommerce' );
		}

		$created = $this->order->get_date_created();
		$note    = strtr(
			$template,
			array(
				'{order_number}' => $this->order->get_order_number(),
				'{order_date}'   => $created ? wc_format_datetime( $created ) : '',
			)
		);

		if ( $this->gifts ) {
			/* translators: %s: list of products given away. */
			$note .= "\n" . sprintf( __( 'Free of charge: %s', 'mzyan-for-woocommerce' ), implode( ', ', $this->gifts ) );
		}

		return mb_substr( self::plain_text( $note ), 0, 2000 );
	}

	/**
	 * A text of the shop as plain text, for a legal document: its HTML tags left out, its entities decoded ("Thé &amp;
	 * Café", as WordPress saves it for a shop manager, is "Thé & Café"), and a "<" that opens no tag kept ("Pack 2<3
	 * kg"). Mzyan escapes what it shows.
	 *
	 * @param mixed $text Text.
	 * @return string
	 */
	public static function plain_text( $text ) {
		$text = (string) preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $text );
		$text = (string) preg_replace( '#<(?:/?[A-Za-z][^>]*|!--.*?--)>#s', '', $text );

		return trim( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * Currency of the invoice: the order's, which must be the one the business keeps its books in.
	 *
	 * An invoice in another currency needs the official exchange rate of its date, which only the merchant can
	 * state: the plugin never makes one up, and leaves such an order to be invoiced in Mzyan.
	 *
	 * @return string
	 * @throws Sync_Error When the order is in another currency.
	 */
	private function currency() {
		$currency = strtoupper( (string) $this->order->get_currency() );
		$books    = isset( $this->connection['currency'] ) ? strtoupper( (string) $this->connection['currency'] ) : 'MAD';

		if ( $currency !== $books ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
			throw new Sync_Error(
				'foreign_currency',
				sprintf(
					/* translators: 1: order currency, 2: currency of the business's books. */
					__( 'This order is in %1$s and your Mzyan business keeps its books in %2$s. An invoice in another currency needs the official exchange rate of its date: create it in Mzyan.', 'mzyan-for-woocommerce' ),
					$currency,
					$books
				)
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return $currency;
	}

	/**
	 * Whether the business charges VAT.
	 *
	 * @return bool
	 */
	private function charges_tva() {
		return ! empty( $this->connection['charges_tva'] );
	}

	/**
	 * The business's rounding rule.
	 *
	 * @return string
	 */
	private function policy() {
		$policy = isset( $this->connection['rounding_policy'] ) ? (string) $this->connection['rounding_policy'] : 'half_up';

		return in_array( $policy, array( 'half_up', 'half_even', 'down' ), true ) ? $policy : 'half_up';
	}

	/**
	 * Whether an item is a product, shipping or fee line.
	 *
	 * @param mixed $item Item.
	 * @return bool
	 * @phpstan-assert-if-true \WC_Order_Item_Product|\WC_Order_Item_Shipping|\WC_Order_Item_Fee $item
	 */
	private static function is_line( $item ) {
		return $item instanceof \WC_Order_Item_Product || $item instanceof \WC_Order_Item_Shipping || $item instanceof \WC_Order_Item_Fee;
	}
}
