<?php
/**
 * Host normalization (G5.2).
 *
 * The allow-list is built from `home_url()`/`site_url()` plus operator aliases,
 * and every value in it becomes a directory name and an Apache/nginx condition.
 * Normalization is therefore the only place where a raw header value is allowed
 * to change shape, and it only ever lowers the case, drops a numeric port and a
 * trailing dot, and refuses anything that is not a plain LDH host name.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Server;

use PHPUnit\Framework\TestCase;
use WeCache\Server\Host;

final class HostTest extends TestCase {

	public function test_normalizes_case_port_and_trailing_dot(): void {
		self::assertSame( 'example.com', Host::normalize( 'Example.COM' ) );
		self::assertSame( 'example.com', Host::normalize( 'example.com:8080' ) );
		self::assertSame( 'example.com', Host::normalize( 'example.com.' ) );
		self::assertSame( 'www.example.com', Host::normalize( ' www.example.com ' ) );
		self::assertSame( '127.0.0.1', Host::normalize( '127.0.0.1' ) );
	}

	public function test_refuses_values_that_could_be_a_path_or_a_pattern(): void {
		$invalid = array(
			'',
			'   ',
			'../example.com',
			'example.com/evil',
			'example.com:',
			'example.com:abc',
			'[::1]',
			'::1',
			'exa mple.com',
			'-example.com',
			'example..com',
			'example.com%00',
			'ñandú.com',
			'.example.com',
			str_repeat( 'a', 300 ) . '.com',
		);

		foreach ( $invalid as $host ) {
			self::assertNull( Host::normalize( $host ), 'accepted an unusable host: ' . $host );
		}
	}

	public function test_is_canonical_only_accepts_the_normalized_form(): void {
		self::assertTrue( Host::is_canonical( 'example.com' ) );
		self::assertTrue( Host::is_canonical( 'sub.example.com' ) );

		self::assertFalse( Host::is_canonical( 'Example.com' ) );
		self::assertFalse( Host::is_canonical( 'example.com:443' ) );
		self::assertFalse( Host::is_canonical( 'example.com.' ) );
	}
}
