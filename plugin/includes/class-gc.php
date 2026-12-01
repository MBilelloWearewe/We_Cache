<?php
/**
 * Garbage collection, the disk ceiling and generation cleanup (G1.2, A7, S-SEC3).
 *
 * The engine's TTL only decided what to serve; nothing ever deleted a file. On a
 * site with a few thousand URLs — or with a request that keeps producing new
 * path variants — `wp-content/cache/we-cache/pages/` grows forever until the
 * disk fills. The audit flagged exactly that (S-SEC3/A7, M6).
 *
 * This class runs hourly from WP-Cron and deletes, in bounded batches:
 *
 * - every directory of a generation that is no longer current (bumping the
 *   generation is instant; the files go here);
 * - pages older than the configured TTL, together with their sidecar;
 * - orphan `*.tmp` files left by a write that never finished;
 * - the oldest pages until the total size is back under the configured ceiling.
 *
 * The ceiling counts the pages of the current generation only, which is what the
 * engine can still serve.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Gc {

	/** Cron hook that runs the collector. */
	public const HOOK = 'we_cache_gc';

	/** Files removed per run, so a huge directory cannot stall a web request. */
	public const BATCH = 2000;

	/** An orphan temporary file is garbage once it is this old. */
	private const TEMPORARY_MAX_AGE = 3600;

	/**
	 * Make sure the hourly run is scheduled. Idempotent.
	 */
	public static function schedule(): void {
		if ( ! function_exists( 'wp_next_scheduled' ) || ! function_exists( 'wp_schedule_event' ) ) {
			return;
		}

		if ( false !== wp_next_scheduled( self::HOOK ) ) {
			return;
		}

		wp_schedule_event( time() + 3600, 'hourly', self::HOOK );
	}

	/**
	 * Remove the scheduled run, on deactivation or uninstall.
	 */
	public static function unschedule(): void {
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
	}

	/**
	 * Run the collector once.
	 *
	 * @return array{removed: int, bytes: int, generations: int, expired: int, temporary: int, evicted: int, generation: int}
	 */
	public static function run(): array {
		$generation = Engine::generation();
		$result     = array(
			'removed'     => 0,
			'bytes'       => 0,
			'generations' => 0,
			'expired'     => 0,
			'temporary'   => 0,
			'evicted'     => 0,
			'generation'  => $generation,
		);

		$root  = Engine::root();
		$pages = $root . '/pages';

		// G5.2: the static copies live outside the generation scheme, so a purge of
		// `pages/` never reaches them and nothing else would collect them. They follow
		// the same lifetime as the page that produced them, and this runs even when
		// there is no `pages/` yet: the two trees are independent.
		self::purge_expired_static( $root, $result );

		if ( ! is_dir( $pages ) ) {
			return $result;
		}

		self::purge_old_generations( $pages, $generation, $result );
		self::purge_expired_and_temporary( $pages, $generation, $result );
		self::enforce_ceiling( $pages, $generation, $result );

		return $result;
	}

	/**
	 * Delete static copies older than the page lifetime.
	 *
	 * The tree is bounded (one directory per host and path), so this is a single
	 * pass with the same batch limit as the pages: a collector that walks a whole
	 * cache can be the slowest cron of the hour.
	 *
	 * @param string                                                                         $root   Cache root.
	 * @param array{removed: int, bytes: int, generations: int, expired: int, temporary: int, evicted: int, generation: int} $result Running totals.
	 */
	private static function purge_expired_static( string $root, array &$result ): void {
		$ttl = RuntimeConfig::ttl();
		$dir = $root . '/static';

		if ( 0 === $ttl || ! is_dir( $dir ) ) {
			return;
		}

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		$files    = 0;

		foreach ( $iterator as $file ) {
			if ( ++$files > self::BATCH ) {
				return;
			}

			if ( ! $file instanceof \SplFileInfo || ! $file->isFile() || $file->isLink() ) {
				continue;
			}

			$name = $file->getFilename();

			// The guards of the tree are not copies: they are what makes the tree safe.
			if ( 'index.php' === $name || '.htaccess' === $name ) {
				continue;
			}

			if ( time() - (int) $file->getMTime() > $ttl && self::remove_file( $file->getPathname(), $result ) ) {
				++$result['expired'];
			}
		}
	}

	/**
	 * Delete every generation directory that is not the current one.
	 *
	 * @param string                                                                         $pages      Pages directory.
	 * @param int                                                                            $generation Generation being served.
	 * @param array{removed: int, bytes: int, generations: int, expired: int, temporary: int, evicted: int, generation: int} $result Running totals.
	 */
	private static function purge_old_generations( string $pages, int $generation, array &$result ): void {
		foreach ( (array) glob( $pages . '/*', GLOB_ONLYDIR ) as $host_dir ) {
			foreach ( (array) glob( (string) $host_dir . '/*', GLOB_ONLYDIR ) as $generation_dir ) {
				if ( (int) basename( (string) $generation_dir ) === $generation ) {
					continue;
				}

				if ( self::remove_tree( (string) $generation_dir, $result ) ) {
					++$result['generations'];
				}
			}
		}
	}

	/**
	 * Expired pages and temporary files of the generation being served.
	 *
	 * @param string                                                                         $pages      Pages directory.
	 * @param int                                                                            $generation Generation being served.
	 * @param array{removed: int, bytes: int, generations: int, expired: int, temporary: int, evicted: int, generation: int} $result Running totals.
	 */
	private static function purge_expired_and_temporary( string $pages, int $generation, array &$result ): void {
		// The collector follows the lifetime the engine serves (G3.1): the same
		// sanitised value, and `0` means "never expire".
		$ttl   = RuntimeConfig::ttl();
		$files = 0;

		foreach ( (array) glob( $pages . '/*/' . $generation . '/*' ) as $file ) {
			if ( ++$files > self::BATCH ) {
				return;
			}

			if ( ! is_string( $file ) || ! is_file( $file ) ) {
				continue;
			}

			$age = time() - (int) filemtime( $file );

			if ( str_ends_with( $file, '.tmp' ) ) {
				if ( $age > self::TEMPORARY_MAX_AGE && self::remove_file( $file, $result ) ) {
					++$result['temporary'];
				}

				continue;
			}

			if ( str_ends_with( $file, '.meta.php' ) ) {
				continue;
			}

			if ( 0 === $ttl ) {
				continue;
			}

			if ( $age > $ttl && self::remove_file( $file, $result ) ) {
				++$result['expired'];
				self::remove_file( $file . '.meta.php', $result );
			}
		}
	}

	/**
	 * Delete the oldest pages until the current generation fits the ceiling.
	 *
	 * @param string                                                                         $pages      Pages directory.
	 * @param int                                                                            $generation Generation being served.
	 * @param array{removed: int, bytes: int, generations: int, expired: int, temporary: int, evicted: int, generation: int} $result Running totals.
	 */
	private static function enforce_ceiling( string $pages, int $generation, array &$result ): void {
		$ceiling = (int) RuntimeConfig::get( 'max_bytes', RuntimeConfig::DEFAULT_MAX_BYTES );

		if ( $ceiling <= 0 ) {
			$ceiling = RuntimeConfig::DEFAULT_MAX_BYTES;
		}
		$entries = array();
		$total   = 0;

		foreach ( (array) glob( $pages . '/*/' . $generation . '/*.php' ) as $file ) {
			if ( ! is_string( $file ) || ! is_file( $file ) || str_ends_with( $file, '.meta.php' ) ) {
				continue;
			}

			$size = (int) filesize( $file );

			$total           += $size;
			$entries[ $file ] = array(
				'size' => $size,
				'time' => (int) filemtime( $file ),
			);
		}

		if ( $total <= $ceiling ) {
			return;
		}

		uasort(
			$entries,
			static fn( array $left, array $right ): int => $left['time'] <=> $right['time']
		);

		foreach ( array_keys( $entries ) as $file ) {
			if ( $total <= $ceiling ) {
				break;
			}

			if ( ! self::remove_file( (string) $file, $result ) ) {
				continue;
			}

			$total -= (int) $entries[ $file ]['size'];
			++$result['evicted'];

			self::remove_file( (string) $file . '.meta.php', $result );
		}
	}

	/**
	 * Delete one file, keeping the running totals.
	 *
	 * @param string                                                                         $file   Absolute path.
	 * @param array{removed: int, bytes: int, generations: int, expired: int, temporary: int, evicted: int, generation: int} $result Running totals.
	 */
	private static function remove_file( string $file, array &$result ): bool {
		if ( ! is_file( $file ) ) {
			return false;
		}

		$size = (int) filesize( $file );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! @unlink( $file ) ) {
			return false;
		}

		++$result['removed'];
		$result['bytes'] += $size;

		return true;
	}

	/**
	 * Delete a directory tree in bounded batches, then the directory itself.
	 *
	 * @param string                                                                         $dir    Absolute path.
	 * @param array{removed: int, bytes: int, generations: int, expired: int, temporary: int, evicted: int, generation: int} $result Running totals.
	 */
	private static function remove_tree( string $dir, array &$result ): bool {
		if ( ! is_dir( $dir ) ) {
			return false;
		}

		$files = 0;

		foreach ( (array) glob( $dir . '/*' ) as $file ) {
			if ( ++$files > self::BATCH ) {
				break;
			}

			if ( is_string( $file ) && is_file( $file ) ) {
				self::remove_file( $file, $result );
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged
		return @rmdir( $dir );
	}
}
