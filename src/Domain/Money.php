<?php
/**
 * An amount of money.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Domain;

use PoliteReminder\Support\Settings;

use InvalidArgumentException;
use RuntimeException;
use PoliteReminder\Support\Decimal;

defined( 'ABSPATH' ) || exit;

/**
 * A whole number of minor units, and the currency they are in.
 *
 * Never a float. 0.1 + 0.2 is not 0.3 in binary floating point, and an invoice
 * a penny out is a support ticket that costs more than this class did.
 *
 * The currency travels with the amount because a bare integer says nothing:
 * 1250 is twelve pounds fifty, or twelve hundred and fifty yen, and adding one
 * to the other has to be an error rather than an answer.
 */
final class Money {

	public function __construct(
		public readonly int $minor,
		public readonly string $currency,
	) {}

	/**
	 * How many minor units make one major unit, as a power of ten.
	 *
	 * Two for most of the world, none for yen, three for the Gulf dinars. The
	 * list is short because it only needs the ones that are not two — but it
	 * is filterable, because a plugin has no business telling somebody their
	 * own currency does not exist.
	 */
	public static function exponent( string $currency ): int {
		$currency = strtoupper( trim( $currency ) );

		$exceptions = [
			'BIF' => 0, 'CLP' => 0, 'DJF' => 0, 'GNF' => 0, 'ISK' => 0,
			'JPY' => 0, 'KMF' => 0, 'KRW' => 0, 'PYG' => 0, 'RWF' => 0,
			'UGX' => 0, 'UYI' => 0, 'VND' => 0, 'VUV' => 0, 'XAF' => 0,
			'XOF' => 0, 'XPF' => 0,
			'BHD' => 3, 'IQD' => 3, 'JOD' => 3, 'KWD' => 3, 'LYD' => 3,
			'OMR' => 3, 'TND' => 3,
		];

		/**
		 * Filters how many decimal places a currency has.
		 *
		 * @param int    $exponent Decimal places.
		 * @param string $currency ISO 4217 code.
		 */
		return (int) apply_filters(
			'polite_reminder_currency_exponent',
			$exceptions[ $currency ] ?? 2,
			$currency
		);
	}

	public static function zero( string $currency ): self {
		return new self( 0, $currency );
	}

	/**
	 * Parse what somebody typed into a money field.
	 *
	 * Deliberately strict about separators rather than clever. "1,234" is a
	 * thousand and something in Britain and one and a bit in Germany, and
	 * guessing wrong by a factor of a thousand on an invoice is not a mistake
	 * worth risking to save a keystroke. See normalise_number() for the rule.
	 *
	 * `$decimal` is the decimal mark to read by: the site's own when null,
	 * '.' for a figure a machine wrote (a provider's API, a stored value).
	 */
	public static function parse( string $input, string $currency, ?string $decimal = null ): self {
		$value = self::normalise_number( $input, $decimal );

		if ( null === $value ) {
			throw new InvalidArgumentException( sprintf( '"%s" is not an amount.', esc_html( $input ) ) );
		}

		return new self( Decimal::to_minor( $value, self::exponent( $currency ) ), $currency );
	}

	/**
	 * The same parsing, without the exception, for validating a form field.
	 */
	public static function try_parse( string $input, string $currency, ?string $decimal = null ): ?self {
		try {
			return self::parse( $input, $currency, $decimal );
		} catch ( InvalidArgumentException $e ) {
			return null;
		}
	}

	/**
	 * The decimal mark this site writes numbers with: the one set on
	 * Localisation, or the locale's.
	 */
	public static function decimal_mark(): string {
		$decimal  = Settings::decimal_separator();
		$thousand = Settings::thousand_separator();

		if ( '' !== $decimal || '' !== $thousand ) {
			return '' !== $decimal ? $decimal : '.';
		}

		return (string) ( $GLOBALS['wp_locale']->number_format['decimal_point'] ?? '.' );
	}

