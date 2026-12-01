<?php
/**
 * Which cookies keep a visitor out of the cache, and which only split it (G3.7, M4, T3.10).
 *
 * Two different questions were answered by one hardcoded list: a cookie that
 * means "this visitor is private" (a logged-in session, a password-protected
 * post) must bypass the cache, while a cookie that means "this visitor is in
 * another state" (a currency, a country) must produce its own entry. The
 * WordPress session cookies can never be removed from the bypass list — that
 * would serve one visitor's admin bar to the world — and the consent banner's
 * cookie must not bypass anything: it is resolved by JavaScript on the stored
 * page.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\DropIn;

final class CookiePolicyTest extends DropInTestCase {

	private const OTHER_HTML = "<!doctype html>\n<html><head><title>Otra</title></head><body><h1>Otra</h1></body></html>\n";

	/**
	 * Every default bypass cookie keeps the request out of the cache.
	 *
	 * @dataProvider bypass_cookies
	 */
	public function test_a_private_cookie_bypasses_the_cache( string $cookie ): void {
		$this->harness->run( '/', array(), DropInState::HOME_HTML, 200, array(), array(), array(), array( $cookie => 'x' ) );

		self::assertSame( 'skipped: session-cookie', $this->harness->last_event() );
		self::assertSame( array(), $this->harness->page_files() );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function bypass_cookies(): array {
		return array(
			'logged in'      => array( 'wordpress_logged_in_5f1a2b' ),
			'secure auth'    => array( 'wordpress_sec_5f1a2b' ),
			'post password'  => array( 'wp-postpass_5f1a2b' ),
			'password reset' => array( 'wp-resetpass-5f1a2b' ),
			'comment author' => array( 'comment_author_5f1a2b' ),
			'woo cart'       => array( 'woocommerce_items_in_cart' ),
			'woo session'    => array( 'wp_woocommerce_session_5f1a2b' ),
			'edd session'    => array( 'edd_session_5f1a2b' ),
			// F4: the language lives in a cookie the theme reads before rendering, so
			// the engine's own defaults must not store a page for it.
			'polylang'       => array( 'pll_language' ),
			'wpml current'   => array( '_icl_current_language' ),
			'wpml admin'     => array( '_icl_current_admin_language_5f1a2b' ),
			'wpml js'        => array( '_icl_visitor_lang_js' ),
			'wpml'           => array( 'wpml_language' ),
		);
	}

	/**
	 * The WordPress session cookies bypass even when the panel list is emptied.
	 */
	public function test_the_wordpress_session_cookies_cannot_be_removed(): void {
		$this->harness->enable( array( 'bypass_cookies' => array() ) );

		$this->harness->run( '/', array(), DropInState::HOME_HTML, 200, array(), array(), array(), array( 'wordpress_logged_in_5f1a2b' => 'x' ) );

		self::assertSame( 'skipped: session-cookie', $this->harness->last_event() );
	}

	/**
	 * An operator cookie joins the bypass list.
	 */
	public function test_a_configured_cookie_bypasses_the_cache(): void {
		$this->harness->enable( array( 'bypass_cookies' => array( 'my_session' ) ) );

		$this->harness->run( '/', array(), DropInState::HOME_HTML, 200, array(), array(), array(), array( 'my_session' => 'x' ) );

		self::assertSame( 'skipped: session-cookie', $this->harness->last_event() );
	}

	/**
	 * The consent banner is resolved in the browser: it must work from cache.
	 */
	public function test_the_consent_cookie_does_not_bypass(): void {
		$this->harness->run( '/', array(), DropInState::HOME_HTML, 200, array(), array(), array(), array( 'wt_consent' => 'yes' ) );

		self::assertContains( 'stored', $this->harness->logged_events() );
		self::assertCount( 1, $this->harness->stored_pages() );
	}

	/**
	 * A cookie that varies the page produces one entry per value, and the raw
	 * value never reaches a file name.
	 */
	public function test_a_varying_cookie_produces_one_entry_per_value(): void {
		$this->harness->enable( array( 'vary_cookies' => array( 'currency' ) ) );

		$this->harness->run( '/', array(), self::OTHER_HTML, 200, array(), array(), array(), array( 'currency' => 'ARS' ) );
		$this->harness->run( '/', array(), DropInState::HOME_HTML, 200, array(), array(), array(), array( 'currency' => 'USD' ) );

		$pages = $this->harness->stored_pages();

		self::assertCount( 2, $pages, 'each cookie value needs its own entry' );

		$ars = $this->harness->run( '/', array(), self::OTHER_HTML, 200, array(), array(), array(), array( 'currency' => 'ARS' ) );

		self::assertSame( self::OTHER_HTML, $ars->stdout );
		self::assertSame( 'hit', $this->harness->last_event() );

		foreach ( $pages as $page ) {
			self::assertStringNotContainsString( 'ARS', $page );
			self::assertStringNotContainsString( 'USD', $page );
		}
	}

	/**
	 * Once a cookie varies the key, a visitor without it is a different variant.
	 */
	public function test_a_varying_cookie_separates_the_default_variant(): void {
		$this->harness->enable( array( 'vary_cookies' => array( 'currency' ) ) );

		$this->harness->run( '/', array(), DropInState::HOME_HTML );
		$this->harness->run( '/', array(), self::OTHER_HTML, 200, array(), array(), array(), array( 'currency' => 'USD' ) );

		self::assertCount( 2, $this->harness->stored_pages() );
		self::assertSame( DropInState::HOME_HTML, $this->harness->run( '/' )->stdout );
	}

	/**
	 * An empty vary list (the default) keys only by path and variant.
	 */
	public function test_no_cookie_varies_the_key_by_default(): void {
		$this->harness->run( '/', array(), DropInState::HOME_HTML, 200, array(), array(), array(), array( 'currency' => 'ARS' ) );
		$this->harness->run( '/', array(), self::OTHER_HTML, 200, array(), array(), array(), array( 'currency' => 'USD' ) );

		self::assertCount( 1, $this->harness->stored_pages() );
		self::assertSame( DropInState::HOME_HTML, $this->harness->run( '/' )->stdout );
	}
}
