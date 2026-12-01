<?php
/**
 * Upgrade from the 0.3.0 on-disk state to PHP-only state (G1.8, T1.4).
 *
 * 0.3.0 kept `enabled` (a plain file), `generation.txt` (plain text),
 * `options.json` (JSON) and `log.txt*` in the cache root, plus `*.meta.json`
 * sidecars. On any host that ignores `.htaccess` — nginx, a container, an ALB in
 * front — all of that is downloadable, and the G0.3 nginx probe proved the
 * cached page itself was served with 200.
 *
 * The migration is idempotent, keeps whatever `config.php` already held (the
 * debug switch and the log name), and deletes the artifacts. It never fails the
 * request: a site that cannot write degrades to "engine off" instead of a fatal.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Upgrade {

	/**
	 * The 0.3.0 state files that lived in the cache root (G1.8).
	 *
	 * `enabled` is extensionless, which is why it is the one that a host ignoring
	 * `.htaccess` serves as plain text: nothing about the name stops it.
	 */
	private const LEGACY_ROOT_FILES = array( 'enabled', 'generation.txt', 'options.json', 'log.txt', 'log.txt.1' );

	/**
	 * Migrate once per schema version.
	 *
	 * @return bool True when this run did the migration.
	 */
	public static function maybe_run(): bool {
		$root   = Engine::root();
		$config = RuntimeConfig::load();

		if ( (int) ( $config['schema'] ?? 0 ) >= RuntimeConfig::SCHEMA ) {
			// A4: nothing to migrate, but a 0.3.0 root file can still be lying around --
			// restored from a backup, or written after the migration. It is the file an
			// nginx host would hand to anyone who asks for it, so it goes even here.
			self::delete_legacy_root_files( $root );

			return false;
		}

		$legacy_enabled    = is_file( $root . '/enabled' );
		$legacy_generation = self::legacy_generation( $root );
		$legacy_options    = self::legacy_options( $root );

		$merged = array_merge( RuntimeConfig::defaults(), $config );

		$merged['schema']     = RuntimeConfig::SCHEMA;
		$merged['multisite']  = function_exists( 'is_multisite' ) && is_multisite();
		$merged['generation'] = max( 1, (int) ( $config['generation'] ?? 0 ), $legacy_generation );

		if ( ! array_key_exists( 'active', $config ) ) {
			$merged['active'] = $legacy_enabled && ! $merged['multisite'];
		}

		if ( array() === (array) ( $config['hosts'] ?? array() ) ) {
			$merged['hosts'] = self::derived_hosts();
		}

		if ( array() === (array) ( $config['options'] ?? array() ) && array() !== $legacy_options ) {
			$merged['options'] = array_merge( Options::defaults(), $legacy_options );
		}

		// A 0.3.0 log name is a `.txt`, which the hardening no longer serves; the file
		// itself is deleted below and the next debug window gets a fresh `.php` name.
		if ( isset( $merged['log_file'] ) && 1 !== preg_match( '/^log-[0-9a-f]{16}\.php$/', (string) $merged['log_file'] ) ) {
			$merged['log_file'] = Log::fresh_name();
		}

		$written = RuntimeConfig::write( $merged );

		if ( $written ) {
			self::delete_legacy( $root );
		}

		return $written;
	}

	/**
	 * Delete the artifacts a previous version left in the cache root.
	 */
	public static function delete_legacy( string $root ): int {
		$removed = self::delete_legacy_root_files( $root );

		// The 0.3.0 debug log was a `.txt` under private/ (T1.2/G1.8).
		foreach ( (array) glob( $root . '/private/log-*.txt*' ) as $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged
			if ( is_string( $file ) && is_file( $file ) && @unlink( $file ) ) {
				++$removed;
			}
		}

		// Both page layouts of 0.3.0 and of the first G1 build: the JSON sidecar
		// next to the page, at either depth.
		foreach ( array( $root . '/pages/*/*.meta.json', $root . '/pages/*/*/*.meta.json' ) as $pattern ) {
			foreach ( (array) glob( $pattern ) as $file ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged
				if ( is_string( $file ) && is_file( $file ) && @unlink( $file ) ) {
					++$removed;
				}
			}
		}

		return $removed;
	}

	/**
	 * Delete the 0.3.0 files that lived in the cache root itself.
	 *
	 * Split out of `delete_legacy()` because this half is worth running on every
	 * request: it is a handful of `is_file()` calls, and it is the only thing that
	 * removes an extensionless file a visitor could download (A4).
	 *
	 * @param string $root Cache root.
	 * @return int Number of files removed.
	 */
	private static function delete_legacy_root_files( string $root ): int {
		$removed = 0;

		foreach ( self::LEGACY_ROOT_FILES as $name ) {
			$file = $root . '/' . $name;

			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged
			if ( is_file( $file ) && @unlink( $file ) ) {
				++$removed;
			}
		}

		return $removed;
	}

	/**
	 * Generation recorded by 0.3.0 in `generation.txt`.
	 */
	private static function legacy_generation( string $root ): int {
		$file = $root . '/generation.txt';

		if ( ! is_file( $file ) ) {
			return 0;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading our own local state file.
		return max( 0, (int) trim( (string) @file_get_contents( $file ) ) );
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function legacy_options( string $root ): array {
		$file = $root . '/options.json';

		if ( ! is_file( $file ) ) {
			return array();
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading our own local state file.
		$data = json_decode( (string) @file_get_contents( $file ), true );

		return is_array( $data ) ? $data : array();
	}

	/**
	 * @return list<string>
	 */
	private static function derived_hosts(): array {
		$urls = array();

		if ( function_exists( 'home_url' ) ) {
			$urls[] = (string) home_url( '/' );
		}

		if ( function_exists( 'site_url' ) ) {
			$urls[] = (string) site_url( '/' );
		}

		return Paths::hosts_from_urls( $urls );
	}
}
