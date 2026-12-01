<?php
/**
 * Hosting caches and proxies in front of the site (G2.5, T4.4, Q1).
 *
 * On a real site with SiteGround + Divi, the SiteGround nginx kept serving our
 * HTML after a local purge:
 * `Purge::purge_all()` emptied `pages/` and the next request still came back
 * `x-proxy-cache: HIT` with a frozen `Age`, because the copy was in the proxy,
 * not in the plugin (audit-2026-11-30, TEST-cache-encendido.md §3.5). Only
 * `wp sg purge` — SG's own purge path — invalidated it.
 *
 * So every purge notifies the layers that are actually there:
 *
 * - **SiteGround Optimizer**, through its public purge entry points, in order of
 *   preference: the `sg_cachepress_purge_cache()` / `sg_cachepress_purge_everything()`
 *   functions, then the `Supercacher` class methods. Its settings are never
 *   touched (D9); a purge is not a configuration change.
 * - **A generic proxy** (Varnish, a reverse proxy, a CDN with a PURGE endpoint),
 *   only when an operator configured the URL in the advanced options. Off by
 *   default: sending requests to hosts we do not know is not a default.
 *
 * Nothing here can break a purge: every layer is tried, every failure is
 * collected, and the local files are already gone by the time it runs.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Files.FileName -- The plan fixed this file name for G2.5; the WordPress rule would call it class-hostingcaches.php.

final class HostingCaches {

	/**
	 * Runtime configuration key: URL that receives a PURGE for the site.
	 *
	 * Read with a default from the shared runtime configuration, which the engine
	 * side owns; an absent key simply means "no generic proxy".
	 */
	public const PROXY_URL_KEY = 'purge_proxy_url';

	/** Runtime configuration key: HTTP method for the generic proxy. */
	public const PROXY_METHOD_KEY = 'purge_proxy_method';

	/** Seconds to wait for a proxy purge. A purge never blocks a request for long. */
	private const TIMEOUT = 5;

	/** Class of SiteGround Optimizer that exposes its own purge. */
	private const SITEGROUND_CLASS = 'SiteGround_Optimizer\Supercacher\Supercacher';

	/** Function SG Optimizer documents for a targeted purge. */
	private const SITEGROUND_PURGE_URL = 'sg_cachepress_purge_cache';

	/** Function SG Optimizer documents for a full purge. */
	private const SITEGROUND_PURGE_ALL = 'sg_cachepress_purge_everything';

	/** Methods a purge endpoint may be called with. */
	private const METHODS = array( 'PURGE', 'GET', 'POST' );

	/**
	 * Layers detected on this site, by name.
	 *
	 * @return list<string>
	 */
	public static function detected(): array {
		$layers = array();

		if ( self::siteground_callable() ) {
			$layers[] = 'SiteGround Optimizer';
		}

		if ( '' !== self::proxy_url() ) {
			$layers[] = 'Proxy configurado (' . self::proxy_method() . ')';
		}

		return $layers;
	}

	/**
	 * Whether SiteGround Optimizer exposes one of its public purge entry points.
	 */
	public static function siteground_callable(): bool {
		if ( is_callable( self::siteground_purge_url() ) || is_callable( self::siteground_purge_all() ) ) {
			return true;
		}

		return is_callable( array( self::siteground_class(), 'purge_cache_request' ) );
	}

	/**
	 * Name of the SG Optimizer function that purges one URL.
	 *
	 * Returned through a declared `string` so this file loads and is analysed on a
	 * site without SG Optimizer, where the function does not exist at all.
	 */
	private static function siteground_purge_url(): string {
		return self::SITEGROUND_PURGE_URL;
	}

	/**
	 * Name of the SG Optimizer function that purges everything.
	 */
	private static function siteground_purge_all(): string {
		return self::SITEGROUND_PURGE_ALL;
	}

	/**
	 * Name of the SG Optimizer class that exposes its own purge.
	 */
	private static function siteground_class(): string {
		return self::SITEGROUND_CLASS;
	}

	/**
	 * Purge one URL from every detected layer.
	 *
	 * @param string $url Absolute URL of the page that changed.
	 * @return array{layers: list<string>, errors: list<string>}
	 */
	public static function purge_url( string $url ): array {
		$result = array(
			'layers' => array(),
			'errors' => array(),
		);

		if ( self::siteground_callable() ) {
			$error = self::purge_siteground( $url );

			$result['layers'][] = 'SiteGround Optimizer';

			if ( '' !== $error ) {
				$result['errors'][] = 'SiteGround: ' . $error;
			}
		}

		$proxy = self::proxy_url();

		if ( '' !== $proxy ) {
			$error = self::purge_proxy( $proxy, $url );

			$result['layers'][] = 'proxy';

			if ( '' !== $error ) {
				$result['errors'][] = 'proxy: ' . $error;
			}
		}

		return $result;
	}

	/**
	 * Purge everything from every detected layer.
	 *
	 * @return array{layers: list<string>, errors: list<string>}
	 */
	public static function purge_all(): array {
		$result = array(
			'layers' => array(),
			'errors' => array(),
		);

		if ( self::siteground_callable() ) {
			$error = self::purge_siteground( '' );

			$result['layers'][] = 'SiteGround Optimizer';

			if ( '' !== $error ) {
				$result['errors'][] = 'SiteGround: ' . $error;
			}
		}

		$proxy = self::proxy_url();

		if ( '' !== $proxy ) {
			$error = self::purge_proxy( $proxy, '' );

			$result['layers'][] = 'proxy';

			if ( '' !== $error ) {
				$result['errors'][] = 'proxy: ' . $error;
			}
		}

		return $result;
	}

	/**
	 * URL of the configured generic purge endpoint, or '' when there is none.
	 *
	 * Only an absolute http(s) URL is used: a value the operator pasted by mistake
	 * must not become a request to somewhere else.
	 */
	public static function proxy_url(): string {
		$url = (string) RuntimeConfig::get( self::PROXY_URL_KEY, '' );

		if ( '' === $url ) {
			return '';
		}

		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		$host   = wp_parse_url( $url, PHP_URL_HOST );

		if ( ! is_string( $scheme ) || ! is_string( $host ) || ! in_array( strtolower( $scheme ), array( 'http', 'https' ), true ) ) {
			return '';
		}

		return $url;
	}

	/**
	 * HTTP method used for the configured proxy purge.
	 */
	public static function proxy_method(): string {
		$method = strtoupper( (string) RuntimeConfig::get( self::PROXY_METHOD_KEY, 'PURGE' ) );

		return in_array( $method, self::METHODS, true ) ? $method : 'PURGE';
	}

	/**
	 * Call SiteGround Optimizer's own purge. Empty string on success.
	 *
	 * The functions and the class are referenced by name through call_user_func()
	 * on purpose: the plugin has to analyse and load on a site without SG
	 * Optimizer, where those symbols do not exist.
	 *
	 * @param string $url Absolute URL, or '' for everything.
	 */
	private static function purge_siteground( string $url ): string {
		try {
			$purge_all = self::siteground_purge_all();

			if ( '' === $url && function_exists( $purge_all ) ) {
				call_user_func( $purge_all );

				return '';
			}

			$purge_url = self::siteground_purge_url();

			if ( function_exists( $purge_url ) ) {
				// Its documented behaviour: no argument means "the whole cache".
				call_user_func( $purge_url, $url );

				return '';
			}

			$class = self::siteground_class();

			if ( '' === $url && is_callable( array( $class, 'purge_everything' ) ) ) {
				call_user_func( array( $class, 'purge_everything' ) );

				return '';
			}

			if ( is_callable( array( $class, 'purge_cache_request' ) ) ) {
				call_user_func( array( $class, 'purge_cache_request' ), $url );

				return '';
			}
		} catch ( \Throwable $error ) {
			return $error->getMessage();
		}

		return '';
	}

	/**
	 * Send the configured purge to the generic proxy endpoint. Empty string on
	 * success.
	 *
	 * The endpoint itself receives the request; the page that changed travels in
	 * `X-We-Cache-Purge`, which is what Varnish and nginx `proxy_cache_purge`
	 * configurations read.
	 *
	 * @param string $endpoint Configured URL.
	 * @param string $url      Page that changed, or '' for everything.
	 */
	private static function purge_proxy( string $endpoint, string $url ): string {
		$args = array(
			'method'      => self::proxy_method(),
			'timeout'     => self::TIMEOUT,
			'redirection' => 0,
			'headers'     => array(
				'X-We-Cache-Purge' => '' === $url ? 'all' : $url,
			),
		);

		$response = wp_remote_request( $endpoint, $args );

		if ( is_wp_error( $response ) ) {
			return $response->get_error_message();
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		return $code >= 200 && $code < 400 ? '' : 'HTTP ' . $code;
	}
}
