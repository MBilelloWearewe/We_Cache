<?php
/**
 * The gate in front of the public repository.
 *
 * The plugin is published on GitHub, and the two client sites it was tested on
 * must never appear in it: not their names, not their hosts, not an SSH user,
 * not a credential, not a database dump. This script is the mechanical check
 * that the tree about to be published carries none of that.
 *
 * Usage:
 *
 *   php scripts/scan-public.php <dir>
 *
 * It walks `<dir>`, skips the dependency trees (`vendor/`, `node_modules/`) and
 * the tool caches, and prints one line per finding:
 *
 *   path:line: what was found (matched text)
 *
 * Exit codes: 0 when the tree is clean, 1 when it found something, 2 on a usage
 * error. `scripts/export-public.php` runs it on the export it just built, so a
 * tree that names a test site cannot be published by accident.
 *
 * What it refuses:
 *
 * - the test-site names, hosts, SSH user, deployment folder names and client
 *   asset/product slugs listed in `$we_cache_names`;
 * - a private key, `oc_sk_`/`ghp_` tokens, and an `Authorization: Basic` header
 *   that carries a token;
 * - `DB_PASSWORD` and the `AUTH_KEY`/`*_SALT` constants with a value that is not
 *   an obvious placeholder;
 * - any IPv4 address outside the documentation ranges and loopback;
 * - file types that must never ship: `*.sql`, `*.zip`, `*.tgz`, `.env`, `id_*`,
 *   `*.pem`.
 *
 * @package WeCache
 */

declare(strict_types=1);

$we_cache_target = isset( $argv[1] ) ? (string) $argv[1] : '';

if ( '' === $we_cache_target || ! is_dir( $we_cache_target ) ) {
	fwrite( STDERR, "usage: php scripts/scan-public.php <dir>\n" );
	exit( 2 );
}

$we_cache_root = rtrim( str_replace( '\\', '/', realpath( $we_cache_target ) ?: $we_cache_target ), '/' );

/**
 * Directories that are dependencies or tool caches, never published source.
 *
 * `vendor-prefixed/` is not in this list on purpose: it ships with the plugin
 * and is scanned like any other code.
 */
$we_cache_skip = array(
	'.git',
	'.phpunit.cache',
	'.phpcs.cache',
	'vendor',
	'node_modules',
);

/**
 * A value that is obviously not a credential.
 *
 * The point is to keep the gate usable on test fixtures and documentation:
 * `define( 'AUTH_KEY', 'put your unique phrase here' )` is a placeholder, a 64
 * character random string is not.
 */
$we_cache_placeholder = static function ( string $value ): bool {
	$value = trim( $value );

	if ( '' === $value ) {
		return true;
	}

	// Built from code (a constant, a variable, an environment read), not a literal.
	if ( 1 === preg_match( '/[$]|getenv\s*\(|constant\s*\(/', $value ) ) {
		return true;
	}

	return 1 === preg_match( '/^(?:your|put|add|insert|change|replace|enter|define|example|placeholder|password|todo|tbd|secret|test|fake|dummy|sample|not-a-real|xxx|\.\.\.|\*)/i', $value );
};

/**
 * An IPv4 address that is not loopback or a documentation range.
 */
$we_cache_public_ip = static function ( string $address ): bool {
	$octets = array_map( 'intval', explode( '.', $address ) );

	if ( 4 !== count( $octets ) ) {
		return false;
	}

	foreach ( $octets as $octet ) {
		if ( $octet < 0 || $octet > 255 ) {
			return false;
		}
	}

	// Loopback, the unspecified address and broadcast are not a site.
	if ( 127 === $octets[0] || 0 === $octets[0] || '255.255.255.255' === $address ) {
		return false;
	}

	// RFC 5737 documentation ranges: 192.0.2.0/24, 198.51.100.0/24, 203.0.113.0/24.
	if ( 192 === $octets[0] && 0 === $octets[1] && 2 === $octets[2] ) {
		return false;
	}

	if ( 198 === $octets[0] && 51 === $octets[1] && 100 === $octets[2] ) {
		return false;
	}

	if ( 203 === $octets[0] && 0 === $octets[1] && 113 === $octets[2] ) {
		return false;
	}

	return true;
};

