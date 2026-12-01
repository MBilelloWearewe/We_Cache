<?php
/**
 * The path matrix of a content purge (G4.1, A4, T4.1).
 *
 * Purging only the permalink of a post left every listing that shows it stale:
 * the home, the posts page, the archive, each term, the author, the date
 * archives and the paginated pages of all of them. The matrix is the list of
 * paths a visitor could have cached for that post, and it is what the purge
 * deletes — with no guessing about which pages WordPress actually renders.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Purge;

use PHPUnit\Framework\TestCase;
use WeCache\Tests\Unit\Lifecycle\LifecycleHarness;

final class PostPurgeMatrixTest extends TestCase {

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
	 * @param array<string, mixed> $overrides Flags on top of the fixture site.
	 */
	private function site( array $overrides = array() ): LifecycleHarness {
		$base = 'https://example.com';

		$flags = array(
			'permalink_structure' => '/%postname%/',
			'posts'               => array(
				10 => array(
					'ID'          => 10,
					'post_type'   => 'producto',
					'post_name'   => 'producto-1300g',
					'post_author' => 4,
					'post_date'   => '2026-11-30 10:00:00',
					'post_parent' => 0,
				),
				20 => array(
					'ID'          => 20,
					'post_type'   => 'post',
					'post_name'   => 'novedad',
					'post_author' => 4,
					'post_date'   => '2026-11-30 11:00:00',
					'post_parent' => 0,
				),
				30 => array(
					'ID'          => 30,
					'post_type'   => 'page',
					'post_name'   => 'hija',
					'post_author' => 4,
					'post_date'   => '2026-11-30 12:00:00',
					'post_parent' => 31,
				),
				31 => array(
					'ID'          => 31,
					'post_type'   => 'page',
					'post_name'   => 'madre',
					'post_author' => 4,
					'post_date'   => '2026-11-30 12:00:00',
					'post_parent' => 0,
				),
			),
			'permalinks'          => array(
				10 => $base . '/productos/producto-1300g/',
				20 => $base . '/novedad/',
				30 => $base . '/madre/hija/',
				31 => $base . '/madre/',
			),
			'post_terms'          => array(
				10 => array(
					'categoria' => array( 5, 6 ),
					'etiqueta'  => array( 7 ),
				),
				20 => array(
					'category' => array( 5 ),
					'post_tag' => array( 7 ),
				),
			),
			'terms'               => array(
				5 => array(
					'term_id'  => 5,
					'taxonomy' => 'categoria',
					'url'      => $base . '/categoria/lacteos/',
				),
				6 => array(
					'term_id'  => 6,
					'taxonomy' => 'categoria',
					'url'      => $base . '/categoria/bebibles/',
				),
				7 => array(
					'term_id'  => 7,
					'taxonomy' => 'etiqueta',
					'url'      => $base . '/etiqueta/producto/',
				),
			),
			'types'               => array(
				'post'     => array(
					'name'        => 'post',
					'public'      => true,
					'has_archive' => true,
				),
				'producto' => array(
					'name'        => 'producto',
					'public'      => true,
					'has_archive' => true,
				),
				'interno'  => array(
					'name'        => 'interno',
					'public'      => false,
					'has_archive' => false,
				),
				'page'     => array(
					'name'   => 'page',
					'public' => true,
				),
			),
			'archives'            => array(
				'post'     => $base . '/novedades/',
				'producto' => $base . '/productos/',
			),
			'authors'             => array( 4 => $base . '/author/ana/' ),
			'object_taxonomies'   => array(
				'post'     => array( 'category', 'post_tag' ),
				'producto' => array( 'categoria', 'etiqueta' ),
				'page'     => array(),
			),
			'taxonomies'          => array(
				'category'  => array(
					'name'   => 'category',
					'public' => true,
				),
				'post_tag'  => array(
					'name'   => 'post_tag',
					'public' => true,
				),
				'categoria' => array(
					'name'   => 'categoria',
					'public' => true,
				),
				'etiqueta'  => array(
					'name'   => 'etiqueta',
					'public' => true,
				),
				'secreta'   => array(
					'name'   => 'secreta',
					'public' => false,
				),
			),
			'date_links'          => array(
				'year'  => array( 2026 => $base . '/2026/' ),
				'month' => array( '2026-11' => $base . '/2026/11/' ),
			),
			'show_on_front'       => 'page',
			'page_on_front'       => 31,
			'page_for_posts'      => 40,
			'sticky'              => array(),
		);

		$this->harness = new LifecycleHarness( array_merge( $flags, $overrides ) );
		$this->harness->set_options(
			array(
				'permalink_structure' => (string) ( $overrides['permalink_structure'] ?? $flags['permalink_structure'] ),
				'show_on_front'       => (string) $flags['show_on_front'],
				'page_on_front'       => (int) $flags['page_on_front'],
				'page_for_posts'      => (int) $flags['page_for_posts'],
			)
		);

		return $this->harness;
	}

	public function test_a_custom_post_type_in_two_terms_lists_every_path(): void {
		$harness = $this->site();

		$result = $harness->run( 'return \WeCache\Purge::paths_for_post( get_post(10) );' );

		$paths = $result['data'];

		foreach (
			array(
				'/productos/producto-1300g/',
				'/productos/',
				'/categoria/lacteos/',
				'/categoria/bebibles/',
				'/etiqueta/producto/',
				'/author/ana/',
				'/2026/',
				'/2026/11/',
			) as $expected
		) {
			self::assertContains( $expected, $paths, 'missing path: ' . $expected );
		}

		// Pagination is enumerated up to the cap, never past it.
		self::assertContains( '/categoria/lacteos/page/2/', $paths );
		self::assertNotContains( '/categoria/lacteos/page/6/', $paths );

		// A CPT is not on the posts page of the blog, so that path is not here.
		self::assertNotContains( '/blog/', $paths );
	}

	public function test_a_regular_post_is_purged_where_it_is_listed(): void {
		$harness = $this->site();

		$result = $harness->run( 'return \WeCache\Purge::paths_for_post( get_post(20) );' );

		$paths = $result['data'];

		self::assertContains( '/novedad/', $paths );
		self::assertContains( '/novedades/', $paths );
		self::assertContains( '/categoria/lacteos/', $paths );
		self::assertContains( '/etiqueta/producto/', $paths );
		self::assertNotContains( '/', $paths, 'a static front page does not list posts' );
	}

	public function test_a_slug_change_purges_the_previous_path_too(): void {
		$harness = $this->site();

		$result = $harness->run(
			<<<'PHP'
$after  = get_post(10);
$before = get_post(10);
$before->post_name = 'producto';

return \WeCache\Purge::paths_for_post($after, 'producto');
PHP
		);

		self::assertContains( '/productos/producto-1300g/', $result['data'] );
		self::assertContains( '/productos/producto/', $result['data'] );
	}

	public function test_old_slugs_wordpress_remembers_are_purged(): void {
		$harness = $this->site( array( 'post_meta' => array( 10 => array( '_wp_old_slug' => 'producto-viejo' ) ) ) );

		$result = $harness->run( 'return \WeCache\Purge::paths_for_post( get_post(10) );' );

		self::assertContains( '/productos/producto-viejo/', $result['data'] );
	}

	public function test_a_non_public_type_is_ignored(): void {
		$harness = $this->site(
			array(
				'posts' => array(
					50 => array(
						'ID'        => 50,
						'post_type' => 'interno',
						'post_name' => 'privado',
					),
				),
			)
		);

		$result = $harness->run( 'return \WeCache\Purge::paths_for_post( get_post(50) );' );

		self::assertSame( array(), $result['data'] );
	}

	public function test_revisions_and_internal_types_are_ignored(): void {
		$harness = $this->site(
			array(
				'posts' => array(
					60 => array(
						'ID'        => 60,
						'post_type' => 'revision',
						'post_name' => 'r',
					),
					61 => array(
						'ID'        => 61,
						'post_type' => 'nav_menu_item',
						'post_name' => 'n',
					),
					62 => array(
						'ID'        => 62,
						'post_type' => 'wp_block',
						'post_name' => 'b',
					),
				),
			)
		);

		$result = $harness->run(
			<<<'PHP'
return array(
	'revision' => \WeCache\Purge::paths_for_post(get_post(60)),
	'menu'     => \WeCache\Purge::paths_for_post(get_post(61)),
	'block'    => \WeCache\Purge::paths_for_post(get_post(62)),
);
PHP
		);

		self::assertSame( array(), $result['data']['revision'] );
		self::assertSame( array(), $result['data']['menu'] );
		self::assertSame( array(), $result['data']['block'] );
	}

	public function test_a_hierarchical_page_purges_its_ancestors(): void {
		$harness = $this->site();

		$result = $harness->run( 'return \WeCache\Purge::paths_for_post( get_post(30) );' );

		self::assertContains( '/madre/hija/', $result['data'] );
		self::assertContains( '/madre/', $result['data'] );
	}

	public function test_the_static_front_page_purges_the_home(): void {
		$harness = $this->site();

		$result = $harness->run( 'return \WeCache\Purge::paths_for_post( get_post(31) );' );

		self::assertContains( '/', $result['data'] );
	}

	public function test_plain_permalinks_only_purge_the_home(): void {
		$harness = $this->site( array( 'permalink_structure' => '' ) );

		$result = $harness->run(
			<<<'PHP'
return array(
	'post' => \WeCache\Purge::paths_for_post(get_post(20)),
	'page' => \WeCache\Purge::paths_for_post(get_post(30)),
);
PHP
		);

		self::assertSame( array( '/' ), $result['data']['post'] );
		self::assertSame( array(), $result['data']['page'] );
	}
}
