<?php
/**
 * Type coercion for the optimizer settings.
 *
 * The settings arrive from three places that can all be wrong: the admin form
 * (G6), a hand-edited `options.json` in wp-content (which is writable by the
 * site, not by an attacker, but still a file) and a future import. None of them
 * may produce an out-of-range timeout, a string where a list is expected or a
 * fatal error, so every value goes through one of these helpers: unknown input
 * becomes the documented default, never an exception.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache\Optimizer\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Fields {

	/**
	 * Static-only helper: nothing to instantiate.
	 */
	private function __construct() {
	}

	/**
	 * @param array<string, mixed> $data Raw settings.
	 */
	public static function bool( array $data, string $key, bool $fallback ): bool {
		if ( ! array_key_exists( $key, $data ) ) {
			return $fallback;
		}

		$value = $data[ $key ];

		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( is_int( $value ) || is_float( $value ) ) {
			return 0 !== (int) $value;
		}

		if ( is_string( $value ) ) {
			$parsed = filter_var( $value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );

			return null === $parsed ? $fallback : $parsed;
		}

		return $fallback;
	}

	/**
	 * @param array<string, mixed> $data Raw settings.
	 */
	public static function int( array $data, string $key, int $fallback, int $minimum, int $maximum ): int {
		if ( ! array_key_exists( $key, $data ) ) {
			return $fallback;
		}

		$value = $data[ $key ];

		if ( is_bool( $value ) || ! is_scalar( $value ) ) {
			return $fallback;
		}

		$value = trim( (string) $value );

		if ( '' === $value || ! is_numeric( $value ) ) {
			return $fallback;
		}

		return max( $minimum, min( $maximum, (int) $value ) );
	}

	/**
	 * A list of non-empty strings, trimmed, duplicates dropped, order kept.
	 *
	 * @param array<string, mixed> $data    Raw settings.
	 * @param list<string>         $fallback Value used when the key is missing or not a list.
	 *
	 * @return list<string>
	 */
	public static function strings( array $data, string $key, array $fallback ): array {
		if ( ! array_key_exists( $key, $data ) || ! is_array( $data[ $key ] ) ) {
			return $fallback;
		}

		$values = array();
		$seen   = array();

		foreach ( $data[ $key ] as $item ) {
			if ( ! is_scalar( $item ) || is_bool( $item ) ) {
				continue;
			}

			$item = trim( (string) $item );

			if ( '' === $item || isset( $seen[ $item ] ) ) {
				continue;
			}

			$seen[ $item ] = true;
			$values[]      = $item;
		}

		return $values;
	}

	/**
	 * @param array<string, mixed> $data Raw settings.
	 */
	public static function text( array $data, string $key, string $fallback ): string {
		if ( ! array_key_exists( $key, $data ) || ! is_scalar( $data[ $key ] ) || is_bool( $data[ $key ] ) ) {
			return $fallback;
		}

		return trim( (string) $data[ $key ] );
	}

	/**
	 * @param array<string, mixed> $data    Raw settings.
	 * @param list<string>         $allowed Accepted values.
	 */
	public static function choice( array $data, string $key, array $allowed, string $fallback ): string {
		$value = self::text( $data, $key, $fallback );

		return in_array( $value, $allowed, true ) ? $value : $fallback;
	}
}
