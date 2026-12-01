<?php
/**
 * Activating the plugin installs the drop-in (T10/S13).
 *
 * The drop-in is the only file WordPress loads before plugins, so a plugin that
 * is activated with `WP_CACHE` already true but no `advanced-cache.php` is a
 * cache that never runs — and nothing in WordPress installs it, because the file
 * it would have to be is the one running it. Activation is the one moment the
 * operator asked for the plugin, so it is where the missing engine gets written.
 *
 * It installs the same template `wp we-cache enable` installs, and it never
 * replaces a drop-in another plugin owns.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Lifecycle;

use PHPUnit\Framework\TestCase;

final class ActivationDropinTest extends TestCase {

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

	private static function template(): string {
		return WE_CACHE_PLUGIN_DIR . 'drop-in/advanced-cache.php';
	}

	/**
	 * S13: activation with WP_CACHE already true and no drop-in installs it.
	 */
	public function test_activation_installs_a_missing_drop_in(): void {
		$this->harness = new LifecycleHarness( array( 'constants' => array( 'WP_CACHE' => true ) ) );

		$harness = $this->harness;

		$harness->write( $harness->abspath() . 'wp-config.php', "<?php\ndefine( 'WP_CACHE', true );\nrequire_once ABSPATH . 'wp-settings.php';\n" );
		$harness->mkdir( $harness->cache_root() );

		$result = $harness->run(
			<<<'PHP'
$before = \WeCache\Dropin::status();

\WeCache\Plugin::activate();

return array(
	'missing_before' => $before['exists'],
	'exists'         => \WeCache\Dropin::status()['exists'],
	'ours'           => \WeCache\Dropin::status()['ours'],
	'installed'      => (string) md5_file(WP_CONTENT_DIR . '/advanced-cache.php'),
);
PHP
		);

		$data = $result['data'];

		self::assertFalse( $data['missing_before'] );
		self::assertTrue( $data['exists'], 'activation installs the engine when it is missing' );
		self::assertTrue( $data['ours'] );
		self::assertSame( (string) md5_file( self::template() ), $data['installed'], 'the installed drop-in is the shipped template' );
	}

	/**
	 * S13/S14: a site that also lost its `WP_CACHE` line recovers both things from
	 * the same activation: the line is rewritten and the engine is installed.
	 */
	public function test_activation_repairs_wp_cache_and_installs_the_drop_in(): void {
		$this->harness = new LifecycleHarness();

		$harness = $this->harness;

		$harness->write( $harness->abspath() . 'wp-config.php', "<?php\ndefine( 'WP_CACHE', false );\nrequire_once ABSPATH . 'wp-settings.php';\n" );
		$harness->mkdir( $harness->cache_root() );

		$result = $harness->run(
			<<<'PHP'
\WeCache\Plugin::activate();

return array(
	'config'  => (string) file_get_contents(ABSPATH . 'wp-config.php'),
	'exists'  => \WeCache\Dropin::status()['exists'],
	'ours'    => \WeCache\Dropin::status()['ours'],
);
PHP
		);

		$data = $result['data'];

		self::assertStringContainsString( "define( 'WP_CACHE', true );", $data['config'] );
		self::assertStringNotContainsString( "define( 'WP_CACHE', false );", $data['config'] );
		self::assertTrue( $data['exists'], 'activation installs the engine it just made loadable' );
		self::assertTrue( $data['ours'] );
	}

	/**
	 * The previous ownership rule still holds on activation: a foreign drop-in is
	 * left exactly as it was.
	 */
	public function test_activation_never_replaces_a_foreign_drop_in(): void {
		$this->harness = new LifecycleHarness( array( 'constants' => array( 'WP_CACHE' => true ) ) );

		$harness = $this->harness;

		$harness->write( $harness->abspath() . 'wp-config.php', "<?php\ndefine( 'WP_CACHE', true );\nrequire_once ABSPATH . 'wp-settings.php';\n" );
		$harness->write( $harness->wp_content() . '/advanced-cache.php', self::FOREIGN_DROPIN );
		$harness->mkdir( $harness->cache_root() );

		$result = $harness->run(
			<<<'PHP'
\WeCache\Plugin::activate();

return array(
	'content' => (string) file_get_contents(WP_CONTENT_DIR . '/advanced-cache.php'),
	'ours'    => \WeCache\Dropin::status()['ours'],
);
PHP
		);

		self::assertSame( self::FOREIGN_DROPIN, $result['data']['content'], 'activation does not overwrite another plugin drop-in' );
		self::assertFalse( $result['data']['ours'] );
	}
}
