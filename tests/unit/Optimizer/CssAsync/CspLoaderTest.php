<?php
/**
 * Async CSS under a strict Content-Security-Policy (G7.2).
 *
 * The optimizer's normal swap is an inline `onload` handler, which
 * `script-src` without `'unsafe-inline'` forbids. The degradation used to be
 * "do nothing"; it now has a second, working answer: the same stylesheets are
 * deferred and `assets/js/css-loader.js` — the external script the policy does
 * allow — installs the identical swap. With no loader URL configured the
 * optimizer still refuses to touch the page, because a stylesheet stuck on
 * `media="print"` is an unstyled page.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

// phpcs:disable WordPress.WP.EnqueuedResources -- Every <script> and <link> here is HTML fixture data the optimizer rewrites, not markup this code enqueues: the sniff cannot tell a string from an echo.

namespace WeCache\Tests\Unit\Optimizer\CssAsync;

use WeCache\Optimizer\CssAsync\Stylesheets;
use WeCache\Optimizer\Settings\CssAsyncSettings;
use WeCache\Tests\Unit\Optimizer\OptimizerTestCase;

final class CspLoaderTest extends OptimizerTestCase {

	private const LOADER_URL = 'https://example.test/wp-content/plugins/we-cache/assets/js/css-loader.js';

	private const STRICT_POLICY = "default-src 'self'; script-src 'self'; style-src 'self'";

	private function settings( string $csp = self::STRICT_POLICY, string $mode = CssAsyncSettings::MODE_PATTERNS ): CssAsyncSettings {
		return new CssAsyncSettings( true, $mode, array( 'swiper' ), '', CssAsyncSettings::DEFAULT_KEEP_BLOCKING, array(), $csp );
	}

	private function with_loader(): Stylesheets {
		return new Stylesheets( self::LOADER_URL );
	}

	public function test_a_strict_policy_defers_the_stylesheet_with_an_external_loader(): void {
		$html = $this->document( '<link rel="stylesheet" href="https://example.test/wp-content/plugins/x/swiper.css" media="all" />' );

		$result = $this->with_loader()->apply( $html, $this->settings() );

		self::assertStringContainsString( 'media="print"', $result, 'the sheet still stops blocking rendering' );
		self::assertStringContainsString( 'data-we-cache-media="all"', $result, 'the loader reads the real value from here' );
		self::assertStringContainsString( 'data-we-cache="defer-css"', $result, 'the selector the loader looks for' );
		self::assertStringNotContainsString( 'onload=', $result, 'an inline handler would be blocked, and is the bug' );
		self::assertStringContainsString( '<noscript><link rel="stylesheet" href="https://example.test/wp-content/plugins/x/swiper.css" media="all"></noscript>', $result );
	}

	public function test_the_loader_is_one_deferred_script_before_the_first_sheet(): void {
		$html = $this->document(
			'<link rel="stylesheet" href="https://example.test/wp-content/plugins/x/swiper.css" />'
			. '<link rel="stylesheet" href="https://example.test/wp-content/plugins/x/swiper-two.css" />'
		);

		$result = $this->with_loader()->apply( $html, $this->settings() );

		$tag = '<script src="' . self::LOADER_URL . '" data-we-cache="css-loader" defer></script>';

		self::assertSame( 1, substr_count( $result, $tag ), 'one loader per page, not one per stylesheet' );
		self::assertSame( 2, substr_count( $result, 'data-we-cache="defer-css"' ), 'both sheets are deferred' );
		self::assertLessThan(
			strpos( $result, 'data-we-cache="defer-css"' ),
			strpos( $result, $tag ),
			'the loader has to come before the sheets it fixes'
		);
	}

	public function test_the_loader_url_has_to_be_same_origin(): void {
		$html = '<!DOCTYPE html><html><head><meta charset="utf-8"><link rel="stylesheet" href="/swiper.css"></head><body></body></html>';

		foreach ( array( 'javascript:alert(1)', '//cdn.example.test/css-loader.js', 'data:text/javascript,1', 'css-loader.js', '' ) as $url ) {
			$result = ( new Stylesheets( $url ) )->apply( $html, $this->settings() );

			self::assertSame( $html, $result, 'the optimizer must not defer without a loader it can trust: ' . $url );
		}
	}

	public function test_a_loader_url_is_escaped_when_written(): void {
		$html     = '<!DOCTYPE html><html><head><meta charset="utf-8"><link rel="stylesheet" href="/swiper.css"></head><body></body></html>';
		$settings = $this->settings();

		$result = ( new Stylesheets( '/plugin/assets/js/css-loader.js?a=1&b=2' ) )->apply( $html, $settings );

		self::assertStringContainsString( '/plugin/assets/js/css-loader.js?a=1&amp;b=2', $result );
	}

	public function test_the_second_pass_is_a_no_op(): void {
		$html = $this->document( '<link rel="stylesheet" href="https://example.test/wp-content/plugins/x/swiper.css" />' );

		$once  = $this->with_loader()->apply( $html, $this->settings() );
		$twice = $this->with_loader()->apply( $once, $this->settings() );

		self::assertSame( $once, $twice, 'a stored page keeps exactly one loader and one copy of each sheet' );
		self::assertSame( 1, substr_count( $twice, 'data-we-cache="css-loader"' ) );
	}

	public function test_a_strict_policy_without_a_loader_still_changes_nothing(): void {
		$html = $this->document( '<link rel="stylesheet" href="https://example.test/wp-content/plugins/x/swiper.css" />' );

		self::assertSame( $html, ( new Stylesheets() )->apply( $html, $this->settings() ) );
	}

	public function test_critical_css_still_needs_style_src_to_allow_it(): void {
		$html = $this->document( '<link rel="stylesheet" href="https://example.test/wp-content/plugins/x/swiper.css" />' );

		$settings = new CssAsyncSettings( true, CssAsyncSettings::MODE_CRITICAL, array(), '.hero{color:red}', array(), array(), "script-src 'self' 'unsafe-inline'; style-src 'self'" );

		self::assertSame( $html, $this->with_loader()->apply( $html, $settings ), 'inline critical CSS would be dropped by the policy' );
	}

	public function test_a_permissive_policy_keeps_the_inline_handler(): void {
		$html = $this->document( '<link rel="stylesheet" href="https://example.test/wp-content/plugins/x/swiper.css" />' );

		$result = $this->with_loader()->apply( $html, $this->settings( "script-src 'self' 'unsafe-inline'" ) );

		self::assertStringContainsString( 'onload="this.onload=null;this.media=this.dataset.weCacheMedia"', $result );
		self::assertStringNotContainsString( 'data-we-cache="css-loader"', $result, 'no extra request when the inline handler works' );
	}

	public function test_the_loader_ships_its_contract(): void {
		$source   = (string) file_get_contents( WE_CACHE_PLUGIN_DIR . 'assets/js/css-loader.js' );
		$minified = (string) file_get_contents( WE_CACHE_PLUGIN_DIR . 'assets/js/css-loader.min.js' );

		foreach ( array( $source, $minified ) as $file ) {
			self::assertStringContainsString( 'defer-css', $file );
			self::assertStringContainsString( 'data-we-cache-media', $file );
			self::assertStringContainsString( 'weCacheCss', $file, 'a second copy of the loader must not re-arm the swap' );
			self::assertStringNotContainsString( 'eval(', $file );
			self::assertStringNotContainsString( 'new Function', $file );
			self::assertStringNotContainsString( 'document.write', $file );
		}

		self::assertLessThan( 1024, (int) filesize( WE_CACHE_PLUGIN_DIR . 'assets/js/css-loader.min.js' ) );
		self::assertLessThanOrEqual( (int) filesize( WE_CACHE_PLUGIN_DIR . 'assets/js/css-loader.js' ), (int) filesize( WE_CACHE_PLUGIN_DIR . 'assets/js/css-loader.min.js' ) );
	}
}
