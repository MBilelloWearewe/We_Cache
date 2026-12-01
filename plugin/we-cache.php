<?php
/**
 * Plugin Name:       We Cache
 * Plugin URI:        https://github.com/MBilelloWearewe/We_Cache
 * Description:       Cache de página y optimizaciones de rendimiento para Core Web Vitals, sin CDN ni servicios externos.
 * Version:           1.0.1
 * Requires at least: 6.4
 * Requires PHP:      8.0
 * Author:            WeareWe
 * Author URI:        https://wearewe.one/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       we-cache
 *
 * We Cache — Copyright (C) 2026 WeareWe
 *
 * This program is free software; you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the Free
 * Software Foundation, either version 2 of the License, or any later version.
 *
 * @package WeCache
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WE_CACHE_VERSION', '1.0.1' );
define( 'WE_CACHE_FILE', __FILE__ );
define( 'WE_CACHE_DIR', plugin_dir_path( __FILE__ ) );
define( 'WE_CACHE_URL', plugin_dir_url( __FILE__ ) );

/*
 * G9: the plugin runs from a plain directory copy of the ZIP. There is no
 * Composer autoloader on the server (`vendor/` is a development tree and is
 * never shipped), so the PSR-4 map of `WeCache\` and the prefixed runtime
 * library are registered before anything else is loaded. The same file is used
 * by `uninstall.php`.
 */
require_once __DIR__ . '/autoload.php';

require_once WE_CACHE_DIR . 'includes/class-paths.php';
require_once WE_CACHE_DIR . 'includes/class-diagnostics.php';
require_once WE_CACHE_DIR . 'includes/class-dropin.php';
require_once WE_CACHE_DIR . 'includes/class-runtimeconfig.php';
require_once WE_CACHE_DIR . 'includes/class-options.php';
require_once WE_CACHE_DIR . 'includes/class-engine.php';
require_once WE_CACHE_DIR . 'includes/class-gc.php';
require_once WE_CACHE_DIR . 'includes/class-upgrade.php';
require_once WE_CACHE_DIR . 'includes/class-guard.php';
require_once WE_CACHE_DIR . 'includes/class-log.php';
require_once WE_CACHE_DIR . 'includes/class-stats.php';
require_once WE_CACHE_DIR . 'includes/class-hosting-caches.php';
require_once WE_CACHE_DIR . 'includes/class-purge.php';
require_once WE_CACHE_DIR . 'includes/class-preloader.php';
require_once WE_CACHE_DIR . 'includes/class-config.php';
require_once WE_CACHE_DIR . 'includes/class-html.php';
require_once WE_CACHE_DIR . 'includes/class-server.php';
require_once WE_CACHE_DIR . 'includes/class-adminstorage.php';
require_once WE_CACHE_DIR . 'includes/class-admin.php';
require_once WE_CACHE_DIR . 'includes/class-cli.php';
require_once WE_CACHE_DIR . 'includes/class-plugin.php';

register_activation_hook( __FILE__, array( \WeCache\Plugin::class, 'activate' ) );

// G1.4: without this, deactivating the plugin leaves the drop-in serving cached
// HTML with no plugin behind it.
register_deactivation_hook( __FILE__, array( \WeCache\Plugin::class, 'deactivate' ) );

// G2.8: the commands exist only when WP-CLI is what loaded WordPress.
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	\WeCache\Cli::register();
}

\WeCache\Plugin::boot();
