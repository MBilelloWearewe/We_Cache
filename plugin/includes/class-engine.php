<?php
/**
 * Engine control: the switch, the generation and the disk statistics.
 *
 * The switch is a key in the runtime configuration, not an option and not a
 * plain file, because the drop-in runs before the database is available and
 * must decide in microseconds — and because a plain `enabled` file is readable
 * on any host that ignores `.htaccess` (G1.8).
 *
 * The generation invalidates every page at once: pages live under
 * `pages/<host>/<generation>/`, so bumping it stops serving all of them without
 * deleting a single file.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Engine {

	/**
	 * Absolute path of the cache root.
	 */
	public static function root(): string {
		return WP_CONTENT_DIR . '/cache/we-cache';
	}

	/**
	 * Whether the engine is serving. Multisite is unsupported in v1: a network
	 * never serves, whatever an older configuration says (G1.5).
	 */
	public static function is_enabled(): bool {
		if ( self::is_multisite() ) {
			return false;
		}

		return true === RuntimeConfig::get( 'active', false );
	}

	/**
	 * Turn the engine on.
	 *
	 * Two of the requirements the gate checks are things this plugin writes
	 * itself, so `enable` writes them before it asks: the `WP_CACHE` line in
	 * wp-config.php (T11/S14) and its own advanced-cache.php (T10/S13). Waiting for
	 * them was the hole that made the engine unrecoverable from the CLI: the
	 * drop-in is loaded before WordPress, so no plugin, panel or activation hook
	 * could ever install it after the fact, and `enable` refused for a file it
	 * ships.
	 *
	 * The order matters: the config is repaired first, because a wp-config.php
	 * that cannot be written has to stop the command before the drop-in is
	 * installed. What is left for the gate is the real blockers: a foreign
	 * drop-in, a directory that cannot be created, multisite, another cache
	 * plugin holding the file cache.
	 *
	 * The gate only refuses what the plugin cannot repair. A missing
	 * `wp-content/cache` is repairable — a fresh site that never ran the activation
	 * hook, or a host cleanup that deleted the directory — so the root and its
	 * guards are created before the report is asked for.
	 *
	 * @return true|\WP_Error
	 */
	public static function enable() {
		if ( self::is_multisite() ) {
			return self::multisite_error();
		}

		self::prepare_root();

		// Both repairs below exist to satisfy the diagnostics gate, so they run only
		// where the gate runs: the shipped plugin always loads `WeCache\Diagnostics`
		// (we-cache.php), and a harness that loads the engine alone keeps the same
		// contract as before — no report, nothing to satisfy, no file written.
		if ( class_exists( Diagnostics::class ) ) {
			// T11 (S14): a wp-config.php another plugin switched off is put back before
			// anything else, so a read-only file fails the command with its own message
			// and without installing a drop-in that WordPress would never load.
			$config = self::ensure_wp_cache();

			if ( null !== $config ) {
				return $config;
			}

			// T10 (S13): the drop-in is a file the plugin installs, not a prerequisite
			// it waits for.
			$dropin = self::ensure_dropin();

			if ( null !== $dropin ) {
				return $dropin;
			}

			// The repairs above changed what the checks see (the drop-in, the WP_CACHE
			// line), and `Diagnostics::collect()` answers once per request: without this
			// the gate would judge the state this request booted with and refuse a site
			// it just repaired.
			Diagnostics::forget_memo();
		}

		$gate = self::enable_gate();

		if ( null !== $gate ) {
			return $gate;
		}

		if ( ! is_dir( self::root() ) ) {
			return new \WP_Error( 'we_cache_no_root', 'No se pudo crear wp-content/cache/we-cache.' );
		}

		self::sync_hosts();

		$written = RuntimeConfig::mutate(
			static function ( array $config ): array {
				$config['schema']     = RuntimeConfig::SCHEMA;
				$config['active']     = true;
				$config['multisite']  = false;
				$config['generation'] = max( 1, (int) ( $config['generation'] ?? 1 ) );

				return $config;
			}
		);

		if ( ! $written || ! self::is_enabled() ) {
			return new \WP_Error( 'we_cache_enable_failed', 'No se pudo escribir el estado del motor en config.php.' );
		}

		return true;
	}

	/**
	 * Stop serving. The cached pages stay on disk for a later reactivation.
	 *
	 * @return true|\WP_Error
	 */
	public static function disable() {
		if ( self::is_multisite() ) {
			return self::multisite_error();
		}

		$written = RuntimeConfig::mutate(
			static function ( array $config ): array {
				$config['active'] = false;

				return $config;
			}
		);

		if ( ! $written ) {
			return new \WP_Error( 'we_cache_disable_failed', 'No se pudo escribir el estado del motor en config.php.' );
		}

		return true;
	}

	/**
	 * Generation being served: part of the key and of the directory each page lives in.
	 */
	public static function generation(): int {
		return max( 1, (int) RuntimeConfig::get( 'generation', 1 ) );
	}

	/**
	 * Invalidate every cached page at once.
	 *
	 * The read-modify-write runs under `RuntimeConfig::mutate()`, so two purges
	 * that arrive at the same time produce two increments instead of one, and the
	 * new value is read back before success is reported.
	 *
	 * @return true|\WP_Error
	 */
	public static function bump_generation() {
		$next = 0;

		$written = RuntimeConfig::mutate(
			static function ( array $config ) use ( &$next ): array {
				$next                 = max( 1, (int) ( $config['generation'] ?? 1 ) ) + 1;
				$config['generation'] = $next;

				return $config;
			}
		);

		if ( ! $written || self::generation() !== $next ) {
			return new \WP_Error( 'we_cache_generation_failed', 'No se pudo invalidar la cache: la generación no cambió.' );
		}

		return true;
	}

	/**
	 * Store the site's own hosts so the drop-in can reject everything else (A6).
	 *
	 * Derived from `home_url()` and `site_url()` every time it runs, so a site
	 * that moves to another domain starts rejecting the old one. Any alias an
	 * operator added is kept.
	 */
	public static function sync_hosts(): bool {
		$urls  = array();
		$hosts = (array) RuntimeConfig::get( 'hosts', array() );
		$extra = (array) RuntimeConfig::get( 'hosts_extra', array() );

		if ( function_exists( 'home_url' ) ) {
			$urls[] = (string) home_url( '/' );
		}

		if ( function_exists( 'site_url' ) ) {
			$urls[] = (string) site_url( '/' );
		}

		$derived = Paths::hosts_from_urls( $urls );

		foreach ( $extra as $alias ) {
			$normalized = Paths::normalize_host( (string) $alias );

			if ( '' !== $normalized ) {
				$derived[] = $normalized;
			}
		}

		$derived = array_values( array_unique( $derived ) );

		if ( array() === $derived || array_values( array_map( 'strval', $hosts ) ) === $derived ) {
			return array() !== $derived;
		}

		return RuntimeConfig::merge( array( 'hosts' => $derived ) );
	}

	/**
	 * Page count, size and generation of the cache that is being served.
	 *
	 * Only the current generation counts: pages of an older generation are no
	 * longer reachable and the collector is about to delete them (G1.2).
	 *
	 * @return array{pages: int, bytes: int, generation: int, enabled: bool}
	 */
	public static function stats(): array {
		$pages      = 0;
		$bytes      = 0;
		$generation = self::generation();
		$pattern    = self::root() . '/pages/*/' . $generation . '/*.php';

		foreach ( (array) glob( $pattern ) as $file ) {
			if ( ! is_string( $file ) || ! is_file( $file ) || str_ends_with( $file, '.meta.php' ) ) {
				continue;
			}

			++$pages;
			$bytes += (int) filesize( $file );
		}

		return array(
			'pages'      => $pages,
			'bytes'      => $bytes,
			'generation' => $generation,
			'enabled'    => self::is_enabled(),
		);
	}

	/**
	 * Create the cache root and its HTTP guards when they are missing (T1.3).
	 *
	 * Idempotent: an existing root keeps its guards, and `Guard::ensure()` only
	 * rewrites a guard file whose bytes changed.
	 */
	private static function prepare_root(): void {
		if ( ! is_dir( self::root() ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
			@mkdir( self::root(), 0755, true );
		}

		if ( ! is_dir( self::root() ) ) {
			return;
		}

		// T1.3: the cache directory is closed to HTTP from the moment it exists.
		Guard::ensure_root();
	}

	/**
	 * Make the `WP_CACHE` line true, or explain why it cannot be (T11/S14).
	 *
	 * Only when the running site does not already read it as true: a line the
	 * operator or another plugin wrote as true is left exactly as it is. The write
	 * itself (backup, atomic replace, read-back, ownership record) belongs to
	 * `Config::ensure_wp_cache()` and is not repeated here.
	 *
	 * @return \WP_Error|null The repair failure, or null when the line is true.
	 */
	private static function ensure_wp_cache(): ?\WP_Error {
		if ( ! class_exists( Config::class ) || Config::is_defined() ) {
			return null;
		}

		$repaired = Config::ensure_wp_cache();

		return is_wp_error( $repaired ) ? $repaired : null;
	}

	/**
	 * Install the drop-in when WordPress has none, or when what is there is an
	 * orphan (T10/S13, T15/V1).
	 *
	 * An orphan — the empty `advanced-cache.php` a removed plugin leaves behind — is
	 * treated like a missing file: it is a file the plugin can replace without a
	 * decision, which `Dropin::install()` already supports and the activation hook
	 * already does. Keying only on `exists` made `enable` answer "Motor encendido"
	 * for a site that still was not serving, with no CLI command able to break the
	 * loop (L31/V1).
	 *
	 * An installed drop-in that belongs to another plugin is never decided here:
	 * `install()` refuses it and the diagnostics row asks the operator.
	 *
	 * @return \WP_Error|null The install failure, or null when nothing had to happen.
	 */
	private static function ensure_dropin(): ?\WP_Error {
		if ( ! class_exists( Dropin::class ) ) {
			return null;
		}

		$status = Dropin::status();

		if ( $status['exists'] && ! $status['orphan'] ) {
			return null;
		}

		$installed = Dropin::install();

		return is_wp_error( $installed ) ? $installed : null;
	}

	/**
	 * The diagnostics gate, or null when nothing blocks the engine (G2.7).
	 *
	 * Guarded on purpose: the shipped plugin always loads `WeCache\Diagnostics`
	 * (we-cache.php), and a harness that only loads the engine gets "no gate"
	 * instead of a fatal error. The gate itself is covered against the real class
	 * by tests/unit/Engine/EnableGateTest.php.
	 */
	private static function enable_gate(): ?\WP_Error {
		if ( ! class_exists( Diagnostics::class ) ) {
			return null;
		}

		return Diagnostics::enable_gate();
	}

	/**
	 * Multisite is not supported in v1 (S-SEC4): the engine state is shared by
	 * the whole network, so no single site may change it.
	 */
	private static function multisite_error(): \WP_Error {
		return new \WP_Error(
			'we_cache_multisite',
			'Multisitio no soportado en v1: el motor de cache no se activa ni se modifica desde un sitio de la red.'
		);
	}

	/**
	 * Whether WordPress is a network. Guarded: the unit harness has no WordPress.
	 */
	private static function is_multisite(): bool {
		return function_exists( 'is_multisite' ) && is_multisite();
	}
}
