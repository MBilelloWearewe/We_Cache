<?php
/**
 * The static HTML copies the web server can serve without PHP (G5.2).
 *
 * Layout, always inside the cache root:
 *
 *     static/<host>/<path...>/index[-https][-mobile].html
 *     static/<host>/<path...>/index[-https][-mobile].html.gz
 *
 * Three rules make this safe to expose to the web:
 *
 * 1. **The host is looked up, never used.** The caller passes the request host;
 *    it is normalized and matched against the allow-list, and the *directory*
 *    comes from the allow-list value. A host that is not there writes nothing.
 * 2. **The path has to be a plain public path.** Anything that is not a canonical
 *    ASCII path — traversal, encoded separators, a query string, a non-ASCII
 *    slug — is refused rather than rewritten. A page that cannot be stored under
 *    its exact URL is simply served by PHP, as it is today.
 * 3. **Only what the engine already decided to store is written.** This class
 *    never fetches anything and never decides cacheability: it receives the same
 *    bytes the drop-in stored, after the store guards (G1.3, G1.6) ran.
 *
 * The tree is public by design: no `index.php`/`.htaccess` guard is written
 * inside it, and the wiring contract (README) says how the guard of the parent
 * directory has to exclude it.
 *
 * @package WeCache\Server
 */

declare(strict_types=1);

namespace WeCache\Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class StaticStore {

	/** Directory under the cache root that holds the servable copies. */
	public const DIRECTORY = 'static';

	/** File name prefix of every copy. */
	public const INDEX = 'index';

	public const MAX_PATH_LENGTH = 1024;

	public const MAX_SEGMENT_LENGTH = 128;

	/** Guard file that gives every served copy a safe Cache-Control. */
	public const HTACCESS_FILE = '.htaccess';

	/** Guard file that turns a directory request into an empty response. */
	public const INDEX_FILE = 'index.php';

	/**
	 * The served copies must not be cached by browsers on their own: the engine
	 * decides freshness, and a heuristically cached page survives a purge. The
	 * Vary keeps the .html/.html.gz pair from being mixed up.
	 *
	 * The authorization grant is not optional and is not about caching: the copies
	 * live under `wp-content/cache/we-cache/`, whose own guard denies the whole
	 * tree (`Require all denied`, inherited by every child directory). Only a child
	 * directory can re-open what the parent closed, and without it Apache answered
	 * `403` to the rewritten request — which is what turned every cached page of
	 * the site we measured into a 403 the moment a copy existed (found live during
	 * integration).
	 */
	public const HTACCESS_CONTENTS = "# We Cache Static: copias de HTML servidas sin PHP.\n"
		. "# Las escribe el plugin; se pueden borrar al desactivarlo.\n"
		. "#\n"
		. "# Este arbol vive dentro de wp-content/cache/we-cache/. El guard de la raiz niega\n"
		. "# por extension (php, txt, json...), no todo, justamente para que esta carpeta se\n"
		. "# pueda servir; este archivo lo deja explicito y agrega los headers de la copia.\n"
		. "# Si algun dia la raiz vuelve a negar todo, el `Require all granted` de aca no\n"
		. "# alcanza (una regla de hijo no gana a un deny del padre) y el sitio da 403.\n"
		. "\n"
		. "<IfModule mod_authz_core.c>\n"
		. "\tRequire all granted\n"
		. "</IfModule>\n"
		. "\n"
		. "<IfModule !mod_authz_core.c>\n"
		. "\tOrder allow,deny\n"
		. "\tAllow from all\n"
		. "</IfModule>\n"
		. "\n"
		. "<IfModule mod_headers.c>\n"
		. "\tHeader set Cache-Control \"max-age=0, must-revalidate\"\n"
		. "\tHeader merge Vary \"Accept-Encoding\"\n"
		. "</IfModule>\n";

	/** Contents of INDEX_FILE: PHP with no closing tag, printing nothing. */
	public const INDEX_CONTENTS = "<?php\n// Silence.\n";

	private string $root;

	/** @var array<string, string> */
	private array $sites;

	private bool $precompress;

	/**
	 * @param string                $root        Absolute cache root (`wp-content/cache/we-cache`).
	 * @param array<string, string> $sites       Map of allowed Host values to storage directories.
	 * @param bool                  $precompress Whether a `.gz` copy is written next to every page.
	 */
	public function __construct( string $root, array $sites, bool $precompress = true ) {
		$this->root        = rtrim( str_replace( '\\', '/', $root ), '/' );
		$this->precompress = $precompress;
		$this->sites       = self::validated_sites( $sites );
	}

	/**
	 * Absolute root of the cache tree this store writes into.
	 */
	public function root(): string {
		return $this->root;
	}