/**
 * The names the public tree must not carry.
 *
 * The fragments are concatenated on purpose: a gate that spelled the names out
 * would flag itself, and this file ships in the export it checks. The accented
 * brand name is built from bytes (`\xC3\xAD` is its UTF-8 `i` with an acute
 * accent) because the pattern runs without `/u`: one Latin-1 file in the tree
 * would otherwise make `preg_match_all()` fail silently instead of matching.
 */
$we_cache_names = '/(?:'
	. 'lsc' . 'dev'
	. '|seren(?:i|\xC3\xAD)' . 'sima'
	. '|dano' . 'nino\d*'
	. '|u17' . '27'
	. '|ssh\.wea' . 'rewe'
	. '|[a-z0-9-]+\.wea' . 'rewe\.agency'
	. '|JlJCx0WaW4l' . 'XaZBx'
	. '|hNVGf9tKhTU' . 'Msgzp'
	. '|LS' . 'N_'
	. '|LS' . 'C_'
	. '|vainil' . 'la-\d'
	. '|yog' . 'ur[a-z]*'
	. ')/i';

/**
 * Every content rule: a label, the explanation, and the matches it returns.
 *
 * A rule returns the offending fragments of one line, so a line with two
 * problems is reported twice and a clean line costs one `preg_match_all()`.
 *
 * @var list<array{label: string, why: string, find: callable(string): list<string>}>
 */
$we_cache_rules = array(
	array(
		'label' => 'test-site name',
		'why'   => 'names a test site, its host, its SSH user, its deployment folder or a client asset/product',
		'find'  => static function ( string $line ) use ( $we_cache_names ): array {
			return preg_match_all( $we_cache_names, $line, $matches ) > 0 ? $matches[0] : array();
		},
	),
	array(
		'label' => 'private key',
		'why'   => 'carries a private key block',
		'find'  => static function ( string $line ): array {
			return preg_match_all( '/-----BEGIN (?:[A-Z]+ )*PRIVATE KEY-----/', $line, $matches ) > 0 ? $matches[0] : array();
		},
	),
	array(
		'label' => 'database password',
		'why'   => 'defines DB_PASSWORD with a value that is not a placeholder',
		'find'  => static function ( string $line ) use ( $we_cache_placeholder ): array {
			if ( 0 === preg_match_all( '/DB_PASSWORD\s*[\'"],\s*[\'"]([^\'"]*)[\'"]/', $line, $matches ) ) {
				return array();
			}

			$found = array();

			foreach ( $matches[1] as $value ) {
				if ( ! $we_cache_placeholder( (string) $value ) ) {
					$found[] = 'DB_PASSWORD';
				}
			}

			return $found;
		},
	),
	array(
		'label' => 'authentication salt',
		'why'   => 'defines AUTH_KEY or a *_SALT with a real-looking value',
		'find'  => static function ( string $line ) use ( $we_cache_placeholder ): array {
			$pattern = '/(?:AUTH_KEY|SECURE_AUTH_KEY|LOGGED_IN_KEY|NONCE_KEY|AUTH_SALT|SECURE_AUTH_SALT|LOGGED_IN_SALT|NONCE_SALT)\s*[\'"],\s*[\'"]([^\'"]*)[\'"]/';

			if ( 0 === preg_match_all( $pattern, $line, $matches ) ) {
				return array();
			}

			$found = array();

			foreach ( $matches[0] as $index => $whole ) {
				$value = (string) $matches[1][ $index ];

				if ( $we_cache_placeholder( $value ) || strlen( $value ) < 32 ) {
					continue;
				}

				$found[] = trim( explode( "'", str_replace( '"', "'", $whole ) )[0] );
			}

			return $found;
		},
	),
	array(
		'label' => 'api token',
		'why'   => 'carries what looks like an API token',
		'find'  => static function ( string $line ): array {
			return preg_match_all( '/\b(?:oc_sk_[A-Za-z0-9]{8,}|ghp_[A-Za-z0-9]{10,})/', $line, $matches ) > 0 ? $matches[0] : array();
		},
	),
	array(
		'label' => 'basic authorization',
		'why'   => 'carries a Basic authorization header with a token',
		'find'  => static function ( string $line ): array {
			return preg_match_all( '/Authorization\s*:\s*Basic\s+([A-Za-z0-9+\/=]{4,})/', $line, $matches ) > 0 ? $matches[0] : array();
		},
	),
	array(
		'label' => 'ip address',
		'why'   => 'names an IPv4 address outside the documentation ranges and loopback',
		'find'  => static function ( string $line ) use ( $we_cache_public_ip ): array {
			// A dotted quad that is not part of a version string (`Chrome/120.0.0.0`,
			// `?ver=4.9.97.41`), not part of a longer number and not an octet of a
			// longer address.
			if ( 0 === preg_match_all( '/(?<![\d.\/=])((?:\d{1,3}\.){3}\d{1,3})(?![\d.])/', $line, $matches ) ) {
				return array();
			}

			$found = array();

			foreach ( $matches[1] as $address ) {
				if ( $we_cache_public_ip( (string) $address ) ) {
					$found[] = (string) $address;
				}
			}

			return $found;
		},
	),
);

