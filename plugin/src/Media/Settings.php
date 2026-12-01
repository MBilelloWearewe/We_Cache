<?php
/**
 * Typed settings for the media and fonts optimizers.
 *
 * Single source of truth for the option keys this area owns: defaults, types
 * and sanitizers. The modules never touch `wp_options`; the settings screen
 * (G6) and the drop-in mirror (G2) read the array from here, and the pipeline
 * hands a Settings instance to every module.
 *
 * @package WeCache\Media
 */

declare(strict_types=1);

namespace WeCache\Media;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Immutable, sanitized view of the "Medios y fuentes" options.
 */
final class Settings {

	/**
	 * Sanitized option values.
	 *
	 * @var array<string, mixed>
	 */
	private array $values;

	/**
	 * Use {@see Settings::from_array()}.
	 *
	 * @param array<string, mixed> $values Already sanitized values.
	 */
	private function __construct( array $values ) {
		$this->values = $values;
	}

	/**
	 * Defaults. Every default is the safe side of the trade-off: nothing is
	 * preloaded or preconnected without an explicit list, and the background
	 * lazyloader (which hides a background until JS runs) is off.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'lcp_enabled'            => true,
			'lcp_image_url'          => '',
			'lcp_priority_images'    => 1,
			'mobile_max_width'       => 980,
			'lazyload_enabled'       => true,
			'lazyload_skip_images'   => 1,
			'lazyload_backgrounds'   => false,
			'lazyload_exclusions'    => array( 'et_pb_slider' ),
			'dimensions_enabled'     => true,
			'fonts_enabled'          => true,
			'fonts_preload'          => array(),
			'fonts_google_local'     => false,
			'font_display_swap'      => true,
			'resource_hints_enabled' => true,
			'preconnect_hosts'       => array(),
			'dns_prefetch_hosts'     => array(),
			'delayed_hosts'          => array(),
		);
	}

	/**
	 * Builds a Settings object from raw option values.
	 *
	 * @param array<string, mixed> $raw Raw values, usually from the database.
	 */
	public static function from_array( array $raw = array() ): self {
		return new self( self::sanitize( $raw ) );
	}

	/**
	 * Normalizes an option array: the result always has every key of the
	 * schema, with the value type and range the modules expect.
	 *
	 * @param array<string, mixed> $raw Raw values.
	 *
	 * @return array<string, mixed>
	 */
	public static function sanitize( array $raw ): array {
		$defaults = self::defaults();
		$clean    = array();

		$clean['lcp_enabled']         = self::to_bool( $raw['lcp_enabled'] ?? $defaults['lcp_enabled'] );
		$clean['lcp_image_url']       = self::to_url( $raw['lcp_image_url'] ?? '' );
		$clean['lcp_priority_images'] = self::to_int( $raw['lcp_priority_images'] ?? $defaults['lcp_priority_images'], 1, 10, (int) $defaults['lcp_priority_images'] );
		$clean['mobile_max_width']    = self::to_int( $raw['mobile_max_width'] ?? $defaults['mobile_max_width'], 320, 1920, (int) $defaults['mobile_max_width'] );

		$clean['lazyload_enabled']     = self::to_bool( $raw['lazyload_enabled'] ?? $defaults['lazyload_enabled'] );
		$clean['lazyload_skip_images'] = self::to_int( $raw['lazyload_skip_images'] ?? $defaults['lazyload_skip_images'], 0, 10, (int) $defaults['lazyload_skip_images'] );
		$clean['lazyload_backgrounds'] = self::to_bool( $raw['lazyload_backgrounds'] ?? $defaults['lazyload_backgrounds'] );
		$clean['lazyload_exclusions']  = self::to_classes( $raw['lazyload_exclusions'] ?? $defaults['lazyload_exclusions'], $defaults['lazyload_exclusions'] );

		$clean['dimensions_enabled'] = self::to_bool( $raw['dimensions_enabled'] ?? $defaults['dimensions_enabled'] );

		$clean['fonts_enabled']      = self::to_bool( $raw['fonts_enabled'] ?? $defaults['fonts_enabled'] );
		$clean['fonts_preload']      = self::to_url_list( $raw['fonts_preload'] ?? $defaults['fonts_preload'] );
		$clean['fonts_google_local'] = self::to_bool( $raw['fonts_google_local'] ?? $defaults['fonts_google_local'] );
		$clean['font_display_swap']  = self::to_bool( $raw['font_display_swap'] ?? $defaults['font_display_swap'] );

		$clean['resource_hints_enabled'] = self::to_bool( $raw['resource_hints_enabled'] ?? $defaults['resource_hints_enabled'] );
		$clean['preconnect_hosts']       = self::to_hosts( $raw['preconnect_hosts'] ?? $defaults['preconnect_hosts'] );
		$clean['dns_prefetch_hosts']     = self::to_hosts( $raw['dns_prefetch_hosts'] ?? $defaults['dns_prefetch_hosts'] );
		$clean['delayed_hosts']          = self::to_hosts( $raw['delayed_hosts'] ?? $defaults['delayed_hosts'] );

		return $clean;
	}

