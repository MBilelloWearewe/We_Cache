<?php
/**
 * Manages the advanced-cache.php drop-in.
 *
 * The drop-in is the only file WordPress loads before plugins, so it is what
 * makes caching possible at all. Because it is shared with other cache plugins,
 * this class refuses to replace a drop-in it did not write.
 *
 * Ownership is a positive marker, never a substring (G2.2): the header line
 * ` * We Cache drop-in revision: <N>` together with the class constant
 * `REVISION = <N>`. A drop-in written before the marker existed (the deployed
 * 0.3.0 and the first hardened build) is recognised only through
 * `final class We_Cache_Engine` plus its own header, which is what makes the
 * installed engine upgradeable instead of foreign.
 *
 * The installed copy is compared with the template shipped inside the plugin on
 * every admin and cron request (G2.1) and reinstalled atomically when it is
 * behind, because WordPress loads the installed copy forever after: a plugin
 * update alone never changes the engine that is running.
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

final class Dropin {

	/** Header line every installed drop-in of ours carries (G2.1/G2.2). */
	public const REVISION_LINE = 'We Cache drop-in revision:';

	/** Header text of the engine this plugin ships. */
	private const HEADER_MARKER = 'We Cache — advanced-cache.php drop-in';

	/** Name used before the plugin was renamed: still recognised so an upgrade
	 * does not mistake our own drop-in for a foreign one. */
	private const LEGACY_MARKER = 'Yogi Performance';

	/** Class constant the marker line has to be paired with (G2.2). */
	private const CONSTANT_PATTERN = '/\bconst\s+REVISION\s*=\s*\d+/';

	/** The engine class of every version this plugin has shipped. */
	private const ENGINE_PATTERN = '/\bfinal\s+class\s+We_Cache_Engine\b/';

	/** ` * We Cache drop-in revision: <N>`, the ownership and version marker. */
	private const REVISION_PATTERN = '/(?:^|\n)[ \t]*\*[ \t]*We Cache drop-in revision:[ \t]*(\d+)/';

	/** Bytes read from the head of a drop-in: both markers live there. */
	private const HEAD_BYTES = 4096;

	/**
	 * Absolute path of the installed drop-in.
	 */
	public static function path(): string {
		return WP_CONTENT_DIR . '/advanced-cache.php';
	}

	/**
	 * Template shipped inside the plugin, which is what gets installed.
	 *
	 * `WE_CACHE_DROPIN_SOURCE` lets a harness or an alternate distribution point
	 * the installer at another copy of the same file; the shipped template is the
	 * default and what every real install uses.
	 */
	public static function source(): string {
		if ( defined( 'WE_CACHE_DROPIN_SOURCE' ) && is_string( WE_CACHE_DROPIN_SOURCE ) && '' !== WE_CACHE_DROPIN_SOURCE ) {
			return WE_CACHE_DROPIN_SOURCE;
		}

		if ( defined( 'WE_CACHE_DIR' ) ) {
			return WE_CACHE_DIR . 'drop-in/advanced-cache.php';
		}

		// This file lives in `<plugin>/includes/`: the template is one level up.
		return dirname( __DIR__ ) . '/drop-in/advanced-cache.php';
	}

	/**
	 * Everything the panel and the diagnostics need to know about the file.
	 *
	 * @return array{exists: bool, ours: bool, marked: bool, owner: string, orphan: bool, revision: int, outdated: bool}
	 */
	public static function status(): array {
		$path = self::path();

		if ( ! file_exists( $path ) ) {
			return array(
				'exists'   => false,
				'ours'     => false,
				'marked'   => false,
				'owner'    => '',
				'orphan'   => false,
				'revision' => 0,
				'outdated' => false,
			);
		}

		$head    = self::head( $path );
		$inspect = self::inspect( $head );
		$owner   = $inspect['ours'] ? 'este plugin' : self::guess_owner( $head );

		return array(
			'exists'   => true,
			'ours'     => $inspect['ours'],
			'marked'   => $inspect['marked'],
			'owner'    => $owner,
			'orphan'   => $inspect['orphan'],
			'revision' => $inspect['revision'],
			'outdated' => $inspect['ours'] && self::template_revision() > $inspect['revision'],
		);
	}

	/**
	 * Revision declared by a drop-in file: 0 when it carries no marker.
	 */
	public static function revision( string $file ): int {
		if ( ! is_file( $file ) ) {
			return 0;
		}

		if ( 1 === preg_match( self::REVISION_PATTERN, self::head( $file ), $matches ) ) {
			return max( 0, (int) $matches[1] );
		}

		return 0;
	}

	/**
	 * Revision of the template this plugin ships.
	 */
	public static function template_revision(): int {
		return self::revision( self::source() );
	}

	/**
	 * Revision of the drop-in that is actually installed.
	 */
	public static function installed_revision(): int {
		return self::revision( self::path() );
	}

	/**
	 * Whether the installed drop-in is ours and behind the shipped template.
	 */
	public static function needs_upgrade(): bool {
		$status = self::status();

		if ( ! $status['exists'] || ! $status['ours'] ) {
			return false;
		}

		$template = self::template_revision();

		return $template > 0 && $status['revision'] < $template;
	}

	/**
	 * Reinstall the drop-in when it is behind the template.
	 *
	 * @return bool True when the installed file was replaced.
	 */
	public static function maybe_upgrade(): bool {
		if ( ! self::needs_upgrade() ) {
			return false;
		}

		if ( true !== self::install() ) {
			return false;
		}

		Log::write( 'dropin: upgraded to revision ' . self::installed_revision() );

		return true;
	}

	/**
	 * Install our drop-in, unless another plugin owns the file.
	 *
	 * The copy is atomic: a temporary file in the same directory is renamed over
	 * the target, so a request that boots in between reads either the old engine
	 * or the new one, never half of each.
	 *
	 * @param bool $replace Replace a foreign drop-in after an explicit decision.
	 * @return true|\WP_Error
	 */
	public static function install( bool $replace = false ) {
		$source = self::source();

		if ( ! is_file( $source ) ) {
			return new \WP_Error( 'we_cache_missing_source', 'No se encontró el archivo del drop-in dentro del plugin.' );
		}

		$status = self::status();

		if ( $status['exists'] && ! $status['ours'] && ! $status['orphan'] && ! $replace ) {
			return new \WP_Error(
				'we_cache_foreign_dropin',
				sprintf( 'advanced-cache.php lo administra otro plugin (%s). No se reemplaza sin decisión explícita.', ( '' !== $status['owner'] ? $status['owner'] : 'desconocido' ) )
			);
		}

		if ( $status['exists'] && ! wp_is_writable( self::path() ) ) {
			return new \WP_Error( 'we_cache_not_writable', 'advanced-cache.php existe y no es escribible.' );
		}

		if ( ! wp_is_writable( WP_CONTENT_DIR ) ) {
			return new \WP_Error( 'we_cache_content_not_writable', 'No se puede escribir en wp-content.' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local read of the template inside the plugin.
		$contents = @file_get_contents( $source );

		if ( ! is_string( $contents ) || '' === $contents ) {
			return new \WP_Error( 'we_cache_missing_source', 'No se pudo leer el archivo del drop-in.' );
		}

		if ( ! self::write_atomic( self::path(), $contents ) ) {
			return new \WP_Error( 'we_cache_copy_failed', 'No se pudo copiar el drop-in.' );
		}

		// Read back: report success only for the bytes that are actually running.
		if ( self::revision( self::path() ) !== self::revision( $source ) ) {
			return new \WP_Error( 'we_cache_copy_verify', 'El drop-in instalado no coincide con el del plugin.' );
		}

		self::ensure_log_dir();

		return true;
	}

	/**
	 * Remove our drop-in. A foreign drop-in is never touched.
	 *
	 * @return true|\WP_Error
	 */
	public static function remove() {
		$status = self::status();

		if ( ! $status['exists'] ) {
			return true;
		}

		if ( ! $status['ours'] ) {
			return new \WP_Error( 'we_cache_foreign_dropin', 'El drop-in actual no es de este plugin: no se toca.' );
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
		if ( ! @unlink( self::path() ) ) {
			return new \WP_Error( 'we_cache_unlink_failed', 'No se pudo borrar el drop-in.' );
		}

		return true;
	}

	/**
	 * Create the private log directory, guarded, before the drop-in needs it.
	 */
	public static function ensure_log_dir(): void {
		Log::ensure_dir();
	}

	/**
	 * Ownership decision for the head of a drop-in file.
	 *
	 * @param string $head First bytes of the file.
	 * @return array{ours: bool, marked: bool, orphan: bool, revision: int}
	 */
	public static function inspect( string $head ): array {
		$marked = 1 === preg_match( self::REVISION_PATTERN, $head ) && 1 === preg_match( self::CONSTANT_PATTERN, $head );

		// The header of ours, with the engine class of ours: the pre-marker shape.
		$legacy = 1 === preg_match( self::ENGINE_PATTERN, $head )
			&& ( str_contains( $head, self::HEADER_MARKER ) || str_contains( $head, self::LEGACY_MARKER ) );

		$revision = 1 === preg_match( self::REVISION_PATTERN, $head, $matches ) ? max( 0, (int) $matches[1] ) : 0;

		return array(
			'ours'     => $marked || $legacy,
			'marked'   => $marked,
			// A cache plugin that was removed leaves an empty file behind. It is not
			// a drop-in in use, so it must not block this one.
			'orphan'   => '' === trim( $head ),
			'revision' => $marked ? $revision : 0,
		);
	}

	/**
	 * First bytes of a drop-in file, where both markers live.
	 *
	 * @param string $file Absolute path.
	 */
	private static function head( string $file ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local read of a small file.
		$head = @file_get_contents( $file, false, null, 0, self::HEAD_BYTES );

		return is_string( $head ) ? $head : '';
	}

	/**
	 * Replace a file atomically: temporary file in the same directory, then rename.
	 */
	private static function write_atomic( string $path, string $contents ): bool {
		$temporary = dirname( $path ) . '/.advanced-cache.' . bin2hex( random_bytes( 6 ) ) . '.tmp';

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === @file_put_contents( $temporary, $contents, LOCK_EX ) ) {
			@unlink( $temporary );

			return false;
		}

		$perms = @fileperms( $path );

		@chmod( $temporary, false === $perms ? 0644 : ( $perms & 0777 ) );

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
		if ( @rename( $temporary, $path ) ) {
			return true;
		}

		// Windows refuses rename() onto an existing file.
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_copy
		$copied = @copy( $temporary, $path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged
		@unlink( $temporary );

		return $copied;
	}

	/**
	 * Name of the plugin that owns a foreign drop-in, when it is recognisable.
	 *
	 * @param string $head First bytes of the file.
	 */
	private static function guess_owner( string $head ): string {
		$known = array(
			'WP Rocket'        => 'WP Rocket',
			'WP Super Cache'   => 'WP Super Cache',
			'W3 Total Cache'   => 'W3 Total Cache',
			'LiteSpeed Cache'  => 'LiteSpeed Cache',
			'WP Fastest Cache' => 'WP Fastest Cache',
			'Comet Cache'      => 'Comet Cache',
		);

		foreach ( $known as $needle => $label ) {
			if ( stripos( $head, $needle ) !== false ) {
				return $label;
			}
		}

		return '';
	}
}
