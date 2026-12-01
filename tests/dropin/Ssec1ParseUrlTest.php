<?php
/**
 * S-SEC1 in one line: PHP reads `//x/` as an authority, not as a path.
 *
 * The audit reproduced the cache-poisoning bug by hand with exactly this call.
 * It is a permanent test because the bug lives in a PHP built-in, not in the
 * drop-in: any future canonicalisation that keeps handing raw URIs to
 * `parse_url()` gets the root path back and the bug returns.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\DropIn;

use PHPUnit\Framework\TestCase;

final class Ssec1ParseUrlTest extends TestCase {

	public function test_parse_url_of_a_protocol_relative_uri_returns_the_root_path(): void {
		self::assertSame( '/', parse_url( '//x/', PHP_URL_PATH ) );
		self::assertSame( '/', parse_url( '//terminos-de-uso/', PHP_URL_PATH ) );
	}

	public function test_parse_url_of_a_protocol_relative_uri_returns_a_host(): void {
		$parts = parse_url( '//terminos-de-uso/' );

		self::assertIsArray( $parts );
		self::assertSame( 'terminos-de-uso', $parts['host'] );
		self::assertSame( '/', $parts['path'] );
	}

	/**
	 * The same primitive seen from the other side: a backslash is a path
	 * separator for the browser and a plain character for parse_url().
	 */
	public function test_a_backslash_is_not_a_path_separator_for_parse_url(): void {
		self::assertSame( '/\wp-admin/', parse_url( '/\wp-admin/', PHP_URL_PATH ) );
	}
}
