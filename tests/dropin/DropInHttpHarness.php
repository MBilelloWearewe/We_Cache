<?php
/**
 * Real-HTTP transport for the page-cache drop-in.
 *
 * The CLI transport cannot observe response headers: PHP's CLI SAPI stores none,
 * so `headers_list()` is always empty and `header()` is a no-op. Half of the
 * security fixes of G1 are about headers (Content-Type replay, no cache-state
 * announcement), so those cases need a SAPI that behaves like the one under
 * WordPress. This harness starts PHP's built-in web server with a router that
 * boots the drop-in for one case, then drives it over a real socket.
 *
 * The document root is the same temporary tree `DropInState` builds, so the
 * cache root, `ABSPATH` and `WP_CONTENT_DIR` stay inside it. PHP warnings from
 * the request are captured into a per-case error log and reported through
 * `DropInRun::$stderr`, so a warning never passes as a silent success.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\DropIn;

final class DropInHttpHarness extends DropInState {

	private int $port = 0;

	private string $router = '';

	/** @var resource|null */
	private $process = null;

	private string $error_log = '';

	private string $server_log = '';

	public function __construct() {
		parent::__construct();

		$this->router     = $this->tmp . '/router.php';
		$this->error_log  = $this->tmp . '/php-errors.log';
		$this->server_log = $this->tmp . '/server.log';

		$this->enable();
		$this->port = self::free_port();
		$this->start();
	}

	public function port(): int {
		return $this->port;
	}

	/**
	 * Requests one case through the running server.
	 *
	 * @param string               $uri              Raw REQUEST_URI, as sent by a client.
	 * @param array<string, mixed> $server           Extra $_SERVER values for this request.
	 * @param string               $html             Body the "site" prints on a miss.
	 * @param int                  $status           HTTP status the request ends with.
	 * @param list<string>         $response_headers Headers the "site" sends.
	 * @param array<string, mixed> $wp_state         Stand-in WordPress state.
	 * @param array<string, mixed> $constants        Constants the case defines.
	 * @param array<string, mixed> $cookies          Visitor cookies for this request.
	 * @param array<string, mixed> $late_constants   Constants defined after the drop-in
	 *                                               booted: the WordPress timing of a
	 *                                               theme that defines DONOTCACHEPAGE.
	 * @param array<string, mixed> $options          Scenario switches: `request_headers`
	 *                                               (extra request lines, for the
	 *                                               conditional requests of G3.5),
	 *                                               `scenario` and `late_config`
	 *                                               (configuration written while the
	 *                                               page renders, G3.4).
	 *
	 * @throws \RuntimeException When the server does not answer.
	 */
	public function run(
		string $uri,
		array $server = array(),
		string $html = self::HOME_HTML,
		int $status = 200,
		array $response_headers = array(),
		array $wp_state = array(),
		array $constants = array(),
		array $cookies = array(),
		array $late_constants = array(),
		array $options = array()
	): DropInRun {
		$defaults = array(
			'REQUEST_METHOD'  => 'GET',
			'REQUEST_URI'     => $uri,
			'HTTP_HOST'       => self::HOST,
			'HTTP_ACCEPT'     => 'text/html,application/xhtml+xml',
			'QUERY_STRING'    => self::query_of( $uri ),
			'SCRIPT_NAME'     => '/index.php',
			'SERVER_PORT'     => '443',
			'SERVER_PROTOCOL' => 'HTTP/1.1',
		);

		// WordPress always sends a Content-Type. When a case does not say which
		// one, it gets the ordinary HTML response, so a case only has to name the
		// headers it is actually about. The truly header-less response — the one
		// only PHP's CLI SAPI can produce — is covered by StoreCharacterisationTest.
		$headers = array();
		$typed   = false;

		foreach ( $response_headers as $response_header ) {
			$headers[] = $response_header;

			if ( str_starts_with( strtolower( trim( (string) $response_header ) ), 'content-type:' ) ) {
				$typed = true;
			}
		}

		if ( ! $typed ) {
			$headers[] = 'Content-Type: text/html; charset=UTF-8';
		}

		$case = array(
			'root'           => $this->root,
			'abspath'        => $this->tmp . '/abspath/',
			'wp_content_dir' => $this->tmp . '/wp-content',
			'dropin'         => $this->tmp . '/advanced-cache.php',
			'server'         => array_merge( $defaults, $server, array( 'REQUEST_URI' => $uri ) ),
			'cookies'        => $cookies,
			'late_constants' => $late_constants,
			'scenario'       => (string) ( $options['scenario'] ?? '' ),
			'late_config'    => (array) ( $options['late_config'] ?? array() ),
			'pipeline'       => (string) ( $options['pipeline'] ?? '' ),
			'html'           => $html,
			'status'         => $status,
			'headers'        => $headers,
			'wp_state'       => $wp_state,
			'constants'      => $constants,
			'log'            => $this->error_log,
		);

		$case_file = $this->tmp . '/case.json';

		if ( false === file_put_contents( $case_file, (string) json_encode( $case ) ) ) {
			throw new \RuntimeException( 'could not write ' . $case_file );
		}

		// The error log is per request: whatever the previous case logged is
		// already gone from the report.
		$this->put( $this->error_log, '' );

		$raw = $this->request( '/__we_cache_run', (array) ( $options['request_headers'] ?? array() ) );

		if ( '' === $raw ) {
			throw new \RuntimeException( 'the drop-in server did not answer; server log: ' . trim( (string) file_get_contents( $this->server_log ) ) );
		}

		$parsed = self::parse_response( $raw );
		$stderr = trim( (string) file_get_contents( $this->error_log ) );

		return new DropInRun( $parsed['body'], $stderr, 0, $parsed['status'], $parsed['headers'] );
	}

	/**
	 * Ask the server for a file directly, without booting the drop-in.
	 *
	 * This is the local equivalent of the nginx check: what does a host that
	 * ignores `.htaccess` hand to a visitor who knows the path?
	 */
	public function fetch( string $path ): DropInRun {
		$raw = $this->request( $path );

		if ( '' === $raw ) {
			throw new \RuntimeException( 'the drop-in server did not answer ' . $path );
		}

		$parsed = self::parse_response( $raw );

		return new DropInRun( $parsed['body'], '', 0, $parsed['status'], $parsed['headers'] );
	}

	public function cleanup(): void {
		$this->stop();

		parent::cleanup();
	}

	public function __destruct() {
		$this->stop();

		parent::__destruct();
	}

	protected function write_runner(): void {
		$router = <<<'PHP'
<?php
/**
 * One request to the drop-in copy, served by PHP's built-in web server.
 * Generated by tests/dropin/DropInHttpHarness.php.
 */

declare(strict_types=1);

// A request for a real file under the site's cache root is served by PHP's
// built-in server itself, exactly like nginx would: this is how the suite proves
// that config.php, the sidecars and the cached pages hand back nothing.
$we_cache_request_path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);

