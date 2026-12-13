<?php
/**
 * Charts, drawn as SVG.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin\View;

defined( 'ABSPATH' ) || exit;

/**
 * Small charts for the dashboard, drawn by hand.
 *
 * No library. A charting library is two hundred kilobytes of JavaScript to draw
 * nine rectangles, it arrives after the page and moves it when it does, and it
 * prints nothing at all — none of which is worth the saving on a bar chart.
 * These are ordinary SVG in the page, so they are there on the first paint,
 * they print, and they cost nothing to load.
 *
 * Colour comes from classes rather than fill attributes, because an attribute
 * cannot be a CSS variable and the admin colour scheme is variables all the way
 * down. It also means a chart follows the scheme somebody chose, rather than
 * insisting on the palette a chart library shipped with.
 *
 * Every chart is followed by the same numbers as text, hidden from sight and
 * not from a screen reader. A picture of a year is not readable by anybody who
 * cannot see it, and "chart" as alt text is a way of saying so without helping.
 */
final class Chart {

	/**
	 * Two series a period, side by side.
	 *
	 * The periods arrive labelled. What a bucket is called depends on how wide
	 * it is — a week says "14 Jul" and a month says "Jul" — and that is a
	 * question about the span, which is answered where the span is known.
	 *
	 * @param array<int, array{key: string, label: string, invoiced: int, received: int}> $rows
	 * @param callable                                                       $money How to write an amount.
	 */
	public static function periods( array $rows, callable $money, string $a_label, string $b_label ): string {
		if ( [] === $rows ) {
			return self::nothing( __( 'Nothing was invoiced during this period.', 'polite-reminder' ) );
		}

		/*
		 * The tallest bar sets the scale, rounded up to something a person
		 * would choose. A scale of 8,340 puts the top gridline at a number
		 * nobody would ever say out loud.
		 */
		$peak = 0;

		foreach ( $rows as $row ) {
			$peak = max( $peak, (int) $row['invoiced'], (int) $row['received'] );
		}

		$top = self::round_up( $peak );

		/*
		 * Scaled evenly, not stretched. The obvious way to fill a panel is
		 * preserveAspectRatio="none", and it stretches the month names along
		 * with the bars — at full width the labels came out half as tall as
		 * they were wide. So the box is drawn at roughly the shape it will be
		 * shown at and scales as a whole, letters included.
		 */
		$w      = 1200;
		$h      = 280;
		$pad_l  = 8;
		$pad_b  = 30;
		$plot_h = $h - $pad_b - 10;
		$slot   = ( $w - $pad_l ) / max( 1, count( $rows ) );

		/*
		 * A share of the slot rather than a fixed width. Capped at 26 the bars
		 * were hairlines whenever there were only a few of them — a two-bar
		 * chart came out as two threads in a wide empty box.
		 */
		$bar = max( 4.0, min( 52.0, ( $slot - 14 ) / 2 ) );

		$svg = sprintf(
			'<svg class="pr-chart" viewBox="0 0 %1$d %2$d" role="img" aria-hidden="true" focusable="false">',
			$w,
			$h
		);

		/*
		 * Four gridlines, each with its value on it. Without the numbers a bar
		 * can only be read against the bar beside it, which answers "bigger
		 * than March?" and not "how much?" — and the second is the question
		 * somebody came to a money chart with.
		 */
		for ( $i = 0; $i <= 4; $i++ ) {
			$y = 10 + ( $plot_h * $i / 4 );

			$svg .= sprintf(
				'<line class="pr-chart-grid" x1="%1$d" y1="%2$.1f" x2="%3$d" y2="%2$.1f" />',
				$pad_l,
				$y,
				$w
			);

			// Not on the baseline, which is always zero and says so by being
			// the bottom of the chart.
			if ( 4 === $i ) {
				continue;
			}

			$svg .= sprintf(
				'<text class="pr-chart-value" x="%1$d" y="%2$.1f">%3$s</text>',
				$pad_l + 2,
				$y - 4,
				esc_html( $money( (int) round( $top * ( 4 - $i ) / 4 ) ) )
			);
		}

		foreach ( array_values( $rows ) as $at => $row ) {
			$x = $pad_l + ( $at * $slot );

			foreach ( [ 'invoiced' => 'a', 'received' => 'b' ] as $key => $tone ) {
				$value  = max( 0, (int) $row[ $key ] );
				$height = $top > 0 ? ( $value / $top ) * $plot_h : 0.0;

				// A hairline for a month with nothing in it, so the gap reads
				// as an empty month rather than as a missing one.
				$height = $value > 0 ? max( 1.5, $height ) : 0.0;

				if ( $height <= 0 ) {
					continue;
				}

				/*
				 * A <title> inside the shape, which is the one tooltip that
				 * needs no script and no library — the browser shows it on
				 * hover and a screen reader reads it if it reaches the shape.
				 */
				$svg .= sprintf(
					'<rect class="pr-chart-%1$s" x="%2$.1f" y="%3$.1f" width="%4$.1f" height="%5$.1f" rx="1.5">'
					. '<title>%6$s</title></rect>',
					$tone,
					'a' === $tone ? $x + ( $slot / 2 ) - $bar - 1 : $x + ( $slot / 2 ) + 1,
					10 + $plot_h - $height,
					$bar,
					$height,
					esc_html(
						sprintf(
							'%1$s — %2$s %3$s',
							(string) $row['label'],
							'a' === $tone ? $a_label : $b_label,
							$money( $value )
						)
					)
				);
			}

			/*
			 * Every other month named when there are more than eight, because
			 * twelve labels in seven hundred pixels overlap and a label that
			 * overlaps its neighbour is worse than no label.
			 */
			if ( count( $rows ) <= 14 || 0 === $at % 2 ) {
				$svg .= sprintf(
					'<text class="pr-chart-tick" x="%1$.1f" y="%2$d" text-anchor="middle">%3$s</text>',
					$x + ( $slot / 2 ),
					$h - 8,
					esc_html( (string) $row['label'] )
				);
			}
		}

		$svg .= '</svg>';

		$legend = sprintf(
			'<p class="pr-chart-legend"><span class="pr-key pr-key-a">%1$s</span>'
			. '<span class="pr-key pr-key-b">%2$s</span>'
			. '<span class="pr-chart-peak">%3$s</span></p>',
			esc_html( $a_label ),
			esc_html( $b_label ),
			esc_html(
				sprintf(
					/* translators: %s: the amount between two gridlines. */
					__( 'Gridlines every %s', 'polite-reminder' ),
					$money( (int) round( $top / 4 ) )
				)
			)
		);

		$table = array_map(
			static fn( array $row ): string => sprintf(
				'%1$s — %2$s %3$s, %4$s %5$s',
				(string) $row['label'],
				$a_label,
				$money( (int) $row['invoiced'] ),
				$b_label,
				$money( (int) $row['received'] )
			),
			$rows
		);

		return '<div class="pr-chart-wrap">' . $svg . $legend . self::spoken( $table ) . '</div>';
	}

