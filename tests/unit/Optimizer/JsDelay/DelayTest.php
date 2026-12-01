<?php
/**
 * Delaying third-party scripts until the first interaction (G7.4).
 *
 * Acceptance criteria from PLAN-BRECHA §6 G7.4: the allow-listed third parties only
 * load after an interaction, in the order they appear, and the WebToffee consent
 * (GCM) scripts are never delayed.
 *
 * The site's own GTM is loaded by the standard inline bootstrap, not by a
 * `<script src>`: that snippet is the one this optimizer has to catch, and it is
 * pinned with the real markup from the cached home page.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

// phpcs:disable WordPress.WP.EnqueuedResources -- Every <script> and <link> here is HTML fixture data the optimizer rewrites, not markup this code enqueues: the sniff cannot tell a string from an echo.

namespace WeCache\Tests\Unit\Optimizer\JsDelay;

use WeCache\Optimizer\JsDelay\Delay;
use WeCache\Optimizer\Settings\JsDelaySettings;
use WeCache\Tests\Unit\Optimizer\OptimizerTestCase;

final class DelayTest extends OptimizerTestCase {

	private const GTM_BOOTSTRAP = <<<'HTML'
<script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':
new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],
j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src=
'https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);
})(window,document,'script','dataLayer','GTM-XXXXXXX');</script>
HTML;

	private function optimizer(): Delay {
		return new Delay();
	}

	private function enabled( string $mode = JsDelaySettings::MODE_WHITELIST, bool $safe_mode = true, int $timeout = JsDelaySettings::DEFAULT_TIMEOUT, string $loader_url = '' ): JsDelaySettings {
		return new JsDelaySettings(
			true,
			$mode,
			$timeout,
			JsDelaySettings::DEFAULT_WHITELIST,
			JsDelaySettings::DEFAULT_NEVER_DELAY,
			JsDelaySettings::DEFAULT_INLINE_PATTERNS,
			$safe_mode,
			$loader_url
		);
	}

	/**
	 * Every `<script>` start tag, in document order.
	 *
	 * @return list<string>
	 */
	private function scripts( string $html ): array {
		preg_match_all( '#<script\b[^>]*>#i', $html, $matches );

		return $matches[0];
	}

	public function test_a_whitelisted_third_party_is_turned_into_a_delayed_script(): void {
		$html = $this->document( '', '<script async src="https://www.googletagmanager.com/gtag/js?id=G-ABC123"></script>' );

		$result = $this->optimizer()->apply( $html, $this->context(), $this->enabled() );
		$tags   = $this->scripts( $result );

		self::assertCount( 2, $tags, 'the loader plus the delayed script: ' . $result );
		self::assertStringContainsString( 'delay.js', $tags[0] );

		$delayed = $tags[1];
		self::assertStringContainsString( 'type="text/we-cache-delay"', $delayed );
		self::assertStringContainsString( 'data-src="https://www.googletagmanager.com/gtag/js?id=G-ABC123"', $delayed );
		self::assertSame( 0, preg_match( '#<script[^>]*\ssrc="#i', $delayed ), 'a delayed script must not keep src' );
	}

	public function test_the_gtm_inline_bootstrap_is_delayed_and_keeps_its_code(): void {
		$html = $this->document( self::GTM_BOOTSTRAP );

		$result = $this->optimizer()->apply( $html, $this->context(), $this->enabled() );

		self::assertStringContainsString( 'type="text/we-cache-delay"', $result );
		self::assertStringContainsString( "event:'gtm.js'", $result );
		self::assertStringContainsString( 'GTM-XXXXXXX', $result );
		self::assertSame( 0, preg_match( '#<script[^>]*\sdata-src="#i', $result ), 'an inline script has no source to move' );
	}

	public function test_the_scripts_keep_their_order(): void {
		$html = $this->document(
			'',
			'<script src="https://www.googletagmanager.com/gtag/js?id=G-1"></script>'
			. '<script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}gtag("js",new Date());</script>'
			. '<script src="https://script.crazyegg.com/pages/scripts/0000/0000.js"></script>'
		);

		$result = $this->optimizer()->apply( $html, $this->context(), $this->enabled() );

		$gtm      = (int) strpos( $result, 'gtag/js?id=G-1' );
		$inline   = (int) strpos( $result, 'function gtag()' );
		$crazyegg = (int) strpos( $result, 'crazyegg.com' );

		self::assertGreaterThan( 0, $gtm );
		self::assertGreaterThan( $gtm, $inline );
		self::assertGreaterThan( $inline, $crazyegg );
		self::assertSame( 3, substr_count( $result, 'type="text/we-cache-delay"' ) );
	}

	public function test_the_consent_scripts_are_never_delayed(): void {
		$html = $this->document(
			'',
			'<script id="webtoffee-cookie-consent-gcm-js" src="https://example.test/wp-content/plugins/webtoffee-cookie-consent/lite/frontend/js/gcm.min.js?ver=3.5.6"></script>'
			. '<script id="webtoffee-cookie-consent-js" src="https://example.test/wp-content/plugins/webtoffee-cookie-consent/lite/frontend/js/script.min.js?ver=3.5.6"></script>'
			. '<script id="webtoffee-cookie-consent-js-extra">var wcc_cookie = {"cookie_banner":{}};</script>'
		);

		self::assertSame( $html, $this->optimizer()->apply( $html, $this->context(), $this->enabled() ) );
	}

	public function test_an_allow_list_entry_cannot_override_the_consent_exclusion(): void {
		$html = $this->document( '', '<script src="https://consent.example.test/webtoffee/gcm.min.js"></script>' );

		$settings = new JsDelaySettings( true, JsDelaySettings::MODE_WHITELIST, 10, array( 'consent.example.test' ) );

		self::assertSame( $html, $this->optimizer()->apply( $html, $this->context(), $settings ) );
	}

	public function test_a_third_party_outside_the_allow_list_is_left_alone(): void {
		$html = $this->document( '', '<script src="https://cdn.example.org/lib.js"></script>' );

		self::assertSame( $html, $this->optimizer()->apply( $html, $this->context(), $this->enabled() ) );
	}

	public function test_aggressive_mode_delays_the_theme_but_not_jquery_or_the_consent_plugin(): void {
		$html = $this->document(
			'',
			'<script id="divi-js" src="https://example.test/wp-content/plugins/supreme-modules/public/app.js"></script>'
			. '<script id="jquery-core-js" src="https://example.test/wp-includes/js/jquery/jquery.min.js"></script>'
			. '<script id="theme-js" src="https://example.test/wp-content/themes/Divi/js/scripts.js"></script>'
			. '<script id="webtoffee-cookie-consent-js" src="https://example.test/wp-content/plugins/webtoffee-cookie-consent/lite/frontend/js/script.min.js"></script>'
		);

		$result = $this->optimizer()->apply( $html, $this->context(), $this->enabled( JsDelaySettings::MODE_AGGRESSIVE ) );

		self::assertSame( 1, substr_count( $result, 'type="text/we-cache-delay"' ) );
		self::assertStringContainsString( 'data-src="https://example.test/wp-content/plugins/supreme-modules/public/app.js"', $result );
	}

	public function test_aggressive_mode_without_safe_mode_also_delays_the_theme(): void {
		$html = $this->document( '', '<script id="theme-js" src="https://example.test/wp-content/themes/Divi/js/scripts.js"></script>' );

		$result = $this->optimizer()->apply( $html, $this->context(), $this->enabled( JsDelaySettings::MODE_AGGRESSIVE, false ) );

		self::assertStringContainsString( 'type="text/we-cache-delay"', $result );
	}

	public function test_the_loader_is_inserted_once_before_the_first_delayed_script(): void {
		$html = $this->document(
			'',
			'<script src="https://example.test/wp-content/themes/Divi/js/scripts.js"></script>'
			. '<script src="https://www.googletagmanager.com/gtag/js?id=G-1"></script>'
		);

		$result = $this->optimizer()->apply( $html, $this->context(), $this->enabled( JsDelaySettings::MODE_WHITELIST, true, 15 ) );

		self::assertSame( 1, substr_count( $result, 'delay.js' ) );
		self::assertStringContainsString(
			'<script src="https://example.test/wp-content/cache/we-cache/assets/js/delay.js" data-timeout="15" defer></script>',
			$result
		);
		self::assertLessThan(
			(int) strpos( $result, 'gtag/js?id=G-1' ),
			(int) strpos( $result, 'delay.js' )
		);
	}

	public function test_the_loader_url_can_be_overridden(): void {
		$html = $this->document( '', '<script src="https://www.googletagmanager.com/gtag/js?id=G-1"></script>' );

		$result = $this->optimizer()->apply( $html, $this->context(), $this->enabled( JsDelaySettings::MODE_WHITELIST, true, 10, 'https://cdn.example.org/delay.js' ) );

		self::assertStringContainsString( '<script src="https://cdn.example.org/delay.js" data-timeout="10" defer></script>', $result );
	}

	public function test_a_zero_timeout_is_kept_as_zero(): void {
		$html = $this->document( '', '<script src="https://www.googletagmanager.com/gtag/js?id=G-1"></script>' );

		self::assertStringContainsString( 'data-timeout="0"', $this->optimizer()->apply( $html, $this->context(), $this->enabled( JsDelaySettings::MODE_WHITELIST, true, 0 ) ) );
	}

	public function test_nothing_is_added_when_no_script_is_delayed(): void {
		$html = $this->document( '', '<script src="https://example.test/wp-content/themes/Divi/js/scripts.js"></script>' );

		self::assertSame( $html, $this->optimizer()->apply( $html, $this->context(), $this->enabled() ) );
	}

	/**
	 * @dataProvider untouchable_scripts
	 */
	public function test_it_leaves_these_scripts_alone( string $script ): void {
		$html = $this->document( '', $script );

		self::assertSame( $html, $this->optimizer()->apply( $html, $this->context(), $this->enabled( JsDelaySettings::MODE_AGGRESSIVE, false ) ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function untouchable_scripts(): array {
		return array(
			'opted out'          => array( '<script src="https://www.googletagmanager.com/gtag/js?id=G-1" data-no-optimize></script>' ),
			'opted out by class' => array( '<script src="https://www.googletagmanager.com/gtag/js?id=G-1" class="we-cache-skip"></script>' ),
			'module'             => array( '<script type="module" src="https://www.googletagmanager.com/gtag/js?id=G-1"></script>' ),
			'json'               => array( '<script type="application/ld+json">{"a":1}</script>' ),
			'nomodule'           => array( '<script nomodule src="https://www.googletagmanager.com/gtag/js?id=G-1"></script>' ),
			'page bootstrap'     => array( '<script>document.documentElement.className = "js";</script>' ),
			'template'           => array( '<script type="text/template"><div></div></script>' ),
			'already delayed'    => array( '<script type="text/we-cache-delay" data-src="https://www.googletagmanager.com/gtag/js?id=G-1"></script>' ),
			'speculation rules'  => array( '<script type="speculationrules">{"prerender":[]}</script>' ),
		);
	}

	public function test_it_is_idempotent(): void {
		$html  = $this->document( '', '<script src="https://www.googletagmanager.com/gtag/js?id=G-1"></script>' );
		$once  = $this->optimizer()->apply( $html, $this->context(), $this->enabled() );
		$twice = $this->optimizer()->apply( $once, $this->context(), $this->enabled() );

		self::assertSame( $once, $twice );
		self::assertSame( 1, substr_count( $twice, 'delay.js' ) );
	}

	public function test_it_does_nothing_when_disabled(): void {
		$html = $this->document( '', '<script src="https://www.googletagmanager.com/gtag/js?id=G-1"></script>' );

		self::assertSame( $html, $this->optimizer()->apply( $html, $this->context(), new JsDelaySettings( false ) ) );
	}

	/**
	 * The URL of a real tag can carry entities (`?ver=1&amp;x=2`). The decoded value
	 * is what has to be moved, and the HTML API escapes it again on write.
	 */
	public function test_an_entity_encoded_source_is_moved_decoded(): void {
		$html = $this->document( '', '<script src="https://www.googletagmanager.com/gtag/js?id=G-1&amp;l=dataLayer"></script>' );

		$result = $this->optimizer()->apply( $html, $this->context(), $this->enabled() );
		$tags   = $this->scripts( $result );

		self::assertCount( 2, $tags, 'the loader plus the delayed script: ' . $result );
		self::assertStringContainsString( 'data-src="https://www.googletagmanager.com/gtag/js?id=G-1&amp;l=dataLayer"', $tags[1] );
		self::assertSame( 0, preg_match( '#<script[^>]*\ssrc="#i', $tags[1] ), 'a delayed script must not keep src' );
	}

	/**
	 * Only `<script>` tags are candidates. A filter that silently matched every tag
	 * would rewrite an image whose URL happens to be allow-listed.
	 */
	public function test_other_tags_are_never_rewritten(): void {
		$html = $this->document(
			'<link rel="stylesheet" href="https://www.googletagmanager.com/x.css" />',
			'<img src="https://www.googletagmanager.com/pixel.png" alt="tracker" />'
		);

		self::assertSame( $html, $this->optimizer()->apply( $html, $this->context(), $this->enabled( JsDelaySettings::MODE_AGGRESSIVE, false ) ) );
	}

	public function test_it_reports_the_hosts_it_delayed_for_resource_hints(): void {
		$html = $this->document(
			'',
			'<script src="https://www.googletagmanager.com/gtag/js?id=G-1"></script>'
			. '<script src="//connect.facebook.net/es_LA/fbevents.js"></script>'
			. '<script src="https://www.googletagmanager.com/gtm.js?id=GTM-1"></script>'
			. '<script>' . "gtag('event','x');" . '</script>'
		);

		$delayed = $this->optimizer()->apply( $html, $this->context(), $this->enabled() );

		self::assertSame(
			array( 'www.googletagmanager.com', 'connect.facebook.net' ),
			$this->optimizer()->delayed_hosts( $delayed )
		);
	}

	public function test_no_delayed_hosts_when_nothing_was_delayed(): void {
		$html = $this->document( '', '<script src="https://example.test/wp-content/themes/Divi/js/scripts.js"></script>' );

		self::assertSame( array(), $this->optimizer()->delayed_hosts( $html ) );
	}

	/**
	 * An inline delayed snippet carries its URL inside the code, not in an
	 * attribute: the standard GTM bootstrap is exactly that shape.
	 *
	 * G8.5 needs the host anyway. A `preconnect` to `www.googletagmanager.com`
	 * opens the very connection the delay exists to avoid, and it would be emitted
	 * for a host the page does not touch until the visitor interacts.
	 */
	public function test_it_reports_the_host_of_an_inline_delayed_snippet(): void {
		$gtm = "(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':"
			. "new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],"
			. "j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;"
			. "j.src='https://www.googletagmanager.com/gtm.js?id='+i+dl;"
			. "f.parentNode.insertBefore(j,f);})(window,document,'script','dataLayer','GTM-XXXXXXX');";

		$html = $this->document( '', '<script>' . $gtm . '</script>' );

		$delayed = $this->optimizer()->apply( $html, $this->context(), $this->enabled() );

		self::assertSame( 1, substr_count( $delayed, 'type="text/we-cache-delay"' ), 'the bootstrap must be delayed: ' . $delayed );
		self::assertSame( array( 'www.googletagmanager.com' ), $this->optimizer()->delayed_hosts( $delayed ) );
	}

	/**
	 * PRESERVE: an inline snippet that is not delayed is not a delayed host either,
	 * and it is still left where it is.
	 */
	public function test_an_inline_snippet_that_is_not_delayed_reports_no_host(): void {
		$html = $this->document( '', '<script>window.weCacheBoot = true;</script>' );

		$delayed = $this->optimizer()->apply( $html, $this->context(), $this->enabled( JsDelaySettings::MODE_WHITELIST, false ) );

		self::assertSame( 0, substr_count( $delayed, 'type="text/we-cache-delay"' ) );
		self::assertSame( array(), $this->optimizer()->delayed_hosts( $delayed ) );
	}

	public function test_the_real_divi_home(): void {
		$html   = (string) file_get_contents( WE_CACHE_TESTS_DIR . '/fixtures/divi-home.html' );
		$result = $this->optimizer()->apply( $html, $this->context( 'https://example.com' ), $this->enabled() );

		// Only the GTM bootstrap is delayed: it is inline, and it is the one that
		// would pull googletagmanager.com before any interaction.
		self::assertSame( 1, substr_count( $result, 'type="text/we-cache-delay"' ) );
		self::assertStringContainsString( "})(window,document,'script','dataLayer','GTM-XXXXXXX');", $result );
		self::assertSame( 1, substr_count( $result, 'delay.js' ) );

		// The consent plugin and the page bootstrap stay where they are.
		self::assertStringContainsString( '<script id="webtoffee-cookie-consent-gcm-js" src="https://example.com/wp-content/plugins/webtoffee-cookie-consent/lite/frontend/js/gcm.min.js?ver=3.5.6"', $result );
		self::assertStringContainsString( "document.documentElement.className = 'js';", $result );
		self::assertStringContainsString( 'ns.html?id=GTM-XXXXXXX', $result );
	}
}