if (str_starts_with($we_cache_request_path, '/cache/')) {
	return false;
}

$we_cache_case_file = __DIR__ . '/case.json';
$we_cache_case      = json_decode((string) @file_get_contents($we_cache_case_file), true);

if (!is_array($we_cache_case)) {
	http_response_code(500);
	echo 'router: unreadable case file';

	return;
}

define('ABSPATH', (string) $we_cache_case['abspath']);
define('WP_CONTENT_DIR', (string) $we_cache_case['wp_content_dir']);

// Forwarded for the harness: the drop-in derives its root from __DIR__ by default.
define('WE_CACHE_ROOT', (string) $we_cache_case['root']);

foreach ((array) $we_cache_case['constants'] as $we_cache_name => $we_cache_value) {
	if (!defined((string) $we_cache_name)) {
		define((string) $we_cache_name, $we_cache_value);
	}
}

// Stand-in WordPress state: real WordPress defines these while it loads, and the
// drop-in only calls them when they exist.
$GLOBALS['we_cache_case_state'] = (array) $we_cache_case['wp_state'];

// The store-time pipeline the plugin registers once WordPress is loaded
// (`plugin/src/Integration/README.md` §3): the drop-in must call exactly this
// callable, once per stored page, with the cache variant as the device.
$we_cache_pipeline_mode = (string) ($we_cache_case['pipeline'] ?? '');

if ('throw' === $we_cache_pipeline_mode) {
	$GLOBALS['we_cache_html_pipeline'] = static function (string $html, string $device): string {
		throw new RuntimeException('pipeline exploded');
	};
} elseif ('mark' === $we_cache_pipeline_mode) {
	$GLOBALS['we_cache_html_pipeline'] = static function (string $html, string $device): string {
		return str_replace('</body>', '<!-- pipeline:' . $device . ' --></body>', $html);
	};
} elseif ('record' === $we_cache_pipeline_mode) {
	$GLOBALS['we_cache_html_pipeline'] = static function (string $html, string $device) use ($we_cache_case): string {
		@file_put_contents((string) $we_cache_case['root'] . '/pipeline-calls.log', $device . "\n", FILE_APPEND);

		return $html;
	};
}

