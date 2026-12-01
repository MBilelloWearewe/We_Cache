<?php
/**
 * The marked block inside `.htaccess` (G5.1/G5.2).
 *
 * Semantics, and nothing else:
 *
 * - A block is delimited by `# BEGIN <name>` and `# END <name>` on their own
 *   lines. Matching is exact (after trimming the line), so a foreign block whose
 *   marker merely starts with the same words is never mistaken for ours.
 * - Insertion appends the block at the end of the file and changes nothing else;
 *   replacement swaps exactly the lines between the markers, wherever they are.
 *   Removing the block returns the file to the bytes it had before insertion.
 * - A `# BEGIN` without its `# END` is left untouched (`malformed-block`): a
 *   half-written block means the file was edited by hand and guessing would risk
 *   taking another plugin's rules with it.
 * - Line endings are preserved: a CRLF file stays CRLF.
 * - Writes are atomic (temp file + rename in the same directory) and only happen
 *   when the contents actually change, so an unchanged site never touches the
 *   file.
 * - Replacing an existing block requires a backup directory. The backup holds
 *   the previous *whole file*, which is what a human needs to undo the change;
 *   it must be the plugin's private directory (already guarded), never the
 *   document root.
 *
 * The pure functions (`apply`, `strip`, `has_block`) take and return strings, so
 * every rule in this list is testable without touching a site.
 *
 * @package WeCache\Server
 */

declare(strict_types=1);

namespace WeCache\Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Htaccess {

	/** Rolling backup name inside the backup directory. */
	public const BACKUP_FILE = 'htaccess-previous.txt';

	/**
	 * Adds the block, or replaces the existing one, in a `.htaccess` string.
	 *
	 * `$prepend` puts a brand-new block at the very top of the file. It exists for
	 * one block only, the static HTML rewrite: Apache evaluates rules top-down and
	 * WordPress' own front controller ends with `RewriteRule . /index.php [L]`,
	 * which is appended *after* our block on a WordPress site. A rewrite of ours
	 * below that line would never run — the request is already handed to PHP.
	 * Replacing an existing block keeps it where it is, whatever this flag says,
	 * so the file never reshuffles itself.
	 *
	 * @param string $htaccess Current file contents.
	 * @param Block  $block    Block to write.
	 * @param bool   $prepend  Insert a new block at the top instead of the end.
	 * @return string New contents; identical to the input when nothing applies.
	 */
	public static function apply( string $htaccess, Block $block, bool $prepend = false ): string {
		$found = self::find( $htaccess, $block->name() );

		if ( $found['malformed'] ) {
			return $htaccess;
		}

		$eol = self::eol( $htaccess );

		$rendered = implode(
			$eol,
			array_merge( array( $block->begin() ), $block->lines(), array( $block->end() ) )
		) . $eol;

		if ( $found['found'] ) {
			return substr( $htaccess, 0, $found['start'] ) . $rendered . substr( $htaccess, $found['stop'] );
		}

		if ( '' === $htaccess ) {
			return $rendered;
		}

		if ( $prepend ) {
			return $rendered . $htaccess;
		}

		// A file whose last line has no line break gets one: the block is a set of
		// whole lines and cannot start in the middle of another directive.
		if ( ! str_ends_with( $htaccess, "\n" ) ) {
			return $htaccess . $eol . $rendered;
		}

		return $htaccess . $rendered;
	}

	/**
	 * Removes the block, leaving every other byte in place.
	 *
	 * @param string $htaccess Current file contents.
	 * @param string $name     Marker name.
	 */
	public static function strip( string $htaccess, string $name ): string {
		$found = self::find( $htaccess, $name );

		if ( ! $found['found'] || $found['malformed'] ) {
			return $htaccess;
		}

		return substr( $htaccess, 0, $found['start'] ) . substr( $htaccess, $found['stop'] );
	}

	/**
	 * Whether the file carries our block (complete, not malformed).
	 */
	public static function has_block( string $htaccess, string $name ): bool {
		$found = self::find( $htaccess, $name );

		return $found['found'] && ! $found['malformed'];
	}

	/**
	 * Whether the file carries a `# BEGIN` with no matching `# END`.
	 */
	public static function malformed( string $htaccess, string $name ): bool {
		return self::find( $htaccess, $name )['malformed'];
	}

	/**
	 * The current block as text, markers included, or an empty string.
	 */
	public static function current_block( string $htaccess, string $name ): string {
		$found = self::find( $htaccess, $name );

		if ( ! $found['found'] || $found['malformed'] ) {
			return '';
		}

		return substr( $htaccess, $found['start'], $found['stop'] - $found['start'] );
	}

