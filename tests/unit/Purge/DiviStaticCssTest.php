<?php
/**
 * Divi generating its static CSS is not an invalidation (S19, T17).
 *
 * Divi writes one static CSS file per page, on that page's *first* visit. While
 * doing so it fires `et_core_static_file_created`, and `Purge::boot()` listened
 * to that hook with `on_structure()`, so every first visit emptied the whole
 * cache: measured on staging, the generation went from 21 to 33 across 14
 * never-visited URLs and the counters restarted with it.
 *
 * Creating a static file for the page being rendered changes no HTML that is
 * already stored, so the hook must reach no listener at all. The admin action is
 * different: `et_builder_purge_static_css` rewrites the CSS URLs every cached
 * page references, so it keeps purging everything.
 *
 * The harness records hook *names* only, so the snippet below installs its own
 * `add_action()` in the plugin's namespace (`WeCache\add_action` wins over the
 * global fallback) and then dispatches exactly what `Purge::boot()` registered —
 * the same callbacks WordPress would call.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Purge;

use PHPUnit\Framework\TestCase;
use WeCache\Tests\Unit\Lifecycle\LifecycleHarness;

final class DiviStaticCssTest extends TestCase {

	/** Keeps the callback of every hook the plugin registers, so a case can fire it. */
	private const LISTENERS = <<<'PHP'
function add_action($hook, $callback, $priority = 10, $accepted_args = 1) {
	$GLOBALS['we_cache_test_listeners'][(string) $hook][] = $callback;

	return true;
}
PHP;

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
	 * A site with its cache warm at generation 3.
	 *
	 * @param array<string, mixed> $flags WordPress stand-in state.
	 */
	private function site( array $flags = array() ): LifecycleHarness {
		$this->harness = new LifecycleHarness( $flags );

		$this->harness->set_flag( 'is_admin', $flags['is_admin'] ?? false );
		$this->harness->set_flag( 'doing_cron', $flags['doing_cron'] ?? false );
		$this->harness->set_flag( 'doing_ajax', $flags['doing_ajax'] ?? false );

		$this->harness->write(
			$this->harness->cache_root() . '/config.php',
			"<?php\nreturn array('schema' => 2, 'active' => true, 'generation' => 3, 'hosts' => array('example.com'));\n"
		);

		return $this->harness;
	}

	/**
	 * A page already stored for the current generation.
	 */
	private function store( LifecycleHarness $harness, string $path ): string {
		$key  = sha1( 'https|example.com|' . $path . '|desktop' );
		$file = $harness->cache_root() . '/pages/example.com/3/' . $key . '.php';

		$harness->write( $file, "<?php exit; ?>\n" );

		return $file;
	}

	/**
	 * Boot the plugin, fire one hook with the callbacks it registered, and report
	 * the generation move plus which of the given pages survived.
	 *
	 * @param LifecycleHarness $harness Prepared site.
	 * @param string           $hook    Hook Divi fires.
	 * @param list<string>     $pages   Stored pages the request must leave alone.
	 *
	 * @return array{start: int, end: int, fired: int, pages: list<bool>}
	 */
	private function fire( LifecycleHarness $harness, string $hook, array $pages = array() ): array {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Building PHP source for the stand-in process.
		$hook_php = var_export( $hook, true );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Building PHP source for the stand-in process.
		$pages_php = var_export( array_values( $pages ), true );

		$body = <<<PHP
\\WeCache\\Purge::boot();

\$we_cache_start = \\WeCache\\Engine::generation();
\$we_cache_hook  = {$hook_php};
\$we_cache_pages = {$pages_php};

\$we_cache_fired = \$GLOBALS['we_cache_test_listeners'][\$we_cache_hook] ?? array();

foreach (\$we_cache_fired as \$we_cache_listener) {
	call_user_func(\$we_cache_listener);
}

return array(
	'start' => \$we_cache_start,
	'end'   => \\WeCache\\Engine::generation(),
	'fired' => count(\$we_cache_fired),
	'pages' => array_map('is_file', \$we_cache_pages),
);
PHP;

		$result = $harness->run( "namespace WeCache {\n\n" . self::LISTENERS . "\n}\n\nnamespace {\n\n" . $body . "\n}\n" );

		return array(
			'start' => (int) $result['data']['start'],
			'end'   => (int) $result['data']['end'],
			'fired' => (int) $result['data']['fired'],
			'pages' => array_map( 'boolval', (array) $result['data']['pages'] ),
		);
	}

	/**
	 * The live defect: a visitor opens a page Divi has never rendered, Divi writes
	 * that page's static CSS, and the whole cache is emptied while it warms up.
	 */
	public function test_the_first_visit_to_a_page_does_not_empty_the_cache(): void {
		$harness = $this->site();

		$home = $this->store( $harness, '/' );
		$post = $this->store( $harness, '/productos/producto/' );

		$result = $this->fire( $harness, 'et_core_static_file_created', array( $home, $post ) );

		self::assertSame( $result['start'], $result['end'], 'creating a static file for the rendered page changes no stored HTML' );
		self::assertSame( array( true, true ), $result['pages'], 'the pages already cached keep being served' );
	}

	/**
	 * S19 also names the floor under that behaviour: creating a static file is not
	 * an invalidation hook at all, so it must reach no listener.
	 */
	public function test_creating_a_static_file_reaches_no_purge_listener(): void {
		$harness = $this->site();

		$result = $this->fire( $harness, 'et_core_static_file_created' );

		self::assertSame( 0, $result['fired'], 'et_core_static_file_created must not be listened to' );
	}

	/**
	 * The other half of S19 (PRESERVE): clearing Divi's static CSS from the admin
	 * rewrites the CSS URLs every cached page points at, so it still purges.
	 */
	public function test_clearing_the_static_css_from_the_admin_still_purges_everything(): void {
		$harness = $this->site( array( 'is_admin' => true ) );

		$post = $this->store( $harness, '/productos/producto/' );

		$result = $this->fire( $harness, 'et_builder_purge_static_css', array( $post ) );

		self::assertSame( 1, $result['fired'], 'the admin hook keeps its listener' );
		self::assertSame( $result['start'] + 1, $result['end'], 'the CSS URLs inside the stored pages changed' );
		self::assertSame( array( false ), $result['pages'] );
	}

	/**
	 * PRESERVE: the rest of the structure hooks share the registration block that
	 * lost the Divi line, and they still purge everything.
	 */
	public function test_the_other_structure_hooks_still_purge_everything(): void {
		$harness = $this->site( array( 'is_admin' => true ) );

		$post = $this->store( $harness, '/productos/producto/' );

		$result = $this->fire( $harness, 'wp_update_nav_menu', array( $post ) );

		self::assertSame( 1, $result['fired'] );
		self::assertSame( $result['start'] + 1, $result['end'], 'a menu change changes the shell of every page' );
		self::assertSame( array( false ), $result['pages'] );
	}
}
