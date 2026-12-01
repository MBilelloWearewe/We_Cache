<?php
/**
 * Typed settings for the static-asset browser cache (G5.1).
 *
 * Nothing in this feature may depend on a value that was not validated: these
 * settings are written into a server configuration file, so every number is
 * clamped to the policy range (4 months to 1 year) and every flag has a safe
 * default. The feature starts switched off because switching it on writes a
 * file.
 *
 * The keys are the ones the settings screen persists (G6.1 owns the single
 * schema; this object is the canonical list for this feature and is what the
 * rule generators read).
 *
 * @package WeCache\Server
 */

declare(strict_types=1);

namespace WeCache\Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Settings {

	/** Option that holds the whole server-rules settings array. */
	public const OPTION = 'we_cache_server';

	/** Canonical key list, in the order the settings screen shows them. */
	public const KEYS = array(
		'enabled',
		'images_fonts_max_age',
		'assets_max_age',
		'compression',
	);

	/** Four months (120 days), the floor the plan sets for static types. */
	public const MIN_MAX_AGE = 10368000;

	/** One year, the ceiling the plan sets for static types. */
	public const MAX_MAX_AGE = 31536000;

	public const DEFAULT_IMAGES_FONTS_MAX_AGE = 10368000;

	public const DEFAULT_ASSETS_MAX_AGE = 31536000;

	private bool $enabled;

	private int $images_fonts_max_age;

	private int $assets_max_age;

	private bool $compression;

	/**
	 * @param bool $enabled              Whether the block is installed.
	 * @param int  $images_fonts_max_age Seconds images and fonts are cached for.
	 * @param int  $assets_max_age       Seconds CSS and JS are cached for.
	 * @param bool $compression          Whether the block turns compression on.
	 */
	public function __construct( bool $enabled, int $images_fonts_max_age, int $assets_max_age, bool $compression ) {
		$this->enabled              = $enabled;
		$this->images_fonts_max_age = max( self::MIN_MAX_AGE, min( self::MAX_MAX_AGE, $images_fonts_max_age ) );
		$this->assets_max_age       = max( self::MIN_MAX_AGE, min( self::MAX_MAX_AGE, $assets_max_age ) );
		$this->compression          = $compression;
	}

	/**
	 * The shipped defaults: off, and nothing shorter than four months.
	 */
	public static function defaults(): self {
		return new self( false, self::DEFAULT_IMAGES_FONTS_MAX_AGE, self::DEFAULT_ASSETS_MAX_AGE, true );
	}

	/**
	 * Builds the settings from raw request or option data, sanitizing everything.
	 *
	 * @param array<string, mixed> $raw Stored or submitted values.
	 */
	public static function from_array( array $raw ): self {
		$clean = self::sanitize( $raw );

		return new self(
			(bool) $clean['enabled'],
			(int) $clean['images_fonts_max_age'],
			(int) $clean['assets_max_age'],
			(bool) $clean['compression']
		);
	}

	/**
	 * @param array<string, mixed> $raw Stored or submitted values.
	 * @return array{enabled: bool, images_fonts_max_age: int, assets_max_age: int, compression: bool}
	 */
	public static function sanitize( array $raw ): array {
		return array(
			'enabled'              => self::to_bool( $raw['enabled'] ?? null, false ),
			'images_fonts_max_age' => self::to_max_age( $raw['images_fonts_max_age'] ?? null, self::DEFAULT_IMAGES_FONTS_MAX_AGE ),
			'assets_max_age'       => self::to_max_age( $raw['assets_max_age'] ?? null, self::DEFAULT_ASSETS_MAX_AGE ),
			'compression'          => self::to_bool( $raw['compression'] ?? null, true ),
		);
	}

	/**
	 * @return array{enabled: bool, images_fonts_max_age: int, assets_max_age: int, compression: bool}
	 */
	public function to_array(): array {
		return array(
			'enabled'              => $this->enabled,
			'images_fonts_max_age' => $this->images_fonts_max_age,
			'assets_max_age'       => $this->assets_max_age,
			'compression'          => $this->compression,
		);
	}

	/**
	 * Whether the marker block is installed.
	 */
	public function enabled(): bool {
		return $this->enabled;
	}

	/**
	 * `max-age` for images and fonts, in seconds.
	 */
	public function images_fonts_max_age(): int {
		return $this->images_fonts_max_age;
	}

	/**
	 * `max-age` for CSS and JS, in seconds.
	 */
	public function assets_max_age(): int {
		return $this->assets_max_age;
	}

	/**
	 * Whether the block enables compression for text assets.
	 */
	public function compression(): bool {
		return $this->compression;
	}

	/**
	 * Whether another instance has exactly the same values.
	 */
	public function equals( self $other ): bool {
		return $this->to_array() === $other->to_array();
	}

	/**
	 * Lax boolean parsing; an unrecognised value falls back.
	 *
	 * @param mixed $value    Raw value.
	 * @param bool  $fallback Value used when the input is not a recognised boolean.
	 */
	private static function to_bool( mixed $value, bool $fallback ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( is_int( $value ) || is_float( $value ) ) {
			return 0.0 !== (float) $value;
		}

		if ( is_string( $value ) ) {
			$normalized = strtolower( trim( $value ) );

			if ( in_array( $normalized, array( '1', 'true', 'on', 'yes', 'si', 'sí' ), true ) ) {
				return true;
			}

			if ( in_array( $normalized, array( '0', 'false', 'off', 'no', '' ), true ) ) {
				return false;
			}
		}

		return $fallback;
	}

	/**
	 * A max-age is either a plain number inside the policy range or the default:
	 * the value is never trusted as it arrives.
	 */
	/**
	 * A max-age is either a plain number inside the policy range or the default:
	 * the value is never trusted as it arrives.
	 *
	 * @param mixed $value    Raw value.
	 * @param int   $fallback Value used when the input is not a number.
	 */
	private static function to_max_age( mixed $value, int $fallback ): int {
		if ( is_int( $value ) ) {
			$number = $value;
		} elseif ( is_float( $value ) && is_finite( $value ) ) {
			$number = (int) $value;
		} elseif ( is_string( $value ) && 1 === preg_match( '/^-?\d+$/', trim( $value ) ) ) {
			$number = (int) trim( $value );
		} else {
			return $fallback;
		}

		if ( $number < self::MIN_MAX_AGE ) {
			return self::MIN_MAX_AGE;
		}

		if ( $number > self::MAX_MAX_AGE ) {
			return self::MAX_MAX_AGE;
		}

		return $number;
	}
}
