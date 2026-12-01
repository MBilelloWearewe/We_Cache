<?php
/**
 * Base class for the settings-screen tests (G6).
 *
 * Brain Monkey stands in for WordPress: escaping functions behave like the real
 * ones (so an escaping test proves something), nonces are printed with their
 * action in the value (so a test can check which nonce each form carries),
 * transients live in memory (so a test can read what an action stored) and
 * `current_user_can` / `wp_verify_nonce` are answered per test.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use WeCache\Admin\Notices;
use WeCache\Admin\Settings;

require_once __DIR__ . '/support/wordpress-error.php';
require_once __DIR__ . '/support/wordpress-error-function.php';

abstract class AdminTestCase extends TestCase {

	/**
	 * In-memory transient store.
	 *
	 * @var array<string, mixed>
	 */
	protected array $transients = array();

	/** In-memory purge call log: each entry is the value the mock returned. */
	protected int $purges = 0;

	protected function setUp(): void {
		parent::setUp();

		$this->transients = array();
		$this->purges     = 0;

		Monkey\setUp();

		$this->stub_wordpress();
	}

	protected function tearDown(): void {
		Monkey\tearDown();

		parent::tearDown();
	}

	/**
	 * WordPress function stand-ins shared by every test in this folder.
	 */
	private function stub_wordpress(): void {
		Functions\when( 'esc_html' )->alias(
			static fn( $value ): string => htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' )
		);
		Functions\when( 'esc_attr' )->alias(
			static fn( $value ): string => htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' )
		);
		Functions\when( 'esc_textarea' )->alias(
			static fn( $value ): string => htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' )
		);
		Functions\when( 'esc_url' )->alias(
			static fn( $value ): string => htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' )
		);
		Functions\when( 'esc_js' )->alias(
			static fn( $value ): string => addslashes( (string) $value )
		);
		// Extra arguments are ignored on purpose: Brain Monkey passes the text domain
		// to every one of these stand-ins and the domain is not part of the output.
		Functions\when( '__' )->alias(
			static fn( $text ): string => (string) $text
		);
		Functions\when( '_n' )->alias(
			static function ( $single, $plural, $number ): string {
				return 1 === (int) $number ? (string) $single : (string) $plural;
			}
		);
		Functions\when( 'esc_html__' )->alias(
			static fn( $text ): string => htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' )
		);
		Functions\when( 'esc_attr__' )->alias(
			static fn( $text ): string => htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' )
		);
		Functions\when( 'sanitize_key' )->alias(
			static fn( $value ): string => (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) )
		);
		Functions\when( 'wp_verify_nonce' )->justReturn( 1 );
		Functions\when( 'wp_nonce_field' )->alias(
			function ( $action = '-1', $name = '_wpnonce' ): void {
				echo '<input type="hidden" name="' . htmlspecialchars( (string) $name, ENT_QUOTES, 'UTF-8' ) . '" value="nonce-' . htmlspecialchars( (string) $action, ENT_QUOTES, 'UTF-8' ) . '" />';
			}
		);
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'set_transient' )->alias(
			function ( $key, $value ): bool {
				$this->transients[ (string) $key ] = $value;

				return true;
			}
		);
		Functions\when( 'get_transient' )->alias(
			fn( $key ) => $this->transients[ (string) $key ] ?? false
		);
		Functions\when( 'delete_transient' )->alias(
			function ( $key ): bool {
				unset( $this->transients[ (string) $key ] );

				return true;
			}
		);
	}

	/**
	 * A settings service over an in-memory storage.
	 */
	protected function settings( ?FakeStorage $storage = null ): Settings {
		return new Settings( $storage ?? new FakeStorage() );
	}

	/**
	 * Notices wired to the in-memory transients.
	 */
	protected function notices(): Notices {
		return new Notices();
	}

	/**
	 * Messages currently stored, as `type: message` strings.
	 *
	 * @return list<string>
	 */
	protected function notice_messages(): array {
		$messages = array();

		foreach ( $this->notices()->peek() as $notice ) {
			$messages[] = $notice['type'] . ': ' . $notice['message'];
		}

		return $messages;
	}

	/**
	 * A full form for one tab: every painted control, with a value that differs
	 * from the stored one.
	 *
	 * @return array<string, string>
	 */
	protected function full_form( string $tab ): array {
		$request = array();

		foreach ( \WeCache\Admin\Schema::fields_for_tab( $tab ) as $field ) {
			if ( $field->hidden() ) {
				continue;
			}

			$request[ $field->input_name() ] = $this->sample_value( $field );
		}

		return $request;
	}

	/**
	 * A value a real browser could submit for this control.
	 */
	private function sample_value( \WeCache\Admin\Field $field ): string {
		switch ( $field->type() ) {
			case \WeCache\Admin\Field::TYPE_BOOL:
				return '1';
			case \WeCache\Admin\Field::TYPE_INT:
				$min = $field->min() ?? 1;
				$max = $field->max() ?? 100;

				return (string) max( $min, min( $max, (int) $field->default_value() + 1 ) );
			case \WeCache\Admin\Field::TYPE_CHOICE:
				$choices = array_keys( $field->choices() );

				return (string) ( $choices[ count( $choices ) - 1 ] ?? $field->default_value() );
			case \WeCache\Admin\Field::TYPE_URL:
				return 'https://example.test/asset';
			case \WeCache\Admin\Field::TYPE_TOKENS:
			case \WeCache\Admin\Field::TYPE_LIST:
			case \WeCache\Admin\Field::TYPE_URLS:
			case \WeCache\Admin\Field::TYPE_HOSTS:
			case \WeCache\Admin\Field::TYPE_CLASSES:
			case \WeCache\Admin\Field::TYPE_STRINGS:
				return "uno\ndos";
			case \WeCache\Admin\Field::TYPE_CACHE_CONTROL:
				return 'max-age=60, must-revalidate';
		}

		return 'texto';
	}
}
