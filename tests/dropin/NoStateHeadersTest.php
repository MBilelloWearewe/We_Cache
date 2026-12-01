<?php
/**
 * A cached response must not announce that it came from cache (G1.7, S-SEC6).
 *
 * 0.3.0 sent `X-We-Cache: hit` and `Age` to every visitor, which tells anyone
 * probing the site whether they are looking at a cached page and how old it is.
 * The headers stay available while the operator is debugging, and disappear
 * from production responses.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\DropIn;

final class NoStateHeadersTest extends HttpDropInTestCase {

	private const CACHE_SIGNALS = array( 'x-we-cache', 'age', 'x-cache-enabled', 'x-cache', 'x-proxy-cache' );

	/**
	 * A miss and a hit of the same URL, with the body changing in between so the
	 * hit is proven to come from cache rather than from the "site".
	 */
	public function test_a_hit_announces_nothing_in_normal_mode(): void {
		$this->harness->set_config( array( 'debug_until' => 0 ) );

		$miss = $this->harness->run( '/', html: '<html>first render</html>' );

		self::assertSame( 200, $miss->status, $miss->stderr );
		self::assertSame( '<html>first render</html>', $miss->stdout );

		$hit = $this->harness->run( '/', html: '<html>second render</html>' );

		self::assertSame( 200, $hit->status, $hit->stderr );
		self::assertSame( '<html>first render</html>', $hit->stdout, 'the body proves this was a hit' );

		foreach ( self::CACHE_SIGNALS as $header ) {
			self::assertFalse( $miss->has_header( $header ), 'the miss announced ' . $header );
			self::assertFalse( $hit->has_header( $header ), 'the hit announced ' . $header );
		}
	}

	/**
	 * Two anonymous hits are indistinguishable from each other.
	 */
	public function test_two_anonymous_hits_carry_the_same_signals(): void {
		$this->harness->set_config( array( 'debug_until' => 0 ) );
		$this->harness->run( '/' );

		$first  = $this->harness->run( '/' );
		$second = $this->harness->run( '/' );

		$signals = static function ( DropInRun $run ): array {
			return array_values( array_diff( $run->header_names(), array( 'date', 'connection', 'host', 'x-powered-by' ) ) );
		};

		self::assertSame( $signals( $first ), $signals( $second ) );
	}

	/**
	 * Debug mode is the operator's window into the engine, and opt-in.
	 */
	public function test_debug_mode_announces_the_cache_state(): void {
		$this->harness->set_debug( true );

		$miss = $this->harness->run( '/' );

		self::assertSame( 'miss', $miss->header( 'x-we-cache' ) );
		self::assertFalse( $miss->has_header( 'age' ) );

		$hit = $this->harness->run( '/' );

		self::assertSame( 'hit', $hit->header( 'x-we-cache' ) );
		self::assertNotSame( '', $hit->header( 'age' ) );
	}

	/**
	 * The operator switch expires by itself, so a debug window left open does not
	 * keep announcing state forever.
	 */
	public function test_an_expired_debug_window_stops_announcing(): void {
		$this->harness->set_config( array( 'debug_until' => time() - 60 ) );

		$this->harness->run( '/' );
		$hit = $this->harness->run( '/' );

		self::assertFalse( $hit->has_header( 'x-we-cache' ) );
		self::assertFalse( $hit->has_header( 'age' ) );
	}
}
