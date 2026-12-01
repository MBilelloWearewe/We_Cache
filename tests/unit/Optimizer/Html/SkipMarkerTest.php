<?php
/**
 * The per-tag opt-out every optimizer honours: `data-no-optimize` or the
 * `we-cache-skip` class.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

// phpcs:disable WordPress.WP.EnqueuedResources -- Every <script> and <link> here is HTML fixture data the optimizer rewrites, not markup this code enqueues: the sniff cannot tell a string from an echo.

namespace WeCache\Tests\Unit\Optimizer\Html;

use WeCache\Optimizer\Html\SkipMarker;
use WeCache\Tests\Unit\Optimizer\OptimizerTestCase;

final class SkipMarkerTest extends OptimizerTestCase {

	/**
	 * @dataProvider tagged_markup
	 */
	public function test_it_detects_the_opt_out_markers( string $markup, bool $expected ): void {
		$processor = new \WP_HTML_Tag_Processor( $markup );

		self::assertTrue( $processor->next_tag() );
		self::assertSame( $expected, SkipMarker::excludes( $processor ) );
	}

	/**
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public static function tagged_markup(): array {
		return array(
			'no marker'               => array( '<script src="a.js"></script>', false ),
			'valueless attribute'     => array( '<script src="a.js" data-no-optimize></script>', true ),
			'attribute with value'    => array( '<script src="a.js" data-no-optimize="1"></script>', true ),
			'attribute set to zero'   => array( '<script src="a.js" data-no-optimize="0"></script>', true ),
			'attribute empty string'  => array( '<script src="a.js" data-no-optimize=""></script>', true ),
			'skip class'              => array( '<link rel="stylesheet" href="a.css" class="we-cache-skip">', true ),
			'skip class among others' => array( '<link rel="stylesheet" href="a.css" class="a we-cache-skip b">', true ),
			'other class'             => array( '<link rel="stylesheet" href="a.css" class="we-cache-skip-other">', false ),
			'similar attribute'       => array( '<script src="a.js" data-no-optimized="1"></script>', false ),
		);
	}
}
