<?php
/**
 * Content-addressed storage for minified CSS and JavaScript (G7.1).
 *
 * The file name is a hash of (kind, origin URL, minified content): the page never
 * carries a `?ver=` that could be stale, a changed file gets a new name by
 * itself, and a file is written once and then only read. Nothing is ever
 * rewritten in place, so concurrent requests cannot see a half-written file and
 * two requests for the same source produce the same name.
 *
 * The store only ever reads a URL that `Context::to_path()` resolved inside
 * `wp-content`/`wp-includes`, without traversal segments, and it refuses its own
 * output directory: a generated asset is never fed back into the minifier.
 *
 * Old files are not deleted here. The garbage collector of G4 sweeps
 * `cache/we-cache/assets/` by age, exactly like it sweeps `pages/`; a store that
 * deleted on demand would break a page cached a second ago.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache\Optimizer\Minify;

use WeCache\Optimizer\Context;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AssetStore {

	public const KIND_CSS = 'css';

	public const KIND_JS = 'js';

	private Context $context;

	private string $kind;

	private Minifier $minifier;

	/**
	 * @param string $kind Either KIND_CSS or KIND_JS; also the subdirectory name.
	 */
	public function __construct( Context $context, string $kind, Minifier $minifier ) {
		if ( self::KIND_CSS !== $kind && self::KIND_JS !== $kind ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer-facing exception message, never printed.
			throw new \InvalidArgumentException( 'Unknown asset kind: ' . $kind );
		}

		$this->context  = $context;
		$this->kind     = $kind;
		$this->minifier = $minifier;
	}

	/**
	 * Minifies a local file, stores the result and returns its public URL.
	 *
	 * @param string $url       URL as found in the HTML.
	 * @param int    $max_bytes Files above this size are left alone.
	 *
	 * @return string|null Null when the file cannot (or must not) be processed.
	 */
	public function store( string $url, int $max_bytes ): ?string {
		$url = trim( $url );

		if ( '' === $url ) {
			return null;
		}

		$assets_url = $this->context->assets_url();

		if ( str_starts_with( $url, $assets_url . '/' ) ) {
			return null;
		}

		$path = $this->context->to_path( $url );

		if ( null === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
			return null;
		}

		$size = filesize( $path );

		if ( false === $size || $size <= 0 || $size > max( 1, $max_bytes ) ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A cache file inside wp-content, read after is_readable(): WP_Filesystem would need credentials and an initialisation this request does not have.
		$source = file_get_contents( $path );

		if ( ! is_string( $source ) || '' === trim( $source ) ) {
			return null;
		}

		$minified = self::KIND_CSS === $this->kind
			? $this->minifier->minify_css( $source )
			: $this->minifier->minify_js( $source );

		if ( '' === trim( $minified ) ) {
			return null;
		}

		if ( self::KIND_CSS === $this->kind ) {
			$minified = CssUrls::absolutize( $minified, $this->context->absolute_url( $url ) );
		}

		$name = substr( sha1( $this->kind . '|' . $url . '|' . $minified ), 0, 16 );
		$dir  = $this->context->assets_dir( $this->kind );
		$file = $dir . '/' . $name . '.' . $this->kind;

		if ( ! is_file( $file ) ) {
			if ( ! self::ensure_directory( $dir ) ) {
				return null;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- See the class docblock: a content-addressed file inside the cache directory, written with LOCK_EX.
			if ( false === file_put_contents( $file, $minified, LOCK_EX ) || ! is_file( $file ) ) {
				return null;
			}
		}

		return $this->context->assets_url( $this->kind ) . '/' . $name . '.' . $this->kind;
	}

	/**
	 * Creates a directory chain without triggering warnings when a parent is a
	 * regular file (the usual reason this fails).
	 */
	private static function ensure_directory( string $dir ): bool {
		if ( is_dir( $dir ) ) {
			return true;
		}

		$parent = dirname( $dir );

		if ( $parent !== $dir && ! is_dir( $parent ) && ! self::ensure_directory( $parent ) ) {
			return false;
		}

		if ( file_exists( $dir ) ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- The cache directory is created by the plugin itself, never through WP_Filesystem credentials.
		mkdir( $dir, 0755, true );

		return is_dir( $dir );
	}
}
