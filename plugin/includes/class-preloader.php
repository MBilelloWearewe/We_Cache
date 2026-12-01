<?php
/**
 * Cache warmup (G4.3, T4.5, Q8).
 *
 * With Divi every page needs a first visit that generates its CSS, and that
 * first visit is the real visitor's. A cache that is empty after every purge
 * therefore costs exactly the people it was supposed to help. This class fills
 * it in batches:
 *
 * - the URL list comes from the site's sitemap (Yoast, core, or a configured
 *   URL) plus the home;
 * - the queue lives in the runtime configuration and is drained by a
 *   self-rescheduling cron event, ten URLs at a time;
 * - each request uses its own user agent and asks for the mobile variant too;
 * - a hosting firewall that answers `202` or a challenge is recorded as
 *   "blocked", never retried in a loop and never counted as warmed;
 * - Divi's first response for a page is `private`: the page is requested twice,
 *   which is what it takes for the second one to be storable;
 * - `wp we-cache preload --run` drains the queue on demand, which is the answer
 *   when `DISABLE_WP_CRON` is defined.
 *
 * Nothing here runs on a front-end request: the queue only moves from cron or
 * from the CLI command.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * This class owns a small tree of files inside wp-content/cache/ and talks to it
 * with the plain filesystem functions on purpose: WP_Filesystem needs credentials
 * in wp-admin, does not exist on the paths that must keep working (the drop-in
 * booting before WordPress, cron, WP-CLI), and adds no atomicity. Every call here
 * is guarded, every write is a temporary file plus rename().
 */
// phpcs:disable WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions

final class Preloader {

	/** Cron hook that drains one batch. */
	public const HOOK = 'we_cache_preload';

	/** URLs requested per cron run. */
	public const BATCH = 10;

	/** Hard ceiling of URLs kept in the queue, so a purge storm cannot grow it forever. */
	private const MAX_QUEUE = 2000;

	/** Timeout of a warmup request. */
	private const TIMEOUT = 15;

	/** Seconds between two batches. */
	private const INTERVAL = 60;

	/** User agent of the warmup: identifiable, so a firewall can allow it. */
	public static function user_agent(): string {
		$version = defined( 'WE_CACHE_VERSION' ) ? (string) WE_CACHE_VERSION : 'dev';

		return 'WeCache-Preload/' . $version . ' (+page cache warmup)';
	}

	/** User agent a phone sends, so the mobile variant is the one warmed. */
	private static function mobile_agent(): string {
		return 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1 WeCache-Preload';
	}

	/**
	 * Stored state, with defaults.
	 *
	 * @return array{enabled: bool, queue: list<string>, done: int, failed: int, blocked: bool, last: int, sitemap: string}
	 */
	public static function state(): array {
		$stored = RuntimeConfig::get( 'preload', array() );
		$stored = is_array( $stored ) ? $stored : array();

		$queue = array();

		foreach ( (array) ( $stored['queue'] ?? array() ) as $url ) {
			if ( is_string( $url ) && '' !== $url ) {
				$queue[] = $url;
			}
		}

		return array(
			'enabled' => ! isset( $stored['enabled'] ) || (bool) $stored['enabled'],
			'queue'   => array_values( array_slice( $queue, 0, self::MAX_QUEUE ) ),
			'done'    => max( 0, (int) ( $stored['done'] ?? 0 ) ),
			'failed'  => max( 0, (int) ( $stored['failed'] ?? 0 ) ),
			'blocked' => ! empty( $stored['blocked'] ),
			'last'    => max( 0, (int) ( $stored['last'] ?? 0 ) ),
			'sitemap' => is_string( $stored['sitemap'] ?? '' ) ? (string) $stored['sitemap'] : '',
		);
	}

	/**
	 * Whether warmup is switched on.
	 */
	public static function is_enabled(): bool {
		return self::state()['enabled'];
	}

	/**
	 * Turn warmup on or off. The queue is kept either way.
	 */
	public static function set_enabled( bool $enabled ): bool {
		$state            = self::state();
		$state['enabled'] = $enabled;

		return self::store( $state );
	}

	/**
	 * Ensure the drain is scheduled. Idempotent.
	 */
	public static function schedule(): void {
		if ( ! function_exists( 'wp_next_scheduled' ) || ! function_exists( 'wp_schedule_single_event' ) ) {
			return;
		}

		if ( ! self::is_enabled() || array() === self::state()['queue'] ) {
			return;
		}

		if ( false !== wp_next_scheduled( self::HOOK ) ) {
			return;
		}

		wp_schedule_single_event( time() + self::INTERVAL, self::HOOK );
	}

	/**
	 * Remove the scheduled drain, on deactivation or uninstall.
	 */
	public static function unschedule(): void {
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
	}

	/**
	 * Add site-relative paths to the queue.
	 *
	 * @param list<string> $paths Paths, already starting with "/".
	 */
	public static function enqueue_paths( array $paths ): int {
		$urls = array();

		foreach ( $paths as $path ) {
			$path = (string) $path;

			if ( '' === $path || ! str_starts_with( $path, '/' ) ) {
				continue;
			}

			$urls[] = home_url( $path );
		}

		return self::enqueue_urls( $urls );
	}

