<?php
/**
 * `wp we-cache status` says what is true, not what the switch was set to (T12/S15).
 *
 * Found live on staging (L27): with `WP_CACHE` rewritten to false, no
 * advanced-cache.php and zero stored pages, `status` printed
 *
 *     modo: serving (sirviendo cache)
 *     ...
 *     El motor entrega páginas guardadas.
 *
 * and exited 0. The switch in config.php was on, and the command reported the
 * switch instead of the site. Serving is a conjunction — `WP_CACHE` true, the
 * drop-in installed and ours, the engine on — so the mode is printed only when
 * all three hold, and otherwise the line names the requirement that is missing.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Cli;

use PHPUnit\Framework\TestCase;
use WeCache\Tests\Unit\Lifecycle\LifecycleHarness;

final class StatusTruthTest extends TestCase {

	private const OUR_DROPIN = "<?php\n/**\n * We Cache — advanced-cache.php drop-in.\n *\n * We Cache drop-in revision: 4\n *\n * @package WeCache\n */\n\nfinal class We_Cache_Engine {\n\tconst REVISION = 4;\n}\n";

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
	 * old code had every excuse to print "serving".
	 *
	 * @param array<string, mixed> $flags         Harness flags (WP_CACHE, http…).
	 * @param bool                 $dropin        Install our drop-in.
	 * @param bool                 $engine_active Value of the switch in config.php.
	 */
	private function site( array $flags, bool $dropin, bool $engine_active ): LifecycleHarness {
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

		if ( $dropin ) {
			$harness->write( $harness->wp_content() . '/advanced-cache.php', self::OUR_DROPIN );
		}

		return $harness;
	}

	/**
	 * S15: switch on, but WP_CACHE false and no drop-in: the mode reports the real
	 * state and names both missing requirements.
	 */
	public function test_a_broken_site_is_not_reported_as_serving(): void {
		$harness = $this->site( array( 'constants' => array( 'WP_CACHE' => false ) ), false, true );

		$result = $harness->run(
			<<<'PHP'
\WeCache\Cli::status();

return array(
	'lines' => array_column(\WP_CLI::$output, 'message'),
	'halt'  => $GLOBALS['we_cache_calls']['halt'] ?? 0,
);
PHP
		);

		$lines = $result['data']['lines'];
		$text  = implode( "\n", $lines );
		$mode  = '';

		foreach ( $lines as $line ) {
			if ( str_starts_with( $line, 'modo: ' ) ) {
				$mode = $line;
			}
		}

		self::assertStringNotContainsString( 'modo: serving', $text, 'the switch is not the state' );
		self::assertStringNotContainsString( 'El motor entrega páginas guardadas', $text );
		self::assertStringContainsString( 'modo: not-serving', $mode );
		self::assertStringContainsString( 'WP_CACHE', $mode, 'the mode names WP_CACHE' );
		self::assertStringContainsString( 'drop-in', $mode, 'the mode names the missing drop-in' );
		self::assertSame( 1, $result['data']['halt'], 'a site that is not serving exits non-zero' );
	}

	/**
	 * The "unless" of S15: with the three requirements met the mode is serving and
	 * the exit code is zero.
	 */
	public function test_a_site_that_really_serves_still_reports_serving(): void {
		$harness = $this->site( array( 'constants' => array( 'WP_CACHE' => true ) ), true, true );

		$result = $harness->run(
			<<<'PHP'
\WeCache\Cli::status();

return array(
	'lines' => array_column(\WP_CLI::$output, 'message'),
	'halt'  => $GLOBALS['we_cache_calls']['halt'] ?? 0,
);
PHP
		);

		$text = implode( "\n", $result['data']['lines'] );

		self::assertStringContainsString( 'modo: serving (sirviendo cache)', $text );
		self::assertStringContainsString( 'El motor entrega páginas guardadas', $text );
		self::assertSame( 0, $result['data']['halt'] );
	}

	/**
	 * The previous behaviour of an installed-but-off site is unchanged: the mode is
	 * log-only and the alarm exits non-zero.
	 */
	public function test_an_installed_but_switched_off_site_keeps_reporting_log_only(): void {
		$harness = $this->site( array( 'constants' => array( 'WP_CACHE' => true ) ), true, false );

		$result = $harness->run(
			<<<'PHP'
\WeCache\Cli::status();

return array(
	'lines' => array_column(\WP_CLI::$output, 'message'),
	'halt'  => $GLOBALS['we_cache_calls']['halt'] ?? 0,
);
PHP
		);

		$text = implode( "\n", $result['data']['lines'] );

		self::assertStringContainsString( 'modo: log-only', $text );
		self::assertStringNotContainsString( 'El motor entrega páginas guardadas', $text );
		self::assertSame( 1, $result['data']['halt'] );
	}
}
