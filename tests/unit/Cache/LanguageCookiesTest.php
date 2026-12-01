<?php
/**
 * A multilingual site must not serve one language to everybody (F4).
 *
 * Two decisions share the key of a stored page: `bypass_cookies` (never serve a
 * visitor whose page differs) and `vary_cookies` (serve, but from an entry keyed
 * by that cookie's value). Both defaulted to "nothing about language", and the
 * language of the big multilingual plugins is a plain cookie:
 *
 * - Polylang: `pll_language`
 * - WPML: `_icl_current_language`, `_icl_current_admin_language_`,
 *   `_icl_visitor_lang_js`, `wpml_*`
 *
 * The theme picks the language from it before the page renders, so the first
 * visitor's language was stored and then served to everybody else. The prefixes are
 * therefore part of the default bypass list — documented, removable only where the
 * plugin allows it, and mirrored in the four copies the plugin keeps (engine,
 * panel, drop-in, server rules).
 *
 * The second half: `static/` cannot key anything, so serving HTML without PHP has
 * to be refused while the operator configured any `vary_cookies` at all.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Cache;

use PHPUnit\Framework\TestCase;
use WeCache\Admin\Schema;
use WeCache\Paths;
use WeCache\Server\BypassPolicy;
use WeCache\Server\StaticSettings;

require_once WE_CACHE_PLUGIN_DIR . 'includes/class-paths.php';

final class LanguageCookiesTest extends TestCase {

	/**
	 * The cookies the multilingual plugins really set.
	 *
	 * @return list<string>
	 */
	private static function language_cookies(): array {
		return array(
			'pll_language',
			'_icl_current_language',
			'_icl_current_admin_language_',
			'_icl_visitor_lang_js',
			'wpml_language',
		);
	}

	/**
	 * The engine's default list seeds every one of them (by exact name or prefix).
	 */
	public function test_the_default_bypass_list_covers_the_multilingual_plugins(): void {
		foreach ( self::language_cookies() as $cookie ) {
			$covered = false;

			foreach ( Paths::DEFAULT_BYPASS_COOKIES as $prefix ) {
				if ( str_starts_with( $cookie, $prefix ) ) {
					$covered = true;
					break;
				}
			}

			self::assertTrue(
				$covered,
				'a site with ' . $cookie . ' would otherwise serve the first visitor\'s language to everyone'
			);
		}
	}

	/**
	 * And the engine really bypasses them.
	 */
	public function test_a_language_cookie_bypasses_the_cache(): void {
		$config = array( 'hosts' => array( 'example.com' ) );

		foreach ( self::language_cookies() as $cookie ) {
			self::assertTrue(
				Paths::has_bypass_cookie( array( $cookie => 'en' ), $config ),
				$cookie . ' means this visitor may get a different page'
			);
		}
	}

	/**
	 * The panel's own copy of the defaults has to agree, or saving a tab would drop
	 * the prefixes silently.
	 */
	public function test_the_panel_defaults_match_the_engine(): void {
		self::assertSame( Paths::DEFAULT_BYPASS_COOKIES, Schema::DEFAULT_BYPASS_COOKIES );
	}

	/**
	 * The server rules bypass the same cookies before they answer without PHP.
	 */
	public function test_the_apache_rules_bypass_the_language_cookies(): void {
		$cookies = BypassPolicy::defaults()->cookies();

		foreach ( self::language_cookies() as $cookie ) {
			$matched = false;

			foreach ( $cookies as $prefix ) {
				if ( str_starts_with( $cookie, $prefix ) ) {
					$matched = true;
					break;
				}
			}

			self::assertTrue( $matched, 'the .htaccess rules must not serve a static copy to a ' . $cookie . ' visitor' );
		}
	}

	/**
	 * `static/` cannot key anything, so it is unusable while vary cookies exist.
	 */
	public function test_static_serving_is_refused_while_vary_cookies_are_configured(): void {
		$plain = StaticSettings::from_array(
			array(
				'enabled'     => '1',
				'precompress' => '1',
			)
		);

		self::assertTrue( $plain->serveable(), 'without vary cookies the copy is safe to serve' );

		$keyed = StaticSettings::from_array(
			array(
				'enabled'      => '1',
				'precompress'  => '1',
				'vary_cookies' => array( 'mi_idioma' ),
			)
		);

		self::assertFalse( $keyed->serveable(), 'a page keyed by a cookie cannot be served from one file per URL' );
	}

	/**
	 * The flag is derived, not stored: the option keeps its three keys.
	 */
	public function test_the_vary_flag_does_not_change_what_is_persisted(): void {
		$settings = StaticSettings::from_array(
			array(
				'enabled'      => '1',
				'vary_cookies' => array( 'mi_idioma' ),
			)
		);

		self::assertSame(
			array(
				'enabled'        => true,
				'precompress'    => true,
				'mobile_variant' => false,
			),
			$settings->to_array()
		);

		self::assertSame( array( 'enabled', 'precompress', 'mobile_variant' ), StaticSettings::KEYS );
	}
}
