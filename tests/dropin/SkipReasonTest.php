<?php
/**
 * Which requests the engine refuses, and why (S-SEC2 plus every bypass the
 * audit verified as correct).
 *
 * The exclusion list used to be a substring test on the raw URI, so `/feedback/`
 * was never cached because it contains `/feed`. G1.1 matches whole segments on
 * the decoded path: `/feed/` stays out, `/feedback/` becomes a normal page. The
 * bypasses that already worked are pinned here so a later change cannot quietly
 * start caching a POST, an admin path or a logged-in visitor.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\DropIn;

final class SkipReasonTest extends DropInTestCase {

	/**
	 * @dataProvider exclusions
	 */
	public function test_excluded_paths_are_never_cached( string $uri, string $reason ): void {
		$run = $this->harness->run( $uri );

		self::assertSame( 0, $run->exit_code, $run->stderr );
		self::assertSame( 'skipped: ' . $reason, $this->harness->last_event() );
		self::assertSame( array(), $this->harness->page_files() );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function exclusions(): array {
		return array(
			'feed'          => array( '/feed/', 'excluded-path' ),
			'nested feed'   => array( '/category/news/feed/', 'excluded-path' ),
			'wp-admin'      => array( '/wp-admin/', 'excluded-path' ),
			'wp-login'      => array( '/wp-login.php', 'excluded-path' ),
			'wp-json'       => array( '/wp-json/wp/v2/posts/', 'excluded-path' ),
			'xmlrpc'        => array( '/xmlrpc.php', 'excluded-path' ),
			'wp-cron'       => array( '/wp-cron.php', 'excluded-path' ),
			'comments post' => array( '/wp-comments-post.php', 'excluded-path' ),
			'static file'   => array( '/wp-content/uploads/hero.webp', 'not-a-page' ),
			'sitemap'       => array( '/sitemap.xml', 'not-a-page' ),
		);
	}

	public function test_requests_that_are_not_anonymous_pages_are_skipped(): void {
		$cases = array(
			'method-post'  => array( '/', array( 'REQUEST_METHOD' => 'POST' ) ),
			'http-auth'    => array( '/', array( 'PHP_AUTH_USER' => 'qa' ) ),
			'query-string' => array( '/?s=hola', array( 'QUERY_STRING' => 's=hola' ) ),
			'not-html'     => array( '/', array( 'HTTP_ACCEPT' => 'application/json' ) ),
		);

		foreach ( $cases as $reason => $case ) {
			$this->harness->run( $case[0], $case[1] );

			self::assertSame( 'skipped: ' . $reason, $this->harness->last_event() );
		}

		self::assertSame( array(), $this->harness->page_files() );
	}

	public function test_a_session_cookie_skips_the_cache(): void {
		$run = $this->harness->run( '/', cookies: array( 'wordpress_logged_in_abc' => 'qa' ) );

		self::assertSame( 0, $run->exit_code, $run->stderr );
		self::assertSame( 'skipped: session-cookie', $this->harness->last_event() );
		self::assertSame( array(), $this->harness->page_files() );
	}

	/**
	 * A consent banner cookie is not a session: WebToffee's banner is resolved by
	 * JavaScript and must keep working for a visitor served from cache.
	 */
	public function test_consent_cookies_do_not_skip_the_cache(): void {
		$run = $this->harness->run( '/', cookies: array( 'cookieyes-consent' => 'yes' ) );

		self::assertSame( 0, $run->exit_code, $run->stderr );
		self::assertSame( 'stored', $this->harness->last_event() );
	}
}
