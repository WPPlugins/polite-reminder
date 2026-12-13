<?php
/**
 * A client's details, as fields.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin\View;

use PoliteReminder\Admin\FormState;
use PoliteReminder\Admin\Menu;
use PoliteReminder\Domain\Client;
use PoliteReminder\Domain\ClientMatch;
use PoliteReminder\Support\Countries;
use PoliteReminder\Support\PostalAddress;
use PoliteReminder\Support\Settings;
use PoliteReminder\Support\Html;

defined( 'ABSPATH' ) || exit;

/**
 * Who the client is, where they are and how they are billed, drawn the way
 * Settings draws the business's own details: a label over each field, one a
 * row, in two columns. The same names the save reads.
 *
 * A rejected save comes back with what was typed and what was wrong with it,
 * from FormState after the redirect.
 */
final class ClientFields {

	/**
	 * @param array<string, string>            $errors  Message keyed by field name.
	 * @param array<string, mixed>             $values  What was typed, when a save was rejected.
	 * @param array<int, array<string, mixed>> $matches Clients this looks like.
	 */
	public function __construct(
		private array $errors = [],
		private array $values = [],
		private array $matches = [],
	) {}

	/** What a redirected save left behind, if anything. */
	public static function stashed(): self {
		$stash = FormState::take();

		return new self( $stash['errors'], $stash['values'], $stash['matches'] );
	}

	/** What was typed into a field a refused save came back with: the note, somebody new. */
	public function typed( string $name ): string {
		return (string) ( $this->values[ $name ] ?? '' );
	}

	/**
	 * A list a refused save came back with — the People ticks — or null
	 * where the form was not refused.
	 *
	 * @return array<mixed>|null
	 */
	public function typed_list( string $name ): ?array {
		return isset( $this->values[ $name ] ) && is_array( $this->values[ $name ] ) ? $this->values[ $name ] : null;
	}

	/** What was wrong with a field outside these panels, such as somebody new on People. */
	public function error_for( string $name ): string {
		return $this->error( $name );
	}

	/**
	 * Above the panels: the clients this looks like, with the way past them.
	 * A fact about the whole record, so not beside any one field.
	 */
	public function notices(): void {
		if ( [] === $this->matches ) {
			return;
		}

		$certain = array_filter( $this->matches, static fn( array $m ): bool => ClientMatch::CERTAIN === ( $m['confidence'] ?? '' ) );

		printf(
			'<div class="notice notice-warning pr-duplicates"><p><strong>%s</strong></p><ul>',
			esc_html(
				[] !== $certain
					? _n( 'This is almost certainly a client you already have', 'This is almost certainly one of these clients', count( $certain ), 'polite-reminder' )
					: __( 'This may match an existing client', 'polite-reminder' )
			)
		);

		foreach ( $this->matches as $match ) {
			printf(
				'<li><a href="%1$s">%2$s</a> <span class="pr-muted">%3$s</span></li>',
				esc_url( add_query_arg( [ 'page' => Menu::SLUG . '-clients', 'client' => (int) $match['id'] ], admin_url( 'admin.php' ) ) ),
				esc_html( (string) $match['name'] ),
				esc_html(
					sprintf(
						/* translators: %s: a list of reasons, such as "the same email address". */
						__( 'Has %s.', 'polite-reminder' ),
						self::sentence_list( (array) ( $match['reasons'] ?? [] ) )
					)
				)
			);
		}

		printf(
			'</ul><p><label><input type="checkbox" name="allow_duplicate" value="1"> %s</label></p></div>',
			esc_html__( 'This is a different client. Save anyway', 'polite-reminder' )
		);
	}

	/** The Details panel: who and where on the left, how to reach them on the right. */
	public function details( Client $client ): void {
		echo '<div class="pr-columns"><table class="form-table pr-compact pr-stacked" role="presentation"><tbody>';

		$this->select(
			'type',
			__( 'Type', 'polite-reminder' ),
			[
				Client::TYPE_BUSINESS   => __( 'Business', 'polite-reminder' ),
				Client::TYPE_INDIVIDUAL => __( 'Individual', 'polite-reminder' ),
			],
			$client->type
		);
		$this->text(
			'name',
			$client->is_individual() ? __( 'Full name', 'polite-reminder' ) : __( 'Company name', 'polite-reminder' ),
			$client->name,
			[ 'required' => true, 'label_class' => 'pr-name-label' ]
		);
		$this->text( 'address_line1', __( 'Address line 1', 'polite-reminder' ), $client->address['line1'] ?? null );
		$this->text( 'address_line2', __( 'Address line 2', 'polite-reminder' ), $client->address['line2'] ?? null );
		$this->text( 'address_city', __( 'City', 'polite-reminder' ), $client->address['city'] ?? null );
		// A new client is most often in the business's own country.
		$country = null === $client->id && '' === (string) ( $client->address['country'] ?? '' )
			? (string) Settings::get( 'business_country', '' )
			: (string) ( $client->address['country'] ?? '' );

		// Named for the client's country, as Company Info's are, and renamed as it changes (D26).
		$shown = (string) $this->value( 'address_country', $country );

		$this->text( 'address_region', PostalAddress::region_label( $shown ), $client->address['region'] ?? null );
		$this->text( 'address_postcode', PostalAddress::postcode_label( $shown ), $client->address['postcode'] ?? null );
		$this->select(
			'address_country',
			__( 'Country', 'polite-reminder' ),
			[ '' => __( '— Select —', 'polite-reminder' ) ] + Countries::all(),
			$country,
			[ 'pr-address-labels' => (string) wp_json_encode( PostalAddress::labels() ) ]
		);

		echo '</tbody></table><table class="form-table pr-compact pr-stacked" role="presentation"><tbody>';

		$this->text( 'contact_name', __( 'Contact name', 'polite-reminder' ), $client->contact_name, [ 'row_class' => 'pr-business-only' ] );
		$this->text( 'email', __( 'Email', 'polite-reminder' ), $client->email, [ 'type' => 'email' ] );
		$this->text( 'phone', __( 'Phone', 'polite-reminder' ), $client->phone, [ 'type' => 'tel' ] );
		$this->text( 'website', __( 'Website', 'polite-reminder' ), $client->website, [ 'type' => 'url' ] );

		echo '</tbody></table></div>';
	}

