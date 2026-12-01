<?php
/**
 * Settings of the script deferral optimizer (G7.3).
 *
 * Deferral is the safe half of script optimization: the browser still downloads
 * everything, it just stops blocking the parser. It is only safe when nothing
 * inline depends on the script running before the rest of the page, so the
 * defaults protect everything that WordPress and page builders put inline:
 * jQuery and its inline `-js-after` companions, the consent plugin and the
 * third-party pixels (those belong to the delay optimizer, G7.4).
 *
 * `defer_external` replaces the 0.3.0 `defer_external` option: off by default,
 * because deferring a tracker still costs the download. Third parties are
 * delayed until interaction instead.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache\Optimizer\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class JsDeferSettings {

	/**
	 * Never deferred. `jquery` covers `jquery.min.js`, `jquery-migrate` and the
	 * whole `/wp-includes/js/jquery/` directory.
	 */
	public const DEFAULT_EXCLUDE_PATTERNS = array(
		'jquery',
		'jquery-migrate',
		'/wp-includes/js/jquery/',
		'webtoffee',
		'cookie-consent',
		'gcm.min.js',
		'cookieyes',
	);

	/**
	 * Third parties that are delayed (G7.4) rather than deferred: deferring them
	 * would still download them while the page loads.
	 */
	public const DEFAULT_EXTERNAL_PATTERNS = array(
		'googletagmanager.com',
		'google-analytics.com',
		'connect.facebook.net',
		'script.crazyegg.com',
		'hotjar',
		'clarity.ms',
		'tiktok',
		'snap.licdn.com',
		'px.ads.linkedin.com',
		'bat.bing.com',
	);

	private bool $enabled;

	/**
	 * @var list<string>
	 */
	private array $exclude_patterns;

	/**
	 * @var list<string>
	 */
	private array $external_patterns;

	private bool $defer_external;

	/**
	 * @param list<string> $exclude_patterns  URL fragments that are never deferred.
	 * @param list<string> $external_patterns Third-party URL fragments left to the delay optimizer.
	 */
	public function __construct(
		bool $enabled = false,
		array $exclude_patterns = self::DEFAULT_EXCLUDE_PATTERNS,
		array $external_patterns = self::DEFAULT_EXTERNAL_PATTERNS,
		bool $defer_external = false
	) {
		$this->enabled           = $enabled;
		$this->exclude_patterns  = array_values( $exclude_patterns );
		$this->external_patterns = array_values( $external_patterns );
		$this->defer_external    = $defer_external;
	}

	/**
	 * The shipped defaults: nothing is deferred until it is turned on.
	 */
	public static function defaults(): self {
		return new self();
	}

	/**
	 * @param array<string, mixed> $data Raw settings.
	 */
	public static function from_array( array $data ): self {
		return new self(
			Fields::bool( $data, 'enabled', false ),
			Fields::strings( $data, 'exclude_patterns', self::DEFAULT_EXCLUDE_PATTERNS ),
			Fields::strings( $data, 'external_patterns', self::DEFAULT_EXTERNAL_PATTERNS ),
			Fields::bool( $data, 'defer_external', false )
		);
	}

	/**
	 * @return array{enabled: bool, exclude_patterns: list<string>, external_patterns: list<string>, defer_external: bool}
	 */
	public function to_array(): array {
		return array(
			'enabled'           => $this->enabled,
			'exclude_patterns'  => $this->exclude_patterns,
			'external_patterns' => $this->external_patterns,
			'defer_external'    => $this->defer_external,
		);
	}

	/**
	 * Whether G7.3 is on.
	 */
	public function enabled(): bool {
		return $this->enabled;
	}

	/**
	 * @return list<string>
	 */
	public function exclude_patterns(): array {
		return $this->exclude_patterns;
	}

	/**
	 * @return list<string>
	 */
	public function external_patterns(): array {
		return $this->external_patterns;
	}

	/**
	 * The 0.3.0 `defer_external` option, kept for the sites that set it.
	 */
	public function defer_external(): bool {
		return $this->defer_external;
	}
}
