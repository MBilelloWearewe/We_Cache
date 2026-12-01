<?php
/**
 * wp-config.php handling.
 *
 * Without `define( 'WP_CACHE', true );` WordPress never loads advanced-cache.php,
 * so no page cache of any kind can work. With WP Rocket gone nobody defines it
 * for us, and the operator may not have file access: this class adds the line
 * itself whenever it is allowed to, and explains the manual step when it is not.
 *
 * T1.1 rules:
 * - The rewrite itself is a pure function over a string (`rewrite_wp_cache()`).
 *   Only the tokens `define( 'WP_CACHE', ... )` count: commented-out defines are
 *   comment tokens and never match.
 * - Nothing is left next to wp-config.php. A pre-write copy, when one is taken at
 *   all, lives in `wp-content/cache/we-cache/private/` as `<?php exit;`-prefixed
 *   PHP with 0600 permissions, and is deleted once the new file verifies.
 * - The file is replaced atomically: temp file in the same directory, then
 *   `rename()`, never a partial in-place write. That temporary can never be read
 *   over HTTP while it holds the credentials (S18): it is dot-prefixed, ends in
 *   `.php` and is created 0600 before a byte is written (`temporary_path()`).
 * - Backups left behind by earlier versions are removed.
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

final class Config {

	/**
	 * The line this class writes, including the ownership comment that replaces
	 * any comment another cache plugin left on the same line (T2.4).
	 */
	private const COMMENT = '// Added by We Cache';

	private const LINE = "define( 'WP_CACHE', true ); " . self::COMMENT;

	/**
	 * Option that records that this plugin added the line (G1.4).
	 *
	 * Without it, deactivation could not tell its own line from one the operator
	 * or another plugin wrote, and removing it would break the site's cache setup.
	 */
	public const ADDED_OPTION = 'we_cache_wp_cache_added';

	/**
	 * Option that records the exact line this plugin took over, if any (L13).
	 *
	 * On a real site `wp-config.php` already carried
	 * `define( 'WP_CACHE', true ); // By Speed Optimizer by SiteGround`. Taking the
	 * line over is what lets deactivation drop it, but deleting it outright would
	 * leave the operator's own cache setup worse than it was found. So the previous
	 * line is recorded verbatim and restored on deactivation/uninstall: the site
	 * ends up exactly as it started.
	 */
	public const PREVIOUS_OPTION = 'we_cache_wp_cache_previous';

	/**
	 * Legacy backups this plugin used to leave beside wp-config.php. Matched on
	 * the exact file name, never on a glob.
	 */
	private const BACKUP_PATTERN = '/^wp-config\.php\.we-cache-backup-\d{14}$/';

	/**
	 * Whether this request already wrote `WP_CACHE` into wp-config.php (T11).
	 *
	 * A constant cannot be redefined in the request that writes it, so right after
	 * the repair the running site still reads `WP_CACHE` as false while the file is
	 * already correct. The diagnostics gate would otherwise refuse the very site it
	 * just repaired, reporting a state that no longer exists on disk.
	 */
	private static bool $repaired = false;

	/**
	 * Resolved path of wp-config.php, in the docroot or one level above it.
	 */
	public static function path(): string {
		return self::resolve( ABSPATH );
	}

	/**
	 * Candidate locations, docroot first, for a given WordPress root.
	 *
	 * @param string $abspath WordPress root, with or without a trailing slash.
	 * @return string[]
	 */
	public static function candidate_paths( string $abspath ): array {
		$base   = rtrim( str_replace( '\\', '/', $abspath ), '/' );
		$parent = rtrim( str_replace( '\\', '/', (string) dirname( $base ) ), '/' );

		$paths = array( $base . '/wp-config.php' );

		if ( '' !== $parent && '.' !== $parent && $parent !== $base ) {
			$paths[] = $parent . '/wp-config.php';
		}

		return $paths;
	}

	/**
	 * First existing candidate, or the docroot candidate when none exists.
	 *
	 * @param string $abspath WordPress root.
	 */
	public static function resolve( string $abspath ): string {
		$candidates = self::candidate_paths( $abspath );

		foreach ( $candidates as $candidate ) {
			if ( is_file( $candidate ) ) {
				return str_replace( '/', DIRECTORY_SEPARATOR, $candidate );
			}
		}

		return str_replace( '/', DIRECTORY_SEPARATOR, $candidates[0] );
	}

	/**
	 * Whether this request already has WP_CACHE defined as true.
	 */
	public static function is_defined(): bool {
		return defined( 'WP_CACHE' ) && WP_CACHE;
	}

	/**
	 * Whether this request already wrote `WP_CACHE` into wp-config.php (T11).
	 *
	 * The line takes effect on the next request, which is what the diagnostics row
	 * says out loud. It is a per-request fact, never stored: the next request reads
	 * the constant for itself.
	 */
	public static function repaired_in_this_request(): bool {
		return self::$repaired;
	}

	/**
	 * Rewrite a wp-config.php body so that WP_CACHE is defined and true.
	 *
	 * Pure: no filesystem, no WordPress. Returns the original string untouched
	 * for `already` and `unsupported`, which is what makes it safe to call on a
	 * file before deciding whether to write anything.
	 *
	 * @param string $contents Full file contents.
	 * @return array{status: string, contents: string, previous: string} Status is
	 *         `already`, `rewritten` or `unsupported`; `previous` is the exact line
	 *         that was taken over (L13), or '' when the line was added from scratch.
	 */
	public static function rewrite_wp_cache( string $contents ): array {
		$tokens = token_get_all( $contents );
		$count  = count( $tokens );
		$out    = '';
		$before = '';

		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];

			if ( is_array( $token ) && T_STRING === $token[0] && 'define' === strtolower( $token[1] ) ) {
				$match = self::match_define( $tokens, $i );

				if ( 'unsupported' === $match['status'] ) {
					return array(
						'status'   => 'unsupported',
						'contents' => $contents,
						'previous' => '',
					);
				}

				if ( 'match' === $match['status'] ) {
					if ( $match['is_true'] ) {
						$comment = self::trailing_comment( $tokens, $match['end'] );

						// T2.4: a `true` line that another cache plugin annotated is taken
						// over, so deactivation can find and remove the line it owns. A true
						// line the operator wrote is theirs and is left exactly as it is.
						if ( '' === $comment || self::COMMENT === $comment ) {
							return array(
								'status'   => 'already',
								'contents' => $contents,
								'previous' => '',
							);
						}
					}

					$end     = self::swallow_line_comment( $tokens, $match['end'] );
					$managed = self::line_text( $tokens, $i, $end );

					// T2.4/L13: whatever line is taken over is recorded verbatim — true or
					// false — so deactivation restores it instead of deleting it. Only a
					// `true` line used to be recorded, so SiteGround's own
					// `define( 'WP_CACHE', false ); // By Speed Optimizer by SiteGround`
					// was rewritten and then lost on deactivation (T15/V3).
					$before = $managed;

					$out .= self::LINE;
					$i    = $end;
					continue;
				}
			}

			$out .= is_array( $token ) ? $token[1] : $token;
		}

		if ( $out === $contents ) {
			$out = self::inject( $contents, self::LINE, self::eol( $contents ) );
		}

		return array(
			'status'   => 'rewritten',
			'contents' => $out,
			'previous' => $before,
		);
	}

	/**
	 * The exact text of a `define( 'WP_CACHE', … );` line, comment included.
	 *
	 * Rebuilt from the token stream between two indexes and flattened onto one
	 * line: this is what `remove_wp_cache()` puts back (L13).
	 *
	 * @param array<int, array<int, mixed>|string> $tokens Token stream.
	 * @param int                                  $from   First token of the statement.
	 * @param int                                  $to     Last token (the comment, if any).
	 */
	private static function line_text( array $tokens, int $from, int $to ): string {
		$text  = '';
		$count = count( $tokens );

		for ( $i = $from; $i <= $to && $i < $count; $i++ ) {
			$text .= self::text( $tokens[ $i ] );
		}

		$text = (string) preg_replace( '/\s+/', ' ', $text );

		return trim( $text );
	}

	/**
	 * Make sure WP_CACHE is defined and true.
	 *
	 * @return true|\WP_Error
	 */
	public static function ensure_wp_cache() {
		$path = self::path();

		if ( ! is_file( $path ) ) {
			return self::is_defined()
				? true
				: new \WP_Error( 'we_cache_no_config', 'No se encontró wp-config.php.' );
		}

		if ( ! wp_is_writable( $path ) ) {
			if ( self::is_defined() ) {
				return true;
			}

			return new \WP_Error(
				'we_cache_config_readonly',
				'wp-config.php no es escribible. Agregá esta línea a mano antes de "That\'s all, stop editing!": define( \'WP_CACHE\', true );'
			);
		}

		$contents = @file_get_contents( $path );

		if ( ! is_string( $contents ) || '' === $contents ) {
			return new \WP_Error( 'we_cache_config_unreadable', 'No se pudo leer wp-config.php.' );
		}

		$rewrite = self::rewrite_wp_cache( $contents );

		if ( 'unsupported' === $rewrite['status'] ) {
			return new \WP_Error(
				'we_cache_config_unexpected',
				'wp-config.php define WP_CACHE de una forma que el plugin no reescribe con seguridad. Revisalo a mano.'
			);
		}

		if ( 'already' === $rewrite['status'] ) {
			self::cleanup_backups();
			return true;
		}

		// A broken wp-config is a dead site: refuse anything that would drop the
		// bootstrap line or that does not read back as a correct definition.
		if ( ! str_contains( $rewrite['contents'], 'wp-settings.php' ) ) {
			return new \WP_Error( 'we_cache_config_unsafe', 'El archivo resultante no incluye wp-settings.php. No se escribió nada.' );
		}

		if ( 'already' !== self::rewrite_wp_cache( $rewrite['contents'] )['status'] ) {
			return new \WP_Error( 'we_cache_config_unsafe', 'La línea resultante no define WP_CACHE como true. No se escribió nada.' );
		}

		$backup = self::write_private_backup( $contents );

		if ( ! self::atomic_write( $path, $rewrite['contents'] ) ) {
			return new \WP_Error( 'we_cache_config_write', 'No se pudo escribir wp-config.php.' );
		}

		$written = @file_get_contents( $path );

		if (
			! is_string( $written )
			|| ! str_contains( $written, 'wp-settings.php' )
			|| 'already' !== self::rewrite_wp_cache( $written )['status']
		) {
			if ( null !== $backup ) {
				self::atomic_write( $path, $contents );
			}

			return new \WP_Error( 'we_cache_config_verify', 'wp-config.php no se pudo verificar después de escribir. Se restauró el original.' );
		}

		if ( null !== $backup ) {
			@unlink( $backup );
		}

		self::$repaired = true;

		// G1.4/L13: remember that the line is ours — and, if a line was taken over,
		// which line it was, so deactivation can put it back instead of deleting it.
		if ( function_exists( 'update_option' ) ) {
			update_option( self::ADDED_OPTION, 1 );

			if ( '' === $rewrite['previous'] ) {
				delete_option( self::PREVIOUS_OPTION );
			} else {
				update_option( self::PREVIOUS_OPTION, $rewrite['previous'] );
			}
		}

		self::cleanup_backups();

		return true;
	}

	/**
	 * Remove the `WP_CACHE` line, or restore the one this plugin took over (L13).
	 *
	 * Three outcomes, in this order:
	 *
	 * - the plugin added the line itself → the line goes;
	 * - the plugin took over a line another cache plugin owned (for example
	 *   SiteGround Optimizer's own `define( 'WP_CACHE', true );` with its comment) →
	 *   that exact line is put back, so the site ends up as it was found;
	 * - the line was the operator's → this plugin never claimed it, so nothing
	 *   happens.
	 *
	 * The exact line is matched, never a pattern.
	 *
	 * @return bool True when the file was changed.
	 */
	public static function remove_wp_cache(): bool {
		if ( ! function_exists( 'get_option' ) || ! get_option( self::ADDED_OPTION ) ) {
			return false;
		}

		$path = self::path();

		if ( ! is_file( $path ) || ! wp_is_writable( $path ) ) {
			return false;
		}

		$contents = @file_get_contents( $path );

		if ( ! is_string( $contents ) || ! str_contains( $contents, self::LINE ) ) {
			self::forget_ownership();

			return false;
		}

		$previous = function_exists( 'get_option' ) ? get_option( self::PREVIOUS_OPTION, '' ) : '';
		$previous = is_string( $previous ) ? trim( $previous ) : '';

		if ( '' !== $previous && str_contains( $previous, 'WP_CACHE' ) ) {
			$updated = str_replace( array( self::LINE . "\r\n", self::LINE . "\n", self::LINE ), array( $previous . "\r\n", $previous . "\n", $previous ), $contents );

			if ( ! str_contains( $updated, 'wp-settings.php' ) ) {
				return false;
			}

			if ( ! self::atomic_write( $path, $updated ) ) {
				return false;
			}

			$written = @file_get_contents( $path );

			if ( ! is_string( $written ) || str_contains( $written, self::LINE ) || ! str_contains( $written, $previous ) ) {
				return false;
			}

			self::forget_ownership();

			return true;
		}

		$updated = str_replace( array( self::LINE . "\r\n", self::LINE . "\n", self::LINE ), '', $contents );

		if ( ! str_contains( $updated, 'wp-settings.php' ) || str_contains( $updated, "define( 'WP_CACHE'" ) ) {
			return false;
		}

		if ( ! self::atomic_write( $path, $updated ) ) {
			return false;
		}

		$written = @file_get_contents( $path );

		if ( ! is_string( $written ) || str_contains( $written, self::LINE ) ) {
			return false;
		}

		self::forget_ownership();

		return true;
	}

	/**
	 * Drop both ownership records, once the file no longer needs them.
	 */
	private static function forget_ownership(): void {
		if ( ! function_exists( 'delete_option' ) ) {
			return;
		}

		delete_option( self::ADDED_OPTION );
		delete_option( self::PREVIOUS_OPTION );
	}

	/**
	 * Remove legacy wp-config backups from the docroot and its parent.
	 *
	 * @return int Number of files removed.
	 */
	public static function cleanup_backups(): int {
		$root = rtrim( ABSPATH, '/\\' );

		return self::cleanup_backups_in( array( $root, (string) dirname( $root ) ) );
	}

	/**
	 * Remove legacy wp-config backups from the given directories.
	 *
	 * @param string[] $directories Directories to scan.
	 * @return int Number of files removed.
	 */
	public static function cleanup_backups_in( array $directories ): int {
		$removed = 0;

		foreach ( array_unique( $directories ) as $directory ) {
			if ( '' === $directory || ! is_dir( $directory ) ) {
				continue;
			}

			$entries = @scandir( $directory );

			if ( false === $entries ) {
				continue;
			}

			foreach ( $entries as $entry ) {
				if ( ! preg_match( self::BACKUP_PATTERN, $entry ) ) {
					continue;
				}

				$file = rtrim( $directory, '/\\' ) . DIRECTORY_SEPARATOR . $entry;

				if ( is_file( $file ) && ! is_link( $file ) && @unlink( $file ) ) {
					++$removed;
				}
			}
		}

		return $removed;
	}

	/**
	 * Copy the current wp-config.php outside the docroot before rewriting it.
	 *
	 * The copy is PHP that exits immediately, so even a server that ignores
	 * `.htaccess` returns an empty body instead of database credentials.
	 *
	 * @param string $contents Current file contents.
	 * @return string|null Path of the backup, or null when no backup was taken.
	 */
	private static function write_private_backup( string $contents ): ?string {
		if ( ! defined( 'WP_CONTENT_DIR' ) ) {
			return null;
		}

		$directory = rtrim( (string) WP_CONTENT_DIR, '/\\' ) . '/cache/we-cache/private';

		if ( ! is_dir( $directory ) && ! @mkdir( $directory, 0700, true ) && ! is_dir( $directory ) ) {
			return null;
		}

		$file = $directory . '/wp-config-' . gmdate( 'YmdHis' ) . '.php';

		if ( @file_put_contents( $file, "<?php exit; ?>\n" . $contents, LOCK_EX ) === false ) {
			return null;
		}

		@chmod( $file, 0600 );

		return $file;
	}

	/**
	 * Name of the temporary file used to replace a file atomically (S18).
	 *
	 * A web server serves anything it does not have to run through PHP. During the
	 * window between the write and the rename, a temporary named
	 * `wp-config.php.tmp-<hex>` — what this class used to create, with the default
	 * umask — would be handed out as plain text, database credentials included.
	 *
	 * This name cannot be read that way whatever the server's configuration: the
	 * leading dot keeps it out of directory listings and default deny rules, the
	 * `.php` suffix makes the server execute it instead of printing it, and the 32
	 * hex characters of `random_bytes( 16 )` make it unguessable. The directory is
	 * the destination's own, so `rename()` stays atomic.
	 *
	 * @param string $path Destination path.
	 * @return string Temporary path beside the destination.
	 */
	public static function temporary_path( string $path ): string {
		$base   = basename( $path );
		$prefix = (string) substr( $path, 0, strlen( $path ) - strlen( $base ) );
		$stem   = str_ends_with( $base, '.php' ) ? substr( $base, 0, -4 ) : $base;

		return $prefix . '.' . $stem . '-we-cache-' . bin2hex( random_bytes( 16 ) ) . '.tmp.php';
	}

	/**
	 * Replace a file atomically: same directory, then rename.
	 *
	 * S18: the temporary never exists on disk as readable text. It is created
	 * exclusively (mode `x`, so an existing file is never followed or overwritten),
	 * chmod 0600 while it is still empty, receives its content, takes the
	 * destination's original mode, and only then is renamed into place. Every
	 * failure path removes it, so nothing is left beside wp-config.php.
	 *
	 * @param string $path     Destination path.
	 * @param string $contents New contents.
	 */
	private static function atomic_write( string $path, string $contents ): bool {
		$perms     = @fileperms( $path );
		$mode      = false === $perms ? 0644 : ( $perms & 0777 );
		$temporary = self::temporary_path( $path );

		$handle = @fopen( $temporary, 'x' );

		if ( false === $handle ) {
			return false;
		}

		// Privacy before content: a chmod that cannot be applied is a failure, not
		// something to write through.
		if ( ! @chmod( $temporary, 0600 ) ) {
			@fclose( $handle );
			@unlink( $temporary );

			return false;
		}

		$written = @fwrite( $handle, $contents );
		$flushed = @fflush( $handle );
		$closed  = @fclose( $handle );

		if ( false === $written || strlen( $contents ) !== $written || ! $flushed || ! $closed ) {
			@unlink( $temporary );

			return false;
		}

		@chmod( $temporary, $mode );

		if ( @rename( $temporary, $path ) ) {
			return true;
		}

		// Windows refuses rename() onto an existing file.
		$copied = @copy( $temporary, $path );
		@unlink( $temporary );

		return $copied;
	}

	/**
	 * Describe the first define() call starting at the given token.
	 *
	 * @param array<int, array<int, mixed>|string> $tokens Token stream.
	 * @param int                                  $index  Index of the `define` token.
	 * @return array{status: string, end: int, is_true: bool} `none` when the call
	 *         is unrelated to WP_CACHE, `match` for a WP_CACHE definition,
	 *         `unsupported` for a WP_CACHE definition this class cannot rewrite.
	 */
	private static function match_define( array $tokens, int $index ): array {
		$none        = array(
			'status'  => 'none',
			'end'     => $index,
			'is_true' => false,
		);
		$unsupported = array(
			'status'  => 'unsupported',
			'end'     => $index,
			'is_true' => false,
		);

		$open = self::next_significant( $tokens, $index + 1 );

		if ( null === $open || '(' !== self::text( $tokens[ $open ] ) ) {
			return $none;
		}

		$name_index = self::next_significant( $tokens, $open + 1 );

		if ( null === $name_index ) {
			return $none;
		}

		$name_token = $tokens[ $name_index ];

		if ( ! is_array( $name_token ) || T_CONSTANT_ENCAPSED_STRING !== $name_token[0] ) {
			// A computed name only matters when it spells WP_CACHE.
			return self::mentions_wp_cache( self::call_expression( $tokens, $open ) ) ? $unsupported : $none;
		}

		$comma = self::next_significant( $tokens, $name_index + 1 );

		if ( null === $comma ) {
			return $none;
		}

		if ( ',' !== self::text( $tokens[ $comma ] ) ) {
			// `'WP_' . 'CACHE'` is still WP_CACHE, and still not ours to rewrite.
			return self::mentions_wp_cache( self::call_expression( $tokens, $open ) ) ? $unsupported : $none;
		}

		if ( 'WP_CACHE' !== strtoupper( self::unquote( $name_token[1] ) ) ) {
			return $none;
		}

		$value_index = self::next_significant( $tokens, $comma + 1 );

		if ( null === $value_index ) {
			return $unsupported;
		}

		$close = self::next_significant( $tokens, $value_index + 1 );

		if ( null === $close || ')' !== self::text( $tokens[ $close ] ) ) {
			return $unsupported;
		}

		$semicolon = self::next_significant( $tokens, $close + 1 );

		if ( null === $semicolon || ';' !== self::text( $tokens[ $semicolon ] ) ) {
			return $unsupported;
		}

		return array(
			'status'  => 'match',
			'end'     => $semicolon,
			'is_true' => self::is_true( self::text( $tokens[ $value_index ] ) ),
		);
	}

	/**
	 * Trailing `//` or `#` comment on the same line as a define, verbatim.
	 *
	 * @param array<int, array<int, mixed>|string> $tokens Token stream.
	 * @param int                                  $from   Index of the semicolon.
	 */
	private static function trailing_comment( array $tokens, int $from ): string {
		$index = $from;
		$count = count( $tokens );

		while ( $index + 1 < $count ) {
			$next = $tokens[ $index + 1 ];

			if ( is_array( $next ) && T_WHITESPACE === $next[0] ) {
				if ( str_contains( $next[1], "\n" ) ) {
					return '';
				}

				++$index;
				continue;
			}

			if ( is_array( $next ) && T_COMMENT === $next[0] ) {
				$comment = ltrim( $next[1] );

				if ( str_starts_with( $comment, '//' ) || str_starts_with( $comment, '#' ) ) {
					return rtrim( $comment );
				}
			}

			return '';
		}

		return '';
	}

	/**
	 * Consume a trailing `//` comment on the same line, so another plugin's note
	 * about the line disappears with the line.
	 *
	 * @param array<int, array<int, mixed>|string> $tokens Token stream.
	 * @param int                                  $from   Index of the semicolon.
	 */
	private static function swallow_line_comment( array $tokens, int $from ): int {
		$index = $from;
		$count = count( $tokens );

		while ( $index + 1 < $count ) {
			$next = $tokens[ $index + 1 ];

			if ( is_array( $next ) && T_WHITESPACE === $next[0] ) {
				if ( str_contains( $next[1], "\n" ) ) {
					break;
				}

				++$index;
				continue;
			}

			if ( is_array( $next ) && T_COMMENT === $next[0] && str_starts_with( ltrim( $next[1] ), '//' ) ) {
				++$index;
				continue;
			}

			break;
		}

		return $index;
	}

	/**
	 * Insert the line where WordPress can still act on it.
	 *
	 * Order: before the bootstrap require, before the "stop editing" marker,
	 * right after the opening tag. Never appended at the end of the file.
	 *
	 * @param string $contents File contents.
	 * @param string $line     Line to insert.
	 * @param string $eol      Line ending to use.
	 */
	private static function inject( string $contents, string $line, string $eol ): string {
		if (
			preg_match(
				'/^[ \t]*(?:require|require_once|include|include_once)\b[^;\r\n]*wp-settings\.php[^;\r\n]*;[^\r\n]*/m',
				$contents,
				$matches,
				PREG_OFFSET_CAPTURE
			)
		) {
			$offset = (int) $matches[0][1];

			return substr( $contents, 0, $offset ) . $line . $eol . substr( $contents, $offset );
		}

		$marker = "/* That's all, stop editing!";
		$offset = strpos( $contents, $marker );

		if ( false !== $offset ) {
			return substr( $contents, 0, $offset ) . $line . $eol . substr( $contents, $offset );
		}

		$tag = strpos( $contents, '<?php' );

		if ( false === $tag ) {
			return $line . $eol . $contents;
		}

		$after = $tag + 5;
		$rest  = substr( $contents, $after );

		if ( str_starts_with( $rest, "\r\n" ) ) {
			return substr( $contents, 0, $after ) . "\r\n" . $line . "\r\n" . substr( $rest, 2 );
		}

		if ( str_starts_with( $rest, "\n" ) ) {
			return substr( $contents, 0, $after ) . "\n" . $line . "\n" . substr( $rest, 1 );
		}

		return substr( $contents, 0, $after ) . $eol . $line . $eol . $rest;
	}

	/**
	 * Literal text of a call's arguments, up to the closing parenthesis.
	 *
	 * @param array<int, array<int, mixed>|string> $tokens Token stream.
	 * @param int                                  $open   Index of the opening parenthesis.
	 */
	private static function call_expression( array $tokens, int $open ): string {
		$inner = '';
		$last  = self::last_argument_index( $tokens, $open );

		for ( $i = $open + 1; $i < $last; $i++ ) {
			$inner .= self::text( $tokens[ $i ] );
		}

		return $inner;
	}

	/**
	 * Index of the closing parenthesis of a call, or the last token.
	 *
	 * @param array<int, array<int, mixed>|string> $tokens Token stream.
	 * @param int                                  $open   Index of the opening parenthesis.
	 */
	private static function last_argument_index( array $tokens, int $open ): int {
		$count = count( $tokens );

		for ( $i = $open + 1; $i < $count; $i++ ) {
			if ( ')' === self::text( $tokens[ $i ] ) ) {
				return $i;
			}
		}

		return $count;
	}

	/**
	 * Whether an expression spells the WP_CACHE constant name.
	 *
	 * @param string $expression Expression text.
	 */
	private static function mentions_wp_cache( string $expression ): bool {
		return str_contains( $expression, 'WP_' ) && str_contains( $expression, 'CACHE' );
	}

	/**
	 * Index of the next token that is neither whitespace nor a comment.
	 *
	 * @param array<int, array<int, mixed>|string> $tokens Token stream.
	 * @param int                                  $from   Index to start at.
	 */
	private static function next_significant( array $tokens, int $from ): ?int {
		$count = count( $tokens );

		for ( $i = $from; $i < $count; $i++ ) {
			$token = $tokens[ $i ];

			if ( is_array( $token ) && ( T_WHITESPACE === $token[0] || T_COMMENT === $token[0] || T_DOC_COMMENT === $token[0] ) ) {
				continue;
			}

			return $i;
		}

		return null;
	}

	/**
	 * Text of a token, array or not.
	 *
	 * @param array<int, mixed>|string $token Token.
	 */
	private static function text( $token ): string {
		return is_array( $token ) ? (string) $token[1] : $token;
	}

	/**
	 * Value of a quoted PHP string literal.
	 *
	 * @param string $literal Token text, quotes included.
	 */
	private static function unquote( string $literal ): string {
		return trim( $literal, "'\"" );
	}

	/**
	 * Whether a define() value token means "on".
	 *
	 * @param string $text Value token text.
	 */
	private static function is_true( string $text ): bool {
		$value = strtolower( trim( $text, "'\" \t\n\r" ) );

		return 'true' === $value || '1' === $value;
	}

	/**
	 * Line ending already used by the file.
	 *
	 * @param string $contents File contents.
	 */
	private static function eol( string $contents ): string {
		return str_contains( $contents, "\r\n" ) ? "\r\n" : "\n";
	}
}
