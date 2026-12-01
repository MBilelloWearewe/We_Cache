<?php
/**
 * One verification row: what was observed, and whether it proves anything.
 *
 * `unknown` is a first-class answer on purpose (G2.6). A firewall challenge, a
 * refusal, a redirect to a CDN or a timeout says nothing about whether the rules
 * are in place, and reporting it as OK is how a broken configuration ships.
 *
 * @package WeCache\Server
 */

declare(strict_types=1);

namespace WeCache\Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Verdict {

	/** The observation proves the rule is working. */
	public const OK = 'ok';

	/** The rule works but something else should be looked at. */
	public const WARN = 'warn';

	/** The rule is missing or wrong. */
	public const FAIL = 'fail';

	/** The observation proves nothing; never counted as OK. */
	public const UNKNOWN = 'unknown';

	private string $status;

	private string $reason;

	private string $detail;

	/**
	 * @param string $status   `ok`, `warn`, `fail` or `unknown`.
	 * @param string $reason   Machine-readable reason.
	 * @param string $detail   Human-readable detail, already translated by the caller.
	 */
	public function __construct( string $status, string $reason, string $detail = '' ) {
		$this->status = $status;
		$this->reason = $reason;
		$this->detail = $detail;
	}

	/**
	 * The server does exactly what the block promises.
	 */
	public static function ok( string $reason, string $detail = '' ): self {
		return new self( self::OK, $reason, $detail );
	}

	/**
	 * It works, but not as configured.
	 */
	public static function warn( string $reason, string $detail = '' ): self {
		return new self( self::WARN, $reason, $detail );
	}

	/**
	 * The response contradicts the configuration.
	 */
	public static function fail( string $reason, string $detail = '' ): self {
		return new self( self::FAIL, $reason, $detail );
	}

	/**
	 * The probe proved nothing (challenge, refusal, error): never an OK.
	 */
	public static function unknown( string $reason, string $detail = '' ): self {
		return new self( self::UNKNOWN, $reason, $detail );
	}

	/**
	 * One of `ok`, `warn`, `fail`, `unknown`.
	 */
	public function status(): string {
		return $this->status;
	}

	/**
	 * Machine-readable reason of the verdict.
	 */
	public function reason(): string {
		return $this->reason;
	}

	/**
	 * Human-readable detail, possibly empty.
	 */
	public function detail(): string {
		return $this->detail;
	}

	/**
	 * Whether the verdict is `ok`; the only value the UI may count as a pass.
	 */
	public function is_ok(): bool {
		return self::OK === $this->status;
	}

	/**
	 * @return array{status: string, reason: string, detail: string}
	 */
	public function to_array(): array {
		return array(
			'status' => $this->status,
			'reason' => $this->reason,
			'detail' => $this->detail,
		);
	}
}
