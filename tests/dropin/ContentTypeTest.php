<?php
/**
 * Content-Type is required and the stored headers are replayed (G1.6, S-SEC5, M3).
 *
 * 0.3.0 stored a response with no `Content-Type` at all and then forced
 * `text/html; charset=UTF-8` on the hit, so an endpoint that answered JSON
 * without setting a header was handed to visitors as HTML. Now only an explicit
 * `text/html` response is stored, its `Content-Type` is persisted verbatim, and
 * the headers a cache must not lose (CSP, Link, X-Frame-Options, Vary…) come
 * back with the hit.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\DropIn;

final class ContentTypeTest extends HttpDropInTestCase {

	/**
	 * @dataProvider non_html_content_types
	 */
	public function test_a_response_that_is_not_html_is_not_stored( string $content_type ): void {
		$run = $this->harness->run(
			'/endpoint/',
			html: '{"ok":true}',
			response_headers: array( 'Content-Type: ' . $content_type )
		);

		self::assertSame( 200, $run->status, $run->stderr );
		self::assertSame( 'not-stored: content-type', $this->harness->last_event() );
		self::assertSame( array(), $this->harness->stored_pages() );
		self::assertSame( '{"ok":true}', $run->stdout );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function non_html_content_types(): array {
		return array(
			'json'       => array( 'application/json' ),
			'plain text' => array( 'text/plain; charset=UTF-8' ),
			'xml'        => array( 'application/xml' ),
			'javascript' => array( 'text/javascript' ),
		);
	}

	public function test_the_hit_replays_the_stored_content_type(): void {
		$this->harness->run(
			'/',
			response_headers: array( 'Content-Type: text/html; charset=ISO-8859-1' )
		);

		$hit = $this->harness->run( '/' );

		self::assertSame( 'text/html; charset=ISO-8859-1', $hit->header( 'content-type' ), 'never forced over the original' );
	}

	/**
	 * The whitelist is stored with the page and replayed on the hit; `Vary` is
	 * kept but `Cookie` is filtered out of it, because a page stored without a
	 * cookie must not claim to vary by one.
	 */
	public function test_the_hit_replays_the_whitelisted_headers(): void {
		$this->harness->run(
			'/',
			response_headers: array(
				'Content-Type: text/html; charset=UTF-8',
				'Link: <https://example.com/a.css>; rel=preload; as=style',
				'X-Frame-Options: DENY',
				'Content-Security-Policy: default-src \'self\'',
				'Referrer-Policy: strict-origin-when-cross-origin',
				'Vary: Accept-Encoding, Cookie',
			)
		);

		$hit = $this->harness->run( '/' );

		self::assertSame( '<https://example.com/a.css>; rel=preload; as=style', $hit->header( 'link' ) );
		self::assertSame( 'DENY', $hit->header( 'x-frame-options' ) );
		self::assertSame( "default-src 'self'", $hit->header( 'content-security-policy' ) );
		self::assertSame( 'strict-origin-when-cross-origin', $hit->header( 'referrer-policy' ) );
		self::assertStringContainsString( 'Accept-Encoding', $hit->header( 'vary' ) );
		self::assertStringNotContainsString( 'Cookie', $hit->header( 'vary' ) );
	}

	public function test_headers_outside_the_whitelist_are_not_replayed(): void {
		$this->harness->run(
			'/',
			response_headers: array(
				'Content-Type: text/html; charset=UTF-8',
				'X-Internal-Trace: 7f3a',
			)
		);

		$hit = $this->harness->run( '/' );

		self::assertFalse( $hit->has_header( 'x-internal-trace' ) );
		self::assertSame( DropInState::HOME_HTML, $hit->stdout );
	}

	/**
	 * The sidecar carries what the hit needs and is written next to the page.
	 */
	public function test_the_sidecar_carries_the_headers_and_the_canonical_path(): void {
		$this->harness->run(
			'/terminos-de-uso/',
			response_headers: array( 'Content-Type: text/html; charset=UTF-8', 'Link: <https://example.com/b.css>; rel=preload' )
		);

		$page = $this->harness->single_stored_page();
		$meta = $this->harness->stored_meta( $page );

		self::assertSame( '/terminos-de-uso/', $meta['path'] );
		self::assertSame( 'text/html; charset=UTF-8', $meta['content_type'] );
		self::assertIsArray( $meta['headers'] );
		self::assertContains( 'link: <https://example.com/b.css>; rel=preload', $meta['headers'] );
		self::assertContains( $page . '.meta.php', $this->harness->page_files() );
	}
}
