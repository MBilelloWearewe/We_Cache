<?php
/**
 * The README documents every setting (G9.5).
 *
 * A settings screen whose help text lives only in the code is a screen nobody
 * can operate: the README is the document an operator reads before touching a
 * dangerous option, and a key that exists in `Schema` but not in the README is a
 * key nobody documented. This case derives the list from the schema, so adding a
 * field fails the suite until the README covers it.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Admin;

use WeCache\Admin\Schema;

final class ReadmeCoverageTest extends AdminTestCase {

	public function test_every_schema_key_is_documented_in_the_readme(): void {
		$readme = (string) file_get_contents( WE_CACHE_PLUGIN_DIR . 'README.md' );

		self::assertNotSame( '', $readme, 'plugin/README.md must exist and ship with the plugin' );

		$missing = array();

		foreach ( array_keys( Schema::fields() ) as $id ) {
			if ( ! str_contains( $readme, (string) $id ) ) {
				$missing[] = $id;
			}
		}

		self::assertSame( array(), $missing, 'settings missing from plugin/README.md: ' . implode( ', ', $missing ) );
	}

	/**
	 * The nine tabs are the map of the screen: if one is not named in the README,
	 * the operator cannot find it.
	 */
	public function test_every_tab_is_named_in_the_readme(): void {
		$readme = (string) file_get_contents( WE_CACHE_PLUGIN_DIR . 'README.md' );

		foreach ( Schema::tabs() as $tab => $definition ) {
			self::assertStringContainsString( (string) $definition['label'], $readme, 'tab missing from the README: ' . $tab );
		}
	}
}
