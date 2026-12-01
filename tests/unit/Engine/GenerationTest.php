<?php
/**
 * Purging is one integer, and two of them at once are two integers (G3.4, M7).
 *
 * The generation is what makes a purge instant, so a purge that loses its
 * increment leaves a page being served after the editor pressed "purge". The
 * read-modify-write therefore runs under `flock()`, and the new value is read
 * back from disk before success is reported.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Engine;

use PHPUnit\Framework\TestCase;
use WeCache\Tests\Unit\Cache\PluginHarness;

final class GenerationTest extends TestCase {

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
	 * One purge, one increment, and the value is durable.
	 */
	public function test_a_purge_increments_the_generation_once(): void {
		$result = $this->harness->run(
			<<<'PHP'
\WeCache\Engine::enable();

$before = \WeCache\Engine::generation();
$result = \WeCache\Engine::bump_generation();
$after  = \WeCache\Engine::generation();

return array('before' => $before, 'after' => $after, 'result' => $result === true);
PHP
		);

		$data = $result['data'];

		self::assertSame( 1, $data['before'] );
		self::assertSame( 2, $data['after'] );
		self::assertTrue( $data['result'] );
	}

	/**
	 * Two purges that overlap are two increments: neither reads the same base.
	 */
	public function test_two_concurrent_purges_are_two_increments(): void {
		$this->harness->run( '\WeCache\Engine::enable(); return \WeCache\Engine::generation();' );

		$snippet = '\WeCache\Engine::bump_generation(); return array("generation" => \WeCache\Engine::generation());';

		$first  = $this->harness->start( $snippet );
		$second = $this->harness->start( $snippet );

		$one = $this->harness->finish( $first );
		$two = $this->harness->finish( $second );

		self::assertNotSame( $one['data'], $two['data'], 'the two purges must not return the same generation' );

		$final = $this->harness->run( 'return array("generation" => \WeCache\Engine::generation());' );

		self::assertSame( 3, $final['data']['generation'], '1 + two purges = 3' );
	}

	/**
	 * A configuration that cannot be written is an error, not a silent success.
	 */
	public function test_a_purge_that_cannot_write_returns_an_error(): void {
		$this->harness->mkdir( $this->harness->wp_content() . '/cache' );
		file_put_contents( $this->harness->wp_content() . '/cache/we-cache', 'not a directory' );

		$result = $this->harness->run(
			<<<'PHP'
$result = \WeCache\Engine::bump_generation();

return array(
	'is_error' => is_wp_error($result),
	'code'     => is_wp_error($result) ? $result->get_error_code() : '',
);
PHP
		);

		$data = $result['data'];

		self::assertTrue( $data['is_error'] );
		self::assertSame( 'we_cache_generation_failed', $data['code'] );
	}
}
