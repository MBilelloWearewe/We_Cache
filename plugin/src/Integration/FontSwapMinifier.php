<?php
/**
 * Gives the CSS minifier the `font-display: swap` decoration of G8.4.
 *
 * `WeCache\Optimizer\Pipeline` accepts any `Minify\Minifier`, which is the seam
 * this class uses: `WeCache\Media\Fonts` owns the `@font-face` rule and must not
 * be reached from the optimizer module (the two modules do not know each other).
 *
 * Order matters and is the whole point: the swap is applied **after**
 * minification, because the minifier can rewrite and re-order the `@font-face`
 * blocks, and **before** the CSS is moved to its new URL, because the `url()`
 * rewriting of `CssUrls` already happened on the input.
 *
 * @package WeCache\Integration
 */

declare(strict_types=1);

namespace WeCache\Integration;

use WeCache\Media\Fonts;
use WeCache\Optimizer\Minify\Minifier;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class FontSwapMinifier implements Minifier {

	private Minifier $inner;

	private Fonts $fonts;

	/**
	 * @param Minifier $inner Minifier that does the actual work.
	 * @param Fonts    $fonts Fonts module, for `font_display_swap()`.
	 */
	public function __construct( Minifier $inner, Fonts $fonts ) {
		$this->inner = $inner;
		$this->fonts = $fonts;
	}

	/**
	 * Minifies a stylesheet and adds `font-display: swap` where it is missing.
	 *
	 * @param string $css Stylesheet source.
	 *
	 * @return string Minified stylesheet.
	 */
	public function minify_css( string $css ): string {
		return $this->fonts->font_display_swap( $this->inner->minify_css( $css ) );
	}

	/**
	 * Scripts are untouched by the font decoration: the inner minifier decides.
	 *
	 * @param string $js Script source.
	 *
	 * @return string Minified script.
	 */
	public function minify_js( string $js ): string {
		return $this->inner->minify_js( $js );
	}
}
