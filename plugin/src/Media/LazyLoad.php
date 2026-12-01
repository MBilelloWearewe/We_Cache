<?php
/**
 * G8.2 — Lazyload.
 *
 * Native `loading="lazy"` for images and iframes below the fold, plus the
 * opt-in background lazyloader for Divi sections with an inline
 * `background-image` (off by default: it hides the background until the
 * IntersectionObserver runs, which can hurt the LCP itself).
 *
 * Nothing here delays a resource the first paint needs: the LCP candidate and
 * the first N images stay eager, explicit `loading="eager"` is respected, and
 * Divi sliders (`et_pb_slider`) are excluded because the slider measures its
 * slides before the lazy images have a size.
 *
 * @package WeCache\Media
 */

declare(strict_types=1);

namespace WeCache\Media;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Native lazyload and the optional background loader.
 */
final class LazyLoad {

	/**
	 * Asset file of the background loader.
	 */
	private const BACKGROUND_SCRIPT = 'lazy-bg.js';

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
	 * Applies the lazyload rules to the stored HTML.
	 *
	 * @param string  $html    Document about to be cached.
	 * @param Context $context Device variant (the assets URL comes from here).
	 */
	public function apply( string $html, Context $context ): string {
		if ( ! $this->settings->lazyload_enabled() || '' === trim( $html ) ) {
			return $html;
		}

		$html = $this->lazyload_elements( $html );

		if ( $this->settings->lazyload_backgrounds() && '' !== $context->assets_url() ) {
			$html = $this->lazyload_backgrounds( $html, $context );
		}

		return $html;
	}

	/**
	 * Adds `loading="lazy"` to images and iframes that can wait.
	 *
	 * @param string $html Document.
	 */
	private function lazyload_elements( string $html ): string {
		$processor  = new \WP_HTML_Tag_Processor( $html );
		$exclusions = $this->settings->lazyload_exclusions();
		$skip       = $this->settings->lazyload_skip_images();
		$ancestors  = array();
		$image      = 0;
		$changed    = false;

		while ( $processor->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			$tag = strtoupper( (string) $processor->get_tag() );

			if ( ! in_array( $tag, array( 'DIV', 'SECTION', 'IMG', 'IFRAME' ), true ) ) {
				continue;
			}

			if ( 'DIV' === $tag || 'SECTION' === $tag ) {
				if ( $processor->is_tag_closer() ) {
					array_pop( $ancestors );
				} else {
					$ancestors[] = strtolower( (string) $processor->get_attribute( 'class' ) );
				}

				continue;
			}

			$current = null;

			if ( 'IMG' === $tag ) {
				$current = $image;
				++$image;
			}

			if ( $this->must_wait( $processor, $ancestors, $exclusions, $current, $skip ) ) {
				continue;
			}

			if ( null !== $processor->get_attribute( 'loading' ) ) {
				continue;
			}

			$processor->set_attribute( 'loading', 'lazy' );
			$changed = true;
		}

		return $changed ? $processor->get_updated_html() : $html;
	}

	/**
	 * Whether this element must not be lazy loaded.
	 *
	 * @param \WP_HTML_Tag_Processor $processor  Current tag.
	 * @param list<string>           $ancestors  Class attribute of the open DIV/SECTION elements.
	 * @param list<string>           $exclusions Configured exclusion classes.
	 * @param int|null               $image      Image ordinal, null for iframes.
	 * @param int                    $skip       How many first images stay eager.
	 */
	private function must_wait( \WP_HTML_Tag_Processor $processor, array $ancestors, array $exclusions, ?int $image, int $skip ): bool {
		if ( Html::is_opted_out( $processor ) ) {
			return true;
		}

		if ( $this->in_excluded_tree( $processor, $ancestors, $exclusions ) ) {
			return true;
		}

		if ( 'high' === strtolower( trim( (string) $processor->get_attribute( 'fetchpriority' ) ) ) ) {
			return true;
		}

		$src      = trim( (string) $processor->get_attribute( 'src' ) );
		$data_src = trim( (string) $processor->get_attribute( 'data-src' ) );

		if ( '' !== $data_src && ( '' === $src || str_starts_with( $src, 'data:' ) ) ) {
			// A lazy loader already owns this element.
			return true;
		}

		if ( '' === $src || str_starts_with( $src, 'data:' ) ) {
			return true;
		}

		return null !== $image && $image < $skip;
	}

