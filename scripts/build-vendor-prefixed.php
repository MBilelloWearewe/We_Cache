<?php
/**
 * Builds `plugin/vendor-prefixed/`: the runtime copy of matthiasmullie/minify
 * and its only dependency, matthiasmullie/path-converter, namespaced under
 * `WeCache\Vendor\` so the plugin can ship a minifier without Composer at
 * runtime and without colliding with another plugin that loads the original
 * classes (two copies of `MatthiasMullie\Minify\CSS` would be a fatal
 * redeclaration).
 *
 * Usage:
 *
 *   php scripts/build-vendor-prefixed.php           # write the tree
 *   php scripts/build-vendor-prefixed.php --check    # verify it is in sync
 *   php scripts/build-vendor-prefixed.php --quiet    # write, print nothing
 *
 * `--check` exits 1 when the committed tree differs from what this script
 * would generate, which is what the test suite runs: the vendored copy can
 * never drift from `vendor/` without a red test.
 *
 * The translation is deliberately mechanical and total:
 *
 * 1. Copy `src/**\/*.php` of both packages, prefixing every `MatthiasMullie\`
 *    reference — namespace declarations, `use` statements, docblocks and the
 *    one string literal that names a class (`JS::__construct` calls the parent
 *    through `'\\MatthiasMullie\\Minify\\\\Minify'`). Anything unprefixed left
 *    behind is a build error, not a review note.
 * 2. Ship the sources with the `.inc` extension. The project lints and analyses
 *    `*.php` only, and pushing third-party code through WordPress-Extra and
 *    PHPStan level 6 means rewriting it; `.inc` keeps the copy byte-for-byte
 *    upstream (apart from the prefix) and lets the project's own rules apply to
 *    the project's own code. The generated `autoload.php` requires them
 *    explicitly, and `manifest.json` pins every byte.
 * 3. Copy the runtime data files `JS` reads (`data/js/*.txt`) and both LICENSE
 *    files: MIT requires the notice to travel with the code.
 * 4. Write `autoload.php` (a 30-line PSR-4 autoloader, no Composer) and
 *    `manifest.json` (versions, licences, sha256 per file).
 *
 * What is *not* copied: `bin/`, the packages' own `composer.json` and tests.
 * The plugin only uses `CSS::execute()` and `JS::execute()`.
 *
 * Requirements: PHP >= 8.0 and a `composer install` (the sources are read from
 * `vendor/`). It writes only inside `plugin/vendor-prefixed/`.
 *
 * @package WeCache\Scripts
 */

declare(strict_types=1);

// phpcs:disable WordPress.Security.EscapeOutput, WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions -- A build script run by a developer, never by WordPress: its output is a terminal, it reads and writes files with plain PHP on purpose (wp_remote_get()/WP_Filesystem() would need a booted WordPress), and it deletes only the files it generated.

const WE_CACHE_VENDOR_PREFIX = 'WeCache\\Vendor\\';

const WE_CACHE_VENDOR_EXTENSION = '.inc';

/**
 * One entry per vendored package: where it lives, where it goes and what to copy.
 *
 * @return array<string, array{package: string, target: string, php: string, data: string, license: string}>
 */
function we_cache_vendored_packages(): array {
	return array(
		'matthiasmullie/minify'         => array(
			'package' => 'matthiasmullie/minify',
			'target'  => 'matthiasmullie/minify',
			'php'     => 'src',
			'data'    => 'data',
			'license' => 'LICENSE',
		),
		'matthiasmullie/path-converter' => array(
			'package' => 'matthiasmullie/path-converter',
			'target'  => 'matthiasmullie/path-converter',
			'php'     => 'src',
			'data'    => '',
			'license' => 'LICENSE',
		),
	);
}

/**
 * Prefixes every reference to the original namespace.
 *
 * Both spellings have to be handled, and in this order: an escaped literal
 * (`MatthiasMullie\\Minify`) would otherwise match the single-backslash rule
 * twice and come out as `WeCache\Vendor\WeCache\Vendor\…`.
 *
 * @param string $source Original PHP source.
 *
 * @throws \RuntimeException When an unprefixed reference survives.
 */
