<?php
/**
 * State in PHP only: nothing on disk answers with content (G1.8, T1.3, T1.4).
 *
 * The engine has to survive a host that ignores `.htaccess` entirely (nginx, a
 * container, an ALB in front). In 0.3.0 `config.php` was already a PHP array,
 * but `options.json`, `enabled` and `generation.txt` were plain files and the
 * cached page was a downloadable `.html`. The nginx probe of G0.3 downloaded a
 * cached page with 200 and 97 002 bytes.
 *
 * Now every file the engine writes is either PHP that prints nothing or is not
 * written at all, and the page itself is a PHP-guarded file.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\DropIn;

final class RuntimeStateTest extends DropInTestCase {

	/**
	 * The engine serves from `config.php` alone: no `enabled` file, no
	 * `generation.txt`, no `options.json`.
	 */
	public function test_the_engine_serves_from_the_php_configuration_only(): void {
		// No legacy files at all: this is the state G1.8 leaves behind.
		$this->harness->enable( array(), false );

		$miss = $this->harness->run( '/' );

		self::assertSame( 0, $miss->exit_code, $miss->stderr );
		self::assertSame( 'stored', $this->harness->last_event() );

		$hit = $this->harness->run( '/' );

		self::assertSame( DropInState::HOME_HTML, $hit->stdout );
		self::assertSame( 'hit', $this->harness->last_event() );

		self::assertFileDoesNotExist( $this->harness->root() . '/enabled' );
		self::assertFileDoesNotExist( $this->harness->root() . '/generation.txt' );
		self::assertFileDoesNotExist( $this->harness->root() . '/options.json' );
	}

	/**
	 * The switch lives in the configuration: with `active` false the engine must
	 * not serve and must not store, which is what deactivation relies on (G1.4).
	 */
	public function test_an_inactive_configuration_stops_serving_immediately(): void {
		$this->harness->enable();
		$this->harness->run( '/' );

		self::assertSame( 'stored', $this->harness->last_event() );

		$this->harness->disable_engine();

		$body = '<html>fresh render</html>';
		$run  = $this->harness->run( '/', array(), $body );

		self::assertSame( $body, $run->stdout, 'nothing may be served from cache' );
		self::assertSame( 'disabled', $this->harness->last_event() );
	}

	/**
	 * G1.1 puts the pages under `pages/<host>/<gen>/`; G1.8 makes each one a PHP
	 * file whose direct execution prints nothing.
	 */
	public function test_a_stored_page_is_a_php_guarded_file(): void {
		$this->harness->run( '/terminos-de-uso/' );

		$page = $this->harness->single_stored_page();

		self::assertStringEndsWith( '.php', $page );

		$raw = (string) file_get_contents( $this->harness->root() . '/pages/' . $page );

		self::assertStringStartsWith( '<?php exit; ?>', $raw, 'a direct request must execute and print nothing' );
		self::assertStringContainsString( 'Home LSC', $raw );
	}

	/**
	 * The generation is part of the configuration, so bumping it is a single
	 * atomic write instead of a separate text file (G1.2, G1.8).
	 */
	public function test_the_generation_comes_from_the_configuration(): void {
		$this->harness->enable( array( 'generation' => 12 ), false );
		$this->harness->run( '/' );

		self::assertStringStartsWith( 'example.com/12/', $this->harness->single_stored_page() );
	}

	/**
	 * Nothing in the cache root hands its contents to a visitor who asks for it
	 * directly, with no `.htaccess` in play: PHP executes the file and prints
	 * nothing. This is the local equivalent of the nginx probe.
	 */
	public function test_no_state_file_answers_direct_http_requests_with_content(): void {
		$http = new DropInHttpHarness();

		try {
			$http->enable( array(), false );
			$http->run( '/' );

			$page = $http->single_stored_page();

			$targets = array(
				'config.php'   => '/cache/we-cache/config.php',
				'page'         => '/cache/we-cache/pages/' . $page,
				'page sidecar' => '/cache/we-cache/pages/' . $page . '.meta.php',
				'decision log' => '/cache/we-cache/private/' . DropInState::LOG_NAME,
				'counters'     => '/cache/we-cache/' . DropInState::STATS_FILE,
			);

			foreach ( $targets as $label => $path ) {
				$response = $http->fetch( $path );

				self::assertSame( 200, $response->status, $label . ': ' . $path );
				self::assertSame( '', trim( $response->stdout ), $label . ' leaked its contents over HTTP' );
			}
		} finally {
			$http->cleanup();
		}
	}
}
