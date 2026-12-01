<?php
/**
 * Subprocess harness for the lifecycle, purge, CLI and diagnostics classes.
 *
 * Those classes read and write inside `WP_CONTENT_DIR` and `ABSPATH`, which are
 * constants: a normal in-process test would need one fixed directory for the
 * whole run. Every case therefore runs in its own PHP subprocess with its own
 * temporary tree outside the worktree, plus the handful of WordPress functions
 * these classes call.
 *
 * The stand-ins are deliberately small and honest: options and transients live
 * in JSON files so the test can read what the code stored, cron events are kept
 * in memory, HTTP responses come from the flags the test passes in, and every
 * HTTP call is recorded so a test can assert a purge reached (or did not reach)
 * a host cache.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Lifecycle;

final class LifecycleHarness {

	/** Plugin files the runner loads, in load order. */
	private const INCLUDES = array(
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
		'class-stats.php',
		'class-hosting-caches.php',
		'class-purge.php',
		'class-preloader.php',
		'class-diagnostics.php',
		'class-html.php',
		'class-server.php',
		'class-cli.php',
		'class-adminstorage.php',
		'class-admin.php',
		'class-plugin.php',
	);

	private string $tmp;

	private string $runner;

	/** @var array<string, mixed> */
	private array $flags;

	private bool $cleaned = false;

	/**
	 * @param array<string, mixed> $flags WordPress stand-in state.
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
				'wp_version'   => '7.1.5',
				'http'         => array(),
				'user_agent'   => 'test-agent',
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
	 * Absolute path of a file inside the temporary tree.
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

	public function read( string $absolute ): string {
		return is_file( $absolute ) ? (string) file_get_contents( $absolute ) : '';
	}

	public function exists( string $absolute ): bool {
		return file_exists( $absolute );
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
	 * Change one stand-in flag after construction and rewrite the runner state.
	 *
	 * @param string $name  Flag name.
	 * @param mixed  $value Flag value.
	 */
	public function set_flag( string $name, $value ): void {
		$this->flags[ $name ] = $value;

		$this->write( $this->tmp . '/flags.json', (string) json_encode( $this->flags ) );
	}

	/**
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
	 * @return array{data: mixed, options: array<string, mixed>, cron: array<string, int>, calls: array<string, mixed>}
	 */
	public function run( string $php ): array {
		$snippet = $this->tmp . '/snippet-' . bin2hex( random_bytes( 4 ) ) . '.php';

		$this->write( $snippet, "<?php\n" . $php );

		$descriptors = array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		);

		$handle = proc_open(
			array( WE_CACHE_PHP_BINARY, '-d', 'error_reporting=E_ALL', '-d', 'display_errors=stderr', $this->runner, $snippet ),
			$descriptors,
			$pipes,
			$this->tmp
		);

		if ( ! is_resource( $handle ) ) {
			throw new \RuntimeException( 'could not start ' . WE_CACHE_PHP_BINARY );
		}

		fclose( $pipes[0] );

		$stdout = (string) stream_get_contents( $pipes[1] );
		$stderr = (string) stream_get_contents( $pipes[2] );

		fclose( $pipes[1] );
		fclose( $pipes[2] );

		$exit = proc_close( $handle );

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
		$includes = '';

		foreach ( self::INCLUDES as $file ) {
			$includes .= "\t'" . $file . "',\n";
		}

		$plugin_dir = $this->plugin_dir();

		$runner = <<<PHP
<?php
/**
 * Prepared environment for one plugin snippet. Generated by tests/unit/Lifecycle/LifecycleHarness.php.
 */

declare(strict_types=1);

\$we_cache_tmp     = dirname((string) \$argv[1]);
\$we_cache_snippet = (string) \$argv[1];

\$we_cache_flags = json_decode((string) @file_get_contents(\$we_cache_tmp . '/flags.json'), true);
\$GLOBALS['we_cache_flags'] = is_array(\$we_cache_flags) ? \$we_cache_flags : array();

define('ABSPATH', \$we_cache_tmp . '/abspath/');
define('WP_CONTENT_DIR', \$we_cache_tmp . '/wp-content');
define('WE_CACHE_DIR', '{$plugin_dir}');

