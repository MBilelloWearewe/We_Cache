<?php
/**
 * The schema is the single source of truth (G6.1).
 *
 * These tests pin the two things that make that claim true: the keys and their
 * defaults are exactly the ones the owning module ships, and the sanitizer
 * produces exactly what that module would produce from the same input. A drift
 * is a red test here instead of a panel that saves a value the pipeline ignores.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Admin;

use WeCache\Admin\Field;
use WeCache\Admin\Schema;
use WeCache\Media\Settings as MediaSettings;
use WeCache\Optimizer\Settings\OptimizerSettings;
use WeCache\Server\Settings as ServerSettings;
use WeCache\Server\StaticSettings;

final class SchemaTest extends AdminTestCase {

	public function test_the_nine_tabs_are_the_documented_ones(): void {
		self::assertSame(
			array( 'panel', 'cache', 'archivos', 'medios', 'fuentes', 'precarga', 'avanzado', 'diagnostico', 'herramientas' ),
			array_keys( Schema::tabs() )
		);

		foreach ( Schema::tabs() as $tab => $definition ) {
			self::assertNotSame( '', $definition['label'], $tab . ' needs a label' );
			self::assertNotSame( '', $definition['description'], $tab . ' needs a description' );
		}
	}

	public function test_defaults_match_the_owning_modules(): void {
		self::assert_same_values( ( new OptimizerSettings() )->to_array(), Schema::defaults_for( Schema::GROUP_OPTIMIZER ), 'optimizer' );
		self::assert_same_values( MediaSettings::defaults(), Schema::defaults_for( Schema::GROUP_MEDIA ), 'media' );
		self::assert_same_values(
			array(
				'browser_cache' => ServerSettings::defaults()->to_array(),
				'static_html'   => StaticSettings::defaults()->to_array(),
			),
			Schema::defaults_for( Schema::GROUP_SERVER ),
			'server'
		);
	}

	public function test_every_setting_of_every_module_is_represented(): void {
		$groups = array(
			Schema::GROUP_OPTIMIZER => array_keys( ( new OptimizerSettings() )->to_array() ),
			Schema::GROUP_MEDIA     => array_keys( MediaSettings::defaults() ),
		);

		foreach ( $groups as $group => $top_level ) {
			$known = Schema::known_paths( $group );

			foreach ( array_keys( Schema::defaults_for( $group ) ) as $key ) {
				self::assertContains( $key, $top_level, $group . '.' . $key . ' is not a key of the module that owns it' );
				self::assertTrue(
					in_array( $key, $known, true ) || array() !== array_filter( $known, static fn( string $path ): bool => str_starts_with( $path, $key . '.' ) ),
					$group . '.' . $key . ' has no editable field'
				);
			}
		}

		self::assertContains( 'css_async.csp', Schema::known_paths( Schema::GROUP_OPTIMIZER ) );
		self::assertContains( 'js_delay.never_delay', Schema::known_paths( Schema::GROUP_OPTIMIZER ) );
		self::assertContains( 'static_html.mobile_variant', Schema::known_paths( Schema::GROUP_SERVER ) );
	}

	public function test_the_engine_keys_the_plan_names_are_in_the_cache_group(): void {
		$known = Schema::known_paths( Schema::GROUP_CACHE );

		foreach ( array( 'ttl', 'mobile_variant', 'ignored_query_params', 'bypass_cookies', 'vary_cookies' ) as $key ) {
			self::assertContains( $key, $known, 'the panel has to be able to administer ' . $key );
		}

		self::assertSame( 36000, Schema::defaults_for( Schema::GROUP_CACHE )['ttl'] );
		self::assertTrue( Schema::defaults_for( Schema::GROUP_CACHE )['mobile_variant'] );
	}

	/**
	 * @dataProvider optimizer_corpus
	 *
	 * @param array<string, mixed> $raw Raw settings.
	 */
	public function test_optimizer_sanitizer_matches_the_optimizer_module( array $raw ): void {
		self::assert_same_values(
			( OptimizerSettings::from_array( $raw ) )->to_array(),
			Schema::sanitize( Schema::GROUP_OPTIMIZER, $raw ),
			'optimizer'
		);
	}

	/**
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function optimizer_corpus(): array {
		return array(
			'empty'           => array( array() ),
			'wrong types'     => array(
				array(
					'minify'    => array(
						'enabled'          => 'on',
						'max_bytes'        => '999999999',
						'exclude_patterns' => 'not-a-list',
					),
					'css_async' => array(
						'mode'          => 'nonsense',
						'patterns'      => array( 'a', 'a', '' ),
						'keep_blocking' => array( 'x' ),
						'critical_css'  => ' body{color:red} ',
					),
				),
			),
			'lists and flags' => array(
				array(
					'js_defer' => array(
						'enabled'           => 1,
						'exclude_patterns'  => array( 'a', false, 3 ),
						'defer_external'    => '0',
						'external_patterns' => array(),
					),
				),
			),
			'clamps'          => array(
				array(
					'js_delay' => array(
						'mode'            => 'aggressive',
						'timeout'         => '-5',
						'whitelist'       => array( 'a' ),
						'never_delay'     => array(),
						'inline_patterns' => array( 'gtm.start' ),
						'safe_mode'       => 'maybe',
						'loader_url'      => 'https://cdn.test/delay.js',
					),
				),
			),
			'huge timeout'    => array(
				array(
					'js_delay' => array(
						'timeout'    => '999',
						'loader_url' => '',
					),
				),
			),
		);
	}

	/**
	 * @dataProvider media_corpus
	 *
	 * @param array<string, mixed> $raw Raw settings.
	 */
	public function test_media_sanitizer_matches_the_media_module( array $raw ): void {
		self::assert_same_values( MediaSettings::sanitize( $raw ), Schema::sanitize( Schema::GROUP_MEDIA, $raw ), 'media' );
	}

	/**
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function media_corpus(): array {
		return array(
			'empty'             => array( array() ),
			'numbers and flags' => array(
				array(
					'lcp_enabled'          => 'maybe',
					'lcp_priority_images'  => '99',
					'mobile_max_width'     => '42',
					'lazyload_skip_images' => -3,
					'dimensions_enabled'   => '0',
				),
			),
			'classes'           => array(
				array(
					'lazyload_exclusions' => array( 'et_pb_slider', 'bad class"', 'my-own', 'et_pb_slider' ),
				),
			),
			'urls'              => array(
				array(
					'lcp_image_url' => '/wp-content/uploads/hero.webp',
					'fonts_preload' => array(
						'https://x.test/a.woff2',
						'javascript:alert(1)',
						'/wp-content/a.woff2',
						'https://x.test/a.woff2',
						'',
					),
				),
			),
			'hosts'             => array(
				array(
					'preconnect_hosts' => "HTTPS://Fonts.Gstatic.com/path\n//cdn.example.com\nnot a host\nfonts.gstatic.com",
				),
			),
			'more flags'        => array(
				array(
					'lazyload_backgrounds'   => 'yes',
					'fonts_google_local'     => '',
					'font_display_swap'      => 'nope',
					'resource_hints_enabled' => 0,
				),
			),
			'empty class list'  => array(
				array(
					'lazyload_exclusions' => array( '', '   ' ),
				),
			),
		);
	}

	/**
	 * @dataProvider server_corpus
	 *
	 * @param array<string, mixed> $raw Raw settings.
	 */
	public function test_server_sanitizer_matches_the_server_module( array $raw ): void {
		$browser = is_array( $raw['browser_cache'] ?? null ) ? $raw['browser_cache'] : array();
		$static  = is_array( $raw['static_html'] ?? null ) ? $raw['static_html'] : array();

		$expected = array(
			'browser_cache' => ServerSettings::sanitize( $browser ),
			'static_html'   => StaticSettings::sanitize( $static ),
		);

		self::assert_same_values( $expected, Schema::sanitize( Schema::GROUP_SERVER, $raw ), 'server' );
	}

	/**
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function server_corpus(): array {
		return array(
			'empty'       => array( array() ),
			'all on'      => array(
				array(
					'browser_cache' => array(
						'enabled'              => 'si',
						'images_fonts_max_age' => '1',
						'assets_max_age'       => '999999999',
						'compression'          => 'yes',
					),
					'static_html'   => array(
						'enabled'        => '1',
						'precompress'    => '0',
						'mobile_variant' => '1',
					),
				),
			),
			'wrong types' => array(
				array(
					'browser_cache' => array(
						'enabled'              => 'maybe',
						'images_fonts_max_age' => 'abc',
						'assets_max_age'       => 31536000.5,
						'compression'          => 0,
					),
					'static_html'   => array(),
				),
			),
		);
	}

	public function test_cache_sanitizer_clamps_and_keeps_zero(): void {
		$clean = Schema::sanitize(
			Schema::GROUP_CACHE,
			array(
				'ttl'           => '0',
				's_maxage'      => '-10',
				'max_bytes'     => '1',
				'cache_control' => "max-age=0,\n\tmust-revalidate",
				'hosts_extra'   => array( 'HTTPS://Example.Test/path', 'not a host' ),
			)
		);

		self::assertSame( 0, $clean['ttl'], '0 means "never expires" and is a real value' );
		self::assertSame( 0, $clean['s_maxage'] );
		self::assertSame( 10485760, $clean['max_bytes'], 'the floor protects the site from a cache that keeps nothing' );
		self::assertSame( 'max-age=0, must-revalidate', $clean['cache_control'], 'a header value is one line' );
		self::assertSame( array( 'example.test' ), $clean['hosts_extra'] );
	}

	public function test_the_mandatory_bypass_cookies_cannot_be_removed(): void {
		$clean = Schema::sanitize( Schema::GROUP_CACHE, array( 'bypass_cookies' => array( 'mi_cookie' ) ) );

		self::assertContains( 'wordpress_logged_in_', $clean['bypass_cookies'] );
		self::assertContains( 'wp-postpass_', $clean['bypass_cookies'] );
		self::assertContains( 'mi_cookie', $clean['bypass_cookies'] );
	}

	public function test_every_field_has_a_label_help_risk_and_a_known_tab(): void {
		$tabs = Schema::tabs();

		self::assertGreaterThan( 40, count( Schema::fields() ) );

		foreach ( Schema::fields() as $id => $field ) {
			self::assertSame( $id, $field->id() );
			self::assertNotSame( '', $field->label(), $id . ' needs a label' );
			self::assertNotSame( '', $field->help(), $id . ' needs help text' );
			self::assertContains( $field->risk(), array( Schema::RISK_LOW, Schema::RISK_MEDIUM, Schema::RISK_HIGH ), $id . ' needs a risk level' );
			self::assertArrayHasKey( $field->tab(), $tabs, $id . ' points at an unknown tab' );
			self::assertContains( $field->group(), Schema::groups(), $id . ' points at an unknown group' );
		}
	}

	public function test_hidden_fields_are_the_derived_ones(): void {
		$hidden = array();

		foreach ( Schema::fields() as $field ) {
			if ( $field->hidden() ) {
				$hidden[] = $field->id();
			}
		}

		sort( $hidden );

		self::assertSame(
			array( 'media.delayed_hosts', 'optimizer.css_async.csp', 'server.static_html.mobile_variant' ),
			$hidden
		);
	}

	public function test_unknown_keys_lists_the_paths_nobody_reads(): void {
		$unknown = Schema::unknown_keys(
			Schema::GROUP_OPTIMIZER,
			array(
				'minify'   => array(
					'enabled' => true,
					'explode' => true,
				),
				'js_delay' => array( 'whitelist' => array( 'a' ) ),
				'surprise' => 'value',
			)
		);

		self::assertContains( 'optimizer.minify.explode', $unknown );
		self::assertContains( 'optimizer.surprise', $unknown );
		self::assertNotContains( 'optimizer.minify.enabled', $unknown );
		self::assertNotContains( 'optimizer.js_delay.whitelist', $unknown );
	}

	public function test_only_html_affecting_fields_force_a_purge(): void {
		$cache = Schema::defaults_for( Schema::GROUP_CACHE );

		self::assertFalse(
			Schema::affects_html_change( Schema::GROUP_CACHE, $cache, array_merge( $cache, array( 'ttl' => 7200 ) ) ),
			'the lifetime only changes when a page expires'
		);
		self::assertTrue(
			Schema::affects_html_change( Schema::GROUP_CACHE, $cache, array_merge( $cache, array( 'mobile_variant' => false ) ) )
		);

		$optimizer                    = Schema::defaults_for( Schema::GROUP_OPTIMIZER );
		$changed                      = $optimizer;
		$changed['minify']['enabled'] = true;

		self::assertTrue( Schema::affects_html_change( Schema::GROUP_OPTIMIZER, $optimizer, $changed ) );
	}

	public function test_every_field_sanitizes_to_its_own_default_when_missing(): void {
		foreach ( Schema::groups() as $group ) {
			$defaults = Schema::defaults_for( $group );

			self::assertSame( $defaults, Schema::sanitize( $group, array() ), $group . ' has to have a complete default' );

			foreach ( Schema::fields() as $field ) {
				if ( $field->group() === $group ) {
					self::assertSame(
						Schema::get_path( $defaults, $field->path() ),
						Schema::get_path( Schema::sanitize( $group, array() ), $field->path() ),
						$field->id()
					);
				}
			}
		}
	}

	/**
	 * Recursive comparison that names the offending path.
	 *
	 * @param array<string, mixed> $expected Expected values.
	 * @param array<string, mixed> $actual   Observed values.
	 * @param string               $path     Current path, for the message.
	 */
	private static function assert_same_values( array $expected, array $actual, string $path ): void {
		self::assertSame(
			array_keys( $expected ),
			array_intersect( array_keys( $actual ), array_keys( $expected ) ),
			$path . ': the schema dropped a key it has to expose'
		);

		foreach ( $expected as $key => $value ) {
			$where = $path . '.' . $key;

			self::assertArrayHasKey( $key, $actual, $where . ' is missing' );

			if ( is_array( $value ) && array_values( $value ) !== $value && array() !== $value ) {
				self::assertIsArray( $actual[ $key ], $where . ' has to be a group' );
				self::assert_same_values( $value, (array) $actual[ $key ], $where );

				continue;
			}

			self::assertSame( $value, $actual[ $key ], $where );
		}
	}
}
