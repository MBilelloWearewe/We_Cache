<?php
/**
 * Uninstall routine (G2.4, T2.5, Bajo 8).
 *
 * Removes only what this plugin created: its drop-in (identified by the same
 * ownership marker the plugin uses, never by a substring), its cache tree, its
 * runtime configuration, its counters, the public assets directory the
 * optimizer generates, its scheduled events, its transients, its options and
 * the `WP_CACHE` line when this plugin owns it. It never deletes another
 * plugin's cache, never touches Divi's et-cache directory, and never edits
 * `wp-config.php` beyond that one line.
 *
 * The plugin classes are loaded instead of re-implementing their rules: the
 * ownership test of the drop-in and the removal of the `WP_CACHE` line exist
 * once, in the class, and uninstall uses them (G2.2).
 *
 * @package WeCache
 */

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/autoload.php';

require_once __DIR__ . '/includes/class-paths.php';
require_once __DIR__ . '/includes/class-runtimeconfig.php';
require_once __DIR__ . '/includes/class-guard.php';
require_once __DIR__ . '/includes/class-engine.php';
require_once __DIR__ . '/includes/class-log.php';
require_once __DIR__ . '/includes/class-gc.php';
require_once __DIR__ . '/includes/class-options.php';
require_once __DIR__ . '/includes/class-dropin.php';
require_once __DIR__ . '/includes/class-stats.php';
require_once __DIR__ . '/includes/class-config.php';
require_once __DIR__ . '/includes/class-preloader.php';
require_once __DIR__ . '/includes/class-server.php';
require_once __DIR__ . '/includes/class-html.php';

/**
 * Delete a directory tree without following symlinks.
 *
 * @param string $dir Absolute directory path.
 */
$we_cache_remove_tree = static function ( string $dir ): int {
	if ( ! is_dir( $dir ) ) {
		return 0;
	}

	$removed  = 0;
	$iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);

	foreach ( $iterator as $item ) {
		if ( ! $item instanceof SplFileInfo ) {
			continue;
		}

		// A symlink is removed as a link, never walked into: the plugin only ever
		// writes real files here, and a link is somebody else's data.
		if ( $item->isLink() ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged
			@unlink( $item->getPathname() );
			++$removed;
			continue;
		}

		if ( $item->isDir() ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged
			@rmdir( $item->getPathname() );
			continue;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged
		@unlink( $item->getPathname() );
		++$removed;
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged
	@rmdir( $dir );

	return $removed;
};

// 1. The drop-in, only when it is ours (G2.2: line + constant, never a substring).
\WeCache\Dropin::remove();

// 2. The cache tree, both the current name and the one 0.1.0 used.
//    G5.2: the static copies go first and through their own writer, which never
//    follows a symlink and keeps nothing outside `static/`.
\WeCache\Server::purge_static();
$we_cache_remove_tree( \WeCache\Engine::root() );
$we_cache_remove_tree( WP_CONTENT_DIR . '/cache/yogi' );

// 2b. The marked `.htaccess` blocks (G5.1/G5.2). Only ours: the rest of the file
//     stays byte for byte, and a missing `.htaccess` is a no-op.
\WeCache\Server::remove_rules();

// 3. The public directory the optimizer generates (decision L10): it is served by
// the web server, so nothing else will ever clean it.
$we_cache_remove_tree( WP_CONTENT_DIR . '/cache/we-cache-assets' );

// 4. Scheduled events: collector and warmup.
if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
	wp_clear_scheduled_hook( \WeCache\Gc::HOOK );
	wp_clear_scheduled_hook( \WeCache\Preloader::HOOK );
}

// 5. Transients and options this plugin owns.
foreach ( array( 'we_cache_exposure_check', 'we_cache_proxy_check' ) as $we_cache_transient ) {
	if ( function_exists( 'delete_transient' ) ) {
		delete_transient( $we_cache_transient );
	}
}

delete_option( 'we_cache_settings' );

// 6. The `WP_CACHE` line, only when this plugin owns it (G1.4), and the legacy
// wp-config backups an earlier version left in the docroot (T1.1). The order
// matters: removing the line is what proves ownership, so it runs before the
// option that records it is deleted.
\WeCache\Config::remove_wp_cache();
delete_option( \WeCache\Config::ADDED_OPTION );
delete_option( \WeCache\Config::PREVIOUS_OPTION );
delete_option( \WeCache\Server\Settings::OPTION );
delete_option( 'we_cache_rules' );
\WeCache\Config::cleanup_backups();
