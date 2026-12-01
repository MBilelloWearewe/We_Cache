<?php
/**
 * Tracking parameters must not defeat the cache (G3.3, M15, T3.2).
 *
 * The engine skipped every request with a query string, so a campaign link
 * (`/?utm_source=newsletter`, `/?gclid=…`, `/?fbclid=…`) always paid the full
 * PHP render and never warmed the cache. The parameters that only feed
 * analytics are now ignored for the key, which serves the canonical page; the
 * attribution is read by the analytics JavaScript from `location`, so nothing is
 * lost.
 *
 * What is never ignored: `s` (a search page is its own content) and any
 * parameter the site did not classify, because an unknown parameter can select a
 * different page.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\DropIn;

final class TrackingParamsTest extends DropInTestCase {

	private const OTHER_HTML = "<!doctype html>\n<html><head><title>Otra</title></head><body><h1>Otra</h1></body></html>\n";

	/**
	 * The home page is stored once, and every ignored parameter lands on it.
	 *
	 * @dataProvider ignorable_queries
	 */
	public function test_an_ignored_parameter_serves_the_canonical_page( string $query ): void {
		$this->harness->run( '/' );

		$hit = $this->harness->run( '/?' . $query );

		self::assertSame( DropInState::HOME_HTML, $hit->stdout, $query . ' must be served from the canonical entry' );
		self::assertSame( 'hit', $this->harness->last_event() );
		self::assertCount( 1, $this->harness->stored_pages(), 'an ignored parameter must not create a second entry' );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function ignorable_queries(): array {
		return array(
			'utm_source'       => array( 'utm_source=newsletter' ),
			'utm campaign'     => array( 'utm_source=x&utm_medium=email&utm_campaign=launch' ),
			'gclid'            => array( 'gclid=Cj0KCQjw' ),
			'gbraid'           => array( 'gbraid=abc123' ),
			'fbclid'           => array( 'fbclid=IwAR123' ),
			'msclkid'          => array( 'msclkid=abc' ),
			'mailchimp'        => array( 'mc_cid=abc&mc_eid=def' ),
			'hubspot'          => array( 'hsa_cam=1&_hsenc=abc' ),
			'google ads'       => array( 'gad_source=1&gclsrc=aw.ds' ),
			'analytics js'     => array( '_gl=1*abc123' ),
			'google analytics' => array( '_ga=GA1.2.3' ),
			'pinterest'        => array( 'srsltid=abc' ),
			'klaviyo'          => array( '_kx=abc' ),
			'matomo'           => array( 'mtm_campaign=x&pk_campaign=y' ),
		);
	}

	/**
	 * A query that mixes an ignored parameter with an unknown one is not
	 * canonical: an unknown parameter can select another page.
	 */
	public function test_a_mixed_query_is_still_skipped(): void {
		$this->harness->run( '/' );

		$run = $this->harness->run( '/?utm_source=x&foo=1', array(), self::OTHER_HTML );

		self::assertSame( self::OTHER_HTML, $run->stdout );
		self::assertSame( 'skipped: query-string', $this->harness->last_event() );
	}

	/**
	 * A search is its own content and never shares the front page's entry.
	 */
	public function test_a_search_is_never_cached(): void {
		$this->harness->run( '/' );

		$run = $this->harness->run( '/?s=hola', array(), self::OTHER_HTML );

		self::assertSame( 'skipped: query-string', $this->harness->last_event() );
		self::assertSame( self::OTHER_HTML, $run->stdout );
	}

	/**
	 * `s` cannot be added to the ignore list from the panel: dropping it would
	 * serve the front page for a search.
	 */
	public function test_the_search_parameter_cannot_be_ignored(): void {
		$this->harness->enable( array( 'ignored_query_params' => array( 's', 'utm_*' ) ) );

		$this->harness->run( '/?s=hola', array(), self::OTHER_HTML );

		self::assertSame( 'skipped: query-string', $this->harness->last_event() );
		self::assertSame( array(), $this->harness->page_files() );
	}

	/**
	 * The list is configurable: an operator parameter behaves like the built-in
	 * ones, and the built-in ones are not applied while a list is configured.
	 */
	public function test_the_ignore_list_is_configurable(): void {
		$this->harness->enable( array( 'ignored_query_params' => array( 'ref' ) ) );

		$this->harness->run( '/' );

		self::assertSame( DropInState::HOME_HTML, $this->harness->run( '/?ref=newsletter' )->stdout );
		self::assertSame( 'hit', $this->harness->last_event() );

		$this->harness->run( '/?utm_source=x', array(), self::OTHER_HTML );

		self::assertSame(
			'skipped: query-string',
			$this->harness->last_event(),
			'a configured list replaces the defaults, so utm_source is unknown again'
		);
	}

	/**
	 * Pagination is not a tracking parameter and must not be served from the
	 * canonical entry.
	 */
	public function test_pagination_is_not_ignored(): void {
		$this->harness->run( '/' );
		$this->harness->run( '/?paged=2', array(), self::OTHER_HTML );

		self::assertSame( 'skipped: query-string', $this->harness->last_event() );
	}
}
