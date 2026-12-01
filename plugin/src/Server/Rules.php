<?php
/**
 * Apache rule bodies (G5.1 and G5.2).
 *
 * Two independent marked blocks, generated from typed settings and from a
 * validated host allow-list:
 *
 * - `We Cache`: browser cache for static types plus compression. It never
 *   mentions HTML: the drop-in decides `Cache-Control` for documents (G3.5), and
 *   a server rule that overrode it would break the 304/ETag logic.
 * - `We Cache Static`: serves the pre-rendered HTML copies without PHP. Every
 *   rule is gated on `%{HTTP_HOST}` matching a literal from the allow-list; the
 *   request host is *matched*, never interpolated into a path (D8, S6).
 *
 * The generators are pure functions of their arguments. When they cannot produce
 * something they can prove safe — feature off, mobile variant on, an invalid host
 * or path — they return `null`, and the caller removes any existing block instead
 * of writing a guess.
 *
 * @package WeCache\Server
 */

declare(strict_types=1);

namespace WeCache\Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Rules {

	/** Marker name of the static-asset browser cache block. */
	public const BROWSER_CACHE = 'We Cache';

	/** Marker name of the static HTML serving block. */
	public const STATIC_HTML = 'We Cache Static';

	/** URL path of the static tree, relative to the site root. */
	public const DEFAULT_BASE_PATH = '/wp-content/cache/we-cache/static';

	/** MIME type to extension pattern. */
	public const IMAGES = array(
		'image/jpeg'    => 'jpe?g',
		'image/png'     => 'png',
		'image/gif'     => 'gif',
		'image/webp'    => 'webp',
		'image/avif'    => 'avif',
		'image/svg+xml' => 'svg',
		'image/x-icon'  => 'ico',
	);

	/** MIME type to extension pattern. */
	public const FONTS = array(
		'font/woff'                     => 'woff',
		'font/woff2'                    => 'woff2',
		'font/ttf'                      => 'ttf',
		'font/otf'                      => 'otf',
		'application/font-woff'         => 'woff',
		'application/vnd.ms-fontobject' => 'eot',
	);

	/** MIME type to extension pattern. */
	public const ASSETS = array(
		'text/css'                 => 'css',
		'text/javascript'          => 'js',
		'application/javascript'   => 'js',
		'application/x-javascript' => 'js',
	);

	/** Types worth compressing on the fly. */
	public const COMPRESS_TYPES = array(
		'text/css',
		'text/javascript',
		'application/javascript',
		'application/json',
		'image/svg+xml',
	);

	/**
	 * Browser cache block, or null while the feature is off.
	 */
	public static function browser_cache( Settings $settings ): ?Block {
		if ( ! $settings->enabled() ) {
			return null;
		}

		$images = $settings->images_fonts_max_age();
		$assets = $settings->assets_max_age();

		$lines = array(
			'# Cache del navegador para archivos estáticos y compresión, administrado por We Cache.',
			'# Se reemplaza solo y se quita al desactivar el plugin. No editar a mano.',
			'# El documento HTML no se toca acá: su Cache-Control lo decide el motor.',
			'',
			'<IfModule mod_expires.c>',
			"\tExpiresActive On",
		);

		foreach ( array_merge( array_keys( self::IMAGES ), array_keys( self::FONTS ) ) as $mime ) {
			$lines[] = "\tExpiresByType " . $mime . ' "access plus ' . $images . ' seconds"';
		}

		foreach ( array_keys( self::ASSETS ) as $mime ) {
			$lines[] = "\tExpiresByType " . $mime . ' "access plus ' . $assets . ' seconds"';
		}

		$lines[] = '</IfModule>';
		$lines[] = '';
		$lines[] = '<IfModule mod_headers.c>';
		$lines[] = "\t<FilesMatch \"\\.(" . self::extensions( array_merge( self::IMAGES, self::FONTS ) ) . ')$">';
		$lines[] = "\t\tHeader set Cache-Control \"public, max-age=" . $images . '"';
		$lines[] = "\t</FilesMatch>";
		$lines[] = "\t<FilesMatch \"\\.(" . self::extensions( self::ASSETS ) . ')$">';
		$lines[] = "\t\tHeader set Cache-Control \"public, max-age=" . $assets . '"';
		$lines[] = "\t</FilesMatch>";
		$lines[] = '</IfModule>';

		if ( $settings->compression() ) {
			$lines[] = '';
			$lines[] = '<IfModule mod_deflate.c>';
			$lines[] = "\tAddOutputFilterByType DEFLATE " . implode( ' ', self::COMPRESS_TYPES );
			$lines[] = '</IfModule>';
		}

		return new Block( self::BROWSER_CACHE, $lines );
	}

