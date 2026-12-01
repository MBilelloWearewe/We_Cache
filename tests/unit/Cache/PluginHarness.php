<?php
/**
 * Subprocess harness for the plugin classes that own on-disk state.
 *
 * `Engine`, `RuntimeConfig`, `Gc`, `Upgrade`, `Options`, `Config` and `Dropin`
 * all read and write inside `WP_CONTENT_DIR`, which is a constant: a normal
 * in-process unit test would need one fixed directory for the whole run and
 * could not test two concurrent writers. Every case therefore runs in its own
 * PHP subprocess with its own temporary `ABSPATH` and `WP_CONTENT_DIR`, plus the
 * handful of WordPress functions these classes call.
 *
 * The stand-ins are deliberately small and honest: options live in a JSON file
 * so the test can read what the code stored, cron events are tracked in memory
 * and echoed back, and capability/multisite/super-admin answers come from the
 * flags the test passes in.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Cache;

final class PluginHarness {

	private string $tmp;

	private string $runner;

	/** @var array<string, mixed> */
	private array $flags;

	private bool $cleaned = false;

	/**
	 * @param array<string, mixed> $flags WordPress stand-in state: `multisite`,
	 *                                    `super_admin`, `host`, `capabilities`,
	 *                                    `is_admin`.
	 */
	public function __construct( array $flags = array() ) {
		$this->tmp   = self::make_temp_dir();
		$this->flags = array_merge(
			array(
				'multisite'    => false,
				'super_admin'  => false,
				'host'         => 'example.com',
				'capabilities' => array(),
				'is_admin'     => true,
			),
			$flags
		);

		$this->runner = $this->tmp . '/runner.php';

		$this->mkdir( $this->abspath() );
		$this->mkdir( $this->wp_content() );
		$this->write( $this->tmp . '/options.json', '{}' );
		$this->write_runner();
	}

	public function temp_dir(): string {
		return $this->tmp;
	}

	public function abspath(): string {
		return $this->tmp . '/abspath/';
	}

	public function wp_content(): string {
		return $this->tmp . '/wp-content';
	}

	public function cache_root(): string {
		return $this->wp_content() . '/cache/we-cache';
	}

	/**
	 * Absolute path of a file inside the temporary tree, written if asked.
	 */
	public function path( string $relative ): string {
		return $this->tmp . '/' . ltrim( $relative, '/' );
	}

	public function write( string $absolute, string $contents ): void {
		$this->mkdir( dirname( $absolute ) );
		file_put_contents( $absolute, $contents );
	}

	public function mkdir( string $absolute ): void {
		if ( ! is_dir( $absolute ) && ! mkdir( $absolute, 0777, true ) && ! is_dir( $absolute ) ) {
			throw new \RuntimeException( 'could not create ' . $absolute );
		}
	}

	/**
	 * Seed the option table the stand-ins read and write.
	 *
	 * @param array<string, mixed> $options Option name => value.
	 */
	public function set_options( array $options ): void {
		$this->write( $this->tmp . '/options.json', (string) json_encode( $options ) );
	}

	/**
	 * Current option table, as the last run left it.
	 *
	 * @return array<string, mixed>
	 */
	public function options(): array {
		$file = $this->tmp . '/options.json';

		if ( ! is_file( $file ) ) {
			return array();
		}

		$data = json_decode( (string) file_get_contents( $file ), true );

		return is_array( $data ) ? $data : array();
	}

	/**
	 * Run one PHP snippet in the prepared environment.
	 *
	 * The snippet is plain PHP without an opening tag and may `return` an array,
	 * which comes back under `data`.
	 *
	 * @return array{data: mixed, options: array<string, mixed>, cron: array<string, int>}
	 */
	public function run( string $php ): array {
		$process = $this->start( $php );

		$stdout = (string) stream_get_contents( $process['pipes'][1] );
		$stderr = (string) stream_get_contents( $process['pipes'][2] );

		fclose( $process['pipes'][1] );
		fclose( $process['pipes'][2] );

		$exit = proc_close( $process['handle'] );

		$result = json_decode( $stdout, true );

		if ( ! is_array( $result ) ) {
			throw new \RuntimeException(
				'plugin subprocess produced no JSON (exit ' . $exit . '): ' . trim( $stdout . "\n" . $stderr )
			);
		}

		if ( 0 !== $exit ) {
			throw new \RuntimeException( 'plugin subprocess failed (exit ' . $exit . '): ' . trim( $stderr ) );
		}

		return $result;
	}

	/**
	 * Start a snippet without waiting for it, for concurrency cases.
	 *
	 * @return array{handle: resource, pipes: array<int, resource>, snippet: string}
	 */
	public function start( string $php ): array {
		$snippet = $this->tmp . '/snippet-' . bin2hex( random_bytes( 4 ) ) . '.php';

		$this->write( $snippet, "<?php\n" . $php );

		$descriptors = array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		);

		$handle = proc_open(
			array( WE_CACHE_PHP_BINARY, '-d', 'error_reporting=E_ALL', '-d', 'display_errors=stderr', $this->runner, $snippet, WE_CACHE_PLUGIN_DIR ),
			$descriptors,
			$pipes,
			$this->tmp
		);

		if ( ! is_resource( $handle ) ) {
			throw new \RuntimeException( 'could not start ' . WE_CACHE_PHP_BINARY );
		}

		fclose( $pipes[0] );

		return array(
			'handle'  => $handle,
			'pipes'   => $pipes,
			'snippet' => $snippet,
		);
	}

	/**
	 * Collect the result of a process started by `start()`.
	 *
	 * @param array{handle: resource, pipes: array<int, resource>, snippet: string} $process Process handle.
	 * @return array{data: mixed, options: array<string, mixed>, cron: array<string, int>}
	 */
	public function finish( array $process ): array {
		$stdout = (string) stream_get_contents( $process['pipes'][1] );
		$stderr = (string) stream_get_contents( $process['pipes'][2] );

		fclose( $process['pipes'][1] );
		fclose( $process['pipes'][2] );

		$exit = proc_close( $process['handle'] );

		$result = json_decode( $stdout, true );

		if ( ! is_array( $result ) ) {
			throw new \RuntimeException(
				'plugin subprocess produced no JSON (exit ' . $exit . '): ' . trim(
					$stdout . '
' . $stderr
				)
			);
		}

		return $result;
	}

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

	private function write_runner(): void {
		$runner = <<<'PHP'
<?php
/**
 * Prepared environment for one plugin snippet. Generated by tests/unit/Cache/PluginHarness.php.
 */

declare(strict_types=1);

$we_cache_tmp     = dirname((string) $argv[1]);
$we_cache_snippet = (string) $argv[1];

$we_cache_config = json_decode((string) @file_get_contents($we_cache_tmp . '/flags.json'), true);
$we_cache_config = is_array($we_cache_config) ? $we_cache_config : array();

define('ABSPATH', $we_cache_tmp . '/abspath/');
define('WP_CONTENT_DIR', $we_cache_tmp . '/wp-content');

$GLOBALS['we_cache_options'] = json_decode((string) @file_get_contents($we_cache_tmp . '/options.json'), true);
$GLOBALS['we_cache_options'] = is_array($GLOBALS['we_cache_options']) ? $GLOBALS['we_cache_options'] : array();
$GLOBALS['we_cache_cron']    = array();

if (!class_exists('WP_Error')) {
	class WP_Error {
		/** @var string */
		private $code;
		/** @var string */
		private $message;

		public function __construct(string $code = '', string $message = '') {
			$this->code    = $code;
			$this->message = $message;
		}

		public function get_error_code(): string {
			return $this->code;
		}

		public function get_error_message(): string {
			return $this->message;
		}

		/** @return array<string, list<string>> */
		public function get_error_messages(): array {
			return array($this->code => array($this->message));
		}
	}
}

if (!function_exists('__')) {
	function __(string $text, string $domain = 'default'): string {
		return $text;
	}
}

if (!function_exists('_n')) {
	function _n(string $single, string $plural, int $number, string $domain = 'default'): string {
		return 1 === $number ? $single : $plural;
	}
}

if (!function_exists('esc_html__')) {
	function esc_html__(string $text, string $domain = 'default'): string {
		return htmlspecialchars($text, ENT_QUOTES);
	}
}

if (!function_exists('esc_attr__')) {
	function esc_attr__(string $text, string $domain = 'default'): string {
		return htmlspecialchars($text, ENT_QUOTES);
	}
}
if (!function_exists('is_wp_error')) {
	function is_wp_error($thing): bool {
		return $thing instanceof WP_Error;
	}
}

if (!function_exists('get_option')) {
	/** @return mixed */
	function get_option(string $name, $default = false) {
		return array_key_exists($name, $GLOBALS['we_cache_options']) ? $GLOBALS['we_cache_options'][$name] : $default;
	}
}

if (!function_exists('update_option')) {
	function update_option(string $name, $value, $autoload = null): bool {
		$GLOBALS['we_cache_options'][$name] = $value;

		return true;
	}
}

if (!function_exists('add_option')) {
	function add_option(string $name, $value = '', string $deprecated = '', $autoload = 'yes'): bool {
		if (array_key_exists($name, $GLOBALS['we_cache_options'])) {
			return false;
		}

		$GLOBALS['we_cache_options'][$name] = $value;

		return true;
	}
}

if (!function_exists('delete_option')) {
	function delete_option(string $name): bool {
		unset($GLOBALS['we_cache_options'][$name]);

		return true;
	}
}

if (!function_exists('wp_json_encode')) {
	/** @return string|false */
	function wp_json_encode($data, int $options = 0, int $depth = 512) {
		return json_encode($data, $options, $depth);
	}
}

if (!function_exists('wp_is_writable')) {
	function wp_is_writable(string $path): bool {
		return is_writable($path);
	}
}

if (!function_exists('wp_next_scheduled')) {
	/** @return int|false */
	function wp_next_scheduled(string $hook, array $args = array()) {
		return $GLOBALS['we_cache_cron'][$hook] ?? false;
	}
}

if (!function_exists('wp_schedule_event')) {
	function wp_schedule_event(int $timestamp, string $recurrence, string $hook, array $args = array()): bool {
		$GLOBALS['we_cache_cron'][$hook] = $timestamp;

		return true;
	}
}

if (!function_exists('wp_unschedule_event')) {
	function wp_unschedule_event(int $timestamp, string $hook, array $args = array()): bool {
		unset($GLOBALS['we_cache_cron'][$hook]);

		return true;
	}
}

if (!function_exists('wp_clear_scheduled_hook')) {
	function wp_clear_scheduled_hook(string $hook, array $args = array()): int {
		$had = isset($GLOBALS['we_cache_cron'][$hook]);
		unset($GLOBALS['we_cache_cron'][$hook]);

		return $had ? 1 : 0;
	}
}

if (!function_exists('is_multisite')) {
	function is_multisite(): bool {
		return (bool) ($GLOBALS['we_cache_flags']['multisite'] ?? false);
	}
}

if (!function_exists('is_super_admin')) {
	function is_super_admin($user_id = false): bool {
		return (bool) ($GLOBALS['we_cache_flags']['super_admin'] ?? false);
	}
}

if (!function_exists('current_user_can')) {
	function current_user_can(string $capability): bool {
		return (bool) ($GLOBALS['we_cache_flags']['capabilities'][$capability] ?? false);
	}
}

if (!function_exists('home_url')) {
	function home_url(string $path = ''): string {
		return 'https://' . (string) ($GLOBALS['we_cache_flags']['host'] ?? 'example.com') . $path;
	}
}

if (!function_exists('site_url')) {
	function site_url(string $path = ''): string {
		return home_url($path);
	}
}

if (!function_exists('number_format_i18n')) {
	function number_format_i18n(float $number, int $decimals = 0): string {
		return number_format($number, $decimals);
	}
}

if (!function_exists('size_format')) {
	function size_format(int $bytes, int $decimals = 0): string {
		return $bytes . ' B';
	}
}

if (!function_exists('wp_date')) {
	function wp_date(string $format, ?int $timestamp = null): string {
		return gmdate($format, $timestamp ?? time());
	}
}
if (!function_exists('get_bloginfo')) {
	function get_bloginfo(string $what = ''): string {
		return 'version' === $what ? '7.1.5' : 'We Cache tests';
	}
}

if (!function_exists('wp_using_ext_object_cache')) {
	function wp_using_ext_object_cache(): bool {
		return false;
	}
}

if (!function_exists('wp_get_theme')) {
	/** @return object */
	function wp_get_theme() {
		return new class() {
			public function get(string $key): string {
				return 'Divi';
			}
		};
	}
}

if (!function_exists('get_transient')) {
	/** @return mixed */
	function get_transient(string $name) {
		return $GLOBALS['we_cache_transients'][$name] ?? false;
	}
}

if (!function_exists('set_transient')) {
	/** @param mixed $value */
	function set_transient(string $name, $value, int $expiration = 0): bool {
		$GLOBALS['we_cache_transients'][$name] = $value;

		return true;
	}
}

if (!function_exists('wp_get_upload_dir')) {
	/** @return array<string, string> */
	function wp_get_upload_dir(): array {
		return array(
			'basedir' => WP_CONTENT_DIR . '/uploads',
			'baseurl' => 'https://' . (string) ($GLOBALS['we_cache_flags']['host'] ?? 'example.com') . '/wp-content/uploads',
		);
	}
}
if (!function_exists('wp_unslash')) {
	/** @param mixed $value */
	function wp_unslash($value) {
		return is_string($value) ? stripslashes($value) : $value;
	}
}
if (!function_exists('sanitize_text_field')) {
	function sanitize_text_field(string $value): string {
		return trim((string) preg_replace('/[\r\n\t]+/', ' ', $value));
	}
}
if (!function_exists('wp_parse_url')) {
	/** @return mixed */
	function wp_parse_url(string $url, int $component = -1) {
		return -1 === $component ? parse_url($url) : parse_url($url, $component);
	}
}

if (!function_exists('content_url')) {
	function content_url(string $path = ''): string {
		return home_url('/wp-content/' . ltrim($path, '/'));
	}
}

if (!function_exists('includes_url')) {
	function includes_url(string $path = ''): string {
		return home_url('/wp-includes/' . ltrim($path, '/'));
	}
}

if (!function_exists('plugins_url')) {
	function plugins_url(string $path = '', string $plugin = ''): string {
		return home_url('/wp-content/plugins/we-cache/' . ltrim($path, '/'));
	}
}

if (!function_exists('wp_remote_head')) {
	/** @return array<string, mixed>|WP_Error */
	function wp_remote_head(string $url, array $args = array()) {
		$http = $GLOBALS['we_cache_flags']['http'][$url] ?? null;

		if (null === $http) {
			return new WP_Error('http_request_failed', 'no response configured for ' . $url);
		}

		return array(
			'response' => array('code' => (int) ($http['code'] ?? 200), 'message' => 'ok'),
			'body'     => (string) ($http['body'] ?? ''),
			'headers'  => (array) ($http['headers'] ?? array()),
		);
	}
}

if (!function_exists('wp_remote_get')) {
	/** @return array<string, mixed>|WP_Error */
	function wp_remote_get(string $url, array $args = array()) {
		return wp_remote_head($url, $args);
	}
}

if (!function_exists('wp_remote_retrieve_body')) {
	/** @param mixed $response */
	function wp_remote_retrieve_body($response): string {
		return (string) ($response['body'] ?? '');
	}
}

if (!function_exists('is_wp_error_response')) {
	// Placeholder-free: nothing to add.
	function is_wp_error_response(bool $value): bool {
		return $value;
	}
}
if (!function_exists('wp_remote_retrieve_response_code')) {
	/** @param mixed $response */
	function wp_remote_retrieve_response_code($response): int {
		return (int) ($response['response']['code'] ?? 0);
	}
}

if (!class_exists('WpOrg\Requests\Utility\CaseInsensitiveDictionary')) {
	/**
	 * The header container WordPress really returns, so `(array)` is not enough.
	 *
	 * `wp_remote_retrieve_headers()` hands back a case-insensitive dictionary whose
	 * values live in a protected property: casting it to array yields
	 * `array('data' => ...)` and every lookup silently returns nothing. The live
	 * site taught that lesson (a `fail missing-cache-control` that no test could
	 * see); the stand-in now behaves the same way as the real one.
	 */
	class WeCacheStandInHeaders implements ArrayAccess, IteratorAggregate {
		/** @var array<string, mixed> */
		protected array $data = array();

		/** @param array<string, mixed> $data */
		public function __construct(array $data = array()) {
			foreach ($data as $name => $value) {
				$this->data[strtolower((string) $name)] = $value;
			}
		}

		/** @return array<string, mixed> */
		public function getAll(): array {
			return $this->data;
		}

		/** @param mixed $offset */
		public function offsetExists($offset): bool {
			return isset($this->data[strtolower((string) $offset)]);
		}

		/**
		 * @param mixed $offset
		 * @return mixed
		 */
		#[\ReturnTypeWillChange]
		public function offsetGet($offset) {
			return $this->data[strtolower((string) $offset)] ?? null;
		}

		/**
		 * @param mixed $offset
		 * @param mixed $value
		 */
		public function offsetSet($offset, $value): void {
			$this->data[strtolower((string) $offset)] = $value;
		}

		/** @param mixed $offset */
		public function offsetUnset($offset): void {
			unset($this->data[strtolower((string) $offset)]);
		}

		/** @return \Iterator<string, mixed> */
		public function getIterator(): \Iterator {
			return new \ArrayIterator($this->data);
		}
	}

	class_alias('WeCacheStandInHeaders', 'WpOrg\Requests\Utility\CaseInsensitiveDictionary');
}

if (!function_exists('wp_remote_retrieve_headers')) {
	/** @param mixed $response */
	function wp_remote_retrieve_headers($response) {
		$headers = $response['headers'] ?? array();

		return $headers instanceof \WpOrg\Requests\Utility\CaseInsensitiveDictionary
			? $headers
			: new \WpOrg\Requests\Utility\CaseInsensitiveDictionary((array) $headers);
	}
}
if (!function_exists('admin_url')) {
	function admin_url(string $path = ''): string {
		return 'https://' . (string) ($GLOBALS['we_cache_flags']['host'] ?? 'example.com') . '/wp-admin/' . $path;
	}
}

if (!function_exists('is_admin')) {
	function is_admin(): bool {
		return (bool) ($GLOBALS['we_cache_flags']['is_admin'] ?? false);
	}
}

if (!function_exists('wp_die')) {
	function wp_die($message = ''): void {
		throw new RuntimeException('wp_die: ' . (is_string($message) ? $message : 'error'));
	}
}

if (!function_exists('add_action')) {
	function add_action(string $hook, $callback, int $priority = 10, int $accepted_args = 1): bool {
		return true;
	}
}

if (!function_exists('add_filter')) {
	function add_filter(string $hook, $callback, int $priority = 10, int $accepted_args = 1): bool {
		return true;
	}
}

if (!function_exists('apply_filters')) {
	/** @return mixed */
	function apply_filters(string $hook, $value) {
		return $value;
	}
}

if (!function_exists('register_activation_hook')) {
	function register_activation_hook(string $file, $callback): void {}
}

if (!function_exists('register_deactivation_hook')) {
	function register_deactivation_hook(string $file, $callback): void {}
}

if (!function_exists('sanitize_key')) {
	function sanitize_key(string $key): string {
		return preg_replace('/[^a-z0-9_\-]/', '', strtolower($key)) ?? '';
	}
}

if (!function_exists('size_format')) {
	function size_format(int $bytes): string {
		return $bytes . ' B';
	}
}

$GLOBALS['we_cache_flags'] = $we_cache_config;

require_once (string) ($argv[2] ?? '') . 'autoload.php';

$we_cache_plugin = (string) ($argv[2] ?? '') . 'includes/';

foreach (
	array(
		'class-paths.php',
		'class-runtimeconfig.php',
		'class-guard.php',
		'class-engine.php',
		'class-log.php',
		'class-gc.php',
		'class-upgrade.php',
		'class-options.php',
		'class-config.php',
		'class-dropin.php',
		'class-html.php',
		'class-server.php',
		'class-adminstorage.php',
		'class-admin.php',
		'class-plugin.php',
	) as $we_cache_file
) {
	$we_cache_path = $we_cache_plugin . $we_cache_file;

	if (is_file($we_cache_path)) {
		require_once $we_cache_path;
	}
}

$we_cache_data = include $we_cache_snippet;

file_put_contents($we_cache_tmp . '/options.json', (string) json_encode($GLOBALS['we_cache_options']));

echo json_encode(
	array(
		'data'    => is_array($we_cache_data) ? $we_cache_data : null,
		'options' => $GLOBALS['we_cache_options'],
		'cron'    => $GLOBALS['we_cache_cron'],
	)
);
PHP;

		$this->write( $this->runner, $runner );
		$this->write( $this->tmp . '/flags.json', (string) json_encode( $this->flags ) );
	}

	private static function make_temp_dir(): string {
		$base = sys_get_temp_dir() . '/we-cache-plugin-' . bin2hex( random_bytes( 6 ) );

		if ( ! mkdir( $base, 0777, true ) && ! is_dir( $base ) ) {
			throw new \RuntimeException( 'could not create ' . $base );
		}

		return str_replace( '\\', '/', $base );
	}

	private static function delete_tree( string $path ): void {
		$prefix = str_replace( '\\', '/', sys_get_temp_dir() ) . '/we-cache-plugin-';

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
