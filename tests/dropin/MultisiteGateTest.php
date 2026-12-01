<?php
/**
 * Multisite is not supported in v1, and the engine must not serve there
 * (G1.5, S-SEC4).
 *
 * A network that installs this plugin would share one `enabled` flag,
 * `generation` and `pages/` tree across every site, and a site administrator
 * could purge or stop the cache of the whole network. Until multisite behaviour
 * is designed and tested, the plugin refuses to enable the engine and the
 * drop-in refuses to serve, even if an older configuration says it is active.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\DropIn;

final class MultisiteGateTest extends DropInTestCase {

	/**
	 * Even with `active` true, a multisite configuration never serves.
	 */
	public function test_a_multisite_configuration_never_serves(): void {
		$this->harness->enable( array( 'multisite' => true ) );

		$body = '<html>network page</html>';
		$run  = $this->harness->run( '/', array(), $body );

		self::assertSame( 0, $run->exit_code, $run->stderr );
		self::assertSame( $body, $run->stdout );
		self::assertSame( 'skipped: multisite-unsupported', $this->harness->last_event() );
		self::assertSame( array(), $this->harness->page_files() );
	}

	/**
	 * A single site is unaffected: this gate is multisite-only.
	 */
	public function test_a_single_site_still_serves(): void {
		$this->harness->enable( array( 'multisite' => false ) );

		$this->harness->run( '/' );

		self::assertSame( 'stored', $this->harness->last_event() );
		self::assertCount( 1, $this->harness->stored_pages() );
	}
}
