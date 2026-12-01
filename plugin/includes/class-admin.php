<?php
/**
 * Admin screen (G6): the one place an operator with wp-admin access alone can
 * install, verify, configure and roll back the cache.
 *
 * 0.3.0 painted a single 350-line page with three options and a `switch` that
 * always said "Operación completada". The screen now delegates everything to
 * `WeCache\Admin` (`plugin/src/Admin/`), which owns the schema of nine tabs, the
 * sanitizing, the notices and the actions — with a capability check, a nonce per
 * operation and a real result for each one. What stays here is what this class
 * always owned and the module must not know about:
 *
 * - the menu (Tools → We Cache on a site, Network Admin on a network);
 * - the persistent notices: the drop-in watchdog and the "installed but not
 *   serving" alarm, on every admin screen;
 * - the Site Health test with the same verdict;
 * - the WP_CACHE step, the export download, the assets of the screen;
 * - the storage adapter (`AdminStorage`) that maps the five groups onto
 *   `config.php` and the `we_cache_server` option.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache;

use WeCache\Admin\Actions;
use WeCache\Admin\Notices;
use WeCache\Admin\Page;
use WeCache\Admin\Schema;
use WeCache\Admin\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Admin {

	public const SLUG = Page::SLUG;

	/**
	 * `admin-post.php` action of every form on the screen. `Actions` verifies the
	 * capability, the nonce (per operation, per tab) and the confirmation field.
	 */
	public const FORM_ACTION = 'we_cache_admin';

	/** Seconds without a single decision before "enabled" counts as stalled. */
	private const STALL_SECONDS = 600;

	/**
	 * Hook the screen, the notices and the Site Health test.
	 */
	public static function boot(): void {
		if ( self::is_network_wide() ) {
			// G1.5: on a network the screen belongs to the Network Admin, because the
			// engine state is shared by every site of the network.
			add_action( 'network_admin_menu', array( self::class, 'register_page' ) );
		} else {
			add_action( 'admin_menu', array( self::class, 'register_page' ) );
		}

		add_action( 'admin_post_' . self::FORM_ACTION, array( self::class, 'handle_action' ) );

		// G2.3/G2.10: the watchdog and the "installed but not serving" alarm are
		// persistent notices on every admin screen, not one line inside our panel.
		add_action( 'admin_notices', array( self::class, 'render_notices' ) );
		add_action( 'network_admin_notices', array( self::class, 'render_notices' ) );

		// G2.10: the same answer in Site Health, so a "site looks fine" screen does
		// not hide a cache that is installed and doing nothing.
		add_filter( 'site_status_tests', array( self::class, 'register_site_health_test' ) );

		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_assets' ) );
	}

	/**
	 * The stylesheet of the screen, only on the screen.
	 *
	 * @param mixed $hook Current admin page hook.
	 */
	public static function enqueue_assets( $hook = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- The hook signature is fixed by WordPress.
		wp_enqueue_style(
			'we-cache-admin',
			plugins_url( 'assets/admin/admin.css', WE_CACHE_FILE ),
			array(),
			WE_CACHE_VERSION
		);
	}

	/**
	 * Capability that governs every action of this plugin.
	 *
	 * A site administrator never controls the network engine (S-SEC4).
	 */
	public static function capability(): string {
		return self::is_network_wide() ? 'manage_network_options' : 'manage_options';
	}

	/**
	 * Whether this install is a network, where the plugin is not supported in v1.
	 */
	public static function is_network_wide(): bool {
		return function_exists( 'is_multisite' ) && is_multisite();
	}

	/**
	 * What the panel says on a network. Empty on a single site.
	 */
	public static function network_notice(): string {
		if ( ! self::is_network_wide() ) {
			return '';
		}

		return __( 'Multisitio no soportado en v1: el motor de cache no se activa en una red. El estado (configuración, generación y páginas) es compartido por todos los sitios, así que un administrador de un sitio no puede cambiarlo.', 'we-cache' );
	}

	/**
	 * Watchdog of the installed drop-in (G2.3).
	 *
	 * Returns the admin notice text when the engine is supposed to be running but
	 * the file is gone, was taken over by another plugin, or fell behind the
	 * plugin. Empty string when there is nothing to say.
	 */
	public static function dropin_watchdog(): string {
		$status  = Dropin::status();
		$enabled = Engine::is_enabled();

		if ( ! $status['exists'] ) {
			return $enabled
				? __( 'We Cache: advanced-cache.php no está en wp-content, así que WordPress no carga el motor aunque esté encendido. Se reinstala desde Herramientas → We Cache.', 'we-cache' )
				: '';
		}

		if ( ! $status['ours'] ) {
			return $enabled
				? sprintf(
					/* translators: %s: name of the plugin that owns advanced-cache.php, or a generic "otro plugin". */
					__( 'We Cache: advanced-cache.php lo administra ahora %s, así que el motor de este plugin dejó de servir. Se puede reinstalar (reemplazándolo) desde Herramientas → We Cache.', 'we-cache' ),
					'' === $status['owner'] ? __( 'otro plugin', 'we-cache' ) : $status['owner']
				)
				: '';
		}

		if ( $status['outdated'] ) {
			return sprintf(
				/* translators: 1: revision of the installed drop-in, 2: revision the plugin ships. */
				__( 'We Cache: el drop-in instalado (revisión %1$d) quedó atrás de la del plugin (revisión %2$d). Se actualiza solo al entrar al panel; si este aviso sigue apareciendo, wp-content no es escribible.', 'we-cache' ),
				(int) $status['revision'],
				(int) Dropin::template_revision()
			);
		}

		return '';
	}

	/**
	 * Whether the engine is on and producing no decisions at all (G2.10).
	 */
	public static function is_stalled(): bool {
		$counters = Stats::read();

		if ( ! $counters['readable'] || $counters['total'] > 0 ) {
			return false;
		}

		return $counters['since'] > 0 && $counters['since'] < time() - self::STALL_SECONDS;
	}

	/**
	 * One honest answer about what the cache is doing, shared by the panel, the
	 * WP-CLI command and Site Health (G2.10, T14/S17).
	 *
	 * Serving is a conjunction, never the switch alone: `WP_CACHE` true, an
	 * `advanced-cache.php` that is this plugin's, and the engine switched on. A
	 * site missing any of them stores and serves nothing, so the honest answer is
	 * `not-serving` with the missing requirement named — the panel, the persistent
	 * notice, Site Health and `wp we-cache status` all read this one function, and
	 * none of them corrects it afterwards (L27, L29).
	 *
	 * @return array{mode: string, label: string, message: string, alarm: bool, exit_code: int}
	 */
	public static function serving_state(): array {
		$status  = Dropin::status();
		$enabled = Engine::is_enabled();

		if ( $enabled ) {
			$missing = self::missing_serving_requirements();

			if ( array() !== $missing ) {
				return self::not_serving_state( $missing );
			}

			if ( self::is_stalled() ) {
				return array(
					'mode'      => 'stalled',
					'label'     => __( 'encendido sin tráfico', 'we-cache' ),
					'message'   => __( 'El motor está encendido pero los contadores no registran ni una decisión: o no hay tráfico, o el drop-in no se está ejecutando. Revisá advanced-cache.php y WP_CACHE.', 'we-cache' ),
					'alarm'     => true,
					'exit_code' => 1,
				);
			}

			return array(
				'mode'      => 'serving',
				'label'     => __( 'sirviendo cache', 'we-cache' ),
				'message'   => __( 'El motor entrega páginas guardadas.', 'we-cache' ),
				'alarm'     => false,
				'exit_code' => 0,
			);
		}

		if ( $status['ours'] && Config::is_defined() && ! self::is_network_wide() ) {
			return array(
				'mode'      => 'log-only',
				'label'     => __( 'solo-log: no se cachea ninguna página', 'we-cache' ),
				'message'   => __( 'El plugin está instalado y el drop-in también, pero el motor está apagado: ninguna página se guarda ni se sirve desde cache.', 'we-cache' ),
				'alarm'     => true,
				'exit_code' => 1,
			);
		}

		if ( ! $status['exists'] ) {
			return array(
				'mode'      => 'not-installed',
				'label'     => __( 'drop-in no instalado', 'we-cache' ),
				'message'   => __( 'Todavía no hay advanced-cache.php: el motor no puede cargarse.', 'we-cache' ),
				'alarm'     => false,
				'exit_code' => 1,
			);
		}

		if ( ! $status['ours'] ) {
			return array(
				'mode'      => 'dropin-foreign',
				'label'     => __( 'drop-in de otro plugin', 'we-cache' ),
				'message'   => sprintf(
					/* translators: %s: name of the plugin that owns advanced-cache.php, or a generic "otro plugin". */
					__( 'advanced-cache.php lo administra %s.', 'we-cache' ),
					'' === $status['owner'] ? __( 'otro plugin', 'we-cache' ) : $status['owner']
				),
				'alarm'     => false,
				'exit_code' => 1,
			);
		}

		return array(
			'mode'      => 'no-wp-cache',
			'label'     => __( 'falta WP_CACHE', 'we-cache' ),
			'message'   => __( 'El drop-in está instalado pero wp-config.php no define WP_CACHE: WordPress nunca lo carga.', 'we-cache' ),
			'alarm'     => false,
			'exit_code' => 1,
		);
	}

	/**
	 * Requirements of a serving cache that are not met right now (T14/S17).
	 *
	 * `WP_CACHE` is read from the file as well as from the constant: a constant
	 * cannot be redefined in the request that rewrites wp-config.php (T11), so right
	 * after `wp we-cache enable` repaired the line the file says true while this
	 * request still reads false. Judging only the constant reported `not-serving`
	 * for the repair the command had just made and turned a successful `enable` into
	 * exit 1 (T15/V4); the diagnostics row reads the same per-request fact.
	 *
	 * @return list<string>
	 */
	private static function missing_serving_requirements(): array {
		$missing = array();
		$dropin  = Dropin::status();

		if ( ! Config::is_defined() && ! Config::repaired_in_this_request() ) {
			$missing[] = __( 'WP_CACHE en wp-config.php', 'we-cache' );
		}

		if ( ! $dropin['exists'] ) {
			$missing[] = __( 'el drop-in advanced-cache.php', 'we-cache' );
		} elseif ( ! $dropin['ours'] ) {
			$missing[] = sprintf(
				/* translators: %s: name of the plugin that owns advanced-cache.php, or a generic "otro plugin". */
				__( 'un drop-in propio (advanced-cache.php lo administra %s)', 'we-cache' ),
				'' !== $dropin['owner'] ? $dropin['owner'] : __( 'otro plugin', 'we-cache' )
			);
		}

		if ( ! Engine::is_enabled() ) {
			$missing[] = __( 'el motor encendido', 'we-cache' );
		}

		return $missing;
	}

	/**
	 * The state of a site that claims to be on and is not serving.
	 *
	 * @param list<string> $missing Requirements not met, in reporting order.
	 * @return array{mode: string, label: string, message: string, alarm: bool, exit_code: int}
	 */
	private static function not_serving_state( array $missing ): array {
		$list = self::join_requirements( $missing );

		return array(
			'mode'      => 'not-serving',
			'label'     => sprintf(
				/* translators: %s: list of the requirements that are not met. */
				__( 'falta %s', 'we-cache' ),
				$list
			),
			'message'   => sprintf(
				/* translators: %s: list of the requirements that are not met. */
				__( 'El motor no entrega páginas guardadas: falta %s. Se repara con `wp we-cache enable`.', 'we-cache' ),
				$list
			),
			'alarm'     => true,
			'exit_code' => 1,
		);
	}

	/**
	 * `a`, `a y b`, `a, b y c`.
	 *
	 * @param list<string> $items Requirements, in the order they are reported.
	 */
	private static function join_requirements( array $items ): string {
		$last = array_pop( $items );

		return array() === $items ? (string) $last : implode( ', ', $items ) . ' y ' . $last;
	}

	/**
	 * Print the persistent notices: the installed-but-not-serving alarm (G2.10)
	 * and the drop-in watchdog (G2.3).
	 */
	public static function render_notices(): void {
		if ( ! current_user_can( self::capability() ) ) {
			return;
		}

		$watchdog = self::dropin_watchdog();

		if ( '' !== $watchdog ) {
			printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $watchdog ) );
		}

		$state = self::serving_state();

		if ( ! $state['alarm'] ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p><strong>%1$s</strong> %2$s</p><p><a href="%3$s">%4$s</a></p></div>',
			/* translators: %s: current mode label of the cache engine. */
			esc_html( sprintf( __( 'We Cache está instalado en modo %s.', 'we-cache' ), $state['label'] ) ),
			esc_html( $state['message'] ),
			esc_url( self::page_url() ),
			esc_html__( 'Abrir el panel de We Cache', 'we-cache' )
		);
	}

	/**
	 * Site Health test with the same verdict as the panel (G2.10).
	 *
	 * @param array<string, mixed> $tests Registered tests.
	 * @return array<string, mixed>
	 */
	public static function register_site_health_test( array $tests ): array {
		$tests['direct']['we_cache_serving'] = array(
			'label' => __( 'We Cache está sirviendo cache', 'we-cache' ),
			'test'  => array( self::class, 'site_health_serving' ),
		);

		return $tests;
	}

	/**
	 * Site Health repeats the mode, not just the alarm (T15/V2, S17).
	 *
	 * Deriving the label and the status from `alarm` painted the three modes that
	 * are a real problem without being an alarm — `not-installed`, `dropin-foreign`
	 * and `no-wp-cache` — as "We Cache está sirviendo cache" with a green `good`
	 * badge (L31/V2). Only `serving` may claim to serve and be healthy; every other
	 * mode is a recommendation that says the cache is not serving.
	 *
	 * @return array<string, mixed>
	 */
	public static function site_health_serving(): array {
		$state   = self::serving_state();
		$serving = 'serving' === $state['mode'];

		return array(
			'label'       => $serving
				? __( 'We Cache está sirviendo cache', 'we-cache' )
				: __( 'We Cache no entrega páginas guardadas', 'we-cache' ),
			'status'      => $serving ? 'good' : 'recommended',
			'badge'       => array(
				'label' => __( 'Rendimiento', 'we-cache' ),
				'color' => $serving ? 'green' : 'orange',
			),
			'description' => '<p>' . esc_html( $state['message'] ) . '</p>',
			'test'        => 'we_cache_serving',
		);
	}

	/**
	 * URL of the plugin screen, for links inside notices.
	 */
	public static function page_url(): string {
		return self::is_network_wide()
			? network_admin_url( 'admin.php?page=' . self::SLUG )
			: admin_url( 'tools.php?page=' . self::SLUG );
	}

	/**
	 * Register the menu entry, in the Network Admin on a network.
	 */
	public static function register_page(): void {
		if ( self::is_network_wide() ) {
			add_menu_page(
				'We Cache',
				'We Cache',
				self::capability(),
				self::SLUG,
				array( self::class, 'render' ),
				'dashicons-performance',
				80
			);

			return;
		}

		add_management_page(
			'We Cache',
			'We Cache',
			self::capability(),
			self::SLUG,
			array( self::class, 'render' )
		);
	}

	/**
	 * Handle one submitted operation, then go back to the screen.
	 *
	 * Capability, nonce and the confirmation field are verified inside
	 * `Actions::handle()`; nothing is written, purged or replaced before that.
	 * The export is the one operation that answers with a file instead of a
	 * redirect, and it has no side effect at all.
	 */
	public static function handle_action(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read only to route; the nonce is verified below, per operation.
		$request = wp_unslash( $_REQUEST );
		$request = is_array( $request ) ? $request : array();

		$operation = isset( $request[ Actions::FIELD_OPERATION ] ) ? sanitize_key( (string) $request[ Actions::FIELD_OPERATION ] ) : '';

		if ( self::EXPORT === $operation ) {
			self::export( $request );

			return;
		}

		self::actions()->handle( $request );

		wp_safe_redirect( self::page_url() );
		exit;
	}

	/** Operation that streams the settings as a JSON file. */
	private const EXPORT = 'export_settings';

	/**
	 * Send the settings as a downloadable JSON file.
	 *
	 * @param array<string, mixed> $request Submitted values.
	 */
	private static function export( array $request ): void {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Sin permisos.', 'we-cache' ) );
		}

		$nonce = isset( $request[ Actions::FIELD_NONCE ] ) ? sanitize_text_field( (string) $request[ Actions::FIELD_NONCE ] ) : '';

		if ( ! wp_verify_nonce( $nonce, Actions::nonce_action( self::EXPORT ) ) ) {
			wp_die( esc_html__( 'La sesión expiró o el enlace no es de este panel. Recargá la página y volvé a intentarlo.', 'we-cache' ) );
		}

		$json = self::settings()->export();

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="we-cache-settings.json"' );
		header( 'Content-Length: ' . (string) strlen( $json ) );

		echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A JSON document, never HTML.

		exit;
	}

	/**
	 * Print the screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::capability() ) ) {
			return;
		}

		$page = new Page(
			self::settings(),
			new Notices(),
			self::capability(),
			self::page_url(),
			admin_url( 'admin-post.php' ),
			self::FORM_ACTION
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Which tab to paint; every form below carries its own nonce.
		$request = wp_unslash( $_GET );
		$tab     = Page::requested_tab( is_array( $request ) ? $request : array() );

		echo $page->render( $tab, self::context() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The renderer escapes every value it prints.
	}

	/**
	 * Everything the renderer needs, gathered once.
	 *
	 * `Engine::stats()`, `Stats::summary()` and `Diagnostics::collect()` are called
	 * a single time: a table of forty rows must not walk the disk forty times
	 * (G6.1).
	 *
	 * @return array<string, mixed>
	 */
	private static function context(): array {
		$stats       = Stats::summary();
		$engine      = Engine::stats();
		$status      = Dropin::status();
		$state       = self::serving_state();
		$diagnostics = Diagnostics::collect();

		// T1.2: the public log.txt of v0.1 held full URIs, including reset keys.
		Log::purge_legacy();

		return array(
			'operations'     => array_merge( array_keys( self::operations() ), Actions::BUILT_IN ),
			'export_url'     => self::export_url(),
			'network_notice' => self::network_notice(),
			'panel'          => array(
				'state'    => $state,
				'engine'   => array(
					'pages'      => (int) $engine['pages'],
					'bytes'      => (int) $engine['bytes'],
					'generation' => (int) $engine['generation'],
					'enabled'    => (bool) $engine['enabled'],
				),
				'dropin'   => $status,
				'blocking' => Diagnostics::count_blocking( $diagnostics ),
				'unknown'  => self::count_unknown( $diagnostics ),
			),
			'stats'          => $stats,
			'diagnostics'    => array_values( $diagnostics ),
			'snippets'       => self::snippets(),
			'log'            => Log::lines( (int) Page::MAX_LOG_LINES ),
			'log_note'       => Log::is_debug_enabled()
				? __( 'El registro se apaga solo a las 24 h. Nunca guarda parámetros de URL ni IPs.', 'we-cache' )
				: __( 'El registro está apagado. Los contadores de arriba no dependen de él.', 'we-cache' ),
		);
	}

	/**
	 * Server snippets for the Diagnóstico tab (G5.1/G5.2).
	 *
	 * A host that does not read `.htaccess` (nginx, ALB, CloudFront) needs these
	 * pasted by hand; the panel shows them ready to copy and never writes a server
	 * config of its own.
	 *
	 * @return list<array{label: string, note: string, code: string}>
	 */
	private static function snippets(): array {
		$snippets = array();

		$browser = Server::nginx_browser_cache();

		if ( '' !== $browser ) {
			$snippets[] = array(
				'label' => __( 'Cache del navegador para estáticos (nginx)', 'we-cache' ),
				'note'  => __( 'Va dentro del bloque server {} del sitio, antes del location / existente. Un merge manual: nginx no lee .htaccess.', 'we-cache' ),
				'code'  => $browser,
			);
		}

		$static = Server::nginx_static_html();

		if ( '' !== $static ) {
			$snippets[] = array(
				'label' => __( 'Servir el HTML sin PHP (nginx)', 'we-cache' ),
				'note'  => __( 'Los map van en http {} y el restore dentro del server {}, antes del try_files del location / existente.', 'we-cache' ),
				'code'  => $static,
			);
		}

		return $snippets;
	}

	/**
	 * Signed download URL of the settings export.
	 */
	private static function export_url(): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'                 => self::FORM_ACTION,
					Actions::FIELD_OPERATION => self::EXPORT,
				),
				admin_url( 'admin-post.php' )
			),
			Actions::nonce_action( self::EXPORT )
		);
	}

	/**
	 * The settings object of the screen, with the storage adapter injected.
	 */
	private static function settings(): Settings {
		return new Settings( new AdminStorage() );
	}

	/**
	 * The action registry of this install.
	 *
	 * Only the operations that exist on this site are offered, and each one does
	 * what its label says: the enable path asks the diagnostics gate first, and a
	 * write that fails returns a `WP_Error` instead of "Operación completada".
	 */
	private static function actions(): Actions {
		return new Actions(
			self::settings(),
			new Notices(),
			static function () {
				// G5.2: the static copies are served by the web server, so a purge that
				// only deleted `pages/` would leave yesterday's HTML answering.
				Server::purge_static();

				return Purge::purge_all();
			},
			self::capability(),
			self::operations()
		);
	}

	/**
	 * @return array<string, array{label: string, callback: callable, destructive?: bool}>
	 */
	private static function operations(): array {
		return array(
			Actions::OP_INSTALL_DROPIN => array(
				'label'    => __( 'instalar el drop-in', 'we-cache' ),
				'callback' => static function () {
					$installed = Dropin::install();

					// G5.1: the rules only make sense once the engine can run.
					if ( true === $installed ) {
						Server::sync();
					}

					return $installed;
				},
			),
			Actions::OP_REMOVE_DROPIN  => array(
				'label'       => __( 'quitar el drop-in', 'we-cache' ),
				'callback'    => static function () {
					$removed = Dropin::remove();

					Server::purge_static();
					Server::remove_rules();

					return $removed;
				},
				'destructive' => true,
			),
			Actions::OP_REPLACE_DROPIN => array(
				'label'       => __( 'reemplazar el drop-in de otro plugin', 'we-cache' ),
				'callback'    => static fn() => Dropin::install( true ),
				'destructive' => true,
			),
			Actions::OP_ENABLE         => array(
				'label'    => __( 'activar el motor', 'we-cache' ),
				// The gate is consulted before switching on (G2.7, A3); Engine::enable()
				// checks it again because WP-CLI and cron reach it without this screen.
				'callback' => static function () {
					$gate = Diagnostics::enable_gate();

					if ( null !== $gate ) {
						return $gate;
					}

					$enabled = Engine::enable();

					if ( true === $enabled ) {
						Server::sync();
					}

					return $enabled;
				},
			),
			Actions::OP_DISABLE        => array(
				'label'    => __( 'desactivar el motor', 'we-cache' ),
				'callback' => static fn() => Engine::disable(),
			),
			Actions::OP_DEBUG_ON       => array(
				'label'    => __( 'encender el registro 24 h', 'we-cache' ),
				'callback' => static fn() => Log::enable_debug()
					? true
					: new \WP_Error( 'we_cache_debug_dir', __( 'No se pudo crear el directorio del registro.', 'we-cache' ) ),
			),
			Actions::OP_DEBUG_OFF      => array(
				'label'    => __( 'apagar el registro', 'we-cache' ),
				'callback' => static fn() => Log::disable_debug()
					? true
					: new \WP_Error( 'we_cache_debug_config', __( 'No se pudo escribir config.php.', 'we-cache' ) ),
			),
		);
	}

	/**
	 * Number of rows nobody could verify. They are shown apart from the blocking
	 * ones: unknown is not a failure, but it is never an approval either (G2.6).
	 *
	 * @param array<string, array<string, string>> $report Diagnostics report.
	 */
	public static function count_unknown( array $report ): int {
		$count = 0;

		foreach ( $report as $item ) {
			if ( Diagnostics::STATUS_UNKNOWN === $item['status'] ) {
				++$count;
			}
		}

		return $count;
	}
}
