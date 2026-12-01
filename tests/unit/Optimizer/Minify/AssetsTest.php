<?php
/**
 * Minification of local CSS/JS in the cached HTML (G7.1).
 *
 * Acceptance criteria from PLAN-BRECHA §6 G7.1: a CSS file with a relative
 * `url(../img/x.png)` keeps working after being moved, an excluded file is left
 * intact and a `.min.css` is not touched.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

// phpcs:disable WordPress.WP.EnqueuedResources -- Every <script> and <link> here is HTML fixture data the optimizer rewrites, not markup this code enqueues: the sniff cannot tell a string from an echo.

namespace WeCache\Tests\Unit\Optimizer\Minify;

use WeCache\Optimizer\Context;
use WeCache\Optimizer\Minify\Assets;
use WeCache\Optimizer\Minify\AssetStore;
use WeCache\Optimizer\Minify\MatthiasmullieMinifier;
use WeCache\Optimizer\Settings\MinifySettings;
use WeCache\Tests\Unit\Optimizer\OptimizerTestCase;

final class AssetsTest extends OptimizerTestCase {

	private function assets( ?Context $context = null ): Assets {
		$context  = $context ?? $this->context();
		$minifier = new MatthiasmullieMinifier();

		return new Assets(
			new AssetStore( $context, AssetStore::KIND_CSS, $minifier ),
			new AssetStore( $context, AssetStore::KIND_JS, $minifier )
		);
	}

	private function css_file( string $html ): string {
		$pattern = '#assets/css/([0-9a-f]{16}\.css)#';

		self::assertSame( 1, preg_match( $pattern, $html, $matches ), 'expected one generated stylesheet in: ' . $html );

		return (string) file_get_contents( $this->site_root() . '/wp-content/cache/we-cache/assets/css/' . $matches[1] );
	}

	public function test_a_moved_stylesheet_keeps_its_relative_urls_working(): void {
		$this->write_file(
			'wp-content/themes/divi-child/css/style.css',
			"/* banner */\n.hero { background: url(../img/hero.png?ver=2) no-repeat; color: #FFFFFF; }"
		);

		$html = $this->document(
			'<link rel="stylesheet" id="theme-css" href="https://example.test/wp-content/themes/divi-child/css/style.css?ver=4.27.9" media="(max-width: 980px)" />'
		);

		$result = $this->assets()->apply( $html, new MinifySettings( true ) );

		self::assertStringContainsString( 'id="theme-css"', $result );
		self::assertStringContainsString( 'media="(max-width: 980px)"', $result );
		self::assertStringNotContainsString( 'themes/divi-child/css/style.css', $result );

		$stored = $this->css_file( $result );

		self::assertStringNotContainsString( '/* banner */', $stored );
		self::assertStringContainsString( 'color:#FFF', $stored );
		self::assertStringContainsString(
			'url(https://example.test/wp-content/themes/divi-child/img/hero.png?ver=2)',
			$stored
		);
	}

	public function test_it_minifies_each_stylesheet_once_per_page(): void {
		$this->write_file( 'wp-content/themes/divi-child/css/style.css', '.a{color:red}.b{color:blue}' );

		$html = $this->document(
			'<link rel="stylesheet" href="https://example.test/wp-content/themes/divi-child/css/style.css" />'
			. '<link rel="stylesheet" href="https://example.test/wp-content/themes/divi-child/css/style.css?ver=2" />'
		);

		$result = $this->assets()->apply( $html, new MinifySettings( true ) );
		$files  = glob( $this->site_root() . '/wp-content/cache/we-cache/assets/css/*.css' );

		self::assertIsArray( $files );
		self::assertCount( 2, $files, 'the version is part of the identity, so the two links do not collide' );
		self::assertSame( 2, substr_count( (string) $result, 'assets/css/' ) );
	}

	/**
	 * @dataProvider untouched_stylesheets
	 */
	public function test_it_leaves_stylesheets_alone( string $link ): void {
		$this->write_file( 'wp-content/themes/divi-child/css/style.css', '.a{color:red}' );
		$this->write_file( 'wp-content/themes/divi-child/css/style.min.css', '.a{color:red}' );

		$html   = $this->document( $link );
		$result = $this->assets()->apply( $html, new MinifySettings( true ) );

		self::assertSame( $html, $result );
		self::assertSame( array(), glob( $this->site_root() . '/wp-content/cache/we-cache/assets/css/*' ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function untouched_stylesheets(): array {
		return array(
			'already minified'       => array( '<link rel="stylesheet" href="https://example.test/wp-content/themes/divi-child/css/style.min.css" />' ),
			'opted out by attribute' => array( '<link rel="stylesheet" href="https://example.test/wp-content/themes/divi-child/css/style.css" data-no-optimize />' ),
			'opted out by class'     => array( '<link rel="stylesheet" href="https://example.test/wp-content/themes/divi-child/css/style.css" class="we-cache-skip" />' ),
			'third party'            => array( '<link rel="stylesheet" href="https://fonts.googleapis.com/css?family=Open+Sans" />' ),
			'outside wp dirs'        => array( '<link rel="stylesheet" href="https://example.test/wp-admin/css/common.css" />' ),
			'traversal'              => array( '<link rel="stylesheet" href="https://example.test/wp-content/../wp-config.php" />' ),
			'missing file'           => array( '<link rel="stylesheet" href="https://example.test/wp-content/themes/divi-child/css/nope.css" />' ),
		);
	}

	public function test_an_excluded_file_is_left_intact(): void {
		$this->write_file( 'wp-content/themes/divi-child/css/style.css', '.a{color:red}' );

		$html   = $this->document( '<link rel="stylesheet" href="https://example.test/wp-content/themes/divi-child/css/style.css" />' );
		$result = $this->assets()->apply( $html, new MinifySettings( true, MinifySettings::DEFAULT_MAX_BYTES, array( 'divi-child' ) ) );

		self::assertSame( $html, $result );
	}

	public function test_it_minifies_local_javascript(): void {
		$this->write_file( 'wp-content/themes/Divi/js/scripts.js', "/* divi */\nfunction et_go( a ) { return a; }" );

		$html = $this->document( '', '<script id="divi-js" src="https://example.test/wp-content/themes/Divi/js/scripts.js?ver=4.27.9"></script>' );

		$result = $this->assets()->apply( $html, new MinifySettings( true ) );

		self::assertStringContainsString( 'id="divi-js"', $result );
		self::assertSame( 1, preg_match( '#assets/js/([0-9a-f]{16}\.js)#', $result, $matches ) );
		self::assertStringContainsString(
			'function et_go(a){return a}',
			(string) file_get_contents( $this->site_root() . '/wp-content/cache/we-cache/assets/js/' . $matches[1] )
		);
	}

	/**
	 * @dataProvider untouched_scripts
	 */
	public function test_it_leaves_scripts_alone( string $script ): void {
		$this->write_file( 'wp-content/themes/Divi/js/scripts.js', 'var a = 1;' );

		$html = $this->document( $script );

		self::assertSame( $html, $this->assets()->apply( $html, new MinifySettings( true ) ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function untouched_scripts(): array {
		return array(
			'already minified' => array( '<script src="https://example.test/wp-content/themes/Divi/js/scripts.min.js"></script>' ),
			'opted out'        => array( '<script src="https://example.test/wp-content/themes/Divi/js/scripts.js" data-no-optimize></script>' ),
			'third party'      => array( '<script src="https://www.googletagmanager.com/gtag/js?id=G-1"></script>' ),
			'not javascript'   => array( '<script type="application/ld+json" src="https://example.test/wp-content/themes/Divi/js/scripts.js"></script>' ),
			'inline'           => array( '<script>var a = 1;</script>' ),
			'delayed by G7.4'  => array( '<script type="text/we-cache-delay" data-src="https://example.test/wp-content/themes/Divi/js/scripts.js"></script>' ),
		);
	}

	public function test_it_is_idempotent(): void {
		$this->write_file( 'wp-content/themes/divi-child/css/style.css', '.a{color:red}' );

		$html  = $this->document( '<link rel="stylesheet" href="https://example.test/wp-content/themes/divi-child/css/style.css" />' );
		$once  = $this->assets()->apply( $html, new MinifySettings( true ) );
		$twice = $this->assets()->apply( $once, new MinifySettings( true ) );

		self::assertSame( $once, $twice );
	}

	public function test_it_does_nothing_when_disabled(): void {
		$this->write_file( 'wp-content/themes/divi-child/css/style.css', '.a{color:red}' );

		$html = $this->document( '<link rel="stylesheet" href="https://example.test/wp-content/themes/divi-child/css/style.css" />' );

		self::assertSame( $html, $this->assets()->apply( $html, new MinifySettings( false ) ) );
	}

	public function test_it_minifies_a_stylesheet_that_g72_already_made_asynchronous(): void {
		$this->write_file( 'wp-content/plugins/supreme-modules/public/css/swiper.css', '.swiper{color:#FFFFFF}' );

		$html = $this->document(
			'<link rel="stylesheet" href="https://example.test/wp-content/plugins/supreme-modules/public/css/swiper.css" media="print" onload="this.media=\'all\'" data-we-cache="defer-css" />'
		);

		$result = $this->assets()->apply( $html, new MinifySettings( true ) );

		self::assertStringContainsString( 'data-we-cache="defer-css"', $result );
		self::assertStringContainsString( 'assets/css/', $result );
	}
}