	/**
	 * Two series a period, as lines.
	 *
	 * The same numbers as periods() drawn as two lines rather than bars: at
	 * the width of a third of the page, twenty-four bars are a comb, and two
	 * lines show which way each is going and where they cross.
	 *
	 * @param array<int, array{key: string, label: string, invoiced: int, received: int, tip?: string}> $rows
	 * @param callable                                                       $money How to write an amount.
	 */
	public static function lines( array $rows, callable $money, string $a_label, string $b_label, int $w = 600, int $h = 300, string $gap_label = '' ): string {
		$peak = 0;

		foreach ( $rows as $row ) {
			$peak = max( $peak, (int) $row['invoiced'], (int) $row['received'] );
		}

		if ( [] === $rows || $peak <= 0 ) {
			return self::nothing( __( 'No data for this period.', 'polite-reminder' ) );
		}

		/*
		 * A round step giving about ten lines — 1, 2 or 5 with noughts
		 * after it — and the top the first line above the peak. A round top
		 * split into eight made steps like 12,500.
		 */
		$raw   = $peak / 10;
		$power = 10 ** max( 0, (int) floor( log10( max( 1, $raw ) ) ) );
		$each  = 10 * $power;

		foreach ( [ 1, 2, 5 ] as $factor ) {
			if ( $factor * $power >= $raw ) {
				$each = $factor * $power;

				break;
			}
		}

		$lines = max( 1, (int) ceil( $peak / $each ) );
		$top   = $lines * $each;
		$pad_l  = 8;
		$pad_r  = 12;
		$pad_b  = 28;
		$plot_h = $h - $pad_b - 16;
		$rows   = array_values( $rows );
		$step   = ( $w - $pad_l - $pad_r ) / max( 1, count( $rows ) - 1 );

		$svg = sprintf(
			'<svg class="pr-chart pr-chart-lines" viewBox="0 0 %1$d %2$d" role="img" aria-hidden="true" focusable="false">',
			$w,
			$h
		);

		// Every line labelled: running totals are read against the scale, not just against each other.
		for ( $i = 0; $i <= $lines; $i++ ) {
			$y = 16 + ( $plot_h * $i / $lines );

			$svg .= sprintf( '<line class="pr-chart-grid" x1="%1$d" y1="%2$.1f" x2="%3$d" y2="%2$.1f" />', $pad_l, $y, $w );

			if ( $lines !== $i ) {
				$svg .= sprintf(
					'<text class="pr-chart-value" x="%1$d" y="%2$.1f">%3$s</text>',
					$pad_l + 2,
					$y - 4,
					esc_html( $money( (int) round( $top * ( $lines - $i ) / $lines ) ) )
				);
			}
		}

		$y_of = static fn( int $value ): float => 16 + $plot_h - ( max( 0, $value ) / $top ) * $plot_h;

		/*
		 * The space between the two lines, shaded, when it means something:
		 * on running totals it is what has been invoiced and not yet paid.
		 */
		if ( '' !== $gap_label ) {
			$edge = [];

			foreach ( $rows as $index => $row ) {
				$edge[] = sprintf( '%.1f,%.1f', $pad_l + ( $index * $step ), $y_of( (int) $row['invoiced'] ) );
			}

			foreach ( array_reverse( $rows, true ) as $index => $row ) {
				$edge[] = sprintf( '%.1f,%.1f', $pad_l + ( $index * $step ), $y_of( (int) $row['received'] ) );
			}

			$svg .= sprintf( '<polygon class="pr-line-gap" points="%s" />', implode( ' ', $edge ) );
		}

		foreach ( [ 'invoiced' => 'a', 'received' => 'b' ] as $key => $tone ) {
			$points = [];
			$dots   = '';

			foreach ( $rows as $index => $row ) {
				$x = $pad_l + ( $index * $step );
				$y = $y_of( (int) $row[ $key ] );

				$points[] = sprintf( '%.1f,%.1f', $x, $y );
				$dots    .= sprintf(
					'<circle class="pr-line-dot pr-line-%1$s" cx="%2$.1f" cy="%3$.1f" r="4" data-tip="%4$s" />',
					$tone,
					$x,
					$y,
					esc_attr(
						(string) ( $row['tip'] ?? '' ) ?: sprintf( '%1$s — %2$s %3$s', (string) $row['label'], 'a' === $tone ? $a_label : $b_label, $money( (int) $row[ $key ] ) )
					)
				);
			}

			$svg .= sprintf( '<polyline class="pr-line pr-line-%1$s" points="%2$s" />', $tone, implode( ' ', $points ) ) . $dots;
		}

		foreach ( $rows as $index => $row ) {
			if ( count( $rows ) <= 7 || 0 === ( count( $rows ) - 1 - $index ) % 2 ) {
				$svg .= sprintf(
					'<text class="pr-chart-tick" x="%1$.1f" y="%2$d" text-anchor="%3$s">%4$s</text>',
					$pad_l + ( $index * $step ),
					$h - 6,
					0 === $index ? 'start' : ( count( $rows ) - 1 === $index ? 'end' : 'middle' ),
					esc_html( (string) $row['label'] )
				);
			}
		}

		$svg .= '</svg>';

		$legend = sprintf(
			'<p class="pr-chart-legend"><span class="pr-key pr-key-a">%1$s</span><span class="pr-key pr-key-b">%2$s</span>%3$s</p>',
			esc_html( $a_label ),
			esc_html( $b_label ),
			'' === $gap_label ? '' : '<span class="pr-key pr-key-gap">' . esc_html( $gap_label ) . '</span>'
		);

		$table = array_map(
			static fn( array $row ): string => sprintf(
				'%1$s — %2$s %3$s, %4$s %5$s',
				(string) $row['label'],
				$a_label,
				$money( (int) $row['invoiced'] ),
				$b_label,
				$money( (int) $row['received'] )
			),
			$rows
		);

		return '<div class="pr-chart-wrap">' . $svg . $legend . self::spoken( $table ) . '</div>';
	}

