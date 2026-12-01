<?php
/**
 * Environment diagnostics.
 *
 * Reports every precondition the cache engine needs, so an operator with
 * wp-admin access alone can see exactly what is missing and how to fix it.
 * Nothing here writes to disk: it only observes.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * This class owns a small tree of files inside wp-content/cache/ and talks to it
 * with the plain filesystem functions on purpose: WP_Filesystem needs credentials
 * in wp-admin, does not exist on the paths that must keep working (the drop-in
 * booting before WordPress, cron, WP-CLI), and adds no atomicity. Every call here
 * is guarded, every write is a temporary file plus rename().
 */
// phpcs:disable WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions

final class Diagnostics {

	public const STATUS_OK      = 'ok';
	public const STATUS_WARN    = 'warn';
	public const STATUS_FAIL    = 'fail';
	public const STATUS_UNKNOWN = 'unknown';

	/** Transient that keeps the loopback check off the panel's critical path. */
	private const EXPOSURE_TRANSIENT = 'we_cache_exposure_check';

	/** Transient of the proxy probe: one loopback request, reused for a while. */
	private const PROXY_TRANSIENT = 'we_cache_proxy_check';

	/** Seconds a loopback result is reused: the check costs two HTTP requests. */
	private const EXPOSURE_TTL = 900;

	/**
	 * Which layer a cache header belongs to (T13/S16).
	 *
	 * The row has to name the layer, not only quote a header: "x-proxy-cache: HIT"
	 * tells an operator nothing about what to switch off.
	 *
	 * @var array<string, string>
	 */
	private const PROXY_LAYERS = array(
		'x-proxy-cache'     => 'SiteGround',
		'x-sg-cache'        => 'SiteGround',
		'cf-cache-status'   => 'Cloudflare',
		'x-varnish'         => 'Varnish',
		'x-litespeed-cache' => 'LiteSpeed',
		'x-fastcgi-cache'   => 'nginx/FastCGI',
		'x-cache'           => 'otra capa de cache',
	);

	/** Shared explanation of the loopback row. */
	private const EXPOSURE_HINT = 'El plugin se pide a sí mismo por HTTP los dos archivos que nunca deben entregarse: config.php y el registro de depuración. Ninguno pasa por WordPress, así que esto es lo único que dice qué sirve el hosting de verdad.';

	/**
	 * The report of this request, built once.
	 *
	 * Three callers ask for it on the same request — the panel, the enable gate and
	 * the CLI command that enables the engine — and each `collect()` walks the disk
	 * (cache tree, log files, plugin directory) and fires the loopback probes. G6.1
	 * asks for "one `Engine::stats()` per render"; the same reasoning applies here,
	 * and `wp we-cache enable` collecting twice was the visible symptom.
	 *
	 * @var array<string, array<string, string>>|null
	 */
	private static ?array $memo = null;

