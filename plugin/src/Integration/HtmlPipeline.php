<?php
/**
 * The single entry point the cache engine calls to optimize a page (G7 + G8).
 *
 * The three modules stay pure and know nothing about each other; this class is
 * the only place that decides **what runs, in which order, with which settings**,
 * and it is the only function the store path needs to know about:
 *
 *   $html = \WeCache\Integration\HtmlPipeline::apply( $html, $settings, 'mobile', $site );
 *
 * ## Order, and why
 *
 * 1. `Media\LcpImage` — it has to see the markup as WordPress printed it: it
 *    picks the LCP candidate from `data-et-multi-view`, writes the device
 *    variant, marks it `fetchpriority="high"` and inserts the `preload` right
 *    after `<meta charset>`/`<meta name="viewport">`. It goes first so that
 *    preload is the earliest `<link>` in the head, before the font preloads and
 *    the resource hints of the passes below.
 * 2. `Media\LazyLoad` — right after, because it reads that mark: the candidate
 *    and the first N images stay eager, everything below the fold is deferred.
 * 3. `Media\ImageDimensions` — after both, so a deferred image already has the
 *    `width`/`height` that reserves its space (that is the CLS half of G8.2).
 * 4. `Media\Fonts` — preloads the configured font files. Nothing depends on it,
 *    and it must run before the hints so its `<link>`s are already in the head.
 * 5. `Optimizer` — `CssAsync → Minify → Delay → Defer`, in the order the
 *    optimizer module requires. Two pieces of wiring live here and not in the
 *    module: the CSS minifier is decorated with `Fonts::font_display_swap()`
 *    ({@see FontSwapMinifier}), and a strict CSP gets the external
 *    `assets/js/css-loader.js` instead of the inline swap.
 * 6. `Media\ResourceHints` — **last**, and that is the interleaving decision
 *    that matters: G8.5 must not `preconnect` a host whose scripts G7.4 delayed,
 *    and the only way to know those hosts is to read them from the HTML *after*
 *    the delay pass (`Delay::delayed_hosts()`). Running it earlier would warm up
 *    exactly the connection the delay is trying to avoid.
 *
 * ## Safety
 *
 * - Anything thrown — a broken fixture, a missing file, a resolver that fails —
 *   returns the **original** HTML. A page that cannot be optimized is still a
 *   page, and the cache must store it.
 * - The pipeline is deterministic for (HTML, files, settings): no time, no
 *   randomness, no visitor. The same page always produces the same bytes, which
 *   is what makes a page cache safe.
 * - It is idempotent: every optimizer marks what it touched, so a second pass
 *   over a stored page changes nothing (and {@see self::apply()} would produce
 *   the same bytes).
 * - Only cacheable pages reach it: the engine calls it after `skip_reason()`.
 *
 * @package WeCache\Integration
 */

declare(strict_types=1);

namespace WeCache\Integration;

