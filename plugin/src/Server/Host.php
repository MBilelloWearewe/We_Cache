<?php
/**
 * Host validation for everything that becomes a directory name.
 *
 * A `Host` header is attacker-controlled. This plugin never uses it to build a
 * path: it is lowercased, stripped of its port and matched against an allow-list
 * derived from `home_url()`/`site_url()`, and only then is the *matched* value
 * used. Punycode is expected for internationalised domains; a name that is not
 * plain ASCII/LDH is refused rather than converted, because the conversion would
 * change which page answers.
 *
 * IPv6 literals are refused on purpose: a static directory is named after a host
 * name, and `[::1]` contains characters that no filesystem treats the same way on
 * every platform.
 *
 * @package WeCache\Server
 */

declare(strict_types=1);

namespace WeCache\Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Host {

	public const MAX_LENGTH = 253;

	/**
	 * Normalizes a host to the form used in the allow-list and in directory names.
	 *
	 * @param string $host Raw host, possibly with a port or trailing dot.
	 * @return string|null The normalized host, or null when it is not usable.
	 */
	public static function normalize( string $host ): ?string {
		$host = strtolower( trim( $host ) );

		if ( '' === $host ) {
			return null;
		}

		$colon = strrpos( $host, ':' );

		if ( false !== $colon ) {
			$port = substr( $host, $colon + 1 );

			// A trailing ":port" is dropped; anything else (IPv6, garbage) is refused.
			if ( '' === $port || ! ctype_digit( $port ) ) {
				return null;
			}

			$host = substr( $host, 0, $colon );
		}

		$host = rtrim( $host, '.' );

		if ( '' === $host || strlen( $host ) > self::MAX_LENGTH ) {
			return null;
		}

		$label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';

		if ( 1 !== preg_match( '/^' . $label . '(?:\.' . $label . ')*$/', $host ) ) {
			return null;
		}

		return $host;
	}

	/**
	 * Whether the host is already in the canonical form used for directories.
	 *
	 * A storage directory name is never normalized on the fly: it has to be
	 * exactly what the allow-list says, so a value that would change under
	 * normalization is rejected.
	 */
	public static function is_canonical( string $host ): bool {
		return self::normalize( $host ) === $host;
	}
}
