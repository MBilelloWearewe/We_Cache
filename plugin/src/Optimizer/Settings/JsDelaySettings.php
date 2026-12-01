<?php
/**
 * Settings of the delay-until-interaction optimizer (G7.4).
 *
 * This is the lever for TBT/INP on a site buried in third-party tags: nothing
 * from the allow list is requested until the visitor touches the page. It is
 * also the riskiest optimizer, so every default leans towards "do not touch":
 *
 * - `whitelist` mode (default) only rewrites scripts whose URL matches one of
 *   the known third parties.
 * - `never_delay` always wins over the whitelist. The WebToffee consent scripts
 *   and their GCM bridge must run before any tag, so they are listed and the
 *   matcher checks both the URL and the inline code.
 * - `safe_mode` (default on) keeps jQuery, `/wp-includes/`, the Divi theme and
 *   everything under the theme's directory out of the way in `aggressive` mode.
 * - `timeout` is the safety net: after that many seconds the queue runs anyway,
 *   so a visitor who only watches the page still gets analytics. `0` means
 *   interaction only.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache\Optimizer\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class JsDelaySettings {

	public const MODE_WHITELIST = 'whitelist';

	public const MODE_AGGRESSIVE = 'aggressive';

	public const DEFAULT_TIMEOUT = 10;

	public const MAX_TIMEOUT = 60;

	/**
	 * Third parties worth delaying. Matched against the URL.
	 */
	public const DEFAULT_WHITELIST = array(
		'googletagmanager.com',
		'google-analytics.com',
		'analytics.google.com',
		'connect.facebook.net',
		'script.crazyegg.com',
		'static.hotjar.com',
		'script.hotjar.com',
		'clarity.ms',
		'analytics.tiktok.com',
		'snap.licdn.com',
		'px.ads.linkedin.com',
		'bat.bing.com',
	);

	/**
	 * Consent management: must run before any tag, in every mode.
	 */
	public const DEFAULT_NEVER_DELAY = array(
		'webtoffee',
		'cookie-consent',
		'cookieyes',
		'gcm.min.js',
		'cookiebot',
		'complianz',
		'borlabs',
		'onetrust',
		'iubenda',
		'termly',
		'usercentrics',
	);

	/**
	 * Inline bootstraps of a delayed library. Only these inline scripts are
	 * delayed: everything else inline is page logic that has to run in place.
	 *
	 * `gtm.start` is the marker of the standard Google Tag Manager snippet, which
	 * is how the sites we measured load GTM: the inline snippet builds the `gtm.js`
	 * request, so delaying it is what actually removes the request (CA of G7.4).
	 */
	public const DEFAULT_INLINE_PATTERNS = array(
		'gtm.start',
		'googletagmanager.com',
		'gtag(',
		'dataLayer.push',
		'fbq(',
		'hj(',
		'clarity(',
		'_linkedin_',
		'ttq.',
		'crazyegg',
	);

	/**
	 * `aggressive` mode exclusions: the theme, jQuery and everything WordPress
	 * ships, plus consent.
	 */
	public const DEFAULT_SAFE_MODE_EXCLUDES = array(
		'/wp-includes/',
		'jquery',
		'/wp-content/themes/',
		'webtoffee',
		'cookie-consent',
		'gcm.min.js',
	);

	private bool $enabled;

	private string $mode;

	private int $timeout;

	/**
	 * @var list<string>
	 */
	private array $whitelist;

	/**
	 * @var list<string>
	 */
	private array $never_delay;

	/**
	 * @var list<string>
	 */
	private array $inline_patterns;

	private bool $safe_mode;

	private string $loader_url;

	/**
	 * @param list<string> $whitelist       Third-party URL fragments that get delayed.
	 * @param list<string> $never_delay     URL and inline fragments that are never delayed.
	 * @param list<string> $inline_patterns Inline code that belongs to a delayed library.
	 */
	public function __construct(
		bool $enabled = false,
		string $mode = self::MODE_WHITELIST,
		int $timeout = self::DEFAULT_TIMEOUT,
		array $whitelist = self::DEFAULT_WHITELIST,
		array $never_delay = self::DEFAULT_NEVER_DELAY,
		array $inline_patterns = self::DEFAULT_INLINE_PATTERNS,
		bool $safe_mode = true,
		string $loader_url = ''
	) {
		$this->enabled         = $enabled;
		$this->mode            = in_array( $mode, self::modes(), true ) ? $mode : self::MODE_WHITELIST;
		$this->timeout         = max( 0, min( self::MAX_TIMEOUT, $timeout ) );
		$this->whitelist       = array_values( $whitelist );
		$this->never_delay     = array_values( $never_delay );
		$this->inline_patterns = array_values( $inline_patterns );
		$this->safe_mode       = $safe_mode;
		$this->loader_url      = $loader_url;
	}

	/**
	 * @return list<string>
	 */
	public static function modes(): array {
		return array( self::MODE_WHITELIST, self::MODE_AGGRESSIVE );
	}

	/**
	 * @param array<string, mixed> $data Raw settings.
	 */
	public static function from_array( array $data ): self {
		return new self(
			Fields::bool( $data, 'enabled', false ),
			Fields::choice( $data, 'mode', self::modes(), self::MODE_WHITELIST ),
			Fields::int( $data, 'timeout', self::DEFAULT_TIMEOUT, 0, self::MAX_TIMEOUT ),
			Fields::strings( $data, 'whitelist', self::DEFAULT_WHITELIST ),
			Fields::strings( $data, 'never_delay', self::DEFAULT_NEVER_DELAY ),
			Fields::strings( $data, 'inline_patterns', self::DEFAULT_INLINE_PATTERNS ),
			Fields::bool( $data, 'safe_mode', true ),
			Fields::text( $data, 'loader_url', '' )
		);
	}

	/**
	 * @return array{enabled: bool, mode: string, timeout: int, whitelist: list<string>, never_delay: list<string>, inline_patterns: list<string>, safe_mode: bool, loader_url: string}
	 */
	public function to_array(): array {
		return array(
			'enabled'         => $this->enabled,
			'mode'            => $this->mode,
			'timeout'         => $this->timeout,
			'whitelist'       => $this->whitelist,
			'never_delay'     => $this->never_delay,
			'inline_patterns' => $this->inline_patterns,
			'safe_mode'       => $this->safe_mode,
			'loader_url'      => $this->loader_url,
		);
	}

	/**
	 * Whether G7.4 is on.
	 */
	public function enabled(): bool {
		return $this->enabled;
	}

	/**
	 * `whitelist` or `aggressive`.
	 */
	public function mode(): string {
		return $this->mode;
	}

	/**
	 * Whether every third party except the exclusions is delayed.
	 */
	public function is_aggressive(): bool {
		return self::MODE_AGGRESSIVE === $this->mode;
	}

	/**
	 * Seconds before the queue runs on its own; 0 means interaction only.
	 */
	public function timeout(): int {
		return $this->timeout;
	}

	/**
	 * @return list<string>
	 */
	public function whitelist(): array {
		return $this->whitelist;
	}

	/**
	 * @return list<string>
	 */
	public function never_delay(): array {
		return $this->never_delay;
	}

	/**
	 * @return list<string>
	 */
	public function inline_patterns(): array {
		return $this->inline_patterns;
	}

	/**
	 * Whether the advanced mode still protects the site's own code.
	 */
	public function safe_mode(): bool {
		return $this->safe_mode;
	}

	/**
	 * Empty when the pipeline has to fall back to `{assets_url}/js/delay.js`.
	 */
	public function loader_url(): string {
		return $this->loader_url;
	}
}
