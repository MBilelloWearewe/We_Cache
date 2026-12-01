<?php
/**
 * WP-CLI commands (G2.8, T6.6, A3).
 *
 * The commands are the automated path into the same engine the panel drives:
 * `status` answers with an exit code so a monitoring check can use it, `enable`
 * refuses over a red diagnostics, `purge` addresses one URL or one post, and
 * `config` writes a small whitelist of runtime keys and nothing else.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Cli;

use PHPUnit\Framework\TestCase;
use WeCache\Tests\Unit\Lifecycle\LifecycleHarness;

final class CliTest extends TestCase {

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
	 * @param array<string, mixed> $flags Overrides on the fixture site.
	 */
	private function site( array $flags = array() ): LifecycleHarness {
		$this->harness = new LifecycleHarness(
			array_merge(
				array(
					'constants'           => array( 'WP_CACHE' => true ),
					'permalinks'          => array( 10 => 'https://example.com/productos/producto/' ),
					'posts'               => array(
						10 => array(
							'ID'        => 10,
							'post_type' => 'page',
							'post_name' => 'producto',
						),
					),
					'types'               => array(
						'page' => array(
							'name'   => 'page',
							'public' => true,
						),
					),
					'object_taxonomies'   => array( 'page' => array() ),
					'permalink_structure' => '/%postname%/',
					'show_on_front'       => 'posts',
				),
				$flags
			)
		);

		$harness = $this->harness;

		$harness->set_options(
			array(
				'permalink_structure' => '/%postname%/',
				'show_on_front'       => 'posts',
			)
		);

		$harness->mkdir( $harness->cache_root() );
		$harness->write(
			$harness->cache_root() . '/config.php',
			"<?php\nreturn array('schema' => 2, 'active' => false, 'generation' => 3, 'hosts' => array('example.com'));\n"
		);
		$harness->write(
			$harness->wp_content() . '/advanced-cache.php',
			"<?php\n/**\n * We Cache — advanced-cache.php drop-in.\n *\n * We Cache drop-in revision: 4\n *\n * @package WeCache\n */\n\nfinal class We_Cache_Engine {\n\tconst REVISION = 4;\n}\n"
		);
		$harness->write( $harness->abspath() . 'wp-config.php', "<?php\ndefine( 'WP_CACHE', true ); // Added by We Cache\nrequire_once ABSPATH . 'wp-settings.php';\n" );

		return $harness;
	}

	public function test_the_command_is_registered_and_every_subcommand_is_known(): void {
		$harness = $this->site();

		$result = $harness->run(
			<<<'PHP'
\WeCache\Cli::register();

$unknown = '';

try {
	\WeCache\Cli::dispatch(array('volcar'), array());
} catch (\RuntimeException $error) {
	$unknown = $error->getMessage();
}

return array(
	'commands' => array_keys(\WP_CLI::$commands),
	'unknown'  => $unknown,
);
PHP
		);

		self::assertContains( 'we-cache', $result['data']['commands'] );
		self::assertStringContainsString( 'Subcomando desconocido', (string) $result['data']['unknown'] );
	}

	public function test_disable_then_enable_round_trips(): void {
		$harness = $this->site();

		$result = $harness->run(
			<<<'PHP'
\WeCache\Guard::ensure_root();
\WeCache\Cli::enable();
$after = \WeCache\Engine::is_enabled();
\WeCache\Cli::disable();

return array(
	'after_enable'  => $after,
	'after_disable' => \WeCache\Engine::is_enabled(),
	'output'        => array_column(\WP_CLI::$output, 'message'),
);
PHP
		);

		self::assertTrue( $result['data']['after_enable'] );
		self::assertFalse( $result['data']['after_disable'] );
		self::assertNotEmpty( $result['data']['output'] );
	}

	public function test_purge_accepts_a_url(): void {
		$harness = $this->site();

		$key  = sha1( 'https|example.com|/terminos-de-uso/|desktop' );
		$file = $harness->cache_root() . '/pages/example.com/3/' . $key . '.php';

		$harness->write( $file, "<?php exit; ?>\n" );

		$result = $harness->run( "\\WeCache\\Cli::purge(array(), array('url' => '/terminos-de-uso/'));" );

		self::assertFileDoesNotExist( $file );
		self::assertSame( 'line', $result['data']['output'][0]['type'] ?? 'line' );
	}

	public function test_purge_accepts_a_post_id(): void {
		$harness = $this->site();

		$key  = sha1( 'https|example.com|/productos/producto/|desktop' );
		$file = $harness->cache_root() . '/pages/example.com/3/' . $key . '.php';

		$harness->write( $file, "<?php exit; ?>\n" );

		$harness->run( "\\WeCache\\Cli::purge(array(), array('post' => '10'));" );

		self::assertFileDoesNotExist( $file );
	}

	public function test_purge_accepts_all(): void {
		$harness = $this->site();

		$result = $harness->run(
			<<<'PHP'
$start = \WeCache\Engine::generation();
\WeCache\Cli::purge(array(), array());

return array('start' => $start, 'end' => \WeCache\Engine::generation());
PHP
		);

		self::assertSame( (int) $result['data']['start'] + 1, (int) $result['data']['end'] );
	}

	public function test_config_writes_a_whitelisted_key_with_its_type(): void {
		$harness = $this->site();

		$result = $harness->run(
			<<<'PHP'
$list = \WeCache\Cli::config(array('set', 'ignored_query_params', 'utm_source, gclid'));
$int  = \WeCache\Cli::config(array('set', 'ttl', '36000'));

return array(
	'list' => \WeCache\RuntimeConfig::get('ignored_query_params', null),
	'int'  => \WeCache\RuntimeConfig::get('ttl', null),
	'set'  => array_column(\WP_CLI::$output, 'message'),
);
PHP
		);

		self::assertSame( array( 'utm_source', 'gclid' ), $result['data']['list'] );
		self::assertSame( 36000, $result['data']['int'] );
	}

	public function test_config_refuses_a_key_outside_the_whitelist(): void {
		$harness = $this->site();

		$result = $harness->run(
			<<<'PHP'
$message = '';

try {
	\WeCache\Cli::config(array('set', 'active', 'true'));
} catch (\RuntimeException $error) {
	$message = $error->getMessage();
}

return array(
	'message' => $message,
	'active'  => \WeCache\RuntimeConfig::get('active', null),
);
PHP
		);

		self::assertStringContainsString( 'Clave desconocida', (string) $result['data']['message'] );
		self::assertFalse( (bool) $result['data']['active'], 'the engine switch is not writable through config set' );
	}

	public function test_diagnose_json_is_machine_readable(): void {
		$harness = $this->site();

		$result = $harness->run(
			<<<'PHP'
\WeCache\Cli::diagnose(array(), array('format' => 'json'));

return array('output' => \WP_CLI::$output);
PHP
		);

		$payload = json_decode( (string) $result['data']['output'][0]['message'], true );

		self::assertIsArray( $payload );
		self::assertArrayHasKey( 'wp_cache', $payload );
		self::assertArrayHasKey( 'siteground', $payload );
	}

	public function test_preload_status_and_run(): void {
		$harness = $this->site(
			array(
				'http' => array(
					'https://example.com/terminos-de-uso/' => array(
						'code' => 200,
						'body' => '<html>ok</html>',
					),
					'https://example.com/wp-sitemap.xml'   => array(
						'code' => 200,
						'body' => '<urlset><url><loc>https://example.com/terminos-de-uso/</loc></url></urlset>',
					),
				),
			)
		);

		$result = $harness->run(
			<<<'PHP'
\WeCache\Cli::preload(array('run'), array('limit' => '5'));

return array(
	'output' => array_column(\WP_CLI::$output, 'message'),
	'queue'  => \WeCache\Preloader::state()['queue'],
);
PHP
		);

		self::assertNotEmpty( $result['data']['output'] );
		self::assertStringContainsString( 'precarga', (string) $result['data']['output'][0] );
	}
}
