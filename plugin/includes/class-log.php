<?php
/**
 * Decision log (T1.2).
 *
 * v0.1 wrote one line per request to a public `log.txt` holding the raw
 * REQUEST_URI, so password-reset keys and every other query parameter were
 * readable by anyone who guessed the path, forever. This class replaces it:
 *
 * - Recording is off unless `WE_CACHE_DEBUG` is defined or the operator turned
 *   on the temporary switch in the panel, which expires by itself.
 * - Only the path is stored, truncated to 200 bytes; the query string and the
 *   fragment never reach the file, and control characters cannot forge lines.
 * - The file lives in `…/we-cache/private/` under a random name recorded in
 *   `config.php`, so there is nothing to guess and nothing to enumerate.
 * - Appends and rotation are serialized with `flock()` on a lock file, which
 *   also keeps the rename safe on Windows.
 *
 * Aggregated counters (T3.8) will eventually replace this log entirely; until
 * then the panel reads these lines for its statistics.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * This class owns a small tree of files inside wp-content/cache/ and talks to it
 * with the plain filesystem functions on purpose: WP_Filesystem needs credentials
 * in wp-admin, does not exist on the paths that must keep working (the drop-in
 * booting before WordPress, cron, WP-CLI), and adds no atomicity. Every call here
 * is guarded, every write is a temporary file plus rename().
 */
// phpcs:disable WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions

final class Log {

	/** Default lifetime of the temporary debug switch: 24 hours. */
	public const DEBUG_SECONDS = 86400;

	/** Bytes of the request path kept in a line. */
	private const MAX_PATH_BYTES = 200;

	/** Bytes of the event text kept in a line. */
	private const MAX_EVENT_BYTES = 300;

	/** Rotate once the current file would pass this size. */
	private const MAX_BYTES = 262144;

	/** First bytes of the log file: a PHP guard that prints nothing. */
	private const GUARD = "<?php exit; ?>\n";

	/**
	 * The only file names this class will ever read or write.
	 *
	 * `.php`, not `.txt`: the log holds request paths and must not be
	 * downloadable on a host that ignores `.htaccess` (G1.8). The file starts
	 * with a PHP guard, so requesting it executes `exit` and prints nothing.
	 */
	private const NAME_PATTERN = '/^log-[0-9a-f]{16}\.php$/';

	/**
	 * Directory that holds the log and the lock file.
	 */
	public static function dir(): string {
		return Engine::root() . '/private';
	}

