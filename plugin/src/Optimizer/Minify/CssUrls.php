<?php
/**
 * Relative CSS references, resolved against the stylesheet's original URL.
 *
 * A stylesheet that is moved to `cache/we-cache/assets/css/` keeps its text, so
 * `url(../img/hero.png)` would now point inside the cache directory. Every
 * relative reference is therefore resolved against the location the file had on
 * the page, which is also the URL the browser had already validated: the result
 * is an absolute URL on the same site, not a path that depends on where the
 * minified copy happens to live.
 *
 * Root-relative (`/x.png`), scheme-relative (`//cdn/x.png`) and absolute
 * (`https://…`, `data:`, `#fragment`) references survive the move unchanged and
 * are left exactly as they are.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache\Optimizer\Minify;

use WeCache\Optimizer\Url;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CssUrls {

	/**
	 * Rewrites the relative references of a stylesheet.
	 *
	 * @param string $css     Stylesheet source.
	 * @param string $css_url Absolute URL the stylesheet is served from.
	 */
	public static function absolutize( string $css, string $css_url ): string {
		if ( '' === $css || '' === $css_url ) {
			return $css;
		}

		$base = self::base_directory( $css_url );

		if ( null === $base ) {
			return $css;
		}

		$result = preg_replace_callback(
			'#url\(\s*([^)]*?)\s*\)#i',
			static function ( array $matches ) use ( $base ): string {
				$rewritten = self::rewrite_body( $matches[1], $base );

				return null === $rewritten ? $matches[0] : 'url(' . $rewritten . ')';
			},
			$css
		);

		$css = is_string( $result ) ? $result : $css;

		$result = preg_replace_callback(
			'#@import\s+(["\'])([^"\']+)\1#i',
			static function ( array $matches ) use ( $base ): string {
				$absolute = self::resolve( $matches[2], $base );

				return null === $absolute ? $matches[0] : '@import ' . $matches[1] . $absolute . $matches[1];
			},
			$css
		);

		return is_string( $result ) ? $result : $css;
	}

	/**
	 * Rewrites the inside of a `url()` call, keeping its quoting.
	 *
	 * @return string|null Null when the body has to stay as it is.
	 */
	private static function rewrite_body( string $body, string $base ): ?string {
		$quote = '';
		$path  = $body;

		if ( 1 === preg_match( '#^(["\'])(.*)\1$#s', $body, $matches ) ) {
			$quote = $matches[1];
			$path  = $matches[2];
		} elseif ( str_contains( $body, '"' ) || str_contains( $body, "'" ) ) {
			// Unbalanced quoting: not something to guess about.
			return null;
		}

		$absolute = self::resolve( $path, $base );

		return null === $absolute ? null : $quote . $absolute . $quote;
	}

	/**
	 * Resolves a reference against a directory URL.
	 *
	 * @param string $reference Reference as written in the CSS.
	 * @param string $base      Absolute URL of the directory the CSS lived in.
	 *
	 * @return string|null Null when the reference is already location independent.
	 */
	private static function resolve( string $reference, string $base ): ?string {
		$reference = trim( $reference );

		if ( '' === $reference || str_starts_with( $reference, '#' ) ) {
			return null;
		}

		if ( str_starts_with( $reference, '/' ) || self::has_scheme( $reference ) ) {
			return null;
		}

		$fragment = '';
		$at       = strpos( $reference, '#' );

		if ( false !== $at ) {
			$fragment  = substr( $reference, $at );
			$reference = substr( $reference, 0, $at );
		}

		$query = '';
		$at    = strpos( $reference, '?' );

		if ( false !== $at ) {
			$query     = substr( $reference, $at );
			$reference = substr( $reference, 0, $at );
		}

		if ( '' === $reference ) {
			return null;
		}

		$origin   = Url::origin( $base );
		$segments = array();

		foreach ( explode( '/', substr( $base, strlen( $origin ) ) . '/' . $reference ) as $segment ) {
			if ( '.' === $segment || '' === $segment ) {
				continue;
			}

			if ( '..' === $segment ) {
				array_pop( $segments );
				continue;
			}

			$segments[] = $segment;
		}

		return $origin . '/' . implode( '/', $segments ) . $query . $fragment;
	}

	/**
	 * Absolute URL of the directory the stylesheet lives in.
	 *
	 * @param string $css_url Absolute URL of the stylesheet.
	 */
	private static function base_directory( string $css_url ): ?string {
		$origin = Url::origin( $css_url );

		if ( '' === $origin ) {
			return null;
		}

		$path = Url::path( $css_url );

		if ( '/' === $path ) {
			return $origin . '/';
		}

		$directory = substr( $path, 0, (int) strrpos( $path, '/' ) );

		return $origin . ( '' === $directory ? '/' : $directory );
	}

	/**
	 * Whether the URL carries its own scheme, so it is not relative.
	 */
	private static function has_scheme( string $url ): bool {
		return Url::has_scheme( $url );
	}
}
