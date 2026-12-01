<?php
/**
 * The wp-config.php temporary file must never be readable over HTTP (T16/S18).
 *
 * `Config::atomic_write()` replaces wp-config.php with a temporary file in the
 * same directory and then `rename()`s it into place. Until now that temporary
 * was named `wp-config.php.tmp-<12 hex>` and written with the default umask
 * (0644), so during the window before the rename a web server would hand it out
 * as plain text — database credentials included — because the name does not end
 * in `.php` (L31/V5, open since 0.3.0).
 *
 * The rule S18 states, and this test pins:
 *
 * - the temporary name a server never serves raw: leading dot, `.php` suffix,
 *   32 hex characters of `random_bytes(16)`, same directory so `rename()` stays
 *   atomic (`Config::temporary_path()`);
 * - the file is created exclusively and chmod 0600 BEFORE it receives a byte of
 *   wp-config.php, and takes the destination's original mode only afterwards;
 * - every failure path (write, rename + copy fallback) removes the temporary
 *   and leaves wp-config.php untouched.
 *
 * The order of the filesystem calls is observed with namespace-local function
 * overrides: inside `namespace WeCache` an unqualified `fopen()`/`fwrite()`/
 * `chmod()` call resolves to `WeCache\fopen()` first, so the subprocess can
 * record what the class did without the class growing a test-only seam.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Security;

use PHPUnit\Framework\TestCase;
use WeCache\Config;
use WeCache\Tests\Unit\Lifecycle\LifecycleHarness;

require_once WE_CACHE_PLUGIN_DIR . 'includes/class-config.php';

final class ConfigTempFileTest extends TestCase {

	/**
	 * The safe temporary name: dot-prefixed, `.php`, 32 hex, same directory.
	 */
	private const NAME_PATTERN = '/^\.wp-config-we-cache-[0-9a-f]{32}\.tmp\.php$/';

	/**
	 * Filesystem calls `Config` makes, recorded instead of hidden.
	 */
	private const INTERCEPTORS = <<<'PHP'
	function note( string $call, string $path, int $mode = -1, int $size = -1, string $argument = '' ): void {
		$GLOBALS['we_cache_probe'][] = array(
			'call'     => $call,
			'path'     => $path,
			'mode'     => $mode,
			'size'     => $size,
			'argument' => $argument,
		);
	}

	function fopen( string $filename, string $mode, bool $use_include_path = false, $context = null ) {
		note( 'fopen', $filename, -1, -1, $mode );

		return \fopen( $filename, $mode, $use_include_path, $context );
	}

	function chmod( string $filename, int $permissions ): bool {
		note( 'chmod', $filename, $permissions );

		return \chmod( $filename, $permissions );
	}

	function fwrite( $stream, string $data, ?int $length = null ) {
		$path = (string) stream_get_meta_data( $stream )['uri'];

		clearstatcache( true, $path );

		note( 'fwrite', $path, (int) ( @fileperms( $path ) & 0777 ), (int) @filesize( $path ) );

		if ( ! empty( $GLOBALS['we_cache_flags']['temp_fail_write'] ) ) {
			return false;
		}

		return null === $length ? \fwrite( $stream, $data ) : \fwrite( $stream, $data, $length );
	}

	function fflush( $stream ): bool {
		note( 'fflush', (string) stream_get_meta_data( $stream )['uri'] );

		return \fflush( $stream );
	}

	function fclose( $stream ): bool {
		note( 'fclose', (string) stream_get_meta_data( $stream )['uri'] );

		return \fclose( $stream );
	}

	function rename( string $from, string $to ) {
		if ( ! empty( $GLOBALS['we_cache_flags']['temp_fail_rename'] ) ) {
			note( 'rename-failed', $from );

			return false;
		}

		note( 'rename', $from );

		return \rename( $from, $to );
	}

	function copy( string $from, string $to ) {
		if ( ! empty( $GLOBALS['we_cache_flags']['temp_fail_copy'] ) ) {
			note( 'copy-failed', $from );

			return false;
		}

		note( 'copy', $from );

		return \copy( $from, $to );
	}

	function unlink( string $filename ): bool {
		note( 'unlink', $filename );

		return \unlink( $filename );
	}
