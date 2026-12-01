<?php
/**
 * The counters are always on, and they are aggregated (G2.9, contract b).
 *
 * The panel's hit rate used to be parsed out of the decision log, which only
 * exists while the 24-hour debug switch is on, so a production site showed a hit
 * rate of zero. The drop-in now keeps one aggregated file,
 * `private/stats.php`: the PHP guard line followed by a single JSON object. It
 * holds counters, never a URL, an IP or a cookie, it is written at most once per
 * request under `flock()`, and it starts over when the generation changes
 * because the numbers of two generations cannot be added.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\DropIn;

final class CountersTest extends DropInTestCase {

	/**
	 * One miss that ends in a stored page is one visit in the denominator.
	 */
	public function test_a_miss_and_its_store_are_one_visit(): void {
		$this->harness->run( '/' );

		$stats = $this->harness->stats();

		self::assertStringStartsWith( DropInState::PRIVATE_GUARD, $stats['raw'], 'the counters file is PHP-guarded' );

		$data = $stats['data'];

		self::assertSame( DropInState::GENERATION, $data['generation'] );
		self::assertSame( 0, $data['hit'] );
		self::assertSame( 1, $data['miss'], 'one visit, not two: storing is not another request' );
		self::assertSame( 1, $data['stored'] );
		self::assertSame( array(), $data['bypass'] );
		self::assertIsInt( $data['since'] );
		self::assertLessThanOrEqual( time(), $data['since'] );
	}

	/**
	 * A hit counts once, even though the request ends in `exit`.
	 */
	public function test_a_hit_is_counted_once(): void {
		$this->harness->run( '/' );
		$this->harness->run( '/' );

		$data = $this->harness->stats()['data'];

		self::assertSame( 1, $data['hit'] );
		self::assertSame( 1, $data['miss'] );
		self::assertSame( 1, $data['stored'] );
	}

	/**
	 * Requests the engine refuses are counted by reason, so the panel can explain
	 * a low hit rate instead of hiding it.
	 */
	public function test_bypasses_are_counted_by_reason(): void {
		$this->harness->run( '/?s=hola' );
		$this->harness->run( '/wp-admin/' );
		$this->harness->run( '/?s=otra' );

		$data = $this->harness->stats()['data'];

		self::assertSame(
			array(
				'query-string'  => 2,
				'excluded-path' => 1,
			),
			$data['bypass']
		);
		self::assertSame( 0, $data['miss'] );
		self::assertSame( 0, $data['hit'] );
	}

	/**
	 * Counters survive with the decision log off: that is the whole point.
	 */
	public function test_counters_keep_working_with_the_log_off(): void {
		$this->harness->set_debug( false );

		$this->harness->run( '/' );

		self::assertSame( array(), $this->harness->log_lines(), 'the decision log is off' );
		self::assertSame( 1, $this->harness->stats()['data']['miss'] );
	}

	/**
	 * Two generations are two measurements: a purge restarts the counters.
	 */
	public function test_a_generation_change_restarts_the_counters(): void {
		$this->harness->write_stats(
			array(
				'since'      => time() - 86400,
				'generation' => DropInState::GENERATION,
				'hit'        => 500,
				'miss'       => 100,
				'stored'     => 40,
				'bypass'     => array( 'excluded-path' => 7 ),
			)
		);

		$this->harness->set_config( array( 'generation' => DropInState::GENERATION + 1 ) );

		$before = time();
		$this->harness->run( '/' );

		$data = $this->harness->stats()['data'];

		self::assertSame( DropInState::GENERATION + 1, $data['generation'] );
		self::assertSame( 0, $data['hit'] );
		self::assertSame( 1, $data['miss'] );
		self::assertSame( 1, $data['stored'] );
		self::assertSame( array(), $data['bypass'] );
		self::assertGreaterThanOrEqual( $before, $data['since'] );
	}

	/**
	 * Within one generation the counters accumulate.
	 */
	public function test_counters_accumulate_within_a_generation(): void {
		$this->harness->write_stats(
			array(
				'since'      => 1000,
				'generation' => DropInState::GENERATION,
				'hit'        => 5,
				'miss'       => 3,
				'stored'     => 2,
				'bypass'     => array( 'excluded-path' => 4 ),
			)
		);

		$this->harness->run( '/' );
		$this->harness->run( '/wp-admin/' );

		$data = $this->harness->stats()['data'];

		self::assertSame( 5, $data['hit'] );
		self::assertSame( 4, $data['miss'] );
		self::assertSame( 3, $data['stored'] );
		self::assertSame( array( 'excluded-path' => 5 ), $data['bypass'] );
		self::assertSame( 1000, $data['since'], 'the window is not restarted by ordinary requests' );
	}

	/**
	 * The file holds counters only: no URL, no host, no cookie value.
	 */
	public function test_the_counters_file_never_contains_visitor_data(): void {
		$this->harness->run( '/?utm_source=secret-campaign&email=someone@example.com' );
		$this->harness->run( '/', array(), DropInState::HOME_HTML, 200, array(), array(), array(), array( 'wt_consent' => 'secret-cookie-value' ) );

		$raw = $this->harness->stats()['raw'];

		self::assertStringNotContainsString( 'secret-campaign', $raw );
		self::assertStringNotContainsString( 'someone@example.com', $raw );
		self::assertStringNotContainsString( 'secret-cookie-value', $raw );
		self::assertStringNotContainsString( 'example.com', $raw );
		self::assertStringNotContainsString( 'http', $raw );
	}

	/**
	 * An engine that is off writes nothing at all: no counters, no directory.
	 */
	public function test_a_disabled_engine_writes_no_counters(): void {
		$this->harness->disable_engine();

		$this->harness->run( '/' );

		self::assertFalse( is_file( $this->harness->root() . '/' . DropInState::STATS_FILE ) );
	}

	/**
	 * A damaged counters file is replaced, never allowed to break the response.
	 */
	public function test_a_damaged_counters_file_is_replaced(): void {
		$stats = $this->harness->root() . '/' . DropInState::STATS_FILE;

		$this->harness->mkdir( dirname( $stats ) );
		file_put_contents( $stats, DropInState::PRIVATE_GUARD . 'not json' );

		$run = $this->harness->run( '/' );

		self::assertSame( 0, $run->exit_code, $run->stderr );
		self::assertSame( 1, $this->harness->stats()['data']['miss'] );
	}
}
