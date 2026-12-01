<?php
/**
 * Optimization options, stored where the drop-in can read them without the
 * database: the engine runs before WordPress, so it cannot call get_option().
 *
 * They live in `config.php` under the `options` key (G1.8). The 0.3.0
 * `options.json` is migrated by `WeCache\Upgrade` and never written again: a
 * JSON file in the cache root is downloadable on any host that ignores
 * `.htaccess`.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Options {

	/** Key the options occupy inside the runtime configuration. */
	public const KEY = 'options';

	/**
	 * @return array{preload_hero: bool, css_patterns: list<string>, defer_external: bool}
	 */
	public static function defaults(): array {
		return array(
			'preload_hero'   => false,
			'css_patterns'   => array(),
			'defer_external' => false,
		);
	}

	/**
	 * Suggested non-critical stylesheets. The theme's own CSS is deliberately
	 * absent: deferring it causes a flash of unstyled content.
	 *
	 * @return list<string>
	 */
	public static function suggested_patterns(): array {
		return array( 'swiper', 'magnific', 'animate.css', 'readmore', 'lightbox' );
	}

	/**
	 * @return array{preload_hero: bool, css_patterns: list<string>, defer_external: bool}
	 */
	public static function get(): array {
		$stored = RuntimeConfig::get( self::KEY, array() );
		$stored = is_array( $stored ) ? $stored : array();

		return array(
			'preload_hero'   => ! empty( $stored['preload_hero'] ),
			'css_patterns'   => array_values(
				array_filter(
					array_map( 'strval', (array) ( $stored['css_patterns'] ?? array() ) ),
					static fn( string $pattern ): bool => '' !== $pattern
				)
			),
			'defer_external' => ! empty( $stored['defer_external'] ),
		);
	}

	/**
	 * Store the options in the runtime configuration.
	 *
	 * @return bool True when the new values are readable afterwards.
	 */
	public static function save( bool $preload_hero, string $css_patterns, bool $defer_external ): bool {
		$patterns = array_values(
			array_filter(
				array_map( 'trim', explode( ',', $css_patterns ) ),
				static fn( string $pattern ): bool => '' !== $pattern
			)
		);

		$options = array(
			'preload_hero'   => $preload_hero,
			'css_patterns'   => $patterns,
			'defer_external' => $defer_external,
		);

		if ( ! RuntimeConfig::merge( array( self::KEY => $options ) ) ) {
			return false;
		}

		// The JSON file of 0.3.0 is obsolete and must not come back.
		if ( is_file( Engine::root() . '/options.json' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- Deleting our own legacy file.
			@unlink( Engine::root() . '/options.json' );
		}

		return self::get() === $options;
	}

	/**
	 * Whether any optimization is enabled.
	 */
	public static function is_active(): bool {
		$options = self::get();

		return $options['preload_hero'] || $options['defer_external'] || array() !== $options['css_patterns'];
	}
}
