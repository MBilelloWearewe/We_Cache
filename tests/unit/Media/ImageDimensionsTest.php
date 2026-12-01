<?php
/**
 * G8.3 — Missing image dimensions.
 *
 * CLS comes from images without intrinsic size. The module asks a injected
 * resolver (WordPress attachment metadata, `getimagesize()` of a local file,
 * both cached by the integration) and writes the attributes it gets. SVG
 * without a known `viewBox` is never touched, and nothing is invented when the
 * resolver has no answer.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

// phpcs:disable WordPress.WP.EnqueuedResources -- Every <script> and <link> here is HTML fixture data the optimizer rewrites, not markup this code enqueues: the sniff cannot tell a string from an echo.

namespace WeCache\Tests\Unit\Media;

use WeCache\Media\Context;
use WeCache\Media\ImageDimensions;
use WeCache\Media\Settings;

final class ImageDimensionsTest extends MediaTestCase {

	private const HEAD = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>';

	/**
	 * @var array<int, string>
	 */
	private array $asked = array();

	/**
	 * Resolver that answers from a fixed map and records every call.
	 *
	 * @param array<string, array{0: int, 1: int}> $map URL => [width, height].
	 */
	private function resolver( array $map ): callable {
		return function ( string $url ) use ( $map ): ?array {
			$this->asked[] = $url;

			return $map[ $url ] ?? null;
		};
	}

	/**
	 * @param array<string, array{0: int, 1: int}> $map      URL => [width, height].
	 * @param array<string, mixed>                 $settings Raw option values.
	 */
	private function apply( string $body, array $map, array $settings = array() ): string {
		$html = self::HEAD . $body . '</body></html>';

		return ( new ImageDimensions( Settings::from_array( $settings ), $this->resolver( $map ) ) )->apply( $html, Context::desktop() );
	}

	public function test_missing_dimensions_are_written(): void {
		$out = $this->apply(
			'<img src="https://site.test/wp-content/uploads/hero.webp" alt="">',
			array( 'https://site.test/wp-content/uploads/hero.webp' => array( 1200, 800 ) )
		);

		$imgs = $this->tag_attributes( $out, 'img' );

		self::assertSame( '1200', $imgs[0]['width'] ?? '' );
		self::assertSame( '800', $imgs[0]['height'] ?? '' );
	}

	public function test_only_the_missing_side_is_filled(): void {
		$out = $this->apply(
			'<img src="/hero.webp" width="1200">',
			array( '/hero.webp' => array( 1200, 800 ) )
		);

		$imgs = $this->tag_attributes( $out, 'img' );

		self::assertSame( '1200', $imgs[0]['width'] ?? '' );
		self::assertSame( '800', $imgs[0]['height'] ?? '' );
	}

	public function test_complete_images_never_hit_the_resolver(): void {
		$out = $this->apply(
			'<img src="/hero.webp" width="1200" height="800">',
			array( '/hero.webp' => array( 10, 10 ) )
		);

		self::assertSame( array(), $this->asked, 'a complete image costs no lookup' );
		self::assertStringContainsString( 'width="1200" height="800"', str_replace( "'", '"', $out ) );
	}

	public function test_unknown_images_are_left_alone(): void {
		$out = $this->apply( '<img src="/missing.webp">', array() );

		self::assertArrayNotHasKey( 'width', $this->tag_attributes( $out, 'img' )[0] );
	}

	public function test_svg_is_never_measured(): void {
		$out = $this->apply(
			'<img src="/logo.svg">',
			array( '/logo.svg' => array( 24, 24 ) )
		);

		self::assertArrayNotHasKey( 'width', $this->tag_attributes( $out, 'img' )[0], 'an SVG without a viewBox has no reliable size' );
		self::assertSame( array(), $this->asked );
	}

	public function test_placeholders_and_data_uris_are_skipped(): void {
		$out = $this->apply(
			'<img src="data:image/gif;base64,R0lGOD" data-src="/real.webp">'
			. '<img src="/excluded.webp" class="we-cache-skip">'
			. '<img src="/excluded2.webp" data-no-optimize="1">',
			array(
				'/real.webp'      => array( 1200, 800 ),
				'/excluded.webp'  => array( 1200, 800 ),
				'/excluded2.webp' => array( 1200, 800 ),
			)
		);

		foreach ( $this->tag_attributes( $out, 'img' ) as $img ) {
			self::assertArrayNotHasKey( 'width', $img );
		}
	}

	public function test_disabled_setting_returns_the_html_unchanged(): void {
		$html = self::HEAD . '<img src="/hero.webp"></body></html>';

		self::assertSame(
			$html,
			( new ImageDimensions( Settings::from_array( array( 'dimensions_enabled' => false ) ), $this->resolver( array( '/hero.webp' => array( 1, 1 ) ) ) ) )->apply( $html, Context::mobile() )
		);
	}
}
