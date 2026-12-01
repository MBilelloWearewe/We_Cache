<?php
/**
 * Wiring of the server rules (G5.1 browser cache, G5.2 HTML without PHP).
 *
 * `plugin/src/Server/` generates the rules and writes them safely; nothing there
 * knows when they should exist. That decision lives in `WeCache\Server`, and
 * these cases pin it from the outside:
 *
 * - saving the server settings is what puts the marked block in `.htaccess` and
 *   what takes it out, without touching a single other line;
 * - a host without `.htaccess` gets no file written, ever — the plugin never
 *   creates one;
 * - the static copy of a stored page is written only for an allow-listed host,
 *   only for the desktop variant, and only when the option is on;
 * - a purge, a deactivation and an uninstall leave no static copy behind.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Server;

use PHPUnit\Framework\TestCase;
use WeCache\Tests\Unit\Cache\PluginHarness;

final class ServerWiringTest extends TestCase {

	/**
	 * The site's own `.htaccess`, as WordPress writes it.
	 */
	private const SITE = "<?php\n// The site's own rules.\nRewriteEngine On\nRewriteRule ^index\\.php$ - [L]\n";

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

		return $this->harness;
	}

	private function htaccess(): string {
		return $this->harness->abspath() . '.htaccess';
	}

	/**
	 * Snippet prefix that makes the stand-in server look like Apache.
	 */
	private function apache(): string {
		return "\$_SERVER['SERVER_SOFTWARE'] = 'Apache/2.4';\n";
	}

	public function test_saving_the_browser_cache_setting_writes_the_marked_block_and_nothing_else(): void {
		$harness = $this->harness();

		$harness->write( $this->htaccess(), self::SITE );

		$result = $harness->run(
			$this->apache()
			. <<<'PHP'
$storage = new \WeCache\AdminStorage();
$saved   = $storage->save('server', array(
	'browser_cache' => array('enabled' => true, 'images_fonts_max_age' => 10368000, 'assets_max_age' => 31536000, 'compression' => true),
	'static_html'   => array('enabled' => false, 'precompress' => true, 'mobile_variant' => true),
));

return array(
	'saved'   => true === $saved,
	'block'   => \WeCache\Server\Htaccess::has_block((string) @file_get_contents(ABSPATH . '.htaccess'), \WeCache\Server\Rules::BROWSER_CACHE),
	'content' => (string) @file_get_contents(ABSPATH . '.htaccess'),
);
PHP
		);

		self::assertTrue( $result['data']['saved'] );
		self::assertTrue( $result['data']['block'], 'the block must be in .htaccess after saving' );
		self::assertStringContainsString( 'RewriteRule ^index\.php$ - [L]', $result['data']['content'], 'the site\'s own rules stay' );
		self::assertStringContainsString( 'Cache-Control', $result['data']['content'] );
	}

	public function test_saving_the_setting_off_removes_the_block_and_restores_the_file(): void {
		$harness = $this->harness();

		$harness->write( $this->htaccess(), self::SITE );

		$harness->run(
			$this->apache()
			. <<<'PHP'
$storage = new \WeCache\AdminStorage();

$storage->save('server', array(
	'browser_cache' => array('enabled' => true, 'images_fonts_max_age' => 10368000, 'assets_max_age' => 31536000, 'compression' => true),
	'static_html'   => array('enabled' => false, 'precompress' => true, 'mobile_variant' => true),
));

$storage->save('server', array(
	'browser_cache' => array('enabled' => false, 'images_fonts_max_age' => 10368000, 'assets_max_age' => 31536000, 'compression' => true),
	'static_html'   => array('enabled' => false, 'precompress' => true, 'mobile_variant' => true),
));

return true;
PHP
		);

		self::assertSame( self::SITE, (string) file_get_contents( $this->htaccess() ), 'the file must be byte-identical to what the site had' );
	}

	public function test_a_missing_htaccess_is_never_created(): void {
		$harness = $this->harness();

		$result = $harness->run(
			$this->apache()
			. <<<'PHP'
update_option('we_cache_server', array(
	'browser_cache' => array('enabled' => true),
	'static_html'   => array('enabled' => true),
));

$outcome = \WeCache\Server::sync();

return array(
	'exists'  => is_file(ABSPATH . '.htaccess'),
	'reason'  => (string) $outcome['browser']->reason(),
);
PHP
		);

		self::assertFalse( $result['data']['exists'], 'creating a server config file is the operator decision, not a plugin side effect' );
		self::assertSame( 'missing-file', $result['data']['reason'] );
	}

	public function test_a_host_without_htaccess_support_gets_no_file_written(): void {
		$harness = $this->harness();

		$harness->write( $this->htaccess(), self::SITE );

		$result = $harness->run(
			"\$_SERVER['SERVER_SOFTWARE'] = 'nginx/1.24';"
			. "\n"
			. <<<'PHP'
update_option('we_cache_server', array(
	'browser_cache' => array('enabled' => true),
	'static_html'   => array('enabled' => false),
));

$outcome = \WeCache\Server::sync();

return array(
	'supported' => (bool) $outcome['supported'],
	'content'   => (string) @file_get_contents(ABSPATH . '.htaccess'),
	'snippet'   => \WeCache\Server::nginx_browser_cache(),
);
PHP
		);

		self::assertFalse( $result['data']['supported'] );
		self::assertSame( self::SITE, $result['data']['content'], 'nginx never reads .htaccess: nothing is written' );
		self::assertStringContainsString( 'Cache-Control', (string) $result['data']['snippet'], 'the snippet is what nginx gets instead' );
	}

	public function test_the_static_copy_is_written_for_an_allowed_host_only(): void {
		$harness = $this->harness();

		$result = $harness->run(
			<<<'PHP'
update_option('we_cache_server', array(
	'browser_cache' => array('enabled' => false),
	'static_html'   => array('enabled' => true, 'precompress' => false, 'mobile_variant' => false),
));

$html = "<!doctype html><html><body>cached</body></html>\n";

$we_cache_files = static function (): array {
	$found    = array();
	$iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator(\WeCache\Server::static_dir(), FilesystemIterator::SKIP_DOTS)
	);

	foreach ($iterator as $item) {
		if ($item instanceof SplFileInfo && $item->isFile() && 'html' === $item->getExtension()) {
			$found[] = str_replace('\\', '/', $item->getPathname());
		}
	}

	sort($found);

	return $found;
};

\WeCache\Server::write_static('example.com', '/', true, false, $html);
\WeCache\Server::write_static('evil.example', '/', true, false, '<html>evil</html>');
\WeCache\Server::write_static('example.com', '/', true, true, '<html>mobile</html>');

return array(
	'dir'    => \WeCache\Server::static_dir(),
	'stored' => $we_cache_files(),
	'served' => (string) @file_get_contents(\WeCache\Server::static_dir() . '/example.com/index-https.html'),
);
PHP
		);

		self::assertSame(
			array( $result['data']['dir'] . '/example.com/index-https.html' ),
			$result['data']['stored'],
			'only the allowed host and the desktop variant'
		);
		self::assertSame( "<!doctype html><html><body>cached</body></html>\n", $result['data']['served'] );
	}

	public function test_the_static_copy_is_not_written_when_the_option_is_off(): void {
		$harness = $this->harness();

		$result = $harness->run(
			<<<'PHP'
update_option('we_cache_server', array(
	'browser_cache' => array('enabled' => false),
	'static_html'   => array('enabled' => false),
));

\WeCache\Server::write_static('example.com', '/', true, false, '<html>x</html>');

return array(
	'stored'  => glob(\WeCache\Server::static_dir() . '/*/*'),
	'enabled' => \WeCache\Server::static_enabled(),
);
PHP
		);

		self::assertFalse( $result['data']['enabled'] );
		self::assertSame( array(), $result['data']['stored'] );
	}

	public function test_mobile_html_is_never_served_statically_even_when_the_option_asks_for_it(): void {
		$harness = $this->harness();

		$result = $harness->run(
			<<<'PHP'
update_option('we_cache_server', array(
	'browser_cache' => array('enabled' => false),
	'static_html'   => array('enabled' => true, 'precompress' => false, 'mobile_variant' => true),
));

\WeCache\Server::write_static('example.com', '/', true, false, '<html>x</html>');

return array(
	'serveable' => \WeCache\Server::static_enabled(),
	'stored'    => is_dir(\WeCache\Server::static_dir()) ? (array) glob(\WeCache\Server::static_dir() . '/*/*.html') : array(),
);
PHP
		);

		self::assertFalse( $result['data']['serveable'], 'with the mobile variant on, .htaccess cannot choose the right document' );
		self::assertSame( array(), $result['data']['stored'] );
	}

	public function test_deactivation_and_removal_take_both_blocks_out(): void {
		$harness = $this->harness();

		$harness->write( $this->htaccess(), self::SITE );

		$result = $harness->run(
			"\$_SERVER['SERVER_SOFTWARE'] = 'Apache/2.4';"
			. "\n"
			. <<<'PHP'
update_option('we_cache_server', array(
	'browser_cache' => array('enabled' => true),
	'static_html'   => array('enabled' => true),
));

\WeCache\Server::sync();
$installed = (string) @file_get_contents(ABSPATH . '.htaccess');

\WeCache\Server::remove_rules();
$removed = (string) @file_get_contents(ABSPATH . '.htaccess');

return array(
	'installed' => \WeCache\Server\Htaccess::has_block($installed, \WeCache\Server\Rules::BROWSER_CACHE)
		&& \WeCache\Server\Htaccess::has_block($installed, \WeCache\Server\Rules::STATIC_HTML),
	'removed'   => $removed,
);
PHP
		);

		self::assertTrue( $result['data']['installed'], 'both blocks are written when both options are on' );
		self::assertSame( self::SITE, $result['data']['removed'] );
	}

	public function test_the_diagnostics_report_the_static_rules_it_installed(): void {
		$harness = $this->harness();

		$harness->write( $this->htaccess(), self::SITE );

		$result = $harness->run(
			"\$_SERVER['SERVER_SOFTWARE'] = 'Apache/2.4';"
			. "\n"
			. <<<'PHP'
update_option('we_cache_server', array(
	'browser_cache' => array('enabled' => true),
	'static_html'   => array('enabled' => true, 'precompress' => false, 'mobile_variant' => false),
));

\WeCache\Server::sync();

return array(
	'block' => \WeCache\Server\Htaccess::has_block((string) @file_get_contents(ABSPATH . '.htaccess'), \WeCache\Server\Rules::STATIC_HTML),
	'row'   => \WeCache\Server::verify_row(),
);
PHP
		);

		self::assertTrue( $result['data']['block'], 'the static block is installed when the option is on' );
		self::assertNotSame( 'ok', $result['data']['row']['status'], 'a header check nobody could run is never an OK' );
	}

	/**
	 * WordPress stores uploads under `uploads/<year>/<month>/`, so the site root of
	 * uploads normally holds no image at all.
	 *
	 * The G5.1 probe only looked at the base directory: on the site we measured — and on every
	 * ordinary WordPress install — it answered `no-static-file`, so the header check
	 * could never run and the row stayed `unknown` forever. `unknown` is honest but
	 * useless as a product: the check has to find a real image of the library.
	 */
	public function test_the_header_probe_finds_an_image_in_a_year_month_folder(): void {
		$harness = $this->harness();

		$relative = '/wp-content/uploads/2025/11/foto-g9.webp';
		$url      = 'https://example.com' . $relative;

		$harness->write( $harness->wp_content() . '/uploads/2025/11/foto-g9.webp', 'webp-bytes' );
		$harness->write( $this->htaccess(), self::SITE );

		$harness->write(
			$harness->path( 'flags.json' ),
			(string) json_encode(
				array(
					'http' => array(
						$url => array(
							'code'    => 200,
							'headers' => array( 'cache-control' => 'public, max-age=10368000' ),
						),
					),
				)
			)
		);

		$result = $harness->run(
			<<<'PHP'
update_option('we_cache_server', array(
	'browser_cache' => array('enabled' => true),
	'static_html'   => array('enabled' => false),
));

$verdict = \WeCache\Server::verify();

return array(
	'status' => $verdict->status(),
	'reason' => $verdict->reason(),
);
PHP
		);

		self::assertSame( 'ok', $result['data']['status'], 'the probe has to reach the real image of the library: ' . (string) $result['data']['reason'] );
		self::assertSame( 'cached', $result['data']['reason'] );
	}

	/**
	 * The base directory still wins when it does hold an image: no need to walk.
	 */
	public function test_the_header_probe_still_uses_an_image_at_the_uploads_root(): void {
		$harness = $this->harness();

		$url = 'https://example.com/wp-content/uploads/logo.webp';

		$harness->write( $harness->wp_content() . '/uploads/logo.webp', 'webp-bytes' );

		$harness->write(
			$harness->path( 'flags.json' ),
			(string) json_encode(
				array(
					'http' => array(
						$url => array(
							'code'    => 200,
							'headers' => array( 'cache-control' => 'public, max-age=10368000' ),
						),
					),
				)
			)
		);

		$result = $harness->run(
			<<<'PHP'
update_option('we_cache_server', array(
	'browser_cache' => array('enabled' => true),
	'static_html'   => array('enabled' => false),
));

$verdict = \WeCache\Server::verify();

return array('status' => $verdict->status(), 'reason' => $verdict->reason());
PHP
		);

		self::assertSame( 'cached', $result['data']['reason'] );
	}

	/**
	 * A failure is the state the operator is fixing: it is never cached.
	 *
	 * The verdict lives in a transient for 15 minutes so the panel is not slowed
	 * down, and that is what made a `fail` outlive its cause: the live site kept
	 * reporting `Cache del navegador para estáticos: fail missing-cache-control` —
	 * and refusing to enable the engine through the gate — long after the rules were
	 * in place and answering with the right header on every real request.
	 */
	public function test_a_failing_header_check_is_never_cached_in_a_transient(): void {
		$harness = $this->harness();

		$url = 'https://example.com/wp-content/uploads/2025/11/foto-g9.webp';

		$harness->write( $harness->wp_content() . '/uploads/2025/11/foto-g9.webp', 'webp-bytes' );
		$harness->write( $this->htaccess(), self::SITE );

		$harness->write(
			$harness->path( 'flags.json' ),
			(string) json_encode(
				array(
					'http' => array(
						$url => array(
							'code'    => 200,
							'headers' => array( 'cache-control' => 'no-store' ),
						),
					),
				)
			)
		);

		$result = $harness->run(
			"\$_SERVER['SERVER_SOFTWARE'] = 'Apache/2.4';"
			. '
'
			. <<<'PHP'
update_option('we_cache_server', array(
	'browser_cache' => array('enabled' => true),
	'static_html'   => array('enabled' => false),
));

$row = \WeCache\Server::verify_row();

return array(
	'status'     => $row['status'],
	'transient'  => get_transient(\WeCache\Server::VERIFY_TRANSIENT),
);
PHP
		);

		self::assertSame( 'fail', $result['data']['status'] );
		self::assertFalse( $result['data']['transient'], 'a failing verdict must be re-checked, not remembered' );
	}

	/**
	 * An approved check is what the transient is for.
	 */
	public function test_a_passing_header_check_is_cached_in_a_transient(): void {
		$harness = $this->harness();

		$url = 'https://example.com/wp-content/uploads/2025/11/foto-g9.webp';

		$harness->write( $harness->wp_content() . '/uploads/2025/11/foto-g9.webp', 'webp-bytes' );
		$harness->write( $this->htaccess(), self::SITE );

		$harness->write(
			$harness->path( 'flags.json' ),
			(string) json_encode(
				array(
					'http' => array(
						$url => array(
							'code'    => 200,
							'headers' => array( 'cache-control' => 'public, max-age=10368000' ),
						),
					),
				)
			)
		);

		$result = $harness->run(
			"\$_SERVER['SERVER_SOFTWARE'] = 'Apache/2.4';"
			. '
'
			. <<<'PHP'
update_option('we_cache_server', array(
	'browser_cache' => array('enabled' => true),
	'static_html'   => array('enabled' => false),
));

$row = \WeCache\Server::verify_row();

return array(
	'status'    => $row['status'],
	'transient' => is_array(get_transient(\WeCache\Server::VERIFY_TRANSIENT)),
);
PHP
		);

		self::assertSame( 'ok', $result['data']['status'] );
		self::assertTrue( $result['data']['transient'] );
	}
}
