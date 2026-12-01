<?php
/**
 * The two copies of the directory guard must write the same bytes (B1).
 *
 * `.htaccess` inside the cache tree has two writers: `WeCache\Guard` (the plugin,
 * on every enable/diagnose/write) and the engine (`guard_dir()`, on every stored
 * page and every counter flush). They run in different processes and cannot share
 * code -- the drop-in boots before WordPress -- so the contents are duplicated.
 *
 * On the deployed site the duplication had drifted:
 *
 * - the plugin expects the *targeted* guard at the cache root (624 B: deny the
 *   files it writes, keep `static/` servable for G5.2) and the blanket denial in
 *   every subdirectory (317 B);
 * - the engine wrote the blanket denial everywhere.
 *
 * The result was measured twice on a real site: right after a page was stored the root
 * `.htaccess` was back to 317 B and `wp we-cache diagnose` answered
 * `fail  faltan 2: /, /pages/<host>` with exit code 1 -- the activation gate
 * would have refused `wp we-cache enable` on a site that was correct. `Guard::
 * ensure_root()` then restored 624 B and the report went back to `ok`.
 *
 * The fix is one source of truth mirrored on purpose, so this test drives the real
 * engine over HTTP and compares what it wrote with the plugin's own constants.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\DropIn;

use WeCache\Guard;

final class GuardMirrorTest extends HttpDropInTestCase {

	protected function setUp(): void {
		parent::setUp();

		// The plugin's includes/ are not on the PSR-4 map: load the class the same way
		// the plugin does, before WordPress is needed.
		require_once WE_CACHE_PLUGIN_DIR . 'includes/class-guard.php';
	}

	/**
	 * The engine and the plugin agree, byte for byte, on the cache root.
	 */
	public function test_the_engine_writes_the_guard_the_plugin_expects_at_the_root(): void {
		$this->harness->run( '/' );

		$root = $this->harness->root() . '/.htaccess';

		self::assertFileExists( $root );

		$written = (string) file_get_contents( $root );

		self::assertSame(
			Guard::ROOT_HTACCESS_CONTENTS,
			$written,
			'the engine must write the targeted guard at the cache root: the plugin compares this exact text'
		);

		self::assertNotSame(
			Guard::HTACCESS_CONTENTS,
			$written,
			'the blanket denial at the root would make `static/` unreachable and flip the diagnostics to fail'
		);
	}

	/**
	 * Every subdirectory keeps the blanket denial, the same bytes the plugin writes.
	 */
	public function test_the_engine_writes_the_guard_the_plugin_expects_in_every_subdirectory(): void {
		$this->harness->run( '/' );

		$page    = $this->harness->single_stored_page();
		$pages   = dirname( $this->harness->root() . '/pages/' . $page );
		$private = $this->harness->root() . '/private';

		foreach ( array( $pages, $private ) as $dir ) {
			self::assertFileExists( $dir . '/.htaccess', $dir . ' must be guarded' );

			self::assertSame(
				Guard::HTACCESS_CONTENTS,
				(string) file_get_contents( $dir . '/.htaccess' ),
				$dir . ' must carry the blanket denial, not the root guard'
			);
		}
	}

	/**
	 * `index.php` is the other half of the guard pair: silence on a directory request.
	 */
	public function test_the_silence_index_is_the_plugins_too(): void {
		$this->harness->run( '/' );

		$page  = $this->harness->single_stored_page();
		$pages = dirname( $this->harness->root() . '/pages/' . $page );

		foreach ( array( $this->harness->root(), $pages ) as $dir ) {
			self::assertSame(
				Guard::INDEX_CONTENTS,
				(string) file_get_contents( $dir . '/' . Guard::INDEX_FILE ),
				$dir . ' must carry the same index.php the plugin writes'
			);
		}
	}

	/**
	 * One owner per file (F3): the engine never rewrites a root guard the plugin wrote.
	 *
	 * The live defect of B1 was two writers of the same `.htaccess` taking turns: 317 B
	 * from the engine, 624 B from `WeCache\Guard`, and `wp we-cache diagnose`
	 * oscillating between `ok` and `fail`. Identical bytes (the parity above) remove the
	 * churn but not the second writer, so the engine now fills that file only when it
	 * is missing and leaves every other case to the plugin.
	 */
	public function test_the_engine_never_rewrites_a_root_guard_it_did_not_write(): void {
		$root = $this->harness->root() . '/.htaccess';

		$this->harness->mkdir( $this->harness->root() );
		file_put_contents( $root, Guard::HTACCESS_CONTENTS );

		$this->harness->run( '/' );
		$this->harness->run( '/' );

		self::assertSame(
			Guard::HTACCESS_CONTENTS,
			(string) file_get_contents( $root ),
			'the cache root belongs to Guard: the engine must not fight it on every request'
		);
	}

	/**
	 * A root without any guard still gets the plugin's bytes from the engine: the
	 * safety net survives, and it is byte-identical (so the plugin reports it as
	 * guarded instead of overwriting it later).
	 */
	public function test_a_missing_root_guard_is_created_with_the_plugins_bytes(): void {
		$this->harness->run( '/' );

		self::assertSame(
			Guard::ROOT_HTACCESS_CONTENTS,
			(string) file_get_contents( $this->harness->root() . '/.htaccess' )
		);
	}

	/**
	 * R2: the host directory above the generation is guarded as well.
	 *
	 * The engine guarded the directory the page lands in, and the plugin's
	 * `Guard::missing()` inspects the root, `private/` and the first level of `pages/`
	 * — which is the host directory. Nobody wrote that one, so a site that was serving
	 * correctly reported `fail faltan 1: /pages/<host>` and the activation gate refused
	 * `wp we-cache enable` on it.
	 */
	public function test_the_host_directory_above_the_generation_is_guarded(): void {
		$this->harness->run( '/' );

		$generation = dirname( $this->harness->root() . '/pages/' . $this->harness->single_stored_page() );
		$host       = dirname( $generation );

		foreach ( array( $host, $generation ) as $dir ) {
			self::assertSame(
				Guard::HTACCESS_CONTENTS,
				(string) file_get_contents( $dir . '/.htaccess' ),
				$dir . ' must carry the blanket denial the diagnostics compare against'
			);
			self::assertSame( Guard::INDEX_CONTENTS, (string) file_get_contents( $dir . '/index.php' ) );
		}

		self::assertSame(
			Guard::ROOT_HTACCESS_CONTENTS,
			(string) file_get_contents( $this->harness->root() . '/.htaccess' ),
			'and the root keeps its targeted guard'
		);
	}

	/**
	 * Both revisions are announced where the plugin looks for them (G2.1).
	 */
	public function test_the_revision_was_bumped_so_the_plugin_reinstalls_the_engine(): void {
		$source = (string) file_get_contents( WE_CACHE_DROPIN_FILE );

		self::assertSame(
			1,
			preg_match( '/^ \* We Cache drop-in revision: (\d+)$/m', $source, $header ),
			'the ownership line must stay exact'
		);

		self::assertSame(
			1,
			preg_match( '/const REVISION = (\d+);/', $source, $constant ),
			'the class constant must stay present'
		);

		self::assertSame( (int) $header[1], (int) $constant[1] );
		self::assertGreaterThan(
			2,
			(int) $header[1],
			'a drop-in that writes a different guard than revision 2 must announce a higher revision, or the deployed site keeps the old file'
		);
	}
}
