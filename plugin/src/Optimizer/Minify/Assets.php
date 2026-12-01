<?php
/**
 * Minifies the local CSS and JS a cached page references (G7.1).
 *
 * What it touches:
 *
 * - `<link rel="stylesheet" href>` and `<link rel="preload" as="style" href>`
 *   (the second one matters because G7.2 runs earlier in the pipeline and turns
 *   deferred stylesheets into preloads);
 * - `<script src>` that is plain JavaScript.
 *
 * What it never touches: anything off-site, anything outside `wp-content` and
 * `wp-includes`, a file already minified (`.min.`), a file over the size limit,
 * a tag that opted out (`data-no-optimize`, `we-cache-skip`), its own generated
 * files, a `type="module"` script (the library's minifier is not an ES module
 * parser) and any inline code.
 *
 * The attribute changes are pure: the same input with the same files always
 * produces the same output, which is what makes the page cache safe.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache\Optimizer\Minify;

use WeCache\Optimizer\Html\SkipMarker;
use WeCache\Optimizer\Settings\MinifySettings;
use WeCache\Optimizer\Url;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Assets {

	private AssetStore $styles;

	private AssetStore $scripts;

	/**
	 * @param AssetStore $styles  Store of the minified stylesheets.
	 * @param AssetStore $scripts Store of the minified scripts.
	 */
	public function __construct( AssetStore $styles, AssetStore $scripts ) {
		$this->styles  = $styles;
		$this->scripts = $scripts;
	}

	/**
	 * Points every local stylesheet and script that qualifies at its minified copy.
	 *
	 * @param string         $html     Document as WordPress produced it.
	 * @param MinifySettings $settings Typed G7.1 settings.
	 */
	public function apply( string $html, MinifySettings $settings ): string {
		if ( ! $settings->enabled() || '' === trim( $html ) ) {
			return $html;
		}

		$processor = new \WP_HTML_Tag_Processor( $html );
		$changed   = false;

		while ( $processor->next_tag() ) {
			$tag = $processor->get_tag();

			if ( 'LINK' === $tag ) {
				$changed = $this->process_stylesheet( $processor, $settings ) || $changed;

				continue;
			}

			if ( 'SCRIPT' === $tag ) {
				$changed = $this->process_script( $processor, $settings ) || $changed;
			}
		}

		return $changed ? $processor->get_updated_html() : $html;
	}

	/**
	 * Minifies one stylesheet, or one `preload` of a stylesheet.
	 */
	private function process_stylesheet( \WP_HTML_Tag_Processor $processor, MinifySettings $settings ): bool {
		if ( SkipMarker::excludes( $processor ) || null !== $processor->get_attribute( 'data-we-cache-min' ) ) {
			return false;
		}

		if ( ! self::is_stylesheet_link( $processor ) ) {
			return false;
		}

		$href = $processor->get_attribute( 'href' );

		if ( ! is_string( $href ) || '' === $href || $this->is_excluded( $href, $settings ) ) {
			return false;
		}

		$url = $this->styles->store( $href, $settings->max_bytes() );

		if ( null === $url ) {
			return false;
		}

		$processor->set_attribute( 'href', $url );
		$processor->set_attribute( 'data-we-cache-min', AssetStore::KIND_CSS );

		return true;
	}

	/**
	 * Minifies one local script.
	 */
	private function process_script( \WP_HTML_Tag_Processor $processor, MinifySettings $settings ): bool {
		if ( SkipMarker::excludes( $processor ) || null !== $processor->get_attribute( 'data-we-cache-min' ) ) {
			return false;
		}

		$src = $processor->get_attribute( 'src' );

		if ( ! is_string( $src ) || '' === $src ) {
			return false;
		}

		$type = $processor->get_attribute( 'type' );

		if ( is_string( $type ) && ! in_array( strtolower( trim( $type ) ), self::javascript_types(), true ) ) {
			return false;
		}

		if ( $this->is_excluded( $src, $settings ) ) {
			return false;
		}

		$url = $this->scripts->store( $src, $settings->max_bytes() );

		if ( null === $url ) {
			return false;
		}

		$processor->set_attribute( 'src', $url );
		$processor->set_attribute( 'data-we-cache-min', AssetStore::KIND_JS );

		return true;
	}

	/**
	 * @return list<string>
	 */
	private static function javascript_types(): array {
		return array( '', 'text/javascript', 'application/javascript' );
	}

	/**
	 * Whether the tag the processor is on is a stylesheet, or a preload of one.
	 */
	private static function is_stylesheet_link( \WP_HTML_Tag_Processor $processor ): bool {
		$rel = $processor->get_attribute( 'rel' );

		if ( ! is_string( $rel ) || '' === $rel ) {
			return false;
		}

		$tokens = preg_split( '#\s+#', strtolower( trim( $rel ) ) );

		if ( ! is_array( $tokens ) ) {
			return false;
		}

		if ( in_array( 'stylesheet', $tokens, true ) ) {
			return true;
		}

		$as = $processor->get_attribute( 'as' );

		return in_array( 'preload', $tokens, true ) && is_string( $as ) && 'style' === strtolower( trim( $as ) );
	}

	/**
	 * Whether the settings keep this URL out of the minifier.
	 */
	private function is_excluded( string $url, MinifySettings $settings ): bool {
		$path = Url::path( $url );
		$path = strtolower( $path );

		if ( str_contains( $path, '.min.' ) ) {
			return true;
		}

		foreach ( $settings->exclude_patterns() as $pattern ) {
			if ( str_contains( strtolower( $url ), strtolower( $pattern ) ) ) {
				return true;
			}
		}

		return false;
	}
}
