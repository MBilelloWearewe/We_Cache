<?php
/**
 * Always-on aggregated counters (G2.9, T3.8, M1, M8, Q7).
 *
 * The contract with the engine worker: the drop-in writes
 * `<cache root>/private/stats.php` = the `<?php exit; ?>` guard line followed by
 * one JSON object `{since, generation, hit, miss, stored, bypass{reason:count}}`,
 * updated under `flock()` at most once per request. The plugin side only reads
 * it, and it has to read it honestly: a damaged file is "not readable", never a
 * guess, and the hit rate is `hit / (hit + miss)` because a `stored` is the
 * second half of a miss.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Stats;

use PHPUnit\Framework\TestCase;
use WeCache\Tests\Unit\Lifecycle\LifecycleHarness;

final class CountersTest extends TestCase {

	private LifecycleHarness $harness;

	protected function tearDown(): void {
		if ( isset( $this->harness ) ) {
			$tmp = $this->harness->temp_dir();

			$this->harness->cleanup();

			self::assertDirectoryDoesNotExist( $tmp );
		}

		parent::tearDown();
	}

	private function seed( string $json ): LifecycleHarness {
		$this->harness = new LifecycleHarness();

		$this->harness->write(
			$this->harness->cache_root() . '/private/stats.php',
			"<?php exit; ?>\n" . $json
		);

		return $this->harness;
	}

	public function test_the_counters_are_read_and_rated_over_visits_only(): void {
		$this->seed( '{"since":1700000000,"generation":7,"hit":30,"miss":10,"stored":10,"bypass":{"query-string":5,"session-cookie":2}}' );

		$result = $this->harness->run(
			<<<'PHP'
$read    = \WeCache\Stats::read();
$summary = \WeCache\Stats::summary();

return array(
	'read'    => $read,
	'summary' => $summary,
);
PHP
		);

		$read = $result['data']['read'];

		self::assertTrue( $read['readable'] );
		self::assertSame( 1700000000, $read['since'] );
		self::assertSame( 7, $read['generation'] );
		self::assertSame( 30, $read['hit'] );
		self::assertSame( 10, $read['miss'] );
		self::assertSame( 10, $read['stored'] );
		self::assertSame(
			array(
				'query-string'   => 5,
				'session-cookie' => 2,
			),
			$read['bypass']
		);

		// 30 / (30 + 10) = 75 %. Counting `stored` in the denominator would say 60 %.
		self::assertSame( 75.0, (float) $result['data']['summary']['rate'] );
		self::assertSame( 57, $read['total'] );
	}

	public function test_the_counters_do_not_need_the_debug_log(): void {
		$this->seed( '{"since":1700000000,"generation":1,"hit":3,"miss":1,"stored":1,"bypass":{}}' );

		$result = $this->harness->run(
			<<<'PHP'
return array(
	'debug' => \WeCache\Log::is_debug_enabled(),
	'hit'   => \WeCache\Stats::read()['hit'],
);
PHP
		);

		self::assertFalse( $result['data']['debug'], 'the decision log is off by default' );
		self::assertSame( 3, $result['data']['hit'] );
	}

	public function test_a_missing_file_is_not_readable_and_not_zero_success(): void {
		$this->harness = new LifecycleHarness();

		$result = $this->harness->run(
			<<<'PHP'
$read = \WeCache\Stats::read();

return array(
	'readable' => $read['readable'],
	'hit'      => $read['hit'],
	'summary'  => \WeCache\Stats::summary()['readable'],
);
PHP
		);

		self::assertFalse( $result['data']['readable'] );
		self::assertFalse( $result['data']['summary'] );
		self::assertSame( 0, $result['data']['hit'] );
	}

	public function test_a_damaged_file_degrades_instead_of_breaking_the_panel(): void {
		$this->seed( "<?php exit; ?>\n{\"hit\": " );

		$result = $this->harness->run( 'return \WeCache\Stats::read();' );

		self::assertFalse( $result['data']['readable'] );
	}

	public function test_a_hostile_bypass_reason_is_dropped(): void {
		$this->seed( '{"since":1,"generation":1,"hit":1,"miss":1,"stored":0,"bypass":{"<script>alert(1)</script>":9,"query-string":2}}' );

		$result = $this->harness->run( 'return \WeCache\Stats::read();' );

		self::assertSame( array( 'query-string' => 2 ), $result['data']['bypass'] );
	}

	public function test_the_reason_labels_are_human_text(): void {
		$this->harness = new LifecycleHarness();

		$result = $this->harness->run(
			<<<'PHP'
return array(
	'known'   => \WeCache\Stats::reason_label('query-string'),
	'unknown' => \WeCache\Stats::reason_label('motivo-nuevo'),
);
PHP
		);

		self::assertStringContainsString( 'parámetros', (string) $result['data']['known'] );
		self::assertSame( 'motivo-nuevo', $result['data']['unknown'] );
	}

	public function test_a_full_purge_resets_the_counters_of_the_old_generation(): void {
		$this->seed( '{"since":1700000000,"generation":1,"hit":3,"miss":1,"stored":1,"bypass":{}}' );

		$result = $this->harness->run(
			<<<'PHP'
\WeCache\Purge::purge_all();

return array(
	'exists'   => is_file(\WeCache\Stats::path()),
	'readable' => \WeCache\Stats::read()['readable'],
);
PHP
		);

		self::assertFalse( $result['data']['exists'], 'the counters belong to the generation that was purged' );
		self::assertFalse( $result['data']['readable'] );
	}
}
