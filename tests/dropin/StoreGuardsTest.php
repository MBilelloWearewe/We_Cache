<?php
/**
 * What the engine refuses to store once the response exists (G1.3, A1).
 *
 * `skip_reason()` runs before WordPress loads, so the checks it can make are the
 * ones visible that early. `DONOTCACHEPAGE` for a Divi page, a preview, a
 * password-protected post and the logged-in state only become known while the
 * theme renders, which is why they are checked again at store time. The
 * audit found `store_now()` ignoring every one of them.
 *
 * The store guards that already existed (status, cookies, private headers, size)
 * are pinned here too, so the new checks cannot replace them by accident.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\DropIn;

final class StoreGuardsTest extends HttpDropInTestCase {

	/**
	 * The Divi case: the theme defines the constant while rendering, after the
	 * engine already decided the request was eligible.
	 */
	public function test_donotcachepage_defined_while_rendering_blocks_the_store(): void {
		$run = $this->harness->run( '/', late_constants: array( 'DONOTCACHEPAGE' => true ) );

		self::assertSame( 200, $run->status, $run->stderr );
		self::assertSame( 'not-stored: donotcachepage', $this->harness->last_event() );
		self::assertSame( array(), $this->harness->stored_pages() );
	}

	/**
	 * PRESERVE: a constant defined before WordPress runs is still a skip, exactly
	 * as in 0.3.0.
	 */
	public function test_donotcachepage_defined_before_boot_is_a_skip(): void {
		$this->harness->run( '/', constants: array( 'DONOTCACHEPAGE' => true ) );

		self::assertSame( 'skipped: donotcachepage', $this->harness->last_event() );
		self::assertSame( array(), $this->harness->stored_pages() );
	}

	/**
	 * @dataProvider private_states
	 *
	 * @param array<string, mixed> $wp_state Stand-in WordPress state.
	 */
	public function test_private_visitor_states_are_not_stored( array $wp_state, string $reason ): void {
		$run = $this->harness->run( '/', wp_state: $wp_state );

		self::assertSame( 200, $run->status, $run->stderr );
		self::assertSame( 'not-stored: ' . $reason, $this->harness->last_event() );
		self::assertSame( array(), $this->harness->stored_pages() );
	}

	/**
	 * @return array<string, array{array<string, mixed>, string}>
	 */
	public static function private_states(): array {
		return array(
			'logged in'         => array( array( 'logged_in' => true ), 'logged-in' ),
			'preview'           => array( array( 'preview' => true ), 'preview' ),
			'password required' => array( array( 'password_required' => true ), 'password-required' ),
		);
	}

	/**
	 * Divi writes a sentinel file instead of defining the constant.
	 */
	public function test_the_divi_sentinel_blocks_the_store(): void {
		$dir = $this->harness->temp_dir() . '/wp-content/et-cache';

		if ( ! is_dir( $dir ) ) {
			mkdir( $dir, 0777, true );
		}

		file_put_contents( $dir . '/DONOTCACHEPAGE', '' );

		$this->harness->run( '/' );

		self::assertSame( 'not-stored: donotcachepage-divi', $this->harness->last_event() );
		self::assertSame( array(), $this->harness->stored_pages() );
	}

	/**
	 * PRESERVE: only a 200 is stored.
	 */
	public function test_a_non_200_response_is_not_stored(): void {
		$this->harness->run( '/no-existe/', status: 404 );

		self::assertSame( 'not-stored: status-404', $this->harness->last_event() );
		self::assertSame( array(), $this->harness->stored_pages() );
	}

	/**
	 * PRESERVE: a response that sets a cookie is per-visitor until proven otherwise.
	 */
	public function test_a_response_with_set_cookie_is_not_stored(): void {
		$this->harness->run( '/', response_headers: array( 'Set-Cookie: probe=1; path=/' ) );

		self::assertSame( 'not-stored: set-cookie', $this->harness->last_event() );
		self::assertSame( array(), $this->harness->stored_pages() );
	}

	/**
	 * PRESERVE: a private response is not a cacheable page.
	 */
	public function test_a_private_cache_control_response_is_not_stored(): void {
		$this->harness->run( '/', response_headers: array( 'Cache-Control: private, max-age=60' ) );

		self::assertSame( 'not-stored: private-headers', $this->harness->last_event() );
		self::assertSame( array(), $this->harness->stored_pages() );
	}

	/**
	 * PRESERVE: the 2 MB ceiling.
	 */
	public function test_an_oversized_page_is_not_stored(): void {
		$this->harness->run( '/', html: str_repeat( 'a', 2097153 ) );

		self::assertSame( 'not-stored: too-large', $this->harness->last_event() );
		self::assertSame( array(), $this->harness->stored_pages() );
	}

	/**
	 * PRESERVE: a plain anonymous 200 HTML page is stored, and its PHP-guarded
	 * copy exists on disk.
	 */
	public function test_a_plain_page_is_still_stored(): void {
		$run = $this->harness->run( '/' );

		self::assertSame( 200, $run->status, $run->stderr );
		self::assertSame( 'stored', $this->harness->last_event() );

		$page = $this->harness->single_stored_page();

		self::assertStringStartsWith( 'example.com/7/', $page );
		self::assertSame( DropInState::HOME_HTML, $this->harness->stored_body( $page ) );
	}
}
