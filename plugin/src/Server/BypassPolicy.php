<?php
/**
 * The requests the server must never answer from a static copy.
 *
 * `.htaccess` runs before WordPress, so it cannot ask the drop-in, the engine or
 * any plugin whether this request is private. The only thing it can do is mirror
 * the drop-in's bypass rules as cheap string conditions, and this object is the
 * single place those lists live: the engine feeds it the canonical lists (after
 * G3.7 the cookie policy is configurable) and the generator turns them into
 * Apache and nginx conditions.
 *
 * Values are validated as *literals*: a cookie prefix is a cookie-name prefix, a
 * path is a path. Anything that could change the meaning of a regular expression
 * is rejected here instead of being escaped away silently later.
 *
 * @package WeCache\Server
 */

declare(strict_types=1);

namespace WeCache\Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class BypassPolicy {

	/** @var list<string> */
	private array $cookies;

	/** @var list<string> */
	private array $paths;

	/**
	 * @param list<string> $cookies Cookie-name prefixes that mark a private request.
	 * @param list<string> $paths   Path prefixes that are never served statically.
	 *
	 * @throws \InvalidArgumentException When a value is not a plain literal.
	 */
	public function __construct( array $cookies, array $paths ) {
		foreach ( $cookies as $cookie ) {
			if ( ! is_string( $cookie ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $cookie ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer-facing exception message, never printed.
				throw new \InvalidArgumentException( 'Invalid bypass cookie prefix: ' . (string) $cookie );
			}
		}

		foreach ( $paths as $path ) {
			if ( ! is_string( $path ) || 1 !== preg_match( '#^/[A-Za-z0-9._~/-]{1,190}$#', $path ) || str_contains( $path, '..' ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer-facing exception message, never printed.
				throw new \InvalidArgumentException( 'Invalid bypass path: ' . (string) $path );
			}
		}

		$this->cookies = array_values( array_unique( $cookies ) );
		$this->paths   = array_values( array_unique( $paths ) );
	}

	/**
	 * The drop-in's lists, plus the session cookies WordPress sets for editors.
	 *
	 * Conservative on purpose: a needless bypass only costs a PHP request, while
	 * a missing one would serve a private page to a visitor.
	 */
	public static function defaults(): self {
		return new self(
			array(
				'wordpress_logged_in_',
				'wordpress_sec_',
				'wp-postpass_',
				'comment_author_',
				'woocommerce_',
				'wp_woocommerce_session_',
				'edd_',
				'wp-resetpass-',
				// F4: the language is a cookie, and a static copy cannot key on it.
				'pll_language',
				'_icl_current_language',
				'_icl_current_admin_language_',
				'_icl_visitor_lang_js',
				'wpml_',
			),
			array(
				'/wp-admin',
				'/wp-login.php',
				'/wp-json',
				'/xmlrpc.php',
				'/wp-cron.php',
				'/wp-comments-post.php',
				'/feed',
			)
		);
	}

	/**
	 * @return list<string>
	 */
	public function cookies(): array {
		return $this->cookies;
	}

	/**
	 * @return list<string>
	 */
	public function paths(): array {
		return $this->paths;
	}

	/**
	 * @param list<string> $cookies
	 */
	public function with_cookies( array $cookies ): self {
		return new self( $cookies, $this->paths );
	}

	/**
	 * @param list<string> $paths
	 */
	public function with_paths( array $paths ): self {
		return new self( $this->cookies, $paths );
	}
}