	/**
	 * Relative path of a copy, or null when this page cannot be served statically.
	 *
	 * @param string $host   Request host.
	 * @param string $path   Canonical request path.
	 * @param bool   $https  Whether the canonical URL is HTTPS.
	 * @param bool   $mobile Whether the mobile variant is being addressed.
	 */
	public function relative_path( string $host, string $path, bool $https, bool $mobile = false ): ?string {
		$directory = $this->directory( $host );
		$segments  = self::segments( $path );

		if ( null === $directory || null === $segments ) {
			return null;
		}

		$name = self::INDEX . ( $https ? '-https' : '' ) . ( $mobile ? '-mobile' : '' ) . '.html';

		$parts = array_merge( array( self::DIRECTORY, $directory ), $segments );

		return implode( '/', $parts ) . '/' . $name;
	}

	/**
	 * Writes the copy (and its `.gz`) for one page.
	 *
	 * @param string $host   Request host.
	 * @param string $path   Canonical request path.
	 * @param bool   $https  Whether the canonical URL is HTTPS.
	 * @param bool   $mobile Whether the mobile variant is being written.
	 * @param string $html   Exact bytes the engine stored.
	 */
	public function write( string $host, string $path, bool $https, bool $mobile, string $html ): Outcome {
		$directory = $this->directory( $host );

		if ( null === $directory ) {
			return Outcome::failed( Outcome::INVALID_HOST );
		}

		$relative = $this->relative_path( $host, $path, $https, $mobile );

		if ( null === $relative ) {
			return Outcome::failed( Outcome::INVALID_PATH );
		}

		if ( '' === trim( $html ) ) {
			return Outcome::failed( Outcome::EMPTY_CONTENT );
		}

		if ( ! $this->prepare() ) {
			return Outcome::failed( Outcome::WRITE_FAILED, $this->root . '/' . self::DIRECTORY );
		}

		$target = $this->root . '/' . $relative;

		if ( self::is_current( $target, $html, $this->precompress ) ) {
			return Outcome::unchanged( $target );
		}

		$dir = dirname( $target );

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Deliberate: the static tree is created with plain mkdir/rename outside WP_Filesystem and before WordPress exists (drop-in context); the second is_dir() is the real check.
		if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) {
			return Outcome::failed( Outcome::WRITE_FAILED, $target );
		}

		if ( ! self::put( $target, $html ) ) {
			return Outcome::failed( Outcome::WRITE_FAILED, $target );
		}

		if ( $this->precompress ) {
			$gz = gzencode( $html, 9 );

			if ( ! is_string( $gz ) || ! self::put( $target . '.gz', $gz ) ) {
				return Outcome::failed( Outcome::WRITE_FAILED, $target );
			}
		}

