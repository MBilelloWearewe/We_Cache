<?php
/**
 * Verifies browser-cache headers from a loopback response (G5.1).
 *
 * The diagnostics fetch one of the site's own static files through the web
 * server and look at the headers. That is the only honest way to know whether the
 * `.htaccess` block (or the pasted nginx snippet) is really in effect, and it is
 * also where every false OK is born:
 *
 * - nginx hosts in front of the site answer a bot challenge with `202`;
 * - a firewall answers `403` or `429`;
 * - a CDN answers `301` to its own hostname;
 * - a broken site answers `5xx`;
 * - the request never leaves (`0`: `wp_error`, timeout, DNS).
 *
 * None of those is evidence. They are `unknown` here, and `unknown` never counts
 * as OK in the diagnostics verdict (G2.6). `ok` is produced only from a 2xx/304
 * that carries a `Cache-Control` with a `max-age` inside the configured range.
 *
 * It is a pure function: the caller does the HTTP request (with a user agent and
 * a timeout it chooses) and passes the status and headers in.
 *
 * @package WeCache\Server
 */

declare(strict_types=1);

namespace WeCache\Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class HeaderVerifier {

	/** An image, checked against the images/fonts max-age. */
	public const IMAGE = 'image';

	/** A font, checked against the images/fonts max-age. */
	public const FONT = 'font';

	/** A script, checked against the assets max-age. */
	public const SCRIPT = 'script';

	/** A stylesheet, checked against the assets max-age. */
	public const STYLESHEET = 'stylesheet';

	/** An HTML document, which must NOT be publicly cacheable. */
	public const DOCUMENT = 'document';

	/**
	 * Verifies one asset type against one response.
	 *
	 * @param string                       $type        One of the type constants.
	 * @param int                          $status      HTTP status, or 0 when there was no response.
	 * @param array<string, mixed>         $headers     Response headers, any case.
	 * @param Settings                     $settings    Configured max-ages and compression flag.
	 * @param bool                         $expect_vary Whether the document may be served gzip-compressed.
	 */
	public static function verify( string $type, int $status, array $headers, Settings $settings, bool $expect_vary = true ): Verdict {
		$unusable = self::unusable_status( $status );

		if ( null !== $unusable ) {
			return new Verdict( Verdict::UNKNOWN, $unusable, self::describe( $status ) );
		}

		if ( ! in_array( $type, array( self::IMAGE, self::FONT, self::STYLESHEET, self::SCRIPT, self::DOCUMENT ), true ) ) {
			return Verdict::unknown( 'unsupported-type', 'No hay una comprobación definida para «' . $type . '».' );
		}

		$cache_control = self::header( $headers, 'cache-control' );

		if ( '' === $cache_control ) {
			return Verdict::fail( 'missing-cache-control', 'La respuesta ' . $status . ' no trae Cache-Control.' );
		}

		$directives = strtolower( $cache_control );

		if ( str_contains( $directives, 'no-store' ) || str_contains( $directives, 'private' ) ) {
			return Verdict::fail( 'private-or-no-store', 'Cache-Control: ' . $cache_control );
		}

		$max_age = self::max_age( $cache_control );

		if ( self::DOCUMENT === $type ) {
			return self::verify_document( $status, $directives, $max_age, $cache_control, $headers, $expect_vary );
		}

		if ( null === $max_age ) {
			return Verdict::fail( 'missing-max-age', 'Cache-Control sin max-age: ' . $cache_control );
		}

		$expected = in_array( $type, array( self::IMAGE, self::FONT ), true )
			? $settings->images_fonts_max_age()
			: $settings->assets_max_age();

		if ( $max_age < $expected ) {
			return Verdict::fail(
				'max-age-below-minimum',
				'max-age=' . $max_age . ' s, por debajo de los ' . $expected . ' s configurados.'
			);
		}

		if ( $max_age > Settings::MAX_MAX_AGE ) {
			return Verdict::warn(
				'max-age-above-expected',
				'max-age=' . $max_age . ' s, por encima del techo de un año.'
			);
		}

		if ( ! str_contains( $directives, 'public' ) ) {
			return Verdict::warn( 'not-public', 'Cache-Control no dice public: ' . $cache_control );
		}

		if (
			$settings->compression()
			&& in_array( $type, array( self::STYLESHEET, self::SCRIPT ), true )
			&& '' === self::header( $headers, 'content-encoding' )
		) {
			return Verdict::warn(
				'not-compressed',
				'El archivo se sirve sin comprimir; la compresión está activada en los ajustes.'
			);
		}

		return Verdict::ok( 'cached', 'Cache-Control: ' . $cache_control );
	}

