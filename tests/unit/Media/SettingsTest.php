<?php
/**
 * Typed settings for the media and fonts optimizers (G8).
 *
 * The modules never read `wp_options` or `get_option()`: they receive a
 * Settings value object. Defaults are safe (background lazyload off, no
 * preloads, no preconnects) and every key coming from the admin UI is
 * sanitized here, so a bad value cannot reach the HTML rewriter.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Media;

use WeCache\Media\Settings;

final class SettingsTest extends MediaTestCase {

	public function test_defaults_are_safe_and_complete(): void {
		$defaults = Settings::defaults();

		self::assertTrue( $defaults['lcp_enabled'] );
		self::assertSame( 1, $defaults['lcp_priority_images'] );
		self::assertSame( 980, $defaults['mobile_max_width'] );
		self::assertTrue( $defaults['lazyload_enabled'] );
		self::assertFalse( $defaults['lazyload_backgrounds'], 'background lazyload is opt-in: it hides backgrounds until JS runs' );
		self::assertSame( array( 'et_pb_slider' ), $defaults['lazyload_exclusions'] );
		self::assertTrue( $defaults['dimensions_enabled'] );
		self::assertSame( array(), $defaults['fonts_preload'] );
		self::assertFalse( $defaults['fonts_google_local'] );
		self::assertTrue( $defaults['resource_hints_enabled'] );
		self::assertSame( array(), $defaults['preconnect_hosts'] );
		self::assertSame( array(), $defaults['delayed_hosts'] );
	}

	public function test_sanitize_keeps_every_key_and_clamps_numbers(): void {
		$sanitized = Settings::sanitize(
			array(
				'lcp_priority_images'  => 99,
				'mobile_max_width'     => 42,
				'lazyload_skip_images' => -3,
			)
		);

		self::assertSame( array_keys( Settings::defaults() ), array_keys( $sanitized ), 'sanitize() must return the full schema, never a partial array' );
		self::assertSame( 10, $sanitized['lcp_priority_images'] );
		self::assertSame( 320, $sanitized['mobile_max_width'] );
		self::assertSame( 0, $sanitized['lazyload_skip_images'] );
	}

	public function test_sanitize_accepts_html_checkbox_values(): void {
		$sanitized = Settings::sanitize(
			array(
				'lcp_enabled'          => '1',
				'lazyload_enabled'     => 'on',
				'lazyload_backgrounds' => 'true',
				'fonts_enabled'        => '0',
				'fonts_google_local'   => 'yes',
			)
		);

		self::assertTrue( $sanitized['lcp_enabled'] );
		self::assertTrue( $sanitized['lazyload_enabled'] );
		self::assertTrue( $sanitized['lazyload_backgrounds'] );
		self::assertFalse( $sanitized['fonts_enabled'] );
		self::assertTrue( $sanitized['fonts_google_local'] );
	}

	public function test_sanitize_drops_invalid_urls_and_normalizes_hosts(): void {
		$sanitized = Settings::sanitize(
			array(
				'lcp_image_url'    => 'javascript:alert(1)',
				'fonts_preload'    => array(
					'https://example.com/wp-content/uploads/font.woff2',
					'javascript:alert(1)',
					'https://example.com/wp-content/uploads/font.woff2',
					'',
				),
				'preconnect_hosts' => "HTTPS://Fonts.Gstatic.com/path\n//cdn.example.com\nnot a host\nfonts.gstatic.com",
			)
		);

		self::assertSame( '', $sanitized['lcp_image_url'], 'script URLs are not image URLs' );
		self::assertSame(
			array( 'https://example.com/wp-content/uploads/font.woff2' ),
			$sanitized['fonts_preload'],
			'URLs are validated and de-duplicated'
		);
		self::assertSame( array( 'fonts.gstatic.com', 'cdn.example.com' ), $sanitized['preconnect_hosts'] );
	}

	public function test_sanitize_accepts_root_relative_images_and_filters_exclusion_classes(): void {
		$sanitized = Settings::sanitize(
			array(
				'lcp_image_url'       => '/wp-content/uploads/hero.webp',
				'lazyload_exclusions' => array( 'et_pb_slider', 'bad class"', 'my-own', 'et_pb_slider' ),
			)
		);

		self::assertSame( '/wp-content/uploads/hero.webp', $sanitized['lcp_image_url'] );
		self::assertSame( array( 'et_pb_slider', 'my-own' ), $sanitized['lazyload_exclusions'] );
	}

	public function test_from_array_exposes_typed_getters(): void {
		$settings = Settings::from_array(
			array(
				'lcp_enabled'      => false,
				'mobile_max_width' => 767,
				'delayed_hosts'    => array( 'googletagmanager.com' ),
			)
		);

		self::assertFalse( $settings->lcp_enabled() );
		self::assertSame( 767, $settings->mobile_max_width() );
		self::assertSame( array( 'googletagmanager.com' ), $settings->delayed_hosts() );
		self::assertSame(
			Settings::sanitize(
				array(
					'lcp_enabled'      => false,
					'mobile_max_width' => 767,
					'delayed_hosts'    => array( 'googletagmanager.com' ),
				)
			),
			$settings->to_array()
		);
	}
}
