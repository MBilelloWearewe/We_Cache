<?php
/**
 * The drop-in and the plugin must decide the same thing.
 *
 * G1.1 asks for one set of rules in two places, because the engine runs before
 * WordPress and cannot load a plugin class. A comment saying "keep these in
 * sync" is not a guarantee, so this test drives the same request table through
 * both: `WeCache\Paths` in this process and the real drop-in in its subprocess.
 * The two verdicts have to agree case by case.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\DropIn;

final class PathsMirrorTest extends DropInTestCase {

	/**
	 * One request table, two implementations.
	 */
	public function test_the_drop_in_and_the_plugin_agree_on_every_case(): void {
		require_once WE_CACHE_PLUGIN_DIR . 'includes/class-paths.php';

		$config = array(
			'hosts'         => array( DropInState::HOST ),
			'trusted_proxy' => false,
		);

		foreach ( self::cases() as $label => $case ) {
			$uri     = $case[0];
			$server  = array_merge(
				array(
					'REQUEST_METHOD' => 'GET',
					'HTTP_HOST'      => DropInState::HOST,
					'HTTP_ACCEPT'    => 'text/html',
					'SERVER_PORT'    => '443',
				),
				$case[1]
			);
			$cookies = $case[2];

			$decision = \WeCache\Paths::decide( $uri, $server, $config );

			$this->harness->run( $uri, $case[1], DropInState::HOME_HTML, 200, array(), array(), $cookies );

			$event = $this->harness->last_event();

			if ( $decision['ok'] ) {
				// Stored the first time and a hit when an earlier case already cached
				// the same key: both mean the drop-in found the request eligible.
				self::assertContains(
					$event,
					array( 'stored', 'hit' ),
					$label . ' (' . $uri . '): WeCache\\Paths says eligible, the drop-in says ' . $event
				);

				continue;
			}

			self::assertSame(
				'skipped: ' . $decision['reason'],
				$event,
				$label . ' (' . $uri . '): the drop-in and WeCache\\Paths disagree'
			);
		}
	}

	/**
	 * The rules G3 adds (mobile variant, ignored parameters, cookie policy) have to
	 * live in both copies too, and the stored key is the one `WeCache\Paths`
	 * computed.
	 */
	public function test_the_two_copies_agree_on_the_new_key_rules(): void {
		require_once WE_CACHE_PLUGIN_DIR . 'includes/class-paths.php';

		$overrides = array(
			'mobile_variant'       => true,
			'ignored_query_params' => array( 'utm_*', 'gclid', '_gl' ),
			'bypass_cookies'       => array( 'my_session' ),
			'vary_cookies'         => array( 'currency' ),
		);

		$this->harness->enable( $overrides );

		$config = array_merge( array( 'hosts' => array( DropInState::HOST ) ), $overrides );

		foreach ( self::new_rule_cases() as $label => $case ) {
			$uri     = $case[0];
			$server  = array_merge(
				array(
					'REQUEST_METHOD' => 'GET',
					'HTTP_HOST'      => DropInState::HOST,
					'HTTP_ACCEPT'    => 'text/html',
					'SERVER_PORT'    => '443',
				),
				$case[1]
			);
			$cookies = $case[2];

			$decision = \WeCache\Paths::decide( $uri, $server, $config, $cookies );

			$this->harness->run( $uri, $case[1], DropInState::HOME_HTML, 200, array(), array(), array(), $cookies );

			$event = $this->harness->last_event();

			if ( $decision['ok'] ) {
				self::assertContains(
					$event,
					array( 'stored', 'hit' ),
					$label . ' (' . $uri . '): WeCache\\Paths says eligible, the drop-in says ' . $event
				);

				self::assertFileExists(
					$this->harness->root() . '/pages/' . DropInState::HOST . '/' . DropInState::GENERATION . '/' . $decision['key'] . '.php',
					$label . ': the drop-in stored a different key than WeCache\\Paths computed'
				);

				continue;
			}

			self::assertSame(
				'skipped: ' . $decision['reason'],
				$event,
				$label . ' (' . $uri . '): the drop-in and WeCache\\Paths disagree'
			);
		}
	}

	/**
	 * The HTTP table of the security review (F6 probe).
	 *
	 * The same five URLs the review sent to the live site, over the same transport a
	 * visitor uses: none of them may leave a file on disk. `/hello-world/` is the
	 * control — a plain public page has to keep being stored, or the exclusions have
	 * swallowed the cache.
	 */
	public function test_the_reviewed_http_table_is_never_stored_and_a_public_page_is(): void {
		foreach ( array( '/WP-ADMIN/', '/Wp-Admin/settings.php', '/FEED/', '/WP-JSON/wp/v2/posts/', '//terminos-de-uso/' ) as $uri ) {
			$this->harness->run( $uri );

			self::assertStringStartsWith( 'skipped:', $this->harness->last_event(), $uri . ' must not be answered with cache' );
			self::assertSame( array(), $this->harness->page_files(), $uri . ' left a page on disk' );
		}

		$this->harness->run( '/hello-world/' );

		self::assertSame( 'stored', $this->harness->last_event(), 'a plain public page is still stored' );
		self::assertCount( 1, $this->harness->stored_pages() );
	}

	/**
	 * The excluded segments ignore case (F6).
	 *
	 * WordPress resolves `/WP-ADMIN/` to the same screen as `/wp-admin/`, and the web
	 * server passes the path through as it arrived, so a case-sensitive list left an
	 * upper-case URL eligible: the private screen was stored and then served from
	 * cache. Both copies (engine and plugin) compare the segment lower-cased.
	 */
	public function test_the_excluded_segments_ignore_case(): void {
		foreach ( array( '/WP-ADMIN/', '/Wp-Admin/', '/WP-LOGIN.PHP', '/FEED/', '/WP-JSON/wp/v2/posts/' ) as $uri ) {
			$this->harness->run( $uri );

			self::assertSame(
				'skipped: excluded-path',
				$this->harness->last_event(),
				$uri . ' must never be stored: WordPress answers it with the same screen as the lower-case path'
			);

			self::assertSame( array(), $this->harness->page_files(), $uri . ' left a page on disk' );
		}
	}

	/**
	 * @return array<string, array{string, array<string, mixed>, array<string, mixed>}>
	 */
	private static function new_rule_cases(): array {
		return array(
			'desktop'           => array( '/', array( 'HTTP_USER_AGENT' => MobileVariantTest::DESKTOP_UA ), array() ),
			'mobile'            => array( '/', array( 'HTTP_USER_AGENT' => MobileVariantTest::MOBILE_UA ), array() ),
			'client hint'       => array( '/', array( 'HTTP_SEC_CH_UA_MOBILE' => '?1' ), array() ),
			'ignored utm'       => array( '/?utm_source=x', array(), array() ),
			'ignored gclid'     => array( '/?gclid=1', array(), array() ),
			'ignored _gl'       => array( '/?_gl=1*abc', array(), array() ),
			'mixed query'       => array( '/?utm_source=x&foo=1', array(), array() ),
			'search'            => array( '/?s=hola', array(), array() ),
			'configured bypass' => array( '/', array(), array( 'my_session' => '1' ) ),
			'core bypass'       => array( '/', array(), array( 'wordpress_logged_in_x' => '1' ) ),
			'vary cookie'       => array( '/', array(), array( 'currency' => 'USD' ) ),
			'consent cookie'    => array( '/', array(), array( 'wt_consent' => 'yes' ) ),
			'unrelated cookie'  => array( '/', array(), array( 'phpsessid' => 'abc' ) ),
		);
	}

	/**
	 * @return array<string, array{string, array<string, mixed>, array<string, mixed>}>
	 */
	private static function cases(): array {
		return array(
			'home'              => array( '/', array(), array() ),
			'page'              => array( '/terminos-de-uso/', array(), array() ),
			'feedback'          => array( '/feedback/', array(), array() ),
			'feed'              => array( '/feed/', array(), array() ),
			'wp-admin'          => array( '/wp-admin/', array(), array() ),
			// F6: WordPress resolves these to the same screen, and Apache passes the
			// path through as it arrived, so the segment match has to ignore case or
			// `/WP-ADMIN/` becomes a cacheable page.
			'upper wp-admin'    => array( '/WP-ADMIN/', array(), array() ),
			'mixed wp-admin'    => array( '/Wp-Admin/', array(), array() ),
			'upper wp-login'    => array( '/WP-LOGIN.PHP', array(), array() ),
			'upper feed'        => array( '/FEED/', array(), array() ),
			'upper wp-json'     => array( '/WP-JSON/wp/v2/posts/', array(), array() ),
			'encoded wp-admin'  => array( '/wp%2Dadmin/', array(), array() ),
			'wp-json'           => array( '/wp-json/wp/v2/posts/', array(), array() ),
			'double slash'      => array( '//terminos-de-uso/', array(), array() ),
			'backslash'         => array( '/\\wp-admin/', array(), array() ),
			'dot segment'       => array( '/a/../b/', array(), array() ),
			'encoded dot'       => array( '/%2e%2e/', array(), array() ),
			'encoded slash'     => array( '/a%2fb/', array(), array() ),
			'encoded nul'       => array( '/a%00/', array(), array() ),
			'uppercase escape'  => array( '/caf%C3%A9/', array(), array() ),
			'no trailing slash' => array( '/terminos-de-uso', array(), array() ),
			'static file'       => array( '/wp-content/uploads/hero.webp', array(), array() ),
			'query string'      => array( '/?s=hola', array(), array() ),
			'unknown host'      => array( '/', array( 'HTTP_HOST' => 'evil.example' ), array() ),
			'host with port'    => array( '/', array( 'HTTP_HOST' => 'example.com:8080' ), array() ),
			'http scheme'       => array(
				'/',
				array(
					'SERVER_PORT' => '80',
					'HTTPS'       => 'off',
				),
				array(),
			),
			'post'              => array( '/', array( 'REQUEST_METHOD' => 'POST' ), array() ),
			'not html'          => array( '/', array( 'HTTP_ACCEPT' => 'application/json' ), array() ),
			'session cookie'    => array( '/', array(), array( 'wordpress_logged_in_x' => '1' ) ),
			'consent cookie'    => array( '/', array(), array( 'cookieyes-consent' => 'yes' ) ),
		);
	}
}