	/**
	 * A ring, with the figure it adds up to in the middle.
	 *
	 * A ring rather than a pie because the hole is where the total goes, and
	 * the total is the thing somebody reads first. Three or four slices at
	 * most: beyond that the small ones are indistinguishable from each other
	 * and the chart is a legend with a decoration beside it.
	 *
	 * @param array<int, array{label: string, value: int, tone: string, text: string, href?: string}> $slices
	 */
	public static function ring( array $slices, string $centre, string $centre_label ): string {
		$total = 0;

		foreach ( $slices as $slice ) {
			$total += max( 0, (int) $slice['value'] );
		}

		if ( $total <= 0 ) {
			return self::nothing( __( 'No data for this period.', 'polite-reminder' ) );
		}

		$size   = 170;
		$mid    = $size / 2;
		$radius = 62;
		$width  = 26;

		// A circle drawn as one long dash, offset round the ring. Arcs would
		// need the large-arc flag worked out per slice, and get it wrong on
		// exactly the slice that is more than half the total.
		$circumference = 2 * M_PI * $radius;
		$offset        = 0.0;

		$svg = sprintf(
			'<svg class="pr-ring" viewBox="0 0 %1$d %1$d" role="img" aria-hidden="true" focusable="false">',
			$size
		);

		foreach ( $slices as $slice ) {
			$value = max( 0, (int) $slice['value'] );

			if ( $value <= 0 ) {
				continue;
			}

			$length = ( $value / $total ) * $circumference;

			$svg .= sprintf(
				'<circle class="pr-ring-%1$s" cx="%2$.1f" cy="%2$.1f" r="%3$d" fill="none"'
				. ' stroke-width="%4$d" stroke-dasharray="%5$.2f %6$.2f" stroke-dashoffset="%7$.2f"'
				. ' transform="rotate(-90 %2$.1f %2$.1f)" data-tip="%8$s" />',
				esc_attr( $slice['tone'] ),
				$mid,
				$radius,
				$width,
				$length,
				$circumference - $length,
				-$offset,
				esc_attr(
					sprintf(
						'%1$s — %2$s (%3$s%%)',
						$slice['label'],
						$slice['text'],
						number_format_i18n( round( ( $value / $total ) * 100 ) )
					)
				)
			);

			$offset += $length;
		}

		$svg .= sprintf(
			'<text class="pr-ring-total" x="%1$.1f" y="%2$.1f" text-anchor="middle">%3$s</text>'
			. '<text class="pr-ring-caption" x="%1$.1f" y="%4$.1f" text-anchor="middle">%5$s</text>',
			$mid,
			$mid + 2,
			esc_html( $centre ),
			$mid + 20,
			esc_html( $centre_label )
		);

		$svg .= '</svg>';

		// The tooltip is the chart-tips script's, shown the moment the pointer arrives; a <title> waits a second.
		$keys = '';

		foreach ( $slices as $slice ) {
			$label = esc_html( $slice['label'] );

			if ( ! empty( $slice['href'] ) ) {
				$label = sprintf( '<a href="%s">%s</a>', esc_url( (string) $slice['href'] ), $label );
			}

			$keys .= sprintf(
				'<li><span class="pr-key pr-key-%1$s">%2$s</span><span class="pr-key-value">%3$s</span></li>',
				esc_attr( $slice['tone'] ),
				$label,
				esc_html( $slice['text'] )
			);
		}

		return sprintf(
			'<div class="pr-ring-wrap">%1$s<ul class="pr-ring-keys">%2$s</ul></div>',
			$svg,
			$keys
		);
	}

