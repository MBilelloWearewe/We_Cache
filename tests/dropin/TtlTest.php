<?php
/**
 * A cached page must not outlive the nonces inside it (G3.1, A2).
 *
 * The engine defaulted to 24 hours and nothing in the panel could change it. A
 * page served 20 hours later still carries the `_wccApi.nonce` the theme printed
 * when it was stored, so every REST call from the visible page fails with a
 * `wp_verify_nonce()` error. The lifetime is now ten hours by default,
 * configurable with a one-hour floor, and `0` means "no expiry" for a site that
 * purges on its own.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\DropIn;

final class TtlTest extends DropInTestCase {

	private const NEW_HTML = "<!doctype html>\n<html><head><title>Home LSC</title></head><body><h1>Regenerada</h1></body></html>\n";

	/**
	 * Age the stored page, which is what `filemtime` reports and what the engine
	 * reads to decide freshness.
	 */
	private function age_page( string $relative, int $seconds ): void {
		$file = $this->harness->root() . '/pages/' . $relative;

		if ( ! is_file( $file ) ) {
			self::fail( 'no stored page at ' . $file );
		}

		touch( $file, time() - $seconds );
	}

	/**
	 * The default is ten hours: nine hours old still serves, eleven re-renders.
	 */
	public function test_the_default_lifetime_is_ten_hours(): void {
		$this->harness->run( '/' );
		$this->harness->unset_config( array( 'ttl' ) );

		$page = $this->harness->single_stored_page();

		$this->age_page( $page, 9 * 3600 );

		$hit = $this->harness->run( '/' );

		self::assertSame( DropInState::HOME_HTML, $hit->stdout, 'nine hours old is still fresh' );
		self::assertSame( 'hit', $this->harness->last_event() );

		$this->age_page( $page, 11 * 3600 );

		$miss = $this->harness->run( '/', array(), self::NEW_HTML );

		self::assertSame( self::NEW_HTML, $miss->stdout, 'eleven hours old must be re-rendered' );
		self::assertContains( 'miss', $this->harness->logged_events() );
		self::assertSame( self::NEW_HTML, $this->harness->stored_body( $page ), 'the expired page is replaced' );
	}

	/**
	 * A configured lifetime is honoured.
	 */
	public function test_a_configured_lifetime_is_honoured(): void {
		$this->harness->enable( array( 'ttl' => 7200 ) );
		$this->harness->run( '/' );

		$page = $this->harness->single_stored_page();

		$this->age_page( $page, 3600 );

		self::assertSame( DropInState::HOME_HTML, $this->harness->run( '/' )->stdout, 'one hour of a two-hour lifetime' );

		$this->age_page( $page, 3 * 3600 );

		self::assertSame( self::NEW_HTML, $this->harness->run( '/', array(), self::NEW_HTML )->stdout );
	}

	/**
	 * `0` disables expiry entirely: the site invalidates by purging.
	 */
	public function test_zero_means_the_page_never_expires(): void {
		$this->harness->enable( array( 'ttl' => 0 ) );
		$this->harness->run( '/' );

		$page = $this->harness->single_stored_page();

		$this->age_page( $page, 400 * 86400 );

		$hit = $this->harness->run( '/' );

		self::assertSame( DropInState::HOME_HTML, $hit->stdout, 'TTL=0 must never expire a page' );
		self::assertSame( 'hit', $this->harness->last_event() );
	}

	/**
	 * The floor is one hour: a shorter value is raised, never applied literally.
	 */
	public function test_a_lifetime_below_one_hour_is_raised_to_the_floor(): void {
		$this->harness->enable( array( 'ttl' => 60 ) );
		$this->harness->run( '/' );

		$page = $this->harness->single_stored_page();

		$this->age_page( $page, 1800 );

		self::assertSame(
			DropInState::HOME_HTML,
			$this->harness->run( '/' )->stdout,
			'half an hour is inside the one-hour floor'
		);

		$this->age_page( $page, 2 * 3600 );

		self::assertSame( self::NEW_HTML, $this->harness->run( '/', array(), self::NEW_HTML )->stdout );
	}

	/**
	 * A lifetime that is not a number falls back to the default instead of
	 * expiring every page (or none).
	 */
	public function test_a_nonsense_lifetime_falls_back_to_the_default(): void {
		$this->harness->enable( array( 'ttl' => 'soon' ) );
		$this->harness->run( '/' );

		$page = $this->harness->single_stored_page();

		$this->age_page( $page, 9 * 3600 );

		self::assertSame( DropInState::HOME_HTML, $this->harness->run( '/' )->stdout );
		self::assertSame( 'hit', $this->harness->last_event() );
	}
}
