<?php
/**
 * Everything that ships has to compile on the oldest PHP the plugin supports (F2).
 *
 * `plugin/we-cache.php` declares `Requires PHP: 8.0`, so a file that only parses on
 * 8.1 or later is not a degraded feature: WordPress refuses to load the plugin,
 * and the drop-in runs even earlier -- a fatal there is a blank page with no admin
 * available to fix it.
 *
 * The suites run on the development PHP (8.4 here), which accepts syntax older
 * releases reject, so this case reads the shipped files with the tokenizer and
 * refuses the constructs that arrived after 8.0:
 *
 * - `never` as a return type (8.1). `php -l` on a real PHP 8.0 does **not** catch
 *   it: 8.0 reads `never` as a class name, so the file parses and only blows up if
 *   something ever returns;
 * - `readonly` properties, `enum` declarations and first-class callable syntax
 *   (all 8.1), which 8.0 rejects as syntax errors;
 * - the 8.1 functions that would be undefined at runtime (`array_is_list()`,
 *   `fsync()`, `enum_exists()`, `ini_parse_quantity()`).
 *
 * `scripts/lint-php80.sh` is the complementary gate: it compiles the same files
 * with a real PHP 8.0 inside Docker, which catches everything the tokenizer rules
 * do not enumerate.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Package;

use PHPUnit\Framework\TestCase;

final class Php80CompatibilityTest extends TestCase {

	/**
	 * Shipped PHP files: `plugin/` without the development `vendor/` tree, plus
	 * `drop-in/`. The vendored library is shipped as `.inc` files and is skipped by
	 * design (the build ships it verbatim).
	 *
	 * @return list<string>
	 */
	private static function shipped(): array {
		$root  = dirname( __DIR__, 3 );
		$files = array();

		foreach ( array( 'plugin', 'drop-in' ) as $directory ) {
			$base = $root . '/' . $directory;

			if ( ! is_dir( $base ) ) {
				continue;
			}

			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $base, \FilesystemIterator::SKIP_DOTS )
			);

			foreach ( $iterator as $file ) {
				if ( ! $file instanceof \SplFileInfo || ! $file->isFile() ) {
					continue;
				}

				$path = str_replace( '\\', '/', $file->getPathname() );

				if ( ! str_ends_with( $path, '.php' ) ) {
					continue;
				}

				if ( str_contains( $path, '/vendor/' ) || str_contains( $path, '/node_modules/' ) ) {
					continue;
				}

				$files[] = $path;
			}
		}

		sort( $files );

		self::assertNotSame( array(), $files, 'no shipped file was found: the scan is broken, not the code' );

		return $files;
	}

	/**
	 * The baseline this whole case protects, read from the plugin header.
	 */
	public function test_the_declared_minimum_is_still_php_80(): void {
		$header = (string) file_get_contents( dirname( __DIR__, 3 ) . '/plugin/we-cache.php' );

		self::assertSame(
			1,
			preg_match( '/^ \* Requires PHP:\s+([0-9.]+)$/m', $header, $matches ),
			'the plugin header must declare its minimum PHP'
		);

		self::assertSame(
			'8.0',
			$matches[1],
			'raising the minimum is a product decision: update this test and scripts/lint-php80.sh together with the header'
		);
	}

	/**
	 * No return type, modifier or declaration that arrives after PHP 8.0.
	 */
	public function test_no_post_80_syntax_in_shipped_files(): void {
		$problems = array();

		foreach ( self::shipped() as $path ) {
			$source = (string) file_get_contents( $path );
			$tokens = \PhpToken::tokenize( $source );

			foreach ( self::post_80_tokens( $tokens ) as $reason ) {
				$problems[] = $path . ': ' . $reason;
			}

			foreach ( self::post_80_functions() as $function ) {
				if ( 1 === preg_match( '/\b' . preg_quote( $function, '/' ) . '\s*\(/i', $source ) ) {
					$problems[] = $path . ': uses ' . $function . '() (PHP 8.1)';
				}
			}
		}

		self::assertSame( array(), $problems, "these files would break a site on PHP 8.0:\n  " . implode( "\n  ", $problems ) );
	}

	/**
	 * @param list<\PhpToken> $tokens Token list of one file.
	 *
	 * @return list<string>
	 */
	private static function post_80_tokens( array $tokens ): array {
		$problems = array();
		$count    = count( $tokens );

		for ( $index = 0; $index < $count; $index++ ) {
			$token = $tokens[ $index ];

			if ( $token->is( array( T_READONLY ) ) ) {
				$problems[] = '`readonly` property or class (PHP 8.1)';

				continue;
			}

			if ( defined( 'T_ENUM' ) && $token->is( array( T_ENUM ) ) ) {
				$problems[] = '`enum` declaration (PHP 8.1)';

				continue;
			}

			// First-class callable syntax: `name( ... )` with nothing in between.
			if ( '(' === $token->text ) {
				$inner = self::next_significant( $tokens, $index );

				if ( null !== $inner ) {
					$closer = self::next_significant( $tokens, $inner );

					if ( $tokens[ $inner ]->is( array( T_ELLIPSIS ) ) && null !== $closer && ')' === $tokens[ $closer ]->text ) {
						$problems[] = 'first-class callable syntax `name(...)` (PHP 8.1)';
					}
				}

				continue;
			}

			// `never` as a return type: `): never`.
			if ( ':' !== $token->text ) {
				continue;
			}

			$next = self::next_significant( $tokens, $index );

			if ( null === $next || ! $tokens[ $next ]->is( array( T_STRING ) ) || 0 !== strcasecmp( $tokens[ $next ]->text, 'never' ) ) {
				continue;
			}

			$previous = self::previous_significant( $tokens, $index );

			if ( null !== $previous && ')' === $tokens[ $previous ]->text ) {
				$problems[] = '`never` return type (PHP 8.1; PHP 8.0 reads it as a class name)';
			}
		}

		return $problems;
	}

	/**
	 * @param list<\PhpToken> $tokens Token list.
	 */
	private static function next_significant( array $tokens, int $index ): ?int {
		$count = count( $tokens );

		for ( $next = $index + 1; $next < $count; $next++ ) {
			if ( ! $tokens[ $next ]->is( array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ) ) ) {
				return $next;
			}
		}

		return null;
	}

	/**
	 * @param list<\PhpToken> $tokens Token list.
	 */
	private static function previous_significant( array $tokens, int $index ): ?int {
		for ( $previous = $index - 1; $previous >= 0; $previous-- ) {
			if ( ! $tokens[ $previous ]->is( array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ) ) ) {
				return $previous;
			}
		}

		return null;
	}

	/**
	 * @return list<string>
	 */
	private static function post_80_functions(): array {
		return array( 'array_is_list', 'fsync', 'fdatasync', 'enum_exists', 'ini_parse_quantity', 'mysqli_refresh', 'sodium_crypto_stream_xchacha20' );
	}

	/**
	 * The rule this case exists for: the drop-in used `never` until F2.
	 */
	public function test_the_drop_in_uses_no_return_type_older_php_cannot_check(): void {
		$dropin = (string) file_get_contents( dirname( __DIR__, 3 ) . '/drop-in/advanced-cache.php' );

		self::assertStringNotContainsString( '): never', $dropin );
		self::assertStringContainsString( 'private static function serve( string $path, array $meta ): void {', $dropin );
	}
}
