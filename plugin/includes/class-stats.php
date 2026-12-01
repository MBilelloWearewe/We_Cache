<?php
/**
 * Always-on aggregated counters (G2.9, T3.8).
 *
 * The debug log is opt-in for 24 hours, so reading statistics out of it only
 * ever described the last window somebody was debugging. The engine now keeps
 * one aggregated file, written under `flock()` at most once per request:
 *
 *     <cache root>/private/stats.php
 *     <?php exit; ?>
 *     {"since":<unix>,"generation":<int>,"hit":n,"miss":n,"stored":n,"bypass":{...}}
 *
 * The drop-in writes it; this class only reads it. The file is read as text and
 * never included: it starts with `exit`, and running someone else's numbers is
 * not a thing to do. No URLs, no IPs, no cookies ever enter it — only counts.
 *
 * The hit rate is `hit / (hit + miss)`: a `stored` is the second half of a miss,
 * so counting it in the denominator would report half the real rate.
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

final class Stats {

	/** First line of the counters file: a direct request prints nothing. */
	public const GUARD = '<?php exit; ?>';

	/** Name of the counters file inside the private directory. */
	public const FILE = 'stats.php';

	/** Bytes read from the counters file. It only ever holds one object. */
	private const MAX_BYTES = 65536;

	/**
	 * Absolute path of the counters file.
	 */
	public static function path(): string {
		return Engine::root() . '/private/' . self::FILE;
	}

	/**
	 * The stored counters, with every field coerced to its real type.
	 *
	 * A missing, damaged or foreign file resolves to `readable: false` with
	 * zeros: nothing here may break the panel or a WP-CLI command.
	 *
	 * @return array{readable: bool, since: int, generation: int, hit: int, miss: int, stored: int, bypass: array<string, int>, total: int}
	 */
	public static function read(): array {
		$empty = array(
			'readable'   => false,
			'since'      => 0,
			'generation' => 0,
			'hit'        => 0,
			'miss'       => 0,
			'stored'     => 0,
			'bypass'     => array(),
			'total'      => 0,
		);

		$path = self::path();

		if ( ! is_file( $path ) ) {
			return $empty;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local read of our own counters.
		$raw = @file_get_contents( $path, false, null, 0, self::MAX_BYTES );

		if ( ! is_string( $raw ) || '' === $raw ) {
			return $empty;
		}

		$start = strpos( $raw, '{' );
		$end   = strrpos( $raw, '}' );

		if ( false === $start || false === $end || $end < $start ) {
			return $empty;
		}

		$data = json_decode( substr( $raw, $start, $end - $start + 1 ), true );

		if ( ! is_array( $data ) ) {
			return $empty;
		}

		$bypass = array();

		foreach ( (array) ( $data['bypass'] ?? array() ) as $reason => $count ) {
			$reason = (string) $reason;

			// The reason ends up as a table cell: keep it to the shape the engine
			// writes, so a damaged file cannot inject markup or huge strings.
			if ( 1 !== preg_match( '/^[a-z0-9][a-z0-9-]{0,40}$/', $reason ) ) {
				continue;
			}

			$bypass[ $reason ] = max( 0, (int) $count );
		}

		arsort( $bypass );

		$hit    = max( 0, (int) ( $data['hit'] ?? 0 ) );
		$miss   = max( 0, (int) ( $data['miss'] ?? 0 ) );
		$stored = max( 0, (int) ( $data['stored'] ?? 0 ) );

		return array(
			'readable'   => true,
			'since'      => max( 0, (int) ( $data['since'] ?? 0 ) ),
			'generation' => max( 0, (int) ( $data['generation'] ?? 0 ) ),
			'hit'        => $hit,
			'miss'       => $miss,
			'stored'     => $stored,
			'bypass'     => $bypass,
			'total'      => $hit + $miss + $stored + array_sum( $bypass ),
		);
	}

	/**
	 * Everything the panel and `wp we-cache status` print, already formatted.
	 *
	 * @return array{readable: bool, hit: int, miss: int, stored: int, rate: float, total: int, visitas: int, bypass: array<string, int>, since: string}
	 */
	public static function summary(): array {
		$counters = self::read();
		$visits   = $counters['hit'] + $counters['miss'];

		return array(
			'readable' => $counters['readable'],
			'hit'      => $counters['hit'],
			'miss'     => $counters['miss'],
			'stored'   => $counters['stored'],
			'rate'     => $visits > 0 ? round( ( $counters['hit'] / $visits ) * 100, 1 ) : 0.0,
			'total'    => $counters['total'],
			'visitas'  => $visits,
			'bypass'   => $counters['bypass'],
			'since'    => $counters['since'] > 0
				? (string) wp_date( 'd/m/Y H:i', $counters['since'] )
				: '',
		);
	}

	/**
	 * Human label for a bypass reason the engine recorded.
	 */
	public static function reason_label( string $reason ): string {
		$labels = array(
			'session-cookie'        => 'Visitante con sesión iniciada',
			'query-string'          => 'URL con parámetros (búsqueda, feed, campaña)',
			'method-post'           => 'Envío de formulario (POST)',
			'method-head'           => 'Petición HEAD',
			'excluded-path'         => 'Ruta excluida (admin, login, REST, feed)',
			'http-auth'             => 'Sitio protegido con contraseña',
			'not-a-page'            => 'Archivo estático, no es una página',
			'not-html'              => 'El navegador no pidió HTML',
			'donotcachepage'        => 'La propia página pidió no cachearse',
			'non-canonical'         => 'URL no canónica (se deja a WordPress)',
			'unknown-host'          => 'Dominio que no es el del sitio',
			'wp-cli'                => 'Pedido de WP-CLI',
			'multisite-unsupported' => 'Multisitio no soportado en v1',
			'disabled'              => 'Motor apagado (solo-log)',
			'stored'                => 'Página guardada',
		);

		return $labels[ $reason ] ?? $reason;
	}

	/**
	 * Remove the counters file. Used by uninstall and by a generation reset.
	 */
	public static function delete(): bool {
		$path = self::path();

		if ( ! is_file( $path ) ) {
			return true;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
		return @unlink( $path );
	}
}
