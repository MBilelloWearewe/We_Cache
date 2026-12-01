<?php
/**
 * Store-time optimization (G7 + G8), the contract the engine has to honour.
 *
 * `drop-in/advanced-cache.php` runs before WordPress and must never load a
 * plugin class: the plugin registers one callable (`$GLOBALS['we_cache_html_pipeline']`)
 * once WordPress is loaded, and the engine calls it **exactly once** per stored
 * page, with the cache variant being written as the device. These cases pin that
 * from the engine's side — the pipeline itself is covered by
 * `tests/unit/Integration/HtmlPipelineTest.php` on the real page.
 *
 * Replaces `HtmlMarkerTest`: the engine no longer carries its own optimizer
 * (0.3.0's `We_Cache_Optimizer` is gone from the drop-in), because two
 * optimizers over the same HTML duplicate `<noscript>` and `defer`.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\DropIn;

final class StorePipelineTest extends HttpDropInTestCase {

	private const DESKTOP_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

	private const MOBILE_UA = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';

	/**
	 * Pipeline the harness installs, as documented in `DropInHarness::write_runner()`.
	 *
	 * @param string               $mode  `mark`, `throw` or `record`.
	 * @param array<string, mixed> $server Extra request values.
	 */
	private function store( string $mode, array $server = array(), string $method = 'GET', int $status = 200 ): DropInRun {
		return $this->harness->run(
			'/',
			array_merge( array( 'REQUEST_METHOD' => $method ), $server ),
			DropInState::HOME_HTML,
			$status,
			array(),
			array(),
			array(),
			array(),
			array(),
			array( 'pipeline' => $mode )
		);
	}

	/**
	 * One stored page, one call, and the device is the variant being written.
	 */
	public function test_the_pipeline_is_called_once_with_the_desktop_variant(): void {
		$this->store( 'mark' );

		$stored = $this->harness->stored_body( $this->harness->single_stored_page() );

		self::assertSame( 1, substr_count( $stored, '<!-- pipeline:desktop -->' ), 'the pipeline must run exactly once per stored page' );
		self::assertStringContainsString( '<h1>Home LSC</h1>', $stored );
	}

	/**
	 * The mobile entry stores the mobile document: the device is decided when the
	 * page is written, never when it is served.
	 */
	public function test_the_mobile_variant_is_stored_with_the_mobile_device(): void {
		$this->store( 'mark', array( 'HTTP_USER_AGENT' => self::MOBILE_UA ) );
		$this->store( 'mark', array( 'HTTP_USER_AGENT' => self::DESKTOP_UA ) );

		$documents = array();

		foreach ( $this->harness->stored_pages() as $page ) {
			$documents[] = $this->harness->stored_body( $page );
		}

		sort( $documents );

		self::assertCount( 2, $documents );

		$joined = implode( ' ', $documents );

		self::assertStringContainsString( '<!-- pipeline:mobile -->', $joined );
		self::assertStringContainsString( '<!-- pipeline:desktop -->', $joined );
	}

	/**
	 * PRESERVE: with no pipeline registered the page is stored exactly as the site
	 * printed it — an install with every optimizer off pays nothing.
	 */
	public function test_a_page_is_stored_untouched_when_no_pipeline_is_registered(): void {
		$this->store( '' );

		self::assertSame(
			DropInState::HOME_HTML,
			$this->harness->stored_body( $this->harness->single_stored_page() )
		);
	}

	/**
	 * Failure-safe: a pipeline that throws stores the unoptimized page, and says so
	 * in the log. A cache miss never becomes a broken page.
	 */
	public function test_a_pipeline_that_throws_stores_the_page_untouched(): void {
		$this->store( 'throw' );

		self::assertSame(
			DropInState::HOME_HTML,
			$this->harness->stored_body( $this->harness->single_stored_page() ),
			'a broken optimizer must not cost the page'
		);
		self::assertContains( 'not-optimized: RuntimeException', $this->harness->logged_events() );
	}

	/**
	 * Only cacheable pages are optimized: a POST is not stored, so the pipeline is
	 * never called for it.
	 */
	public function test_a_request_that_is_not_cacheable_never_reaches_the_pipeline(): void {
		$this->store( 'record', array(), 'POST' );

		self::assertSame( array(), $this->harness->stored_pages(), 'a POST is not cached' );
		self::assertFileDoesNotExist( $this->harness->root() . '/pipeline-calls.log' );
	}

	/**
	 * PRESERVE: a cacheable page with a registered pipeline is recorded once, which
	 * is what makes the negative case above meaningful.
	 */
	public function test_a_cacheable_page_is_recorded_once(): void {
		$this->store( 'record' );

		self::assertSame(
			"desktop\n",
			(string) file_get_contents( $this->harness->root() . '/pipeline-calls.log' )
		);
	}
}
