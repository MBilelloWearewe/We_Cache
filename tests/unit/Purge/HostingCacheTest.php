<?php
/**
 * The purge reaches the hosting cache (G2.5, T4.4, Q1).
 *
 * On a real site a local purge emptied `pages/` and the next request still came back
 * `x-proxy-cache: HIT`: the copy lived in the SiteGround nginx, and only SG's
 * own purge invalidated it. Every purge therefore notifies the layer that is
 * actually present, and nothing when there is none.
 *
 * The contract with SG Optimizer is read-only: its public purge functions are
 * called, its settings are never written (D9).
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Purge;

use PHPUnit\Framework\TestCase;
use WeCache\Tests\Unit\Lifecycle\LifecycleHarness;

final class HostingCacheTest extends TestCase {

	private LifecycleHarness $harness;

	protected function tearDown(): void {
		if ( isset( $this->harness ) ) {
			$tmp = $this->harness->temp_dir();

			$this->harness->cleanup();

			self::assertDirectoryDoesNotExist( $tmp );
		}

		parent::tearDown();
	}

	private function harness(): LifecycleHarness {
		$this->harness = new LifecycleHarness();

		return $this->harness;
	}

	public function test_a_full_purge_calls_siteground_exactly_once(): void {
		$harness = $this->harness();

		$result = $harness->run(
			<<<'PHP'
$calls = array();

function sg_cachepress_purge_cache($url = '') {
	$GLOBALS['we_cache_sg'][] = $url;

	return true;
}

\WeCache\Purge::purge_all();

return array(
	'detected' => \WeCache\HostingCaches::detected(),
	'calls'    => $GLOBALS['we_cache_sg'] ?? array(),
);
PHP
		);

		self::assertContains( 'SiteGround Optimizer', $result['data']['detected'] );
		self::assertCount( 1, $result['data']['calls'], 'the whole cache is one SG purge, not one per page' );
	}

	public function test_a_targeted_purge_passes_the_url_to_siteground(): void {
		$harness = $this->harness();

		$result = $harness->run(
			<<<'PHP'
function sg_cachepress_purge_cache($url = '') {
	$GLOBALS['we_cache_sg'][] = $url;

	return true;
}

\WeCache\Purge::purge_paths(array('/terminos-de-uso/'));

return array('calls' => $GLOBALS['we_cache_sg'] ?? array());
PHP
		);

		self::assertSame( array( 'https://example.com/terminos-de-uso/' ), $result['data']['calls'] );
	}

	public function test_without_a_hosting_cache_nothing_is_called(): void {
		$harness = $this->harness();

		$result = $harness->run(
			<<<'PHP'
\WeCache\Purge::purge_all();
\WeCache\Purge::purge_paths(array('/terminos-de-uso/'));

return array(
	'detected' => \WeCache\HostingCaches::detected(),
	'http'     => $GLOBALS['we_cache_calls']['http'] ?? array(),
);
PHP
		);

		self::assertSame( array(), $result['data']['detected'] );
		self::assertSame( array(), $result['data']['http'], 'no configured proxy means no request at all' );
	}

	public function test_the_configured_proxy_receives_a_purge(): void {
		$harness = $this->harness();

		$harness->write(
			$harness->cache_root() . '/config.php',
			"<?php\nreturn array('schema' => 2, 'purge_proxy_url' => 'https://proxy.example.test/purge', 'purge_proxy_method' => 'PURGE');\n"
		);

		$result = $harness->run(
			<<<'PHP'
\WeCache\Purge::purge_all();

return array(
	'http'     => $GLOBALS['we_cache_calls']['http'] ?? array(),
	'detected' => \WeCache\HostingCaches::detected(),
);
PHP
		);

		self::assertCount( 1, $result['data']['http'] );
		self::assertSame( 'https://proxy.example.test/purge', $result['data']['http'][0]['url'] );
		self::assertSame( 'PURGE', $result['data']['http'][0]['method'] );
	}

	public function test_a_relative_proxy_value_is_ignored(): void {
		$harness = $this->harness();

		$harness->write(
			$harness->cache_root() . '/config.php',
			"<?php\nreturn array('schema' => 2, 'purge_proxy_url' => '/purge');\n"
		);

		$result = $harness->run(
			<<<'PHP'
\WeCache\Purge::purge_all();

return array('http' => $GLOBALS['we_cache_calls']['http'] ?? array());
PHP
		);

		self::assertSame( array(), $result['data']['http'] );
	}

	public function test_siteground_settings_are_never_written(): void {
		$harness = $this->harness();

		$harness->set_options( array( 'siteground_optimizer_file_caching' => 1 ) );

		$harness->run(
			<<<'PHP'
function sg_cachepress_purge_cache($url = '') { return true; }

\WeCache\Purge::purge_all();

return array();
PHP
		);

		self::assertSame( array( 'siteground_optimizer_file_caching' => 1 ), $harness->options() );
	}
}
