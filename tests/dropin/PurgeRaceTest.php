<?php
/**
 * A purge that lands while a page is being stored (G3.4, M5, M6, M7).
 *
 * The engine wrote the body, then the sidecar, and only then compared the
 * generation it had booted with — so a purge in the middle of a render left a
 * page of the old generation on disk that the next request could still serve, and
 * a page could exist without its metadata. The order is now: re-read the
 * generation, write the sidecar, re-read the generation, write the body last.
 * A page therefore only ever appears complete, in a generation that is still
 * being served.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\DropIn;

final class PurgeRaceTest extends DropInTestCase {

	private const OLD_HTML = "<!doctype html>\n<html><head><title>Vieja</title></head><body><h1>Vieja</h1></body></html>\n";

	private const NEW_HTML = "<!doctype html>\n<html><head><title>Nueva</title></head><body><h1>Nueva</h1></body></html>\n";

	/**
	 * The sidecar is written before the body, so a page never exists untyped.
	 */
	public function test_a_stored_page_always_has_its_sidecar(): void {
		$this->harness->run( '/' );

		$page = $this->harness->single_stored_page();

		self::assertFileExists( $this->harness->root() . '/pages/' . $page );
		self::assertFileExists( $this->harness->root() . '/pages/' . $page . '.meta.php' );
		self::assertNotSame( array(), $this->harness->stored_meta( $page ) );
	}

	/**
	 * CA of G3.4: a purge during the render gives the visitor the new content and
	 * leaves nothing servable behind — never the page that was being stored.
	 */
	public function test_a_purge_during_the_render_does_not_leave_a_page_behind(): void {
		// The purge: the generation is bumped while this response is rendering, so
		// the request boots at generation N and the store happens after the bump.
		$run = $this->harness->run(
			'/',
			array(),
			self::NEW_HTML,
			200,
			array(),
			array(),
			array(),
			array(),
			array(),
			array( 'late_config' => array( 'generation' => DropInState::GENERATION + 1 ) )
		);

		self::assertSame( self::NEW_HTML, $run->stdout, 'the visitor who triggered the render sees the new content' );
		self::assertContains( 'miss', $this->harness->logged_events() );
		self::assertContains( 'not-stored: generation-changed', $this->harness->logged_events() );

		$new_generation = glob( $this->harness->root() . '/pages/example.com/' . ( DropInState::GENERATION + 1 ) . '/*' );

		self::assertSame( array(), $new_generation, 'nothing of the discarded generation may land in the new one' );
		self::assertSame( array(), $this->harness->page_files(), 'and nothing at all was written for the old one' );

		// The next request re-renders: the aborted page is not servable.
		$after = $this->harness->run( '/', array(), self::OLD_HTML );

		self::assertSame( self::OLD_HTML, $after->stdout );
		self::assertSame( 'stored', $this->harness->last_event() );
		self::assertSame( self::OLD_HTML, $this->harness->stored_body( $this->harness->single_stored_page() ) );
	}

	/**
	 * A store that wins the race is complete: body and sidecar, in the generation
	 * the configuration states.
	 */
	public function test_a_store_after_a_purge_lands_in_the_new_generation(): void {
		$this->harness->run( '/' );

		$this->harness->set_config( array( 'generation' => DropInState::GENERATION + 1 ) );

		$this->harness->run( '/', array(), self::NEW_HTML );

		$pages = $this->harness->stored_pages();

		sort( $pages );

		self::assertCount( 2, $pages, 'the old generation stays until the collector runs, the new one is written' );

		$generation = DropInState::GENERATION + 1;
		$expected   = 'example.com/' . $generation . '/' . sha1( 'https|example.com|/|desktop' ) . '.php';

		self::assertContains( $expected, $pages );
		self::assertSame( self::NEW_HTML, $this->harness->stored_body( $expected ) );
		self::assertNotSame( array(), $this->harness->stored_meta( $expected ) );
	}
}