foreach ((array) (\$GLOBALS['we_cache_flags']['constants'] ?? array()) as \$we_cache_name => \$we_cache_value) {
	if (!defined((string) \$we_cache_name)) {
		define((string) \$we_cache_name, \$we_cache_value);
	}
}

\$GLOBALS['we_cache_options']    = json_decode((string) @file_get_contents(\$we_cache_tmp . '/options.json'), true);
\$GLOBALS['we_cache_options']    = is_array(\$GLOBALS['we_cache_options']) ? \$GLOBALS['we_cache_options'] : array();
\$GLOBALS['we_cache_cron']       = array();
\$GLOBALS['we_cache_transients'] = array();
\$GLOBALS['we_cache_hooks']      = array();
\$GLOBALS['we_cache_calls']      = array();

if (!class_exists('WP_Error')) {
	class WP_Error {
		/** @var string */
		private \$code;
		/** @var string */
		private \$message;

		public function __construct(string \$code = '', string \$message = '') {
			\$this->code    = \$code;
			\$this->message = \$message;
		}

		public function get_error_code(): string {
			return \$this->code;
		}

		public function get_error_message(): string {
			return \$this->message;
		}

		/** @return array<string, list<string>> */
		public function get_error_messages(): array {
			return array(\$this->code => array(\$this->message));
		}
	}
}

if (!class_exists('WP_Comment')) {
	class WP_Comment {
		public int \$comment_ID = 0;
		public string \$comment_post_ID = '1';
		public string \$comment_approved = 'hold';

		/** @param array<string, mixed> \$data */
		public static function make(array \$data): self {
			\$comment = new self();

			foreach (\$data as \$key => \$value) {
				if (property_exists(\$comment, \$key)) {
					\$comment->\$key = \$value;
				}
			}

			return \$comment;
		}
	}
}
if (!class_exists('WP_Post')) {
	class WP_Post {
		public int \$ID = 0;
		public string \$post_type = 'post';
		public string \$post_status = 'publish';
		public string \$post_name = '';
		public int \$post_parent = 0;
		public int \$post_author = 1;
		public string \$post_date = '2026-11-30 10:00:00';
		public string \$url = '';
		public string \$post_title = '';

		/** @param array<string, mixed> \$data */
		public static function make(array \$data): self {
			\$post = new self();

			foreach (\$data as \$key => \$value) {
				if (property_exists(\$post, \$key)) {
					\$post->\$key = \$value;
				}
			}

			return \$post;
		}
	}
}

if (!class_exists('WP_Term')) {
	class WP_Term {
		public int \$term_id = 0;
		public string \$taxonomy = 'category';
		public string \$slug = '';
		public string \$name = '';
		public string \$url = '';

		/** @param array<string, mixed> \$data */
		public static function make(array \$data): self {
			\$term = new self();

			foreach (\$data as \$key => \$value) {
				if (property_exists(\$term, \$key)) {
					\$term->\$key = \$value;
				}
			}

			return \$term;
		}
	}
}

if (!class_exists('WP_Post_Type')) {
	class WP_Post_Type {
		public string \$name = 'post';
		public bool \$public = true;
		/** @var bool|string */
		public \$has_archive = false;
		public bool \$publicly_queryable = true;
		public bool \$hierarchical = false;

		/** @param array<string, mixed> \$data */
		public static function make(array \$data): self {
			\$type = new self();

			foreach (\$data as \$key => \$value) {
				if (property_exists(\$type, \$key)) {
					\$type->\$key = \$value;
				}
			}

			return \$type;
		}
	}
}

if (!class_exists('WP_CLI')) {
	/**
	 * Minimal WP_CLI stand-in: records output and turns error() into a marker.
	 */
	class WP_CLI {
		/** @var list<array{type: string, message: string}> */
		public static array \$output = array();

		/** @var array<string, mixed> */
		public static array \$commands = array();

		public static function add_command(string \$name, \$callable): void {
			self::\$commands[\$name] = \$callable;
		}

		public static function line(string \$message = ''): void {
			self::\$output[] = array('type' => 'line', 'message' => \$message);
		}

		public static function success(string \$message = ''): void {
			self::\$output[] = array('type' => 'success', 'message' => \$message);
		}

		public static function warning(string \$message = ''): void {
			self::\$output[] = array('type' => 'warning', 'message' => \$message);
		}

		public static function error(string \$message = ''): void {
			self::\$output[] = array('type' => 'error', 'message' => \$message);
			// WP_CLI::error() ends the process with 1; recorded so a test can read the
			// exit code of the failure path as well as of the halted one.
			\$GLOBALS['we_cache_calls']['exit_code'] = 1;
			throw new RuntimeException('wp-cli-error: ' . \$message);
		}

		public static function halt(string \$message = ''): void {
			// Recorded, not thrown: the harness reads the exit code of a command that
			// still produced its output.
			\$GLOBALS['we_cache_calls']['halt'] = (int) \$message;
		}
	}
}

