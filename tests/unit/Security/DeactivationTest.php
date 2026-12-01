<?php
/**
 * Deactivating the plugin stops the cache immediately (G1.4, C3).
 *
 * 0.3.0 registered only an activation hook. Deactivating the plugin left
 * `wp-content/advanced-cache.php` in place, so `WP_CACHE` kept loading a drop-in
 * with no plugin behind it and the site kept serving cached HTML: the operator
 * believes the cache is off and it is not.
 *
 * Deactivation now turns the engine off, removes our drop-in (never another
 * plugin's), removes the `WP_CACHE` line only when this plugin added it, and
 * unschedules the collector.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Security;

use PHPUnit\Framework\TestCase;
use WeCache\Tests\Unit\Cache\PluginHarness;

final class DeactivationTest extends TestCase {

	private const WP_CONFIG = "<?php\ndefine( 'WP_CACHE', true ); // Added by We Cache\nrequire_once ABSPATH . 'wp-settings.php';\n";

	/**
	 * A drop-in of ours, in the shape the ownership marker defines (G2.2): the
	 * header line plus the class constant, never a substring of "We Cache".
	 */
	private const OUR_DROPIN = "<?php\n/**\n * We Cache — advanced-cache.php drop-in.\n *\n * We Cache drop-in revision: 2\n *\n * @package WeCache\n */\n\nfinal class We_Cache_Engine {\n\tconst REVISION = 2;\n}\n";

	private PluginHarness $harness;

	protected function setUp(): void {
		parent::setUp();

		$this->harness = new PluginHarness();

		$this->harness->write( $this->harness->abspath() . 'wp-config.php', self::WP_CONFIG );
		$this->harness->write( $this->harness->wp_content() . '/advanced-cache.php', self::OUR_DROPIN );
		$this->harness->set_options( array( 'we_cache_wp_cache_added' => 1 ) );
	}

	protected function tearDown(): void {
		$tmp = $this->harness->temp_dir();

		$this->harness->cleanup();

		self::assertDirectoryDoesNotExist( $tmp );

		parent::tearDown();
	}

	/**
	 * @return array<string, mixed>
	 */
	private function deactivate(): array {
		$result = $this->harness->run(
			<<<'PHP'
\WeCache\Upgrade::maybe_run();
\WeCache\Engine::enable();
\WeCache\Gc::schedule();

\WeCache\Plugin::deactivate();

return array(
	'config' => \WeCache\RuntimeConfig::load(),
	'active' => \WeCache\Engine::is_enabled(),
);
PHP
		);

		return is_array( $result['data'] ) ? array_merge( $result['data'], array( 'cron' => $result['cron'] ) ) : array();
	}

	public function test_deactivation_stops_serving_and_cleans_up(): void {
		$data = $this->deactivate();

		self::assertFalse( $data['active'], 'the engine must stop serving at once' );
		self::assertFalse( $data['config']['active'] );
		self::assertFileDoesNotExist( $this->harness->wp_content() . '/advanced-cache.php' );
		self::assertStringNotContainsString(
			'We Cache',
			(string) file_get_contents( $this->harness->abspath() . 'wp-config.php' )
		);
		self::assertArrayNotHasKey( 'we_cache_gc', $data['cron'] );
	}

	public function test_the_wp_cache_line_is_removed_only_when_this_plugin_added_it(): void {
		$this->harness->set_options( array() );

		$this->deactivate();

		self::assertStringContainsString(
			"define( 'WP_CACHE', true );",
			(string) file_get_contents( $this->harness->abspath() . 'wp-config.php' ),
			'another plugin (or the operator) owns that line'
		);
		self::assertFileDoesNotExist( $this->harness->wp_content() . '/advanced-cache.php' );
	}

	public function test_a_foreign_dropin_is_never_removed(): void {
		$this->harness->write(
			$this->harness->wp_content() . '/advanced-cache.php',
			"<?php\n/**\n * WP Rocket\n */\n"
		);

		$this->deactivate();

		self::assertFileExists( $this->harness->wp_content() . '/advanced-cache.php' );
	}
}