function we_cache_prefix_source( string $source ): string {
	$namespace_marker = '@@WE_CACHE_NS@@';
	$literal_marker   = '@@WE_CACHE_LITERAL@@';

	// `MatthiasMullie\\` inside a string literal, then `MatthiasMullie\` in code.
	$source = str_replace( 'MatthiasMullie\\\\', $literal_marker, $source );
	$source = str_replace( 'MatthiasMullie\\', $namespace_marker, $source );

	$source = str_replace( $literal_marker, 'WeCache\\\\Vendor\\\\MatthiasMullie\\\\', $source );
	$source = str_replace( $namespace_marker, 'WeCache\\Vendor\\MatthiasMullie\\', $source );

	// Every surviving `MatthiasMullie` has to sit inside a prefixed name, in one
	// of the two spellings. Counting is robust where a lookbehind is not.
	$single = substr_count( $source, 'WeCache\\Vendor\\MatthiasMullie' );
	$double = substr_count( $source, 'WeCache\\\\Vendor\\\\MatthiasMullie' );

	if ( substr_count( $source, 'MatthiasMullie' ) !== $single + $double ) {
		throw new \RuntimeException( 'Unprefixed MatthiasMullie reference left in the prefixed copy.' );
	}

	return $source;
}

/**
 * Relative paths (below the target directory) and their generated contents.
 *
 * @param string $root Repository root.
 *
 * @return array<string, string>
 */
function we_cache_build_tree( string $root ): array {
	$tree     = array();
	$manifest = array(
		'generated_by' => 'scripts/build-vendor-prefixed.php',
		'prefix'       => WE_CACHE_VENDOR_PREFIX,
		'extension'    => WE_CACHE_VENDOR_EXTENSION,
		'packages'     => array(),
		'files'        => array(),
	);

	foreach ( we_cache_vendored_packages() as $id => $package ) {
		$source = $root . '/vendor/' . $id;

		if ( ! is_dir( $source ) ) {
			throw new \RuntimeException( 'Missing vendor package: ' . $id . '. Run `composer install` first.' );
		}

		$manifest['packages'][ $id ] = array(
			'version' => we_cache_package_version( $root, $id ),
			'license' => we_cache_package_license( $source ),
			'source'  => 'vendor/' . $id,
			'target'  => $package['target'],
		);

		foreach ( we_cache_php_files( $source . '/' . $package['php'] ) as $relative ) {
			$body = (string) file_get_contents( $source . '/' . $package['php'] . '/' . $relative );
			$path = $package['target'] . '/' . $package['php'] . '/' . preg_replace( '/\.php$/', WE_CACHE_VENDOR_EXTENSION, $relative );

			$tree[ $path ] = we_cache_prefix_source( $body );
		}

		if ( '' !== $package['data'] && is_dir( $source . '/' . $package['data'] ) ) {
			foreach ( we_cache_data_files( $source . '/' . $package['data'] ) as $relative ) {
				$tree[ $package['target'] . '/' . $package['data'] . '/' . $relative ] = (string) file_get_contents( $source . '/' . $package['data'] . '/' . $relative );
			}
		}

		$license = (string) file_get_contents( $source . '/' . $package['license'] );

		$tree[ 'licenses/' . str_replace( '/', '-', $id ) . '-LICENSE' ] = $license;
		$manifest['packages'][ $id ]['notice']                           = we_cache_license_notice( $license );
	}

	$tree['autoload.php'] = we_cache_autoload_source();

	ksort( $tree );

	foreach ( $tree as $path => $contents ) {
		$manifest['files'][ $path ] = hash( 'sha256', $contents );
	}

	$tree['manifest.json'] = we_cache_json( $manifest );

	return $tree;
}

/**
 * Every PHP file below a directory, as a path relative to it, sorted.
 *
 * @param string $directory Directory to scan.
 *
 * @return list<string>
 */
function we_cache_php_files( string $directory ): array {
	$files = array();

	$iterator = new \RecursiveIteratorIterator(
		new \RecursiveDirectoryIterator( $directory, \FilesystemIterator::SKIP_DOTS )
	);

	foreach ( $iterator as $file ) {
		if ( ! $file instanceof \SplFileInfo || ! $file->isFile() || 'php' !== strtolower( $file->getExtension() ) ) {
			continue;
		}

		$files[] = str_replace( '\\', '/', substr( $file->getPathname(), strlen( rtrim( $directory, '/\\' ) ) + 1 ) );
	}

	sort( $files );

	return $files;
}

/**
 * Every data file below a directory, as a path relative to it, sorted.
 *
 * @param string $directory Directory to scan.
 *
 * @return list<string>
 */
function we_cache_data_files( string $directory ): array {
	$files = array();

	$iterator = new \RecursiveIteratorIterator(
		new \RecursiveDirectoryIterator( $directory, \FilesystemIterator::SKIP_DOTS )
	);

	foreach ( $iterator as $file ) {
		if ( ! $file instanceof \SplFileInfo || ! $file->isFile() ) {
			continue;
		}

		$files[] = str_replace( '\\', '/', substr( $file->getPathname(), strlen( rtrim( $directory, '/\\' ) ) + 1 ) );
	}

	sort( $files );

	return $files;
}