if (!function_exists('is_wp_error')) {
	function is_wp_error(\$thing): bool {
		return \$thing instanceof WP_Error;
	}
}

if (!function_exists('get_option')) {
	/** @return mixed */
	function get_option(string \$name, \$default = false) {
		return array_key_exists(\$name, \$GLOBALS['we_cache_options']) ? \$GLOBALS['we_cache_options'][\$name] : \$default;
	}
}

if (!function_exists('update_option')) {
	function update_option(string \$name, \$value, \$autoload = null): bool {
		\$GLOBALS['we_cache_options'][\$name] = \$value;

		return true;
	}
}

if (!function_exists('add_option')) {
	function add_option(string \$name, \$value = '', string \$deprecated = '', \$autoload = 'yes'): bool {
		if (array_key_exists(\$name, \$GLOBALS['we_cache_options'])) {
			return false;
		}

		\$GLOBALS['we_cache_options'][\$name] = \$value;

		return true;
	}
}

if (!function_exists('delete_option')) {
	function delete_option(string \$name): bool {
		unset(\$GLOBALS['we_cache_options'][\$name]);

		return true;
	}
}

if (!function_exists('wp_json_encode')) {
	/** @return string|false */
	function wp_json_encode(\$data, int \$options = 0, int \$depth = 512) {
		return json_encode(\$data, \$options, \$depth);
	}
}

if (!function_exists('wp_parse_url')) {
	/** @return mixed */
	function wp_parse_url(string \$url, int \$component = -1) {
		return -1 === \$component ? parse_url(\$url) : parse_url(\$url, \$component);
	}
}

if (!function_exists('wp_is_writable')) {
	function wp_is_writable(string \$path): bool {
		// `not_writable` lists exact paths the test needs the plugin to see as
		// read-only (a wp-config.php it may not rewrite). It is a flag, not a
		// chmod, so the case behaves the same on Windows and before the temp tree
		// is deleted.
		\$normalized = str_replace('\\\\', '/', \$path);

		foreach ((array) (\$GLOBALS['we_cache_flags']['not_writable'] ?? array()) as \$blocked) {
			if (is_string(\$blocked) && str_replace('\\\\', '/', \$blocked) === \$normalized) {
				return false;
			}
		}

		return is_writable(\$path);
	}
}

if (!function_exists('wp_is_post_revision')) {
	function wp_is_post_revision(\$post): bool {
		return false;
	}
}

if (!function_exists('wp_is_post_autosave')) {
	function wp_is_post_autosave(\$post): bool {
		return false;
	}
}

if (!function_exists('wp_next_scheduled')) {
	/** @return int|false */
	function wp_next_scheduled(string \$hook, array \$args = array()) {
		return \$GLOBALS['we_cache_cron'][\$hook] ?? false;
	}
}

if (!function_exists('wp_schedule_event')) {
	function wp_schedule_event(int \$timestamp, string \$recurrence, string \$hook, array \$args = array()): bool {
		\$GLOBALS['we_cache_cron'][\$hook] = \$timestamp;

		return true;
	}
}

if (!function_exists('wp_schedule_single_event')) {
	function wp_schedule_single_event(int \$timestamp, string \$hook, array \$args = array()): bool {
		\$GLOBALS['we_cache_cron'][\$hook] = \$timestamp;

		return true;
	}
}

if (!function_exists('wp_unschedule_event')) {
	function wp_unschedule_event(int \$timestamp, string \$hook, array \$args = array()): bool {
		unset(\$GLOBALS['we_cache_cron'][\$hook]);

		return true;
	}
}

if (!function_exists('wp_clear_scheduled_hook')) {
	function wp_clear_scheduled_hook(string \$hook, array \$args = array()): int {
		\$had = isset(\$GLOBALS['we_cache_cron'][\$hook]);
		unset(\$GLOBALS['we_cache_cron'][\$hook]);

		return \$had ? 1 : 0;
	}
}