	/**
	 * Turn typed input into a plain decimal string, or null if it is not one.
	 *
	 * The rule, which assets/js/document-lines.js follows exactly:
	 *
	 * - Both '.' and ',' present: the rightmost is the decimal point and the
	 *   other is grouping. "1.234,56" and "1,234.56" are both 1234.56.
	 * - One of them, more than once: grouping, if it groups in threes.
	 *   "1,234,567" is 1234567.
	 * - One of them, once, before exactly three digits with a figure in
	 *   front ("1.500", "1,500"): ambiguous between fifteen hundred and one
	 *   and a half. Read as a decimal point when it is the site's own
	 *   decimal mark; refused otherwise. "1.500" was read as 1.5 on every
	 *   site, including those that write fifteen hundred that way.
	 * - Otherwise once: a decimal point. "1,5" is 1.5 anywhere.
	 */
	public static function normalise_number( string $input, ?string $decimal = null ): ?string {
		$value = trim( $input );

		// Currency symbols and spaces between digits are noise, not meaning.
		$value = preg_replace( '/[\p{Sc}\s\x{00A0}]/u', '', $value ) ?? '';

		if ( '' === $value ) {
			return null;
		}

		$negative = str_starts_with( $value, '-' ) || ( str_starts_with( $value, '(' ) && str_ends_with( $value, ')' ) );
		$value    = trim( $value, '-()' );
		$value    = str_replace( '_', '', $value );
		$mark     = $decimal ?? self::decimal_mark();

		$dots   = substr_count( $value, '.' );
		$commas = substr_count( $value, ',' );

		if ( $dots > 0 && $commas > 0 ) {
			$point = strrpos( $value, '.' ) > strrpos( $value, ',' ) ? '.' : ',';
			$value = str_replace( '.' === $point ? ',' : '.', '', $value );
			$value = str_replace( $point, '.', $value );
		} elseif ( $dots + $commas > 1 ) {
			$sign = $dots > 0 ? '.' : ',';

			if ( 1 !== preg_match( '/^[1-9]\d{0,2}(' . preg_quote( $sign, '/' ) . '\d{3})+$/', $value ) ) {
				return null;
			}

			$value = str_replace( $sign, '', $value );
		} elseif ( $dots + $commas === 1 ) {
			$sign = $dots > 0 ? '.' : ',';

			if ( $sign !== $mark && 1 === preg_match( '/^[1-9]\d{0,2}' . preg_quote( $sign, '/' ) . '\d{3}$/', $value ) ) {
				return null;
			}

			$value = str_replace( $sign, '.', $value );
		}

		if ( ! Decimal::is_valid( $value ) ) {
			return null;
		}

		return $negative ? '-' . ltrim( $value, '-' ) : $value;
	}

	public function plus( self $other ): self {
		$this->assert_same_currency( $other );

		return new self( self::exact( $this->minor + $other->minor ), $this->currency );
	}

	public function minus( self $other ): self {
		$this->assert_same_currency( $other );

		return new self( self::exact( $this->minor - $other->minor ), $this->currency );
	}

	/**
	 * A sum that is still a whole number of minor units.
	 *
	 * Past PHP_INT_MAX an integer addition silently becomes a float, which is
	 * precisely the silent penny this class exists to prevent. Refusing is the
	 * honest answer; the amounts involved are far past any real invoice.
	 *
	 * @param int|float $sum The result of arithmetic that may have overflowed.
	 */
	private static function exact( int|float $sum ): int {
		if ( is_float( $sum ) ) {
			throw new RuntimeException( 'That amount is too large to hold exactly.' );
		}

		return $sum;
	}

	public function negated(): self {
		return new self( -$this->minor, $this->currency );
	}

	public function is_zero(): bool {
		return 0 === $this->minor;
	}

	public function is_negative(): bool {
		return $this->minor < 0;
	}

	public function equals( self $other ): bool {
		return $this->minor === $other->minor && $this->same_currency( $other );
	}

	/**
	 * Apply a percentage, rounding once, at the end.
	 */
	public function percentage( string $percent ): self {
		$exponent = self::exponent( $this->currency );
		$major    = Decimal::multiply_by_power_of_ten( (string) $this->minor, -$exponent );
		$applied  = Decimal::multiply_by_power_of_ten( Decimal::multiply( $major, $percent ), -2 );

		return new self( Decimal::to_minor( $applied, $exponent ), $this->currency );
	}

	/**
	 * The amount as a plain decimal string — for storage and for machines.
	 */
	public function amount(): string {
		return Decimal::multiply_by_power_of_ten( (string) $this->minor, -self::exponent( $this->currency ) );
	}

