<?php
/**
 * Shared state of a drop-in test: one temporary site root, one configuration
 * file and the inspection helpers both transports use.
 *
 * `drop-in/advanced-cache.php` runs before WordPress and cannot be loaded by the
 * test process (it exits when it serves a hit), so every case runs against a
 * copy of the file inside a temporary directory. The cache root is the copy's
 * own `cache/we-cache`, and `ABSPATH`/`WP_CONTENT_DIR` point inside the same
 * tree: a test can never touch a real `wp-content`.
 *
 * Two transports extend this class:
 *
 * - `DropInHarness` runs the drop-in in a plain PHP subprocess. It is the cheap
 *   way to observe decisions, keys and stored files.
 * - `DropInHttpHarness` serves the same trees through PHP's built-in web server,
 *   which is the only transport where `header()` and `headers_list()` behave as
 *   they do in production, so response headers can be asserted.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\DropIn;

abstract class DropInState {

	/** Fake page body: distinctive enough to prove which page a hit served. */
	public const HOME_HTML = "<!doctype html>\n<html><head><title>Home LSC</title></head><body><h1>Home LSC</h1></body></html>\n";

	/** Generation the harness pins, so page paths are stable across cases. */
	public const GENERATION = 7;

	/** Log name the harness pins in config.php, so the harness knows its path. */
	public const LOG_NAME = 'log-0123456789abcdef.php';

	/** Host the allowed-host list contains by default. */
	public const HOST = 'example.com';

	/** Runtime configuration schema the engine expects (G1.8). */
	public const SCHEMA = 2;

	/** Line every file under `private/` starts with, so a direct request prints nothing. */
	public const PRIVATE_GUARD = "<?php exit; ?>\n";

	/** Aggregated counters the drop-in keeps, relative to the cache root (G2.9). */
	public const STATS_FILE = 'private/stats.php';

	protected string $tmp;

	protected string $root;

	protected bool $cleaned = false;

	public function __construct() {
		$this->tmp  = self::make_temp_dir();
		$this->root = $this->tmp . '/cache/we-cache';

		if ( ! copy( WE_CACHE_DROPIN_FILE, $this->tmp . '/advanced-cache.php' ) ) {
			throw new \RuntimeException( 'could not copy the drop-in into ' . $this->tmp );
		}
	}

	public function root(): string {
		return $this->root;
	}

	public function temp_dir(): string {
		return $this->tmp;
	}

	/**
	 * Turn the engine on: the full runtime configuration plus, while the
	 * pre-G1 engine is still in place, the legacy switch and generation files so
	 * every case exercises the same code the site runs.
	 *
	 * @param array<string, mixed> $overrides Configuration keys to override.
	 * @param bool                 $legacy    Also write the 0.3.0 switch files.
	 */
	public function enable( array $overrides = array(), bool $legacy = true ): void {
		$config = array_merge(
			array(
				'schema'        => self::SCHEMA,
				'active'        => true,
				'multisite'     => false,
				'generation'    => self::GENERATION,
				'hosts'         => array( self::HOST ),
				'trusted_proxy' => false,
				'ttl'           => 36000,
				'max_bytes'     => 524288000,
				'debug_until'   => time() + 600,
				'log_file'      => self::LOG_NAME,
				'options'       => array(
					'preload_hero'   => false,
					'css_patterns'   => array(),
					'defer_external' => false,
				),
			),
			$overrides
		);

		$this->write_config( $config );

		if ( $legacy ) {
			$this->put( $this->root . '/enabled', '' );
			$this->put( $this->root . '/generation.txt', (string) self::GENERATION . "\n" );
		} else {
			// An engine that only knows config.php: the switch files the constructor
			// wrote must not be left behind, or the case would not prove anything.
			foreach ( array( 'enabled', 'generation.txt', 'options.json' ) as $legacy_file ) {
				if ( is_file( $this->root . '/' . $legacy_file ) ) {
					@unlink( $this->root . '/' . $legacy_file );
				}
			}
		}

		$this->write_runner();
	}

	/**
	 * Merge keys into the stored runtime configuration.
	 *
	 * @param array<string, mixed> $overrides Keys to merge.
	 */
	public function set_config( array $overrides ): void {
		$this->write_config( array_merge( $this->read_config(), $overrides ) );
	}

	/**
	 * Remove keys from the stored runtime configuration, so a case can observe the
	 * engine's own default instead of the value the harness states.
	 *
	 * @param list<string> $keys Keys to remove.
	 */
	public function unset_config( array $keys ): void {
		$config = $this->read_config();

		foreach ( $keys as $key ) {
			unset( $config[ $key ] );
		}

		$this->write_config( $config );
	}

	/**
	 * Flip the serving switch, exactly as deactivation does (G1.4).
	 */
	public function disable_engine(): void {
		$this->set_config( array( 'active' => false ) );
	}

	/**
	 * Turn the decision log on or off without touching the rest of the config.
	 */
	public function set_debug( bool $enabled ): void {
		$this->set_config( array( 'debug_until' => $enabled ? time() + 600 : 0 ) );
	}

	/**
	 * Write the 0.3.0 on-disk artifacts an upgrade has to migrate (G1.8).
	 *
	 * @param array<string, mixed> $state Values to write.
	 */
	public function write_legacy_state( array $state = array() ): void {
		$state = array_merge(
			array(
				'enabled'    => true,
				'generation' => self::GENERATION,
				'options'    => array( 'preload_hero' => true ),
				'log'        => "legacy\tline\n",
				'meta_json'  => true,
			),
			$state
		);

		if ( $state['enabled'] ) {
			$this->put( $this->root . '/enabled', '' );
		}

		$this->put( $this->root . '/generation.txt', (string) $state['generation'] . "\n" );
		$this->put( $this->root . '/options.json', (string) json_encode( $state['options'] ) );
		$this->put( $this->root . '/log.txt', (string) $state['log'] );

		if ( $state['meta_json'] ) {
			$dir = $this->root . '/pages/0f';
			$this->put( $dir . '/0fa53f9bd86eadf919166e6d4fb36d4d.html.meta.json', '{"path":"/"}' );
		}
	}

	/**
	 * The stored runtime configuration, as the engine sees it.
	 *
	 * @return array<string, mixed>
	 */
	public function read_config(): array {
		$file = $this->root . '/config.php';

		if ( ! is_file( $file ) ) {
			return array();
		}

		ob_start();
		$data = include $file;
		ob_end_clean();

		return is_array( $data ) ? $data : array();
	}

	/**
	 * Stored page files, relative to the cache root, sorted.
	 *
	 * @return list<string>
	 */
	public function page_files(): array {
		$found = array();
		$base  = $this->root . '/pages';

		if ( ! is_dir( $base ) ) {
			return $found;
		}

		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $base, \FilesystemIterator::SKIP_DOTS ) );

		foreach ( $iterator as $file ) {
			if ( $file instanceof \SplFileInfo && $file->isFile() ) {
				$found[] = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $base ) + 1 ) );
			}
		}

		sort( $found );

		return $found;
	}

	/**
	 * Stored page bodies only, excluding sidecars and guard files.
	 *
	 * Both names are recognised on purpose: the deployed engine stored `.html`
	 * and G1.8 moves it to a PHP-guarded `.php`, and the same helpers have to
	 * describe the tree before and after that change.
	 *
	 * @return list<string>
	 */
	public function stored_pages(): array {
		return array_values(
			array_filter(
				$this->page_files(),
				static function ( string $name ): bool {
					if ( str_ends_with( $name, '.meta.php' ) || str_ends_with( $name, 'index.php' ) ) {
						return false;
					}

					return str_ends_with( $name, '.html' ) || str_ends_with( $name, '.php' );
				}
			)
		);
	}

	/**
	 * Create a directory inside the harness tree.
	 */
	public function mkdir( string $path ): void {
		if ( ! is_dir( $path ) ) {
			$this->put( $path . '/.keep', '' );
		}
	}

	/**
	 * The aggregated counters of `private/stats.php` (G2.9), both raw and decoded.
	 *
	 * @return array{raw: string, data: array<string, mixed>}
	 */
	public function stats(): array {
		$file = $this->root . '/' . self::STATS_FILE;

		if ( ! is_file( $file ) ) {
			return array(
				'raw'  => '',
				'data' => array(),
			);
		}

		$raw  = (string) file_get_contents( $file );
		$json = str_starts_with( $raw, self::PRIVATE_GUARD ) ? substr( $raw, strlen( self::PRIVATE_GUARD ) ) : $raw;
		$data = json_decode( trim( $json ), true );

		return array(
			'raw'  => $raw,
			'data' => is_array( $data ) ? $data : array(),
		);
	}

	/**
	 * Prepare a counters file, exactly as a previous run would have left it.
	 *
	 * @param array<string, mixed> $data Counters to store.
	 */
	public function write_stats( array $data ): void {
		$this->put( $this->root . '/' . self::STATS_FILE, self::PRIVATE_GUARD . (string) json_encode( $data ) );
	}

	/**
	 * Decision-log lines, without the trailing newline.
	 *
	 * @return list<string>
	 */
	public function log_lines(): array {
		$file = $this->root . '/private/' . self::LOG_NAME;

		if ( ! is_file( $file ) ) {
			return array();
		}

		$lines = array_values( array_filter( explode( "\n", (string) file_get_contents( $file ) ) ) );

		return array_map( static fn( string $line ): string => (string) $line, $lines );
	}

	/**
	 * Second column of the log lines: the recorded event.
	 *
	 * @return list<string>
	 */
	public function logged_events(): array {
		$events = array();

		foreach ( $this->log_lines() as $line ) {
			$parts = explode( "\t", $line );

			if ( isset( $parts[1] ) ) {
				$events[] = $parts[1];
			}
		}

		return $events;
	}

	/**
	 * The last recorded event, or '' when nothing was logged.
	 */
	public function last_event(): string {
		$events = $this->logged_events();

		return array() === $events ? '' : (string) end( $events );
	}

	/**
	 * The single stored page of this root.
	 *
	 * @return string Path relative to the cache root.
	 */
	public function single_stored_page(): string {
		$pages = $this->stored_pages();

		if ( count( $pages ) !== 1 ) {
			throw new \RuntimeException( 'expected exactly one stored page, got: ' . implode( ', ', $pages ) );
		}

		return $pages[0];
	}

	/**
	 * Body of a stored page, with the PHP guard prefix removed.
	 */
	public function stored_body( string $relative ): string {
		$file = $this->root . '/pages/' . $relative;

		if ( ! is_file( $file ) ) {
			throw new \RuntimeException( 'no such stored page: ' . $relative );
		}

		$contents = (string) file_get_contents( $file );
		$guard    = "<?php exit; ?>\n";

		if ( str_starts_with( $contents, $guard ) ) {
			$contents = substr( $contents, strlen( $guard ) );
		}

		return $contents;
	}

	/**
	 * Metadata of a stored page, as the sidecar returns it.
	 *
	 * @return array<string, mixed>
	 */
	public function stored_meta( string $relative ): array {
		$file = $this->root . '/pages/' . $relative . '.meta.php';

		if ( ! is_file( $file ) ) {
			return array();
		}

		ob_start();
		$data = include $file;
		ob_end_clean();

		return is_array( $data ) ? $data : array();
	}

	/**
	 * Removes the temporary tree. Safe to call twice.
	 */
	public function cleanup(): void {
		if ( $this->cleaned ) {
			return;
		}

		$this->cleaned = true;
		self::delete_tree( $this->tmp );
	}

	public function __destruct() {
		$this->cleanup();
	}

	/**
	 * Writes the router/runner file of the transport.
	 */
	abstract protected function write_runner(): void;

	/**
	 * @param array<string, mixed> $config Complete runtime configuration.
	 */
	protected function write_config( array $config ): void {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Generating a PHP config file, not debug output.
		$contents = "<?php\nreturn " . var_export( $config, true ) . ";\n";

		$this->put( $this->root . '/config.php', $contents );
	}

	protected function put( string $path, string $contents ): void {
		$dir = dirname( $path );

		if ( ! is_dir( $dir ) && ! mkdir( $dir, 0777, true ) && ! is_dir( $dir ) ) {
			throw new \RuntimeException( 'could not create ' . $dir );
		}

		if ( false === file_put_contents( $path, $contents ) ) {
			throw new \RuntimeException( 'could not write ' . $path );
		}
	}

	/**
	 * Query string of a case's URI, as a real request would carry it.
	 */
	protected static function query_of( string $uri ): string {
		if ( ! str_contains( $uri, '?' ) ) {
			return '';
		}

		$query = substr( $uri, strpos( $uri, '?' ) + 1 );
		$hash  = strpos( $query, '#' );

		return false === $hash ? $query : substr( $query, 0, $hash );
	}

	/**
	 * The stand-in WordPress state a case asks for, as the runner reads it.
	 *
	 * @param array<string, mixed> $fixture The request case.
	 * @return array<string, mixed>
	 */
	protected static function wp_state( array $fixture ): array {
		return isset( $fixture['wp_state'] ) && is_array( $fixture['wp_state'] ) ? $fixture['wp_state'] : array();
	}

	protected static function make_temp_dir(): string {
		$base = sys_get_temp_dir() . '/we-cache-dropin-' . bin2hex( random_bytes( 6 ) );

		if ( ! mkdir( $base, 0777, true ) && ! is_dir( $base ) ) {
			throw new \RuntimeException( 'could not create ' . $base );
		}

		return str_replace( '\\', '/', $base );
	}

	/**
	 * Recursive delete confined to the harness prefix, so a mistake can never
	 * remove something outside the temporary directory this class created.
	 */
	protected static function delete_tree( string $path ): void {
		$prefix = str_replace( '\\', '/', sys_get_temp_dir() ) . '/we-cache-dropin-';

		if ( ! str_starts_with( str_replace( '\\', '/', $path ), $prefix ) ) {
			throw new \RuntimeException( 'refusing to delete outside the harness temp root: ' . $path );
		}

		if ( ! is_dir( $path ) ) {
			return;
		}

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $iterator as $item ) {
			if ( ! $item instanceof \SplFileInfo ) {
				continue;
			}

			if ( $item->isDir() ) {
				@rmdir( $item->getPathname() );
				continue;
			}

			@unlink( $item->getPathname() );
		}

		@rmdir( $path );
	}
}
