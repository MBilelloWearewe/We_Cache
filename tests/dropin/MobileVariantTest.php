<?php
/**
 * One stored page per URL per device variant (G3.2, Q4, T3.11).
 *
 * Divi renders a different document for mobile — different hero image, different
 * modules — and the engine kept a single `FORMAT = 'desktop'` variant for every
 * visitor, so a phone was served the desktop HTML (and, from G8.1 on, needed its
 * own copy to pick the mobile hero at all). The variant is part of the key, and
 * it must match `wp_is_mobile()` exactly: a tablet that WordPress calls mobile
 * cannot be served the desktop page.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\DropIn;

final class MobileVariantTest extends DropInTestCase {

	public const DESKTOP_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

	public const MOBILE_UA = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';

	private const DESKTOP_HTML = "<!doctype html>\n<html><head><title>Home</title></head><body><h1>Desktop</h1></body></html>\n";

	private const MOBILE_HTML = "<!doctype html>\n<html><head><title>Home</title></head><body><h1>Mobile</h1></body></html>\n";

	/**
	 * @param array<string, mixed> $server
	 */
	private function run_with_ua( string $user_agent, string $html = self::DESKTOP_HTML, array $server = array() ): DropInRun {
		return $this->harness->run(
			'/',
			array_merge( $server, array( 'HTTP_USER_AGENT' => $user_agent ) ),
			$html
		);
	}

	/**
	 * The two devices get two keys and each one serves its own document.
	 */
	public function test_a_mobile_visitor_gets_its_own_entry(): void {
		$this->run_with_ua( self::DESKTOP_UA, self::DESKTOP_HTML );
		$this->run_with_ua( self::MOBILE_UA, self::MOBILE_HTML );

		$pages = $this->harness->stored_pages();

		sort( $pages );

		self::assertCount( 2, $pages, 'desktop and mobile must not share one file: ' . implode( ', ', $pages ) );

		$desktop = $this->run_with_ua( self::DESKTOP_UA );
		$mobile  = $this->run_with_ua( self::MOBILE_UA );

		self::assertSame( self::DESKTOP_HTML, $desktop->stdout );
		self::assertSame( self::MOBILE_HTML, $mobile->stdout );
		self::assertSame( 'hit', $this->harness->last_event() );
	}

	/**
	 * The variant is a component of the key, not a suffix of the path.
	 */
	public function test_the_variant_is_part_of_the_key(): void {
		$this->run_with_ua( self::DESKTOP_UA );
		$this->run_with_ua( self::MOBILE_UA, self::MOBILE_HTML );

		$desktop = 'example.com/' . DropInState::GENERATION . '/' . sha1( 'https|example.com|/|desktop' ) . '.php';
		$mobile  = 'example.com/' . DropInState::GENERATION . '/' . sha1( 'https|example.com|/|mobile' ) . '.php';

		$pages = $this->harness->stored_pages();

		$expected = array( $desktop, $mobile );

		// The files are listed sorted, and the keys are hashes: the expectation is
		// sorted the same way so the test is about the two keys, not about which
		// hash happens to sort first.
		sort( $expected );
		sort( $pages );

		self::assertSame( $expected, $pages );
	}

	/**
	 * The sidecar states the variant: the media pipeline needs it to pick the
	 * mobile hero when the stored page is post-processed.
	 */
	public function test_the_sidecar_records_the_variant(): void {
		$this->run_with_ua( self::MOBILE_UA, self::MOBILE_HTML );

		$meta = $this->harness->stored_meta( $this->harness->single_stored_page() );

		self::assertSame( 'mobile', $meta['variant'] );
	}

	/**
	 * A tablet is a mobile if — and only if — `wp_is_mobile()` says so.
	 *
	 * @dataProvider user_agents
	 */
	public function test_the_decision_matches_wp_is_mobile( string $user_agent, string $expected ): void {
		$this->run_with_ua( $user_agent );

		$meta = $this->harness->stored_meta( $this->harness->single_stored_page() );

		self::assertSame( $expected, $meta['variant'], $user_agent );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function user_agents(): array {
		return array(
			// wp_is_mobile() is a substring table: Mobile, Android, Silk/, Kindle,
			// BlackBerry, Opera Mini, Opera Mobi. Nothing else is a phone.
			'iphone'         => array( self::MOBILE_UA, 'mobile' ),
			'android phone'  => array( 'Mozilla/5.0 (Linux; Android 13; Pixel 7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36', 'mobile' ),
			'android tablet' => array( 'Mozilla/5.0 (Linux; Android 12; SM-X700) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36', 'mobile' ),
			'ipad'           => array( 'Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1', 'mobile' ),
			'kindle'         => array( 'Mozilla/5.0 (Linux; U; en-US) AppleWebKit/528.5+ (KHTML, like Gecko, Safari/528.5+) Version/4.0 Kindle/3.0', 'mobile' ),
			'opera mini'     => array( 'Opera/9.80 (J2ME/MIDP; Opera Mini/9.80 (S60; SymbOS)) Presto/2.12.423 Version/12.16', 'mobile' ),
			'desktop chrome' => array( self::DESKTOP_UA, 'desktop' ),
			'desktop safari' => array( 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Safari/605.1.15', 'desktop' ),
			'windows tablet' => array( 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; Touch) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36', 'desktop' ),
			'googlebot'      => array( 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 'desktop' ),
			'no user agent'  => array( '', 'desktop' ),
		);
	}

	/**
	 * The client hint WordPress prefers over the user agent is honoured too.
	 */
	public function test_the_mobile_client_hint_wins_over_the_user_agent(): void {
		$this->harness->run(
			'/',
			array(
				'HTTP_USER_AGENT'       => self::DESKTOP_UA,
				'HTTP_SEC_CH_UA_MOBILE' => '?1',
			),
			self::DESKTOP_HTML
		);

		self::assertSame(
			'mobile',
			$this->harness->stored_meta( $this->harness->single_stored_page() )['variant']
		);
	}

	/**
	 * The panel can turn the separate mobile cache off: one page serves both.
	 */
	public function test_the_mobile_variant_can_be_disabled(): void {
		$this->harness->enable( array( 'mobile_variant' => false ) );

		$this->run_with_ua( self::MOBILE_UA, self::MOBILE_HTML );

		self::assertSame(
			array( 'example.com/' . DropInState::GENERATION . '/' . sha1( 'https|example.com|/|desktop' ) . '.php' ),
			$this->harness->stored_pages()
		);

		self::assertSame( self::MOBILE_HTML, $this->run_with_ua( self::DESKTOP_UA, self::DESKTOP_HTML )->stdout );
	}
}
