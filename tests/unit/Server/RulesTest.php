<?php
/**
 * Apache rule bodies (G5.1 + G5.2).
 *
 * The generators are pure: settings and host allow-list in, marked block out.
 * Whatever the settings say, a rule is only ever produced for a host that the
 * caller validated, and the static HTML rules never interpolate the request host.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Server;

use PHPUnit\Framework\TestCase;
use WeCache\Server\Block;
use WeCache\Server\BypassPolicy;
use WeCache\Server\Rules;
use WeCache\Server\Settings;
use WeCache\Server\StaticSettings;

final class RulesTest extends TestCase {

	/**
	 * @return array<string, string>
	 */
	private function sites(): array {
		return array(
			'example.com'     => 'example.com',
			'www.example.com' => 'example.com',
		);
	}

	private function enabled_browser_cache(): Settings {
		return Settings::from_array( array( 'enabled' => '1' ) );
	}

	private function enabled_static( bool $precompress = true, bool $mobile = false ): StaticSettings {
		return StaticSettings::from_array(
			array(
				'enabled'        => '1',
				'precompress'    => $precompress ? '1' : '0',
				'mobile_variant' => $mobile ? '1' : '0',
			)
		);
	}

	public function test_browser_cache_generates_nothing_while_it_is_disabled(): void {
		self::assertNull( Rules::browser_cache( Settings::defaults() ) );
		self::assertSame( 'We Cache', Rules::BROWSER_CACHE );
	}

	public function test_browser_cache_block_is_marked_and_wrapped_in_ifmodule(): void {
		$block = Rules::browser_cache( $this->enabled_browser_cache() );

		self::assertInstanceOf( Block::class, $block );
		self::assertSame( 'We Cache', $block->name() );

		$body = implode( "\n", $block->lines() );

		self::assertStringContainsString( '<IfModule mod_expires.c>', $body );
		self::assertStringContainsString( '<IfModule mod_headers.c>', $body );
		self::assertStringContainsString( '<IfModule mod_deflate.c>', $body );
		self::assertSame( 3, substr_count( $body, '<IfModule' ), 'every directive lives inside an <IfModule>' );
		self::assertSame( 3, substr_count( $body, '</IfModule>' ) );
	}

	public function test_browser_cache_uses_the_configured_max_ages(): void {
		$settings = Settings::from_array(
			array(
				'enabled'              => '1',
				'images_fonts_max_age' => '15552000',
				'assets_max_age'       => '31536000',
			)
		);

		$block = Rules::browser_cache( $settings );
		self::assertNotNull( $block );

		$body = implode( "\n", $block->lines() );

		self::assertStringContainsString( 'ExpiresByType image/jpeg "access plus 15552000 seconds"', $body );
		self::assertStringContainsString( 'ExpiresByType image/webp "access plus 15552000 seconds"', $body );
		self::assertStringContainsString( 'ExpiresByType font/woff2 "access plus 15552000 seconds"', $body );
		self::assertStringContainsString( 'ExpiresByType text/css "access plus 31536000 seconds"', $body );
		self::assertStringContainsString( 'ExpiresByType application/javascript "access plus 31536000 seconds"', $body );
		self::assertStringContainsString( 'Header set Cache-Control "public, max-age=15552000"', $body );
		self::assertStringContainsString( 'Header set Cache-Control "public, max-age=31536000"', $body );
		self::assertStringNotContainsString( 'max-age=60', $body );
	}

	public function test_browser_cache_leaves_html_to_the_engine(): void {
		$block = Rules::browser_cache( $this->enabled_browser_cache() );
		self::assertNotNull( $block );

		$body = implode( "\n", $block->lines() );

		self::assertStringNotContainsString( 'text/html', $body, 'HTML Cache-Control is the drop-in decision (G3.5), not a server rule' );
		self::assertStringContainsString( 'FilesMatch', $body );
	}

	public function test_compression_can_be_switched_off(): void {
		$settings = Settings::from_array(
			array(
				'enabled'     => '1',
				'compression' => '0',
			)
		);

		$block = Rules::browser_cache( $settings );
		self::assertNotNull( $block );

		self::assertStringNotContainsString( 'mod_deflate', implode( "\n", $block->lines() ) );
	}

	public function test_static_html_generates_nothing_when_disabled_or_mobile(): void {
		$policy = BypassPolicy::defaults();

		self::assertNull( Rules::static_html( StaticSettings::defaults(), $this->sites(), $policy ) );
		self::assertNull(
			Rules::static_html( $this->enabled_static( true, true ), $this->sites(), $policy ),
			'a mobile variant cannot be chosen by .htaccess: PHP keeps serving'
		);
		self::assertSame( 'We Cache Static', Rules::STATIC_HTML );
	}

	public function test_static_html_refuses_an_unusable_host_list(): void {
		$policy = BypassPolicy::defaults();

		self::assertNull( Rules::static_html( $this->enabled_static(), array(), $policy ), 'no host, no rule' );
		self::assertNull(
			Rules::static_html( $this->enabled_static(), array( 'example.com' => '../evil' ), $policy ),
			'an invalid directory name is never written into a rule'
		);
		self::assertNull(
			Rules::static_html( $this->enabled_static(), array( 'bad host' => 'example.com' ), $policy ),
			'an invalid alias is never written into a rule'
		);
	}

	public function test_static_html_never_interpolates_the_request_host(): void {
		$block = Rules::static_html( $this->enabled_static(), $this->sites(), BypassPolicy::defaults() );
		self::assertNotNull( $block );

		$body = implode( "\n", $block->lines() );

		self::assertStringContainsString( 'RewriteCond %{HTTP_HOST} ^example\\.com(?::[0-9]{1,5})?$ [NC]', $body );
		self::assertStringContainsString( 'RewriteCond %{HTTP_HOST} ^www\\.example\\.com(?::[0-9]{1,5})?$ [NC]', $body );

		foreach ( explode( "\n", $body ) as $line ) {
			if ( ! str_starts_with( ltrim( $line ), 'RewriteRule' ) ) {
				continue;
			}

			self::assertStringNotContainsString( '%{HTTP_HOST}', $line, 'the host is matched, never used to build a path: ' . $line );
		}

		self::assertStringContainsString( 'static/example.com/$1/index-https.html', $body );
	}

	public function test_static_html_writes_one_rewrite_per_scheme_and_encoding(): void {
		$block = Rules::static_html( $this->enabled_static(), array( 'example.com' => 'example.com' ), BypassPolicy::defaults() );
		self::assertNotNull( $block );

		$body = implode( "\n", $block->lines() );

		self::assertSame( 8, substr_count( $body, 'RewriteRule' ), 'four variants (https/http × gzip/plain) × two rules each (home and nested)' );
		self::assertStringContainsString( 'index-https.html.gz', $body );
		self::assertStringContainsString( 'index-https.html [L]', $body );
		self::assertStringContainsString( 'index.html.gz', $body );
		self::assertStringContainsString( 'index.html [L]', $body );
		self::assertStringContainsString( 'RewriteCond %{HTTPS} =on', $body );
		self::assertStringContainsString( 'RewriteCond %{HTTPS} !=on', $body );

		$no_gzip = Rules::static_html( $this->enabled_static( false ), array( 'example.com' => 'example.com' ), BypassPolicy::defaults() );
		self::assertNotNull( $no_gzip );

		$plain = implode( "\n", $no_gzip->lines() );

		self::assertSame( 4, substr_count( $plain, 'RewriteRule' ), 'two variants × two rules each' );
		self::assertStringNotContainsString( '.gz', $plain );
		self::assertStringNotContainsString( 'Header merge Vary', $plain );
	}

	public function test_static_html_mirrors_the_dropin_bypass_conditions(): void {
		$block = Rules::static_html( $this->enabled_static(), $this->sites(), BypassPolicy::defaults() );
		self::assertNotNull( $block );

		$body = implode( "\n", $block->lines() );

		// Method, query string, cookies, private paths, traversal, Basic Auth, Accept.
		self::assertStringContainsString( 'RewriteCond %{REQUEST_METHOD} ^(GET|HEAD)$', $body );
		self::assertStringContainsString( 'RewriteCond %{QUERY_STRING} ^$', $body );

		foreach ( BypassPolicy::defaults()->cookies() as $cookie ) {
			self::assertStringContainsString( '%{HTTP_COOKIE} !' . $cookie, $body, 'bypass cookie missing from the rules: ' . $cookie );
		}

		foreach ( BypassPolicy::defaults()->paths() as $path ) {
			self::assertStringContainsString( 'RewriteCond %{REQUEST_URI} !^' . $path . '(?:/|$)', str_replace( '\\', '', $body ), 'bypass path missing: ' . $path );
		}

		self::assertStringContainsString( '!^/wp\\-login\\.php', $body, 'a dot in a bypass path is escaped, never a wildcard' );

		self::assertStringContainsString( 'RewriteCond %{REQUEST_URI} !^/wp-content', $body );
		self::assertStringContainsString( 'RewriteCond %{HTTP:Authorization} ^$', $body );
		self::assertStringContainsString( 'RewriteCond %{HTTP_ACCEPT} text/html', $body );
		self::assertStringContainsString( 'index-https.html.gz -f', $body, 'only an existing file is served' );
	}

	public function test_static_html_declares_vary_accept_encoding_when_precompressing(): void {
		$block = Rules::static_html( $this->enabled_static(), $this->sites(), BypassPolicy::defaults() );
		self::assertNotNull( $block );

		$body = implode( "\n", $block->lines() );

		self::assertStringContainsString( 'Header merge Vary "Accept-Encoding"', $body );
		self::assertStringContainsString( 'AddEncoding x-gzip .gz', $body );
	}

	public function test_static_html_honours_a_custom_cache_base_path(): void {
		$block = Rules::static_html(
			$this->enabled_static(),
			array( 'example.com' => 'example.com' ),
			BypassPolicy::defaults(),
			'/contenido/cache/we-cache/static'
		);

		self::assertNotNull( $block );
		self::assertStringContainsString( '/contenido/cache/we-cache/static/example.com/$1/index-https.html', implode( "\n", $block->lines() ) );
	}

	public function test_static_html_rejects_a_base_path_that_is_not_absolute(): void {
		self::assertNull(
			Rules::static_html( $this->enabled_static(), $this->sites(), BypassPolicy::defaults(), 'wp-content/cache/static' )
		);
		self::assertNull(
			Rules::static_html( $this->enabled_static(), $this->sites(), BypassPolicy::defaults(), '/wp-content/../../etc' )
		);
	}

	/**
	 * Every path exclusion ignores case (A1).
	 *
	 * WordPress resolves `/WP-ADMIN/` to the same screen as `/wp-admin/`, and the
	 * web server hands the path over exactly as it arrived. The engine already
	 * compares lower-cased segments (F6), so a case-sensitive `RewriteCond` here
	 * could serve a static copy of a URL the engine had refused to store.
	 */
	public function test_every_excluded_path_condition_ignores_case(): void {
		$block = Rules::static_html( $this->enabled_static(), $this->sites(), BypassPolicy::defaults() );
		self::assertNotNull( $block );

		$checked = array();

		foreach ( $block->lines() as $line ) {
			if ( ! str_starts_with( $line, 'RewriteCond %{REQUEST_URI} !^/' ) ) {
				continue;
			}

			self::assertStringEndsWith( ' [NC]', $line, 'a path exclusion that ignores case must say so: ' . $line );

			$checked[] = $line;
		}

		self::assertSame(
			count( BypassPolicy::defaults()->paths() ) + 1,
			count( array_unique( $checked ) ),
			'every bypass path and the wp-content guard were checked'
		);
	}

	public function test_bypass_policy_refuses_patterns_that_could_break_the_rules(): void {
		$this->expectException( \InvalidArgumentException::class );

		BypassPolicy::defaults()->with_cookies( array( 'wordpress_logged_in_|.*' ) );
	}

	public function test_bypass_policy_refuses_a_path_that_is_not_a_literal_path(): void {
		$this->expectException( \InvalidArgumentException::class );

		BypassPolicy::defaults()->with_paths( array( 'wp-admin' ) );
	}

	/**
	 * The rewrite has to compose the stored path with a real separator, and the
	 * home page has to have its own rule.
	 *
	 * Found on wp-env's Apache: the generated target was
	 * `…/static/example.com/index-https.html`, and in `.htaccess` the matched
	 * path has no leading slash (`productos`, not `/productos`), so the composed
	 * path was `static/example.comproductos/index-https.html`. The `-f` test never
	 * matched and every page kept being served by PHP, with `X-We-Cache: hit`.
	 */
	public function test_static_html_composes_the_path_with_a_separator_and_covers_the_home_page(): void {
		$block = Rules::static_html( $this->enabled_static( false ), array( 'example.com' => 'example.com' ), BypassPolicy::defaults() );
		self::assertNotNull( $block );

		$body = implode( "\n", $block->lines() );

		$prefix = '/wp-content/cache/we-cache/static/example.com';

		self::assertStringContainsString( 'RewriteRule ^$ ' . $prefix . '/index-https.html [L]', $body, 'the home page has its own rule' );
		self::assertStringContainsString( 'RewriteRule ^(.+?)/?$ ' . $prefix . '/$1/index-https.html [L]', $body );
		self::assertStringContainsString( 'RewriteCond %{DOCUMENT_ROOT}' . $prefix . '/$1/index-https.html -f', $body );

		foreach ( explode( "\n", $body ) as $line ) {
			if ( ! str_starts_with( ltrim( $line ), 'RewriteRule' ) ) {
				continue;
			}

			self::assertStringNotContainsString( 'example.com$1', $line, 'no separator between the host directory and the capture: ' . $line );
			self::assertStringNotContainsString( 'example.com//', $line, 'no doubled separator: ' . $line );
		}
	}
}