	/**
	 * The sanitized values, ready to be persisted.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return $this->values;
	}

	/**
	 * Whether G8.1 is on.
	 */
	public function lcp_enabled(): bool {
		return (bool) $this->values['lcp_enabled'];
	}

	/**
	 * Manual LCP image URL for this page (meta box), or ''.
	 */
	public function lcp_image_url(): string {
		return (string) $this->values['lcp_image_url'];
	}

	/**
	 * How many of the first images are forced eager (the candidate is always).
	 */
	public function lcp_priority_images(): int {
		return (int) $this->values['lcp_priority_images'];
	}

	/**
	 * Upper bound of the mobile cache variant, in CSS pixels (Divi: 980).
	 */
	public function mobile_max_width(): int {
		return (int) $this->values['mobile_max_width'];
	}

	/**
	 * Whether G8.2 is on.
	 */
	public function lazyload_enabled(): bool {
		return (bool) $this->values['lazyload_enabled'];
	}

	/**
	 * How many of the first images stay eager when lazyload is on.
	 */
	public function lazyload_skip_images(): int {
		return (int) $this->values['lazyload_skip_images'];
	}

	/**
	 * Whether inline background images are deferred too (off by default).
	 */
	public function lazyload_backgrounds(): bool {
		return (bool) $this->values['lazyload_backgrounds'];
	}

	/**
	 * CSS classes (or `et_pb_slider`-style module classes) never optimized.
	 *
	 * @return list<string>
	 */
	public function lazyload_exclusions(): array {
		return array_values( (array) $this->values['lazyload_exclusions'] );
	}

	/**
	 * Whether G8.3 is on.
	 */
	public function dimensions_enabled(): bool {
		return (bool) $this->values['dimensions_enabled'];
	}

	/**
	 * Whether G8.4 is on.
	 */
	public function fonts_enabled(): bool {
		return (bool) $this->values['fonts_enabled'];
	}

	/**
	 * Font files to preload, in order.
	 *
	 * @return list<string>
	 */
	public function fonts_preload(): array {
		return array_values( (array) $this->values['fonts_preload'] );
	}

	/**
	 * True once the Google Fonts files are self-hosted, so their remote
	 * preconnects and stylesheet can go away.
	 */
	public function fonts_google_local(): bool {
		return (bool) $this->values['fonts_google_local'];
	}

	/**
	 * Whether local `@font-face` blocks without `font-display` get `swap`.
	 */
	public function font_display_swap(): bool {
		return (bool) $this->values['font_display_swap'];
	}

	/**
	 * Whether G8.5 is on.
	 */
	public function resource_hints_enabled(): bool {
		return (bool) $this->values['resource_hints_enabled'];
	}

	/**
	 * Hosts to preconnect to.
	 *
	 * @return list<string>
	 */
	public function preconnect_hosts(): array {
		return array_values( (array) $this->values['preconnect_hosts'] );
	}

	/**
	 * Hosts to dns-prefetch.
	 *
	 * @return list<string>
	 */
	public function dns_prefetch_hosts(): array {
		return array_values( (array) $this->values['dns_prefetch_hosts'] );
	}

	/**
	 * Hosts whose requests are delayed until interaction (G7.4): never warmed
	 * up, because the connection would open for nothing.
	 *
	 * @return list<string>
	 */
	public function delayed_hosts(): array {
		return array_values( (array) $this->values['delayed_hosts'] );
	}

