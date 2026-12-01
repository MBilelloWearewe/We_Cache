<?php
/**
 * G8.4 — Fonts.
 *
 * Three things that move "Visualización de fuentes" (FOIT) out of the PSI
 * report:
 *
 *  1. preload the fonts the first render needs — a configured list, fed by the
 *     "detect first-render fonts" button ({@see Fonts::propose_preloads()});
 *  2. `font-display: swap` in the local `@font-face` rules that do not declare
 *     it ({@see Fonts::font_display_swap()}, called by the CSS minifier);
 *  3. once the Google Fonts are self-hosted, drop the remote preconnects and
 *     stylesheet ({@see Fonts::apply()} with `fonts_google_local`).
 *
 * The diagnostics side ({@see Fonts::diagnostics()}) reports what the screen
 * should warn about, e.g. `.otf`/`.ttf` files without a `woff2` twin — a real
 * case we measured on a site with a custom brand font.
 *
 * @package WeCache\Media
 */

declare(strict_types=1);

namespace WeCache\Media;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Font preloading, `font-display` and font diagnostics.
 */
// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter -- `apply( $html, $context )` is the shared API of the five media optimizers; this one does not depend on the device variant.
final class Fonts {

	/**
	 * Google Fonts hosts, no longer needed once the files are self-hosted.
	 *
	 * @var list<string>
	 */
	private const GOOGLE_HOSTS = array( 'fonts.googleapis.com', 'fonts.gstatic.com' );

	/**
	 * Formats that browsers download but that a `woff2` twin should replace.
	 *
	 * @var list<string>
	 */
	private const LEGACY_FORMATS = array( 'truetype', 'opentype', 'ttf', 'otf' );

	/**
	 * Options.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * @param Settings $settings Sanitized options.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}


	/**
	 * Inserts the font preloads and, when the fonts are local, removes the
	 * Google Fonts hints.
	 *
	 * @param string  $html    Document about to be cached.
	 * @param Context $context Device variant (unused today, kept for the shared API).
	 */
	public function apply( string $html, Context $context ): string {
		if ( ! $this->settings->fonts_enabled() || '' === trim( $html ) ) {
			return $html;
		}

		$markup = array();

		foreach ( $this->settings->fonts_preload() as $url ) {
			if ( Html::has_link( $html, 'preload', $url, 'font' ) ) {
				continue;
			}

			$type = $this->font_type( $url );

			$markup[] = '<link rel="preload" as="font" href="' . Html::escape_attribute( $url ) . '"'
				. ( '' !== $type ? ' type="' . Html::escape_attribute( $type ) . '"' : '' )
				. ' crossorigin="anonymous">';
		}

		if ( array() !== $markup ) {
			$html = Html::insert_into_head( $html, implode( "\n", $markup ) );
		}

		if ( $this->settings->fonts_google_local() ) {
			$html = $this->strip_google_font_links( $html );
		}

		return $html;
	}

	/**
	 * Adds `font-display: swap` to every `@font-face` that does not declare a
	 * `font-display` at all. An explicit `block` is an author decision and is
	 * kept.
	 *
	 * @param string $css Stylesheet contents.
	 */
	public function font_display_swap( string $css ): string {
		if ( ! $this->settings->font_display_swap() || '' === trim( $css ) ) {
			return $css;
		}

		$result = preg_replace_callback(
			'/@font-face\s*\{[^}]*\}/i',
			static function ( array $font_face ): string {
				$block = (string) $font_face[0];

				if ( 1 === preg_match( '/font-display\s*:/i', $block ) ) {
					return $block;
				}

				if ( 1 === preg_match( '/src\s*:/i', $block, $src, PREG_OFFSET_CAPTURE ) ) {
					$at = (int) $src[0][1];

					return substr( $block, 0, $at ) . 'font-display: swap;' . substr( $block, $at );
				}

				$closing = (int) strrpos( $block, '}' );

				return substr( $block, 0, $closing ) . 'font-display: swap;' . substr( $block, $closing );
			},
			$css
		);

		return is_string( $result ) ? $result : $css;
	}

	/**
	 * Every `@font-face` of a stylesheet.
	 *
	 * @param string $css Stylesheet contents.
	 *
	 * @return list<array{family: string, url: string, format: string, display_swap: bool}>
	 */
	public function font_faces( string $css ): array {
		$faces = array();

		if ( ! preg_match_all( '/@font-face\s*\{([^}]*)\}/i', $css, $matches ) ) {
			return $faces;
		}

		foreach ( $matches[1] as $block ) {
			$family = '';
			$url    = '';
			$format = '';

			if ( 1 === preg_match( '/font-family\s*:\s*([^;}]+)/i', $block, $match ) ) {
				$family = trim( $match[1], " \t\n\r\0\x0B'\"" );
			}

			if ( 1 === preg_match( '/url\(\s*([\'"]?)([^\'")]+)\1\s*\)/i', $block, $match ) ) {
				$url = trim( $match[2] );
			}

			if ( 1 === preg_match( '/format\(\s*([\'"]?)([^\'")]+)\1\s*\)/i', $block, $match ) ) {
				$format = strtolower( trim( $match[2] ) );
			}

			$faces[] = array(
				'family'       => $family,
				'url'          => $url,
				'format'       => $format,
				'display_swap' => 1 === preg_match( '/font-display\s*:\s*swap/i', $block ),
			);
		}

		return $faces;
	}

