<?php
/**
 * Where the site lives: URLs, directories and the mapping between them.
 *
 * Every optimizer runs with WordPress loaded (D10), so it could call `home_url()`
 * and `content_url()` directly. It does not: the HTML rewriters are pure
 * functions of (markup, context, settings), which is what makes them testable
 * without booting WordPress and cheap to reason about. `from_wordpress()` is the
 * only place that touches core, and it is called once per page by the pipeline.
 *
 * The mapping is also the security boundary of G7.1: only a URL that resolves
 * inside `wp-content/` or `wp-includes/`, without traversal segments, can ever
 * be read as a file. Everything else is left alone.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache\Optimizer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Context {

	/**
	 * Public URL of the generated assets directory, relative to the site root.
	 * The drop-in stores minified files there, next to the page cache.
	 */
	public const DEFAULT_ASSETS_SUBDIR = '/cache/we-cache/assets';

	private string $home_url;

	private string $origin;

	private string $host;

	private string $normalized_host;

	private string $wp_content_dir;

	private string $wp_content_url;

	private string $wp_content_path;

	private string $wp_includes_dir;

	private string $wp_includes_url;

	private string $wp_includes_path;

	private string $assets_dir;

	private string $assets_url;

	/**
	 * @param string $home_url       Site home URL, with scheme.
	 * @param string $wp_content_dir Absolute path of wp-content.
	 * @param string $wp_content_url Public URL of wp-content.
	 * @param string $wp_includes_dir Absolute path of wp-includes.
	 * @param string $wp_includes_url Public URL of wp-includes.
	 * @param string $assets_dir     Absolute path of the generated assets directory.
	 * @param string $assets_url     Public URL of the generated assets directory.
	 *
	 * @throws \InvalidArgumentException When home_url has no host or an asset path is not a plain directory name.
	 */
	public function __construct(
		string $home_url,
		string $wp_content_dir,
		string $wp_content_url,
		string $wp_includes_dir,
		string $wp_includes_url,
		string $assets_dir,
		string $assets_url
	) {
		$this->home_url = self::normalize_url( $home_url );
		$host           = Url::host( $this->home_url );

		if ( null === $host ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer-facing exception message, never printed.
			throw new \InvalidArgumentException( 'The site home URL has no host: ' . $home_url );
		}

		$this->host            = $host;
		$this->origin          = Url::origin( $this->home_url );
		$this->normalized_host = self::normalize_host( $this->host );

		$this->wp_content_dir   = self::normalize_dir( $wp_content_dir );
		$this->wp_content_url   = self::normalize_url( $wp_content_url );
		$this->wp_content_path  = Url::path( $this->wp_content_url );
		$this->wp_includes_dir  = self::normalize_dir( $wp_includes_dir );
		$this->wp_includes_url  = self::normalize_url( $wp_includes_url );
		$this->wp_includes_path = Url::path( $this->wp_includes_url );
		$this->assets_dir       = self::normalize_dir( $assets_dir );
		$this->assets_url       = self::normalize_url( $assets_url );
	}

	/**
	 * The context of the site WordPress is currently serving.
	 *
	 * Reads nothing else from the database and never writes: the pipeline calls
	 * it once and hands the same instance to every optimizer.
	 */
	public static function from_wordpress(): self {
		$abspath = defined( 'ABSPATH' ) ? (string) ABSPATH : '';
		$root    = rtrim( str_replace( '\\', '/', $abspath ), '/' );

		$wp_content_dir = defined( 'WP_CONTENT_DIR' )
			? self::normalize_dir( (string) WP_CONTENT_DIR )
			: $root . '/wp-content';

		$wp_includes_dir = defined( 'WPINC' )
			? $root . '/' . WPINC
			: $root . '/wp-includes';

		$content_url = content_url();

		return new self(
			home_url(),
			$wp_content_dir,
			$content_url,
			$wp_includes_dir,
			includes_url(),
			$wp_content_dir . self::DEFAULT_ASSETS_SUBDIR,
			self::normalize_url( $content_url ) . self::DEFAULT_ASSETS_SUBDIR
		);
	}

	/**
	 * Home URL of the site, normalized (no trailing slash).
	 */
	public function home_url(): string {
		return $this->home_url;
	}

	/**
	 * Scheme + host + port, without a trailing slash: `https://example.test`.
	 */
	public function origin(): string {
		return $this->origin;
	}

	/**
	 * Scheme of the site, `http` or `https`.
	 */
	public function scheme(): string {
		return substr( $this->origin, 0, (int) strpos( $this->origin, '://' ) );
	}

	/**
	 * Host as WordPress knows it, lowercase, possibly with `www.`.
	 */
	public function host(): string {
		return $this->host;
	}

	/**
	 * Absolute path of wp-content.
	 */
	public function wp_content_dir(): string {
		return $this->wp_content_dir;
	}

	/**
	 * Public URL of wp-content.
	 */
	public function wp_content_url(): string {
		return $this->wp_content_url;
	}

	/**
	 * Absolute path of wp-includes.
	 */
	public function wp_includes_dir(): string {
		return $this->wp_includes_dir;
	}

	/**
	 * Public URL of wp-includes.
	 */
	public function wp_includes_url(): string {
		return $this->wp_includes_url;
	}

	/**
	 * Absolute path of the generated assets directory, optionally of a subdirectory.
	 *
	 * @param string $subdirectory Plain directory name (`css`, `js`), never a path.
	 *
	 * @throws \InvalidArgumentException When the subdirectory is not a plain name.
	 */
	public function assets_dir( string $subdirectory = '' ): string {
		return $this->assets_dir . self::subdirectory( $subdirectory );
	}

	/**
	 * Public URL of the generated assets directory, optionally of a subdirectory.
	 *
	 * @param string $subdirectory Plain directory name (`css`, `js`), never a path.
	 *
	 * @throws \InvalidArgumentException When the subdirectory is not a plain name.
	 */
	public function assets_url( string $subdirectory = '' ): string {
		return $this->assets_url . self::subdirectory( $subdirectory );
	}

	/**
	 * Turns a URL found in the HTML into an absolute one, without touching one
	 * that already is.
	 */
	public function absolute_url( string $url ): string {
		$url = trim( $url );

		if ( '' === $url ) {
			return '';
		}

		if ( str_starts_with( $url, '//' ) ) {
			return $this->scheme() . ':' . $url;
		}

		if ( str_starts_with( $url, '/' ) ) {
			return $this->origin . $url;
		}

		if ( Url::has_scheme( $url ) ) {
			return $url;
		}

		return $this->origin . '/' . $url;
	}

	/**
	 * Whether a URL belongs to this site, whatever its scheme and `www.` prefix.
	 */
	public function is_local( string $url ): bool {
		$url = trim( $url );

		if ( '' === $url ) {
			return false;
		}

		$host = self::url_host( $url );

		if ( null === $host ) {
			// No host at all: a relative path stays on this site, a `data:` or
			// `mailto:` URL never is.
			return ! Url::has_scheme( $url );
		}

		return self::normalize_host( $host ) === $this->normalized_host;
	}

	/**
	 * The inverse of {@see is_local()}: a non-empty URL on another origin.
	 */
	public function is_external( string $url ): bool {
		return '' !== trim( $url ) && ! $this->is_local( $url );
	}

	/**
	 * Absolute path behind a local CSS/JS URL.
	 *
	 * Returns null for anything the optimizer must not read: another host, a
	 * URL outside wp-content/wp-includes, or a path that tries to walk out with
	 * `..` segments.
	 */
	public function to_path( string $url ): ?string {
		$url = trim( $url );

		if ( '' === $url || str_contains( $url, "\0" ) ) {
			return null;
		}

		$absolute = $this->absolute_url( $url );

		if ( ! $this->is_local( $absolute ) ) {
			return null;
		}

		$path = rawurldecode( Url::path( $absolute ) );

		if ( str_contains( $path, "\0" ) || str_contains( $path, '\\' ) ) {
			return null;
		}

		if ( 1 === preg_match( '#(^|/)\.\.(/|$)#', $path ) ) {
			return null;
		}

		$mapped = $this->map_to_directory( $path, $this->wp_content_path, $this->wp_content_dir );

		if ( null === $mapped ) {
			$mapped = $this->map_to_directory( $path, $this->wp_includes_path, $this->wp_includes_dir );
		}

		return $mapped;
	}

	/**
	 * Maps a local URL path to its absolute directory, when it lives inside it.
	 *
	 * @param string $path     Decoded path of a local URL.
	 * @param string $url_path Path the directory is published under.
	 * @param string $directory Absolute path of that directory.
	 */
	private function map_to_directory( string $path, string $url_path, string $directory ): ?string {
		if ( '' === $url_path || '/' === $url_path ) {
			return null;
		}

		if ( $path !== $url_path && ! str_starts_with( $path, $url_path . '/' ) ) {
			return null;
		}

		$relative = substr( $path, strlen( $url_path ) );

		if ( '' === $relative ) {
			return null;
		}

		return $directory . $relative;
	}

	/**
	 * Suffix of a plain subdirectory name, validated; empty for the root.
	 *
	 * @param string $subdirectory Plain directory name.
	 *
	 * @throws \InvalidArgumentException When it is not a plain name.
	 */
	private static function subdirectory( string $subdirectory ): string {
		if ( '' === $subdirectory ) {
			return '';
		}

		if ( 1 !== preg_match( '/^[a-z0-9_-]+$/', $subdirectory ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer-facing exception message, never printed.
			throw new \InvalidArgumentException( 'The assets subdirectory must be a plain directory name: ' . $subdirectory );
		}

		return '/' . $subdirectory;
	}

	/**
	 * Host of a URL, or null when it has none.
	 *
	 * @param string $url Absolute or protocol-relative URL.
	 */
	private static function url_host( string $url ): ?string {
		$probe = $url;

		if ( str_starts_with( $probe, '//' ) ) {
			$probe = 'https:' . $probe;
		}

		if ( ! Url::has_scheme( $probe ) ) {
			return null;
		}

		return Url::host( $probe );
	}

	/**
	 * Host without case or `www.`, for same-site comparisons.
	 *
	 * @param string $host Host as written.
	 */
	private static function normalize_host( string $host ): string {
		$host = strtolower( $host );

		if ( str_starts_with( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}

		return $host;
	}

	/**
	 * URL without surrounding whitespace, backslashes or a trailing slash.
	 *
	 * @param string $url URL as configured.
	 */
	private static function normalize_url( string $url ): string {
		$url = trim( $url );
		$url = str_replace( '\\', '/', $url );

		return rtrim( $url, '/' );
	}

	/**
	 * Directory path without surrounding whitespace, backslashes or a trailing slash.
	 *
	 * @param string $dir Path as configured.
	 */
	private static function normalize_dir( string $dir ): string {
		$dir = str_replace( '\\', '/', trim( $dir ) );

		return rtrim( $dir, '/' );
	}
}
