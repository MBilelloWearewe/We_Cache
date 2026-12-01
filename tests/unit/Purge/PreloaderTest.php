<?php
/**
 * Cache warmup (G4.3, T4.5, Q8).
 *
 * Divi needs a first request to generate a page's CSS and answers `private` on
 * it, so after every purge the first real visitor pays for the cache. The warmup
 * fills it from the sitemap, one batch at a time, asking for the mobile variant
 * too, and it stops instead of looping when a hosting firewall answers with a
 * challenge.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Purge;

use PHPUnit\Framework\TestCase;
use WeCache\Tests\Unit\Lifecycle\LifecycleHarness;

final class PreloaderTest extends TestCase {

	private LifecycleHarness $harness;

	protected function tearDown(): void {
		if ( isset( $this->harness ) ) {
			$tmp = $this->harness->temp_dir();

			$this->harness->cleanup();

			self::assertDirectoryDoesNotExist( $tmp );
		}

		parent::tearDown();
	}

	/**
	 * @param array<string, mixed> $http URL => response.
	 */
	private function site( array $http = array() ): LifecycleHarness {
		$this->harness = new LifecycleHarness( array( 'http' => $http ) );

		$this->harness->write(
			$this->harness->cache_root() . '/config.php',
			"<?php\nreturn array('schema' => 2, 'active' => true, 'generation' => 1, 'hosts' => array('example.com'));\n"
		);

		return $this->harness;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function sitemap_responses(): array {
		$base = 'https://example.com';

		return array(
			$base . '/sitemap_index.xml' => array(
				'code' => 200,
				'body' => '<?xml version="1.0"?><sitemapindex><sitemap><loc>' . $base . '/page-sitemap.xml</loc></sitemap></sitemapindex>',
			),
			$base . '/page-sitemap.xml'  => array(
				'code' => 200,
				'body' => '<?xml version="1.0"?><urlset>'
					. '<url><loc>' . $base . '/productos/</loc></url>'
					. '<url><loc>' . $base . '/terminos-de-uso/</loc></url>'
					. '<url><loc>https://otro-sitio.test/afuera/</loc></url>'
					. '</urlset>',
			),
		);
	}

	public function test_the_sitemap_fills_the_queue_with_the_site_pages_only(): void {
		$harness = $this->site( $this->sitemap_responses() );

		$result = $harness->run(
			<<<'PHP'
$filled = \WeCache\Preloader::fill_from_sitemap();

return array(
	'filled' => $filled,
	'state'  => \WeCache\Preloader::state(),
);
PHP
		);

		self::assertStringContainsString( 'sitemap_index.xml', (string) $result['data']['filled']['source'] );

		$queue = $result['data']['state']['queue'];

		self::assertContains( 'https://example.com/', $queue );
		self::assertContains( 'https://example.com/productos/', $queue );
		self::assertContains( 'https://example.com/terminos-de-uso/', $queue );
		self::assertNotContains( 'https://otro-sitio.test/afuera/', $queue, 'another host is never requested' );
	}

	public function test_one_batch_asks_for_the_desktop_and_the_mobile_variant(): void {
		$http = array(
			'https://example.com/productos/' => array(
				'code' => 200,
				'body' => '<html>ok</html>',
			),
		);

		$harness = $this->site( $http );

		$result = $harness->run(
			<<<'PHP'
\WeCache\Preloader::enqueue_urls(array('https://example.com/productos/'));
$batch = \WeCache\Preloader::run_batch(1);

return array(
	'batch' => $batch,
	'http'  => $GLOBALS['we_cache_calls']['http'] ?? array(),
);
PHP
		);

		self::assertSame( 1, $result['data']['batch']['requested'] );
		self::assertSame( 1, $result['data']['batch']['ok'] );
		self::assertCount( 2, $result['data']['http'], 'desktop and mobile' );
		self::assertStringContainsString( 'WeCache-Preload', (string) $result['data']['http'][0]['ua'] );
		self::assertStringContainsString( 'iPhone', (string) $result['data']['http'][1]['ua'] );
	}

	public function test_an_antibot_challenge_is_recorded_and_never_retried_in_a_loop(): void {
		$http = array(
			'https://example.com/productos/' => array(
				'code' => 202,
				'body' => '<html>sgcaptcha</html>',
			),
		);

		$harness = $this->site( $http );

		$result = $harness->run(
			<<<'PHP'
\WeCache\Preloader::enqueue_urls(array('https://example.com/productos/'));
$batch = \WeCache\Preloader::run_batch(1);
$then  = \WeCache\Preloader::run_batch(1);

return array(
	'batch' => $batch,
	'then'  => $then,
	'state' => \WeCache\Preloader::state(),
	'http'  => $GLOBALS['we_cache_calls']['http'] ?? array(),
);
PHP
		);

		self::assertTrue( $result['data']['batch']['blocked'] );
		self::assertSame( 0, $result['data']['batch']['ok'] );
		self::assertTrue( $result['data']['state']['blocked'] );

		$requested = array_map( 'strval', array_column( (array) $result['data']['http'], 'url' ) );
		$products  = array_values( array_filter( $requested, static fn( string $url ): bool => str_contains( $url, '/productos/' ) ) );

		self::assertSame(
			array( 'https://example.com/productos/' ),
			$products,
			'one challenge stops the retry: the URL is requested once, not in a loop'
		);
	}

	public function test_a_divi_private_response_is_requested_twice(): void {
		$http = array(
			'https://example.com/productos/' => array(
				'code'    => 200,
				'body'    => '<html>ok</html>',
				'headers' => array( 'cache-control' => 'private, no-store' ),
			),
		);

		$harness = $this->site( $http );

		$result = $harness->run(
			<<<'PHP'
\WeCache\Preloader::enqueue_urls(array('https://example.com/productos/'));
\WeCache\Preloader::run_batch(1);

return array('http' => $GLOBALS['we_cache_calls']['http'] ?? array());
PHP
		);

		self::assertCount( 4, $result['data']['http'], 'two variants, each requested twice while Divi answers private' );
	}

	public function test_the_queue_is_capped_and_deduplicated(): void {
		$harness = $this->site();

		$result = $harness->run(
			<<<'PHP'
$first  = \WeCache\Preloader::enqueue_paths(array('/a/', '/a/', '/b/'));
$second = \WeCache\Preloader::enqueue_paths(array('/a/'));

return array(
	'first'  => $first,
	'second' => $second,
	'queue'  => \WeCache\Preloader::state()['queue'],
);
PHP
		);

		self::assertSame( 2, $result['data']['first'] );
		self::assertSame( 0, $result['data']['second'] );
		self::assertSame(
			array( 'https://example.com/a/', 'https://example.com/b/' ),
			$result['data']['queue']
		);
	}

	public function test_the_warmup_can_be_switched_off(): void {
		$harness = $this->site();

		$result = $harness->run(
			<<<'PHP'
\WeCache\Preloader::set_enabled(false);
$queued = \WeCache\Preloader::enqueue_paths(array('/a/'));

return array('enabled' => \WeCache\Preloader::is_enabled(), 'queued' => $queued);
PHP
		);

		self::assertFalse( $result['data']['enabled'] );
		self::assertSame( 0, $result['data']['queued'] );
	}

	public function test_a_purged_path_is_queued_again(): void {
		$harness = $this->site();

		$result = $harness->run(
			<<<'PHP'
\WeCache\Purge::purge_paths(array('/terminos-de-uso/'));

return array('queue' => \WeCache\Preloader::state()['queue']);
PHP
		);

		self::assertContains( 'https://example.com/terminos-de-uso/', $result['data']['queue'] );
	}
}