/**
 * Installed version of a Composer package, or `unknown`.
 *
 * @param string $root Repository root.
 * @param string $id   Package name.
 */
function we_cache_package_version( string $root, string $id ): string {
	$installed = $root . '/vendor/composer/installed.json';

	if ( ! is_file( $installed ) ) {
		return 'unknown';
	}

	$decoded = json_decode( (string) file_get_contents( $installed ), true );

	if ( ! is_array( $decoded ) || ! isset( $decoded['packages'] ) || ! is_array( $decoded['packages'] ) ) {
		return 'unknown';
	}

	foreach ( $decoded['packages'] as $package ) {
		if ( is_array( $package ) && isset( $package['name'] ) && $id === $package['name'] ) {
			return isset( $package['version'] ) && is_string( $package['version'] ) ? $package['version'] : 'unknown';
		}
	}

	return 'unknown';
}

/**
 * SPDX-ish licence identifier declared by the package.
 *
 * @param string $package_dir Package directory inside vendor/.
 */
function we_cache_package_license( string $package_dir ): string {
	$composer = $package_dir . '/composer.json';

	if ( ! is_file( $composer ) ) {
		return 'unknown';
	}

	$decoded = json_decode( (string) file_get_contents( $composer ), true );

	if ( ! is_array( $decoded ) || ! isset( $decoded['license'] ) ) {
		return 'unknown';
	}

	$license = $decoded['license'];

	if ( is_array( $license ) ) {
		return implode( ' OR ', array_map( 'strval', $license ) );
	}

	return is_string( $license ) ? $license : 'unknown';
}

/**
 * First non-empty line of a licence file, for the manifest.
 *
 * @param string $license Licence contents.
 */
function we_cache_license_notice( string $license ): string {
	foreach ( explode( "\n", $license ) as $line ) {
		$line = trim( $line );

		if ( '' !== $line ) {
			return $line;
		}
	}

	return '';
}

/**
 * The autoloader shipped next to the prefixed copy.
 *
 * Deliberately tiny and defensive: no Composer, no reflection, no directory
 * scan. A class that is not one of the two prefixed namespaces is ignored.
 */
function we_cache_autoload_source(): string {
	return <<<'PHP'
<?php
/**
 * Autoloader for the namespace-prefixed copy of matthiasmullie/minify and
 * matthiasmullie/path-converter.
 *
 * Generated by scripts/build-vendor-prefixed.php — do not edit. The sources are
 * shipped as `.inc` files so the project's linters (which analyse `*.php` only)
 * keep applying to the project's own code; this file is the only entry point and
 * it requires them explicitly.
 *
 * The prefix is `WeCache\Vendor\`, so a plugin that loads the original
 * `MatthiasMullie\Minify\CSS` keeps its own copy and nothing collides.
 *
 * @package WeCache\Vendor
 */

declare(strict_types=1);


if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'we_cache_vendor_prefixed_autoload' ) ) {
	/**
	 * Maps a prefixed class name to its file and loads it.
	 *
	 * @param string $class_name Fully qualified class name.
	 */
	function we_cache_vendor_prefixed_autoload( $class_name ): void {
		static $prefixes = null;

		if ( null === $prefixes ) {
			$prefixes = array(
				'WeCache\\Vendor\\MatthiasMullie\\Minify\\'        => __DIR__ . '/matthiasmullie/minify/src/',
				'WeCache\\Vendor\\MatthiasMullie\\PathConverter\\' => __DIR__ . '/matthiasmullie/path-converter/src/',
			);
		}

		foreach ( $prefixes as $prefix => $directory ) {
			if ( 0 !== strpos( $class_name, $prefix ) ) {
				continue;
			}

			$relative = substr( $class_name, strlen( $prefix ) );
			$file     = $directory . str_replace( '\\', '/', $relative ) . '.inc';

			if ( is_file( $file ) ) {
				require_once $file;
			}

			return;
		}
	}

	spl_autoload_register( 'we_cache_vendor_prefixed_autoload' );
}

PHP;
}

/**
 * Deterministic JSON: pretty printed, unescaped slashes, trailing newline.
 *
 * @param array<string, mixed> $data Data to encode.
 *
 * @throws \RuntimeException When the data cannot be encoded.
 */
function we_cache_json( array $data ): string {
	$json = json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

	if ( ! is_string( $json ) ) {
		throw new \RuntimeException( 'Could not encode the manifest: ' . json_last_error_msg() );
	}

	return $json . "\n";
}

/**
 * Recursive delete of a generated tree (only ever the target directory).
 *
 * @param string $path Directory to remove.
 */
