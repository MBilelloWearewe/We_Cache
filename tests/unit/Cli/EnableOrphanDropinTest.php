<?php
/**
 * An empty advanced-cache.php is a file `enable` repairs, not one it reports as
 * installed (T15/V1, S13).
 *
 * S13 says `wp we-cache enable` installs the drop-in from the plugin template
 * when it is missing and then serves. The independent verification (L31) found
 * the repair keyed on the file existing rather than on the file being a working
 * drop-in: a 0-byte `advanced-cache.php` — the orphan a removed plugin leaves
 * behind — passed that check, so `enable` answered "Motor encendido" and exited
 * 0 while `status` kept answering not-serving. The operator was left in a loop
 * that no CLI command could break, although `Dropin::install()` and the
 * activation hook both already know how to replace an orphan.
 *
 * The rule: an orphan is treated like a missing file.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Cli;

use PHPUnit\Framework\TestCase;
use WeCache\Tests\Unit\Lifecycle\LifecycleHarness;

final class EnableOrphanDropinTest extends TestCase {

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
	 * V1/S13: `WP_CACHE` is true and an empty advanced-cache.php is in place.
	 * `enable` installs its own drop-in over the orphan and the site serves.
	 */
	public function test_enable_replaces_an_empty_orphan_drop_in_and_then_serves(): void {
		$this->harness = new LifecycleHarness( array( 'constants' => array( 'WP_CACHE' => true ) ) );

		$harness = $this->harness;

		$harness->write( $harness->abspath() . 'wp-config.php', "<?php\ndefine( 'WP_CACHE', true );\nrequire_once ABSPATH . 'wp-settings.php';\n" );
		$harness->write( $harness->wp_content() . '/advanced-cache.php', '' );
		$harness->mkdir( $harness->cache_root() );

		$result = $harness->run(
			<<<'PHP'
$before = \WeCache\Dropin::status();

\WeCache\Cli::enable();

$after = \WeCache\Dropin::status();

return array(
	'exists_before' => $before['exists'],
	'orphan_before' => $before['orphan'],
	'ours_before'   => $before['ours'],
	'errors'        => array_column(array_filter(\WP_CLI::$output, static fn(array $line): bool => 'error' === $line['type']), 'message'),
	'messages'      => array_column(\WP_CLI::$output, 'message'),
	'exit'          => $GLOBALS['we_cache_calls']['exit_code'] ?? 0,
	'halt'          => $GLOBALS['we_cache_calls']['halt'] ?? 0,
	'ours'          => $after['ours'],
	'installed'     => (string) md5_file(WP_CONTENT_DIR . '/advanced-cache.php'),
	'state'         => \WeCache\Admin::serving_state(),
);
PHP
		);

		$data = $result['data'];

		self::assertTrue( $data['exists_before'], 'the site really has an advanced-cache.php' );
		self::assertTrue( $data['orphan_before'], 'the file is the 0-byte orphan a removed plugin leaves' );
		self::assertFalse( $data['ours_before'], 'an empty file is not this plugin own drop-in' );
		self::assertSame( array(), $data['errors'], 'enable must not refuse for a file it can replace' );
		self::assertSame( 0, $data['exit'] );
		self::assertSame( 0, $data['halt'], 'the command exits zero' );
		self::assertStringContainsString( 'Motor encendido', implode( "\n", $data['messages'] ) );
		self::assertTrue( $data['ours'], 'the installed drop-in is recognised as this plugin own' );
		self::assertSame(
			(string) md5_file( self::template() ),
			$data['installed'],
			'the orphan is replaced by the bytes of the plugin template'
		);
		self::assertSame( 'serving', $data['state']['mode'], 'the repair ends in a serving cache, not in a loop' );
	}
}
