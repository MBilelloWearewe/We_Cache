<?php
/**
 * The HTML API loads without WordPress.
 *
 * Optimizer tests (and the plugin's own rewriter, D10) work on
 * `WP_HTML_Tag_Processor`. This proves the bootstrap helper gives them that
 * class straight from the core sources, with no database, no `wp-settings.php`
 * and no WordPress constants.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class HtmlApiBootstrapTest extends TestCase {

	public function test_html_api_is_loaded_without_booting_wordpress(): void {
		self::assertFalse( defined( 'WPINC' ), 'the bootstrap must not boot WordPress' );

		we_cache_tests_load_html_api();

		self::assertTrue( class_exists( 'WP_HTML_Tag_Processor' ) );
		self::assertTrue( class_exists( 'WP_HTML_Processor' ) );
		self::assertTrue( class_exists( 'WP_HTML_Decoder' ) );
		self::assertTrue( function_exists( 'we_cache_tests_core_dir' ) );
	}

	public function test_tag_processor_rewrites_markup(): void {
		we_cache_tests_load_html_api();

		$processor = new \WP_HTML_Tag_Processor( '<div class="hero"><img src="hero.jpg" width="10" height="20"></div>' );

		self::assertTrue( $processor->next_tag( array( 'tag_name' => 'img' ) ) );
		self::assertSame( 'hero.jpg', $processor->get_attribute( 'src' ) );

		$processor->set_attribute( 'loading', 'lazy' );

		self::assertStringContainsString( 'loading="lazy"', $processor->get_updated_html() );
	}
}
