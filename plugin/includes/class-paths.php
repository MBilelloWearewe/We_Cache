<?php
/**
 * Canonical requests: what may be cached, under which key (G1.1).
 *
 * This class is the plugin-side copy of the rules the drop-in carries, because
 * the engine runs before WordPress and cannot load it. It is a pure function
 * over the request environment and the runtime configuration: no database, no
 * filesystem, no WordPress. `tests/dropin/PathsMirrorTest.php` drives the same
 * request table through both copies, so they cannot drift silently.
 *
 * The rules exist because the deployed 0.3.0 keyed pages by
 * `md5(host|path|generation|format)` where `path` came from
 * `parse_url(REQUEST_URI)`:
 *
 * - `//terminos-de-uso/` is a protocol-relative URI, so `parse_url()` read it as
 *   an authority and its path as `/`: the request was answered with the cached
 *   home body (S-SEC1).
 * - Exclusions were substrings of the raw URI, so `/wp%2Dadmin/` was cached and
 *   `/feedback/` never was (S-SEC2).
 * - Any `Host` header produced a key and the scheme was not part of it (A6).
 *
 * The fixes, in order: the path is validated and decoded before use, exclusions
 * match whole segments of the decoded path, the host must be one of the site's
 * own hosts, and the key includes the scheme. When in doubt the answer is "do
 * not cache": a request that is not exactly canonical is left to WordPress.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Paths {

	/** Cache-key variant for the desktop HTML. */
	public const VARIANT = 'desktop';

	/** Mobile variant of the same URL (G3.2). */
	public const VARIANT_DESKTOP = 'desktop';

	/** Mobile variant of the same URL (G3.2). */
	public const VARIANT_MOBILE = 'mobile';

	/** Separate mobile cache on by default: Divi renders a different document. */
	public const DEFAULT_MOBILE_VARIANT = true;

	/**
	 * Query parameters that never select a different page (G3.3).
	 *
	 * A trailing `*` is a prefix. The list is a mirror of the drop-in's own copy:
	 * the engine runs before WordPress and cannot load this class.
	 */
	public const DEFAULT_IGNORED_QUERY_PARAMS = array(
		'utm_*',
		'gclid',
		'gbraid',
		'wbraid',
		'gad_source',
		'gad_campaignid',
		'gclsrc',
		'_ga',
		'_gl',
		'fbclid',
		'fbadid',
		'msclkid',
		'mc_cid',
		'mc_eid',
		'_hsenc',
		'_hsmi',
		'hsa_*',
		'mtm_*',
		'pk_*',
		'srsltid',
		'_ke',
		'_kx',
	);

	/**
	 * Cookies that always mean a private visitor (G3.7).
	 *
	 * They are merged into the configured list and can never be removed from the
	 * panel: serving a logged-in visitor's page to the world is the one mistake no
	 * configuration is allowed to make.
	 */
	public const ALWAYS_BYPASS_COOKIES = array(
		'wordpress_logged_in_',
		'wordpress_sec_',
		'wp-postpass_',
		'wp-resetpass-',
	);

	/**
	 * Default cookie prefixes that mean a private visitor (or a private post).
	 *
	 * Consent and analytics cookies are deliberately absent: the WebToffee banner
	 * is resolved by JavaScript and must work for a visitor served from cache.
	 *
	 * The language cookies are here (F4). Polylang (`pll_language`) and WPML
	 * (`_icl_current_language`, `_icl_current_admin_language_`,
	 * `_icl_visitor_lang_js`, `wpml_*`) keep the visitor's language in a cookie the
	 * theme reads *before* the page renders, so without them the first visitor's
	 * language was stored and served to everybody. They are a bypass and not a
	 * `vary_cookies` entry on purpose: a multilingual site that keys every page by
	 * language multiplies the cache by the number of languages, while a bypass costs
	 * one PHP request for readers who chose a language (the default visitor has no
	 * cookie and does use the cache).
	 */
	public const DEFAULT_BYPASS_COOKIES = array(
		'wordpress_logged_in_',
		'wordpress_sec_',
		'wp-postpass_',
		'wp-resetpass-',
		'comment_author_',
		'woocommerce_items_in_cart',
		'wp_woocommerce_session_',
		'edd_',
		'pll_language',
		'_icl_current_language',
		'_icl_current_admin_language_',
		'_icl_visitor_lang_js',
		'wpml_',
	);

	/**
	 * Path segments that are never a cacheable page.
	 *
	 * Matched as whole segments of the decoded path, so `/feed/` is excluded and
	 * `/feedback/` is a normal page.
	 */
	public const EXCLUDED_SEGMENTS = array(
		'wp-admin',
		'wp-login.php',
		'wp-json',
		'xmlrpc.php',
		'wp-cron.php',
		'wp-comments-post.php',
		'feed',
	);

	/**
	 * Cookie prefixes that mean a private visitor (or a private post).
	 *
	 * @deprecated Kept for the drop-in's mirror comment only: the engine uses
	 *             bypass_cookies() so the panel can extend the list.
	 */
	public const PRIVATE_COOKIE_PREFIXES = array(
		'wordpress_logged_in_',
		'wordpress_sec_',
		'wp-postpass_',
		'wp-resetpass-',
		'comment_author_',
	);

	/** A configured token (a parameter or a cookie prefix) is short. */
	private const MAX_TOKEN_BYTES = 300;

	/** A configured list is a list, not a document. */
	private const MAX_TOKENS = 200;

	/** Files that are never a page, whatever the URL says. */
	private const STATIC_PATTERN = '/\.(php|xml|txt|json|map|jpg|jpeg|png|gif|webp|avif|svg|ico|css|js|pdf|zip|woff2?|mp4|webm)$/i';

	/** Characters a decoded path may never gain from an escape. */
	private const DECODED_FORBIDDEN = '/[%\\\\.\x00-\x1F\x7F]/';

	/** Anything outside printable ASCII is refused: `%2D` must read as `-`. */
	private const NON_PRINTABLE = '/[^\x21-\x7E]/';

	/**
	 * Decide whether a request may be cached, and under which key.
	 *
	 * @param string               $uri     Raw REQUEST_URI, exactly as received.
	 * @param array<string, mixed> $server  Request environment.
	 * @param array<string, mixed> $config  Runtime configuration.
	 * @param array<string, mixed> $cookies Visitor cookies.
	 * @return array{ok: bool, reason: string, path: string, host: string, scheme: string, variant: string, key: string}
	 */
	public static function decide( string $uri, array $server, array $config, array $cookies = array() ): array {
		$decision = array(
			'ok'      => false,
			'reason'  => '',
			'path'    => '',
			'host'    => '',
			'scheme'  => '',
			'variant' => self::VARIANT_DESKTOP,
			'key'     => '',
		);

		$method = isset( $server['REQUEST_METHOD'] ) ? strtoupper( (string) $server['REQUEST_METHOD'] ) : 'GET';

		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			$decision['reason'] = 'method-' . strtolower( $method );

			return $decision;
		}

		// Defined is enough at boot time: anything that defines the constant is
		// telling every cache to stay away, and a false value is not a promise.
		if ( defined( 'DONOTCACHEPAGE' ) ) {
			$decision['reason'] = 'donotcachepage';

			return $decision;
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			$decision['reason'] = 'wp-cli';

			return $decision;
		}

		// HTTP Basic Auth means a private staging area: never cache it.
		if ( ! empty( $server['PHP_AUTH_USER'] ) || ! empty( $server['HTTP_AUTHORIZATION'] ) ) {
			$decision['reason'] = 'http-auth';

			return $decision;
		}

		$path = self::canonical_path( $uri );

		if ( null === $path ) {
			$decision['reason'] = 'non-canonical';

			return $decision;
		}

		$decision['path'] = $path;

		if ( self::is_excluded( $path ) ) {
			$decision['reason'] = 'excluded-path';

			return $decision;
		}

		if ( self::is_static( $path ) ) {
			$decision['reason'] = 'not-a-page';

			return $decision;
		}

		// WordPress redirects a permalink without its trailing slash; caching both
		// forms would serve the same page under two keys and never converge.
		if ( '/' !== $path && ! str_ends_with( $path, '/' ) ) {
			$decision['reason'] = 'non-canonical';

			return $decision;
		}

		$host = self::host( $server, $config );

		if ( '' === $host ) {
			$decision['reason'] = 'unknown-host';

			return $decision;
		}

		$decision['host'] = $host;

		if ( self::has_bypass_cookie( $cookies, $config ) ) {
			$decision['reason'] = 'session-cookie';

			return $decision;
		}

		$accept = isset( $server['HTTP_ACCEPT'] ) ? strtolower( (string) $server['HTTP_ACCEPT'] ) : '*/*';

		if ( ! str_contains( $accept, 'text/html' ) && ! str_contains( $accept, '*/*' ) ) {
			$decision['reason'] = 'not-html';

			return $decision;
		}

		// A query string is only cacheable when every parameter in it is known to
		// be attribution noise (G3.3): an unknown parameter can select another
		// page, and `s` is a search whose results never match the front page.
		$query = isset( $server['QUERY_STRING'] ) ? (string) $server['QUERY_STRING'] : self::query_of( $uri );

		if ( ! self::query_is_ignorable( $query, $config ) ) {
			$decision['reason'] = 'query-string';

			return $decision;
		}

		$scheme  = self::scheme( $server, $config );
		$variant = self::variant( $server, $config );
		$vary    = self::vary_fingerprint( $cookies, $config );

		$decision['scheme']  = $scheme;
		$decision['variant'] = $variant;
		$decision['key']     = self::key( $scheme, $host, $path, $variant, $vary );
		$decision['ok']      = true;

		return $decision;
	}

	/**
	 * Request environment keys the mobile variant depends on, mirrored by the
	 * drop-in: `wp_is_mobile()` prefers the client hint when the browser sends it.
	 *
	 * @param array<string, mixed> $server Request environment.
	 */
	public static function is_mobile( array $server ): bool {
		if ( isset( $server['HTTP_SEC_CH_UA_MOBILE'] ) ) {
			// `Sec-CH-UA-Mobile: ?1` is the structured-header boolean for "mobile".
			return '?1' === (string) $server['HTTP_SEC_CH_UA_MOBILE'];
		}

		$user_agent = isset( $server['HTTP_USER_AGENT'] ) ? (string) $server['HTTP_USER_AGENT'] : '';

		if ( '' === $user_agent ) {
			return false;
		}

		// Exactly the table of wp_is_mobile(), so a tablet is classified the same
		// way WordPress classifies it.
		foreach ( array( 'Mobile', 'Android', 'Silk/', 'Kindle', 'BlackBerry', 'Opera Mini', 'Opera Mobi' ) as $token ) {
			if ( str_contains( $user_agent, $token ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Cache-key variant of a request: `mobile` or `desktop` (G3.2).
	 *
	 * @param array<string, mixed> $server Request environment.
	 * @param array<string, mixed> $config Runtime configuration.
	 */
	public static function variant( array $server, array $config ): string {
		$enabled = array_key_exists( 'mobile_variant', $config ) ? (bool) $config['mobile_variant'] : self::DEFAULT_MOBILE_VARIANT;

		if ( $enabled && self::is_mobile( $server ) ) {
			return self::VARIANT_MOBILE;
		}

		return self::VARIANT_DESKTOP;
	}

	/**
	 * Whether a cookie in the request means a private visitor (G3.7).
	 *
	 * @param array<string, mixed> $cookies Visitor cookies.
	 * @param array<string, mixed> $config  Runtime configuration.
	 */
	public static function has_bypass_cookie( array $cookies, array $config ): bool {
		$prefixes = self::bypass_cookies( $config );

		foreach ( array_keys( $cookies ) as $name ) {
			$name = strtolower( (string) $name );

			foreach ( $prefixes as $prefix ) {
				if ( str_starts_with( $name, $prefix ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * The cookie prefixes that bypass the cache: the mandatory ones plus the
	 * configured list.
	 *
	 * @param array<string, mixed> $config Runtime configuration.
	 * @return list<string>
	 */
	public static function bypass_cookies( array $config ): array {
		$configured = array_key_exists( 'bypass_cookies', $config ) ? $config['bypass_cookies'] : self::DEFAULT_BYPASS_COOKIES;

		return array_values( array_unique( array_merge( self::ALWAYS_BYPASS_COOKIES, self::sanitize_tokens( $configured ) ) ) );
	}

	/**
	 * The cookies whose value is part of the key (G3.7). Empty by default.
	 *
	 * @param array<string, mixed> $config Runtime configuration.
	 * @return list<string>
	 */
	public static function vary_cookies( array $config ): array {
		return self::sanitize_tokens( $config['vary_cookies'] ?? array() );
	}

	/**
	 * Whether every parameter of a query string is one the operator ignores.
	 *
	 * An empty query is ignorable; `s` never is.
	 *
	 * @param string               $query  Raw query string, without the `?`.
	 * @param array<string, mixed> $config Runtime configuration.
	 */
	public static function query_is_ignorable( string $query, array $config ): bool {
		$query = trim( $query );

		if ( '' === $query ) {
			return true;
		}

		$ignored = self::sanitize_tokens( array_key_exists( 'ignored_query_params', $config ) ? $config['ignored_query_params'] : self::DEFAULT_IGNORED_QUERY_PARAMS );

		foreach ( explode( '&', $query ) as $pair ) {
			if ( '' === $pair ) {
				continue;
			}

			$separator = strpos( $pair, '=' );
			$name      = strtolower( rawurldecode( false === $separator ? $pair : substr( $pair, 0, $separator ) ) );

			if ( '' === $name || 's' === $name ) {
				return false;
			}

			if ( ! self::is_ignored_name( $name, $ignored ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The part of a vary cookie that enters the key: a hash, never the value.
	 *
	 * @param array<string, mixed> $cookies Visitor cookies.
	 * @param array<string, mixed> $config  Runtime configuration.
	 */
	public static function vary_fingerprint( array $cookies, array $config ): string {
		$varied = array();

		foreach ( self::vary_cookies( $config ) as $name ) {
			if ( ! array_key_exists( $name, $cookies ) ) {
				continue;
			}

			$value = $cookies[ $name ];

			if ( ! is_scalar( $value ) ) {
				continue;
			}

			$varied[] = $name . '=' . (string) $value;
		}

		if ( array() === $varied ) {
			return '';
		}

		return sha1( implode( '|', $varied ) );
	}

	/**
	 * Normalise a configured token list: trimmed, lower-cased, de-duplicated.
	 *
	 * @param mixed $value Configured value.
	 * @return list<string>
	 */
	public static function sanitize_tokens( $value ): array {
		$tokens = array();

		// A malformed value is no tokens at all, never one token that happens to
		// be the whole string: the caller asked for a list.
		if ( ! is_array( $value ) ) {
			return $tokens;
		}

		foreach ( $value as $token ) {
			if ( ! is_scalar( $token ) ) {
				continue;
			}

			$token = strtolower( trim( (string) preg_replace( '/[\x00-\x1F\x7F]/', '', (string) $token ) ) );

			if ( '' === $token || in_array( $token, $tokens, true ) ) {
				continue;
			}

			$tokens[] = substr( $token, 0, self::MAX_TOKEN_BYTES );

			if ( count( $tokens ) >= self::MAX_TOKENS ) {
				break;
			}
		}

		return $tokens;
	}

	/**
	 * Whether a lower-cased parameter name is one of the ignored tokens.
	 *
	 * @param string       $name     Parameter name, lower-cased.
	 * @param list<string> $ignored  Ignored tokens; a trailing `*` is a prefix.
	 */
	private static function is_ignored_name( string $name, array $ignored ): bool {
		foreach ( $ignored as $token ) {
			if ( str_ends_with( $token, '*' ) ) {
				if ( str_starts_with( $name, substr( $token, 0, -1 ) ) ) {
					return true;
				}

				continue;
			}

			if ( $name === $token ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The canonical path of a request URI, or null when it is not canonical.
	 *
	 * Rejects instead of normalising: a URI that can be read two ways is how a
	 * page ends up under a key that belongs to another page.
	 *
	 * @param string $uri Raw REQUEST_URI.
	 */
	public static function canonical_path( string $uri ): ?string {
		$path = substr( $uri, 0, strcspn( $uri, '?#' ) );

		if ( '' === $path || '/' !== $path[0] ) {
			return null;
		}

		if ( 1 === preg_match( self::NON_PRINTABLE, $path ) ) {
			return null;
		}

		if ( str_contains( $path, '\\' ) || str_contains( $path, '//' ) ) {
			return null;
		}

		if ( str_contains( $path, '%' ) ) {
			if ( 1 === preg_match( '/%(?![0-9A-Fa-f]{2})/', $path ) ) {
				return null;
			}

			$decoded = rawurldecode( $path );

			if ( '' === $decoded ) {
				return null;
			}

			// An escape may not change the structure of the path: no encoded
			// separator, no encoded dot, no encoded backslash, no NUL, no double
			// encoding and nothing outside printable ASCII. `%2D` and `-` must
			// read the same, which is why the decoded form is the one that counts.
			if ( 1 === preg_match( self::DECODED_FORBIDDEN, $decoded ) ) {
				return null;
			}

			if ( 1 === preg_match( self::NON_PRINTABLE, $decoded ) ) {
				return null;
			}

			if ( substr_count( $decoded, '/' ) !== substr_count( $path, '/' ) ) {
				return null;
			}

			$path = $decoded;
		}

		foreach ( explode( '/', $path ) as $segment ) {
			if ( '.' === $segment || '..' === $segment ) {
				return null;
			}
		}

		return $path;
	}

	/**
	 * Whether a canonical path is one of the excluded segments.
	 *
	 * Matched case-insensitively (F6): WordPress resolves `/WP-ADMIN/` and
	 * `/wp-admin/` to the same screen, and Apache/nginx pass the path through as it
	 * arrived, so a case-sensitive list made `/WP-ADMIN/` a cacheable page — a
	 * private screen stored and then served to visitors.
	 */
	public static function is_excluded( string $path ): bool {
		foreach ( explode( '/', trim( $path, '/' ) ) as $segment ) {
			if ( in_array( strtolower( $segment ), self::EXCLUDED_SEGMENTS, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a canonical path is a static file rather than a page.
	 */
	public static function is_static( string $path ): bool {
		return 1 === preg_match( self::STATIC_PATTERN, $path );
	}

	/**
	 * The site host a request belongs to, or '' when it is not one of ours.
	 *
	 * @param array<string, mixed> $server Request environment.
	 * @param array<string, mixed> $config Runtime configuration.
	 */
	public static function host( array $server, array $config ): string {
		$host = self::normalize_host( isset( $server['HTTP_HOST'] ) ? (string) $server['HTTP_HOST'] : '' );

		if ( '' === $host ) {
			return '';
		}

		$allowed = array();

		foreach ( (array) ( $config['hosts'] ?? array() ) as $candidate ) {
			$normalized = self::normalize_host( (string) $candidate );

			if ( '' !== $normalized ) {
				$allowed[] = $normalized;
			}
		}

		return in_array( $host, $allowed, true ) ? $host : '';
	}

	/**
	 * Lower-case host without its port, or '' when it cannot be a site host.
	 */
	public static function normalize_host( string $host ): string {
		$host = strtolower( trim( $host ) );

		if ( '' === $host ) {
			return '';
		}

		if ( 1 === preg_match( '/^([^:\[\]]+):\d{1,5}$/', $host, $matches ) ) {
			$host = $matches[1];
		}

		// Letters, digits, dots and hyphens only: no user info, no brackets, no
		// trailing dot, no IP literal. The result is used as a directory name.
		if ( 1 !== preg_match( '/^[a-z0-9]([a-z0-9._-]*[a-z0-9])?$/', $host ) ) {
			return '';
		}

		return $host;
	}

	/**
	 * Request scheme. `X-Forwarded-Proto` is honoured only behind a trusted proxy.
	 *
	 * @param array<string, mixed> $server Request environment.
	 * @param array<string, mixed> $config Runtime configuration.
	 */
	public static function scheme( array $server, array $config ): string {
		$https = ! empty( $server['HTTPS'] ) && 'off' !== strtolower( (string) $server['HTTPS'] );

		if ( ! $https && isset( $server['SERVER_PORT'] ) && '443' === (string) $server['SERVER_PORT'] ) {
			$https = true;
		}

		if ( ! $https && ! empty( $config['trusted_proxy'] ) && isset( $server['HTTP_X_FORWARDED_PROTO'] ) ) {
			$forwarded = explode( ',', (string) $server['HTTP_X_FORWARDED_PROTO'] );

			$https = 'https' === strtolower( trim( (string) $forwarded[0] ) );
		}

		return $https ? 'https' : 'http';
	}

	/**
	 * Cache key: scheme, validated host, canonical path, variant and, when the
	 * operator asked for it, the fingerprint of the varying cookies.
	 */
	public static function key( string $scheme, string $host, string $path, string $variant = self::VARIANT_DESKTOP, string $vary = '' ): string {
		$key = $scheme . '|' . $host . '|' . $path . '|' . ( self::VARIANT_MOBILE === $variant ? self::VARIANT_MOBILE : self::VARIANT_DESKTOP );

		if ( '' !== $vary ) {
			$key .= '|' . $vary;
		}

		return sha1( $key );
	}

	/**
	 * Absolute path of a stored page: `pages/<host>/<generation>/<key>.php`.
	 */
	public static function page_path( string $root, string $host, int $generation, string $key ): string {
		$safe_host = self::normalize_host( $host );

		if ( '' === $safe_host ) {
			$safe_host = 'unknown-host';
		}

		return rtrim( $root, '/' ) . '/pages/' . $safe_host . '/' . max( 1, $generation ) . '/' . $key . '.php';
	}

	/**
	 * The site's own hosts, derived from its configured URLs.
	 *
	 * @param array<int, string> $urls Site URL and home URL.
	 * @return list<string>
	 */
	public static function hosts_from_urls( array $urls ): array {
		$hosts = array();

		foreach ( $urls as $url ) {
			// Deliberately no parse_url(): this class is pure and also runs in tests
			// without WordPress, and only the authority part matters here.
			if ( 1 !== preg_match( '#^[a-z][a-z0-9+.-]*://([^/?\#]+)#i', (string) $url, $matches ) ) {
				continue;
			}

			$normalized = self::normalize_host( $matches[1] );

			if ( '' !== $normalized ) {
				$hosts[] = $normalized;
			}
		}

		return array_values( array_unique( $hosts ) );
	}

	/**
	 * Query string of a request URI, for environments that do not set it.
	 */
	private static function query_of( string $uri ): string {
		$position = strpos( $uri, '?' );

		if ( false === $position ) {
			return '';
		}

		$query = substr( $uri, $position + 1 );
		$hash  = strpos( $query, '#' );

		return false === $hash ? $query : substr( $query, 0, $hash );
	}
}