	/**
	 * True when the element or one of its open ancestors carries an excluded
	 * class.
	 *
	 * @param \WP_HTML_Tag_Processor $processor  Current tag.
	 * @param list<string>           $ancestors  Open DIV/SECTION classes.
	 * @param list<string>           $exclusions Configured classes.
	 */
	private function in_excluded_tree( \WP_HTML_Tag_Processor $processor, array $ancestors, array $exclusions ): bool {
		if ( array() === $exclusions ) {
			return false;
		}

		$self = strtolower( (string) $processor->get_attribute( 'class' ) );
		$tree = array_merge( $ancestors, array( $self ) );

		foreach ( $tree as $classes ) {
			$list = preg_split( '/\s+/', $classes );

			if ( ! is_array( $list ) ) {
				continue;
			}

			foreach ( $exclusions as $exclusion ) {
				if ( in_array( strtolower( $exclusion ), $list, true ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Moves inline Divi backgrounds to `data-we-bg` and injects the loader.
	 *
	 * @param string  $html    Document.
	 * @param Context $context Device variant, for the assets URL.
	 */
	private function lazyload_backgrounds( string $html, Context $context ): string {
		$processor  = new \WP_HTML_Tag_Processor( $html );
		$exclusions = $this->settings->lazyload_exclusions();
		$ancestors  = array();
		$changed    = false;

		while ( $processor->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			$tag = strtoupper( (string) $processor->get_tag() );

			if ( 'DIV' !== $tag && 'SECTION' !== $tag ) {
				continue;
			}

			if ( $processor->is_tag_closer() ) {
				array_pop( $ancestors );
				continue;
			}

			$classes     = strtolower( (string) $processor->get_attribute( 'class' ) );
			$ancestors[] = $classes;

			if ( $this->in_excluded_tree( $processor, array_slice( $ancestors, 0, -1 ), $exclusions ) ) {
				continue;
			}

			$style = (string) $processor->get_attribute( 'style' );

			if ( '' === trim( $style ) || false === stripos( $style, 'background-image' ) ) {
				continue;
			}

			$url = $this->background_url( $style );

			if ( null === $url ) {
				continue;
			}

			$remaining = $this->without_background_image( $style );

			if ( '' === trim( $remaining ) ) {
				$processor->remove_attribute( 'style' );
			} else {
				$processor->set_attribute( 'style', $remaining );
			}

			$processor->set_attribute( 'data-we-bg', $url );
			$processor->add_class( 'we-cache-bg' );
			$changed = true;
		}

		$html = $changed ? $processor->get_updated_html() : $html;

		if ( ! $changed || false !== strpos( $html, self::BACKGROUND_SCRIPT ) ) {
			return $html;
		}

		// phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- The background loader is part of the cached HTML, not of WordPress' enqueue graph: no script handle exists when the drop-in serves the page.
		$script = '<script src="' . Html::escape_attribute( $context->asset( self::BACKGROUND_SCRIPT ) ) . '" defer></script>';
		$at     = stripos( $html, '</body>' );

		if ( false !== $at ) {
			return substr( $html, 0, (int) $at ) . $script . substr( $html, (int) $at );
		}

		return $html . $script;
	}

	/**
	 * URL of the `background-image` declaration, or null.
	 *
	 * @param string $style Inline style attribute.
	 */
	private function background_url( string $style ): ?string {
		if ( 1 !== preg_match( '/background-image\s*:\s*url\(\s*([\'"]?)([^\'")]+)\1\s*\)/i', $style, $match ) ) {
			return null;
		}

		$url = trim( $match[2] );

		return '' === $url ? null : $url;
	}

	/**
	 * Inline style without its `background-image` declaration.
	 *
	 * @param string $style Inline style attribute.
	 */
	private function without_background_image( string $style ): string {
		$kept = array();

		foreach ( explode( ';', $style ) as $declaration ) {
			if ( '' === trim( $declaration ) ) {
				continue;
			}

			$name = strtolower( trim( (string) strtok( $declaration, ':' ) ) );

			if ( 'background-image' === $name ) {
				continue;
			}

			$kept[] = trim( $declaration );
		}

		return implode( ';', $kept );
	}
}
