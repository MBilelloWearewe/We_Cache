<?php
/**
 * The public assets directory is a sibling, never a target (G1.8, G5/G7 contract).
 *
 * The minified CSS/JS the optimizer generates must be served by the web server,
 * so they live in `wp-content/cache/we-cache-assets/`, next to — not inside —
 * the denied `wp-content/cache/we-cache/` tree. The hardening of G1 must not
 * reach that sibling: no guard file, no `.htaccess`, no nginx rule.
 *
 * The static HTML tree is a G5.2 decision taken at integration time; nothing
 * here pre-empts it.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Cache;

use PHPUnit\Framework\TestCase;

final class PublicAssetsSiblingTest extends TestCase {

	private PluginHarness $harness;

	protected function setUp(): void {
		parent::setUp();

		$this->harness = new PluginHarness();

		$this->harness->write( $this->harness->wp_content() . '/cache/we-cache-assets/app.css', "body{color:red}\n" );
		$this->harness->run(
			<<<'PHP'
\WeCache\Upgrade::maybe_run();
\WeCache\Engine::enable();

return array();
PHP
		);
	}

	protected function tearDown(): void {
		$tmp = $this->harness->temp_dir();

		$this->harness->cleanup();

		self::assertDirectoryDoesNotExist( $tmp );

		parent::tearDown();
	}

	public function test_the_hardening_does_not_reach_the_public_assets_sibling(): void {
		$result = $this->harness->run(
			<<<'PHP'
$root = \WeCache\Engine::root();

return array(
	'root'         => $root,
	'snippet'      => \WeCache\Guard::nginx_snippet(),
	'missing'      => \WeCache\Guard::missing($root),
	'assets_guard' => is_file($root . '-assets/index.php') || is_file($root . '-assets/.htaccess'),
	'assets_file'  => is_file(WP_CONTENT_DIR . '/cache/we-cache-assets/app.css'),
	'assets_dirs'  => glob(WP_CONTENT_DIR . '/cache/we-cache-assets/*'),
);
PHP
		);

		$data = $result['data'];

		self::assertIsArray( $data );
		self::assertSame( $this->harness->wp_content() . '/cache/we-cache', $data['root'] );
		self::assertTrue( $data['assets_file'], 'the assets sibling is left in place' );
		self::assertFalse( $data['assets_guard'], 'no guard file may be written into the public assets directory' );

		// The nginx snippet is scoped to the private tree and must not name the sibling.
		self::assertStringContainsString( '/wp-content/cache/we-cache/', (string) $data['snippet'] );
		self::assertStringNotContainsString( 'we-cache-assets', (string) $data['snippet'] );

		foreach ( (array) $data['missing'] as $dir ) {
			self::assertStringNotContainsString( 'we-cache-assets', (string) $dir, 'the guard sweep walks only the private tree' );
		}
	}
}
