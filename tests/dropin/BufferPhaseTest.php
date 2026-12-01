<?php
/**
 * What the engine stores is what the visitor saw (G3.6, M2).
 *
 * The capture callback appended every chunk it was handed, including the ones
 * PHP hands over because a theme called `ob_clean()`: those bytes were discarded
 * from the response but stayed in the stored page, so a hit served a document no
 * visitor of the miss had ever seen. The phase argument says why the callback
 * runs, and only a write phase may be kept.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\DropIn;

final class BufferPhaseTest extends DropInTestCase {

	private const KEPT_HTML = "<!doctype html>\n<html><head><title>Home LSC</title></head><body><h1>Home LSC</h1></body></html>\n";

	/**
	 * `ob_clean()` discards the bytes it was called on: they must not be stored.
	 */
	public function test_a_cleaned_chunk_is_not_stored(): void {
		$run = $this->harness->run(
			'/',
			array(),
			self::KEPT_HTML,
			200,
			array(),
			array(),
			array(),
			array(),
			array(),
			array( 'scenario' => 'clean' )
		);

		self::assertSame( '', $run->stderr, $run->stderr );
		self::assertSame( self::KEPT_HTML, $run->stdout, 'the discarded bytes never reach the visitor either' );

		$page = $this->harness->single_stored_page();

		self::assertSame( self::KEPT_HTML, $this->harness->stored_body( $page ) );
		self::assertStringNotContainsString( 'discarded', $this->harness->stored_body( $page ) );
	}

	/**
	 * PRESERVE: an ordinary response is still stored whole.
	 */
	public function test_an_ordinary_response_is_stored_whole(): void {
		$this->harness->run( '/' );

		self::assertSame(
			self::KEPT_HTML,
			$this->harness->stored_body( $this->harness->single_stored_page() )
		);
	}
}
