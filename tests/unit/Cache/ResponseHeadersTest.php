<?php
/**
 * Reading the headers of an HTTP response (G5.1, G2.6, G4.3).
 *
 * `wp_remote_retrieve_headers()` returns a case-insensitive dictionary, not an
 * array. Casting it to array gives `array( 'data' => array( … ) )`, so code that
 * did `(array) wp_remote_retrieve_headers()` read nothing at all — silently.
 *
 * That defect reached production: on a real site with SiteGround, with the
 * static-asset rules in place
 * and every real browser receiving `Cache-Control: public, max-age=10368000`, the
 * diagnostics answered `fail missing-cache-control` and the activation gate kept
 * the engine switched off. These cases pin the shape so it cannot come back.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Cache;

use PHPUnit\Framework\TestCase;
use WeCache\Response;

final class ResponseHeadersTest extends TestCase {

	/**
	 * A response whose headers are the object WordPress really returns.
	 *
	 * @param array<string, mixed> $headers Headers to wrap.
	 * @return array<string, mixed>
	 */
	private function response( array $headers ): array {
		return array(
			'response' => array( 'code' => 200 ),
			'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( $headers ),
		);
	}

	public function test_headers_are_read_out_of_the_case_insensitive_dictionary(): void {
		$headers = Response::headers( $this->response( array( 'Cache-Control' => 'public, max-age=10368000' ) ) );

		self::assertSame( array( 'cache-control' => 'public, max-age=10368000' ), $headers );
	}

	public function test_a_plain_array_response_is_still_understood(): void {
		$headers = Response::headers(
			array(
				'response' => array( 'code' => 200 ),
				'headers'  => array( 'Cache-Control' => 'public, max-age=1' ),
			)
		);

		self::assertSame( 'public, max-age=1', $headers['cache-control'] );
	}

	public function test_an_error_or_a_missing_response_yields_no_headers(): void {
		self::assertSame( array(), Response::headers( new \WP_Error( 'http_request_failed', 'timeout' ) ) );
		self::assertSame( array(), Response::headers( null ) );
		self::assertSame( array(), Response::headers( array() ) );
	}

	/**
	 * The cast that caused the live failure, kept as an executable reminder.
	 */
	public function test_casting_the_dictionary_to_array_loses_every_header(): void {
		$dictionary = new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array( 'Cache-Control' => 'public' ) );

		self::assertArrayNotHasKey( 'cache-control', (array) $dictionary );
		self::assertArrayHasKey( 'cache-control', Response::headers( array( 'headers' => $dictionary ) ) );
	}
}
