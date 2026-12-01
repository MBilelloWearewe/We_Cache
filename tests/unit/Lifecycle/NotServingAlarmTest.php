<?php
/**
 * The "installed but not serving" alarm (G2.10, A3, T6.3/T6.6).
 *
 * A page cache that is installed and switched off looks exactly like one that
 * works: the plugin is active, `WP_CACHE` is defined and the drop-in is in
 * place. That was the state of the audited site during the whole review. The
 * alarm has to appear in
 * the panel, in Site Health and in the exit code of `wp we-cache status`, and it
 * has to be silent when the site is actually serving.
 *
 * The reverse case matters too: the switch says "on" and nothing is being
 * decided. The always-on counters are the signal that does not depend on the
 * debug log.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Lifecycle;

use PHPUnit\Framework\TestCase;

final class NotServingAlarmTest extends TestCase {

	private const OUR_DROPIN = "<?php\n/**\n * We Cache — advanced-cache.php drop-in.\n *\n * We Cache drop-in revision: 2\n *\n * @package WeCache\n */\n\nfinal class We_Cache_Engine {\n\tconst REVISION = 2;\n}\n";

	private LifecycleHarness $harness;

	protected function tearDown(): void {
		if ( isset( $this->harness ) ) {
			$tmp = $this->harness->temp_dir();

			$this->harness->cleanup();

			self::assertDirectoryDoesNotExist( $tmp );
		}

		parent::tearDown();
	}

	private function site( bool $enabled ): LifecycleHarness {
		$this->harness = new LifecycleHarness(
			array(
				'constants' => array( 'WP_CACHE' => true ),
			)
		);

		$harness = $this->harness;

		$harness->write( $harness->wp_content() . '/advanced-cache.php', self::OUR_DROPIN );
		$harness->write( $harness->abspath() . 'wp-config.php', "<?php\ndefine( 'WP_CACHE', true ); // Added by We Cache\nrequire_once ABSPATH . 'wp-settings.php';\n" );
		$harness->write(
			$harness->cache_root() . '/config.php',
			"<?php\nreturn array('schema' => 2, 'active' => " . ( $enabled ? 'true' : 'false' ) . ", 'generation' => 3);\n"
		);

		return $harness;
	}

	public function test_installed_and_switched_off_is_an_alarm_with_a_non_zero_exit(): void {
		$harness = $this->site( false );

		$harness->write(
			$harness->cache_root() . '/private/stats.php',
			"<?php exit; ?>\n{\"since\":1700000000,\"generation\":3,\"hit\":0,\"miss\":0,\"stored\":0,\"bypass\":{}}"
		);

		$result = $harness->run(
			<<<'PHP'
$state = \WeCache\Admin::serving_state();

\WeCache\Cli::status();

return array(
	'state'  => $state,
	'halt'   => $GLOBALS['we_cache_calls']['halt'] ?? 0,
	'output' => \WP_CLI::$output,
);
PHP
		);

		self::assertSame( 'log-only', $result['data']['state']['mode'] );
		self::assertTrue( $result['data']['state']['alarm'] );
		self::assertSame( 1, $result['data']['halt'] );
		self::assertStringContainsString( 'solo-log', (string) $result['data']['output'][0]['message'] );
	}

	public function test_serving_is_silent_and_exits_zero(): void {
		$harness = $this->site( true );

		$harness->write(
			$harness->cache_root() . '/private/stats.php',
			"<?php exit; ?>\n{\"since\":1700000000,\"generation\":3,\"hit\":7,\"miss\":3,\"stored\":3,\"bypass\":{}}"
		);

		$result = $harness->run(
			<<<'PHP'
$state = \WeCache\Admin::serving_state();

\WeCache\Cli::status();

return array(
	'state' => $state,
	'halt'  => $GLOBALS['we_cache_calls']['halt'] ?? 0,
);
PHP
		);

		self::assertSame( 'serving', $result['data']['state']['mode'] );
		self::assertFalse( $result['data']['state']['alarm'] );
		self::assertSame( 0, $result['data']['halt'] );
	}

	public function test_switched_on_without_a_single_decision_is_a_stall(): void {
		$harness = $this->site( true );

		$harness->write(
			$harness->cache_root() . '/private/stats.php',
			"<?php exit; ?>\n{\"since\":" . ( time() - 7200 ) . ',"generation":3,"hit":0,"miss":0,"stored":0,"bypass":{}}'
		);

		$result = $harness->run( 'return \WeCache\Admin::serving_state();' );

		self::assertSame( 'stalled', $result['data']['mode'] );
		self::assertTrue( $result['data']['alarm'] );
	}

	public function test_recent_traffic_of_only_bypasses_is_not_a_stall(): void {
		$harness = $this->site( true );

		$harness->write(
			$harness->cache_root() . '/private/stats.php',
			"<?php exit; ?>\n{\"since\":1700000000,\"generation\":3,\"hit\":0,\"miss\":0,\"stored\":0,\"bypass\":{\"query-string\":4}}"
		);

		$result = $harness->run( 'return \WeCache\Admin::serving_state();' );

		self::assertSame( 'serving', $result['data']['mode'] );
	}

	public function test_site_health_reports_the_same_verdict(): void {
		$harness = $this->site( false );

		$result = $harness->run(
			<<<'PHP'
return array(
	'registered' => array_keys(\WeCache\Admin::register_site_health_test(array('direct' => array()))['direct']),
	'test'       => \WeCache\Admin::site_health_serving(),
);
PHP
		);

		self::assertContains( 'we_cache_serving', $result['data']['registered'] );
		self::assertSame( 'recommended', $result['data']['test']['status'] );
	}

	public function test_the_cli_status_json_is_valid_and_says_the_mode(): void {
		$harness = $this->site( false );

		$result = $harness->run(
			<<<'PHP'
\WeCache\Cli::status(array(), array('format' => 'json'));

return array('output' => \WP_CLI::$output, 'halt' => $GLOBALS['we_cache_calls']['halt'] ?? 0);
PHP
		);

		$payload = json_decode( (string) $result['data']['output'][0]['message'], true );

		self::assertIsArray( $payload );
		self::assertSame( 'log-only', $payload['mode'] );
		self::assertFalse( $payload['enabled'] );
		self::assertArrayHasKey( 'version', $payload['dropin'] );
		self::assertSame( 1, $result['data']['halt'] );
	}
}