if (!function_exists('is_user_logged_in')) {
	function is_user_logged_in(): bool {
		return !empty($GLOBALS['we_cache_case_state']['logged_in']);
	}
}

if (!function_exists('is_preview')) {
	function is_preview(): bool {
		return !empty($GLOBALS['we_cache_case_state']['preview']);
	}
}

if (!function_exists('post_password_required')) {
	function post_password_required(): bool {
		return !empty($GLOBALS['we_cache_case_state']['password_required']);
	}
}

// WordPress timing, part one: `wp-settings.php` loads `wp-includes/plugin.php`
// (line 53) BEFORE it includes `advanced-cache.php` (line 100), so `add_action`,
// `did_action` and `do_action` exist on every request the drop-in sees in
// production -- including the hits, where the drop-in never returns and
// WordPress never starts. A registry with the same shape mirrors that, because it
// decides whether work deferred to the `shutdown` action ever runs (B2).
if (!function_exists('add_action')) {
	$GLOBALS['we_cache_hooks'] = array();
	$GLOBALS['we_cache_fired'] = array();

	function add_action($hook, $callback, $priority = 10, $args = 1): bool {
		$GLOBALS['we_cache_hooks'][(string) $hook][(int) $priority][] = array($callback, (int) $args);

		return true;
	}

	function did_action($hook): int {
		return (int) ($GLOBALS['we_cache_fired'][(string) $hook] ?? 0);
	}

	function do_action($hook, ...$args): void {
		$hook = (string) $hook;
		$GLOBALS['we_cache_fired'][$hook] = (int) ($GLOBALS['we_cache_fired'][$hook] ?? 0) + 1;

		$priorities = $GLOBALS['we_cache_hooks'][$hook] ?? array();
		ksort($priorities);

		foreach ($priorities as $callbacks) {
			foreach ($callbacks as $entry) {
				call_user_func_array($entry[0], array_slice($args, 0, $entry[1] > 0 ? $entry[1] : null));
			}
		}
	}

	// WordPress fires the `shutdown` action from its own shutdown handler, which
	// `wp-settings.php` registers (line 166) long after `advanced-cache.php`. A
	// request that never gets there -- every hit -- never fires it.
	function we_cache_do_wp_shutdown(): void {
		do_action('shutdown');
	}
}

// PHP warnings must never reach the visitor: they go to the harness instead,
// where a test fails on them.
ini_set('display_errors', '0');

set_error_handler(
	static function (int $severity, string $message, string $file, int $line) use ($we_cache_case): bool {
		@file_put_contents((string) $we_cache_case['log'], sprintf("%s in %s:%d\n", $message, $file, $line), FILE_APPEND);

		return true;
	}
);

$_SERVER = array_merge((array) $_SERVER, (array) $we_cache_case['server']);
$_COOKIE = (array) $we_cache_case['cookies'];

http_response_code((int) $we_cache_case['status']);

require (string) $we_cache_case['dropin'];

// WordPress timing, part two: reaching this line means the drop-in did not serve a
// hit, so WordPress itself is running this request. Its shutdown handler is
// registered after the drop-in's own, exactly as in `wp-settings.php`, and it is
// the only thing that fires the `shutdown` action.
register_shutdown_function('we_cache_do_wp_shutdown');

// WordPress timing: a theme or plugin can define DONOTCACHEPAGE while it renders,
// which is after the drop-in decided the request was eligible.
foreach ((array) $we_cache_case['late_constants'] as $we_cache_name => $we_cache_value) {
	if (!defined((string) $we_cache_name)) {
		define((string) $we_cache_name, $we_cache_value);
	}
}

// A configuration change that lands while the page renders: how a purge from
// another request reaches a store that is already in flight (G3.4).
$we_cache_late = (array) ($we_cache_case['late_config'] ?? array());

if (array() !== $we_cache_late) {
	$we_cache_config_file = (string) $we_cache_case['root'] . '/config.php';
	$we_cache_current     = array();

	if (is_file($we_cache_config_file)) {
		ob_start();
		$we_cache_loaded = include $we_cache_config_file;
		ob_end_clean();

		if (is_array($we_cache_loaded)) {
			$we_cache_current = $we_cache_loaded;
		}
	}

	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Generating a PHP config file, not debug output.
	file_put_contents($we_cache_config_file, "<?php\nreturn " . var_export(array_merge($we_cache_current, $we_cache_late), true) . ";\n");
}

