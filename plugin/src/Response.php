<?php
/**
 * The headers of an HTTP response, in one shape (G5.1, G2.6, G4.3).
 *
 * `wp_remote_retrieve_headers()` returns a `CaseInsensitiveDictionary` whose
 * values live in a protected property, so `(array) $headers` yields
 * `array( 'data' => array( … ) )` and every lookup silently returns nothing.
 * That is not a theory: on the live site the G5.1 verifier reported
 * `fail missing-cache-control` for an image that a browser received with
 * `Cache-Control: public, max-age=10368000`, because the check could never read
 * the header it was judging. The same cast was in the proxy detection and in the
 * preloader's private-response test.
 *
 * One function, one shape, so no call site has to know which object the transport
 * handed it.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Response {

	/**
	 * Lower-cased headers of a WordPress HTTP response.
	 *
	 * @param mixed $response `wp_remote_*()` result.
	 * @return array<string, mixed>
	 */
	public static function headers( $response ): array {
		if ( ! is_array( $response ) || ! function_exists( 'wp_remote_retrieve_headers' ) ) {
			return array();
		}

		$raw = wp_remote_retrieve_headers( $response );

		if ( is_object( $raw ) && method_exists( $raw, 'getAll' ) ) {
			$raw = $raw->getAll();
		} elseif ( $raw instanceof \Traversable ) {
			$raw = iterator_to_array( $raw );
		}

		$headers = array();

		foreach ( is_array( $raw ) ? $raw : array() as $name => $value ) {
			if ( ! is_string( $name ) || '' === $name ) {
				continue;
			}

			$headers[ strtolower( $name ) ] = $value;
		}

		return $headers;
	}
}