	/**
	 * Every answer needed to write an amount down, resolved once.
	 *
	 * Each localisation setting is empty until somebody fills it in, and an
	 * empty one means "whatever this currency and this locale already said" —
	 * so a site that has never opened Localisation formats exactly as it did
	 * before the page existed.
	 *
	 * This is public because format() is not the only thing that writes an
	 * amount. The line editor redraws its totals as you type, in JavaScript,
	 * and it used to work its own answers out from the currency and the
	 * locale — so a site that set a symbol or a separator got one format
	 * while typing and a different one on the document it saved.
	 *
	 * @return array{exponent: int, scale: int, symbol: string, symbol_after: bool, decimal: string, thousands: string}
	 */
	public static function formatting( string $currency ): array {
		$places = Settings::currency_decimals();
		$own    = Settings::currency_symbol();

		$decimal  = Settings::decimal_separator();
		$thousand = Settings::thousand_separator();

		/*
		 * The locale is the right answer until somebody says otherwise, and
		 * only WordPress knows what it is.
		 *
		 * The two separators are decided together, because an empty field
		 * means two different things depending on its neighbour. Both empty
		 * is a site that never opened the page, and the locale answers. One
		 * of them filled in makes the other one's emptiness deliberate — a
		 * cleared thousands separator means no grouping, which is a real
		 * answer and not the absence of one.
		 */
		$locale = $GLOBALS['wp_locale']->number_format ?? [];
		$asked  = '' !== $decimal || '' !== $thousand;

		return [
			// How many places an amount is *stored* to, which the currency
			// alone decides — the setting below changes what is shown, never
			// what is held.
			'scale'        => self::exponent( $currency ),
			'exponent'     => null === $places ? self::exponent( $currency ) : $places,
			'symbol'       => '' !== $own ? $own : self::symbol( $currency ),
			'symbol_after' => Settings::symbol_after(),
			'decimal'      => $asked ? ( '' !== $decimal ? $decimal : '.' ) : (string) ( $locale['decimal_point'] ?? '.' ),
			'thousands'    => $asked ? $thousand : (string) ( $locale['thousands_sep'] ?? ',' ),
		];
	}

	public function format( bool $with_symbol = true ): string {
		$how = self::formatting( $this->currency );

		$number = number_format(
			abs( $this->minor ) / ( 10 ** $how['scale'] ),
			$how['exponent'],
			$how['decimal'],
			$how['thousands']
		);

		$sign = $this->is_negative() ? '-' : '';

		if ( ! $with_symbol ) {
			return $sign . $number;
		}

		/*
		 * The sign leads whichever side the symbol is on. "-€5.00" and
		 * "-5,00 €" are both read as a negative; "€-5.00" is read as a typo.
		 *
		 * A trailing symbol is spaced off the figure, which is what every
		 * locale that puts it there does — and a trailing space cannot be
		 * typed into the setting, because the field is trimmed on save.
		 */
		return $how['symbol_after']
			? $sign . $number . ' ' . $how['symbol']
			: $sign . $how['symbol'] . $number;
	}

	/**
	 * The symbol for a currency, falling back to the code itself.
	 *
	 * A code in front of a number is never wrong, only plain. Inventing a
	 * symbol for a currency we do not know would be.
	 */
	public static function symbol( string $currency ): string {
		$currency = strtoupper( trim( $currency ) );

		$symbols = [
			'GBP' => '£', 'USD' => '$', 'EUR' => '€', 'JPY' => '¥',
			'AUD' => 'A$', 'CAD' => 'C$', 'NZD' => 'NZ$', 'CHF' => 'CHF ',
			'SEK' => 'kr ', 'NOK' => 'kr ', 'DKK' => 'kr ', 'PLN' => 'zł ',
			'INR' => '₹', 'ZAR' => 'R', 'BRL' => 'R$', 'MXN' => 'MX$',
		];

		/**
		 * Filters the symbol shown in front of an amount.
		 *
		 * @param string $symbol   The symbol, or the code and a space.
		 * @param string $currency ISO 4217 code.
		 */
		return (string) apply_filters(
			'polite_reminder_currency_symbol',
			$symbols[ $currency ] ?? $currency . ' ',
			$currency
		);
	}

	private function same_currency( self $other ): bool {
		return strtoupper( $this->currency ) === strtoupper( $other->currency );
	}

	private function assert_same_currency( self $other ): void {
		if ( ! $this->same_currency( $other ) ) {
			throw new InvalidArgumentException(
				sprintf( 'Cannot combine %s with %s.', esc_html( $this->currency ), esc_html( $other->currency ) )
			);
		}
	}
}
