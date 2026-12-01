<?php
/**
 * The upgrade from the 0.3.0 on-disk state to PHP-only state (G1.8, T1.4).
 *
 * 0.3.0 kept `enabled` (a plain file), `generation.txt` (plain text),
 * `options.json` (JSON) and `log.txt*` in the cache root, next to a
 * `*.meta.json` sidecar. On any host that ignores `.htaccess` — nginx, a
 * container, an ALB — all of that is downloadable. The upgrade migrates what
 * matters into `config.php` (a PHP array) and removes the rest.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Cache;

use PHPUnit\Framework\TestCase;

final class UpgradeTest extends TestCase {

	private PluginHarness $harness;

	protected function setUp(): void {
		parent::setUp();

		$this->harness = new PluginHarness();

		$this->seed_legacy_site();
	}

	protected function tearDown(): void {
		$tmp = $this->harness->temp_dir();

		$this->harness->cleanup();

		self::assertDirectoryDoesNotExist( $tmp );

		parent::tearDown();
	}

	private function seed_legacy_site(): void {
		$root = $this->harness->cache_root();

		$this->harness->write( $root . '/enabled', '' );
		$this->harness->write( $root . '/generation.txt', "7\n" );
		$this->harness->write( $root . '/options.json', '{"preload_hero":true,"css_patterns":["swiper"],"defer_external":false}' );
		$this->harness->write( $root . '/log.txt', "legacy\tline\n" );
		$this->harness->write(
			$root . '/config.php',
			"<?php\nreturn array(\n\t'debug_until' => 123,\n\t'log_file'    => 'log-0123456789abcdef.txt',\n);\n"
		);
		$this->harness->write( $root . '/pages/0f/0fa53f9bd86eadf919166e6d4fb36d4d.html.meta.json', '{"path":"/"}' );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function upgrade(): array {
		$result = $this->harness->run(
			<<<'PHP'
return array(
	'ran'        => \WeCache\Upgrade::maybe_run(),
	'config'     => \WeCache\RuntimeConfig::load(),
	'enabled'    => \WeCache\Engine::is_enabled(),
	'generation' => \WeCache\Engine::generation(),
	'options'    => \WeCache\Options::get(),
);
PHP
		);

		return is_array( $result['data'] ) ? $result['data'] : array();
	}

	public function test_the_upgrade_moves_the_state_into_config_php(): void {
		$data = $this->upgrade();

		self::assertTrue( $data['ran'] );
		self::assertSame( 2, $data['config']['schema'] );
		self::assertTrue( $data['config']['active'], 'the engine was on before the upgrade' );
		self::assertSame( 7, $data['config']['generation'] );
		self::assertSame( array( 'example.com' ), $data['config']['hosts'] );
		self::assertSame( 123, $data['config']['debug_until'], 'keys already in config.php are preserved' );
		self::assertMatchesRegularExpression( '/^log-[0-9a-f]{16}\.php$/', (string) $data['config']['log_file'], 'the 0.3.0 .txt name is replaced' );

		self::assertTrue( $data['enabled'] );
		self::assertSame( 7, $data['generation'] );
		self::assertTrue( $data['options']['preload_hero'] );
		self::assertSame( array( 'swiper' ), $data['options']['css_patterns'] );
	}

	public function test_the_upgrade_deletes_the_legacy_artifacts(): void {
		$this->upgrade();

		$root = $this->harness->cache_root();

		self::assertFileDoesNotExist( $root . '/enabled' );
		self::assertFileDoesNotExist( $root . '/generation.txt' );
		self::assertFileDoesNotExist( $root . '/options.json' );
		self::assertFileDoesNotExist( $root . '/log.txt' );
		self::assertFileDoesNotExist( $root . '/pages/0f/0fa53f9bd86eadf919166e6d4fb36d4d.html.meta.json' );
		self::assertFileExists( $root . '/config.php' );
	}

	/**
	 * The legacy extensionless file goes even on a site that is already migrated (A4).
	 *
	 * `enabled` is a plain file with no extension, so on a host that ignores
	 * `.htaccess` — nginx, a container, an ALB — anybody can fetch it. It was deleted
	 * only inside a schema upgrade, which means a site that had already migrated, or
	 * that got its cache folder restored from a 0.3.0 backup, kept it forever.
	 */
	public function test_a_legacy_extensionless_state_file_is_removed_even_when_the_schema_is_current(): void {
		$root = $this->harness->cache_root();

		$this->harness->write(
			$root . '/config.php',
			"<?php\nreturn array('schema' => 2, 'active' => true, 'generation' => 5, 'hosts' => array('example.com'));\n"
		);
		$this->harness->write( $root . '/enabled', "2026-11-30T18:42:00+00:00\n" );
		$this->harness->write( $root . '/generation.txt', "9\n" );

		$before = (string) file_get_contents( $root . '/config.php' );

		$result = $this->harness->run( 'return array("ran" => \\WeCache\\Upgrade::maybe_run());' );

		self::assertFalse( (bool) $result['data']['ran'], 'there was nothing to migrate' );
		self::assertFileDoesNotExist( $root . '/enabled', 'the extensionless state file is the one artifact nginx serves as text' );
		self::assertFileDoesNotExist( $root . '/generation.txt' );
		self::assertSame( $before, (string) file_get_contents( $root . '/config.php' ), 'the current configuration is not rewritten' );
	}

	public function test_the_upgrade_is_idempotent(): void {
		$first  = $this->upgrade();
		$second = $this->upgrade();

		self::assertTrue( $first['ran'] );
		self::assertFalse( $second['ran'], 'the second run has nothing to do' );
		self::assertSame( $first['config']['generation'], $second['config']['generation'] );
		self::assertSame( $first['config']['active'], $second['config']['active'] );
		self::assertSame( $first['options'], $second['options'] );
	}

	public function test_saving_options_never_writes_json_again(): void {
		$this->upgrade();

		$result = $this->harness->run(
			<<<'PHP'
\WeCache\Options::save(true, 'swiper, lightbox', true);

return array(
	'options' => \WeCache\Options::get(),
	'json'    => is_file(\WeCache\Engine::root() . '/options.json'),
	'config'  => \WeCache\RuntimeConfig::load(),
);
PHP
		);

		$data = $result['data'];

		self::assertIsArray( $data );
		self::assertFalse( $data['json'], 'the JSON file is gone and must not come back' );
		self::assertTrue( $data['options']['defer_external'] );
		self::assertSame( array( 'swiper', 'lightbox' ), $data['options']['css_patterns'] );
		self::assertTrue( $data['config']['options']['preload_hero'] );
	}

	public function test_an_engine_that_was_off_stays_off_after_the_upgrade(): void {
		$this->harness->cleanup();
		$this->harness = new PluginHarness();

		$this->harness->write( $this->harness->cache_root() . '/generation.txt', "3\n" );

		$data = $this->upgrade();

		self::assertFalse( $data['enabled'] );
		self::assertFalse( $data['config']['active'] );
		self::assertSame( 3, $data['config']['generation'] );
	}

	public function test_the_engine_refuses_to_serve_without_an_active_configuration(): void {
		$result = $this->harness->run(
			<<<'PHP'
\WeCache\RuntimeConfig::write(array());

return array(
	'enabled' => \WeCache\Engine::is_enabled(),
	'stats'   => \WeCache\Engine::stats(),
);
PHP
		);

		self::assertFalse( $result['data']['enabled'] );
		self::assertFalse( $result['data']['stats']['enabled'] );
	}
}
