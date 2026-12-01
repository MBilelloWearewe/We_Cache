<?php
/**
 * Turning the static copies off must take the copies with it (F7).
 *
 * `sync()` removes the Apache block when G5.2 is turned off, but the block was the
 * only thing that disappeared: the stored `index-….html` files and the
 * `static/.htaccess` that allows them stayed in the tree, so anybody who knew the
 * URL — a search engine, a visitor with the link, a shared cache — kept getting a
 * page the operator believed had stopped being served without PHP, with no purge
 * and no expiry to end it.
 *
 * The switch therefore also removes the tree: the copies, their `.gz` pairs and the
 * guard that made them readable, leaving a cache root whose guard is the plugin's.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Server;

use PHPUnit\Framework\TestCase;
use WeCache\Tests\Unit\Cache\PluginHarness;

final class StaticOffTest extends TestCase {

	private PluginHarness $harness;

	protected function tearDown(): void {
		if ( isset( $this->harness ) ) {
			$tmp = $this->harness->temp_dir();

			$this->harness->cleanup();

			self::assertDirectoryDoesNotExist( $tmp );
		}

		parent::tearDown();
	}

	private function harness(): PluginHarness {
		$this->harness = new PluginHarness();

		$this->harness->write(
			$this->harness->cache_root() . '/config.php',
			"<?php\nreturn array('schema' => 2, 'active' => true, 'generation' => 3, 'hosts' => array('example.com'), 'mobile_variant' => false);\n"
		);

		return $this->harness;
	}

	/**
	 * Enables the feature, writes one copy with its `.gz` pair and its guard, then
	 * turns it off again. Returns what is on disk afterwards.
	 *
	 * @return array<string, mixed>
	 */
	private function enable_write_then_disable( PluginHarness $harness ): array {
		$result = $harness->run(
			"\$_SERVER['SERVER_SOFTWARE'] = 'Apache/2.4';\n"
			. <<<'PHP'
update_option('we_cache_server', array(
	'browser_cache' => array('enabled' => false),
	'static_html'   => array('enabled' => true, 'precompress' => true, 'mobile_variant' => false),
));

// The plugin's own lifecycle writes the cache root guard before the engine serves.
\WeCache\Guard::ensure_root();
\WeCache\Server::sync();
\WeCache\Server::write_static('example.com', '/', true, false, '<html>cacheado</html>');
\WeCache\Server::write_static('example.com', '/productos/', true, false, '<html>productos</html>');

$root   = \WeCache\Engine::root();
$copies = array();
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/static', FilesystemIterator::SKIP_DOTS));

foreach ($iterator as $file) {
	$copies[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root . '/static/')));
}

sort($copies);

$before = array(
	'copies' => $copies,
	'guard'  => is_file($root . '/static/.htaccess'),
	'block'  => \WeCache\Server\Htaccess::has_block((string) @file_get_contents(ABSPATH . '.htaccess'), \WeCache\Server\Rules::STATIC_HTML),
);

update_option('we_cache_server', array(
	'browser_cache' => array('enabled' => false),
	'static_html'   => array('enabled' => false, 'precompress' => true, 'mobile_variant' => false),
));

\WeCache\Server::sync();

$after = array(
	'copies' => is_dir($root . '/static') ? array_values(array_filter((array) glob($root . '/static/**/*', GLOB_BRACE), 'is_file')) : array(),
	'guard'  => is_file($root . '/static/.htaccess'),
	'tree'   => is_dir($root . '/static'),
	'block'  => \WeCache\Server\Htaccess::has_block((string) @file_get_contents(ABSPATH . '.htaccess'), \WeCache\Server\Rules::STATIC_HTML),
);

return array('before' => $before, 'after' => $after);
PHP
		);

		return $result['data'];
	}

	/**
	 * The copies and the guard that allows them disappear with the switch.
	 */
	public function test_turning_static_serving_off_removes_the_copies_and_the_guard(): void {
		$harness = $this->harness();

		$harness->write(
			$harness->abspath() . '.htaccess',
			"# WordPress\nRewriteEngine On\n"
		);

		$state = $this->enable_write_then_disable( $harness );

		self::assertContains( 'example.com/index-https.html', $state['before']['copies'], 'the case starts with a real copy' );
		self::assertContains( 'example.com/index-https.html.gz', $state['before']['copies'] );
		self::assertTrue( $state['before']['guard'], 'the static tree carried its allow guard' );
		self::assertTrue( $state['before']['block'], 'the rules were installed' );

		self::assertFalse( $state['after']['block'], 'the rules are removed' );
		self::assertSame( array(), $state['after']['copies'], 'no HTML copy may stay fetchable after the switch is off' );
		self::assertFalse( $state['after']['guard'], 'the allow guard is part of the tree, not of the plugin forever' );
		self::assertFalse( $state['after']['tree'], 'the empty tree is removed' );
	}

	/**
	 * The cache root keeps its own guard, so removing `static/` never opens it.
	 */
	public function test_the_cache_root_keeps_its_guard(): void {
		$harness = $this->harness();

		$harness->write( $harness->abspath() . '.htaccess', "# WordPress\nRewriteEngine On\n" );

		$this->enable_write_then_disable( $harness );

		$root = $harness->cache_root();

		self::assertFileExists( $root . '/.htaccess', 'the state files stay protected' );

		require_once WE_CACHE_PLUGIN_DIR . 'includes/class-guard.php';

		self::assertSame( \WeCache\Guard::ROOT_HTACCESS_CONTENTS, (string) file_get_contents( $root . '/.htaccess' ) );
	}
}
