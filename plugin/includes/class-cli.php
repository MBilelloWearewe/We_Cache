<?php
/**
 * WP-CLI commands (G2.8, T6.6, A3).
 *
 * The panel is for a human in wp-admin; these commands are what a deployment,
 * a smoke test and a monitoring check use, and they are the base of the
 * verification on a real site with SiteGround + Divi. Each one answers with the
 * same source of truth as the panel: `Admin::serving_state()` for the mode,
 * `Diagnostics` for the checks, `Stats` for the numbers, `Purge` and `Preloader`
 * for the actions.
 *
 * `status` exits non-zero when the plugin is installed and not serving, which is
 * what makes `wp we-cache status || alert` a working alarm (G2.10).
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Cli {

	/**
	 * Keys `config get|set` may touch.
	 *
	 * A whitelist, not a passthrough: the runtime configuration is read by the
	 * drop-in before WordPress loads, so writing an arbitrary key there is how a
	 * CLI command turns into a bug. Sanitising the value itself stays the
	 * engine side's job, which owns those keys.
	 *
	 * @var array<string, string>
	 */
	private const CONFIG_KEYS = array(
		'ttl'                  => 'int',
		'max_bytes'            => 'int',
		'mobile_variant'       => 'bool',
		'trusted_proxy'        => 'bool',
		'ignored_query_params' => 'list',
		'bypass_cookies'       => 'list',
		'vary_cookies'         => 'list',
		'purge_proxy_url'      => 'string',
		'purge_proxy_method'   => 'string',
		'preload_sitemap'      => 'string',
		'preload_sslverify'    => 'bool',
	);

	/**
	 * Register the command with WP-CLI.
	 *
	 * Referenced through call_user_func() so the plugin loads and is analysed on
	 * a site where WP-CLI does not exist.
	 */
	public static function register(): void {
		if ( ! class_exists( '\WP_CLI' ) ) {
			return;
		}

		call_user_func( array( '\WP_CLI', 'add_command' ), 'we-cache', array( self::class, 'dispatch' ) );
	}

	/**
	 * Single entry point: `wp we-cache <subcommand>`.
	 *
	 * @param list<string>          $args       Positional arguments.
	 * @param array<string, string> $assoc_args Flags.
	 */
	public static function dispatch( array $args = array(), array $assoc_args = array() ): void {
		$subcommand = isset( $args[0] ) ? (string) $args[0] : 'status';
		$rest       = array_slice( $args, 1 );

		switch ( $subcommand ) {
			case 'status':
				self::status( $rest, $assoc_args );
				return;
			case 'enable':
				self::enable();
				return;
			case 'disable':
				self::disable();
				return;
			case 'purge':
				self::purge( $rest, $assoc_args );
				return;
			case 'preload':
				self::preload( $rest, $assoc_args );
				return;
			case 'diagnose':
				self::diagnose( $rest, $assoc_args );
				return;
			case 'config':
				self::config( $rest, $assoc_args );
				return;
		}

		self::fail( sprintf( 'Subcomando desconocido: %s. Usá status, enable, disable, purge, preload, diagnose o config.', $subcommand ) );
	}

	/**
	 * `wp we-cache status [--format=json]`
	 *
	 * @param list<string>          $args       Unused.
	 * @param array<string, string> $assoc_args Flags.
	 */
	public static function status( array $args = array(), array $assoc_args = array() ): void {
		$state   = Admin::serving_state();
		$engine  = Engine::stats();
		$stats   = Stats::summary();
		$dropin  = Dropin::status();
		$preload = Preloader::state();

		$payload = array(
			'mode'       => $state['mode'],
			'label'      => $state['label'],
			'message'    => $state['message'],
			'enabled'    => $engine['enabled'],
			'wp_cache'   => Config::is_defined(),
			'pages'      => $engine['pages'],
			'bytes'      => $engine['bytes'],
			'generation' => $engine['generation'],
			'dropin'     => array(
				'installed' => $dropin['exists'],
				'ours'      => $dropin['ours'],
				'owner'     => $dropin['owner'],
				'version'   => $dropin['revision'],
				'template'  => Dropin::template_revision(),
			),
			'counters'   => array(
				'hit'    => $stats['hit'],
				'miss'   => $stats['miss'],
				'stored' => $stats['stored'],
				'rate'   => $stats['rate'],
				'since'  => $stats['since'],
				'bypass' => $stats['bypass'],
			),
			'preload'    => array(
				'enabled' => $preload['enabled'],
				'queued'  => count( $preload['queue'] ),
				'done'    => $preload['done'],
				'failed'  => $preload['failed'],
				'blocked' => $preload['blocked'],
			),
		);

		if ( 'json' === ( $assoc_args['format'] ?? '' ) ) {
			self::line( (string) wp_json_encode( $payload ) );
			self::halt( $state['exit_code'] );

			return;
		}

		self::line( 'modo: ' . $payload['mode'] . ' (' . $payload['label'] . ')' );
		self::line( 'WP_CACHE: ' . ( $payload['wp_cache'] ? 'true' : 'false' ) );
		self::line(
			'drop-in: ' . ( $dropin['exists'] ? 'instalado' : 'no instalado' )
			. ( $dropin['ours'] ? ' (nuestro, revisión ' . $dropin['revision'] . ' de ' . $payload['dropin']['template'] . ')' : '' )
		);
		self::line( sprintf( 'páginas: %d · %.1f KB · generación %d', $engine['pages'], $engine['bytes'] / 1024, $engine['generation'] ) );
		self::line( sprintf( 'visitas: %d hit / %d miss · tasa %.1f %%', $stats['hit'], $stats['miss'], $stats['rate'] ) );
		self::line( sprintf( 'precarga: %s · %d en cola', $preload['enabled'] ? 'activa' : 'apagada', count( $preload['queue'] ) ) );
		self::line( $state['message'] );

		self::halt( $state['exit_code'] );
	}

	/**
	 * `wp we-cache enable`
	 *
	 * `Engine::enable()` is the only entry point on purpose: it is the class that
	 * writes the switch, so it is the class that repairs what it can (T10, T11) and
	 * then asks the gate. A gate asked here would judge the site before those
	 * repairs and refuse for a drop-in and a `WP_CACHE` line this command is about
	 * to fix.
	 *
	 * Success is read back from `Admin::serving_state()`, the same answer the panel
	 * and Site Health give, with no correction of its own (T15/V4, S17): the switch
	 * being on is not the cache serving. A foreign drop-in leaves the engine enabled
	 * and the cache not serving, and printing "Motor encendido: se sirve cache."
	 * there was the lie `status` used to tell (L31/V4).
	 */
	public static function enable(): void {
		$result = Engine::enable();

		if ( is_wp_error( $result ) ) {
			self::fail( $result->get_error_message() );

			return;
		}

		$state = Admin::serving_state();

		if ( 'serving' !== $state['mode'] ) {
			self::warning( sprintf( 'El motor quedó encendido, pero la cache no se está sirviendo: %s', $state['message'] ) );
			self::halt( 1 );

			return;
		}

		self::success( 'Motor encendido: se sirve cache.' );
	}

	/**
	 * `wp we-cache disable`
	 */
	public static function disable(): void {
		$result = Engine::disable();

		if ( is_wp_error( $result ) ) {
			self::fail( $result->get_error_message() );

			return;
		}

		self::success( 'Motor apagado: modo solo-log, no se sirve cache.' );
	}

	/**
	 * `wp we-cache purge [--all] [--url=<path>] [--post=<id>]`
	 *
	 * @param list<string>          $args       Unused.
	 * @param array<string, string> $assoc_args Flags.
	 */
	public static function purge( array $args = array(), array $assoc_args = array() ): void {
		if ( isset( $assoc_args['post'] ) ) {
			$post = get_post( (int) $assoc_args['post'] );

			if ( ! $post instanceof \WP_Post ) {
				self::fail( 'No existe el post ' . (int) $assoc_args['post'] . '.' );

				return;
			}

			$purged = Purge::purge_paths( Purge::paths_for_post( $post ) );
			self::success( sprintf( 'Purgado el post %d: %d archivo(s).', $post->ID, $purged ) );

			return;
		}

		if ( isset( $assoc_args['url'] ) ) {
			$parsed = wp_parse_url( (string) $assoc_args['url'], PHP_URL_PATH );
			$path   = is_string( $parsed ) && '' !== $parsed ? $parsed : '/';

			$purged = Purge::purge_paths( array( $path ) );
			self::success( sprintf( 'Purgado %s: %d archivo(s).', $path, $purged ) );

			return;
		}

		$purged = Purge::purge_all();
		self::success( sprintf( 'Cache invalidada por completo: %d archivo(s).', $purged ) );
	}

	/**
	 * `wp we-cache preload [--run] [--status] [--limit=<n>]`
	 *
	 * @param list<string>          $args       Unused.
	 * @param array<string, string> $assoc_args Flags.
	 */
	public static function preload( array $args = array(), array $assoc_args = array() ): void {
		if ( isset( $assoc_args['status'] ) || 'status' === ( $args[0] ?? '' ) ) {
			$state = Preloader::state();

			self::line( (string) wp_json_encode( $state ) );

			return;
		}

		$limit = isset( $assoc_args['limit'] ) ? max( 1, (int) $assoc_args['limit'] ) : 200;

		if ( isset( $assoc_args['run'] ) || 'run' === ( $args[0] ?? '' ) ) {
			$result = Preloader::drain( $limit );

			self::line(
				sprintf(
					'precarga: %d pedido(s), %d ok, %d fallidos, %d en cola%s',
					$result['requested'],
					$result['ok'],
					$result['failed'],
					$result['remaining'],
					$result['blocked'] ? ' · bloqueada por el firewall del hosting' : ''
				)
			);

			return;
		}

		$filled = Preloader::fill_from_sitemap();

		self::success(
			sprintf(
				'Cola de precarga: %d URL(s) desde %s. Se procesa por lotes con wp-cron; forzala con --run.',
				$filled['queued'],
				'' === $filled['source'] ? 'la home (no se encontró sitemap)' : $filled['source']
			)
		);
	}

	/**
	 * `wp we-cache diagnose [--format=json]`
	 *
	 * @param list<string>          $args       Unused.
	 * @param array<string, string> $assoc_args Flags.
	 */
	public static function diagnose( array $args = array(), array $assoc_args = array() ): void {
		$report = Diagnostics::collect();

		if ( 'json' === ( $assoc_args['format'] ?? '' ) ) {
			self::line( (string) wp_json_encode( $report ) );

			return;
		}

		self::line( sprintf( '%-46s %-14s %s', 'requisito', 'estado', 'valor' ) );

		foreach ( $report as $item ) {
			self::line( sprintf( '%-46s %-14s %s', $item['label'], $item['status'], $item['value'] ) );
		}

		self::line( sprintf( '%d requisito(s) sin cumplir.', Diagnostics::count_blocking( $report ) ) );
	}

	/**
	 * `wp we-cache config get <key>` / `wp we-cache config set <key> <value>`
	 *
	 * @param list<string>          $args       `get|set`, key, value.
	 * @param array<string, string> $assoc_args Unused.
	 */
	public static function config( array $args = array(), array $assoc_args = array() ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WP-CLI hands both arguments to every callback.
		$action = (string) ( $args[0] ?? 'get' );
		$key    = (string) ( $args[1] ?? '' );

		if ( 'get' === $action && '' === $key ) {
			$current = array();

			foreach ( array_keys( self::CONFIG_KEYS ) as $name ) {
				$current[ $name ] = RuntimeConfig::get( $name, null );
			}

			self::line( (string) wp_json_encode( $current ) );

			return;
		}

		if ( ! array_key_exists( $key, self::CONFIG_KEYS ) ) {
			self::fail( sprintf( 'Clave desconocida: %s. Permitidas: %s.', $key, implode( ', ', array_keys( self::CONFIG_KEYS ) ) ) );

			return;
		}

		if ( 'get' === $action ) {
			self::line( (string) wp_json_encode( RuntimeConfig::get( $key, null ) ) );

			return;
		}

		if ( 'set' !== $action ) {
			self::fail( 'Uso: wp we-cache config get <clave> | wp we-cache config set <clave> <valor>' );

			return;
		}

		$value = self::coerce( (string) ( $args[2] ?? '' ), self::CONFIG_KEYS[ $key ] );

		if ( ! RuntimeConfig::merge( array( $key => $value ) ) ) {
			self::fail( 'No se pudo escribir config.php.' );

			return;
		}

		self::success( sprintf( '%s = %s', $key, (string) wp_json_encode( $value ) ) );
	}

	/**
	 * Turn a command-line value into the type the key holds.
	 *
	 * @param string $raw  Raw value.
	 * @param string $type `int`, `bool`, `list` or `string`.
	 * @return mixed
	 */
	/**
	 * Turn a command-line value into the type the key holds.
	 *
	 * @param string $raw  Raw value.
	 * @param string $type `int`, `bool`, `list` or `string`.
	 * @return mixed
	 */
	private static function coerce( string $raw, string $type ) {
		switch ( $type ) {
			case 'int':
				return (int) $raw;
			case 'bool':
				return in_array( strtolower( $raw ), array( '1', 'true', 'yes', 'on', 'si', 'sí' ), true );
			case 'list':
				return array_values(
					array_filter(
						array_map( 'trim', explode( ',', $raw ) ),
						static fn( string $item ): bool => '' !== $item
					)
				);
		}

		return $raw;
	}

	/**
	 * Print a line through WP-CLI.
	 */
	private static function line( string $message ): void {
		call_user_func( array( '\WP_CLI', 'line' ), $message );
	}

	/**
	 * Print a success line through WP-CLI.
	 *
	 * @param string $message Message.
	 */
	private static function success( string $message ): void {
		call_user_func( array( '\WP_CLI', 'success' ), $message );
	}

	/**
	 * Print a warning line through WP-CLI.
	 *
	 * @param string $message Message.
	 */
	private static function warning( string $message ): void {
		call_user_func( array( '\WP_CLI', 'warning' ), $message );
	}

	/**
	 * Report a failure and stop. `WP_CLI::error()` exits with code 1.
	 */
	private static function fail( string $message ): void {
		call_user_func( array( '\WP_CLI', 'error' ), $message );
	}

	/**
	 * Exit with a code, without treating it as an error message.
	 */
	private static function halt( int $code ): void {
		if ( 0 === $code ) {
			return;
		}

		call_user_func( array( '\WP_CLI', 'halt' ), $code );
	}
}