	/**
	 * A list where the length of the bar is the number.
	 *
	 * Horizontal, because the labels are names and phrases. Vertical bars would
	 * have them turned on their side or truncated, and a chart nobody can read
	 * the labels of is a row of coloured rectangles.
	 *
	 * @param array<int, array{label: string, value: int, text: string, sub?: string, href?: string, tone?: string}> $items
	 */
	public static function rows( array $items ): string {
		$peak = 0;

		foreach ( $items as $item ) {
			$peak = max( $peak, (int) $item['value'] );
		}

		if ( [] === $items || $peak <= 0 ) {
			return self::nothing( __( 'No data for this period.', 'polite-reminder' ) );
		}

		$out = '<ul class="pr-bars">';

		foreach ( $items as $item ) {
			$value = max( 0, (int) $item['value'] );

			/*
			 * A minimum width so that one out of two hundred is still visible,
			 * and no width at all for none. A sliver against a zero says "a
			 * few" where the answer is "not one", which is the difference
			 * somebody is reading the row to find out.
			 */
			$share = $value > 0 ? max( 1.5, ( $value / $peak ) * 100 ) : 0.0;
			$label = esc_html( $item['label'] );

			if ( ! empty( $item['href'] ) ) {
				$label = sprintf( '<a href="%s">%s</a>', esc_url( (string) $item['href'] ), $label );
			}

			$out .= sprintf(
				'<li class="pr-bar"><span class="pr-bar-label">%1$s</span>'
				. '<span class="pr-bar-track"><span class="pr-bar-fill pr-chart-%2$s" style="width: %3$.1f%%"></span></span>'
				. '<span class="pr-bar-value">%4$s%5$s</span></li>',
				$label,
				esc_attr( $item['tone'] ?? 'a' ),
				$share,
				esc_html( $item['text'] ),
				/*
				 * A second line rather than a longer first one. The value
				 * column takes whatever width it needs, so a qualifier written
				 * alongside the figure squeezes the bars — and the bars are the
				 * chart.
				 */
				empty( $item['sub'] )
					? ''
					: '<span class="pr-bar-sub">' . esc_html( (string) $item['sub'] ) . '</span>'
			);
		}

		return $out . '</ul>';
	}


