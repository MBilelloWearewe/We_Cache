<?php
/**
 * Settings of the asynchronous CSS optimizer (G7.2).
 *
 * Two modes, both without an external service (D6):
 *
 * - `patterns`: only the stylesheets whose URL contains one of the configured
 *   fragments stop blocking. Safe default: the list is empty, so a fresh
 *   install changes nothing.
 * - `critical`: the configured critical CSS is inlined in `<head>` and every
 *   other stylesheet becomes asynchronous, except the ones that `keep_blocking`
 *   protects. Default screen-critical CSS stays blocking so enabling the mode
 *   cannot flash an unstyled page.
 *
 * `csp` is the site's `Content-Security-Policy` header value, when there is one.
 * The non-blocking swap needs an inline `onload` handler, which a strict policy
 * forbids; in that case the optimizer leaves the page untouched unless the
 * caller supplied the URL of `assets/js/css-loader.js` (see the README).
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache\Optimizer\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CssAsyncSettings {

	public const MODE_PATTERNS = 'patterns';

	public const MODE_CRITICAL = 'critical';

	/**
	 * Stylesheets that stay blocking in `critical` mode. The theme's own
	 * stylesheet paints the page: deferring it is the classic unstyled flash.
	 */
	public const DEFAULT_KEEP_BLOCKING = array( 'style.css', 'et-core-unified' );

	private bool $enabled;

	private string $mode;

	/**
	 * URL fragments that are made asynchronous in `patterns` mode.
	 *
	 * @var list<string>
	 */
	private array $patterns;

	private string $critical_css;

	/**
	 * URL fragments that stay blocking in `critical` mode.
	 *
	 * @var list<string>
	 */
	private array $keep_blocking;

	/**
	 * URL fragments that are never touched, in either mode.
	 *
	 * @var list<string>
	 */
	private array $exclude_patterns;

	private string $csp;

	/**
	 * @param list<string> $patterns         URL fragments deferred in `patterns` mode.
	 * @param list<string> $keep_blocking     URL fragments that stay blocking in `critical` mode.
	 * @param list<string> $exclude_patterns  URL fragments never touched.
	 */
	public function __construct(
		bool $enabled = false,
		string $mode = self::MODE_PATTERNS,
		array $patterns = array(),
		string $critical_css = '',
		array $keep_blocking = self::DEFAULT_KEEP_BLOCKING,
		array $exclude_patterns = array(),
		string $csp = ''
	) {
		$this->enabled          = $enabled;
		$this->mode             = in_array( $mode, self::modes(), true ) ? $mode : self::MODE_PATTERNS;
		$this->patterns         = array_values( $patterns );
		$this->critical_css     = self::sanitize_css( $critical_css );
		$this->keep_blocking    = array_values( $keep_blocking );
		$this->exclude_patterns = array_values( $exclude_patterns );
		$this->csp              = $csp;
	}

	/**
	 * Makes pasted CSS safe to place verbatim inside a `<style>` element (F5).
	 *
	 * The critical CSS is an operator field (panel, JSON import, `config.php`), and
	 * it is printed as-is between `<style id="…">` and `</style>`. A `</style>`
	 * followed by `<script>` in that field therefore ends the style element and runs
	 * arbitrary markup on every public page — a stored XSS with admin input as the
	 * only barrier.
	 *
	 * There is no legitimate reason for any of the four sequences below to appear in
	 * a block of critical CSS, so they are removed rather than escaped (escaping would
	 * change the meaning of valid CSS that merely contains `<`).
	 *
	 * @param string $css Raw CSS as pasted.
	 */
	public static function sanitize_css( string $css ): string {
		// `</style`, `</style >`, `</STYLE\n`: the closing tag in any casing and spacing.
		$css = (string) preg_replace( '#</\s*style#i', '', $css );
		// `<!--` and `-->` only exist to hide markup from parsers.
		$css = str_replace( array( '<!--', '-->' ), '', $css );
		// Any tag-like sequence: `<script`, `<style`, `<img`, `</iframe`, `<svg`...
		// A `<` followed by a tag name has no meaning inside a stylesheet, and removing
		// it leaves no way to open an element from here.
		$css = (string) preg_replace( '#<\s*/?\s*[a-zA-Z][a-zA-Z0-9-]*#', '', $css );
		// `expression(` is the CSS channel to script in old IE.
		$css = (string) preg_replace( '#expression\s*\(#i', '', $css );

		return trim( $css );
	}

	/**
	 * @return list<string>
	 */
	public static function modes(): array {
		return array( self::MODE_PATTERNS, self::MODE_CRITICAL );
	}

	/**
	 * @param array<string, mixed> $data Raw settings.
	 */
	public static function from_array( array $data ): self {
		return new self(
			Fields::bool( $data, 'enabled', false ),
			Fields::choice( $data, 'mode', self::modes(), self::MODE_PATTERNS ),
			Fields::strings( $data, 'patterns', array() ),
			Fields::text( $data, 'critical_css', '' ),
			Fields::strings( $data, 'keep_blocking', self::DEFAULT_KEEP_BLOCKING ),
			Fields::strings( $data, 'exclude_patterns', array() ),
			Fields::text( $data, 'csp', '' )
		);
	}

	/**
	 * @return array{enabled: bool, mode: string, patterns: list<string>, critical_css: string, keep_blocking: list<string>, exclude_patterns: list<string>, csp: string}
	 */
	public function to_array(): array {
		return array(
			'enabled'          => $this->enabled,
			'mode'             => $this->mode,
			'patterns'         => $this->patterns,
			'critical_css'     => $this->critical_css,
			'keep_blocking'    => $this->keep_blocking,
			'exclude_patterns' => $this->exclude_patterns,
			'csp'              => $this->csp,
		);
	}

	/**
	 * Whether G7.2 is on.
	 */
	public function enabled(): bool {
		return $this->enabled;
	}

	/**
	 * `patterns` or `critical`.
	 */
	public function mode(): string {
		return $this->mode;
	}

	/**
	 * @return list<string>
	 */
	public function patterns(): array {
		return $this->patterns;
	}

	/**
	 * CSS inlined in `<head>` before the first deferred stylesheet.
	 */
	public function critical_css(): string {
		return $this->critical_css;
	}

	/**
	 * @return list<string>
	 */
	public function keep_blocking(): array {
		return $this->keep_blocking;
	}

	/**
	 * @return list<string>
	 */
	public function exclude_patterns(): array {
		return $this->exclude_patterns;
	}

	/**
	 * The site's Content-Security-Policy header value, or ''.
	 */
	public function csp(): string {
		return $this->csp;
	}
}
