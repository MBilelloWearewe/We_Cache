<?php
/**
 * Export and import are validated against the schema and nothing else (G6.1).
 *
 * The import path is the only place a stranger's JSON touches the plugin's
 * options, so it is strict on purpose: a size ceiling, valid JSON, our own
 * version marker and **no unknown keys**. A key nobody reads is a setting the
 * operator believes they changed.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Admin;

use WeCache\Admin\Actions;
use WeCache\Admin\Schema;
use WeCache\Admin\Settings;

final class ImportTest extends AdminTestCase {

	/**
	 * A valid export file.
	 *
	 * @param array<string, array<string, mixed>> $groups Groups to override.
	 */
	private function payload( array $groups = array() ): string {
		$groups = array() === $groups ? Schema::defaults() : $groups;

		return (string) json_encode(
			array(
				'version' => Settings::EXPORT_VERSION,
				'plugin'  => Settings::EXPORT_PLUGIN,
				'groups'  => $groups,
			)
		);
	}

	public function test_export_has_the_documented_shape(): void {
		$export = $this->settings()->export();
		$data   = json_decode( $export, true );

		self::assertIsArray( $data );
		self::assertSame( array( 'version', 'plugin', 'groups' ), array_keys( $data ) );
		self::assertSame( Settings::EXPORT_VERSION, $data['version'] );
		self::assertSame( Settings::EXPORT_PLUGIN, $data['plugin'] );
		self::assertSame( Schema::groups(), array_keys( $data['groups'] ) );
	}

	public function test_a_round_trip_restores_every_group(): void {
		$source = new FakeStorage(
			array(
				Schema::GROUP_CACHE => array_merge(
					Schema::defaults_for( Schema::GROUP_CACHE ),
					array(
						'ttl'            => 7200,
						'mobile_variant' => false,
					)
				),
			)
		);
		$export = ( new Settings( $source ) )->export();

		$target = new FakeStorage();
		$import = new Settings( $target );
		$result = $import->import( $export );

		self::assertTrue( $result );
		self::assertSame( 7200, $target->value( Schema::GROUP_CACHE, array( 'ttl' ) ) );
		self::assertFalse( $target->value( Schema::GROUP_CACHE, array( 'mobile_variant' ) ) );
		self::assertSame( Schema::defaults_for( Schema::GROUP_MEDIA ), $import->values( Schema::GROUP_MEDIA ) );
		self::assertTrue( $import->last_save_affected_html(), 'the cache group of the source differs from the target default' );
	}

	public function test_a_partial_file_keeps_the_values_it_does_not_mention(): void {
		$storage = new FakeStorage(
			array(
				Schema::GROUP_CACHE => array_merge(
					Schema::defaults_for( Schema::GROUP_CACHE ),
					array(
						'mobile_variant' => false,
						'ttl'            => 18000,
					)
				),
			)
		);

		$settings = new Settings( $storage );
		$result   = $settings->import(
			$this->payload( array( Schema::GROUP_CACHE => array( 'ttl' => 5400 ) ) )
		);

		self::assertTrue( $result );
		self::assertSame( 5400, $storage->value( Schema::GROUP_CACHE, array( 'ttl' ) ) );
		self::assertFalse(
			$storage->value( Schema::GROUP_CACHE, array( 'mobile_variant' ) ),
			'a key the file does not bring keeps its stored value'
		);
	}

	public function test_an_oversized_file_is_rejected_before_parsing(): void {
		$storage = new FakeStorage();
		$json    = str_repeat( 'a', Settings::MAX_IMPORT_BYTES + 1 );

		$result = ( new Settings( $storage ) )->import( $json );

		self::assertTrue( is_wp_error( $result ) );
		self::assertSame( 'we_cache_import_too_large', $result->get_error_code() );
		self::assertSame( 0, $storage->save_calls );
	}

	public function test_invalid_json_is_rejected(): void {
		$storage = new FakeStorage();
		$result  = ( new Settings( $storage ) )->import( '{"version": 1,' );

		self::assertTrue( is_wp_error( $result ) );
		self::assertSame( 'we_cache_import_invalid_json', $result->get_error_code() );
		self::assertSame( 0, $storage->save_calls );
	}

	public function test_a_payload_that_is_not_an_export_is_rejected(): void {
		$storage = new FakeStorage();

		foreach ( array( '[]', '"text"', '{}', '[1,2,3]' ) as $json ) {
			$result = ( new Settings( $storage ) )->import( $json );

			self::assertTrue( is_wp_error( $result ), $json );
			self::assertSame( 0, $storage->save_calls );
		}
	}

	public function test_a_foreign_file_is_rejected(): void {
		$json = (string) json_encode(
			array(
				'version' => Settings::EXPORT_VERSION,
				'plugin'  => 'wp-rocket',
				'groups'  => array( Schema::GROUP_CACHE => array( 'ttl' => 7200 ) ),
			)
		);

		$result = $this->settings()->import( $json );

		self::assertTrue( is_wp_error( $result ) );
		self::assertSame( 'we_cache_import_foreign', $result->get_error_code() );
	}

	public function test_another_schema_version_is_rejected(): void {
		$json = (string) json_encode(
			array(
				'version' => Settings::EXPORT_VERSION + 1,
				'plugin'  => Settings::EXPORT_PLUGIN,
				'groups'  => array( Schema::GROUP_CACHE => array( 'ttl' => 7200 ) ),
			)
		);

		$result = $this->settings()->import( $json );

		self::assertTrue( is_wp_error( $result ) );
		self::assertSame( 'we_cache_import_version', $result->get_error_code() );
	}

	public function test_unknown_top_level_keys_are_rejected(): void {
		$json = (string) json_encode(
			array(
				'version'   => Settings::EXPORT_VERSION,
				'plugin'    => Settings::EXPORT_PLUGIN,
				'groups'    => array( Schema::GROUP_CACHE => array( 'ttl' => 7200 ) ),
				'overrides' => array( 'mobile_variant' => false ),
			)
		);

		$result = $this->settings()->import( $json );

		self::assertTrue( is_wp_error( $result ) );
		self::assertSame( 'we_cache_import_unknown_key', $result->get_error_code() );
		self::assertStringContainsString( 'overrides', $result->get_error_message() );
	}

	public function test_an_unknown_group_is_rejected(): void {
		$storage = new FakeStorage();
		$json    = (string) json_encode(
			array(
				'version' => Settings::EXPORT_VERSION,
				'plugin'  => Settings::EXPORT_PLUGIN,
				'groups'  => array( 'worpdrive' => array( 'enabled' => true ) ),
			)
		);

		$result = ( new Settings( $storage ) )->import( $json );

		self::assertTrue( is_wp_error( $result ) );
		self::assertSame( 'we_cache_import_unknown_key', $result->get_error_code() );
		self::assertStringContainsString( 'worpdrive', $result->get_error_message() );
		self::assertSame( 0, $storage->save_calls );
	}

	public function test_an_unknown_key_inside_a_group_is_rejected_and_named(): void {
		$storage = new FakeStorage();
		$group   = array_merge(
			Schema::defaults_for( Schema::GROUP_OPTIMIZER ),
			array(
				'minify' => array(
					'enabled' => true,
					'explode' => true,
				),
			)
		);

		$result = ( new Settings( $storage ) )->import( $this->payload( array( Schema::GROUP_OPTIMIZER => $group ) ) );

		self::assertTrue( is_wp_error( $result ) );
		self::assertSame( 'we_cache_import_unknown_key', $result->get_error_code() );
		self::assertStringContainsString( 'optimizer.minify.explode', $result->get_error_message() );
		self::assertSame( 0, $storage->save_calls );
	}

	public function test_a_group_that_is_not_an_array_is_rejected(): void {
		$storage = new FakeStorage();
		$json    = (string) json_encode(
			array(
				'version' => Settings::EXPORT_VERSION,
				'plugin'  => Settings::EXPORT_PLUGIN,
				'groups'  => array( Schema::GROUP_CACHE => 'everything on' ),
			)
		);

		$result = ( new Settings( $storage ) )->import( $json );

		self::assertTrue( is_wp_error( $result ) );
		self::assertSame( 'we_cache_import_invalid_shape', $result->get_error_code() );
		self::assertSame( 0, $storage->save_calls );
	}

	public function test_a_failed_write_mid_import_is_reported(): void {
		$storage             = new FakeStorage(
			array(
				Schema::GROUP_CACHE => array_merge( Schema::defaults_for( Schema::GROUP_CACHE ), array( 'ttl' => 7200 ) ),
				Schema::GROUP_MEDIA => array_merge( Schema::defaults_for( Schema::GROUP_MEDIA ), array( 'lazyload_backgrounds' => true ) ),
			)
		);
		$storage->fail_group = Schema::GROUP_MEDIA;

		$result = ( new Settings( $storage ) )->import( $this->payload() );

		self::assertTrue( is_wp_error( $result ) );
		self::assertSame( 'we_cache_disk_full', $result->get_error_code() );
	}

	public function test_the_import_operation_is_destructive_and_reports_its_error(): void {
		$storage             = new FakeStorage(
			array(
				Schema::GROUP_CACHE => array_merge( Schema::defaults_for( Schema::GROUP_CACHE ), array( 'ttl' => 7200 ) ),
				Schema::GROUP_MEDIA => array_merge( Schema::defaults_for( Schema::GROUP_MEDIA ), array( 'lazyload_backgrounds' => true ) ),
			)
		);
		$storage->fail_group = Schema::GROUP_MEDIA;
		$actions             = new Actions(
			new Settings( $storage ),
			$this->notices(),
			static fn(): int => 0,
			'make_options'
		);

		$request = array(
			Actions::FIELD_OPERATION => Actions::OP_IMPORT,
			Actions::FIELD_NONCE     => 'nonce',
			Actions::FIELD_CONFIRM   => Actions::OP_IMPORT,
			Actions::FIELD_JSON      => $this->payload(),
		);

		$result = $actions->handle( $request );

		self::assertTrue( is_wp_error( $result ) );
		self::assertStringStartsWith( 'error: ', $this->notice_messages()[0] );
	}

	public function test_the_import_operation_refuses_an_empty_payload(): void {
		$actions = new Actions(
			$this->settings(),
			$this->notices(),
			static fn(): int => 0,
			'make_options'
		);

		$result = $actions->handle(
			array(
				Actions::FIELD_OPERATION => Actions::OP_IMPORT,
				Actions::FIELD_NONCE     => 'nonce',
				Actions::FIELD_CONFIRM   => Actions::OP_IMPORT,
				Actions::FIELD_JSON      => "   \n  ",
			)
		);

		self::assertTrue( is_wp_error( $result ) );
		self::assertSame( 'we_cache_import_empty', $result->get_error_code() );
	}

	public function test_a_valid_import_through_the_action_purges_when_html_changed(): void {
		$purged = 0;
		$json   = $this->payload(
			array(
				Schema::GROUP_MEDIA => array_merge(
					Schema::defaults_for( Schema::GROUP_MEDIA ),
					array( 'lazyload_backgrounds' => true )
				),
			)
		);

		$actions = new Actions(
			$this->settings(),
			$this->notices(),
			static function () use ( &$purged ): int {
				++$purged;

				return 1;
			},
			'make_options'
		);

		$result = $actions->handle(
			array(
				Actions::FIELD_OPERATION => Actions::OP_IMPORT,
				Actions::FIELD_NONCE     => 'nonce',
				Actions::FIELD_CONFIRM   => Actions::OP_IMPORT,
				Actions::FIELD_JSON      => $json,
			)
		);

		self::assertTrue( $result );
		self::assertSame( 1, $purged );
		self::assertStringContainsString( 'Ajustes importados.', implode( ' ', $this->notice_messages() ) );
	}

	/**
	 * F5: the critical-CSS field cannot smuggle markup through a file either.
	 *
	 * The import writes the optimizer group, and the value is read back through the
	 * typed settings the runtime uses. A closing `style` tag followed by a `script`
	 * element pasted into that field used to end up inside the `<style>` element of
	 * every stored page.
	 */
	public function test_the_import_cannot_smuggle_markup_through_the_critical_css(): void {
		$storage = new FakeStorage();
		$groups  = Schema::defaults();

		$groups[ Schema::GROUP_OPTIMIZER ]['css_async'] = array(
			'enabled'      => true,
			'mode'         => \WeCache\Optimizer\Settings\CssAsyncSettings::MODE_CRITICAL,
			'critical_css' => 'body{color:#111}</style><script>alert(1)</script><style>a{color:red}',
		);

		$result = ( new Settings( $storage ) )->import( $this->payload( $groups ) );

		self::assertTrue( true === $result, 'a well-formed export is accepted' );

		$stored = ( new Settings( $storage ) )->values( Schema::GROUP_OPTIMIZER );
		$css    = \WeCache\Optimizer\Settings\CssAsyncSettings::from_array( (array) ( $stored['css_async'] ?? array() ) )->critical_css();

		self::assertStringNotContainsString( '<script', strtolower( $css ) );
		self::assertStringNotContainsString( '</style', strtolower( $css ) );
		self::assertStringContainsString( 'body{color:#111}', $css );
	}
}
