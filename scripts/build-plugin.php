<?php
/**
 * Builds `dist/we-cache/`: the tree that ships.
 *
 * The plugin has to install from a plain folder copy — no Composer, no Node, no
 * build step on the server — so the build is a copy with a strict allow-list,
 * not a bundler. What goes in is only what runs:
 *
 *   we-cache.php, uninstall.php, autoload.php, README.md,
 *   includes/, src/, vendor-prefixed/, assets/, drop-in/, languages/
 *
 * What never goes in: `tests/`, `docs/`, `scripts/`, `docker/`, the development
 * `vendor/` tree, dotfiles, `.pot` sources beyond the template, and the
 * `dist/` directory itself (which is gitignored).
 *
 * Usage:
 *
 *   php scripts/build-plugin.php            # write dist/we-cache/
 *   php scripts/build-plugin.php --check    # verify the tree without writing
 *   php scripts/build-plugin.php --quiet    # write, print nothing
 *
 * `--check` is the reproducible gate: it rebuilds the tree in a temporary
 * directory, compares it byte for byte with `dist/we-cache/` when that exists,
 * runs `php -l` on every PHP file, and proves that no file requires the
 * Composer `vendor/` autoloader (a shipped file that did would fatal on the
 * server, where `vendor/` does not exist).
 *
 * @package WeCache
 */

declare(strict_types=1);

/**
 * Everything that ships, relative to `plugin/`. Directories are copied whole.
 *
 * @var list<string> $we_cache_allowed
 */
$we_cache_allowed = array(
	'we-cache.php',
	'uninstall.php',
	'autoload.php',
	'README.md',
	'includes',
	'src',
	'vendor-prefixed',
	'assets',
	'drop-in',
	'languages',
);

/** Files and directories that never ship, wherever they appear. */
$we_cache_denied = array(
	'.git',
	'.github',
	'node_modules',
	'vendor',
	'tests',
	'docs',
	'scripts',
	'docker',
	'dist',
	'.phpunit.cache',
	'.phpcs.cache',
);

/**
 * Files that are allowed but not required: a source tree without a generated
 * `.pot` is a valid build, and so is a language folder with only its README.
 *
 * @var list<string> $we_cache_optional
 */
$we_cache_optional = array(
	'languages',
	'README.md',
);

$we_cache_root   = dirname( __DIR__ );
$we_cache_plugin = $we_cache_root . '/plugin';
$we_cache_dist   = $we_cache_root . '/dist/we-cache';

$we_cache_check = in_array( '--check', array_slice( $argv, 1 ), true );
$we_cache_quiet = in_array( '--quiet', array_slice( $argv, 1 ), true );

/**
 * Prints a line unless `--quiet`.
 */
$we_cache_say = static function ( string $line ) use ( $we_cache_quiet ): void {
	if ( ! $we_cache_quiet ) {
		fwrite( STDOUT, $line . "\n" );
	}
};

/**
 * Copies one allowed entry into the target tree.
 *
 * @param string $source Absolute source path.
 * @param string $target Absolute destination path.
 * @return list<string> Relative paths copied.
 */
$we_cache_copy = static function ( string $source, string $target ) use ( &$we_cache_copy, $we_cache_denied ): array {
	$copied = array();

	if ( is_file( $source ) ) {
		$directory = dirname( $target );

		if ( ! is_dir( $directory ) && ! mkdir( $directory, 0777, true ) && ! is_dir( $directory ) ) {
			throw new RuntimeException( 'could not create ' . $directory );
		}

		if ( ! copy( $source, $target ) ) {
			throw new RuntimeException( 'could not copy ' . $source );
		}

		return array( $target );
	}

	if ( ! is_dir( $source ) ) {
		return $copied;
	}

	$entries = scandir( $source );

	foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
		if ( '.' === $entry || '..' === $entry ) {
			continue;
		}

		if ( in_array( $entry, $we_cache_denied, true ) ) {
			continue;
		}

		// Dotfiles are development artifacts (`.DS_Store`, `.phpcs.cache`), never code.
		if ( str_starts_with( $entry, '.' ) ) {
			continue;
		}

		$copied = array_merge( $copied, $we_cache_copy( $source . '/' . $entry, $target . '/' . $entry ) );
	}

	return $copied;
};

