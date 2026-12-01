<?php
/**
 * Test-only `is_wp_error()`.
 *
 * Separate from `wordpress-error.php` because WordPress-Extra does not allow a
 * function and a class in the same file. Guarded like the class.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

if ( ! function_exists( 'is_wp_error' ) ) {
	/**
	 * @param mixed $thing Value to test.
	 */
	function is_wp_error( $thing ): bool {
		return $thing instanceof \WP_Error;
	}
}
