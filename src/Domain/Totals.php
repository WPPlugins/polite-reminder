<?php
/**
 * Working out what a document comes to.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Domain;

use PoliteReminder\Support\Decimal;

defined( 'ABSPATH' ) || exit;

/**
 * The arithmetic, in one place, with no database and no WordPress.
 *
 * Every figure that gets printed is rounded to a whole number of minor units
 * before anything else uses it. That matters more than rounding as late as
 * possible: a document that shows "4 x £12.50 = £50.00, less 15% = £42.50"
 * has to add up from the numbers it is showing, or the first person to check
 * it with a calculator finds a penny nobody can explain.
 *
 * So the rate arithmetic — quantity times unit rate — is exact and unrounded,
 * and rounding happens at each figure a reader will actually see.
 */
final class Totals {

	/** Decimal places a tax or discount percentage is held to. */
	public const RATE_SCALE = 4;

	/** Places the quantity and unit rate columns keep (decimal(16,4) and decimal(20,6)). */
	public const QUANTITY_SCALE = 4;

	public const UNIT_RATE_SCALE = 6;

	/**
	 * What one line comes to.
	 */
	public static function for_line( LineInput $line, string $currency ): LineTotals {
		$quantity  = self::number( $line->quantity, '0', self::QUANTITY_SCALE );
		$unit_rate = self::number( $line->unit_rate, '0', self::UNIT_RATE_SCALE );
		$exponent  = Money::exponent( $currency );

		// The one piece of arithmetic carrying more precision than money does,
		// and the only one that is not rounded on the way out.
		$raw = Decimal::multiply( $quantity, $unit_rate );

		$subtotal = new Money( Decimal::to_minor( $raw, $exponent ), $currency );
		$discount = self::discount( $line, $subtotal );

		// A discount cannot take a line past zero, a charge into a credit or a credit into a charge.
		if ( abs( $discount->minor ) > abs( $subtotal->minor ) ) {
			$discount = $subtotal;
		}

		$after_discount = $subtotal->minus( $discount );
		$tax_rate       = self::number( $line->tax_rate, '0', self::RATE_SCALE );

		$net   = $after_discount;
		$tax   = $net->percentage( $tax_rate );
		$gross = $net->plus( $tax );

		return new LineTotals(
			subtotal: $subtotal->minor,
			discount_total: $discount->minor,
			net_total: $net->minor,
			tax_total: $tax->minor,
			gross_total: $gross->minor,
		);
	}

	/**
	 * What the document comes to, and the tax breakdown it has to show.
	 *
	 * @param array<int, array{input: LineInput, totals: LineTotals}> $lines
	 * @return array{net: int, discount: int, tax: int, gross: int, tax_breakdown: array<int, array{name: string, rate: string, net: int, tax: int}>}
	 */
	public static function for_document( array $lines, string $currency ): array {
		$net      = 0;
		$discount = 0;
		$tax      = 0;
		$gross    = 0;

		// Summed as integers, so the document total is the sum of the printed
		// line totals exactly, with nothing to reconcile.
		$breakdown = [];

		foreach ( $lines as $line ) {
			// A line that does not count is not part of the sum.
			if ( ! $line['input']->counts() ) {
				continue;
			}

			$totals = $line['totals'];

			$net      += $totals->net_total;
			$discount += $totals->discount_total;
			$tax      += $totals->tax_total;
			$gross    += $totals->gross_total;

			// A VAT invoice has to show what was charged at each rate, so the
			// rate is the key rather than the name somebody typed beside it.
			$rate = self::number( $line['input']->tax_rate, '0', self::RATE_SCALE );
			$key  = Decimal::round( $rate, 4 );

			if ( ! isset( $breakdown[ $key ] ) ) {
				$breakdown[ $key ] = [
					'name' => (string) ( $line['input']->tax_name ?? '' ),
					'rate' => $key,
					'net'  => 0,
					'tax'  => 0,
				];
			}

			$breakdown[ $key ]['net'] += $totals->net_total;
			$breakdown[ $key ]['tax'] += $totals->tax_total;
		}

		// Highest rate first, which is the order these are conventionally read.
		uksort(
			$breakdown,
			static fn( string $a, string $b ): int =>
				Decimal::to_minor( $b, self::RATE_SCALE ) <=> Decimal::to_minor( $a, self::RATE_SCALE )
		);

		return [
			'net'           => $net,
			'discount'      => $discount,
			'tax'           => $tax,
			'gross'         => $gross,
			'tax_breakdown' => array_values( $breakdown ),
		];
	}

	/**
	 * What comes off this line.
	 */
	private static function discount( LineInput $line, Money $subtotal ): Money {
		/*
		 * Toward nought, on a credit line as on a charge. A fixed discount
		 * was always added to the reduction, so £10 off a £100 credit made
		 * it £110; and a percentage below nought raised the price.
		 */
		if ( $line->has_percentage_discount() ) {
			$percent = self::number( $line->discount_percent, '0', self::RATE_SCALE );
			$scaled  = Decimal::to_minor( $percent, self::RATE_SCALE );

			$percent = $scaled < 0 ? '0' : ( $scaled > 100 * 10 ** self::RATE_SCALE ? '100' : $percent );

			return $subtotal->percentage( $percent );
		}

		if ( $line->has_fixed_discount() ) {
			return new Money( $subtotal->minor < 0 ? -abs( $line->discount_amount ) : abs( $line->discount_amount ), $subtotal->currency );
		}

		return Money::zero( $subtotal->currency );
	}

	/**
	 * A decimal string, or the fallback when somebody left the field alone,
	 * held to the places its column keeps.
	 *
	 * Rounded before any arithmetic, as the database will round it. A
	 * quantity of 2.33335 at £250 came to £583.34 on the first save, from
	 * all five places, and to £583.35 on every later one, from the 2.3334
	 * that was stored — and the invoice raised from it was a penny out from
	 * what the client had been shown.
	 */
	public static function number( string $value, string $fallback, int $scale ): string {
		$value = trim( $value );

		if ( '' === $value ) {
			return $fallback;
		}

		$value = Decimal::is_valid( $value ) ? $value : Money::normalise_number( $value, '.' );

		return null === $value ? $fallback : Decimal::round( $value, $scale );
	}
}
