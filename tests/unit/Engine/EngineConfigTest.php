<?php
/**
 * The engine settings the drop-in reads, with their defaults and sanitizers.
 *
 * The drop-in runs before WordPress, so every value it needs has to be in
 * `config.php`; the plugin is the only thing allowed to write that file, and it
 * is therefore the only thing that can guarantee the values are sane. The keys
 * added by G3 are: `ttl` (G3.1), `mobile_variant` (G3.2), `ignored_query_params`
 * (G3.3), `bypass_cookies` and `vary_cookies` (G3.7), plus `cache_control` and
 * `s_maxage` for the response validators of G3.5.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Engine;

use PHPUnit\Framework\TestCase;
use WeCache\Tests\Unit\Cache\PluginHarness;

final class EngineConfigTest extends TestCase {

	private PluginHarness $harness;

	protected function setUp(): void {
		parent::setUp();

		$this->harness = new PluginHarness();
	}

	protected function tearDown(): void {
		$tmp = $this->harness->temp_dir();

		$this->harness->cleanup();

		self::assertDirectoryDoesNotExist( $tmp );

		parent::tearDown();
	}

	/**
	 * Every key the drop-in reads has a default, and the defaults are safe.
	 */
	public function test_the_defaults_cover_the_engine_keys(): void {
		$defaults = $this->harness->run( 'return \WeCache\RuntimeConfig::defaults();' )['data'];

		self::assertIsArray( $defaults );
		self::assertSame( 36000, $defaults['ttl'], 'ten hours: the nonce lifetime of a Divi page (G3.1)' );
		self::assertTrue( $defaults['mobile_variant'], 'Divi needs a separate mobile document (G3.2)' );
		self::assertSame( array(), $defaults['vary_cookies'], 'no cookie splits the cache unless it is asked for (G3.7)' );
		self::assertSame( 'max-age=0, must-revalidate', $defaults['cache_control'] );
		self::assertSame( 0, $defaults['s_maxage'], 'shared caching is opt-in (G3.5)' );

		self::assertContains( 'utm_*', $defaults['ignored_query_params'] );
		self::assertContains( 'gclid', $defaults['ignored_query_params'] );
		self::assertContains( '_gl', $defaults['ignored_query_params'] );

		foreach ( array( 'wordpress_logged_in_', 'wordpress_sec_', 'wp-postpass_', 'wp-resetpass-' ) as $cookie ) {
			self::assertContains( $cookie, $defaults['bypass_cookies'], $cookie . ' can never be removed from the bypass list' );
		}
	}

	/**
	 * The lifetime fits between the one-hour floor and a month, and `0` means
	 * "never expire".
	 */
	public function test_the_lifetime_is_clamped(): void {
		$result = $this->harness->run(
			<<<'PHP'
return array(
	'zero'    => \WeCache\RuntimeConfig::sanitize_ttl(0),
	'below'   => \WeCache\RuntimeConfig::sanitize_ttl(60),
	'valid'   => \WeCache\RuntimeConfig::sanitize_ttl(7200),
	'nonsense' => \WeCache\RuntimeConfig::sanitize_ttl('soon'),
	'huge'    => \WeCache\RuntimeConfig::sanitize_ttl(99999999),
	'default' => \WeCache\RuntimeConfig::DEFAULT_TTL,
	'min'     => \WeCache\RuntimeConfig::MIN_TTL,
	'max'     => \WeCache\RuntimeConfig::MAX_TTL,
);
PHP
		);

		$data = $result['data'];

		self::assertSame( 0, $data['zero'] );
		self::assertSame( $data['min'], $data['below'] );
		self::assertSame( 7200, $data['valid'] );
		self::assertSame( $data['default'], $data['nonsense'] );
		self::assertSame( $data['max'], $data['huge'] );
		self::assertSame( 36000, $data['default'] );
		self::assertSame( 3600, $data['min'] );
		self::assertSame( 2592000, $data['max'] );
	}

	/**
	 * Lists are trimmed, lower-cased, de-duplicated and bounded.
	 */
	public function test_lists_are_normalised(): void {
		$result = $this->harness->run(
			<<<'PHP'
return array(
	'params'  => \WeCache\RuntimeConfig::sanitize_list(array(' UTM_* ', '', 'ref', 'ref', 5, "bad\nvalue")),
	'cookies' => \WeCache\RuntimeConfig::sanitize_list(array(' My_Session ', 'my_session', 'wp-postpass_')),
	'nested'  => \WeCache\RuntimeConfig::sanitize_list('not-a-list'),
	'toggle'  => array(
		'on'  => \WeCache\RuntimeConfig::sanitize_mobile_variant('1'),
		'off' => \WeCache\RuntimeConfig::sanitize_mobile_variant('0'),
		'missing' => \WeCache\RuntimeConfig::sanitize_mobile_variant(null),
	),
	'control' => array(
		'value'  => \WeCache\RuntimeConfig::sanitize_cache_control("max-age=60\r\nX-Evil: 1"),
		'empty'  => \WeCache\RuntimeConfig::sanitize_cache_control(''),
		'long'   => strlen(\WeCache\RuntimeConfig::sanitize_cache_control(str_repeat('a', 500))),
	),
	's_maxage' => array(
		'negative' => \WeCache\RuntimeConfig::sanitize_s_maxage(-5),
		'numeric'  => \WeCache\RuntimeConfig::sanitize_s_maxage('3600'),
		'nonsense' => \WeCache\RuntimeConfig::sanitize_s_maxage('soon'),
	),
);
PHP
		);

		$data = $result['data'];

		self::assertSame( array( 'utm_*', 'ref', '5', 'badvalue' ), $data['params'] );
		self::assertSame( array( 'my_session', 'wp-postpass_' ), $data['cookies'] );
		self::assertSame( array(), $data['nested'] );

		self::assertTrue( $data['toggle']['on'] );
		self::assertFalse( $data['toggle']['off'] );
		self::assertFalse( $data['toggle']['missing'] );

		self::assertStringStartsWith( 'max-age=60', $data['control']['value'] );
		self::assertStringNotContainsString( "\n", $data['control']['value'] );
		self::assertStringNotContainsString( "\r", $data['control']['value'] );
		self::assertSame( 'max-age=0, must-revalidate', $data['control']['empty'] );
		self::assertLessThanOrEqual( 200, $data['control']['long'] );

		self::assertSame( 0, $data['s_maxage']['negative'] );
		self::assertSame( 3600, $data['s_maxage']['numeric'] );
		self::assertSame( 0, $data['s_maxage']['nonsense'] );
	}

	/**
	 * The effective configuration is the stored value, sanitized, over the default.
	 */
	public function test_the_effective_configuration_sanitises_what_is_stored(): void {
		$result = $this->harness->run(
			<<<'PHP'
\WeCache\RuntimeConfig::merge(array(
	'ttl'                  => 60,
	'ignored_query_params' => array(' Ref ', 'ref'),
	'bypass_cookies'       => array('my_session'),
	's_maxage'             => -1,
	'generation'           => 4,
));

$config = \WeCache\RuntimeConfig::engine_config();

return array(
	'ttl'        => $config['ttl'],
	'params'     => $config['ignored_query_params'],
	'cookies'    => $config['bypass_cookies'],
	's_maxage'   => $config['s_maxage'],
	'generation' => $config['generation'],
	'helper'     => \WeCache\RuntimeConfig::ttl(),
	'defaults'   => \WeCache\RuntimeConfig::defaults(),
);
PHP
		);

		$data = $result['data'];

		self::assertSame( 3600, $data['ttl'] );
		self::assertSame( array( 'ref' ), $data['params'] );
		self::assertSame( array( 'my_session' ), $data['cookies'] );
		self::assertSame( 0, $data['s_maxage'] );
		self::assertSame( 4, $data['generation'], 'keys the plugin does not own are untouched' );
		self::assertSame( 3600, $data['helper'] );
	}

	/**
	 * The keys the purge proxy and the preloader read, with their defaults.
	 *
	 * `HostingCaches` and `Preloader` read them with a default of their own, so an
	 * absent key must mean the same thing here: no proxy endpoint, `PURGE` as the
	 * method, warmup on with an empty queue, sitemap verification on.
	 */
	public function test_the_purge_and_preload_keys_have_defaults(): void {
		$defaults = $this->harness->run( 'return \WeCache\RuntimeConfig::defaults();' )['data'];

		self::assertIsArray( $defaults );

		self::assertSame( '', $defaults['purge_proxy_url'], 'no generic proxy unless the operator pastes one' );
		self::assertSame( 'PURGE', $defaults['purge_proxy_method'] );
		self::assertSame( '', $defaults['preload_sitemap'] );
		self::assertTrue( $defaults['preload_sslverify'], 'a warmup verifies TLS unless told otherwise' );

		self::assertSame(
			array(
				'enabled' => true,
				'queue'   => array(),
				'done'    => 0,
				'failed'  => 0,
				'blocked' => false,
				'last'    => 0,
				'sitemap' => '',
			),
			$defaults['preload'],
			'the shape is the one WeCache\Preload::state() reads'
		);
	}

	/**
	 * A URL the plugin would call has to be an absolute http(s) one.
	 */
	public function test_urls_are_absolute_http_or_https(): void {
		$result = $this->harness->run(
			<<<'PHP'
return array(
	'https'    => \WeCache\RuntimeConfig::sanitize_url('https://example.com/purge'),
	'http'     => \WeCache\RuntimeConfig::sanitize_url('http://proxy.internal:6081/purge'),
	'trimmed'  => \WeCache\RuntimeConfig::sanitize_url('  https://example.com/purge  '),
	'ftp'      => \WeCache\RuntimeConfig::sanitize_url('ftp://evil.test/purge'),
	'relative' => \WeCache\RuntimeConfig::sanitize_url('/purge'),
	'scheme'   => \WeCache\RuntimeConfig::sanitize_url('javascript:alert(1)'),
	'space'    => \WeCache\RuntimeConfig::sanitize_url("https://a.test/purge X"),
	'control'  => \WeCache\RuntimeConfig::sanitize_url("https://a.test/purge
X-Evil: 1"),
	'empty'    => \WeCache\RuntimeConfig::sanitize_url(''),
	'array'    => \WeCache\RuntimeConfig::sanitize_url(array('https://a.test/')),
	'long'     => strlen(\WeCache\RuntimeConfig::sanitize_url('https://a.test/' . str_repeat('a', 4000))),
);
PHP
		);

		$data = $result['data'];

		self::assertSame( 'https://example.com/purge', $data['https'] );
		self::assertSame( 'http://proxy.internal:6081/purge', $data['http'] );
		self::assertSame( 'https://example.com/purge', $data['trimmed'] );
		self::assertSame( '', $data['ftp'] );
		self::assertSame( '', $data['relative'] );
		self::assertSame( '', $data['scheme'] );
		self::assertSame( '', $data['space'] );
		self::assertSame( '', $data['control'] );
		self::assertSame( '', $data['empty'] );
		self::assertSame( '', $data['array'] );
		self::assertLessThanOrEqual( 2000, $data['long'] );
	}

	/**
	 * The proxy method is one of the two a cache understands.
	 */
	public function test_the_proxy_method_is_one_of_the_known_ones(): void {
		$result = $this->harness->run(
			<<<'PHP'
return array(
	'purge'   => \WeCache\RuntimeConfig::sanitize_proxy_method('purge'),
	'ban'     => \WeCache\RuntimeConfig::sanitize_proxy_method(' BAN '),
	'get'     => \WeCache\RuntimeConfig::sanitize_proxy_method('GET'),
	'post'    => \WeCache\RuntimeConfig::sanitize_proxy_method('post'),
	'unknown' => \WeCache\RuntimeConfig::sanitize_proxy_method('DELETE'),
	'empty'   => \WeCache\RuntimeConfig::sanitize_proxy_method(''),
	'array'   => \WeCache\RuntimeConfig::sanitize_proxy_method(array('BAN')),
);
PHP
		);

		$data = $result['data'];

		self::assertSame( 'PURGE', $data['purge'] );
		self::assertSame( 'BAN', $data['ban'] );
		self::assertSame( 'GET', $data['get'] );
		self::assertSame( 'PURGE', $data['post'], 'POST is not a purge method a cache understands' );
		self::assertSame( 'PURGE', $data['unknown'] );
		self::assertSame( 'PURGE', $data['empty'] );
		self::assertSame( 'PURGE', $data['array'] );
	}

	/**
	 * The warmup state has the shape `WeCache\Preload::state()` documents.
	 */
	public function test_the_preload_state_is_sanitised(): void {
		$result = $this->harness->run(
			<<<'PHP'
return array(
	'partial' => \WeCache\RuntimeConfig::sanitize_preload(array('queue' => array('https://a.test/uno/', 'not a url', 'https://a.test/uno/', ''), 'done' => 3)),
	'off'     => \WeCache\RuntimeConfig::sanitize_preload(array('enabled' => '0')),
	'blocked' => \WeCache\RuntimeConfig::sanitize_preload(array('blocked' => 1, 'failed' => -2, 'last' => '99', 'sitemap' => 'https://a.test/sitemap.xml')),
	'scalars' => \WeCache\RuntimeConfig::sanitize_preload('not an array'),
);
PHP
		);

		$data = $result['data'];

		self::assertSame(
			array(
				'enabled' => true,
				'queue'   => array( 'https://a.test/uno/' ),
				'done'    => 3,
				'failed'  => 0,
				'blocked' => false,
				'last'    => 0,
				'sitemap' => '',
			),
			$data['partial'],
			'the queue holds absolute URLs only, once each'
		);

		self::assertFalse( $data['off']['enabled'], 'an operator can switch the warmup off' );
		self::assertTrue( $data['blocked']['blocked'] );
		self::assertSame( 0, $data['blocked']['failed'], 'a counter is never negative' );
		self::assertSame( 99, $data['blocked']['last'] );
		self::assertSame( 'https://a.test/sitemap.xml', $data['blocked']['sitemap'] );
		self::assertTrue( $data['scalars']['enabled'] );
		self::assertSame( array(), $data['scalars']['queue'] );
	}

	/**
	 * TLS verification is on unless it is explicitly turned off.
	 */
	public function test_ssl_verification_defaults_to_on(): void {
		$result = $this->harness->run(
			<<<'PHP'
return array(
	'missing' => \WeCache\RuntimeConfig::sanitize_sslverify(null),
	'on'      => \WeCache\RuntimeConfig::sanitize_sslverify(true),
	'one'     => \WeCache\RuntimeConfig::sanitize_sslverify('1'),
	'off'     => \WeCache\RuntimeConfig::sanitize_sslverify('0'),
	'false'   => \WeCache\RuntimeConfig::sanitize_sslverify(false),
);
PHP
		);

		$data = $result['data'];

		self::assertTrue( $data['missing'] );
		self::assertTrue( $data['on'] );
		self::assertTrue( $data['one'] );
		self::assertFalse( $data['off'] );
		self::assertFalse( $data['false'] );
	}

	/**
	 * `engine_config()` is what the CLI and the panel read: sanitised, always.
	 */
	public function test_the_effective_configuration_includes_the_purge_and_preload_keys(): void {
		$result = $this->harness->run(
			<<<'PHP'
\WeCache\RuntimeConfig::merge(array(
	'purge_proxy_url'    => 'ftp://evil.test/purge',
	'purge_proxy_method' => 'ban',
	'preload_sitemap'    => 'https://example.com/sitemap_index.xml',
	'preload_sslverify'  => '0',
	'preload'            => array('enabled' => false, 'queue' => array('https://example.com/'), 'done' => 5),
));

$config = \WeCache\RuntimeConfig::engine_config();

return array(
	'url'      => $config['purge_proxy_url'],
	'method'   => $config['purge_proxy_method'],
	'sitemap'  => $config['preload_sitemap'],
	'ssl'      => $config['preload_sslverify'],
	'preload'  => $config['preload'],
	'toplevel' => array_key_exists('active', $config) && array_key_exists('ttl', $config),
);
PHP
		);

		$data = $result['data'];

		self::assertSame( '', $data['url'], 'a value that is not http(s) is no endpoint' );
		self::assertSame( 'BAN', $data['method'] );
		self::assertSame( 'https://example.com/sitemap_index.xml', $data['sitemap'] );
		self::assertFalse( $data['ssl'] );
		self::assertFalse( $data['preload']['enabled'] );
		self::assertSame( array( 'https://example.com/' ), $data['preload']['queue'] );
		self::assertSame( 5, $data['preload']['done'] );
		self::assertTrue( $data['toplevel'], 'the engine keys are still there' );
	}

	/**
	 * PRESERVE: merging one key keeps every other key exactly as it was.
	 */
	public function test_merging_a_key_preserves_the_rest(): void {
		$result = $this->harness->run(
			<<<'PHP'
\WeCache\Engine::enable();

\WeCache\RuntimeConfig::merge(array('ttl' => 7200, 'debug_until' => 99));
$first = \WeCache\RuntimeConfig::load();

\WeCache\RuntimeConfig::merge(array('mobile_variant' => false));
$second = \WeCache\RuntimeConfig::load();

return array('first' => $first, 'second' => $second);
PHP
		);

		$data = $result['data'];

		$first  = $data['first'];
		$second = $data['second'];

		self::assertSame( 7200, $first['ttl'] );
		self::assertSame( 99, $first['debug_until'] );
		self::assertTrue( $second['active'] );
		self::assertSame( 7200, $second['ttl'] );
		self::assertSame( 99, $second['debug_until'] );
		self::assertFalse( $second['mobile_variant'] );
		self::assertSame( $first['generation'], $second['generation'] );
		self::assertSame( $first['hosts'], $second['hosts'] );
	}
}
