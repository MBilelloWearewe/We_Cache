<?php
/**
 * Small HTML utilities shared by the media optimizers.
 *
 * Rules of the house (D10): markup is read and rewritten with
 * `WP_HTML_Tag_Processor`, never with a regex. The processor can change
 * attributes but cannot insert or delete elements, so the two operations it
 * does not cover are done by offset:
 *
 *  - insertion for `<link>` hints (preload, preconnect) — the exact spot is
 *    found by scanning the head and every candidate tag is parsed by the HTML
 *    API before it is trusted;
 *  - removal of void `<link>` tags (a self-hosted font no longer needs its
 *    remote preconnect).
 *
 * @package WeCache\Media
 */

declare(strict_types=1);

namespace WeCache\Media;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Head insertion, link inspection and the shared opt-out checks.
 */
final class Html {

	/**
	 * Attributes read when a tag is inspected.
	 *
	 * @var list<string>
	 */
	private const LINK_ATTRIBUTES = array( 'rel', 'href', 'as', 'type', 'media', 'imagesrcset', 'imagesizes', 'crossorigin', 'fetchpriority' );

	/**
	 * Elements whose content is raw text: a `<meta>` written inside a script
	 * string is not an element and must not become an anchor.
	 *
	 * @var list<string>
	 */
	private const RAW_TEXT = array( 'script', 'style', 'title', 'textarea' );

	/**
	 * Inserts a block of markup inside `<head>`, after `<meta charset>` and
	 * `<meta name="viewport">` (the charset has to stay within the first 1024
	 * bytes).
	 *
	 * `$first_anchor` anchors on the **first** of those two declarations instead of
	 * the last: a theme is free to print `<meta name="viewport">` kilobytes deep
	 * into the head (Divi prints it at byte 165403 of the live home), and markup
	 * that is inserted after it arrives too late to win any priority.
	 *
	 * Idempotent: markup already present in the head is not inserted twice.
	 *
	 * @param string $html         Document.
	 * @param string $markup       Markup to insert, usually one or more `<link>` tags.
	 * @param bool   $first_anchor Use the first charset/viewport declaration found.
	 */
	public static function insert_into_head( string $html, string $markup, bool $first_anchor = false ): string {
		$markup = trim( $markup );

		if ( '' === $markup ) {
			return $html;
		}

		$bounds = self::head_bounds( $html );

		if ( null === $bounds ) {
			return $html;
		}

		list( $from, $to ) = $bounds;

		$head = substr( $html, $from, $to - $from );

		if ( false !== strpos( $head, $markup ) ) {
			return $html;
		}

		$anchor = $from;
		$cursor = $from;

		while ( $cursor < $to ) {
			$tag = self::next_head_tag( $html, $cursor, $to );

			if ( null === $tag ) {
				break;
			}

			if ( in_array( $tag['name'], self::RAW_TEXT, true ) ) {
				$closing = stripos( $html, '</' . $tag['name'], $tag['end'] );

				if ( false === $closing ) {
					break;
				}

				$end = self::tag_end( $html, $closing );

				$cursor = null === $end ? $to : $end;
				continue;
			}

			if ( 'meta' === $tag['name'] && self::is_meta_anchor( (string) substr( $html, $tag['start'], $tag['end'] - $tag['start'] ) ) ) {
				$anchor = max( $anchor, $tag['end'] );

				if ( $first_anchor ) {
					break;
				}
			}

			$cursor = $tag['end'];
		}

		return substr( $html, 0, $anchor ) . "\n" . $markup . substr( $html, $anchor );
	}

	/**
	 * Every `<link>` of the document, as attribute maps.
	 *
	 * @param string $html Document.
	 *
	 * @return list<array<string, string>>
	 */
	public static function links( string $html ): array {
		$processor = new \WP_HTML_Tag_Processor( $html );
		$links     = array();

		while ( $processor->next_tag( array( 'tag_name' => 'LINK' ) ) ) {
			$links[] = self::attributes( $processor, self::LINK_ATTRIBUTES );
		}

		return $links;
	}

	/**
	 * True when a `<link>` with this `rel` and `href` is already there.
	 *
	 * @param string $html   Document.
	 * @param string $rel    Link relation, for example `preload`.
	 * @param string $href   Exact href.
	 * @param string $rel_as Optional `as` value to match as well.
	 */
	public static function has_link( string $html, string $rel, string $href, string $rel_as = '' ): bool {
		foreach ( self::links( $html ) as $link ) {
			if ( ! isset( $link['href'], $link['rel'] ) ) {
				continue;
			}

			if ( $link['href'] !== $href ) {
				continue;
			}

			if ( ! self::rel_contains( $link['rel'], $rel ) ) {
				continue;
			}

			if ( '' !== $rel_as && ( ! isset( $link['as'] ) || $link['as'] !== $rel_as ) ) {
				continue;
			}

			return true;
		}

		return false;
	}