	/**
	 * Collect the full environment report.
	 *
	 * @return array<string, array<string, string>>
	 */
	public static function collect(): array {
		if ( null !== self::$memo ) {
			return self::$memo;
		}

		$report = array();

		$report['php'] = self::item(
			'Versión de PHP',
			PHP_VERSION,
			version_compare( PHP_VERSION, '8.0', '>=' ) ? self::STATUS_OK : self::STATUS_FAIL,
			version_compare( PHP_VERSION, '8.0', '>=' )
				? 'Compatible.'
				: 'Se necesita PHP 8.0 o superior.'
		);

		$report['wp'] = self::item(
			'Versión de WordPress',
			(string) get_bloginfo( 'version' ),
			version_compare( (string) get_bloginfo( 'version' ), '6.4', '>=' ) ? self::STATUS_OK : self::STATUS_WARN,
			'El plugin apunta a WordPress 6.4 o superior.'
		);

		$report['server'] = self::item(
			'Servidor web',
			self::server_software(),
			self::STATUS_OK,
			'Apache usa .htaccess; nginx necesita reglas en la configuración del servidor.'
		);

		// T11/S14: the constant cannot be redefined in the request that rewrites
		// wp-config.php, so right after the repair the file is true while this
		// request still reads false. Reporting `fail` there would block `wp we-cache
		// enable` for the line it just wrote, so the row says what the file says and
		// when it takes effect.
		$wp_cache_runtime   = defined( 'WP_CACHE' ) ? (bool) WP_CACHE : false;
		$wp_cache_repaired  = ! $wp_cache_runtime && Config::repaired_in_this_request();
		$wp_cache           = $wp_cache_runtime || $wp_cache_repaired;
		$report['wp_cache'] = self::item(
			'Constante WP_CACHE',
			$wp_cache_runtime
				? 'definida en true'
				: ( $wp_cache_repaired ? 'definida en true (se aplica en la próxima petición)' : ( defined( 'WP_CACHE' ) ? 'definida en false' : 'no definida' ) ),
			$wp_cache ? self::STATUS_OK : self::STATUS_FAIL,
			$wp_cache
				? 'Correcto: el drop-in de cache se puede cargar.'
				: 'Sin WP_CACHE en wp-config.php el drop-in nunca se ejecuta. Ver el bloque de instrucciones más abajo.'
		);

		$dropin           = Dropin::status();
		$report['dropin'] = self::item(
			'Drop-in advanced-cache.php',
			$dropin['exists']
				? ( $dropin['ours'] ? 'instalado por este plugin' : ( $dropin['orphan'] ? 'vacío, dejado por un plugin anterior' : 'instalado por ' . ( '' !== $dropin['owner'] ? $dropin['owner'] : 'otro plugin' ) ) )
				: 'no existe',
			$dropin['ours'] ? self::STATUS_OK : ( $dropin['orphan'] ? self::STATUS_WARN : ( $dropin['exists'] ? self::STATUS_WARN : self::STATUS_FAIL ) ),
			$dropin['ours']
				? 'Correcto.'
				: ( $dropin['orphan']
					? 'Quedó un archivo vacío al quitar el plugin anterior. Se puede reemplazar sin riesgo.'
					: ( $dropin['exists']
						? 'Otro plugin lo administra. Instalar el nuestro lo reemplazaría: hay que decidir cuál queda.'
						: 'Todavía no se instaló. Se puede instalar desde esta misma pantalla.' ) )
		);

		$report['dropin_version'] = self::dropin_version_row();
		$report['siteground']     = self::siteground_row();
		$report['proxy']          = self::proxy_row();

		$cache_dir           = WP_CONTENT_DIR . '/cache';
		$report['cache_dir'] = self::item(
			'Directorio de cache escribible',
			$cache_dir,
			wp_is_writable( $cache_dir ) ? self::STATUS_OK : self::STATUS_FAIL,
			wp_is_writable( $cache_dir )
				? 'Correcto.'
				: 'No se puede escribir en wp-content/cache. Hay que crearlo o darle permisos de escritura al usuario de PHP.'
		);

		$report['pages_writable'] = self::pages_writable_row();
		$report['disk_free']      = self::disk_free_row();

		$config_path         = defined( 'ABSPATH' ) ? ABSPATH . 'wp-config.php' : '';
		$config_writable     = '' !== $config_path && wp_is_writable( $config_path );
		$report['wp_config'] = self::item(
			'wp-config.php escribible',
			$config_writable ? 'sí' : 'no',
			$config_writable ? self::STATUS_OK : self::STATUS_WARN,
			$config_writable
				? 'El plugin podría definir WP_CACHE solo.'
				: 'No escribible: WP_CACHE tiene que agregarse a mano. Es una sola línea y el plugin muestra dónde.'
		);

		$report['object_cache'] = self::item(
			'Cache de objetos persistente',
			wp_using_ext_object_cache() ? 'activa' : 'no disponible',
			self::STATUS_OK,
			'El motor no la necesita: guarda el HTML en disco.'
		);

		$rocket              = function_exists( 'rocket_clean_domain' ) || class_exists( 'WP_Rocket\\Plugin' );
		$report['wp_rocket'] = self::item(
			'WP Rocket',
			$rocket ? 'activo' : 'no detectado',
			$rocket ? self::STATUS_WARN : self::STATUS_OK,
			$rocket
				? 'Conviven mal: los dos escriben advanced-cache.php. Terminar la migración antes de activar el motor.'
				: 'Sin conflictos de drop-in.'
		);

		$others                 = self::active_cache_plugins();
		$report['other_caches'] = self::item(
			'Otros plugins de cache de página',
			array() === $others ? 'ninguno' : implode( ', ', $others ),
			array() === $others ? self::STATUS_OK : self::STATUS_WARN,
			array() === $others
				? 'We Cache es la única capa de cache de página.'
				: 'Dos capas de cache compiten por el mismo espacio y solo una gana. Desactivá la cache de página de esos plugins para que We Cache sea la única.'
		);

		$et_cache       = WP_CONTENT_DIR . '/et-cache';
		$report['divi'] = self::item(
			'Cache estático de Divi',
			is_dir( $et_cache ) ? 'presente (et-cache)' : 'no detectado',
			self::STATUS_OK,
			'Es una capa aparte: este plugin nunca la escribe ni la borra.'
		);

		$permalinks           = (string) get_option( 'permalink_structure' );
		$report['permalinks'] = self::item(
			'Estructura de enlaces',
			'' === $permalinks ? 'simple (?p=)' : $permalinks,
			'' === $permalinks ? self::STATUS_WARN : self::STATUS_OK,
			'' === $permalinks
				? 'Con enlaces simples las URLs con parámetros son difíciles de cachear de forma segura.'
				: 'Correcto.'
		);

		$cron_disabled  = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$report['cron'] = self::item(
			'wp-cron',
			$cron_disabled ? 'desactivado (DISABLE_WP_CRON)' : 'activo',
			$cron_disabled ? self::STATUS_WARN : self::STATUS_OK,
			$cron_disabled
				? 'Con DISABLE_WP_CRON la purga sigue siendo sincrónica, pero la precarga por lotes no corre sola: hace falta un cron real del servidor o `wp we-cache preload --run`.'
				: 'La purga es sincrónica en el mismo request; la precarga usa wp-cron por lotes.'
		);

		$report['multisite'] = self::item(
			'Multisitio',
			is_multisite() ? 'sí (no soportado en v1)' : 'no',
			is_multisite() ? self::STATUS_FAIL : self::STATUS_OK,
			is_multisite()
				? Admin::network_notice()
				: 'Correcto.'
		);

		$report['environment'] = self::item(
			'Tipo de entorno',
			function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'desconocido',
			self::STATUS_OK,
			'Se informa para diagnóstico: el motor no depende de este valor para decidir si cachea.'
		);

		$report['log'] = self::item(
			'Registro de depuración',
			self::describe_log(),
			self::STATUS_OK,
			'Apagado por defecto. Mientras está encendido anota una línea por decisión, solo con la ruta y sin parámetros de URL, y se apaga solo a las 24 h. Los contadores de visitas no dependen del registro: están siempre encendidos.'
		);

		$report['divi_options'] = self::divi_row();
		$report['http2']        = self::http2_row();

		// T1.3: what is on disk under wp-content/cache/we-cache/ and whether the
		// server would hand it to a visitor.
		$report['guards']   = self::guard_row();
		$report['nginx']    = self::nginx_row();
		$report['exposure'] = self::exposure_row();

		// G5.1: did the server actually send the headers the settings promise? The
		// verdict comes from a real loopback request and never says OK when it could
		// not prove anything (a challenge, a timeout and a 403 are all `unknown`).
		$report['static_headers'] = Server::verify_row();

		// G5.2: whether the HTML is served by the web server, and why not when it is
		// configured but the mobile variant makes it impossible.
		$report['static_html'] = self::static_html_row();

		// G7/G8: the optimizers run at store time from a callable the plugin registers.
		// If it is missing, every page is stored untouched, which looks exactly like
		// "optimizations are off" from the outside.
		$report['html_pipeline'] = self::html_pipeline_row();

		self::$memo = $report;

		return $report;
	}

