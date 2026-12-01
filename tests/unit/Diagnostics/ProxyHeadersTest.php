<?php
/**
 * The proxy row is read from the response headers of its own probe (T13/S16).
 *
 * Found live on staging (L27): with the SiteGround dynamic cache serving the pages
 * in front of the engine, `wp we-cache diagnose` printed
 *
 *     Cache de hosting o proxy delante del sitio    unknown    la petición de
 *     prueba recibió un desafío del hosting (HTTP 202)
 *
 * even though that same challenge response already carried `x-proxy-cache: HIT`.
 * The row threw the evidence away because the body was a challenge, so the one
 * layer that explains why the engine has zero hits was reported as unverifiable.
 *
 * The rule now: the headers of the response decide the row. A foreign cache
 * header warns and names the layer, whether or not the body is a challenge;
 * `unknown` is reserved for a probe that got no HTTP response at all.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Diagnostics;

use PHPUnit\Framework\TestCase;
use WeCache\Tests\Unit\Lifecycle\LifecycleHarness;

final class ProxyHeadersTest extends TestCase {

	private LifecycleHarness $harness;

	protected function tearDown(): void {
		if ( isset( $this->harness ) ) {
			$tmp = $this->harness->temp_dir();

			$this->harness->cleanup();

			self::assertDirectoryDoesNotExist( $tmp );
		}

		parent::tearDown();
	}

	/**
	 * Run `wp we-cache diagnose` and return the printed row for the proxy.
	 *
	 * @param array<string, mixed> $http Loopback responses available to the probe.
	 * @return array{row: string, status: string, value: string}
	 */
	private function proxy_row( array $http ): array {
		$this->harness = new LifecycleHarness( array( 'http' => $http ) );

		$result = $this->harness->run(
			<<<'PHP'
\WeCache\Cli::diagnose();

$row = '';

foreach ((array) \WP_CLI::$output as $line) {
	if (str_starts_with((string) $line['message'], 'Cache de hosting o proxy delante del sitio')) {
		$row = (string) $line['message'];
	}
}

return array(
	'row'    => $row,
	'report' => \WeCache\Diagnostics::collect()['proxy'],
);
PHP
		);

		return array(
			'row'    => (string) $result['data']['row'],
			'status' => (string) $result['data']['report']['status'],
			'value'  => (string) $result['data']['report']['value'],
		);
	}

	/**
	 * S16: a challenge whose headers already name a foreign cache is a warning that
	 * names the layer — not `unknown`.
	 */
	public function test_a_challenge_that_carries_proxy_headers_names_the_layer(): void {
		$row = $this->proxy_row(
			array(
				'https://example.com/' => array(
					'code'    => 202,
					'body'    => '<html><body>sgcaptcha — please wait</body></html>',
					'headers' => array(
						'x-proxy-cache' => 'HIT',
						'age'           => '37',
					),
				),
			)
		);

		self::assertSame( 'warn', $row['status'], 'a foreign cache serving the site is never reported as unverifiable' );
		self::assertStringContainsString( 'SiteGround', $row['value'], 'the row names the layer' );
		self::assertStringContainsString( 'x-proxy-cache: HIT', $row['value'], 'the row quotes the header it decided on' );
		self::assertStringContainsString( 'warn', $row['row'] );
		self::assertStringContainsString( 'SiteGround', $row['row'], 'the CLI line carries the layer too' );
	}

	/**
	 * S16: `unknown` is still the answer when the probe gets no HTTP response at
	 * all.
	 */
	public function test_no_http_response_at_all_is_unknown(): void {
		$row = $this->proxy_row( array() );

		self::assertSame( 'unknown', $row['status'] );
		self::assertStringContainsString( 'no se pudo comprobar', $row['value'] );
		self::assertStringContainsString( 'unknown', $row['row'] );
	}

	/**
	 * The previous behaviour of a plain response is unchanged: no cache headers, no
	 * layer, `ok`.
	 */
	public function test_a_response_without_cache_headers_is_ok(): void {
		$row = $this->proxy_row(
			array(
				'https://example.com/' => array(
					'code'    => 200,
					'body'    => '<html>home</html>',
					'headers' => array(
						'content-type' => 'text/html; charset=UTF-8',
					),
				),
			)
		);

		self::assertSame( 'ok', $row['status'] );
		self::assertStringContainsString( 'sin cabeceras de proxy', $row['value'] );
		self::assertStringContainsString( 'ok', $row['row'] );
	}
}
