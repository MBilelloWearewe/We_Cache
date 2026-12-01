<?php
/**
 * The four CSS/JS optimizers, in the order that keeps them honest (G7).
 *
 * The pipeline is the only entry point the cache engine needs: one call, one
 * string in, one string out. It runs while WordPress is loaded (D10), on the
 * markup that is about to be stored, and it is pure with respect to the page: the
 * same input and the same files always produce the same output, which is what
 * makes a page cache safe.
 *
 * Order and why:
 *
 * 1. `CssAsync\Stylesheets` — it matches the stylesheet URLs the site actually
 *    prints, so it has to run before the minifier rewrites them to cache URLs.
 * 2. `Minify\Assets` — minifies what is still a stylesheet, including the ones
 *    step 1 turned into preloads, and the local scripts the page uses.
 * 3. `JsDelay\Delay` — first, because deferring a script that is about to be
 *    delayed would only add a `defer` the loader has to remove again.
 * 4. `JsDefer\Deferral` — last: it skips anything already rewritten.
 *
 * Every step is a no-op when its settings are off, and each one marks what it
 * touched, so a second run over an already optimized page changes nothing.
 *
 * Nothing in here throws on bad input by design: a page with broken markup must
 * still be cached, not lost. The catch-all exists for the code path a future
 * dependency could take, and it returns the original document.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache\Optimizer;

use WeCache\Optimizer\CssAsync\Stylesheets;
use WeCache\Optimizer\JsDefer\Deferral;
use WeCache\Optimizer\JsDelay\Delay;
use WeCache\Optimizer\Minify\AssetStore;
use WeCache\Optimizer\Minify\Assets;
use WeCache\Optimizer\Minify\MatthiasmullieMinifier;
use WeCache\Optimizer\Minify\Minifier;
use WeCache\Optimizer\Settings\OptimizerSettings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Pipeline {

	private Context $context;

	private Minifier $minifier;

	private ?Assets $assets = null;

	/**
	 * Public URL of the external async-CSS loader, or ''.
	 */
	private string $css_loader_url;

	/**
	 * @param Context       $context        Where the site lives.
	 * @param Minifier|null $minifier       Minifier to use; the shipped adapter by default.
	 * @param string        $css_loader_url Public URL of `assets/js/css-loader.js`, used only
	 *                                      when a strict CSP forbids the inline swap.
	 */
	public function __construct( Context $context, ?Minifier $minifier = null, string $css_loader_url = '' ) {
		$this->context        = $context;
		$this->minifier       = $minifier ?? new MatthiasmullieMinifier();
		$this->css_loader_url = $css_loader_url;
	}

	/**
	 * Optimizes a page just before it is stored.
	 *
	 * @param string $html     Document as WordPress produced it.
	 * @param OptimizerSettings $settings Settings of the four optimizers.
	 */
	public function apply( string $html, OptimizerSettings $settings ): string {
		if ( '' === trim( $html ) || ! $settings->is_active() ) {
			return $html;
		}

		try {
			$html = ( new Stylesheets( $this->css_loader_url ) )->apply( $html, $settings->css_async() );

			if ( $settings->minify()->enabled() ) {
				$html = $this->assets()->apply( $html, $settings->minify() );
			}

			$html = ( new Delay() )->apply( $html, $this->context, $settings->js_delay() );
			$html = ( new Deferral() )->apply( $html, $this->context, $settings->js_defer() );
		} catch ( \Throwable $exception ) {
			// A page that cannot be optimized is still a page: store it as it is.
			return $html;
		}

		return $html;
	}

	/**
	 * The G7.1 optimizer, built on first use so a page without minification
	 * never touches the filesystem.
	 */
	private function assets(): Assets {
		if ( null === $this->assets ) {
			$this->assets = new Assets(
				new AssetStore( $this->context, AssetStore::KIND_CSS, $this->minifier ),
				new AssetStore( $this->context, AssetStore::KIND_JS, $this->minifier )
			);
		}

		return $this->assets;
	}
}
