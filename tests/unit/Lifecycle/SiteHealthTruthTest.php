<?php
/**
 * Site Health repeats the mode, not just the alarm (T15/V2, S17).
 *
 * `Admin::serving_state()` became honest in T14, but the Site Health test kept
 * deriving its label and status from the `alarm` flag. Three modes are a real
 * problem that is not an alarm — `not-installed`, `dropin-foreign` and
 * `no-wp-cache` — so Site Health painted them as "We Cache está sirviendo
 * cache" with a green `good` badge: the same lie S17 forbids, in the screen a
 * site owner checks first (L31/V2).
 *
 * The rule: only `serving` is `good` and claims to be serving; every other mode
 * is `recommended` and says the cache is not serving.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Lifecycle;

use PHPUnit\Framework\TestCase;

final class SiteHealthTruthTest extends TestCase {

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
	 * A site in one exact state: the switch, the constant and the file on disk.
	 *
	 * @param bool   $wp_cache       Value of the WP_CACHE constant in this request.
	 * @param string $dropin         Drop-in body to install; empty for none.
	 * @param bool   $engine_active  Value of the switch in config.php.
	 */
	private function site( bool $wp_cache, string $dropin, bool $engine_active ): LifecycleHarness {
		$this->harness = new LifecycleHarness( array( 'constants' => array( 'WP_CACHE' => $wp_cache ) ) );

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
	 * @return array{state: array<string, mixed>, health: array<string, mixed>}
	 */
	private function health(): array {
		$result = $this->harness->run(
			<<<'PHP'
return array(
	'state'  => \WeCache\Admin::serving_state(),
	'health' => \WeCache\Admin::site_health_serving(),
);
PHP
		);

		return $result['data'];
	}

	/**
	 * The three modes that are a problem without being an alarm: Site Health must
	 * not paint any of them as a serving cache.
	 */
	public function test_the_modes_that_are_not_an_alarm_are_not_reported_as_serving(): void {
		$cases = array(
			// mode => [WP_CACHE constant, drop-in body, engine switch].
			'not-installed'  => array( true, '', false ),
			'dropin-foreign' => array( true, self::FOREIGN_DROPIN, false ),
			'no-wp-cache'    => array( false, self::OUR_DROPIN, false ),
		);

		foreach ( $cases as $expected_mode => $case ) {
			$this->site( $case[0], $case[1], $case[2] );

			$data = $this->health();

			self::assertSame( $expected_mode, $data['state']['mode'], 'the fixture really is in ' . $expected_mode );

			self::assertNotSame( 'good', $data['health']['status'], $expected_mode . ' is not a healthy cache' );
			self::assertSame( 'recommended', $data['health']['status'], $expected_mode . ' is a recommendation, not a silent pass' );
			self::assertStringNotContainsString(
				'está sirviendo cache',
				(string) $data['health']['label'],
				$expected_mode . ' must not claim the cache is serving'
			);
			self::assertNotSame( 'green', $data['health']['badge']['color'], $expected_mode . ' does not get the green badge' );
			self::assertStringContainsString( (string) $data['state']['message'], (string) $data['health']['description'], 'Site Health repeats the honest message' );

			$this->harness->cleanup();
		}
	}

	/**
	 * The "unless" of S17: a site that really serves keeps the good verdict.
	 */
	public function test_the_healthy_conjunction_is_still_good_and_says_it_serves(): void {
		$this->site( true, self::OUR_DROPIN, true );

		$data = $this->health();

		self::assertSame( 'serving', $data['state']['mode'] );
		self::assertSame( 'good', $data['health']['status'] );
		self::assertSame( 'We Cache está sirviendo cache', $data['health']['label'] );
		self::assertSame( 'green', $data['health']['badge']['color'] );
	}
}
