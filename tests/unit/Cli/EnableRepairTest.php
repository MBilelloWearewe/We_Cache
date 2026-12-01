<?php
/**
 * `wp we-cache enable` repairs the site instead of refusing (T10/S13, T11/S14).
 *
 * Both defects were found live on the staging site (L27). The drop-in is the file WordPress
 * loads before any plugin, so nothing inside WordPress could reinstall it: when it
 * was missing, `enable` answered "1 requisito(s) sin cumplir (Drop-in
 * advanced-cache.php: no existe)" and the engine could not be recovered from the
 * CLI at all. And when another plugin rewrote `WP_CACHE` to `false` in
 * wp-config.php, `enable` died on the constant instead of putting the line back.
 *
 * The rule now: `enable` performs the two repairs it owns — install its own
 * drop-in from the template and rewrite the exact `WP_CACHE` line — and only then
 * asks the gate, which keeps judging what the plugin cannot repair. When
 * wp-config.php cannot be written the command fails, says why, and installs
 * nothing.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Cli;

use PHPUnit\Framework\TestCase;
use WeCache\Tests\Unit\Lifecycle\LifecycleHarness;

final class EnableRepairTest extends TestCase {

	private const OUR_DROPIN = "<?php\n/**\n * We Cache — advanced-cache.php drop-in.\n *\n * We Cache drop-in revision: 4\n *\n * @package WeCache\n */\n\nfinal class We_Cache_Engine {\n\tconst REVISION = 4;\n}\n";

	private const FOREIGN_DROPIN = "<?php\n/**\n * Plugin Name: WP Rocket\n *\n * advanced-cache.php for WP Rocket.\n */\n\nfunction rocket_serve_cached_page() {}\n";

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
	 * Absolute path of the drop-in template the plugin ships.
	 */
	private static function template(): string {
		return WE_CACHE_PLUGIN_DIR . 'drop-in/advanced-cache.php';
	}

	/**
	 * S13: with WP_CACHE already true and no advanced-cache.php, `enable` installs
	 * the shipped template and succeeds.
	 */
	public function test_enable_installs_the_missing_drop_in_and_then_serves(): void {
		$this->harness = new LifecycleHarness( array( 'constants' => array( 'WP_CACHE' => true ) ) );

		$harness = $this->harness;

		$harness->write( $harness->abspath() . 'wp-config.php', "<?php\ndefine( 'WP_CACHE', true );\nrequire_once ABSPATH . 'wp-settings.php';\n" );
		$harness->mkdir( $harness->cache_root() );

		$result = $harness->run(
			<<<'PHP'
$before = \WeCache\Dropin::status();

\WeCache\Cli::enable();

return array(
	'missing_before' => $before['exists'],
	'exit'           => $GLOBALS['we_cache_calls']['exit_code'] ?? 0,
	'errors'         => array_column(array_filter(\WP_CLI::$output, static fn(array $line): bool => 'error' === $line['type']), 'message'),
	'messages'       => array_column(\WP_CLI::$output, 'message'),
	'ours'           => \WeCache\Dropin::status()['ours'],
	'installed'      => (string) md5_file(WP_CONTENT_DIR . '/advanced-cache.php'),
	'enabled'        => \WeCache\Engine::is_enabled(),
);
PHP
		);

		$data = $result['data'];

		self::assertFalse( $data['missing_before'], 'the site really is missing the drop-in' );
		self::assertSame( array(), $data['errors'], 'enable must not refuse for a file it can install' );
		self::assertSame( 0, $data['exit'] );
		self::assertStringContainsString( 'Motor encendido', implode( "\n", $data['messages'] ) );
		self::assertTrue( $data['ours'], 'the installed drop-in is recognised as this plugin own' );
		self::assertSame(
			(string) md5_file( self::template() ),
			$data['installed'],
			'the installed drop-in must be the bytes of the plugin template'
		);
		self::assertTrue( $data['enabled'] );
	}

	/**
	 * S14: a `define( 'WP_CACHE', false );` line written by another plugin is taken
	 * back to true, with the rest of wp-config.php untouched byte for byte.
	 */
	public function test_enable_repairs_a_false_wp_cache_line_and_keeps_every_other_byte(): void {
		$this->harness = new LifecycleHarness();

		$harness = $this->harness;

		$original = "<?php\ndefine( 'DB_NAME', 'wp' );\ndefine( 'WP_CACHE', false );\ndefine( 'DB_HOST', 'localhost' );\nrequire_once ABSPATH . 'wp-settings.php';\n";
		$expected = "<?php\ndefine( 'DB_NAME', 'wp' );\ndefine( 'WP_CACHE', true ); // Added by We Cache\ndefine( 'DB_HOST', 'localhost' );\nrequire_once ABSPATH . 'wp-settings.php';\n";

		$harness->write( $harness->abspath() . 'wp-config.php', $original );
		$harness->mkdir( $harness->cache_root() );

		$result = $harness->run(
			<<<'PHP'
\WeCache\Cli::enable();

return array(
	'exit'      => $GLOBALS['we_cache_calls']['exit_code'] ?? 0,
	'messages'  => array_column(\WP_CLI::$output, 'message'),
	'config'    => (string) file_get_contents(ABSPATH . 'wp-config.php'),
	'leftovers' => array_values(array_map('basename', (array) glob(ABSPATH . 'wp-config*'))),
	'ours'      => \WeCache\Dropin::status()['ours'],
	'installed' => (string) md5_file(WP_CONTENT_DIR . '/advanced-cache.php'),
	'enabled'   => \WeCache\Engine::is_enabled(),
);
PHP
		);

		$data = $result['data'];

		self::assertSame( 0, $data['exit'] );
		self::assertStringContainsString( 'Motor encendido', implode( "\n", $data['messages'] ) );
		self::assertSame( $expected, $data['config'], 'only the WP_CACHE line changes' );
		self::assertSame( array( 'wp-config.php' ), $data['leftovers'], 'the backup taken for the write is not left behind' );
		self::assertTrue( $data['ours'], 'the repair is followed by the drop-in install' );
		self::assertSame( (string) md5_file( self::template() ), $data['installed'] );
		self::assertTrue( $data['enabled'] );
	}

	/**
	 * S14: when wp-config.php is not writable, `enable` fails with a specific
	 * message and a non-zero exit, and installs nothing.
	 */
	public function test_enable_fails_without_installing_the_drop_in_when_wp_config_is_not_writable(): void {
		$this->harness = new LifecycleHarness();

		$harness = $this->harness;

		$original = "<?php\ndefine( 'WP_CACHE', false );\nrequire_once ABSPATH . 'wp-settings.php';\n";

		$harness->write( $harness->abspath() . 'wp-config.php', $original );
		$harness->mkdir( $harness->cache_root() );
		$harness->set_flag( 'not_writable', array( $harness->abspath() . 'wp-config.php' ) );

		$result = $harness->run(
			<<<'PHP'
$error = '';

try {
	\WeCache\Cli::enable();
} catch (\RuntimeException $failure) {
	$error = $failure->getMessage();
}

return array(
	'error'   => $error,
	'exit'    => $GLOBALS['we_cache_calls']['exit_code'] ?? 0,
	'config'  => (string) file_get_contents(ABSPATH . 'wp-config.php'),
	'dropin'  => \WeCache\Dropin::status()['exists'],
	'enabled' => \WeCache\Engine::is_enabled(),
);
PHP
		);

		$data = $result['data'];

		self::assertStringContainsString( 'wp-config.php no es escribible', $data['error'], 'the refusal names the file it could not write' );
		self::assertSame( 1, $data['exit'], 'the failure exits non-zero' );
		self::assertSame( $original, $data['config'], 'nothing is written when the file cannot be written' );
		self::assertFalse( $data['dropin'], 'a failed WP_CACHE repair must not install the drop-in' );
		self::assertFalse( $data['enabled'] );
	}

	/**
	 * The previous behaviour of a clean site: `enable` writes the switch and does
	 * not touch a wp-config.php whose WP_CACHE line is already true and the
	 * operator's own.
	 */
	public function test_enable_leaves_an_operators_true_wp_cache_line_untouched(): void {
		$this->harness = new LifecycleHarness( array( 'constants' => array( 'WP_CACHE' => true ) ) );

		$harness = $this->harness;

		$original = "<?php\ndefine( 'WP_CACHE', true );\nrequire_once ABSPATH . 'wp-settings.php';\n";

		$harness->write( $harness->abspath() . 'wp-config.php', $original );
		$harness->write( $harness->wp_content() . '/advanced-cache.php', self::OUR_DROPIN );
		$harness->mkdir( $harness->cache_root() );

		$result = $harness->run(
			<<<'PHP'
\WeCache\Cli::enable();

return array(
	'exit'    => $GLOBALS['we_cache_calls']['exit_code'] ?? 0,
	'config'  => (string) file_get_contents(ABSPATH . 'wp-config.php'),
	'dropin'  => (string) md5_file(WP_CONTENT_DIR . '/advanced-cache.php'),
	'enabled' => \WeCache\Engine::is_enabled(),
);
PHP
		);

		$data = $result['data'];

		self::assertSame( 0, $data['exit'] );
		self::assertSame( $original, $data['config'], 'a true line the operator wrote stays as it is' );
		self::assertSame( md5( self::OUR_DROPIN ), $data['dropin'], 'an installed drop-in is not rewritten by enable' );
		self::assertTrue( $data['enabled'] );
	}

	/**
	 * The previous behaviour around ownership: a drop-in another plugin wrote is
	 * never replaced by `enable`.
	 *
	 * The exit code is 1 since T15/V4: `enable` reports success only when the
	 * resulting state is serving, and a foreign drop-in leaves the engine on and
	 * the cache not serving. The old assertion of 0 pinned the message that lied.
	 */
	public function test_enable_never_replaces_a_foreign_drop_in(): void {
		$this->harness = new LifecycleHarness( array( 'constants' => array( 'WP_CACHE' => true ) ) );

		$harness = $this->harness;

		$harness->write( $harness->abspath() . 'wp-config.php', "<?php\ndefine( 'WP_CACHE', true );\nrequire_once ABSPATH . 'wp-settings.php';\n" );
		$harness->write( $harness->wp_content() . '/advanced-cache.php', self::FOREIGN_DROPIN );
		$harness->mkdir( $harness->cache_root() );

		$result = $harness->run(
			<<<'PHP'
\WeCache\Cli::enable();

return array(
	'exit'    => $GLOBALS['we_cache_calls']['exit_code'] ?? 0,
	'halt'    => $GLOBALS['we_cache_calls']['halt'] ?? 0,
	'content' => (string) file_get_contents(WP_CONTENT_DIR . '/advanced-cache.php'),
	'ours'    => \WeCache\Dropin::status()['ours'],
	'owner'   => \WeCache\Dropin::status()['owner'],
);
PHP
		);

		$data = $result['data'];

		self::assertSame( 0, $data['exit'], 'enable itself did not fail' );
		self::assertSame( 1, $data['halt'], 'but the resulting state is not serving, so the command exits 1' );
		self::assertSame( self::FOREIGN_DROPIN, $data['content'], 'the foreign drop-in is not overwritten' );
		self::assertFalse( $data['ours'] );
		self::assertSame( 'WP Rocket', $data['owner'] );
	}

	/**
	 * V4/S17: `enable` says it serves only when it serves. With a foreign drop-in
	 * the engine is switched on and the cache is not serving, so the command has to
	 * warn with the state's own message and exit 1 instead of printing the success
	 * line the independent verification caught (L31/V4).
	 */
	public function test_enable_warns_with_the_state_message_and_exits_one_when_it_is_not_serving(): void {
		$this->harness = new LifecycleHarness( array( 'constants' => array( 'WP_CACHE' => true ) ) );

		$harness = $this->harness;

		$harness->write( $harness->abspath() . 'wp-config.php', "<?php\ndefine( 'WP_CACHE', true );\nrequire_once ABSPATH . 'wp-settings.php';\n" );
		$harness->write( $harness->wp_content() . '/advanced-cache.php', self::FOREIGN_DROPIN );
		$harness->mkdir( $harness->cache_root() );

		$result = $harness->run(
			<<<'PHP'
\WeCache\Cli::enable();

return array(
	'state'    => \WeCache\Admin::serving_state(),
	'output'   => \WP_CLI::$output,
	'halt'     => $GLOBALS['we_cache_calls']['halt'] ?? 0,
	'enabled'  => \WeCache\Engine::is_enabled(),
);
PHP
		);

		$data = $result['data'];

		$success = array_column( array_filter( $data['output'], static fn( array $line ): bool => 'success' === $line['type'] ), 'message' );
		$warning = array_column( array_filter( $data['output'], static fn( array $line ): bool => 'warning' === $line['type'] ), 'message' );

		self::assertTrue( $data['enabled'], 'the switch really is on, which is what made the old message plausible' );
		self::assertSame( 'not-serving', $data['state']['mode'] );
		self::assertSame( array(), $success, 'no success line while the cache is not serving' );
		self::assertCount( 1, $warning, 'the command warns instead' );
		self::assertStringContainsString( (string) $data['state']['message'], (string) $warning[0], 'the warning names the state message' );
		self::assertSame( 1, $data['halt'], 'and exits 1' );
	}
}
