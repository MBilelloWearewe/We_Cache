<?php
/**
 * The four 0.3.0 cache-key defects, inverted (G1.1, S-SEC1, S-SEC2, A6).
 *
 * This file is the G0.4 characterisation, rewritten by G1.1: every case here
 * used to assert the insecure behaviour and now asserts the secure one, with the
 * same inputs the audit ran by hand. The broader rule table lives in
 * `CanonicalKeyTest`; the six cases below are the ones the audit documented, so
 * a regression is still recognisable against `AUDITORIA-we-cache-0.3.0.md`.
 *
 * @package WeCache\Tests
 *
 * @changes-in G1.1 Inverted: the four cases now assert the secure behaviour.
 */

declare(strict_types=1);

namespace WeCache\Tests\DropIn;

/**
 * @changes-in G1.1 Inverted by the canonical-key fix.
 */
final class CanonicalKeyCharacterisationTest extends DropInTestCase {

	/** sha1( 'https|example.com|/|desktop' ). */
	private const HOME_KEY = '9aee83e0633e90f4cbc0c79bab784188d415b730';

	/** sha1( 'https|example.com|/terminos-de-uso/|desktop' ). */
	private const TERMINOS_KEY = '1349b8cb04cb72da8dfe6ed8a12d8cd5c0bbc4d6';

	/** sha1( 'http|example.com|/|desktop' ). */
	private const HTTP_HOME_KEY = '95d1af34989b526cb076527747c5dd16bdab7418';

	private const TERMINOS_HTML = "<!doctype html>\n<html><head><title>Terminos</title></head><body><h1>Terminos</h1></body></html>\n";

	/**
	 * S-SEC1: `//terminos-de-uso/` used to be answered with the cached home body,
	 * because `parse_url()` reads a protocol-relative URI as an authority. Now the
	 * request is not eligible at all and WordPress answers it.
	 */
	public function test_authority_form_uri_is_not_answered_with_the_home_body(): void {
		$home = $this->harness->run( '/' );

		self::assertSame( 0, $home->exit_code, $home->stderr );
		self::assertSame( DropInHarness::HOME_HTML, $home->stdout );
		self::assertSame( array( 'example.com/7/' . self::HOME_KEY . '.php' ), $this->harness->stored_pages() );

		$authority_form = $this->harness->run( '//terminos-de-uso/', array(), self::TERMINOS_HTML );

		self::assertSame( 0, $authority_form->exit_code, $authority_form->stderr );
		self::assertNotSame( DropInHarness::HOME_HTML, $authority_form->stdout );
		self::assertSame( self::TERMINOS_HTML, $authority_form->stdout );
		self::assertNotContains( 'example.com/7/' . self::TERMINOS_KEY . '.php', $this->harness->stored_pages() );
		self::assertContains( 'skipped: non-canonical', $this->harness->logged_events() );
	}

	/**
	 * S-SEC2: the exclusion list used to be matched against the raw URI, so a
	 * percent-encoded admin path was cached. It is matched on the decoded path.
	 */
	public function test_percent_encoded_wp_admin_is_excluded(): void {
		$run = $this->harness->run( '/wp%2Dadmin/' );

		self::assertSame( 0, $run->exit_code, $run->stderr );
		self::assertSame( 'skipped: excluded-path', $this->harness->last_event() );
		self::assertSame( array(), $this->harness->page_files() );
	}

	/**
	 * A6: any `Host` header used to produce a key. Only the site's own hosts do.
	 */
	public function test_an_arbitrary_host_is_not_cacheable(): void {
		$run = $this->harness->run( '/', array( 'HTTP_HOST' => 'evil.example' ) );

		self::assertSame( 0, $run->exit_code, $run->stderr );
		self::assertSame( 'skipped: unknown-host', $this->harness->last_event() );
		self::assertSame( array(), $this->harness->page_files() );
	}

	/**
	 * A6: http and https used to collide on one key. They are separate entries.
	 */
	public function test_http_and_https_do_not_collide(): void {
		$plain = $this->harness->run(
			'/',
			array(
				'SERVER_PORT' => '80',
				'HTTPS'       => 'off',
			)
		);

		self::assertSame( 0, $plain->exit_code, $plain->stderr );
		self::assertSame( array( 'example.com/7/' . self::HTTP_HOME_KEY . '.php' ), $this->harness->stored_pages() );

		$secure = $this->harness->run( '/' );

		self::assertSame( 0, $secure->exit_code, $secure->stderr );
		self::assertCount( 2, $this->harness->stored_pages(), 'the https request stored its own entry' );

		$secure_again = $this->harness->run( '/' );

		self::assertSame( DropInHarness::HOME_HTML, $secure_again->stdout );
		self::assertSame( 'hit', $this->harness->last_event() );
	}
}
