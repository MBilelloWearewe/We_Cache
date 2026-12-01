<?php
/**
 * PHPUnit bootstrap.
 *
 * The suites never touch a real WordPress install: the plugin files only need
 * ABSPATH to exist, and the drop-in suite builds its own cache root inside a
 * temporary directory (tests/dropin/DropInHarness.php).
 *
 * Unit tests that need WordPress core classes without booting WordPress (the
 * HTML API used by the optimizer, for example) call:
 *
 *   we_cache_tests_load_html_api();
 *
 * and get `WP_HTML_Tag_Processor`, `WP_HTML_Processor` and their value classes
 * loaded from the core sources installed by `roots/wordpress-no-content`, plus
 * the two things core only defines elsewhere and the API cannot work without:
 *
 * - the HTML5 named character reference table (`html5-named-character-
 *   references.php`), which `WP_HTML_Decoder` reads from a global that
 *   `wp-settings.php` fills in. Without it, `get_attribute()` is fatal on any
 *   value with a named entity (`&amp;`, `&quot;`: Divi's multi-view JSON).
 * - `esc_url()`, which `set_attribute()` runs every URL attribute through and
 *   which lives in `formatting.php` (tests/support/wp-functions.php).
 *
 * Both are loaded here, once, so no module or test has to carry its own copy.
 *
 * No database, no `wp-settings.php`, no constants beyond ABSPATH.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

$we_cache_autoload = dirname( __DIR__ ) . '/vendor/autoload.php';

if ( ! is_file( $we_cache_autoload ) ) {
	fwrite( STDERR, "vendor/autoload.php missing: run `composer install` first.\n" );
	exit( 1 );
}

require_once $we_cache_autoload;

// Patchwork (which is what lets Brain Monkey redefine functions) has to be the
// first thing loaded: a function defined by a file included before Patchwork is
// active can never be mocked afterwards. The core support files loaded below
// define apply_filters(), plugin_dir_path() and friends, and unit tests must
// still be able to stub those.
$we_cache_patchwork = dirname( __DIR__ ) . '/vendor/brain/monkey/inc/patchwork-loader.php';

if ( is_file( $we_cache_patchwork ) ) {
	require_once $we_cache_patchwork;
}

// The stand-ins for the two core functions nothing else can provide are loaded
// here, eagerly, and not on first use. Reason: when a test starts mocking a
// function that does not exist yet, Brain Monkey declares a throwing stub for
// it (`MissingFunctionExpectations`) and its tearDown restores *that* stub, so a
// `function_exists()` guard in a file loaded later would never declare the real
// one. tests/unit/Admin mocks `esc_url` before any HTML API test runs, and the
// media tests call it through `set_attribute()`.
require_once __DIR__ . '/support/wp-functions.php';
require_once __DIR__ . '/support/response-headers.php';

if ( ! defined( 'ABSPATH' ) ) {
	// Anything that tries to write under ABSPATH lands in the system temp
	// directory, never in a site.
	define( 'ABSPATH', sys_get_temp_dir() . '/we-cache-tests-abspath/' );
}

if ( ! defined( 'WE_CACHE_TESTS_DIR' ) ) {
	define( 'WE_CACHE_TESTS_DIR', __DIR__ );
}

if ( ! defined( 'WE_CACHE_PLUGIN_DIR' ) ) {
	define( 'WE_CACHE_PLUGIN_DIR', dirname( __DIR__ ) . '/plugin/' );
}

if ( ! defined( 'WE_CACHE_DROPIN_FILE' ) ) {
	define( 'WE_CACHE_DROPIN_FILE', dirname( __DIR__ ) . '/drop-in/advanced-cache.php' );
}

if ( ! defined( 'WE_CACHE_PHP_BINARY' ) ) {
	// The drop-in suite spawns PHP: same interpreter that runs PHPUnit.
	define( 'WE_CACHE_PHP_BINARY', PHP_BINARY );
}

if ( ! function_exists( 'we_cache_tests_core_dir' ) ) {
	/**
	 * Absolute path of the WordPress core sources shipped by composer.
	 *
	 * Resolved through Composer's runtime API when it is available, so a
	 * `vendor-dir` override or a global install still works, and falls back to
	 * the default install path.
	 *
	 * @throws \RuntimeException When `roots/wordpress-no-content` is not installed.
	 */
	function we_cache_tests_core_dir(): string {
		static $dir = null;

		if ( null !== $dir ) {
			return $dir;
		}

		$candidates = array();

		if ( class_exists( \Composer\InstalledVersions::class ) && \Composer\InstalledVersions::isInstalled( 'roots/wordpress-no-content' ) ) {
			$install = \Composer\InstalledVersions::getInstallPath( 'roots/wordpress-no-content' );

			if ( is_string( $install ) && '' !== $install ) {
				$candidates[] = $install;
			}
		}

		$candidates[] = dirname( __DIR__ ) . '/vendor/roots/wordpress-no-content';

		foreach ( $candidates as $candidate ) {
			if ( is_dir( $candidate . '/wp-includes/html-api' ) ) {
				$dir = rtrim( str_replace( '\\', '/', $candidate ), '/' );

				return $dir;
			}
		}

		throw new \RuntimeException( 'WordPress core sources are missing: run `composer install` (roots/wordpress-no-content).' );
	}
}

