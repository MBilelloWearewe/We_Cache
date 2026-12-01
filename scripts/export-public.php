<?php
/**
 * Builds the public GitHub export.
 *
 * The repository holds the plugin, the tests, the internal evidence and the
 * ODD documents. Only part of that is publishable, and what is publishable has
 * to be published as a *clean tree*: no history, no internal evidence, no
 * secrets, no client. So the export is an allow-list copy, not a filtered copy
 * of the repository: a file that is not named here cannot end up in it.
 *
 * Usage:
 *
 *   php scripts/export-public.php <target-dir>
 *
 * What goes in:
 *
 *   plugin/                     the plugin itself, vendor-prefixed/ included
 *   tests/unit/ tests/dropin/   the suites that run without WordPress
 *   tests/fixtures/             their fixtures
 *   tests/support/              the stand-ins tests/bootstrap.php requires
 *   tests/bootstrap.php
 *   scripts/build-plugin.php    the reproducible build
 *   scripts/build-vendor-prefixed.php
 *   scripts/lint-php80.sh
 *   scripts/scan-public.php     the gate
 *   scripts/export-public.php
 *   scripts/build-readme-charts.php   when the charts worker created it
 *   composer.json composer.lock phpunit.xml.dist phpcs.xml.dist phpstan.neon
 *   .wp-env.json CHANGELOG.md LICENSE
 *   .gitignore                  written here: the public one, not the internal one
 *   docs/github/README.md       -> README.md
 *   docs/github/assets/         -> assets/
 *   docs/github/data/           -> docs/data/
 *
 * What never goes in, whatever the allow-list says: `docs/evidence/`,
 * `docs/qa/`, `docs/baseline/`, `odd/`, `PLAN-*.md`, `INFORME-*.md`,
 * `audit-*`, `tests/e2e/`, the `we-cache/` tree at the repository root
 * (`drop-in/` ships: the test bootstrap and phpunit.xml.dist load it, and it
 * must be byte-identical to plugin/drop-in/), `dist/`, `vendor/`, `.secrets/`, `gentle-shell-*.txt` and
 * every `*.zip`. They are asserted absent after the copy.
 *
 * The last step is the gate: `scripts/scan-public.php` runs on the export, and
 * a finding fails the export. A missing `docs/github/README.md` does not fail
 * it: the tree is publishable before the landing page exists, and the script
 * says so.
 *
 * @package WeCache
 */

declare(strict_types=1);

$we_cache_target = isset( $argv[1] ) ? (string) $argv[1] : '';

if ( '' === $we_cache_target ) {
	fwrite( STDERR, "usage: php scripts/export-public.php <target-dir>\n" );
	exit( 2 );
}

$we_cache_root   = str_replace( '\\', '/', dirname( __DIR__ ) );
$we_cache_target = rtrim( str_replace( '\\', '/', $we_cache_target ), '/' );

if ( file_exists( $we_cache_target ) ) {
	if ( ! is_dir( $we_cache_target ) ) {
		fwrite( STDERR, 'export failed: ' . $we_cache_target . " exists and is not a directory\n" );
		exit( 1 );
	}

	$we_cache_existing = array_diff( (array) scandir( $we_cache_target ), array( '.', '..' ) );

	if ( array() !== $we_cache_existing ) {
		fwrite( STDERR, 'export failed: ' . $we_cache_target . " is not empty; use a fresh directory\n" );
		exit( 1 );
	}
}

/**
 * Directories copied whole, relative to the repository root.
 *
 * @var list<string> $we_cache_directories
 */
$we_cache_directories = array(
	'plugin',
	'tests/unit',
	'tests/dropin',
	'tests/fixtures',
	'tests/support',
	'drop-in',
);

/**
 * Files copied as they are, relative to the repository root.
 *
 * @var list<string> $we_cache_files
 */
$we_cache_files = array(
	'tests/bootstrap.php',
	'scripts/build-plugin.php',
	'scripts/build-vendor-prefixed.php',
	'scripts/lint-php80.sh',
	'scripts/scan-public.php',
	'scripts/export-public.php',
	'composer.json',
	'composer.lock',
	'phpunit.xml.dist',
	'phpcs.xml.dist',
	'phpstan.neon',
	'.wp-env.json',
	'CHANGELOG.md',
	'LICENSE',
);

