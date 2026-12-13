<?php
/**
 * Where the business is, and what follows from it before anybody has said.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Support;

defined( 'ABSPATH' ) || exit;

/**
 * What a new install starts out assuming.
 *
 * It used to assume Britain: pounds, A4, the day before the month. Right for
 * the business this was written for and wrong for nearly everybody else who
 * installs it, and the first screen a stranger sees is the one that shows
 * it. A site already says where it is — the country on Company Info once
 * that is filled in, and before then the language WordPress was installed
 * in — so the starting answers are read from that. They are only ever
 * starting answers: each is a setting, and a stored setting wins.
 */
final class Region {

	/**
	 * Countries whose offices print on US Letter, from Unicode's own list
	 * (CLDR's paper-size data). Everywhere else it is A4.
	 */
	private const LETTER = [ 'BZ', 'CA', 'CL', 'CO', 'CR', 'GT', 'MX', 'NI', 'PA', 'PH', 'PR', 'SV', 'US', 'VE' ];

	/**
	 * A language WordPress names without a country, where one country is
	 * plainly meant. Arabic, Esperanto and the like are left out: there is
	 * no one answer, and no answer is better than a wrong one.
	 */
	private const LANGUAGES = [
		'af' => 'ZA', 'az' => 'AZ', 'ca' => 'ES', 'cy' => 'GB', 'el' => 'GR', 'et' => 'EE', 'eu' => 'ES',
		'fi' => 'FI', 'gd' => 'GB', 'hr' => 'HR', 'hy' => 'AM', 'ja' => 'JP', 'kk' => 'KZ', 'km' => 'KH',
		'lo' => 'LA', 'lv' => 'LV', 'mn' => 'MN', 'sq' => 'AL', 'th' => 'TH', 'tl' => 'PH', 'uk' => 'UA',
		'ur' => 'PK', 'vi' => 'VN',
	];

	/**
	 * The currency of each country, by ISO 4217, grouped by currency where
	 * several countries share one.
	 */
	private const SHARED = [
		'EUR' => 'AD AT AX BE BG BL CY DE EE ES FI FR GF GP GR HR IE IT LT LU LV MC ME MF MQ MT NL PM PT RE SI SK SM TF VA XK YT',
		'USD' => 'AS BQ EC FM GU IO MH MP PA PR PW SV TC TL UM US VG VI ZW',
		'GBP' => 'GB GG GS IM JE',
		'AUD' => 'AU CC CX HM KI NF NR TV',
		'NZD' => 'CK NU NZ PN TK',
		'CHF' => 'CH LI',
		'DKK' => 'DK FO GL',
		'NOK' => 'BV NO SJ',
		'XOF' => 'BF BJ CI GW ML NE SN TG',
		'XAF' => 'CF CG CM GA GQ TD',
		'XCD' => 'AG AI DM GD KN LC MS VC',
		'XPF' => 'NC PF WF',
		'ILS' => 'IL PS',
		'MAD' => 'EH MA',
		'XCG' => 'CW SX',
	];