if (!function_exists('get_transient')) {
	/** @return mixed */
	function get_transient(string \$name) {
		return \$GLOBALS['we_cache_transients'][\$name] ?? false;
	}
}

if (!function_exists('set_transient')) {
	function set_transient(string \$name, \$value, int \$expiration = 0): bool {
		\$GLOBALS['we_cache_transients'][\$name] = \$value;

		return true;
	}
}

if (!function_exists('delete_transient')) {
	function delete_transient(string \$name): bool {
		unset(\$GLOBALS['we_cache_transients'][\$name]);

		return true;
	}
}

if (!function_exists('is_multisite')) {
	function is_multisite(): bool {
		return (bool) (\$GLOBALS['we_cache_flags']['multisite'] ?? false);
	}
}

if (!function_exists('is_super_admin')) {
	function is_super_admin(\$user_id = false): bool {
		return (bool) (\$GLOBALS['we_cache_flags']['super_admin'] ?? false);
	}
}

if (!function_exists('current_user_can')) {
	function current_user_can(string \$capability): bool {
		return (bool) (\$GLOBALS['we_cache_flags']['capabilities'][\$capability] ?? false);
	}
}

if (!function_exists('home_url')) {
	function home_url(string \$path = ''): string {
		return 'https://' . (string) (\$GLOBALS['we_cache_flags']['host'] ?? 'example.com') . \$path;
	}
}

if (!function_exists('site_url')) {
	function site_url(string \$path = ''): string {
		return home_url(\$path);
	}
}

if (!function_exists('admin_url')) {
	function admin_url(string \$path = ''): string {
		return home_url('/wp-admin/' . \$path);
	}
}

if (!function_exists('content_url')) {
	function content_url(string \$path = ''): string {
		return home_url('/wp-content/' . \$path);
	}
}

if (!function_exists('is_admin')) {
	function is_admin(): bool {
		return (bool) (\$GLOBALS['we_cache_flags']['is_admin'] ?? false);
	}
}

// The three request kinds a purge has to tell apart from a page render (B3):
// WordPress defines these early enough that a theme's render-time write can be
// classified by them.
if (!function_exists('wp_doing_cron')) {
	function wp_doing_cron(): bool {
		return (bool) (\$GLOBALS['we_cache_flags']['doing_cron'] ?? false);
	}
}

if (!function_exists('wp_doing_ajax')) {
	function wp_doing_ajax(): bool {
		return (bool) (\$GLOBALS['we_cache_flags']['doing_ajax'] ?? false);
	}
}

if (!function_exists('wp_die')) {
	function wp_die(\$message = ''): void {
		throw new RuntimeException('wp_die: ' . (is_string(\$message) ? \$message : 'error'));
	}
}

if (!function_exists('add_action')) {
	function add_action(string \$hook, \$callback, int \$priority = 10, int \$accepted_args = 1): bool {
		\$GLOBALS['we_cache_hooks'][\$hook][] = \$priority;

		return true;
	}
}

if (!function_exists('add_filter')) {
	function add_filter(string \$hook, \$callback, int \$priority = 10, int \$accepted_args = 1): bool {
		\$GLOBALS['we_cache_hooks'][\$hook][] = \$priority;

		return true;
	}
}

if (!function_exists('remove_action')) {
	function remove_action(string \$hook, \$callback, int \$priority = 10): bool {
		return true;
	}
}

if (!function_exists('do_action')) {
	function do_action(string \$hook, ...\$args): void {
		\$GLOBALS['we_cache_calls']['actions'][] = \$hook;
	}
}

if (!function_exists('apply_filters')) {
	/** @return mixed */
	function apply_filters(string \$hook, \$value) {
		return \$value;
	}
}

if (!function_exists('register_activation_hook')) {
	function register_activation_hook(string \$file, \$callback): void {}
}

if (!function_exists('register_deactivation_hook')) {
	function register_deactivation_hook(string \$file, \$callback): void {}
}

if (!function_exists('sanitize_key')) {
	function sanitize_key(string \$key): string {
		return preg_replace('/[^a-z0-9_\\-]/', '', strtolower(\$key)) ?? '';
	}
}

