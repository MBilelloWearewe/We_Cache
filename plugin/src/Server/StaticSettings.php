<?php
/**
 * Typed settings for serving cached HTML without PHP (G5.2).
 *
 * This is the most invasive switch of the whole plugin: the web server starts
 * answering before WordPress, so the decision of what may be served can only
 * depend on data the plugin wrote and validated. That is why the feature is off
 * by default, why a mobile variant disables it (`.htaccess` cannot pick the
 * right file safely), and why the settings are three flags and nothing else.
 *
 * @package WeCache\Server
 */

declare(strict_types=1);

namespace WeCache\Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class StaticSettings {

	/** Sub-key inside Settings::OPTION. */
	public const KEY = 'static_html';

	/** Canonical key list. */
	public const KEYS = array(
		'enabled',
		'precompress',
		'mobile_variant',
	);

	private bool $enabled;

	private bool $precompress;

	private bool $mobile_variant;

	/**
	 * Whether the page cache is keyed by a cookie value.
	 *
	 * Derived, never stored: `static/` is one file per URL, so it cannot hold the
	 * several entries a `vary_cookies` key produces (F4).
	 *
	 * @var bool
	 */
	private bool $vary;

	/**
	 * @param bool $enabled        Whether G5.2 is on.
	 * @param bool $precompress    Whether a `.gz` copy is written next to every page.
	 * @param bool $mobile_variant Whether the engine writes separate mobile pages.
	 * @param bool $vary           Whether the page cache is keyed by a cookie value.
	 */
	public function __construct( bool $enabled, bool $precompress, bool $mobile_variant, bool $vary = false ) {
		$this->enabled        = $enabled;
		$this->precompress    = $precompress;
		$this->mobile_variant = $mobile_variant;
		$this->vary           = $vary;
	}

	/**
	 * The shipped defaults: off, compressed copies yes, mobile variant no.
	 */
	public static function defaults(): self {
		return new self( false, true, false );
	}

	/**
	 * @param array<string, mixed> $raw Stored or submitted values.
	 */
	public static function from_array( array $raw ): self {
		$clean = self::sanitize( $raw );

		$vary = $raw['vary_cookies'] ?? false;
		$vary = is_array( $vary ) ? array() !== $vary : self::to_bool( $vary, false );

		return new self( (bool) $clean['enabled'], (bool) $clean['precompress'], (bool) $clean['mobile_variant'], $vary );
	}

	/**
	 * @param array<string, mixed> $raw Stored or submitted values.
	 * @return array{enabled: bool, precompress: bool, mobile_variant: bool}
	 */
	public static function sanitize( array $raw ): array {
		return array(
			'enabled'        => self::to_bool( $raw['enabled'] ?? null, false ),
			'precompress'    => self::to_bool( $raw['precompress'] ?? null, true ),
			'mobile_variant' => self::to_bool( $raw['mobile_variant'] ?? null, false ),
		);
	}

	/**
	 * @return array{enabled: bool, precompress: bool, mobile_variant: bool}
	 */
	public function to_array(): array {
		return array(
			'enabled'        => $this->enabled,
			'precompress'    => $this->precompress,
			'mobile_variant' => $this->mobile_variant,
		);
	}

	/**
	 * Whether G5.2 is on.
	 */
	public function enabled(): bool {
		return $this->enabled;
	}

	/**
	 * Whether a gzip copy is written next to every page and served to browsers
	 * that accept it.
	 */
	public function precompress(): bool {
		return $this->precompress;
	}

	/**
	 * Whether the engine writes a separate mobile entry per page.
	 */
	public function mobile_variant(): bool {
		return $this->mobile_variant;
	}

	/**
	 * Whether server rules may serve this site's HTML at all.
	 */
	public function serveable(): bool {
		return $this->enabled && ! $this->mobile_variant && ! $this->vary;
	}

	/**
	 * Whether another instance has exactly the same values.
	 */
	public function equals( self $other ): bool {
		return $this->to_array() === $other->to_array() && $this->vary === $other->vary;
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
}
