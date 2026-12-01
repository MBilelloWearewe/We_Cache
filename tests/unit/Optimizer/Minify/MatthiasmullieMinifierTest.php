<?php
/**
 * The adapter over the minifier library (G7.1).
 *
 * The library is a dev dependency today: whether it ships vendored, prefixed
 * with Strauss or PHP-Scoper is decided later. Everything the plugin knows about
 * it goes through this adapter, so that decision changes one class. The adapter
 * also owns the "never break the page" rule: a file the library chokes on is
 * returned untouched instead of throwing.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Optimizer\Minify;

use WeCache\Optimizer\Minify\MatthiasmullieMinifier;
use WeCache\Tests\Unit\Optimizer\OptimizerTestCase;

final class MatthiasmullieMinifierTest extends OptimizerTestCase {

	public function test_it_minifies_css(): void {
		$css = "/* keep out */\n.a {\n\tcolor: #FFFFFF;\n}\n";

		$minified = ( new MatthiasmullieMinifier() )->minify_css( $css );

		self::assertStringNotContainsString( '/* keep out */', $minified );
		self::assertStringContainsString( '.a{color:#FFF}', $minified );
	}

	public function test_it_minifies_javascript(): void {
		$js = "/* c */\nfunction add( a, b ) {\n\treturn a + b;\n}\n";

		$minified = ( new MatthiasmullieMinifier() )->minify_js( $js );

		self::assertStringNotContainsString( '/* c */', $minified );
		self::assertStringContainsString( 'function add(a,b){return a+b}', $minified );
	}

	public function test_it_never_inlines_images_or_follows_imports(): void {
		$this->write_file( 'wp-content/themes/x/css/img/one.png', str_repeat( 'x', 10 ) );
		$this->write_file( 'wp-content/themes/x/css/other.css', '.other{color:red}' );

		$css = '.a{background:url(img/one.png)}@import "other.css";';

		$minified = ( new MatthiasmullieMinifier() )->minify_css( $css );

		self::assertStringNotContainsString( 'base64', $minified );
		self::assertStringContainsString( 'url(img/one.png)', $minified );
		self::assertStringContainsString( '@import "other.css"', $minified );
	}

	public function test_malformed_input_never_breaks_the_page(): void {
		$minifier = new MatthiasmullieMinifier();

		// The point is that nothing throws: the page keeps code it can execute.
		self::assertNotSame( '', $minifier->minify_js( 'function ( { broken' ) );
		self::assertNotSame( '', $minifier->minify_css( '.a{color:' ) );
	}

	public function test_empty_input_stays_empty(): void {
		$minifier = new MatthiasmullieMinifier();

		self::assertSame( '', $minifier->minify_css( '' ) );
		self::assertSame( '', $minifier->minify_js( '' ) );
	}
}
