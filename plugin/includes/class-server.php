<?php
/**
 * Server-side rules: browser cache for static files (G5.1) and serving the HTML
 * without PHP (G5.2).
 *
 * The rules themselves live in `plugin/src/Server/` — pure generators, a marked
 * block writer with backup, a static copy writer with a host allow-list and a
 * verifier that never says OK when it could not prove anything. This class is the
 * wiring: where the configuration lives, when the blocks are written or removed,
 * which loopback probe feeds the diagnostics row and how the engine hands over a
 * page to be stored as a static copy.
 *
 * Three rules govern everything here:
 *
 * 1. A host that does not read `.htaccess` (nginx, ALB, CloudFront) never gets a
 *    file written: it gets the snippet to paste, and the diagnostics row.
 * 2. `.htaccess` is never created by the plugin. WordPress creates it; a missing
 *    file is `missing-file` and the panel says so.
 * 3. Serving HTML without PHP is opt-in and refuses to run with the mobile
 *    variant on: `.htaccess` cannot choose between two stored documents.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache;

use WeCache\Server\BypassPolicy;
use WeCache\Server\HeaderVerifier;
use WeCache\Server\Host;
use WeCache\Server\Htaccess;
use WeCache\Server\Nginx;
use WeCache\Server\Outcome;
use WeCache\Server\Rules;
use WeCache\Server\Settings as ServerSettings;
use WeCache\Server\StaticSettings;
use WeCache\Server\StaticStore;
use WeCache\Server\Verdict;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * Writes `.htaccess` and the static tree inside wp-content/cache/: the same
 * reason as every other class that owns that tree — WP_Filesystem needs
 * credentials and adds no atomicity, and the write has to work from cron and
 * WP-CLI too. Every write is a temporary file plus rename(), inside `src/Server`.
 */
// phpcs:disable WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions

final class Server {

	/**
	 * Global the engine calls when it stored a page (G5.2). Same contract shape as
	 * the HTML pipeline: the drop-in never loads a plugin class.
	 */
	public const WRITER_GLOBAL = 'we_cache_static_writer';

	/** Transient of the header verification probe, so the panel is not slowed down. */
	public const VERIFY_TRANSIENT = 'we_cache_header_check';

	/** Seconds a loopback verdict is reused. */
	private const VERIFY_TTL = 900;

	/** How deep the uploads walk goes: `uploads/<year>/<month>/file` is depth 2. */
	private const PROBE_MAX_DEPTH = 3;

	/** Directory entries read per directory while looking for a probe image. */
	private const PROBE_MAX_ENTRIES = 500;

	/** Subdirectories visited per level while looking for a probe image. */
	private const PROBE_MAX_DIRECTORIES = 24;

	/**
	 * Raw option, sanitised on read and on write.
	 *
	 * @return array<string, mixed>
	 */
	public static function raw(): array {
		$stored = function_exists( 'get_option' ) ? get_option( ServerSettings::OPTION, array() ) : array();

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Sanitised settings of G5.1.
	 */
	public static function settings(): ServerSettings {
		$stored = self::raw();
		$raw    = $stored['browser_cache'] ?? array();

		return ServerSettings::from_array( is_array( $raw ) ? $raw : array() );
	}

	/**
	 * Sanitised settings of G5.2.
	 */
	public static function static_settings(): StaticSettings {
		$raw = self::raw()[ StaticSettings::KEY ] ?? array();

		// Derived, not stored (F4): while the page cache is keyed by a cookie value,
		// one file per URL cannot represent every variant, so G5.2 must stay unable to
		// serve at all -- `serveable()` refuses, and the generators return null.
		$vary = RuntimeConfig::get( 'vary_cookies', array() );

		if ( is_array( $vary ) && array() !== $vary ) {
			$raw['vary_cookies'] = $vary;
		}

		return StaticSettings::from_array( is_array( $raw ) ? $raw : array() );
	}

	/**
	 * Whether the static copies are actually being written.
	 *
	 * `serveable()` already says "no" when the mobile variant is on: one file per
	 * request variant cannot be chosen by `.htaccess`, so the engine keeps serving
	 * PHP (exactly like WP Rocket does).
	 */
	public static function static_enabled(): bool {
		return self::static_settings()->serveable();
	}

	/**
	 * Whether the server under this request reads `.htaccess`.
	 *
	 * `SERVER_SOFTWARE` is the answer whenever there is one. Under WP-CLI, cron and
	 * any SAPI that does not set it, the only evidence available is the file
	 * itself: an existing `.htaccess` means this site already uses one, and
	 * installing into it is idempotent and never creates it. Without the file the
	 * answer is "no" — nginx, ALB and CloudFront never get one written.
	 */
	public static function supports_htaccess(): bool {
		$software = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['SERVER_SOFTWARE'] ) ) : '';

