<?php
/**
 * Turning stylesheets non-blocking, without an unstyled flash (G7.2).
 *
 * Acceptance criteria from PLAN-BRECHA §6 G7.2: a stylesheet with a `media`
 * query keeps it, and an existing `onload` is never duplicated (M13).
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

// phpcs:disable WordPress.WP.EnqueuedResources -- Every <script> and <link> here is HTML fixture data the optimizer rewrites, not markup this code enqueues: the sniff cannot tell a string from an echo.

namespace WeCache\Tests\Unit\Optimizer\CssAsync;

use WeCache\Optimizer\CssAsync\Stylesheets;
use WeCache\Optimizer\Settings\CssAsyncSettings;
use WeCache\Tests\Unit\Optimizer\OptimizerTestCase;

final class StylesheetsTest extends OptimizerTestCase {

	private function optimizer(): Stylesheets {
		return new Stylesheets();
	}

	public function test_a_matching_stylesheet_becomes_non_blocking(): void {
		$html = $this->document( '<link rel="stylesheet" id="swiper" href="https://example.test/wp-content/plugins/x/swiper.css" media="all" />' );

		$result = $this->optimizer()->apply( $html, new CssAsyncSettings( true, CssAsyncSettings::MODE_PATTERNS, array( 'swiper' ) ) );

		self::assertStringContainsString( 'media="print"', $result );
		self::assertStringContainsString( 'onload="this.onload=null;this.media=this.dataset.weCacheMedia"', $result );
		self::assertStringContainsString( 'data-we-cache-media="all"', $result );
		self::assertStringContainsString( 'data-we-cache="defer-css"', $result );
		self::assertStringContainsString( 'id="swiper"', $result );
	}

	public function test_the_original_media_query_is_kept_as_the_fallback_and_in_the_swap(): void {
		$html = $this->document( '<link rel="stylesheet" href="https://example.test/wp-content/plugins/x/mobile.css" media="(max-width: 980px)" />' );

		$result = $this->optimizer()->apply( $html, new CssAsyncSettings( true, CssAsyncSettings::MODE_PATTERNS, array( 'mobile.css' ) ) );

		self::assertStringContainsString( 'data-we-cache-media="(max-width: 980px)"', $result );
		self::assertStringContainsString(
			'<noscript><link rel="stylesheet" href="https://example.test/wp-content/plugins/x/mobile.css" media="(max-width: 980px)"></noscript>',
			$result
		);
	}

	public function test_a_stylesheet_without_media_gets_all_in_the_swap(): void {
		$html = $this->document( '<link rel="stylesheet" href="https://example.test/wp-content/plugins/x/swiper.css" />' );

		$result = $this->optimizer()->apply( $html, new CssAsyncSettings( true, CssAsyncSettings::MODE_PATTERNS, array( 'swiper' ) ) );

		self::assertStringContainsString( 'data-we-cache-media="all"', $result );
		self::assertStringContainsString(
			'<noscript><link rel="stylesheet" href="https://example.test/wp-content/plugins/x/swiper.css"></noscript>',
			$result
		);
	}

	public function test_the_fallback_is_a_blocking_copy_without_the_async_attributes(): void {
		$html = $this->document( '<link rel="stylesheet" id="x" href="https://example.test/wp-content/plugins/x/swiper.css" media="all" integrity="sha384-abc" crossorigin />' );

		$result = $this->optimizer()->apply( $html, new CssAsyncSettings( true, CssAsyncSettings::MODE_PATTERNS, array( 'swiper' ) ) );

		self::assertStringContainsString(
			'<noscript><link rel="stylesheet" href="https://example.test/wp-content/plugins/x/swiper.css" media="all" id="x" crossorigin integrity="sha384-abc"></noscript>',
			$result
		);

		$fallback = substr( $result, (int) strpos( $result, '<noscript>' ) );
		self::assertStringNotContainsString( 'onload', $fallback );
		self::assertStringNotContainsString( 'media="print"', $fallback );
		self::assertStringNotContainsString( 'data-we-cache=', $fallback );
	}

	public function test_an_existing_onload_is_never_duplicated(): void {
		$html = $this->document(
			'<link rel="stylesheet" id="divi-late" href="https://example.test/wp-content/et-cache/11/late.css" media="all" onload="this.onload=null;this.rel=\'stylesheet\'" />'
			. '<link rel="stylesheet" id="swiper" href="https://example.test/wp-content/plugins/x/swiper.css" onload="this.media=\'all\'" />'
		);

		$result = $this->optimizer()->apply( $html, new CssAsyncSettings( true, CssAsyncSettings::MODE_PATTERNS, array( 'divi-late', 'swiper' ) ) );

		// Two handler attributes in, two out: `this.onload=null` inside a value is
		// not a second handler.
		self::assertSame( 2, substr_count( $result, ' onload="' ) );
		self::assertStringNotContainsString( 'data-we-cache="defer-css"', $result );
		self::assertSame( $html, $result );
	}

	public function test_it_only_touches_matching_stylesheets(): void {
		$html = $this->document(
			'<link rel="stylesheet" href="https://example.test/wp-content/themes/divi-child/style.css" />'
			. '<link rel="stylesheet" href="https://example.test/wp-content/plugins/x/swiper.css" />'
		);

		$result = $this->optimizer()->apply( $html, new CssAsyncSettings( true, CssAsyncSettings::MODE_PATTERNS, array( 'swiper' ) ) );

		self::assertSame( 1, substr_count( $result, 'data-we-cache="defer-css"' ) );
		self::assertStringContainsString( 'href="https://example.test/wp-content/themes/divi-child/style.css" />', $result );
	}

	/**
	 * @dataProvider untouched_links
	 *
	 * @param list<string> $patterns
	 */
	public function test_it_leaves_these_stylesheets_alone( string $link, array $patterns ): void {
		$html   = $this->document( $link );
		$result = $this->optimizer()->apply( $html, new CssAsyncSettings( true, CssAsyncSettings::MODE_PATTERNS, $patterns ) );

		self::assertSame( $html, $result );
	}

	/**
	 * @return array<string, array{0: string, 1: list<string>}>
	 */
	public static function untouched_links(): array {
		return array(
			'opted out by attribute' => array( '<link rel="stylesheet" href="https://example.test/a.css" data-no-optimize />', array( 'a.css' ) ),
			'opted out by class'     => array( '<link rel="stylesheet" href="https://example.test/a.css" class="we-cache-skip" />', array( 'a.css' ) ),
			'disabled'               => array( '<link rel="stylesheet" href="https://example.test/a.css" disabled />', array( 'a.css' ) ),
			'not a stylesheet'       => array( '<link rel="preload" as="image" href="https://example.test/a.css" />', array( 'a.css' ) ),
			'not a link'             => array( '<link rel="icon" href="https://example.test/favicon.ico" />', array( 'favicon' ) ),
			'no href'                => array( '<link rel="stylesheet" />', array( 'a.css' ) ),
			'excluded pattern'       => array( '<link rel="stylesheet" href="https://example.test/a.css" />', array() ),
		);
	}

	public function test_a_stylesheet_already_made_asynchronous_is_left_alone(): void {
		$html = $this->document(
			'<link rel="stylesheet" href="https://example.test/swiper.css" media="print" onload="this.onload=null;this.media=this.dataset.weCacheMedia" data-we-cache-media="all" data-we-cache="defer-css" />'
		);

		self::assertSame( $html, $this->optimizer()->apply( $html, new CssAsyncSettings( true, CssAsyncSettings::MODE_PATTERNS, array( 'swiper' ) ) ) );
	}

	public function test_applying_it_twice_changes_nothing_more(): void {
		$html  = $this->document( '<link rel="stylesheet" href="https://example.test/wp-content/plugins/x/swiper.css" />' );
		$once  = $this->optimizer()->apply( $html, new CssAsyncSettings( true, CssAsyncSettings::MODE_PATTERNS, array( 'swiper' ) ) );
		$twice = $this->optimizer()->apply( $once, new CssAsyncSettings( true, CssAsyncSettings::MODE_PATTERNS, array( 'swiper' ) ) );

		self::assertSame( $once, $twice );
	}

	public function test_it_does_nothing_when_disabled(): void {
		$html = $this->document( '<link rel="stylesheet" href="https://example.test/swiper.css" />' );

		self::assertSame( $html, $this->optimizer()->apply( $html, new CssAsyncSettings( false, CssAsyncSettings::MODE_PATTERNS, array( 'swiper' ) ) ) );
	}

	public function test_critical_mode_inlines_the_critical_css_once_and_defers_the_rest(): void {
		$html = $this->document(
			'<link rel="stylesheet" href="https://example.test/wp-content/themes/divi-child/style.css" />'
			. '<link rel="stylesheet" href="https://example.test/wp-content/plugins/x/swiper.css" />'
		);

		$settings = new CssAsyncSettings(
			true,
			CssAsyncSettings::MODE_CRITICAL,
			array(),
			'.hero{color:red}',
			array( 'style.css' )
		);

		$result = $this->optimizer()->apply( $html, $settings );

		self::assertSame( 1, substr_count( $result, 'id="we-cache-critical"' ) );
		self::assertStringContainsString( '.hero{color:red}', $result );
		self::assertSame( 1, substr_count( $result, 'data-we-cache="defer-css"' ) );
		self::assertStringContainsString( 'href="https://example.test/wp-content/themes/divi-child/style.css" />', $result );

		// The critical block lands right before the first deferred stylesheet: the
		// blocking theme CSS is already there, so the page-specific rules come last
		// in the cascade, which is what makes them win.
		self::assertLessThan(
			(int) strpos( $result, '<link data-we-cache-media' ),
			(int) strpos( $result, 'id="we-cache-critical"' )
		);
	}

	public function test_critical_mode_does_not_duplicate_the_inline_block(): void {
		$html = $this->document( '<link rel="stylesheet" href="https://example.test/wp-content/plugins/x/swiper.css" />' );

		$settings = new CssAsyncSettings( true, CssAsyncSettings::MODE_CRITICAL, array(), '.hero{color:red}' );
		$once     = $this->optimizer()->apply( $html, $settings );
		$twice    = $this->optimizer()->apply( $once, $settings );

		self::assertSame( 1, substr_count( $twice, 'id="we-cache-critical"' ) );
		self::assertSame( $once, $twice );
	}

	public function test_critical_mode_without_critical_css_changes_nothing(): void {
		$html = $this->document( '<link rel="stylesheet" href="https://example.test/swiper.css" />' );

		$settings = new CssAsyncSettings( true, CssAsyncSettings::MODE_CRITICAL, array(), '' );

		self::assertSame( $html, $this->optimizer()->apply( $html, $settings ) );
	}

	public function test_a_strict_script_policy_keeps_every_stylesheet_blocking(): void {
		$html = $this->document( '<link rel="stylesheet" href="https://example.test/swiper.css" />' );

		$settings = new CssAsyncSettings( true, CssAsyncSettings::MODE_PATTERNS, array( 'swiper' ), '', array(), array(), "script-src 'self'" );

		self::assertSame( $html, $this->optimizer()->apply( $html, $settings ) );
	}

	public function test_a_strict_style_policy_keeps_the_critical_css_out(): void {
		$html = $this->document( '<link rel="stylesheet" href="https://example.test/swiper.css" />' );

		$settings = new CssAsyncSettings( true, CssAsyncSettings::MODE_CRITICAL, array(), '.hero{color:red}', array(), array(), "style-src 'self'" );

		$result = $this->optimizer()->apply( $html, $settings );

		self::assertStringNotContainsString( 'we-cache-critical', $result );
		self::assertSame( $html, $result );
	}

	public function test_the_real_divi_home_keeps_divis_asynchronous_links_intact(): void {
		$html     = (string) file_get_contents( WE_CACHE_TESTS_DIR . '/fixtures/divi-home.html' );
		$settings = new CssAsyncSettings( true, CssAsyncSettings::MODE_PATTERNS, array( 'swiper', 'magnific', 'animate.css', 'readmore', 'lightbox' ) );

		self::assertSame( 2, substr_count( $html, ' onload="' ) );

		$result = $this->optimizer()->apply( $html, $settings );

		// Divi's two late stylesheets already manage themselves: they keep their
		// single handler, and the four matching Supreme Modules sheets are deferred.
		self::assertSame( 2, substr_count( $result, 'this.onload=null;this.rel=' ) );
		self::assertSame( 4, substr_count( $result, 'data-we-cache="defer-css"' ) );
		// Two of Divi's own plus one per deferred stylesheet, and never a second one.
		self::assertSame( 6, substr_count( $result, ' onload="' ) );
		// Four fallbacks added, plus the GTM iframe the page already had.
		self::assertSame( 5, substr_count( $result, '<noscript>' ) );
		self::assertStringContainsString( 'ns.html?id=GTM-XXXXXXX', $result );
		self::assertStringContainsString( 'id=\'divi-dynamic-late-css\'', $result );
		self::assertStringContainsString( 'id=\'divi-style-css\' href=\'https://example.com/wp-content/themes/Divi-child/style.css?ver=4.27.9\' media=\'all\' />', $result );
	}
}
