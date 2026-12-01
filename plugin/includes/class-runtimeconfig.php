<?php
/**
 * Runtime configuration shared with the drop-in (G1.8).
 *
 * The engine runs before WordPress, so it cannot read options from the database.
 * Everything it needs lives in `wp-content/cache/we-cache/config.php`, a PHP
 * file that returns an array: a web request executes it and prints nothing, so
 * it reveals no configuration even when the server ignores `.htaccess` (T1.3).
 * The 0.3.0 `options.json`, `enabled` and `generation.txt` are migrated into it
 * by `WeCache\Upgrade`.
 *
 * Keys are merged, never replaced: each caller writes its own keys and leaves the
 * rest untouched, so the debug switch, the optimizer options and the engine
 * state cannot overwrite each other.
 *
 * Every write is atomic (temporary file in the same directory, then `rename()`)
 * and mutations are serialized with `flock()` on a separate lock file, so two
 * concurrent purges cannot lose an increment.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class RuntimeConfig {

	/** Schema version of the runtime configuration file. */
	public const SCHEMA = 2;

	/**
	 * Default page lifetime: ten hours (G3.1).
	 *
	 * The 0.3.0 engine kept a page for a whole day, and the `_wccApi.nonce` a Divi
	 * page prints when it is stored stops validating long before that.
	 */
	public const DEFAULT_TTL = 36000;

	/** A shorter lifetime than an hour is not worth a cache. */
	public const MIN_TTL = 3600;

	/** Ceiling for the lifetime: a month. */
	public const MAX_TTL = 2592000;

	/** Cache lifetime a hit announces to the browser (G3.5). */
	public const DEFAULT_CACHE_CONTROL = 'max-age=0, must-revalidate';

	/** A `Cache-Control` value is one header line, not a document. */
	public const MAX_CACHE_CONTROL = 200;

	/** A URL the plugin will call (purge endpoint, sitemap) is a URL, not a document. */
	public const MAX_URL = 2000;

	/** Warmup queue ceiling. Mirror of `WeCache\Preload::MAX_QUEUE` (private there). */
	public const MAX_PRELOAD_QUEUE = 2000;

	/** Methods a page cache understands for a generic purge (`HostingCaches::METHODS`). */
	public const PROXY_METHODS = array( 'PURGE', 'BAN', 'GET' );

	/** Default method of a generic purge. */
	public const DEFAULT_PROXY_METHOD = 'PURGE';

	/** Default total size of the page cache: 500 MB. */
	public const DEFAULT_MAX_BYTES = 524288000;

	private const HEADER = "<?php\n/**\n * We Cache runtime configuration: written by the plugin, read by the drop-in.\n *\n * Do not edit by hand. Requesting this file over HTTP returns an empty body.\n *\n * @package WeCache\n */\n\nreturn ";

	/**
	 * @return string Absolute path of the runtime configuration.
	 */
	public static function file(): string {
		return Engine::root() . '/config.php';
	}

	/**
	 * Every key the engine understands, with a safe default for each.
	 *
	 * `active` is false on purpose: a site that has never enabled the engine must
	 * not start serving because a file was missing.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'schema'               => self::SCHEMA,
			'active'               => false,
			'multisite'            => false,
			'generation'           => 1,
			'hosts'                => array(),
			'trusted_proxy'        => false,
			'ttl'                  => self::DEFAULT_TTL,
			'mobile_variant'       => Paths::DEFAULT_MOBILE_VARIANT,
			'ignored_query_params' => Paths::DEFAULT_IGNORED_QUERY_PARAMS,
			'bypass_cookies'       => Paths::DEFAULT_BYPASS_COOKIES,
			'vary_cookies'         => array(),
			'cache_control'        => self::DEFAULT_CACHE_CONTROL,
			's_maxage'             => 0,
			'purge_proxy_url'      => '',
			'purge_proxy_method'   => self::DEFAULT_PROXY_METHOD,
			'preload'              => self::preload_defaults(),
			'preload_sitemap'      => '',
			'preload_sslverify'    => true,
			'max_bytes'            => self::DEFAULT_MAX_BYTES,
			'debug_until'          => 0,
			'log_file'             => '',
			'options'              => Options::defaults(),
		);
	}

	/**
	 * Every key the engine understands, sanitised, over its default.
	 *
	 * The drop-in trusts what it reads, so this is the shape the plugin promises:
	 * a value written by the panel or by a CLI command is normalised here before it
	 * ever reaches `config.php`.
	 *
	 * @return array<string, mixed>
	 */
	public static function engine_config(): array {
		$stored = self::load();

		return array_merge(
			self::defaults(),
			$stored,
			array(
				'ttl'                  => self::ttl(),
				'mobile_variant'       => self::sanitize_mobile_variant( $stored['mobile_variant'] ?? Paths::DEFAULT_MOBILE_VARIANT ),
				'ignored_query_params' => self::sanitize_list( $stored['ignored_query_params'] ?? Paths::DEFAULT_IGNORED_QUERY_PARAMS ),
				'bypass_cookies'       => self::sanitize_list( $stored['bypass_cookies'] ?? Paths::DEFAULT_BYPASS_COOKIES ),
				'vary_cookies'         => self::sanitize_list( $stored['vary_cookies'] ?? array() ),
				'cache_control'        => self::sanitize_cache_control( $stored['cache_control'] ?? self::DEFAULT_CACHE_CONTROL ),
				's_maxage'             => self::sanitize_s_maxage( $stored['s_maxage'] ?? 0 ),
				'purge_proxy_url'      => self::sanitize_url( $stored['purge_proxy_url'] ?? '' ),
				'purge_proxy_method'   => self::sanitize_proxy_method( $stored['purge_proxy_method'] ?? self::DEFAULT_PROXY_METHOD ),
				'preload'              => self::sanitize_preload( $stored['preload'] ?? array() ),
				'preload_sitemap'      => self::sanitize_url( $stored['preload_sitemap'] ?? '' ),
				'preload_sslverify'    => self::sanitize_sslverify( $stored['preload_sslverify'] ?? null ),
			)
		);
	}

	/**
	 * Page lifetime in seconds, sanitised: `0` means "never expires" (G3.1).
	 */
	public static function ttl(): int {
		return self::sanitize_ttl( self::get( 'ttl', self::DEFAULT_TTL ) );
	}

	/**
	 * Normalise a lifetime: `0` stays `0`, everything else fits between the floor
	 * and the ceiling, and anything that is not a number is the default.
	 *
	 * @param mixed $value Configured lifetime.
	 */
	public static function sanitize_ttl( $value ): int {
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
	 * Normalise the "separate mobile cache" switch.
	 *
	 * @param mixed $value Configured value.
	 */
	public static function sanitize_mobile_variant( $value ): bool {
		return ! empty( $value );
	}

	/**
	 * Normalise a token list (query parameters, cookie prefixes).
	 *
	 * @param mixed $value Configured value.
	 * @return list<string>
	 */
	public static function sanitize_list( $value ): array {
		return Paths::sanitize_tokens( $value );
	}

	/**
	 * Normalise a `Cache-Control` value: one line, printable, bounded.
	 *
	 * @param mixed $value Configured value.
	 */
	public static function sanitize_cache_control( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return self::DEFAULT_CACHE_CONTROL;
		}

		$value = (string) $value;
		$value = (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $value );
		$value = trim( (string) preg_replace( '/\s+/', ' ', $value ) );

		if ( '' === $value ) {
			return self::DEFAULT_CACHE_CONTROL;
		}

		return substr( $value, 0, self::MAX_CACHE_CONTROL );
	}

	/**
	 * Normalise the opt-in `s-maxage` of the response policy (G3.5).
	 *
	 * @param mixed $value Configured value.
	 */
	public static function sanitize_s_maxage( $value ): int {
		if ( ! is_numeric( $value ) ) {
			return 0;
		}

		return max( 0, min( self::MAX_TTL, (int) $value ) );
	}

	/**
	 * The warmup state `WeCache\Preload::state()` reads, with its defaults.
	 *
	 * The shape is fixed on purpose: the preloader walks the queue, counts the
	 * results and remembers whether the hosting firewall answered with its
	 * challenge, and every one of those values is sanitised here first.
	 *
	 * @return array{enabled: bool, queue: list<string>, done: int, failed: int, blocked: bool, last: int, sitemap: string}
	 */
	public static function preload_defaults(): array {
		return array(
			'enabled' => true,
			'queue'   => array(),
			'done'    => 0,
			'failed'  => 0,
			'blocked' => false,
			'last'    => 0,
			'sitemap' => '',
		);
	}

	/**
	 * Normalise a URL the plugin will call: absolute http(s), one line, bounded.
	 *
	 * Anything else is `''`: a value the operator pasted by mistake must not become
	 * a request to somewhere else.
	 *
	 * @param mixed $value Configured value.
	 * @param int   $max   Maximum length.
	 */
	public static function sanitize_url( $value, int $max = self::MAX_URL ): string {
		if ( ! is_scalar( $value ) || is_bool( $value ) ) {
			return '';
		}

		$url = (string) preg_replace( '/[\x00-\x1F\x7F]/', '', (string) $value );
		$url = trim( $url );

		if ( '' === $url || 1 === preg_match( '/\s/', $url ) ) {
			return '';
		}

		if ( 1 !== preg_match( '#^https?://[^/?\#]+#i', $url ) ) {
			return '';
		}

		return substr( $url, 0, $max );
	}

	/**
	 * Normalise the method of a generic purge: `PURGE`, `BAN` or `GET`.
	 *
	 * @param mixed $value Configured value.
	 */
	public static function sanitize_proxy_method( $value ): string {
		if ( ! is_scalar( $value ) || is_bool( $value ) ) {
			return self::DEFAULT_PROXY_METHOD;
		}

		$method = strtoupper( trim( (string) $value ) );

		return in_array( $method, self::PROXY_METHODS, true ) ? $method : self::DEFAULT_PROXY_METHOD;
	}

	/**
	 * Normalise the warmup state (G4).
	 *
	 * @param mixed $value Configured value.
	 * @return array{enabled: bool, queue: list<string>, done: int, failed: int, blocked: bool, last: int, sitemap: string}
	 */
	public static function sanitize_preload( $value ): array {
		$stored = is_array( $value ) ? $value : array();
		$queue  = array();

		foreach ( (array) ( $stored['queue'] ?? array() ) as $url ) {
			$url = self::sanitize_url( $url );

			if ( '' === $url || in_array( $url, $queue, true ) ) {
				continue;
			}

			$queue[] = $url;

			if ( count( $queue ) >= self::MAX_PRELOAD_QUEUE ) {
				break;
			}
		}

		return array(
			'enabled' => ! isset( $stored['enabled'] ) || ! empty( $stored['enabled'] ),
			'queue'   => $queue,
			'done'    => max( 0, (int) ( $stored['done'] ?? 0 ) ),
			'failed'  => max( 0, (int) ( $stored['failed'] ?? 0 ) ),
			'blocked' => ! empty( $stored['blocked'] ),
			'last'    => max( 0, (int) ( $stored['last'] ?? 0 ) ),
			'sitemap' => self::sanitize_url( $stored['sitemap'] ?? '' ),
		);
	}

	/**
	 * Normalise the warmup TLS switch: on unless it is explicitly off.
	 *
	 * @param mixed $value Configured value.
	 */
	public static function sanitize_sslverify( $value ): bool {
		if ( null === $value ) {
			return true;
		}

		return ! empty( $value );
	}

	/**
	 * Read the stored keys. Anything unreadable resolves to an empty array, so a
	 * damaged file degrades to defaults instead of a fatal error. Whatever the
	 * file prints is swallowed: `config.php` must never leak into admin output.
	 *
	 * @return array<string, mixed>
	 */
	public static function load(): array {
		$file = self::file();

		if ( ! is_file( $file ) ) {
			return array();
		}

		ob_start();

		try {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A damaged file must not break the admin screen.
			$data = @include $file;
		} catch ( \Throwable $error ) {
			$data = array();
		}

		ob_end_clean();

		return is_array( $data ) ? $data : array();
	}

	/**
	 * One stored key, or the given default.
	 *
	 * @param string $key          Configuration key.
	 * @param mixed  $fallback     Value when the key is absent.
	 * @return mixed
	 */
	public static function get( string $key, $fallback = null ) {
		$config = self::load();

		return array_key_exists( $key, $config ) ? $config[ $key ] : $fallback;
	}

	/**
	 * Write the given keys, keeping the ones already stored.
	 *
	 * @param array<string, mixed> $data Keys to write.
	 */
	public static function merge( array $data ): bool {
		return self::write( array_merge( self::load(), $data ) );
	}

	/**
	 * Read, change and write under one lock.
	 *
	 * The lock file is separate from `config.php` on purpose: the write replaces
	 * the file by `rename()`, so a lock held on the file itself would not stop a
	 * second writer from reading the old contents.
	 *
	 * @param callable(array<string, mixed>): array<string, mixed> $mutator Receives the current keys, returns the complete new set.
	 */
	public static function mutate( callable $mutator ): bool {
		$lock = self::lock();

		try {
			$next = $mutator( self::load() );

			if ( ! is_array( $next ) ) {
				return false;
			}

			// The write has to happen while the lock is still held: releasing it
			// between the read and the write is exactly how a concurrent purge loses
			// its increment.
			return self::write( $next );
		} finally {
			self::unlock( $lock );
		}
	}

	/**
	 * Replace the whole file atomically. A partial file would be read by the next
	 * request before it is complete, so the write goes to a temporary file in the
	 * same directory and is renamed into place.
	 *
	 * @param array<string, mixed> $data Complete configuration.
	 */
	public static function write( array $data ): bool {
		$root = dirname( self::file() );

		if ( ! is_dir( $root ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
			@mkdir( $root, 0755, true );
		}

		if ( ! is_dir( $root ) ) {
			return false;
		}

		// T1.3: config.php must never be served with its contents. This call may
		// have just created the root, so the guard is re-checked every time.
		Guard::ensure_root();

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Generating a PHP config file, not debug output.
		$contents = self::HEADER . var_export( $data, true ) . ";\n";
		$path     = self::file();
		$temp     = $path . '.' . getmypid() . '.tmp';

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === @file_put_contents( $temp, $contents, LOCK_EX ) ) {
			return false;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
		if ( @rename( $temp, $path ) ) {
			return true;
		}

		// Windows refuses rename() over an existing file; copy keeps the data and
		// the temporary file is removed either way.
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_copy
		$copied = @copy( $temp, $path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged
		@unlink( $temp );

		return $copied;
	}

	/**
	 * Take the configuration lock, creating the cache root when needed.
	 *
	 * @return resource|null Lock handle, or null when the filesystem refuses one.
	 */
	private static function lock() {
		$root = dirname( self::file() );

		if ( ! is_dir( $root ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
			@mkdir( $root, 0755, true );
		}

		if ( ! is_dir( $root ) ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged
		$handle = @fopen( $root . '/config.lock', 'c' );

		if ( false === $handle ) {
			return null;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		@flock( $handle, LOCK_EX );

		return $handle;
	}

	/**
	 * @param resource|null $handle Lock handle returned by lock().
	 */
	private static function unlock( $handle ): void {
		if ( ! is_resource( $handle ) ) {
			return;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		@flock( $handle, LOCK_UN );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		@fclose( $handle );
	}
}