	/**
	 * Writes the block into an existing, writable `.htaccess`.
	 *
	 * @param string $path       Absolute path of the `.htaccess` file.
	 * @param Block  $block      Block to write.
	 * @param string $backup_dir Directory for the previous contents; required when
	 *                           an existing block is being replaced.
	 * @param bool   $prepend    Insert a new block at the top of the file.
	 */
	public static function install( string $path, Block $block, string $backup_dir = '', bool $prepend = false ): Outcome {
		if ( ! is_file( $path ) ) {
			return Outcome::failed( Outcome::MISSING, $path );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Deliberate: the module patches .htaccess with temp + rename instead of WP_Filesystem, and has to run before WordPress exists (drop-in context).
		if ( ! is_writable( $path ) ) {
			return Outcome::failed( Outcome::NOT_WRITABLE, $path );
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$current = @file_get_contents( $path );

		if ( ! is_string( $current ) ) {
			return Outcome::failed( Outcome::READ_FAILED, $path );
		}

		if ( self::malformed( $current, $block->name() ) ) {
			return Outcome::failed( Outcome::MALFORMED, $path );
		}

		$next = self::apply( $current, $block, $prepend );

		if ( $next === $current ) {
			return Outcome::unchanged( $path );
		}

		$has_previous = '' !== self::current_block( $current, $block->name() );

		if ( '' === $backup_dir && $has_previous ) {
			return Outcome::failed( Outcome::NO_BACKUP_DIR, $path );
		}

		$backup = '';

		if ( '' !== $backup_dir ) {
			$backup = rtrim( str_replace( '\\', '/', $backup_dir ), '/' ) . '/' . self::BACKUP_FILE;

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Deliberate: see install().
			if ( ! is_dir( $backup_dir ) || ! is_writable( $backup_dir ) ) {
				return Outcome::failed( Outcome::BACKUP_FAILED, $path );
			}

			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			if ( false === @file_put_contents( $backup, $current, LOCK_EX ) ) {
				return Outcome::failed( Outcome::BACKUP_FAILED, $path );
			}
		}

		if ( ! self::replace( $path, $next ) ) {
			return Outcome::failed( Outcome::WRITE_FAILED, $path );
		}

		return Outcome::written( $path, $backup );
	}

	/**
	 * Removes the block from an existing `.htaccess` (deactivation, uninstall).
	 *
	 * @param string $path Absolute path of the `.htaccess` file.
	 * @param string $name Marker name.
	 */
	public static function remove( string $path, string $name ): Outcome {
		if ( ! is_file( $path ) ) {
			return Outcome::failed( Outcome::MISSING, $path );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Deliberate: see install().
		if ( ! is_writable( $path ) ) {
			return Outcome::failed( Outcome::NOT_WRITABLE, $path );
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$current = @file_get_contents( $path );

		if ( ! is_string( $current ) ) {
			return Outcome::failed( Outcome::READ_FAILED, $path );
		}

		if ( self::malformed( $current, $name ) ) {
			return Outcome::failed( Outcome::MALFORMED, $path );
		}

		$next = self::strip( $current, $name );

		if ( $next === $current ) {
			return Outcome::nothing( $path );
		}

		if ( ! self::replace( $path, $next ) ) {
			return Outcome::failed( Outcome::WRITE_FAILED, $path );
		}

		return Outcome::written( $path );
	}

	/**
	 * Whether the server reads `.htaccess` at all.
	 *
	 * LiteSpeed reads it like Apache. nginx ignores it, and behind an ALB or a CDN
	 * the TLS endpoint is not the web server either: those hosts get the nginx
	 * snippet and the loopback verification instead.
	 */
	public static function supports( string $server_software ): bool {
		return 1 === preg_match( '/apache|litespeed/i', $server_software );
	}

	/**
	 * Line ending used by a file, judged by its contents.
	 */
	private static function eol( string $contents ): string {
		return str_contains( $contents, "\r\n" ) ? "\r\n" : "\n";
	}

	/**
	 * Locates the block in a string.
	 *
	 * @return array{found: bool, malformed: bool, start: int, stop: int}
	 */
	private static function find( string $contents, string $name ): array {
		$begin_marker = '# BEGIN ' . $name;
		$end_marker   = '# END ' . $name;
		$begin        = null;
		$end          = null;

		foreach ( self::lines( $contents ) as $line ) {
			$trimmed = trim( $line['text'] );

			if ( null === $begin ) {
				if ( $trimmed === $begin_marker ) {
					$begin = $line;
				}

				continue;
			}

			if ( $trimmed === $end_marker ) {
				$end = $line;
				break;
			}
		}

		if ( null === $begin ) {
			return array(
				'found'     => false,
				'malformed' => false,
				'start'     => 0,
				'stop'      => 0,
			);
		}

		if ( null === $end ) {
			return array(
				'found'     => true,
				'malformed' => true,
				'start'     => $begin['start'],
				'stop'      => $begin['end'],
			);
		}

		return array(
			'found'     => true,
			'malformed' => false,
			'start'     => $begin['start'],
			'stop'      => $end['end'],
		);
	}

	/**
	 * Splits a string into lines with their byte offsets.
	 *
	 * @return list<array{text: string, start: int, end: int}>
	 */
	private static function lines( string $contents ): array {
		$lines  = array();
		$length = strlen( $contents );
		$offset = 0;

		while ( $offset < $length ) {
			$break = strpos( $contents, "\n", $offset );
			$end   = false === $break ? $length : $break + 1;

			$lines[] = array(
				'text'  => substr( $contents, $offset, $end - $offset ),
				'start' => $offset,
				'end'   => $end,
			);

			$offset = $end;
		}

		return $lines;
	}

	/**
	 * Atomic write: temp file in the same directory, then rename.
	 */
	private static function replace( string $path, string $contents ): bool {
		$dir = dirname( $path );
		$tmp = $dir . '/.we-cache-htaccess-' . bin2hex( random_bytes( 6 ) ) . '.tmp';

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === @file_put_contents( $tmp, $contents, LOCK_EX ) ) {
			return false;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failed stat only means the new file keeps the default mode.
		$permissions = @fileperms( $path );

		if ( false !== $permissions ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Deliberate: the renamed temp file has to keep the mode of the file it replaces.
			@chmod( $tmp, $permissions & 0777 );
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
		if ( ! @rename( $tmp, $path ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			@unlink( $tmp );

			return false;
		}

		return true;
	}
}
