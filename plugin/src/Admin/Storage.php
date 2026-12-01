<?php
/**
 * Where the panel keeps its values (G6.1).
 *
 * The settings screen never touches `wp_options` or `config.php` itself: it
 * receives a `Storage` and asks for one group at a time. That is what makes the
 * screen testable without a database and what lets the integration decide where
 * each group lives:
 *
 * - `cache` and `preload` → `WeCache\RuntimeConfig`, because the drop-in reads
 *   them before WordPress loads;
 * - `optimizer` and `media` → the options the pipelines read;
 * - `server` → the `we_cache_server` option.
 *
 * A `save()` must be all-or-nothing for the group it receives and must report a
 * failure as a `WP_Error`: the panel shows the real result and skips the purge
 * when the write did not happen (G6.2).
 *
 * @package WeCache\Admin
 */

declare(strict_types=1);

namespace WeCache\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface Storage {

	/**
	 * Stored values of one group, exactly as they were persisted.
	 *
	 * @param string $group Group name, one of `Schema::groups()`.
	 * @return array<string, mixed>
	 */
	public function load( string $group ): array;

	/**
	 * Persist one group and report whether it happened.
	 *
	 * @param string               $group  Group name, one of `Schema::groups()`.
	 * @param array<string, mixed> $values Already sanitised values.
	 * @return true|\WP_Error
	 */
	public function save( string $group, array $values );
}