PHP;

	/**
	 * One rewrite of a real wp-config.php, plus everything the probe saw.
	 */
	private const BODY = <<<'PHP'
	$path     = ABSPATH . 'wp-config.php';
	$original = "<?php\n"
		. "define( 'WP_CACHE', false ); // By Speed Optimizer by SiteGround\n"
		. "define( 'DB_NAME', 'wp' );\n"
		. "define( 'DB_PASSWORD', 'not-a-real-password' );\n"
		. "require_once ABSPATH . 'wp-settings.php';\n";

	file_put_contents( $path, $original );
	chmod( $path, 0640 );
	clearstatcache();

	$mode_before = (int) ( fileperms( $path ) & 0777 );
	$ensure      = \WeCache\Config::ensure_wp_cache();

	clearstatcache();

	$probe   = isset( $GLOBALS['we_cache_probe'] ) ? $GLOBALS['we_cache_probe'] : array();
	$entries = array();

	foreach ( (array) scandir( ABSPATH ) as $entry ) {
		if ( in_array( $entry, array( '.', '..' ), true ) ) {
			continue;
		}

		$entries[] = (string) $entry;
	}

	sort( $entries );

	$temp_exists = array();

	foreach ( $probe as $call ) {
		$called = (string) $call['path'];

		if ( str_ends_with( $called, '.tmp.php' ) ) {
			$temp_exists[ basename( $called ) ] = file_exists( $called );
		}
	}

	return array(
		'ensure'      => true === $ensure,
		'error'       => is_wp_error( $ensure ) ? $ensure->get_error_code() : '',
		'probe'       => $probe,
		'entries'     => $entries,
		'temp_exists' => $temp_exists,
		'mode_before' => $mode_before,
		'mode_after'  => (int) ( fileperms( $path ) & 0777 ),
		'content'     => (string) file_get_contents( $path ),
		'original'    => $original,
	);
