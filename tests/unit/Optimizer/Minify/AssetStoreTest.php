<?php
/**
 * The content-addressed store for generated CSS/JS (G7.1).
 *
 * A minified file is written once per (origin URL, origin content) pair and
 * never rewritten: the name is the hash, so a changed file — or a new `?ver=` —
 * produces a new name and the browser cannot serve a stale copy. That is the
 * cache busting the plan asks for, without a query string and without touching
 * the file on every request.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Optimizer\Minify;

use WeCache\Optimizer\Context;
use WeCache\Optimizer\Minify\AssetStore;
use WeCache\Optimizer\Minify\MatthiasmullieMinifier;
use WeCache\Tests\Unit\Optimizer\OptimizerTestCase;

final class AssetStoreTest extends OptimizerTestCase {

	private function css_store(): AssetStore {
		return new AssetStore( $this->context(), AssetStore::KIND_CSS, new MatthiasmullieMinifier() );
	}

	private function js_store(): AssetStore {
		return new AssetStore( $this->context(), AssetStore::KIND_JS, new MatthiasmullieMinifier() );
	}

	/**
	 * @return list<string>
	 */
	private function generated( string $kind ): array {
		$files = glob( $this->site_root() . '/wp-content/cache/we-cache/assets/' . $kind . '/*' );

		return is_array( $files ) ? $files : array();
	}

	public function test_it_stores_the_minified_copy_under_a_hashed_name(): void {
		$this->write_file( 'wp-content/themes/x/css/style.css', "/* x */\n.a { color: #FFFFFF; background: url(../img/bg.png) }" );

		$url = $this->css_store()->store( 'https://example.test/wp-content/themes/x/css/style.css?ver=3', 2097152 );

		self::assertIsString( $url );
		self::assertSame( 1, preg_match( '#^https://example\.test/wp-content/cache/we-cache/assets/css/[0-9a-f]{16}\.css$#', (string) $url ) );

		$files = $this->generated( 'css' );
		self::assertCount( 1, $files );

		$contents = (string) file_get_contents( $files[0] );
		self::assertStringNotContainsString( '/* x */', $contents );
		self::assertStringContainsString( 'color:#FFF', $contents );
		self::assertStringContainsString( 'url(https://example.test/wp-content/themes/x/img/bg.png)', $contents );
	}

	public function test_the_same_source_is_stored_once(): void {
		$this->write_file( 'wp-content/themes/x/css/style.css', '.a{color:red}' );

		$first  = $this->css_store()->store( 'https://example.test/wp-content/themes/x/css/style.css', 2097152 );
		$second = $this->css_store()->store( 'https://example.test/wp-content/themes/x/css/style.css', 2097152 );

		self::assertSame( $first, $second );
		self::assertCount( 1, $this->generated( 'css' ) );
	}

	public function test_a_changed_file_gets_a_new_name(): void {
		$this->write_file( 'wp-content/themes/x/css/style.css', '.a{color:red}' );
		$before = $this->css_store()->store( 'https://example.test/wp-content/themes/x/css/style.css', 2097152 );

		$this->write_file( 'wp-content/themes/x/css/style.css', '.a{color:blue}' );
		$after = $this->css_store()->store( 'https://example.test/wp-content/themes/x/css/style.css', 2097152 );

		self::assertNotSame( $before, $after );
		self::assertCount( 2, $this->generated( 'css' ) );
	}

	public function test_a_new_version_gets_a_new_name(): void {
		$this->write_file( 'wp-content/themes/x/css/style.css', '.a{color:red}' );

		$before = $this->css_store()->store( 'https://example.test/wp-content/themes/x/css/style.css?ver=1', 2097152 );
		$after  = $this->css_store()->store( 'https://example.test/wp-content/themes/x/css/style.css?ver=2', 2097152 );

		self::assertNotSame( $before, $after );
	}

	public function test_it_stores_javascript_too(): void {
		$this->write_file( 'wp-content/themes/x/js/app.js', "/* c */\nfunction go() { return 1; }" );

		$url = $this->js_store()->store( 'https://example.test/wp-content/themes/x/js/app.js', 2097152 );

		self::assertIsString( $url );
		self::assertStringContainsString( '/assets/js/', (string) $url );

		$files = $this->generated( 'js' );
		self::assertCount( 1, $files );
		self::assertStringContainsString( 'function go(){return 1}', (string) file_get_contents( $files[0] ) );
	}

	public function test_it_refuses_a_file_it_cannot_read(): void {
		self::assertNull( $this->css_store()->store( 'https://example.test/wp-content/themes/x/css/missing.css', 2097152 ) );
	}

	public function test_it_refuses_a_file_above_the_size_limit(): void {
		$this->write_file( 'wp-content/themes/x/css/big.css', str_repeat( '.a{color:red}', 500 ) );

		self::assertNull( $this->css_store()->store( 'https://example.test/wp-content/themes/x/css/big.css', 1024 ) );
		self::assertSame( array(), $this->generated( 'css' ) );
	}

	public function test_it_refuses_a_url_outside_the_site(): void {
		self::assertNull( $this->css_store()->store( 'https://cdn.example.org/style.css', 2097152 ) );
	}

	public function test_it_returns_null_when_the_assets_directory_cannot_be_created(): void {
		$this->write_file( 'wp-content/cache/blocked', '' );

		$context = new Context(
			'https://example.test',
			$this->site_root() . '/wp-content',
			'https://example.test/wp-content',
			$this->site_root() . '/wp-includes',
			'https://example.test/wp-includes',
			$this->site_root() . '/wp-content/cache/blocked/css',
			'https://example.test/wp-content/cache/blocked/css'
		);

		$this->write_file( 'wp-content/themes/x/css/style.css', '.a{color:red}' );

		$store = new AssetStore( $context, AssetStore::KIND_CSS, new MatthiasmullieMinifier() );

		self::assertNull( $store->store( 'https://example.test/wp-content/themes/x/css/style.css', 2097152 ) );
	}

	public function test_a_minified_file_is_never_minified_again(): void {
		$this->write_file( 'wp-content/themes/x/css/style.css', '.a{color:red}' );
		$url = $this->css_store()->store( 'https://example.test/wp-content/themes/x/css/style.css', 2097152 );

		self::assertNull( $this->css_store()->store( (string) $url, 2097152 ) );
	}
}
