<?php
/**
 * The per-tag opt-out.
 *
 * A theme or a plugin can protect a single stylesheet or script from every
 * optimizer with `data-no-optimize` or the `we-cache-skip` class, without
 * touching the plugin settings. Both are read before anything else: an element
 * that opts out is never minified, deferred or delayed.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache\Optimizer\Html;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SkipMarker {

	public const ATTRIBUTE = 'data-no-optimize';

	public const CLASS_NAME = 'we-cache-skip';

	/**
	 * Whether the tag the processor is positioned on opted out.
	 *
	 * The attribute counts whatever its value (`data-no-optimize="0"` still
	 * means "do not touch this one"): its presence is the signal, not its
	 * content.
	 */
	public static function excludes( \WP_HTML_Tag_Processor $processor ): bool {
		if ( null !== $processor->get_attribute( self::ATTRIBUTE ) ) {
			return true;
		}

		try {
			return true === $processor->has_class( self::CLASS_NAME );
		} catch ( \Throwable $exception ) {
			// The tag cannot be inspected reliably: leaving it alone is the only
			// safe answer.
			return true;
		}
	}
}