/**
 * File types that must never be published, matched on the file name.
 *
 * @var array<string, string>
 */
$we_cache_forbidden_files = array(
	'/\.sql$/i'   => 'a database dump must never ship',
	'/\.zip$/i'   => 'an archive must never ship',
	'/\.tgz$/i'   => 'an archive must never ship',
	'/^\.env$/'   => 'an environment file must never ship',
	'/^\.env\./'  => 'an environment file must never ship',
	'/^id_[^\/]*$/' => 'a private key file must never ship',
	'/\.pem$/i'   => 'a certificate/key file must never ship',
);

$we_cache_findings = array();
$we_cache_files    = 0;

/**
 * Scans one file: the file-type rule first, then every content rule line by line.
 */
$we_cache_scan_file = static function ( string $path ) use ( $we_cache_root, $we_cache_rules, $we_cache_forbidden_files, &$we_cache_findings, &$we_cache_files ): void {
	$relative = ltrim( substr( str_replace( '\\', '/', $path ), strlen( $we_cache_root ) ), '/' );

	foreach ( $we_cache_forbidden_files as $pattern => $why ) {
		if ( 1 === preg_match( $pattern, basename( $relative ) ) ) {
			$we_cache_findings[] = $relative . ':1: ' . $why . ' (' . basename( $relative ) . ')';

			return;
		}
	}

	++$we_cache_files;

	$contents = (string) file_get_contents( $path );

	// Binary files have no lines to review; the file-type rule above already ran.
	if ( str_contains( $contents, "\0" ) ) {
		return;
	}

	$lines = preg_split( '/\R/', $contents );

	foreach ( is_array( $lines ) ? $lines : array() as $index => $line ) {
		foreach ( $we_cache_rules as $rule ) {
			foreach ( $rule['find']( $line ) as $match ) {
				$match = trim( (string) $match );

				if ( strlen( $match ) > 80 ) {
					$match = substr( $match, 0, 77 ) . '...';
				}

				$we_cache_findings[] = sprintf( '%s:%d: %s (%s)', $relative, $index + 1, $rule['why'], $match );
			}
		}
	}
};

/**
 * Walks a directory tree, skipping the dependency trees and tool caches.
 */
$we_cache_walk = static function ( string $directory ) use ( &$we_cache_walk, $we_cache_skip, $we_cache_scan_file ): void {
	$entries = scandir( $directory );

	foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
		if ( '.' === $entry || '..' === $entry ) {
			continue;
		}

		$path = $directory . '/' . $entry;

		if ( is_dir( $path ) ) {
			if ( in_array( $entry, $we_cache_skip, true ) ) {
				continue;
			}

			$we_cache_walk( $path );
			continue;
		}

		$we_cache_scan_file( $path );
	}
};

$we_cache_walk( $we_cache_root );

if ( array() === $we_cache_findings ) {
	fwrite( STDOUT, sprintf( "scan-public: %s is clean (%d files scanned).\n", $we_cache_target, $we_cache_files ) );

	exit( 0 );
}

foreach ( $we_cache_findings as $we_cache_finding ) {
	fwrite( STDOUT, $we_cache_finding . "\n" );
}

fwrite( STDOUT, sprintf( "\nscan-public: %d finding(s) in %s.\n", count( $we_cache_findings ), $we_cache_target ) );

exit( 1 );
