<?php
/**
 * G8.1 — The LCP image, Divi multi-view aware.
 *
 * Divi keeps one image per device inside `data-et-multi-view` and swaps it with
 * JavaScript. The cache stores one HTML document per device variant, so on the
 * mobile variant the stored `<img>` still pointed at the 1920px desktop file:
 * the browser downloads it, and only later the Divi script swaps it. That is
 * the 16 s LCP measured on a real site with SiteGround + Divi.
 *
 * What this module does with the HTML before it is stored (D10: HTML API, no
 * regex on markup):
 *
 *  1. Picks the LCP candidate: the manual URL when the meta box has one, else
 *     the Divi multi-view hero, else the biggest image of the document (the
 *     logo is never a candidate).
 *  2. Rewrites the stored candidate to the device variant (`phone`/`tablet`
 *     for the mobile cache, `desktop` for the desktop one): `src`, `srcset`,
 *     `sizes`, and the intrinsic size the chosen file actually has.
 *  3. On the mobile variant, replaces the theme's `sizes` claim with the one the
 *     layout really has (`100vw` up to the mobile breakpoint) and lists every
 *     file WordPress generated for that attachment, so the browser can pick a
 *     smaller candidate instead of the 980w one the theme forces by claiming a
 *     480px slot for a 412px viewport (G8.1, measured in PSI: 148 KB hero).
 *  4. Leaves exactly one `fetchpriority="high"` in the document.
 *  5. Removes `loading="lazy"` from the candidate and from the first N images.
 *  6. Inserts `<link rel="preload" as="image">` with `imagesrcset`/`imagesizes`
 *     right after the *first* charset/viewport declaration of `<head>`: Divi
 *     prints `<meta charset>` at byte 44 and `<meta name="viewport">` at byte
 *     ~165000 of the live home, so anchoring on the last one buried the preload
 *     behind 165 KB of markup and it lost its priority.
 *
 * @package WeCache\Media
 */

declare(strict_types=1);

namespace WeCache\Media;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hero detection and LCP hardening for the stored HTML.
 */
final class LcpImage {

	/**
	 * Below this declared area (width × height) an image is an icon, not a hero.
	 */
	private const MIN_CANDIDATE_AREA = 100000;

	/**
	 * Options.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Returns the real files WordPress generated for an image URL.
	 *
	 * The pipeline injects it (attachment metadata: `wp_get_attachment_metadata()`)
	 * and this module never invents a file: a candidate list that is empty, or that
	 * has nothing smaller than the chosen file, changes nothing.
	 *
	 * @var (callable(string): array<int, array{url: string, width: int, height: int}>)|null
	 */
	private $sources;

	/**
	 * @param Settings      $settings Sanitized options.
	 * @param callable|null $sources  Returns the generated files of an image URL, or
	 *                                an empty array when it is not an attachment.
	 */
	public function __construct( Settings $settings, ?callable $sources = null ) {
		$this->settings = $settings;
		$this->sources  = $sources;
	}

	/**
	 * Applies every G8.1 rule to the stored HTML.
	 *
	 * @param string  $html    Document about to be cached.
	 * @param Context $context Device variant of the cache entry.
	 */
	public function apply( string $html, Context $context ): string {
		if ( ! $this->settings->lcp_enabled() || '' === trim( $html ) ) {
			return $html;
		}

		$images = $this->images( $html );

		if ( array() === $images ) {
			return $html;
		}

		$candidate = $this->candidate( $images, $context );

		if ( null === $candidate ) {
			return $html;
		}

		$html = $this->prioritize( $html, $candidate );
		$html = $this->preload( $html, $candidate );

		return $html;
	}

