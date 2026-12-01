<?php
/**
 * We Cache — advanced-cache.php drop-in.
 * We Cache drop-in revision: 4
 *
 * A self-contained page cache: it must run before WordPress loads, so it cannot
 * depend on the plugin's classes, on any other plugin, or on the database.
 *
 * The engine is on when `config.php` says `active` is true. That file is a PHP
 * array written by the plugin: a direct request executes it and prints nothing,
 * which is the only protection left on a host that ignores `.htaccess` (G1.8).
 * The same is true for the stored pages (PHP-guarded files) and the metadata
 * sidecars.
 *
 * Safety rules that keep private content out of the cache live in skip_reason()
 * and in the store guards. When in doubt, the request is not cached.
 *
 * Decision logging (T1.2) is off unless WE_CACHE_DEBUG or the temporary switch
 * recorded in config.php is on, and it stores the path only: never the query
 * string, never anything a visitor could use to forge a line. The aggregated
 * counters of `private/stats.php` (G2.9) are always on and hold no path at all.
 *
 * @package WeCache
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	return;
}

/**
 * Page cache engine.
 */
final class We_Cache_Engine {

	/**
	 * Revision of this file, written by the plugin into its header as well.
	 *
	 * The plugin compares the ownership line of the installed copy with the one it
	 * ships and reinstalls when it is lower (G2.1); `WeCache\Dropin` reads this
	 * constant too, so the two can never disagree.
	 */
	public const REVISION = 4;

	/** Every stored page is PHP that exits: a direct request prints nothing. */
	private const PAGE_PREFIX = "<?php exit; ?>\n";

	/** Hard ceiling for a stored page. */
	private const MAX_BYTES = 2097152;

	/** Default page lifetime: ten hours, so a page never outlives its nonces. */
	private const DEFAULT_TTL = 36000;

	/** Shortest lifetime worth a cache, in seconds. */
	private const MIN_TTL = 3600;

	/** Longest lifetime the panel accepts, in seconds. */
	private const MAX_TTL = 2592000;

	/** Cache lifetime a hit announces (G3.5). */
	private const DEFAULT_CACHE_CONTROL = 'max-age=0, must-revalidate';

	/** A `Cache-Control` value is one header line. */
	private const MAX_CACHE_CONTROL = 200;

	/** Variants of the same URL: Divi renders a different document for each. */
	private const VARIANT_DESKTOP = 'desktop';

	private const VARIANT_MOBILE = 'mobile';

	/** Separate mobile cache is on unless the operator turns it off (G3.2). */
	private const DEFAULT_MOBILE_VARIANT = true;