	/**
	 * Throw away the report of this request, so the next `collect()` observes again.
	 *
	 * Needed after an action that changes what the checks see (installing the
	 * drop-in, turning the engine on): the panel then shows the state it just
	 * produced instead of the one it started with.
	 */
	public static function forget_memo(): void {
		self::$memo = null;
	}

	/**
	 * Whether the HTML is served without PHP (G5.2).
	 *
	 * @return array<string, string>
	 */
	private static function static_html_row(): array {
		$static = Server::static_settings();

		if ( ! $static->enabled() ) {
			return self::item(
				'Servir el HTML sin PHP',
				'desactivado',
				self::STATUS_OK,
				'El HTML lo entrega el motor desde PHP. Activarlo baja el tiempo de respuesta, pero el servidor responde antes que WordPress: hay que verificarlo después de activarlo.'
			);
		}

		if ( ! $static->serveable() ) {
			return self::item(
				'Servir el HTML sin PHP',
				'no se instala: cache móvil activa',
				self::STATUS_WARN,
				'Con cache separada para móviles el servidor no puede elegir la variante correcta: esta opción queda inactiva y las páginas las sirve el motor (más lento, pero correcto).'
			);
		}

		if ( ! Server::supports_htaccess() ) {
			return self::item(
				'Servir el HTML sin PHP',
				'reglas en nginx (sin .htaccess)',
				self::STATUS_UNKNOWN,
				'Tu servidor no lee .htaccess: pegá el snippet de la pestaña Diagnóstico en la configuración de nginx y volvé a verificar. Esto no cuenta como verificado.'
			);
		}

		$block = \WeCache\Server\Rules::static_html( $static, Server::sites(), Server::bypass(), Server::base_path() );
		$path  = Server::htaccess_path();
		$text  = is_file( $path ) ? (string) @file_get_contents( $path ) : '';

		if ( null === $block ) {
			return self::item(
				'Servir el HTML sin PHP',
				'sin reglas generables',
				self::STATUS_FAIL,
				'La configuración no alcanza para generar reglas seguras (algún dominio de la lista no es válido). Revisá los dominios propios adicionales.'
			);
		}

		$installed = \WeCache\Server\Htaccess::has_block( $text, \WeCache\Server\Rules::STATIC_HTML );

		return self::item(
			'Servir el HTML sin PHP',
			$installed ? 'reglas instaladas' : 'reglas no instaladas',
			$installed ? self::STATUS_OK : self::STATUS_FAIL,
			$installed
				? 'El bloque marcado de We Cache está en .htaccess y las copias se sirven sin PHP. Un Host ajeno no matchea ninguna regla y sigue a WordPress.'
				: 'El bloque marcado no está en .htaccess: el servidor no sirve ninguna copia estática. Volvé a guardar los ajustes del servidor o revisá si .htaccess existe y es escribible.'
		);
	}

