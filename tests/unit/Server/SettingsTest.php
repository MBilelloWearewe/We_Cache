<?php
/**
 * Typed settings for the static-asset browser cache (G5.1).
 *
 * The settings object is the only thing the rule generators read: every value is
 * typed, every default is safe (the feature starts switched off), and out-of-range
 * numbers are clamped to the policy range instead of reaching a server rule.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Server;

use PHPUnit\Framework\TestCase;
use WeCache\Server\Settings;

final class SettingsTest extends TestCase {

	public function test_defaults_are_safe_and_inside_the_policy_range(): void {
		$settings = Settings::defaults();

		self::assertFalse( $settings->enabled(), 'the static cache writes files: it must be opt-in' );
		self::assertSame( 10368000, $settings->images_fonts_max_age(), '4 months (120 days) for images and fonts' );
		self::assertSame( 31536000, $settings->assets_max_age(), '1 year for CSS and JS' );
		self::assertTrue( $settings->compression() );

		self::assertGreaterThanOrEqual( Settings::MIN_MAX_AGE, $settings->images_fonts_max_age() );
		self::assertLessThanOrEqual( Settings::MAX_MAX_AGE, $settings->assets_max_age() );
	}

	public function test_policy_range_is_four_months_to_one_year(): void {
		self::assertSame( 10368000, Settings::MIN_MAX_AGE );
		self::assertSame( 31536000, Settings::MAX_MAX_AGE );
	}

	public function test_from_array_reads_numbers_and_booleans_from_an_html_form(): void {
		$settings = Settings::from_array(
			array(
				'enabled'              => '1',
				'images_fonts_max_age' => '15552000',
				'assets_max_age'       => 31536000,
				'compression'          => 'on',
			)
		);

		self::assertTrue( $settings->enabled() );
		self::assertSame( 15552000, $settings->images_fonts_max_age() );
		self::assertSame( 31536000, $settings->assets_max_age() );
		self::assertTrue( $settings->compression() );

		$off = Settings::from_array(
			array(
				'enabled'     => '0',
				'compression' => '0',
			)
		);

		self::assertFalse( $off->enabled() );
		self::assertFalse( $off->compression() );
	}

	public function test_out_of_range_max_age_is_clamped_to_the_policy_range(): void {
		self::assertSame(
			Settings::MIN_MAX_AGE,
			Settings::from_array( array( 'images_fonts_max_age' => 60 ) )->images_fonts_max_age(),
			'a 1 minute max-age is never written to a server rule'
		);
		self::assertSame(
			Settings::MAX_MAX_AGE,
			Settings::from_array( array( 'assets_max_age' => 99999999 ) )->assets_max_age(),
			'ten years is clamped to the one-year ceiling'
		);
		self::assertSame(
			Settings::MIN_MAX_AGE,
			Settings::from_array( array( 'assets_max_age' => -5 ) )->assets_max_age()
		);
	}

	public function test_garbage_falls_back_to_the_default_instead_of_leaking_into_a_rule(): void {
		$settings = Settings::from_array(
			array(
				'enabled'              => 'quizás',
				'images_fonts_max_age' => 'cuatro meses',
				'assets_max_age'       => array( 1, 2 ),
				'compression'          => null,
			)
		);

		self::assertFalse( $settings->enabled() );
		self::assertSame( Settings::DEFAULT_IMAGES_FONTS_MAX_AGE, $settings->images_fonts_max_age() );
		self::assertSame( Settings::DEFAULT_ASSETS_MAX_AGE, $settings->assets_max_age() );
		self::assertTrue( $settings->compression() );
	}

	public function test_to_array_exposes_exactly_the_declared_keys(): void {
		$settings = Settings::from_array(
			array(
				'enabled'     => true,
				'compression' => false,
				'unexpected'  => 'x',
			)
		);

		self::assertSame( Settings::KEYS, array_keys( $settings->to_array() ) );
		self::assertSame( true, $settings->to_array()['enabled'] );
		self::assertArrayNotHasKey( 'unexpected', Settings::sanitize( array( 'unexpected' => 'x' ) ) );
	}

	public function test_equals_detects_every_change(): void {
		$base = Settings::defaults();

		self::assertTrue( $base->equals( Settings::from_array( $base->to_array() ) ) );
		self::assertFalse( $base->equals( Settings::from_array( array( 'enabled' => true ) ) ) );
		self::assertFalse( $base->equals( Settings::from_array( array( 'compression' => false ) ) ) );
		self::assertFalse( $base->equals( Settings::from_array( array( 'assets_max_age' => 15552000 ) ) ) );
		self::assertFalse( $base->equals( Settings::from_array( array( 'images_fonts_max_age' => 15552000 ) ) ) );
	}
}
