<?php
/**
 * The canonical request rules, in one place (G1.1, S-SEC1, S-SEC2, A6).
 *
 * `WeCache\Paths` is the plugin-side copy of the rules the drop-in carries, and
 * it is a pure function over `$_SERVER` and the runtime configuration: no
 * WordPress, no filesystem. That is what makes it testable as a table here, and
 * `tests/dropin/PathsMirrorTest.php` proves the drop-in agrees case by case.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Cache;

use PHPUnit\Framework\TestCase;

final class PathsTest extends TestCase {

	private const HOST = 'example.com';

	protected function setUp(): void {
		parent::setUp();

		require_once WE_CACHE_PLUGIN_DIR . 'includes/class-paths.php';
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private static function config( array $overrides = array() ): array {
		return array_merge(
			array(
				'hosts'         => array( self::HOST ),
				'trusted_proxy' => false,
			),
			$overrides
		);
	}

	/**
	 * @param array<string, mixed> $server
	 * @param array<string, mixed> $config
	 * @return array<string, mixed>
	 */
	private static function decide( string $uri, array $server = array(), array $config = array() ): array {
		return \WeCache\Paths::decide(
			$uri,
			array_merge(
				array(
					'REQUEST_METHOD' => 'GET',
					'HTTP_HOST'      => self::HOST,
					'HTTP_ACCEPT'    => 'text/html',
					'SERVER_PORT'    => '443',
				),
				$server
			),
			self::config( $config )
		);
	}

	/**
	 * @dataProvider canonical_uris
	 */
	public function test_canonical_uris_are_accepted( string $uri, string $expected_path ): void {
		$decision = self::decide( $uri );

		self::assertTrue( $decision['ok'], $decision['reason'] );
		self::assertSame( $expected_path, $decision['path'] );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function canonical_uris(): array {
		return array(
			'root'                 => array( '/', '/' ),
			'page with slash'      => array( '/terminos-de-uso/', '/terminos-de-uso/' ),
			'nested page'          => array( '/productos/categoria-a/', '/productos/categoria-a/' ),
			'fragment separated'   => array( '/terminos-de-uso/#top', '/terminos-de-uso/' ),
			'feedback is a page'   => array( '/feedback/', '/feedback/' ),
			'encoded dash decodes' => array( '/wp-x%2Dy/', '/wp-x-y/' ),
		);
	}

	/**
	 * @dataProvider non_canonical_uris
	 */
	public function test_non_canonical_uris_are_rejected( string $uri ): void {
		$decision = self::decide( $uri );

		self::assertFalse( $decision['ok'], 'accepted: ' . $uri );
		self::assertSame( 'non-canonical', $decision['reason'] );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function non_canonical_uris(): array {
		return array(
			'protocol relative'       => array( '//terminos-de-uso/' ),
			'absolute uri'            => array( 'https://evil.example/x/' ),
			'double slash inside'     => array( '/a//b/' ),
			'backslash'               => array( '/\\wp-admin/' ),
			'dot segment'             => array( '/a/../b/' ),
			'single dot segment'      => array( '/a/./b/' ),
			'encoded dot segment'     => array( '/%2e%2e/' ),
			'uppercase encoded dot'   => array( '/%2E%2E/' ),
			'encoded slash'           => array( '/a%2fb/' ),
			'uppercase encoded slash' => array( '/a%2Fb/' ),
			'encoded backslash'       => array( '/a%5cb/' ),
			'encoded nul'             => array( '/a%00/' ),
			'uppercase hex escape'    => array( '/caf%C3%A9/' ),
			'malformed escape'        => array( '/a%zz/' ),
			'control character'       => array( "/a\x01b/" ),
			'no trailing slash'       => array( '/terminos-de-uso' ),
			'empty path'              => array( '' ),
			'space in path'           => array( '/a b/' ),
		);
	}

	/**
	 * @dataProvider exclusion_uris
	 */
	public function test_exclusions_match_whole_segments( string $uri, string $reason ): void {
		$decision = self::decide( $uri );

		self::assertFalse( $decision['ok'], 'accepted: ' . $uri );
		self::assertSame( $reason, $decision['reason'] );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function exclusion_uris(): array {
		return array(
			'wp-admin'         => array( '/wp-admin/', 'excluded-path' ),
			'encoded wp-admin' => array( '/wp%2Dadmin/', 'excluded-path' ),
			'wp-login'         => array( '/wp-login.php', 'excluded-path' ),
			'wp-json'          => array( '/wp-json/wp/v2/posts/', 'excluded-path' ),
			'xmlrpc'           => array( '/xmlrpc.php', 'excluded-path' ),
			'wp-cron'          => array( '/wp-cron.php', 'excluded-path' ),
			'comments post'    => array( '/wp-comments-post.php', 'excluded-path' ),
			'feed'             => array( '/feed/', 'excluded-path' ),
			'nested feed'      => array( '/category/news/feed/', 'excluded-path' ),
			'static file'      => array( '/wp-content/uploads/2026/01/hero.webp', 'not-a-page' ),
			'sitemap'          => array( '/sitemap.xml', 'not-a-page' ),
			'php file'         => array( '/index.php', 'not-a-page' ),
		);
	}

	public function test_segment_matching_keeps_feedback_eligible(): void {
		self::assertTrue( self::decide( '/feedback/' )['ok'] );
		self::assertSame( 'excluded-path', self::decide( '/feed/' )['reason'] );
	}

	/**
	 * @dataProvider unknown_hosts
	 */
	public function test_hosts_outside_the_allow_list_are_rejected( string $host ): void {
		$decision = self::decide( '/', array( 'HTTP_HOST' => $host ) );

		self::assertFalse( $decision['ok'] );
		self::assertSame( 'unknown-host', $decision['reason'] );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function unknown_hosts(): array {
		return array(
			'other domain' => array( 'evil.example' ),
			'suffix trick' => array( 'example.com.evil.example' ),
			'prefix trick' => array( 'evil-example.com' ),
			'empty'        => array( '' ),
			'ip'           => array( '127.0.0.1' ),
			'userinfo'     => array( 'user@example.com' ),
			'trailing dot' => array( 'example.com.' ),
		);
	}

	public function test_a_port_is_not_part_of_the_host(): void {
		$decision = self::decide( '/', array( 'HTTP_HOST' => self::HOST . ':8080' ) );

		self::assertTrue( $decision['ok'], $decision['reason'] );
		self::assertSame( self::HOST, $decision['host'] );
	}

	public function test_an_empty_allow_list_rejects_every_host(): void {
		$decision = self::decide( '/', array(), array( 'hosts' => array() ) );

		self::assertFalse( $decision['ok'] );
		self::assertSame( 'unknown-host', $decision['reason'] );
	}

	public function test_upstream_host_aliases_are_accepted(): void {
		$decision = self::decide(
			'/',
			array( 'HTTP_HOST' => 'example.test' ),
			array( 'hosts' => array( self::HOST, 'example.test' ) )
		);

		self::assertTrue( $decision['ok'], $decision['reason'] );
	}

	/**
	 * @dataProvider schemes
	 *
	 * @param array<string, mixed> $server
	 * @param array<string, mixed> $config
	 */
	public function test_the_scheme_is_detected_without_trusting_headers( array $server, array $config, string $expected ): void {
		$decision = self::decide( '/', $server, $config );

		self::assertTrue( $decision['ok'], $decision['reason'] );
		self::assertSame( $expected, $decision['scheme'] );
	}

	/**
	 * @return array<string, array{array<string, mixed>, array<string, mixed>, string}>
	 */
	public static function schemes(): array {
		return array(
			'https flag'               => array(
				array(
					'HTTPS'       => 'on',
					'SERVER_PORT' => '443',
				),
				array(),
				'https',
			),
			'https flag off'           => array(
				array(
					'HTTPS'       => 'off',
					'SERVER_PORT' => '80',
				),
				array(),
				'http',
			),
			'port 443'                 => array( array( 'SERVER_PORT' => '443' ), array(), 'https' ),
			'port 80'                  => array( array( 'SERVER_PORT' => '80' ), array(), 'http' ),
			'forwarded, no proxy'      => array(
				array(
					'SERVER_PORT'            => '80',
					'HTTP_X_FORWARDED_PROTO' => 'https',
				),
				array(),
				'http',
			),
			'forwarded, trusted proxy' => array(
				array(
					'SERVER_PORT'            => '80',
					'HTTP_X_FORWARDED_PROTO' => 'https',
				),
				array( 'trusted_proxy' => true ),
				'https',
			),
			'forwarded chain, trusted' => array(
				array(
					'SERVER_PORT'            => '80',
					'HTTP_X_FORWARDED_PROTO' => 'https, http',
				),
				array( 'trusted_proxy' => true ),
				'https',
			),
			'forwarded http, trusted'  => array(
				array(
					'SERVER_PORT'            => '443',
					'HTTP_X_FORWARDED_PROTO' => 'http',
				),
				array( 'trusted_proxy' => true ),
				'https',
			),
		);
	}

	public function test_http_and_https_produce_different_keys(): void {
		$http  = self::decide(
			'/',
			array(
				'HTTPS'       => 'off',
				'SERVER_PORT' => '80',
			)
		);
		$https = self::decide(
			'/',
			array(
				'HTTPS'       => 'on',
				'SERVER_PORT' => '443',
			)
		);

		self::assertNotSame( $http['key'], $https['key'] );
		self::assertSame( '95d1af34989b526cb076527747c5dd16bdab7418', $http['key'] );
		self::assertSame( '9aee83e0633e90f4cbc0c79bab784188d415b730', $https['key'] );
	}

	public function test_the_key_is_derived_from_scheme_host_path_and_variant(): void {
		$decision = self::decide( '/terminos-de-uso/' );

		self::assertSame( '1349b8cb04cb72da8dfe6ed8a12d8cd5c0bbc4d6', $decision['key'] );
		self::assertSame(
			sha1( 'https|example.com|/terminos-de-uso/|desktop' ),
			$decision['key']
		);
	}

	public function test_the_stored_path_is_host_and_generation_scoped(): void {
		$page = \WeCache\Paths::page_path( '/cache/we-cache', self::HOST, 7, 'abc123' );

		self::assertSame( '/cache/we-cache/pages/example.com/7/abc123.php', $page );
	}

	/**
	 * @dataProvider request_reasons
	 *
	 * @param array<string, mixed> $server
	 */
	public function test_requests_that_are_not_pages_are_skipped( string $uri, array $server, string $reason ): void {
		$decision = self::decide( $uri, $server );

		self::assertFalse( $decision['ok'] );
		self::assertSame( $reason, $decision['reason'] );
	}

	/**
	 * @return array<string, array{string, array<string, mixed>, string}>
	 */
	public static function request_reasons(): array {
		return array(
			'post'            => array( '/', array( 'REQUEST_METHOD' => 'POST' ), 'method-post' ),
			'put'             => array( '/', array( 'REQUEST_METHOD' => 'PUT' ), 'method-put' ),
			'query string'    => array( '/?s=hola', array(), 'query-string' ),
			'basic auth'      => array( '/', array( 'PHP_AUTH_USER' => 'qa' ), 'http-auth' ),
			'not html accept' => array( '/', array( 'HTTP_ACCEPT' => 'application/json' ), 'not-html' ),
		);
	}

	public function test_hosts_are_derived_from_the_site_urls(): void {
		self::assertSame(
			array( 'example.com', 'example.test' ),
			\WeCache\Paths::hosts_from_urls( array( 'https://example.com', 'https://example.test:8443/subdir' ) )
		);

		self::assertSame( array(), \WeCache\Paths::hosts_from_urls( array( 'not a url', '' ) ) );
	}
}
