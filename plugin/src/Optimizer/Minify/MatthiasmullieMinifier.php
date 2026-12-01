<?php
/**
 * Minifier adapter over the namespace-prefixed copy of `matthiasmullie/minify`.
 *
 * The library ships inside the plugin (`plugin/vendor-prefixed/`, namespace
 * `WeCache\Vendor\MatthiasMullie\…`, built by `scripts/build-vendor-prefixed.php`)
 * because a WordPress site has no Composer at runtime. The prefixed copy is
 * what keeps another plugin's own `MatthiasMullie\Minify\CSS` from colliding
 * with this one, and the adapter is the only file that knows about it.
 *
 * Two library behaviours are switched off on purpose:
 *
 * - `setImportExtensions( array() )` and `setMaxImportSize( 0 )`: by default the
 *   library inlines small `url()` images as base64. That would silently change
 *   how images are cached and served, and a page-cache plugin has no business
 *   rewriting binary content.
 * - nothing is passed to `execute()`: `@import` files are not followed and
 *   relative URLs are not converted here, because `CssUrls` does the conversion
 *   against the public URL the stylesheet had on the page.
 *
 * A library that is missing or throws (invalid JavaScript is common in the
 * wild) must not break the page: the original code is returned and the file
 * stays unused.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache\Optimizer\Minify;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MatthiasmullieMinifier implements Minifier {

	/**
	 * Absolute path of the shipped, prefixed copy of the library.
	 *
	 * A method and not a constant: `dirname()` is not allowed in a constant
	 * expression, and the path has to resolve from wherever the plugin is
	 * installed.
	 */
	public static function vendor_dir(): string {
		return dirname( __DIR__, 3 ) . '/vendor-prefixed/';
	}

	/**
	 * Prefix every class of the vendored copy lives under.
	 */
	public const VENDOR_PREFIX = 'WeCache\\Vendor\\MatthiasMullie\\';

	/**
	 * Whether the vendored library was already loaded, so the autoloader is
	 * registered once per request.
	 */
	private static bool $loaded = false;

	/**
	 * Minifies a stylesheet with the prefixed library.
	 *
	 * @param string $css Stylesheet source.
	 *
	 * @return string Minified stylesheet, or the input when it cannot be minified.
	 */
	public function minify_css( string $css ): string {
		if ( '' === trim( $css ) || ! $this->available() ) {
			return $css;
		}

		try {
			$class = self::vendor_class( 'Minify\\CSS' );

			$minifier = new $class();
			$minifier->setImportExtensions( array() );
			$minifier->setMaxImportSize( 0 );
			$minifier->add( $css );

			$result = $minifier->execute();

			return is_string( $result ) && '' !== trim( $result ) ? $result : $css;
		} catch ( \Throwable $exception ) {
			return $css;
		}
	}

	/**
	 * Minifies a script with the prefixed library.
	 *
	 * @param string $js Script source.
	 *
	 * @return string Minified script, or the input when it cannot be minified.
	 */
	public function minify_js( string $js ): string {
		if ( '' === trim( $js ) || ! $this->available() ) {
			return $js;
		}

		try {
			$class = self::vendor_class( 'Minify\\JS' );

			$minifier = new $class();
			$minifier->add( $js );

			$result = $minifier->execute();

			return is_string( $result ) && '' !== trim( $result ) ? $result : $js;
		} catch ( \Throwable $exception ) {
			return $js;
		}
	}

	/**
	 * Fully qualified, prefixed name of one class of the vendored copy.
	 *
	 * Built at runtime on purpose: the classes live in `.inc` files PHPStan does
	 * not analyse, and a constant expression here would be resolved and reported
	 * as a missing class.
	 *
	 * @param string $relative Class name inside the prefixed namespace.
	 */
	private static function vendor_class( string $relative ): string {
		return self::VENDOR_PREFIX . $relative;
	}

	/**
	 * Whether the vendored copy is present and its classes are loadable.
	 *
	 * Checked on every call, because the answer decides between minifying and
	 * leaving the file alone: a missing tree is a silent no-op, never an error,
	 * and the diagnostics screen (G6) reports it.
	 */
	public function available(): bool {
		if ( ! self::$loaded ) {
			$autoload = self::vendor_dir() . 'autoload.php';

			if ( is_file( $autoload ) ) {
				require_once $autoload;
			}

			self::$loaded = true;
		}

		return class_exists( self::VENDOR_PREFIX . 'Minify\\CSS' ) && class_exists( self::VENDOR_PREFIX . 'Minify\\JS' );
	}
}
