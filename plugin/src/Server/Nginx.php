<?php
/**
 * nginx snippets (G5.1 and G5.2).
 *
 * nginx never reads `.htaccess`, so on a host that runs it these rules are text
 * an operator pastes, shown by the settings screen next to a loopback
 * verification of what the server actually answers (HeaderVerifier). The snippets
 * are generated from the same settings and the same validated allow-list as the
 * Apache blocks, and the static one only ever maps a host name to a directory
 * name: `$host` is compared, never concatenated into a path.
 *
 * @package WeCache\Server
 */

declare(strict_types=1);

namespace WeCache\Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Nginx {

	/**
	 * Browser cache snippet, or null while the feature is off.
	 */
	public static function browser_cache( Settings $settings ): ?string {
		if ( ! $settings->enabled() ) {
			return null;
		}

		$images = $settings->images_fonts_max_age();
		$assets = $settings->assets_max_age();

		$lines = array(
			'# BEGIN We Cache',
			'# Cache del navegador para archivos estáticos y compresión.',
			'# nginx no lee .htaccess: pegar este bloque dentro del bloque server {} del sitio.',
			'# El documento HTML no se toca acá: su Cache-Control lo decide el motor.',
			'',
			'location ~* \.(' . self::extensions( array_merge( Rules::IMAGES, Rules::FONTS ) ) . ')$ {',
			"\texpires " . self::duration( $images ) . ';',
			"\tadd_header Cache-Control \"public\";",
			"\taccess_log off;",
			'}',
			'',
			'location ~* \.(' . self::extensions( Rules::ASSETS ) . ')$ {',
			"\texpires " . self::duration( $assets ) . ';',
			"\tadd_header Cache-Control \"public\";",
			"\taccess_log off;",
			'}',
		);

		if ( $settings->compression() ) {
			$lines[] = '';
			$lines[] = 'gzip on;';
			$lines[] = 'gzip_vary on;';
			$lines[] = 'gzip_types ' . implode( ' ', Rules::COMPRESS_TYPES ) . ';';
		}

		$lines[] = '# END We Cache';

		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * Static HTML snippet, or null when it must not be used.
	 *
	 * @param StaticSettings        $settings  Feature settings.
	 * @param array<string, string> $sites     Map of allowed Host values to storage directories.
	 * @param BypassPolicy          $policy    Requests that are never served statically.
	 * @param string                $base_path URL path of the static tree.
	 */
	public static function static_html( StaticSettings $settings, array $sites, BypassPolicy $policy, string $base_path = Rules::DEFAULT_BASE_PATH ): ?string {
		if ( ! $settings->serveable() || ! Rules::is_safe_base_path( $base_path ) ) {
			return null;
		}

		$validated = self::validated_sites( $sites );

		if ( array() === $validated ) {
			return null;
		}

		$lines = array(
			'# BEGIN We Cache Static',
			'# HTML cacheado servido por nginx sin PHP.',
			'# Los map van en el bloque http {}; el resto, dentro del server {} del sitio,',
			'# antes del location / que llama a PHP. El dominio sólo se compara contra la',
			'# lista permitida: nunca se arma una ruta con $host.',
			'',
			'map $host $we_cache_static_dir {',
			"\tdefault \"\";",
		);

		foreach ( $validated as $alias => $directory ) {
			$lines[] = "\t" . $alias . ' ' . $directory . ';';
		}

		$lines[] = '}';
		$lines[] = '';
		$lines[] = 'map $https $we_cache_suffix {';
		$lines[] = "\tdefault \"\";";
		$lines[] = "\ton \"-https\";";
		$lines[] = '}';
		$lines[] = '';
		$lines[] = 'map $http_cookie $we_cache_private {';
		$lines[] = "\tdefault 0;";

		foreach ( $policy->cookies() as $cookie ) {
			$lines[] = "\t\"~*" . $cookie . '" 1;';
		}

		$lines[] = '}';
		$lines[] = '';
		$lines[] = '# Dentro de server { }, antes del try_files del location / existente:';
		$lines[] = 'set $we_cache_bypass "0";';
		$lines[] = 'if ($request_method !~ ^(GET|HEAD)$) { set $we_cache_bypass "1"; }';
		$lines[] = 'if ($args != "") { set $we_cache_bypass "1"; }';
		$lines[] = 'if ($we_cache_private != "0") { set $we_cache_bypass "1"; }';
		$lines[] = 'if ($we_cache_static_dir = "") { set $we_cache_bypass "1"; }';
		$lines[] = 'if ($uri ~* ^(' . self::path_alternation( $policy ) . ')(/|$)) { set $we_cache_bypass "1"; }';
		// A1: `~*`, like the exclusion list above: the path arrives as the client sent it.
		$lines[] = 'if ($uri ~* ^/wp-content(/|$)) { set $we_cache_bypass "1"; }';
		$lines[] = 'if ($http_accept !~* "text/html") { set $we_cache_bypass "1"; }';
		$lines[] = 'if ($we_cache_bypass = "0") {';
		// The home page has no segment: `$we_cache_page` would be empty and the
		// composed path would carry a doubled separator. It gets its own rewrite.
		$lines[] = "\trewrite ^/\$ " . $base_path . '/$we_cache_static_dir/index$we_cache_suffix.html break;';
		$lines[] = "\trewrite ^/(?<we_cache_page>.*?)/?\$ " . $base_path . '/$we_cache_static_dir/$we_cache_page/index$we_cache_suffix.html break;';
		$lines[] = '}';
		// A prefix location is inherited by everything below it, so the `deny all`
		// the operator pastes for the state tree (Guard::nginx_snippet()) also denies
		// the copies: nginx has no `.htaccess` a child directory could use to re-open
		// itself. The exception belongs to this snippet, and it is the longer prefix,
		// which is the one nginx picks.
		$lines[] = '';
		$lines[] = '# Las copias son lo unico servible del arbol de cache: el location de estado';
		$lines[] = '# niega el prefijo entero y tambien las alcanzaria. Este prefijo es mas largo,';
		$lines[] = '# asi que gana. Los dos van dentro del server { }.';
		$lines[] = 'location ^~ ' . $base_path . '/ {';
		$lines[] = '\ttry_files $uri =404;';
		$lines[] = '}';
		$lines[] = '';
		$lines[] = 'location ^~ /wp-content/cache/we-cache {';
		$lines[] = '\tdeny all;';
		$lines[] = '}';
		$lines[] = '# END We Cache Static';

		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * Escapes a literal for use inside an nginx (PCRE) location pattern.
	 */
	public static function regex( string $literal ): string {
		return preg_quote( $literal, '~' );
	}

	/**
	 * nginx time unit for a number of seconds: whole days when possible.
	 */
	private static function duration( int $seconds ): string {
		if ( 0 === $seconds % 86400 ) {
			return intdiv( $seconds, 86400 ) . 'd';
		}

		return $seconds . 's';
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
	 * @return string Alternation of escaped bypass paths, without their leading slash.
	 */
	private static function path_alternation( BypassPolicy $policy ): string {
		$paths = array();

		foreach ( $policy->paths() as $path ) {
			$paths[] = self::regex( ltrim( $path, '/' ) );
		}

		return implode( '|', $paths );
	}

	/**
	 * @param array<string, string> $sites Raw allow-list.
	 * @return array<string, string>
	 */
	private static function validated_sites( array $sites ): array {
		$validated = array();

		foreach ( $sites as $alias => $directory ) {
			if ( ! is_string( $alias ) || ! is_string( $directory ) ) {
				return array();
			}

			if ( ! Host::is_canonical( $alias ) || ! Host::is_canonical( $directory ) ) {
				return array();
			}

			$validated[ $alias ] = $directory;
		}

		return $validated;
	}
}
