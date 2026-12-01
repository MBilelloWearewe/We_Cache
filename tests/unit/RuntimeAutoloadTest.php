<?php
/**
 * The plugin loads without Composer (G9).
 *
 * `vendor/` is a development tree and never ships: the ZIP carries
 * `plugin/src/` and `plugin/vendor-prefixed/`, nothing else. If `we-cache.php`
 * relied on Composer's autoloader, every class in `src/` — the admin screen, the
 * optimizer, the server rules — would fatal on the server while the unit suite,
 * which is bootstrapped by `vendor/autoload.php`, stayed green.
 *
 * This case runs the real `we-cache.php` in a subprocess that never loads
 * `vendor/autoload.php`, and asks for one class from each side of the map.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests;

use PHPUnit\Framework\TestCase;

final class RuntimeAutoloadTest extends TestCase {

	private string $tmp;

	private bool $cleaned = false;

	protected function setUp(): void {
		parent::setUp();

		$this->tmp = self::make_temp_dir();
	}

	protected function tearDown(): void {
		if ( ! $this->cleaned ) {
			self::remove_tree( $this->tmp );
		}

		parent::tearDown();
	}

	public function test_the_plugin_loads_its_classes_without_the_composer_autoloader(): void {
		$probe = <<<'PHP'
<?php
/**
 * Boots the real plugin main file with the WordPress functions it touches and no
 * Composer autoloader at all.
 */

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/abspath/');

function plugin_dir_path(string $file): string { return dirname($file) . '/'; }
function plugin_dir_url(string $file): string { return 'https://example.test/wp-content/plugins/we-cache/'; }
function plugin_basename(string $file): string { return 'we-cache/we-cache.php'; }
function register_activation_hook(string $file, callable $callback): void {}
function register_deactivation_hook(string $file, callable $callback): void {}
function add_action(string $hook, callable $callback, int $priority = 10, int $args = 1): bool { return true; }

require getenv('WE_CACHE_MAIN_FILE');

$report = array(
	'html_pipeline'  => class_exists('WeCache\\Integration\\HtmlPipeline'),
	'admin_schema'   => class_exists('WeCache\\Admin\\Schema'),
	'admin_storage'  => class_exists('WeCache\\AdminStorage'),
	'server_rules'   => class_exists('WeCache\\Server\\Rules'),
	'media_lcp'      => class_exists('WeCache\\Media\\LcpImage'),
	'optimizer'      => class_exists('WeCache\\Optimizer\\Pipeline'),
	'vendor_minify'  => class_exists('WeCache\\Vendor\\MatthiasMullie\\Minify\\CSS'),
	'composer_vendor_loaded' => class_exists('MatthiasMullie\\Minify\\CSS', false),
);

echo json_encode($report);
PHP;

		$file = $this->tmp . '/probe.php';

		file_put_contents( $file, $probe );

		$descriptors = array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		);

		$environment = array_merge(
			(array) getenv(),
			array( 'WE_CACHE_MAIN_FILE' => WE_CACHE_PLUGIN_DIR . 'we-cache.php' )
		);

		$process = proc_open(
			array( WE_CACHE_PHP_BINARY, '-d', 'error_reporting=E_ALL', '-d', 'display_errors=stderr', $file ),
			$descriptors,
			$pipes,
			$this->tmp,
			$environment
		);

		self::assertIsResource( $process );

		$stdout = (string) stream_get_contents( $pipes[1] );
		$stderr = (string) stream_get_contents( $pipes[2] );

		fclose( $pipes[1] );
		fclose( $pipes[2] );

		$exit = proc_close( $process );

		self::assertSame( 0, $exit, 'the plugin must load without Composer: ' . trim( $stderr ) );

		$report = json_decode( $stdout, true );

		self::assertIsArray( $report, 'probe output: ' . trim( $stdout . "\n" . $stderr ) );

		foreach ( array( 'html_pipeline', 'admin_schema', 'admin_storage', 'server_rules', 'media_lcp', 'optimizer', 'vendor_minify' ) as $key ) {
			self::assertTrue( $report[ $key ], 'not autoloaded without Composer: ' . $key );
		}

		self::assertFalse( $report['composer_vendor_loaded'], 'the probe must not have loaded the Composer vendor tree' );
	}

	private static function make_temp_dir(): string {
		$base = sys_get_temp_dir() . '/we-cache-autoload-' . bin2hex( random_bytes( 6 ) );

		if ( ! mkdir( $base, 0777, true ) && ! is_dir( $base ) ) {
			throw new \RuntimeException( 'could not create ' . $base );
		}

		return $base;
	}

	private static function remove_tree( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}

		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $items as $item ) {
			if ( ! $item instanceof \SplFileInfo ) {
				continue;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			$item->isDir() ? @rmdir( $item->getPathname() ) : @unlink( $item->getPathname() );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged
		@rmdir( $dir );
	}
}