	/**
	 * One bar cut into its parts, with the parts named underneath.
	 *
	 * The shape a receivables figure wants. A ring makes somebody compare
	 * arcs, and arcs are the hardest thing on a page to compare; a single
	 * strip is one length cut up, which is read at a glance and in the right
	 * order — because ageing has an order, and a ring does not.
	 *
	 * @param array<int, array{label: string, value: int, tone: string, text: string}> $parts
	 */
	public static function stack( array $parts, string $total_text, string $total_label ): string {
		$total = 0;

		foreach ( $parts as $part ) {
			$total += max( 0, (int) $part['value'] );
		}

		if ( $total <= 0 ) {
			return self::nothing( __( 'Nothing is outstanding.', 'polite-reminder' ) );
		}

		$bar  = '<div class="pr-stack-bar">';
		$keys = '';

		foreach ( $parts as $part ) {
			$value = max( 0, (int) $part['value'] );
			$share = ( $value / $total ) * 100;

			if ( $value > 0 ) {
				$bar .= sprintf(
					'<span class="pr-stack-part pr-stack-%1$s" style="width: %2$.3f%%" title="%3$s"></span>',
					esc_attr( $part['tone'] ),
					$share,
					esc_attr( $part['label'] . ' — ' . $part['text'] )
				);
			}

			/*
			 * Every band gets a key, including the empty ones. A row of four
			 * that becomes a row of three when a band clears is a row somebody
			 * has to re-read to work out which one went.
			 */
			$keys .= sprintf(
				'<li class="pr-stack-key%1$s"><span class="pr-key pr-key-%2$s">%3$s</span>'
				. '<span class="pr-stack-figure">%4$s</span>'
				. '<span class="pr-stack-share">%5$s</span></li>',
				$value > 0 ? '' : ' is-empty',
				esc_attr( $part['tone'] ),
				esc_html( $part['label'] ),
				esc_html( $part['text'] ),
				esc_html(
					sprintf(
						/* translators: %s: a percentage without its sign. */
						__( '%s%%', 'polite-reminder' ),
						number_format_i18n( round( $share ) )
					)
				)
			);
		}

		return sprintf(
			'<div class="pr-stack"><p class="pr-stack-total"><strong>%1$s</strong> <span>%2$s</span></p>'
			. '%3$s</div><ul class="pr-stack-keys">%4$s</ul>',
			esc_html( $total_text ),
			esc_html( $total_label ),
			$bar . '</div>',
			$keys
		);
	}

	/**
	 * The same numbers as a sentence, for anybody not looking at the picture.
	 *
	 * @param string[] $lines
	 */
	private static function spoken( array $lines ): string {
		$out = '<ul class="screen-reader-text">';

		foreach ( $lines as $line ) {
			$out .= '<li>' . esc_html( $line ) . '</li>';
		}

		return $out . '</ul>';
	}

	private static function nothing( string $message ): string {
		return '<p class="pr-chart-empty">' . esc_html( $message ) . '</p>';
	}

	/**
	 * A scale top somebody would have chosen: 1, 2 or 5 with noughts after it.
	 */
	private static function round_up( int $peak ): int {
		if ( $peak <= 0 ) {
			return 1;
		}

		$power = 10 ** max( 0, (int) floor( log10( $peak ) ) );

		foreach ( [ 1, 2, 5, 10 ] as $step ) {
			if ( $peak <= $step * $power ) {
				return (int) ( $step * $power );
			}
		}

		return (int) ( 10 * $power );
	}
}