	/**
	 * Static HTML serving block, or null when it must not be installed.
	 *
	 * @param StaticSettings    $settings  Feature settings.
	 * @param array<string, string> $sites Map of allowed HTTP Host values to the
	 *                                     storage directory (the validated
	 *                                     canonical host). Both sides are
	 *                                     validated; one bad entry refuses the
	 *                                     whole block.
	 * @param BypassPolicy      $policy    Requests that are never served statically.
	 * @param string            $base_path URL path of the static tree.
	 */
	public static function static_html( StaticSettings $settings, array $sites, BypassPolicy $policy, string $base_path = self::DEFAULT_BASE_PATH ): ?Block {
		if ( ! $settings->serveable() ) {
			return null;
		}

		if ( ! self::is_safe_base_path( $base_path ) ) {
			return null;
		}

		$validated = self::validated_sites( $sites );

		if ( array() === $validated ) {
			return null;
		}

		$lines = array(
			'# Sirve el HTML cacheado sin pasar por PHP. Si el archivo no existe, la request',
			'# sigue a WordPress: el motor es siempre el que decide qué se puede guardar.',
			'# El dominio sólo se compara contra la lista permitida: nunca se arma una ruta con él.',
			'#',
			'# RewriteEngine On va acá porque este bloque se inserta ARRIBA del de WordPress y',
			'# las reglas se evalúan en orden: sin esta línea, en un .htaccess cuyo',
			'# `RewriteEngine On` está más abajo, ninguna de estas condiciones se aplica.',
			'<IfModule mod_rewrite.c>',
			'RewriteEngine On',
			'</IfModule>',
			'',
		);

		if ( $settings->precompress() ) {
			$lines[] = '<IfModule mod_headers.c>';
			$lines[] = "\tHeader merge Vary \"Accept-Encoding\"";
			$lines[] = '</IfModule>';
			$lines[] = '';
			$lines[] = '<IfModule mod_mime.c>';
			$lines[] = "\t<FilesMatch \"\\.html\\.gz$\">";
			$lines[] = "\t\tForceType text/html";
			$lines[] = "\t\tAddEncoding x-gzip .gz";
			$lines[] = "\t</FilesMatch>";
			$lines[] = '</IfModule>';
			$lines[] = '';
		}

		foreach ( $validated as $alias => $directory ) {
			$lines = array_merge( $lines, self::static_rules_for_host( $alias, $directory, $base_path, $policy, $settings->precompress() ) );
		}

		return new Block( self::STATIC_HTML, $lines );
	}

	/**
	 * Escapes a literal for use inside an Apache/PCRE pattern.
	 */
	public static function regex( string $literal ): string {
		return preg_quote( $literal, '~' );
	}

	/**
	 * Accepts only a plain, absolute URL path without traversal, an empty segment
	 * or a trailing slash. Both generators use it so they cannot diverge.
	 */
	public static function is_safe_base_path( string $path ): bool {
		if ( 1 !== preg_match( '#^/[A-Za-z0-9._~/-]+$#', $path ) ) {
			return false;
		}

		return ! str_contains( $path, '..' ) && ! str_contains( $path, '//' ) && ! str_ends_with( $path, '/' );
	}

	/**
	 * @param array<string, string> $types MIME type to extension pattern.
	 */
	private static function extensions( array $types ): string {
		$patterns = array();

		foreach ( $types as $pattern ) {
			if ( ! in_array( $pattern, $patterns, true ) ) {
				$patterns[] = $pattern;
			}
		}

		return implode( '|', $patterns );
	}