	/**
	 * Every `<img>` of the document, with the `<source>` list of its `<picture>`.
	 *
	 * @param string $html Document.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function images( string $html ): array {
		$processor = new \WP_HTML_Tag_Processor( $html );
		$images    = array();
		$pictures  = array();
		$current   = -1;

		while ( $processor->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			$tag = strtoupper( (string) $processor->get_tag() );

			if ( ! in_array( $tag, array( 'PICTURE', 'SOURCE', 'IMG' ), true ) ) {
				continue;
			}

			if ( 'PICTURE' === $tag ) {
				$current = $processor->is_tag_closer() ? -1 : count( $pictures );

				if ( ! $processor->is_tag_closer() ) {
					$pictures[ $current ] = array();
				}

				continue;
			}

			if ( 'SOURCE' === $tag ) {
				if ( $current >= 0 ) {
					$pictures[ $current ][] = array(
						'srcset' => (string) $processor->get_attribute( 'srcset' ),
						'sizes'  => (string) $processor->get_attribute( 'sizes' ),
						'media'  => (string) $processor->get_attribute( 'media' ),
					);
				}

				continue;
			}

			$images[] = array(
				'src'           => (string) $processor->get_attribute( 'src' ),
				'srcset'        => (string) $processor->get_attribute( 'srcset' ),
				'sizes'         => (string) $processor->get_attribute( 'sizes' ),
				'width'         => (string) $processor->get_attribute( 'width' ),
				'height'        => (string) $processor->get_attribute( 'height' ),
				'class'         => (string) $processor->get_attribute( 'class' ),
				'alt'           => (string) $processor->get_attribute( 'alt' ),
				'title'         => (string) $processor->get_attribute( 'title' ),
				'loading'       => (string) $processor->get_attribute( 'loading' ),
				'fetchpriority' => (string) $processor->get_attribute( 'fetchpriority' ),
				'data-src'      => (string) $processor->get_attribute( 'data-src' ),
				'multi-view'    => (string) $processor->get_attribute( 'data-et-multi-view' ),
				'excluded'      => Html::is_opted_out( $processor ),
				'sources'       => $current >= 0 ? $pictures[ $current ] : array(),
				'picture'       => $current >= 0,
			);
		}

		return $images;
	}

	/**
	 * Builds the preload target and the attribute rewrite for the candidate.
	 *
	 * @param list<array<string, mixed>> $images Images of the document.
	 * @param Context                    $context Device variant.
	 *
	 * @return array{index: int|null, href: string, srcset: string, sizes: string, media: string, attributes: array<string, string>, remove: list<string>}|null
	 */
	private function candidate( array $images, Context $context ): ?array {
		$manual = $this->settings->lcp_image_url();
		$index  = null;

		if ( '' !== $manual ) {
			$index = $this->manual_index( $images, $manual );

			if ( null === $index ) {
				// The box wins even when the image is not in the document: the
				// page is preloaded anyway, that is what the author asked for.
				return array(
					'index'      => null,
					'href'       => $manual,
					'srcset'     => '',
					'sizes'      => '',
					'media'      => '',
					'attributes' => array(),
					'remove'     => array(),
				);
			}
		} else {
			$index = $this->best_index( $images );
		}

		if ( null === $index ) {
			return null;
		}

		$image   = $images[ $index ];
		$variant = '' !== trim( (string) $image['multi-view'] ) ? $this->variant( (string) $image['multi-view'], $context ) : null;
		$href    = (string) $image['src'];
		$srcset  = (string) $image['srcset'];
		$sizes   = (string) $image['sizes'];
		$media   = '';
		$rewrite = array();
		$remove  = array();

		if ( null !== $variant ) {
			if ( $context->is_mobile() ) {
				// Divi re-applies the payload's own attributes after load, so a stored page
				// that promised a different candidate is paid twice: the browser downloads
				// the file the plugin chose and then the one the swap imposes (measured
				// in staging: two hero requests, LCP 9,0 s against 7,0 s before the
				// rewrite).
				// One file, the payload's own, and the preload claims exactly it.
				$href     = $variant['src'];
				$srcset   = '';
				$sizes    = '';
				$rewrite  = array( 'src' => $href );
				$remove[] = 'srcset';
				$remove[] = 'sizes';

				$size = $this->size_from_url( $href ) ?? $this->resolved_size( $href );

				if ( null !== $size && $size[1] > 0 ) {
					$rewrite['width']  = (string) $size[0];
					$rewrite['height'] = (string) $size[1];
				}
			} else {
				$srcset = $variant['srcset'];
				$sizes  = $variant['sizes'];
				$href   = $this->pick_url( $variant['src'], $variant['srcset'], $context );

				$rewrite = array( 'src' => $href );

				if ( '' !== $srcset ) {
					$rewrite['srcset'] = $srcset;
				} elseif ( '' !== trim( (string) $image['srcset'] ) ) {
					// The device variant is a single file: keeping the other variant's
					// `srcset` would let the browser download a third file.
					$remove[] = 'srcset';
					$remove[] = 'sizes';
				}

				if ( '' !== $sizes && ! in_array( 'sizes', $remove, true ) ) {
					$rewrite['sizes'] = $sizes;
				}

				$size = $this->size_from_url( $href );

				if ( null !== $size ) {
					$rewrite['width']  = (string) $size[0];
					$rewrite['height'] = (string) $size[1];
				}
			}
		} elseif ( '' !== $manual ) {
			$href = $manual;

			// A preload claims a file for the whole breakpoint: only keep the
			// `imagesrcset` when the manual URL is one of its candidates, or the
			// browser would download a second file for the same image.
			if ( false === strpos( $srcset, $manual ) ) {
				$srcset = '';
				$sizes  = '';
			}
		} elseif ( ! empty( $image['picture'] ) && is_array( $image['sources'] ) && array() !== $image['sources'] ) {
			$source = $this->pick_source( $image['sources'], $context );

			if ( null !== $source ) {
				$srcset = $source['srcset'];
				$sizes  = $source['sizes'];
				$media  = $source['media'];
				$href   = $this->pick_url( (string) $image['src'], $srcset, $context );

				if ( '' === trim( $href ) ) {
					$href = (string) $image['src'];
				}
			}
		} elseif ( '' !== trim( (string) $image['srcset'] ) ) {
			$href = $this->pick_url( (string) $image['src'], (string) $image['srcset'], $context );
		}

		// G8.1: the theme's `sizes` describes the slot, and the hero fills the
		// viewport. When WordPress has smaller files, list them and describe the real
		// slot, so a 412px viewport can pick a 480w or 768w file instead of the 980w
		// one it was forced into by `480px` × DPR.
		//
		// A Divi multi-view image on the mobile variant is skipped: its payload owns the
		// attributes and re-applies them at runtime, so a second candidate would only be
		// downloaded, never painted.
		$better = null !== $variant && $context->is_mobile() ? null : $this->layout_sources( $href, $context );

		if ( null !== $better ) {
			$srcset            = $better['srcset'];
			$sizes             = $better['sizes'];
			$rewrite['srcset'] = $srcset;
			$rewrite['sizes']  = $sizes;
			$remove            = array_values( array_diff( $remove, array( 'srcset', 'sizes' ) ) );
		}

		return array(
			'index'      => $index,
			'href'       => $href,
			'srcset'     => $srcset,
			'sizes'      => $sizes,
			'media'      => $media,
			'attributes' => $rewrite,
			'remove'     => $remove,
		);
	}