	private const OWN = [
		'AE' => 'AED', 'AF' => 'AFN', 'AL' => 'ALL', 'AM' => 'AMD', 'AO' => 'AOA', 'AR' => 'ARS', 'AW' => 'AWG',
		'AZ' => 'AZN', 'BA' => 'BAM', 'BB' => 'BBD', 'BD' => 'BDT', 'BH' => 'BHD', 'BI' => 'BIF', 'BM' => 'BMD',
		'BN' => 'BND', 'BO' => 'BOB', 'BR' => 'BRL', 'BS' => 'BSD', 'BT' => 'BTN', 'BW' => 'BWP', 'BY' => 'BYN',
		'BZ' => 'BZD', 'CA' => 'CAD', 'CD' => 'CDF', 'CL' => 'CLP', 'CN' => 'CNY', 'CO' => 'COP', 'CR' => 'CRC',
		'CU' => 'CUP', 'CV' => 'CVE', 'CZ' => 'CZK', 'DJ' => 'DJF', 'DO' => 'DOP', 'DZ' => 'DZD', 'EG' => 'EGP',
		'ER' => 'ERN', 'ET' => 'ETB', 'FJ' => 'FJD', 'FK' => 'FKP', 'GE' => 'GEL', 'GH' => 'GHS', 'GI' => 'GIP',
		'GM' => 'GMD', 'GN' => 'GNF', 'GT' => 'GTQ', 'GY' => 'GYD', 'HK' => 'HKD', 'HN' => 'HNL', 'HT' => 'HTG',
		'HU' => 'HUF', 'ID' => 'IDR', 'IN' => 'INR', 'IQ' => 'IQD', 'IR' => 'IRR', 'IS' => 'ISK', 'JM' => 'JMD',
		'JO' => 'JOD', 'JP' => 'JPY', 'KE' => 'KES', 'KG' => 'KGS', 'KH' => 'KHR', 'KM' => 'KMF', 'KP' => 'KPW',
		'KR' => 'KRW', 'KW' => 'KWD', 'KY' => 'KYD', 'KZ' => 'KZT', 'LA' => 'LAK', 'LB' => 'LBP', 'LK' => 'LKR',
		'LR' => 'LRD', 'LS' => 'LSL', 'LY' => 'LYD', 'MD' => 'MDL', 'MG' => 'MGA', 'MK' => 'MKD', 'MM' => 'MMK',
		'MN' => 'MNT', 'MO' => 'MOP', 'MR' => 'MRU', 'MU' => 'MUR', 'MV' => 'MVR', 'MW' => 'MWK', 'MX' => 'MXN',
		'MY' => 'MYR', 'MZ' => 'MZN', 'NA' => 'NAD', 'NG' => 'NGN', 'NI' => 'NIO', 'NP' => 'NPR', 'OM' => 'OMR',
		'PE' => 'PEN', 'PG' => 'PGK', 'PH' => 'PHP', 'PK' => 'PKR', 'PL' => 'PLN', 'PY' => 'PYG', 'QA' => 'QAR',
		'RO' => 'RON', 'RS' => 'RSD', 'RU' => 'RUB', 'RW' => 'RWF', 'SA' => 'SAR', 'SB' => 'SBD', 'SC' => 'SCR',
		'SD' => 'SDG', 'SE' => 'SEK', 'SG' => 'SGD', 'SH' => 'SHP', 'SL' => 'SLE', 'SO' => 'SOS', 'SR' => 'SRD',
		'SS' => 'SSP', 'ST' => 'STN', 'SY' => 'SYP', 'SZ' => 'SZL', 'TH' => 'THB', 'TJ' => 'TJS', 'TM' => 'TMT',
		'TN' => 'TND', 'TO' => 'TOP', 'TR' => 'TRY', 'TT' => 'TTD', 'TW' => 'TWD', 'TZ' => 'TZS', 'UA' => 'UAH',
		'UG' => 'UGX', 'UY' => 'UYU', 'UZ' => 'UZS', 'VE' => 'VES', 'VN' => 'VND', 'VU' => 'VUV', 'WS' => 'WST',
		'YE' => 'YER', 'ZA' => 'ZAR', 'ZM' => 'ZMW',
	];

	/**
	 * The country the business is in, as far as the site has said: the one on
	 * Company Info, else the one its language belongs to, else nothing.
	 */
	public static function country(): string {
		$chosen = strtoupper( (string) Settings::get( 'business_country', '' ) );

		return '' !== $chosen ? $chosen : self::of_language( (string) get_locale() );
	}

	/**
	 * The country in a WordPress locale: "en_GB", "de_DE_formal", "ja".
	 */
	public static function of_language( string $locale ): string {
		if ( 1 === preg_match( '/^[a-z]{2,3}_([A-Z]{2})(?:_|$)/', $locale, $found ) ) {
			return $found[1];
		}

		return self::LANGUAGES[ strtolower( $locale ) ] ?? '';
	}

	/**
	 * The currency a country uses, or nothing where it is not known.
	 */
	public static function currency_of( string $country ): string {
		$country = strtoupper( $country );

		if ( isset( self::OWN[ $country ] ) ) {
			return self::OWN[ $country ];
		}

		foreach ( self::SHARED as $currency => $countries ) {
			if ( in_array( $country, explode( ' ', $countries ), true ) ) {
				return $currency;
			}
		}

		return '';
	}

	/**
	 * The currency a site starts in. Dollars where nothing says otherwise:
	 * WordPress itself starts in American English.
	 */
	public static function currency(): string {
		$currency = self::currency_of( self::country() );

		return '' !== $currency ? $currency : 'USD';
	}

	/** The line type "Labour", spelt as the site's country spells it. */
	public static function labour_word(): string {
		return 'US' === self::country() ? __( 'Labor', 'polite-reminder' ) : __( 'Labour', 'polite-reminder' );
	}

	/**
	 * What a sales tax is called where the business is, for the placeholder
	 * of a tax with no name yet. Where a country's own word is not known,
	 * "Tax".
	 */
	public static function tax_word(): string {
		$country = self::country();

		if ( 'US' === $country ) {
			return __( 'Sales tax', 'polite-reminder' );
		}

		if ( in_array( $country, [ 'AU', 'CA', 'IN', 'MY', 'NZ', 'SG' ], true ) ) {
			return __( 'GST', 'polite-reminder' );
		}

		if ( 'GB' === $country || 'EUR' === self::currency_of( $country ) || in_array( $country, [ 'AE', 'BG', 'CZ', 'DK', 'HU', 'PL', 'RO', 'SA', 'SE', 'ZA' ], true ) ) {
			return __( 'VAT', 'polite-reminder' );
		}

		return __( 'Tax', 'polite-reminder' );
	}

	/**
	 * The paper a site's documents start on: "letter" or "a4".
	 */
	public static function paper(): string {
		return in_array( self::country(), self::LETTER, true ) ? 'letter' : 'a4';
	}
}
