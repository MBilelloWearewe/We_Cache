<?php
/**
 * Pasted critical CSS cannot escape its `<style>` element (F5).
 *
 * The critical-CSS field prints verbatim between `<style id="we-cache-critical">`
 * and `</style>` on every page that is stored with that mode on. The field comes
 * from the panel, from a JSON import or from `config.php`, so a `</style>` followed
 * by `<script>` turned an admin-only input into markup that runs for anonymous
 * visitors — a stored XSS whose only barrier was that nobody pasted it.
 *
 * There is no legitimate reason for a closing tag, a comment bracket or an
 * `expression()` in a block of critical CSS, so they are removed at the two
 * places the value passes through: the typed settings (panel, import, runtime) and
 * the insertion point (a hand-edited `config.php`).
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

// phpcs:disable WordPress.WP.EnqueuedResources -- Every <script>, <style> and <link> here is fixture data the optimizer rewrites.

namespace WeCache\Tests\Unit\Optimizer\CssAsync;

use WeCache\Optimizer\CssAsync\Stylesheets;
use WeCache\Optimizer\Settings\CssAsyncSettings;
use WeCache\Tests\Unit\Optimizer\OptimizerTestCase;

final class CriticalCssTest extends OptimizerTestCase {

	private const PAYLOAD = 'body{color:#111}</style><script>alert(1)</script><style>a{color:red}';

	/**
	 * The document the optimizer rewrites, with one deferrable stylesheet.
	 */
	private function document_with_link(): string {
		return $this->document( '<link rel="stylesheet" id="swiper" href="https://example.test/wp-content/plugins/x/swiper.css" media="all" />' );
	}

	/**
	 * One critical-mode pass.
	 */
	private function optimize( string $css ): string {
		$settings = new CssAsyncSettings( true, CssAsyncSettings::MODE_CRITICAL, array(), $css );

		return ( new Stylesheets() )->apply( $this->document_with_link(), $settings );
	}

	/**
	 * The settings themselves refuse to keep the payload, whichever way the value
	 * arrived (panel field, JSON import, stored `config.php`).
	 */
	public function test_the_typed_settings_strip_the_escaping_sequences(): void {
		$settings = CssAsyncSettings::from_array(
			array(
				'enabled'      => '1',
				'mode'         => CssAsyncSettings::MODE_CRITICAL,
				'critical_css' => self::PAYLOAD,
			)
		);

		$css = $settings->critical_css();

		self::assertStringNotContainsString( '</style', strtolower( $css ) );
		self::assertStringNotContainsString( '<script', strtolower( $css ) );
		self::assertStringNotContainsString( '<style', strtolower( $css ) );
		self::assertStringContainsString( 'body{color:#111}', $css, 'the legitimate CSS survives' );
		self::assertStringContainsString( 'a{color:red}', $css );
	}

	/**
	 * The injection point cleans the value as well, so `config.php` cannot leak it.
	 */
	public function test_the_insertion_point_strips_it_even_when_the_settings_are_constructed_by_hand(): void {
		// A hand-built settings object bypasses `from_array`, which is what a
		// hand-edited `config.php` looks like once RuntimeConfig hands it over.
		$settings = new CssAsyncSettings( true, CssAsyncSettings::MODE_CRITICAL, array(), self::PAYLOAD );
		$result   = ( new Stylesheets() )->apply( $this->document_with_link(), $settings );

		self::assertStringNotContainsString( '<script', strtolower( $result ) );
		self::assertSame( 1, substr_count( strtolower( $result ), '</style>' ), 'the critical CSS block is the only style element' );
	}

	/**
	 * The whole pipeline, not just the module: the stored page has no script.
	 */
	public function test_the_pipeline_output_cannot_carry_the_payload(): void {
		$out = $this->optimize( self::PAYLOAD );

		self::assertStringNotContainsString( '<script>alert(1)</script>', $out );

		$open = strpos( $out, '<style id="we-cache-critical"' );

		self::assertIsInt( $open, 'the critical block is inserted' );

		$close = strpos( $out, '</style>', $open );

		self::assertIsInt( $close );

		$css = substr( $out, (int) $open, (int) $close - (int) $open );

		self::assertStringNotContainsString( '</style', strtolower( $css ) );
		self::assertStringNotContainsString( '<script', strtolower( $css ) );
	}

	/**
	 * The rest of the escaping alphabet: comments, other tags and `expression()`.
	 */
	public function test_the_other_escaping_sequences_are_removed_too(): void {
		$css = CssAsyncSettings::sanitize_css(
			'a{background:url(x)} <!-- b{color:red} --> <iframe src=//evil> i{width:expression(alert(1))} </STYLE\n><img src=x onerror=alert(1)>'
		);

		self::assertStringNotContainsString( '<!--', $css );
		self::assertStringNotContainsString( '-->', $css );
		self::assertStringNotContainsString( '<iframe', strtolower( $css ) );
		self::assertStringNotContainsString( '<img', strtolower( $css ) );
		self::assertStringNotContainsString( '</style', strtolower( $css ) );
		self::assertStringNotContainsString( 'expression', strtolower( $css ) );
		self::assertStringContainsString( 'a{background:url(x)}', $css );
	}

	/**
	 * Every closing-tag variant the security review tried (F5 probe).
	 *
	 * The sanitizer runs twice — on the typed settings and again at the insertion
	 * point — so each case is checked through both, plus a hand-built settings
	 * object: that is what a hand-edited `config.php` (a dirty private value) looks
	 * like by the time the optimizer sees it.
	 *
	 * @dataProvider closing_tag_variants
	 */
	public function test_every_closing_tag_variant_is_neutralised( string $payload ): void {
		$typed = CssAsyncSettings::from_array(
			array(
				'enabled'      => '1',
				'mode'         => CssAsyncSettings::MODE_CRITICAL,
				'critical_css' => $payload,
			)
		);

		self::assert_no_markup( 'settings: ' . $payload, $typed->critical_css() );

		$hand  = new CssAsyncSettings( true, CssAsyncSettings::MODE_CRITICAL, array(), $payload );
		$style = ( new Stylesheets() )->apply( $this->document_with_link(), $hand );

		self::assertStringNotContainsString( '<script', strtolower( $style ), 'insertion: ' . $payload );
		self::assertSame(
			1,
			substr_count( strtolower( $style ), '</style>' ),
			'insertion: the critical block is the only style element (' . $payload . ')'
		);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function closing_tag_variants(): array {
		return array(
			'plain'          => array( '</style><script>alert(1)</script>' ),
			'upper with gap' => array( '</STYLE ><script>A</script>' ),
			'newline'        => array( "</style\n><script>A</script>" ),
			'tab'            => array( "</style\t><script>A</script>" ),
			'space'          => array( '</ style><img src=x>' ),
			'split tag'      => array( '</st</style>yle><script>A</script>' ),
			'comment'        => array( '<!--</style>--><script>A</script>' ),
			'entity'         => array( '&lt;/style&gt;&lt;script&gt;A' ),
			'numeric entity' => array( '&#60;/style&#62;' ),
		);
	}

	/**
	 * What "neutralised" means for a block of CSS: no element can be opened or
	 * closed from it, and no comment bracket can hide one.
	 */
	private static function assert_no_markup( string $label, string $css ): void {
		$lower = strtolower( $css );

		self::assertStringNotContainsString( '</style', $lower, $label );
		self::assertStringNotContainsString( '<style', $lower, $label );
		self::assertStringNotContainsString( '<script', $lower, $label );
		self::assertStringNotContainsString( '<img', $lower, $label );
		self::assertStringNotContainsString( '<!--', $css, $label );
		self::assertStringNotContainsString( '-->', $css, $label );
	}

	/**
	 * An attribute selector that contains `<` is valid CSS, not markup (F5).
	 */
	public function test_an_attribute_selector_with_a_bracket_survives(): void {
		$css = 'a[href^="<"]{color:red}';

		self::assertSame( $css, CssAsyncSettings::sanitize_css( $css ) );
	}

	/**
	 * Valid CSS is left alone: the sanitizer removes markup, not styling.
	 */
	public function test_valid_css_is_untouched(): void {
		$css = '.et_pb_section{background:#fff}.hero>img{max-width:100%}@media (max-width:980px){.a{color:red}}a[href^="<"]{color:blue}';

		self::assertSame( $css, CssAsyncSettings::sanitize_css( $css ) );
	}
}
