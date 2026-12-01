<?php
/**
 * Adds markup next to an existing tag, which `WP_HTML_Tag_Processor` cannot do.
 *
 * The tag processor rewrites attributes and never creates elements, but G7.2
 * needs a `<noscript>` fallback next to every deferred stylesheet (and an inline
 * critical-CSS block before the first one) and G7.4 needs the delay loader in
 * front of the first delayed script. Regex on markup is not allowed (D10), so
 * the insertion point is taken from the parser instead: the helper marks the
 * anchor tag with a unique attribute, and after `get_updated_html()` the marker's
 * position — which only the processor could have produced — is located with a
 * plain literal search. The marker is then removed, leaving the tag byte for byte
 * as it was.
 *
 * Usage:
 *
 *     $token = $inserter->mark( $processor );          // processor is on the anchor
 *     $inserter->insert_before( $token, '<style>…</style>' );
 *     $inserter->insert_after( $token, '<noscript>…</noscript>' );
 *     …
 *     $html = $inserter->finish( $processor );
 *
 * `{tag}` in the inserted markup is replaced by the anchor tag as it ends up in
 * the output, which is how a copy of a tag can be made without re-implementing
 * the parser's serialization.
 *
 * Core prepends the attributes it adds right after the tag name, so the marker is
 * the first attribute and the start of the tag is unambiguous. The end of the tag
 * is found by walking forward with a quote state, because an attribute value may
 * legitimately contain `>` or `<`.
 *
 * The whole mechanism is deliberately conservative: when the end of the tag is not
 * found within reach, nothing is inserted. A missing `<noscript>` fallback is a
 * small regression; markup spliced into the middle of a tag would be a broken
 * page.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache\Optimizer\Html;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TagInserter {

	/**
	 * Attribute used to pin the position. Removed from the final output.
	 */
	public const MARKER = 'data-we-cache-insert';

	/**
	 * Placeholder replaced by the anchor tag.
	 */
	public const TAG_PLACEHOLDER = '{tag}';

	/**
	 * How far the start or the end of the tag is looked for. Tags longer than
	 * this are not touched, on purpose.
	 */
	private const MAX_TAG_LENGTH = 8192;

	/**
	 * Markup scheduled per anchor token.
	 *
	 * @var array<string, array{before: list<string>, after: list<string>}>
	 */
	private array $entries = array();

	private int $sequence = 0;

	/**
	 * Marks the tag the processor is positioned on and returns its token.
	 *
	 * Marking twice on the same tag is harmless: core keeps one attribute, and
	 * the second token is simply never found, so its insertions are skipped.
	 */
	public function mark( \WP_HTML_Tag_Processor $processor ): string {
		$token = 'i' . ( ++$this->sequence );

		$processor->set_attribute( self::MARKER, $token );

		$this->entries[ $token ] = array(
			'before' => array(),
			'after'  => array(),
		);

		return $token;
	}

	/**
	 * Schedules markup to be inserted before the marked tag.
	 */
	public function insert_before( string $token, string $markup ): void {
		if ( isset( $this->entries[ $token ] ) ) {
			$this->entries[ $token ]['before'][] = $markup;
		}
	}

	/**
	 * Schedules markup to be inserted after the marked tag.
	 */
	public function insert_after( string $token, string $markup ): void {
		if ( isset( $this->entries[ $token ] ) ) {
			$this->entries[ $token ]['after'][] = $markup;
		}
	}

	/**
	 * Whether anything was scheduled, i.e. whether `finish()` would change the HTML.
	 */
	public function has_insertions(): bool {
		foreach ( $this->entries as $entry ) {
			if ( array() !== $entry['before'] || array() !== $entry['after'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Renders the document: applies the attribute changes the caller made and
	 * splices the scheduled markup in, from the end so earlier offsets stay
	 * valid.
	 */
	public function finish( \WP_HTML_Tag_Processor $processor ): string {
		$html = $processor->get_updated_html();

		if ( array() === $this->entries ) {
			return $html;
		}

		$edits = array();

		foreach ( $this->entries as $token => $entry ) {
			$needle = ' ' . self::MARKER . '="' . $token . '"';
			$marker = strpos( $html, $needle );

			if ( false === $marker ) {
				continue;
			}

			// The marker is an artifact of this helper: it never reaches the page,
			// not even when the insertion itself is skipped.
			$edits[] = array(
				'at'     => $marker,
				'length' => strlen( $needle ),
				'text'   => '',
			);

			if ( array() === $entry['before'] && array() === $entry['after'] ) {
				continue;
			}

			$start = self::tag_start( $html, $marker );

			if ( $start < 0 || ! self::balanced( substr( $html, $start, $marker - $start ) ) ) {
				continue;
			}

			$end = self::tag_end( $html, $marker + strlen( $needle ) );

			if ( $end < 0 ) {
				continue;
			}

			$tag      = substr( $html, $start, $end + 1 - $start );
			$original = str_replace( $needle, '', $tag );

			if ( ! self::looks_like_tag( $original ) ) {
				continue;
			}

			$before = self::render( $entry['before'], $original );

			if ( '' !== $before ) {
				$edits[] = array(
					'at'     => $start,
					'length' => 0,
					'text'   => $before,
				);
			}

			$after = self::render( $entry['after'], $original );

			if ( '' !== $after ) {
				$edits[] = array(
					'at'     => $end + 1,
					'length' => 0,
					'text'   => $after,
				);
			}
		}

		usort(
			$edits,
			static function ( array $a, array $b ): int {
				if ( $a['at'] === $b['at'] ) {
					return $b['length'] <=> $a['length'];
				}

				return $b['at'] <=> $a['at'];
			}
		);

		foreach ( $edits as $edit ) {
			$html = (string) substr_replace( $html, $edit['text'], $edit['at'], $edit['length'] );
		}

		return $html;
	}

	/**
	 * @param list<string> $markup List of fragments, inserted in the given order.
	 */
	private static function render( array $markup, string $tag ): string {
		if ( array() === $markup ) {
			return '';
		}

		return str_replace( self::TAG_PLACEHOLDER, $tag, implode( '', $markup ) );
	}

	/**
	 * Position of the `<` that opens the tag around the marker.
	 *
	 * @return int Byte offset, or -1 when no `<` is within reach.
	 */
	private static function tag_start( string $html, int $marker ): int {
		$from = max( 0, $marker - self::MAX_TAG_LENGTH );
		$at   = strrpos( substr( $html, $from, $marker - $from ), '<' );

		return false === $at ? -1 : $from + $at;
	}

	/**
	 * Position of the `>` that closes the tag, ignoring the ones inside attribute
	 * values.
	 *
	 * @return int Byte offset of the closing `>`, or -1 when it is out of reach.
	 */
	private static function tag_end( string $html, int $from ): int {
		$limit = min( strlen( $html ), $from + self::MAX_TAG_LENGTH );
		$quote = '';

		for ( $i = $from; $i < $limit; $i++ ) {
			$char = substr( $html, $i, 1 );

			if ( '"' === $char || "'" === $char ) {
				if ( '' === $quote ) {
					$quote = $char;
				} elseif ( $quote === $char ) {
					$quote = '';
				}

				continue;
			}

			if ( '>' === $char && '' === $quote ) {
				return $i;
			}
		}

		return -1;
	}

	/**
	 * Whether the fragment ends outside of an attribute value.
	 *
	 * The marker sits right after the tag name, so a `<` inside a value cannot
	 * confuse the backwards search; the quote state proves the fragment is a
	 * plain start of a tag.
	 */
	private static function balanced( string $fragment ): bool {
		$quote  = '';
		$length = strlen( $fragment );

		for ( $i = 0; $i < $length; $i++ ) {
			$char = substr( $fragment, $i, 1 );

			if ( '"' !== $char && "'" !== $char ) {
				continue;
			}

			if ( '' === $quote ) {
				$quote = $char;
			} elseif ( $quote === $char ) {
				$quote = '';
			}
		}

		return '' === $quote;
	}

	/**
	 * Whether a fragment is a single, plausible tag: `<` … `>` around a name.
	 */
	private static function looks_like_tag( string $tag ): bool {
		if ( '' === $tag || '<' !== $tag[0] || '>' !== substr( $tag, -1 ) ) {
			return false;
		}

		return ctype_alpha( substr( $tag, 1, 1 ) );
	}
}
