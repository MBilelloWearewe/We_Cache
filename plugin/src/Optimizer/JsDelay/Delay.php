<?php
/**
 * Delays third-party scripts until the visitor interacts with the page (G7.4).
 *
 * This is the biggest lever on total blocking time for a site that carries a tag
 * manager and three pixels, and also the riskiest optimizer here, so the defaults
 * are an allow list of known third parties and a list of things that must never be
 * delayed:
 *
 * - the WebToffee consent scripts (`gcm.min.js`, `script.min.js`) and anything
 *   whose URL, id or code mentions a consent manager. Consent has to be in place
 *   before a tag fires, never after;
 * - jQuery and the page's own bootstrap code (inline scripts are only delayed when
 *   they belong to a delayed library, see `inline_patterns`);
 * - `type="module"` and `nomodule`, JSON-LD, templates, speculation rules: their
 *   `type` is not plain JavaScript and the loader must not pretend it is.
 *
 * A delayed script keeps its place in the document: the `src` becomes `data-src`
 * and the `type` becomes `text/we-cache-delay`, which the browser ignores. The
 * loader (`assets/js/delay.js`) is inserted once, right before the first delayed
 * script, and re-creates them in document order on the first interaction or after
 * the configured timeout — order matters for `dataLayer`, for pixels and for the
 * libraries that read each other's globals.
 *
 * Re-running it is a no-op: an already rewritten tag has a `type` that is not
 * JavaScript, so it is skipped.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache\Optimizer\JsDelay;

use WeCache\Optimizer\Context;
use WeCache\Optimizer\Html\SkipMarker;
use WeCache\Optimizer\Html\TagInserter;
use WeCache\Optimizer\Settings\JsDelaySettings;
use WeCache\Optimizer\Url;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Delay {

	/**
	 * The `type` the browser ignores. `js/delay.js` looks for exactly this value.
	 */
	public const DELAY_TYPE = 'text/we-cache-delay';

	/**
	 * Attribute the loader reads its own safety-net delay from.
	 */
	public const TIMEOUT_ATTRIBUTE = 'data-timeout';

	/**
	 * The loader, inside the generated assets directory.
	 */
	public const LOADER_FILE = 'delay.js';

	/**
	 * Unique hosts of the scripts this optimizer delayed, in document order.
	 *
	 * G8.5 (`preconnect`/`dns-prefetch`) needs it: a host whose scripts are delayed
	 * until interaction must not be preconnected, because that is exactly the
	 * connection the delay is trying to avoid. It reads the delayed markup, so it
	 * works on the page that was stored and needs no extra bookkeeping.
	 *
	 * A delayed script carries its URL in `data-src` **or** — when it is an inline
	 * snippet, which is the standard GTM bootstrap — inside the code itself. Both
	 * are read here: the inline case used to be invisible, so the preconnect to
	 * `www.googletagmanager.com` was emitted for a host the page deliberately does
	 * not contact until the visitor interacts.
	 *
	 * @return list<string>
	 */
	public function delayed_hosts( string $html ): array {
		if ( ! str_contains( $html, self::DELAY_TYPE ) ) {
			return array();
		}

		$hosts     = array();
		$processor = new \WP_HTML_Tag_Processor( $html );

		while ( $processor->next_tag( array( 'tag_name' => 'script' ) ) ) {
			if ( 'SCRIPT' !== $processor->get_tag() || self::DELAY_TYPE !== $processor->get_attribute( 'type' ) ) {
				continue;
			}

			$src  = $processor->get_attribute( 'data-src' );
			$host = is_string( $src ) ? Url::host( $src ) : null;

			if ( null === $host ) {
				$host = is_string( $src ) && str_starts_with( $src, '//' ) ? Url::host( 'https:' . $src ) : null;
			}

			if ( null !== $host && ! isset( $hosts[ $host ] ) ) {
				$hosts[ $host ] = true;

				continue;
			}

			// An inline delayed snippet: the URL lives in the code.
			if ( is_string( $src ) && '' !== trim( $src ) ) {
				continue;
			}

			foreach ( self::inline_hosts( self::text( $processor ) ) as $inline_host ) {
				if ( ! isset( $hosts[ $inline_host ] ) ) {
					$hosts[ $inline_host ] = true;
				}
			}
		}

		return array_keys( $hosts );
	}

	/**
	 * Hosts named by the URLs inside an inline script.
	 *
	 * Deliberately narrow: only `http(s)://host` and `//host` forms, only the host
	 * part, and never the site's own host (a delayed snippet that loads something
	 * from the site itself must not keep the site off its own hints list). The list
	 * is used to *exclude* hints, so a host that is guessed wrong only costs a
	 * preconnect that is not emitted — never a broken page.
	 *
	 * @param string $code Inline script text.
	 * @return list<string>
	 */
	private static function inline_hosts( string $code ): array {
		if ( '' === $code || ! str_contains( $code, '//' ) ) {
			return array();
		}

		if ( 1 !== preg_match_all( '#(?:(?:https?:)?//)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+)#i', $code, $matches ) ) {
			return array();
		}

		$hosts = array();

		foreach ( $matches[1] as $candidate ) {
			$host = Url::host( 'https://' . strtolower( (string) $candidate ) );

			if ( null !== $host && ! in_array( $host, $hosts, true ) ) {
				$hosts[] = $host;
			}
		}

		return $hosts;
	}

	/**
	 * Turns the matching third-party scripts into placeholders the loader re-creates.
	 *
	 * @param string          $html     Document as WordPress produced it.
	 * @param Context         $context  Where the site lives.
	 * @param JsDelaySettings $settings Typed G7.4 settings.
	 */
	public function apply( string $html, Context $context, JsDelaySettings $settings ): string {
		if ( ! $settings->enabled() || '' === trim( $html ) ) {
			return $html;
		}

		$loader = $this->loader_markup( $context, $settings );

		if ( '' === $loader ) {
			return $html;
		}

		$processor = new \WP_HTML_Tag_Processor( $html );
		$inserter  = new TagInserter();
		$placed    = false;
		$changed   = false;

		while ( $processor->next_tag( array( 'tag_name' => 'script' ) ) ) {
			if ( ! $this->should_delay( $processor, $context, $settings ) ) {
				continue;
			}

			if ( ! $placed ) {
				$inserter->insert_before( $inserter->mark( $processor ), $loader );
				$placed = true;
			}

			$this->delay( $processor );

			$changed = true;
		}

		return $changed ? $inserter->finish( $processor ) : $html;
	}

	/**
	 * Whether this `<script>` is one the settings delay.
	 */
	private function should_delay( \WP_HTML_Tag_Processor $processor, Context $context, JsDelaySettings $settings ): bool {
		if ( SkipMarker::excludes( $processor ) || null !== $processor->get_attribute( 'nomodule' ) ) {
			return false;
		}

		$type = $processor->get_attribute( 'type' );

		if ( is_string( $type ) && ! in_array( strtolower( trim( $type ) ), array( '', 'text/javascript', 'application/javascript' ), true ) ) {
			return false;
		}

		$id     = $processor->get_attribute( 'id' );
		$id     = is_string( $id ) ? $id : '';
		$src    = $processor->get_attribute( 'src' );
		$src    = is_string( $src ) ? trim( $src ) : '';
		$inline = '' === $src;
		$code   = $inline ? self::text( $processor ) : '';

		// Consent management always runs first, whatever it is loaded from.
		if ( self::matches( $id . ' ' . $src . ' ' . $code, $settings->never_delay() ) ) {
			return false;
		}

		if ( $inline ) {
			return self::matches( $code, $settings->inline_patterns() );
		}

		if ( $settings->is_aggressive() ) {
			return ! $settings->safe_mode() || ! self::matches( $src, JsDelaySettings::DEFAULT_SAFE_MODE_EXCLUDES );
		}

		return $context->is_external( $src ) && self::matches( $src, $settings->whitelist() );
	}

	/**
	 * Rewrites the tag the processor is on into a delayed placeholder.
	 */
	private function delay( \WP_HTML_Tag_Processor $processor ): void {
		$src = $processor->get_attribute( 'src' );

		$processor->set_attribute( 'type', self::DELAY_TYPE );

		if ( is_string( $src ) && '' !== trim( $src ) ) {
			$processor->remove_attribute( 'src' );
			$processor->set_attribute( 'data-src', $src );
		}

		// The loader decides when and in which order, so the browser's own hints
		// would only be noise (and, in `async`, a way to break the order).
		$processor->remove_attribute( 'async' );
		$processor->remove_attribute( 'defer' );
	}

	/**
	 * The `<script>` tag of the loader, or '' when no usable URL is configured.
	 */
	private function loader_markup( Context $context, JsDelaySettings $settings ): string {
		$url = '' !== $settings->loader_url() ? $settings->loader_url() : $context->assets_url( 'js' ) . '/' . self::LOADER_FILE;

		if ( 1 !== preg_match( '#^https?://[^\s"\'<>]+$#', $url ) ) {
			return '';
		}

		$timeout = max( 0, min( JsDelaySettings::MAX_TIMEOUT, $settings->timeout() ) );

		// phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- The loader is part of the cached HTML, not of WordPress' enqueue graph: no script handle exists when the drop-in serves the page.
		return '<script src="' . htmlspecialchars( $url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) . '" '
			. self::TIMEOUT_ATTRIBUTE . '="' . $timeout . '" defer></script>';
	}

	/**
	 * Text of the inline script the processor is on.
	 */
	private static function text( \WP_HTML_Tag_Processor $processor ): string {
		try {
			return $processor->get_modifiable_text();
		} catch ( \Throwable $exception ) {
			return '';
		}
	}

	/**
	 * @param list<string> $patterns
	 */
	private static function matches( string $haystack, array $patterns ): bool {
		if ( '' === $haystack ) {
			return false;
		}

		foreach ( $patterns as $pattern ) {
			if ( '' !== $pattern && str_contains( strtolower( $haystack ), strtolower( $pattern ) ) ) {
				return true;
			}
		}

		return false;
	}
}
