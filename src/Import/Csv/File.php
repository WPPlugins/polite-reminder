<?php
/**
 * A CSV file on disk, read a row at a time from wherever the last read stopped.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Import\Csv;

defined( 'ABSPATH' ) || exit;

/**
 * Every program writes CSV its own way: commas, semicolons or tabs between
 * the cells, UTF-8 or the Windows code page, a byte-order mark or none. What
 * a file does is worked out once, when it is uploaded (sniff()), and kept
 * with it, so every later read is told rather than guessing again.
 *
 * A place in the file is where its next row begins, in bytes, with that
 * row's number beside it: "1482|17". An import reads a few hundred rows a
 * request, and the next request carries on from there without reading the
 * rows before it.
 *
 * Some programs put rows of their own above the headings: Invoice Ninja 4
 * writes its name and the day, a blank row and the word INVOICES; a report
 * saved from QuickBooks has its title, the company and the dates. How many
 * there are is worked out with the rest (`skip`), and they are passed over.
 */
final class File {

	private const DELIMITERS = [ ',', ';', "\t", '|' ];

	public function __construct(
		private readonly string $path,
		private readonly string $delimiter = ',',
		private readonly string $encoding = 'UTF-8',
		private readonly int $skip = 0,
	) {}

	/**
	 * What a file is written with, from its first lines.
	 *
	 * @return array{delimiter: string, encoding: string, skip: int}|null Null when it cannot be read as text.
	 */
	public static function sniff( string $path ): ?array {
		$sample = (string) file_get_contents( $path, false, null, 0, 65536 ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		// UTF-16, which a spreadsheet's "Unicode text" is: every other byte is nought.
		if ( '' === $sample || str_starts_with( $sample, "\xFF\xFE" ) || str_starts_with( $sample, "\xFE\xFF" ) || substr_count( $sample, "\0" ) > 0 ) {
			return null;
		}

		// A sample can end part way through a character: only whole lines are judged.
		$whole    = substr( $sample, 0, (int) strrpos( $sample, "\n" ) ?: strlen( $sample ) );
		$encoding = mb_check_encoding( $whole, 'UTF-8' ) ? 'UTF-8' : 'Windows-1252';
		$lines    = array_slice( array_values( array_filter( preg_split( '/\r\n|\r|\n/', $whole ) ?: [], static fn( string $line ): bool => '' !== trim( $line ) ) ), 0, 10 );
		$best     = ',';
		$most     = 0;
		$skip     = 0;

		/*
		 * The one that splits the rows into the most cells, the same number
		 * nearly every time. Nearly: a few rows above the headings — a
		 * title, a date — are a cell or two each, and are not the table.
		 * Most of the rows have to be as wide as the widest, give or take
		 * one, and at least two of them.
		 */
		foreach ( self::DELIMITERS as $delimiter ) {
			$rows   = array_map( static fn( string $line ): array => str_getcsv( $line, $delimiter, '"', '' ), $lines );
			$counts = array_map( 'count', $rows );

			if ( [] === $counts ) {
				continue;
			}

			$wide  = max( $counts );
			$agree = count( array_filter( $counts, static fn( int $count ): bool => $count >= $wide - 1 ) );

			if ( $wide > $most && ( $agree === count( $counts ) || ( $agree >= 2 && 2 * $agree > count( $counts ) ) ) ) {
				$most = $wide;
				$best = $delimiter;

				/*
				 * The headings are the first row nearly as full as the
				 * fullest: three quarters of the cells it has something in.
				 * Counted by what is in them, not by how many there are — a
				 * spreadsheet saved as CSV pads a title out to the table's
				 * width with empty cells. A row of headings names every
				 * column, so it is never the thin one; what is above it is
				 * not the file's to read.
				 */
				$filled = array_map( static fn( array $cells ): int => count( array_filter( $cells, static fn( $cell ): bool => '' !== trim( (string) $cell ) ) ), $rows );
				$full   = max( $filled );
				$skip   = 0;

				foreach ( $filled as $has ) {
					if ( 4 * $has >= 3 * $full ) {
						break;
					}

					// A row of nothing but separators is an empty row to every read, and is not counted by them either.
					if ( $has > 0 ) {
						++$skip;
					}
				}
			}
		}

		return [
			'delimiter' => $best,
			'encoding'  => $encoding,
			'skip'      => $skip,
		];
	}

	/**
	 * The first row: what the columns are called.
	 *
	 * @return list<string>
	 */
	public function headers(): array {
		foreach ( $this->read( '', true ) as $row ) {
			return array_map( static fn( string $cell ): string => trim( $cell ), $row['cells'] );
		}

		return [];
	}

	/** How many rows there are under the first. */
	public function count(): int {
		$rows = 0;

		foreach ( $this->read() as $row ) {
			++$rows;
		}

		return $rows;
	}

	/**
	 * The rows from a place onwards, each with the place the one after it begins.
	 *
	 * @param string $from    A place, or '' for the first row under the headings.
	 * @param bool   $heading Start at the headings themselves.
	 * @return \Generator<int, array{cells: list<string>, row: int, at: string, next: string}>
	 */
	public function read( string $from = '', bool $heading = false ): \Generator {
		$handle = fopen( $this->path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		if ( false === $handle ) {
			return;
		}

		try {
			[ $offset, $number ] = '' === $from ? [ 0, 0 ] : array_map( 'intval', explode( '|', $from . '|0' ) );

			if ( 0 === $offset ) {
				// Past the byte-order mark, which is not part of the first heading.
				if ( "\xEF\xBB\xBF" !== fread( $handle, 3 ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
					rewind( $handle );
				}

				// Past whatever the program wrote above the headings, and then past the headings: the next row that is not empty.
				for ( $passed = $heading ? 0 : -1; $passed < $this->skip; ) {
					$cells = fgetcsv( $handle, null, $this->delimiter, '"', '' );

					if ( ! is_array( $cells ) ) {
						return;
					}

					if ( ! self::blank( $cells ) ) {
						++$passed;
					}
				}
			} else {
				fseek( $handle, $offset );
			}

			while ( true ) {
				$at    = (int) ftell( $handle );
				$cells = fgetcsv( $handle, null, $this->delimiter, '"', '' );

				if ( ! is_array( $cells ) ) {
					return;
				}

				if ( self::blank( $cells ) ) {
					continue;
				}

				++$number;

				yield [
					'cells' => array_map( fn( $cell ): string => $this->text( (string) $cell ), $cells ),
					'row'   => $number,
					'at'    => $at . '|' . ( $number - 1 ),
					'next'  => ftell( $handle ) . '|' . $number,
				];
			}
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
	}

	/** @param array<int, string|null> $cells */
	private static function blank( array $cells ): bool {
		return '' === trim( implode( '', array_map( 'strval', $cells ) ) );
	}

	/** A cell as UTF-8, whatever the file was written in, with nothing in it a database would refuse. */
	private function text( string $cell ): string {
		if ( 'UTF-8' !== $this->encoding ) {
			$cell = (string) mb_convert_encoding( $cell, 'UTF-8', $this->encoding );
		}

		return (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $cell );
	}
}
