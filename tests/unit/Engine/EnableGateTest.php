<?php
/**
 * The engine refuses to turn on over a red diagnostics (G2.7, A3, M11).
 *
 * The panel disables the button and the CLI asks first, but the class that
 * actually writes the switch is the one place a caller cannot get around: a
 * future REST endpoint, a `wp eval`, or a hook that enables the cache after a
 * restore all end in `Engine::enable()`. It therefore asks the same gate and
 * returns its error unchanged, so the reason the operator reads is the reason the
 * cache refused — one function, one message.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Engine;

use PHPUnit\Framework\TestCase;
use WeCache\Tests\Unit\Lifecycle\LifecycleHarness;

final class EnableGateTest extends TestCase {

	private ?LifecycleHarness $harness = null;

	protected function tearDown(): void {
		if ( null !== $this->harness ) {
			$tmp = $this->harness->temp_dir();

			$this->harness->cleanup();

			self::assertDirectoryDoesNotExist( $tmp );
		}

		parent::tearDown();
	}

	/**
	 * A site whose only problem is none: WP_CACHE taken, our drop-in installed.
	 */
	private function clean_site(): LifecycleHarness {
		$harness = new LifecycleHarness(
			array(
				'constants' => array( 'WP_CACHE' => true ),
			)
		);

		$harness->write(
			$harness->wp_content() . '/advanced-cache.php',
			"<?php\n/**\n * We Cache — advanced-cache.php drop-in.\n *\n * We Cache drop-in revision: 4\n *\n * @package WeCache\n */\n\nfinal class We_Cache_Engine {\n\tconst REVISION = 4;\n}\n"
		);

		$harness->write( $harness->abspath() . 'wp-config.php', "<?php\ndefine( 'WP_CACHE', true ); // Added by We Cache\nrequire_once ABSPATH . 'wp-settings.php';\n" );

		// An installed site: the cache root and its guards exist before anything is
		// enabled, which is what the diagnostics expect to find.
		$harness->mkdir( $harness->wp_content() . '/cache/we-cache' );

		$this->harness = $harness;

		return $harness;
	}

	/**
	 * A site that cannot be repaired stops the switch before anything is written.
	 *
	 * The fixture has no wp-config.php at all, which is the one WP_CACHE failure
	 * `enable` cannot fix by itself: since T11 it repairs the line before asking the
	 * gate, so the refusal is the specific message of that repair instead of the
	 * gate summary, and the drop-in is not installed on the way (S14).
	 */
	public function test_a_blocking_diagnostic_stops_the_engine(): void {
		$this->harness = new LifecycleHarness();

		$result = $this->harness->run(
			<<<'PHP'
$result = \WeCache\Engine::enable();
$gate   = \WeCache\Diagnostics::enable_gate();

return array(
	'gate_is_error'   => is_wp_error($gate),
	'is_error'        => is_wp_error($result),
	'code'            => is_wp_error($result) ? $result->get_error_code() : '',
	'message'         => is_wp_error($result) ? $result->get_error_message() : '',
	'enabled'         => \WeCache\Engine::is_enabled(),
	'active'          => \WeCache\RuntimeConfig::get('active', false),
	'config_exists'   => is_file(\WeCache\RuntimeConfig::file()),
	'dropin'          => \WeCache\Dropin::status()['exists'],
);
PHP
		);

		$data = $result['data'];

		self::assertTrue( $data['gate_is_error'], 'the site must be blocking for this case to mean anything' );
		self::assertTrue( $data['is_error'], 'a blocking diagnostics must never produce a switch' );
		self::assertSame( 'we_cache_no_config', $data['code'] );
		self::assertStringContainsString( 'wp-config.php', (string) $data['message'], 'the refusal names the file it could not repair' );
		self::assertFalse( $data['dropin'], 'a failed WP_CACHE repair does not install the drop-in' );
		self::assertFalse( $data['enabled'] );
		self::assertFalse( $data['active'], 'the switch is never written' );
	}

	/**
	 * PRESERVE: a requirement the plugin cannot repair still refuses with the gate
	 * error unchanged, so the reason is the same everywhere (G2.7).
	 */
	public function test_an_unrepairable_row_still_returns_the_gate_error_unchanged(): void {
		$harness = $this->clean_site();

		// SG Optimizer holding the file cache is text and a recommendation, never an
		// option this plugin changes (D9): it is the operator who has to switch it off.
		$harness->set_options( array( 'siteground_optimizer_file_caching' => 1 ) );

		$result = $harness->run(
			<<<'PHP'
$result = \WeCache\Engine::enable();
$gate   = \WeCache\Diagnostics::enable_gate();

return array(
	'gate'        => is_wp_error($gate) ? $gate->get_error_message() : '',
	'code'        => is_wp_error($result) ? $result->get_error_code() : '',
	'message'     => is_wp_error($result) ? $result->get_error_message() : '',
	'same'        => is_wp_error($gate) && is_wp_error($result) && $gate->get_error_message() === $result->get_error_message(),
	'active'      => \WeCache\RuntimeConfig::get('active', false),
);
PHP
		);

		$data = $result['data'];

		self::assertStringContainsString( 'No se puede activar el motor', (string) $data['gate'] );
		self::assertSame( 'we_cache_blocking_diagnostics', $data['code'] );
		self::assertSame( $data['gate'], $data['message'], 'the engine returns the gate error unchanged' );
		self::assertTrue( $data['same'] );
		self::assertFalse( $data['active'] );
	}

	/**
	 * With a clean report the engine turns on exactly as before.
	 */
	public function test_a_clean_site_turns_the_engine_on(): void {
		$harness = $this->clean_site();

		$result = $harness->run(
			<<<'PHP'
$root  = \WeCache\Engine::root();
$before = \WeCache\Diagnostics::enable_gate();
$result = \WeCache\Engine::enable();
$after  = \WeCache\Diagnostics::enable_gate();

return array(
	'blocked_before' => is_wp_error($before),
	'gate_after'     => null === $after,
	'result'         => true === $result,
	'enabled'        => \WeCache\Engine::is_enabled(),
	'active'         => \WeCache\RuntimeConfig::get('active', false),
	'hosts'          => (array) \WeCache\RuntimeConfig::get('hosts', array()),
	'root'           => is_dir($root),
	'index'          => is_file($root . '/index.php'),
	'htaccess'       => is_file($root . '/.htaccess'),
);
PHP
		);

		$data = $result['data'];

		self::assertTrue( $data['blocked_before'], 'the site really is missing its cache directory' );
		self::assertTrue( $data['result'], 'enable() repairs what it can and then turns on' );
		self::assertTrue( $data['gate_after'], 'after the repair nothing blocks' );
		self::assertTrue( $data['enabled'] );
		self::assertTrue( $data['active'] );
		self::assertContains( 'example.com', $data['hosts'], 'the ordinary work still happens' );
		self::assertTrue( $data['root'], 'the cache root exists afterwards' );
		self::assertTrue( $data['index'], 'and it is guarded before anything is stored' );
		self::assertTrue( $data['htaccess'], 'and it is guarded before anything is stored' );
	}

	/**
	 * A directory the plugin cannot create is a blocking row: the gate refuses and
	 * the switch is never written.
	 */
	public function test_a_cache_root_that_cannot_be_created_is_refused(): void {
		$harness = new LifecycleHarness(
			array(
				'constants' => array( 'WP_CACHE' => true ),
			)
		);

		$harness->write(
			$harness->wp_content() . '/advanced-cache.php',
			'<?php
/**
 * We Cache — advanced-cache.php drop-in.
 *
 * We Cache drop-in revision: 4
 *
 * @package WeCache
 */

final class We_Cache_Engine {
	const REVISION = 4;
}
'
		);

		$harness->write(
			$harness->abspath() . 'wp-config.php',
			"<?php
define( 'WP_CACHE', true ); // Added by We Cache
require_once ABSPATH . 'wp-settings.php';
"
		);

		// `wp-content/cache` is a file: the root cannot be created under it, which is
		// the one failure the plugin cannot repair.
		$harness->write( $harness->wp_content() . '/cache', 'not a directory' );

		$this->harness = $harness;

		$result = $harness->run(
			<<<'PHP'
$result = \WeCache\Engine::enable();

$report = \WeCache\Diagnostics::collect();

return array(
	'is_error' => is_wp_error($result),
	'code'     => is_wp_error($result) ? $result->get_error_code() : '',
	'active'   => \WeCache\RuntimeConfig::get('active', false),
	'guards'   => $report['guards']['status'] ?? '',
);
PHP
		);

		$data = $result['data'];

		self::assertTrue( $data['is_error'], 'a root that cannot be created must not switch the engine on' );
		self::assertSame( 'we_cache_blocking_diagnostics', $data['code'] );
		self::assertFalse( $data['active'] );
		self::assertSame( 'fail', $data['guards'] );
	}
}
