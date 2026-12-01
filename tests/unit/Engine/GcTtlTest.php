<?php
/**
 * The collector follows the same lifetime the engine serves (G3.1, G1.2).
 *
 * The engine's TTL decides what is served; the collector's decides what is
 * deleted. If they disagree, a page is either served after the collector deleted
 * its sidecar or kept on disk for a lifetime nobody chose. `ttl = 0` means "never
 * expire", so the collector must not delete an expired page in that mode — but it
 * keeps doing its other jobs: old generations, orphan temporary files and the
 * disk ceiling.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Engine;

use PHPUnit\Framework\TestCase;
use WeCache\Tests\Unit\Cache\PluginHarness;

final class GcTtlTest extends TestCase {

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
	 * Run the collector over two pages of different ages and report what is left.
	 *
	 * @param array<string, mixed> $config Configuration overrides.
	 * @return array{expired: int, left: list<string>, removed: int}
	 */
	private function collect( array $config ): array {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Generating a PHP snippet for the harness, not debug output.
		$overrides = var_export( $config, true );

		$result = $this->harness->run(
			<<<PHP
\\WeCache\\Engine::enable();
\\WeCache\\RuntimeConfig::merge($overrides);

\$dir = \\WeCache\\Engine::root() . '/pages/example.com/' . \\WeCache\\Engine::generation();

if (!is_dir(\$dir)) {
	mkdir(\$dir, 0777, true);
}

foreach (array('young' => 600, 'old' => 2 * 3600, 'ancient' => 40 * 86400) as \$name => \$age) {
	\$file = \$dir . '/' . \$name . '.php';
	file_put_contents(\$file, "<?php exit; ?>\\nbody");
	touch(\$file, time() - \$age);
}

\$gc = \\WeCache\\Gc::run();

return array(
	'expired' => \$gc['expired'],
	'removed' => \$gc['removed'],
	'left'    => array_values(array_map('basename', (array) glob(\$dir . '/*.php'))),
);
PHP
		);

		$data = $result['data'];

		self::assertIsArray( $data );

		$left = $data['left'];

		sort( $left );

		return array(
			'expired' => (int) $data['expired'],
			'removed' => (int) $data['removed'],
			'left'    => $left,
		);
	}

	/**
	 * The default lifetime deletes what the engine would no longer serve.
	 */
	public function test_the_collector_uses_the_configured_lifetime(): void {
		$result = $this->collect( array() );

		self::assertSame(
			array( 'old.php', 'young.php' ),
			$result['left'],
			'two hours is inside the ten-hour default; forty days is not'
		);
		self::assertSame( 1, $result['expired'] );
	}

	/**
	 * `ttl = 0` keeps every page: the site invalidates by purging.
	 */
	public function test_a_zero_lifetime_keeps_expired_pages(): void {
		$result = $this->collect( array( 'ttl' => 0 ) );

		self::assertSame( array( 'ancient.php', 'old.php', 'young.php' ), $result['left'] );
		self::assertSame( 0, $result['expired'] );
	}

	/**
	 * A lifetime below the floor is raised, exactly as the engine does.
	 */
	public function test_a_lifetime_below_the_floor_is_raised(): void {
		$result = $this->collect( array( 'ttl' => 60 ) );

		self::assertSame( array( 'young.php' ), $result['left'], 'a two-hour-old page is older than the one-hour floor' );
		self::assertSame( 2, $result['expired'] );
	}

	/**
	 * The ceiling keeps working with no expiry at all.
	 */
	public function test_the_disk_ceiling_still_applies_with_no_expiry(): void {
		$data = $this->harness->run(
			<<<'PHP'
\WeCache\Engine::enable();
\WeCache\RuntimeConfig::merge(array('ttl' => 0, 'max_bytes' => 2048));

$dir = \WeCache\Engine::root() . '/pages/example.com/' . \WeCache\Engine::generation();

if (!is_dir($dir)) {
	mkdir($dir, 0777, true);
}

for ($i = 0; $i < 4; $i++) {
	$file = $dir . '/p' . $i . '.php';
	file_put_contents($file, str_repeat('x', 1024));
	touch($file, time() - (400 * 86400) + $i);
}

$gc = \WeCache\Gc::run();

return array(
	'evicted' => $gc['evicted'],
	'expired' => $gc['expired'],
	'left'    => count((array) glob($dir . '/p*.php')),
);
PHP
		);

		$data = $data['data'];

		self::assertIsArray( $data );
		self::assertSame( 0, $data['expired'], 'nothing expires when the lifetime is zero' );
		self::assertGreaterThan( 0, $data['evicted'] );
		self::assertLessThan( 4, $data['left'] );
	}

	/**
	 * G5.2: the static copies are outside the generation scheme, so the page sweep
	 * never reaches them. They follow the same lifetime, and the tree guards are
	 * never removed (they are what makes the tree safe).
	 */
	public function test_static_copies_expire_with_the_page_lifetime_and_keep_their_guards(): void {
		$result = $this->harness->run(
			<<<'PHP'
$root = \WeCache\Engine::root();
$dir  = $root . '/static/example.com/blog/';

if (!is_dir($dir)) { mkdir($dir, 0777, true); }

file_put_contents($root . '/static/.htaccess', "guard\n");
file_put_contents($root . '/static/index.php', "<?php\n");
file_put_contents($dir . 'index.html', '<html>old</html>');
touch($dir . 'index.html', time() - (40 * 86400));

if (!is_dir($root . '/static/example.com/fresh')) { mkdir($root . '/static/example.com/fresh', 0777, true); }
file_put_contents($root . '/static/example.com/fresh/index.html', '<html>fresh</html>');
file_put_contents($root . '/static/index.html', '<html>home</html>');
touch($root . '/static/index.html', time() - (40 * 86400));

$gc = \WeCache\Gc::run();

return array(
	'old'    => file_exists($dir . 'index.html'),
	'fresh'  => file_exists($root . '/static/example.com/fresh/index.html'),
	'home'   => file_exists($root . '/static/index.html'),
	'guard'  => file_exists($root . '/static/.htaccess') && file_exists($root . '/static/index.php'),
	'expired' => $gc['expired'],
);
PHP
		);

		$data = $result['data'];

		self::assertFalse( $data['old'], 'an expired copy is removed' );
		self::assertFalse( $data['home'], 'the home copy expires too' );
		self::assertTrue( $data['fresh'], 'a fresh copy stays' );
		self::assertTrue( $data['guard'], 'the tree guards are never collected' );
		self::assertSame( 2, $data['expired'] );
	}
}
