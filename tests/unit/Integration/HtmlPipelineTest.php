<?php
/**
 * The one entry point the cache engine calls to optimize a page before storing
 * it (G7 + G8 composed).
 *
 * Everything here runs on the real cached home of a site with Divi
 * (`tests/fixtures/divi-home.html`), for both cache variants: that fixture is
 * what the site actually printed, Divi multi-view JSON and inline GTM included,
 * so a regression in the interleaving of the eight optimizers shows up as
 * broken markup, a second `fetchpriority`, or a page that changes on a second
 * pass.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

// phpcs:disable WordPress.WP.EnqueuedResources -- Every <script> and <link> in the assertions is HTML fixture data, not markup this code enqueues.

namespace WeCache\Tests\Unit\Integration;

use WeCache\Integration\HtmlPipeline;
use WeCache\Media\Settings as MediaSettings;
use WeCache\Optimizer\Context;
use WeCache\Tests\Unit\Media\MediaTestCase;

final class HtmlPipelineTest extends MediaTestCase {

	private const HOME_HOST = 'example.com';

	private const HOME_URL = 'https://example.com';

	private const DESKTOP_SRC = self::HOME_URL . '/wp-content/uploads/2026/11/example-banner-desktop.webp';

	private const MOBILE_SRC = self::HOME_URL . '/wp-content/uploads/2026/11/example-banner-mobile-980x1508.webp';

	/**
	 * The file Divi's multi-view payload assigns to the phone: the original upload.
	 *
	 * The stored mobile page points the hero here and preloads exactly this file. Any
	 * other candidate would also be downloaded — the payload re-applies its attributes
	 * after load — and only this one is painted (G9 redeploy: two hero requests, LCP
	 * 9,0 s against 7,0 s before the rewrite existed).
	 */
	private const MOBILE_PAYLOAD_SRC = self::HOME_URL . '/wp-content/uploads/2026/11/example-banner-mobile.webp';

	private const PLUGIN_ASSETS = self::HOME_URL . '/wp-content/plugins/we-cache/assets/';

	private string $tmp = '';

	protected function setUp(): void {
		parent::setUp();

		$this->tmp = rtrim( sys_get_temp_dir(), '/\\' ) . '/we-cache-pipeline-' . bin2hex( random_bytes( 6 ) );

		foreach ( array( 'wp-content/themes/Divi', 'wp-content/plugins/x', 'wp-includes/js/jquery' ) as $dir ) {
			$path = $this->tmp . '/' . $dir;

			if ( ! is_dir( $path ) ) {
				mkdir( $path, 0777, true );
			}
		}
	}

	protected function tearDown(): void {
		if ( '' !== $this->tmp && is_dir( $this->tmp ) ) {
			$this->delete_tree( $this->tmp );
		}

		parent::tearDown();
	}

	private function delete_tree( string $path ): void {
		if ( is_file( $path ) || is_link( $path ) ) {
			unlink( $path );

			return;
		}

		foreach ( (array) scandir( $path ) as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}

			$this->delete_tree( $path . '/' . $entry );
		}

		rmdir( $path );
	}

	private function context(): Context {
		return new Context(
			self::HOME_URL,
			$this->tmp . '/wp-content',
			self::HOME_URL . '/wp-content',
			$this->tmp . '/wp-includes',
			self::HOME_URL . '/wp-includes',
			$this->tmp . '/wp-content/cache/we-cache/assets',
			self::HOME_URL . '/wp-content/cache/we-cache/assets'
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function site(): array {
		return array(
			'context'           => $this->context(),
			'assets_url'        => self::PLUGIN_ASSETS,
			'plugin_assets_url' => self::PLUGIN_ASSETS,
			'home_host'         => self::HOME_HOST,
			// No attachment resolver in a unit test: no size is invented, and that
			// is exactly what G8.3 promises when it does not know.
			'resolver'          => static function ( string $url ): ?array {
				unset( $url );

				return null;
			},
		);
	}

	/**
	 * The settings the plan's §10 configuration uses: media on, CSS async on,
	 * JS delayed and deferred, minification off (it needs real files on disk).
	 *
	 * @param array<string, mixed> $overrides Flat overrides on top of the defaults.
	 *
	 * @return array<string, mixed>
	 */
	private function settings( array $overrides = array() ): array {
		$settings = array_merge(
			MediaSettings::defaults(),
			array(
				'css_async' => array(
					'enabled'  => true,
					'mode'     => 'patterns',
					'patterns' => array( 'et-core-unified' ),
				),
				'js_delay'  => array(
					'enabled' => true,
				),
				'js_defer'  => array(
					'enabled' => true,
				),
			)
		);

		return array_merge( $settings, $overrides );
	}

	/**
	 * @param array<string, string> $row Attributes collected from one tag.
	 */
	private static function has_attribute( array $row, string $name ): bool {
		return isset( $row[ $name ] );
	}

	public function test_the_desktop_page_keeps_its_own_hero_and_still_ends_in_html(): void {
		$html = $this->fixture( 'divi-home.html' );
		$out  = HtmlPipeline::apply( $html, $this->settings(), 'desktop', $this->site() );

		self::assertStringEndsWith( '</html>', rtrim( $out ), 'the document is still a document' );
		self::assertCount( 1, $this->images_with_priority( $out ), 'exactly one prioritized image, desktop included' );
		self::assertNotNull( $this->img_with_src( $out, self::DESKTOP_SRC ), 'the desktop variant keeps the desktop hero' );
		self::assertStringNotContainsString( 'data-we-cache-insert', $out, 'the insertion markers are removed' );
		self::assertSame( substr_count( $html, '<img' ), substr_count( $out, '<img' ), 'no image is lost or duplicated' );
		self::assertSame( substr_count( $html, '</div>' ), substr_count( $out, '</div>' ), 'no markup is broken' );
	}

	public function test_the_mobile_variant_swaps_the_hero_and_preloads_it_after_the_first_meta_tags(): void {
		$html = $this->fixture( 'divi-home.html' );
		$out  = HtmlPipeline::apply( $html, $this->settings(), 'mobile', $this->site() );

		$hero = $this->img_with_src( $out, self::MOBILE_PAYLOAD_SRC );

		self::assertNotNull( $hero, 'the mobile cache variant points at the phone hero' );
		self::assertArrayNotHasKey( 'srcset', $hero, 'a second candidate is downloaded and never painted: Divi re-applies its payload' );
		self::assertCount( 1, $this->images_with_priority( $out ), 'one image is prioritized, the preload included' );
		self::assertSame( self::MOBILE_PAYLOAD_SRC, $this->images_with_priority( $out )[0]['src'] ?? '' );

		$preload = $this->preload_for( $out, self::MOBILE_PAYLOAD_SRC );

		self::assertNotNull( $preload, 'the hero is preloaded' );

		// The preload anchors on the first charset/viewport pair: Divi prints the
		// viewport meta at byte ~165000 of the real home, so anchoring there would
		// bury the preload behind 165 KB of markup and cost it its priority.
		$preload_at  = strpos( $out, 'rel="preload"' );
		$charset_at  = strpos( $out, '<meta charset' );
		$viewport_at = strpos( $out, '<meta name="viewport"' );

		self::assertIsInt( $preload_at );
		self::assertIsInt( $charset_at );
		self::assertIsInt( $viewport_at );
		self::assertGreaterThan( $charset_at, $preload_at, 'the preload goes after <meta charset>' );
		self::assertLessThan( $viewport_at, $preload_at, 'and before the viewport meta Divi prints deep in the head' );
		self::assertStringEndsWith( '</html>', rtrim( $out ) );
	}

	/**
	 * The pipeline has to hand the generated-sizes resolver to `LcpImage`: without
	 * the wiring the module cannot offer the smaller files and the mobile hero
	 * keeps the theme's 480px claim (G8.1).
	 */
	public function test_the_generated_sizes_resolver_reaches_the_mobile_hero(): void {
		$site = $this->site();

		$site['sources'] = static function ( string $url ): array {
			unset( $url );

			return array(
				array(
					'url'    => self::HOME_URL . '/wp-content/uploads/2026/11/example-banner-mobile-480x739.webp',
					'width'  => 480,
					'height' => 739,
				),
				array(
					'url'    => self::HOME_URL . '/wp-content/uploads/2026/11/example-banner-mobile-768x1182.webp',
					'width'  => 768,
					'height' => 1182,
				),
			);
		};

		// A hero the theme does not re-apply: on a Divi multi-view image the payload
		// owns the attributes, so the resolver only decides on a plain image.
		$plain = '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width"></head><body>'
			. '<img src="' . self::MOBILE_SRC . '" srcset="' . self::MOBILE_SRC . ' 980w" sizes="100vw" width="980" height="1508" alt="hero">'
			. '</body></html>';

		$out  = HtmlPipeline::apply( $plain, $this->settings(), 'mobile', $site );
		$hero = $this->img_with_src( $out, self::MOBILE_SRC );

		self::assertNotNull( $hero );
		self::assertStringContainsString( 'example-banner-mobile-480x739.webp 480w', (string) $hero['srcset'] );
		self::assertStringContainsString( 'example-banner-mobile-768x1182.webp 768w', (string) $hero['srcset'] );
		self::assertSame( '(max-width: 980px) 100vw, 980px', $hero['sizes'], 'the hero fills the viewport, not Divi\'s 480px slot' );
	}

	public function test_the_third_party_tag_manager_waits_for_an_interaction(): void {
		$html = $this->fixture( 'divi-home.html' );
		$out  = HtmlPipeline::apply( $html, $this->settings(), 'desktop', $this->site() );

		self::assertStringNotContainsString( '<script type="text/javascript">(function(w,d,s,l,i)', $out, 'the inline GTM snippet is no longer active' );
		self::assertSame( 1, substr_count( $out, 'type="text/we-cache-delay"' ), 'GTM is the one delayed inline script' );
		self::assertStringContainsString( 'we-cache-delay', $out );
		self::assertStringContainsString( 'assets/js/delay.js', $out, 'the loader is the plugin one, absolute' );
	}

	public function test_the_cookie_consent_scripts_are_never_delayed_nor_deferred(): void {
		$html = $this->fixture( 'divi-home.html' );
		$out  = HtmlPipeline::apply( $html, $this->settings(), 'desktop', $this->site() );

		$consent = $this->tag_attributes( $out, 'script' );

		$found = false;

		foreach ( $consent as $script ) {
			if ( ! isset( $script['src'] ) || ! str_contains( (string) $script['src'], 'webtoffee-cookie-consent' ) ) {
				continue;
			}

			$found = true;
			self::assertArrayNotHasKey( 'defer', $script, 'the banner must keep running before the tags' );
			self::assertArrayNotHasKey( 'type', $script );
		}

		self::assertTrue( $found, 'the fixture still carries the consent scripts' );
	}

	public function test_a_strict_csp_uses_the_external_css_loader(): void {
		$html     = $this->fixture( 'divi-home.html' );
		$settings = $this->settings(
			array(
				'css_async' => array(
					'enabled'  => true,
					'mode'     => 'patterns',
					'patterns' => array( 'et-core-unified' ),
					'csp'      => "script-src 'self'",
				),
			)
		);

		$out = HtmlPipeline::apply( $html, $settings, 'desktop', $this->site() );

		self::assertStringContainsString( 'data-we-cache="css-loader"', $out );
		self::assertStringContainsString( self::PLUGIN_ASSETS . 'js/css-loader.js', $out );
		self::assertStringNotContainsString( 'this.media=this.dataset.weCacheMedia', $out, 'an inline handler would be blocked' );
	}

	public function test_the_second_pass_changes_nothing(): void {
		$html = $this->fixture( 'divi-home.html' );

		foreach ( array( 'desktop', 'mobile' ) as $device ) {
			$once  = HtmlPipeline::apply( $html, $this->settings(), $device, $this->site() );
			$twice = HtmlPipeline::apply( $once, $this->settings(), $device, $this->site() );

			self::assertNotSame( $html, $once, 'the first pass did something (' . $device . ')' );
			self::assertSame( $once, $twice, 'the pipeline is idempotent (' . $device . ')' );
		}
	}

	public function test_an_unknown_device_is_treated_as_desktop(): void {
		$html = $this->fixture( 'divi-home.html' );

		self::assertSame(
			HtmlPipeline::apply( $html, $this->settings(), 'desktop', $this->site() ),
			HtmlPipeline::apply( $html, $this->settings(), 'tablet', $this->site() ),
			'an unknown variant writes the desktop page, never the mobile one'
		);
	}

	public function test_an_exception_returns_the_original_html(): void {
		// An image without dimensions makes the pipeline ask the resolver, which
		// fails here: the page still has to be stored, byte for byte.
		$html = '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body><img src="' . self::HOME_URL . '/wp-content/uploads/hero.webp" alt=""></body></html>';

		$site             = $this->site();
		$site['resolver'] = static function ( string $url ): ?array {
			throw new \RuntimeException( 'boom for ' . $url );
		};

		self::assertSame( $html, HtmlPipeline::apply( $html, $this->settings(), 'mobile', $site ) );
	}

	public function test_an_empty_page_is_returned_as_is(): void {
		self::assertSame( '', HtmlPipeline::apply( '', $this->settings(), 'desktop', $this->site() ) );
	}

	public function test_delayed_hosts_are_never_preconnected_but_used_hosts_are(): void {
		$html = '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8">'
			. '<script src="https://www.googletagmanager.com/gtm.js?id=GTM-1" async></script>'
			. '<link rel="stylesheet" href="https://fonts.googleapis.com/css?family=Open+Sans">'
			. '</head><body><p>hola</p></body></html>';

		$settings = array_merge(
			MediaSettings::defaults(),
			array(
				'preconnect_hosts' => array( 'www.googletagmanager.com', 'fonts.googleapis.com' ),
				'js_delay'         => array(
					'enabled'   => true,
					'whitelist' => array( 'googletagmanager.com' ),
				),
			)
		);

		$out = HtmlPipeline::apply( $html, $settings, 'desktop', $this->site() );

		self::assertStringContainsString( 'type="text/we-cache-delay"', $out, 'GTM is delayed' );
		self::assertStringContainsString( 'rel="preconnect" href="https://fonts.googleapis.com"', $out );
		self::assertStringNotContainsString( 'rel="preconnect" href="https://www.googletagmanager.com"', $out, 'a delayed host must not be warmed up' );
	}

	public function test_an_inline_delayed_host_is_never_preconnected(): void {
		$html = '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8">'
			. '<script>window.dataLayer=window.dataLayer||[];(function(w,d,s,l,i){w[l]=w[l]||[];'
			. "w[l].push({'gtm.start':new Date().getTime(),event:'gtm.js'});"
			. 'var f=d.getElementsByTagName(s)[0],j=d.createElement(s);'
			. "j.src='https://www.googletagmanager.com/gtm.js?id='+i;f.parentNode.insertBefore(j,f);"
			. "})(window,document,'script','dataLayer','GTM-XXXXXXX');</script>"
			. '</head><body><p>hola</p></body></html>';

		$settings = array_merge(
			MediaSettings::defaults(),
			array(
				'preconnect_hosts' => array( 'www.googletagmanager.com' ),
				'js_delay'         => array(
					'enabled'   => true,
					'whitelist' => array( 'googletagmanager.com' ),
				),
			)
		);

		$out = HtmlPipeline::apply( $html, $settings, 'desktop', $this->site() );

		self::assertStringContainsString( 'type="text/we-cache-delay"', $out, 'the inline bootstrap is delayed' );
		self::assertStringNotContainsString( 'rel="preconnect" href="https://www.googletagmanager.com"', $out );
		self::assertStringNotContainsString( 'rel="dns-prefetch" href="//www.googletagmanager.com"', $out );
	}

	public function test_minification_of_a_real_local_file_still_flows_through_the_pipeline(): void {
		$css = $this->tmp . '/wp-content/themes/Divi/style.css';

		file_put_contents( $css, "/* theme */\n.a {\n\tcolor: #FFFFFF;\n}\n" );

		$html = '<!DOCTYPE html><html><head><meta charset="utf-8"><link rel="stylesheet" href="' . self::HOME_URL . '/wp-content/themes/Divi/style.css"></head><body></body></html>';

		$settings = array_merge(
			MediaSettings::defaults(),
			array(
				'minify'            => array( 'enabled' => true ),
				'font_display_swap' => true,
			)
		);

		$out = HtmlPipeline::apply( $html, $settings, 'desktop', $this->site() );

		self::assertStringContainsString( '/wp-content/cache/we-cache/assets/css/', $out, 'the stylesheet points at the minified copy' );
		self::assertStringNotContainsString( 'themes/Divi/style.css', $out );
	}

	/**
	 * The `<link rel="preload" as="image">` whose href is that URL, or null.
	 *
	 * @param string $html Document.
	 * @param string $href Expected href.
	 *
	 * @return array<string, string>|null
	 */
	private function preload_for( string $html, string $href ): ?array {
		foreach ( $this->tag_attributes( $html, 'link' ) as $link ) {
			if ( 'preload' === ( $link['rel'] ?? '' ) && ( $link['href'] ?? '' ) === $href ) {
				return $link;
			}
		}

		return null;
	}

	/**
	 * @return list<array<string, string>>
	 */
	private function images_with_priority( string $html ): array {
		$images = array();

		foreach ( $this->tag_attributes( $html, 'img' ) as $img ) {
			if ( self::has_attribute( $img, 'fetchpriority' ) && 'high' === ( $img['fetchpriority'] ?? '' ) ) {
				$images[] = $img;
			}
		}

		return $images;
	}
}