function we_cache_remove_tree( string $path ): void {
	if ( is_link( $path ) || is_file( $path ) ) {
		unlink( $path );

		return;
	}

	if ( ! is_dir( $path ) ) {
		return;
	}

	$entries = scandir( $path );

	foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
		if ( '.' === $entry || '..' === $entry ) {
			continue;
		}

		we_cache_remove_tree( rtrim( $path, '/\\' ) . '/' . $entry );
	}

	rmdir( $path );
}

/**
 * Writes the tree, replacing stale generated files.
 *
 * @param string                $target Absolute target directory.
 * @param array<string, string> $tree   Relative path => contents.
 *
 * @return list<string> Paths that changed.
 */
function we_cache_write_tree( string $target, array $tree ): array {
	$changed = array();

	foreach ( $tree as $relative => $contents ) {
		$file = $target . '/' . $relative;

		if ( is_file( $file ) && hash_file( 'sha256', $file ) === hash( 'sha256', $contents ) ) {
			continue;
		}

		$directory = dirname( $file );

		if ( ! is_dir( $directory ) && ! mkdir( $directory, 0755, true ) && ! is_dir( $directory ) ) {
			throw new \RuntimeException( 'Could not create ' . $directory );
		}

		if ( false === file_put_contents( $file, $contents ) ) {
			throw new \RuntimeException( 'Could not write ' . $file );
		}

		$changed[] = $relative;
	}

	// Anything generated by an earlier run that no longer exists upstream.
	$existing = is_dir( $target ) ? we_cache_data_files( $target ) : array();

	foreach ( $existing as $relative ) {
		if ( 'README.md' === $relative || isset( $tree[ $relative ] ) ) {
			continue;
		}

		unlink( $target . '/' . $relative );
		$changed[] = '-' . $relative;
	}

	return $changed;
}

/**
 * Compares the tree on disk with the generated one.
 *
 * @param string                $target Absolute target directory.
 * @param array<string, string> $tree   Relative path => contents.
 *
 * @return list<string> Differences, empty when in sync.
 */
function we_cache_diff_tree( string $target, array $tree ): array {
	$problems = array();

	foreach ( $tree as $relative => $contents ) {
		$file = $target . '/' . $relative;

		if ( ! is_file( $file ) ) {
			$problems[] = 'missing: ' . $relative;

			continue;
		}

		if ( hash_file( 'sha256', $file ) !== hash( 'sha256', $contents ) ) {
			$problems[] = 'differs: ' . $relative;
		}
	}

	$existing = is_dir( $target ) ? we_cache_data_files( $target ) : array();

	foreach ( $existing as $relative ) {
		if ( 'README.md' === $relative || isset( $tree[ $relative ] ) ) {
			continue;
		}

		$problems[] = 'unexpected: ' . $relative;
	}

	return $problems;
}

// ---------------------------------------------------------------- entry point

$we_cache_arguments = array_slice( $argv ?? array(), 1 );
$we_cache_check     = in_array( '--check', $we_cache_arguments, true );
$we_cache_quiet     = in_array( '--quiet', $we_cache_arguments, true );
$we_cache_root      = dirname( __DIR__ );
$we_cache_target    = $we_cache_root . '/plugin/vendor-prefixed';

try {
	$we_cache_tree = we_cache_build_tree( $we_cache_root );

	if ( $we_cache_check ) {
		$we_cache_problems = we_cache_diff_tree( $we_cache_target, $we_cache_tree );

		if ( array() !== $we_cache_problems ) {
			fwrite( STDERR, "plugin/vendor-prefixed/ is out of sync with vendor/:\n" );

			foreach ( $we_cache_problems as $we_cache_problem ) {
				fwrite( STDERR, '  ' . $we_cache_problem . "\n" );
			}

			fwrite( STDERR, "\nRun: php scripts/build-vendor-prefixed.php\n" );
			exit( 1 );
		}

		if ( ! $we_cache_quiet ) {
			fwrite( STDOUT, 'plugin/vendor-prefixed/ is in sync (' . count( $we_cache_tree ) . " files).\n" );
		}

		exit( 0 );
	}

	$we_cache_changed = we_cache_write_tree( $we_cache_target, $we_cache_tree );

	if ( ! $we_cache_quiet ) {
		fwrite( STDOUT, 'plugin/vendor-prefixed/: ' . count( $we_cache_tree ) . ' files, ' . count( $we_cache_changed ) . " written or removed.\n" );

		foreach ( $we_cache_changed as $we_cache_entry ) {
			fwrite( STDOUT, '  ' . $we_cache_entry . "\n" );
		}
	}
} catch ( \Throwable $we_cache_error ) {
	fwrite( STDERR, 'build-vendor-prefixed: ' . $we_cache_error->getMessage() . "\n" );
	exit( 1 );
}