	/**
	 * Mirror of WeCache\Paths::DEFAULT_IGNORED_QUERY_PARAMS (G3.3).
	 *
	 * A trailing `*` is a prefix.
	 */
	private const DEFAULT_IGNORED_QUERY_PARAMS = array(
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

	/** Mirror of WeCache\Paths::ALWAYS_BYPASS_COOKIES: never removable (G3.7). */
	private const ALWAYS_BYPASS_COOKIES = array(
		'wordpress_logged_in_',
		'wordpress_sec_',
		'wp-postpass_',
		'wp-resetpass-',
	);

	/** Mirror of WeCache\Paths::DEFAULT_BYPASS_COOKIES. */
	private const DEFAULT_BYPASS_COOKIES = array(
		'wordpress_logged_in_',
		'wordpress_sec_',
		'wp-postpass_',
		'wp-resetpass-',
		'comment_author_',
		'woocommerce_items_in_cart',
		'wp_woocommerce_session_',
		'edd_',
		// F4: Polylang and WPML keep the chosen language in a cookie the theme reads
		// before rendering, so a cached page may belong to another language.
		'pll_language',
		'_icl_current_language',
		'_icl_current_admin_language_',
		'_icl_visitor_lang_js',
		'wpml_',
	);

	/** Files and directory names are hashed, so no user input reaches the path. */
	private static string $root = '';

	/**
	 * Mirror of WeCache\Paths::EXCLUDED_SEGMENTS.
	 *
	 * The drop-in runs before WordPress and cannot load a plugin class, so the
	 * rule table exists twice on purpose. `tests/dropin/PathsMirrorTest.php`
	 * drives the same requests through both copies.
	 */
	private const EXCLUDED_SEGMENTS = array(
		'wp-admin',
		'wp-login.php',
		'wp-json',
		'xmlrpc.php',
		'wp-cron.php',
		'wp-comments-post.php',
		'feed',
	);

	/** Mirror of WeCache\Paths::STATIC_PATTERN. */
	private const STATIC_PATTERN = '/\.(php|xml|txt|json|map|jpg|jpeg|png|gif|webp|avif|svg|ico|css|js|pdf|zip|woff2?|mp4|webm)$/i';

	/** Characters a decoded path may never gain from an escape. */
	private const DECODED_FORBIDDEN = '/[%\\\\.\x00-\x1F\x7F]/';

	/** Anything outside printable ASCII is refused: `%2D` must read as `-`. */
	private const NON_PRINTABLE = '/[^\x21-\x7E]/';

	/** Response headers a hit is allowed to replay (G1.6). */
	private const HEADER_ALLOW = array(
		'content-type',
		'content-security-policy',
		'content-security-policy-report-only',
		'link',
		'x-frame-options',
		'x-content-type-options',
		'referrer-policy',
		'permissions-policy',
		'strict-transport-security',
		'x-robots-tag',
		'vary',
	);

	/**
	 * Mirror of WeCache\Guard::INDEX_CONTENTS.
	 *
	 * The drop-in runs before WordPress and cannot load a plugin class, so the
	 * guard helper exists twice on purpose. Both copies write exactly the same
	 * bytes and are compared by tests/integration/DropInStoreTest.php.
	 */
	private const INDEX_SILENCE = "<?php\n// Silence.\n";

	/** Mirror of WeCache\Guard::HTACCESS_CONTENTS: deny in both Apache syntaxes. */
	private const HTACCESS_DENY = "# We Cache (T1.3): the page cache is written by PHP and must never be\n"
		. "# downloaded directly. nginx ignores this file: use the snippet that the\n"
		. "# plugin diagnostics shows for nginx.\n"
		. "\n"
		. "<IfModule mod_authz_core.c>\n"
		. "\tRequire all denied\n"
		. "</IfModule>\n"
		. "\n"
		. "<IfModule !mod_authz_core.c>\n"
		. "\tOrder allow,deny\n"
		. "\tDeny from all\n"
		. "</IfModule>\n";

	/**
	 * Mirror of WeCache\Guard::ROOT_HTACCESS_CONTENTS: the cache root denies by target.
	 *
	 * B1: this file used to write the blanket denial above into the cache root,
	 * which is not what `WeCache\Guard` expects there. The two writers took turns
	 * rewriting the same `.htaccess` (317 B from the engine, 624 B from the
	 * plugin), so `wp we-cache diagnose` reported `fail` right after a page was
	 * stored and the activation gate could refuse a site that was correct. On top
	 * of that, a blanket denial in the parent makes `static/` unreachable however
	 * the child directory allows it (G5.2), because an allow rule never wins
	 * against a `Require all denied` inherited from above.
	 *
	 * `gz` is not in the deny list (F1): no state file of this plugin is a gzip
	 * archive, while the static copies of G5.2 are `index-….html.gz` when
	 * precompression is on -- and that extension inherited into `static/` answered
	 * 403 to every browser that sent `Accept-Encoding: gzip`.
	 *
	 * These bytes have to stay identical to the plugin's constant: the drop-in is
	 * self-contained and cannot load the class, so the parity is enforced by
	 * tests/dropin/GuardMirrorTest.php, not by a comment.
	 */
	private const ROOT_HTACCESS_DENY = "# We Cache (T1.3/G5.2): this tree is written by PHP and must never be downloaded\n"
		. "# directly. The only exception is `static/`, which holds the HTML copies the\n"
		. "# server may deliver when that option is on; it carries its own guard file.\n"
		. "# nginx ignores this file: use the snippet the plugin diagnostics shows.\n"
		. "\n"
		. "Options -Indexes\n"
		. "\n"
		. "<IfModule mod_authz_core.c>\n"
		. "\t<FilesMatch \"\\.(php|phtml|phar|txt|json|log|lock|tmp|bak)$\">\n"
		. "\t\tRequire all denied\n"
		. "\t</FilesMatch>\n"
		. "</IfModule>\n"
		. "\n"
		. "<IfModule !mod_authz_core.c>\n"
		. "\t<FilesMatch \"\\.(php|phtml|phar|txt|json|log|lock|tmp|bak)$\">\n"
		. "\t\tOrder allow,deny\n"
		. "\t\tDeny from all\n"
		. "\t</FilesMatch>\n"
		. "</IfModule>\n";

	private static string $key = '';

	private static string $variant = self::VARIANT_DESKTOP;

	private static string $request_path = '';

	private static string $host = '';

	private static string $scheme = 'http';

	private static int $generation = 1;

	private static bool $eligible = false;

	private static bool $buffering = false;

	/** Marker the optimizer writes into a page it rewrote (G3.8). */
	public const MARKER = '<!-- optimizado por We Cache -->';

	/**
	 * Aggregated counters of the request in flight (G2.9).
	 *
	 * @var array{hit: int, miss: int, stored: int, bypass: array<string, int>}
	 */
	private static array $counters = array(
		'hit'    => 0,
		'miss'   => 0,
		'stored' => 0,
		'bypass' => array(),
	);

	/** Whether this request is allowed to write counters at all. */
	private static bool $counting = false;

	/** Keeps the deferred counters flush from being queued twice. */
	private static bool $finish_queued = false;

	/** @var array<string, mixed>|null */
	private static ?array $config = null;

	/**
	 * Accumulates everything the page prints.
	 *
	 * A plain ob_get_contents() at shutdown is not enough: any plugin that calls
	 * ob_flush() mid-render sends its bytes to the visitor and clears them from
	 * the buffer, so the stored copy would be missing that part. Capturing in
	 * chunks through a callback keeps both halves.
	 */
	private static string $captured = '';

	/**
	 * Boot the engine for this request: decide, then serve or start buffering.
	 */
	public static function boot(): void {
		self::$root = defined( 'WE_CACHE_ROOT' ) ? (string) WE_CACHE_ROOT : __DIR__ . '/cache/we-cache';

		$config = self::config();

		// G1.8/G1.4: the switch lives in config.php. No active configuration, no
		// serving and no storing at all.
		if ( empty( $config['active'] ) ) {
			self::log( 'disabled' );

			return;
		}

		// G1.5: the state is shared by a whole network, so it is not supported in v1.
		if ( ! empty( $config['multisite'] ) ) {
			self::log( 'skipped: multisite-unsupported' );

			return;
		}

		// G2.9: the counters are always on. One request, one write, at the end. The
		// generation is read here, not only for eligible requests, so a bypass is
		// counted against the generation it actually happened in.
		self::$counting   = true;
		self::$generation = self::generation();

		register_shutdown_function( array( self::class, 'finish' ) );

		$reason = self::skip_reason();

		if ( null !== $reason ) {
			self::count_bypass( $reason );
			self::log( 'skipped: ' . $reason );

			return;
		}

		self::$eligible = true;

		$path = self::page_path();
		$meta = self::is_fresh( $path ) ? self::read_meta( $path ) : null;

		if ( null !== $meta ) {
			self::serve( $path, $meta );
		}

		++self::$counters['miss'];
		self::log( 'miss' );
		self::start_buffer();

		if ( ! headers_sent() && self::debug_enabled() ) {
			header( 'X-We-Cache: miss' );
		}
	}

	/**
	 * The single gate that decides whether a request may touch the cache.
	 *
	 * Returns null when the request is cacheable, or the reason it is not. The
	 * rules are the mirror of `WeCache\Paths::decide()`.
	 */
	private static function skip_reason(): ?string {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';

		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return 'method-' . strtolower( $method );
		}

		// Defined is enough at boot time: a false value is not a promise.
		if ( defined( 'DONOTCACHEPAGE' ) ) {
			return 'donotcachepage';
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return 'wp-cli';
		}

		// HTTP Basic Auth means a private staging area: never cache it.
		if ( ! empty( $_SERVER['PHP_AUTH_USER'] ) || ! empty( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
			return 'http-auth';
		}

		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '/';
		$path = self::canonical_path( $uri );

		if ( null === $path ) {
			return 'non-canonical';
		}

		self::$request_path = $path;

		if ( self::is_excluded( $path ) ) {
			return 'excluded-path';
		}

		if ( 1 === preg_match( self::STATIC_PATTERN, $path ) ) {
			return 'not-a-page';
		}

		// WordPress redirects a permalink without its trailing slash; caching both
		// forms would serve the same page under two keys and never converge.
		if ( '/' !== $path && ! str_ends_with( $path, '/' ) ) {
			return 'non-canonical';
		}

		$host = self::request_host();

		if ( '' === $host ) {
			return 'unknown-host';
		}

		self::$host = $host;

		if ( self::has_bypass_cookie() ) {
			return 'session-cookie';
		}

		$accept = isset( $_SERVER['HTTP_ACCEPT'] ) ? strtolower( (string) $_SERVER['HTTP_ACCEPT'] ) : '*/*';

		if ( ! str_contains( $accept, 'text/html' ) && ! str_contains( $accept, '*/*' ) ) {
			return 'not-html';
		}

		// G3.3: attribution parameters do not change the page. Anything else in the
		// query — a search, a preview, pagination — does, and is left to WordPress.
		$query = isset( $_SERVER['QUERY_STRING'] ) ? (string) $_SERVER['QUERY_STRING'] : '';

		if ( ! self::query_is_ignorable( $query ) ) {
			return 'query-string';
		}

		self::$scheme     = self::request_scheme();
		self::$generation = self::generation();
		self::$variant    = self::request_variant();
		self::$key        = self::request_key( $path );

		return null;
	}

	/**
	 * The cache key of an eligible request: scheme, host, path, variant and, when
	 * the operator asked for it, the fingerprint of the varying cookies (G3.7).
	 *
	 * Mirrors `WeCache\Paths::key()`.
	 */
	private static function request_key( string $path ): string {
		$key = self::$scheme . '|' . self::$host . '|' . $path . '|' . self::$variant;

		$vary = self::vary_fingerprint();

		if ( '' !== $vary ) {
			$key .= '|' . $vary;
		}

		return sha1( $key );
	}

	/**
	 * Mirror of `WeCache\Paths::is_mobile()`: exactly the table of wp_is_mobile(),
	 * including the client hint WordPress prefers over the user agent.
	 */
	private static function is_mobile(): bool {
		if ( isset( $_SERVER['HTTP_SEC_CH_UA_MOBILE'] ) ) {
			return '?1' === (string) $_SERVER['HTTP_SEC_CH_UA_MOBILE'];
		}

		$user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) $_SERVER['HTTP_USER_AGENT'] : '';

		if ( '' === $user_agent ) {
			return false;
		}

		foreach ( array( 'Mobile', 'Android', 'Silk/', 'Kindle', 'BlackBerry', 'Opera Mini', 'Opera Mobi' ) as $token ) {
			if ( str_contains( $user_agent, $token ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Variant of this request (G3.2). Mirrors `WeCache\Paths::variant()`.
	 */
	private static function request_variant(): string {
		$config  = self::config();
		$enabled = array_key_exists( 'mobile_variant', $config ) ? (bool) $config['mobile_variant'] : self::DEFAULT_MOBILE_VARIANT;

		if ( $enabled && self::is_mobile() ) {
			return self::VARIANT_MOBILE;
		}

		return self::VARIANT_DESKTOP;
	}

	/**
	 * Whether a request cookie means a private visitor (G3.7).
	 */
	private static function has_bypass_cookie(): bool {
		$prefixes = self::bypass_cookies();

		foreach ( array_keys( (array) $_COOKIE ) as $name ) {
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
	 * Cookie prefixes that bypass the cache: the mandatory ones plus the configured
	 * list. Mirrors `WeCache\Paths::bypass_cookies()`.
	 *
	 * @return list<string>
	 */
	private static function bypass_cookies(): array {
		$config     = self::config();
		$configured = array_key_exists( 'bypass_cookies', $config ) ? $config['bypass_cookies'] : self::DEFAULT_BYPASS_COOKIES;

		return array_values( array_unique( array_merge( self::ALWAYS_BYPASS_COOKIES, self::tokens( $configured ) ) ) );
	}

	/**
	 * Fingerprint of the varying cookies, or '' when none is configured. The raw
	 * cookie value never reaches a file name: only this hash does.
	 */
	private static function vary_fingerprint(): string {
		$config = self::config();
		$names  = self::tokens( $config['vary_cookies'] ?? array() );
		$varied = array();

		foreach ( $names as $name ) {
			if ( ! array_key_exists( $name, (array) $_COOKIE ) ) {
				continue;
			}

			$value = $_COOKIE[ $name ];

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
	 * Whether every parameter of a query string is attribution noise (G3.3).
	 * `s` never is. Mirrors `WeCache\Paths::query_is_ignorable()`.
	 */
	private static function query_is_ignorable( string $query ): bool {
		$query = trim( $query );

		if ( '' === $query ) {
			return true;
		}

		$config  = self::config();
		$ignored = self::tokens( array_key_exists( 'ignored_query_params', $config ) ? $config['ignored_query_params'] : self::DEFAULT_IGNORED_QUERY_PARAMS );

		foreach ( explode( '&', $query ) as $pair ) {
			if ( '' === $pair ) {
				continue;
			}

			$separator = strpos( $pair, '=' );
			$name      = strtolower( rawurldecode( false === $separator ? $pair : substr( $pair, 0, $separator ) ) );

			if ( '' === $name || 's' === $name ) {
				return false;
			}

			$matched = false;

			foreach ( $ignored as $token ) {
				if ( str_ends_with( $token, '*' ) ) {
					$matched = str_starts_with( $name, substr( $token, 0, -1 ) );
				} else {
					$matched = $name === $token;
				}

				if ( $matched ) {
					break;
				}
			}

			if ( ! $matched ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Normalise a configured token list. Mirrors `WeCache\Paths::sanitize_tokens()`.
	 *
	 * @param mixed $value Configured value.
	 * @return list<string>
	 */
	private static function tokens( $value ): array {
		$tokens = array();

		if ( ! is_array( $value ) ) {
			return $tokens;
		}

		foreach ( $value as $token ) {
			if ( ! is_scalar( $token ) ) {
				continue;
			}

			$token = (string) preg_replace( '/[\x00-\x1F\x7F]/', '', (string) $token );
			$token = strtolower( trim( $token ) );

			if ( '' === $token || in_array( $token, $tokens, true ) ) {
				continue;
			}

			$tokens[] = substr( $token, 0, 300 );

			if ( count( $tokens ) >= 200 ) {
				break;
			}
		}

		return $tokens;
	}

	/**
	 * Canonical path of a request URI, or null. Mirrors WeCache\Paths.
	 */
	private static function canonical_path( string $uri ): ?string {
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
			// encoding and nothing outside printable ASCII.
			if ( 1 === preg_match( self::DECODED_FORBIDDEN, $decoded ) || 1 === preg_match( self::NON_PRINTABLE, $decoded ) ) {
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
	 * Whether the canonical path is one of the excluded segments.
	 *
	 * Case-insensitive, mirroring WeCache\Paths::is_excluded() (F6): `/WP-ADMIN/` is
	 * the same screen as `/wp-admin/` and must never be stored.
	 */
	private static function is_excluded( string $path ): bool {
		foreach ( explode( '/', trim( $path, '/' ) ) as $segment ) {
			if ( in_array( strtolower( $segment ), self::EXCLUDED_SEGMENTS, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The site host this request belongs to, or '' when it is not one of ours.
	 */
	private static function request_host(): string {
		$host = self::normalize_host( isset( $_SERVER['HTTP_HOST'] ) ? (string) $_SERVER['HTTP_HOST'] : '' );

		if ( '' === $host ) {
			return '';
		}

		$allowed = array();

		foreach ( (array) ( self::config()['hosts'] ?? array() ) as $candidate ) {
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
	private static function normalize_host( string $host ): string {
		$host = strtolower( trim( $host ) );

		if ( '' === $host ) {
			return '';
		}

		if ( 1 === preg_match( '/^([^:\[\]]+):\d{1,5}$/', $host, $matches ) ) {
			$host = $matches[1];
		}

		if ( 1 !== preg_match( '/^[a-z0-9]([a-z0-9._-]*[a-z0-9])?$/', $host ) ) {
			return '';
		}

		return $host;
	}

	/**
	 * Request scheme. `X-Forwarded-Proto` counts only behind a trusted proxy.
	 */
	private static function request_scheme(): string {
		$https = ! empty( $_SERVER['HTTPS'] ) && 'off' !== strtolower( (string) $_SERVER['HTTPS'] );

		if ( ! $https && isset( $_SERVER['SERVER_PORT'] ) && '443' === (string) $_SERVER['SERVER_PORT'] ) {
			$https = true;
		}

		if ( ! $https && ! empty( self::config()['trusted_proxy'] ) && isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) ) {
			$forwarded = explode( ',', (string) $_SERVER['HTTP_X_FORWARDED_PROTO'] );

			$https = 'https' === strtolower( trim( (string) $forwarded[0] ) );
		}

		return $https ? 'https' : 'http';
	}

	/**
	 * Absolute path of the page this request would use.
	 */
	private static function page_path(): string {
		return self::$root . '/pages/' . self::$host . '/' . max( 1, self::$generation ) . '/' . self::$key . '.php';
	}

	/**
	 * Generation being served, from the runtime configuration.
	 */
	private static function generation(): int {
		return max( 1, (int) ( self::config()['generation'] ?? 1 ) );
	}

	/**
	 * Page lifetime in seconds from the runtime configuration (G3.1).
	 *
	 * `0` means "never expires": the site invalidates by purging. Anything else fits
	 * between the one-hour floor and the ceiling, and a value that is not a number
	 * is the default. Mirrors `WeCache\RuntimeConfig::sanitize_ttl()`.
	 */
	private static function ttl(): int {
		$value = self::config()['ttl'] ?? self::DEFAULT_TTL;

		if ( ! is_numeric( $value ) ) {
			return self::DEFAULT_TTL;
		}

		$ttl = (int) $value;

		if ( 0 === $ttl ) {
			return 0;
		}

		return max( self::MIN_TTL, min( self::MAX_TTL, $ttl ) );
	}

	/**
	 * A page is fresh when both the body and its sidecar exist and are young
	 * enough: a page without metadata cannot be typed, so it is re-rendered.
	 */
	private static function is_fresh( string $path ): bool {
		if ( ! is_file( $path ) || ! is_file( $path . '.meta.php' ) ) {
			return false;
		}

		$ttl = self::ttl();

		if ( 0 === $ttl ) {
			return true;
		}

		$age = time() - (int) filemtime( $path );

		return $age >= 0 && $age < $ttl;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private static function read_meta( string $path ): ?array {
		$file = $path . '.meta.php';

		ob_start();

		try {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A damaged sidecar must not break the response.
			$meta = @include $file;
		} catch ( \Throwable $error ) {
			$meta = null;
		}

		ob_end_clean();

		if ( ! is_array( $meta ) ) {
			return null;
		}

		if ( ! isset( $meta['content_type'] ) || ! is_string( $meta['content_type'] ) || ! str_contains( strtolower( $meta['content_type'] ), 'text/html' ) ) {
			return null;
		}

		return $meta;
	}

	/**
	 * Serve a stored page: replay its headers, then its body.
	 *
	 * A hit states its own validators (G3.5), so a returning visitor revalidates
	 * instead of downloading the document again and a shared cache can be told how
	 * long to keep it without guessing.
	 *
	 * @param string               $path Stored page.
	 * @param array<string, mixed> $meta Its sidecar.
	 */
	private static function serve( string $path, array $meta ): void {
		++self::$counters['hit'];
		self::log( 'hit' );

		$mtime = (int) filemtime( $path );
		$etag  = isset( $meta['etag'] ) && is_string( $meta['etag'] ) ? $meta['etag'] : '';
		if ( ! headers_sent() ) {
			foreach ( (array) ( $meta['headers'] ?? array() ) as $line ) {
				if ( ! is_string( $line ) ) {
					continue;
				}

				$colon = strpos( $line, ':' );

				if ( false === $colon ) {
					continue;
				}

				$name = strtolower( trim( substr( $line, 0, $colon ) ) );

				if ( 'content-type' === $name || ! in_array( $name, self::HEADER_ALLOW, true ) ) {
					continue;
				}

				header( $line, false );
			}

			header( 'Content-Type: ' . (string) $meta['content_type'], true );
			header( 'Cache-Control: ' . self::cache_control(), true );
			header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', $mtime ) . ' GMT', true );

			if ( '' !== $etag ) {
				header( 'ETag: ' . $etag, true );
			}

			// G1.7: nothing in a production response says it came from cache.
			if ( self::debug_enabled() ) {
				header( 'X-We-Cache: hit' );
				header( 'Age: ' . max( 0, time() - $mtime ) );
			}

			if ( self::not_modified( $etag, $mtime ) ) {
				http_response_code( 304 );

				self::count_and_exit();
			}
		}

		// A HEAD answer is the headers and nothing else: the body of a hit used to be
		// printed and then discarded by the SAPI, which wasted the whole read and made
		// a preflight download the page.
		if ( 'HEAD' === strtoupper( isset( $_SERVER['REQUEST_METHOD'] ) ? (string) $_SERVER['REQUEST_METHOD'] : 'GET' ) ) {
			self::count_and_exit();
		}

		self::emit( $path );

		self::count_and_exit();
	}

	/**
	 * Write the counters of this request, then end it (B2).
	 *
	 * A hit never reaches WordPress: `serve()` prints the page and exits, and
	 * WordPress's `shutdown` action -- the one `finish()` defers to once the plugin
	 * API is loaded, which `wp-settings.php` does before it includes this file -- is
	 * never fired. The hit was therefore never counted on the deployed site: `miss`,
	 * `stored` and `bypass` accumulated because those requests run WordPress and
	 * reach its shutdown action, while `hit` stayed at zero.
	 *
	 * Counting here instead makes the write independent of that action, once per
	 * request: `flush_counters()` clears the flag, so the shutdown path can never
	 * add the same hit twice.
	 */
	private static function count_and_exit(): void {
		self::flush_counters();

		exit;
	}

	/**
	 * `Cache-Control` of a hit: the configured policy, plus the opt-in `s-maxage`.
	 */
	private static function cache_control(): string {
		$value = self::config()['cache_control'] ?? self::DEFAULT_CACHE_CONTROL;
		$value = is_scalar( $value ) ? (string) $value : self::DEFAULT_CACHE_CONTROL;
		$value = (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $value );
		$value = trim( (string) preg_replace( '/\s+/', ' ', $value ) );

		if ( '' === $value ) {
			$value = self::DEFAULT_CACHE_CONTROL;
		}

		$value = substr( $value, 0, self::MAX_CACHE_CONTROL );

		$s_maxage = (int) ( self::config()['s_maxage'] ?? 0 );

		if ( $s_maxage > 0 ) {
			if ( ! str_contains( strtolower( $value ), 'public' ) ) {
				$value = 'public, ' . $value;
			}

			$value .= ', s-maxage=' . max( 0, min( self::MAX_TTL, $s_maxage ) );
		}

		return $value;
	}

	/**
	 * Whether the request's validators match the stored page (G3.5).
	 *
	 * `If-None-Match` wins: when it is present, `If-Modified-Since` is not consulted.
	 */
	private static function not_modified( string $etag, int $mtime ): bool {
		$if_none_match = isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) ? trim( (string) $_SERVER['HTTP_IF_NONE_MATCH'] ) : '';

		if ( '' !== $if_none_match ) {
			foreach ( explode( ',', $if_none_match ) as $candidate ) {
				$candidate = (string) preg_replace( '#^W/#', '', trim( $candidate ) );

				if ( '*' === $candidate ) {
					return true;
				}

				if ( '' !== $etag && $candidate === $etag ) {
					return true;
				}
			}

			return false;
		}

		if ( ! isset( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) ) {
			return false;
		}

		$since = strtotime( trim( (string) $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) );

		return false !== $since && $since >= $mtime;
	}

	/**
	 * Print a stored page, skipping the PHP guard at the top of the file.
	 */
	private static function emit( string $path ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged
		$handle = @fopen( $path, 'rb' );

		if ( false === $handle ) {
			return;
		}

		if ( 0 === fseek( $handle, strlen( self::PAGE_PREFIX ) ) ) {
			fpassthru( $handle );
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		@fclose( $handle );
	}

	/**
	 * Start capturing the response. The store itself is registered by boot()
	 * through finish(), which also writes the counters exactly once.
	 */
	private static function start_buffer(): void {
		if ( self::$buffering ) {
			return;
		}

		self::$buffering = true;
		ob_start( array( self::class, 'capture' ) );
	}

	/**
	 * Output buffer callback: keeps a copy and lets the bytes continue.
	 *
	 * `$phase` says why PHP is handing the chunk over. Only a write phase is part
	 * of the response: a chunk that arrives because someone called `ob_clean()` was
	 * discarded from it, and storing it would serve a document no visitor saw
	 * (G3.6).
	 */
	public static function capture( string $chunk, int $phase = 0 ): string {
		if ( 0 !== ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) ) {
			return $chunk;
		}

		self::$captured .= $chunk;

		return $chunk;
	}

	/**
	 * End of the request: store the page, then write the counters.
	 *
	 * Registered before WordPress registers its own shutdown handler, so when
	 * WordPress is loaded the work is deferred to its `shutdown` action at the
	 * highest priority: by then everything has been printed and every other
	 * shutdown callback has finished.
	 */
	public static function finish(): void {
		if ( self::$finish_queued ) {
			return;
		}

		if ( function_exists( 'add_action' ) && function_exists( 'did_action' ) && 0 === did_action( 'shutdown' ) ) {
			self::$finish_queued = true;
			add_action( 'shutdown', array( self::class, 'finish_now' ), PHP_INT_MAX );

			return;
		}

		self::finish_now();
	}

	/**
	 * The deferred half of finish(): store, then count.
	 */
	public static function finish_now(): void {
		self::store_now();
		self::flush_counters();
	}

	/**
	 * Writes the page once the whole response has been produced.
	 */
	public static function store_now(): void {
		// Only a request that started capturing may store. A hit never did: its body
		// was printed by serve(), and the server's own buffer must not be mistaken
		// for a page to write.
		if ( ! self::$eligible || ! self::$buffering ) {
			return;
		}

		$html = self::$captured;

		$pending = ob_get_contents();

		if ( is_string( $pending ) && '' !== $pending ) {
			$html .= $pending;
		}

		if ( '' === $html ) {
			return;
		}

		$status = http_response_code();

		if ( 200 !== $status ) {
			self::log( 'not-stored: status-' . (int) $status );

			return;
		}

		if ( strlen( $html ) > self::MAX_BYTES ) {
			self::log( 'not-stored: too-large' );

			return;
		}

		// G1.3/A1: the states that only become known while the theme renders.
		$state = self::private_state();

		if ( null !== $state ) {
			self::log( 'not-stored: ' . $state );

			return;
		}

		$headers      = array();
		$content_type = '';
		$set_cookie   = false;
		$private      = false;

		foreach ( headers_list() as $header ) {
			$colon = strpos( $header, ':' );

			if ( false === $colon ) {
				continue;
			}

			$name  = strtolower( trim( substr( $header, 0, $colon ) ) );
			$value = trim( substr( $header, $colon + 1 ) );

			if ( 'set-cookie' === $name ) {
				$set_cookie = true;
			}

			if ( 'cache-control' === $name && ( str_contains( strtolower( $value ), 'no-store' ) || str_contains( strtolower( $value ), 'private' ) ) ) {
				$private = true;
			}

			if ( 'content-type' === $name ) {
				$content_type = $value;
			}

			if ( 'vary' === $name ) {
				$value = self::filter_vary( $value );
			}

			if ( '' !== $value && in_array( $name, self::HEADER_ALLOW, true ) ) {
				$headers[] = $name . ': ' . $value;
			}
		}

		// A page that sets cookies is per-visitor until proven otherwise.
		if ( $set_cookie ) {
			self::log( 'not-stored: set-cookie' );

			return;
		}

		if ( $private ) {
			self::log( 'not-stored: private-headers' );

			return;
		}

		// G1.6: only an explicitly typed HTML response is a page. 0.3.0 stored a
		// response with no Content-Type and later served it as text/html.
		if ( '' === $content_type || ! str_contains( strtolower( $content_type ), 'text/html' ) ) {
			self::log( 'not-stored: content-type' );

			return;
		}

		// A purge that happened while this page was rendering invalidates it: the
		// generation is re-read from disk, because the state this request booted with
		// cannot see another request's write (G3.4).
		if ( self::generation_on_disk() !== self::$generation ) {
			self::log( 'not-stored: generation-changed' );

			return;
		}

		$path = self::page_path();
		$dir  = dirname( $path );

		// Optimizations are applied once, when the page is stored, so serving a hit
		// stays a plain file read. The plugin registers the pipeline once WordPress is
		// loaded (this runs at `shutdown`, so it is already there); without it — the
		// plugin is not loaded, or every optimizer is off — the page is stored exactly
		// as WordPress produced it.
		$html = self::optimize( $html );

		if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) {
			self::log( 'not-stored: mkdir' );

			return;
		}

		// T1.3: the directory is closed to HTTP before the page lands in it. R2: the
		// host directory above the generation is part of the same tree, and the
		// plugin's diagnostics inspect exactly that level (`pages/<host>`), so it
		// carries the same blanket denial. Leaving it to the plugin made a correct
		// site report `fail faltan 1: /pages/<host>` on every diagnose.
		self::guard_dir( $dir );
		self::guard_dir( dirname( $dir ) );

		// The sidecar describes the bytes that are about to be written, including
		// the validator a hit will announce (G3.5).
		$etag = '"' . sha1( $html ) . '"';

		self::write_meta( $path, $content_type, $headers, $etag );

		// Written last, and only while the generation still holds: a page is never
		// visible without the metadata that types it, and never in a generation that
		// a purge already discarded.
		if ( self::generation_on_disk() !== self::$generation ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- Removing the sidecar this request just wrote.
			@unlink( $path . '.meta.php' );
			self::log( 'not-stored: generation-changed' );

			return;
		}

		$tmp = $path . '.' . getmypid() . '.tmp';

		if ( false === @file_put_contents( $tmp, self::PAGE_PREFIX . $html, LOCK_EX ) ) {
			self::log( 'not-stored: write' );

			return;
		}

		if ( ! @rename( $tmp, $path ) ) {
			@unlink( $tmp );
			self::log( 'not-stored: rename' );

			return;
		}

		++self::$counters['stored'];

		// G5.2: the static copy is a side effect of storing a page that already passed
		// every guard, with the same bytes — never a second cacheability decision. The
		// writer stays in the plugin: the drop-in never loads plugin classes.
		self::write_static( $html );

		self::log( 'stored' );
	}

	/**
	 * The HTML the plugin's pipeline produced, or the document untouched.
	 *
	 * Contract: `plugin/src/Integration/README.md` §3. The device is the cache
	 * variant being written, decided at store time, never the visitor's UA at serve
	 * time: the mobile variant needs a different `src` inside the stored bytes.
	 */
	private static function optimize( string $html ): string {
		$pipeline = $GLOBALS['we_cache_html_pipeline'] ?? null;

		if ( ! is_callable( $pipeline ) ) {
			return $html;
		}

		try {
			$optimized = $pipeline( $html, self::$variant );
		} catch ( \Throwable $exception ) {
			self::log( 'not-optimized: ' . get_class( $exception ) );

			return $html;
		}

		return is_string( $optimized ) && '' !== $optimized ? $optimized : $html;
	}

	/**
	 * Hand the stored bytes to the static copy writer, when the plugin offers one.
	 *
	 * Any failure is logged and forgotten: the page is already cached and served by
	 * PHP, so a static copy that cannot be written costs a millisecond, never a page.
	 */
	private static function write_static( string $html ): void {
		$writer = $GLOBALS['we_cache_static_writer'] ?? null;

		if ( ! is_callable( $writer ) ) {
			return;
		}

		try {
			$writer( self::$host, self::$request_path, 'https' === self::$scheme, self::VARIANT_MOBILE === self::$variant, $html );
		} catch ( \Throwable $exception ) {
			self::log( 'static-copy-failed: ' . get_class( $exception ) );
		}
	}

	/**
	 * The generation `config.php` states right now.
	 *
	 * Read from disk on purpose: the configuration this request booted with is a
	 * snapshot, and a purge that landed since then lives only in the file. A read
	 * that fails falls back to the snapshot, so a transient error never refuses to
	 * store.
	 */
	private static function generation_on_disk(): int {
		$file = self::$root . '/config.php';

		if ( ! is_file( $file ) ) {
			return self::$generation;
		}

		ob_start();

		try {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A damaged config must not break the response.
			$data = @include $file;
		} catch ( \Throwable $error ) {
			$data = array();
		}

		ob_end_clean();

		if ( ! is_array( $data ) || ! isset( $data['generation'] ) ) {
			return self::$generation;
		}

		return max( 1, (int) $data['generation'] );
	}

	/**
	 * Reasons a response may not be stored even though the request was eligible.
	 *
	 * @return string|null Store reason, or null when the page is cacheable.
	 */
	private static function private_state(): ?string {
		if ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) {
			return 'donotcachepage';
		}

		if ( function_exists( 'is_user_logged_in' ) && is_user_logged_in() ) {
			return 'logged-in';
		}

		if ( function_exists( 'is_preview' ) && is_preview() ) {
			return 'preview';
		}

		if ( function_exists( 'post_password_required' ) && post_password_required() ) {
			return 'password-required';
		}

		// Divi marks a private page with a sentinel file instead of a constant.
		if ( defined( 'WP_CONTENT_DIR' ) && is_file( rtrim( (string) WP_CONTENT_DIR, '/\\' ) . '/et-cache/DONOTCACHEPAGE' ) ) {
			return 'donotcachepage-divi';
		}

		return null;
	}

	/**
	 * `Vary` without `Cookie`: a page stored from an anonymous request does not
	 * vary by a cookie it never saw.
	 */
	private static function filter_vary( string $value ): string {
		$kept = array();

		foreach ( explode( ',', $value ) as $token ) {
			$token = trim( $token );

			if ( '' === $token || str_contains( strtolower( $token ), 'cookie' ) ) {
				continue;
			}

			$kept[] = $token;
		}

		return implode( ', ', $kept );
	}

	/**
	 * Write the sidecar next to the stored page.
	 *
	 * @param string        $path         Stored page.
	 * @param string        $content_type Content type to replay.
	 * @param list<string>  $headers      Whitelisted response headers.
	 * @param string        $etag         Validator of the stored bytes (G3.5).
	 */
	private static function write_meta( string $path, string $content_type, array $headers, string $etag ): void {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Generating a PHP data file, not debug output.
		$contents = "<?php\n// We Cache page metadata: written by the drop-in, safe to delete.\n\nreturn " . var_export(
			array(
				'path'         => self::$request_path,
				'host'         => self::$host,
				'scheme'       => self::$scheme,
				'variant'      => self::$variant,
				'generation'   => self::$generation,
				'time'         => time(),
				'etag'         => $etag,
				'content_type' => $content_type,
				'headers'      => $headers,
			),
			true
		) . ";\n";

		$tmp = $path . '.meta.' . getmypid() . '.tmp';

		if ( false === @file_put_contents( $tmp, $contents, LOCK_EX ) ) {
			return;
		}

		if ( ! @rename( $tmp, $path . '.meta.php' ) ) {
			@unlink( $tmp );
		}
	}

	/**
	 * T1.3 guards, mirrored from WeCache\Guard::ensure().
	 *
	 * Duplicated because this file runs before WordPress: loading the plugin
	 * class here would be slower and would fail while the plugin is disabled,
	 * which is exactly when a guarded cache directory still matters.
	 */
	private static function guard_dir( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}

		self::guard_file( $dir . '/index.php', self::INDEX_SILENCE );

		if ( self::is_root( $dir ) ) {
			self::guard_root();

			return;
		}

		self::guard_file( $dir . '/.htaccess', self::HTACCESS_DENY );
	}

	/**
	 * The cache root's guard: filled only when missing (B1, F3).
	 *
	 * That file has one owner, `WeCache\Guard`. It used to have two writers with
	 * different bytes -- the blanket denial here, the targeted guard in the plugin --
	 * so `wp we-cache diagnose` alternated between `ok` and `fail` on a site that was
	 * correct, and the blanket denial also made `static/` unreachable (an allow rule
	 * in a child never wins against a denial in the parent).
	 *
	 * The engine still writes the plugin's exact bytes when there is no guard at all --
	 * a safety net for a tree whose `.htaccess` was deleted -- and never rewrites an
	 * existing file, so the two can no longer disagree and no request pays for a
	 * comparison it would not act on.
	 */
	private static function guard_root(): void {
		$path = self::$root . '/.htaccess';

		if ( is_file( $path ) ) {
			return;
		}

		self::guard_file( $path, self::ROOT_HTACCESS_DENY );
	}

	/**
	 * Whether a directory is the cache root.
	 *
	 * @param string $dir Absolute directory path.
	 */
	private static function is_root( string $dir ): bool {
		return rtrim( str_replace( '\\', '/', $dir ), '/' ) === rtrim( str_replace( '\\', '/', self::$root ), '/' );
	}

	/**
	 * Write one guard file when its contents differ from the expected bytes.
	 *
	 * @param string $path     Absolute path of the guard file.
	 * @param string $contents Bytes it must contain.
	 */
	private static function guard_file( string $path, string $contents ): void {
		if ( is_file( $path ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$current = @file_get_contents( $path );

			// Already correct. Rewriting an unchanged guard would mark the
			// directory as modified every time a page is stored.
			if ( $current === $contents ) {
				return;
			}
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		@file_put_contents( $path, $contents, LOCK_EX );
	}

	/**
	 * Append one line to the decision log, when the log is on.
	 *
	 * @param string $event What the engine decided.
	 */
	private static function log( string $event ): void {
		if ( ! self::debug_enabled() ) {
			return;
		}

		$name = self::log_name();

		if ( '' === $name ) {
			return;
		}

		$dir = self::$root . '/private';

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
		if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) {
			return;
		}

		// T1.3: the log holds request paths, so its directory is closed to HTTP.
		self::guard_dir( self::$root );
		self::guard_dir( $dir );

		$file = $dir . '/' . $name;
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '/';
		$line = sprintf(
			"%s\t%s\t%s\n",
			gmdate( 'c' ),
			self::log_text( $event, 300 ),
			self::log_text( self::log_path( $uri ), 200 )
		);

		// A lock file, not the log itself: rotating renames the file, and Windows
		// cannot rename a file that is still open.
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$lock = @fopen( $dir . '/log.lock', 'c' );

		if ( false !== $lock ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			@flock( $lock, LOCK_EX );
		}

		if ( is_file( $file ) && (int) filesize( $file ) + strlen( $line ) >= 262144 ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			@unlink( self::rotated_log( $file ) );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
			@rename( $file, self::rotated_log( $file ) );
		}

		// The guard goes in when the file is created: a direct request executes it
		// and prints nothing, which is what protects the log on nginx (G1.8).
		if ( ! is_file( $file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged
			@file_put_contents( $file, self::PAGE_PREFIX, FILE_APPEND );
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		@file_put_contents( $file, $line, FILE_APPEND );

		if ( false !== $lock ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			@flock( $lock, LOCK_UN );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			@fclose( $lock );
		}
	}

	/**
	 * Count one bypass reason for this request (G2.9).
	 *
	 * @param string $reason Reason code from skip_reason().
	 */
	private static function count_bypass( string $reason ): void {
		self::$counters['bypass'][ $reason ] = ( self::$counters['bypass'][ $reason ] ?? 0 ) + 1;
	}

	/**
	 * Write the aggregated counters of this request, once, under `flock()`.
	 *
	 * `private/stats.php` is the PHP guard line followed by one JSON object:
	 *
	 *     {"since":<unix>,"generation":<int>,"hit":n,"miss":n,"stored":n,"bypass":{"<reason>":n}}
	 *
	 * It holds counters and nothing else: no path, no host, no cookie, no address.
	 * The window starts over when the generation changes, because the numbers of
	 * two generations cannot be added. WordPress writes nothing here (G2.9).
	 */
	private static function flush_counters(): void {
		if ( ! self::$counting ) {
			return;
		}

		if ( 0 === self::$counters['hit'] && 0 === self::$counters['miss'] && 0 === self::$counters['stored'] && array() === self::$counters['bypass'] ) {
			return;
		}

		// One request, one write: whatever happens next in this process (a second
		// shutdown callback, a late store) cannot add to the same file again.
		self::$counting = false;

		$dir = self::$root . '/private';

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
		if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) {
			return;
		}

		// T1.3: the counters are not a page, so the directory stays closed to HTTP.
		self::guard_dir( self::$root );
		self::guard_dir( $dir );

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = @fopen( $dir . '/stats.php', 'c+' );

		if ( false === $handle ) {
			return;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! @flock( $handle, LOCK_EX ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			@fclose( $handle );

			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_stream_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged
		$raw        = (string) @stream_get_contents( $handle );
		$stored     = self::decode_counters( $raw );
		$generation = max( 1, self::$generation );
		$counters   = $stored;

		if ( ! is_array( $stored ) || (int) ( $stored['generation'] ?? 0 ) !== $generation ) {
			$counters = array(
				'since'      => time(),
				'generation' => $generation,
				'hit'        => 0,
				'miss'       => 0,
				'stored'     => 0,
				'bypass'     => array(),
			);
		}

		$counters['hit']    = (int) $counters['hit'] + self::$counters['hit'];
		$counters['miss']   = (int) $counters['miss'] + self::$counters['miss'];
		$counters['stored'] = (int) $counters['stored'] + self::$counters['stored'];

		$bypass = isset( $counters['bypass'] ) && is_array( $counters['bypass'] ) ? $counters['bypass'] : array();

		foreach ( self::$counters['bypass'] as $reason => $amount ) {
			$key            = self::counter_key( (string) $reason );
			$bypass[ $key ] = (int) ( $bypass[ $key ] ?? 0 ) + $amount;
		}

		$counters['bypass'] = $bypass;

		$json = json_encode( $counters, JSON_UNESCAPED_SLASHES );

		if ( is_string( $json ) ) {
			// The guard stays at the top: a direct request executes the file and
			// prints nothing, exactly like the log and the stored pages.
			ftruncate( $handle, 0 );
			rewind( $handle );
			fwrite( $handle, self::PAGE_PREFIX . $json );
			fflush( $handle );
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		@flock( $handle, LOCK_UN );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		@fclose( $handle );

		self::$counters = array(
			'hit'    => 0,
			'miss'   => 0,
			'stored' => 0,
			'bypass' => array(),
		);
	}

	/**
	 * Counters stored in `stats.php`, or null when the file is unusable.
	 *
	 * @param string $raw Raw file contents.
	 * @return array<string, mixed>|null
	 */
	private static function decode_counters( string $raw ): ?array {
		if ( str_starts_with( $raw, self::PAGE_PREFIX ) ) {
			$raw = substr( $raw, strlen( self::PAGE_PREFIX ) );
		}

		$data = json_decode( trim( $raw ), true );

		if ( ! is_array( $data ) || ! isset( $data['generation'], $data['hit'], $data['miss'], $data['stored'], $data['bypass'] ) ) {
			return null;
		}

		return $data;
	}

	/**
	 * Safe key for the bypass map: reason codes only, never request data.
	 *
	 * @param string $reason Reason code.
	 */
	private static function counter_key( string $reason ): string {
		$key = (string) preg_replace( '/[^a-z0-9-]/', '', strtolower( $reason ) );
		$key = substr( $key, 0, 40 );

		return '' === $key ? 'other' : $key;
	}

	/**
	 * Runtime configuration written by the plugin: the switch, the generation,
	 * the allowed hosts, the TTL and the logging options. Read once per request,
	 * and never trusted blindly.
	 *
	 * @return array<string, mixed>
	 */
	public static function config(): array {
		if ( null !== self::$config ) {
			return self::$config;
		}

		self::$config = array();

		$file = self::$root . '/config.php';

		if ( ! is_file( $file ) ) {
			return self::$config;
		}

		// A damaged config.php must never take the site down: this runs before
		// WordPress, where a ParseError has no handler. Whatever the file prints
		// is swallowed for the same reason.
		ob_start();

		try {
			$data = @include $file;
		} catch ( \Throwable $error ) {
			$data = array();
		}

		ob_end_clean();

		if ( is_array( $data ) ) {
			self::$config = $data;
		}

		return self::$config;
	}

	/**
	 * Log file name this request may write, or '' when there is nothing to write.
	 *
	 * The panel stores a random name in config.php. WE_CACHE_DEBUG is the
	 * developer switch and has no panel behind it, so it falls back to a name
	 * derived from ABSPATH: stable across requests, private, not enumerable.
	 */
	private static function log_name(): string {
		$config = self::config();
		$name   = isset( $config['log_file'] ) && is_string( $config['log_file'] ) ? $config['log_file'] : '';

		if ( 1 === preg_match( '/^log-[0-9a-f]{16}\.php$/', $name ) ) {
			return $name;
		}

		if ( ! defined( 'WE_CACHE_DEBUG' ) || ! WE_CACHE_DEBUG ) {
			return '';
		}

		return 'log-' . substr( hash( 'sha256', ABSPATH . '|we-cache-log' ), 0, 16 ) . '.php';
	}

	/**
	 * Rotated log name: same random stem, `-1.php` suffix, so the rotated file is
	 * PHP-guarded too instead of being served as plain text by nginx (G1.8).
	 *
	 * @param string $file Current log file.
	 */
	private static function rotated_log( string $file ): string {
		return (string) preg_replace( '/\.php$/', '-1.php', $file );
	}

	/**
	 * Request path only: never the query string, never the fragment, always
	 * rooted. Mirrors WeCache\Log::sanitize_path().
	 */
	private static function log_path( string $uri ): string {
		$path = substr( $uri, 0, strcspn( $uri, '?#' ) );
		$path = self::log_text( $path, 200 );

		if ( '' === $path ) {
			return '/';
		}

		return str_starts_with( $path, '/' ) ? $path : '/' . $path;
	}

	/**
	 * Whether the decision log and the cache-state headers are on.
	 */
	private static function debug_enabled(): bool {
		if ( defined( 'WE_CACHE_DEBUG' ) && WE_CACHE_DEBUG ) {
			return true;
		}

		return (int) ( self::config()['debug_until'] ?? 0 ) > time();
	}

	/**
	 * Mirrors WeCache\Log::sanitize_text(): the drop-in cannot load the plugin.
	 */
	private static function log_text( string $text, int $max ): string {
		$text = str_replace( "\t", ' ', $text );
		$text = str_replace( array( "\r\n", "\r", "\n" ), ' ', $text );
		$text = (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $text );

		if ( strlen( $text ) <= $max ) {
			return $text;
		}

		return function_exists( 'mb_strcut' ) ? mb_strcut( $text, 0, $max, 'UTF-8' ) : substr( $text, 0, $max );
	}
}

We_Cache_Engine::boot();