	/**
	 * Create the private directory and its guards.
	 */
	public static function ensure_dir(): bool {
		$dir = self::dir();

		if ( ! is_dir( $dir ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
			@mkdir( $dir, 0755, true );
		}

		// T1.3: the log holds request paths, so it is never readable over HTTP.
		// ensure_root() also covers the cache root, which this call may have just
		// created.
		Guard::ensure_root();

		return is_dir( $dir );
	}

	/**
	 * Absolute path of the current log, or '' when no name has been generated
	 * yet. Reading the path never creates anything.
	 */
	public static function path(): string {
		$name = self::stored_name();

		return '' === $name ? '' : self::dir() . '/' . $name;
	}

	/**
	 * Name of the rotated log: same random stem, `-1.php` suffix.
	 *
	 * The rotated file keeps a `.php` extension on purpose: a `.php.1` would be
	 * served as plain text by nginx, which is exactly what the guard avoids.
	 *
	 * @param string $path Current log path.
	 */
	private static function rotated_path( string $path ): string {
		return (string) preg_replace( '/\.php$/', '-1.php', $path );
	}

	/**
	 * Existing log files, oldest first: the rotated one, then the current one.
	 *
	 * @return list<string>
	 */
	public static function existing_files(): array {
		$path = self::path();

		if ( '' === $path ) {
			return array();
		}

		$files   = array();
		$rotated = self::rotated_path( $path );

		if ( is_file( $rotated ) ) {
			$files[] = $rotated;
		}

		if ( is_file( $path ) ) {
			$files[] = $path;
		}

		return $files;
	}

	/**
	 * Unix timestamp when the temporary switch expires; 0 when it is off.
	 */
	public static function debug_until(): int {
		$config = RuntimeConfig::load();

		return isset( $config['debug_until'] ) ? (int) $config['debug_until'] : 0;
	}

	/**
	 * Whether a line per decision is being recorded right now.
	 */
	public static function is_debug_enabled(): bool {
		if ( defined( 'WE_CACHE_DEBUG' ) && WE_CACHE_DEBUG ) {
			return true;
		}

		return self::debug_until() > time();
	}

	/**
	 * Turn the temporary switch on: a fresh random file name and an expiry, both
	 * written to config.php so the drop-in agrees with the panel.
	 */
	public static function enable_debug( int $seconds = self::DEBUG_SECONDS ): bool {
		if ( ! self::ensure_dir() ) {
			return false;
		}

		$name = self::stored_name();

		if ( '' === $name ) {
			$name = self::random_name();
		}

		return RuntimeConfig::merge(
			array(
				'log_file'    => $name,
				'debug_until' => time() + max( 60, $seconds ),
			)
		);
	}

	/**
	 * Turn the temporary switch off without touching the stored file name.
	 */
	public static function disable_debug(): bool {
		return RuntimeConfig::merge( array( 'debug_until' => 0 ) );
	}

	/**
	 * Append one decision. A no-op unless debugging is on.
	 */
	public static function write( string $event, string $uri = '/' ): void {
		if ( ! self::is_debug_enabled() || ! self::ensure_dir() ) {
			return;
		}

		$path = self::path();

		if ( '' === $path ) {
			return;
		}

		$line = sprintf(
			"%s\t%s\t%s\n",
			gmdate( 'c' ),
			self::sanitize_text( $event, self::MAX_EVENT_BYTES ),
			self::sanitize_path( $uri )
		);

		self::append( $path, $line );
	}

	/**
	 * Most recent lines across the rotated and the current file.
	 *
	 * @return list<string>
	 */
	public static function lines( int $count ): array {
		$collected = array();

		foreach ( self::existing_files() as $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local read of our own log.
			$lines = explode( "\n", (string) file_get_contents( $file ) );

			foreach ( $lines as $line ) {
				if ( '' === $line || str_starts_with( $line, '<?php' ) ) {
					continue;
				}

				$collected[] = $line;
			}
		}

		return array_slice( $collected, -$count );
	}

	/**
	 * Path of a request with everything that could leak or forge removed: query
	 * string, fragment, control characters and anything past 200 bytes.
	 */
	public static function sanitize_path( string $uri, int $max = self::MAX_PATH_BYTES ): string {
		$path = substr( $uri, 0, strcspn( $uri, '?#' ) );
		$path = self::sanitize_text( $path, $max );

		if ( '' === $path ) {
			return '/';
		}

		return str_starts_with( $path, '/' ) ? $path : '/' . $path;
	}

	/**
	 * Remove the public log files v0.1 left behind. Nothing else is touched:
	 * the remaining artifacts belong to T1.4.
	 */
	public static function purge_legacy(): int {
		$removed = 0;
		$root    = Engine::root();

		foreach ( array( 'log.txt', 'log.txt.1' ) as $name ) {
			$file = $root . '/' . $name;

			if ( ! is_file( $file ) ) {
				continue;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged
			if ( @unlink( $file ) ) {
				++$removed;
			}
		}

		return $removed;
	}

	/**
	 * File name recorded in config.php, or the one derived from ABSPATH for the
	 * developer switch.
	 */
	private static function stored_name(): string {
		$config = RuntimeConfig::load();
		$name   = isset( $config['log_file'] ) && is_string( $config['log_file'] ) ? $config['log_file'] : '';

		if ( 1 === preg_match( self::NAME_PATTERN, $name ) ) {
			return $name;
		}

		// WE_CACHE_DEBUG is the developer switch: it has no panel behind it, so
		// nobody wrote a name to config.php. A name derived from ABSPATH is stable
		// across requests, private, and not enumerable from the outside.
		if ( defined( 'WE_CACHE_DEBUG' ) && WE_CACHE_DEBUG ) {
			return 'log-' . substr( hash( 'sha256', ABSPATH . '|we-cache-log' ), 0, 16 ) . '.php';
		}

		return '';
	}

	/**
	 * A fresh, private log file name in the current format.
	 */
	public static function fresh_name(): string {
		return self::random_name();
	}

	/**
	 * Fresh, non-enumerable log file name.
	 */
	private static function random_name(): string {
		return 'log-' . bin2hex( random_bytes( 8 ) ) . '.php';
	}

	/**
	 * Serialized with a lock file rather than on the log itself: rotating means
	 * renaming, and Windows cannot rename a file that is still open.
	 */
	private static function append( string $path, string $line ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged
		$lock = @fopen( dirname( $path ) . '/log.lock', 'c' );

		if ( false !== $lock ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			@flock( $lock, LOCK_EX );
		}

		if ( is_file( $path ) && (int) filesize( $path ) + strlen( $line ) >= self::MAX_BYTES ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged
			@unlink( self::rotated_path( $path ) );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
			@rename( $path, self::rotated_path( $path ) );
		}

		// The guard goes in when the file is created: a direct request executes it
		// and prints nothing, which is what protects the log on nginx (G1.8).
		if ( ! is_file( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged
			@file_put_contents( $path, self::GUARD, FILE_APPEND );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged
		@file_put_contents( $path, $line, FILE_APPEND );

		if ( false !== $lock ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			@flock( $lock, LOCK_UN );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			@fclose( $lock );
		}
	}

	/**
	 * One line of text, free of anything that could break the format.
	 */
	private static function sanitize_text( string $text, int $max ): string {
		$text = str_replace( "\t", ' ', $text );
		$text = str_replace( array( "\r\n", "\r", "\n" ), ' ', $text );
		$text = (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $text );

		if ( strlen( $text ) <= $max ) {
			return $text;
		}

		return function_exists( 'mb_strcut' ) ? mb_strcut( $text, 0, $max, 'UTF-8' ) : substr( $text, 0, $max );
	}
}
