<?php
/**
 * The engine cannot be turned on over a red diagnostics (G2.7, A3, M11).
 *
 * In 0.3.0 the button was always there and `Engine::enable()` checked nothing:
 * the operator could switch on a cache that could not work (no `WP_CACHE`, no
 * writable directory, another drop-in, multisite) and the only signal was a
 * warning further up the page. The gate is one function that the panel and the
 * CLI both ask, so the refusal and the reason cannot disagree.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Lifecycle;

use PHPUnit\Framework\TestCase;

final class EnableGateTest extends TestCase {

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
	 * A site whose only problem is the one the test wants.
	 */
	private function clean_site(): LifecycleHarness {
		$this->harness = new LifecycleHarness(
			array(
				'constants' => array( 'WP_CACHE' => true ),
			)
		);

		$harness = $this->harness;

		$harness->write(
			$harness->wp_content() . '/advanced-cache.php',
			"<?php\n/**\n * We Cache — advanced-cache.php drop-in.\n *\n * We Cache drop-in revision: 4\n *\n * @package WeCache\n */\n\nfinal class We_Cache_Engine {\n\tconst REVISION = 4;\n}\n"
		);

		$harness->write( $harness->abspath() . 'wp-config.php', "<?php\ndefine( 'WP_CACHE', true ); // Added by We Cache\nrequire_once ABSPATH . 'wp-settings.php';\n" );

		return $harness;
	}

	public function test_with_a_clean_diagnostics_the_engine_turns_on(): void {
		$harness = $this->clean_site();

		$result = $harness->run(
			<<<'PHP'
\WeCache\Engine::enable();

return array(
	'gate'    => \WeCache\Diagnostics::enable_gate(),
	'enabled' => \WeCache\Engine::is_enabled(),
);
PHP
		);

		self::assertNull( $result['data']['gate'], 'a clean report does not block' );
		self::assertTrue( $result['data']['enabled'] );
	}

	public function test_a_blocking_row_refuses_the_switch_with_a_reason(): void {
		// No WP_CACHE in the running WordPress: the engine cannot work at all.
		$harness       = new LifecycleHarness();
		$this->harness = $harness;

		$result = $harness->run(
			<<<'PHP'
$gate = \WeCache\Diagnostics::enable_gate();
$cli  = '';

try {
	\WeCache\Cli::enable();
} catch (\RuntimeException $error) {
	$cli = $error->getMessage();
}

return array(
	'gate'    => is_wp_error($gate) ? $gate->get_error_message() : '',
	'cli'     => $cli,
	'enabled' => \WeCache\Engine::is_enabled(),
	'active'  => \WeCache\RuntimeConfig::get('active', false),
);
PHP
		);

		self::assertNotSame( '', (string) $result['data']['gate'] );
		self::assertStringContainsString( 'No se puede activar el motor', (string) $result['data']['gate'] );
		self::assertStringContainsString( 'wp-cli-error', (string) $result['data']['cli'] );
		self::assertFalse( $result['data']['enabled'], 'a refused enable never creates the switch' );
		self::assertFalse( $result['data']['active'] );
	}

	public function test_the_refusal_names_the_row_that_blocks(): void {
		$this->harness = new LifecycleHarness();

		$result = $this->harness->run(
			<<<'PHP'
$gate = \WeCache\Diagnostics::enable_gate();

return array('message' => is_wp_error($gate) ? $gate->get_error_message() : '');
PHP
		);

		self::assertStringContainsString( 'WP_CACHE', (string) $result['data']['message'] );
	}

	public function test_the_unknown_rows_do_not_block_by_themselves(): void {
		$this->harness = new LifecycleHarness(
			array(
				'constants' => array( 'WP_CACHE' => true ),
			)
		);

		$harness = $this->harness;

		$harness->write( $harness->abspath() . 'wp-config.php', "<?php\ndefine( 'WP_CACHE', true ); // Added by We Cache\nrequire_once ABSPATH . 'wp-settings.php';\n" );
		$harness->mkdir( $harness->cache_root() );
		$harness->write(
			$harness->wp_content() . '/advanced-cache.php',
			"<?php\n/**\n * We Cache — advanced-cache.php drop-in.\n *\n * We Cache drop-in revision: 4\n *\n * @package WeCache\n */\n\nfinal class We_Cache_Engine {\n\tconst REVISION = 4;\n}\n"
		);

		$result = $harness->run(
			<<<'PHP'
\WeCache\Guard::ensure_root();

$report = \WeCache\Diagnostics::collect();

return array(
	'unknown' => \WeCache\Admin::count_unknown($report),
	'gate'    => null === \WeCache\Diagnostics::enable_gate($report),
);
PHP
		);

		self::assertGreaterThan( 0, (int) $result['data']['unknown'], 'the proxy probe cannot be verified in this harness' );
		self::assertTrue( $result['data']['gate'], 'unknown is not blocking' );
	}
}
