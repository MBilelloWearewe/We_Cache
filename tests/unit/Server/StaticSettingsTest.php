<?php
/**
 * Typed settings for serving the cached HTML without PHP (G5.2).
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Server;

use PHPUnit\Framework\TestCase;
use WeCache\Server\StaticSettings;

final class StaticSettingsTest extends TestCase {

	public function test_defaults_are_safe(): void {
		$settings = StaticSettings::defaults();

		self::assertFalse( $settings->enabled(), 'serving HTML without PHP is opt-in' );
		self::assertTrue( $settings->precompress(), 'writing a .gz copy next to the .html is cheap' );
		self::assertFalse( $settings->mobile_variant() );
		self::assertFalse( $settings->serveable(), 'disabled settings are never serveable' );
	}

	public function test_serveable_requires_enabled_and_no_mobile_variant(): void {
		self::assertTrue( StaticSettings::from_array( array( 'enabled' => '1' ) )->serveable() );

		self::assertFalse(
			StaticSettings::from_array(
				array(
					'enabled'        => '1',
					'mobile_variant' => '1',
				)
			)->serveable(),
			'with a mobile variant the server rules cannot pick the right file: PHP must serve'
		);

		self::assertFalse( StaticSettings::from_array( array( 'enabled' => '0' ) )->serveable() );
	}

	public function test_to_array_exposes_exactly_the_declared_keys(): void {
		$settings = StaticSettings::from_array(
			array(
				'enabled'     => '1',
				'unknown'     => 'x',
				'precompress' => '0',
			)
		);

		self::assertSame( StaticSettings::KEYS, array_keys( $settings->to_array() ) );
		self::assertTrue( $settings->enabled() );
		self::assertFalse( $settings->precompress() );
		self::assertArrayNotHasKey( 'unknown', StaticSettings::sanitize( array( 'unknown' => 'x' ) ) );
	}

	public function test_equals_detects_every_change(): void {
		$base = StaticSettings::defaults();

		self::assertTrue( $base->equals( StaticSettings::from_array( $base->to_array() ) ) );
		self::assertFalse( $base->equals( StaticSettings::from_array( array( 'enabled' => true ) ) ) );
		self::assertFalse( $base->equals( StaticSettings::from_array( array( 'precompress' => false ) ) ) );
		self::assertFalse( $base->equals( StaticSettings::from_array( array( 'mobile_variant' => true ) ) ) );
	}
}
