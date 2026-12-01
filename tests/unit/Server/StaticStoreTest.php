<?php
/**
 * The static HTML copy writer (G5.2).
 *
 * The writer is what the engine calls when it stores a page: it turns the
 * validated host, the canonical path and the variant into
 * `static/<host>/<path>/index[-https][-mobile].html` plus its `.gz`, and it
 * refuses to build a path out of anything it cannot prove is a plain, public
 * page. A foreign host, a traversal attempt or a query string never reaches the
 * filesystem.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Server;

use PHPUnit\Framework\TestCase;
use WeCache\Server\Outcome;
use WeCache\Server\StaticStore;

final class StaticStoreTest extends TestCase {

	use TempDir;

	/**
	 * @return array<string, string>
	 */
	private function sites(): array {
		return array(
			'example.com'     => 'example.com',
			'www.example.com' => 'example.com',
		);
	}

	/**
	 * The temporary directory in the canonical form the store uses.
	 */
	private function root(): string {
		return str_replace( '\\', '/', $this->temp_dir() );
	}

	private function store( bool $precompress = true ): StaticStore {
		return new StaticStore( $this->temp_dir(), $this->sites(), $precompress );
	}

	protected function tearDown(): void {
		$this->remove_temp_dir();
		parent::tearDown();
	}

	protected function setUp(): void {
		parent::setUp();
		$this->make_temp_dir();
	}

	public function test_paths_follow_the_documented_layout(): void {
		$store = $this->store();

		self::assertSame( 'static/example.com/index.html', $store->relative_path( 'example.com', '/', false, false ) );
		self::assertSame( 'static/example.com/index-https.html', $store->relative_path( 'example.com', '/', true, false ) );
		self::assertSame(
			'static/example.com/productos/categoria-a/index-https.html',
			$store->relative_path( 'example.com', '/productos/categoria-a/', true, false )
		);
		self::assertSame(
			'static/example.com/productos/categoria-a/index-https-mobile.html',
			$store->relative_path( 'example.com', '/productos/categoria-a/', true, true )
		);
		self::assertSame(
			'static/example.com/productos/categoria-a/index.html',
			$store->relative_path( 'example.com', '/productos/categoria-a', false, false ),
			'a permalink without a trailing slash maps to the same directory'
		);
	}

	public function test_an_alias_host_is_stored_under_the_canonical_directory(): void {
		$store = $this->store();

		self::assertSame( 'static/example.com/x/index.html', $store->relative_path( 'www.example.com', '/x/', false, false ) );
		self::assertSame( 'static/example.com/x/index.html', $store->relative_path( 'WWW.Example.COM:443', '/x/', false, false ) );
	}

	public function test_a_host_outside_the_allow_list_never_produces_a_path(): void {
		$store = $this->store();

		self::assertNull( $store->relative_path( 'evil.com', '/', false, false ) );
		self::assertNull( $store->relative_path( '', '/', false, false ) );
		self::assertNull( $store->relative_path( 'example.com.evil.com', '/', false, false ) );
		self::assertNull( $store->relative_path( '../example.com', '/', false, false ) );
	}

	public function test_a_path_that_is_not_a_plain_public_path_never_produces_a_path(): void {
		$store = $this->store();

		$invalid = array(
			'',
			'relative/path',
			'/../etc/passwd',
			'/a/../../b/',
			'/a//b/',
			'/a/./b/',
			'/a\\b',
			'/a%2fb',
			'/a?b=1',
			'/a#frag',
			"/a\tb",
			"/a\nb",
			'/añejo/',
			'/' . str_repeat( 'a', 300 ),
			'/' . str_repeat( 'a/', 600 ),
		);

		foreach ( $invalid as $path ) {
			self::assertNull( $store->relative_path( 'example.com', $path, false, false ), 'accepted an unsafe path: ' . $path );
		}
	}

	public function test_write_creates_the_html_and_the_precompressed_copy(): void {
		$store = $this->store();
		$html  = '<!doctype html><html><body><h1>Hola</h1></body></html>';

		$outcome = $store->write( 'example.com', '/hola/', true, false, $html );

		self::assertTrue( $outcome->ok() );
		self::assertSame( Outcome::WRITTEN, $outcome->reason() );

		$html_path = $this->root() . '/static/example.com/hola/index-https.html';
		$gz_path   = $html_path . '.gz';

		self::assertSame( $html_path, $outcome->file() );
		self::assertSame( $html, (string) file_get_contents( $html_path ) );
		self::assertFileExists( $gz_path );
		self::assertSame( $html, (string) gzdecode( (string) file_get_contents( $gz_path ) ) );
	}

	public function test_write_without_precompression_writes_no_gz(): void {
		$store = $this->store( false );

		$store->write( 'example.com', '/hola/', true, false, '<html></html>' );

		self::assertFileExists( $this->temp_dir() . '/static/example.com/hola/index-https.html' );
		self::assertFileDoesNotExist( $this->temp_dir() . '/static/example.com/hola/index-https.html.gz' );
	}

	public function test_writing_the_same_bytes_twice_reports_no_change(): void {
		$store = $this->store();

		$store->write( 'example.com', '/hola/', true, false, '<html>uno</html>' );
		$outcome = $store->write( 'example.com', '/hola/', true, false, '<html>uno</html>' );

		self::assertSame( Outcome::UNCHANGED, $outcome->reason() );
		self::assertFalse( $outcome->changed() );
	}

	public function test_writing_new_bytes_replaces_the_copy(): void {
		$store = $this->store();

		$store->write( 'example.com', '/hola/', true, false, '<html>uno</html>' );
		$store->write( 'example.com', '/hola/', true, false, '<html>dos</html>' );

		$path = $this->temp_dir() . '/static/example.com/hola/index-https.html';

		self::assertSame( '<html>dos</html>', (string) file_get_contents( $path ) );
		self::assertSame( '<html>dos</html>', (string) gzdecode( (string) file_get_contents( $path . '.gz' ) ) );
	}

	public function test_write_refuses_an_unknown_host_and_writes_nothing(): void {
		$store = $this->store();

		$outcome = $store->write( 'evil.com', '/', true, false, '<html></html>' );

		self::assertFalse( $outcome->ok() );
		self::assertSame( Outcome::INVALID_HOST, $outcome->reason() );
		self::assertDirectoryDoesNotExist( $this->temp_dir() . '/static' );
	}

	public function test_write_refuses_an_unsafe_path_and_writes_nothing(): void {
		$store = $this->store();

		foreach ( array( '/../x/', '/a%2fb/', '/a?b=1' ) as $path ) {
			$outcome = $store->write( 'example.com', $path, true, false, '<html></html>' );

			self::assertSame( Outcome::INVALID_PATH, $outcome->reason(), 'accepted ' . $path );
		}

		self::assertDirectoryDoesNotExist( $this->temp_dir() . '/static' );
	}

	public function test_write_refuses_empty_content(): void {
		$store = $this->store();

		$outcome = $store->write( 'example.com', '/', true, false, '' );

		self::assertSame( Outcome::EMPTY_CONTENT, $outcome->reason() );
		self::assertFileDoesNotExist( $this->temp_dir() . '/static/example.com/index-https.html' );
	}

	public function test_remove_deletes_both_copies(): void {
		$store = $this->store();
		$path  = $this->temp_dir() . '/static/example.com/hola/index-https.html';

		$store->write( 'example.com', '/hola/', true, false, '<html></html>' );

		$outcome = $store->remove( 'example.com', '/hola/', true, false );

		self::assertTrue( $outcome->ok() );
		self::assertSame( Outcome::WRITTEN, $outcome->reason() );
		self::assertFileDoesNotExist( $path );
		self::assertFileDoesNotExist( $path . '.gz' );

		self::assertSame( Outcome::MISSING, $store->remove( 'example.com', '/hola/', true, false )->reason() );
	}

	public function test_purge_empties_the_static_tree_and_leaves_the_rest_of_the_cache_alone(): void {
		$store = $this->store();

		$store->write( 'example.com', '/', true, false, '<html>home</html>' );
		$store->write( 'example.com', '/hola/', true, false, '<html>hola</html>' );
		$store->write( 'www.example.com', '/x/', false, true, '<html>x</html>' );

		file_put_contents( $this->temp_dir() . '/config.php', "<?php return array();\n" );
		file_put_contents( $this->temp_dir() . '/static/notas.txt', 'no es una página' );

		self::assertSame( 7, $store->purge(), 'three html copies, three gz copies and one stray file inside the tree' );
		self::assertFileExists( $this->temp_dir() . '/config.php' );
		self::assertFileDoesNotExist( $this->temp_dir() . '/static/example.com/index-https.html' );
		self::assertDirectoryExists( $this->temp_dir() . '/static' );
	}

	public function test_write_prepares_the_tree_with_a_safe_cache_control_for_the_copies(): void {
		$store = $this->store();

		$store->write( 'example.com', '/hola/', true, false, '<html></html>' );

		$guard = $this->temp_dir() . '/static/.htaccess';

		self::assertFileExists( $guard );

		$contents = (string) file_get_contents( $guard );

		self::assertStringContainsString( 'Header set Cache-Control "max-age=0, must-revalidate"', $contents );
		self::assertStringContainsString( 'Header merge Vary "Accept-Encoding"', $contents );
		self::assertStringContainsString( '<IfModule mod_headers.c>', $contents );

		// The copies live inside the cache tree, whose own guard denies everything
		// below it. A `Require all denied` in the parent is inherited by every child
		// directory, so the copies were answered with `403` on the live site and the
		// rewrite rule made every cached page a 403 instead of a hit (G5.2, found live).
		// The static tree is the one directory that has to say so explicitly.
		self::assertMatchesRegularExpression( '/<IfModule mod_authz_core\.c>\s*\n\s*Require all granted/', $contents );
		self::assertMatchesRegularExpression( '/<IfModule !mod_authz_core\.c>\s*\n\s*Order allow,deny\s*\n\s*Allow from all/', $contents );

		self::assertFileExists( $this->temp_dir() . '/static/index.php' );
		self::assertStringNotContainsString( 'We Cache Static: 0', (string) file_get_contents( $this->temp_dir() . '/static/index.php' ) );
		self::assertStringNotContainsString( '?>', (string) file_get_contents( $this->temp_dir() . '/static/index.php' ) );
	}

	public function test_prepare_is_idempotent_and_never_rewrites_identical_guards(): void {
		$store = $this->store();

		self::assertTrue( $store->prepare() );

		$guard  = $this->temp_dir() . '/static/.htaccess';
		$before = (string) file_get_contents( $guard );
		$mtime  = (int) filemtime( $guard );

		self::assertTrue( $store->prepare() );
		self::assertSame( $before, (string) file_get_contents( $guard ) );
		self::assertSame( $mtime, (int) filemtime( $guard ) );
	}

	public function test_purge_keeps_the_tree_guards(): void {
		$store = $this->store();

		$store->write( 'example.com', '/hola/', true, false, '<html></html>' );
		$store->purge();

		self::assertFileExists( $this->temp_dir() . '/static/.htaccess' );
		self::assertFileExists( $this->temp_dir() . '/static/index.php' );
		self::assertFileDoesNotExist( $this->temp_dir() . '/static/example.com/hola/index-https.html' );
	}

	/**
	 * Turning the feature off takes the guards and the directory too (F7 probe).
	 *
	 * `purge( false )` is what `Server::purge_static( true )` calls when G5.2 is
	 * switched off: an empty `static/` that still says `Require all granted` is an
	 * open door to whatever lands there next, and a copy left behind keeps being
	 * handed out by a rule, a link or a shared cache. The tree is two copies (no
	 * precompression, so no `.gz`) plus the two guard files, and the directory goes.
	 */
	public function test_purge_without_guards_removes_the_copies_the_guards_and_the_directory(): void {
		$store = $this->store( false );

		$store->write( 'example.com', '/', true, false, '<html>home</html>' );
		$store->write( 'example.com', '/productos/', true, false, '<html>productos</html>' );

		$base = $this->temp_dir() . '/static';

		self::assertFileExists( $base . '/.htaccess', 'the case starts with a prepared tree' );
		self::assertFileExists( $base . '/index.php' );

		self::assertSame( 4, $store->purge( false ), 'two copies and the two guard files of the tree' );
		self::assertDirectoryDoesNotExist( $base );
	}

	public function test_the_store_keeps_the_cache_root_it_was_given(): void {
		$store = $this->store();

		self::assertSame( $this->root(), $store->root(), 'the store normalises the separator, nothing else' );
	}
}
