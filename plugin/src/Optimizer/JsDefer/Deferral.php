<?php
/**
 * Adds `defer` to the scripts that can wait, and to no others (G7.3).
 *
 * Deferral keeps the page from blocking on scripts while still downloading them,
 * which is why it must be conservative: a script that something inline depends on
 * has to run when WordPress printed it. The rules, in the order they are applied:
 *
 * - jQuery, its migrate shim and the consent plugin are never deferred (default
 *   exclusions, editable);
 * - a script whose handle has an inline `-js-before`/`-js-after` companion is not
 *   deferred, because `wp_add_inline_script()` prints that companion right there;
 * - `type="module"`, `async`, an existing `defer` and `nomodule` are left alone:
 *   they already say what they want;
 * - a third-party script that the delay optimizer (G7.4) owns is not deferred
 *   either — downloading a tracker early is the cost deferral does not remove;
 * - other third parties are only deferred when the site explicitly asks for it,
 *   because the default is to leave them to the delay optimizer.
 *
 * Same-site URLs are recognised whatever their spelling (`www.`, `http`, a
 * protocol-relative `//host`, a root-relative path), so a CDN copy of the site's
 * own assets is treated as local.
 *
 * Off: nothing changes. On a page cached before an upgrade, the marker attribute
 * makes a second run a no-op.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache\Optimizer\JsDefer;

use WeCache\Optimizer\Context;
use WeCache\Optimizer\Html\SkipMarker;
use WeCache\Optimizer\Settings\JsDeferSettings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Deferral {

	public const MARKER_VALUE = 'defer-js';

	/**
	 * Inline companions WordPress prints next to a script handle, and the length
	 * of the suffix that has to be stripped to get the handle back.
	 */
	private const INLINE_SUFFIXES = array(
		'-js-after'  => 9,
		'-js-before' => 10,
	);

	/**
	 * Adds `defer` to the local scripts that can wait for the HTML.
	 *
	 * @param string           $html     Document as WordPress produced it.
	 * @param Context          $context  Where the site lives.
	 * @param JsDeferSettings  $settings Typed G7.3 settings.
	 */
	public function apply( string $html, Context $context, JsDeferSettings $settings ): string {
		if ( ! $settings->enabled() || '' === trim( $html ) ) {
			return $html;
		}

		$dependent_handles = self::inline_dependents( $html );
		$processor         = new \WP_HTML_Tag_Processor( $html );
		$changed           = false;

		while ( $processor->next_tag( array( 'tag_name' => 'script' ) ) ) {
			if ( ! $this->should_defer( $processor, $context, $settings, $dependent_handles ) ) {
				continue;
			}

			// Core prepends new attributes, so the last one set reads first.
			$processor->set_attribute( 'data-we-cache', self::MARKER_VALUE );
			$processor->set_attribute( 'defer', true );

			$changed = true;
		}

		return $changed ? $processor->get_updated_html() : $html;
	}

	/**
	 * Handles that have an inline companion somewhere on the page.
	 *
	 * @return array<string, true>
	 */
	private static function inline_dependents( string $html ): array {
		$handles = array();
		$probe   = new \WP_HTML_Tag_Processor( $html );

		while ( $probe->next_tag( array( 'tag_name' => 'script' ) ) ) {
			if ( null !== $probe->get_attribute( 'src' ) ) {
				continue;
			}

			$id = $probe->get_attribute( 'id' );

			if ( ! is_string( $id ) ) {
				continue;
			}

			foreach ( self::INLINE_SUFFIXES as $suffix => $length ) {
				if ( str_ends_with( $id, $suffix ) ) {
					$handles[ substr( $id, 0, -$length ) ] = true;
				}
			}
		}

		return $handles;
	}

	/**
	 * @param array<string, true> $dependent_handles Handles with an inline companion.
	 */
	private function should_defer( \WP_HTML_Tag_Processor $processor, Context $context, JsDeferSettings $settings, array $dependent_handles ): bool {
		$src = $processor->get_attribute( 'src' );

		if ( ! is_string( $src ) || '' === trim( $src ) || SkipMarker::excludes( $processor ) ) {
			return false;
		}

		if ( null !== $processor->get_attribute( 'data-we-cache' ) ) {
			return false;
		}

		foreach ( array( 'async', 'defer', 'nomodule' ) as $attribute ) {
			if ( null !== $processor->get_attribute( $attribute ) ) {
				return false;
			}
		}

		$type = $processor->get_attribute( 'type' );

		if ( is_string( $type ) && ! in_array( strtolower( trim( $type ) ), array( '', 'text/javascript', 'application/javascript' ), true ) ) {
			return false;
		}

		$handle = self::handle( $processor );

		if ( null !== $handle && isset( $dependent_handles[ $handle ] ) ) {
			return false;
		}

		if ( self::matches( $src, $settings->exclude_patterns() ) ) {
			return false;
		}

		if ( $context->is_external( $src ) ) {
			return $settings->defer_external() && ! self::matches( $src, $settings->external_patterns() );
		}

		return true;
	}

	/**
	 * The WordPress handle behind a script id (`my-plugin-js` → `my-plugin`).
	 */
	private static function handle( \WP_HTML_Tag_Processor $processor ): ?string {
		$id = $processor->get_attribute( 'id' );

		if ( ! is_string( $id ) || ! str_ends_with( $id, '-js' ) ) {
			return null;
		}

		return substr( $id, 0, -3 );
	}

	/**
	 * @param list<string> $patterns
	 */
	private static function matches( string $url, array $patterns ): bool {
		foreach ( $patterns as $pattern ) {
			if ( '' !== $pattern && str_contains( strtolower( $url ), strtolower( $pattern ) ) ) {
				return true;
			}
		}

		return false;
	}
}
