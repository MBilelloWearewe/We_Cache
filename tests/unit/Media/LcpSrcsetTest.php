<?php
/**
 * G8.1 — the hero's `srcset`/`sizes` and the preload position.
 *
 * The stale `sizes` was costing the LCP. Divi claims a 480px slot for the mobile
 * hero, so a 412px viewport with a DPR of 2 asks for 840px, rounds up to the
 * 980x1508 file (148 KB) and paints that: PSI mobile reported 7,0 s with the
 * right element but the wrong weight. The hero is full-bleed, so the honest claim
 * is `100vw` up to the mobile breakpoint, and with it the browser can take a 480w
 * or 768w file when WordPress generated one.
 *
 * The module only uses files WordPress already has: the candidate list comes from
 * the injected resolver (attachment metadata). No resolver, or nothing smaller
 * than the chosen file, means the markup stays as the theme wrote it.
 *
 * The preload also moves: it now goes right after the *first* charset/viewport
 * declaration. Divi prints `<meta name="viewport">` at byte 165403 of the real
 * home, so anchoring there buried the preload behind 165 KB of markup.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Media;

use WeCache\Media\Context;
use WeCache\Media\LcpImage;
use WeCache\Media\Settings;

final class LcpSrcsetTest extends MediaTestCase {

	private const MOBILE_SRC = 'https://example.com/wp-content/uploads/2026/11/example-banner-mobile-980x1508.webp';

	private const THEME_SIZES = '(min-width: 0px) and (max-width: 480px) 480px, (min-width: 481px) and (max-width: 980px) 980px, (min-width: 981px) 1080px, 100vw';

	private const UPLOADS = 'https://example.com/wp-content/uploads/2026/11/';

	/**
	 * A hero the theme prints itself, without a Divi multi-view payload.
	 *
	 * `srcset`/`sizes` rewriting only survives on an image the theme does not touch
	 * again: Divi's payload re-applies its own attributes on the mobile variant, so a
	 * second candidate there is downloaded and never painted (see `LcpDiviTest`). This
	 * page is the case where the resolver is what decides.
	 */
	private function plain_hero_page(): string {
		$srcset = self::UPLOADS . 'example-banner-mobile.webp 1080w, '
			. self::MOBILE_SRC . ' 980w, '
			. self::UPLOADS . 'example-banner-mobile-480x739.webp 480w';

		return '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width"></head><body>'
			. '<div class="et_pb_module"><img src="' . self::MOBILE_SRC . '" srcset="' . $srcset . '" sizes="' . self::THEME_SIZES . '" width="980" height="1508" alt="hero"></div>'
			. '</body></html>';
	}

	/**
	 * What WordPress really generated for the mobile hero.
	 *
	 * `-980x1508` is Divi's own registration; the rest are the sizes every upload
	 * gets. All of them exist on disk: the default `thumbnail`, `medium` and
	 * `medium_large`, then the full file.
	 *
	 * @return array<int, array{url: string, width: int, height: int}>
	 */
	private static function generated(): array {
		return array(
			array(
				'url'    => self::UPLOADS . 'example-banner-mobile-150x231.webp',
				'width'  => 150,
				'height' => 231,
			),
			array(
				'url'    => self::UPLOADS . 'example-banner-mobile-300x462.webp',
				'width'  => 300,
				'height' => 462,
			),
			array(
				'url'    => self::UPLOADS . 'example-banner-mobile-480x739.webp',
				'width'  => 480,
				'height' => 739,
			),
			array(
				'url'    => self::UPLOADS . 'example-banner-mobile-768x1182.webp',
				'width'  => 768,
				'height' => 1182,
			),
			array(
				'url'    => self::MOBILE_SRC,
				'width'  => 980,
				'height' => 1508,
			),
			array(
				'url'    => self::UPLOADS . 'example-banner-mobile.webp',
				'width'  => 1080,
				'height' => 1662,
			),
		);
	}

	/**
	 * @param array<string, mixed> $settings Raw option values.
	 * @param callable|null        $sources  Generated-sizes resolver.
	 */
	private function optimizer( array $settings = array(), ?callable $sources = null ): LcpImage {
		return new LcpImage( Settings::from_array( $settings ), $sources );
	}

	/**
	 * @param array<string, mixed> $settings Raw option values.
	 * @param callable|null        $sources  Generated-sizes resolver.
	 */
	private function apply( string $html, string $device, array $settings = array(), ?callable $sources = null ): string {
		$context = 'mobile' === $device ? Context::mobile() : Context::desktop();

		return $this->optimizer( $settings, $sources )->apply( $html, $context );
	}

	/**
	 * The resolver the pipeline injects, stubbed with real generated files.
	 *
	 * @param array<int, array{url: string, width: int, height: int}> $rows Rows to return.
	 *
	 * @return callable(string): array<int, array{url: string, width: int, height: int}>
	 */
	private static function resolver( array $rows ): callable {
		return static function ( string $url ) use ( $rows ): array {
			unset( $url );

			return $rows;
		};
	}

	/**
	 * The hero image of the stored mobile page.
	 *
	 * @return array<string, string>|null
	 */
	private function hero( string $html ): ?array {
		return $this->img_with_src( $html, self::MOBILE_SRC );
	}

	/**
	 * The single image preload of the document.
	 *
	 * @return array<string, string>|null
	 */
	private function preload( string $html ): ?array {
		foreach ( $this->tag_attributes( $html, 'link' ) as $link ) {
			if ( isset( $link['rel'], $link['as'] ) && 'preload' === $link['rel'] && 'image' === $link['as'] ) {
				return $link;
			}
		}

		return null;
	}

	/**
	 * The defect: the theme's `sizes` forces the 980w file on a 412px viewport.
	 */
	public function test_the_mobile_hero_lists_every_generated_size_and_claims_the_viewport(): void {
		$out  = $this->apply( $this->plain_hero_page(), 'mobile', array(), self::resolver( self::generated() ) );
		$hero = $this->hero( $out );

		self::assertNotNull( $hero );

		self::assertSame(
			self::UPLOADS . 'example-banner-mobile-150x231.webp 150w, '
			. self::UPLOADS . 'example-banner-mobile-300x462.webp 300w, '
			. self::UPLOADS . 'example-banner-mobile-480x739.webp 480w, '
			. self::UPLOADS . 'example-banner-mobile-768x1182.webp 768w, '
			. self::MOBILE_SRC . ' 980w, '
			. self::UPLOADS . 'example-banner-mobile.webp 1080w',
			$hero['srcset'],
			'every generated file, smallest first: the browser can only pick a candidate it is offered'
		);

		self::assertSame(
			'(max-width: 980px) 100vw, 1080px',
			$hero['sizes'],
			'the hero is full-bleed: `100vw` up to the mobile breakpoint, not Divi\'s 480px slot'
		);

		self::assertSame( self::MOBILE_SRC, $hero['src'], '`src` stays a real file: the fallback for a browser without srcset' );
	}

	/**
	 * The preload has to describe the same candidates, or the two disagree.
	 */
	public function test_the_preload_carries_imagesrcset_and_imagesizes(): void {
		$out     = $this->apply( $this->plain_hero_page(), 'mobile', array(), self::resolver( self::generated() ) );
		$preload = $this->preload( $out );
		$hero    = $this->hero( $out );

		self::assertNotNull( $preload );
		self::assertNotNull( $hero );

		self::assertSame( $hero['srcset'], $preload['imagesrcset'] ?? null );
		self::assertSame( $hero['sizes'], $preload['imagesizes'] ?? null );
		self::assertSame( self::MOBILE_SRC, $preload['href'] );
		self::assertSame( 'high', $preload['fetchpriority'] ?? null );
	}

	/**
	 * The preload goes right after the first charset/viewport pair, not after the
	 * one Divi prints 165 KB later.
	 */
	public function test_the_preload_lands_after_the_first_charset_not_after_divis_late_viewport(): void {
		$out     = $this->apply( $this->fixture( 'divi-home.html' ), 'mobile', array(), self::resolver( self::generated() ) );
		$preload = $this->preload( $out );

		self::assertNotNull( $preload );

		$charset  = strpos( $out, '<meta charset' );
		$viewport = strpos( $out, '<meta name="viewport"' );
		$link     = strpos( $out, '<link rel="preload" as="image"' );

		self::assertNotFalse( $charset );
		self::assertNotFalse( $viewport );
		self::assertNotFalse( $link );

		self::assertGreaterThan( $charset, $link, 'the charset has to stay first' );
		self::assertLessThan( $viewport, $link, 'the preload must come before the viewport Divi prints deep in the head' );
		self::assertLessThan( 4096, $link, 'a preload 165 KB into the head has lost the priority it exists to win' );
	}

	/**
	 * Idempotency survives the new attributes: a second pass adds nothing.
	 */
	public function test_the_rewrite_is_idempotent(): void {
		$settings = array();
		$sources  = self::resolver( self::generated() );

		$once  = $this->apply( $this->fixture( 'divi-home.html' ), 'mobile', $settings, $sources );
		$twice = $this->apply( $once, 'mobile', $settings, $sources );

		self::assertSame( $once, $twice );
		self::assertSame( 1, substr_count( $twice, 'as="image"' ) );
	}

	/**
	 * No resolver: the module never invents a file, so the theme's markup stands.
	 */
	public function test_without_a_resolver_the_theme_markup_is_kept(): void {
		$out  = $this->apply( $this->plain_hero_page(), 'mobile' );
		$hero = $this->hero( $out );

		self::assertNotNull( $hero );
		self::assertSame(
			self::THEME_SIZES,
			$hero['sizes'],
			'without metadata the theme sizes are the best available information'
		);
		self::assertStringContainsString( self::MOBILE_SRC . ' 980w', $hero['srcset'] );
	}

	/**
	 * A resolver that knows nothing smaller than the chosen file changes nothing:
	 * `sizes` alone must not make the browser download a *bigger* file.
	 */
	public function test_a_resolver_without_a_smaller_candidate_changes_nothing(): void {
		$only_large = array(
			array(
				'url'    => self::MOBILE_SRC,
				'width'  => 980,
				'height' => 1508,
			),
			array(
				'url'    => self::UPLOADS . 'example-banner-mobile.webp',
				'width'  => 1080,
				'height' => 1662,
			),
		);

		$out  = $this->apply( $this->plain_hero_page(), 'mobile', array(), self::resolver( $only_large ) );
		$hero = $this->hero( $out );

		self::assertNotNull( $hero );
		self::assertSame( self::THEME_SIZES, $hero['sizes'] );
	}

	/**
	 * The desktop variant is out of scope on purpose: its `sizes` already describes
	 * the slot and its LCP is 1,4 s on the live site.
	 */
	public function test_the_desktop_variant_keeps_the_theme_srcset(): void {
		$out  = $this->apply( $this->fixture( 'divi-home.html' ), 'desktop', array(), self::resolver( self::generated() ) );
		$hero = $this->img_with_src( $out, 'https://example.com/wp-content/uploads/2026/11/example-banner-desktop.webp' );

		self::assertNotNull( $hero );
		self::assertStringContainsString( 'example-banner-desktop.webp 1920w', $hero['srcset'] );
		self::assertStringNotContainsString( '-768x1182.webp', $hero['srcset'], 'the mobile files are not candidates on the desktop variant' );
		self::assertStringNotContainsString( '100vw, 1920px', $hero['sizes'], 'the desktop `sizes` claim is the theme\'s, not ours' );
	}

	/**
	 * A resolver that answers with junk cannot break the page.
	 */
	public function test_a_broken_resolver_is_ignored(): void {
		$junk = static function ( string $url ): array {
			unset( $url );

			return array(
				array(
					'url'   => '',
					'width' => 0,
				),
				array( 'width' => 480 ),
				array(
					'url'   => self::UPLOADS . 'x-1x1.webp',
					'width' => -5,
				),
			);
		};

		$out  = $this->apply( $this->plain_hero_page(), 'mobile', array(), $junk );
		$hero = $this->hero( $out );

		self::assertNotNull( $hero );
		self::assertSame(
			self::THEME_SIZES,
			$hero['sizes'],
			'junk rows are dropped, and with no real candidate the markup is left alone'
		);
	}
}