	/**
	 * A `srcset` plus `sizes` built from the files WordPress really generated.
	 *
	 * Only on the mobile variant, and only when the injected resolver knows at least
	 * one generated file smaller than the chosen one: the desktop hero already
	 * ships a correct `srcset` (desktop LCP is 1,4 s on the live site) and this
	 * module never invents a file.
	 *
	 * @param string  $href    Chosen file.
	 * @param Context $context Device variant.
	 *
	 * @return array{srcset: string, sizes: string}|null
	 */
	private function layout_sources( string $href, Context $context ): ?array {
		if ( null === $this->sources || ! $context->is_mobile() ) {
			return null;
		}

		$candidates = $this->real_candidates( $href );

		if ( array() === $candidates ) {
			return null;
		}

		$chosen  = $this->size_from_url( $href );
		$smaller = false;

		foreach ( $candidates as $candidate ) {
			if ( null !== $chosen && $candidate['width'] < $chosen[0] ) {
				$smaller = true;
				break;
			}
		}

		if ( ! $smaller ) {
			return null;
		}

		$parts = array();
		$last  = 0;

		foreach ( $candidates as $candidate ) {
			$parts[] = $candidate['url'] . ' ' . $candidate['width'] . 'w';
			$last    = max( $last, $candidate['width'] );
		}

		return array(
			'srcset' => implode( ', ', $parts ),
			// The slot the hero occupies on this variant: the whole viewport up to the
			// mobile breakpoint (Divi's 980), and the biggest generated file past it.
			'sizes'  => sprintf( '(max-width: %dpx) 100vw, %dpx', $this->settings->mobile_max_width(), $last ),
		);
	}