/**
 * Removes a directory tree. Only ever called on the temporary build directory
 * and on `dist/we-cache/`, which this script owns.
 */
$we_cache_remove = static function ( string $directory ) use ( &$we_cache_remove ): void {
	if ( ! is_dir( $directory ) ) {
		return;
	}

	$entries = scandir( $directory );

	foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
		if ( '.' === $entry || '..' === $entry ) {
			continue;
		}

		$path = $directory . '/' . $entry;

		if ( is_dir( $path ) && ! is_link( $path ) ) {
			$we_cache_remove( $path );
			continue;
		}

		unlink( $path );
	}

	rmdir( $directory );
};

/**
 * Builds the ship tree into a target directory and returns the copied files.
 *
 * @param string $target Absolute destination directory.
 * @return list<string> Absolute paths written.
 */
$we_cache_build = static function ( string $target ) use ( $we_cache_plugin, $we_cache_allowed, $we_cache_optional, $we_cache_copy ): array {
	$written = array();

	foreach ( $we_cache_allowed as $entry ) {
		$source = $we_cache_plugin . '/' . $entry;

		if ( ! file_exists( $source ) ) {
			if ( in_array( $entry, $we_cache_optional, true ) ) {
				continue;
			}

			throw new RuntimeException( 'missing runtime file: plugin/' . $entry );
		}

		$written = array_merge( $written, $we_cache_copy( $source, $target . '/' . $entry ) );
	}

	sort( $written );

	return $written;
};

/**
 * Every PHP file under a directory.
 *
 * @param string $directory Absolute path.
 * @return list<string>
 */
$we_cache_php_files = static function ( string $directory ) use ( &$we_cache_php_files ): array {
	$files   = array();
	$entries = scandir( $directory );

	foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
		if ( '.' === $entry || '..' === $entry ) {
			continue;
		}

		$path = $directory . '/' . $entry;

		if ( is_dir( $path ) ) {
			$files = array_merge( $files, $we_cache_php_files( $path ) );
			continue;
		}

		if ( str_ends_with( $entry, '.php' ) ) {
			$files[] = $path;
		}
	}

	sort( $files );

	return $files;
};

/**
 * Compares two trees: same relative files, same bytes.
 *
 * @param string $expected Reference tree.
 * @param string $actual   Tree under test.
 * @return list<string> Differences, empty when identical.
 */
$we_cache_diff = static function ( string $expected, string $actual ) use ( $we_cache_php_files ): array {
	$problems = array();
	$left     = array();
	$right    = array();

	$walk = static function ( string $base ) use ( &$walk ): array {
		$found   = array();
		$entries = scandir( $base );

		foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}

			$path = $base . '/' . $entry;

			if ( is_dir( $path ) ) {
				foreach ( $walk( $path ) as $relative ) {
					$found[] = $entry . '/' . $relative;
				}

				continue;
			}

			$found[] = $entry;
		}

		return $found;
	};

	foreach ( $walk( $expected ) as $relative ) {
		$left[ $relative ] = (string) md5_file( $expected . '/' . $relative );
	}

	foreach ( $walk( $actual ) as $relative ) {
		$right[ $relative ] = (string) md5_file( $actual . '/' . $relative );
	}

	foreach ( $left as $relative => $hash ) {
		if ( ! array_key_exists( $relative, $right ) ) {
			$problems[] = 'missing from dist: ' . $relative;
			continue;
		}

		if ( $right[ $relative ] !== $hash ) {
			$problems[] = 'differs from dist: ' . $relative;
		}
	}

	foreach ( array_keys( $right ) as $relative ) {
		if ( ! array_key_exists( $relative, $left ) ) {
			$problems[] = 'not built any more: ' . $relative;
		}
	}

	return $problems;
};

