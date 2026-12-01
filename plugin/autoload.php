<?php
/**
 * Class loading for a plugin that runs from a plain directory copy.
 *
 * There is no Composer autoloader on the server: `vendor/` is a development tree
 * and never ships. This file is what both entry points require — `we-cache.php`
 * on every request and `uninstall.php` on uninstall — so the PSR-4 map of
 * `WeCache\` and the prefixed runtime library exist in exactly one place.
 *
 * `WeCache\Vendor\` is deliberately left to the prefixed library's own loader:
 * `src/` is the plugin's map, `vendor-prefixed/` is somebody else's code with a
 * namespace prefix, and mixing them would make an upgrade of either one a
 * merge.
 *
 * @package WeCache
 */

declare(strict_types=1);

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'WeCache\\';

		if ( ! str_starts_with( $class_name, $prefix ) || str_starts_with( $class_name, 'WeCache\\Vendor\\' ) ) {
			return;
		}

		$relative = substr( $class_name, strlen( $prefix ) );
		$file     = __DIR__ . '/src/' . str_replace( '\\', '/', $relative ) . '.php';

		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
);

if ( is_file( __DIR__ . '/vendor-prefixed/autoload.php' ) ) {
	require_once __DIR__ . '/vendor-prefixed/autoload.php';
}
