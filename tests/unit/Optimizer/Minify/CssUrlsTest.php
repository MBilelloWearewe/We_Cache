<?php
/**
 * Relative `url()`/`@import` rewriting for a stylesheet that moves (G7.1).
 *
 * A CSS file taken out of `themes/x/css/` and served from
 * `cache/we-cache/assets/css/` keeps its text: every relative reference has to be
 * resolved against the file it came from, or the backgrounds silently 404.
 * Root-relative, scheme-relative and absolute URLs are already independent of
 * the file's location and are left alone.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Optimizer\Minify;

use WeCache\Optimizer\Minify\CssUrls;
use WeCache\Tests\Unit\Optimizer\OptimizerTestCase;

final class CssUrlsTest extends OptimizerTestCase {

	private const SOURCE = 'https://example.test/wp-content/themes/divi-child/css/style.css';

	/**
	 * @dataProvider rewritable_css
	 */
	public function test_it_resolves_relative_references_against_the_original_file( string $css, string $expected ): void {
		self::assertSame( $expected, CssUrls::absolutize( $css, self::SOURCE ) );
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function rewritable_css(): array {
		return array(
			'parent directory'    => array(
				'.a{background:url(../img/bg.png)}',
				'.a{background:url(https://example.test/wp-content/themes/divi-child/img/bg.png)}',
			),
			'sibling keep query'  => array(
				'.a{background:url("img/bg.png?ver=2")}',
				'.a{background:url("https://example.test/wp-content/themes/divi-child/css/img/bg.png?ver=2")}',
			),
			'fragment kept'       => array(
				'.a{mask:url(icons.svg#check)}',
				'.a{mask:url(https://example.test/wp-content/themes/divi-child/css/icons.svg#check)}',
			),
			'single quoted'       => array(
				".a{background:url('img/bg.png')}",
				".a{background:url('https://example.test/wp-content/themes/divi-child/css/img/bg.png')}",
			),
			'import'              => array(
				'@import "other.css";',
				'@import "https://example.test/wp-content/themes/divi-child/css/other.css";',
			),
			'import url()'        => array(
				'@import url(other.css);',
				'@import url(https://example.test/wp-content/themes/divi-child/css/other.css);',
			),
			'several in one rule' => array(
				'.a{background:url(a.png),url(../b.png)}',
				'.a{background:url(https://example.test/wp-content/themes/divi-child/css/a.png),url(https://example.test/wp-content/themes/divi-child/b.png)}',
			),
		);
	}

	/**
	 * @dataProvider untouched_css
	 */
	public function test_it_leaves_references_that_survive_the_move( string $css ): void {
		self::assertSame( $css, CssUrls::absolutize( $css, self::SOURCE ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function untouched_css(): array {
		return array(
			'root relative'   => array( '.a{background:url(/wp-content/uploads/x.png)}' ),
			'scheme relative' => array( '.a{background:url(//fonts.gstatic.com/x.woff2)}' ),
			'https'           => array( '.a{background:url(https://cdn.example.org/x.png)}' ),
			'data uri'        => array( '.a{background:url(data:image/gif;base64,R0lGOD)}' ),
			'empty'           => array( '.a{background:url()}' ),
			'no url at all'   => array( '.a{color:red}' ),
			'absolute import' => array( '@import url(https://cdn.example.org/x.css);' ),
		);
	}

	public function test_a_stylesheet_at_the_site_root_resolves_upwards(): void {
		self::assertSame(
			'.a{background:url(https://example.test/img/x.png)}',
			CssUrls::absolutize( '.a{background:url(img/x.png)}', 'https://example.test/x.css' )
		);
		self::assertSame(
			'.a{background:url(https://example.test/img/x.png)}',
			CssUrls::absolutize( '.a{background:url(../img/x.png)}', 'https://example.test/css/x.css' )
		);
	}

	public function test_it_ignores_urls_that_would_walk_outside_the_site(): void {
		$css = '.a{background:url(../../../../etc/passwd)}';

		self::assertSame(
			'.a{background:url(https://example.test/etc/passwd)}',
			CssUrls::absolutize( $css, self::SOURCE )
		);
	}
}
