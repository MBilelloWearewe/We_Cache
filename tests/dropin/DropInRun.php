<?php
/**
 * Result of one request against the drop-in.
 *
 * The CLI transport only produces a body and a process exit code; the HTTP
 * transport also produces a status line and response headers, which is the only
 * way to observe what the engine sends (Content-Type replay, cache-state
 * headers) rather than what it writes to disk.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\DropIn;

final class DropInRun {

	public string $stdout;

	public string $stderr;

	public int $exit_code;

	/** HTTP status of the response; 0 when the transport has no status line. */
	public int $status;

	/** @var array<string, list<string>> Response headers, names lower-cased. */
	public array $headers;

	/**
	 * @param array<string, list<string>> $headers Response headers.
	 */
	public function __construct( string $stdout, string $stderr, int $exit_code, int $status = 0, array $headers = array() ) {
		$this->stdout    = $stdout;
		$this->stderr    = $stderr;
		$this->exit_code = $exit_code;
		$this->status    = $status;
		$this->headers   = $headers;
	}

	/**
	 * First value of a response header, or '' when it was not sent.
	 */
	public function header( string $name ): string {
		$values = $this->headers[ strtolower( $name ) ] ?? array();

		return array() === $values ? '' : (string) $values[0];
	}

	public function has_header( string $name ): bool {
		return isset( $this->headers[ strtolower( $name ) ] );
	}

	/**
	 * Header names present in the response, lower-cased and sorted.
	 *
	 * @return list<string>
	 */
	public function header_names(): array {
		$names = array_keys( $this->headers );

		sort( $names );

		return $names;
	}
}
