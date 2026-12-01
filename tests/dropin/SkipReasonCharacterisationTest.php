<?php
/**
 * `/feedback/` and the exclusion list, inverted (G1.1, S-SEC2).
 *
 * The G0.4 characterisation froze a substring rule: `/feedback/` was never
 * cached because its URI contains `/feed`. Exclusions now match whole segments
 * on the decoded path, so a real page is cached again while the feed itself is
 * still refused.
 *
 * @package WeCache\Tests
 *
 * @changes-in G1.1 `/feedback/` becomes eligible when exclusions match segments.
 */

declare(strict_types=1);

namespace WeCache\Tests\DropIn;

/**
 * @changes-in G1.1 Inverted: `/feedback/` is a page, `/feed/` is not.
 */
final class SkipReasonCharacterisationTest extends DropInTestCase {

	private const FEEDBACK_HTML = "<!doctype html><html><body><h1>Feedback</h1></body></html>\n";

	/**
	 * `/feedback/` was excluded only because it contains the `/feed` substring.
	 */
	public function test_feedback_path_is_eligible(): void {
		$run = $this->harness->run( '/feedback/', array(), self::FEEDBACK_HTML );

		self::assertSame( 0, $run->exit_code, $run->stderr );
		self::assertSame( 'stored', $this->harness->last_event() );
		self::assertCount( 1, $this->harness->stored_pages() );

		$hit = $this->harness->run( '/feedback/' );

		self::assertSame( self::FEEDBACK_HTML, $hit->stdout );
		self::assertSame( 'hit', $this->harness->last_event() );
	}

	/**
	 * `/feed/` must stay excluded: the segment rule keeps it.
	 */
	public function test_feed_path_is_excluded(): void {
		$run = $this->harness->run( '/feed/' );

		self::assertSame( 0, $run->exit_code, $run->stderr );
		self::assertSame( 'skipped: excluded-path', $this->harness->last_event() );
		self::assertSame( array(), $this->harness->page_files() );
	}
}
