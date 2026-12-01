<?php
/**
 * URL/path resolution shared by every optimizer (G7).
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Optimizer;

use Brain\Monkey;
use WeCache\Optimizer\Context;

final class ContextTest extends OptimizerTestCase {

	protected function setUp(): void {
		parent::setUp();

		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();

		parent::tearDown();
	}

	public function test_it_exposes_origin_host_and_asset_locations(): void {
		$context = $this->context();

		self::assertSame( 'https://example.test', $context->origin() );
		self::assertSame( 'example.test', $context->host() );
		self::assertSame( $this->site_root() . '/wp-content/cache/we-cache/assets/css', $context->assets_dir( 'css' ) );
		self::assertSame( 'https://example.test/wp-content/cache/we-cache/assets/js', $context->assets_url( 'js' ) );
	}

	public function test_it_rejects_a_home_url_without_a_host(): void {
		$this->expectException( \InvalidArgumentException::class );

		new Context( '/relative', '/tmp/wp-content', 'https://example.test/wp-content', '/tmp/wp-includes', 'https://example.test/wp-includes', '/tmp/assets', 'https://example.test/assets' );
	}

	public function test_it_rejects_a_relative_asset_subdirectory(): void {
		$this->expectException( \InvalidArgumentException::class );

		$this->context()->assets_dir( '../../etc' );
	}

	/**
	 * @dataProvider local_urls
	 */
	public function test_it_recognises_the_site_itself_as_local( string $url ): void {
		self::assertTrue( $this->context()->is_local( $url ) );
		self::assertFalse( $this->context()->is_external( $url ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function local_urls(): array {
		return array(
			'absolute'              => array( 'https://example.test/wp-includes/js/jquery/jquery.min.js' ),
			'www prefix'            => array( 'https://www.example.test/wp-content/themes/x/style.css' ),
			'protocol relative'     => array( '//example.test/wp-content/themes/x/style.css' ),
			'http scheme'           => array( 'http://example.test/wp-content/themes/x/style.css' ),
			'root relative'         => array( '/wp-content/themes/x/style.css' ),
			'schemeless with port?' => array( 'https://example.test:443/wp-content/x.css' ),
		);
	}

	/**
	 * @dataProvider external_urls
	 */
	public function test_it_recognises_third_parties_as_external( string $url ): void {
		self::assertFalse( $this->context()->is_local( $url ) );
		self::assertTrue( $this->context()->is_external( $url ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function external_urls(): array {
		return array(
			'gtm'               => array( 'https://www.googletagmanager.com/gtm.js?id=GTM-X' ),
			'protocol relative' => array( '//www.googletagmanager.com/gtm.js' ),
			'facebook'          => array( 'https://connect.facebook.net/es_LA/fbevents.js' ),
			'data uri'          => array( 'data:text/javascript,void 0' ),
			'mailto'            => array( 'mailto:hola@example.test' ),
			'lookalike host'    => array( 'https://example.test.evil.tld/wp-content/x.css' ),
		);
	}

	public function test_an_empty_url_is_neither_local_nor_external(): void {
		$context = $this->context();

		self::assertFalse( $context->is_local( '' ) );
		self::assertFalse( $context->is_external( '' ) );
	}

	/**
	 * @dataProvider mappable_urls
	 */
	public function test_it_maps_a_local_url_to_its_file( string $url, string $expected ): void {
		self::assertSame( $this->site_root() . $expected, $this->context()->to_path( $url ) );
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function mappable_urls(): array {
		return array(
			'absolute wp-content' => array( 'https://example.test/wp-content/themes/divi-child/style.css', '/wp-content/themes/divi-child/style.css' ),
			'with version query'  => array( 'https://example.test/wp-includes/js/jquery/jquery.min.js?ver=3.7.1', '/wp-includes/js/jquery/jquery.min.js' ),
			'root relative'       => array( '/wp-content/uploads/2026/01/a.css', '/wp-content/uploads/2026/01/a.css' ),
			'protocol relative'   => array( '//www.example.test/wp-content/x.css', '/wp-content/x.css' ),
			'encoded space'       => array( 'https://example.test/wp-content/my%20theme/x.css', '/wp-content/my theme/x.css' ),
		);
	}

	/**
	 * @dataProvider unmappable_urls
	 */
	public function test_it_refuses_to_map_urls_outside_wp_content_and_wp_includes( string $url ): void {
		self::assertNull( $this->context()->to_path( $url ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function unmappable_urls(): array {
		return array(
			'external'          => array( 'https://cdn.example.org/x.css' ),
			'outside wp dirs'   => array( 'https://example.test/wp-admin/admin.css' ),
			'wp root'           => array( 'https://example.test/wp-config.php' ),
			'traversal'         => array( 'https://example.test/wp-content/../wp-config.php' ),
			'encoded traversal' => array( 'https://example.test/wp-content/%2e%2e/wp-config.php' ),
			'null byte'         => array( "https://example.test/wp-content/x.css\0.php" ),
			'empty'             => array( '' ),
		);
	}

	public function test_it_makes_urls_absolute(): void {
		$context = $this->context();

		self::assertSame( 'https://example.test/wp-content/x.css', $context->absolute_url( 'wp-content/x.css' ) );
		self::assertSame( 'https://example.test/wp-content/x.css', $context->absolute_url( '/wp-content/x.css' ) );
		self::assertSame( 'https://example.test/wp-content/x.css', $context->absolute_url( 'https://example.test/wp-content/x.css' ) );
		self::assertSame( 'https://cdn.example.org/x.css', $context->absolute_url( '//cdn.example.org/x.css' ) );
		self::assertSame( 'data:text/css,body{}', $context->absolute_url( 'data:text/css,body{}' ) );
	}

	public function test_from_wordpress_reads_the_site_locations_from_core(): void {
		Monkey\Functions\when( 'home_url' )->justReturn( 'https://example.com' );
		Monkey\Functions\when( 'content_url' )->justReturn( 'https://example.com/wp-content' );
		Monkey\Functions\when( 'includes_url' )->justReturn( 'https://example.com/wp-includes/' );

		$abspath = rtrim( str_replace( '\\', '/', ABSPATH ), '/' );
		$context = Context::from_wordpress();

		self::assertSame( 'https://example.com', $context->origin() );
		self::assertSame( $abspath . '/wp-content', $context->wp_content_dir() );
		self::assertSame( 'https://example.com/wp-includes', $context->wp_includes_url() );
		self::assertSame(
			$abspath . '/wp-content/cache/we-cache/assets',
			$context->assets_dir()
		);
		self::assertSame(
			'https://example.com/wp-content/cache/we-cache/assets',
			$context->assets_url()
		);
	}
}
