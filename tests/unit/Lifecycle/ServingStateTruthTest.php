<?php
/**
 * The panel and Site Health say what is true, not what the switch was set to (T14/S17).
 *
 * `Admin::serving_state()` is the single source the panel, the persistent notice,
 * Site Health and `wp we-cache status` all read. Until T14 it answered from the
 * engine switch alone, so a site whose `WP_CACHE` was false and whose drop-in was
 * gone still painted "sirviendo cache" / "El motor entrega páginas guardadas" and
 * told the operator everything was fine (L27, L29). Serving is a conjunction —
 * `WP_CACHE` true, an `advanced-cache.php` that is this plugin's, and the engine
 * on — so the function itself must never claim it when one of the three is
 * missing, and must name the one that is.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Lifecycle;

use PHPUnit\Framework\TestCase;

final class ServingStateTruthTest extends TestCase {

	private const OUR_DROPIN = "<?php\n/**\n * We Cache — advanced-cache.php drop-in.\n *\n * We Cache drop-in revision: 4\n *\n * @package WeCache\n */\n\nfinal class We_Cache_Engine {\n\tconst REVISION = 4;\n}\n";

	private const FOREIGN_DROPIN = "<?php\n/**\n * Plugin Name: Someone Else Cache\n */\n\nfinal class Someone_Else_Cache {}\n";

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
	 * A site whose engine switch says on and whose counters show traffic, so the
	 * switch alone has every excuse to claim it is serving.
	 *
	 * @param array<string, mixed> $flags         Harness flags (WP_CACHE…).
	 * @param string               $dropin        Drop-in body to install; empty for none.
	 * @param bool                 $engine_active Value of the switch in config.php.
	 */
	private function site( array $flags, string $dropin, bool $engine_active ): LifecycleHarness {
		$this->harness = new LifecycleHarness( $flags );

		$harness = $this->harness;

		$harness->write(
			$harness->cache_root() . '/config.php',
			"<?php\nreturn array('schema' => 2, 'active' => " . ( $engine_active ? 'true' : 'false' ) . ", 'generation' => 3);\n"
		);

		$harness->write(
			$harness->cache_root() . '/private/stats.php',
			"<?php exit; ?>\n{\"since\":" . time() . ',"generation":3,"hit":9,"miss":3,"stored":3,"bypass":{}}'
		);

		if ( '' !== $dropin ) {
			$harness->write( $harness->wp_content() . '/advanced-cache.php', $dropin );
		}

		return $harness;
	}

	/**
	 * S17: switch on, but `WP_CACHE` false and no drop-in. The function the panel
	 * and Site Health call must not answer `serving` or `stalled`, must name both
	 * missing requirements and must carry the alarm.
	 */
	public function test_the_panel_and_site_health_never_claim_serving_on_a_broken_site(): void {
		$harness = $this->site( array( 'constants' => array( 'WP_CACHE' => false ) ), '', true );

		$result = $harness->run(
			<<<'PHP'
return array(
	'state'  => \WeCache\Admin::serving_state(),
	'health' => \WeCache\Admin::site_health_serving(),
);
PHP
		);

		$state  = $result['data']['state'];
		$health = $result['data']['health'];

		self::assertNotSame( 'serving', $state['mode'], 'the switch is not the state' );
		self::assertNotSame( 'stalled', $state['mode'] );
		self::assertSame( 'not-serving', $state['mode'] );
		self::assertStringContainsString( 'WP_CACHE', (string) $state['message'], 'the message names WP_CACHE' );
		self::assertStringContainsString( 'advanced-cache.php', (string) $state['message'], 'the message names the missing drop-in' );
		self::assertStringContainsString( 'WP_CACHE', (string) $state['label'], 'the label names WP_CACHE' );
		self::assertStringNotContainsString( 'El motor entrega páginas guardadas', (string) $state['message'] );
		self::assertTrue( $state['alarm'], 'a site that is not serving is an alarm' );
		self::assertSame( 1, $state['exit_code'] );

		self::assertSame( 'recommended', $health['status'], 'Site Health repeats the same verdict' );
		self::assertStringContainsString( 'WP_CACHE', (string) $health['description'] );
	}

	/**
	 * The same conjunction, one requirement short: `WP_CACHE` is fine and the
	 * engine is on, but the drop-in in place belongs to another plugin.
	 */
	public function test_a_foreign_drop_in_is_not_reported_as_serving(): void {
		$harness = $this->site( array( 'constants' => array( 'WP_CACHE' => true ) ), self::FOREIGN_DROPIN, true );

		$result = $harness->run( 'return \WeCache\Admin::serving_state();' );

		self::assertSame( 'not-serving', $result['data']['mode'] );
		self::assertStringContainsString( 'drop-in', (string) $result['data']['message'] );
		self::assertTrue( $result['data']['alarm'] );
		self::assertSame( 1, $result['data']['exit_code'] );
	}

	/**
	 * The "unless" of S17: with the three requirements met the function still says
	 * serving, silently and with a zero exit code.
	 */
	public function test_the_healthy_conjunction_still_reports_serving(): void {
		$harness = $this->site( array( 'constants' => array( 'WP_CACHE' => true ) ), self::OUR_DROPIN, true );

		$result = $harness->run( 'return \WeCache\Admin::serving_state();' );

		self::assertSame(
			array(
				'mode'      => 'serving',
				'label'     => 'sirviendo cache',
				'message'   => 'El motor entrega páginas guardadas.',
				'alarm'     => false,
				'exit_code' => 0,
			),
			$result['data']
		);
	}
}
