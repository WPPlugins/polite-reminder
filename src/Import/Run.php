<?php
/**
 * A check or an import, a request at a time.
 *
 * The command line runs an import from start to finish in one process. A
 * screen cannot: twelve thousand documents do not fit in one request on a
 * shared host. So the screen asks for a step, the step does as many batches
 * as fit in a couple of seconds, and where it had got to is kept here until
 * the next one asks.
 *
 * What is kept is small: the phase and the cursor, how many each phase made,
 * found already here and left out, and how many records share each reason.
 * The sentences about single records — there can be thousands — are written
 * once, a step's worth to an option of their own, and read back only when
 * the report is downloaded; keeping them with the rest would rewrite all of
 * them on every step.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Import;

use PoliteReminder\Domain\DocumentType;
use PoliteReminder\Support\Numbering;

defined( 'ABSPATH' ) || exit;

final class Run {

	/** Read and check everything, write nothing. */
	public const CHECK = 'check';

	public const IMPORT = 'import';

	/** Records a batch. */
	private const BATCH = 200;

	/** How long a step keeps starting batches: short enough for any host, and for the bar to move. */
	public const SECONDS = 2.0;

	public function __construct( private readonly Source $source, private readonly string $mode ) {}

	/**
	 * Begin again from nothing.
	 *
	 * @return array<string, mixed>
	 */
	public function start(): array {
		// Where numbering stood before the first import, kept through every later one, for an undo to put back.
		$before = $this->state()['numbering_before'] ?? null;

		$this->forget();

		if ( self::CHECK === $this->mode ) {
			( new Importer( $this->source, true ) )->begin();
		}

		$state = [
			'phase'    => 0,
			'after'    => '',
			'tally'    => [],
			'reasons'  => [],
			'chunks'   => 0,
			'counts'   => $this->source->counts(),
			'started'  => time(),
			'finished' => 0,
		];

		if ( self::IMPORT === $this->mode ) {
			$state['numbering_before'] = is_array( $before ) ? $before : self::numbering();
		}

		$this->save( $state );

		return $state;
	}

	/**
	 * Where the run has got to, or null when there is none.
	 *
	 * @return array<string, mixed>|null
	 */
	public function state(): ?array {
		$state = get_option( $this->name(), null );

		return is_array( $state ) && isset( $state['phase'] ) ? $state : null;
	}

	/** Whether an import from any source has started and not finished. */
	public static function underway(): bool {
		foreach ( Registry::all() as $source ) {
			$run = new self( $source, self::IMPORT );

			if ( null !== $run->state() && ! $run->finished() ) {
				return true;
			}
		}

		return false;
	}

	public function finished(): bool {
		return (int) ( $this->state()['finished'] ?? 0 ) > 0;
	}

	/**
	 * Do some more of it.
	 *
	 * One step at a time for one source, whoever asks: two tabs taking the
	 * same batch would each make the records before either had mapped them.
	 *
	 * @param float $seconds How long to keep starting batches. Nought does exactly one.
	 * @return array<string, mixed> The state afterwards.
	 * @throws \RuntimeException When another step for this source is still running.
	 */
	public function step( float $seconds = self::SECONDS ): array {
		global $wpdb;

		$lock = 'pr_import_' . $this->source->key();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock, not data
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 10 )', $lock ) ) ) {
			throw new \RuntimeException( 'An import from this source is already running.' );
		}

		try {
			$state    = $this->state() ?? $this->start();
			$importer = new Importer( $this->source, self::CHECK === $this->mode );
			$until    = microtime( true ) + $seconds;

			while ( 0 === (int) $state['finished'] ) {
				$state = $this->batch( $importer, $state );

				$this->save( $state );

				if ( microtime( true ) >= $until ) {
					break;
				}
			}

			return $state;
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock, not data
		}
	}

	/**
	 * One batch, and the state after it.
	 *
	 * @param array<string, mixed> $state
	 * @return array<string, mixed>
	 */
	private function batch( Importer $importer, array $state ): array {
		$phase  = Importer::PHASES[ (int) $state['phase'] ];
		$result = $importer->batch( $phase, (string) $state['after'], self::BATCH );

		foreach ( [ 'made', 'already', 'skipped' ] as $what ) {
			$state['tally'][ $phase ][ $what ] = (int) ( $state['tally'][ $phase ][ $what ] ?? 0 ) + $result[ $what ];
		}

		// Clients made on the way to a document are clients all the same.
		$state['tally'][ Importer::CLIENTS ]['made'] = (int) ( $state['tally'][ Importer::CLIENTS ]['made'] ?? 0 ) + $result['clients'];

		foreach ( $result['problems'] as $problem ) {
			$state['reasons'][ $problem['code'] ][ $phase ] = (int) ( $state['reasons'][ $problem['code'] ][ $phase ] ?? 0 ) + 1;
		}

		if ( [] !== $result['problems'] ) {
			// Written once and never again: see the note at the head of the file.
			add_option( $this->name( (int) $state['chunks'] ), $result['problems'], '', false );

			++$state['chunks'];
		}

		$state['after'] = $result['after'];

		if ( $result['done'] ) {
			++$state['phase'];

			$state['after'] = '';
		}

		if ( (int) $state['phase'] >= count( Importer::PHASES ) ) {
			$state['finished'] = time();

			if ( self::IMPORT === $this->mode ) {
				$importer->finish();

				$state['numbering_after'] = self::numbering();

				// What a check found before the import is no longer what a check would find.
				( new self( $this->source, self::CHECK ) )->forget();
			} else {
				$importer->begin();
			}
		}

		return $state;
	}

	/**
	 * How many of the source's records the run has been through, and how
	 * many there are, a kind at a time. The last pass over the invoices adds
	 * nothing to either: it reads again what the invoices phase counted.
	 *
	 * @return array<string, array{done: int, total: int, made: int, state: string}> By kind; state is done, now or ''.
	 */
	public function progress(): array {
		$state = $this->state();
		$at    = null === $state ? 0 : (int) $state['phase'];
		$out   = [];

		foreach ( [ Importer::CLIENTS, Importer::ESTIMATES, Importer::INVOICES, Importer::PAYMENTS ] as $index => $kind ) {
			$tally = $state['tally'][ $kind ] ?? [];
			$total = (int) ( $state['counts'][ $kind ] ?? 0 );
			$past  = $at > $index;

			// The last pass belongs to the payments: it is where the ones it adds are counted.
			if ( Importer::PAYMENTS === $kind ) {
				$past = $at >= count( Importer::PHASES );
			}

			$out[ $kind ] = [
				// What is in the trash is read and not counted, so the reading can run past the count.
				'done'  => $past ? $total : min( $total, (int) ( $tally['made'] ?? 0 ) + (int) ( $tally['already'] ?? 0 ) + (int) ( $tally['skipped'] ?? 0 ) ),
				'total' => $total,
				'made'  => (int) ( $tally['made'] ?? 0 ),
				'state' => $past ? 'done' : ( $at >= $index ? 'now' : '' ),
			];
		}

		return $out;
	}

	/**
	 * What the run made, or would make: a figure a kind.
	 *
	 * @return array{clients: int, estimates: int, invoices: int, payments: int}
	 */
	public function figures(): array {
		$state = $this->state();

		return [
			'clients'   => (int) ( $state['tally'][ Importer::CLIENTS ]['made'] ?? 0 ),
			'estimates' => (int) ( $state['tally'][ Importer::ESTIMATES ]['made'] ?? 0 ),
			'invoices'  => (int) ( $state['tally'][ Importer::INVOICES ]['made'] ?? 0 ),
			'payments'  => (int) ( $state['tally'][ Importer::PAYMENTS ]['made'] ?? 0 ),
		];
	}

	/** How many records the run found already here. */
	public function already(): int {
		$state = $this->state();
		$found = 0;

		foreach ( [ Importer::CLIENTS, Importer::ESTIMATES, Importer::INVOICES, Importer::PAYMENTS ] as $kind ) {
			$found += (int) ( $state['tally'][ $kind ]['already'] ?? 0 );
		}

		return $found;
	}

	/**
	 * How many records share each reason, by the phase that gave it.
	 *
	 * @return array<string, array<string, int>> Reason => phase => count.
	 */
	public function reasons(): array {
		return (array) ( $this->state()['reasons'] ?? [] );
	}

	/**
	 * Every record the run had something to say about, in the order it met them.
	 *
	 * @return \Generator<int, array{kind: string, source_id: string, code: string, message: string}>
	 */
	public function problems(): \Generator {
		$chunks = (int) ( $this->state()['chunks'] ?? 0 );

		for ( $chunk = 0; $chunk < $chunks; $chunk++ ) {
			foreach ( (array) get_option( $this->name( $chunk ), [] ) as $problem ) {
				if ( is_array( $problem ) && isset( $problem['kind'], $problem['source_id'], $problem['code'], $problem['message'] ) ) {
					yield $problem;
				}
			}
		}
	}

	/**
	 * Put each numbering series back where it stood before the import, for
	 * an undo — but only a series still where the import left it. One that
	 * has moved since has had a document issued from it, and the number
	 * after that document is the right next number whatever is undone.
	 */
	public function restore_numbering(): void {
		$state  = $this->state();
		$before = $state['numbering_before'] ?? null;
		$after  = $state['numbering_after'] ?? null;

		if ( ! is_array( $before ) || ! is_array( $after ) ) {
			return;
		}

		foreach ( $after as $type => $next ) {
			if ( isset( $before[ $type ] ) && (int) $before[ $type ] < (int) $next && Numbering::next( (string) $type ) === (int) $next ) {
				Numbering::set_next( (string) $type, (int) $before[ $type ] );
			}
		}
	}

	/**
	 * The next number of every series.
	 *
	 * @return array<string, int>
	 */
	private static function numbering(): array {
		$next = [];

		foreach ( DocumentType::all() as $type ) {
			$next[ $type ] = Numbering::next( $type );
		}

		return $next;
	}

	/** Forget the run and everything it said. Nothing it made is touched. */
	public function forget(): void {
		$chunks = (int) ( $this->state()['chunks'] ?? 0 );

		for ( $chunk = 0; $chunk < $chunks; $chunk++ ) {
			delete_option( $this->name( $chunk ) );
		}

		delete_option( $this->name() );
	}

	/** @param array<string, mixed> $state */
	private function save( array $state ): void {
		update_option( $this->name(), $state, false );
	}

	/** The option the state is kept in, or the one a step's problems are. */
	private function name( ?int $chunk = null ): string {
		return 'polite_reminder_import_' . $this->mode . '_' . sanitize_key( $this->source->key() ) . ( null === $chunk ? '' : '_' . $chunk );
	}
}