	/** The Billing panel, on the same columns as Details. */
	public function billing( Client $client ): void {
		echo '<div class="pr-columns"><table class="form-table pr-compact pr-stacked" role="presentation"><tbody>';

		$this->text( 'tax_number', __( 'Tax number', 'polite-reminder' ), $client->tax_number );
		$this->text(
			'payment_terms',
			__( 'Payment terms (days)', 'polite-reminder' ),
			null === $client->payment_terms ? null : (string) $client->payment_terms,
			[ 'type' => 'number', 'placeholder' => (string) Settings::payment_terms() ]
		);

		/**
		 * Fires at the foot of the client's billing rows: where an add-on
		 * puts a row of its own.
		 *
		 * @param Client $client The client being edited.
		 */
		do_action( 'polite_reminder_client_billing_rows', $client );

		echo '</tbody></table></div>';
	}

	/**
	 * "a, b and c" — a list someone can read rather than parse.
	 *
	 * @param string[] $items
	 */
	public static function sentence_list( array $items ): string {
		$items = array_values( array_filter( array_map( 'strval', $items ) ) );

		if ( count( $items ) < 2 ) {
			return (string) ( $items[0] ?? '' );
		}

		$last = array_pop( $items );

		return sprintf(
			/* translators: 1: all but the last item, comma separated. 2: the last item. */
			__( '%1$s and %2$s', 'polite-reminder' ),
			implode( __( ', ', 'polite-reminder' ), $items ),
			$last
		);
	}

	/* ---------------------------------------------------------------------
	 * Fields
	 * ------------------------------------------------------------------ */

	/** What was typed if a save was rejected, otherwise what is stored. */
	private function value( string $name, ?string $stored ): ?string {
		if ( [] === $this->values ) {
			return $stored;
		}

		return isset( $this->values[ $name ] ) ? (string) $this->values[ $name ] : null;
	}

	private function error( string $name ): string {
		return isset( $this->errors[ $name ] )
			? sprintf( '<p class="pr-error" id="pr-%1$s-error">%2$s</p>', esc_attr( $name ), esc_html( $this->errors[ $name ] ) )
			: '';
	}

	/**
	 * @param array{required?: bool, type?: string, row_class?: string, label_class?: string, placeholder?: string} $opts
	 */
	private function text( string $name, string $label, ?string $stored, array $opts = [] ): void {
		$error   = isset( $this->errors[ $name ] );
		$classes = array_filter( [ $opts['row_class'] ?? '', $error ? 'pr-has-error' : '' ] );

		/*
		 * type=text when a value was rejected, whatever the field claims to
		 * be: the browser blanks an input[type=email] it considers invalid,
		 * which would hide the very thing that needs correcting.
		 */
		printf(
			'<tr%1$s><th scope="row"><label for="pr-%2$s"%3$s>%4$s</label></th><td><input type="%5$s" id="pr-%2$s" name="%2$s" value="%6$s"%7$s%8$s%9$s%11$s>%10$s</td></tr>',
			[] === $classes ? '' : ' class="' . esc_attr( implode( ' ', $classes ) ) . '"',
			esc_attr( $name ),
			isset( $opts['label_class'] ) ? ' class="' . esc_attr( $opts['label_class'] ) . '"' : '',
			esc_html( $label ),
			esc_attr( $error ? 'text' : ( $opts['type'] ?? 'text' ) ),
			esc_attr( (string) $this->value( $name, $stored ) ),
			empty( $opts['required'] ) ? '' : ' required',
			isset( $opts['placeholder'] ) ? ' placeholder="' . esc_attr( $opts['placeholder'] ) . '"' : '',
			$error ? sprintf( ' aria-invalid="true" aria-describedby="pr-%s-error"', esc_attr( $name ) ) : '',
			wp_kses( $this->error( $name ), Html::allowed() ),
			isset( \PoliteReminder\Repository\ClientRepository::LENGTHS[ $name ] ) ? ' maxlength="' . (int) \PoliteReminder\Repository\ClientRepository::LENGTHS[ $name ] . '"' : ''
		);
	}

	/**
	 * @param array<string, string> $options
	 * @param array<string, string> $data    data-* attributes for the select, without the "data-".
	 */
	private function select( string $name, string $label, array $options, ?string $stored, array $data = [] ): void {
		$chosen = (string) $this->value( $name, $stored );
		$error  = isset( $this->errors[ $name ] );

		printf(
			'<tr%1$s><th scope="row"><label for="pr-%2$s">%3$s</label></th><td><select id="pr-%2$s" name="%2$s"%4$s',
			$error ? ' class="pr-has-error"' : '',
			esc_attr( $name ),
			esc_html( $label ),
			$error ? sprintf( ' aria-invalid="true" aria-describedby="pr-%s-error"', esc_attr( $name ) ) : ''
		);

		foreach ( $data as $key => $value ) {
			printf( ' data-%1$s="%2$s"', esc_attr( $key ), esc_attr( $value ) );
		}

		echo '>';

		foreach ( $options as $value => $text ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( (string) $value ), selected( (string) $value, $chosen, false ), esc_html( $text ) );
		}

		printf( '</select>%s</td></tr>', wp_kses( $this->error( $name ), Html::allowed() ) );
	}
}
