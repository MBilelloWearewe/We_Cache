<?php
/**
 * Drop-in revision and self-update (G2.1, T2.2, C4).
 *
 * The drop-in is installed by copying a template into `wp-content/advanced-cache.php`
 * and from then on WordPress loads the installed copy, not the template. 0.3.0
 * had no version anywhere, so an updated plugin kept running the old engine
 * until somebody remembered to reinstall it by hand — and after a security fix
 * the site kept serving with the vulnerable copy.
 *
 * The contract (shared with the engine worker) is a header line
 * ` * We Cache drop-in revision: <N>` plus a class constant `REVISION = <N>`.
 * This suite fixes the plugin side: read both revisions, reinstall when the
 * installed one is lower, never touch a foreign drop-in, and write atomically.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Lifecycle;

use PHPUnit\Framework\TestCase;

final class DropinRevisionTest extends TestCase {

	/** A drop-in of ours at the given revision. */
	private static function dropin( int $revision ): string {
		return "<?php\n/**\n * We Cache — advanced-cache.php drop-in.\n *\n"
			. " * We Cache drop-in revision: {$revision}\n"
			. " *\n * @package WeCache\n */\n\n"
			. "final class We_Cache_Engine {\n\tconst REVISION = {$revision};\n}\n";
	}

	private const FOREIGN = "<?php\n/**\n * WP Rocket advanced-cache.php.\n *\n"
		. " * Note: We Cache was installed here once.\n */\n\n// rocket bootstrap\n";

	private LifecycleHarness $harness;

	protected function tearDown(): void {
		if ( isset( $this->harness ) ) {
			$tmp = $this->harness->temp_dir();

			$this->harness->cleanup();

			self::assertDirectoryDoesNotExist( $tmp );
		}

		parent::tearDown();
	}

	private function harness_with( string $installed, int $template_revision ): LifecycleHarness {
		$this->harness = new LifecycleHarness();
		$harness       = $this->harness;

		$source = $harness->path( 'drop-in-template.php' );

		$harness->write( $source, self::dropin( $template_revision ) );
		$harness->write( $harness->wp_content() . '/advanced-cache.php', $installed );

		// The source seam is resolved when the plugin reads it, so the path only
		// has to be in place before the snippet runs.
		$harness->set_flag( 'constants', array( 'WE_CACHE_DROPIN_SOURCE' => $source ) );

		return $harness;
	}

	public function test_a_lower_installed_revision_is_reinstalled_from_the_template(): void {
		$harness = $this->harness_with( self::dropin( 1 ), 2 );

		$result = $harness->run(
			<<<'PHP'
return array(
	'needs'     => \WeCache\Dropin::needs_upgrade(),
	'upgraded'  => \WeCache\Dropin::maybe_upgrade(),
	'installed' => \WeCache\Dropin::installed_revision(),
	'template'  => \WeCache\Dropin::template_revision(),
	'ours'      => \WeCache\Dropin::status()['ours'],
);
PHP
		);

		self::assertTrue( $result['data']['needs'], 'a revision behind the template must want an upgrade' );
		self::assertTrue( $result['data']['upgraded'] );
		self::assertSame( 2, $result['data']['installed'] );
		self::assertSame( 2, $result['data']['template'] );
		self::assertTrue( $result['data']['ours'] );
		self::assertSame(
			md5( $harness->read( $harness->path( 'drop-in-template.php' ) ) ),
			md5( $harness->read( $harness->wp_content() . '/advanced-cache.php' ) ),
			'the installed drop-in must be the template bytes'
		);
	}

	public function test_an_up_to_date_drop_in_is_not_rewritten(): void {
		$harness = $this->harness_with( self::dropin( 2 ), 2 );

		$before = $harness->read( $harness->wp_content() . '/advanced-cache.php' );
		$mtime  = (int) filemtime( $harness->wp_content() . '/advanced-cache.php' );
		sleep( 1 );

		$result = $harness->run(
			<<<'PHP'
return array(
	'needs'    => \WeCache\Dropin::needs_upgrade(),
	'upgraded' => \WeCache\Dropin::maybe_upgrade(),
);
PHP
		);

		self::assertFalse( $result['data']['needs'] );
		self::assertFalse( $result['data']['upgraded'] );
		self::assertSame( $before, $harness->read( $harness->wp_content() . '/advanced-cache.php' ) );
		self::assertSame( $mtime, (int) filemtime( $harness->wp_content() . '/advanced-cache.php' ) );
	}

	public function test_a_foreign_drop_in_is_never_upgraded_nor_replaced(): void {
		$harness = $this->harness_with( self::FOREIGN, 2 );

		$result = $harness->run(
			<<<'PHP'
$install = \WeCache\Dropin::install();

return array(
	'needs'   => \WeCache\Dropin::needs_upgrade(),
	'upgrade' => \WeCache\Dropin::maybe_upgrade(),
	'install' => array(
		'error'   => is_wp_error($install),
		'message' => is_wp_error($install) ? $install->get_error_message() : '',
	),
	'ours'    => \WeCache\Dropin::status()['ours'],
	'owner'   => \WeCache\Dropin::status()['owner'],
);
PHP
		);

		self::assertFalse( $result['data']['needs'], 'a foreign drop-in is not ours to upgrade' );
		self::assertFalse( $result['data']['upgrade'] );
		self::assertTrue( $result['data']['install']['error'] );
		self::assertNotSame( '', $result['data']['install']['message'] );
		self::assertFalse( $result['data']['ours'] );
		self::assertSame( 'WP Rocket', $result['data']['owner'] );
		self::assertSame( self::FOREIGN, $harness->read( $harness->wp_content() . '/advanced-cache.php' ) );
	}

	public function test_the_install_leaves_no_temporary_file_behind(): void {
		$harness = $this->harness_with( self::dropin( 1 ), 2 );

		$result = $harness->run(
			<<<'PHP'
\WeCache\Dropin::maybe_upgrade();

return array('files' => array_values(array_map('basename', (array) glob(WP_CONTENT_DIR . '/*'))));
PHP
		);

		self::assertSame( array( 'advanced-cache.php', 'cache' ), array_values( array_diff( $result['data']['files'], array() ) ) );
	}

	public function test_the_plugin_upgrades_the_drop_in_on_an_admin_request_only(): void {
		$admin = $this->harness_with( self::dropin( 1 ), 2 );

		$admin_result = $admin->run( "\WeCache\Plugin::maybe_upgrade_dropin();\n\nreturn array('revision' => \WeCache\Dropin::installed_revision());" );

		self::assertSame( 2, $admin_result['data']['revision'], 'an admin request replaces the stale engine' );

		$front = $this->harness_with( self::dropin( 1 ), 2 );
		$front->set_flag( 'is_admin', false );

		$front_result = $front->run( "\WeCache\Plugin::maybe_upgrade_dropin();\n\nreturn array('revision' => \WeCache\Dropin::installed_revision());" );

		self::assertSame( 1, $front_result['data']['revision'], 'a front-end request never pays for a write' );
	}
	public function test_a_missing_drop_in_is_reported_as_not_installed(): void {
		$harness = new LifecycleHarness(
			array( 'constants' => array( 'WE_CACHE_DROPIN_SOURCE' => '' ) )
		);

		$result = $harness->run(
			<<<'PHP'
return array(
	'status'  => \WeCache\Dropin::status(),
	'needs'   => \WeCache\Dropin::needs_upgrade(),
	'template'=> \WeCache\Dropin::template_revision(),
);
PHP
		);

		self::assertFalse( $result['data']['status']['exists'] );
		self::assertFalse( $result['data']['needs'] );
	}
}
