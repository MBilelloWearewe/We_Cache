<?php
/**
 * The head helper shared by the media modules.
 *
 * Preloads and resource hints must land after `<meta charset>` and
 * `<meta name="viewport">` (spec: the charset declaration has to be within the
 * first 1024 bytes) and never inside a `<script>`/`<style>`/`<title>` raw text
 * block. `WP_HTML_Tag_Processor` rewrites attributes but cannot insert markup,
 * so insertion is offset based: the anchors are located by scanning, and the
 * candidate tags are parsed by the HTML API before they are trusted.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

// phpcs:disable WordPress.WP.EnqueuedResources -- Every <script> and <link> here is HTML fixture data the optimizer rewrites, not markup this code enqueues: the sniff cannot tell a string from an echo.

namespace WeCache\Tests\Unit\Media;

use WeCache\Media\Html;

final class HtmlHeadTest extends MediaTestCase {

	public function test_markup_goes_after_the_charset_when_there_is_no_viewport(): void {
		$html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>Hola</title></head><body><p>x</p></body></html>';
		$out  = Html::insert_into_head( $html, '<link rel="preload" as="image" href="/hero.webp">' );

		self::assertGreaterThan( strpos( $out, '<meta charset="UTF-8">' ), strpos( $out, 'href="/hero.webp"' ) );
		self::assertLessThan( strpos( $out, '<title>' ), strpos( $out, 'href="/hero.webp"' ) );
	}

	public function test_markup_goes_after_the_viewport_when_both_exist(): void {
		$html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>x</title><meta name="viewport" content="width=device-width"><link rel="stylesheet" href="/a.css"></head><body></body></html>';
		$out  = Html::insert_into_head( $html, '<link rel="preconnect" href="https://cdn.example.com">' );

		$markup_at   = strpos( $out, 'https://cdn.example.com' );
		$viewport_at = strpos( $out, 'name="viewport"' ) + strlen( 'name="viewport"' );

		self::assertIsInt( $markup_at );
		self::assertGreaterThan( $viewport_at, $markup_at );
	}

	public function test_the_http_equiv_charset_declaration_is_an_anchor_too(): void {
		$html = '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=UTF-8"><title>x</title></head><body></body></html>';
		$out  = Html::insert_into_head( $html, '<link rel="preload" as="image" href="/hero.webp">' );

		self::assertGreaterThan( strpos( $out, 'charset=UTF-8' ), strpos( $out, 'href="/hero.webp"' ) );
	}

	public function test_a_greater_than_sign_inside_an_attribute_does_not_end_the_tag(): void {
		$html = '<!DOCTYPE html><html><head><meta name="description" content="a > b"><meta charset="UTF-8"><title>x</title></head><body></body></html>';
		$out  = Html::insert_into_head( $html, '<link rel="preload" as="image" href="/hero.webp">' );

		self::assertGreaterThan( strpos( $out, '<meta charset="UTF-8">' ), strpos( $out, 'href="/hero.webp"' ) );
		self::assertStringContainsString( '<meta name="description" content="a > b">', $out );
	}

	public function test_a_meta_tag_inside_a_script_is_not_an_anchor(): void {
		$html = '<!DOCTYPE html><html><head><script>var s = \'<meta charset="UTF-8">\';</script><title>x</title></head><body></body></html>';
		$out  = Html::insert_into_head( $html, '<link rel="preload" as="image" href="/hero.webp">' );

		self::assertStringContainsString( '<script>var s = \'<meta charset="UTF-8">\';</script>', $out, 'the script body is untouched' );
		self::assertStringContainsString( '<head>' . "\n" . '<link rel="preload" as="image" href="/hero.webp"><script>', $out, 'the fallback anchor is the head opening tag' );
	}

	public function test_without_a_head_nothing_is_inserted(): void {
		$html = '<div><p>x</p></div>';

		self::assertSame( $html, Html::insert_into_head( $html, '<link rel="preconnect" href="https://cdn.example.com">' ) );
	}

	public function test_the_same_markup_is_never_inserted_twice(): void {
		$html = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body></body></html>';
		$once = Html::insert_into_head( $html, '<link rel="preload" as="image" href="/hero.webp">' );

		self::assertSame(
			$once,
			Html::insert_into_head( $once, '<link rel="preload" as="image" href="/hero.webp">' )
		);
	}
}
