<?php
/**
 * The stored page learns how to answer a conditional request (G3.5, T3.6, §9.3).
 *
 * A page served from cache arrived with WordPress's headers and none of the
 * validators HTTP defines, so a returning visitor downloaded the whole document
 * again and no intermediary could revalidate it. A hit now sends `ETag`,
 * `Last-Modified` and an explicit `Cache-Control`, and answers `304` with no body
 * when the validator matches.
 *
 * `Cache-Control` is deliberately conservative: `max-age=0, must-revalidate`
 * keeps browsers honest (they revalidate instead of showing yesterday's page) and
 * leaves shared caches out of it unless the operator opts in with `s-maxage`,
 * which only makes sense once the purge reaches that layer (G2.5).
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\DropIn;

final class HttpValidatorsTest extends DropInTestCase {

	/**
	 * Store the home page and return its run so a case can read its headers.
	 */
	private function store(): DropInRun {
		return $this->harness->run( '/' );
	}

	/**
	 * @param list<string> $request_headers Conditional request headers.
	 */
	private function hit( array $request_headers = array() ): DropInRun {
		return $this->harness->run( '/', array(), DropInState::HOME_HTML, 200, array(), array(), array(), array(), array(), array( 'request_headers' => $request_headers ) );
	}

	/**
	 * The first response is WordPress's own: the engine invents no validators for
	 * a page it did not store.
	 */
	public function test_a_miss_carries_no_engine_validators(): void {
		$miss = $this->store();

		self::assertFalse( $miss->has_header( 'etag' ) );
		self::assertFalse( $miss->has_header( 'last-modified' ) );
	}

	/**
	 * A hit states its validators and the conservative default policy.
	 */
	public function test_a_hit_sends_etag_last_modified_and_cache_control(): void {
		$this->store();

		$hit = $this->hit();

		self::assertSame( 200, $hit->status );
		self::assertSame( DropInState::HOME_HTML, $hit->stdout );
		self::assertNotSame( '', $hit->header( 'etag' ) );
		self::assertNotSame( '', $hit->header( 'last-modified' ) );
		self::assertSame( 'max-age=0, must-revalidate', $hit->header( 'cache-control' ) );
	}

	/**
	 * The validator is a property of the stored bytes: it does not change between
	 * two hits.
	 */
	public function test_the_etag_is_stable(): void {
		$this->store();

		$first  = $this->hit();
		$second = $this->hit();

		self::assertSame( $first->header( 'etag' ), $second->header( 'etag' ) );
	}

	/**
	 * A matching `If-None-Match` is answered with `304` and no body.
	 */
	public function test_a_matching_if_none_match_returns_304(): void {
		$this->store();

		$etag = $this->hit()->header( 'etag' );

		$not_modified = $this->hit( array( 'If-None-Match: ' . $etag ) );

		self::assertSame( 304, $not_modified->status );
		self::assertSame( '', $not_modified->stdout );
		self::assertSame( $etag, $not_modified->header( 'etag' ) );
	}

	/**
	 * A validator that does not match still gets the page.
	 */
	public function test_a_stale_if_none_match_returns_the_page(): void {
		$this->store();

		$run = $this->hit( array( 'If-None-Match: "something-else"' ) );

		self::assertSame( 200, $run->status );
		self::assertSame( DropInState::HOME_HTML, $run->stdout );
	}

	/**
	 * `If-Modified-Since` is honoured when there is no `If-None-Match`.
	 */
	public function test_a_matching_if_modified_since_returns_304(): void {
		$this->store();

		$page = $this->harness->single_stored_page();
		$date = gmdate( 'D, d M Y H:i:s', (int) filemtime( $this->harness->root() . '/pages/' . $page ) ) . ' GMT';

		$not_modified = $this->hit( array( 'If-Modified-Since: ' . $date ) );

		self::assertSame( 304, $not_modified->status );
		self::assertSame( '', $not_modified->stdout );

		$older = $this->hit( array( 'If-Modified-Since: ' . gmdate( 'D, d M Y H:i:s', time() - 86400 ) . ' GMT' ) );

		self::assertSame( 200, $older->status, 'an older date must still get the page' );
	}

	/**
	 * `s-maxage` is opt-in and, when it is on, the response says it is public so a
	 * shared cache may keep it.
	 */
	public function test_s_maxage_is_opt_in(): void {
		$this->harness->enable( array( 's_maxage' => 3600 ) );

		$this->store();

		$hit = $this->hit();

		self::assertSame( 'public, max-age=0, must-revalidate, s-maxage=3600', $hit->header( 'cache-control' ) );
	}

	/**
	 * The policy is configurable, but it stays one line: a header value cannot
	 * carry a newline.
	 */
	public function test_the_cache_control_policy_is_configurable(): void {
		$this->harness->enable( array( 'cache_control' => 'max-age=60' ) );

		$this->store();

		self::assertSame( 'max-age=60', $this->hit()->header( 'cache-control' ) );
	}

	/**
	 * A `HEAD` on a stored page answers with the headers of a hit and no body.
	 *
	 * 0.3.0 printed the whole document for `HEAD` and let the SAPI throw it away:
	 * every preflight (monitoring, link checkers, a proxy warm-up) read the page
	 * from disk for nothing.
	 */
	public function test_head_on_a_hit_returns_the_headers_without_the_body(): void {
		$this->store();

		$head = $this->harness->run( '/', array( 'REQUEST_METHOD' => 'HEAD' ) );

		self::assertSame( 200, $head->status );
		self::assertSame( '', $head->stdout, 'a HEAD response carries no body' );
		self::assertNotSame( '', $head->header( 'etag' ), 'a HEAD answer is a hit: it states its validators' );
		self::assertSame( 'max-age=0, must-revalidate', $head->header( 'cache-control' ) );
	}

	/**
	 * PRESERVE: `GET` on the same stored page still returns the whole document.
	 */
	public function test_get_on_a_hit_still_returns_the_body(): void {
		$this->store();

		self::assertSame( DropInState::HOME_HTML, $this->hit()->stdout );
	}
}
