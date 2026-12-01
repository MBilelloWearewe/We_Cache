<?php
/**
 * G8.4 — Fonts.
 *
 * Preload the fonts of the first render, force `font-display: swap` on local
 * `@font-face` rules that do not declare it, and report what the diagnostics
 * need to warn about (Google Fonts still remote, `.otf`/`.ttf` without woff2 —
 * a case we measured on a real site with a custom brand font).
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

// phpcs:disable WordPress.WP.EnqueuedResources -- Every <script> and <link> here is HTML fixture data the optimizer rewrites, not markup this code enqueues: the sniff cannot tell a string from an echo.

namespace WeCache\Tests\Unit\Media;

use WeCache\Media\Context;
use WeCache\Media\Fonts;
use WeCache\Media\Settings;

final class FontsTest extends MediaTestCase {

	private const OPEN_SANS_WOFF2 = 'https://example.com/wp-content/uploads/et-fonts/OpenSans-400.woff2';
	private const HEADER          = '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width"></head><body><h1>Hola</h1></body></html>';

	private const CSS = "@font-face {font-family: 'Open Sans';font-style: normal;font-weight: 400;font-display: swap;src: url(https://fonts.gstatic.com/open-sans-400.woff2) format('woff2');}"
		. "@font-face {font-family: 'Sample';font-style: normal;font-weight: 400;src: url(/wp-content/uploads/Sample.otf) format('opentype');}"
		. "@font-face {font-family: 'Legacy';src: url(/x.ttf) format('truetype');}"
		. "body{font-family:'Open Sans', sans-serif;}"
		. 'h1, h2{font-family: Sample, serif;}';

	/**
	 * @param array<string, mixed> $settings Raw option values.
	 */
	private function fonts( array $settings = array() ): Fonts {
		return new Fonts( Settings::from_array( $settings ) );
	}

	public function test_first_render_fonts_are_preloaded_with_type_and_crossorigin(): void {
		$out = $this->fonts(
			array(
				'fonts_preload' => array( self::OPEN_SANS_WOFF2 ),
			)
		)->apply( self::HEADER, Context::desktop() );

		$link = $this->link_with_href( $out, self::OPEN_SANS_WOFF2 );

		self::assertNotNull( $link, 'the configured font must be preloaded' );
		self::assertSame( 'preload', $link['rel'] );
		self::assertSame( 'font', $link['as'] );
		self::assertSame( 'font/woff2', $link['type'] );
		self::assertSame( 'anonymous', $link['crossorigin'], 'fonts are always fetched in CORS mode' );
	}

	public function test_the_preload_lands_after_charset_and_viewport(): void {
		$out = $this->fonts( array( 'fonts_preload' => array( self::OPEN_SANS_WOFF2 ) ) )->apply( self::HEADER, Context::desktop() );

		$font_at     = strpos( $out, self::OPEN_SANS_WOFF2 );
		$charset_at  = strpos( $out, '<meta charset' );
		$viewport_at = strpos( $out, 'name="viewport"' );

		self::assertIsInt( $font_at );
		self::assertGreaterThan( (int) $charset_at, $font_at );
		self::assertGreaterThan( (int) $viewport_at, $font_at );
	}

	public function test_an_existing_preload_is_not_duplicated(): void {
		$html = str_replace(
			'</head>',
			'<link rel="preload" as="font" type="font/woff2" href="' . self::OPEN_SANS_WOFF2 . '" crossorigin="anonymous"></head>',
			self::HEADER
		);

		$out = $this->fonts( array( 'fonts_preload' => array( self::OPEN_SANS_WOFF2 ) ) )->apply( $html, Context::desktop() );

		self::assertSame( 1, substr_count( $out, self::OPEN_SANS_WOFF2 ) );
	}

	public function test_font_display_swap_is_injected_only_where_it_is_missing(): void {
		$out = $this->fonts()->font_display_swap( self::CSS );

		self::assertSame( 3, substr_count( $out, 'font-display' ), 'every face declares it exactly once' );
		self::assertStringContainsString( "font-family: 'Sample';font-style: normal;font-weight: 400;font-display: swap;", $out );
		self::assertSame( 1, substr_count( $out, 'font-display: swap;src: url(https://fonts.gstatic.com/open-sans-400.woff2)' ), 'the face that already declared swap is untouched' );
	}

	public function test_font_display_swap_respects_an_author_choice_of_block(): void {
		$css = "@font-face {font-family: 'Brand';src: url(/brand.woff2) format('woff2');font-display: block;}";

		self::assertSame( $css, $this->fonts()->font_display_swap( $css ) );
	}

	public function test_font_faces_are_parsed_from_local_css(): void {
		$faces = $this->fonts()->font_faces( self::CSS );

		self::assertCount( 3, $faces );
		self::assertSame( 'Open Sans', $faces[0]['family'] );
		self::assertSame( 'woff2', $faces[0]['format'] );
		self::assertTrue( $faces[0]['display_swap'] );
		self::assertSame( 'Sample', $faces[1]['family'] );
		self::assertFalse( $faces[1]['display_swap'] );
		self::assertSame( '/wp-content/uploads/Sample.otf', $faces[1]['url'] );
	}

	public function test_diagnostics_report_legacy_fonts_and_google_fonts(): void {
		$diagnostics = $this->fonts()->diagnostics(
			'<html><head><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Roboto"></head><body></body></html>',
			self::CSS
		);

		self::assertTrue( $diagnostics['google_fonts'] );
		self::assertSame( array( 'Sample', 'Legacy' ), $diagnostics['legacy_fonts'] );
		self::assertSame( 2, $diagnostics['missing_display'] );
	}

	public function test_diagnostics_are_quiet_on_a_healthy_page(): void {
		$diagnostics = $this->fonts()->diagnostics( self::HEADER, self::CSS );

		self::assertFalse( $diagnostics['google_fonts'], 'the Divi inline CSS links to gstatic, not to the Google Fonts API' );
		self::assertSame( array( 'Sample', 'Legacy' ), $diagnostics['legacy_fonts'] );
	}

	public function test_first_render_families_come_from_body_and_headings(): void {
		self::assertSame( array( 'open sans', 'sample' ), $this->fonts()->first_render_families( self::CSS ) );
	}

	public function test_proposed_preloads_are_the_woff2_of_those_families(): void {
		$proposed = $this->fonts()->propose_preloads( self::CSS, 2 );

		self::assertSame( array( 'https://fonts.gstatic.com/open-sans-400.woff2' ), $proposed );
	}

	public function test_google_font_hints_are_removed_only_when_the_fonts_are_local(): void {
		$html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Roboto"></head><body><h1>Hola</h1></body></html>';

		$out = $this->fonts( array( 'fonts_google_local' => true ) )->apply( $html, Context::desktop() );

		self::assertStringNotContainsString( 'fonts.gstatic.com', $out, 'a local font needs no connection to gstatic' );
		self::assertStringNotContainsString( 'fonts.googleapis.com', $out, 'a local font is not downloaded from the API' );
	}

	public function test_google_fonts_are_left_alone_by_default(): void {
		$html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin></head><body><h1>Hola</h1></body></html>';

		self::assertSame( $html, $this->fonts()->apply( $html, Context::desktop() ) );
	}

	public function test_disabled_setting_returns_the_html_unchanged(): void {
		self::assertSame(
			self::HEADER,
			$this->fonts( array( 'fonts_enabled' => false ) )->apply( self::HEADER, Context::mobile() )
		);
	}
}
