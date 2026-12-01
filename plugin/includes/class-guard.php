<?php
/**
 * Directory guards (T1.3).
 *
 * The page cache is written by PHP and must never be downloaded directly, yet
 * the files have to stay readable to the engine itself. Every directory this
 * plugin creates therefore carries two files:
 *
 * - `index.php`, so a directory request executes and prints nothing instead of
 *   listing the contents;
 * - `.htaccess`, with modern (`Require all denied`) and legacy
 *   (`Order allow,deny` + `Deny from all`) Apache syntax, so every file below
 *   it is refused whatever Apache version or module set the host runs.
 *
 * Both files are written only when their contents differ from what is expected:
 * rewriting an identical guard on every request would touch the file on every
 * request for no reason.
 *
 * The drop-in cannot load this class (it runs before WordPress), so it carries a
 * mirror of this helper in `drop-in/advanced-cache.php`. The two copies must stay
 * behaviourally identical; `tests/integration/DropInStoreTest.php` compares their
 * output byte for byte.
 *
 * nginx ignores `.htaccess` entirely, so this protection is Apache-only. The
 * diagnostics add the `nginx_snippet()` row for hosts that run nginx, and check
 * by loopback whether the sensitive files are actually reachable.
 *
 * This class never creates a directory: a guard is written into a directory that
 * already exists, never as an excuse to create one.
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

final class Guard {

	/** Guard file that turns a directory request into an empty PHP response. */
	public const INDEX_FILE = 'index.php';

	/** Guard file that denies every request below the directory on Apache. */
	public const HTACCESS_FILE = '.htaccess';

	/** Contents of INDEX_FILE: PHP with no closing tag, printing nothing. */
	public const INDEX_CONTENTS = "<?php\n// Silence.\n";

	/** Contents of HTACCESS_FILE: deny for both Apache authorization modules. */
	public const HTACCESS_CONTENTS = "# We Cache (T1.3): the page cache is written by PHP and must never be\n"
		. "# downloaded directly. nginx ignores this file: use the snippet that the\n"
		. "# plugin diagnostics shows for nginx.\n"
		. "\n"
		. "<IfModule mod_authz_core.c>\n"
		. "\tRequire all denied\n"
		. "</IfModule>\n"
		. "\n"
		. "<IfModule !mod_authz_core.c>\n"
		. "\tOrder allow,deny\n"
		. "\tDeny from all\n"
		. "</IfModule>\n";

	/**
	 * Contents of the guard at the cache root (G5.2).
	 *
	 * The root cannot deny the whole tree any more: `static/` is meant to be
	 * served by the web server when the operator turns that option on, and an allow
	 * rule in a child directory never wins against a `Require all denied` in the
	 * parent. So the root denies by *target* instead — every state file this plugin
	 * writes is `.php` (pages, sidecars, `config.php`, the private log, the counters),
	 * plus a short list of plain-text leftovers — and each subdirectory keeps its own
	 * blanket denial. `static/` carries the guards its writer puts there.
	 *
	 * `gz` is deliberately **not** in the list (F1): no state file this plugin writes
	 * is a gzip archive, while the static copies of G5.2 are `index-….html.gz` when
	 * precompression is on. Denying the extension at the root propagated into
	 * `static/` (a child's `Require all granted` cannot win against a parent's
	 * `<FilesMatch>` denial) and the Apache rule that rewrites a request with
	 * `Accept-Encoding: gzip` to the compressed copy answered **403** to every
	 * browser.
	 */
	public const ROOT_HTACCESS_CONTENTS = "# We Cache (T1.3/G5.2): this tree is written by PHP and must never be downloaded\n"
		. "# directly. The only exception is `static/`, which holds the HTML copies the\n"
		. "# server may deliver when that option is on; it carries its own guard file.\n"
		. "# nginx ignores this file: use the snippet the plugin diagnostics shows.\n"
		. "\n"
		. "Options -Indexes\n"
		. "\n"
		. "<IfModule mod_authz_core.c>\n"
		. "\t<FilesMatch \"\\.(php|phtml|phar|txt|json|log|lock|tmp|bak)$\">\n"
		. "\t\tRequire all denied\n"
		. "\t</FilesMatch>\n"
		. "</IfModule>\n"
		. "\n"
		. "<IfModule !mod_authz_core.c>\n"
		. "\t<FilesMatch \"\\.(php|phtml|phar|txt|json|log|lock|tmp|bak)$\">\n"
		. "\t\tOrder allow,deny\n"
		. "\t\tDeny from all\n"
		. "\t</FilesMatch>\n"
		. "</IfModule>\n";

	/**
	 * Write both guards into an existing directory.
	 *
	 * @param string $dir Absolute directory path.
	 * @return bool True when both guards are in place afterwards.
	 */
	public static function ensure( string $dir ): bool {
		if ( ! is_dir( $dir ) ) {
			return false;
		}

		$index    = self::write( $dir . '/' . self::INDEX_FILE, self::INDEX_CONTENTS );
		$htaccess = self::write( $dir . '/' . self::HTACCESS_FILE, self::expected_htaccess( $dir ) );

		return $index && $htaccess;
	}

	/**
	 * Guard the cache root, the private directory and every host directory of
	 * `pages/` (R2).
	 *
	 * Called wherever the plugin creates or touches the tree, so a directory written
	 * by an older version — or a host directory that the engine stored pages into
	 * without guarding it — is repaired on the next write. The set is the same one
	 * `missing()` inspects, so a repaired tree reports nothing missing.
	 */
	public static function ensure_root(): bool {
		$root = Engine::root();
		$ok   = self::ensure( $root );

		foreach ( self::directories( $root ) as $dir ) {
			$ok = self::ensure( $dir ) && $ok;
		}

		return $ok;
	}

	/**
	 * Directories below the cache root that lack a guard.
	 *
	 * Bounded on purpose: the root, the private directory and the first level of
	 * `pages/`, which is where the engine writes. Nothing here recurses further.
	 *
	 * @param string $root Cache root.
	 * @return list<string>
	 */
	public static function missing( string $root ): array {
		$missing = array();
		$dirs    = array_merge( array( $root ), self::directories( $root ) );

		foreach ( $dirs as $dir ) {
			if ( ! self::is_guarded( $dir ) ) {
				$missing[] = $dir;
			}
		}

		return $missing;
	}

	/**
	 * The cache directories below the root that carry a guard.
	 *
	 * @param string $root Cache root.
	 * @return list<string>
	 */
	private static function directories( string $root ): array {
		$dirs = array();

		if ( is_dir( $root . '/private' ) ) {
			$dirs[] = $root . '/private';
		}

		$pages = glob( $root . '/pages/*' );

		foreach ( is_array( $pages ) ? $pages : array() as $dir ) {
			if ( is_dir( $dir ) ) {
				$dirs[] = $dir;
			}
		}

		return $dirs;
	}

	/**
	 * Whether a directory already carries both guards with the expected contents.
	 */
	public static function is_guarded( string $dir ): bool {
		return self::matches( $dir . '/' . self::INDEX_FILE, self::INDEX_CONTENTS )
			&& self::matches( $dir . '/' . self::HTACCESS_FILE, self::expected_htaccess( $dir ) );
	}

	/**
	 * The `.htaccess` a given directory must hold.
	 *
	 * The cache root gets the targeted guard (`ROOT_HTACCESS_CONTENTS`) so `static/`
	 * can be served; every subdirectory keeps the blanket denial.
	 *
	 * @param string $dir Absolute directory path.
	 */
	public static function expected_htaccess( string $dir ): string {
		$root = class_exists( Engine::class ) ? Engine::root() : '';

		return '' !== $root && rtrim( str_replace( '\\', '/', $dir ), '/' ) === rtrim( str_replace( '\\', '/', $root ), '/' )
			? self::ROOT_HTACCESS_CONTENTS
			: self::HTACCESS_CONTENTS;
	}

	/**
	 * Server-block snippet for hosts that do not read `.htaccess`.
	 *
	 * Single line on purpose: it is printed as one value in the diagnostics table.
	 */
	public static function nginx_snippet(): string {
		return 'location ^~ /wp-content/cache/we-cache/ { deny all; return 403; }';
	}

	/**
	 * Write a guard only when the stored contents differ.
	 */
	private static function write( string $path, string $contents ): bool {
		if ( self::matches( $path, $contents ) ) {
			return true;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return false !== @file_put_contents( $path, $contents, LOCK_EX );
	}

	/**
	 * Whether a file already holds exactly these bytes.
	 *
	 * @param string $path     Absolute path.
	 * @param string $contents Expected contents.
	 */
	private static function matches( string $path, string $contents ): bool {
		if ( ! is_file( $path ) ) {
			return false;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$current = @file_get_contents( $path );

		return is_string( $current ) && $current === $contents;
	}
}
