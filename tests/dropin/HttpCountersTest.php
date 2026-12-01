<?php
/**
 * B2 — the counters under a real SAPI (G2.9).
 *
 * `CountersTest` drives the drop-in through a CLI subprocess, where `serve()`
 * prints the page and exits and the shutdown callback still runs. The deployed
 * site is not CLI: it is PHP behind a web SAPI, and there `hit` never reached
 * `private/stats.php` (miss, stored and bypass did), so the panel showed a hit
 * rate of zero on a site that was serving from cache.
 *
 * The cause is the one this transport can see and the CLI cannot: a hit ends in
 * `exit` *inside* `serve()`, after the response has been handed to the SAPI. The
 * counters were flushed by the shutdown callback that WordPress owns, so a
 * request that never reaches WordPress (every hit) never wrote them.
 *
 * These cases therefore run over HTTP, exactly like the live site.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\DropIn;

final class HttpCountersTest extends HttpDropInTestCase {

	/**
	 * The number the panel shows: a served hit is counted, once.
	 */
	public function test_a_hit_served_over_http_is_counted_exactly_once(): void {
		$miss = $this->harness->run( '/' );
		$hit  = $this->harness->run( '/' );

		self::assertSame( 200, $miss->status, 'the first request stores the page' );
		self::assertSame( 200, $hit->status, 'the second request is served from cache' );
		self::assertSame( DropInState::HOME_HTML, $hit->stdout, 'the hit really is the stored page, not a fresh render' );

		$data = $this->harness->stats()['data'];

		self::assertSame( 1, $data['hit'] ?? null, 'a hit that a visitor received must reach private/stats.php' );
		self::assertSame( 1, $data['miss'] ?? null );
		self::assertSame( 1, $data['stored'] ?? null );
	}

	/**
	 * Three hits are three hits: the flush is once per request, not once per
	 * process and not zero.
	 */
	public function test_every_served_hit_adds_exactly_one(): void {
		$this->harness->run( '/' );

		for ( $visit = 0; $visit < 3; $visit++ ) {
			$this->harness->run( '/' );
		}

		$data = $this->harness->stats()['data'];

		self::assertSame( 3, $data['hit'] ?? null );
		self::assertSame( 1, $data['miss'] ?? null );
		self::assertSame( 1, $data['stored'] ?? null );
	}

	/**
	 * The exact table of the security review (B2 probe): two GETs and a HEAD are two
	 * hits and one store, and the file holds counters — not requests.
	 *
	 * `private/stats.php` is a PHP file with the guard line on top, so a host that
	 * ignores `.htaccess` prints nothing; it also has to stay tiny and free of any
	 * request byte, because the query string of a hostile request is the obvious
	 * thing to leak if somebody ever logs it there.
	 */
	public function test_two_gets_and_a_head_count_two_hits_and_store_nothing_extra(): void {
		$this->harness->run( '/' );
		$this->harness->run( '/' );
		$this->harness->run( '/', array( 'REQUEST_METHOD' => 'HEAD' ) );

		// A hostile query string is not cacheable; it must leave no trace either.
		$this->harness->run( '/?probe=%3Cscript%3Ealert(1)%3C%2Fscript%3E' );

		$data = $this->harness->stats()['data'];

		self::assertSame( 2, $data['hit'] ?? null, 'two served copies: the GET and the HEAD' );
		self::assertSame( 1, $data['miss'] ?? null );
		self::assertSame( 1, $data['stored'] ?? null );

		$raw = (string) file_get_contents( $this->harness->root() . '/private/stats.php' );

		self::assertLessThan( 1024, strlen( $raw ), 'the counters are numbers, not a request log' );
		self::assertStringStartsWith( '<?php exit; ?>', $raw, 'a direct request executes the file and prints nothing' );
		self::assertStringNotContainsString( 'script', $raw, 'the query string of the request reached the counters' );
		self::assertStringNotContainsString( 'probe', $raw );
		self::assertStringNotContainsString( 'example.com', $raw, 'not even the host: the file counts, it does not record' );
	}

	/**
	 * A revalidated hit (304) is still a visit, and it ends in the other `exit`
	 * of `serve()`: it has to be counted too.
	 */
	public function test_a_304_hit_is_counted(): void {
		$this->harness->run( '/' );

		$first = $this->harness->run( '/' );

		self::assertSame( 1, $this->harness->stats()['data']['hit'] ?? null );

		$etag = $first->header( 'etag' );

		self::assertNotSame( '', $etag, 'a hit announces its validator' );

		$validated = $this->harness->run( '/', array(), DropInState::HOME_HTML, 200, array(), array(), array(), array(), array(), array( 'request_headers' => array( 'If-None-Match: ' . $etag ) ) );

		self::assertSame( 304, $validated->status, 'the conditional request is answered without a body' );
		self::assertSame( 2, $this->harness->stats()['data']['hit'] ?? null, 'a 304 is a hit the visitor received' );
	}

	/**
	 * A bypass over HTTP is counted as well, so the fix does not trade one
	 * counter for another.
	 */
	public function test_bypasses_keep_being_counted_over_http(): void {
		$this->harness->run( '/?s=hola' );
		$this->harness->run( '/' );
		$this->harness->run( '/' );

		$data = $this->harness->stats()['data'];

		self::assertSame( array( 'query-string' => 1 ), $data['bypass'] ?? null );
		self::assertSame( 1, $data['hit'] ?? null );
	}
}
