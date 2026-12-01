<?php
/**
 * Living next to SiteGround Optimizer and other drop-in owners (G2.3, A8, Q1).
 *
 * Three things 0.3.0 got wrong:
 *
 * - `siteground_optimizer_file_caching` is the one option that makes SG
 *   Optimizer overwrite `advanced-cache.php`; the panel only printed a label.
 * - Nothing watched the drop-in, so when another plugin deleted or replaced it
 *   the cache disappeared silently.
 * - `WP_CACHE` was only rewritten when the line said `false`. On the site we
 *   measured the line
 *   already said `true` with `// By Speed Optimizer by SiteGround`, so the plugin
 *   never took ownership of it and deactivation would have left SG's line in
 *   place claiming a cache that no longer exists.
 *
 * The rule (D9) still holds: SG Optimizer options are read, never changed, and
 * the recommendation is text in the diagnostics.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Lifecycle;

use PHPUnit\Framework\TestCase;

final class SgCoexistenceTest extends TestCase {

	private const CONFIG_HEAD = "<?php\n";

	private const CONFIG_TAIL = "require_once ABSPATH . 'wp-settings.php';\n";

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
	 * @param array<string, mixed> $options Option table the stand-ins read.
	 */
	private function harness( array $options = array() ): LifecycleHarness {
		$this->harness = new LifecycleHarness();

		$this->harness->set_options( $options );

		return $this->harness;
	}

	/**
	 * @return array{status: string, contents: string}
	 */
	private function rewrite( string $line ): array {
		$config = self::CONFIG_HEAD . $line . "\n" . self::CONFIG_TAIL;

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Building the PHP snippet the harness runs.
		$literal = var_export( $config, true );

		$result = $this->harness()->run( 'return \WeCache\Config::rewrite_wp_cache(' . $literal . ');' );

		self::assertIsArray( $result['data'] );

		return $result['data'];
	}

	public function test_a_foreign_comment_on_a_true_line_is_taken_over(): void {
		$data = $this->rewrite( "define( 'WP_CACHE', true ); // By Speed Optimizer by SiteGround" );

		self::assertSame( 'rewritten', $data['status'] );
		self::assertStringContainsString( "define( 'WP_CACHE', true ); // Added by We Cache", $data['contents'] );
		self::assertStringNotContainsString( 'Speed Optimizer', $data['contents'] );
		self::assertSame( 1, substr_count( $data['contents'], 'WP_CACHE' ) );
	}

	public function test_a_false_line_with_a_foreign_comment_is_rewritten(): void {
		$data = $this->rewrite( "define( 'WP_CACHE', false ); // By Speed Optimizer" );

		self::assertSame( 'rewritten', $data['status'] );
		self::assertStringContainsString( "define( 'WP_CACHE', true ); // Added by We Cache", $data['contents'] );
		self::assertStringNotContainsString( 'Speed Optimizer', $data['contents'] );
	}

	public function test_a_line_the_operator_wrote_is_left_alone(): void {
		$data = $this->rewrite( "define( 'WP_CACHE', true );" );

		self::assertSame( 'already', $data['status'] );
	}

	public function test_our_own_line_is_already_done(): void {
		$data = $this->rewrite( "define( 'WP_CACHE', true ); // Added by We Cache" );

		self::assertSame( 'already', $data['status'] );
	}

	public function test_taking_over_the_line_records_ownership_so_deactivation_can_remove_it(): void {
		$this->harness();

		$path = $this->harness->abspath() . 'wp-config.php';

		$this->harness->write( $path, self::CONFIG_HEAD . "define( 'WP_CACHE', true ); // By Speed Optimizer\n" . self::CONFIG_TAIL );

		$result = $this->harness->run(
			<<<'PHP'
$ensure = \WeCache\Config::ensure_wp_cache();
$added  = (bool) get_option('we_cache_wp_cache_added');
$previous = (string) get_option('we_cache_wp_cache_previous');
$remove = \WeCache\Config::remove_wp_cache();
$after  = (string) @file_get_contents(ABSPATH . 'wp-config.php');

return array(
	'ensure'  => true === $ensure,
	'added'   => $added,
	'removed' => $remove,
	'after'   => $after,
	'previous' => (string) $previous,
	'still_owner' => (bool) get_option('we_cache_wp_cache_added'),
);
PHP
		);

		self::assertTrue( $result['data']['ensure'] );
		self::assertTrue( $result['data']['added'], 'the plugin took ownership of the line' );
		self::assertSame( "define( 'WP_CACHE', true ); // By Speed Optimizer", $result['data']['previous'], 'the exact line it took over is recorded' );
		self::assertTrue( $result['data']['removed'] );
		self::assertStringContainsString( "define( 'WP_CACHE', true ); // By Speed Optimizer", $result['data']['after'], 'deactivation restores the previous line instead of deleting it (L13)' );
		self::assertStringNotContainsString( 'Added by We Cache', $result['data']['after'] );
		self::assertStringContainsString( 'wp-settings.php', $result['data']['after'] );
		self::assertFalse( (bool) $result['data']['still_owner'], 'nothing left to claim once the line is back' );
	}

	public function test_the_operator_line_is_not_recorded_as_ours(): void {
		$this->harness();

		$path = $this->harness->abspath() . 'wp-config.php';

		$this->harness->write( $path, self::CONFIG_HEAD . "define( 'WP_CACHE', true );\n" . self::CONFIG_TAIL );

		$result = $this->harness->run(
			<<<'PHP'
$ensure = \WeCache\Config::ensure_wp_cache();

return array(
	'ensure' => true === $ensure,
	'added'  => (bool) get_option('we_cache_wp_cache_added'),
);
PHP
		);

		self::assertTrue( $result['data']['ensure'] );
		self::assertFalse( $result['data']['added'], 'a line the operator wrote is never claimed' );
	}

	public function test_siteground_file_caching_is_a_blocking_diagnostic(): void {
		$this->harness( array( 'siteground_optimizer_file_caching' => 1 ) );

		$result = $this->harness->run(
			<<<'PHP'
$report = \WeCache\Diagnostics::collect();

return array(
	'server'    => $report['siteground']['status'],
	'value'     => $report['siteground']['value'],
	'hint'      => $report['siteground']['hint'],
	'blocking'  => \WeCache\Diagnostics::count_blocking($report),
);
PHP
		);

		self::assertSame( 'fail', $result['data']['server'] );
		self::assertStringContainsString( 'reemplaz', (string) $result['data']['hint'] );
		self::assertGreaterThan( 0, (int) $result['data']['blocking'] );
	}

	public function test_siteground_without_file_caching_is_only_a_recommendation(): void {
		$this->harness(
			array(
				'siteground_optimizer_file_caching' => 0,
				'siteground_optimizer_enable_cache' => 0,
			)
		);

		$result = $this->harness->run(
			<<<'PHP'
$report = \WeCache\Diagnostics::collect();

return array(
	'status' => $report['siteground']['status'],
	'value'  => $report['siteground']['value'],
);
PHP
		);

		self::assertNotSame( 'fail', $result['data']['status'] );
		self::assertStringContainsString( 'file cache', (string) $result['data']['value'] );
	}

	public function test_the_diagnostics_never_write_a_siteground_option(): void {
		$this->harness(
			array(
				'siteground_optimizer_file_caching' => 0,
				'siteground_optimizer_enable_cache' => 1,
			)
		);

		$this->harness->run( 'return \WeCache\Diagnostics::collect();' );

		self::assertSame(
			array(
				'siteground_optimizer_file_caching' => 0,
				'siteground_optimizer_enable_cache' => 1,
			),
			$this->harness->options()
		);
	}

	public function test_the_watchdog_reports_a_missing_drop_in(): void {
		$this->harness();

		$result = $this->harness->run(
			<<<'PHP'
\WeCache\RuntimeConfig::merge(array('active' => true, 'schema' => \WeCache\RuntimeConfig::SCHEMA));

return array('notice' => \WeCache\Admin::dropin_watchdog());
PHP
		);

		self::assertStringContainsString( 'advanced-cache.php', (string) $result['data']['notice'] );
		self::assertStringContainsString( 'no está', (string) $result['data']['notice'] );
	}

	public function test_the_watchdog_reports_a_drop_in_owned_by_someone_else(): void {
		$this->harness();

		$this->harness->write(
			$this->harness->wp_content() . '/advanced-cache.php',
			"<?php\n/**\n * WP Rocket advanced-cache.php\n */\n"
		);

		$result = $this->harness->run(
			<<<'PHP'
\WeCache\RuntimeConfig::merge(array('active' => true, 'schema' => \WeCache\RuntimeConfig::SCHEMA));

return array('notice' => \WeCache\Admin::dropin_watchdog());
PHP
		);

		self::assertStringContainsString( 'WP Rocket', (string) $result['data']['notice'] );
	}

	public function test_the_watchdog_is_silent_when_our_drop_in_is_installed(): void {
		$this->harness();

		$this->harness->write(
			$this->harness->wp_content() . '/advanced-cache.php',
			"<?php\n/**\n * We Cache — advanced-cache.php drop-in.\n *\n * We Cache drop-in revision: 4\n *\n * @package WeCache\n */\n\nfinal class We_Cache_Engine {\n\tconst REVISION = 4;\n}\n"
		);

		$result = $this->harness->run( 'return array("notice" => \WeCache\Admin::dropin_watchdog());' );

		self::assertSame( '', $result['data']['notice'] );
	}

	/**
	 * The other half of L13: when there was no line at all, the plugin adds one and
	 * deactivation removes exactly that line. Nothing is restored because nothing
	 * was taken over.
	 */
	public function test_a_line_the_plugin_added_itself_is_removed_on_deactivation(): void {
		$this->harness();

		$path = $this->harness->abspath() . 'wp-config.php';

		$this->harness->write( $path, self::CONFIG_HEAD . self::CONFIG_TAIL );

		$result = $this->harness->run(
			<<<'PHP'
$ensure   = \WeCache\Config::ensure_wp_cache();
$added    = (bool) get_option('we_cache_wp_cache_added');
$previous = (string) get_option('we_cache_wp_cache_previous', '');
$remove   = \WeCache\Config::remove_wp_cache();
$after    = (string) @file_get_contents(ABSPATH . 'wp-config.php');

return array(
	'ensure'   => true === $ensure,
	'added'    => $added,
	'previous' => $previous,
	'removed'  => $remove,
	'after'    => $after,
);
PHP
		);

		self::assertTrue( $result['data']['ensure'] );
		self::assertTrue( $result['data']['added'] );
		self::assertSame( '', $result['data']['previous'], 'nothing was taken over' );
		self::assertTrue( $result['data']['removed'] );
		self::assertStringNotContainsString( 'WP_CACHE', $result['data']['after'] );
		self::assertStringContainsString( 'wp-settings.php', $result['data']['after'] );
	}
}
