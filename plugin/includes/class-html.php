<?php
/**
 * The single bridge between the engine and the HTML optimizers (G7 + G8).
 *
 * The engine runs before WordPress (and stays alive until `shutdown`, when the
 * page is written). It can never instantiate a plugin class on its own: the
 * plugin may be deactivated while the drop-in is still installed, and a fatal
 * inside the store path would turn a cache miss into a broken page. So the
 * contract is one global callable, registered by the plugin once WordPress is
 * loaded, and the engine calls it *instead of* its own optimizer — never in
 * chain, because two optimizers over the same HTML duplicate `<noscript>` and
 * `defer` (see `plugin/src/Integration/README.md` §3).
 *
 * Everything this class does on the request that stores a page:
 *
 * - reads the one settings storage (`config.php`: `optimizer` + `media` groups);
 * - builds the site context (paths, URLs, the public assets directory, the
 *   plugin asset URLs the loaders live at);
 * - passes the cache variant being written as the device, never the UA;
 * - lets `HtmlPipeline` swallow any `Throwable`, so an unoptimizable page is
 *   still stored as it is.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Html {

	/**
	 * Global the drop-in looks for. Documented in `plugin/src/Integration/README.md`.
	 */
	public const PIPELINE_GLOBAL = 'we_cache_html_pipeline';

	/**
	 * Public directory of the minified CSS/JS, next to — not inside — the cache
	 * root (decision L10): the cache root denies everything in `.htaccess` and an
	 * allow rule in a child does not win against the parent.
	 */
	public const ASSETS_DIR = 'cache/we-cache-assets';

	/**
	 * Transient prefix of the image-dimension cache (G8.3).
	 */
	public const DIMENSIONS_TRANSIENT = 'we_cache_dims_';

	/**
	 * Transient prefix of the generated-image-sizes cache (G8.1).
	 *
	 * Bumped when the resolution rules change: the first redeploy cached the empty
	 * answer of every hero for a week, and a cached `[]` cannot be told apart from
	 * “this URL is not an attachment”.
	 */
	public const SOURCES_TRANSIENT = 'we_cache_srcs_2_';

	/**
	 * Register the global callable the engine uses when it stores a page.
	 *
	 * Called once, on `plugins_loaded`: from there until `shutdown` the engine can
	 * always find it, and a request that never reaches `plugins_loaded` (a 500
	 * before WordPress, WP-CLI's early bail) stores nothing to optimize.
	 */
	public static function register(): void {
		$GLOBALS[ self::PIPELINE_GLOBAL ] = static function ( string $html, string $device ): string {
			return self::apply( $html, $device );
		};
	}

	/**
	 * Whether a callable is registered. Read by the diagnostics row.
	 */
	public static function is_registered(): bool {
		return isset( $GLOBALS[ self::PIPELINE_GLOBAL ] ) && is_callable( $GLOBALS[ self::PIPELINE_GLOBAL ] );
	}

	/**
	 * Optimize the HTML that is about to be stored.
	 *
	 * Never throws: the pipeline already catches every `Throwable`, and this adds
	 * the last line of defence so a broken install can never fail a page.
	 *
	 * @param string $html   Document as WordPress produced it.
	 * @param string $device Cache variant being written: `desktop` or `mobile`.
	 */
	public static function apply( string $html, string $device ): string {
		if ( '' === $html ) {
			return $html;
		}

		if ( ! class_exists( '\WeCache\Integration\HtmlPipeline' ) ) {
			return $html;
		}

		try {
			return (string) \WeCache\Integration\HtmlPipeline::apply( $html, self::settings(), $device, self::site() );
		} catch ( \Throwable $exception ) {
			// The page is worth more than the optimization.
			return $html;
		}
	}

	/**
	 * The one settings storage, flattened the way the pipeline expects it.
	 *
	 * `optimizer` and `media` never share a key (see the schema), so a plain merge
	 * is the flat array of `Integration\README.md` §2. Each module sanitizes its
	 * own keys: a value written by an older version cannot break the page.
	 *
	 * @return array<string, mixed>
	 */
	public static function settings(): array {
		$optimizer = RuntimeConfig::get( 'optimizer', array() );
		$media     = RuntimeConfig::get( 'media', array() );

		$settings = array_merge(
			is_array( $media ) ? $media : array(),
			is_array( $optimizer ) ? $optimizer : array()
		);

		return $settings;
	}

	/**
	 * Whether any optimizer is on. A page stored with everything off is stored
	 * untouched, without building a context for nothing.
	 */
	public static function is_active(): bool {
		$optimizer = \WeCache\Optimizer\Settings\OptimizerSettings::from_array( self::settings() );
		$media     = \WeCache\Media\Settings::from_array( self::settings() );

		return $optimizer->minify()->enabled()
			|| $optimizer->css_async()->enabled()
			|| $optimizer->js_defer()->enabled()
			|| $optimizer->js_delay()->enabled()
			|| $media->lcp_enabled()
			|| $media->lazyload_enabled()
			|| $media->dimensions_enabled()
			|| $media->fonts_enabled()
			|| $media->resource_hints_enabled();
	}

	/**
	 * Where the site and the plugin live, for the pipeline.
	 *
	 * @return array<string, mixed>
	 */
	public static function site(): array {
		$content_dir = defined( 'WP_CONTENT_DIR' ) ? rtrim( (string) WP_CONTENT_DIR, '/\\' ) : ABSPATH . 'wp-content';
		$assets_dir  = $content_dir . '/' . self::ASSETS_DIR;
		$assets_url  = content_url( self::ASSETS_DIR );

		$context = null;

		if ( class_exists( '\WeCache\Optimizer\Context' ) ) {
			$context = new \WeCache\Optimizer\Context(
				home_url( '/' ),
				$content_dir,
				content_url(),
				rtrim( (string) ABSPATH, '/\\' ) . '/' . ( defined( 'WPINC' ) ? WPINC : 'wp-includes' ),
				includes_url(),
				$assets_dir,
				$assets_url
			);
		}

		return array(
			'context'           => $context,
			'assets_url'        => $assets_url,
			'plugin_assets_url' => plugins_url( 'assets/', WE_CACHE_FILE ),
			'home_host'         => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
			'resolver'          => array( self::class, 'dimensions' ),
			'sources'           => array( self::class, 'image_sources' ),
		);
	}

	/**
	 * The files WordPress generated for an image the site serves (G8.1).
	 *
	 * Read from the attachment metadata, which is what WordPress already knows and
	 * what survives an offloaded media library: the full file plus every registered
	 * size, each with the width and height WordPress recorded at upload. Nothing is
	 * invented here -- a URL that is not an attachment returns an empty list, and the
	 * LCP module then leaves the markup as the theme wrote it.
	 *
	 * The result is cached per URL: the store path is the expensive one, and a purge
	 * does not make the metadata of an attachment change.
	 *
	 * @param string $url Image URL.
	 *
	 * @return array<int, array{url: string, width: int, height: int}>
	 */
	public static function image_sources( string $url ): array {
		$url = trim( $url );

		if ( '' === $url ) {
			return array();
		}

		$key    = self::SOURCES_TRANSIENT . md5( $url );
		$cached = function_exists( 'get_transient' ) ? get_transient( $key ) : false;

		if ( is_array( $cached ) ) {
			return self::sanitize_sources( $cached );
		}

		$sources = self::sanitize_sources( self::sources_from_attachment( $url ) );

		// Only a real answer is cached. A page never waits for a second lookup that
		// would fail the same way, and the empty answer cannot outlive the reason it
		// was empty (a URL WordPress resolves later, a metadata regenerated by a
		// plugin).
		if ( array() !== $sources && function_exists( 'set_transient' ) ) {
			set_transient( $key, $sources, WEEK_IN_SECONDS );
		}

		return $sources;
	}

	/**
	 * Attachment id of an image URL, sized file included.
	 *
	 * `attachment_url_to_postid()` looks the URL up against `_wp_attached_file`,
	 * which holds the original file only: for `hero-980x1508.webp` (what a theme
	 * puts in `src`) it answers `0`. Since the lookup is the whole entry point of
	 * this resolver, a sized URL has to be walked back to the file WordPress
	 * attached before the metadata can be read:
	 *
	 * - `hero-980x1508.webp` → `hero.webp` (a generated size);
	 * - `hero-2048x1365.jpg` → `hero-scaled.jpg` (a big upload, where WordPress
	 *   attaches the `-scaled` file and names the sizes after the original).
	 *
	 * Nothing is invented: every candidate is asked to WordPress, and a URL that no
	 * candidate resolves stays unresolved.
	 *
	 * @param string $url Image URL.
	 */
	private static function attachment_id( string $url ): int {
		$url = trim( $url );

		if ( '' === $url ) {
			return 0;
		}

		$id = (int) attachment_url_to_postid( $url );

		if ( $id > 0 ) {
			return $id;
		}

		foreach ( self::url_candidates( $url ) as $candidate ) {
			$id = (int) attachment_url_to_postid( $candidate );

			if ( $id > 0 ) {
				return $id;
			}
		}

		return 0;
	}

	/**
	 * The files a sized URL may have come from, in the order WordPress names them.
	 *
	 * @param string $url Image URL.
	 *
	 * @return list<string>
	 */
	private static function url_candidates( string $url ): array {
		$candidates = array();
		$pattern    = '/-(\d+)x(\d+)(\.[A-Za-z0-9]+)$/';

		if ( 1 === preg_match( $pattern, $url ) ) {
			$candidates[] = (string) preg_replace( $pattern, '$3', $url );
		}

		// `-rotated` and `-scaled` are suffixes WordPress appends to the attached
		// file after an edit or a downscale. Only added to a candidate that does not
		// already carry one, and never guessed twice.
		foreach ( $candidates as $candidate ) {
			if ( 1 === preg_match( '/-(scaled|rotated)\.[A-Za-z0-9]+$/', $candidate ) ) {
				continue;
			}

			foreach ( array( '-scaled', '-rotated' ) as $suffix ) {
				$candidates[] = (string) preg_replace( '/(\.[A-Za-z0-9]+)$/', $suffix . '$1', $candidate );
			}
		}

		return array_values( array_unique( array_filter( $candidates ) ) );
	}

	/**
	 * Generated files of an attachment, straight from its metadata.
	 *
	 * @param string $url Image URL.
	 *
	 * @return array<int, array{url: string, width: int, height: int}>
	 */
	private static function sources_from_attachment( string $url ): array {
		if ( ! function_exists( 'attachment_url_to_postid' ) || ! function_exists( 'wp_get_attachment_metadata' ) || ! function_exists( 'wp_get_upload_dir' ) ) {
			return array();
		}

		$id = self::attachment_id( $url );

		if ( $id <= 0 ) {
			return array();
		}

		$meta = wp_get_attachment_metadata( $id );

		if ( ! is_array( $meta ) || ! isset( $meta['file'] ) || ! is_string( $meta['file'] ) || '' === $meta['file'] ) {
			return array();
		}

		// A3: the file name is a relative path WordPress wrote. Anything that could
		// leave the uploads directory (traversal, an absolute path, a backslash, a
		// scheme) is not a metadata row this resolver is willing to use.
		if ( ! self::is_safe_file_name( $meta['file'] ) ) {
			return array();
		}

		$uploads = wp_get_upload_dir();
		$base    = isset( $uploads['baseurl'] ) ? (string) $uploads['baseurl'] : '';

		if ( '' === $base ) {
			return array();
		}

		$dir     = trailingslashit( dirname( $meta['file'] ) );
		$baseurl = trailingslashit( $base ) . ( '.' === $dir ? '' : $dir );
		$sources = array();

		$width  = (int) ( $meta['width'] ?? 0 );
		$height = (int) ( $meta['height'] ?? 0 );

		if ( $width > 0 && $height > 0 ) {
			$sources[] = array(
				'url'    => $baseurl . wp_basename( $meta['file'] ),
				'width'  => $width,
				'height' => $height,
			);
		}

		foreach ( (array) ( $meta['sizes'] ?? array() ) as $size ) {
			if ( ! is_array( $size ) || ! isset( $size['file'] ) || ! is_string( $size['file'] ) || '' === $size['file'] ) {
				continue;
			}

			if ( ! self::is_safe_file_name( $size['file'] ) ) {
				continue;
			}

			$size_width  = (int) ( $size['width'] ?? 0 );
			$size_height = (int) ( $size['height'] ?? 0 );

			if ( $size_width <= 0 || $size_height <= 0 ) {
				continue;
			}

			$sources[] = array(
				'url'    => $baseurl . $size['file'],
				'width'  => $size_width,
				'height' => $size_height,
			);
		}

		return $sources;
	}

	/**
	 * Whether a file name from the attachment metadata is a plain relative name (A3).
	 *
	 * Internal slashes are normal (`2025/03/photo.jpg`); everything that could walk
	 * out of the uploads directory or address something that is not a file of it is
	 * not: `..`, a leading slash, a backslash and a scheme (`javascript:`, `data:`, a
	 * Windows drive).
	 *
	 * @param string $name File name as the metadata stores it.
	 */
	private static function is_safe_file_name( string $name ): bool {
		if ( '' === $name || str_contains( $name, '..' ) || str_contains( $name, '\\' ) ) {
			return false;
		}

		if ( str_starts_with( $name, '/' ) ) {
			return false;
		}

		return 1 !== preg_match( '#^[A-Za-z][A-Za-z0-9+.\-]*:#', $name );
	}

	/**
	 * Whether a resolved source URL is an absolute http(s) URL of this site's tree (A3).
	 *
	 * The transient holds whatever a previous request put there, so the value is
	 * checked again on the way out: only an absolute http(s) URL with a plain path
	 * can become a `<source>` of the stored page.
	 *
	 * @param string $url Candidate URL.
	 */
	private static function is_safe_source_url( string $url ): bool {
		if ( str_contains( $url, '\\' ) || str_contains( $url, '..' ) ) {
			return false;
		}

		$parts = array();

		if ( 1 !== preg_match( '#^(https?)://([A-Za-z0-9._~\-]+(?::[0-9]{1,5})?)/([^/].*)$#i', $url, $parts ) ) {
			return false;
		}

		return in_array( strtolower( $parts[1] ), array( 'http', 'https' ), true );
	}

	/**
	 * Keeps only well-formed [url, width, height] rows.
	 *
	 * @param mixed $sources Value read from a resolver or a transient.
	 *
	 * @return array<int, array{url: string, width: int, height: int}>
	 */
	private static function sanitize_sources( $sources ): array {
		$clean = array();

		foreach ( is_array( $sources ) ? $sources : array() as $source ) {
			if ( ! is_array( $source ) || ! isset( $source['url'], $source['width'] ) ) {
				continue;
			}

			$url   = trim( (string) $source['url'] );
			$width = (int) $source['width'];

			if ( '' === $url || $width <= 0 ) {
				continue;
			}

			if ( ! self::is_safe_source_url( $url ) ) {
				continue;
			}

			$clean[] = array(
				'url'    => $url,
				'width'  => $width,
				'height' => max( 0, (int) ( $source['height'] ?? 0 ) ),
			);
		}

		return $clean;
	}

	/**
	 * Width and height of an image the site itself serves (G8.3).
	 *
	 * The attachment metadata comes first: it is what WordPress already knows and
	 * it survives an offloaded media library. `getimagesize()` is the fallback for
	 * a file that is still local. `null` when neither knows: the module never
	 * invents a size.
	 *
	 * @param string $url Image URL.
	 * @return array{0: int, 1: int}|null
	 */
	public static function dimensions( string $url ): ?array {
		$url = trim( $url );

		if ( '' === $url ) {
			return null;
		}

		$key    = self::DIMENSIONS_TRANSIENT . md5( $url );
		$cached = function_exists( 'get_transient' ) ? get_transient( $key ) : false;

		if ( is_array( $cached ) && 2 === count( $cached ) ) {
			$width  = (int) ( $cached[0] ?? 0 );
			$height = (int) ( $cached[1] ?? 0 );

			return $width > 0 && $height > 0 ? array( $width, $height ) : null;
		}

		$size = self::dimensions_from_attachment( $url );

		if ( null === $size ) {
			$size = self::dimensions_from_file( $url );
		}

		if ( function_exists( 'set_transient' ) ) {
			set_transient( $key, null === $size ? array( 0, 0 ) : $size, WEEK_IN_SECONDS );
		}

		return $size;
	}

	/**
	 * Size from the attachment metadata (`null` when the URL is not an attachment).
	 *
	 * @param string $url Image URL.
	 * @return array{0: int, 1: int}|null
	 */
	private static function dimensions_from_attachment( string $url ): ?array {
		if ( ! function_exists( 'attachment_url_to_postid' ) || ! function_exists( 'wp_get_attachment_metadata' ) ) {
			return null;
		}

		$id = self::attachment_id( $url );

		if ( $id <= 0 ) {
			return null;
		}

		$meta = wp_get_attachment_metadata( $id );

		if ( ! is_array( $meta ) ) {
			return null;
		}

		$width  = (int) ( $meta['width'] ?? 0 );
		$height = (int) ( $meta['height'] ?? 0 );

		if ( $width <= 0 || $height <= 0 ) {
			return null;
		}

		// A resized URL (`-300x200`) is not the original attachment: the metadata is
		// the original. Reading the size from the URL keeps them apart.
		if ( 1 === preg_match( '/-(\d+)x(\d+)\.[a-z0-9]+$/i', (string) wp_parse_url( $url, PHP_URL_PATH ), $matches ) ) {
			$width  = (int) $matches[1];
			$height = (int) $matches[2];
		}

		return array( $width, $height );
	}

	/**
	 * Size read from the local file (`null` when it is not local or not readable).
	 *
	 * @param string $url Image URL.
	 * @return array{0: int, 1: int}|null
	 */
	private static function dimensions_from_file( string $url ): ?array {
		$file = self::local_file( $url );

		if ( null === $file ) {
			return null;
		}

		$size = @getimagesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A URL that is not an image is the normal case, not an error.

		if ( ! is_array( $size ) ) {
			return null;
		}

		$width  = (int) $size[0];
		$height = (int) $size[1];

		return $width > 0 && $height > 0 ? array( $width, $height ) : null;
	}

	/**
	 * Local path of a URL the site serves from `wp-content` or `wp-includes`.
	 *
	 * Only an absolute URL on this site's origin, inside those two directories and
	 * without traversal is resolved: a media offload or a third-party URL returns
	 * `null` and is left alone.
	 *
	 * @param string $url Image URL.
	 */
	private static function local_file( string $url ): ?string {
		$url  = trim( $url );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );

		if ( '' === $path || str_contains( $path, '..' ) || str_contains( $path, '//' ) ) {
			return null;
		}

		$host = (string) wp_parse_url( $url, PHP_URL_HOST );

		if ( '' !== $host ) {
			$home = (string) wp_parse_url( home_url(), PHP_URL_HOST );

			if ( 0 !== strcasecmp( $host, $home ) ) {
				return null;
			}
		}

		$content_path  = (string) wp_parse_url( content_url(), PHP_URL_PATH );
		$includes_path = (string) wp_parse_url( includes_url(), PHP_URL_PATH );

		$candidates = array();

		if ( '' !== $content_path && str_starts_with( $path, $content_path ) ) {
			$candidates[] = rtrim( (string) WP_CONTENT_DIR, '/\\' ) . substr( $path, strlen( rtrim( $content_path, '/' ) ) );
		}

		if ( '' !== $includes_path && str_starts_with( $path, $includes_path ) ) {
			$candidates[] = rtrim( (string) ABSPATH, '/\\' ) . $path;
		}

		foreach ( $candidates as $file ) {
			if ( str_contains( $file, '..' ) ) {
				continue;
			}

			if ( is_file( $file ) && is_readable( $file ) ) {
				return $file;
			}
		}

		return null;
	}
}
