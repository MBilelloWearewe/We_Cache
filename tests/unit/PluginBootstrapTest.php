<?php
/**
 * The plugin loads with nothing but WordPress function mocks.
 *
 * This is the harness proof for the unit suite: it fixes that every include of
 * 0.3.0 exists, that the files compile under the PHP that runs the suite, and
 * that loading the main file does not require a database.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;

final class PluginBootstrapTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		Functions\when( 'plugin_dir_path' )->justReturn( WE_CACHE_PLUGIN_DIR );
		Functions\when( 'plugin_dir_url' )->justReturn( 'https://example.test/wp-content/plugins/we-cache/' );
		Functions\when( 'register_activation_hook' )->justReturn( null );
		Functions\when( 'register_deactivation_hook' )->justReturn( null );
		Functions\when( 'add_action' )->justReturn( true );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_every_shipped_file_exists(): void {
		$files = array(
			'we-cache.php',
			'uninstall.php',
			'README.md',
			'includes/class-admin.php',
			'includes/class-config.php',
			'includes/class-diagnostics.php',
			'includes/class-dropin.php',
			'includes/class-engine.php',
			'includes/class-guard.php',
			'includes/class-log.php',
			'includes/class-options.php',
			'includes/class-purge.php',
			'includes/class-runtimeconfig.php',
			'includes/class-stats.php',
			'includes/class-paths.php',
			'includes/class-gc.php',
			'includes/class-upgrade.php',
			'includes/class-plugin.php',
			'includes/class-hosting-caches.php',
			'includes/class-preloader.php',
			'includes/class-cli.php',
		);

		foreach ( $files as $file ) {
			self::assertFileExists( WE_CACHE_PLUGIN_DIR . $file, 'missing shipped file: ' . $file );
		}

		self::assertFileExists( WE_CACHE_DROPIN_FILE, 'missing drop-in/advanced-cache.php' );
	}

	/**
	 * The engine ships inside the plugin as a template (G0.1, G1). Both copies
	 * must be the same bytes, or the drop-in the plugin installs is not the one
	 * the suite runs.
	 */
	public function test_the_shipped_drop_in_is_byte_identical(): void {
		self::assertSame(
			md5_file( WE_CACHE_DROPIN_FILE ),
			md5_file( WE_CACHE_PLUGIN_DIR . 'drop-in/advanced-cache.php' ),
			'plugin/drop-in/advanced-cache.php must mirror drop-in/advanced-cache.php'
		);
	}

	public function test_the_main_file_loads_and_declares_its_classes(): void {
		require_once WE_CACHE_PLUGIN_DIR . 'we-cache.php';

		self::assertSame( '1.0.1', WE_CACHE_VERSION );

		foreach (
			array(
				\WeCache\Admin::class,
				\WeCache\Config::class,
				\WeCache\Diagnostics::class,
				\WeCache\Dropin::class,
				\WeCache\Engine::class,
				\WeCache\Guard::class,
				\WeCache\Log::class,
				\WeCache\Options::class,
				\WeCache\Purge::class,
				\WeCache\RuntimeConfig::class,
				\WeCache\Stats::class,
				\WeCache\Paths::class,
				\WeCache\Gc::class,
				\WeCache\Upgrade::class,
				\WeCache\Plugin::class,
				\WeCache\HostingCaches::class,
				\WeCache\Preloader::class,
				\WeCache\Cli::class,
			) as $class
		) {
			self::assertTrue( class_exists( $class ), 'class not declared: ' . $class );
		}
	}
}
