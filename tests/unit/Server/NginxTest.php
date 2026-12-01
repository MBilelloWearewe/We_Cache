<?php
/**
 * nginx snippets (G5.1 + G5.2).
 *
 * nginx ignores `.htaccess`, so these are text the operator pastes. They are
 * generated from the same typed settings as the Apache blocks, never from a
 * request host, and the static-serving snippet only ever maps a validated host
 * name to a directory name from the allow-list.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Server;

use PHPUnit\Framework\TestCase;
use WeCache\Server\BypassPolicy;
use WeCache\Server\Nginx;
use WeCache\Server\Rules;
use WeCache\Server\Settings;
use WeCache\Server\StaticSettings;

final class NginxTest extends TestCase {

	/**
	 * @return array<string, string>
	 */
	private function sites(): array {
		return array(
			'example.com'     => 'example.com',
			'www.example.com' => 'example.com',
		);
	}

	public function test_browser_cache_snippet_is_null_while_disabled(): void {
		self::assertNull( Nginx::browser_cache( Settings::defaults() ) );
	}

	public function test_browser_cache_snippet_carries_expires_max_age_and_gzip(): void {
		$snippet = Nginx::browser_cache( Settings::from_array( array( 'enabled' => '1' ) ) );

		self::assertNotNull( $snippet );

		self::assertStringContainsString( '# BEGIN We Cache', $snippet );
		self::assertStringContainsString( '# END We Cache', $snippet );
		self::assertStringContainsString( 'expires 120d;', $snippet );
		self::assertStringContainsString( 'expires 365d;', $snippet );
		self::assertStringContainsString( 'add_header Cache-Control "public";', $snippet );
		self::assertStringContainsString( 'gzip on;', $snippet );
		self::assertStringContainsString( 'gzip_vary on;', $snippet );
		self::assertStringContainsString( 'gzip_types', $snippet );
		self::assertStringNotContainsString( 'text/html', $snippet, 'HTML Cache-Control stays with the engine' );
	}

	public function test_browser_cache_snippet_follows_the_configured_max_ages(): void {
		$snippet = Nginx::browser_cache(
			Settings::from_array(
				array(
					'enabled'              => '1',
					'images_fonts_max_age' => '15552000',
				)
			)
		);

		self::assertNotNull( $snippet );
		self::assertStringContainsString( 'expires 180d;', $snippet );
	}

	public function test_browser_cache_snippet_can_omit_compression(): void {
		$snippet = Nginx::browser_cache(
			Settings::from_array(
				array(
					'enabled'     => '1',
					'compression' => '0',
				)
			)
		);

		self::assertNotNull( $snippet );
		self::assertStringNotContainsString( 'gzip', $snippet );
	}

	public function test_static_html_snippet_is_null_when_disabled_mobile_or_unusable(): void {
		$policy = BypassPolicy::defaults();

		self::assertNull( Nginx::static_html( StaticSettings::defaults(), $this->sites(), $policy ) );
		self::assertNull(
			Nginx::static_html(
				StaticSettings::from_array(
					array(
						'enabled'        => '1',
						'mobile_variant' => '1',
					)
				),
				$this->sites(),
				$policy
			)
		);
		self::assertNull(
			Nginx::static_html( StaticSettings::from_array( array( 'enabled' => '1' ) ), array( 'bad host' => 'example.com' ), $policy )
		);
	}

	public function test_static_html_snippet_maps_validated_hosts_to_directories(): void {
		$snippet = Nginx::static_html( StaticSettings::from_array( array( 'enabled' => '1' ) ), $this->sites(), BypassPolicy::defaults() );

		self::assertNotNull( $snippet );

		self::assertStringContainsString( '# BEGIN We Cache Static', $snippet );
		self::assertStringContainsString( '# END We Cache Static', $snippet );
		self::assertStringContainsString( 'map $host $we_cache_static_dir', $snippet );
		self::assertStringContainsString( 'example.com example.com;', $snippet );
		self::assertStringContainsString( 'www.example.com example.com;', $snippet );
		self::assertStringContainsString( 'default "";', $snippet );
		self::assertStringContainsString( 'map $https $we_cache_suffix', $snippet );
		self::assertStringContainsString( 'on "-https";', $snippet );
		self::assertStringContainsString( 'map $http_cookie $we_cache_private', $snippet );

		foreach ( BypassPolicy::defaults()->cookies() as $cookie ) {
			self::assertStringContainsString( $cookie, $snippet, 'bypass cookie missing from the snippet: ' . $cookie );
		}

		self::assertStringContainsString( 'if ($request_method !~ ^(GET|HEAD)$)', $snippet );
		self::assertStringContainsString( 'if ($args != "")', $snippet );
		self::assertStringContainsString( 'index$we_cache_suffix.html', $snippet );
	}

	public function test_static_html_snippet_never_builds_the_path_from_the_request_host(): void {
		$snippet = Nginx::static_html( StaticSettings::from_array( array( 'enabled' => '1' ) ), $this->sites(), BypassPolicy::defaults() );

		self::assertNotNull( $snippet );

		foreach ( explode( "\n", $snippet ) as $line ) {
			if ( ! str_contains( $line, 'rewrite ' ) ) {
				continue;
			}

			self::assertStringContainsString( '$we_cache_static_dir', $line );
			self::assertStringNotContainsString( '$host', $line );
			self::assertStringNotContainsString( '$http_host', $line );
		}

		self::assertStringContainsString( '/wp-content/cache/we-cache/static/$we_cache_static_dir/$we_cache_page/index$we_cache_suffix.html', $snippet );
		// The home page has no segment to interpolate: it gets its own rewrite, or the
		// composed path would carry a doubled separator and never match a file.
		self::assertStringContainsString( 'rewrite ^/$ /wp-content/cache/we-cache/static/$we_cache_static_dir/index$we_cache_suffix.html break;', $snippet );
	}

	/**
	 * Every path exclusion ignores case (A1).
	 *
	 * Same rule as the Apache block: nginx gets the path as the client sent it and
	 * WordPress resolves `/WP-ADMIN/` to the same screen as `/wp-admin/`, so a
	 * case-sensitive `if` left the copy of a private URL reachable.
	 */
	public function test_every_excluded_path_condition_ignores_case(): void {
		$snippet = Nginx::static_html( StaticSettings::from_array( array( 'enabled' => '1' ) ), $this->sites(), BypassPolicy::defaults() );

		self::assertNotNull( $snippet );

		$checked = 0;

		foreach ( explode( "\n", $snippet ) as $line ) {
			if ( 1 !== preg_match( '#^if \(\$uri ~(\*?) #', $line, $match ) ) {
				continue;
			}

			++$checked;

			self::assertSame( '*', $match[1], 'a path exclusion that ignores case must use ~*: ' . $line );
		}

		self::assertSame( 2, $checked, 'the bypass paths and the wp-content guard were checked' );

		foreach ( BypassPolicy::defaults()->paths() as $path ) {
			self::assertStringContainsString( Nginx::regex( ltrim( $path, '/' ) ), $snippet, 'bypass path missing: ' . $path );
		}
	}

	public function test_static_html_snippet_honours_a_custom_base_path(): void {
		$snippet = Nginx::static_html(
			StaticSettings::from_array( array( 'enabled' => '1' ) ),
			array( 'example.com' => 'example.com' ),
			BypassPolicy::defaults(),
			'/contenido/cache/we-cache/static'
		);

		self::assertNotNull( $snippet );
		self::assertStringContainsString( '/contenido/cache/we-cache/static/$we_cache_static_dir', $snippet );
	}

	public function test_static_html_snippet_refuses_an_unsafe_base_path(): void {
		$settings = StaticSettings::from_array( array( 'enabled' => '1' ) );
		$policy   = BypassPolicy::defaults();

		self::assertNull( Nginx::static_html( $settings, $this->sites(), $policy, 'wp-content/cache/we-cache/static' ) );
		self::assertNull( Nginx::static_html( $settings, $this->sites(), $policy, '/wp-content/../static' ) );
		self::assertNull( Nginx::static_html( $settings, $this->sites(), $policy, '/wp-content//cache/static' ) );
	}

	public function test_the_default_base_path_is_the_cache_root(): void {
		self::assertSame( '/wp-content/cache/we-cache/static', Rules::DEFAULT_BASE_PATH );
	}

	/**
	 * The state tree is denied with one prefix location, and a prefix location is
	 * inherited by everything below it: the snippet that denies
	 * `/wp-content/cache/we-cache/` also denies the copies.
	 *
	 * On Apache the copies are re-opened by their own guard file. nginx has no such
	 * file, so the snippet has to carry the exception itself, or pasting both
	 * snippets turns every cached page into a `403` — the exact defect the live
	 * deployment of G5.2 showed.
	 */
	public function test_static_html_snippet_reopens_the_copies_against_the_state_deny(): void {
		$snippet = Nginx::static_html( StaticSettings::from_array( array( 'enabled' => '1' ) ), $this->sites(), BypassPolicy::defaults() );

		self::assertNotNull( $snippet );

		$exception = strpos( $snippet, 'location ^~ ' . Rules::DEFAULT_BASE_PATH . '/ {' );
		$deny      = strpos( $snippet, 'location ^~ /wp-content/cache/we-cache {' );

		self::assertIsInt( $exception, 'the snippet has to re-open the copies: ' . $snippet );
		self::assertIsInt( $deny, 'the snippet keeps the state denied: ' . $snippet );
		self::assertLessThan( $deny, $exception, 'the exception is the more specific prefix location' );
		self::assertStringContainsString( 'deny all;', $snippet );
		// Both live inside server { }: the header says so once.
		self::assertStringContainsString( 'Dentro de server { }', $snippet );
	}
}
