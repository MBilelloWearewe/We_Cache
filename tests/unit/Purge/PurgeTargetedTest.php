<?php
/**
 * Targeted purge by derived key (G3.4, M5/M6/M7).
 *
 * 0.3.0 found the files to delete by walking every stored page and reading its
 * sidecar. That is O(all pages) for one edit, and it is unnecessary: the engine
 * stores a page at `pages/<host>/<generation>/<key>.php`, where the key is
 * derived from the path, so a purge can compute the exact names.
 *
 * What has to hold: only the purged path disappears, both schemes and both
 * variants are covered, a path is not purged twice in one request, and the key
 * this class derives is the key the engine uses.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Purge;

use PHPUnit\Framework\TestCase;
use WeCache\Tests\Unit\Lifecycle\LifecycleHarness;

final class PurgeTargetedTest extends TestCase {

	private LifecycleHarness $harness;

	protected function tearDown(): void {
		if ( isset( $this->harness ) ) {
			$tmp = $this->harness->temp_dir();

			$this->harness->cleanup();

			self::assertDirectoryDoesNotExist( $tmp );
		}

		parent::tearDown();
	}

	private function site(): LifecycleHarness {
		$this->harness = new LifecycleHarness();

		$harness = $this->harness;

		$harness->write(
			$harness->cache_root() . '/config.php',
			"<?php\nreturn array('schema' => 2, 'active' => true, 'generation' => 3, 'hosts' => array('example.com'));\n"
		);

		return $harness;
	}

	/**
	 * Write a stored page (and its sidecar) for a path, as the engine would.
	 */
	private function store( LifecycleHarness $harness, string $path, string $scheme = 'https', string $variant = 'desktop' ): string {
		$key = sha1( $scheme . '|example.com|' . $path . '|' . $variant );

		$file = $harness->cache_root() . '/pages/example.com/3/' . $key . '.php';

		$harness->write( $file, "<?php exit; ?>\n<html>" . $path . '</html>' );
		$harness->write( $file . '.meta.php', "<?php return array('path' => '" . $path . "');\n" );

		return $file;
	}

	public function test_the_derived_key_is_the_engine_key(): void {
		$harness = $this->site();

		$result = $harness->run(
			<<<'PHP'
return array(
	'mirror' => \WeCache\Purge::key('https', 'example.com', '/terminos-de-uso/', 'desktop'),
	'engine' => \WeCache\Paths::key('https', 'example.com', '/terminos-de-uso/'),
);
PHP
		);

		self::assertSame( $result['data']['engine'], $result['data']['mirror'], 'the purge key must be the engine key' );
	}

	public function test_only_the_purged_path_disappears(): void {
		$harness = $this->site();

		$purged = $this->store( $harness, '/terminos-de-uso/' );
		$kept   = $this->store( $harness, '/productos/' );
		$mobile = $this->store( $harness, '/terminos-de-uso/', 'https', 'mobile' );

		$result = $harness->run( "return \\WeCache\\Purge::purge_paths(array('/terminos-de-uso/'));" );

		self::assertSame( 4, $result['data'], 'the page and its sidecar, in both variants' );
		self::assertFileDoesNotExist( $purged );
		self::assertFileDoesNotExist( $purged . '.meta.php' );
		self::assertFileDoesNotExist( $mobile );
		self::assertFileExists( $kept, 'a sibling path is not touched' );
	}

	public function test_a_path_is_purged_once_per_request(): void {
		$harness = $this->site();

		$this->store( $harness, '/terminos-de-uso/' );

		$result = $harness->run(
			<<<'PHP'
$first  = \WeCache\Purge::purge_paths(array('/terminos-de-uso/'));
$second = \WeCache\Purge::purge_paths(array('/terminos-de-uso/'));

return array(
	'first'  => $first,
	'second' => $second,
	'http'   => count((array) ($GLOBALS['we_cache_calls']['http'] ?? array())),
);
PHP
		);

		self::assertSame( 2, $result['data']['first'] );
		self::assertSame( 0, $result['data']['second'], 'the second call does no work' );
	}

	public function test_a_full_purge_bumps_the_generation_and_empties_the_tree(): void {
		$harness = $this->site();

		$this->store( $harness, '/terminos-de-uso/' );
		$this->store( $harness, '/productos/' );

		$result = $harness->run(
			<<<'PHP'
$before = \WeCache\Engine::generation();
\WeCache\Purge::purge_all();
$after = \WeCache\Engine::generation();

return array(
	'before' => $before,
	'after'  => $after,
	'left'   => glob(\WeCache\Engine::root() . '/pages/*/*/*'),
);
PHP
		);

		self::assertGreaterThan( (int) $result['data']['before'], (int) $result['data']['after'], 'the generation is the invalidation' );
		self::assertSame( array(), $result['data']['left'] );
	}

	public function test_two_consecutive_full_purges_never_lose_an_increment(): void {
		$harness = $this->site();

		$result = $harness->run(
			<<<'PHP'
$start = \WeCache\Engine::generation();
\WeCache\Purge::purge_all();
\WeCache\Purge::purge_all();

return array('start' => $start, 'end' => \WeCache\Engine::generation());
PHP
		);

		self::assertSame( (int) $result['data']['start'] + 2, (int) $result['data']['end'] );
	}

	public function test_a_path_without_a_stored_page_is_a_no_op(): void {
		$harness = $this->site();

		$result = $harness->run( "return \\WeCache\\Purge::purge_paths(array('/no-existe/'));" );

		self::assertSame( 0, $result['data'] );
	}

	/**
	 * G5.2: the static copy is served by the web server, outside the generation
	 * scheme, so `purge_all()` (which only walks `pages/`) would leave it behind and
	 * yesterday's HTML would keep answering.
	 */
	public function test_a_full_purge_removes_the_static_copies(): void {
		$harness = $this->site();

		$harness->write(
			$harness->cache_root() . '/static/example.com/index-https.html',
			"<html>static</html>\n"
		);
		$harness->write(
			$harness->cache_root() . '/static/example.com/index-https.html.gz',
			'gz'
		);

		$harness->run( '\WeCache\Purge::purge_all();' );

		self::assertFileDoesNotExist( $harness->cache_root() . '/static/example.com/index-https.html' );
		self::assertFileDoesNotExist( $harness->cache_root() . '/static/example.com/index-https.html.gz' );
	}

	/**
	 * G3.7: with varying cookies the key carries a fingerprint of the visitor's
	 * cookie, which the purge cannot compute. Every stored copy of the path has to
	 * go anyway, or one combination keeps serving a stale page.
	 */
	public function test_a_path_with_varying_cookies_is_purged_in_every_combination(): void {
		$harness = $this->site();

		$harness->write(
			$harness->cache_root() . '/config.php',
			"<?php\nreturn array('schema' => 2, 'active' => true, 'generation' => 3, 'hosts' => array('example.com'), 'vary_cookies' => array('wpml_currency'));\n"
		);

		$dir = $harness->cache_root() . '/pages/example.com/3/';

		foreach ( array( 'eur', 'usd' ) as $currency ) {
			$key = sha1( 'https|example.com|/precios/|desktop|' . sha1( 'wpml_currency=' . $currency ) );

			$harness->write( $dir . $key . '.php', "<?php exit; ?>\n<html>" . $currency . '</html>' );
			$harness->write(
				$dir . $key . '.meta.php',
				"<?php\nreturn array('path' => '/precios/', 'host' => 'example.com', 'scheme' => 'https', 'variant' => 'desktop');\n"
			);
		}

		// A different path in the same directory must survive: the fingerprint is not
		// a licence to delete the whole generation.
		$kept = sha1( 'https|example.com|/otra/|desktop' );
		$harness->write( $dir . $kept . '.php', "<?php exit; ?>\n<html>otra</html>" );
		$harness->write( $dir . $kept . '.meta.php', "<?php\nreturn array('path' => '/otra/', 'scheme' => 'https', 'variant' => 'desktop');\n" );

		$harness->run( "\WeCache\Purge::purge_paths(array('/precios/'));" );

		self::assertFileExists( $dir . $kept . '.php', 'another path is untouched' );
		self::assertSame( 2, count( (array) glob( $dir . '*.php' ) ), 'the two currency copies are gone, the other page is not' );
	}
}