	/**
	 * Intrinsic size of a file the injected resolver knows, or `null`.
	 *
	 * Used for a file whose name carries no `-WxH` suffix (Divi's own mobile hero, for
	 * example): the metadata knows its real size, and an `<img>` without one reserves
	 * the wrong box.
	 *
	 * @param string $url File URL.
	 * @return array{0: int, 1: int}|null
	 */
	private function resolved_size( string $url ): ?array {
		if ( null === $this->sources || '' === trim( $url ) ) {
			return null;
		}

		foreach ( (array) call_user_func( $this->sources, $url ) as $candidate ) {
			if ( ! is_array( $candidate ) || ! isset( $candidate['url'], $candidate['width'] ) ) {
				continue;
			}

			if ( trim( (string) $candidate['url'] ) !== trim( $url ) ) {
				continue;
			}

			$width  = (int) $candidate['width'];
			$height = (int) ( $candidate['height'] ?? 0 );

			return $width > 0 ? array( $width, $height ) : null;
		}

		return null;
	}

	/**
	 * Every candidate with a known width: the generated files plus the chosen one.
	 *
	 * The chosen file is added even when the metadata does not list it (Divi's own
	 * size may not be a registered image size): a `srcset` never drops the file the
	 * `src` points at, or the browser would download a second one.
	 *
	 * @param string $href Chosen file.
	 *
	 * @return list<array{url: string, width: int}>
	 */
	private function real_candidates( string $href ): array {
		$by_url   = array();
		$resolver = $this->sources;

		if ( null !== $resolver ) {
			$generated = $resolver( $href );

			foreach ( is_array( $generated ) ? $generated : array() as $candidate ) {
				if ( ! is_array( $candidate ) || ! isset( $candidate['url'], $candidate['width'] ) ) {
					continue;
				}

				$url   = trim( (string) $candidate['url'] );
				$width = (int) $candidate['width'];

				if ( '' === $url || $width <= 0 ) {
					continue;
				}

				$by_url[ $url ] = $width;
			}
		}

		$href = trim( $href );
		$size = $this->size_from_url( $href );

		if ( '' !== $href && null !== $size && ! isset( $by_url[ $href ] ) ) {
			$by_url[ $href ] = $size[0];
		}

		if ( array() === $by_url ) {
			return array();
		}

		asort( $by_url );

		$candidates = array();

		foreach ( $by_url as $url => $width ) {
			$candidates[] = array(
				'url'   => (string) $url,
				'width' => (int) $width,
			);
		}

		return $candidates;
	}

	/**
	 * Index of the image whose `src`, `srcset` or Divi schema contains the
	 * manual URL.
	 *
	 * @param list<array<string, mixed>> $images Images of the document.
	 * @param string                     $url    Manual URL.
	 */
	private function manual_index( array $images, string $url ): ?int {
		foreach ( $images as $index => $image ) {
			$haystack = (string) $image['src'] . ' ' . (string) $image['srcset'] . ' ' . (string) $image['multi-view'];

			if ( false !== strpos( $haystack, $url ) ) {
				return $index;
			}
		}

		return null;
	}

