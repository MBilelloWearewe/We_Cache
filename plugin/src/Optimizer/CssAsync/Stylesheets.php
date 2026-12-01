<?php
/**
 * Makes stylesheets non-blocking without showing an unstyled page (G7.2).
 *
 * The technique is the classic one and needs no service (D6): the stylesheet keeps
 * `rel="stylesheet"`, moves to `media="print"` so it stops blocking rendering, and
 * an `onload` handler swaps `media` back to the value the tag had. The original
 * value travels in `data-we-cache-media`, so a `media="(max-width: 980px)"`
 * survives the trip and no quoting error can break the handler.
 *
 * Three safety rules, all of them the result of how this normally goes wrong:
 *
 * 1. A tag that already carries `onload` is left alone: it manages itself (Divi
 *    does exactly that for two of its stylesheets) and a second handler would
 *    either overwrite the first or be ignored (M13).
 * 2. A `<noscript>` copy of the stylesheet is inserted, blocking and without the
 *    deferred attributes, so a visitor without JavaScript still gets the design.
 * 3. A strict `Content-Security-Policy` — `script-src` without `'unsafe-inline'`
 *    — blocks that inline handler. There are two possible answers, and the
 *    settings pick one: with `css_async.loader_url` configured the optimizer
 *    defers the same stylesheets and ships
 *    `plugin/assets/js/css-loader.js` as an external script, which installs the
 *    very same swap from a file the policy allows (`data-we-cache="css-loader"`);
 *    without it, the optimizer does nothing at all, because an unstyled page is
 *    worse than a blocking one. Inline critical CSS needs `style-src` to allow
 *    it, for the same reason.
 *
 * `critical` mode inlines the configured critical CSS once, before the first
 * stylesheet, and defers everything that `keep_blocking` does not protect. An
 * empty critical CSS makes the mode a no-op, which is why the default is empty.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache\Optimizer\CssAsync;

use WeCache\Optimizer\Html\SkipMarker;
use WeCache\Optimizer\Html\TagInserter;
use WeCache\Optimizer\Settings\CssAsyncSettings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Stylesheets {

	public const CRITICAL_ID = 'we-cache-critical';

	public const MARKER_VALUE = 'defer-css';

	public const SWAP_HANDLER = 'this.onload=null;this.media=this.dataset.weCacheMedia';

	public const MEDIA_ATTRIBUTE = 'data-we-cache-media';

	/**
	 * Name of the external loader this optimizer can ship instead of an inline
	 * handler (strict CSP).
	 */
	public const LOADER_FILE = 'css-loader.js';

	/**
	 * Value of the `data-we-cache` attribute on that loader, so a second pass (or
	 * a page that already carries one) never adds it twice.
	 */
	public const LOADER_MARKER = 'css-loader';

	/**
	 * Attributes copied to the `<noscript>` fallback, in this order. Anything else
	 * (a second `onload`, the optimizer's own attributes) is deliberately dropped.
	 */
	private const FALLBACK_ATTRIBUTES = array( 'media', 'id', 'type', 'crossorigin', 'integrity', 'referrerpolicy', 'sizes' );

	/**
	 * Public URL of `assets/js/css-loader.js`, or ''.
	 *
	 * Not a setting on purpose: it is where the plugin is installed, not a
	 * preference, and the pipeline knows it (`plugins_url()`).
	 */
	private string $loader_url;

	/**
	 * @param string $loader_url Public URL of the external swap loader, or '' to
	 *                           degrade to "do nothing" under a strict CSP.
	 */
	public function __construct( string $loader_url = '' ) {
		$this->loader_url = $loader_url;
	}

	/**
	 * Turns the matching stylesheets into non-blocking ones.
	 *
	 * @param string           $html     Document as WordPress produced it.
	 * @param CssAsyncSettings $settings Typed G7.2 settings.
	 */
	public function apply( string $html, CssAsyncSettings $settings ): string {
		if ( ! $settings->enabled() || '' === trim( $html ) ) {
			return $html;
		}

		$critical_mode = CssAsyncSettings::MODE_CRITICAL === $settings->mode();
		// F5, second barrier: the settings sanitize their own field, but `config.php`,
		// a hand edit or an older stored value can still carry a `</style>`. Whatever
		// goes between the tags is cleaned here, at the insertion point.
		$critical_css = trim( CssAsyncSettings::sanitize_css( $settings->critical_css() ) );

		if ( $critical_mode && '' === $critical_css ) {
			return $html;
		}

		// A strict `script-src` forbids the inline handler the swap needs. The external
		// loader is the way out; without one, leaving the page alone is the only
		// safe answer (a stylesheet stuck on `media="print"` is an unstyled page).
		$inline_allowed = CspPolicy::allows_inline_script( $settings->csp() );
		$loader         = $inline_allowed ? '' : $this->loader_markup();

		if ( ! $inline_allowed && '' === $loader ) {
			return $html;
		}

		if ( $critical_mode && ! CspPolicy::allows_inline_style( $settings->csp() ) ) {
			return $html;
		}

		$processor        = new \WP_HTML_Tag_Processor( $html );
		$inserter         = new TagInserter();
		$changed          = false;
		$critical_pending = $critical_mode;
		$noscript         = 0;
		$loader_placed    = '' === $loader || str_contains( $html, self::loader_attribute() );

		// A fallback that this optimizer inserted on an earlier run (or one the
		// theme wrote by hand) lives inside `<noscript>` and must never be deferred:
		// it is the copy a visitor without JavaScript needs. `is_tag_closer()` exists
		// since WordPress 6.2, the minimum the HTML API rewriters require.
		while ( $processor->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			if ( 'NOSCRIPT' === $processor->get_tag() ) {
				$noscript = $processor->is_tag_closer() ? max( 0, $noscript - 1 ) : $noscript + 1;

				continue;
			}

			if ( $noscript > 0 ) {
				continue;
			}

			if ( 'STYLE' === $processor->get_tag() ) {
				if ( self::CRITICAL_ID === $processor->get_attribute( 'id' ) ) {
					$critical_pending = false;
				}

				continue;
			}

			if ( 'LINK' !== $processor->get_tag() || ! $this->should_defer( $processor, $settings ) ) {
				continue;
			}

			$href  = (string) $processor->get_attribute( 'href' );
			$token = $inserter->mark( $processor );

			if ( ! $loader_placed ) {
				$inserter->insert_before( $token, $loader );
				$loader_placed = true;
			}

			if ( $critical_pending && '' !== $critical_css ) {
				$inserter->insert_before( $token, '<style id="' . self::CRITICAL_ID . '">' . $critical_css . '</style>' );
				$critical_pending = false;
			}

			$inserter->insert_after( $token, $this->fallback( $processor, $href ) );
			$this->make_async( $processor, $inline_allowed );

			$changed = true;
		}

		return $changed ? $inserter->finish( $processor ) : $html;
	}

	/**
	 * Whether this `<link>` is one of the stylesheets the settings defer.
	 */
	private function should_defer( \WP_HTML_Tag_Processor $processor, CssAsyncSettings $settings ): bool {
		if ( SkipMarker::excludes( $processor ) ) {
			return false;
		}

		foreach ( array( 'data-we-cache', 'onload', 'disabled' ) as $attribute ) {
			if ( null !== $processor->get_attribute( $attribute ) ) {
				return false;
			}
		}

		$rel = $processor->get_attribute( 'rel' );

		if ( ! is_string( $rel ) || 'stylesheet' !== strtolower( trim( $rel ) ) ) {
			return false;
		}

		$href = $processor->get_attribute( 'href' );

		if ( ! is_string( $href ) || '' === trim( $href ) ) {
			return false;
		}

		if ( self::matches( $href, $settings->exclude_patterns() ) ) {
			return false;
		}

		return CssAsyncSettings::MODE_CRITICAL === $settings->mode()
			? ! self::matches( $href, $settings->keep_blocking() )
			: self::matches( $href, $settings->patterns() );
	}

	/**
	 * Rewrites the tag the processor is on so it stops blocking rendering.
	 *
	 * @param \WP_HTML_Tag_Processor $processor Document being rewritten.
	 * @param bool                   $inline    Whether the swap may travel in an inline handler.
	 */
	private function make_async( \WP_HTML_Tag_Processor $processor, bool $inline ): void {
		$media = $processor->get_attribute( 'media' );
		$media = is_string( $media ) && '' !== trim( $media ) ? trim( $media ) : 'all';

		$processor->set_attribute( 'media', 'print' );

		if ( $inline ) {
			$processor->set_attribute( 'onload', self::SWAP_HANDLER );
		}

		$processor->set_attribute( self::MEDIA_ATTRIBUTE, $media );
		$processor->set_attribute( 'data-we-cache', self::MARKER_VALUE );
	}

	/**
	 * `data-we-cache` attribute of the loader, with both quote styles, so the
	 * "already there" check does not depend on how the page was written.
	 */
	private static function loader_attribute(): string {
		return 'data-we-cache="' . self::LOADER_MARKER . '"';
	}

	/**
	 * The external loader tag, or '' when no usable URL is configured.
	 *
	 * The URL has to be same-origin for a `script-src 'self'` policy: absolute
	 * http(s) or root relative, never scheme-relative, never a data: URL.
	 */
	private function loader_markup(): string {
		$url = trim( $this->loader_url );

		if ( '' === $url || str_starts_with( $url, '//' ) || 1 !== preg_match( '#^(?:https?://|/)[^\s\x27"<>]+$#i', $url ) ) {
			return '';
		}

		// phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- The loader is part of the cached HTML, not of WordPress' enqueue graph: no script handle exists when the drop-in serves the page.
		return '<script src="' . self::escape( $url ) . '" data-we-cache="' . self::LOADER_MARKER . '" defer></script>';
	}

	/**
	 * The blocking copy that goes inside `<noscript>`.
	 */
	private function fallback( \WP_HTML_Tag_Processor $processor, string $href ): string {
		$attributes = array( 'rel="stylesheet"', 'href="' . self::escape( $href ) . '"' );

		foreach ( self::FALLBACK_ATTRIBUTES as $name ) {
			$value = $processor->get_attribute( $name );

			if ( true === $value ) {
				$attributes[] = $name;

				continue;
			}

			if ( is_string( $value ) && '' !== trim( $value ) ) {
				$attributes[] = $name . '="' . self::escape( $value ) . '"';
			}
		}

		return '<noscript><link ' . implode( ' ', $attributes ) . '></noscript>';
	}

	/**
	 * @param list<string> $patterns
	 */
	private static function matches( string $url, array $patterns ): bool {
		foreach ( $patterns as $pattern ) {
			if ( '' !== $pattern && str_contains( strtolower( $url ), strtolower( $pattern ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Escapes a value for a double-quoted attribute.
	 */
	private static function escape( string $value ): string {
		return htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}