	/**
	 * Boolean parsing for checkbox and JSON values.
	 *
	 * @param mixed $value Raw value.
	 */
	private static function to_bool( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( is_int( $value ) || is_float( $value ) ) {
			return 0 !== (int) $value;
		}

		if ( is_string( $value ) ) {
			$normalized = strtolower( trim( $value ) );

			if ( in_array( $normalized, array( '1', 'true', 'on', 'yes' ), true ) ) {
				return true;
			}

			if ( in_array( $normalized, array( '', '0', 'false', 'off', 'no' ), true ) ) {
				return false;
			}
		}

		return false;
	}

	/**
	 * Integer parsing with a hard range.
	 *
	 * @param mixed $value    Raw value.
	 * @param int   $min      Lower bound.
	 * @param int   $max      Upper bound.
	 * @param int   $fallback Value used when the input is not numeric.
	 */
	private static function to_int( $value, int $min, int $max, int $fallback ): int {
		if ( is_bool( $value ) || ! is_numeric( $value ) ) {
			return max( $min, min( $max, $fallback ) );
		}

		return max( $min, min( $max, (int) $value ) );
	}

	/**
	 * A single URL: http(s) or root relative. Anything else becomes ''.
	 *
	 * @param mixed $value Raw value.
	 */
	private static function to_url( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}

		$url = trim( $value );

		if ( '' === $url ) {
			return '';
		}

		$urls = self::to_url_list( array( $url ) );

		return $urls[0] ?? '';
	}

	/**
	 * A list of URLs: http(s) or root relative, de-duplicated, order kept.
	 *
	 * @param mixed $value Raw value (array, newline or comma separated string).
	 *
	 * @return list<string>
	 */
	private static function to_url_list( $value ): array {
		$clean = array();

		foreach ( self::to_list( $value ) as $url ) {
			if ( str_starts_with( $url, '/' ) ) {
				$clean[] = $url;
				continue;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure module: wp_parse_url() only exists with WordPress loaded and the media optimizers run in the tests without it.
			$parts = parse_url( $url );

			if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
				continue;
			}

			$scheme = isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : '';

			if ( 'http' !== $scheme && 'https' !== $scheme ) {
				continue;
			}

			$clean[] = $url;
		}

		return array_values( array_unique( $clean ) );
	}

	/**
	 * A list of host names: scheme, path and case are dropped; invalid entries
	 * are discarded instead of being written to the HTML.
	 *
	 * @param mixed $value Raw value (array, newline or comma separated string).
	 *
	 * @return list<string>
	 */
	private static function to_hosts( $value ): array {
		$clean = array();

		foreach ( self::to_list( $value ) as $candidate ) {
			$host  = strtolower( $candidate );
			$host  = (string) preg_replace( '#^[a-z][a-z0-9+.-]*://#i', '', $host );
			$host  = ltrim( $host, '/' );
			$slash = strcspn( $host, '/?# ' );
			$host  = substr( $host, 0, $slash );

			if ( 1 !== preg_match( '/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+(?::[0-9]{1,5})?$/', $host ) ) {
				continue;
			}

			$clean[] = $host;
		}

		return array_values( array_unique( $clean ) );
	}

	/**
	 * A list of CSS class names.
	 *
	 * @param mixed          $value    Raw value.
	 * @param array<int,string> $fallback Used when nothing valid is left.
	 *
	 * @return list<string>
	 */
	private static function to_classes( $value, array $fallback = array() ): array {
		$clean = array();

		foreach ( self::to_list( $value ) as $candidate ) {
			if ( 1 === preg_match( '/^[A-Za-z0-9_-]+$/', $candidate ) ) {
				$clean[] = $candidate;
			}
		}

		$clean = array_values( array_unique( $clean ) );

		return array() === $clean ? $fallback : $clean;
	}

	/**
	 * Flattens an array or a whitespace/comma separated string into tokens.
	 *
	 * @param mixed $value Raw value.
	 *
	 * @return list<string>
	 */
	private static function to_list( $value ): array {
		if ( is_string( $value ) ) {
			$split = preg_split( '/[\s,]+/', $value );
			$value = false === $split ? array() : $split;
		}

		if ( ! is_array( $value ) ) {
			return array();
		}

		$tokens = array();

		foreach ( $value as $item ) {
			if ( ! is_string( $item ) && ! is_int( $item ) && ! is_float( $item ) ) {
				continue;
			}

			$token = trim( (string) $item );

			if ( '' !== $token ) {
				$tokens[] = $token;
			}
		}

		return $tokens;
	}
}
