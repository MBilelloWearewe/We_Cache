<?php
/**
 * Compressed static copies have to be reachable (F1).
 *
 * G5.2 writes `index-….html.gz` next to every copy when `precompress` is on (its
 * default) and the Apache block rewrites a request that sends
 * `Accept-Encoding: gzip` to that file. Every browser sends it.
 *
 * The root guard of the cache tree denies by extension, inherited into `static/`
 * (a child `Require all granted` never wins against a `<FilesMatch>` denial from
 * the parent), and it listed `gz`: no state file of this plugin is a gzip archive,
 * so that entry protected nothing and turned the rewrite into a **403** for every
 * browser on Apache -- the whole point of G5.2, broken by one extension.
 *
 * The guard's bytes are shared with the drop-in, so both copies are pinned here and
 * `tests/dropin/GuardMirrorTest.php` proves the engine writes exactly these.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Server;

use PHPUnit\Framework\TestCase;
use WeCache\Guard;
use WeCache\Server\BypassPolicy;
use WeCache\Server\Rules;
use WeCache\Server\StaticSettings;

require_once WE_CACHE_PLUGIN_DIR . 'includes/class-guard.php';

final class CompressedStaticTest extends TestCase {

	/**
	 * @return array<string, string>
	 */
	private function sites(): array {
		return array( 'example.com' => 'example.com' );
	}

	/**
	 * The static block with compression on, as the plugin writes it.
	 */
	private function block(): string {
		$block = Rules::static_html(
			StaticSettings::from_array(
				array(
					'enabled'     => '1',
					'precompress' => '1',
				)
			),
			$this->sites(),
			BypassPolicy::defaults()
		);

		self::assertNotNull( $block, 'the static block must exist with the feature on' );

		return $block->render();
	}

	/**
	 * No state artifact of this plugin is a `.gz`, so the guard must not deny it.
	 */
	public function test_the_root_guard_does_not_deny_the_compressed_copies(): void {
		self::assertStringNotContainsString(
			'gz',
			Guard::ROOT_HTACCESS_CONTENTS,
			'the root guard denies state files by extension: `gz` is a static copy, never a state file'
		);

		// The rest of the list is what actually has to stay denied: the state files are
		// `.php`, and a few plain-text leftovers of older versions.
		self::assertSame(
			2,
			substr_count( Guard::ROOT_HTACCESS_CONTENTS, '\\.(php|phtml|phar|txt|json|log|lock|tmp|bak)$' ),
			'both Apache syntaxes keep the deny list, and it no longer mentions gz'
		);

		self::assertStringContainsString( 'Options -Indexes', Guard::ROOT_HTACCESS_CONTENTS );
	}

	/**
	 * The subdirectory guard is still a blanket denial: only the root is targeted.
	 */
	public function test_the_subdirectory_guard_still_denies_everything(): void {
		self::assertStringContainsString( 'Require all denied', Guard::HTACCESS_CONTENTS );
		self::assertStringNotContainsString( 'FilesMatch', Guard::HTACCESS_CONTENTS );
	}

	/**
	 * A request that accepts gzip is rewritten to the compressed copy, and the one
	 * that does not still gets the plain file: the pair has to be complete.
	 */
	public function test_the_block_serves_the_gzip_copy_only_when_the_browser_accepts_it(): void {
		$block = $this->block();

		self::assertStringContainsString( 'RewriteCond %{HTTP:Accept-Encoding} gzip', $block );
		self::assertStringContainsString( 'RewriteRule ^$ /wp-content/cache/we-cache/static/example.com/index-https.html.gz [L]', $block );
		self::assertStringContainsString( 'RewriteRule ^$ /wp-content/cache/we-cache/static/example.com/index-https.html [L]', $block );

		// Every gzip rule is immediately preceded by the condition that guards it.
		$lines = explode( "\n", $block );

		foreach ( $lines as $index => $line ) {
			if ( ! str_contains( $line, '.html.gz' ) ) {
				continue;
			}

			$previous = array();
			$back     = $index - 1;

			while ( $back >= 0 && '' !== trim( $lines[ $back ] ) ) {
				$previous[] = trim( $lines[ $back ] );
				--$back;
			}

			self::assertContains( 'RewriteCond %{HTTP:Accept-Encoding} gzip', $previous, 'a .gz target without the Accept-Encoding condition 403s or serves gzip to a client that cannot read it' );
		}
	}

	/**
	 * With compression off, no `.gz` target is generated at all.
	 */
	public function test_without_precompression_no_gzip_target_is_generated(): void {
		$block = Rules::static_html(
			StaticSettings::from_array(
				array(
					'enabled'     => '1',
					'precompress' => '0',
				)
			),
			$this->sites(),
			BypassPolicy::defaults()
		);

		self::assertNotNull( $block );
		self::assertStringNotContainsString( '.html.gz', $block->render() );
	}

	/**
	 * The static tree keeps its own allowing guard, which is what makes the copy
	 * readable at all inside a tree the root guard restricts.
	 */
	public function test_the_static_tree_keeps_its_allow_guard(): void {
		$contents = \WeCache\Server\StaticStore::HTACCESS_CONTENTS;

		self::assertStringContainsString( 'Require all granted', $contents );
		self::assertStringNotContainsString( 'FilesMatch "\\.(php', $contents, 'the static guard must not deny the copies it is there to allow' );
	}
}
