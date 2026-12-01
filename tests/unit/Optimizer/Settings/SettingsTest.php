<?php
/**
 * Typed settings for the CSS/JS optimizers (G7).
 *
 * The settings objects are the single source of truth for defaults: they are
 * what the admin screen (G6) writes, what the pipeline reads and what the
 * README documents. Every one of them has to survive a hand-edited
 * `options.json`: unknown keys are ignored, wrong types fall back to the safe
 * default and a timeout can never be negative or unbounded.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Optimizer\Settings;

use WeCache\Optimizer\Settings\CssAsyncSettings;
use WeCache\Optimizer\Settings\JsDeferSettings;
use WeCache\Optimizer\Settings\JsDelaySettings;
use WeCache\Optimizer\Settings\MinifySettings;
use WeCache\Optimizer\Settings\OptimizerSettings;
use WeCache\Tests\Unit\Optimizer\OptimizerTestCase;

final class SettingsTest extends OptimizerTestCase {

	public function test_every_optimizer_is_off_and_safe_by_default(): void {
		$settings = new OptimizerSettings();
		$array    = $settings->to_array();

		self::assertFalse( $settings->is_active() );
		self::assertFalse( $array['minify']['enabled'] );
		self::assertFalse( $array['css_async']['enabled'] );
		self::assertFalse( $array['js_defer']['enabled'] );
		self::assertFalse( $array['js_delay']['enabled'] );
	}

	public function test_css_async_defaults_defer_nothing(): void {
		$settings = new CssAsyncSettings();

		self::assertSame( CssAsyncSettings::MODE_PATTERNS, $settings->mode() );
		self::assertSame( array(), $settings->patterns() );
		self::assertSame( '', $settings->critical_css() );
	}

	public function test_js_delay_defaults_never_delay_the_consent_scripts(): void {
		$settings = new JsDelaySettings();
		$never    = implode( ' ', $settings->never_delay() );

		self::assertSame( JsDelaySettings::DEFAULT_TIMEOUT, $settings->timeout() );
		self::assertTrue( $settings->safe_mode() );
		self::assertStringContainsString( 'webtoffee', $never );
		self::assertStringContainsString( 'cookie-consent', $never );
		self::assertStringContainsString( 'gcm.min.js', $never );
	}

	/**
	 * @dataProvider hostile_arrays
	 *
	 * @param array<string, mixed> $data
	 */
	public function test_malformed_input_falls_back_to_the_safe_default( array $data ): void {
		$settings = OptimizerSettings::from_array( $data );
		$array    = $settings->to_array();

		self::assertIsBool( $array['minify']['enabled'] );
		self::assertIsInt( $array['minify']['max_bytes'] );
		self::assertIsInt( $array['js_delay']['timeout'] );
		self::assertIsArray( $array['js_delay']['whitelist'] );
		self::assertIsString( $array['css_async']['mode'] );
		self::assertContains( $array['css_async']['mode'], array( CssAsyncSettings::MODE_PATTERNS, CssAsyncSettings::MODE_CRITICAL ) );
		self::assertGreaterThanOrEqual( 0, $array['js_delay']['timeout'] );
		self::assertLessThanOrEqual( JsDelaySettings::MAX_TIMEOUT, $array['js_delay']['timeout'] );
	}

	/**
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function hostile_arrays(): array {
		return array(
			'empty'        => array( array() ),
			'scalars'      => array(
				array(
					'minify'    => 'yes',
					'css_async' => 1,
					'js_defer'  => null,
					'js_delay'  => 'on',
				),
			),
			'nested junk'  => array(
				array(
					'minify'    => array(
						'enabled'          => 'maybe',
						'max_bytes'        => 'huge',
						'exclude_patterns' => 'not-a-list',
					),
					'css_async' => array(
						'mode'     => 'chaos',
						'patterns' => array( 'swiper', 12, null, array( 'nested' ), '' ),
					),
					'js_delay'  => array(
						'timeout'   => -30,
						'whitelist' => 'googletagmanager.com',
					),
				),
			),
			'unknown keys' => array(
				array(
					'unknown' => true,
					'minify'  => array(
						'enabled' => true,
						'nope'    => 'x',
					),
				),
			),
		);
	}

	public function test_it_reads_what_the_admin_screen_writes(): void {
		$settings = OptimizerSettings::from_array(
			array(
				'minify'    => array(
					'enabled'          => true,
					'max_bytes'        => 500000,
					'exclude_patterns' => array( 'divi/style.css', 'divi/style.css', '' ),
				),
				'css_async' => array(
					'enabled'       => true,
					'mode'          => CssAsyncSettings::MODE_CRITICAL,
					'patterns'      => array( 'swiper', 'animate.css' ),
					'critical_css'  => '.hero{color:red}',
					'keep_blocking' => array( 'style.css' ),
					'csp'           => "script-src 'self'",
				),
				'js_defer'  => array(
					'enabled'          => true,
					'exclude_patterns' => array( 'jquery.min.js' ),
					'defer_external'   => true,
				),
				'js_delay'  => array(
					'enabled'   => true,
					'mode'      => JsDelaySettings::MODE_AGGRESSIVE,
					'timeout'   => 500,
					'whitelist' => array( 'googletagmanager.com' ),
					'safe_mode' => false,
				),
			)
		);

		self::assertTrue( $settings->is_active() );
		self::assertTrue( $settings->minify()->enabled() );
		self::assertSame( 500000, $settings->minify()->max_bytes() );
		self::assertSame( array( 'divi/style.css' ), $settings->minify()->exclude_patterns() );
		self::assertSame( CssAsyncSettings::MODE_CRITICAL, $settings->css_async()->mode() );
		self::assertSame( array( 'swiper', 'animate.css' ), $settings->css_async()->patterns() );
		self::assertSame( '.hero{color:red}', $settings->css_async()->critical_css() );
		self::assertSame( array( 'style.css' ), $settings->css_async()->keep_blocking() );
		self::assertSame( "script-src 'self'", $settings->css_async()->csp() );
		self::assertTrue( $settings->js_defer()->defer_external() );
		self::assertSame( JsDelaySettings::MODE_AGGRESSIVE, $settings->js_delay()->mode() );
		self::assertSame( JsDelaySettings::MAX_TIMEOUT, $settings->js_delay()->timeout() );
		self::assertFalse( $settings->js_delay()->safe_mode() );
	}

	public function test_to_array_round_trips(): void {
		$first  = OptimizerSettings::from_array(
			array(
				'minify'   => array( 'enabled' => true ),
				'js_delay' => array(
					'enabled' => true,
					'timeout' => 3,
				),
			)
		);
		$second = OptimizerSettings::from_array( $first->to_array() );

		self::assertSame( $first->to_array(), $second->to_array() );
	}

	public function test_a_zero_timeout_means_interaction_only(): void {
		$settings = JsDelaySettings::from_array( array( 'timeout' => 0 ) );

		self::assertSame( 0, $settings->timeout() );
	}

	public function test_js_defer_defaults_exclude_jquery_and_never_defer_third_party_pixels(): void {
		$settings = JsDeferSettings::defaults();
		$excluded = implode( ' ', $settings->exclude_patterns() );
		$external = implode( ' ', $settings->external_patterns() );

		self::assertStringContainsString( 'jquery', $excluded );
		self::assertFalse( $settings->defer_external() );
		self::assertStringContainsString( 'googletagmanager.com', $external );
	}

	public function test_minify_default_size_limit_is_bounded(): void {
		self::assertSame( MinifySettings::DEFAULT_MAX_BYTES, ( new MinifySettings() )->max_bytes() );
		self::assertSame( MinifySettings::MIN_MAX_BYTES, MinifySettings::from_array( array( 'max_bytes' => 1 ) )->max_bytes() );
	}
}
