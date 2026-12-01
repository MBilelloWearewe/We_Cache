<?php
/**
 * G8.2 — Lazyload.
 *
 * Native `loading="lazy"` for images and iframes below the fold, with the
 * exclusions that keep Divi sliders working, plus the opt-in background
 * lazyloader (`data-we-bg` + assets/js/lazy-bg.js) that is off by default.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

// phpcs:disable WordPress.WP.EnqueuedResources -- Every <script> and <link> here is HTML fixture data the optimizer rewrites, not markup this code enqueues: the sniff cannot tell a string from an echo.

namespace WeCache\Tests\Unit\Media;

use WeCache\Media\Context;
use WeCache\Media\LazyLoad;
use WeCache\Media\Settings;

final class LazyloadTest extends MediaTestCase {

	private const HEAD = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>';

	/**
	 * @param array<string, mixed> $settings Raw option values.
	 */
	private function apply( string $body, array $settings = array(), string $device = 'desktop', string $assets_url = '' ): string {
		$html    = self::HEAD . $body . '</body></html>';
		$context = 'mobile' === $device ? Context::mobile( $assets_url ) : Context::desktop( $assets_url );

		return ( new LazyLoad( Settings::from_array( $settings ) ) )->apply( $html, $context );
	}

	public function test_images_below_the_fold_get_native_lazyload(): void {
		$out = $this->apply(
			'<img src="/one.webp" width="1200" height="600">'
			. '<img src="/two.webp" width="1200" height="600">'
			. '<img src="/three.webp" width="1200" height="600">',
			array( 'lazyload_skip_images' => 1 )
		);

		$imgs = $this->tag_attributes( $out, 'img' );

		self::assertArrayNotHasKey( 'loading', $imgs[0], 'the first image stays eager' );
		self::assertSame( 'lazy', $imgs[1]['loading'] ?? '' );
		self::assertSame( 'lazy', $imgs[2]['loading'] ?? '' );
	}

	public function test_the_lcp_candidate_and_explicit_eager_images_are_never_lazy(): void {
		$out = $this->apply(
			'<img src="/hero.webp" width="1200" height="800" fetchpriority="high">'
			. '<img src="/explicit.webp" width="1200" height="800" loading="eager">'
		);

		$imgs = $this->tag_attributes( $out, 'img' );

		self::assertArrayNotHasKey( 'loading', $imgs[0], 'the LCP candidate must not wait for the viewport' );
		self::assertSame( 'eager', $imgs[1]['loading'] ?? '', 'an explicit eager is an author decision' );
	}

	public function test_opt_out_attributes_and_classes_are_respected(): void {
		$out = $this->apply(
			'<img src="/skip.webp" width="1200" height="600" class="we-cache-skip">'
			. '<img src="/skip-too.webp" width="1200" height="600" data-no-optimize="1">'
			. '<img src="/skip-lazy.webp" width="1200" height="600" class="skip-lazy">'
			. '<img src="/my-own.webp" width="1200" height="600" class="my-own">',
			array(
				'lazyload_skip_images' => 0,
				'lazyload_exclusions'  => array( 'et_pb_slider', 'my-own' ),
			)
		);

		foreach ( $this->tag_attributes( $out, 'img' ) as $img ) {
			self::assertArrayNotHasKey( 'loading', $img, 'files with an opt-out must not be touched' );
		}
	}

	public function test_images_inside_a_divi_slider_are_excluded_by_default(): void {
		$out = $this->apply(
			'<div class="et_pb_section"><div class="et_pb_slider et_pb_section_1"><div class="et_pb_slide"><img src="/slide.webp" width="1200" height="600"></div></div></div>'
			. '<div class="et_pb_section"><img src="/below.webp" width="1200" height="600"></div>',
			array( 'lazyload_skip_images' => 0 )
		);

		$imgs = $this->tag_attributes( $out, 'img' );

		self::assertArrayNotHasKey( 'loading', $imgs[0], 'Divi slides break when the slider images are lazy' );
		self::assertSame( 'lazy', $imgs[1]['loading'] ?? '' );
	}

	public function test_iframes_get_native_lazyload_but_lazy_loader_placeholders_do_not(): void {
		$out = $this->apply(
			'<iframe src="https://www.youtube.com/embed/x" width="560" height="315"></iframe>'
			. '<iframe data-src="https://www.youtube.com/embed/y" width="560" height="315"></iframe>'
			. '<img src="data:image/gif;base64,R0lGOD" data-src="/real.webp" width="1200" height="600">',
			array( 'lazyload_skip_images' => 0 )
		);

		$frames = $this->tag_attributes( $out, 'iframe' );

		self::assertSame( 'lazy', $frames[0]['loading'] ?? '' );
		self::assertArrayNotHasKey( 'loading', $frames[1], 'a placeholder already owns the loading' );

		foreach ( $this->tag_attributes( $out, 'img' ) as $img ) {
			self::assertArrayNotHasKey( 'loading', $img );
		}
	}

	public function test_backgrounds_stay_untouched_unless_enabled(): void {
		$html = '<div class="et_pb_section" style="background-image:url(/bg.webp);background-size:cover">x</div>';
		$out  = $this->apply( $html, array(), 'desktop', 'https://site.test/wp-content/plugins/we-cache/assets/' );

		self::assertStringContainsString( 'style="background-image:url(/bg.webp);background-size:cover"', $out );
		self::assertStringNotContainsString( 'lazy-bg.js', $out );
	}

	public function test_backgrounds_are_moved_to_data_we_bg_with_the_loader(): void {
		$html = '<div class="et_pb_section" style="background-image:url(/bg.webp);background-size:cover">x</div>';
		$out  = $this->apply(
			$html,
			array( 'lazyload_backgrounds' => true ),
			'desktop',
			'https://site.test/wp-content/plugins/we-cache/assets/'
		);

		self::assertStringContainsString( 'data-we-bg="/bg.webp"', $out );
		self::assertStringContainsString( 'background-size:cover', $out, 'other declarations survive' );
		self::assertStringNotContainsString( 'background-image', $out );
		self::assertStringContainsString( 'class="et_pb_section we-cache-bg"', $out );
		self::assertSame( 1, substr_count( $out, 'lazy-bg.js' ), 'the loader is injected once' );
		self::assertStringContainsString( 'https://site.test/wp-content/plugins/we-cache/assets/lazy-bg.js', $out );
		self::assertStringContainsString( '<script src="https://site.test/wp-content/plugins/we-cache/assets/lazy-bg.js" defer></script>', $out );
	}

	public function test_background_loader_needs_the_assets_url_to_point_at(): void {
		$html = '<div class="et_pb_section" style="background-image:url(/bg.webp)">x</div>';

		self::assertSame(
			self::HEAD . $html . '</body></html>',
			$this->apply( $html, array( 'lazyload_backgrounds' => true ) ),
			'without an asset URL the background would never come back'
		);
	}

	public function test_slider_backgrounds_are_excluded(): void {
		$out = $this->apply(
			'<div class="et_pb_slider" style="background-image:url(/slide.webp)">x</div>',
			array( 'lazyload_backgrounds' => true ),
			'desktop',
			'https://site.test/assets/'
		);

		self::assertStringContainsString( 'background-image:url(/slide.webp)', $out );
		self::assertStringNotContainsString( 'data-we-bg', $out );
	}

	public function test_apply_is_idempotent(): void {
		$html = self::HEAD
			. '<img src="/one.webp" width="1200" height="600">'
			. '<img src="/two.webp" width="1200" height="600">'
			. '<div class="et_pb_section" style="background-image:url(/bg.webp)">x</div>'
			. '</body></html>';

		$settings = array(
			'lazyload_skip_images' => 0,
			'lazyload_backgrounds' => true,
		);
		$context  = Context::desktop( 'https://site.test/assets/' );

		$once  = ( new LazyLoad( Settings::from_array( $settings ) ) )->apply( $html, $context );
		$twice = ( new LazyLoad( Settings::from_array( $settings ) ) )->apply( $once, $context );

		self::assertSame( $once, $twice );
		self::assertSame( 1, substr_count( $twice, 'lazy-bg.js' ) );
	}

	public function test_disabled_setting_returns_the_html_unchanged(): void {
		$html = self::HEAD . '<img src="/two.webp" width="1200" height="600"></body></html>';

		self::assertSame( $html, $this->apply( '<img src="/two.webp" width="1200" height="600">', array( 'lazyload_enabled' => false ) ) );
	}
}
