<?php
/**
 * Settings of the CSS/JS minifier (G7.1).
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache\Optimizer\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MinifySettings {

	/**
	 * Files above this size are not minified: the whole file is read into
	 * memory, and a page-cache plugin must never be the reason a request runs
	 * out of it.
	 */
	public const DEFAULT_MAX_BYTES = 2097152;

	/**
	 * Smallest accepted limit. Lower than this and real theme files silently
	 * stop being minified.
	 */
	public const MIN_MAX_BYTES = 1024;

	public const MAX_MAX_BYTES = 8388608;

	private bool $enabled;

	private int $max_bytes;

	/**
	 * URL fragments that are never minified.
	 *
	 * @var list<string>
	 */
	private array $exclude_patterns;

	/**
	 * @param list<string> $exclude_patterns URL fragments that are never minified.
	 */
	public function __construct( bool $enabled = false, int $max_bytes = self::DEFAULT_MAX_BYTES, array $exclude_patterns = array() ) {
		$this->enabled          = $enabled;
		$this->max_bytes        = max( self::MIN_MAX_BYTES, min( self::MAX_MAX_BYTES, $max_bytes ) );
		$this->exclude_patterns = array_values( $exclude_patterns );
	}

	/**
	 * @param array<string, mixed> $data Raw settings.
	 */
	public static function from_array( array $data ): self {
		return new self(
			Fields::bool( $data, 'enabled', false ),
			Fields::int( $data, 'max_bytes', self::DEFAULT_MAX_BYTES, self::MIN_MAX_BYTES, self::MAX_MAX_BYTES ),
			Fields::strings( $data, 'exclude_patterns', array() )
		);
	}

	/**
	 * @return array{enabled: bool, max_bytes: int, exclude_patterns: list<string>}
	 */
	public function to_array(): array {
		return array(
			'enabled'          => $this->enabled,
			'max_bytes'        => $this->max_bytes,
			'exclude_patterns' => $this->exclude_patterns,
		);
	}

	/**
	 * Whether minification is enabled at all.
	 */
	public function enabled(): bool {
		return $this->enabled;
	}

	/**
	 * Largest file, in bytes, that is still minified.
	 */
	public function max_bytes(): int {
		return $this->max_bytes;
	}

	/**
	 * @return list<string>
	 */
	public function exclude_patterns(): array {
		return $this->exclude_patterns;
	}
}