// A named request shape. `clean` reproduces a theme that throws away what it
// already printed (G3.6): the discarded bytes must not reach the stored page.
if ('clean' === (string) ($we_cache_case['scenario'] ?? '')) {
	echo "<p>discarded</p>\n";
	ob_clean();
}

foreach ((array) $we_cache_case['headers'] as $we_cache_header) {
	header((string) $we_cache_header);
}

echo (string) $we_cache_case['html'];
PHP;

		$this->put( $this->router, $router );
	}

	private function start(): void {
		$descriptors = array(
			0 => array( 'file', $this->tmp . '/server-stdin.log', 'a' ),
			1 => array( 'file', $this->server_log, 'a' ),
			2 => array( 'file', $this->server_log, 'a' ),
		);

		$process = proc_open(
			array( WE_CACHE_PHP_BINARY, '-d', 'error_reporting=E_ALL', '-d', 'display_errors=0', '-S', '127.0.0.1:' . $this->port, $this->router ),
			$descriptors,
			$pipes,
			$this->tmp
		);

		if ( ! is_resource( $process ) ) {
			throw new \RuntimeException( 'could not start the drop-in server on port ' . $this->port );
		}

		$this->process = $process;

		$deadline = microtime( true ) + 5.0;

		while ( microtime( true ) < $deadline ) {
			$probe = @fsockopen( '127.0.0.1', $this->port, $errno, $errstr, 0.2 );

			if ( is_resource( $probe ) ) {
				fclose( $probe );

				return;
			}

			usleep( 20000 );
		}

		throw new \RuntimeException(
			'the drop-in server did not start on port ' . $this->port . '; server log: ' . trim( (string) file_get_contents( $this->server_log ) )
		);
	}

	private function stop(): void {
		if ( ! is_resource( $this->process ) ) {
			return;
		}

		proc_terminate( $this->process );
		proc_close( $this->process );

		$this->process = null;
	}

	/**
	 * One raw request to the running server.
	 *
	 * @param string       $path            Path to request.
	 * @param list<string> $request_headers Extra request header lines.
	 */
	private function request( string $path = '/__we_cache_run', array $request_headers = array() ): string {
		$handle = @fsockopen( '127.0.0.1', $this->port, $errno, $errstr, 3 );

		if ( ! is_resource( $handle ) ) {
			return '';
		}

		$request = 'GET ' . $path . " HTTP/1.1\r\n"
			. 'Host: ' . self::HOST . "\r\n"
			. "Accept: */*\r\n";

		foreach ( $request_headers as $request_header ) {
			$request .= trim( (string) $request_header ) . "\r\n";
		}

		$request .= "Connection: close\r\n\r\n";

		fwrite( $handle, $request );

		$raw = (string) stream_get_contents( $handle );

		fclose( $handle );

		return $raw;
	}

	/**
	 * Split an HTTP/1.1 response into status, headers and body.
	 *
	 * @return array{status: int, headers: array<string, list<string>>, body: string}
	 */
	private static function parse_response( string $raw ): array {
		$split = strpos( $raw, "\r\n\r\n" );

		if ( false === $split ) {
			return array(
				'status'  => 0,
				'headers' => array(),
				'body'    => $raw,
			);
		}

		$head = substr( $raw, 0, $split );
		$body = substr( $raw, $split + 4 );

		$lines   = explode( "\r\n", $head );
		$status  = 0;
		$headers = array();

		foreach ( $lines as $index => $line ) {
			if ( 0 === $index ) {
				if ( preg_match( '#^HTTP/\d\.\d\s+(\d{3})#', $line, $matches ) ) {
					$status = (int) $matches[1];
				}

				continue;
			}

			$colon = strpos( $line, ':' );

			if ( false === $colon ) {
				continue;
			}

			$name  = strtolower( trim( substr( $line, 0, $colon ) ) );
			$value = trim( substr( $line, $colon + 1 ) );

			$headers[ $name ][] = $value;
		}

		return array(
			'status'  => $status,
			'headers' => $headers,
			'body'    => $body,
		);
	}

	/**
	 * A free TCP port on the loopback interface.
	 */
	private static function free_port(): int {
		$socket = stream_socket_server( 'tcp://127.0.0.1:0', $errno, $errstr );

		if ( ! is_resource( $socket ) ) {
			throw new \RuntimeException( 'could not reserve a port: ' . $errstr );
		}

		$name = (string) stream_socket_get_name( $socket, false );
		fclose( $socket );

		$colon = strrpos( $name, ':' );

		if ( false === $colon ) {
			throw new \RuntimeException( 'could not read the reserved port from ' . $name );
		}

		return (int) substr( $name, $colon + 1 );
	}
}
