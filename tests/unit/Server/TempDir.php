<?php
/**
 * Throw-away directories for the Server tests.
 *
 * Every test that writes files builds its tree under the system temp directory
 * (`sys_get_temp_dir()`, never the repository) and deletes it in tearDown. The
 * recursive delete restores write permissions first: Windows refuses to unlink a
 * file that a test made read-only.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Server;

trait TempDir {

	private string $we_cache_temp_dir = '';

	/**
	 * Creates a fresh temporary directory outside the repository.
	 */
	private function make_temp_dir(): string {
		$dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/we-cache-server-tests-' . bin2hex( random_bytes( 6 ) );

		if ( ! mkdir( $dir, 0777, true ) && ! is_dir( $dir ) ) {
			self::fail( 'could not create the temporary directory ' . $dir );
		}

		$this->we_cache_temp_dir = $dir;

		return $dir;
	}

	/**
	 * The directory created by make_temp_dir(), or an empty string.
	 */
	private function temp_dir(): string {
		return $this->we_cache_temp_dir;
	}

	/**
	 * Writes a fixture (or literal text) into a file below the temporary directory.
	 *
	 * @param string $relative Path relative to the temporary directory.
	 * @param string $contents Bytes to write.
	 */
	private function write_file( string $relative, string $contents ): string {
		$path = $this->temp_dir() . '/' . ltrim( $relative, '/' );
		$dir  = dirname( $path );

		if ( ! is_dir( $dir ) ) {
			mkdir( $dir, 0777, true );
		}

		file_put_contents( $path, $contents );

		return $path;
	}

	/**
	 * Contents of the realistic .htaccess fixture (SiteGround: CSP block plus
	 * SG Optimizer block), read from the repository, never from a site.
	 */
	private function htaccess_fixture(): string {
		$path = WE_CACHE_TESTS_DIR . '/fixtures/Server/htaccess-siteground.txt';

		self::assertFileExists( $path );

		return (string) file_get_contents( $path );
	}

	private function remove_temp_dir(): void {
		if ( '' === $this->we_cache_temp_dir ) {
			return;
		}

		$this->delete_tree( $this->we_cache_temp_dir );
		$this->we_cache_temp_dir = '';
	}

	private function delete_tree( string $path ): void {
		if ( is_link( $path ) ) {
			unlink( $path );

			return;
		}

		if ( ! is_dir( $path ) ) {
			if ( is_file( $path ) ) {
				chmod( $path, 0644 );
				unlink( $path );
			}

			return;
		}

		chmod( $path, 0755 );

		foreach ( (array) scandir( $path ) as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}

			$this->delete_tree( $path . '/' . $entry );
		}

		rmdir( $path );
	}
}
