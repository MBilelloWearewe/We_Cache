<?php
/**
 * G8.5 — Preconnect and dns-prefetch.
 *
 * A hint is a promise the browser pays for: it opens a connection before
 * anything asks for it. So a host gets a hint only when it is configured, it
 * actually appears in the HTML, and it is not a host whose requests are
 * delayed until interaction (G7.4): a delayed host must not be warmed up.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

// phpcs:disable WordPress.WP.EnqueuedResources -- Every <script> and <link> here is HTML fixture data the optimizer rewrites, not markup this code enqueues: the sniff cannot tell a string from an echo.

namespace WeCache\Tests\Unit\Media;

use WeCache\Media\Context;
use WeCache\Media\ResourceHints;
use WeCache\Media\Settings;

final class ResourceHintsTest extends MediaTestCase {

	/**
	 * @param array<string, mixed> $settings Raw option values.
	 */
	private function hints( array $settings = array() ): ResourceHints {
		return new ResourceHints( Settings::from_array( $settings ) );
	}

	public function test_a_configured_host_that_is_used_is_preconnected(): void {
		$html = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body><script src="https://cdn.example.com/lib.js"></script></body></html>';

		$out  = $this->hints( array( 'preconnect_hosts' => array( 'cdn.example.com' ) ) )->apply( $html, Context::desktop() );
		$link = $this->link_with_href( $out, 'https://cdn.example.com' );

		self::assertNotNull( $link );
		self::assertSame( 'preconnect', $link['rel'] );
	}

	public function test_a_configured_host_that_is_not_used_gets_no_hint(): void {
		$html = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body><p>hola</p></body></html>';

		self::assertSame(
			$html,
			$this->hints( array( 'preconnect_hosts' => array( 'cdn.example.com' ) ) )->apply( $html, Context::desktop() )
		);
	}

	public function test_a_delayed_host_is_not_preconnected(): void {
		$html = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body><script src="https://www.googletagmanager.com/gtm.js"></script></body></html>';

		self::assertSame(
			$html,
			$this->hints(
				array(
					'preconnect_hosts' => array( 'www.googletagmanager.com' ),
					'delayed_hosts'    => array( 'www.googletagmanager.com' ),
				)
			)->apply( $html, Context::desktop() ),
			'a request that waits for interaction must not be warmed up'
		);
	}

	public function test_the_site_host_is_never_hinted(): void {
		$html = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body><img src="https://example.com/wp-content/uploads/a.webp"></body></html>';

		self::assertSame(
			$html,
			$this->hints( array( 'preconnect_hosts' => array( 'example.com' ) ) )->apply( $html, Context::desktop( '', 'example.com' ) )
		);
	}

	public function test_dns_prefetch_is_added_for_its_own_list(): void {
		$html = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body><a href="https://news.example.com/x">x</a><script src="https://track.example.com/t.js"></script></body></html>';

		$out  = $this->hints( array( 'dns_prefetch_hosts' => array( 'track.example.com' ) ) )->apply( $html, Context::desktop() );
		$link = $this->link_with_href( $out, '//track.example.com' );

		self::assertNotNull( $link, 'dns-prefetch uses a protocol relative URL' );
		self::assertSame( 'dns-prefetch', $link['rel'] );
		self::assertNull( $this->link_with_href( $out, '//news.example.com' ), 'only configured hosts are hinted' );
	}

	public function test_an_existing_hint_is_not_duplicated(): void {
		$html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin></head><body><link rel="stylesheet" href="https://fonts.gstatic.com/f.css"></body></html>';

		$out = $this->hints( array( 'preconnect_hosts' => array( 'fonts.gstatic.com' ) ) )->apply( $html, Context::desktop() );

		self::assertSame( 1, substr_count( $out, 'rel="preconnect"' ), 'a host that already has a hint gets no second one' );
		self::assertSame( 1, substr_count( $out, 'href="https://fonts.gstatic.com"' ) );
	}

	public function test_font_hosts_get_crossorigin(): void {
		$html = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body><style>@font-face{src:url(https://fonts.gstatic.com/a.woff2)}</style></body></html>';

		$out  = $this->hints( array( 'preconnect_hosts' => array( 'fonts.gstatic.com' ) ) )->apply( $html, Context::desktop() );
		$link = $this->link_with_href( $out, 'https://fonts.gstatic.com' );

		self::assertNotNull( $link );
		self::assertSame( 'anonymous', $link['crossorigin'] ?? '' );
	}

	public function test_suggested_hosts_skip_the_site_the_delayed_hosts_and_existing_hints(): void {
		$html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><link rel="preconnect" href="https://already.example.com"></head><body>'
			. '<script src="https://www.googletagmanager.com/gtm.js"></script>'
			. '<script src="https://connect.facebook.net/sdk.js"></script>'
			. '<img src="https://example.com/wp-content/uploads/a.webp">'
			. '<iframe src="https://player.vimeo.com/video/1"></iframe>'
			. '<a href="https://already.example.com/x">x</a>'
			. '</body></html>';

		$suggested = $this->hints( array( 'delayed_hosts' => array( 'www.googletagmanager.com' ) ) )
			->suggest_hosts( $html, Context::desktop( '', 'example.com' ) );

		self::assertSame( array( 'connect.facebook.net', 'player.vimeo.com' ), $suggested );
	}

	public function test_disabled_setting_returns_the_html_unchanged(): void {
		$html = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body><script src="https://cdn.example.com/lib.js"></script></body></html>';

		self::assertSame(
			$html,
			$this->hints(
				array(
					'resource_hints_enabled' => false,
					'preconnect_hosts'       => array( 'cdn.example.com' ),
				)
			)->apply( $html, Context::desktop() )
		);
	}
}
