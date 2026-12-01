<?php
/**
 * Divi's own writes to `et_divi` must not purge the cache (B3).
 *
 * `et_divi` is two things at once: the array of theme options a human edits, and
 * the place where Divi stores the bookkeeping of the static CSS it generates.
 * The second half is written during the first render of a page after a purge, so
 * `on_option('et_divi')` purging everything meant the cache invalidated itself
 * while it warmed up. Measured on a real site: the generation went from 99 to 105 over
 * six first visits.
 *
 * The rule now has two halves, and both are pinned here:
 *
 * 1. A front-end request is a page render, not an operator decision: never purge
 *    from there, whatever changed.
 * 2. Anywhere else (admin, cron, WP-CLI, AJAX/REST, which is where a real save
 *    happens) the option is compared key by key: a change to a setting purges, a
 *    change to Divi's cache metadata does not.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Purge;

use PHPUnit\Framework\TestCase;
use WeCache\Tests\Unit\Lifecycle\LifecycleHarness;

final class DiviOptionTest extends TestCase {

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
	 * A site with one stored page, and the given kind of request.
	 *
	 * @param array<string, mixed> $flags WordPress stand-in state.
	 */
	private function site( array $flags = array() ): LifecycleHarness {
		$this->harness = new LifecycleHarness( $flags );

		$this->harness->set_flag( 'is_admin', $flags['is_admin'] ?? true );
		$this->harness->set_flag( 'doing_cron', $flags['doing_cron'] ?? false );
		$this->harness->set_flag( 'doing_ajax', $flags['doing_ajax'] ?? false );

		$this->harness->write(
			$this->harness->cache_root() . '/config.php',
			"<?php\nreturn array('schema' => 2, 'active' => true, 'generation' => 3, 'hosts' => array('example.com'));\n"
		);

		return $this->harness;
	}

	/**
	 * The stored page the site is serving, so a case can prove it survived.
	 */
	private function store( LifecycleHarness $harness ): string {
		$key  = sha1( 'https|example.com|/productos/producto/|desktop' );
		$file = $harness->cache_root() . '/pages/example.com/3/' . $key . '.php';

		$harness->write( $file, "<?php exit; ?>\n" );

		return $file;
	}

	/**
	 * Runs `on_option('et_divi', $before, $after)` and reports the generation move.
	 *
	 * @param array<string, mixed> $before Old option value.
	 * @param array<string, mixed> $after  New option value.
	 *
	 * @return array{start: int, end: int, page: bool}
	 */
	private function change( LifecycleHarness $harness, array $before, array $after ): array {
		$page = $this->store( $harness );

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Building PHP source for the stand-in process.
		$before_php = var_export( $before, true );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Building PHP source for the stand-in process.
		$after_php = var_export( $after, true );

		$result = $harness->run(
			"\$start = \\WeCache\\Engine::generation();\n"
			. "\\WeCache\\Purge::on_option('et_divi', {$before_php}, {$after_php});\n"
			. 'return array("start" => $start, "end" => \WeCache\Engine::generation());'
		);

		return array(
			'start' => (int) $result['data']['start'],
			'end'   => (int) $result['data']['end'],
			'page'  => is_file( $page ),
		);
	}

	/**
	 * The exact shape of the live defect: Divi writes its static-CSS hash while it
	 * renders the first page after a purge.
	 */
	public function test_divi_bookkeeping_written_during_a_render_does_not_purge(): void {
		$harness = $this->site( array( 'is_admin' => false ) );

		$result = $this->change(
			$harness,
			array(
				'divi_logo'             => 'https://example.com/logo.webp',
				'static_css_file_hash'  => 'aa11',
				'et_pb_static_css_file' => 'on',
			),
			array(
				'divi_logo'             => 'https://example.com/logo.webp',
				'static_css_file_hash'  => 'bb22',
				'et_pb_static_css_file' => 'on',
			)
		);

		self::assertSame( $result['start'], $result['end'], 'a render write must not bump the generation' );
		self::assertTrue( $result['page'], 'the page being warmed must survive' );
	}

	/**
	 * The ignore-list works on its own, for the same write from the admin.
	 */
	public function test_divi_bookkeeping_does_not_purge_even_outside_a_render(): void {
		$harness = $this->site( array( 'is_admin' => true ) );

		$result = $this->change(
			$harness,
			array(
				'divi_logo'            => 'https://example.com/logo.webp',
				'static_css_file_hash' => 'aa11',
			),
			array(
				'divi_logo'            => 'https://example.com/logo.webp',
				'static_css_file_hash' => 'bb22',
			)
		);

		self::assertSame( $result['start'], $result['end'] );
		self::assertTrue( $result['page'] );
	}

	/**
	 * A setting whose name merely *ends* like bookkeeping is a setting (A2).
	 *
	 * The ignore-list matched a list of suffixes, so a real theme option called
	 * `custom_assets_files` — a file name, not a hash — was swallowed by `_files`
	 * and a change to it never purged: the site kept serving pages built with the
	 * old asset. The suffix rule now only accepts a value that really is a hash or a
	 * timestamp, and the bare suffixes that describe file lists are gone.
	 */
	public function test_a_divi_setting_whose_name_ends_like_bookkeeping_still_purges(): void {
		$admin = $this->site( array( 'is_admin' => true ) );

		$result = $this->change(
			$admin,
			array( 'custom_assets_files' => 'assets/a.css' ),
			array( 'custom_assets_files' => 'assets/b.css' )
		);

		self::assertSame( $result['start'] + 1, $result['end'], 'a real setting that names two different files changes the page' );
		self::assertFalse( $result['page'] );

		// The same name on the other build of the rule: a `_hash` suffix with a value
		// that is not a hash is not Divi's bookkeeping either.
		$hashed = $this->site( array( 'is_admin' => true ) );

		$second = $this->change(
			$hashed,
			array( 'custom_assets_hash' => 'assets/a.css' ),
			array( 'custom_assets_hash' => 'assets/b.css' )
		);

		self::assertSame( $second['start'] + 1, $second['end'], 'a hash-shaped key holding a file name is a setting' );
	}

	/**
	 * A real theme option saved from the admin still purges everything.
	 */
	public function test_a_divi_setting_saved_in_the_admin_purges_everything(): void {
		$harness = $this->site( array( 'is_admin' => true ) );

		$result = $this->change(
			$harness,
			array( 'divi_logo' => 'https://example.com/old.webp' ),
			array( 'divi_logo' => 'https://example.com/new.webp' )
		);

		self::assertSame( $result['start'] + 1, $result['end'], 'a setting that changes the header must invalidate the cache' );
		self::assertFalse( $result['page'] );
	}

	/**
	 * A setting plus bookkeeping in the same write is still a setting change.
	 */
	public function test_a_setting_changed_together_with_bookkeeping_purges(): void {
		$harness = $this->site( array( 'is_admin' => true ) );

		$result = $this->change(
			$harness,
			array(
				'divi_logo'            => 'https://example.com/old.webp',
				'static_css_file_hash' => 'aa11',
			),
			array(
				'divi_logo'            => 'https://example.com/new.webp',
				'static_css_file_hash' => 'bb22',
			)
		);

		self::assertSame( $result['start'] + 1, $result['end'] );
	}

	/**
	 * The render guard wins: a front-end request never purges, even for a real
	 * change, because deleting the page it is about to store is what broke warming.
	 */
	public function test_a_real_setting_written_during_a_render_still_does_not_purge(): void {
		$harness = $this->site( array( 'is_admin' => false ) );

		$result = $this->change(
			$harness,
			array( 'divi_logo' => 'https://example.com/old.webp' ),
			array( 'divi_logo' => 'https://example.com/new.webp' )
		);

		self::assertSame( $result['start'], $result['end'] );
		self::assertTrue( $result['page'] );
	}

	/**
	 * Cron and WP-CLI are not page renders: they keep their purge.
	 */
	public function test_cron_and_ajax_requests_still_purge_a_real_change(): void {
		$cron = $this->site(
			array(
				'is_admin'   => false,
				'doing_cron' => true,
			)
		);

		$before = array( 'divi_logo' => 'old.webp' );
		$after  = array( 'divi_logo' => 'new.webp' );

		$cron_result = $this->change( $cron, $before, $after );

		self::assertSame( $cron_result['start'] + 1, $cron_result['end'], 'a cron request is a background job, not a render' );

		$ajax = $this->site(
			array(
				'is_admin'   => false,
				'doing_ajax' => true,
			)
		);

		$ajax_result = $this->change( $ajax, $before, $after );

		self::assertSame( $ajax_result['start'] + 1, $ajax_result['end'], 'a save from the Visual Builder arrives as an AJAX request' );
	}

	/**
	 * Divi wraps each stored value with `last_saved`: only that timestamp moving is
	 * not a change to the page.
	 */
	public function test_the_last_saved_wrapper_alone_is_not_a_change(): void {
		$harness = $this->site( array( 'is_admin' => true ) );

		$result = $this->change(
			$harness,
			array(
				'divi_logo' => array(
					'value'      => 'https://example.com/logo.webp',
					'last_saved' => 1700000000,
				),
			),
			array(
				'divi_logo' => array(
					'value'      => 'https://example.com/logo.webp',
					'last_saved' => 1800000000,
				),
			)
		);

		self::assertSame( $result['start'], $result['end'] );
		self::assertTrue( $result['page'] );
	}

	/**
	 * The same wrapper with a different value is a real change.
	 */
	public function test_the_last_saved_wrapper_does_not_hide_a_real_change(): void {
		$harness = $this->site( array( 'is_admin' => true ) );

		$result = $this->change(
			$harness,
			array(
				'divi_logo' => array(
					'value'      => 'https://example.com/old.webp',
					'last_saved' => 1700000000,
				),
			),
			array(
				'divi_logo' => array(
					'value'      => 'https://example.com/new.webp',
					'last_saved' => 1800000000,
				),
			)
		);

		self::assertSame( $result['start'] + 1, $result['end'] );
	}

	/**
	 * The render guard is about Divi's option, not a licence to skip every purge:
	 * the site-wide options keep working from any request.
	 */
	public function test_other_site_wide_options_still_purge_from_a_front_end_request(): void {
		$harness = $this->site( array( 'is_admin' => false ) );

		$page = $this->store( $harness );

		$result = $harness->run(
			<<<'PHP'
$start = \WeCache\Engine::generation();

\WeCache\Purge::on_option('blogname', 'Old', 'New');

return array('start' => $start, 'end' => \WeCache\Engine::generation());
PHP
		);

		self::assertSame( (int) $result['data']['start'] + 1, (int) $result['data']['end'] );
		self::assertFalse( is_file( $page ) );
	}
}
