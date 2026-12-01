<?php
/**
 * Test-only `WP_Error`.
 *
 * The admin module speaks WordPress: `Settings::save()` and `Actions::handle()`
 * return `true|WP_Error`. The unit suite never boots WordPress (the lifecycle
 * harnesses define the same shape inside their subprocess), so this class gives
 * the in-process tests the real contract: a code, a message and the check the
 * plugin uses.
 *
 * Guarded: if another harness defines the real class first, nothing is
 * redefined. `is_wp_error()` lives in `wordpress-error-function.php`, because
 * WordPress-Extra does not allow a function and a class in the same file.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

if ( ! class_exists( 'WP_Error' ) ) {
	/**
	 * Minimal stand-in for core's WP_Error.
	 */
	class WP_Error {

		/** @var string */
		private $code;

		/** @var string */
		private $message;

		public function __construct( string $code = '', string $message = '' ) {
			$this->code    = $code;
			$this->message = $message;
		}

		public function get_error_code(): string {
			return $this->code;
		}

		public function get_error_message(): string {
			return $this->message;
		}

		/**
		 * @return array<string, list<string>>
		 */
		public function get_error_messages(): array {
			return array( $this->code => array( $this->message ) );
		}
	}
}