try {
	// The temporary tree lives in the system temp directory, never in the repo: a
	// build that leaves scratch behind is not reproducible, it is dirty.
	$we_cache_scratch = rtrim( sys_get_temp_dir(), '/\\' ) . '/we-cache-build-' . bin2hex( random_bytes( 6 ) );
	$we_cache_shipped = $we_cache_scratch . '/we-cache';

	if ( ! mkdir( $we_cache_shipped, 0777, true ) && ! is_dir( $we_cache_shipped ) ) {
		throw new RuntimeException( 'could not create ' . $we_cache_shipped );
	}

	$we_cache_written = $we_cache_build( $we_cache_shipped );

	$we_cache_php = $we_cache_php_files( $we_cache_shipped );

	// 1. Every shipped PHP file has to parse under the PHP that runs the plugin.
	$we_cache_failed = array();

	foreach ( $we_cache_php as $we_cache_file ) {
		$output = array();
		$code   = 0;

		exec( escapeshellarg( PHP_BINARY ) . ' -l ' . escapeshellarg( $we_cache_file ) . ' 2>&1', $output, $code );

		if ( 0 !== $code ) {
			$we_cache_failed[] = implode( "\n", $output );
		}
	}

	if ( array() !== $we_cache_failed ) {
		throw new RuntimeException( "php -l failed on the shipped tree:\n" . implode( "\n", $we_cache_failed ) );
	}

	// 2. Nothing shipped may depend on the development `vendor/` autoloader.
	$we_cache_bad_requires = array();

	foreach ( $we_cache_php as $we_cache_file ) {
		$source = (string) file_get_contents( $we_cache_file );

		if ( 1 === preg_match( '#(?:require|include)(?:_once)?[^;]*?[\'"](?:\.\./)*vendor/autoload\.php[\'"]#', $source ) ) {
			$we_cache_bad_requires[] = str_replace( $we_cache_shipped . '/', '', $we_cache_file );
		}
	}

	if ( array() !== $we_cache_bad_requires ) {
		throw new RuntimeException( "these files would need Composer's vendor/ at runtime:\n  " . implode( "\n  ", $we_cache_bad_requires ) );
	}

	// 3. Nothing that is not runtime may have been copied.
	foreach ( array( 'tests', 'docs', 'scripts', 'docker', 'vendor', 'node_modules' ) as $we_cache_forbidden ) {
		if ( file_exists( $we_cache_shipped . '/' . $we_cache_forbidden ) ) {
			throw new RuntimeException( 'the build must not contain ' . $we_cache_forbidden . '/' );
		}
	}

	if ( $we_cache_check ) {
		$we_cache_problems = array();

		if ( is_dir( $we_cache_dist ) ) {
			$we_cache_problems = $we_cache_diff( $we_cache_shipped, $we_cache_dist );
		} else {
			$we_cache_problems[] = 'dist/we-cache/ does not exist: run `php scripts/build-plugin.php`';
		}

		if ( array() !== $we_cache_problems ) {
			$we_cache_say( 'dist/we-cache/ is not reproducible:' );

			foreach ( $we_cache_problems as $we_cache_problem ) {
				$we_cache_say( '  ' . $we_cache_problem );
			}

			$we_cache_remove( $we_cache_scratch );

			exit( 1 );
		}

		$we_cache_say( sprintf( 'dist/we-cache/ is reproducible (%d files, %d PHP, php -l clean, no vendor dependency).', count( $we_cache_written ), count( $we_cache_php ) ) );

		$we_cache_remove( $we_cache_scratch );

		exit( 0 );
	}

	$we_cache_remove( $we_cache_dist );

	if ( ! mkdir( $we_cache_dist, 0777, true ) && ! is_dir( $we_cache_dist ) ) {
		throw new RuntimeException( 'could not create ' . $we_cache_dist );
	}

	$we_cache_build( $we_cache_dist );

	$we_cache_remove( $we_cache_scratch );

	$we_cache_say( sprintf( 'built dist/we-cache/ (%d files, %d PHP, php -l clean, no vendor dependency).', count( $we_cache_written ), count( $we_cache_php ) ) );

	exit( 0 );
} catch ( Throwable $we_cache_error ) {
	fwrite( STDERR, 'build failed: ' . $we_cache_error->getMessage() . "\n" );

	exit( 1 );
}
