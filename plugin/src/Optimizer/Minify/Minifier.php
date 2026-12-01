<?php
/**
 * The only thing the plugin knows about a minifier library.
 *
 * The library (`matthiasmullie/minify`, namespace-prefixed, see
 * `plugin/vendor-prefixed/`) ships inside the plugin and is reached through
 * `MatthiasmullieMinifier`. Keeping it behind this interface is what lets
 * `Integration\FontSwapMinifier` decorate the CSS side with the `font-display:
 * swap` of G8.4 without the optimizer module knowing about `WeCache\Media`, and
 * what keeps a future swap of library a one-file change.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache\Optimizer\Minify;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface Minifier {

	/**
	 * @param string $css Stylesheet source.
	 *
	 * @return string Minified stylesheet, or the input when it cannot be minified.
	 */
	public function minify_css( string $css ): string;

	/**
	 * @param string $js Script source.
	 *
	 * @return string Minified script, or the input when it cannot be minified.
	 */
	public function minify_js( string $js ): string;
}
