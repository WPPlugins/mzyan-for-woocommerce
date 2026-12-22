<?php
/**
 * Amount arithmetic, identical to Mzyan's.
 *
 * @package MzyanForWooCommerce
 */

namespace Mzyan\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Money in integer minor units (centimes), and the exact calculation Mzyan applies to an invoice: each line is
 * quantity × unit price excluding VAT, less its discount; VAT is computed once per rate on the sum of its lines.
 *
 * Reproducing it lets the plugin know, before sending anything, the totals Mzyan will print, and compare them with
 * what the customer paid.
 */
final class Amounts {

	/**
	 * An amount in minor units, rounded half up to the centime.
	 *
	 * @param float|int|string $amount Decimal amount.
	 * @return int
	 */
	public static function to_minor( $amount ) {
		return (int) round( round( (float) $amount, 2 ) * 100 );
	}

	/**
	 * A quantity in thousandths.
	 *
	 * @param float|int|string $quantity Quantity.
	 * @return int
	 */
	public static function to_thousandths( $quantity ) {
		return (int) round( round( (float) $quantity, 3 ) * 1000 );
	}

	/**
	 * Minor units as the decimal string the API expects ("1234.50").
	 *
	 * @param int $minor Minor units.
	 * @return string
	 */
	public static function decimal( $minor ) {
		$minor = (int) $minor;
		$sign  = $minor < 0 ? '-' : '';
		$abs   = abs( $minor );

		return $sign . intdiv( $abs, 100 ) . '.' . str_pad( (string) ( $abs % 100 ), 2, '0', STR_PAD_LEFT );
	}

	/**
	 * Thousandths as a decimal quantity ("2", "1.5").
	 *
	 * @param int $thousandths Thousandths.
	 * @return string
	 */
	public static function quantity( $thousandths ) {
		$thousandths = (int) $thousandths;
		$whole       = intdiv( $thousandths, 1000 );
		$rest        = abs( $thousandths % 1000 );

		return 0 === $rest ? (string) $whole : $whole . '.' . rtrim( str_pad( (string) $rest, 3, '0', STR_PAD_LEFT ), '0' );
	}

	/**
	 * An amount for people to read: "1 234,50 MAD".
	 *
	 * @param int    $minor    Minor units.
	 * @param string $currency Currency code.
	 * @return string
	 */
	public static function format( $minor, $currency ) {
		return number_format_i18n( $minor / 100, 2 ) . ' ' . strtoupper( (string) $currency );
	}

	/**
	 * Integer division with Mzyan's rounding rules.
	 *
	 * @param int    $numerator   Numerator.
	 * @param int    $denominator Denominator, not zero.
	 * @param string $policy      half_up, half_even or down.
	 * @return int
	 */
	public static function divide( $numerator, $denominator, $policy ) {
		$numerator   = (int) $numerator;
		$denominator = (int) $denominator;
		$quotient    = intdiv( $numerator, $denominator );
		$remainder   = $numerator - ( $quotient * $denominator );

		if ( 0 === $remainder ) {
			return $quotient;
		}

		$negative = ( $numerator < 0 ) !== ( $denominator < 0 );
		$step     = $negative ? -1 : 1;
		$twice    = abs( $remainder ) * 2;
		$size     = abs( $denominator );

		if ( 'down' === $policy ) {
			return $quotient;
		}

		if ( 'half_even' === $policy ) {
			if ( $twice > $size ) {
				return $quotient + $step;
			}
			if ( $twice < $size ) {
				return $quotient;
			}

			return 0 === $quotient % 2 ? $quotient : $quotient + $step;
		}

		return $twice >= $size ? $quotient + $step : $quotient;
	}

	/**
	 * Excluding-VAT total of one line: quantity × unit price, less the discount.
	 *
	 * @param int    $unit_minor   Unit price excluding VAT, minor units.
	 * @param int    $thousandths  Quantity in thousandths.
	 * @param int    $discount_bps Discount in basis points (1250 = 12.5 %).
	 * @param string $policy       Rounding policy.
	 * @return int
	 */
	public static function line_net( $unit_minor, $thousandths, $discount_bps, $policy ) {
		$gross = self::divide( (int) $unit_minor * (int) $thousandths, 1000, $policy );

		if ( 0 === (int) $discount_bps ) {
			return $gross;
		}

		return $gross - self::divide( $gross * (int) $discount_bps, 10000, $policy );
	}

