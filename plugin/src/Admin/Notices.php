<?php
/**
 * One-shot notices, per user (G6.2).
 *
 * 0.3.0 redirected with `we_cache_message` in the query string and printed
 * "Operación completada." whatever had happened. The message also travelled
 * URL-encoded and was decoded twice, so a provider error with a `%` or an `&`
 * arrived mangled.
 *
 * Here the message is stored raw in a transient keyed by the user id, read once
 * by the panel and escaped on output — one encoding, one user, no long URL. And
 * the message is whatever the operation actually returned.
 *
 * @package WeCache\Admin
 */

declare(strict_types=1);

namespace WeCache\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Notices {

	public const SUCCESS = 'success';

	public const ERROR = 'error';

	public const WARNING = 'warning';

	public const INFO = 'info';

	/** How long a notice waits for the redirect to land. */
	public const TTL = 300;

	/** How many notices one page shows at most. */
	public const MAX = 5;

	/** A notice is a sentence, not a log dump. */
	public const MAX_MESSAGE_BYTES = 500;

	/** Transient key prefix. */
	private string $prefix;

	/**
	 * @param string $prefix Transient key prefix.
	 */
	public function __construct( string $prefix = 'we_cache_notice' ) {
		$this->prefix = $prefix;
	}

	/**
	 * Store one notice for the current user.
	 *
	 * @param string $type    One of the class constants.
	 * @param string $message Raw, untranslated-when-escaped text.
	 */
	public function push( string $type, string $message ): void {
		$message = trim( $message );

		if ( '' === $message ) {
			return;
		}

		$message   = substr( $message, 0, self::MAX_MESSAGE_BYTES );
		$type      = in_array( $type, self::types(), true ) ? $type : self::INFO;
		$notices   = $this->peek();
		$notices[] = array(
			'type'    => $type,
			'message' => $message,
		);

		$notices = array_slice( $notices, -self::MAX );

		set_transient( $this->key(), $notices, self::TTL );
	}

	/**
	 * Read the stored notices without deleting them.
	 *
	 * @return list<array{type: string, message: string}>
	 */
	public function peek(): array {
		$stored = get_transient( $this->key() );

		if ( ! is_array( $stored ) ) {
			return array();
		}

		$notices = array();

		foreach ( $stored as $notice ) {
			if ( ! is_array( $notice ) ) {
				continue;
			}

			$type    = isset( $notice['type'] ) ? (string) $notice['type'] : self::INFO;
			$message = isset( $notice['message'] ) ? (string) $notice['message'] : '';

			if ( '' === $message ) {
				continue;
			}

			$notices[] = array(
				'type'    => in_array( $type, self::types(), true ) ? $type : self::INFO,
				'message' => $message,
			);
		}

		return $notices;
	}

	/**
	 * Read the stored notices and remove them: they are shown once.
	 *
	 * @return list<array{type: string, message: string}>
	 */
	public function take(): array {
		$notices = $this->peek();

		$this->clear();

		return $notices;
	}

	/**
	 * Remove every pending notice of the current user.
	 */
	public function clear(): void {
		delete_transient( $this->key() );
	}

	/**
	 * Transient key of the current user.
	 *
	 * One key per user: an administrator never reads another one's result, and a
	 * stale notice cannot survive a shared session.
	 */
	public function key(): string {
		$user = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;

		return $this->prefix . '_' . $user;
	}

	/**
	 * @return list<string>
	 */
	private static function types(): array {
		return array( self::SUCCESS, self::ERROR, self::WARNING, self::INFO );
	}
}
