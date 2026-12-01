<?php
/**
 * A marked block of server rules: a name and the lines between its markers.
 *
 * The block is the only part of `.htaccess` this plugin ever owns. Its name is
 * part of the marker (`# BEGIN <name>` / `# END <name>`), so two independent
 * features can live in the same file without seeing each other, and a marker
 * from another plugin that merely starts with the same words is left alone.
 *
 * Lines are validated here, not at write time: a line that contains a newline
 * would let a value break out of the block, and a block name with a newline would
 * forge a marker.
 *
 * @package WeCache\Server
 */

declare(strict_types=1);

namespace WeCache\Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Block {

	private string $name;

	/** @var list<string> */
	private array $lines;

	/**
	 * @param string       $name  Marker name, for example `We Cache`.
	 * @param list<string> $lines Body lines, without the markers.
	 *
	 * @throws \InvalidArgumentException When the name or a line could break the markup.
	 */
	public function __construct( string $name, array $lines ) {
		if ( 1 !== preg_match( '/^[A-Za-z0-9][A-Za-z0-9 ._-]{0,58}$/', $name ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer-facing exception message, never printed: it reaches a test or a log, not a page.
			throw new \InvalidArgumentException( 'Invalid block name: ' . $name );
		}

		$clean = array();

		foreach ( $lines as $line ) {
			$line = (string) $line;

			if ( str_contains( $line, "\n" ) || str_contains( $line, "\r" ) ) {
				throw new \InvalidArgumentException( 'A block line must not contain a line break.' );
			}

			$clean[] = $line;
		}

		$this->name  = $name;
		$this->lines = $clean;
	}

	/**
	 * Marker name, used in `# BEGIN <name>` and `# END <name>`.
	 */
	public function name(): string {
		return $this->name;
	}

	/**
	 * @return list<string>
	 */
	public function lines(): array {
		return $this->lines;
	}

	/**
	 * Opening marker line.
	 */
	public function begin(): string {
		return '# BEGIN ' . $this->name;
	}

	/**
	 * Closing marker line.
	 */
	public function end(): string {
		return '# END ' . $this->name;
	}

	/**
	 * The block as text, with Unix line endings and no trailing newline.
	 */
	public function render(): string {
		return implode( "\n", array_merge( array( $this->begin() ), $this->lines, array( $this->end() ) ) );
	}

	/**
	 * Whether another block has the same name and the same body.
	 */
	public function equals( self $other ): bool {
		return $this->name === $other->name && $this->lines === $other->lines;
	}
}