		return Outcome::written( $target );
	}

	/**
	 * Removes the copy and its `.gz` (targeted purge, deactivation).
	 *
	 * @param string $host   Request host.
	 * @param string $path   Canonical request path.
	 * @param bool   $https  Whether the canonical URL is HTTPS.
	 * @param bool   $mobile Whether the mobile variant is addressed.
	 */
	public function remove( string $host, string $path, bool $https, bool $mobile = false ): Outcome {
		$directory = $this->directory( $host );

		if ( null === $directory ) {
			return Outcome::failed( Outcome::INVALID_HOST );
		}

		$relative = $this->relative_path( $host, $path, $https, $mobile );

		if ( null === $relative ) {
			return Outcome::failed( Outcome::INVALID_PATH );
		}

		$target = $this->root . '/' . $relative;

		if ( ! is_file( $target ) && ! is_file( $target . '.gz' ) ) {
			return Outcome::failed( Outcome::MISSING, $target );
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
		@unlink( $target );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
		@unlink( $target . '.gz' );

		return Outcome::written( $target );
	}

	/**
	 * Creates the static tree and refreshes its guard files when they differ.
	 *
	 * Idempotent and content-compared: an unchanged tree is never touched.
	 */
	public function prepare(): bool {
		$dir = $this->root . '/' . self::DIRECTORY;

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Deliberate: see write().
		if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) {
			return false;
		}

		$ok = self::write_if_changed( $dir . '/' . self::HTACCESS_FILE, self::HTACCESS_CONTENTS );

		return self::write_if_changed( $dir . '/' . self::INDEX_FILE, self::INDEX_CONTENTS ) && $ok;
	}

	/**
	 * Empties the whole static tree (purge all, deactivation, uninstall).
	 *
	 * Only `static/` below the cache root is touched, symlinks are unlinked and
	 * never followed, the tree's own guard files stay, and the directory itself
	 * stays so the site keeps working.
	 *
	 * `$keep_guards = false` is the "the feature is being turned off" case (F7): the
	 * allow guard (`Require all granted`) and the directory go with the copies,
	 * because leaving them behind keeps handing out files the operator believes are
	 * no longer served -- and an empty `static/` with an allow guard is a standing
	 * invitation.
	 *
	 * @param bool $keep_guards Whether the tree and its guards stay in place.
	 * @return int Number of files removed.
	 */
	public function purge( bool $keep_guards = true ): int {
		$base = $this->root . '/' . self::DIRECTORY;

		if ( ! is_dir( $base ) ) {
			return 0;
		}

		$removed = $this->purge_directory( $base, $keep_guards );

		if ( ! $keep_guards ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			@rmdir( $base );
		}

		return $removed;
	}

	/**
	 * The storage directory for a request host, or null when it is not allowed.
	 */
	private function directory( string $host ): ?string {
		$normalized = Host::normalize( $host );

		if ( null === $normalized || ! isset( $this->sites[ $normalized ] ) ) {
			return null;
		}

		return $this->sites[ $normalized ];
	}

	/**
	 * @param bool $keep_guards Whether the guard files of this directory must stay.
	 * @return int Files removed below the given directory.
	 */
	private function purge_directory( string $dir, bool $keep_guards = false ): int {
		$removed = 0;
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- An unreadable directory removes nothing; the caller counts files, not warnings.
		$entries = @scandir( $dir );

		if ( ! is_array( $entries ) ) {
			return 0;
		}

		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}

			if ( $keep_guards && ( self::HTACCESS_FILE === $entry || self::INDEX_FILE === $entry ) ) {
				continue;
			}

			$path = $dir . '/' . $entry;

			if ( is_link( $path ) || is_file( $path ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
				if ( @unlink( $path ) ) {
					++$removed;
				}

				continue;
			}

			if ( is_dir( $path ) ) {
				$removed += $this->purge_directory( $path );
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				@rmdir( $path );
			}
		}

		return $removed;
	}

	/**
	 * Whether the copy on disk is already exactly what would be written.
	 */
	private static function is_current( string $target, string $html, bool $precompress ): bool {
		if ( ! is_file( $target ) ) {
			return false;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( @file_get_contents( $target ) !== $html ) {
			return false;
		}

		if ( ! $precompress ) {
			return true;
		}

		$gz = gzencode( $html, 9 );

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return is_string( $gz ) && is_file( $target . '.gz' ) && @file_get_contents( $target . '.gz' ) === $gz;
	}

	/**
	 * Writes a guard file only when its contents differ.
	 */
	private static function write_if_changed( string $path, string $contents ): bool {
		if ( is_file( $path ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( @file_get_contents( $path ) === $contents ) {
				return true;
			}
		}

		return self::put( $path, $contents );
	}

	/**
	 * Atomic write inside the target directory.
	 */
	private static function put( string $target, string $contents ): bool {
		$tmp = dirname( $target ) . '/.' . basename( $target ) . '.' . bin2hex( random_bytes( 6 ) ) . '.tmp';

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === @file_put_contents( $tmp, $contents, LOCK_EX ) ) {
			return false;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
		if ( ! @rename( $tmp, $target ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			@unlink( $tmp );

			return false;
		}

		return true;
	}

	/**
	 * Splits a canonical path into directory segments.
	 *
	 * @return list<string>|null Null when the path is not a plain public path.
	 */
	private static function segments( string $path ): ?array {
		if ( '' === $path || '/' !== $path[0] || strlen( $path ) > self::MAX_PATH_LENGTH ) {
			return null;
		}

		if ( 1 !== preg_match( '#^/(?:[A-Za-z0-9._~-]+/)*[A-Za-z0-9._~-]*$#', $path ) ) {
			return null;
		}

		$segments = array();

		foreach ( explode( '/', trim( $path, '/' ) ) as $segment ) {
			if ( '' === $segment ) {
				continue;
			}

			if ( '.' === $segment || '..' === $segment || strlen( $segment ) > self::MAX_SEGMENT_LENGTH ) {
				return null;
			}

			$segments[] = $segment;
		}

		return $segments;
	}

	/**
	 * Keeps the allow-list entries that are already in canonical form.
	 *
	 * @param array<string, string> $sites Raw map.
	 * @return array<string, string>
	 */
	private static function validated_sites( array $sites ): array {
		$validated = array();

		foreach ( $sites as $alias => $directory ) {
			if ( ! is_string( $alias ) || ! is_string( $directory ) ) {
				continue;
			}

			$alias_host = Host::normalize( $alias );

			if ( null === $alias_host || ! Host::is_canonical( $directory ) ) {
				continue;
			}

			$validated[ $alias_host ] = $directory;
		}

		return $validated;
	}
}