use WeCache\Media\Context as MediaContext;
use WeCache\Media\Fonts;
use WeCache\Media\ImageDimensions;
use WeCache\Media\LazyLoad;
use WeCache\Media\LcpImage;
use WeCache\Media\ResourceHints;
use WeCache\Media\Settings as MediaSettings;
use WeCache\Optimizer\Context as OptimizerContext;
use WeCache\Optimizer\CssAsync\Stylesheets;
use WeCache\Optimizer\JsDelay\Delay;
use WeCache\Optimizer\Minify\MatthiasmullieMinifier;
use WeCache\Optimizer\Minify\Minifier;
use WeCache\Optimizer\Pipeline as OptimizerPipeline;
use WeCache\Optimizer\Settings\OptimizerSettings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class HtmlPipeline {

	public const DEVICE_DESKTOP = 'desktop';

	public const DEVICE_MOBILE = 'mobile';

	/**
	 * Optimizes the HTML that is about to be stored.
	 *
	 * @param string               $html     Document as WordPress produced it.
	 * @param array<string, mixed> $settings Flat option array: the keys of
	 *                                       `Media\Settings` plus the four
	 *                                       sections of `OptimizerSettings`
	 *                                       (`minify`, `css_async`, `js_defer`,
	 *                                       `js_delay`). Unknown keys are
	 *                                       ignored; see README.md.
	 * @param string               $device   `desktop` or `mobile`: which cache
	 *                                       variant is being written.
	 * @param array<string, mixed> $site     Where the site and the plugin live:
	 *                                       `context`, `assets_url`,
	 *                                       `plugin_assets_url`, `home_host`,
	 *                                       `resolver`, `minifier`.
	 *
	 * @return string The optimized document, or the original one on any failure.
	 */
	public static function apply( string $html, array $settings, string $device, array $site ): string {
		if ( '' === trim( $html ) ) {
			return $html;
		}

		$original = $html;

		try {
			$media     = MediaSettings::from_array( $settings );
			$context   = self::optimizer_context( $site );
			$assets    = self::assets_base( $site, $context );
			$media_ctx = MediaContext::from_device( self::device( $device ), self::string( $site, 'assets_url' ), self::home_host( $site, $context ) );

			$html = ( new LcpImage( $media, self::sources( $site ) ) )->apply( $html, $media_ctx );
			$html = ( new LazyLoad( $media ) )->apply( $html, $media_ctx );
			$html = ( new ImageDimensions( $media, self::resolver( $site ) ) )->apply( $html, $media_ctx );

			$fonts = new Fonts( $media );

			$html = $fonts->apply( $html, $media_ctx );

			$settings           = self::with_loader_urls( $settings, $assets, $context );
			$optimizer          = OptimizerSettings::from_array( $settings );
			$optimizer_pipeline = new OptimizerPipeline(
				$context,
				self::minifier( $site, $media, $fonts ),
				'' === $assets ? '' : self::absolute( $assets . 'js/' . Stylesheets::LOADER_FILE, $context )
			);

			$html = $optimizer_pipeline->apply( $html, $optimizer );

			// G8.5 last: the delayed hosts only exist once G7.4 has rewritten the
			// scripts, and a delayed host must never be preconnected.
			$delayed = $optimizer->js_delay()->enabled() ? ( new Delay() )->delayed_hosts( $html ) : array();

			$hint_settings = array_merge(
				$settings,
				array( 'delayed_hosts' => array_merge( self::string_list( $settings['delayed_hosts'] ?? array() ), $delayed ) )
			);

			return ( new ResourceHints( MediaSettings::from_array( $hint_settings ) ) )->apply( $html, $media_ctx );
		} catch ( \Throwable $exception ) {
			// A page that cannot be optimized is still a page: store it as it is.
			return $original;
		}
	}

	/**
	 * `mobile` or `desktop`; anything else writes the desktop variant.
	 *
	 * @param string $device Raw device string.
	 */
	private static function device( string $device ): string {
		return self::DEVICE_MOBILE === strtolower( trim( $device ) ) ? self::DEVICE_MOBILE : self::DEVICE_DESKTOP;
	}

	/**
	 * The site's paths and URLs, or the ones WordPress is serving.
	 *
	 * @param array<string, mixed> $site Site arguments.
	 */
	private static function optimizer_context( array $site ): OptimizerContext {
		return $site['context'] instanceof OptimizerContext ? $site['context'] : OptimizerContext::from_wordpress();
	}

	/**
	 * Public URL of `plugin/assets/` with a trailing slash, or ''.
	 *
	 * @param array<string, mixed> $site    Site arguments.
	 * @param OptimizerContext     $context Site context, for the origin.
	 */
	private static function assets_base( array $site, OptimizerContext $context ): string {
		$assets = self::string( $site, 'plugin_assets_url' );

		if ( '' === $assets ) {
			$assets = self::string( $site, 'assets_url' );
		}

		if ( '' === $assets ) {
			return '';
		}

		$assets = self::absolute( rtrim( $assets, '/' ) . '/', $context );

		return rtrim( $assets, '/' ) . '/';
	}

	/**
	 * Host of `home_url()`, for the resource hints: never hinted at.
	 *
	 * @param array<string, mixed> $site    Site arguments.
	 * @param OptimizerContext     $context Site context.
	 */
	private static function home_host( array $site, OptimizerContext $context ): string {
		$host = self::string( $site, 'home_host' );

		return '' === $host ? $context->host() : $host;
	}

	/**
	 * The dimensions resolver of G8.3: whoever integrates knows about
	 * attachments and disks. Without one, no size is invented.
	 *
	 * @param array<string, mixed> $site Site arguments.
	 *
	 * @return callable(string): (array{0: int, 1: int}|null)
	 */
	private static function resolver( array $site ): callable {
		$resolver = $site['resolver'] ?? null;

		if ( is_callable( $resolver ) ) {
			return static function ( string $url ) use ( $resolver ): ?array {
				$size = $resolver( $url );

				if ( ! is_array( $size ) || ! isset( $size[0], $size[1] ) || ! is_int( $size[0] ) || ! is_int( $size[1] ) ) {
					return null;
				}

				return array( $size[0], $size[1] );
			};
		}

		return static function ( string $url ): ?array {
			unset( $url );

			return null;
		};
	}

	/**
	 * The generated-image-sizes resolver of G8.1: the files WordPress really made
	 * for an attachment. Without one, the module keeps the theme's `srcset`/`sizes`.
	 *
	 * @param array<string, mixed> $site Site arguments.
	 *
	 * @return (callable(string): array<int, array{url: string, width: int, height: int}>)|null
	 */
	private static function sources( array $site ): ?callable {
		$sources = $site['sources'] ?? null;

		if ( ! is_callable( $sources ) ) {
			return null;
		}

		return static function ( string $url ) use ( $sources ): array {
			$found = $sources( $url );

			if ( ! is_array( $found ) ) {
				return array();
			}

			$clean = array();

			foreach ( $found as $source ) {
				if ( ! is_array( $source ) || ! isset( $source['url'], $source['width'] ) ) {
					continue;
				}

				$item_url   = trim( (string) $source['url'] );
				$item_width = (int) $source['width'];

				if ( '' === $item_url || $item_width <= 0 ) {
					continue;
				}

				$clean[] = array(
					'url'    => $item_url,
					'width'  => $item_width,
					'height' => max( 0, (int) ( $source['height'] ?? 0 ) ),
				);
			}

			return $clean;
		};
	}

	/**
	 * The CSS minifier, decorated with the font-display swap when that is on.
	 *
	 * @param array<string, mixed> $site  Site arguments.
	 * @param MediaSettings        $media Media settings.
	 * @param Fonts                $fonts Fonts module.
	 */
	private static function minifier( array $site, MediaSettings $media, Fonts $fonts ): Minifier {
		$minifier = $site['minifier'] ?? null;
		$inner    = $minifier instanceof Minifier ? $minifier : new MatthiasmullieMinifier();

		return $media->font_display_swap() ? new FontSwapMinifier( $inner, $fonts ) : $inner;
	}

	/**
	 * Defaults the two loader URLs of the optimizer module to the plugin assets.
	 *
	 * Both are absolute or empty: a relative URL cannot be produced by the
	 * modules (the cache is served from any page depth) and the delay optimizer
	 * refuses one, which would silently disable G7.4.
	 *
	 * @param array<string, mixed> $settings Flat option array.
	 * @param string               $assets   Absolute plugin assets URL, or ''.
	 * @param OptimizerContext     $context  Site context, for the origin.
	 *
	 * @return array<string, mixed>
	 */
	private static function with_loader_urls( array $settings, string $assets, OptimizerContext $context ): array {
		$js_delay = isset( $settings['js_delay'] ) && is_array( $settings['js_delay'] ) ? $settings['js_delay'] : array();

		$configured = isset( $js_delay['loader_url'] ) && is_string( $js_delay['loader_url'] ) ? trim( $js_delay['loader_url'] ) : '';

		if ( '' === $configured && '' !== $assets ) {
			$js_delay['loader_url'] = self::absolute( $assets . 'js/' . Delay::LOADER_FILE, $context );
		}

		$settings['js_delay'] = $js_delay;

		return $settings;
	}

	/**
	 * Makes a root-relative URL absolute against the site origin.
	 *
	 * @param string           $url     URL as configured.
	 * @param OptimizerContext $context Site context.
	 */
	private static function absolute( string $url, OptimizerContext $context ): string {
		$url = trim( $url );

		if ( str_starts_with( $url, '//' ) ) {
			return $context->scheme() . ':' . $url;
		}

		if ( str_starts_with( $url, '/' ) ) {
			return $context->origin() . $url;
		}

		return $url;
	}

	/**
	 * A string site argument, or ''.
	 *
	 * @param array<string, mixed> $site Site arguments.
	 * @param string               $key  Argument name.
	 */
	private static function string( array $site, string $key ): string {
		$value = $site[ $key ] ?? null;

		return is_string( $value ) ? trim( $value ) : '';
	}

	/**
	 * A list of strings, dropping everything else.
	 *
	 * @param mixed $value Raw value.
	 *
	 * @return list<string>
	 */
	private static function string_list( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$list = array();

		foreach ( $value as $item ) {
			if ( is_string( $item ) && '' !== trim( $item ) ) {
				$list[] = trim( $item );
			}
		}

		return array_values( array_unique( $list ) );
	}
}
