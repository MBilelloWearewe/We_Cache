<?php
/**
 * Shared base for the G8 optimizer tests (media and fonts).
 *
 * The modules under test are pure: they take an HTML string, a typed Settings
 * object and a Context (device) and return HTML. They only need the WordPress
 * HTML API, which the bootstrap loads without booting WordPress, together with
 * the HTML5 named character reference table (Divi writes its multi-view schema
 * JSON entity-encoded) and the `esc_url()` stand-in the API escapes URL
 * attributes with.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Media;

use PHPUnit\Framework\TestCase;

abstract class MediaTestCase extends TestCase {

	protected function setUp(): void {
		parent::setUp();

		we_cache_tests_load_html_api();
	}

	/**
	 * Reads a fixture from tests/fixtures/.
	 *
	 * @param string $name File name, relative to tests/fixtures/.
	 */
	protected function fixture( string $name ): string {
		$path = WE_CACHE_TESTS_DIR . '/fixtures/' . ltrim( $name, '/' );
		$html = file_get_contents( $path );

		self::assertIsString( $html, 'missing fixture: ' . $path );

		return $html;
	}

	/**
	 * Attributes of every matching tag in the document.
	 *
	 * @param string              $html     Document.
	 * @param string              $tag_name Tag to collect.
	 * @param array<int, string>  $attrs    Attribute names to read.
	 *
	 * @return array<int, array<string, string>>
	 */
	protected function tag_attributes( string $html, string $tag_name, array $attrs = array( 'src', 'srcset', 'sizes', 'loading', 'fetchpriority', 'width', 'height', 'class', 'style', 'rel', 'href', 'as', 'type', 'media', 'imagesrcset', 'imagesizes', 'crossorigin', 'name', 'content', 'charset', 'data-src', 'data-we-bg' ) ): array {
		$processor = new \WP_HTML_Tag_Processor( $html );
		$collected = array();

		while ( $processor->next_tag( array( 'tag_name' => $tag_name ) ) ) {
			$row = array();

			foreach ( $attrs as $attr ) {
				$value = $processor->get_attribute( $attr );

				if ( null !== $value ) {
					$row[ $attr ] = $value;
				}
			}

			$collected[] = $row;
		}

		return $collected;
	}

	/**
	 * The one `<img>` whose `src` matches, or null.
	 *
	 * @param string $html Source document.
	 * @param string $src  Exact src value.
	 *
	 * @return array<string, string>|null
	 */
	protected function img_with_src( string $html, string $src ): ?array {
		foreach ( $this->tag_attributes( $html, 'img' ) as $img ) {
			if ( isset( $img['src'] ) && $img['src'] === $src ) {
				return $img;
			}
		}

		return null;
	}

	/**
	 * The single `<link>` whose href matches, or null.
	 *
	 * @param string $html Source document.
	 * @param string $href Exact href value.
	 *
	 * @return array<string, string>|null
	 */
	protected function link_with_href( string $html, string $href ): ?array {
		foreach ( $this->tag_attributes( $html, 'link' ) as $link ) {
			if ( isset( $link['href'] ) && $link['href'] === $href ) {
				return $link;
			}
		}

		return null;
	}
}