PHP;

	private LifecycleHarness $harness;

	protected function tearDown(): void {
		if ( isset( $this->harness ) ) {
			$tmp = $this->harness->temp_dir();

			$this->harness->cleanup();

			self::assertDirectoryDoesNotExist( $tmp );
		}

		parent::tearDown();
	}

	/**
	 * S18: the name rule itself, called directly.
	 */
	public function test_the_temporary_name_is_dot_prefixed_php_and_unguessable(): void {
		$first  = Config::temporary_path( '/srv/site/wp-config.php' );
		$second = Config::temporary_path( '/srv/site/wp-config.php' );

		self::assertSame( '/srv/site', dirname( $first ), 'same directory, so rename() stays atomic' );
		self::assertStringStartsWith( '.', basename( $first ), 'a server never lists or serves a dot file by default' );
		self::assertStringEndsWith( '.php', basename( $first ), 'the suffix makes the server execute it instead of printing it' );
		self::assertMatchesRegularExpression( self::NAME_PATTERN, basename( $first ) );
		self::assertNotSame( $first, $second, 'two calls never produce the same name' );
		self::assertStringNotContainsString( 'wp-config.php.tmp-', $first, 'the servable 0.3.0 name is gone' );
	}

	/**
	 * S18: a successful rewrite leaves nothing behind and keeps the mode.
	 */
	public function test_a_successful_write_leaves_no_temporary_file_and_keeps_the_mode(): void {
		$data = $this->rewrite();

		self::assertTrue( $data['ensure'], 'wp-config.php is rewritten' );
		self::assertSame( array( 'wp-config.php' ), $data['entries'], 'nothing else is left in the directory' );
		self::assertNotSame( array(), $data['temp_exists'], 'the write went through a temporary file' );
		self::assertSame( array(), array_keys( (array) $data['temp_exists'], true, true ), 'no temporary path survives the write' );
		self::assertStringContainsString( "define( 'WP_CACHE', true ); // Added by We Cache", (string) $data['content'] );
		self::assertSame( $data['mode_before'], $data['mode_after'], 'the destination keeps its original mode bits' );

		$open = self::call( $data['probe'], 'fopen' );

		self::assertSame( 'x', $open['argument'], 'the temporary is created exclusively' );
		self::assertMatchesRegularExpression( self::NAME_PATTERN, basename( (string) $open['path'] ) );
		self::assertSame(
			rtrim( $this->harness->abspath(), '/' ),
			rtrim( str_replace( '\\', '/', (string) dirname( (string) $open['path'] ) ), '/' ),
			'the temporary lives beside wp-config.php, not in a temp directory'
		);

		$rename = self::call( $data['probe'], 'rename' );

		self::assertSame( $open['path'], $rename['path'], 'the file that was written is the one renamed into place' );
	}

	/**
	 * S18: permissions come before the credentials, on every platform.
	 */
	public function test_the_temporary_is_locked_down_before_it_receives_the_credentials(): void {
		$data = $this->rewrite();

		self::assertNotSame( 0600, $data['mode_before'], 'the destination mode differs from the temporary mode' );

		$temp = (string) self::call( $data['probe'], 'fopen' )['path'];

		$private  = self::position( $data['probe'], 'chmod', $temp, 0600 );
		$written  = self::position( $data['probe'], 'fwrite', $temp );
		$restored = self::position( $data['probe'], 'chmod', $temp, (int) $data['mode_before'] );
		$renamed  = self::position( $data['probe'], 'rename', $temp );

		self::assertGreaterThan( -1, $private, 'the temporary is chmod 0600' );
		self::assertGreaterThan( $private, $written, 'the 0600 chmod happens before any content is written' );
		self::assertGreaterThan( $written, $restored, 'the destination mode is put back only after the content' );
		self::assertGreaterThan( $restored, $renamed, 'the file is renamed last' );
	}

	/**
	 * S18: the temporary really is 0600 while the credentials are in it.
	 *
	 * Windows only maps the read-only bit onto a file, so `chmod()` cannot
	 * express 0600 and the mode bits of a temporary file cannot be asserted
	 * there. The order those permissions are applied in is pinned by
	 * `test_the_temporary_is_locked_down_before_it_receives_the_credentials()`,
	 * which runs on every platform.
	 */
	public function test_the_temporary_file_is_0600_while_it_receives_the_credentials(): void {
		if ( 'Windows' === PHP_OS_FAMILY ) {
			self::markTestSkipped(
				'Windows cannot express 0600 with chmod(): only the read-only bit exists, so the mode bits '
				. 'of the temporary file are not observable on this platform. The order in which the '
				. 'permissions are applied is covered by the ordering test, which runs everywhere.'
			);
		}

		$data  = $this->rewrite();
		$write = self::call( $data['probe'], 'fwrite' );

		self::assertSame( 0600, $write['mode'], 'the file is private before it holds a single credential' );
		self::assertSame( 0, $write['size'], 'and still empty at that point' );
	}

	/**
	 * S18: a failed write removes the temporary and leaves wp-config.php alone.
	 */
	public function test_a_failed_write_leaves_no_temporary_file(): void {
		$data = $this->rewrite( array( 'temp_fail_write' => true ) );

		self::assertFalse( $data['ensure'], 'the rewrite reports the failure' );
		self::assertSame( 'we_cache_config_write', $data['error'] );
		self::assertNotSame( array(), $data['temp_exists'], 'a temporary was created before the write failed' );
		self::assertSame( array(), array_keys( (array) $data['temp_exists'], true, true ), 'no temporary path survives' );
		self::assertSame( array( 'wp-config.php' ), $data['entries'], 'the directory only keeps wp-config.php' );
		self::assertSame( $data['original'], $data['content'], 'wp-config.php is untouched' );
	}

	/**
	 * S18: rename and its Windows copy fallback both fail → temporary removed.
	 */
	public function test_a_failed_rename_and_copy_leave_no_temporary_file(): void {
		$data = $this->rewrite(
			array(
				'temp_fail_rename' => true,
				'temp_fail_copy'   => true,
			)
		);

		$calls = array_column( (array) $data['probe'], 'call' );

		self::assertContains( 'rename-failed', $calls, 'the rename was attempted' );
		self::assertContains( 'copy-failed', $calls, 'and so was the copy fallback' );

		self::assertFalse( $data['ensure'] );
		self::assertSame( 'we_cache_config_write', $data['error'] );
		self::assertNotSame( array(), $data['temp_exists'], 'a temporary was created before the rename failed' );
		self::assertSame( array(), array_keys( (array) $data['temp_exists'], true, true ), 'no temporary path survives' );
		self::assertSame( array( 'wp-config.php' ), $data['entries'], 'the directory only keeps wp-config.php' );
		self::assertSame( $data['original'], $data['content'], 'wp-config.php is untouched' );
	}

	/**
	 * Run one rewrite in a subprocess with the recording overrides in place.
	 *
	 * @param array<string, bool> $flags Failure switches the overrides read.
	 * @return array<string, mixed>
	 */
	private function rewrite( array $flags = array() ): array {
		$this->harness = new LifecycleHarness();

		foreach ( $flags as $name => $value ) {
			$this->harness->set_flag( $name, $value );
		}

		$result = $this->harness->run(
			"namespace WeCache {\n\n" . self::INTERCEPTORS . "\n}\n\nnamespace {\n\n" . self::BODY . "\n}\n"
		);

		self::assertIsArray( $result['data'] );

		return $result['data'];
	}

	/**
	 * First recorded call of the given kind.
	 *
	 * @param mixed $probe Recorded calls.
	 * @return array{call: string, path: string, mode: int, size: int, argument: string}
	 */
	private static function call( $probe, string $name ): array {
		$position = self::position( $probe, $name );

		self::assertGreaterThan( -1, $position, 'the class called ' . $name . '()' );

		return (array) ( (array) $probe )[ $position ];
	}

	/**
	 * Index of the first recorded call, optionally matched on path and mode.
	 *
	 * @param mixed $probe Recorded calls.
	 */
	private static function position( $probe, string $name, string $path = '', int $mode = -1 ): int {
		$calls = is_array( $probe ) ? $probe : array();

		foreach ( array_values( $calls ) as $index => $call ) {
			if ( ! is_array( $call ) || ( $call['call'] ?? '' ) !== $name ) {
				continue;
			}

			if ( '' !== $path && ( $call['path'] ?? '' ) !== $path ) {
				continue;
			}

			if ( $mode > -1 && ( $call['mode'] ?? -1 ) !== $mode ) {
				continue;
			}

			return (int) $index;
		}

		return -1;
	}
}