if (!function_exists('sanitize_text_field')) {
	function sanitize_text_field(string \$text): string {
		return trim(preg_replace('/[\\r\\n\\t]+/', ' ', \$text) ?? '');
	}
}

if (!function_exists('wp_unslash')) {
	/** @return mixed */
	function wp_unslash(\$value) {
		return is_string(\$value) ? stripslashes(\$value) : \$value;
	}
}

if (!function_exists('size_format')) {
	function size_format(int \$bytes, int \$decimals = 0): string {
		return \$bytes . ' B';
	}
}

if (!function_exists('number_format_i18n')) {
	function number_format_i18n(float \$number, int \$decimals = 0): string {
		return number_format(\$number, \$decimals, '.', '');
	}
}

if (!function_exists('wp_date')) {
	function wp_date(string \$format, ?int \$timestamp = null): string {
		return gmdate(\$format, \$timestamp ?? time());
	}
}

if (!function_exists('get_bloginfo')) {
	function get_bloginfo(string \$what = ''): string {
		return 'version' === \$what ? (string) (\$GLOBALS['we_cache_flags']['wp_version'] ?? '7.1.5') : '';
	}
}

if (!function_exists('wp_get_environment_type')) {
	function wp_get_environment_type(): string {
		return 'production';
	}
}

if (!function_exists('wp_using_ext_object_cache')) {
	function wp_using_ext_object_cache(): bool {
		return false;
	}
}

if (!function_exists('esc_url')) {
	function esc_url(string \$url): string {
		return \$url;
	}
}

if (!function_exists('esc_html')) {
	function esc_html(string \$text): string {
		return htmlspecialchars(\$text, ENT_QUOTES);
	}
}

if (!function_exists('esc_attr')) {
	function esc_attr(string \$text): string {
		return htmlspecialchars(\$text, ENT_QUOTES);
	}
}

if (!function_exists('__')) {
	function __(string \$text, string \$domain = 'default'): string {
		return \$text;
	}
}

if (!function_exists('_n')) {
	function _n(string \$single, string \$plural, int \$number, string \$domain = 'default'): string {
		return 1 === \$number ? \$single : \$plural;
	}
}

if (!function_exists('esc_html__')) {
	function esc_html__(string \$text, string \$domain = 'default'): string {
		return htmlspecialchars(\$text, ENT_QUOTES);
	}
}

if (!function_exists('esc_attr__')) {
	function esc_attr__(string \$text, string \$domain = 'default'): string {
		return htmlspecialchars(\$text, ENT_QUOTES);
	}
}
if (!function_exists('wp_remote_request')) {
	/** @return array<string, mixed>|WP_Error */
	function wp_remote_request(string \$url, array \$args = array()) {
		\$GLOBALS['we_cache_calls']['http'][] = array(
			'url'    => \$url,
			'method' => (string) (\$args['method'] ?? 'GET'),
			'ua'     => (string) (\$args['user-agent'] ?? ''),
			'body'   => (string) (\$args['body'] ?? ''),
		);

		\$http = \$GLOBALS['we_cache_flags']['http'][\$url] ?? null;

		if (null === \$http) {
			return new WP_Error('http_request_failed', 'no response configured for ' . \$url);
		}

		if (isset(\$http['error'])) {
			return new WP_Error('http_request_failed', (string) \$http['error']);
		}

		return array(
			'response' => array('code' => (int) (\$http['code'] ?? 200), 'message' => 'ok'),
			'body'     => (string) (\$http['body'] ?? ''),
			'headers'  => (array) (\$http['headers'] ?? array()),
		);
	}
}

if (!function_exists('wp_remote_get')) {
	/** @return array<string, mixed>|WP_Error */
	function wp_remote_get(string \$url, array \$args = array()) {
		return wp_remote_request(\$url, \$args);
	}
}

if (!function_exists('wp_remote_head')) {
	/** @return array<string, mixed>|WP_Error */
	function wp_remote_head(string \$url, array \$args = array()) {
		\$args['method'] = 'HEAD';

		return wp_remote_request(\$url, \$args);
	}
}

if (!function_exists('wp_remote_retrieve_response_code')) {
	/** @param array<string, mixed>|WP_Error \$response */
	function wp_remote_retrieve_response_code(\$response): int {
		return is_array(\$response) ? (int) (\$response['response']['code'] ?? 0) : 0;
	}
}

