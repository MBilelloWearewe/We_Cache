<?php
/**
 * G8.3 — Missing width and height.
 *
 * An `<img>` without intrinsic size makes the browser guess, and the guess is
 * wrong once the file arrives: that is the layout shift CLS measures. The
 * module never invents data: it asks a resolver injected by the pipeline
 * (attachment metadata, then `getimagesize()` of a local file, both cached) and
 * writes what it gets.
 *
 * SVG is left alone on purpose: without the `viewBox` the aspect ratio cannot be
 * known from the URL, and a wrong size is worse than a shift.
 *
 * @package WeCache\Media
 */

declare(strict_types=1);

namespace WeCache\Media;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fills the missing dimensions of local images.
 */
// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter -- `apply( $html, $context )` is the shared API of the five media optimizers; this one does not depend on the device variant.
final class ImageDimensions {

	/**
	 * Options.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Returns [width, height] for an image URL, or null when unknown.
	 *
	 * @var callable(string): ?array{0: int, 1: int}
	 */
	private $resolver;

	/**
	 * @param Settings $settings Sanitized options.
	 * @param callable $resolver Returns [width, height] for a URL, or null.
	 */
	public function __construct( Settings $settings, callable $resolver ) {
		$this->settings = $settings;
		$this->resolver = $resolver;
	}


	/**
	 * Adds the width and height the resolver knows.
	 *
	 * @param string  $html    Document about to be cached.
	 * @param Context $context Device variant (unused today, kept for the shared API).
	 */
	public function apply( string $html, Context $context ): string {
		if ( ! $this->settings->dimensions_enabled() || '' === trim( $html ) ) {
			return $html;
		}

		$processor = new \WP_HTML_Tag_Processor( $html );
		$changed   = false;

		while ( $processor->next_tag( array( 'tag_name' => 'IMG' ) ) ) {
			$width  = trim( (string) $processor->get_attribute( 'width' ) );
			$height = trim( (string) $processor->get_attribute( 'height' ) );

			if ( '' !== $width && '' !== $height ) {
				continue;
			}

			if ( Html::is_opted_out( $processor ) ) {
				continue;
			}

			$src = trim( (string) $processor->get_attribute( 'src' ) );

			if ( '' === $src || str_starts_with( $src, 'data:' ) ) {
				continue;
			}

			if ( 1 === preg_match( '/\.svg(?:[?#]|$)/i', $src ) ) {
				continue;
			}

			$size = ( $this->resolver )( $src );

			if ( ! is_array( $size ) || ! isset( $size[0], $size[1] ) ) {
				continue;
			}

			$found_width  = (int) $size[0];
			$found_height = (int) $size[1];

			if ( $found_width <= 0 || $found_height <= 0 ) {
				continue;
			}

			if ( '' === $width ) {
				$processor->set_attribute( 'width', (string) $found_width );
				$changed = true;
			}

			if ( '' === $height ) {
				$processor->set_attribute( 'height', (string) $found_height );
				$changed = true;
			}
		}

		return $changed ? $processor->get_updated_html() : $html;
	}
}
