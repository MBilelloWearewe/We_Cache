<?php
/**
 * Per-request context of the media optimizers.
 *
 * The device is part of the context because the cache has a mobile variant
 * (G3): the same page is stored twice and the stored HTML must point at the
 * image the device will actually render.
 *
 * @package WeCache\Media
 */

declare(strict_types=1);

namespace WeCache\Media;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Immutable device + plumbing context handed to every optimizer.
 */
final class Context {

	public const DEVICE_DESKTOP = 'desktop';
	public const DEVICE_MOBILE  = 'mobile';

	/**
	 * Device variant of the cached page.
	 *
	 * @var string
	 */
	private string $device;

	/**
	 * Public URL of the plugin assets directory, with trailing slash.
	 *
	 * @var string
	 */
	private string $assets_url;

	/**
	 * Host of the site, lowercase, no scheme. Empty when unknown.
	 *
	 * @var string
	 */
	private string $home_host;

	/**
	 * Use the named constructors.
	 *
	 * @param string $device     {@see Context::DEVICE_DESKTOP} or {@see Context::DEVICE_MOBILE}.
	 * @param string $assets_url Public URL of the assets directory.
	 * @param string $home_host  Host of the site, no scheme.
	 */
	private function __construct( string $device, string $assets_url, string $home_host ) {
		$this->device     = $device;
		$this->assets_url = self::normalize_assets_url( $assets_url );
		$this->home_host  = self::normalize_host( $home_host );
	}

	/**
	 * Desktop variant.
	 *
	 * @param string $assets_url Public URL of the assets directory.
	 * @param string $home_host  Host of the site, no scheme.
	 */
	public static function desktop( string $assets_url = '', string $home_host = '' ): self {
		return new self( self::DEVICE_DESKTOP, $assets_url, $home_host );
	}

	/**
	 * Mobile variant (the one the cache stores with `-mobile`).
	 *
	 * @param string $assets_url Public URL of the assets directory.
	 * @param string $home_host  Host of the site, no scheme.
	 */
	public static function mobile( string $assets_url = '', string $home_host = '' ): self {
		return new self( self::DEVICE_MOBILE, $assets_url, $home_host );
	}

	/**
	 * Builds a context from a device string; anything unknown is desktop.
	 *
	 * @param string $device     Device string.
	 * @param string $assets_url Public URL of the assets directory.
	 * @param string $home_host  Host of the site.
	 */
	public static function from_device( string $device, string $assets_url = '', string $home_host = '' ): self {
		return new self(
			self::DEVICE_MOBILE === strtolower( trim( $device ) ) ? self::DEVICE_MOBILE : self::DEVICE_DESKTOP,
			$assets_url,
			$home_host
		);
	}

	/**
	 * `mobile` or `desktop`: which cache variant is being written.
	 */
	public function device(): string {
		return $this->device;
	}

	/**
	 * Whether this run writes the mobile variant.
	 */
	public function is_mobile(): bool {
		return self::DEVICE_MOBILE === $this->device;
	}

	/**
	 * Public URL of `plugin/assets/`, with a trailing slash, or ''.
	 */
	public function assets_url(): string {
		return $this->assets_url;
	}

	/**
	 * Absolute URL of an asset, or '' when the assets URL is unknown.
	 *
	 * @param string $file File name inside assets/, without leading slash.
	 */
	public function asset( string $file ): string {
		if ( '' === $this->assets_url ) {
			return '';
		}

		return $this->assets_url . ltrim( $file, '/' );
	}

	/**
	 * Host of `home_url()`: the site itself, never hinted at.
	 */
	public function home_host(): string {
		return $this->home_host;
	}

	/**
	 * Keeps a trailing slash on the assets URL and nothing else.
	 *
	 * @param string $url Raw URL.
	 */
	private static function normalize_assets_url( string $url ): string {
		$url = trim( $url );

		if ( '' === $url ) {
			return '';
		}

		return rtrim( $url, '/' ) . '/';
	}

	/**
	 * Lowercase host, no scheme, no path.
	 *
	 * @param string $host Raw host or URL.
	 */
	private static function normalize_host( string $host ): string {
		$host = strtolower( trim( $host ) );
		$host = (string) preg_replace( '#^[a-z][a-z0-9+.-]*://#i', '', $host );
		$host = ltrim( $host, '/' );
		$end  = strcspn( $host, '/?# ' );

		return substr( $host, 0, $end );
	}
}
