<?php
/**
 * Garbage collection, the disk ceiling and atomic generations (G1.2, A7, S-SEC3).
 *
 * Every variante of a path used to leave a file behind for ever: the TTL only
 * decided what to serve, nothing deleted an expired page, nothing removed the
 * directory of an old generation and nothing capped the total size. On a site
 * with a few thousand URLs and a 2 MB ceiling per page that is an unbounded disk
 * leak, and it is also how a variant flood turns into a full disk.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Cache;

use PHPUnit\Framework\TestCase;

final class GarbageCollectorTest extends TestCase {

	private PluginHarness $harness;

	protected function setUp(): void {
		parent::setUp();

		$this->harness = new PluginHarness();
	}

	protected function tearDown(): void {
		$tmp = $this->harness->temp_dir();

		$this->harness->cleanup();

		self::assertDirectoryDoesNotExist( $tmp );

		parent::tearDown();
	}

	/**
	 * N purges leave at most one generation once the collector has run.
	 */
	public function test_purges_leave_one_generation_after_the_collector_runs(): void {
		$result = $this->harness->run(
			<<<'PHP'
\WeCache\Upgrade::maybe_run();
\WeCache\Engine::enable();

$root = \WeCache\Engine::root();
$gen  = \WeCache\Engine::generation();
$dir  = $root . '/pages/example.com/' . $gen;

if (!is_dir($dir)) {
	mkdir($dir, 0777, true);
}

file_put_contents($dir . '/a.php', "<?php exit; ?>\nA");
file_put_contents($dir . '/a.php.meta.php', "<?php return array('path' => '/a/');\n");

$before = \WeCache\Engine::stats();

\WeCache\Engine::bump_generation();
\WeCache\Engine::bump_generation();

$gc = \WeCache\Gc::run();

return array(
	'before'     => $before,
	'generation' => \WeCache\Engine::generation(),
	'gc'         => $gc,
	'stats'      => \WeCache\Engine::stats(),
	'old_dir'    => is_dir($dir),
);
PHP
		);

		$data = $result['data'];

		self::assertIsArray( $data );
		self::assertSame( 1, $data['before']['pages'] );
		self::assertSame( 3, $data['generation'], 'two purges are two increments' );
		self::assertGreaterThanOrEqual( 1, $data['gc']['generations'] );
		self::assertGreaterThan( 0, $data['gc']['removed'] );
		self::assertSame( 0, $data['stats']['pages'] );
		self::assertFalse( $data['old_dir'], 'the old generation directory is gone' );
	}

	/**
	 * The ceiling is a hard limit, and the oldest entries are the ones that go.
	 */
	public function test_the_disk_ceiling_evicts_the_oldest_pages(): void {
		$result = $this->harness->run(
			<<<'PHP'
\WeCache\Upgrade::maybe_run();
\WeCache\Engine::enable();
\WeCache\RuntimeConfig::merge(array('max_bytes' => 2048));

$root = \WeCache\Engine::root();
$dir  = $root . '/pages/example.com/' . \WeCache\Engine::generation();

if (!is_dir($dir)) {
	mkdir($dir, 0777, true);
}

for ($i = 0; $i < 4; $i++) {
	$file = $dir . '/p' . $i . '.php';
	file_put_contents($file, str_repeat('x', 1024));
	touch($file, time() - (1000 - $i));
}

$gc = \WeCache\Gc::run();

return array(
	'gc'    => $gc,
	'stats' => \WeCache\Engine::stats(),
	'left'  => array_values(array_map('basename', (array) glob($dir . '/p*.php'))),
);
PHP
		);

		$data = $result['data'];

		self::assertIsArray( $data );
		self::assertGreaterThan( 0, $data['gc']['evicted'] );
		self::assertLessThanOrEqual( 2048, $data['stats']['bytes'], 'the ceiling is respected' );
		self::assertLessThan( 4, count( $data['left'] ) );
		self::assertNotContains( 'p0.php', $data['left'], 'the oldest page went first' );
	}

	/**
	 * Expired pages and orphan temporary files are cleaned hourly, not served.
	 */
	public function test_expired_pages_and_orphan_temporary_files_are_removed(): void {
		$result = $this->harness->run(
			<<<'PHP'
\WeCache\Upgrade::maybe_run();
\WeCache\Engine::enable();
\WeCache\RuntimeConfig::merge(array('ttl' => 3600));

$root = \WeCache\Engine::root();
$dir  = $root . '/pages/example.com/' . \WeCache\Engine::generation();

if (!is_dir($dir)) {
	mkdir($dir, 0777, true);
}

$expired = $dir . '/old.php';
file_put_contents($expired, str_repeat('x', 32));
file_put_contents($expired . '.meta.php', "<?php return array('path' => '/old/');\n");
touch($expired, time() - 7200);

$temporary = $dir . '/partial.php.123.tmp';
file_put_contents($temporary, 'x');
touch($temporary, time() - 7200);

$fresh = $dir . '/new.php';
file_put_contents($fresh, str_repeat('y', 32));

$gc = \WeCache\Gc::run();

return array(
	'gc'      => $gc,
	'expired' => is_file($expired),
	'meta'    => is_file($expired . '.meta.php'),
	'tmp'     => is_file($temporary),
	'fresh'   => is_file($fresh),
);
PHP
		);

		$data = $result['data'];

		self::assertIsArray( $data );
		self::assertFalse( $data['expired'], 'an expired page is deleted, not only skipped' );
		self::assertFalse( $data['meta'], 'the sidecar goes with the page' );
		self::assertFalse( $data['tmp'] );
		self::assertTrue( $data['fresh'] );
		self::assertGreaterThanOrEqual( 1, $data['gc']['expired'] );
		self::assertGreaterThanOrEqual( 1, $data['gc']['temporary'] );
	}

	/**
	 * Two purges that really run at the same time both count: the increment is
	 * serialized with a lock instead of read-sum-write.
	 */
	public function test_two_concurrent_purges_increment_the_generation_twice(): void {
		$this->harness->run(
			<<<'PHP'
\WeCache\Upgrade::maybe_run();
\WeCache\Engine::enable();

return array('generation' => \WeCache\Engine::generation());
PHP
		);

		$go = $this->harness->path( 'go' );

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Building the child script's literal, not printing anything.
		$snippet = 'while (!is_file(' . var_export( $go, true ) . ')) { usleep(2000); }' . "\n"
			. 'return array("bumped" => \WeCache\Engine::bump_generation());';

		$first  = $this->harness->start( $snippet );
		$second = $this->harness->start( $snippet );

		// Give both subprocesses time to reach the barrier before releasing them.
		usleep( 300000 );
		file_put_contents( $go, '1' );

		$one = $this->harness->finish( $first );
		$two = $this->harness->finish( $second );

		self::assertTrue( $one['data']['bumped'] );
		self::assertTrue( $two['data']['bumped'] );

		$final = $this->harness->run( 'return array("generation" => \WeCache\Engine::generation());' );

		self::assertSame( 3, $final['data']['generation'], 'two concurrent purges are two increments' );
	}

	/**
	 * Disk statistics only count the generation that is being served.
	 */
	public function test_stats_count_only_the_current_generation(): void {
		$result = $this->harness->run(
			<<<'PHP'
\WeCache\Upgrade::maybe_run();
\WeCache\Engine::enable();

$root = \WeCache\Engine::root();
$old  = \WeCache\Engine::generation();
$dir  = $root . '/pages/example.com/' . $old;

if (!is_dir($dir)) {
	mkdir($dir, 0777, true);
}

file_put_contents($dir . '/old.php', str_repeat('x', 64));

\WeCache\Engine::bump_generation();

$current = $root . '/pages/example.com/' . \WeCache\Engine::generation();

if (!is_dir($current)) {
	mkdir($current, 0777, true);
}

file_put_contents($current . '/new.php', str_repeat('y', 16));

return array(
	'stats' => \WeCache\Engine::stats(),
	'old'   => $old,
	'gen'   => \WeCache\Engine::generation(),
);
PHP
		);

		$data = $result['data'];

		self::assertIsArray( $data );
		self::assertSame( 1, $data['stats']['pages'] );
		self::assertSame( 16, $data['stats']['bytes'] );
		self::assertSame( $data['gen'], $data['stats']['generation'] );
	}
}
