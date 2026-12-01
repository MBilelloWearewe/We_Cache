<?php
/**
 * Reading a Content-Security-Policy well enough to stay out of its way (G7.2).
 *
 * No CSP parser is needed: the question is only whether the optimizer is allowed
 * to add inline code. A directive that is absent defers to `default-src`, and a
 * policy with neither restricts nothing.
 *
 * The one subtlety that matters in practice is CSP level 3: `'unsafe-inline'` is
 * ignored as soon as the same directive carries a nonce or a hash. A site that
 * hardened itself that way would silently drop the optimizer's inline handler
 * (or its inline critical CSS), so the answer is "not allowed".
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache\Optimizer\CssAsync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CspPolicy {

	/**
	 * Whether an inline `<script>`/`on…` handler written by the optimizer runs.
	 */
	public static function allows_inline_script( string $policy ): bool {
		return self::allows_inline( $policy, 'script-src' );
	}

	/**
	 * Whether an inline `<style>` written by the optimizer applies.
	 */
	public static function allows_inline_style( string $policy ): bool {
		return self::allows_inline( $policy, 'style-src' );
	}

	/**
	 * Whether an inline handler written by the optimizer may run.
	 *
	 * @param string $policy Content-Security-Policy header value.
	 * @param string $directive Directive to inspect (`script-src`, `style-src`).
	 */
	private static function allows_inline( string $policy, string $directive ): bool {
		$sources = self::sources( $policy, $directive );

		if ( null === $sources ) {
			return true;
		}

		$unsafe_inline = false;
		$nonce_or_hash = false;

		foreach ( $sources as $source ) {
			$source = strtolower( trim( $source, "'\"" ) );

			if ( 'unsafe-inline' === $source ) {
				$unsafe_inline = true;

				continue;
			}

			if ( str_starts_with( $source, 'nonce-' ) || str_starts_with( $source, 'sha256-' ) || str_starts_with( $source, 'sha384-' ) || str_starts_with( $source, 'sha512-' ) ) {
				$nonce_or_hash = true;
			}
		}

		return $unsafe_inline && ! $nonce_or_hash;
	}

	/**
	 * Sources of a directive, or of `default-src` when the directive is absent.
	 *
	 * @return list<string>|null Null when the policy does not restrict the directive.
	 */
	private static function sources( string $policy, string $directive ): ?array {
		$default = null;

		foreach ( explode( ';', $policy ) as $statement ) {
			$statement = trim( $statement );

			if ( '' === $statement ) {
				continue;
			}

			$parts = preg_split( '#\s+#', $statement );

			if ( ! is_array( $parts ) || array() === $parts ) {
				continue;
			}

			$name = strtolower( (string) array_shift( $parts ) );
			$list = array_values( array_filter( $parts, static fn( string $item ): bool => '' !== $item ) );

			if ( strtolower( $directive ) === $name ) {
				return $list;
			}

			if ( 'default-src' === $name ) {
				$default = $list;
			}
		}

		return $default;
	}
}
