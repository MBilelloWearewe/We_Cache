<?php
/**
 * Deferring scripts that are safe to defer (G7.3).
 *
 * Acceptance criteria from PLAN-BRECHA §6 G7.3: jQuery from a CDN with an inline
 * dependent is not deferred, `//www.googletagmanager.com/gtm.js` is recognised as
 * external, and no script that already carries `defer` is touched.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

// phpcs:disable WordPress.WP.EnqueuedResources -- Every <script> and <link> here is HTML fixture data the optimizer rewrites, not markup this code enqueues: the sniff cannot tell a string from an echo.

namespace WeCache\Tests\Unit\Optimizer\JsDefer;

use WeCache\Optimizer\JsDefer\Deferral;
use WeCache\Optimizer\Settings\JsDeferSettings;
use WeCache\Tests\Unit\Optimizer\OptimizerTestCase;

final class DeferralTest extends OptimizerTestCase {

	private function optimizer(): Deferral {
		return new Deferral();
	}

	private function enabled( bool $external = false ): JsDeferSettings {
		return new JsDeferSettings( true, JsDeferSettings::DEFAULT_EXCLUDE_PATTERNS, JsDeferSettings::DEFAULT_EXTERNAL_PATTERNS, $external );
	}

	public function test_a_local_script_is_deferred(): void {
		$html = $this->document( '', '<script id="theme-js" src="https://example.test/wp-content/themes/Divi/js/scripts.min.js?ver=4.27.9"></script>' );

		$result = $this->optimizer()->apply( $html, $this->context(), $this->enabled() );

		self::assertStringContainsString( '<script data-we-cache="defer-js" defer id="theme-js"', $result );
		self::assertStringContainsString( 'src="https://example.test/wp-content/themes/Divi/js/scripts.min.js?ver=4.27.9"', $result );
	}

	public function test_it_does_not_defer_jquery(): void {
		$html = $this->document(
			'',
			'<script id="jquery-core-js" src="https://example.test/wp-includes/js/jquery/jquery.min.js?ver=3.7.1"></script>'
			. '<script id="jquery-migrate-js" src="https://example.test/wp-includes/js/jquery/jquery-migrate.min.js?ver=3.4.1"></script>'
		);

		self::assertSame( $html, $this->optimizer()->apply( $html, $this->context(), $this->enabled() ) );
	}

	/**
	 * A script whose handle has an inline companion cannot move: the companion runs
	 * in place and would find nothing (`wp_add_inline_script`).
	 *
	 * @dataProvider inline_dependents
	 */
	public function test_a_script_with_an_inline_dependent_is_not_deferred( string $inline_id ): void {
		$html = $this->document(
			'',
			'<script id="my-plugin-js" src="https://example.test/wp-content/plugins/my-plugin/app.js"></script>'
			. '<script id="' . $inline_id . '">window.myPlugin.init();</script>'
		);

		self::assertSame( $html, $this->optimizer()->apply( $html, $this->context(), $this->enabled() ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function inline_dependents(): array {
		return array(
			'after'  => array( 'my-plugin-js-after' ),
			'before' => array( 'my-plugin-js-before' ),
		);
	}

	public function test_an_inline_companion_of_another_handle_does_not_protect_the_script(): void {
		$html = $this->document(
			'',
			'<script id="other-js-after">window.other.init();</script>'
			. '<script id="my-plugin-js" src="https://example.test/wp-content/plugins/my-plugin/app.js"></script>'
		);

		self::assertStringContainsString( '<script data-we-cache="defer-js" defer id="my-plugin-js"', $this->optimizer()->apply( $html, $this->context(), $this->enabled() ) );
	}

	/**
	 * @dataProvider untouchable_scripts
	 */
	public function test_it_never_touches_these_scripts( string $script ): void {
		$html = $this->document( '', $script );

		self::assertSame( $html, $this->optimizer()->apply( $html, $this->context(), $this->enabled() ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function untouchable_scripts(): array {
		return array(
			'already deferred'   => array( '<script defer src="https://example.test/wp-content/themes/Divi/js/scripts.min.js"></script>' ),
			'async'              => array( '<script async src="https://example.test/wp-content/themes/Divi/js/scripts.min.js"></script>' ),
			'module'             => array( '<script type="module" src="https://example.test/wp-content/themes/Divi/js/scripts.min.js"></script>' ),
			'nomodule'           => array( '<script nomodule src="https://example.test/wp-content/themes/Divi/js/scripts.min.js"></script>' ),
			'json'               => array( '<script type="application/ld+json" src="https://example.test/schema.js"></script>' ),
			'opted out'          => array( '<script src="https://example.test/wp-content/themes/Divi/js/scripts.min.js" data-no-optimize></script>' ),
			'opted out by class' => array( '<script src="https://example.test/wp-content/themes/Divi/js/scripts.min.js" class="we-cache-skip"></script>' ),
			'inline'             => array( '<script>var a = 1;</script>' ),
			'no src'             => array( '<script id="x-js"></script>' ),
			'delayed by G7.4'    => array( '<script type="text/we-cache-delay" data-src="https://example.test/wp-content/themes/Divi/js/scripts.min.js"></script>' ),
			'consent plugin'     => array( '<script id="webtoffee-cookie-consent-js" src="https://example.test/wp-content/plugins/webtoffee-cookie-consent/lite/frontend/js/script.min.js"></script>' ),
			'a deferred script'  => array( '<script data-we-cache="defer-js" defer src="https://example.test/wp-content/themes/Divi/js/scripts.min.js"></script>' ),
		);
	}

	public function test_a_script_delivered_by_another_domain_is_not_deferred_by_default(): void {
		$html = $this->document( '', '<script src="https://cdn.example.org/lib.js"></script>' );

		self::assertSame( $html, $this->optimizer()->apply( $html, $this->context(), $this->enabled() ) );
	}

	public function test_a_tracker_is_never_deferred_even_when_external_deferral_is_on(): void {
		$html = $this->document(
			'',
			'<script src="//www.googletagmanager.com/gtm.js?id=GTM-XXXXXXX"></script>'
			. '<script src="https://connect.facebook.net/es_LA/fbevents.js"></script>'
		);

		$result = $this->optimizer()->apply( $html, $this->context(), $this->enabled( true ) );

		self::assertSame( $html, $result );
		self::assertTrue( $this->context()->is_external( '//www.googletagmanager.com/gtm.js' ) );
	}

	public function test_external_deferral_defers_other_third_parties(): void {
		$html = $this->document( '', '<script src="https://cdn.example.org/lib.js"></script>' );

		$result = $this->optimizer()->apply( $html, $this->context(), $this->enabled( true ) );

		self::assertStringContainsString( '<script data-we-cache="defer-js" defer src="https://cdn.example.org/lib.js"', $result );
	}

	public function test_the_same_site_under_another_spelling_is_still_local(): void {
		$html = $this->document(
			'',
			'<script src="https://www.example.test/wp-content/themes/Divi/js/scripts.min.js"></script>'
			. '<script src="http://example.test/wp-content/themes/Divi/js/scripts.min.js"></script>'
		);

		$result = $this->optimizer()->apply( $html, $this->context(), $this->enabled() );

		self::assertSame( 2, substr_count( $result, 'data-we-cache="defer-js"' ) );
	}

	public function test_it_is_idempotent(): void {
		$html  = $this->document( '', '<script src="https://example.test/wp-content/themes/Divi/js/scripts.min.js"></script>' );
		$once  = $this->optimizer()->apply( $html, $this->context(), $this->enabled() );
		$twice = $this->optimizer()->apply( $once, $this->context(), $this->enabled() );

		self::assertSame( $once, $twice );
	}

	public function test_it_does_nothing_when_disabled(): void {
		$html = $this->document( '', '<script src="https://example.test/wp-content/themes/Divi/js/scripts.min.js"></script>' );

		self::assertSame( $html, $this->optimizer()->apply( $html, $this->context(), new JsDeferSettings( false ) ) );
	}

	public function test_the_real_divi_home(): void {
		$html   = (string) file_get_contents( WE_CACHE_TESTS_DIR . '/fixtures/divi-home.html' );
		$result = $this->optimizer()->apply( $html, $this->context( 'https://example.com' ), $this->enabled() );

		// jQuery stays exactly where it was, with its inline companion.
		self::assertStringContainsString( '<script id="jquery-core-js" src="https://example.com/wp-includes/js/jquery/jquery.min.js?ver=3.7.1"', $result );
		self::assertStringContainsString( '<script id="jquery-js-after">', $result );

		// The consent plugin is never deferred.
		self::assertStringContainsString( '<script id="webtoffee-cookie-consent-gcm-js" src="https://example.com/wp-content/plugins/webtoffee-cookie-consent/lite/frontend/js/gcm.min.js?ver=3.5.6"', $result );

		// The theme and the builder's admin bundle are deferred, and only those.
		self::assertStringContainsString( '<script data-we-cache="defer-js" defer id="divi-custom-script-js"', $result );
		self::assertStringContainsString( '<script data-we-cache="defer-js" defer id="et-core-common-js"', $result );
		self::assertSame( 2, substr_count( $result, 'data-we-cache="defer-js"' ) );
	}
}