/** Files that are copied only when they exist. */
$we_cache_optional_files = array(
	'scripts/build-readme-charts.php',
);

/**
 * Names that are never copied, wherever they appear inside an allowed tree.
 *
 * `vendor-prefixed/` is not here on purpose: it is runtime code and it ships.
 *
 * @var list<string> $we_cache_skip
 */
$we_cache_skip = array(
	'.git',
	'.secrets',
	'dist',
	'node_modules',
	'vendor',
	'.phpunit.cache',
	'.phpcs.cache',
);

/**
 * Paths that must not exist in the export, even if the allow-list changes.
 *
 * @var list<string> $we_cache_denied
 */
$we_cache_denied = array(
	'.git',
	'.secrets',
	'odd',
	'docs/evidence',
	'docs/qa',
	'docs/baseline',
	'we-cache',
	'tests/e2e',
	'dist',
	'vendor',
);

/** Root-level file patterns that must not exist in the export. */
$we_cache_denied_patterns = array(
	'/^PLAN-.*\.md$/',
	'/^INFORME-.*\.md$/',
	'/^audit-.*$/',
	'/^gentle-shell-.*\.txt$/',
	'/^.*\.zip$/',
);

$we_cache_say = static function ( string $line ): void {
	fwrite( STDOUT, $line . "\n" );
};

/**
 * Copies one file or one tree into the export, honouring the skip list.
 *
 * @param string $source Absolute source path.
 * @param string $target Absolute destination path.
 * @return int Number of files copied.
 */
$we_cache_copy = static function ( string $source, string $target ) use ( &$we_cache_copy, $we_cache_skip ): int {
	if ( is_file( $source ) ) {
		$directory = dirname( $target );

		if ( ! is_dir( $directory ) && ! mkdir( $directory, 0777, true ) && ! is_dir( $directory ) ) {
			throw new RuntimeException( 'could not create ' . $directory );
		}

		if ( ! copy( $source, $target ) ) {
			throw new RuntimeException( 'could not copy ' . $source );
		}

		return 1;
	}

	if ( ! is_dir( $source ) ) {
		return 0;
	}

	if ( ! is_dir( $target ) && ! mkdir( $target, 0777, true ) && ! is_dir( $target ) ) {
		throw new RuntimeException( 'could not create ' . $target );
	}

	$copied  = 0;
	$entries = scandir( $source );

	foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
		if ( '.' === $entry || '..' === $entry ) {
			continue;
		}

		if ( in_array( $entry, $we_cache_skip, true ) ) {
			continue;
		}

		$copied += $we_cache_copy( $source . '/' . $entry, $target . '/' . $entry );
	}

	return $copied;
};

