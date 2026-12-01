<?php
/**
 * The drop-in says who wrote it and which revision it is (G2.1, G2.2, contract a).
 *
 * The plugin has to decide, from another process, whether the installed
 * `wp-content/advanced-cache.php` is an older copy of ours and must be
 * refreshed. A substring of the plugin name is not enough: any foreign drop-in
 * that mentions "We Cache" in a comment would be replaced. The two facts the
 * plugin compares are therefore exact:
 *
 * - the header line ` * We Cache drop-in revision: <N>`, and
 * - the class constant `We_Cache_Engine::REVISION`.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\DropIn;

use PHPUnit\Framework\TestCase;

final class RevisionMarkerTest extends TestCase {

	private const MARKER_PREFIX = ' * We Cache drop-in revision:';

	private static function source(): string {
		return (string) file_get_contents( WE_CACHE_DROPIN_FILE );
	}

	/**
	 * The header carries the revision, once, as a plain integer.
	 */
	public function test_the_header_declares_an_integer_revision(): void {
		$source = self::source();

		self::assertSame(
			1,
			substr_count( $source, self::MARKER_PREFIX ),
			'the ownership marker must be unique, or the owner check matches twice'
		);

		self::assertSame(
			1,
			preg_match( '/^ \* We Cache drop-in revision: (\d+)$/m', $source, $matches ),
			'the header must contain the exact ownership line ` * We Cache drop-in revision: <N>`'
		);

		self::assertGreaterThanOrEqual( 2, (int) $matches[1], 'revisions start at 2: 1 was the pre-G1 drop-in' );
	}

	/**
	 * The constant the plugin reads must agree with the header it also reads.
	 */
	public function test_the_engine_constant_matches_the_header(): void {
		$source = self::source();

		preg_match( '/^ \* We Cache drop-in revision: (\d+)$/m', $source, $header );
		preg_match( '/const REVISION = (\d+);/', $source, $constant );

		self::assertArrayHasKey( 1, $constant, 'We_Cache_Engine must declare REVISION' );
		self::assertSame(
			(int) $header[1],
			(int) $constant[1],
			'a revision mismatch between the header and the constant is worse than none'
		);
	}

	/**
	 * The constant lives in the engine class, next to the code it describes.
	 */
	public function test_the_constant_belongs_to_the_engine_class(): void {
		$source = self::source();
		$class  = (string) strstr( $source, 'final class We_Cache_Engine {' );

		self::assertNotSame( '', $class, 'the engine class must exist' );
		self::assertSame( 1, preg_match( '/const REVISION = \d+;/', $class ) );
	}
}