	/**
	 * Totals of an invoice, as Mzyan computes them.
	 *
	 * @param array<int, array<string, int>> $lines  Lines with unit_minor, thousandths, discount_bps, rate_bps.
	 * @param string                         $policy Rounding policy.
	 * @return array{ht: int, tva: int, ttc: int, by_rate: array<int, array{base: int, tva: int}>}
	 */
	public static function totals( array $lines, $policy ) {
		$by_rate = array();

		foreach ( $lines as $line ) {
			$rate = (int) $line['rate_bps'];
			if ( ! isset( $by_rate[ $rate ] ) ) {
				$by_rate[ $rate ] = array(
					'base' => 0,
					'tva'  => 0,
				);
			}
			$by_rate[ $rate ]['base'] += self::line_net( $line['unit_minor'], $line['thousandths'], $line['discount_bps'], $policy );
		}

		ksort( $by_rate );
		$ht  = 0;
		$tva = 0;
		foreach ( $by_rate as $rate => $group ) {
			$by_rate[ $rate ]['tva'] = self::divide( $group['base'] * $rate, 10000, $policy );
			$ht                     += $group['base'];
			$tva                    += $by_rate[ $rate ]['tva'];
		}

		return array(
			'ht'      => $ht,
			'tva'     => $tva,
			'ttc'     => $ht + $tva,
			'by_rate' => $by_rate,
		);
	}

	/**
	 * Shares a whole amount in proportion to weights (largest remainders): the shares add up to the amount exactly,
	 * and a tie goes to the earlier key. Negative weights count as zero; with no positive weight, the first key takes
	 * it all.
	 *
	 * @param int                          $total   Amount, minor units.
	 * @param array<int|string, float|int> $weights Weights by key.
	 * @return array<int|string, int> Shares by key, in the order of the weights.
	 */
	public static function allocate( $total, array $weights ) {
		$total  = (int) $total;
		$shares = array_fill_keys( array_keys( $weights ), 0 );
		$sum    = 0.0;
		foreach ( $weights as $key => $weight ) {
			$weights[ $key ] = max( 0.0, (float) $weight );
			$sum            += $weights[ $key ];
		}

		if ( ! $shares || 0 === $total ) {
			return $shares;
		}
		if ( $sum <= 0.0 ) {
			$shares[ array_key_first( $shares ) ] = $total;
			return $shares;
		}

		$magnitude  = abs( $total );
		$remainders = array();
		$position   = array();
		$given      = 0;
		foreach ( $weights as $key => $weight ) {
			$exact              = $magnitude * $weight / $sum;
			$shares[ $key ]     = (int) floor( $exact );
			$remainders[ $key ] = $exact - $shares[ $key ];
			$position[ $key ]   = count( $position );
			$given             += $shares[ $key ];
		}

		// The centimes left go to the largest remainders, the earlier key first on a tie.
		$order = array_keys( $remainders );
		usort(
			$order,
			static function ( $a, $b ) use ( $remainders, $position ) {
				return array( -$remainders[ $a ], $position[ $a ] ) <=> array( -$remainders[ $b ], $position[ $b ] );
			}
		);
		$count = count( $order );
		for ( $i = 0; $given < $magnitude; $i++, $given++ ) {
			++$shares[ $order[ $i % $count ] ];
		}
		for ( $i = $count - 1; $given > $magnitude && $i >= 0; $i-- ) {
			if ( $shares[ $order[ $i ] ] > 0 ) {
				--$shares[ $order[ $i ] ];
				--$given;
			}
		}

		if ( $total < 0 ) {
			foreach ( $shares as $key => $share ) {
				$shares[ $key ] = -$share;
			}
		}

		return $shares;
	}
}