try {
	if ( ! is_dir( $we_cache_target ) && ! mkdir( $we_cache_target, 0777, true ) && ! is_dir( $we_cache_target ) ) {
		throw new RuntimeException( 'could not create ' . $we_cache_target );
	}

	$we_cache_copied = 0;

	foreach ( $we_cache_directories as $we_cache_directory ) {
		$source = $we_cache_root . '/' . $we_cache_directory;

		if ( ! is_dir( $source ) ) {
			throw new RuntimeException( 'missing directory: ' . $we_cache_directory . '/' );
		}

		$we_cache_copied += $we_cache_copy( $source, $we_cache_target . '/' . $we_cache_directory );
	}

	foreach ( $we_cache_files as $we_cache_file ) {
		$source = $we_cache_root . '/' . $we_cache_file;

		if ( ! is_file( $source ) ) {
			throw new RuntimeException( 'missing file: ' . $we_cache_file );
		}

		$we_cache_copied += $we_cache_copy( $source, $we_cache_target . '/' . $we_cache_file );
	}

	foreach ( $we_cache_optional_files as $we_cache_file ) {
		$source = $we_cache_root . '/' . $we_cache_file;

		if ( is_file( $source ) ) {
			$we_cache_copied += $we_cache_copy( $source, $we_cache_target . '/' . $we_cache_file );
		}
	}

	// The public landing: README.md at the root, its assets beside it.
	$we_cache_landing = $we_cache_root . '/docs/github/README.md';

	if ( is_file( $we_cache_landing ) ) {
		$we_cache_readme = (string) file_get_contents( $we_cache_landing );

		// The export moves `docs/github/assets/` to `assets/` and
		// `docs/github/data/` to `docs/data/`, so the relative links have to move
		// with them or the published page shows broken images.
		$we_cache_links = array(
			'docs/github/assets/' => 'assets/',
			'docs/github/data/'   => 'docs/data/',
			'](./data/'           => '](./docs/data/',
			'](data/'             => '](docs/data/',
			'src="data/'          => 'src="docs/data/',
			"src='data/"          => "src='docs/data/",
			// docs/github/README.md links the changelog two levels up; at the root it is a sibling.
			'](../../CHANGELOG.md)' => '](CHANGELOG.md)',
		);

		$we_cache_rewritten = 0;
		$we_cache_readme    = str_replace( array_keys( $we_cache_links ), array_values( $we_cache_links ), $we_cache_readme, $we_cache_rewritten );

		file_put_contents( $we_cache_target . '/README.md', $we_cache_readme );
		++$we_cache_copied;

		$we_cache_say( sprintf( 'landing: README.md from docs/github/README.md (%d link(s) rewritten).', $we_cache_rewritten ) );
	} else {
		$we_cache_say( 'landing: docs/github/README.md is missing — the export has no README.md yet.' );
	}

	foreach ( array( 'assets' => 'docs/github/assets', 'docs/data' => 'docs/github/data' ) as $we_cache_into => $we_cache_from ) {
		$source = $we_cache_root . '/' . $we_cache_from;

		if ( is_dir( $source ) ) {
			$we_cache_copied += $we_cache_copy( $source, $we_cache_target . '/' . $we_cache_into );
		}
	}

	// The public ignore list: the internal one names this workstation's files.
	$we_cache_gitignore = implode(
		"\n",
		array(
			'vendor/',
			'node_modules/',
			'dist/',
			'.phpunit.cache/',
			'.phpcs.cache',
			'*.zip',
			'.secrets/',
			'',
		)
	);

	file_put_contents( $we_cache_target . '/.gitignore', $we_cache_gitignore );
	++$we_cache_copied;

	// Nothing internal may have come along, whatever the allow-list says.
	$we_cache_problems = array();

	foreach ( $we_cache_denied as $we_cache_path ) {
		if ( file_exists( $we_cache_target . '/' . $we_cache_path ) ) {
			$we_cache_problems[] = 'must not be in the export: ' . $we_cache_path;
		}
	}

	$we_cache_entries = (array) scandir( $we_cache_target );

	foreach ( is_array( $we_cache_entries ) ? $we_cache_entries : array() as $we_cache_entry ) {
		if ( '.' === $we_cache_entry || '..' === $we_cache_entry ) {
			continue;
		}

		foreach ( $we_cache_denied_patterns as $we_cache_pattern ) {
			if ( 1 === preg_match( $we_cache_pattern, $we_cache_entry ) ) {
				$we_cache_problems[] = 'must not be in the export: ' . $we_cache_entry;
			}
		}
	}

	if ( array() !== $we_cache_problems ) {
		throw new RuntimeException( implode( "\n  ", array_merge( array( 'the export carries internal material:' ), $we_cache_problems ) ) );
	}

	// The gate. Its output is the evidence, so it is not captured.
	$we_cache_gate = $we_cache_target . '/scripts/scan-public.php';

	if ( ! is_file( $we_cache_gate ) ) {
		throw new RuntimeException( 'the export has no scripts/scan-public.php to run' );
	}

	$we_cache_code = 0;

	passthru( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $we_cache_gate ) . ' ' . escapeshellarg( $we_cache_target ), $we_cache_code );

	if ( 0 !== $we_cache_code ) {
		fwrite( STDERR, 'export failed: the public scan refused ' . $we_cache_target . "\n" );

		exit( 1 );
	}

	$we_cache_say( sprintf( 'export-public: %d files in %s.', $we_cache_copied, $we_cache_target ) );

	exit( 0 );
} catch ( Throwable $we_cache_error ) {
	fwrite( STDERR, 'export failed: ' . $we_cache_error->getMessage() . "\n" );

	exit( 1 );
}
