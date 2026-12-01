<?php
/**
 * The canonical key, beyond the four documented audit repros (G1.1).
 *
 * `CanonicalKeyCharacterisationTest` holds the inverted G0.4 cases; this file
 * covers the rest of the rule: structural tricks are refused instead of
 * normalised, the host list comes from the site instead of the `Host` header,
 * an untrusted proxy header is ignored, and the stored entry is host- and
 * generation-scoped with a metadata sidecar that describes it.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\DropIn;

final class CanonicalKeyTest extends DropInTestCase {

	/** sha1( 'https|example.com|/|desktop' ). */
	private const HOME_KEY = '9aee83e0633e90f4cbc0c79bab784188d415b730';

	/** sha1( 'https|example.com|/terminos-de-uso/|desktop' ). */
	private const TERMINOS_KEY = '1349b8cb04cb72da8dfe6ed8a12d8cd5c0bbc4d6';

	/** sha1( 'http|example.com|/|desktop' ). */
	private const HTTP_HOME_KEY = '95d1af34989b526cb076527747c5dd16bdab7418';

	private const TERMINOS_HTML = "<!doctype html>\n<html><head><title>Terminos</title></head><body><h1>Terminos</h1></body></html>\n";

	/**
	 * Structural tricks are refused, never normalised into someone else's path.
	 *
	 * @dataProvider hostile_uris
	 */
	public function test_hostile_uris_are_rejected( string $uri ): void {
		$body = '<html>own body</html>';
		$run  = $this->harness->run( $uri, array(), $body );

		self::assertSame( 0, $run->exit_code, $run->stderr );
		self::assertSame( $body, $run->stdout );
		self::assertSame( 'skipped: non-canonical', $this->harness->last_event() );
		self::assertSame( array(), $this->harness->page_files() );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function hostile_uris(): array {
		return array(
			'dot segment'            => array( '/a/../b/' ),
			'encoded dot segment'    => array( '/%2e%2e/' ),
			'uppercase dot'          => array( '/%2E%2E/' ),
			'encoded slash'          => array( '/a%2fb/' ),
			'encoded backslash'      => array( '/a%5cb/' ),
			'backslash'              => array( '/\\wp-admin/' ),
			'double slash inside'    => array( '/a//b/' ),
			'encoded nul'            => array( '/a%00/' ),
			'without trailing slash' => array( '/terminos-de-uso' ),
		);
	}

	/**
	 * The key is what the metadata says it is: host, scheme and the exact path,
	 * in a directory per host and generation.
	 */
	public function test_a_canonical_page_is_stored_under_its_own_key(): void {
		$run = $this->harness->run( '/terminos-de-uso/', array(), self::TERMINOS_HTML );

		self::assertSame( 0, $run->exit_code, $run->stderr );

		$relative = 'example.com/7/' . self::TERMINOS_KEY . '.php';

		self::assertSame( array( $relative ), $this->harness->stored_pages() );
		self::assertSame( self::TERMINOS_HTML, $this->harness->stored_body( $relative ) );

		$meta = $this->harness->stored_meta( $relative );

		self::assertSame( '/terminos-de-uso/', $meta['path'] );
		self::assertSame( 'example.com', $meta['host'] );
		self::assertSame( 'https', $meta['scheme'] );

		$hit = $this->harness->run( '/terminos-de-uso/' );

		self::assertSame( self::TERMINOS_HTML, $hit->stdout );
		self::assertSame( 'hit', $this->harness->last_event() );
	}

	/**
	 * A port in `Host` is a transport detail, not another site.
	 */
	public function test_a_host_with_a_port_is_the_same_site_host(): void {
		$run = $this->harness->run( '/', array( 'HTTP_HOST' => 'example.com:8080' ) );

		self::assertSame( 0, $run->exit_code, $run->stderr );
		self::assertSame( array( 'example.com/7/' . self::HOME_KEY . '.php' ), $this->harness->stored_pages() );
	}

	/**
	 * A proxy header is a hint, not a fact: it is honoured only when the site is
	 * configured to sit behind a trusted proxy.
	 */
	public function test_forwarded_proto_is_ignored_unless_a_trusted_proxy_is_configured(): void {
		$untrusted = $this->harness->run(
			'/',
			array(
				'SERVER_PORT'            => '80',
				'HTTPS'                  => 'off',
				'HTTP_X_FORWARDED_PROTO' => 'https',
			)
		);

		self::assertSame( 0, $untrusted->exit_code, $untrusted->stderr );
		self::assertSame( array( 'example.com/7/' . self::HTTP_HOME_KEY . '.php' ), $this->harness->stored_pages() );

		$this->harness->set_config( array( 'trusted_proxy' => true ) );

		$this->harness->run(
			'/terminos-de-uso/',
			array(
				'SERVER_PORT'            => '80',
				'HTTPS'                  => 'off',
				'HTTP_X_FORWARDED_PROTO' => 'https',
			),
			self::TERMINOS_HTML
		);

		self::assertContains(
			'example.com/7/' . self::TERMINOS_KEY . '.php',
			$this->harness->stored_pages(),
			'the https key is used once the proxy is trusted'
		);
	}

	/**
	 * The generation is part of the stored path, so a purge is one integer.
	 */
	public function test_the_generation_is_part_of_the_stored_path(): void {
		$this->harness->enable( array( 'generation' => 12 ) );
		$this->harness->run( '/' );

		self::assertStringStartsWith( 'example.com/12/', $this->harness->single_stored_page() );
	}
}