	/**
	 * One host's rules: https and http, gzip copy first, plain copy second.
	 *
	 * @return list<string>
	 */
	private static function static_rules_for_host( string $alias, string $directory, string $base_path, BypassPolicy $policy, bool $precompress ): array {
		$lines    = array( '# --- ' . $alias . ' ---' );
		$prefix   = $base_path . '/' . $directory;
		$document = 'RewriteCond %{DOCUMENT_ROOT}';

		$conditions = array(
			// `%{HTTP_HOST}` carries the port when it is not the scheme default
			// (`localhost:8888`, `staging.example.com:8443`); the allow-list never does,
			// because the engine strips it. A port is not a different site.
			'RewriteCond %{HTTP_HOST} ^' . self::regex( $alias ) . '(?::[0-9]{1,5})?$ [NC]',
			'RewriteCond %{REQUEST_METHOD} ^(GET|HEAD)$',
			'RewriteCond %{QUERY_STRING} ^$',
		);

		foreach ( $policy->cookies() as $cookie ) {
			// Cookie prefixes are validated literals (`[A-Za-z0-9_-]`): nothing to escape.
			$conditions[] = 'RewriteCond %{HTTP_COOKIE} !' . $cookie . ' [NC]';
		}

		foreach ( $policy->paths() as $path ) {
			// A1: WordPress resolves `/WP-ADMIN/` to the same screen as `/wp-admin/`, and
			// the path arrives here exactly as the client sent it, so the exclusion has
			// to ignore case like the engine's own list does (F6).
			$conditions[] = 'RewriteCond %{REQUEST_URI} !^' . self::regex( $path ) . '(?:/|$) [NC]';
		}

		$conditions[] = 'RewriteCond %{REQUEST_URI} !^/wp-content(?:/|$) [NC]';
		$conditions[] = 'RewriteCond %{REQUEST_URI} !(?:\\.\\.|%2e|%2f|%5c|\\\\) [NC]';
		$conditions[] = 'RewriteCond %{REQUEST_URI} !//';
		$conditions[] = 'RewriteCond %{HTTP:Authorization} ^$';
		$conditions[] = 'RewriteCond %{HTTP_ACCEPT} text/html';

		$targets = array(
			array( true, true, '/index-https.html.gz' ),
			array( true, false, '/index-https.html' ),
			array( false, true, '/index.html.gz' ),
			array( false, false, '/index.html' ),
		);

		foreach ( $targets as $target ) {
			list( $https, $gzip, $suffix ) = $target;

			if ( $gzip && ! $precompress ) {
				continue;
			}

			$extra = array( 'RewriteCond %{HTTPS} ' . ( $https ? '=on' : '!=on' ) );

			if ( $gzip ) {
				$extra[] = 'RewriteCond %{HTTP:Accept-Encoding} gzip';
			}

			// Two rules per variant, because the capture cannot supply the separator:
			// in `.htaccess` the matched path has no leading slash, so `$1` for
			// `/productos/` is `productos`. Composing `$prefix$1/…` produced
			// `static/example.comproductos/…` and the file test never matched
			// (found on the wp-env Apache: every page kept being served by PHP).
			// The home page has no segments at all, so it gets its own rule.
			$lines   = array_merge( $lines, $conditions, $extra );
			$lines[] = $document . $prefix . $suffix . ' -f';
			$lines[] = 'RewriteRule ^$ ' . $prefix . $suffix . ' [L]';
			$lines[] = '';

			$lines   = array_merge( $lines, $conditions, $extra );
			$lines[] = $document . $prefix . '/$1' . $suffix . ' -f';
			$lines[] = 'RewriteRule ^(.+?)/?$ ' . $prefix . '/$1' . $suffix . ' [L]';
			$lines[] = '';
		}

		return $lines;
	}

	/**
	 * Keeps the entries that are provably safe, in the order they arrived.
	 *
	 * @param array<string, string> $sites Raw allow-list.
	 * @return array<string, string>
	 */
	private static function validated_sites( array $sites ): array {
		$validated = array();

		foreach ( $sites as $alias => $directory ) {
			if ( ! is_string( $alias ) || ! is_string( $directory ) ) {
				return array();
			}

			$alias_host     = Host::normalize( $alias );
			$directory_host = Host::normalize( (string) $directory );

			if ( null === $alias_host || null === $directory_host ) {
				return array();
			}

			if ( ! Host::is_canonical( (string) $directory ) ) {
				return array();
			}

			$validated[ $alias_host ] = $directory_host;
		}

		return $validated;
	}
}
