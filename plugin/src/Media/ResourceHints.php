<?php
/**
 * G8.5 — Preconnect and dns-prefetch.
 *
 * A hint is a promise the browser pays for: it resolves DNS and opens a
 * connection before anything asks for it. A hint is therefore only written when
 * the host is configured, appears in the HTML and is *not* part of the delayed
 * third parties (G7.4) — warming up a connection for a request that waits for
 * a scroll is a pure loss.
 *
 * @package WeCache\Media
 */

declare(strict_types=1);

namespace WeCache\Media;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resource hints for third-party hosts.
 */
final class ResourceHints {

	/**
	 * Hosts whose requests are always CORS, so the preconnect must be too.
	 *
	 * @var list<string>
	 */
	private const CROSSORIGIN_HOSTS = array(
		'fonts.gstatic.com',
		'fonts.googleapis.com',
		'use.typekit.net',
		'fonts.bunny.net',
		'fonts.cdnfonts.com',
	);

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
	 * Writes the configured hints for the hosts this document really uses.
	 *
	 * @param string  $html    Document about to be cached.
	 * @param Context $context Device variant, for the site host.
	 */
	public function apply( string $html, Context $context ): string {
		if ( ! $this->settings->resource_hints_enabled() || '' === trim( $html ) ) {
			return $html;
		}

		$document = strtolower( $html );
		$markup   = array();

		foreach ( $this->settings->preconnect_hosts() as $host ) {
			if ( ! $this->is_eligible( $document, $host, $context, $html ) ) {
				continue;
			}

			$markup[] = $this->hint( $host, 'preconnect' );
		}

		foreach ( $this->settings->dns_prefetch_hosts() as $host ) {
			if ( ! $this->is_eligible( $document, $host, $context, $html ) ) {
				continue;
			}

			$markup[] = $this->hint( $host, 'dns-prefetch' );
		}

		if ( array() === $markup ) {
			return $html;
		}

		return Html::insert_into_head( $html, implode( "\n", array_unique( $markup ) ) );
	}

	/**
	 * Third-party hosts of the document that have no hint yet, minus the site
	 * host and the delayed ones.
	 *
	 * @param string  $html    Document.
	 * @param Context $context Device variant, for the site host.
	 *
	 * @return list<string>
	 */
	public function suggest_hosts( string $html, Context $context ): array {
		$processor = new \WP_HTML_Tag_Processor( $html );
		$hosts     = array();
		$seen      = array();

		while ( $processor->next_tag() ) {
			$tag = strtoupper( (string) $processor->get_tag() );

			if ( ! in_array( $tag, array( 'SCRIPT', 'LINK', 'IMG', 'IFRAME', 'SOURCE', 'VIDEO', 'AUDIO', 'FORM', 'A' ), true ) ) {
				continue;
			}

			foreach ( array( 'src', 'href', 'data-src' ) as $attribute ) {
				$value = $processor->get_attribute( $attribute );

				if ( ! is_string( $value ) ) {
					continue;
				}

				$host = Html::host_of( $value );

				if ( '' === $host || isset( $seen[ $host ] ) ) {
					continue;
				}

				$seen[ $host ] = true;

				if ( $this->is_suggestable( $html, $host, $context ) ) {
					$hosts[] = $host;
				}
			}
		}

		return $hosts;
	}

	/**
	 * Whether a suggested host should be offered to the UI.
	 *
	 * @param string  $html    Document.
	 * @param string  $host    Host.
	 * @param Context $context Device variant, for the site host.
	 */
	private function is_suggestable( string $html, string $host, Context $context ): bool {
		$home = $context->home_host();

		if ( '' !== $home && $host === $home ) {
			return false;
		}

		if ( in_array( $host, $this->settings->delayed_hosts(), true ) ) {
			return false;
		}

		return ! in_array( $host, Html::hinted_hosts( $html ), true );
	}

	/**
	 * Whether a configured host deserves a hint in this document.
	 *
	 * @param string  $document Lowercased document.
	 * @param string  $host     Host.
	 * @param Context $context  Device variant, for the site host.
	 * @param string  $html     Document.
	 */
	private function is_eligible( string $document, string $host, Context $context, string $html ): bool {
		$home = $context->home_host();

		if ( '' !== $home && $host === $home ) {
			return false;
		}

		if ( in_array( $host, $this->settings->delayed_hosts(), true ) ) {
			return false;
		}

		if ( ! str_contains( $document, $host ) ) {
			return false;
		}

		return ! Html::has_hint( $html, $host );
	}

	/**
	 * Builds one hint tag.
	 *
	 * @param string $host Host.
	 * @param string $rel  `preconnect` or `dns-prefetch`.
	 */
	private function hint( string $host, string $rel ): string {
		if ( 'dns-prefetch' === $rel ) {
			return '<link rel="dns-prefetch" href="//' . Html::escape_attribute( $host ) . '">';
		}

		$tag = '<link rel="preconnect" href="https://' . Html::escape_attribute( $host ) . '"';

		if ( in_array( $host, self::CROSSORIGIN_HOSTS, true ) ) {
			$tag .= ' crossorigin="anonymous"';
		}

		return $tag . '>';
	}
}