if (!function_exists('wp_remote_retrieve_body')) {
	/** @param array<string, mixed>|WP_Error \$response */
	function wp_remote_retrieve_body(\$response): string {
		return is_array(\$response) ? (string) (\$response['body'] ?? '') : '';
	}
}

if (!function_exists('wp_remote_retrieve_headers')) {
	/** @param array<string, mixed>|WP_Error \$response */
	function wp_remote_retrieve_headers(\$response): array {
		return is_array(\$response) ? (array) (\$response['headers'] ?? array()) : array();
	}
}

if (!function_exists('is_sticky')) {
	function is_sticky(int \$post_id = 0): bool {
		return in_array(\$post_id, (array) (\$GLOBALS['we_cache_flags']['sticky'] ?? array()), true);
	}
}

if (!function_exists('get_post')) {
	/** @return WP_Post|null */
	function get_post(int \$post_id = 0) {
		\$data = \$GLOBALS['we_cache_flags']['posts'][\$post_id] ?? null;

		return is_array(\$data) ? WP_Post::make(\$data) : null;
	}
}

if (!function_exists('get_permalink')) {
	/** @return string|false */
	function get_permalink(\$post = 0) {
		\$id = \$post instanceof WP_Post ? \$post->ID : (int) \$post;

		return (string) (\$GLOBALS['we_cache_flags']['permalinks'][\$id] ?? '');
	}
}

if (!function_exists('get_the_terms')) {
	/** @return array<int, WP_Term>|false */
	function get_the_terms(\$post, string \$taxonomy = 'category') {
		\$id    = \$post instanceof WP_Post ? \$post->ID : (int) \$post;
		\$terms = (array) (\$GLOBALS['we_cache_flags']['post_terms'][\$id][\$taxonomy] ?? array());

		if (array() === \$terms) {
			return false;
		}

		\$out = array();

		foreach (\$terms as \$term_id) {
			\$data = \$GLOBALS['we_cache_flags']['terms'][\$term_id] ?? null;

			if (is_array(\$data)) {
				\$out[] = WP_Term::make(\$data);
			}
		}

		return array() === \$out ? false : \$out;
	}
}

if (!function_exists('get_term_link')) {
	/** @return string|WP_Error */
	function get_term_link(\$term) {
		\$id = \$term instanceof WP_Term ? \$term->term_id : (int) \$term;

		return (string) (\$GLOBALS['we_cache_flags']['terms'][\$id]['url'] ?? '');
	}
}

if (!function_exists('get_post_type_object')) {
	/** @return WP_Post_Type|null */
	function get_post_type_object(string \$name) {
		\$data = \$GLOBALS['we_cache_flags']['types'][\$name] ?? null;

		return is_array(\$data) ? WP_Post_Type::make(\$data) : null;
	}
}

if (!function_exists('get_post_type_archive_link')) {
	/** @return string|false */
	function get_post_type_archive_link(string \$post_type) {
		return (string) (\$GLOBALS['we_cache_flags']['archives'][\$post_type] ?? '');
	}
}

if (!function_exists('get_post_type')) {
	function get_post_type(\$post = null): string {
		return \$post instanceof WP_Post ? \$post->post_type : 'post';
	}
}

if (!function_exists('get_taxonomies')) {
	/** @return array<string, mixed> */
	function get_taxonomies(array \$args = array(), string \$output = 'names'): array {
		return (array) (\$GLOBALS['we_cache_flags']['taxonomies'] ?? array('category' => array(), 'post_tag' => array()));
	}
}

if (!function_exists('get_object_taxonomies')) {
	/** @return list<string> */
	function get_object_taxonomies(\$post_type, string \$output = 'names'): array {
		return (array) (\$GLOBALS['we_cache_flags']['object_taxonomies'][\$post_type] ?? array('category', 'post_tag'));
	}
}

if (!function_exists('get_taxonomy')) {
	/** @return object|null */
	function get_taxonomy(string \$taxonomy) {
		\$data = \$GLOBALS['we_cache_flags']['taxonomies'][\$taxonomy] ?? null;

		return is_array(\$data) ? (object) \$data : null;
	}
}

if (!function_exists('get_posts')) {
	/** @return list<WP_Post> */
	function get_posts(array \$args = array()): array {
		return array();
	}
}

