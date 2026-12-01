<?php
/**
 * The four optimizers working together on a page (G7).
 *
 * Each module is tested on its own; this pins the contract the cache engine will
 * rely on: one call, a document in and a document out, no leftovers from the
 * rewriting (markers, placeholders), no optimizer undoing another one, and the
 * same result when the page is optimized twice.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

// phpcs:disable WordPress.WP.EnqueuedResources -- Every <script> and <link> here is HTML fixture data the optimizer rewrites, not markup this code enqueues: the sniff cannot tell a string from an echo.

namespace WeCache\Tests\Unit\Optimizer;

use WeCache\Optimizer\Pipeline;
use WeCache\Optimizer\Settings\CssAsyncSettings;
use WeCache\Optimizer\Settings\JsDeferSettings;
use WeCache\Optimizer\Settings\JsDelaySettings;
use WeCache\Optimizer\Settings\MinifySettings;
use WeCache\Optimizer\Settings\OptimizerSettings;

final class PipelineTest extends OptimizerTestCase {

	private function everything(): OptimizerSettings {
		return new OptimizerSettings(
			new MinifySettings( true ),
			new CssAsyncSettings( true, CssAsyncSettings::MODE_PATTERNS, array( 'swiper' ) ),
			new JsDeferSettings( true ),
			new JsDelaySettings( true )
		);
	}

	public function test_with_everything_off_the_document_is_untouched(): void {
		$html = $this->document( '<link rel="stylesheet" href="https://example.test/wp-content/plugins/x/swiper.css" />' );

		self::assertSame( $html, ( new Pipeline( $this->context() ) )->apply( $html, new OptimizerSettings() ) );
	}

	public function test_an_empty_document_stays_empty(): void {
		self::assertSame( '', ( new Pipeline( $this->context() ) )->apply( '', $this->everything() ) );
	}

	public function test_it_runs_the_four_optimizers_in_one_pass(): void {
		$this->write_file( 'wp-content/plugins/supreme-modules/public/css/swiper.css', '.swiper{color:#FFFFFF}' );
		$this->write_file( 'wp-content/plugins/supreme-modules/public/js/app.js', "/* app */\nfunction app() { return 1; }" );

		$html = $this->document(
			'<link rel="stylesheet" href="https://example.test/wp-content/plugins/supreme-modules/public/css/swiper.css" />',
			'<script src="https://example.test/wp-content/plugins/supreme-modules/public/js/app.js"></script>'
			. '<script src="https://www.googletagmanager.com/gtag/js?id=G-1"></script>'
		);

		$result = ( new Pipeline( $this->context() ) )->apply( $html, $this->everything() );

		// G7.2: non-blocking, with the fallback.
		self::assertStringContainsString( 'data-we-cache="defer-css"', $result );
		self::assertStringContainsString( '<noscript>', $result );
		// G7.1: minified and moved, fallback included.
		self::assertSame( 2, substr_count( $result, 'assets/css/' ) );
		self::assertStringContainsString( 'assets/js/', $result );
		// G7.4: the tracker is delayed, with one loader.
		self::assertStringContainsString( 'data-src="https://www.googletagmanager.com/gtag/js?id=G-1"', $result );
		self::assertSame( 1, substr_count( $result, 'delay.js' ) );
		// G7.3: the local script that was not delayed is deferred.
		self::assertStringContainsString( 'data-we-cache="defer-js"', $result );
		// Nothing of the machinery leaks into the page.
		self::assertStringNotContainsString( 'data-we-cache-insert', $result );
		self::assertStringNotContainsString( '{tag}', $result );
	}

	public function test_a_delayed_script_is_never_also_deferred(): void {
		$html = $this->document( '', '<script src="https://cdn.example.org/lib.js"></script>' );

		$settings = new OptimizerSettings(
			null,
			null,
			new JsDeferSettings( true, JsDeferSettings::DEFAULT_EXCLUDE_PATTERNS, JsDeferSettings::DEFAULT_EXTERNAL_PATTERNS, true ),
			new JsDelaySettings( true, JsDelaySettings::MODE_WHITELIST, 10, array( 'cdn.example.org' ) )
		);

		$result = ( new Pipeline( $this->context() ) )->apply( $html, $settings );

		self::assertStringContainsString( 'type="text/we-cache-delay"', $result );
		self::assertSame( 0, preg_match( '#<script[^>]*type="text/we-cache-delay"[^>]*\sdefer#i', $result ) );
		self::assertStringNotContainsString( 'data-we-cache="defer-js"', $result );
	}

	public function test_optimizing_twice_is_the_same_as_optimizing_once(): void {
		$this->write_file( 'wp-content/plugins/supreme-modules/public/css/swiper.css', '.swiper{color:#FFFFFF}' );

		$html = $this->document(
			'<link rel="stylesheet" href="https://example.test/wp-content/plugins/supreme-modules/public/css/swiper.css" />',
			'<script src="https://example.test/wp-content/plugins/supreme-modules/public/js/app.js"></script>'
			. '<script src="https://www.googletagmanager.com/gtag/js?id=G-1"></script>'
		);

		$pipeline = new Pipeline( $this->context() );
		$once     = $pipeline->apply( $html, $this->everything() );
		$twice    = $pipeline->apply( $once, $this->everything() );

		self::assertSame( $once, $twice );
	}

	public function test_opted_out_elements_survive_every_optimizer(): void {
		$this->write_file( 'wp-content/plugins/supreme-modules/public/css/swiper.css', '.swiper{color:red}' );
		$this->write_file( 'wp-content/plugins/supreme-modules/public/js/app.js', 'var app = 1;' );

		$link   = '<link rel="stylesheet" href="https://example.test/wp-content/plugins/supreme-modules/public/css/swiper.css" data-no-optimize />';
		$script = '<script src="https://example.test/wp-content/plugins/supreme-modules/public/js/app.js" class="we-cache-skip"></script>';
		$html   = $this->document( $link, $script );

		$result = ( new Pipeline( $this->context() ) )->apply( $html, $this->everything() );

		self::assertStringContainsString( $link, $result );
		self::assertStringContainsString( $script, $result );
	}

	/**
	 * The real cached home page of a site with Divi, with the files it references.
	 *
	 * What matters here is that a 234 KB document of real markup comes out the
	 * other side intact: the design does not change (S4), the consent plugin and
	 * jQuery stay where they are, and nothing of the rewriting machinery leaks.
	 */
	public function test_the_real_divi_home(): void {
		$this->write_file( 'wp-content/plugins/supreme-modules-pro-for-divi/public/css/swiper.css', '.swiper{color:#FFFFFF;background:url(../img/a.png)}' );
		$this->write_file( 'wp-content/plugins/supreme-modules-pro-for-divi/public/css/animate.css', '.animated{animation:none}' );

		$html = (string) file_get_contents( WE_CACHE_TESTS_DIR . '/fixtures/divi-home.html' );

		$settings = new OptimizerSettings(
			new MinifySettings( true ),
			new CssAsyncSettings( true, CssAsyncSettings::MODE_PATTERNS, array( 'swiper', 'animate.css' ) ),
			new JsDeferSettings( true ),
			new JsDelaySettings( true )
		);

		$result = ( new Pipeline( $this->context( 'https://example.com' ) ) )->apply( $html, $settings );

		self::assertStringEndsWith( "</html>\n", $result );
		self::assertStringNotContainsString( 'data-we-cache-insert', $result );
		self::assertStringNotContainsString( '{tag}', $result );

		// The design: the theme stylesheet and Divi's own asynchronous links.
		self::assertStringContainsString( 'id=\'divi-style-css\' href=\'https://example.com/wp-content/themes/Divi-child/style.css?ver=4.27.9\' media=\'all\' />', $result );
		self::assertStringContainsString( 'id=\'divi-dynamic-late-css\'', $result );

		// Consent and jQuery are untouched; GTM is delayed once, with one loader.
		self::assertStringContainsString( '<script id="webtoffee-cookie-consent-gcm-js" src="https://example.com/wp-content/plugins/webtoffee-cookie-consent/lite/frontend/js/gcm.min.js?ver=3.5.6"', $result );
		self::assertStringContainsString( '<script id="jquery-core-js" src="https://example.com/wp-includes/js/jquery/jquery.min.js?ver=3.7.1"', $result );
		self::assertStringContainsString( "GTM-XXXXXXX');</script>", $result );
		self::assertSame( 1, substr_count( $result, 'delay.js' ) );
		self::assertStringContainsString( 'ns.html?id=GTM-XXXXXXX', $result );

		// Two stylesheets minified (link and its noscript fallback), the rest untouched.
		self::assertStringContainsString( 'assets/css/', $result );

		// The document is not smaller by accident: minification only touches files.
		self::assertGreaterThan( (int) ( strlen( $html ) * 0.9 ), strlen( $result ) );
	}
}