	/**
	 * Index of the biggest eligible image, or null.
	 *
	 * @param list<array<string, mixed>> $images Images of the document.
	 */
	private function best_index( array $images ): ?int {
		$best      = null;
		$best_area = 0;

		foreach ( $images as $index => $image ) {
			if ( true === $image['excluded'] || $this->is_placeholder( $image ) || $this->looks_like_logo( $image ) ) {
				continue;
			}

			if ( '' === trim( (string) $image['src'] ) && '' === trim( (string) $image['srcset'] ) && '' === trim( (string) $image['multi-view'] ) ) {
				continue;
			}

			$area = (int) $image['width'] * (int) $image['height'];

			if ( $area < self::MIN_CANDIDATE_AREA ) {
				continue;
			}

			if ( $area > $best_area ) {
				$best      = $index;
				$best_area = $area;
			}
		}

		return $best;
	}

	/**
	 * True for a lazy loader placeholder (a 1×1 or data URI that only paints
	 * until the real `data-src` is swapped in).
	 *
	 * @param array<string, mixed> $image Image record.
	 */
	private function is_placeholder( array $image ): bool {
		$src = trim( (string) $image['src'] );

		if ( '' !== trim( (string) $image['data-src'] ) && ( '' === $src || str_starts_with( $src, 'data:' ) ) ) {
			return true;
		}

		if ( str_starts_with( $src, 'data:' ) ) {
			return true;
		}

		return '1' === (string) $image['width'] && '1' === (string) $image['height'];
	}

	/**
	 * The logo is never the hero, however big it is declared.
	 *
	 * @param array<string, mixed> $image Image record.
	 */
	private function looks_like_logo( array $image ): bool {
		$haystack = strtolower( (string) $image['src'] . ' ' . (string) $image['class'] . ' ' . (string) $image['alt'] . ' ' . (string) $image['title'] );

		return false !== strpos( $haystack, 'logo' );
	}

	/**
	 * Reads the Divi multi-view schema and returns the device variant.
	 *
	 * @param string  $json    Decoded attribute value of `data-et-multi-view`.
	 * @param Context $context Device variant.
	 *
	 * @return array{src: string, srcset: string, sizes: string}|null
	 */
	private function variant( string $json, Context $context ): ?array {
		$data = json_decode( $json, true );

		if ( ! is_array( $data ) ) {
			return null;
		}

		$attrs = null;

		if ( isset( $data['schema']['attrs'] ) && is_array( $data['schema']['attrs'] ) ) {
			$attrs = $data['schema']['attrs'];
		} elseif ( isset( $data['attrs'] ) && is_array( $data['attrs'] ) ) {
			$attrs = $data['attrs'];
		}

		if ( null === $attrs ) {
			return null;
		}

		$order = $context->is_mobile() ? array( 'phone', 'tablet', 'desktop' ) : array( 'desktop', 'tablet', 'phone' );

		foreach ( $order as $device ) {
			if ( ! isset( $attrs[ $device ] ) || ! is_array( $attrs[ $device ] ) ) {
				continue;
			}

			$variant = $attrs[ $device ];
			$src     = isset( $variant['src'] ) && is_string( $variant['src'] ) ? $variant['src'] : '';

			if ( '' === $src ) {
				continue;
			}

			return array(
				'src'    => $src,
				'srcset' => isset( $variant['srcset'] ) && is_string( $variant['srcset'] ) ? $variant['srcset'] : '',
				'sizes'  => isset( $variant['sizes'] ) && is_string( $variant['sizes'] ) ? $variant['sizes'] : '',
			);
		}

		return null;
	}

