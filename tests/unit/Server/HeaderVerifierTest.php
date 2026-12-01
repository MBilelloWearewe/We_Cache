<?php
/**
 * The loopback header verifier (G5.1).
 *
 * The diagnostics ask the site for one of its own static files and read the
 * response. That response can be a firewall challenge, a redirect to a CDN, a
 * hotlink refusal or a 5xx: none of those prove anything, so the verifier must
 * answer `unknown` for them. `ok` is only ever produced from a real 2xx that
 * carries a qualifying `Cache-Control`.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Server;

use PHPUnit\Framework\TestCase;
use WeCache\Server\HeaderVerifier;
use WeCache\Server\Settings;
use WeCache\Server\Verdict;

final class HeaderVerifierTest extends TestCase {

	private function settings( bool $compression = true ): Settings {
		return Settings::from_array(
			array(
				'enabled'     => '1',
				'compression' => $compression ? '1' : '0',
			)
		);
	}

	/**
	 * @param array<string, mixed> $headers
	 */
	private function verify( string $type, int $status, array $headers, ?Settings $settings = null ): Verdict {
		return HeaderVerifier::verify( $type, $status, $headers, $settings ?? $this->settings() );
	}

	/**
	 * @return array<string, string>
	 */
	private function cached( string $cache_control = 'public, max-age=10368000' ): array {
		return array( 'cache-control' => $cache_control );
	}

	public function test_a_challenge_a_refusal_or_a_transport_failure_is_unknown_and_never_ok(): void {
		$cases = array(
			0   => 'transport-error',
			202 => 'challenge',
			401 => 'refused',
			403 => 'refused',
			404 => 'not-found',
			409 => 'unexpected-status',
			429 => 'refused',
			301 => 'redirect',
			302 => 'redirect',
			500 => 'server-error',
			503 => 'server-error',
		);

		foreach ( $cases as $status => $reason ) {
			foreach ( array( HeaderVerifier::IMAGE, HeaderVerifier::STYLESHEET, HeaderVerifier::DOCUMENT ) as $type ) {
				$verdict = $this->verify( $type, $status, $this->cached() );

				self::assertSame( Verdict::UNKNOWN, $verdict->status(), 'status ' . $status . ' on ' . $type . ' must not be a verdict' );
				self::assertSame( $reason, $verdict->reason() );
				self::assertFalse( $verdict->is_ok() );
				self::assertNotSame( '', $verdict->detail(), 'an unknown verdict has to say what happened' );
			}
		}
	}

	public function test_a_200_with_a_qualifying_cache_control_is_ok(): void {
		$verdict = $this->verify( HeaderVerifier::IMAGE, 200, $this->cached() );

		self::assertSame( Verdict::OK, $verdict->status() );
		self::assertSame( 'cached', $verdict->reason() );
		self::assertTrue( $verdict->is_ok() );
	}

	public function test_headers_are_read_case_insensitively_and_from_list_values(): void {
		$verdict = $this->verify(
			HeaderVerifier::STYLESHEET,
			200,
			array(
				'CACHE-CONTROL'    => array( 'public, max-age=31536000' ),
				'Content-Encoding' => 'br',
			)
		);

		self::assertSame( Verdict::OK, $verdict->status() );
	}

	public function test_a_200_without_cache_control_fails(): void {
		$verdict = $this->verify( HeaderVerifier::IMAGE, 200, array( 'content-type' => 'image/jpeg' ) );

		self::assertSame( Verdict::FAIL, $verdict->status() );
		self::assertSame( 'missing-cache-control', $verdict->reason() );
	}

	public function test_private_or_no_store_fails(): void {
		$verdict = $this->verify( HeaderVerifier::IMAGE, 200, $this->cached( 'private, max-age=31536000' ) );

		self::assertSame( Verdict::FAIL, $verdict->status() );
		self::assertSame( 'private-or-no-store', $verdict->reason() );

		$verdict = $this->verify( HeaderVerifier::IMAGE, 200, $this->cached( 'no-store' ) );

		self::assertSame( Verdict::FAIL, $verdict->status() );
		self::assertSame( 'private-or-no-store', $verdict->reason() );
	}

	public function test_a_max_age_below_the_configured_value_fails(): void {
		$verdict = $this->verify( HeaderVerifier::IMAGE, 200, $this->cached( 'public, max-age=3600' ) );

		self::assertSame( Verdict::FAIL, $verdict->status() );
		self::assertSame( 'max-age-below-minimum', $verdict->reason() );
	}

	public function test_a_malformed_max_age_counts_as_missing(): void {
		$verdict = $this->verify( HeaderVerifier::IMAGE, 200, $this->cached( 'public, max-age=abc' ) );

		self::assertSame( Verdict::FAIL, $verdict->status() );
		self::assertSame( 'missing-max-age', $verdict->reason() );
	}

	public function test_a_max_age_above_the_policy_ceiling_only_warns(): void {
		$verdict = $this->verify( HeaderVerifier::IMAGE, 200, $this->cached( 'public, max-age=99999999' ) );

		self::assertSame( Verdict::WARN, $verdict->status() );
		self::assertSame( 'max-age-above-expected', $verdict->reason() );
		self::assertFalse( $verdict->is_ok() );
	}

	public function test_missing_public_only_warns(): void {
		$verdict = $this->verify( HeaderVerifier::IMAGE, 200, $this->cached( 'max-age=10368000' ) );

		self::assertSame( Verdict::WARN, $verdict->status() );
		self::assertSame( 'not-public', $verdict->reason() );
	}

	public function test_an_uncompressed_script_warns_while_compression_is_on(): void {
		$verdict = $this->verify( HeaderVerifier::SCRIPT, 200, $this->cached( 'public, max-age=31536000' ) );

		self::assertSame( Verdict::WARN, $verdict->status() );
		self::assertSame( 'not-compressed', $verdict->reason() );

		$compressed = $this->verify(
			HeaderVerifier::SCRIPT,
			200,
			array(
				'cache-control'    => 'public, max-age=31536000',
				'content-encoding' => 'br',
			)
		);

		self::assertSame( Verdict::OK, $compressed->status() );
	}

	public function test_compression_is_not_expected_when_the_option_is_off(): void {
		$verdict = $this->verify( HeaderVerifier::SCRIPT, 200, $this->cached( 'public, max-age=31536000' ), $this->settings( false ) );

		self::assertSame( Verdict::OK, $verdict->status() );
	}

	public function test_images_and_fonts_are_not_expected_to_be_compressed(): void {
		self::assertSame( Verdict::OK, $this->verify( HeaderVerifier::IMAGE, 200, $this->cached() )->status() );
		self::assertSame( Verdict::OK, $this->verify( HeaderVerifier::FONT, 200, $this->cached() )->status() );
	}

	public function test_html_that_is_publicly_cacheable_fails(): void {
		$verdict = $this->verify( HeaderVerifier::DOCUMENT, 200, $this->cached( 'public, max-age=31536000' ) );

		self::assertSame( Verdict::FAIL, $verdict->status() );
		self::assertSame( 'html-cacheable', $verdict->reason() );
	}

	public function test_html_that_is_not_cached_is_ok(): void {
		$verdict = $this->verify(
			HeaderVerifier::DOCUMENT,
			200,
			array(
				'cache-control' => 'no-cache, must-revalidate',
				'vary'          => 'Accept-Encoding',
			)
		);

		self::assertSame( Verdict::OK, $verdict->status() );
		self::assertSame( 'document-not-cached', $verdict->reason() );

		$zero = $this->verify(
			HeaderVerifier::DOCUMENT,
			200,
			array(
				'cache-control' => 'public, max-age=0, must-revalidate',
				'vary'          => 'Accept-Encoding, Cookie',
			)
		);

		self::assertSame( Verdict::OK, $zero->status() );
	}

	public function test_html_without_vary_warns_when_a_gzip_copy_may_be_served(): void {
		$verdict = $this->verify( HeaderVerifier::DOCUMENT, 200, array( 'cache-control' => 'no-cache' ) );

		self::assertSame( Verdict::WARN, $verdict->status() );
		self::assertSame( 'missing-vary', $verdict->reason() );
	}

	public function test_html_vary_is_only_required_when_a_compressed_copy_may_be_served(): void {
		$verdict = HeaderVerifier::verify(
			HeaderVerifier::DOCUMENT,
			200,
			array( 'cache-control' => 'no-cache' ),
			$this->settings(),
			false
		);

		self::assertSame( Verdict::OK, $verdict->status() );
		self::assertSame( 'document-not-cached', $verdict->reason() );
	}

	public function test_html_without_cache_control_fails(): void {
		$verdict = $this->verify( HeaderVerifier::DOCUMENT, 200, array( 'content-type' => 'text/html; charset=UTF-8' ) );

		self::assertSame( Verdict::FAIL, $verdict->status() );
		self::assertSame( 'missing-cache-control', $verdict->reason() );
	}

	public function test_an_unsupported_asset_type_is_unknown(): void {
		$verdict = $this->verify( 'video', 200, $this->cached() );

		self::assertSame( Verdict::UNKNOWN, $verdict->status() );
		self::assertSame( 'unsupported-type', $verdict->reason() );
	}

	public function test_a_304_is_evaluated_like_a_200(): void {
		$verdict = $this->verify( HeaderVerifier::IMAGE, 304, $this->cached() );

		self::assertSame( Verdict::OK, $verdict->status() );
	}

	public function test_a_verdict_serialises_for_the_diagnostics_table(): void {
		$array = $this->verify( HeaderVerifier::IMAGE, 200, $this->cached() )->to_array();

		self::assertSame(
			array(
				'status' => Verdict::OK,
				'reason' => 'cached',
				'detail' => $array['detail'],
			),
			$array
		);
		self::assertNotSame( '', $array['detail'] );
	}
}
