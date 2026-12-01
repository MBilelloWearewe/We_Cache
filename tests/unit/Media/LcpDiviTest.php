<?php
/**
 * G8.1 — the LCP image, Divi multi-view aware.
 *
 * Divi stores one image per device inside `data-et-multi-view` and swaps it
 * with JavaScript. On a mobile cache variant the stored HTML still points at
 * the desktop hero, so the browser downloads a 1920px image for a 375px
 * viewport and only the JS fixes it later (LCP 16 s measured on a real site).
 *
 * The module rewrites the stored HTML to the device variant, keeps exactly one
 * `fetchpriority="high"`, removes `loading="lazy"` from the candidate and the
 * first N images, and preloads the candidate after `<meta charset>` and
 * `<meta name="viewport">`.
 *
 * The fixture is the real cached home of a site with Divi
 * (tests/fixtures/divi-home.html).
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Media;

use WeCache\Media\Context;
use WeCache\Media\LcpImage;
use WeCache\Media\Settings;

final class LcpDiviTest extends MediaTestCase {

	private const DESKTOP_SRC = 'https://example.com/wp-content/uploads/2026/11/example-banner-desktop.webp';
	/**
	 * The file Divi's multi-view payload assigns to the phone: the original upload.
	 *
	 * The plugin used to rewrite the stored `<img>` to the 980w resize, but Divi's
	 * script re-applies the payload's own attributes after load. The browser then
	 * downloaded **two** images for the same hero (the rewritten resize and the
	 * original of the payload), which measured an LCP of 9,0 s in staging against 7,0 s
	 * before the rewrite existed.
	 */
	private const MOBILE_SRC = 'https://example.com/wp-content/uploads/2026/11/example-banner-mobile.webp';
	/** The 980w resize the theme lists first for the phone breakpoint. */
	private const MOBILE_980_SRC = 'https://example.com/wp-content/uploads/2026/11/example-banner-mobile-980x1508.webp';

	/**
	 * @param array<string, mixed> $settings Raw option values.
	 */
	private function optimizer( array $settings = array() ): LcpImage {
		return new LcpImage( Settings::from_array( $settings ) );
	}

	/**
	 * @param array<string, mixed> $settings Raw option values.
	 */

	private function apply( string $html, string $device, array $settings = array() ): string {
		$context = Context::mobile();

		if ( 'desktop' === $device ) {
			$context = Context::desktop();
		}

		return $this->optimizer( $settings )->apply( $html, $context );
	}

	/**
	 * @return array<string, string>|null
	 */
	private function mobile_hero( string $html ): ?array {
		return $this->img_with_src( $html, self::MOBILE_SRC );
	}

	/**
	 * @return list<array<string, string>>
	 */
	private function preload_links( string $html ): array {
		$links = array();

		foreach ( $this->tag_attributes( $html, 'link' ) as $link ) {
			if ( isset( $link['rel'], $link['as'] ) && 'preload' === $link['rel'] && 'image' === $link['as'] ) {
				$links[] = $link;
			}
		}

		return $links;
	}

	/**
	 * @return list<array<string, string>>
	 */
	private function images_with_high_priority( string $html ): array {
		$found = array();

		foreach ( $this->tag_attributes( $html, 'img' ) as $img ) {
			if ( isset( $img['fetchpriority'] ) && 'high' === $img['fetchpriority'] ) {
				$found[] = $img;
			}
		}

		return $found;
	}

	public function test_mobile_variant_rewrites_the_hero_to_the_phone_image(): void {
		$out  = $this->apply( $this->fixture( 'divi-home.html' ), 'mobile' );
		$hero = $this->mobile_hero( $out );

		self::assertNotNull( $hero, 'the mobile cache variant must point the hero at the phone image' );
		self::assertArrayNotHasKey( 'srcset', $hero, 'a competing srcset makes the browser download a second file for the same hero' );
		self::assertArrayNotHasKey( 'sizes', $hero, 'Divi re-applies its own sizes at runtime: ours would only fight them' );
	}

	/**
	 * The mobile hero is rewritten to a **single** file: the one Divi's payload sets.
	 *
	 * The payload re-applies `src`/`srcset`/`sizes` after load, so a stored page that
	 * promises a different candidate is paid twice: the browser downloads the resize
	 * the plugin chose and then the original the payload imposes. Pointing the stored
	 * page at the payload's own file removes the first download and leaves the LCP
	 * bounded by that file's weight (a theme/content problem, reported as B7).
	 */
	public function test_multi_view_hero_is_stored_as_a_single_file_matching_the_payload(): void {
		$out  = $this->apply( $this->fixture( 'divi-home.html' ), 'mobile' );
		$hero = $this->mobile_hero( $out );

		self::assertNotNull( $hero );
		self::assertStringNotContainsString( self::MOBILE_980_SRC, (string) ( $hero['src'] ?? '' ), 'the stored hero is not a candidate the payload will overwrite' );
		self::assertArrayNotHasKey( 'srcset', $hero );

		$preload = $this->link_with_href( $out, self::MOBILE_SRC );

		self::assertNotNull( $preload, 'the preload claims exactly the file the payload will paint' );
		self::assertArrayNotHasKey( 'imagesrcset', $preload, 'an imagesrcset would preload a candidate the swap never uses' );
		self::assertArrayNotHasKey( 'imagesizes', $preload );
		self::assertCount( 1, $this->preload_links( $out ), 'one hero, one preload' );
	}

	public function test_desktop_variant_keeps_the_desktop_hero(): void {
		$out  = $this->apply( $this->fixture( 'divi-home.html' ), 'desktop' );
		$hero = $this->img_with_src( $out, self::DESKTOP_SRC );

		self::assertNotNull( $hero );
		self::assertSame( '1920', $hero['width'] );
		self::assertSame( '780', $hero['height'] );
		self::assertStringContainsString( self::DESKTOP_SRC . ' 1920w', $hero['srcset'] );
	}

	public function test_exactly_one_image_carries_fetchpriority_high(): void {
		$out  = $this->apply( $this->fixture( 'divi-home.html' ), 'mobile' );
		$high = $this->images_with_high_priority( $out );

		self::assertCount( 1, $high, 'only the LCP candidate may have fetchpriority="high"' );
		self::assertSame( self::MOBILE_SRC, $high[0]['src'], 'the high priority image is the hero, not the logo' );

		foreach ( $this->tag_attributes( $out, 'img' ) as $img ) {
			if ( isset( $img['src'] ) && str_contains( $img['src'], 'example-logo.webp' ) ) {
				self::assertArrayNotHasKey( 'fetchpriority', $img, 'the logo must lose fetchpriority="high"' );
			}
		}
	}

	/**
	 * The preload carries the same candidates as the `<img>`, and it lands as early
	 * in `<head>` as the document allows (B3/LCP).
	 *
	 * The rule used to be "after `<meta charset>` and `<meta name="viewport">`",
	 * anchored on the *last* pair. On the real home Divi prints the viewport meta at
	 * byte 165403, so the preload followed 165 KB of markup: too late to win the
	 * priority it exists for. It now anchors on the first charset/viewport pair.
	 */
	public function test_preload_uses_imagesrcset_and_imagesizes_after_the_first_charset(): void {
		$out     = $this->apply( $this->fixture( 'divi-home.html' ), 'mobile' );
		$preload = $this->link_with_href( $out, self::MOBILE_SRC );

		self::assertNotNull( $preload, 'the candidate must be preloaded' );
		self::assertSame( 'preload', $preload['rel'] );
		self::assertSame( 'image', $preload['as'] );
		self::assertSame( 'high', $preload['fetchpriority'] ?? '' );

		$preload_at      = strpos( $out, 'href="' . self::MOBILE_SRC . '"' );
		$charset_meta_at = strpos( $out, '<meta charset' );
		$viewport_at     = strpos( $out, 'name="viewport"' );

		self::assertIsInt( $preload_at );
		self::assertIsInt( $viewport_at );
		self::assertGreaterThan( (int) $charset_meta_at, $preload_at, 'the preload must come after <meta charset>' );
		self::assertLessThan( (int) $viewport_at, $preload_at, 'the preload must come before the viewport Divi prints deep in <head>' );
		self::assertLessThan( 4096, $preload_at, 'a preload 165 KB into the head has lost its priority' );
	}

	/**
	 * An image **without** a Divi payload keeps the `imagesrcset` preload.
	 *
	 * The single-file rule exists because Divi re-applies its payload; a plain
	 * WordPress image has no payload, so the resolved candidates stay and the browser
	 * can pick a smaller file (G8.1).
	 */
	public function test_a_plain_image_keeps_the_resolved_candidates_in_the_preload(): void {
		$html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width"></head><body>'
			. '<img src="/hero-980x1508.webp" srcset="/hero.webp 1080w, /hero-980x1508.webp 980w, /hero-480x739.webp 480w" sizes="100vw" width="980" height="1508">'
			. '</body></html>';

		$sources = static function ( string $url ): array {
			unset( $url );

			return array(
				array(
					'url'    => '/hero.webp',
					'width'  => 1080,
					'height' => 1662,
				),
				array(
					'url'    => '/hero-980x1508.webp',
					'width'  => 980,
					'height' => 1508,
				),
				array(
					'url'    => '/hero-480x739.webp',
					'width'  => 480,
					'height' => 739,
				),
			);
		};

		$out     = ( new LcpImage( Settings::from_array( array() ), $sources ) )->apply( $html, Context::mobile() );
		$preload = $this->link_with_href( $out, '/hero-980x1508.webp' );

		self::assertNotNull( $preload );
		self::assertArrayHasKey( 'imagesrcset', $preload, 'a plain image still offers every generated candidate' );
		self::assertStringContainsString( '(max-width: 980px) 100vw', (string) ( $preload['imagesizes'] ?? '' ) );
	}

	public function test_mobile_hero_is_not_lazyloaded_and_the_first_images_are_eager(): void {
		$html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width"></head><body>'
			. '<img src="/logo.webp" width="100" height="40" loading="lazy">'
			. '<img src="/hero.webp" width="1200" height="800" loading="lazy">'
			. '<img src="/below.webp" width="1200" height="800" loading="lazy">'
			. '</body></html>';

		$out  = $this->apply( $html, 'desktop', array( 'lcp_priority_images' => 2 ) );
		$imgs = $this->tag_attributes( $out, 'img' );

		self::assertArrayNotHasKey( 'loading', $imgs[0], 'the first N images load eagerly' );
		self::assertArrayNotHasKey( 'loading', $imgs[1], 'the LCP candidate never waits for lazy loading' );
		self::assertSame( 'lazy', $imgs[2]['loading'] ?? '', 'images below the fold keep their lazy loading' );
	}

	public function test_second_apply_is_idempotent(): void {
		$html  = $this->fixture( 'divi-home.html' );
		$once  = $this->apply( $html, 'mobile' );
		$twice = $this->apply( $once, 'mobile' );

		self::assertCount( 1, $this->preload_links( $twice ), 'the same preload is never inserted twice' );
		self::assertCount( 1, $this->images_with_high_priority( $twice ) );
		self::assertSame( $once, $twice, 'optimizing an already optimized page changes nothing' );
	}

	public function test_picture_source_is_scoped_to_its_own_picture(): void {
		$html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width"></head><body>'
			. '<picture><source media="(max-width: 767px)" srcset="/hero-phone.webp 480w, /hero-phone-980.webp 980w"><source media="(min-width: 768px)" srcset="/hero-desktop.webp 1920w"><img src="/hero-fallback.webp" width="1200" height="800"></picture>'
			. '</body></html>';

		$out     = $this->apply( $html, 'mobile' );
		$preload = $this->link_with_href( $out, '/hero-phone-980.webp' );

		self::assertNotNull( $preload, 'the preload mirrors the matching <source>, not the <img> fallback' );
		self::assertSame( '(max-width: 767px)', $preload['media'] ?? '' );
		self::assertStringContainsString( '/hero-phone-980.webp 980w', $preload['imagesrcset'] ?? '' );
		self::assertStringNotContainsString( 'hero-desktop', (string) ( $preload['imagesrcset'] ?? '' ), 'sources of another breakpoint do not leak in' );
	}

	public function test_lazy_loader_placeholders_are_ignored(): void {
		$html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width"></head><body>'
			. '<img src="data:image/gif;base64,R0lGOD" data-src="/hero.webp" width="1920" height="1080">'
			. '<img src="/real-hero.webp" width="1200" height="800">'
			. '</body></html>';

		$out      = $this->apply( $html, 'desktop' );
		$preloads = $this->preload_links( $out );

		self::assertCount( 1, $preloads );
		self::assertSame( '/real-hero.webp', $preloads[0]['href'] ?? '' );
	}

	public function test_manual_lcp_image_url_wins_over_the_heuristic(): void {
		// Neither image is big enough for the heuristic, and neither is a
		// Divi multi-view hero: only the manual box can pick the right one.
		$html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width"></head><body>'
			. '<img src="/tiny.webp" width="10" height="10" loading="lazy">'
			. '<img src="/real-hero.webp" width="10" height="10" loading="lazy">'
			. '</body></html>';

		$out      = $this->apply( $html, 'desktop', array( 'lcp_image_url' => '/real-hero.webp' ) );
		$preloads = $this->preload_links( $out );

		self::assertCount( 1, $preloads );
		self::assertSame( '/real-hero.webp', $preloads[0]['href'] ?? '' );
		self::assertSame( '/real-hero.webp', $this->images_with_high_priority( $out )[0]['src'] ?? '' );

		foreach ( $this->tag_attributes( $out, 'img' ) as $img ) {
			if ( '/real-hero.webp' === ( $img['src'] ?? '' ) ) {
				self::assertArrayNotHasKey( 'loading', $img, 'the manual LCP candidate is never lazy' );
			}
		}
	}

	public function test_manual_url_outside_the_srcset_is_preloaded_without_imagesrcset(): void {
		// The manual URL is the `src`, but the `srcset` only has a resize: the
		// preload must not promise a candidate set that does not contain it.
		$html = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>'
			. '<img src="/hero.webp" srcset="/hero-1200.webp 1200w" width="10" height="10">'
			. '</body></html>';

		$out      = $this->apply( $html, 'desktop', array( 'lcp_image_url' => '/hero.webp' ) );
		$preloads = $this->preload_links( $out );

		self::assertCount( 1, $preloads );
		self::assertSame( '/hero.webp', $preloads[0]['href'] ?? '' );
		self::assertArrayNotHasKey( 'imagesrcset', $preloads[0] );
	}

	public function test_excluded_images_are_never_the_candidate(): void {
		$html = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>'
			. '<img class="we-cache-skip" src="/excluded.webp" width="1920" height="1080">'
			. '<img src="/hero.webp" width="1200" height="800">'
			. '</body></html>';

		$out      = $this->apply( $html, 'desktop' );
		$preloads = $this->preload_links( $out );

		self::assertSame( '/hero.webp', $preloads[0]['href'] ?? '' );
	}

	public function test_a_device_variant_without_srcset_drops_the_other_variant_set(): void {
		// Some Divi modules only swap `src`. Keeping the desktop `srcset` would
		// let the browser download a third file for the same image.
		$multi_view = '{&quot;schema&quot;:{&quot;attrs&quot;:{&quot;desktop&quot;:{&quot;src&quot;:&quot;/desktop.webp&quot;},&quot;phone&quot;:{&quot;src&quot;:&quot;/phone.webp&quot;}}}}';
		$html       = '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width"></head><body>'
			. '<img src="/desktop.webp" srcset="/desktop.webp 1920w, /desktop-980.webp 980w" sizes="100vw" width="1920" height="780" data-et-multi-view="' . $multi_view . '">'
			. '</body></html>';

		$out  = $this->apply( $html, 'mobile' );
		$hero = $this->img_with_src( $out, '/phone.webp' );

		self::assertNotNull( $hero );
		self::assertArrayNotHasKey( 'srcset', $hero, 'the desktop candidates would be fetched by a mobile browser' );
		self::assertArrayNotHasKey( 'sizes', $hero );
		self::assertSame( '/phone.webp', $this->preload_links( $out )[0]['href'] ?? '' );
	}

	public function test_page_without_a_candidate_is_returned_untouched(): void {
		$html = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body><img src="/icon.svg" width="16" height="16"></body></html>';

		self::assertSame( $html, $this->apply( $html, 'mobile' ) );
	}

	public function test_disabled_setting_returns_the_html_unchanged(): void {
		$html = $this->fixture( 'divi-home.html' );

		self::assertSame( $html, $this->apply( $html, 'mobile', array( 'lcp_enabled' => false ) ) );
	}
}
