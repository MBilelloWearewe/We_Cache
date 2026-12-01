<?php
/**
 * The marked `.htaccess` block (G5.1): insertion semantics and safety.
 *
 * The site's real `.htaccess` carries blocks from other plugins (SiteGround
 * Optimizer, the CSP header block) plus hand-written sections. The only thing
 * these tests accept is this: after installing, the file differs from the
 * original by exactly the marked block, and removing the block returns the file
 * to its original bytes.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Server;

use PHPUnit\Framework\TestCase;
use WeCache\Server\Block;
use WeCache\Server\Htaccess;
use WeCache\Server\Outcome;
use WeCache\Server\Rules;

final class HtaccessTest extends TestCase {

	use TempDir;

	private const NAME = 'We Cache';

	protected function setUp(): void {
		parent::setUp();
		$this->make_temp_dir();
	}

	protected function tearDown(): void {
		$this->remove_temp_dir();
		parent::tearDown();
	}

	/**
	 * @param list<string> $lines
	 */
	private function block( string $name = self::NAME, array $lines = array( '# una regla', '# otra regla' ) ): Block {
		return new Block( $name, $lines );
	}

	public function test_supports_apache_and_litespeed_but_never_nginx(): void {
		self::assertTrue( Htaccess::supports( 'Apache/2.4.62 (Unix) OpenSSL/3.0.13' ) );
		self::assertTrue( Htaccess::supports( 'Apache' ) );
		self::assertTrue( Htaccess::supports( 'LiteSpeed' ) );
		self::assertTrue( Htaccess::supports( 'litespeed web server' ) );

		self::assertFalse( Htaccess::supports( 'nginx/1.24.0' ) );
		self::assertFalse( Htaccess::supports( '' ) );
		self::assertFalse( Htaccess::supports( 'AmazonS3' ) );
	}

	public function test_install_only_adds_the_marked_block_to_the_real_site_fixture(): void {
		$original = $this->htaccess_fixture();
		$path     = $this->write_file( '.htaccess', $original );

		$outcome = Htaccess::install( $path, $this->block() );

		self::assertTrue( $outcome->ok() );
		self::assertSame( Outcome::WRITTEN, $outcome->reason() );
		self::assertTrue( $outcome->changed() );

		$installed = (string) file_get_contents( $path );

		self::assertStringStartsWith( $original, $installed, 'the existing file is a byte-for-byte prefix' );
		self::assertStringEndsWith( "# END We Cache\n", $installed );

		// The other plugins' blocks survive untouched, including the CSP block.
		self::assertStringContainsString( '# BEGIN Speed Optimizer', $installed );
		self::assertStringContainsString( 'Header set Content-Security-Policy', $installed );
		self::assertStringContainsString( '# BEGIN rl-rw-httpheaders', $installed );
		self::assertSame( $original, str_replace( '# BEGIN We Cache' . "\n# una regla\n# otra regla\n# END We Cache\n", '', $installed ) );
	}

	public function test_removing_the_block_restores_the_file_byte_for_byte(): void {
		$original = $this->htaccess_fixture();
		$path     = $this->write_file( '.htaccess', $original );

		Htaccess::install( $path, $this->block() );

		$outcome = Htaccess::remove( $path, self::NAME );

		self::assertTrue( $outcome->ok() );
		self::assertSame( Outcome::WRITTEN, $outcome->reason() );
		self::assertSame( $original, (string) file_get_contents( $path ) );
	}

	public function test_install_is_idempotent_and_does_not_touch_the_file_again(): void {
		$path = $this->write_file( '.htaccess', $this->htaccess_fixture() );

		Htaccess::install( $path, $this->block() );
		$first = (string) file_get_contents( $path );

		$outcome = Htaccess::install( $path, $this->block() );

		self::assertTrue( $outcome->ok() );
		self::assertSame( Outcome::UNCHANGED, $outcome->reason() );
		self::assertFalse( $outcome->changed() );
		self::assertSame( $first, (string) file_get_contents( $path ) );
	}

	public function test_replacing_the_block_keeps_its_position_and_the_rest_of_the_file(): void {
		$original = "# BEGIN Otro Plugin\n# END Otro Plugin\n\n# BEGIN We Cache\n# regla vieja\n# END We Cache\n\n# cola del archivo\n";
		$path     = $this->write_file( '.htaccess', $original );

		$backup_dir = $this->temp_dir() . '/private';
		mkdir( $backup_dir, 0777, true );

		$outcome = Htaccess::install( $path, $this->block(), $backup_dir );

		self::assertTrue( $outcome->ok() );
		self::assertSame( Outcome::WRITTEN, $outcome->reason() );

		$installed = (string) file_get_contents( $path );

		self::assertSame(
			"# BEGIN Otro Plugin\n# END Otro Plugin\n\n# BEGIN We Cache\n# una regla\n# otra regla\n# END We Cache\n\n# cola del archivo\n",
			$installed
		);

		// The backup holds the whole previous file, not only the old block.
		self::assertSame( $original, (string) file_get_contents( (string) $outcome->backup() ) );
	}

	public function test_replacing_an_existing_block_without_a_backup_directory_is_refused(): void {
		$original = "# BEGIN We Cache\n# regla vieja\n# END We Cache\n";
		$path     = $this->write_file( '.htaccess', $original );

		$outcome = Htaccess::install( $path, $this->block() );

		self::assertFalse( $outcome->ok() );
		self::assertSame( Outcome::NO_BACKUP_DIR, $outcome->reason() );
		self::assertFalse( $outcome->changed() );
		self::assertSame( $original, (string) file_get_contents( $path ) );
	}

	public function test_a_backup_that_cannot_be_written_aborts_the_install(): void {
		$original = "# BEGIN We Cache\n# regla vieja\n# END We Cache\n";
		$path     = $this->write_file( '.htaccess', $original );

		$outcome = Htaccess::install( $path, $this->block(), $this->temp_dir() . '/no-existe/private' );

		self::assertFalse( $outcome->ok() );
		self::assertSame( Outcome::BACKUP_FAILED, $outcome->reason() );
		self::assertSame( $original, (string) file_get_contents( $path ) );
	}

	public function test_the_first_install_does_not_need_a_backup_directory(): void {
		$path = $this->write_file( '.htaccess', "# BEGIN WordPress\n# END WordPress\n" );

		$outcome = Htaccess::install( $path, $this->block() );

		self::assertTrue( $outcome->ok() );
		self::assertSame( '', $outcome->backup() );
	}

	public function test_install_refuses_a_missing_htaccess_instead_of_creating_one(): void {
		$missing = $this->temp_dir() . '/.htaccess';

		$outcome = Htaccess::install( $missing, $this->block() );

		self::assertFalse( $outcome->ok() );
		self::assertSame( Outcome::MISSING, $outcome->reason() );
		self::assertFileDoesNotExist( $missing );
	}

	public function test_install_refuses_a_read_only_htaccess(): void {
		$original = "# BEGIN WordPress\n# END WordPress\n";
		$path     = $this->write_file( '.htaccess', $original );

		chmod( $path, 0444 );
		clearstatcache();

		self::assertFalse( is_writable( $path ), 'the fixture must really be read-only for this test to mean anything' );

		$outcome = Htaccess::install( $path, $this->block() );

		self::assertFalse( $outcome->ok() );
		self::assertSame( Outcome::NOT_WRITABLE, $outcome->reason() );
		self::assertSame( $original, (string) file_get_contents( $path ) );
	}

	public function test_a_begin_marker_without_its_end_marker_is_malformed_and_never_rewritten(): void {
		$original = "# BEGIN WordPress\n# END WordPress\n\n# BEGIN We Cache\n# regla vieja sin cierre\n";
		$path     = $this->write_file( '.htaccess', $original );

		$outcome = Htaccess::install( $path, $this->block() );

		self::assertFalse( $outcome->ok() );
		self::assertSame( Outcome::MALFORMED, $outcome->reason() );
		self::assertSame( $original, (string) file_get_contents( $path ) );
		self::assertSame( $original, Htaccess::strip( $original, self::NAME ), 'strip never guesses' );
		self::assertTrue( Htaccess::malformed( $original, self::NAME ) );
	}

	public function test_a_foreign_block_whose_marker_only_shares_the_prefix_is_never_touched(): void {
		$original = "# BEGIN We Cache Extra\nRewriteRule ^ /otro [L]\n# END We Cache Extra\n";
		$path     = $this->write_file( '.htaccess', $original );

		self::assertFalse( Htaccess::has_block( $original, self::NAME ) );

		$outcome = Htaccess::install( $path, $this->block() );

		self::assertTrue( $outcome->ok() );

		$installed = (string) file_get_contents( $path );

		self::assertStringStartsWith( $original, $installed );
		self::assertSame( $original, Htaccess::strip( $installed, self::NAME ) );
	}

	public function test_a_crlf_file_keeps_its_line_endings(): void {
		$original = str_replace( "\n", "\r\n", $this->htaccess_fixture() );
		$path     = $this->write_file( '.htaccess', $original );

		Htaccess::install( $path, $this->block() );

		$installed = (string) file_get_contents( $path );

		self::assertStringContainsString( "# BEGIN We Cache\r\n# una regla\r\n# otra regla\r\n# END We Cache\r\n", $installed );
		self::assertStringNotContainsString( "# una regla\n", $installed, 'no lone LF inside a CRLF file' );
		self::assertSame( $original, Htaccess::strip( $installed, self::NAME ) );
	}

	public function test_a_file_without_a_final_newline_is_normalised_before_appending(): void {
		$path = $this->write_file( '.htaccess', '# sin salto final' );

		Htaccess::install( $path, $this->block() );

		$installed = (string) file_get_contents( $path );

		self::assertSame( "# sin salto final\n# BEGIN We Cache\n# una regla\n# otra regla\n# END We Cache\n", $installed );
		self::assertSame( "# sin salto final\n", Htaccess::strip( $installed, self::NAME ) );
	}

	public function test_remove_without_a_block_reports_nothing_to_do(): void {
		$original = "# BEGIN WordPress\n# END WordPress\n";
		$path     = $this->write_file( '.htaccess', $original );

		$outcome = Htaccess::remove( $path, self::NAME );

		self::assertTrue( $outcome->ok() );
		self::assertSame( Outcome::NOTHING, $outcome->reason() );
		self::assertFalse( $outcome->changed() );
		self::assertSame( $original, (string) file_get_contents( $path ) );
	}

	public function test_remove_reports_a_missing_file(): void {
		$outcome = Htaccess::remove( $this->temp_dir() . '/.htaccess', self::NAME );

		self::assertFalse( $outcome->ok() );
		self::assertSame( Outcome::MISSING, $outcome->reason() );
	}

	public function test_has_block_accepts_surrounding_whitespace_but_not_other_names(): void {
		self::assertTrue( Htaccess::has_block( "  # BEGIN We Cache  \n# END We Cache\n", self::NAME ) );
		self::assertFalse( Htaccess::has_block( "# BEGIN We Cache Static\n# END We Cache Static\n", self::NAME ) );
		self::assertFalse( Htaccess::has_block( '', self::NAME ) );
	}

	public function test_a_block_name_that_could_break_the_markers_is_rejected(): void {
		$this->expectException( \InvalidArgumentException::class );

		new Block( "We Cache\nRewriteRule ^ /x [L]", array( '# x' ) );
	}

	public function test_a_block_line_that_contains_a_newline_is_rejected(): void {
		$this->expectException( \InvalidArgumentException::class );

		new Block( self::NAME, array( "# x\nRewriteRule ^ /x [L]" ) );
	}

	/**
	 * A new block can be prepended, and prepending is what makes the static
	 * rewrite work on a WordPress site.
	 *
	 * Found on wp-env's Apache: the block was appended after WordPress' own
	 * `RewriteRule . /index.php [L]`, so the request was already handed to PHP and
	 * the static file was never served (the response kept `X-We-Cache: hit`).
	 */
	public function test_a_new_block_can_be_prepended_before_the_site_rules(): void {
		$site = "# BEGIN WordPress\nRewriteRule . /index.php [L]\n# END WordPress\n";

		$block = new Block( Rules::STATIC_HTML, array( 'RewriteRule ^$ /static/index.html [L]' ) );

		$prepended = Htaccess::apply( $site, $block, true );

		self::assertTrue( str_starts_with( $prepended, '# BEGIN ' . Rules::STATIC_HTML ), 'the block is the first thing in the file' );
		self::assertStringEndsWith( $site, $prepended, 'the site rules stay untouched below it' );

		// Removing it returns the file to exactly what the site had.
		self::assertSame( $site, Htaccess::strip( $prepended, Rules::STATIC_HTML ) );
	}

	/**
	 * PRESERVE: replacing an existing block keeps it where it is, even when the
	 * caller asks for a prepend. The file never reshuffles itself.
	 */
	public function test_replacing_an_existing_block_keeps_its_position(): void {
		$site  = "# BEGIN WordPress\nRewriteRule . /index.php [L]\n# END WordPress\n";
		$block = new Block( Rules::STATIC_HTML, array( 'RewriteRule ^$ /static/index.html [L]' ) );

		$appended = Htaccess::apply( $site, $block );

		$updated  = new Block( Rules::STATIC_HTML, array( 'RewriteRule ^$ /static/index-https.html [L]' ) );
		$replaced = Htaccess::apply( $appended, $updated, true );

		self::assertTrue( str_starts_with( $replaced, $site ), 'the block stayed below the site rules' );
		self::assertStringContainsString( 'index-https.html', $replaced );
		self::assertStringNotContainsString( '/static/index.html', $replaced );
	}
}