	/**
	 * Chooses the file of a `srcset` a device will really render.
	 *
	 * On the mobile variant no file wider than the mobile breakpoint is worth
	 * downloading: the biggest candidate that fits is the one that is painted.
	 *
	 * @param string  $fallback `src` value, used when `srcset` has no widths.
	 * @param string  $srcset   `srcset` value.
	 * @param Context $context  Device variant.
	 */
	private function pick_url( string $fallback, string $srcset, Context $context ): string {
		$candidates = $this->parse_srcset( $srcset );

		if ( array() === $candidates ) {
			return $fallback;
		}

		$cap      = $context->is_mobile() ? $this->settings->mobile_max_width() : null;
		$best     = null;
		$best_w   = -1;
		$smallest = null;
		$small_w  = PHP_INT_MAX;

		foreach ( $candidates as $candidate ) {
			if ( null === $candidate['width'] ) {
				continue;
			}

			if ( $candidate['width'] < $small_w ) {
				$smallest = $candidate;
				$small_w  = $candidate['width'];
			}

			if ( null !== $cap && $candidate['width'] > $cap ) {
				continue;
			}

			if ( $candidate['width'] > $best_w ) {
				$best   = $candidate;
				$best_w = $candidate['width'];
			}
		}

		if ( null !== $best ) {
			return $best['url'];
		}

		return null !== $smallest ? $smallest['url'] : $fallback;
	}

	/**
	 * Parses a `srcset` into URL + width pairs. Density descriptors are kept
	 * with a null width.
	 *
	 * @param string $srcset Srcset attribute.
	 *
	 * @return list<array{url: string, width: int|null}>
	 */
	private function parse_srcset( string $srcset ): array {
		$candidates = array();

		foreach ( explode( ',', $srcset ) as $candidate ) {
			$candidate = trim( $candidate );

			if ( '' === $candidate ) {
				continue;
			}

			$parts = preg_split( '/\s+/', $candidate );

			if ( ! is_array( $parts ) ) {
				continue;
			}

			$url = trim( (string) array_shift( $parts ) );

			if ( '' === $url ) {
				continue;
			}

			$width = null;

			foreach ( $parts as $descriptor ) {
				if ( 1 === preg_match( '/^([0-9]+)w$/', $descriptor, $match ) ) {
					$width = (int) $match[1];
					break;
				}
			}

			$candidates[] = array(
				'url'   => $url,
				'width' => $width,
			);
		}

		return $candidates;
	}

	/**
	 * Picks the `<source>` of a `<picture>` that matches the device variant.
	 *
	 * @param array<int, array<string, string>> $sources Sources of the picture.
	 * @param Context                           $context Device variant.
	 *
	 * @return array{srcset: string, sizes: string, media: string}|null
	 */
	private function pick_source( array $sources, Context $context ): ?array {
		$max_width = null;
		$min_width = null;

		foreach ( $sources as $source ) {
			$srcset = isset( $source['srcset'] ) ? (string) $source['srcset'] : '';

			if ( '' === trim( $srcset ) ) {
				continue;
			}

			$media = isset( $source['media'] ) ? (string) $source['media'] : '';

			if ( false !== stripos( $media, 'max-width' ) ) {
				$max_width = $source;
				continue;
			}

			if ( false !== stripos( $media, 'min-width' ) ) {
				$min_width = $source;
				continue;
			}
		}

		$picked = $context->is_mobile() ? ( $max_width ?? $min_width ) : ( $min_width ?? $max_width );

		if ( null === $picked ) {
			// No media queries: the first source with a srcset is the one the
			// browser uses, as the last one wins nothing.
			foreach ( $sources as $source ) {
				if ( isset( $source['srcset'] ) && '' !== trim( (string) $source['srcset'] ) ) {
					$picked = $source;
					break;
				}
			}
		}

		if ( null === $picked ) {
			return null;
		}

		return array(
			'srcset' => (string) ( $picked['srcset'] ?? '' ),
			'sizes'  => (string) ( $picked['sizes'] ?? '' ),
			'media'  => (string) ( $picked['media'] ?? '' ),
		);
	}

	/**
	 * Intrinsic size encoded in a WordPress image URL (`-980x1508.webp`).
	 *
	 * @param string $url Image URL.
	 *
	 * @return array{0: int, 1: int}|null
	 */
	private function size_from_url( string $url ): ?array {
		if ( 1 !== preg_match( '/-([0-9]+)x([0-9]+)\.[a-z0-9]+(?:[?#]|$)/i', $url, $match ) ) {
			return null;
		}

		return array( (int) $match[1], (int) $match[2] );
	}

