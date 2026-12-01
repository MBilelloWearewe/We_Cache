<?php
/**
 * The engine never stores a response it cannot type (G1.6, S-SEC5).
 *
 * PHP's CLI SAPI has no response headers at all, which is exactly the state of
 * a response that arrives without a `Content-Type`. 0.3.0 stored it and later
 * served it as `text/html; charset=UTF-8`; from G1.6 on this is
 * `not-stored: content-type`.
 *
 * The rest of the stored shape (sidecar, temporary root) is pinned here too,
 * because the store path is what changed.
 *
 * @package WeCache\Tests
 *
 * @changes-in G1.6
 */

declare(strict_types=1);

namespace WeCache\Tests\DropIn;

final class StoreCharacterisationTest extends CliDropInTestCase {

	/**
	 * The inverted 0.3.0 characterisation: a response with no Content-Type is not
	 * a page.
	 */
	public function test_a_response_without_a_content_type_is_not_stored(): void {
		$run = $this->harness->run( '/sin-content-type/' );

		self::assertSame( 0, $run->exit_code, $run->stderr );
		self::assertSame( 'not-stored: content-type', $this->harness->last_event() );
		self::assertSame( array(), $this->harness->stored_pages() );
	}

	/**
	 * The harness never writes into a real `wp-content`: the drop-in's root comes
	 * from its own directory, which is the temporary tree. `WP_CONTENT_DIR` is
	 * forwarded but does not create anything.
	 */
	public function test_harness_root_is_temporary(): void {
		$this->harness->run( '/' );

		$temp = str_replace( '\\', '/', sys_get_temp_dir() );

		self::assertStringStartsWith( $temp . '/', $this->harness->root() );
		self::assertStringNotContainsString( '/wp-content/', $this->harness->root() );
		self::assertDirectoryDoesNotExist( $this->harness->temp_dir() . '/wp-content' );
	}
}
