<?php
/**
 * Complete uninstall (G2.4, T2.5, Bajo 8, decision L10).
 *
 * An uninstalled plugin must leave nothing behind that could be served, purged
 * or confused with another plugin's data — and must never take another plugin's
 * data with it. The 0.3.0 field `delete_option( 'we_cache_settings' )` was dead
 * code (the settings live in files) while the real artifacts stayed on disk.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Lifecycle;

use PHPUnit\Framework\TestCase;

final class UninstallTest extends TestCase {

	private const OUR_DROPIN = "<?php\n/**\n * We Cache — advanced-cache.php drop-in.\n *\n * We Cache drop-in revision: 2\n *\n * @package WeCache\n */\n\nfinal class We_Cache_Engine {\n\tconst REVISION = 2;\n}\n";

	private const FOREIGN_DROPIN = "<?php\n/**\n * WP Rocket advanced-cache.php\n */\n";

	private LifecycleHarness $harness;

	protected function tearDown(): void {
		if ( isset( $this->harness ) ) {
			$tmp = $this->harness->temp_dir();

			$this->harness->cleanup();

			self::assertDirectoryDoesNotExist( $tmp );
		}

		parent::tearDown();
	}

	private function seed(): LifecycleHarness {
		$this->harness = new LifecycleHarness();

		$harness = $this->harness;

		$harness->write( $harness->wp_content() . '/advanced-cache.php', self::OUR_DROPIN );
		$harness->write( $harness->cache_root() . '/config.php', "<?php\nreturn array('schema' => 2, 'active' => true);\n" );
		$harness->write( $harness->cache_root() . '/private/stats.php', "<?php exit; ?>\n{\"hit\":1}" );
		$harness->write( $harness->cache_root() . '/private/log-0123456789abcdef.php', "<?php exit; ?>\n" );
		$harness->write( $harness->cache_root() . '/pages/example.com/3/abc.php', "<?php exit; ?>\n" );
		$harness->write( $harness->wp_content() . '/cache/we-cache-assets/app.css', "body{color:red}\n" );
		$harness->write( $harness->wp_content() . '/cache/yogi/generation.txt', "1\n" );
		$harness->write( $harness->wp_content() . '/et-cache/globalpreset_2_0.css', "body{}\n" );
		$harness->write( $harness->abspath() . 'wp-config.php-backup', "legacy\n" );
		$harness->write( $harness->abspath() . 'wp-config.php.we-cache-backup-20261130120000', "legacy\n" );
		$harness->write( $harness->abspath() . 'wp-config.php', "<?php\ndefine( 'WP_CACHE', true ); // Added by We Cache\nrequire_once ABSPATH . 'wp-settings.php';\n" );

		$harness->set_options(
			array(
				'we_cache_settings'         => array( 'legacy' => true ),
				'we_cache_wp_cache_added'   => 1,
				'unrelated_plugin_settings' => 'keep me',
			)
		);

		return $harness;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function uninstall( LifecycleHarness $harness ): array {
		$result = $harness->run(
			<<<'PHP'
if (!defined('WP_UNINSTALL_PLUGIN')) {
	define('WP_UNINSTALL_PLUGIN', true);
}

wp_schedule_event(time() + 60, 'hourly', 'we_cache_gc');
wp_schedule_event(time() + 60, 'whatever', 'we_cache_preload');

include WE_CACHE_DIR . 'uninstall.php';

return array(
	'config_after' => (string) @file_get_contents(ABSPATH . 'wp-config.php'),
);
PHP
		);

		return $result;
	}

	public function test_everything_the_plugin_created_is_removed(): void {
		$harness = $this->seed();

		$result = $this->uninstall( $harness );

		self::assertDirectoryDoesNotExist( $harness->cache_root(), 'the cache tree, counters and configuration go' );
		self::assertDirectoryDoesNotExist( $harness->wp_content() . '/cache/we-cache-assets', 'the public generated assets go (L10)' );
		self::assertDirectoryDoesNotExist( $harness->wp_content() . '/cache/yogi', 'the 0.1.0 tree goes' );
		self::assertFileDoesNotExist( $harness->wp_content() . '/advanced-cache.php', 'our drop-in goes' );

		self::assertFileExists( $harness->wp_content() . '/et-cache/globalpreset_2_0.css', 'Divi cache is never touched' );
		self::assertFileDoesNotExist( $harness->abspath() . 'wp-config.php.we-cache-backup-20261130120000', 'legacy backups go' );

		self::assertStringNotContainsString( 'WP_CACHE', (string) $result['data']['config_after'] );
		self::assertStringContainsString( 'wp-settings.php', (string) $result['data']['config_after'] );

		$options = $result['options'];

		self::assertArrayNotHasKey( 'we_cache_settings', $options );
		self::assertArrayNotHasKey( 'we_cache_wp_cache_added', $options );
		self::assertSame( 'keep me', $options['unrelated_plugin_settings'] );

		self::assertArrayNotHasKey( 'we_cache_gc', $result['cron'] );
		self::assertArrayNotHasKey( 'we_cache_preload', $result['cron'] );
	}

	public function test_a_foreign_drop_in_survives_the_uninstall(): void {
		$harness = $this->seed();

		$harness->write( $harness->wp_content() . '/advanced-cache.php', self::FOREIGN_DROPIN );

		$this->uninstall( $harness );

		self::assertFileExists( $harness->wp_content() . '/advanced-cache.php', 'never delete another plugin drop-in' );
		self::assertSame( self::FOREIGN_DROPIN, $harness->read( $harness->wp_content() . '/advanced-cache.php' ) );
	}

	public function test_a_wp_cache_line_the_operator_wrote_survives_the_uninstall(): void {
		$harness = $this->seed();

		$harness->write( $harness->abspath() . 'wp-config.php', "<?php\ndefine( 'WP_CACHE', true );\nrequire_once ABSPATH . 'wp-settings.php';\n" );
		$harness->set_options( array( 'unrelated_plugin_settings' => 'keep me' ) );

		$result = $this->uninstall( $harness );

		self::assertStringContainsString( "define( 'WP_CACHE', true );", (string) $result['data']['config_after'] );
	}
}
