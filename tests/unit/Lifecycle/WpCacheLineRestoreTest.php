<?php
/**
 * Deactivation puts back the WP_CACHE line exactly as it was found (T15/V3, S14).
 *
 * L13 decided that deactivating or uninstalling restores the line the plugin
 * took over instead of deleting it, so a site that had
 * `define( 'WP_CACHE', false ); // By Speed Optimizer by SiteGround` ends up as
 * it started. The independent verification (L31/V3) found the record was only
 * written when the taken-over line was `true`: with SiteGround's real `false`
 * line — the one SGO writes when it is deactivated — `remove_wp_cache()` found
 * no previous line and deleted it, leaving the site without the line its
 * operator had.
 *
 * The rule: whatever line is rewritten, true or false, is recorded verbatim and
 * restored verbatim.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Lifecycle;

use PHPUnit\Framework\TestCase;

final class WpCacheLineRestoreTest extends TestCase {

	/**
	 * The line SiteGround Optimizer leaves in wp-config.php when it is switched
	 * off, verbatim as it was found in the staging site (L27).
	 */
	private const SG_LINE = "define( 'WP_CACHE', false ); // By Speed Optimizer by SiteGround";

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
	 * V3/S14: `ensure_wp_cache()` rewrites the SiteGround `false` line to true and
	 * records it; `remove_wp_cache()` restores the file byte for byte.
	 */
	public function test_a_taken_over_false_line_is_restored_verbatim_on_deactivation(): void {
		$this->harness = new LifecycleHarness();

		$harness = $this->harness;

		$original = "<?php\n"
			. "define( 'DB_NAME', 'wp' );\n"
			. self::SG_LINE . "\n"
			. "define( 'DB_HOST', 'localhost' );\n"
			. "require_once ABSPATH . 'wp-settings.php';\n";

		$harness->write( $harness->abspath() . 'wp-config.php', $original );

		$result = $harness->run(
			<<<'PHP'
$ensure = \WeCache\Config::ensure_wp_cache();

$rewritten = (string) file_get_contents(ABSPATH . 'wp-config.php');
$previous  = (string) get_option('we_cache_wp_cache_previous', '');
$added     = (bool) get_option('we_cache_wp_cache_added');
$remove    = \WeCache\Config::remove_wp_cache();
$restored  = (string) file_get_contents(ABSPATH . 'wp-config.php');

return array(
	'ensure'    => true === $ensure,
	'rewritten' => $rewritten,
	'previous'  => $previous,
	'added'     => $added,
	'removed'   => $remove,
	'restored'  => $restored,
	'still_owner' => (bool) get_option('we_cache_wp_cache_added'),
);
PHP
		);

		$data = $result['data'];

		self::assertTrue( $data['ensure'] );
		self::assertStringContainsString( "define( 'WP_CACHE', true ); // Added by We Cache", $data['rewritten'], 'the false line is taken over' );
		self::assertStringNotContainsString( 'Speed Optimizer', $data['rewritten'] );
		self::assertTrue( $data['added'], 'the plugin took ownership of the line' );
		self::assertSame( self::SG_LINE, $data['previous'], 'the exact line it took over is recorded, false or true' );

		self::assertTrue( $data['removed'] );
		self::assertSame( $original, $data['restored'], 'deactivation restores the SiteGround line and changes no other byte' );
		self::assertFalse( $data['still_owner'], 'nothing is left claimed once the line is back' );
	}
}
