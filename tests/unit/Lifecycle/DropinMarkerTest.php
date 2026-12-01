<?php
/**
 * Drop-in ownership marker (G2.2, M10).
 *
 * 0.3.0 decided "the drop-in is mine" by looking for the substring `We Cache`
 * anywhere in the first 2 KB, and uninstall used the same test. Two ways that
 * goes wrong: a foreign drop-in whose comment mentions us is adopted (and
 * deleted on uninstall), and our own file is assumed ours because of a comment.
 *
 * The contract fixes a positive marker: the exact header line
 * ` * We Cache drop-in revision: <N>` plus the class constant `REVISION = <N>`.
 * A drop-in written before the marker (the deployed 0.3.0 and the G1 build) is
 * recognised only through `final class We_Cache_Engine` together with its own
 * header, so an upgrade can still claim it.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Lifecycle;

use PHPUnit\Framework\TestCase;

final class DropinMarkerTest extends TestCase {

	private const MARKED = "<?php\n/**\n * We Cache — advanced-cache.php drop-in.\n *\n"
		. " * We Cache drop-in revision: 2\n"
		. " *\n * @package WeCache\n */\n\nfinal class We_Cache_Engine {\n\tconst REVISION = 2;\n}\n";

	/** The G1/0.3.0 shape: our engine, no revision marker yet. */
	private const LEGACY_OURS = "<?php\n/**\n * We Cache — advanced-cache.php drop-in.\n *\n * @package WeCache\n */\n\nfinal class We_Cache_Engine {\n}\n";

	/** The 0.1.0 shape: engine plus the old plugin name. */
	private const LEGACY_YOGI = "<?php\n/**\n * Yogi Performance cache\n */\n\nfinal class We_Cache_Engine {\n}\n";

	/** A foreign drop-in that merely talks about us. */
	private const FOREIGN_MENTION = "<?php\n/**\n * LiteSpeed Cache.\n *\n * Migrated from We Cache, see the site notes.\n */\n\nrequire_once __DIR__ . '/plugins/litespeed-cache/litespeed-cache.php';\n";

	/** Our header line, but no constant: a copy that is not a working engine. */
	private const MARKED_WITHOUT_CONSTANT = "<?php\n/**\n * We Cache drop-in revision: 2\n */\n\n// nothing else\n";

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
	 * @return array{ours: bool, owner: string, revision: int, removed: bool, error: string}
	 */
	private function inspect( string $installed ): array {
		$this->harness = new LifecycleHarness();

		$this->harness->write( $this->harness->wp_content() . '/advanced-cache.php', $installed );

		$result = $this->harness->run(
			<<<'PHP'
$status = \WeCache\Dropin::status();
$remove = \WeCache\Dropin::remove();

return array(
	'ours'     => $status['ours'],
	'owner'    => $status['owner'],
	'revision' => $status['revision'],
	'removed'  => true === $remove,
	'error'    => is_wp_error($remove) ? $remove->get_error_code() : '',
);
PHP
		);

		self::assertIsArray( $result['data'] );

		return $result['data'];
	}

	public function test_a_foreign_drop_in_that_mentions_us_is_not_ours(): void {
		$data = $this->inspect( self::FOREIGN_MENTION );

		self::assertFalse( $data['ours'] );
		self::assertSame( 'LiteSpeed Cache', $data['owner'] );
		self::assertFalse( $data['removed'], 'a foreign drop-in must never be deleted' );
		self::assertSame( 'we_cache_foreign_dropin', $data['error'] );
	}

	public function test_our_marked_drop_in_is_ours_and_is_removed(): void {
		$data = $this->inspect( self::MARKED );

		self::assertTrue( $data['ours'] );
		self::assertSame( 2, $data['revision'] );
		self::assertTrue( $data['removed'] );
	}

	public function test_the_pre_marker_engine_is_still_recognised(): void {
		$data = $this->inspect( self::LEGACY_OURS );

		self::assertTrue( $data['ours'], 'the deployed engine has to be upgradeable' );
		self::assertSame( 0, $data['revision'], 'no marker means revision 0' );
		self::assertTrue( $data['removed'] );
	}

	public function test_the_legacy_plugin_name_is_recognised(): void {
		$data = $this->inspect( self::LEGACY_YOGI );

		self::assertTrue( $data['ours'] );
		self::assertSame( 0, $data['revision'] );
	}

	public function test_the_header_line_alone_is_not_enough(): void {
		$data = $this->inspect( self::MARKED_WITHOUT_CONSTANT );

		self::assertFalse( $data['ours'], 'the marker is the line plus the constant' );
		self::assertFalse( $data['removed'] );
	}

	public function test_an_empty_file_left_by_a_removed_plugin_is_an_orphan(): void {
		$this->harness = new LifecycleHarness();

		$this->harness->write( $this->harness->wp_content() . '/advanced-cache.php', "\n\n" );

		$result = $this->harness->run(
			<<<'PHP'
$status = \WeCache\Dropin::status();

return array(
	'ours'   => $status['ours'],
	'orphan' => $status['orphan'],
);
PHP
		);

		self::assertFalse( $result['data']['ours'] );
		self::assertTrue( $result['data']['orphan'] );
	}
}