	/**
	 * Add absolute URLs to the queue, without duplicates and only for this site.
	 *
	 * @param list<string> $urls Absolute URLs.
	 */
	public static function enqueue_urls( array $urls ): int {
		if ( ! self::is_enabled() ) {
			return 0;
		}

		$state  = self::state();
		$host   = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$scheme = (string) wp_parse_url( home_url( '/' ), PHP_URL_SCHEME );
		$queued = array_flip( $state['queue'] );
		$added  = 0;

		foreach ( $urls as $url ) {
			$url = (string) $url;

			if ( '' === $url ) {
				continue;
			}

			$url_host   = (string) wp_parse_url( $url, PHP_URL_HOST );
			$url_scheme = (string) wp_parse_url( $url, PHP_URL_SCHEME );

			// Only pages of this site, only http(s): a sitemap that lists another
			// host must not turn the warmup into a request forwarder.
			if ( '' !== $url_host && ( $url_host !== $host || ! in_array( $url_scheme, array( 'http', 'https' ), true ) ) ) {
				continue;
			}

			if ( '' === $url_host ) {
				$url = rtrim( home_url( '/' ), '/' ) . '/' . ltrim( $url, '/' );
			}

			if ( isset( $queued[ $url ] ) ) {
				continue;
			}

			$queued[ $url ]   = true;
			$state['queue'][] = $url;
			++$added;

			if ( count( $state['queue'] ) >= self::MAX_QUEUE ) {
				break;
			}
		}

		if ( $added > 0 ) {
			self::store( $state );
			self::schedule();
		}

		return $added;
	}

	/**
	 * Fill the queue from the sitemap and the home page.
	 *
	 * @return array{source: string, queued: int}
	 */
	public static function fill_from_sitemap(): array {
		$state = self::state();
		$found = self::sitemap_urls();

		$state['sitemap'] = $found['source'];

		self::store( $state );

		$queued = self::enqueue_urls( array_merge( array( home_url( '/' ) ), $found['urls'] ) );

		return array(
			'source' => $found['source'],
			'queued' => $queued,
		);
	}

	/**
	 * Request one batch. Called by cron and by `wp we-cache preload --run`.
	 *
	 * @param int $limit How many URLs to request.
	 * @return array{requested: int, ok: int, failed: int, blocked: bool, remaining: int}
	 */
	public static function run_batch( int $limit = self::BATCH ): array {
		$state  = self::state();
		$result = array(
			'requested' => 0,
			'ok'        => 0,
			'failed'    => 0,
			'blocked'   => false,
			'remaining' => count( $state['queue'] ),
		);

		if ( array() === $state['queue'] ) {
			$filled = self::fill_from_sitemap();
			$state  = self::state();

			$result['remaining'] = count( $state['queue'] );

			if ( array() === $state['queue'] ) {
				return $result;
			}

			// Recorded so the panel can say where the URLs come from.
			$state['sitemap'] = $filled['source'];
		}

		$limit = max( 1, min( self::MAX_QUEUE, $limit ) );
		$take  = array_splice( $state['queue'], 0, $limit );

		foreach ( $take as $url ) {
			++$result['requested'];

			$warm = self::warm( $url );

			if ( $warm['blocked'] ) {
				$result['blocked'] = true;
				$state['blocked']  = true;
				++$result['failed'];
				continue;
			}

			if ( $warm['ok'] ) {
				// Only a page that actually came back clears an earlier challenge: a
				// connection error says nothing about the firewall.
				$state['blocked'] = false;
				++$result['ok'];
				++$state['done'];
				continue;
			}

			++$result['failed'];
			++$state['failed'];
		}

		$state['last']       = time();
		$result['remaining'] = count( $state['queue'] );

		self::store( $state );

		if ( array() !== $state['queue'] ) {
			self::schedule();
		}

		return $result;
	}

	/**
	 * Drain the queue now, up to a ceiling. The `--run` path.
	 *
	 * @param int $limit Total URLs to request.
	 * @return array{requested: int, ok: int, failed: int, blocked: bool, remaining: int}
	 */
	public static function drain( int $limit = 200 ): array {
		$total = array(
			'requested' => 0,
			'ok'        => 0,
			'failed'    => 0,
			'blocked'   => false,
			'remaining' => count( self::state()['queue'] ),
		);

		while ( $total['requested'] < $limit ) {
			$batch = self::run_batch( min( self::BATCH, $limit - $total['requested'] ) );

			$total['requested'] += $batch['requested'];
			$total['ok']        += $batch['ok'];
			$total['failed']    += $batch['failed'];
			$total['blocked']    = $total['blocked'] || $batch['blocked'];
			$total['remaining']  = $batch['remaining'];

			if ( 0 === $batch['requested'] || $batch['blocked'] ) {
				break;
			}
		}

		return $total;
	}

