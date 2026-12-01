<?php
/**
 * A site administrator never controls the network (G1.5, S-SEC4).
 *
 * Everything in 0.3.0 — the settings page, purging, enabling, the drop-in and
 * the `wp-config.php` write — was governed by `manage_options`. In a network
 * that capability belongs to every site administrator, and the engine state
 * (`enabled`, the generation, `pages/`) is shared by the whole network, so one
 * site admin could stop or flush every other site.
 *
 * Multisite is not supported in v1: the screen moves to the Network Admin,
 * requires `manage_network_options`, and the engine refuses to enable at all
 * until multisite behaviour is designed and tested.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Security;

use PHPUnit\Framework\TestCase;
use WeCache\Tests\Unit\Cache\PluginHarness;

final class MultisiteTest extends TestCase {

	private PluginHarness $harness;

	protected function tearDown(): void {
		if ( isset( $this->harness ) ) {
			$tmp = $this->harness->temp_dir();

			$this->harness->cleanup();

			self::assertDirectoryDoesNotExist( $tmp );
		}

		parent::tearDown();
	}

	/**
	 * @return array<string, mixed>
	 */
	private function site_admin_on_a_network(): array {
		$this->harness = new PluginHarness(
			array(
				'multisite'    => true,
				'super_admin'  => false,
				'capabilities' => array(
					'manage_options'         => true,
					'manage_network_options' => false,
				),
			)
		);

		$result = $this->harness->run(
			<<<'PHP'
\WeCache\Upgrade::maybe_run();

$enable  = \WeCache\Engine::enable();
$disable = \WeCache\Engine::disable();

return array(
	'enable'  => is_wp_error($enable) ? $enable->get_error_code() : 'ok',
	'disable' => is_wp_error($disable) ? $disable->get_error_code() : 'ok',
	'enabled' => \WeCache\Engine::is_enabled(),
	'cap'     => \WeCache\Admin::capability(),
	'network' => \WeCache\Admin::is_network_wide(),
	'notice'  => \WeCache\Admin::network_notice(),
);
PHP
		);

		return is_array( $result['data'] ) ? $result['data'] : array();
	}

	public function test_a_site_administrator_cannot_control_the_network_engine(): void {
		$data = $this->site_admin_on_a_network();

		self::assertSame( 'we_cache_multisite', $data['enable'] );
		self::assertSame( 'we_cache_multisite', $data['disable'] );
		self::assertFalse( $data['enabled'] );
	}

	public function test_the_screen_lives_in_the_network_admin_with_a_network_capability(): void {
		$data = $this->site_admin_on_a_network();

		self::assertSame( 'manage_network_options', $data['cap'] );
		self::assertTrue( $data['network'] );
	}

	public function test_the_plugin_says_multisite_is_not_supported_in_v1(): void {
		$data = $this->site_admin_on_a_network();

		self::assertStringContainsString( 'Multisitio no soportado en v1', (string) $data['notice'] );
	}

	/**
	 * Even a super admin cannot turn it on: multisite is unsupported, not
	 * unsupported-for-someone.
	 */
	public function test_a_super_admin_still_cannot_enable_the_engine_on_a_network(): void {
		$this->harness = new PluginHarness(
			array(
				'multisite'    => true,
				'super_admin'  => true,
				'capabilities' => array( 'manage_network_options' => true ),
			)
		);

		$result = $this->harness->run(
			<<<'PHP'
\WeCache\Upgrade::maybe_run();
$enable = \WeCache\Engine::enable();

return array(
	'enable'  => is_wp_error($enable) ? $enable->get_error_code() : 'ok',
	'enabled' => \WeCache\Engine::is_enabled(),
);
PHP
		);

		self::assertSame( 'we_cache_multisite', $result['data']['enable'] );
		self::assertFalse( $result['data']['enabled'] );
	}

	/**
	 * A single site is untouched by the gate.
	 */
	public function test_a_single_site_keeps_manage_options(): void {
		$this->harness = new PluginHarness(
			array(
				'multisite'    => false,
				'capabilities' => array( 'manage_options' => true ),
			)
		);

		$result = $this->harness->run(
			<<<'PHP'
\WeCache\Upgrade::maybe_run();
$enable = \WeCache\Engine::enable();

return array(
	'enable'  => is_wp_error($enable) ? $enable->get_error_code() : 'ok',
	'enabled' => \WeCache\Engine::is_enabled(),
	'cap'     => \WeCache\Admin::capability(),
	'network' => \WeCache\Admin::is_network_wide(),
	'notice'  => \WeCache\Admin::network_notice(),
);
PHP
		);

		self::assertSame( 'ok', $result['data']['enable'] );
		self::assertTrue( $result['data']['enabled'] );
		self::assertSame( 'manage_options', $result['data']['cap'] );
		self::assertFalse( $result['data']['network'] );
		self::assertSame( '', $result['data']['notice'] );
	}
}
