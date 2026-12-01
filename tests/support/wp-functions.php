<?php
/**
 * Test stand-ins for WordPress functions that core only defines in files that
 * cannot be loaded on their own.
 *
 * `WP_HTML_Processor` reports misuse through `wp_trigger_error()` and
 * `WP_HTML_Tag_Processor::set_attribute()` runs every URL attribute through
 * `esc_url()` before writing it. Both live in files that pull the rest of core
 * at include time (`wp-includes/functions.php`, `wp-includes/formatting.php`),
 * so `we_cache_tests_load_html_api()` cannot load them. These stand-ins are the
 * one place the whole suite gets them from: no module carries its own copy.
 *
 * They are deliberately small and faithful for what the optimizers produce:
 *
 * - `esc_url()` keeps core's protocol allow list (http, https, ftp, mailto,
 *   tel, …), drops what it does not recognise, and display-escapes `&` and `'`
 *   the way core does. What is *not* reproduced: the character stripping
 *   regex, the `http://` prefix core adds to a scheme-less URL, the IPv6
 *   bracket rewriting (`wp_parse_url()` is unavailable here) and the
 *   `clean_url` filter. None of them changes a URL the optimizers write.
 * - `wp_trigger_error()` throws instead of printing, so a broken HTML API call
 *   is a red test rather than an unread notice.
 *
 * Brain Monkey can still redefine both: tests/bootstrap.php loads Patchwork
 * before this file.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

if ( ! function_exists( 'we_cache_tests_allowed_protocols' ) ) {
	/**
	 * Core's default protocol allow list (`wp_allowed_protocols()`).
	 *
	 * @return list<string>
	 */
	function we_cache_tests_allowed_protocols(): array {
		return array( 'http', 'https', 'ftp', 'ftps', 'mailto', 'news', 'irc', 'irc6', 'ircs', 'gopher', 'nntp', 'feed', 'telnet', 'mms', 'rtsp', 'sms', 'svn', 'tel', 'fax', 'xmpp', 'webcal', 'urn' );
	}
}

if ( ! function_exists( 'esc_url' ) ) {
	/**
	 * Test-only stand-in for core's esc_url().
	 *
	 * @param string                    $url       URL to escape.
	 * @param array<int, string>|null   $protocols Accepted protocols; core's list when null.
	 * @param string                    $context   'display' escapes `&` and `'`.
	 *
	 * @return string The URL when its protocol is allowed, an empty string otherwise.
	 */
	function esc_url( $url, $protocols = null, $context = 'display' ): string {
		$url = trim( (string) $url );

		if ( '' === $url ) {
			return '';
		}

		$url = str_replace( ' ', '%20', $url );
		// Line breaks and the `http;//` typo core repairs before validating.
		$url = str_replace( array( '%0d', '%0a', '%0D', '%0A', ';//' ), array( '', '', '', '', '://' ), $url );

		if ( 1 === preg_match( '#^([a-z][a-z0-9+.-]*):#i', $url, $matches ) ) {
			$allowed = is_array( $protocols ) ? array_map( 'strtolower', $protocols ) : we_cache_tests_allowed_protocols();

			if ( ! in_array( strtolower( $matches[1] ), $allowed, true ) ) {
				return '';
			}
		}

		if ( 'display' === $context ) {
			$url = str_replace( array( '&', "'" ), array( '&#038;', '&#039;' ), $url );
		}

		return $url;
	}
}

if ( ! function_exists( 'wp_trigger_error' ) ) {
	/**
	 * Test-only stand-in for core's wp_trigger_error().
	 *
	 * @param string $function_name Function that triggered the error.
	 * @param string $message       Error message.
	 * @param int    $error_level   Error level, reported in the exception message.
	 *
	 * @throws \RuntimeException Always.
	 */
	function wp_trigger_error( string $function_name, string $message, int $error_level = E_USER_NOTICE ): void {
		throw new \RuntimeException( $function_name . '(): ' . $message . ' (level ' . $error_level . ')' );
	}
}

if ( ! function_exists( 'wp_remote_retrieve_headers' ) ) {
	/**
	 * Test-only stand-in for core's wp_remote_retrieve_headers().
	 *
	 * @param mixed $response WordPress HTTP response.
	 * @return mixed The dictionary the real function returns.
	 */
	function wp_remote_retrieve_headers( $response ) {
		$headers = is_array( $response ) ? ( $response['headers'] ?? array() ) : array();

		return $headers instanceof \WpOrg\Requests\Utility\CaseInsensitiveDictionary
			? $headers
			: new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( (array) $headers );
	}
}
