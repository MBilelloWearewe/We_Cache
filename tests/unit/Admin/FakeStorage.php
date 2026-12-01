<?php
/**
 * In-memory `Storage` for the settings-screen tests.
 *
 * It records what was persisted, how many writes happened and which group is
 * supposed to fail, which is what the "failed write means no purge" test needs.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Admin;

use WeCache\Admin\Storage;

final class FakeStorage implements Storage {

	/**
	 * Stored groups.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $data;

	/** Number of `save()` calls, failed ones included. */
	public int $save_calls = 0;

	/** Group whose save fails, or null when every write succeeds. */
	public ?string $fail_group = null;

	/**
	 * @param array<string, array<string, mixed>> $data Initial contents.
	 */
	public function __construct( array $data = array() ) {
		$this->data = $data;
	}

	/**
	 * @param string $group Group name.
	 * @return array<string, mixed>
	 */
	public function load( string $group ): array {
		return $this->data[ $group ] ?? array();
	}

	/**
	 * @param string               $group  Group name.
	 * @param array<string, mixed> $values Values to persist.
	 * @return true|\WP_Error
	 */
	public function save( string $group, array $values ) {
		++$this->save_calls;

		if ( $this->fail_group === $group ) {
			return new \WP_Error( 'we_cache_disk_full', 'El disco está lleno.' );
		}

		$this->data[ $group ] = $values;

		return true;
	}

	/**
	 * Raw stored values of a group, unsanitised.
	 *
	 * @param string $group Group name.
	 * @return array<string, mixed>
	 */
	public function stored( string $group ): array {
		return $this->data[ $group ] ?? array();
	}

	/**
	 * One stored leaf value.
	 *
	 * @param string       $group Group name.
	 * @param list<string> $path  Path inside the group.
	 * @return mixed
	 */
	public function value( string $group, array $path ) {
		$current = $this->stored( $group );

		foreach ( $path as $key ) {
			if ( ! is_array( $current ) || ! array_key_exists( $key, $current ) ) {
				return null;
			}

			$current = $current[ $key ];
		}

		return $current;
	}
}