	/**
	 * Whether the store-time HTML pipeline is registered (G7/G8).
	 *
	 * @return array<string, string>
	 */
	private static function html_pipeline_row(): array {
		if ( ! Html::is_registered() ) {
			return self::item(
				'Optimización al guardar',
				'no registrada en este request',
				self::STATUS_WARN,
				'El pipeline que minifica, retrasa JS y ajusta imágenes se registra en cada request. Si esta fila dice esto también en el frontend, las páginas se guardan sin optimizar.'
			);
		}

		return self::item(
			'Optimización al guardar',
			Html::is_active() ? 'activa' : 'sin optimizaciones activas',
			self::STATUS_OK,
			'Se aplica una sola vez, al guardar la página, y nunca al servirla: la variante móvil necesita otro HTML guardado.'
		);
	}

	/**
	 * Count of checks that are not OK.
	 *
	 * Only `fail` blocks: `unknown` is a check nobody could verify (an antibot
	 * challenge, an unreachable site), and counting it as approved would be the
	 * false OK this class exists to remove (G2.6).
	 *
	 * @param array<string, array<string, string>> $report Diagnostics report.
	 */
	public static function count_blocking( array $report ): int {
		$count = 0;
		foreach ( $report as $item ) {
			if ( self::STATUS_FAIL === $item['status'] ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Whether a probe response handed the file contents over.
	 *
	 * Kept as a boolean for the callers that only care about the leak; the
	 * three-state answer is `verdict()`.
	 */
	public static function is_leaked( int $status, string $body ): bool {
		return self::STATUS_FAIL === self::verdict( $status, $body );
	}

	/**
	 * What a loopback response actually proves (G2.6).
	 *
	 * - 200 with a body: the file is downloadable, so it leaked.
	 * - 200 with no body, 401/403/404, an empty file: blocked.
	 * - 202 (SiteGround's antibot), 429, 5xx, a challenge page or no answer at
	 *   all: nobody verified anything. `unknown`, never `ok`.
	 */
	public static function verdict( int $status, string $body ): string {
		if ( self::looks_like_challenge( $body ) ) {
			return self::STATUS_UNKNOWN;
		}

		if ( 200 === $status ) {
			return '' === trim( $body ) ? self::STATUS_OK : self::STATUS_FAIL;
		}

		if ( in_array( $status, array( 401, 403, 404, 410 ), true ) ) {
			return self::STATUS_OK;
		}

		// A redirect away from the file is not a download of it.
		if ( $status >= 300 && $status < 400 ) {
			return self::STATUS_OK;
		}

		return self::STATUS_UNKNOWN;
	}

	/**
	 * Whether a body is an antibot challenge instead of the file we asked for.
	 */
	public static function looks_like_challenge( string $body ): bool {
		return 1 === preg_match( '/sgcaptcha|captcha|just a moment|cf-challenge|challenge-platform/i', $body );
	}

	/**
	 * Gate for turning the engine on (G2.7, A3, M11).
	 *
	 * The panel hides the button and the CLI refuses, but both ask this method:
	 * one source of truth, and the reason is always the same handful of rows.
	 *
	 * @param array<string, array<string, string>>|null $report Report to judge, or a fresh one.
	 */
	public static function enable_gate( ?array $report = null ): ?\WP_Error {
		$report   = null === $report ? self::collect() : $report;
		$blocking = self::blocking_labels( $report );

		if ( array() === $blocking ) {
			return null;
		}

		return new \WP_Error(
			'we_cache_blocking_diagnostics',
			sprintf(
				'No se puede activar el motor: %d requisito(s) sin cumplir (%s). Resolvelos desde el panel de We Cache; cada fila dice qué hacer.',
				count( $blocking ),
				implode( '; ', array_slice( $blocking, 0, 3 ) )
			)
		);
	}

	/**
	 * Labels of the rows that block the engine.
	 *
	 * @param array<string, array<string, string>> $report Diagnostics report.
	 * @return list<string>
	 */
	public static function blocking_labels( array $report ): array {
		$labels = array();

		foreach ( $report as $item ) {
			if ( self::STATUS_FAIL === $item['status'] ) {
				$labels[] = $item['label'] . ': ' . $item['value'];
			}
		}

		return $labels;
	}

	/**
	 * Guard files of every cache directory (T1.3).
	 *
	 * @return array<string, string>
	 */
	private static function guard_row(): array {
		$root    = Engine::root();
		$missing = Guard::missing( $root );

		if ( array() === $missing ) {
			return self::item(
				'Archivos de bloqueo en la carpeta de cache',
				'index.php + .htaccess en todas las carpetas',
				self::STATUS_OK,
				'Apache lee ese .htaccess y niega el acceso directo; una petición a una carpeta ejecuta index.php en vez de listar los archivos.'
			);
		}

		// The root and the private directory hold the configuration and the log:
		// a missing guard there is a real exposure, not a cosmetic gap.
		$exposed = in_array( $root, $missing, true ) || in_array( $root . '/private', $missing, true );
		$shown   = array();

		foreach ( array_slice( $missing, 0, 3 ) as $dir ) {
			$relative = str_replace( $root, '', $dir );

			$shown[] = '' === $relative ? '/' : $relative;
		}

		return self::item(
			'Archivos de bloqueo en la carpeta de cache',
			sprintf( 'faltan %d: %s', count( $missing ), implode( ', ', $shown ) ),
			$exposed ? self::STATUS_FAIL : self::STATUS_WARN,
			$exposed
				? 'La raíz de la cache o su carpeta privada no tienen index.php y .htaccess: cualquiera puede pedir esos archivos. Se vuelven a escribir al activar el motor, guardar una página o escribir la configuración.'
				: 'Falta el bloqueo en carpetas de páginas guardadas antes de esta versión. Se escribe solo la próxima vez que se guarde una página en cada carpeta.'
		);
	}

	/**
	 * nginx ignores .htaccess, so the rule has to be shown to the operator
	 * (T1.3). The snippet is a single line because the table prints one value.
	 *
	 * @return array<string, string>
	 */
	private static function nginx_row(): array {
		$nginx = str_contains( strtolower( self::server_software() ), 'nginx' );

		return self::item(
			'Reglas para nginx (si el servidor no es Apache)',
			Guard::nginx_snippet(),
			$nginx ? self::STATUS_WARN : self::STATUS_OK,
			$nginx
				? 'Este servidor es nginx e ignora .htaccess: pegá ese bloque dentro del server { } del sitio y recargá nginx. Hasta entonces los archivos de la cache solo están protegidos porque PHP no imprime su contenido.'
				: 'Apache y LiteSpeed leen el .htaccess que el plugin escribe en cada carpeta, así que este bloque no hace falta. Guardalo para el día que el sitio pase a nginx.'
		);
	}

	/**
	 * Ask the server itself for the files that must never be readable (T1.3).
	 *
	 * Cost control: the result is cached for fifteen minutes, and the first
	 * failed connection ends the probe list, so a site that cannot reach itself
	 * pays for one request per window instead of one per row render. Nothing
	 * here can fatal: a WP_Error degrades the row to a warning.
	 *
	 * @return array<string, string>
	 */
	private static function exposure_row(): array {
		$cached = get_transient( self::EXPOSURE_TRANSIENT );
		$result = is_array( $cached ) && isset( $cached['status'], $cached['value'] )
			? array(
				'status' => (string) $cached['status'],
				'value'  => (string) $cached['value'],
			)
			: self::probe_sensitive_urls();

		if ( ! is_array( $cached ) ) {
			set_transient( self::EXPOSURE_TRANSIENT, $result, self::EXPOSURE_TTL );
		}

		return self::item(
			'Acceso HTTP a config.php y al registro',
			$result['value'],
			$result['status'],
			self::EXPOSURE_HINT
		);
	}

	/**
	 * @return array{status: string, value: string}
	 */
	private static function probe_sensitive_urls(): array {
		$targets = self::sensitive_urls();

		if ( array() === $targets ) {
			return array(
				'status' => self::STATUS_OK,
				'value'  => 'todavía no hay archivos sensibles en disco',
			);
		}

		$checked = array();
		$leaked  = array();
		$unknown = array();

		foreach ( $targets as $target ) {
			$response = self::probe( $target['url'] );

			if ( ! is_array( $response ) ) {
				// The site cannot reach itself. That proves nothing about the file, so
				// it is `unknown`: reporting it as protected is the false OK of T6.5.
				if ( array() === $checked ) {
					return array(
						'status' => self::STATUS_UNKNOWN,
						'value'  => 'no se pudo comprobar desde el servidor: la petición de prueba falló',
					);
				}

				$unknown[] = $target['label'];
				continue;
			}

			$checked[] = $target['label'];

			$status  = (int) wp_remote_retrieve_response_code( $response );
			$body    = (string) wp_remote_retrieve_body( $response );
			$verdict = self::verdict( $status, $body );

			if ( self::STATUS_FAIL === $verdict ) {
				$leaked[] = $target['label'];
				continue;
			}

			if ( self::STATUS_UNKNOWN === $verdict ) {
				$unknown[] = $target['label'] . ' (HTTP ' . $status . ')';
			}
		}

		if ( array() !== $leaked ) {
			return array(
				'status' => self::STATUS_FAIL,
				'value'  => 'expuestos: ' . implode( ', ', $leaked ),
			);
		}

		if ( array() !== $unknown ) {
			return array(
				'status' => self::STATUS_UNKNOWN,
				'value'  => 'no verificable: ' . implode( ', ', $unknown ),
			);
		}

		return array(
			'status' => self::STATUS_OK,
			'value'  => 'sin contenido: ' . implode( ', ', $checked ),
		);
	}

	/**
	 * What SiteGround Optimizer is doing to the drop-in and to the page cache
	 * (G2.3, A8). Its options are read, never written (D9).
	 *
	 * @return array<string, string>
	 */
	private static function siteground_row(): array {
		$file_cache = (int) get_option( 'siteground_optimizer_file_caching', 0 );
		$dynamic    = (int) get_option( 'siteground_optimizer_enable_cache', 0 );
		$value      = sprintf( 'file cache: %s · cache dinámica: %s', 1 === $file_cache ? 'activa' : 'inactiva', 1 === $dynamic ? 'activa' : 'inactiva' );
		$recommend  = ' No hace falta desactivar SG Optimizer: alcanza con apagar su file cache, que es el que toma advanced-cache.php.';

		if ( 1 === $file_cache ) {
			return self::item(
				'SiteGround Optimizer',
				$value,
				self::STATUS_FAIL,
				'SG Optimizer va a reemplazar advanced-cache.php y el motor deja de servir. Desactivá “File Cache” en SG Optimizer (el plugin no cambia ninguna opción suya).'
			);
		}

		return self::item(
			'SiteGround Optimizer',
			$value,
			self::STATUS_OK,
			'El file cache de SG Optimizer está apagado, así que no compite por el drop-in.' . $recommend
		);
	}

	/**
	 * Installed drop-in revision against the template shipped by the plugin
	 * (G2.1/G2.6). The plugin reinstalls automatically on an admin request, so a
	 * failure here means the file is not writable.
	 *
	 * @return array<string, string>
	 */
	private static function dropin_version_row(): array {
		$installed = Dropin::installed_revision();
		$template  = Dropin::template_revision();
		$status    = Dropin::status();
		$value     = sprintf( 'instalado: %d · plugin: %d', $installed, $template );

		if ( ! $status['exists'] ) {
			return self::item( 'Versión del drop-in', 'no instalado', self::STATUS_WARN, 'Todavía no hay drop-in: se instala desde esta pantalla.' );
		}

		if ( ! $status['ours'] ) {
			return self::item( 'Versión del drop-in', $value, self::STATUS_UNKNOWN, 'El drop-in actual no es de este plugin, así que su versión no dice nada del motor de We Cache.' );
		}

		if ( $template > $installed ) {
			return self::item(
				'Versión del drop-in',
				$value,
				self::STATUS_FAIL,
				'El drop-in instalado quedó atrás y WordPress sigue cargando el viejo. Se reinstala solo al entrar al panel; si no cambia, wp-content no es escribible.'
			);
		}

		return self::item( 'Versión del drop-in', $value, self::STATUS_OK, 'El motor instalado es el que trae esta versión del plugin.' );
	}

	/**
	 * Whether a cache sits in front of the site (G2.5, Q1).
	 *
	 * It matters because a proxy that keeps our HTML serves pages a local purge
	 * cannot delete. The probe is a single loopback request with its own
	 * transient; a challenge or a failed request is `unknown`, never `ok`.
	 *
	 * @return array<string, string>
	 */
	private static function proxy_row(): array {
		$label  = 'Cache de hosting o proxy delante del sitio';
		$cached = get_transient( self::PROXY_TRANSIENT );

		if ( ! is_array( $cached ) || ! isset( $cached['status'], $cached['value'] ) ) {
			$cached = self::probe_proxy();

			set_transient( self::PROXY_TRANSIENT, $cached, self::EXPOSURE_TTL );
		}

		$status = (string) $cached['status'];
		$value  = (string) $cached['value'];

		$hints = array(
			self::STATUS_OK      => 'La respuesta no trae cabeceras de proxy: el HTML que se sirve es el que escribe este plugin.',
			self::STATUS_WARN    => 'Hay una capa delante del sitio. Sus purgas se avisan desde este plugin cuando la capa es SiteGround Optimizer o cuando configurás “Enviar PURGE a”.',
			self::STATUS_UNKNOWN => 'No se pudo comprobar si hay un proxy delante. No se cuenta como aprobado.',
		);

		return self::item( $label, $value, $status, $hints[ $status ] ?? '' );
	}

	/**
	 * @return array{status: string, value: string}
	 */
	private static function probe_proxy(): array {
		$response = self::probe( home_url( '/' ) );

		// T13/S16: no answer at all is the only thing this row cannot judge.
		if ( ! is_array( $response ) ) {
			return array(
				'status' => self::STATUS_UNKNOWN,
				'value'  => 'no se pudo comprobar desde el servidor',
			);
		}

		$status  = (int) wp_remote_retrieve_response_code( $response );
		$body    = (string) wp_remote_retrieve_body( $response );
		$headers = Response::headers( $response );
		$found   = array();
		$layers  = array();

		foreach ( self::PROXY_LAYERS as $name => $layer ) {
			if ( ! isset( $headers[ $name ] ) || '' === (string) $headers[ $name ] ) {
				continue;
			}

			$found[]          = $name . ': ' . (string) $headers[ $name ];
			$layers[ $layer ] = true;
		}

		// The headers decide, before the body does: the challenge that hid this
		// defect (L27) already carried `x-proxy-cache: HIT`. A warning, never a
		// failure: the plugin cannot remove a hosting cache, and blocking `enable`
		// for a layer it does not own is the refusal T10/T11 just removed.
		if ( array() !== $found ) {
			return array(
				'status' => self::STATUS_WARN,
				'value'  => implode( ' · ', array_keys( $layers ) ) . ': ' . implode( ' · ', array_slice( $found, 0, 3 ) ),
			);
		}

		if ( self::looks_like_challenge( $body ) || in_array( $status, array( 202, 429 ), true ) ) {
			return array(
				'status' => self::STATUS_OK,
				'value'  => 'sin cabeceras de proxy (el hosting respondió un desafío HTTP ' . $status . ')',
			);
		}

		return array(
			'status' => self::STATUS_OK,
			'value'  => 'sin cabeceras de proxy',
		);
	}

	/**
	 * Whether pages/ can be written right now (G2.6).
	 *
	 * @return array<string, string>
	 */
	private static function pages_writable_row(): array {
		$dir = Engine::root() . '/pages';

		if ( ! is_dir( $dir ) ) {
			return self::item( 'Escritura de páginas en disco', 'todavía no hay carpeta de páginas', self::STATUS_WARN, 'Se crea al activar el motor o al guardar la primera página.' );
		}

		return self::item(
			'Escritura de páginas en disco',
			wp_is_writable( $dir ) ? 'escribible' : 'sin permiso de escritura',
			wp_is_writable( $dir ) ? self::STATUS_OK : self::STATUS_FAIL,
			wp_is_writable( $dir ) ? 'Correcto.' : 'El motor no va a poder guardar ninguna página en pages/.'
		);
	}

	/**
	 * Free space where the cache is written (G2.6).
	 *
	 * @return array<string, string>
	 */
	private static function disk_free_row(): array {
		$free   = function_exists( 'disk_free_space' ) ? @disk_free_space( WP_CONTENT_DIR ) : false;
		$value  = is_float( $free ) ? self::format_bytes( (int) $free ) : 'desconocido';
		$status = self::STATUS_UNKNOWN;

		if ( is_float( $free ) ) {
			$status = $free > 104857600 ? self::STATUS_OK : self::STATUS_WARN;
		}

		return self::item(
			'Espacio libre en disco',
			$value,
			$status,
			is_float( $free ) && self::STATUS_OK === $status
				? 'Alcanza para el tope de cache configurado.'
				: 'No se pudo leer el espacio libre o queda menos de 100 MB: el motor deja de guardar cuando el tope se llena.'
		);
	}

	/**
	 * Divi options worth knowing about, read only (D9, G2.6).
	 *
	 * @return array<string, string>
	 */
	private static function divi_row(): array {
		// Divi keeps its settings in one option that is an array. Casting it to string
		// to ask "is Divi configured?" printed `Array to string conversion` on every
		// `wp we-cache diagnose` and every activation on a site with Divi, so the
		// option is read once and inspected as what it is.
		$option = function_exists( 'get_option' ) ? get_option( 'et_divi', array() ) : array();
		$known  = is_array( $option ) ? $option : array();

		$configured = array() !== $known || ( is_string( $option ) && '' !== $option );

		$static = isset( $known['et_pb_static_css_file'] ) && is_scalar( $known['et_pb_static_css_file'] )
			? (string) $known['et_pb_static_css_file']
			: 'desconocido';

		return self::item(
			'Divi: CSS estático y crítico',
			sprintf( 'et_pb_static_css_file: %s', $configured ? $static : 'no configurado' ),
			self::STATUS_WARN,
			'Se leen para no duplicar el trabajo de Divi: si Divi ya genera su CSS crítico, el modo de CSS asíncrono “todo salvo crítico” es redundante. El plugin nunca cambia una opción del tema.'
		);
	}

	/**
	 * Protocol of the loopback response: HTTP/2 is part of what PageSpeed expects
	 * (G2.6).
	 *
	 * @return array<string, string>
	 */
	private static function http2_row(): array {
		$protocol = isset( $_SERVER['SERVER_PROTOCOL'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['SERVER_PROTOCOL'] ) ) : '';

		return self::item(
			'Protocolo HTTP del sitio',
			'' === $protocol ? 'desconocido' : $protocol,
			'' === $protocol ? self::STATUS_UNKNOWN : ( 'HTTP/2' === $protocol || 'HTTP/3' === $protocol ? self::STATUS_OK : self::STATUS_WARN ),
			'HTTP/2 o HTTP/3 reducen el costo de cada archivo. El valor viene del propio servidor, no se prueba por red.'
		);
	}


	/**
	 * URLs of the files that must never answer with content.
	 *
	 * @return list<array{label: string, url: string}>
	 */
	private static function sensitive_urls(): array {
		$targets = array();
		$base    = content_url( 'cache/we-cache/' );

		if ( is_file( RuntimeConfig::file() ) ) {
			$targets[] = array(
				'label' => 'config.php',
				'url'   => $base . 'config.php',
			);
		}

		$log = Log::path();

		if ( '' !== $log && is_file( $log ) ) {
			$targets[] = array(
				'label' => basename( $log ),
				'url'   => $base . 'private/' . basename( $log ),
			);
		}

		return $targets;
	}

	/**
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function probe( string $url ) {
		return wp_remote_get(
			$url,
			array(
				'timeout'     => 3,
				'redirection' => 0,
				'user-agent'  => 'We Cache diagnostics',
			)
		);
	}

	/**
	 * Server software as reported by PHP, sanitized for display.
	 */
	private static function server_software(): string {
		return isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['SERVER_SOFTWARE'] ) ) : 'desconocido';
	}

	/**
	 * Human-readable state of the temporary debug log.
	 */
	private static function describe_log(): string {
		$until = Log::debug_until();

		if ( $until > time() ) {
			return sprintf( 'encendido hasta %s', wp_date( 'd/m/Y H:i', $until ) );
		}

		$bytes = 0;

		foreach ( Log::existing_files() as $file ) {
			$bytes += (int) filesize( $file );
		}

		return $bytes > 0 ? 'apagado · ' . self::format_bytes( $bytes ) . ' guardados' : 'apagado';
	}

	/**
	 * Page-cache plugins that would compete for advanced-cache.php or for the
	 * request before PHP runs. Named generically so the plugin behaves the same
	 * on any site it is installed on.
	 *
	 * @return list<string>
	 */
	private static function active_cache_plugins(): array {
		$known = array(
			'Speed Optimizer (SiteGround)' => function_exists( 'sg_cachepress_purge_cache' ) || class_exists( 'SG_CachePress_Supercacher' ),
			'LiteSpeed Cache'              => defined( 'LSCWP_V' ) || class_exists( 'LiteSpeed\\Core' ),
			'W3 Total Cache'               => defined( 'W3TC' ),
			'WP Super Cache'               => function_exists( 'wp_cache_clean_cache' ) || defined( 'WPCACHEHOME' ),
			'WP Fastest Cache'             => class_exists( 'WpFastestCache' ),
			'Comet Cache'                  => class_exists( 'comet_cache' ),
			'Cache Enabler'                => class_exists( 'Cache_Enabler' ),
			'Autoptimize'                  => defined( 'AUTOPTIMIZE_PLUGIN_VERSION' ) || class_exists( 'autoptimizeCache' ),
			'Perfmatters'                  => defined( 'PERFMATTERS_VERSION' ),
			'Asset CleanUp'                => defined( 'WPACU_PLUGIN_VERSION' ) || defined( 'WPACU_PLUGIN_ID' ),
		);

		$active = array();

		foreach ( $known as $label => $detected ) {
			if ( $detected ) {
				$active[] = $label;
			}
		}

		return $active;
	}

	/**
	 * @return array<string, string>
	 */
	private static function item( string $label, string $value, string $status, string $hint ): array {
		return array(
			'label'  => $label,
			'value'  => $value,
			'status' => $status,
			'hint'   => $hint,
		);
	}

	/**
	 * Bytes as a short human string.
	 *
	 * @param int $bytes Size in bytes.
	 */
	private static function format_bytes( int $bytes ): string {
		if ( $bytes >= 1048576 ) {
			return number_format_i18n( $bytes / 1048576, 2 ) . ' MB';
		}
		if ( $bytes >= 1024 ) {
			return number_format_i18n( $bytes / 1024, 1 ) . ' KB';
		}

		return $bytes . ' B';
	}
}
