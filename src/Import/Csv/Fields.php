<?php
/**
 * What a column of a CSV can be matched to, and the guess at which is which.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Import\Csv;

use PoliteReminder\Support\Words;

defined( 'ABSPATH' ) || exit;

/**
 * One file a kind of record — clients, estimates, invoices, payments — the
 * same four Export writes. Each kind has fields; a field is matched to one
 * column of the file, or to none.
 *
 * The guess goes by what programs call their columns. Each field lists the
 * names it is known by, most telling first; a heading is compared with them
 * once its case, spaces and punctuation are taken out, so "Invoice No.",
 * "InvoiceNo" and "invoice_no" are one name. A column is given to one field
 * only, and the fields are asked in order, so "Total" goes to the document's
 * total before a line's amount can take it.
 *
 * The guess is only where the matching screen starts. Whoever is importing
 * sees every field and the column chosen for it, and changes what is wrong.
 */
final class Fields {

	public const CLIENTS   = 'clients';
	public const ESTIMATES = 'estimates';
	public const INVOICES  = 'invoices';
	public const PAYMENTS  = 'payments';

	public const KINDS = [ self::CLIENTS, self::ESTIMATES, self::INVOICES, self::PAYMENTS ];

	/**
	 * The fields of a kind, in the order they are listed and guessed.
	 *
	 * @return array<string, array{label: string, group: string, required: bool, known: list<string>}>
	 */
	public static function of( string $kind ): array {
		$fields = match ( $kind ) {
			self::CLIENTS  => self::client( '' ),
			self::PAYMENTS => self::payment(),
			default        => array_merge( self::document( $kind ), self::client( 'client_' ), self::lines(), self::totals( $kind ) ),
		};

		// A field with nothing said about it is not required.
		return array_map( static fn( array $field ): array => $field + [ 'required' => false ], $fields );
	}

	/**
	 * Which column each field is, going by the headings.
	 *
	 * @param list<string> $headers
	 * @return array<string, int> Field => the column's place in the file. A field with no column is left out.
	 */
	public static function guess( string $kind, array $headers ): array {
		$plain = array_map( [ self::class, 'plain' ], $headers );
		$taken = [];
		$found = [];

		$fields = self::of( $kind );

		foreach ( $fields as $field => $about ) {
			foreach ( $about['known'] as $name ) {
				$column = array_search( self::plain( $name ), $plain, true );

				if ( false !== $column && ! isset( $taken[ $column ] ) ) {
					$found[ $field ]  = (int) $column;
					$taken[ $column ] = true;

					break;
				}
			}
		}

		/*
		 * Then the same names with what they are about said in front, which
		 * is how some programs head every column: "Invoice Due Date", "Item
		 * Quantity", "ItemAmount", "Payment Transaction Reference", "Client
		 * Phone". Only after every plain name has had its turn, and only the
		 * words that belong to the field's own kind — "Item Notes" is a
		 * line's, never the document's notes.
		 */
		foreach ( $fields as $field => $about ) {
			if ( isset( $found[ $field ] ) ) {
				continue;
			}

			foreach ( $about['known'] as $name ) {
				foreach ( self::said_in_front( $kind, $field ) as $front ) {
					$column = array_search( $front . self::plain( $name ), $plain, true );

					if ( false !== $column && ! isset( $taken[ $column ] ) ) {
						$found[ $field ]  = (int) $column;
						$taken[ $column ] = true;

						continue 3;
					}
				}
			}
		}

		return $found;
	}

	/**
	 * The words a program may put in front of a field's heading: what the
	 * field belongs to.
	 *
	 * @return list<string>
	 */
	private static function said_in_front( string $kind, string $field ): array {
		if ( self::PAYMENTS === $kind ) {
			// Not the invoice it pays: "Payment Number" is the payment's own number, and would tie it to the wrong invoice or to none.
			return 'invoice' === $field ? [] : [ 'payment' ];
		}

		if ( self::CLIENTS === $kind || str_starts_with( $field, 'client_' ) ) {
			return [ 'client', 'customer', 'contact', 'billing' ];
		}

		return isset( self::lines()[ $field ] )
			? [ 'item', 'line', 'lineitem', 'product' ]
			: [ 'invoice', 'quote', 'estimate', 'document' ];
	}

