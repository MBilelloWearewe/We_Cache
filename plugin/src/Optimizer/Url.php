<?php
/**
 * URL parsing, in one place.
 *
 * Everything the optimizer knows about a URL comes from here, so the rules for
 * "is this the same site", "where does this file live" and "what is the origin"
 * are written once and can be tested once.
 *
 * `parse_url()` is used directly instead of `wp_parse_url()` on purpose: the
 * optimizers are pure functions of (markup, context, settings) and must behave
 * identically in the unit suite, where WordPress is not loaded. `wp_parse_url()`
 * lives in `wp-includes/http.php` and adds its own normalisation of scheme-less
 * and malformed URLs — a difference nobody would notice until a host comparison
 * changed. The caller still validates everything it depends on (host, path,
 * traversal segments), and the parse is only ever used on input that has already
 * been checked.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache\Optimizer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Url {

	/**
	 * Static-only helper: nothing to instantiate.
	 */
	private function __construct() {
	}

	/**
	 * Components of a URL, or an empty array when it cannot be parsed.
	 *
	 * @return array<string, int|string>
	 */
	public static function parts( string $url ): array {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- See the class docblock: the optimizers must behave identically without WordPress loaded.
		$parts = parse_url( $url );

		if ( ! is_array( $parts ) ) {
			return array();
		}

		$clean = array();

		foreach ( $parts as $key => $value ) {
			if ( is_int( $value ) || is_string( $value ) ) {
				$clean[ (string) $key ] = $value;
			}
		}

		return $clean;
	}

	/**
	 * Path component, always starting with a slash.
	 */
	public static function path( string $url ): string {
		$parts = self::parts( $url );
		$path  = isset( $parts['path'] ) ? (string) $parts['path'] : '';

		if ( '' === $path ) {
			return '/';
		}

		return str_starts_with( $path, '/' ) ? $path : '/' . $path;
	}

	/**
	 * Host, lowercase, or null when the URL has none.
	 */
	public static function host( string $url ): ?string {
		$parts = self::parts( $url );

		if ( ! isset( $parts['host'] ) ) {
			return null;
		}

		$host = strtolower( (string) $parts['host'] );

		return '' === $host ? null : $host;
	}

	/**
	 * Scheme and host (with the port when it has one), or an empty string.
	 */
	public static function origin( string $url ): string {
		$parts = self::parts( $url );

		if ( ! isset( $parts['host'] ) ) {
			return '';
		}

		$scheme = isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : 'https';
		$origin = $scheme . '://' . strtolower( (string) $parts['host'] );

		return isset( $parts['port'] ) ? $origin . ':' . (int) $parts['port'] : $origin;
	}

	/**
	 * Scheme of a URL, lowercase, or '' when it has none.
	 */
	public static function scheme( string $url ): string {
		$parts = self::parts( $url );

		return isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : '';
	}

	/**
	 * Whether the URL starts with a scheme (`https:`, `data:`, `mailto:`).
	 */
	public static function has_scheme( string $url ): bool {
		return ! str_starts_with( $url, '//' ) && 1 === preg_match( '#^[a-z][a-z0-9+.-]*:#i', $url );
	}
}