	/**
	 * True when a resource hint for this host is already in the document.
	 *
	 * @param string $html Document.
	 * @param string $host Host to look for.
	 */
	public static function has_hint( string $html, string $host ): bool {
		foreach ( self::links( $html ) as $link ) {
			if ( ! isset( $link['href'], $link['rel'] ) ) {
				continue;
			}

			if ( ! self::rel_contains( $link['rel'], 'preconnect' ) && ! self::rel_contains( $link['rel'], 'dns-prefetch' ) ) {
				continue;
			}

			if ( self::host_of( $link['href'] ) === $host ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Host of a URL, lowercase; '' for relative URLs.
	 *
	 * @param string $url URL or path.
	 */
	public static function host_of( string $url ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure module: wp_parse_url() only exists with WordPress loaded and the media optimizers run in the tests without it.
		$parts = parse_url( trim( $url ) );

		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}

		return strtolower( (string) $parts['host'] );
	}

	/**
	 * Hosts already hinted in the document.
	 *
	 * @param string $html Document.
	 *
	 * @return list<string>
	 */
	public static function hinted_hosts( string $html ): array {
		$hosts = array();

		foreach ( self::links( $html ) as $link ) {
			if ( ! isset( $link['href'], $link['rel'] ) ) {
				continue;
			}

			if ( ! self::rel_contains( $link['rel'], 'preconnect' ) && ! self::rel_contains( $link['rel'], 'dns-prefetch' ) ) {
				continue;
			}

			$host = self::host_of( $link['href'] );

			if ( '' !== $host ) {
				$hosts[] = $host;
			}
		}

		return array_values( array_unique( $hosts ) );
	}

	/**
	 * Removes void tags (only `<link>` is used today) that match a predicate.
	 *
	 * @param string   $html      Document.
	 * @param string   $tag_name  Tag name, lowercase.
	 * @param callable $predicate Receives a WP_HTML_Tag_Processor on the tag.
	 */
	public static function remove_tags( string $html, string $tag_name, callable $predicate ): string {
		$tag_name = strtolower( $tag_name );
		$bounds   = self::head_bounds( $html );

		if ( null === $bounds ) {
			return $html;
		}

		list( $from, $to ) = $bounds;

		$spans  = array();
		$cursor = $from;

		while ( $cursor < $to ) {
			$tag = self::find_tag( $html, $tag_name, $cursor, $to );

			if ( null === $tag ) {
				break;
			}

			$processor = new \WP_HTML_Tag_Processor( (string) substr( $html, $tag['start'], $tag['end'] - $tag['start'] ) );

			if ( $processor->next_tag() && strtolower( (string) $processor->get_tag() ) === $tag_name && $predicate( $processor ) ) {
				$spans[] = $tag;
			}

			$cursor = $tag['end'];
		}

		foreach ( array_reverse( $spans ) as $span ) {
			$html = substr( $html, 0, $span['start'] ) . substr( $html, $span['end'] );
		}

		return $html;
	}

	/**
	 * Elements that ask to be left alone: `data-no-optimize`, `data-no-lazy`,
	 * `we-cache-skip`, `skip-lazy`.
	 *
	 * @param \WP_HTML_Tag_Processor $processor Current tag.
	 */
	public static function is_opted_out( \WP_HTML_Tag_Processor $processor ): bool {
		foreach ( array( 'data-no-optimize', 'data-no-lazy', 'data-no-lazyload' ) as $attribute ) {
			if ( null !== $processor->get_attribute( $attribute ) ) {
				return true;
			}
		}

		return self::has_class( $processor, 'we-cache-skip' ) || self::has_class( $processor, 'skip-lazy' ) || self::has_class( $processor, 'no-lazy' );
	}

	/**
	 * True when the tag declares this CSS class.
	 *
	 * @param \WP_HTML_Tag_Processor $processor Current tag.
	 * @param string                 $class_name Class to look for, case-insensitive.
	 */
	public static function has_class( \WP_HTML_Tag_Processor $processor, string $class_name ): bool {
		$classes = $processor->get_attribute( 'class' );

		if ( ! is_string( $classes ) || '' === trim( $classes ) ) {
			return false;
		}

		$list = preg_split( '/\s+/', strtolower( $classes ) );

		return is_array( $list ) && in_array( strtolower( $class_name ), $list, true );
	}

	/**
	 * Escapes a value for a double-quoted HTML attribute.
	 *
	 * @param string $value Raw value.
	 */
	public static function escape_attribute( string $value ): string {
		return (string) htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	/**
	 * Reads a fixed set of attributes from the current tag.
	 *
	 * @param \WP_HTML_Tag_Processor $processor Current tag.
	 * @param list<string>           $names     Attribute names.
	 *
	 * @return array<string, string>
	 */
	private static function attributes( \WP_HTML_Tag_Processor $processor, array $names ): array {
		$values = array();

		foreach ( $names as $name ) {
			$value = $processor->get_attribute( $name );

			if ( is_string( $value ) ) {
				$values[ $name ] = $value;
			}
		}

		return $values;
	}

	/**
	 * True when a `rel` value contains a token (it may list several).
	 *
	 * @param string $rel   Rel attribute.
	 * @param string $token Token to find.
	 */
	private static function rel_contains( string $rel, string $token ): bool {
		$tokens = preg_split( '/\s+/', strtolower( trim( $rel ) ) );

		return is_array( $tokens ) && in_array( strtolower( $token ), $tokens, true );
	}

	/**
	 * Whether a `<meta>` tag is the charset or the viewport declaration.
	 *
	 * @param string $tag_text Source text of one `<meta>` tag.
	 */
	private static function is_meta_anchor( string $tag_text ): bool {
		$processor = new \WP_HTML_Tag_Processor( $tag_text );

		if ( ! $processor->next_tag() || 'META' !== $processor->get_tag() ) {
			return false;
		}

		if ( null !== $processor->get_attribute( 'charset' ) ) {
			return true;
		}

		$name = $processor->get_attribute( 'name' );

		if ( is_string( $name ) && 'viewport' === strtolower( trim( $name ) ) ) {
			return true;
		}

		$http_equiv = $processor->get_attribute( 'http-equiv' );
		$content    = $processor->get_attribute( 'content' );

		return is_string( $http_equiv )
			&& 'content-type' === strtolower( trim( $http_equiv ) )
			&& is_string( $content )
			&& false !== stripos( $content, 'charset' );
	}

	/**
	 * Byte range of the head content: from the end of `<head>` to `</head>`.
	 *
	 * @param string $html Document.
	 *
	 * @return array{0: int, 1: int}|null
	 */
	private static function head_bounds( string $html ): ?array {
		$open = self::find_tag( $html, 'head', 0, strlen( $html ) );

		if ( null === $open ) {
			return null;
		}

		$close = stripos( $html, '</head', $open['end'] );

		return array( $open['end'], false === $close ? strlen( $html ) : $close );
	}

	/**
	 * Earliest head tag that matters for the anchor search.
	 *
	 * @param string $html Document.
	 * @param int    $from Start offset.
	 * @param int    $to   End offset.
	 *
	 * @return array{name: string, start: int, end: int}|null
	 */
	private static function next_head_tag( string $html, int $from, int $to ): ?array {
		$names = array_merge( array( 'meta', 'link' ), self::RAW_TEXT );
		$first = null;

		foreach ( $names as $name ) {
			$tag = self::find_tag( $html, $name, $from, $to );

			if ( null === $tag ) {
				continue;
			}

			if ( null === $first || $tag['start'] < $first['start'] ) {
				$first = array(
					'name'  => $name,
					'start' => $tag['start'],
					'end'   => $tag['end'],
				);
			}
		}

		return $first;
	}

	/**
	 * Finds the next opening tag with this name inside a byte range.
	 *
	 * @param string $html    Document.
	 * @param string $name    Tag name, lowercase.
	 * @param int    $from    Start offset.
	 * @param int    $to      End offset.
	 *
	 * @return array{start: int, end: int}|null
	 */
	private static function find_tag( string $html, string $name, int $from, int $to ): ?array {
		$needle = '<' . strtolower( $name );
		$at     = $from;
		$length = strlen( $html );

		while ( $at < $to ) {
			$position = stripos( $html, $needle, $at );

			if ( false === $position || $position >= $to ) {
				return null;
			}

			$next  = $position + strlen( $needle ) < $length ? $html[ $position + strlen( $needle ) ] : '';
			$valid = '' === $next || '>' === $next || '/' === $next || 1 === preg_match( '/\s/', $next );

			if ( $valid ) {
				$end = self::tag_end( $html, $position );

				return null === $end ? null : array(
					'start' => $position,
					'end'   => $end,
				);
			}

			$at = $position + 1;
		}

		return null;
	}

	/**
	 * Offset just past the `>` that closes the tag starting here, ignoring
	 * `>` inside quoted attribute values.
	 *
	 * @param string $html  Document.
	 * @param int    $start Offset of the `<`.
	 */
	private static function tag_end( string $html, int $start ): ?int {
		$length = strlen( $html );
		$quote  = '';

		for ( $index = $start + 1; $index < $length; $index++ ) {
			$char = $html[ $index ];

			if ( '' !== $quote ) {
				if ( $char === $quote ) {
					$quote = '';
				}

				continue;
			}

			if ( '"' === $char || "'" === $char ) {
				$quote = $char;
				continue;
			}

			if ( '>' === $char ) {
				return $index + 1;
			}
		}

		return null;
	}
}
