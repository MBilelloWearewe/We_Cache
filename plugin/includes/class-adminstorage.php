<?php
/**
 * The panel's persistence adapter (G6, contract in `plugin/src/Admin/README.md` §3.2).
 *
 * `WeCache\Admin` owns the schema, the sanitizing, the notices and the actions;
 * it deliberately knows nothing about where the values live. This class is that
 * "where": the engine's `config.php` for the cache, preload, optimizer and media
 * groups, and the `we_cache_server` option for the server rules (they are read by
 * an option-driven writer, never by the pre-WordPress drop-in).
 *
 * Two rules make it honest:
 *
 * - `save()` reads back and compares. A `file_put_contents()` that failed without
 *   a warning cannot become "saved".
 * - A server-group write also rewrites the marked `.htaccess` blocks, because the
 *   saved value *is* the rule; nothing else would apply it.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache;

use WeCache\Admin\Schema;
use WeCache\Admin\Storage;
use WeCache\Server\Settings as ServerSettings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AdminStorage implements Storage {

	/**
	 * Engine keys of the cache group, in the order `Schema` publishes them.
	 */
	public const CACHE_KEYS = array(
		'ttl',
		'mobile_variant',
		'ignored_query_params',
		'bypass_cookies',
		'vary_cookies',
		'cache_control',
		's_maxage',
		'max_bytes',
		'trusted_proxy',
		'hosts_extra',
	);

	/**
	 * Values of one group, in the shape `Schema` expects.
	 *
	 * @param string $group Group id.
	 * @return array<string, mixed>
	 */
	public function load( string $group ): array {
		switch ( $group ) {
			case Schema::GROUP_CACHE:
				$values = array();

				foreach ( self::CACHE_KEYS as $key ) {
					$stored = RuntimeConfig::get( $key, null );

					if ( null !== $stored ) {
						$values[ $key ] = $stored;
					}
				}

				return $values;

			case Schema::GROUP_PRELOAD:
				$state = Preloader::state();

				return array(
					'enabled'   => (bool) $state['enabled'],
					'sitemap'   => (string) RuntimeConfig::get( 'preload_sitemap', '' ),
					'sslverify' => (bool) RuntimeConfig::get( 'preload_sslverify', true ),
				);

			case Schema::GROUP_OPTIMIZER:
				$stored = RuntimeConfig::get( 'optimizer', array() );

				return is_array( $stored ) ? $stored : array();

			case Schema::GROUP_MEDIA:
				$stored = RuntimeConfig::get( 'media', array() );

				return is_array( $stored ) ? $stored : array();

			case Schema::GROUP_SERVER:
				return Server::raw();
		}

		return array();
	}

	/**
	 * Write one group and prove it landed.
	 *
	 * @param string               $group  Group id.
	 * @param array<string, mixed> $values Sanitised values.
	 * @return true|\WP_Error
	 */
	public function save( string $group, array $values ) {
		switch ( $group ) {
			case Schema::GROUP_CACHE:
				// The engine reads `config.php` before WordPress: every one of these
				// keys is a first-level key of that file.
				$ok = RuntimeConfig::merge( $values );

				if ( $ok ) {
					// An alias list changed: the host allow-list of the engine has to
					// follow, or the new domain is never served.
					Engine::sync_hosts();
				}

				break;

			case Schema::GROUP_PRELOAD:
				$state = Preloader::state();

				$ok = RuntimeConfig::merge(
					array(
						'preload'           => array_merge(
							$state,
							array(
								'enabled' => (bool) ( $values['enabled'] ?? true ),
								'sitemap' => (string) ( $values['sitemap'] ?? '' ),
							)
						),
						'preload_sitemap'   => (string) ( $values['sitemap'] ?? '' ),
						// A switch that was never stored reads as "true" in the engine.
						'preload_sslverify' => (bool) ( $values['sslverify'] ?? true ),
					)
				);

				break;

			case Schema::GROUP_OPTIMIZER:
				$ok = RuntimeConfig::merge( array( 'optimizer' => $values ) );
				break;

			case Schema::GROUP_MEDIA:
				$ok = RuntimeConfig::merge( array( 'media' => $values ) );
				break;

			case Schema::GROUP_SERVER:
				$ok = update_option( ServerSettings::OPTION, $values, false );

				// G5.1/G5.2: the saved value *is* the rule. Applying it here is what
				// makes "guardar" mean the block is in `.htaccess` (or gone).
				Server::sync();

				break;

			default:
				return new \WP_Error( 'we_cache_admin_group', __( 'Grupo de ajustes desconocido.', 'we-cache' ) );
		}

		if ( ! $ok ) {
			return new \WP_Error( 'we_cache_admin_storage', __( 'No se pudieron guardar los ajustes.', 'we-cache' ) );
		}

		if ( $this->load( $group ) !== $values ) {
			return new \WP_Error( 'we_cache_admin_storage', __( 'No se pudieron guardar los ajustes: el valor leído no coincide con el guardado.', 'we-cache' ) );
		}

		return true;
	}
}