if (!function_exists('get_post_meta')) {
	/** @return mixed */
	function get_post_meta(int \$post_id, string \$key = '', bool \$single = false) {
		return \$GLOBALS['we_cache_flags']['post_meta'][\$post_id][\$key] ?? (\$single ? '' : array());
	}
}

if (!function_exists('get_author_posts_url')) {
	function get_author_posts_url(int \$author_id, string \$author_nicename = ''): string {
		return (string) (\$GLOBALS['we_cache_flags']['authors'][\$author_id] ?? '');
	}
}

if (!function_exists('get_year_link')) {
	function get_year_link(int \$year): string {
		return (string) (\$GLOBALS['we_cache_flags']['date_links']['year'][\$year] ?? '');
	}
}

if (!function_exists('get_month_link')) {
	function get_month_link(int \$year, int \$month): string {
		return (string) (\$GLOBALS['we_cache_flags']['date_links']['month'][\$year . '-' . \$month] ?? '');
	}
}

if (!function_exists('get_comment')) {
	/** @return WP_Comment|null */
	function get_comment(int \$comment_id = 0) {
		\$data = \$GLOBALS['we_cache_flags']['comments'][\$comment_id] ?? null;

		return is_array(\$data) ? WP_Comment::make(\$data) : null;
	}
}

if (!function_exists('network_admin_url')) {
	function network_admin_url(string \$path = ''): string {
		return home_url('/wp-admin/network/' . \$path);
	}
}

if (!function_exists('esc_js')) {
	function esc_js(string \$text): string {
		return addslashes(\$text);
	}
}

if (!function_exists('get_permalink_structure')) {
	function get_permalink_structure(): string {
		return (string) (\$GLOBALS['we_cache_flags']['permalink_structure'] ?? '/%postname%/');
	}
}

if (!function_exists('wp_parse_args')) {
	/** @return array<string, mixed> */
	function wp_parse_args(array \$args, array \$defaults = array()): array {
		return array_merge(\$defaults, \$args);
	}
}

if (!function_exists('trailingslashit')) {
	function trailingslashit(string \$value): string {
		return rtrim(\$value, '/\\\\') . '/';
	}
}

if (!function_exists('untrailingslashit')) {
	function untrailingslashit(string \$value): string {
		return rtrim(\$value, '/\\\\');
	}
}

if (!function_exists('get_home_path')) {
	function get_home_path(): string {
		return ABSPATH;
	}
}

require_once '{$plugin_dir}' . 'autoload.php';

\$we_cache_plugin = '{$plugin_dir}' . 'includes/';

foreach (array(
{$includes}) as \$we_cache_file) {
	\$we_cache_path = \$we_cache_plugin . \$we_cache_file;

	if (is_file(\$we_cache_path)) {
		require_once \$we_cache_path;
	}
}

\$we_cache_data = include \$we_cache_snippet;

file_put_contents(\$we_cache_tmp . '/options.json', (string) json_encode(\$GLOBALS['we_cache_options']));

echo json_encode(
	array(
		'data'    => \$we_cache_data,
		'options' => \$GLOBALS['we_cache_options'],
		'cron'    => \$GLOBALS['we_cache_cron'],
		'calls'   => \$GLOBALS['we_cache_calls'],
		'hooks'   => \$GLOBALS['we_cache_hooks'],
		'transients' => \$GLOBALS['we_cache_transients'],
	)
);
PHP;

		$this->write( $this->runner, $runner );
		$this->write( $this->tmp . '/flags.json', (string) json_encode( $this->flags ) );
	}

	private function plugin_dir(): string {
		return rtrim( str_replace( '\\', '/', WE_CACHE_PLUGIN_DIR ), '/' ) . '/';
	}

	private static function make_temp_dir(): string {
		$base = sys_get_temp_dir() . '/we-cache-lifecycle-' . bin2hex( random_bytes( 6 ) );

		if ( ! mkdir( $base, 0777, true ) && ! is_dir( $base ) ) {
			throw new \RuntimeException( 'could not create ' . $base );
		}

		return str_replace( '\\', '/', $base );
	}

	private static function delete_tree( string $path ): void {
		$prefix = str_replace( '\\', '/', sys_get_temp_dir() ) . '/we-cache-lifecycle-';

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