	/**
	 * One `fetchpriority="high"`, no lazy on the candidate or the first N
	 * images, and the candidate rewritten to the device variant.
	 *
	 * @param string                                                                                                  $html      Document.
	 * @param array{index: int|null, href: string, srcset: string, sizes: string, media: string, attributes: array<string, string>, remove: list<string>} $candidate Candidate.
	 */
	private function prioritize( string $html, array $candidate ): string {
		$processor = new \WP_HTML_Tag_Processor( $html );
		$eager     = $this->settings->lcp_priority_images();
		$index     = 0;
		$changed   = false;

		while ( $processor->next_tag( array( 'tag_name' => 'IMG' ) ) ) {
			$current = $index;
			++$index;

			if ( null !== $candidate['index'] && $current === $candidate['index'] ) {
				foreach ( $candidate['attributes'] as $name => $value ) {
					if ( $processor->get_attribute( $name ) !== $value ) {
						$processor->set_attribute( $name, $value );
						$changed = true;
					}
				}

				foreach ( $candidate['remove'] as $name ) {
					if ( null !== $processor->get_attribute( $name ) ) {
						$processor->remove_attribute( $name );
						$changed = true;
					}
				}

				if ( 'lazy' === strtolower( trim( (string) $processor->get_attribute( 'loading' ) ) ) ) {
					$processor->remove_attribute( 'loading' );
					$changed = true;
				}

				if ( 'high' !== $processor->get_attribute( 'fetchpriority' ) ) {
					$processor->set_attribute( 'fetchpriority', 'high' );
					$changed = true;
				}

				continue;
			}

			if ( 'high' === strtolower( trim( (string) $processor->get_attribute( 'fetchpriority' ) ) ) ) {
				// Only one image may claim to be the LCP candidate; another
				// `high` competes with the hero for bandwidth.
				$processor->remove_attribute( 'fetchpriority' );
				$changed = true;
			}

			if ( $current < $eager && 'lazy' === strtolower( trim( (string) $processor->get_attribute( 'loading' ) ) ) ) {
				$processor->remove_attribute( 'loading' );
				$changed = true;
			}
		}

		return $changed ? $processor->get_updated_html() : $html;
	}

	/**
	 * Inserts the image preload as early in `<head>` as the document allows.
	 *
	 * `Html::insert_into_head( $html, $markup, true )` anchors on the *first*
	 * charset/viewport declaration instead of the last one. On the live home Divi
	 * prints `<meta charset>` at byte 44 and `<meta name="viewport">` at byte
	 * 165403, so the old anchor put the preload behind 165 KB of markup: a preload
	 * that late competes with the CSS and the scripts that already started, which is
	 * exactly the priority it exists to win.
	 *
	 * @param string                                                                                                  $html      Document.
	 * @param array{index: int|null, href: string, srcset: string, sizes: string, media: string, attributes: array<string, string>, remove: list<string>} $candidate Candidate.
	 */
	private function preload( string $html, array $candidate ): string {
		$href = trim( $candidate['href'] );

		if ( '' === $href ) {
			return $html;
		}

		if ( Html::has_link( $html, 'preload', $href, 'image' ) ) {
			return $html;
		}

		$parts = array(
			'rel="preload"',
			'as="image"',
			'href="' . Html::escape_attribute( $href ) . '"',
		);

		if ( '' !== trim( $candidate['srcset'] ) ) {
			$parts[] = 'imagesrcset="' . Html::escape_attribute( $candidate['srcset'] ) . '"';

			if ( '' !== trim( $candidate['sizes'] ) ) {
				$parts[] = 'imagesizes="' . Html::escape_attribute( $candidate['sizes'] ) . '"';
			}
		}

		if ( '' !== trim( $candidate['media'] ) ) {
			$parts[] = 'media="' . Html::escape_attribute( $candidate['media'] ) . '"';
		}

		$parts[] = 'fetchpriority="high"';

		return Html::insert_into_head( $html, '<link ' . implode( ' ', $parts ) . '>', true );
	}
}
