<?php
/**
 * The generated-image-sizes resolver the pipeline injects (G8.1).
 *
 * `LcpImage` may only offer files WordPress really created, so `WeCache\Html`
 * builds the candidate list from the attachment metadata: the original plus every
 * registered size, each with the width and height WordPress recorded at upload.
 * That is also the metadata that survives an offloaded media library, which is why
 * it is the first source and not `getimagesize()`.
 *
 * The cases here pin the two halves that matter for a cache: nothing is invented
 * (a URL that is not an attachment, or metadata without a file, returns nothing)
 * and the answer is cached per URL, because it runs on the store path.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Integration;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;

final class ImageSourcesTest extends TestCase {

	private const UPLOADS = 'https://example.com/wp-content/uploads';

	/** @var array<string, mixed> */
	private array $transients = array();

	protected function setUp(): void {
		parent::setUp();

		Monkey\setUp();

		$this->transients = array();

		// Defined by WordPress core (`wp-includes/default-constants.php`); the
		// plugin reads it for the transient lifetime.
		if ( ! defined( 'WEEK_IN_SECONDS' ) ) {
			define( 'WEEK_IN_SECONDS', 604800 );
		}

		require_once WE_CACHE_PLUGIN_DIR . 'includes/class-html.php';

		Functions\when( 'wp_get_upload_dir' )->justReturn(
			array(
				'baseurl' => self::UPLOADS,
			)
		);
		Functions\when( 'trailingslashit' )->alias(
			static fn( $value ): string => rtrim( (string) $value, '/' ) . '/'
		);
		Functions\when( 'wp_basename' )->alias(
			static fn( $value ): string => basename( (string) $value )
		);
		Functions\when( 'set_transient' )->alias(
			function ( $key, $value ): bool {
				$this->transients[ (string) $key ] = $value;

				return true;
			}
		);
		Functions\when( 'get_transient' )->alias(
			fn( $key ) => $this->transients[ (string) $key ] ?? false
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();

		parent::tearDown();
	}

	/**
	 * Answers `attachment_url_to_postid()` with one id.
	 */
	private function attachment( int $id ): void {
		Functions\when( 'attachment_url_to_postid' )->justReturn( $id );
	}

	/**
	 * Answers `wp_get_attachment_metadata()` with one attachment.
	 *
	 * @param array<string, mixed> $meta Metadata.
	 */
	private function metadata( array $meta ): void {
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( $meta );
	}

	/**
	 * Answers `attachment_url_to_postid()` the way WordPress really does.
	 *
	 * Since core looks the URL up against `_wp_attached_file`, which holds the
	 * original file only, a sized URL answers `0` — the live site reproduced that
	 * with WP 7.1.5 and the hero of the home page.
	 *
	 * @param array<string, int> $map URL => attachment id.
	 */
	private function core_lookup( array $map ): void {
		Functions\when( 'attachment_url_to_postid' )->alias(
			static fn( $url ): int => (int) ( $map[ (string) $url ] ?? 0 )
		);
	}

	/**
	 * The real files of the live hero: the original plus the generated sizes.
	 */
	public function test_every_generated_file_is_returned(): void {
		$this->attachment( 1234 );
		$this->metadata(
			array(
				'file'   => '2026/11/example-banner-mobile.webp',
				'width'  => 1080,
				'height' => 1662,
				'sizes'  => array(
					'thumbnail'    => array(
						'file'   => 'example-banner-mobile-150x231.webp',
						'width'  => 150,
						'height' => 231,
					),
					'medium'       => array(
						'file'   => 'example-banner-mobile-300x462.webp',
						'width'  => 300,
						'height' => 462,
					),
					'medium_large' => array(
						'file'   => 'example-banner-mobile-768x1182.webp',
						'width'  => 768,
						'height' => 1182,
					),
				),
			)
		);

		$sources = \WeCache\Html::image_sources( self::UPLOADS . '/2026/11/example-banner-mobile-980x1508.webp' );

		self::assertSame(
			array(
				array(
					'url'    => self::UPLOADS . '/2026/11/example-banner-mobile.webp',
					'width'  => 1080,
					'height' => 1662,
				),
				array(
					'url'    => self::UPLOADS . '/2026/11/example-banner-mobile-150x231.webp',
					'width'  => 150,
					'height' => 231,
				),
				array(
					'url'    => self::UPLOADS . '/2026/11/example-banner-mobile-300x462.webp',
					'width'  => 300,
					'height' => 462,
				),
				array(
					'url'    => self::UPLOADS . '/2026/11/example-banner-mobile-768x1182.webp',
					'width'  => 768,
					'height' => 1182,
				),
			),
			$sources
		);
	}

	/**
	 * A file name in the metadata cannot leave the uploads directory (A3).
	 *
	 * `file` and `sizes[*][file]` are relative names WordPress wrote, but the
	 * metadata is a normal row: an import, a migration or a plugin can leave `..`, an
	 * absolute path, a backslash or a scheme in there, and the resolver turned each
	 * of them into a `<source>` the stored page advertises. Only a plain relative
	 * name becomes a candidate; the rest is dropped, never rewritten.
	 */
	public function test_a_metadata_file_name_that_is_not_a_plain_relative_name_yields_nothing(): void {
		$this->attachment( 1234 );

		$hostile = array(
			'traversal'      => '../secret.webp',
			'absolute'       => '/etc/passwd',
			'backslash'      => '2026\\11\\hero.webp',
			'windows escape' => '..\\..\\wp-config.php',
			'scheme'         => 'javascript:alert(1)',
			'scheme url'     => 'https://evil.example/hero.webp',
			'data uri'       => 'data:image/svg+xml;base64,PHN2Zz4=',
		);

		foreach ( $hostile as $label => $file ) {
			$this->metadata(
				array(
					'file'   => '2026/11/hero.webp',
					'width'  => 1200,
					'height' => 800,
					'sizes'  => array(
						'thumb' => array(
							'file'   => $file,
							'width'  => 150,
							'height' => 100,
						),
					),
				)
			);

			self::assertSame(
				array(
					array(
						'url'    => self::UPLOADS . '/2026/11/hero.webp',
						'width'  => 1200,
						'height' => 800,
					),
				),
				\WeCache\Html::image_sources( self::UPLOADS . '/2026/11/hero.webp' ),
				$label . ': ' . $file . ' must not reach the stored page'
			);
		}
	}

	/**
	 * The same rule on the way out of the transient (A3): a poisoned row is not a
	 * source, and the usable one next to it still is.
	 */
	public function test_a_poisoned_transient_is_filtered_before_it_reaches_the_page(): void {
		$url = self::UPLOADS . '/2026/11/hero.webp';

		$this->transients[ \WeCache\Html::SOURCES_TRANSIENT . md5( $url ) ] = array(
			array(
				'url'    => '../secret.webp',
				'width'  => 100,
				'height' => 50,
			),
			array(
				'url'    => '/etc/passwd',
				'width'  => 100,
				'height' => 50,
			),
			array(
				'url'    => 'javascript:alert(1)',
				'width'  => 100,
				'height' => 50,
			),
			array(
				'url'    => 'https://evil.example/..\\hero.webp',
				'width'  => 100,
				'height' => 50,
			),
			array(
				'url'    => $url,
				'width'  => 1200,
				'height' => 800,
			),
		);

		self::assertSame(
			array(
				array(
					'url'    => $url,
					'width'  => 1200,
					'height' => 800,
				),
			),
			\WeCache\Html::image_sources( $url )
		);
	}

	/**
	 * A sized URL that is not an attachment resolves to nothing: no guess, no
	 * invented file for a theme asset or a third-party image.
	 */
	public function test_a_url_that_is_not_an_attachment_yields_nothing(): void {
		$this->core_lookup( array() );

		self::assertSame( array(), \WeCache\Html::image_sources( self::UPLOADS . '/2026/11/theme-hero.webp' ) );
	}

	/**
	 * A **sized** URL still resolves to its attachment.
	 *
	 * This is the case the live site hit (G9 redeploy): the hero `src` is
	 * `…_mobile-980x1508.webp`, `attachment_url_to_postid()` answers `0` because
	 * `_wp_attached_file` holds the original, and a resolver that gives up there
	 * silently disables the whole `srcset`/`sizes` improvement on every Divi site.
	 */
	public function test_a_sized_url_resolves_through_its_original(): void {
		$original = self::UPLOADS . '/2026/11/example-banner-mobile.webp';

		$this->core_lookup( array( $original => 8024 ) );
		$this->metadata(
			array(
				'file'   => '2026/11/example-banner-mobile.webp',
				'width'  => 1080,
				'height' => 1662,
				'sizes'  => array(
					'medium'                          => array(
						'file'   => 'example-banner-mobile-195x300.webp',
						'width'  => 195,
						'height' => 300,
					),
					'et-pb-image--responsive--tablet' => array(
						'file'   => 'example-banner-mobile-980x1508.webp',
						'width'  => 980,
						'height' => 1508,
					),
					'et-pb-image--responsive--phone'  => array(
						'file'   => 'example-banner-mobile-480x739.webp',
						'width'  => 480,
						'height' => 739,
					),
				),
			)
		);

		$sources = \WeCache\Html::image_sources( self::UPLOADS . '/2026/11/example-banner-mobile-980x1508.webp' );

		self::assertSame(
			array( 1080, 195, 980, 480 ),
			array_column( $sources, 'width' )
		);
	}

	/**
	 * The width/height of a sized URL also comes from the metadata.
	 *
	 * Same entry point, same defect: the fallback is `getimagesize()`, which needs
	 * the file on this server. On an offloaded media library (the AWS target of S6)
	 * the dimensions of every image would be unknown, and an image without
	 * dimensions is a layout shift.
	 */
	public function test_dimensions_of_a_sized_url_come_from_the_metadata(): void {
		$original = self::UPLOADS . '/2026/11/example-banner-mobile.webp';

		$this->core_lookup( array( $original => 8024 ) );
		Functions\when( 'wp_parse_url' )->alias(
			static fn( $url, $component = -1 ) => parse_url( (string) $url, $component )
		);
		Functions\when( 'home_url' )->justReturn( 'https://example.com' );
		// Not under `wp-content`/`wp-includes`: the local-file fallback never runs here,
		// which is exactly the offloaded-media case this case is about.
		Functions\when( 'content_url' )->justReturn( 'https://example.com/cdn-content' );
		Functions\when( 'includes_url' )->justReturn( 'https://example.com/cdn-includes' );
		$this->metadata(
			array(
				'file'   => '2026/11/example-banner-mobile.webp',
				'width'  => 1080,
				'height' => 1662,
				'sizes'  => array(
					'et-pb-image--responsive--tablet' => array(
						'file'   => 'example-banner-mobile-980x1508.webp',
						'width'  => 980,
						'height' => 1508,
					),
				),
			)
		);

		self::assertSame(
			array( 980, 1508 ),
			\WeCache\Html::dimensions( self::UPLOADS . '/2026/11/example-banner-mobile-980x1508.webp' )
		);
	}

	/**
	 * A `-scaled` image resolves through the file WordPress really attached.
	 *
	 * Big uploads are stored as `hero-scaled.jpg` while their sizes are named after
	 * the original (`hero-2048x1365.jpg`), so stripping the size suffix is not enough.
	 */
	public function test_a_scaled_image_resolves_through_the_attached_file(): void {
		$scaled = self::UPLOADS . '/2026/11/hero-scaled.jpg';

		$this->core_lookup( array( $scaled => 77 ) );
		$this->metadata(
			array(
				'file'   => '2026/11/hero-scaled.jpg',
				'width'  => 2048,
				'height' => 1365,
				'sizes'  => array(),
			)
		);

		self::assertSame(
			array(
				array(
					'url'    => $scaled,
					'width'  => 2048,
					'height' => 1365,
				),
			),
			\WeCache\Html::image_sources( self::UPLOADS . '/2026/11/hero-2048x1365.jpg' )
		);
	}

	/**
	 * A failed resolution is not cached for a week.
	 *
	 * Caching the empty answer kept the live site's hero disabled after the plugin
	 * learned to resolve sized URLs: the answer has to be able to change.
	 */
	public function test_a_failed_resolution_is_not_cached(): void {
		$original = self::UPLOADS . '/2026/11/hero.webp';
		$calls    = 0;

		Functions\when( 'attachment_url_to_postid' )->alias(
			static function ( $url ) use ( &$calls, $original ): int {
				++$calls;

				return $calls > 1 && (string) $url === $original ? 1234 : 0;
			}
		);
		$this->metadata(
			array(
				'file'   => '2026/11/hero.webp',
				'width'  => 1080,
				'height' => 1662,
			)
		);

		self::assertSame( array(), \WeCache\Html::image_sources( $original ) );

		self::assertCount( 1, \WeCache\Html::image_sources( $original ) );
	}

	/**
	 * Metadata without a `file` cannot name a URL, so it yields nothing.
	 */
	public function test_metadata_without_a_file_yields_nothing(): void {
		$this->attachment( 1234 );
		$this->metadata( array( 'width' => 1080 ) );

		self::assertSame( array(), \WeCache\Html::image_sources( self::UPLOADS . '/2026/11/hero.webp' ) );
	}

	/**
	 * Sizes without real dimensions are dropped: a `srcset` candidate without a
	 * width would make the browser guess.
	 */
	public function test_sizes_without_dimensions_are_dropped(): void {
		$this->attachment( 1234 );
		$this->metadata(
			array(
				'file'  => '2026/11/hero.webp',
				'width' => 0,
				'sizes' => array(
					'broken' => array( 'file' => 'hero-x.webp' ),
					'ok'     => array(
						'file'   => 'hero-480x320.webp',
						'width'  => 480,
						'height' => 320,
					),
				),
			)
		);

		self::assertSame(
			array(
				array(
					'url'    => self::UPLOADS . '/2026/11/hero-480x320.webp',
					'width'  => 480,
					'height' => 320,
				),
			),
			\WeCache\Html::image_sources( self::UPLOADS . '/2026/11/hero.webp' )
		);
	}

	/**
	 * The answer is cached: the store path asks once per attachment, not once per
	 * page.
	 */
	public function test_the_answer_is_cached_per_url(): void {
		$this->attachment( 1234 );
		Functions\expect( 'wp_get_attachment_metadata' )->once()->andReturn(
			array(
				'file'   => '2026/11/hero.webp',
				'width'  => 1080,
				'height' => 1662,
			)
		);

		$url = self::UPLOADS . '/2026/11/hero.webp';

		\WeCache\Html::image_sources( $url );
		$second = \WeCache\Html::image_sources( $url );

		self::assertCount( 1, $second );
		self::assertArrayHasKey( \WeCache\Html::SOURCES_TRANSIENT . md5( $url ), $this->transients );
	}

	/**
	 * A site whose media lives elsewhere answers with the directory the metadata
	 * records, never with the uploads root.
	 */
	public function test_the_url_follows_the_metadata_directory(): void {
		$this->attachment( 99 );
		$this->metadata(
			array(
				'file'   => '2025/03/nested/photo.jpg',
				'width'  => 1200,
				'height' => 800,
				'sizes'  => array(),
			)
		);

		self::assertSame(
			array(
				array(
					'url'    => self::UPLOADS . '/2025/03/nested/photo.jpg',
					'width'  => 1200,
					'height' => 800,
				),
			),
			\WeCache\Html::image_sources( self::UPLOADS . '/2025/03/nested/photo.jpg' )
		);
	}
}