		if ( '' === trim( $software ) ) {
			return is_file( self::htaccess_path() );
		}

		return Htaccess::supports( $software );
	}

	/**
	 * Absolute path of the site's `.htaccess`.
	 */
	public static function htaccess_path(): string {
		return rtrim( str_replace( '\\', '/', (string) ABSPATH ), '/' ) . '/.htaccess';
	}

	/**
	 * Directory the backup of the previous `.htaccess` goes to: the private tree the
	 * guard already denies.
	 *
	 * Created on demand: replacing a block requires a backup, and the first save can
	 * happen before anything else created the cache tree. Without it the outcome is
	 * `backup-failed` and nothing is written — which is the correct, safe failure, so
	 * the directory is created first and the file is never touched half way.
	 */
	public static function private_dir(): string {
		$dir = Engine::root() . '/private';

		if ( ! is_dir( $dir ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir, WordPress.PHP.NoSilencedErrors.Discouraged
			@mkdir( $dir, 0700, true );
		}

		if ( is_dir( $dir ) ) {
			Guard::ensure( $dir );
		}

		return $dir;
	}

	/**
	 * Absolute path of the static tree.
	 */
	public static function static_dir(): string {
		return Engine::root() . '/' . StaticStore::DIRECTORY;
	}

	/**
	 * Public base path of the static tree, as the rules must match it.
	 */
	public static function base_path(): string {
		$path = (string) wp_parse_url( content_url( 'cache/we-cache/' . StaticStore::DIRECTORY ), PHP_URL_PATH );
		$path = '/' . trim( $path, '/' );

		return Rules::is_safe_base_path( $path ) ? $path : Rules::DEFAULT_BASE_PATH;
	}

	/**
	 * Domains the static rules may serve, as `alias => canonical host`.
	 *
	 * Aliases come from `home_url()` and `site_url()`, plus the extra hosts the
	 * operator configured for the engine. The value is always the canonical host the
	 * engine keys pages by. A single invalid entry returns an empty map and no block
	 * is generated: a rule written "half way" is worse than no rule.
	 *
	 * @return array<string, string>
	 */
	public static function sites(): array {
		$hosts = array();

		foreach ( array( home_url(), site_url() ) as $url ) {
			$host = Host::normalize( (string) wp_parse_url( $url, PHP_URL_HOST ) );

			if ( null !== $host ) {
				$hosts[ $host ] = $host;
			}
		}

		$extra = RuntimeConfig::get( 'hosts_extra', array() );

		foreach ( is_array( $extra ) ? $extra : array() as $candidate ) {
			$host = Host::normalize( (string) $candidate );

			if ( null === $host ) {
				return array();
			}

			$canonical = self::canonical_of( $host );

			if ( null === $canonical ) {
				return array();
			}

			$hosts[ $host ] = $canonical;
		}

		foreach ( array_keys( $hosts ) as $alias ) {
			if ( ! Host::is_canonical( (string) $alias ) ) {
				return array();
			}
		}

		return $hosts;
	}

	/**
	 * Canonical host for an alias: the first configured host it belongs to, or
	 * itself when it is the only one.
	 *
	 * @param string $host Normalised host.
	 */
	private static function canonical_of( string $host ): ?string {
		$own = Host::normalize( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

		if ( null !== $own ) {
			return $own;
		}

		return Host::is_canonical( $host ) ? $host : null;
	}

	/**
	 * The bypass list the static rules mirror: the engine's own lists when they are
	 * wider than the defaults.
	 */
	public static function bypass(): BypassPolicy {
		$policy   = BypassPolicy::defaults();
		$cookies  = RuntimeConfig::get( 'bypass_cookies', array() );
		$excluded = Paths::EXCLUDED_SEGMENTS;

		return $policy
			->with_cookies( array_merge( $policy->cookies(), is_array( $cookies ) ? array_map( 'strval', $cookies ) : array() ) )
			->with_paths( array_merge( $policy->paths(), array_map( static fn( string $segment ): string => '/' . trim( $segment, '/' ), $excluded ) ) );
	}

	/**
	 * Write or remove the two marked blocks so the file matches the settings.
	 *
	 * Idempotent: an unchanged site returns `Outcome::UNCHANGED` and the file is not
	 * touched. A host without `.htaccess` support (nginx, ALB, CloudFront) is left
	 * alone entirely — the panel shows the snippet instead.
	 *
	 * @return array{browser: Outcome|null, static: Outcome|null, supported: bool}
	 */
	public static function sync(): array {
		$result = array(
			'browser'   => null,
			'static'    => null,
			'supported' => self::supports_htaccess(),
		);

		if ( ! $result['supported'] ) {
			return $result;
		}

		$path    = self::htaccess_path();
		$backup  = self::private_dir();
		$browser = Rules::browser_cache( self::settings() );

		$result['browser'] = null === $browser
			? Htaccess::remove( $path, Rules::BROWSER_CACHE )
			: Htaccess::install( $path, $browser, $backup );

		$static = Rules::static_html( self::static_settings(), self::sites(), self::bypass(), self::base_path() );

		// Prepended: Apache runs rules top-down and WordPress ends its own block with
		// `RewriteRule . /index.php [L]`. A rewrite appended below that line never runs.
		$result['static'] = null === $static
			? Htaccess::remove( $path, Rules::STATIC_HTML )
			: Htaccess::install( $path, $static, $backup, true );

		// F7: removing the rules is not enough. The copies and the guard that makes
		// them readable would stay fetchable for anybody who already has the URL, with
		// no expiry and no purge to end them. Turning the switch off removes the tree.
		if ( null === $static ) {
			self::purge_static( true );
		}

		return $result;
	}

	/**
	 * Remove both blocks: deactivation and uninstall.
	 */
	public static function remove_rules(): void {
		// Not gated on the server software: WP-CLI and uninstall run with no
		// `$_SERVER['SERVER_SOFTWARE']` at all, and removing our own marked block is
		// safe anywhere (a missing file is a no-op). Leaving it behind would keep the
		// browser-cache rules working for a plugin that is gone.
		$path = self::htaccess_path();

		Htaccess::remove( $path, Rules::BROWSER_CACHE );
		Htaccess::remove( $path, Rules::STATIC_HTML );
	}

	/**
	 * The nginx snippet for G5.1, or '' when the option is off.
	 */
	public static function nginx_browser_cache(): string {
		return (string) Nginx::browser_cache( self::settings() );
	}

	/**
	 * The nginx snippet for G5.2, or '' when the option is off or unusable.
	 */
	public static function nginx_static_html(): string {
		return (string) Nginx::static_html( self::static_settings(), self::sites(), self::bypass(), self::base_path() );
	}

	/**
	 * Register the global the engine calls after it stored a page.
	 */
	public static function register_static_writer(): void {
		$GLOBALS[ self::WRITER_GLOBAL ] = static function ( string $host, string $path, bool $https, bool $mobile, string $html ): void {
			self::write_static( $host, $path, $https, $mobile, $html );
		};
	}

	/**
	 * Store the static copy of a page the engine just wrote.
	 *
	 * Silently does nothing when the option is off, the mobile variant is on or the
	 * host is not in the allow-list: this is a side effect of storing, never a
	 * second decision about cacheability (see `plugin/src/Server/README.md` §2.1).
	 */
	public static function write_static( string $host, string $path, bool $https, bool $mobile, string $html ): void {
		if ( ! self::static_enabled() || $mobile || '' === $html ) {
			return;
		}

		$sites     = self::sites();
		$canonical = Host::normalize( $host );

		if ( null === $canonical || ! isset( $sites[ $canonical ] ) ) {
			return;
		}

		$store = new StaticStore( Engine::root(), $sites, self::static_settings()->precompress() );

		$store->write( $sites[ $canonical ], $path, $https, false, $html );
	}

	/**
	 * Remove the static copy of one URL.
	 *
	 * @param string $path     Canonical path, as the engine keys it.
	 * @param bool   $mobile   Mobile variant.
	 * @param string $scheme   `https` or `http`; both are removed when empty.
	 */
	public static function remove_static( string $path, bool $mobile = false, string $scheme = '' ): int {
		$sites  = self::sites();
		$store  = new StaticStore( Engine::root(), $sites, self::static_settings()->precompress() );
		$hosts  = array_values( array_unique( array_values( $sites ) ) );
		$remove = 0;

		foreach ( $hosts as $host ) {
			foreach ( '' === $scheme ? array( true, false ) : array( 'https' === $scheme ) as $https ) {
				$outcome = $store->remove( $host, $path, $https, $mobile );

				if ( $outcome->changed() ) {
					++$remove;
				}
			}
		}

		return $remove;
	}

	/**
	 * Remove every static copy.
	 *
	 * @param bool $remove_guards Whether the tree and its guard files go too (F7:
	 *                            the feature was turned off). A purge keeps them, so
	 *                            the next page is still written into a guarded tree.
	 */
	public static function purge_static( bool $remove_guards = false ): int {
		$store = new StaticStore( Engine::root(), self::sites(), self::static_settings()->precompress() );

		return $store->purge( ! $remove_guards );
	}

	/**
	 * The diagnostics row of G5.1 (§1.4 of the module contract): a loopback request
	 * to a real file of the site, judged by `HeaderVerifier`.
	 *
	 * `unknown` is never OK: a firewall challenge, a timeout or a 403 shows as such
	 * and never as an approval.
	 *
	 * @return array{label: string, value: string, status: string, hint: string}
	 */
	public static function verify_row(): array {
		$settings = self::settings();

		if ( ! $settings->enabled() ) {
			return self::row(
				'Cache del navegador para estáticos',
				'desactivado',
				Verdict::WARN,
				'Está apagado. Mientras siga así, el navegador vuelve a pedir imágenes, fuentes, CSS y JS en cada visita y PageSpeed lo marca como "tiempos de vida de caché eficientes".'
			);
		}

		if ( ! self::supports_htaccess() ) {
			return self::row(
				'Cache del navegador para estáticos',
				'reglas en nginx (sin .htaccess)',
				Verdict::UNKNOWN,
				'Tu servidor no lee .htaccess: hay que pegar el snippet de la pestaña Diagnóstico en la configuración de nginx y volver a verificar. Esto no cuenta como verificado.'
			);
		}

		$cached = function_exists( 'get_transient' ) ? get_transient( self::VERIFY_TRANSIENT ) : false;

		if ( is_array( $cached ) && isset( $cached['status'], $cached['value'], $cached['hint'] ) ) {
			return self::row( 'Cache del navegador para estáticos', (string) $cached['value'], (string) $cached['status'], (string) $cached['hint'] );
		}

		$verdict = self::verify();

		$row = self::row(
			'Cache del navegador para estáticos',
			$verdict->reason(),
			self::status_of( $verdict ),
			self::hint_of( $verdict )
		);

		if ( function_exists( 'set_transient' ) && Verdict::FAIL !== $verdict->status() ) {
			// Only an answer that does not accuse the site is reused. A `fail` is the
			// state the operator is fixing, and remembering it for 15 minutes made the
			// panel — and the gate that reads it — keep refusing to enable an engine
			// whose rules were already in place and answering correctly.
			set_transient(
				self::VERIFY_TRANSIENT,
				array(
					'status' => $row['status'],
					'value'  => $row['value'],
					'hint'   => $row['hint'],
				),
				self::VERIFY_TTL
			);
		}

		return $row;
	}

	/**
	 * Ask the site for a real static file and judge its headers.
	 */
	public static function verify(): Verdict {
		$url = self::probe_url();

		if ( '' === $url ) {
			return Verdict::unknown( 'no-static-file', 'No se encontró ningún archivo estático propio para probar.' );
		}

		$response = wp_remote_head(
			$url,
			array(
				'timeout'     => 3,
				'redirection' => 0,
				'sslverify'   => false,
				'headers'     => array( 'Accept-Encoding' => 'gzip' ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return HeaderVerifier::verify( HeaderVerifier::IMAGE, 0, array(), self::settings(), self::static_settings()->precompress() );
		}

		return HeaderVerifier::verify(
			HeaderVerifier::IMAGE,
			(int) wp_remote_retrieve_response_code( $response ),
			Response::headers( $response ),
			self::settings(),
			self::static_settings()->precompress()
		);
	}

	/**
	 * A real static file of this site, or '' when there is none.
	 *
	 * WordPress stores the library under `uploads/<year>/<month>/`, so the root of
	 * uploads usually holds no image at all: looking only there made the G5.1 check
	 * answer `no-static-file` on any ordinary install (and on a real site with
	 * SiteGround + Divi), where it then reported `unknown` forever. The walk is
	 * bounded — three levels, a ceiling of directories and of entries per directory
	 * — so a library with hundreds of thousands of files costs a handful of
	 * `scandir()` calls and never a timeout.
	 */
	private static function probe_url(): string {
		$uploads = function_exists( 'wp_get_upload_dir' ) ? (array) wp_get_upload_dir() : array();
		$baseurl = isset( $uploads['baseurl'] ) ? (string) $uploads['baseurl'] : '';
		$basedir = isset( $uploads['basedir'] ) ? (string) $uploads['basedir'] : '';

		if ( '' === $baseurl || '' === $basedir || ! is_dir( $basedir ) ) {
			return '';
		}

		$base = rtrim( str_replace( '\\', '/', $basedir ), '/' );
		$file = self::first_image( $base, 0 );

		if ( '' === $file ) {
			return '';
		}

		$relative = ltrim( (string) substr( $file, strlen( $base ) ), '/' );

		if ( '' === $relative ) {
			return '';
		}

		$encoded = implode( '/', array_map( 'rawurlencode', explode( '/', $relative ) ) );

		return rtrim( $baseurl, '/' ) . '/' . $encoded;
	}

	/**
	 * First image inside a directory tree, breadth-first and bounded.
	 *
	 * @param string $dir  Absolute directory.
	 * @param int    $depth Current depth (the root is 0).
	 */
	private static function first_image( string $dir, int $depth ): string {
		$entries = @scandir( $dir );

		if ( ! is_array( $entries ) ) {
			return '';
		}

		$directories = array();
		$seen        = 0;

		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}

			if ( ++$seen > self::PROBE_MAX_ENTRIES ) {
				break;
			}

			$path = $dir . '/' . $entry;

			if ( is_file( $path ) && preg_match( '/\.(jpe?g|png|gif|webp|avif|svg)$/i', $entry ) ) {
				return $path;
			}

			if ( is_dir( $path ) && '-' === substr( $entry, 0, 1 ) ) {
				continue;
			}

			if ( is_dir( $path ) ) {
				$directories[] = $path;
			}
		}

		if ( $depth >= self::PROBE_MAX_DEPTH ) {
			return '';
		}

		foreach ( array_slice( $directories, 0, self::PROBE_MAX_DIRECTORIES ) as $child ) {
			$found = self::first_image( $child, $depth + 1 );

			if ( '' !== $found ) {
				return $found;
			}
		}

		return '';
	}

	/**
	 * Diagnostics status for a verifier verdict.
	 */
	private static function status_of( Verdict $verdict ): string {
		return match ( $verdict->status() ) {
			Verdict::OK    => Verdict::OK,
			Verdict::WARN  => Verdict::WARN,
			Verdict::FAIL  => Verdict::FAIL,
			default        => Verdict::UNKNOWN,
		};
	}

	/**
	 * What to do about a verdict, in one sentence.
	 */
	private static function hint_of( Verdict $verdict ): string {
		return match ( $verdict->reason() ) {
			'transport-error'         => 'La petición al propio sitio no llegó o se agotó el tiempo. Puede ser el firewall del hosting. Se puede repetir más tarde: no es un OK.',
			'challenge'               => 'El sitio respondió con un desafío antibot (202): no se puede leer el header de verdad. Repetir desde la red del hosting o con el desafío resuelto.',
			'refused'                 => 'El servidor rechazó la petición (401/403/407/429). No es un OK: revisá el firewall o los permisos del archivo.',
			'not-found'               => 'El archivo de prueba no existe (404). Elegí otro archivo real de uploads.',
			'server-error'            => 'El servidor respondió con un error (5xx). Mirá el log del hosting y repetí.',
			'redirect'                => 'La petición fue redirigida. El verificador no sigue redirecciones: probá con la URL final.',
			'no-static-file'          => 'No se encontró ningún archivo estático propio para probar: subí una imagen a la biblioteca.',
			'cached'                  => 'El servidor entrega el archivo con Cache-Control y compresión. Verificado.',
			'missing-cache-control'   => 'El archivo se sirve sin Cache-Control: las reglas no se aplicaron. Si usás nginx, pegá el snippet de abajo.',
			'private-or-no-store'     => 'El archivo se sirve con private o no-store. No puede quedar en el navegador: revisá si hay otro plugin pisando el header.',
			'missing-max-age'         => 'Falta max-age en el Cache-Control del archivo.',
			'max-age-below-minimum'   => 'El max-age es menor al configurado: alguna regla más específica gana sobre la nuestra.',
			'max-age-above-expected'  => 'El max-age es más largo que un año: el navegador puede quedarse con una copia vieja aunque se cambie el archivo.',
			'not-public'              => 'Falta public en el Cache-Control: un proxy compartido no lo guarda.',
			'not-compressed'          => 'El archivo no se entregó comprimido aunque la compresión está activada: revisá mod_deflate/mod_brotli.',
			'html-cacheable'          => 'Un documento HTML se sirve con max-age mayor a cero. WordPress tiene que decidir el HTML: revisá las reglas.',
			'document-not-cached'     => 'El documento se sirve sin cachear en el navegador. Es lo correcto para HTML.',
			'missing-vary'            => 'Falta Vary: Accept-Encoding. Un proxy podría entregar la versión comprimida a un cliente que no la acepta.',
			'unexpected-status'       => 'El servidor respondió con un estado que el verificador no puede interpretar. No cuenta como OK.',
			'unsupported-type'        => 'No se pidió un tipo de archivo que el verificador sepa juzgar.',
			default                   => 'Resultado: ' . $verdict->reason() . '. Cualquier valor distinto de "cached" no es un OK.',
		};
	}

	/**
	 * One diagnostics row, shaped like the rest of the report.
	 *
	 * @return array{label: string, value: string, status: string, hint: string}
	 */
	private static function row( string $label, string $value, string $status, string $hint ): array {
		return array(
			'label'  => $label,
			'value'  => $value,
			'status' => $status,
			'hint'   => $hint,
		);
	}
}