	/**
	 * What the diagnostics screen needs to say about fonts.
	 *
	 * @param string $html Document, to find remote Google Fonts.
	 * @param string $css  Local stylesheet contents (optional).
	 *
	 * @return array{google_fonts: bool, legacy_fonts: list<string>, missing_display: int}
	 */
	public function diagnostics( string $html, string $css = '' ): array {
		$google = false;

		foreach ( Html::links( $html ) as $link ) {
			if ( ! isset( $link['href'] ) ) {
				continue;
			}

			if ( in_array( Html::host_of( $link['href'] ), self::GOOGLE_HOSTS, true ) ) {
				$google = true;
			}
		}

		$faces           = $this->font_faces( $css );
		$woff2_families  = array();
		$legacy          = array();
		$missing_display = 0;

		foreach ( $faces as $face ) {
			$key = strtolower( $face['family'] );

			if ( 'woff2' === $face['format'] || str_ends_with( strtolower( $face['url'] ), '.woff2' ) ) {
				$woff2_families[ $key ] = true;
			}

			if ( ! $face['display_swap'] ) {
				++$missing_display;
			}
		}

		foreach ( $faces as $face ) {
			$key = strtolower( $face['family'] );

			if ( isset( $woff2_families[ $key ] ) || '' === $face['family'] ) {
				continue;
			}

			$is_legacy = in_array( $face['format'], self::LEGACY_FORMATS, true )
				|| 1 === preg_match( '/\.(?:otf|ttf)(?:[?#]|$)/i', $face['url'] );

			if ( $is_legacy ) {
				$legacy[ $face['family'] ] = true;
			}
		}

		return array(
			'google_fonts'    => $google,
			'legacy_fonts'    => array_keys( $legacy ),
			'missing_display' => $missing_display,
		);
	}

	/**
	 * Font families used by the rules that paint the first screen (`body` and
	 * the headings).
	 *
	 * @param string $css Stylesheet contents.
	 *
	 * @return list<string>
	 */
	public function first_render_families( string $css ): array {
		$families = array();

		if ( ! preg_match_all( '/([^{}]+)\{([^}]*)\}/', $css, $rules, PREG_SET_ORDER ) ) {
			return $families;
		}

		foreach ( $rules as $rule ) {
			$selectors = $rule[1];
			$block     = $rule[2];

			if ( ! $this->is_first_render_selector( $selectors ) ) {
				continue;
			}

			if ( 1 !== preg_match( '/font-family\s*:\s*([^;}]+)/i', $block, $match ) ) {
				continue;
			}

			$first = trim( (string) strtok( $match[1], ',' ) );
			$first = trim( $first, " \t\n\r\0\x0B'\"" );

			if ( '' !== $first ) {
				$families[] = strtolower( $first );
			}
		}

		return array_values( array_unique( $families ) );
	}

	/**
	 * The `woff2` files worth preloading for the first render.
	 *
	 * @param string $css   Stylesheet contents.
	 * @param int    $limit How many files to propose.
	 *
	 * @return list<string>
	 */
	public function propose_preloads( string $css, int $limit = 2 ): array {
		$families = $this->first_render_families( $css );
		$faces    = $this->font_faces( $css );
		$urls     = array();

		foreach ( $families as $family ) {
			foreach ( $faces as $face ) {
				if ( strtolower( $face['family'] ) !== $family ) {
					continue;
				}

				$is_woff2 = 'woff2' === $face['format'] || str_ends_with( strtolower( $face['url'] ), '.woff2' );

				if ( ! $is_woff2 || '' === $face['url'] ) {
					continue;
				}

				if ( ! in_array( $face['url'], $urls, true ) ) {
					$urls[] = $face['url'];
				}

				if ( count( $urls ) >= $limit ) {
					return $urls;
				}
			}
		}

		return $urls;
	}

	/**
	 * Removes the `<link>` tags that point at Google Fonts.
	 *
	 * @param string $html Document.
	 */
	private function strip_google_font_links( string $html ): string {
		return Html::remove_tags(
			$html,
			'link',
			static function ( \WP_HTML_Tag_Processor $processor ): bool {
				$href = $processor->get_attribute( 'href' );

				if ( ! is_string( $href ) ) {
					return false;
				}

				return in_array( Html::host_of( $href ), self::GOOGLE_HOSTS, true );
			}
		);
	}

	/**
	 * MIME type of a font file, from its extension.
	 *
	 * @param string $url Font URL.
	 */
	private function font_type( string $url ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure module: wp_parse_url() only exists with WordPress loaded and the media optimizers run in the tests without it.
		$path = strtolower( (string) parse_url( $url, PHP_URL_PATH ) );

		$types = array(
			'.woff2' => 'font/woff2',
			'.woff'  => 'font/woff',
			'.ttf'   => 'font/ttf',
			'.otf'   => 'font/otf',
		);

		foreach ( $types as $extension => $type ) {
			if ( str_ends_with( $path, $extension ) ) {
				return $type;
			}
		}

		return '';
	}

	/**
	 * True when the selector list paints text on the first screen.
	 *
	 * @param string $selectors Raw selector list.
	 */
	private function is_first_render_selector( string $selectors ): bool {
		foreach ( explode( ',', $selectors ) as $selector ) {
			$selector = strtolower( trim( $selector ) );

			if ( '' === $selector ) {
				continue;
			}

			if ( 1 === preg_match( '/^(?:body|html|h[1-6])\b/', $selector ) ) {
				return true;
			}
		}

		return false;
	}
}
