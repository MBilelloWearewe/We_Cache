<?php
/**
 * Purge hooks (G4.2, A4, T4.2).
 *
 * Content changes through routes other than "a post was saved": a comment is
 * approved, a term is renamed, a menu is edited, a plugin or the theme is
 * upgraded, an attachment is replaced. Each of those changes what a cached page
 * says, and each has to reach the purge — with a cap that degrades to a full
 * purge instead of leaving pages behind.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Purge;

use PHPUnit\Framework\TestCase;
use WeCache\Tests\Unit\Lifecycle\LifecycleHarness;

final class PurgeHooksTest extends TestCase {

	private LifecycleHarness $harness;

	protected function tearDown(): void {
		if ( isset( $this->harness ) ) {
			$tmp = $this->harness->temp_dir();

			$this->harness->cleanup();

			self::assertDirectoryDoesNotExist( $tmp );
		}

		parent::tearDown();
	}

	/**
	 * @param array<string, mixed> $flags Overrides on the fixture site.
	 */
	private function site( array $flags = array() ): LifecycleHarness {
		$this->harness = new LifecycleHarness(
			array_merge(
				array(
					'permalinks'          => array( 10 => 'https://example.com/productos/producto/' ),
					'posts'               => array(
						10 => array(
							'ID'        => 10,
							'post_type' => 'page',
							'post_name' => 'producto',
						),
					),
					'comments'            => array( 5 => array( 'comment_post_ID' => '10' ) ),
					'terms'               => array(
						5 => array(
							'term_id'  => 5,
							'taxonomy' => 'category',
							'url'      => 'https://example.com/categoria/lacteos/',
						),
					),
					'object_taxonomies'   => array( 'page' => array() ),
					'taxonomies'          => array(
						'category' => array(
							'name'   => 'category',
							'public' => true,
						),
					),
					'types'               => array(
						'page' => array(
							'name'   => 'page',
							'public' => true,
						),
					),
					'permalink_structure' => '/%postname%/',
					'show_on_front'       => 'posts',
				),
				$flags
			)
		);

		$harness = $this->harness;

		$harness->set_options(
			array(
				'permalink_structure' => '/%postname%/',
				'show_on_front'       => 'posts',
			)
		);

		$harness->write(
			$harness->cache_root() . '/config.php',
			"<?php\nreturn array('schema' => 2, 'active' => true, 'generation' => 3, 'hosts' => array('example.com'));\n"
		);

		return $harness;
	}

	private function store( LifecycleHarness $harness, string $path ): string {
		$key  = sha1( 'https|example.com|' . $path . '|desktop' );
		$file = $harness->cache_root() . '/pages/example.com/3/' . $key . '.php';

		$harness->write( $file, "<?php exit; ?>\n" );

		return $file;
	}

	public function test_the_hooks_are_registered(): void {
		$harness = $this->site();

		$result = $harness->run(
			<<<'PHP'
\WeCache\Purge::boot();

return array_keys($GLOBALS['we_cache_hooks']);
PHP
		);

		foreach (
			array(
				'transition_post_status',
				'post_updated',
				'before_delete_post',
				'wp_insert_comment',
				'transition_comment_status',
				'edit_comment',
				'deleted_comment',
				'created_term',
				'edited_term',
				'delete_term',
				'edit_attachment',
				'wp_update_attachment_metadata',
				'wp_update_nav_menu',
				'wp_delete_nav_menu',
				'switch_theme',
				'customize_save_after',
				'permalink_structure_changed',
				'upgrader_process_complete',
				'update_option_sidebars_widgets',
				'updated_option',
				// The Divi static-CSS hooks are pinned in DiviStaticCssTest: only the
				// admin one (`et_builder_purge_static_css`) is an invalidation (S19).
				'woocommerce_product_set_stock',
				'woocommerce_product_set_stock_status',
			) as $hook
		) {
			self::assertContains( $hook, $result['data'], 'missing purge hook: ' . $hook );
		}
	}

	public function test_an_approved_comment_purges_its_post(): void {
		$harness = $this->site();

		$page = $this->store( $harness, '/productos/producto/' );

		$harness->run( "\\WeCache\\Purge::on_comment_status(5, 'approved', 'hold');" );

		self::assertFileDoesNotExist( $page );
	}

	public function test_a_comment_object_purges_its_post(): void {
		$harness = $this->site();

		$page = $this->store( $harness, '/productos/producto/' );

		$harness->run( "\\WeCache\\Purge::on_comment(5, (object) array('comment_post_ID' => '10'));" );

		self::assertFileDoesNotExist( $page );
	}

	public function test_a_new_term_purges_its_archive(): void {
		$harness = $this->site();

		$archive = $this->store( $harness, '/categoria/lacteos/' );

		$harness->run( "\\WeCache\\Purge::on_term_change(5, 5, 'category');" );

		self::assertFileDoesNotExist( $archive );
	}

	public function test_structural_changes_purge_everything(): void {
		$harness = $this->site();

		$this->store( $harness, '/productos/producto/' );

		$result = $harness->run(
			<<<'PHP'
$start = \WeCache\Engine::generation();

\WeCache\Purge::on_structure();

return array('start' => $start, 'end' => \WeCache\Engine::generation());
PHP
		);

		self::assertSame( (int) $result['data']['start'] + 1, (int) $result['data']['end'] );
	}

	public function test_a_widget_or_divi_option_change_purges_everything(): void {
		$harness = $this->site();

		$result = $harness->run(
			<<<'PHP'
$start = \WeCache\Engine::generation();

\WeCache\Purge::on_option('widget_text', array(), array(1));
\WeCache\Purge::on_option('et_divi', array(), array(1));
\WeCache\Purge::on_option('unrelated_plugin', 'a', 'b');

return array('start' => $start, 'end' => \WeCache\Engine::generation());
PHP
		);

		self::assertSame( (int) $result['data']['start'] + 2, (int) $result['data']['end'], 'only the two relevant options purge' );
	}

	public function test_a_draft_transition_never_purges_anything(): void {
		$harness = $this->site();

		$page = $this->store( $harness, '/productos/producto/' );

		$harness->run( "\\WeCache\\Purge::on_transition('draft', 'draft', get_post(10));" );

		self::assertFileExists( $page, 'a post that was never published has no cached page to purge' );
	}
}