	/**
	 * Request one URL for the desktop and the mobile variant.
	 *
	 * @return array{ok: bool, blocked: bool, private: bool, status: int}
	 */
	public static function warm( string $url ): array {
		$result = array(
			'ok'      => false,
			'blocked' => false,
			'private' => false,
			'status'  => 0,
		);

		foreach ( array( self::user_agent(), self::mobile_agent() ) as $agent ) {
			$response = self::request( $url, $agent );

			if ( is_wp_error( $response ) ) {
				return $result;
			}

			$status = (int) wp_remote_retrieve_response_code( $response );
			$body   = (string) wp_remote_retrieve_body( $response );

			$result['status'] = $status;

			if ( self::is_challenge( $status, $body ) ) {
				$result['blocked'] = true;

				return $result;
			}

			if ( $status >= 200 && $status < 300 ) {
				$result['ok'] = true;
			}

			if ( self::is_private( $response ) ) {
				$result['private'] = true;

				// Divi answers `private` on the generation request; the second one is
				// served from its own cache and can be stored.
				$second = self::request( $url, $agent );

				if ( ! is_wp_error( $second ) ) {
					$result['private'] = self::is_private( $second );
				}
			}
		}

		return $result;
	}

	/**
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function request( string $url, string $agent ) {
		return wp_remote_get(
			$url,
			array(
				'timeout'    => self::TIMEOUT,
				'user-agent' => $agent,
				'sslverify'  => (bool) RuntimeConfig::get( 'preload_sslverify', true ),
				'headers'    => array( 'Accept' => 'text/html' ),
			)
		);
	}

	/**
	 * Whether the hosting firewall answered with its challenge.
	 */
	public static function is_challenge( int $status, string $body ): bool {
		if ( 202 === $status || 429 === $status ) {
			return true;
		}

		return Diagnostics::looks_like_challenge( $body );
	}

	/**
	 * Whether the response told every cache to keep away.
	 *
	 * @param array<string, mixed>|\WP_Error $response HTTP response.
	 */
	private static function is_private( $response ): bool {
		if ( is_wp_error( $response ) ) {
			return false;
		}

		$headers = Response::headers( $response );
		$control = strtolower( (string) ( $headers['cache-control'] ?? '' ) );

		return str_contains( $control, 'private' ) || str_contains( $control, 'no-store' );
	}

	/**
	 * URLs listed by the site's sitemap.
	 *
	 * @return array{source: string, urls: list<string>}
	 */
	public static function sitemap_urls(): array {
		$configured = (string) RuntimeConfig::get( 'preload_sitemap', '' );

		$candidates = array();

		if ( '' !== $configured ) {
			$candidates[] = $configured;
		}

		$candidates[] = home_url( '/sitemap_index.xml' );
		$candidates[] = home_url( '/wp-sitemap.xml' );
		$candidates[] = home_url( '/sitemap.xml' );

		foreach ( $candidates as $candidate ) {
			$urls = self::read_sitemap( $candidate, 0 );

			if ( array() !== $urls ) {
				return array(
					'source' => $candidate,
					'urls'   => $urls,
				);
			}
		}

		return array(
			'source' => '',
			'urls'   => array(),
		);
	}

	/**
	 * Read a sitemap, following an index one level down.
	 *
	 * @param string $url   Sitemap URL.
	 * @param int    $depth Recursion depth.
	 * @return list<string>
	 */
	private static function read_sitemap( string $url, int $depth ): array {
		if ( $depth > 1 ) {
			return array();
		}

		$response = self::request( $url, self::user_agent() );

		if ( is_wp_error( $response ) ) {
			return array();
		}

		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return array();
		}

		$body = (string) wp_remote_retrieve_body( $response );

		if ( '' === $body ) {
			return array();
		}

		if ( ! preg_match_all( '#<loc>\s*([^<\s]+)\s*</loc>#i', $body, $matches ) ) {
			return array();
		}

		$urls = array();

		foreach ( $matches[1] as $loc ) {
			$loc = (string) $loc;

			if ( str_ends_with( $loc, '.xml' ) || str_contains( $loc, '.xml?' ) ) {
				if ( $depth < 1 ) {
					$urls = array_merge( $urls, self::read_sitemap( $loc, $depth + 1 ) );
				}

				continue;
			}

			$urls[] = $loc;
		}

		return array_values( array_unique( $urls ) );
	}

	/**
	 * Persist the queue and the counters.
	 *
	 * @param array{enabled: bool, queue: list<string>, done: int, failed: int, blocked: bool, last: int, sitemap: string} $state State.
	 */
	private static function store( array $state ): bool {
		return RuntimeConfig::merge(
			array(
				'preload' => array(
					'enabled' => $state['enabled'],
					'queue'   => array_values( $state['queue'] ),
					'done'    => $state['done'],
					'failed'  => $state['failed'],
					'blocked' => $state['blocked'],
					'last'    => $state['last'],
					'sitemap' => $state['sitemap'],
				),
			)
		);
	}
}
