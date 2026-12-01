<?php
/**
 * Diagnostics that do not lie (G2.6, Q1, Q3, T6.5).
 *
 * The exposure check asked the site for its own `config.php` and treated every
 * answer that was not a 200 with a body as "protected". SiteGround's antibot
 * answers `202` with a challenge page, so on the real site the check was
 * reporting OK for a request that never reached the file — the false OK the
 * audit called out.
 *
 * The rule now: a 200 with a body is a leak, a 401/403/404/empty body is
 * protection, and everything else (202, 429, 5xx, a challenge page, no answer)
 * is `unknown`, which never counts as approved.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Diagnostics;

use PHPUnit\Framework\TestCase;
use WeCache\Tests\Unit\Lifecycle\LifecycleHarness;

final class DiagnosticsTruthTest extends TestCase {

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
	 * @param array<string, mixed> $flags Stand-in state for the subprocess.
	 */
	private function harness( array $flags = array() ): LifecycleHarness {
		$this->harness = new LifecycleHarness( $flags );

		return $this->harness;
	}

	public function test_an_antibot_challenge_is_unknown_and_never_ok(): void {
		$this->harness();

		$result = $this->harness->run(
			<<<'PHP'
return array(
	'unknown'  => \WeCache\Diagnostics::verdict(202, '<html><body>sgcaptcha</body></html>'),
	'challenge'=> \WeCache\Diagnostics::looks_like_challenge('please solve the captcha'),
	'server'   => \WeCache\Diagnostics::verdict(503, 'Service Unavailable'),
	'none'     => \WeCache\Diagnostics::verdict(0, ''),
	'leak'     => \WeCache\Diagnostics::verdict(200, '<?php return array();'),
	'empty'    => \WeCache\Diagnostics::verdict(200, ''),
	'forbidden'=> \WeCache\Diagnostics::verdict(403, 'Forbidden'),
	'notfound' => \WeCache\Diagnostics::verdict(404, 'Not found'),
);
PHP
		);

		self::assertSame( 'unknown', $result['data']['unknown'] );
		self::assertTrue( $result['data']['challenge'] );
		self::assertSame( 'unknown', $result['data']['server'] );
		self::assertSame( 'unknown', $result['data']['none'] );
		self::assertSame( 'fail', $result['data']['leak'] );
		self::assertSame( 'ok', $result['data']['empty'] );
		self::assertSame( 'ok', $result['data']['forbidden'] );
		self::assertSame( 'ok', $result['data']['notfound'] );
	}

	public function test_the_exposure_row_reports_unknown_when_the_probe_is_challenged(): void {
		$url = 'https://example.com/wp-content/cache/we-cache/config.php';

		$harness = $this->harness(
			array(
				'http' => array(
					$url => array(
						'code' => 202,
						'body' => '<html>sg-captcha challenge</html>',
					),
				),
			)
		);

		$harness->write( $harness->cache_root() . '/config.php', "<?php\nreturn array('active' => false);\n" );

		$result = $harness->run(
			<<<'PHP'
$report = \WeCache\Diagnostics::collect();

return array(
	'status' => $report['exposure']['status'],
	'value'  => $report['exposure']['value'],
);
PHP
		);

		self::assertSame( 'unknown', $result['data']['status'] );
		self::assertStringNotContainsString( 'sin contenido', (string) $result['data']['value'] );
	}

	public function test_the_exposure_row_fails_when_the_file_is_served(): void {
		$url = 'https://example.com/wp-content/cache/we-cache/config.php';

		$harness = $this->harness(
			array(
				'http' => array(
					$url => array(
						'code' => 200,
						'body' => '<?php return array();',
					),
				),
			)
		);

		$harness->write( $harness->cache_root() . '/config.php', "<?php\nreturn array();\n" );

		$result = $harness->run( 'return \WeCache\Diagnostics::collect()["exposure"];' );

		self::assertSame( 'fail', $result['data']['status'] );
	}

	public function test_a_proxy_is_detected_from_the_loopback_headers(): void {
		$harness = $this->harness(
			array(
				'http' => array(
					'https://example.com/' => array(
						'code'    => 200,
						'body'    => '<html>home</html>',
						'headers' => array(
							'x-proxy-cache' => 'HIT',
							'age'           => '46023',
						),
					),
				),
			)
		);

		$result = $harness->run( 'return \WeCache\Diagnostics::collect()["proxy"];' );

		self::assertSame( 'warn', $result['data']['status'] );
		self::assertStringContainsString( 'x-proxy-cache', (string) $result['data']['value'] );
	}

	public function test_a_site_that_cannot_probe_itself_is_unknown_for_the_proxy(): void {
		$harness = $this->harness();

		$result = $harness->run( 'return \WeCache\Diagnostics::collect()["proxy"];' );

		self::assertSame( 'unknown', $result['data']['status'] );
	}

	public function test_unknown_rows_never_count_as_blocking_nor_as_approved(): void {
		$this->harness();

		$result = $this->harness->run(
			<<<'PHP'
$report = array(
	'a' => array('label' => 'x', 'value' => '1', 'status' => \WeCache\Diagnostics::STATUS_UNKNOWN, 'hint' => ''),
	'b' => array('label' => 'y', 'value' => '2', 'status' => \WeCache\Diagnostics::STATUS_FAIL, 'hint' => ''),
);

return array(
	'blocking' => \WeCache\Diagnostics::count_blocking($report),
	'labels'   => \WeCache\Diagnostics::blocking_labels($report),
	'gate'     => null !== \WeCache\Diagnostics::enable_gate($report),
);
PHP
		);

		self::assertSame( 1, $result['data']['blocking'] );
		self::assertCount( 1, $result['data']['labels'] );
		self::assertTrue( $result['data']['gate'] );
	}

	public function test_the_drop_in_revision_is_compared_with_the_plugin(): void {
		$harness = $this->harness();

		$harness->write(
			$harness->wp_content() . '/advanced-cache.php',
			"<?php\n/**\n * We Cache — advanced-cache.php drop-in.\n *\n * We Cache drop-in revision: 1\n *\n * @package WeCache\n */\n\nfinal class We_Cache_Engine {\n\tconst REVISION = 1;\n}\n"
		);

		$result = $harness->run(
			<<<'PHP'
$report = \WeCache\Diagnostics::collect();

return array(
	'dropin'  => $report['dropin']['status'],
	'version' => $report['dropin_version']['status'],
	'value'   => $report['dropin_version']['value'],
);
PHP
		);

		self::assertSame( 'ok', $result['data']['dropin'] );
		self::assertStringContainsString( 'instalado: 1', (string) $result['data']['value'] );
	}

	public function test_the_report_contains_the_new_checks(): void {
		$this->harness();

		$result = $this->harness->run( 'return array_keys(\WeCache\Diagnostics::collect());' );

		foreach ( array( 'siteground', 'proxy', 'dropin_version', 'disk_free', 'pages_writable', 'divi_options', 'http2' ) as $key ) {
			self::assertContains( $key, $result['data'], 'missing diagnostics row: ' . $key );
		}
	}

	/**
	 * Divi stores its settings as an array, which is what the live site has.
	 *
	 * The row cast the option to string to decide whether Divi was configured, so
	 * every `wp we-cache diagnose` and every activation on the site we measured
	 * printed
	 * `Warning: Array to string conversion` — a diagnostic that emits a PHP warning
	 * while telling the operator the truth is not a diagnostic. The row has to read
	 * the value it is given and still say what Divi has configured.
	 */
	public function test_the_divi_row_reads_an_array_option_without_a_php_warning(): void {
		$harness = $this->harness();

		$harness->set_options(
			array(
				'et_divi' => array( 'et_pb_static_css_file' => 'on' ),
			)
		);

		$result = $harness->run(
			<<<'PHP'
$warnings = array();

set_error_handler(
	static function (int $errno, string $message) use (&$warnings): bool {
		$warnings[] = $message;

		return true;
	}
);

$report = \WeCache\Diagnostics::collect();

restore_error_handler();

return array(
	'warnings' => $warnings,
	'status'   => $report['divi_options']['status'],
	'value'    => $report['divi_options']['value'],
);
PHP
		);

		self::assertSame( array(), $result['data']['warnings'], 'the diagnostics emitted a PHP warning: ' . implode( ' | ', (array) $result['data']['warnings'] ) );
		self::assertStringContainsString( 'et_pb_static_css_file: on', (string) $result['data']['value'] );
	}

	/**
	 * R2: the tree a store leaves behind has every guard the diagnostics look for.
	 *
	 * The engine guards the directory the page lands in. The plugin's list covers the
	 * root, `private/` and the first level of `pages/` — the host directory — which
	 * nobody wrote, so a site that was serving correctly reported `fail faltan 1:
	 * /pages/<host>` and the activation gate refused it.
	 */
	public function test_a_stored_page_leaves_no_cache_directory_unguarded(): void {
		$harness = $this->harness();

		$harness->write(
			$harness->cache_root() . '/config.php',
			"<?php\nreturn array('schema' => 2, 'active' => true, 'generation' => 3, 'hosts' => array('example.com'));\n"
		);

		$result = $harness->run(
			<<<'PHP'
// The tree one stored page leaves behind.
$root = \WeCache\Engine::root();
$dir  = $root . '/pages/example.com/3';

mkdir($dir, 0777, true);
file_put_contents($dir . '/0f0fa53f9bd86eadf919166e6d4fb36d4d.html.php', "<?php exit; ?>\n");

// The engine guards the generation directory; the plugin repairs every cache
// directory it knows about, the host directory included.
\WeCache\Guard::ensure($dir);
\WeCache\Guard::ensure_root();

$report = \WeCache\Diagnostics::collect();

return array(
	'missing' => \WeCache\Guard::missing($root),
	'status'  => $report['guards']['status'],
	'value'   => $report['guards']['value'],
);
PHP
		);

		self::assertSame( array(), $result['data']['missing'], 'no cache directory may be left without its guard' );
		self::assertSame( 'ok', $result['data']['status'], (string) $result['data']['value'] );
		self::assertStringContainsString( 'index.php + .htaccess', (string) $result['data']['value'] );
	}
}