	/**
	 * Statuses that cannot prove anything, as reason => null when usable.
	 */
	private static function unusable_status( int $status ): ?string {
		if ( $status < 100 ) {
			return 'transport-error';
		}

		if ( 202 === $status ) {
			return 'challenge';
		}

		if ( in_array( $status, array( 401, 403, 407, 429 ), true ) ) {
			return 'refused';
		}

		if ( 404 === $status ) {
			return 'not-found';
		}

		if ( $status >= 500 ) {
			return 'server-error';
		}

		if ( $status >= 300 && $status < 400 && 304 !== $status ) {
			return 'redirect';
		}

		if ( ! in_array( $status, array( 200, 204, 206, 304 ), true ) ) {
			return 'unexpected-status';
		}

		return null;
	}

	/**
	 * An HTML response must not be publicly cacheable, and must vary on encoding
	 * when a compressed copy may be served.
	 *
	 * @param array<string, mixed> $headers Response headers.
	 */
	private static function verify_document( int $status, string $directives, ?int $max_age, string $cache_control, array $headers, bool $expect_vary ): Verdict {
		if ( null !== $max_age && $max_age > 0 ) {
			return Verdict::fail(
				'html-cacheable',
				'El HTML se declara cacheable ' . $max_age . ' s: es el motor quien decide, no el servidor.'
			);
		}

		if ( null === $max_age && ! str_contains( $directives, 'no-cache' ) ) {
			return Verdict::fail( 'missing-max-age', 'Cache-Control sin max-age ni no-cache: ' . $cache_control );
		}

		if ( $expect_vary && ! str_contains( strtolower( self::header( $headers, 'vary' ) ), 'accept-encoding' ) ) {
			return Verdict::warn(
				'missing-vary',
				'Falta Vary: Accept-Encoding: una copia comprimida podría servirse a quien no la acepta.'
			);
		}

		return Verdict::ok( 'document-not-cached', 'Cache-Control: ' . $cache_control );
	}

	/**
	 * Reads a header regardless of case, joining repeated values.
	 *
	 * @param array<string, mixed> $headers Response headers.
	 */
	private static function header( array $headers, string $name ): string {
		foreach ( $headers as $key => $value ) {
			if ( strtolower( (string) $key ) !== $name ) {
				continue;
			}

			if ( is_array( $value ) ) {
				return implode( ', ', array_map( 'strval', $value ) );
			}

			return is_scalar( $value ) ? (string) $value : '';
		}

		return '';
	}

	/**
	 * The `max-age` of a `Cache-Control` value, or null when there is none.
	 */
	private static function max_age( string $cache_control ): ?int {
		if ( 1 !== preg_match( '/(?:^|,)\s*max-age\s*=\s*"?(\d+)"?/i', $cache_control, $matches ) ) {
			return null;
		}

		return (int) $matches[1];
	}

	/**
	 * Spanish description of the statuses that prove nothing.
	 */
	private static function describe( int $status ): string {
		if ( $status < 100 ) {
			return 'No hubo respuesta HTTP (timeout, DNS o error de transporte): no se puede verificar nada.';
		}

		if ( 202 === $status ) {
			return 'El servidor delante del sitio respondió 202 (desafío antibot): pedir por otro medio o repetir más tarde.';
		}

		if ( in_array( $status, array( 401, 403, 407, 429 ), true ) ) {
			return 'La respuesta ' . $status . ' viene de un firewall o de una regla de acceso: no verifica los headers.';
		}

		if ( 404 === $status ) {
			return 'La URL de prueba no existe (404): elegir un archivo real del sitio.';
		}

		if ( $status >= 500 ) {
			return 'El servidor respondió ' . $status . ': no se puede verificar mientras falle.';
		}

		return 'La respuesta ' . $status . ' no permite verificar los headers (por ejemplo, una redirección a un CDN).';
	}
}
