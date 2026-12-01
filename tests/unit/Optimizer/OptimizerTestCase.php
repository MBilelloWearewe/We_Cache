<?php
/**
 * Base class for optimizer tests: a throwaway WordPress-shaped directory tree.
 *
 * Every test builds its own site under the system temp directory and removes it
 * in tearDown(), so no test writes inside the repository and no test depends on
 * another one's leftovers. The tree mirrors the real one closely enough for the
 * optimizers: `wp-content/`, `wp-includes/`, the generated `assets/` directory
 * and a home URL of `https://example.test`.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Optimizer;

use PHPUnit\Framework\TestCase;
use WeCache\Optimizer\Context;

abstract class OptimizerTestCase extends TestCase {

	protected string $tmp = '';

	protected function setUp(): void {
		// The API, the named character reference table and the esc_url() stand-in
		// come from the bootstrap: the whole suite shares one copy.
		we_cache_tests_load_html_api();

		$this->tmp = rtrim( str_replace( '\\', '/', sys_get_temp_dir() ), '/' ) . '/we-cache-optimizer-' . bin2hex( random_bytes( 6 ) );

		$this->mkdir( 'wp-content/themes/divi-child' );
		$this->mkdir( 'wp-includes/js' );
		$this->mkdir( 'wp-content/cache/we-cache/assets' );
	}

	protected function tearDown(): void {
		if ( '' !== $this->tmp && is_dir( $this->tmp ) ) {
			self::remove_tree( $this->tmp );
		}
	}

	protected function site_root(): string {
		return $this->tmp . '/site';
	}

	protected function mkdir( string $relative_path ): string {
		$path = $this->site_root() . '/' . ltrim( $relative_path, '/' );

		if ( ! is_dir( $path ) ) {
			mkdir( $path, 0755, true );
		}

		return $path;
	}

	/**
	 * Writes a file inside the fake site and returns its absolute path.
	 */
	protected function write_file( string $relative_path, string $contents ): string {
		$path = $this->site_root() . '/' . ltrim( $relative_path, '/' );

		$this->mkdir( dirname( $relative_path ) );
		file_put_contents( $path, $contents );

		return $path;
	}

	/**
	 * A Context pointing at the fake site, optionally for another home URL (the
	 * real fixture was served from a real site).
	 */
	protected function context( string $home_url = 'https://example.test' ): Context {
		$root = $this->site_root();

		return new Context(
			$home_url,
			$root . '/wp-content',
			$home_url . '/wp-content',
			$root . '/wp-includes',
			$home_url . '/wp-includes',
			$root . '/wp-content/cache/we-cache/assets',
			$home_url . '/wp-content/cache/we-cache/assets'
		);
	}

	/**
	 * A minimal, valid document around the markup under test.
	 */
	protected function document( string $head, string $body = '' ): string {
		return "<!DOCTYPE html>\n<html lang=\"es\">\n<head>\n<meta charset=\"utf-8\">\n"
			. $head . "\n</head>\n<body>\n" . $body . "\n</body>\n</html>\n";
	}

	protected static function remove_tree( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			unlink( $path );

			return;
		}

		if ( ! is_dir( $path ) ) {
			return;
		}

		$entries = scandir( $path );

		foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}

			self::remove_tree( rtrim( $path, '/\\' ) . '/' . $entry );
		}

		rmdir( $path );
	}
}