if ( ! function_exists( 'we_cache_tests_load_html_entities' ) ) {
	/**
	 * Loads the HTML5 named character reference table the HTML API decodes with.
	 *
	 * `WP_HTML_Decoder` reads `global $html5_named_character_references`, which
	 * WordPress core fills in from `wp-settings.php`. Numeric references
	 * (`&#038;`, what WordPress prints) decode without it; a named one (`&amp;`,
	 * `&quot;`, an accented `title`) is a fatal error. Every suite that touches
	 * real markup needs this, so it lives here instead of in a module harness.
	 *
	 * Idempotent, and free when the table is already global (a test that booted
	 * part of core, or an earlier call to this function or to the API loader).
	 */
	function we_cache_tests_load_html_entities(): void {
		static $loaded = false;

		if ( $loaded || isset( $GLOBALS['html5_named_character_references'] ) ) {
			$loaded = true;

			return;
		}

		$core = we_cache_tests_core_dir();

		$token_map = $core . '/wp-includes/class-wp-token-map.php';

		if ( is_file( $token_map ) && ! class_exists( 'WP_Token_Map' ) ) {
			require_once $token_map;
		}

		$references = $core . '/wp-includes/html-api/html5-named-character-references.php';

		if ( is_file( $references ) ) {
			require_once $references;
		}

		$loaded = true;
	}
}

if ( ! function_exists( 'we_cache_tests_load_html_api' ) ) {
	/**
	 * Loads WordPress' HTML API without booting WordPress.
	 *
	 * Idempotent: calling it from every test that needs the API is free. It brings
	 * the API classes, the named character reference table and the test stand-ins
	 * for the core functions the API calls on its own (`esc_url()`,
	 * `wp_trigger_error()`).
	 *
	 * @throws \RuntimeException When the HTML API is not where core ships it.
	 */
	function we_cache_tests_load_html_api(): void {
		static $loaded = false;

		if ( $loaded ) {
			return;
		}

		$core = we_cache_tests_core_dir();

		// Standalone core support files: functions and global arrays only.
		// - plugin.php: the hook API, and no external dependencies of its own, so
		//   apply_filters() passes a value straight through when nothing is hooked.
		// - utf8.php: wp_has_noncharacters() / wp_scrub_utf8().
		// - kses.php: wp_kses_uri_attributes(), the list the API consults before it
		//   rewrites a URL attribute.
		//
		// plugin.php declares its functions without `function_exists` guards, so it
		// is loaded only when nothing else provides the hook API: a test that set up
		// Brain Monkey first already has add_filter()/apply_filters() as Patchwork
		// stand-ins, and requiring core's file afterwards is a fatal redeclaration
		// (tests/unit/Admin runs before tests/unit/Media).
		$support_files = function_exists( 'add_filter' )
			? array( 'wp-includes/utf8.php', 'wp-includes/kses.php' )
			: array( 'wp-includes/plugin.php', 'wp-includes/utf8.php', 'wp-includes/kses.php' );

		foreach ( $support_files as $support ) {
			if ( is_file( $core . '/' . $support ) ) {
				require_once $core . '/' . $support;
			}
		}

		$dir = $core . '/wp-includes/html-api';

		// Value classes first, WP_HTML_Processor last: it extends
		// WP_HTML_Tag_Processor, which therefore has to be declared before it.
		$files = array(
			'class-wp-html-attribute-token.php',
			'class-wp-html-span.php',
			'class-wp-html-text-replacement.php',
			'class-wp-html-token.php',
			'class-wp-html-stack-event.php',
			'class-wp-html-decoder.php',
			'class-wp-html-doctype-info.php',
			'class-wp-html-unsupported-exception.php',
			'class-wp-html-open-elements.php',
			'class-wp-html-processor-state.php',
			'class-wp-html-active-formatting-elements.php',
			'class-wp-html-tag-processor.php',
			'class-wp-html-processor.php',
		);

		foreach ( $files as $file ) {
			$path = $dir . '/' . $file;

			if ( is_file( $path ) ) {
				require_once $path;
			}
		}

		if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			throw new \RuntimeException( 'WP_HTML_Tag_Processor was not found under ' . $dir );
		}

		// The API calls two core functions that core only defines in files that
		// cannot be loaded on their own: `wp_trigger_error()` (functions.php, which
		// pulls option.php and the rest of core) and `esc_url()` (formatting.php).
		// Both stand-ins come from tests/support/wp-functions.php, which the
		// bootstrap loads before any test runs.
		require_once __DIR__ . '/support/wp-functions.php';

		we_cache_tests_load_html_entities();

		$loaded = true;
	}
}