	/**
	 * The required fields a matching leaves without a column.
	 *
	 * @param array<string, int> $map
	 * @return list<string> Their labels.
	 */
	public static function missing( string $kind, array $map ): array {
		$missing = [];

		foreach ( self::of( $kind ) as $field => $about ) {
			if ( $about['required'] && ! isset( $map[ $field ] ) ) {
				$missing[] = $about['label'];
			}
		}

		return $missing;
	}

	/** A heading with only its letters and digits, lower case. */
	private static function plain( string $heading ): string {
		return (string) preg_replace( '/[^a-z0-9]+/', '', strtolower( $heading ) );
	}

	/**
	 * A client: a file of its own, or the columns about the client on each
	 * row of a file of documents (where every field's key has a prefix, and
	 * the headings programs use have "customer" or "billing" in front).
	 *
	 * @return array<string, array{label: string, group: string, required?: bool, known: list<string>}>
	 */
	private static function client( string $prefix ): array {
		$group = __( 'Client', 'polite-reminder' );
		$own   = '' === $prefix;

		return [
			$prefix . 'name'         => [
				'label'    => $own ? __( 'Name', 'polite-reminder' ) : __( 'Client name', 'polite-reminder' ),
				'group'    => $group,
				'required' => true,
				'known'    => $own
					? [ 'Name', 'Client name', 'Client', 'Display name', 'Company', 'Company name', 'Customer', 'Customer name', 'Organisation', 'Organization', 'Business name', 'Contact name' ]
					: [ 'Client', 'Client name', 'Customer', 'Customer name', 'Contact name', 'Company', 'Company name', 'Bill to', 'Organisation', 'Organization', 'Name' ],
			],
			$prefix . 'contact_name' => [
				'label' => __( 'Contact name', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Contact', 'Contact name', 'Primary contact', 'Attention', 'Attn', 'Full name', 'Contact person' ],
			],
			// A person in two columns, as most programs keep one: together they are the contact, and the client's name where it has no other.
			$prefix . 'first_name'   => [
				'label' => __( 'Contact first name', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'First name', 'Contact first name', 'Given name', 'Forename' ],
			],
			$prefix . 'last_name'    => [
				'label' => __( 'Contact last name', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Last name', 'Contact last name', 'Surname', 'Family name' ],
			],
			$prefix . 'email'        => [
				'label' => __( 'Email', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Email', 'Email address', 'E-mail', 'Client email', 'Customer email', 'Contact email', 'Billing email', 'Email ID' ],
			],
			$prefix . 'phone'        => [
				'label' => __( 'Phone', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Phone', 'Phone number', 'Telephone', 'Tel', 'Work phone', 'Billing phone', 'Mobile', 'Mobile phone' ],
			],
			$prefix . 'website'      => [
				'label' => __( 'Website', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Website', 'Web', 'URL', 'Web site' ],
			],
			$prefix . 'line1'        => [
				'label' => __( 'Address line 1', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Address line 1', 'Address 1', 'Address', 'Street', 'Street address', 'Billing address', 'Billing address line 1', 'Billing street', 'PO address line 1', 'Address1' ],
			],
			$prefix . 'line2'        => [
				'label' => __( 'Address line 2', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Address line 2', 'Address 2', 'Billing address line 2', 'PO address line 2', 'Address2', 'Street 2', 'Street2', 'Billing street2', 'Apt/Suite', 'Billing apt/suite' ],
			],
			$prefix . 'city'         => [
				'label' => __( 'Town or city', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'City', 'Town', 'Town or city', 'Billing city', 'PO city' ],
			],
			$prefix . 'region'       => [
				'label' => __( 'County or state', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'State', 'County', 'Region', 'Province', 'County or state', 'Billing state', 'PO region', 'Province/State', 'State/Province', 'Billing state/province' ],
			],
			$prefix . 'postcode'     => [
				'label' => __( 'Postcode', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Postcode', 'Post code', 'Postal code', 'Zip', 'Zip code', 'Billing zip', 'Billing postcode', 'PO postal code', 'Billing postal code', 'Billing code', 'Postal code/Zip code', 'Zip/Postal code' ],
			],
			$prefix . 'country'      => [
				'label' => __( 'Country', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Country', 'Billing country', 'PO country', 'Country code' ],
			],
			$prefix . 'tax_number'   => [
				'label' => __( 'Tax number', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Tax number', 'VAT number', 'VAT no', 'VAT ID', 'Tax ID', 'VAT', 'ABN', 'GST number', 'EIN', 'Tax registration number' ],
			],
		];
	}

	/** @return array<string, array{label: string, group: string, required?: bool, known: list<string>}> */
	private static function document( string $kind ): array {
		$estimate = self::ESTIMATES === $kind;
		$noun     = $estimate ? Words::singular() : Words::invoice();
		$group    = $noun;

		$fields = [
			'number'     => [
				'label'    => __( 'Number', 'polite-reminder' ),
				'group'    => $group,
				'required' => true,
				'known'    => $estimate
					? [ 'Estimate number', 'Estimate no', 'Estimate #', 'Quote number', 'Quote no', 'Quote #', 'Quotation number', 'Proposal number', 'Number', 'No', 'Estimate', 'Quote', 'Doc number', 'Document number', 'Num' ]
					: [ 'Invoice number', 'Invoice no', 'Invoice #', 'Number', 'No', 'Invoice', 'Invoice ID', 'Doc number', 'Document number', 'Num' ],
			],
			'issue_date' => [
				'label' => __( 'Date', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Date', 'Invoice date', 'Issue date', 'Estimate date', 'Quote date', 'Date issued', 'Issued', 'Created', 'Created date', 'Txn date' ],
			],
		];

		if ( $estimate ) {
			$fields['valid_until'] = [
				'label' => __( 'Valid until', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Valid until', 'Expiry date', 'Expiry', 'Expires', 'Expiration date', 'Valid to', 'Due date' ],
			];
		} else {
			$fields['due_date'] = [
				'label' => __( 'Due date', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Due date', 'Due', 'Payment due', 'Date due', 'Due on' ],
			];
		}

		return $fields + [
			'status'    => [
				'label' => __( 'Status', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Status', 'State', 'Invoice status', 'Estimate status', 'Quote status' ],
			],
			'currency'  => [
				'label' => __( 'Currency', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Currency', 'Currency code' ],
			],
			'reference' => [
				'label' => __( 'Reference', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Reference', 'PO number', 'PO', 'Purchase order', 'Customer reference', 'Your reference', 'Ref' ],
			],
			'subject'   => [
				'label' => __( 'Subject', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Subject', 'Title', 'Summary' ],
			],
			'notes'     => [
				'label' => __( 'Notes', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Notes', 'Note', 'Memo', 'Message', 'Customer notes', 'Comments', 'Customer memo', 'Public notes' ],
			],
			'terms'     => [
				'label' => __( 'Terms', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Terms', 'Terms and conditions', 'Payment terms' ],
			],
		];
	}

	/** @return array<string, array{label: string, group: string, known: list<string>}> */
	private static function lines(): array {
		$group = __( 'Lines', 'polite-reminder' );

		return [
			// What is sold, where a program names it apart from describing it: the name leads the line, and stands for it alone.
			'item_name'        => [
				'label' => __( 'Item name', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Item name', 'Item', 'Product', 'Service', 'Product/Service', 'Product name', 'Line item' ],
			],
			'description'      => [
				'label' => __( 'Description', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Description', 'Item description', 'Line description', 'Item desc', 'Item notes', 'Details' ],
			],
			'quantity'         => [
				'label' => __( 'Quantity', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Quantity', 'Qty', 'Hours', 'Units' ],
			],
			'unit_rate'        => [
				'label' => __( 'Unit price', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Unit price', 'Unit amount', 'Rate', 'Price', 'Unit cost', 'Unit rate', 'Item price', 'Item rate', 'Cost' ],
			],
			'discount_percent' => [
				'label' => __( 'Discount %', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Discount %', 'Discount percent', 'Discount percentage', 'Discount', 'Line discount', 'Discount rate' ],
			],
			'tax_rate'         => [
				'label' => __( 'Tax rate %', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Tax rate', 'Tax %', 'VAT rate', 'VAT %', 'Tax percent', 'Tax percentage', 'GST rate', 'Tax rate 1', 'Tax 1 rate' ],
			],
			'tax_name'         => [
				'label' => __( 'Tax name', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Tax name', 'Tax type', 'Tax code', 'VAT code', 'Tax name 1', 'Tax 1 type', 'Tax 1 name' ],
			],
			// The tax on the line in money, for a file that gives no rate: the rate is worked back from it.
			'tax_amount'       => [
				'label' => __( 'Tax amount', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Tax amount', 'Line tax', 'Line tax amount', 'VAT amount', 'GST amount', 'Tax 1 amount', 'Item tax amount', 'Item tax' ],
			],
			'line_amount'      => [
				'label' => __( 'Line amount', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Line amount', 'Line total', 'Net', 'Net amount', 'Amount', 'Item total' ],
			],
		];
	}

	/** @return array<string, array{label: string, group: string, known: list<string>}> */
	private static function totals( string $kind ): array {
		$group = __( 'Totals', 'polite-reminder' );

		$fields = [
			// A figure on the document for getting it there: a line of its own once it is here.
			'shipping' => [
				'label' => __( 'Shipping', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Shipping', 'Shipping charge', 'Shipping amount', 'Shipping cost', 'Shipping total', 'Delivery', 'Delivery charge', 'Postage', 'Postage and packing', 'Freight', 'Carriage' ],
			],
			'total'    => [
				'label' => __( 'Total', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Total', 'Invoice total', 'Estimate total', 'Quote total', 'Total amount', 'Grand total', 'Gross', 'Gross total', 'Total inc tax', 'Total incl tax', 'Amount' ],
			],
		];

		if ( self::INVOICES === $kind ) {
			$fields['amount_paid'] = [
				'label' => __( 'Amount paid', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Amount paid', 'Paid', 'Paid amount', 'Total paid', 'Payments', 'Paid to date' ],
			];
		}

		return $fields;
	}

	/** @return array<string, array{label: string, group: string, required?: bool, known: list<string>}> */
	private static function payment(): array {
		$group = __( 'Payment', 'polite-reminder' );

		return [
			'invoice'   => [
				'label'    => __( 'Invoice number', 'polite-reminder' ),
				'group'    => $group,
				'required' => true,
				'known'    => [ 'Invoice number', 'Invoice no', 'Invoice #', 'Invoice', 'Invoice ID', 'Applied to', 'Applied to invoice', 'Document number', 'Number' ],
			],
			'amount'    => [
				'label'    => __( 'Amount', 'polite-reminder' ),
				'group'    => $group,
				'required' => true,
				'known'    => [ 'Amount', 'Payment amount', 'Amount paid', 'Paid', 'Total', 'Amount received' ],
			],
			'date'      => [
				'label' => __( 'Date', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Date', 'Payment date', 'Paid on', 'Date paid', 'Paid date', 'Received', 'Date received' ],
			],
			'method'    => [
				'label' => __( 'Method', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Method', 'Payment method', 'Payment type', 'Type', 'Paid by', 'Gateway' ],
			],
			'reference' => [
				'label' => __( 'Reference', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Reference', 'Transaction ID', 'Transaction reference', 'Ref', 'Cheque number', 'Check number', 'Payment reference', 'Payment ID' ],
			],
			'note'      => [
				'label' => __( 'Note', 'polite-reminder' ),
				'group' => $group,
				'known' => [ 'Note', 'Notes', 'Memo', 'Description', 'Comments' ],
			],
		];
	}
}
