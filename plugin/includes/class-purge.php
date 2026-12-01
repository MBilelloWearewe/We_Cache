<?php
/**
 * Invalidation.
 *
 * There is no reliable cron on the target site, so nothing here is deferred: a
 * purge deletes the affected files inside the same request that caused it.
 * Deleting a handful of local files costs microseconds, unlike calling a CDN.
 *
 * Three things make it complete:
 *
 * - **Every path a visitor could have cached** for a post (G4.1): the current
 *   and the previous permalink, the home and the posts page, the post type
 *   archive, every term of every public taxonomy, the author, the date
 *   archives and the ancestors of a hierarchical page — each with its
 *   pagination, and degrading to a full purge when the pagination passes the
 *   cap instead of leaving deep pages stale.
 * - **The hooks that change those paths** (G4.2): comments, terms, menus and
 *   widgets, theme and plugin upgrades, permalinks, attachments and the Divi
 *   static file hooks.
 * - **The layers in front of the site** (G2.5): after the files are gone, the
 *   hosting cache is told, because a proxy that keeps our HTML cannot be purged
 *   from here.
 *
 * The targeted purge derives the cache key from the path instead of scanning
 * every sidecar (G3.4): the files are at `pages/<host>/<generation>/<key>.php`,
 * so a path maps to a known set of names. Generation bumps go through
 * `Engine::bump_generation()`, which is serialized with `flock()`.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * This class owns a small tree of files inside wp-content/cache/ and talks to it
 * with the plain filesystem functions on purpose: WP_Filesystem needs credentials
 * in wp-admin, does not exist on the paths that must keep working (the drop-in
 * booting before WordPress, cron, WP-CLI), and adds no atomicity. Every call here
 * is guarded, every write is a temporary file plus rename().
 */
// phpcs:disable WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions

final class Purge {

	/**
	 * Paginated listings deeper than this are not enumerated: the affected
	 * archive is purged in full instead, so a deep page can never stay stale.
	 */
	private const MAX_PAGES = 5;

	/** Posts of a term or of an attachment purged one by one before a full purge. */
	private const MAX_RELATED = 50;

	/** Variants the engine can store for a path. */
	private const VARIANTS = array( 'desktop', 'mobile' );

	/** Schemes the engine can store for a path. */
	private const SCHEMES = array( 'https', 'http' );

	/** Paths already purged in this request: a post in two categories purges once. */
	/** @var array<string, true> */
	private static array $purged = array();

	/**
	 * Divi theme-option keys that hold its own bookkeeping, not a setting (B3).
	 *
	 * Divi keeps its theme options in one `et_divi` array *and* writes its own
	 * cache metadata into the same array while it renders: the hash and the file
	 * list of the static CSS it generates, plus the `last_saved` timestamp its
	 * option wrapper adds. Those writes say nothing about the HTML a visitor sees,
	 * so treating them as a configuration change purged the whole cache on the
	 * first render of every page after a purge -- generation 99 to 105 over six
	 * visits on a real site with SiteGround + Divi, the cache invalidating itself
	 * while it warmed up.
	 *
	 * A key this list does not know is treated as a real change: purging too much
	 * is recoverable, serving stale pages is not. The list is therefore only an
	 * optimisation; {@see self::on_divi_option()} also refuses to purge from a
	 * front-end request, which is where the measured writes came from.
	 *
	 * The suffixes are the A2 fix: `_files` and `_paths` matched a *name*, so a real
	 * option such as `custom_assets_files` (two different file names) never purged.
	 * A suffix now only counts when the value it carries is shaped like a hash or a
	 * timestamp, which no setting of this kind is.
	 */
	private const DIVI_BOOKKEEPING_KEY = '/^(?:last_saved|et_core_|_et_pb_|et_pb_dynamic_assets)/';

	/** Key suffixes that can only carry a hash or a timestamp (B3, A2). */
	private const DIVI_BOOKKEEPING_SUFFIX = '/_(?:hash|mtime|timestamp|last_saved|last_updated)$/';

	/**
	 * Register every purge hook.
	 */
	public static function boot(): void {
		add_action( 'transition_post_status', array( self::class, 'on_transition' ), 10, 3 );
		add_action( 'post_updated', array( self::class, 'on_post_updated' ), 20, 3 );
		add_action( 'before_delete_post', array( self::class, 'on_delete' ) );

		// G4.2: comments change the post they belong to.
		add_action( 'wp_insert_comment', array( self::class, 'on_comment' ), 10, 2 );
		add_action( 'transition_comment_status', array( self::class, 'on_comment_status' ), 10, 3 );
		add_action( 'edit_comment', array( self::class, 'on_comment_edited' ) );
		add_action( 'deleted_comment', array( self::class, 'on_comment_edited' ) );

		// G4.2: terms change their own archive and every post listed there.
		add_action( 'created_term', array( self::class, 'on_term_change' ), 10, 3 );
		add_action( 'edited_term', array( self::class, 'on_term_change' ), 10, 3 );
		add_action( 'delete_term', array( self::class, 'on_term_change' ), 10, 3 );

		// G4.2: attachments change the posts that feature them.
		add_action( 'edit_attachment', array( self::class, 'on_attachment' ) );
		add_action( 'add_attachment', array( self::class, 'on_attachment' ) );
		add_action( 'delete_attachment', array( self::class, 'on_attachment' ) );
		add_action( 'wp_update_attachment_metadata', array( self::class, 'on_attachment_meta' ), 10, 2 );

		// G4.2: anything that changes the shell of every page.
		add_action( 'wp_update_nav_menu', array( self::class, 'on_structure' ) );
		add_action( 'wp_delete_nav_menu', array( self::class, 'on_structure' ) );
		add_action( 'switch_theme', array( self::class, 'on_structure' ) );
		add_action( 'customize_save_after', array( self::class, 'on_structure' ) );
		add_action( 'permalink_structure_changed', array( self::class, 'on_structure' ) );
		add_action( 'upgrader_process_complete', array( self::class, 'on_structure' ) );
		add_action( 'update_option_sidebars_widgets', array( self::class, 'on_structure' ) );
		add_action( 'updated_option', array( self::class, 'on_option' ), 10, 3 );

		// G4.2: Divi writes its own static CSS and clears et-cache. Only one of the
		// two hook names is an invalidation (S19, T17).
		//
		// `et_builder_purge_static_css` is the operator clearing Divi's static CSS
		// from the admin: the CSS files are regenerated with new URLs, so every
		// cached page points at a stylesheet that no longer exists and goes.
		//
		// `et_core_static_file_created` is deliberately *not* hooked. Divi fires it
		// the first time it writes the static CSS of the page it is rendering, on
		// the front end, during a visitor's request. That file is new, so no stored
		// HTML becomes stale: purging on it meant the first visit to every page
		// emptied the whole cache while it warmed up -- generation 21 to 33 across
		// 14 first visits on staging, with the counters reset each time. Only
		// the admin action above invalidates the pages.
		add_action( 'et_builder_purge_static_css', array( self::class, 'on_structure' ) );

		// G4.2: WooCommerce stock changes show up on the product page.
		add_action( 'woocommerce_product_set_stock', array( self::class, 'on_product_object' ) );
		add_action( 'woocommerce_variation_set_stock', array( self::class, 'on_product_object' ) );
		add_action( 'woocommerce_product_set_stock_status', array( self::class, 'on_product_id' ), 10, 2 );
	}

	/*
	 * ---------------------------------------------------------------------
	 * WordPress hooks
	 * ---------------------------------------------------------------------
	 */

	/**
	 * A post changed status: purge where it appears.
	 *
	 * @param string $new_status New status.
	 * @param string $old_status Previous status.
	 * @param mixed  $post       Post object handed by the hook.
	 */
	public static function on_transition( string $new_status, string $old_status, $post ): void {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		if ( wp_is_post_revision( $post->ID ) || wp_is_post_autosave( $post->ID ) ) {
			return;
		}

		if ( 'publish' !== $new_status && 'publish' !== $old_status ) {
			return;
		}

		self::purge_paths( self::paths_for_post( $post ) );
	}

	/**
	 * A post was updated. `post_updated` is the only hook that hands us both the
	 * old and the new slug, which is how the previous permalink is purged.
	 *
	 * @param int          $post_id Post ID.
	 * @param \WP_Post     $after   Post after the update.
	 * @param \WP_Post     $before  Post before the update.
	 */
	public static function on_post_updated( int $post_id, $after, $before ): void {
		if ( ! $after instanceof \WP_Post ) {
			return;
		}

		$previous_slug = $before instanceof \WP_Post ? (string) $before->post_name : '';

		if ( '' === $previous_slug || $previous_slug === (string) $after->post_name ) {
			$previous_slug = '';
		}

		self::purge_paths( self::paths_for_post( $after, $previous_slug ) );
	}

	/**
	 * A post is about to be deleted: its page has to go.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function on_delete( int $post_id ): void {
		$post = get_post( $post_id );

		if ( $post instanceof \WP_Post ) {
			self::purge_paths( self::paths_for_post( $post ) );
		}
	}

	/**
	 * Something that changes every page changed: purge everything.
	 */
	public static function on_structure(): void {
		self::purge_all();
	}

	/**
	 * @param mixed $old_value Previous value.
	 * @param mixed $value     New value.
	 */
	public static function on_option( string $option, $old_value = null, $value = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- The updated_option signature is fixed by WordPress.
		if ( 'et_divi' === $option ) {
			self::on_divi_option( $old_value, $value );

			return;
		}

		$site_wide = array( 'blogname', 'blogdescription', 'sidebars_widgets', 'show_on_front', 'page_on_front', 'page_for_posts' );

		if ( in_array( $option, $site_wide, true ) || str_starts_with( $option, 'widget_' ) ) {
			self::purge_all();
		}
	}

	/**
	 * A write to Divi's `et_divi` option: purge only when the rendered HTML changes (B3).
	 *
	 * Two filters, in this order:
	 *
	 * 1. A front-end request is a page render, not an operator's decision. Divi
	 *    writes its static-CSS metadata there, and a full purge from inside a
	 *    render deletes the page that request is about to store and bumps the
	 *    generation under it: the cache never finishes warming.
	 * 2. In any other context (admin, cron, WP-CLI, AJAX/REST saves) the write is
	 *    compared key by key and only a change to a real setting purges.
	 *
	 * @param mixed $old_value Previous option value.
	 * @param mixed $value     New option value.
	 */
	private static function on_divi_option( $old_value, $value ): void {
		if ( self::is_front_end_render() ) {
			self::log( 'divi: escrito durante un render, sin purga' );

			return;
		}

		if ( self::divi_change_is_bookkeeping( $old_value, $value ) ) {
			self::log( 'divi: solo metadatos internos, sin purga' );

			return;
		}

		self::purge_all();
	}

	/**
	 * Whether the new value of `et_divi` leaves every rendered page as it was.
	 *
	 * @param mixed $old_value Previous option value.
	 * @param mixed $value     New option value.
	 */
	private static function divi_change_is_bookkeeping( $old_value, $value ): bool {
		$before = is_array( $old_value ) ? $old_value : array();
		$after  = is_array( $value ) ? $value : array();

		foreach ( array_unique( array_merge( array_keys( $before ), array_keys( $after ) ) ) as $key ) {
			$key      = (string) $key;
			$was      = self::divi_normalize( $before[ $key ] ?? null );
			$is       = self::divi_normalize( $after[ $key ] ?? null );
			$changed  = $was !== $is;
			$internal = 1 === preg_match( self::DIVI_BOOKKEEPING_KEY, $key )
				|| ( 1 === preg_match( self::DIVI_BOOKKEEPING_SUFFIX, $key ) && self::divi_stamp_shaped( $was ) && self::divi_stamp_shaped( $is ) );

			if ( $changed && ! $internal ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a value looks like the hash or the timestamp Divi writes into its own
	 * bookkeeping keys and never like a setting (A2).
	 *
	 * A missing side (a key that appeared or disappeared) is not a stamp: an unknown
	 * change purges.
	 *
	 * @param mixed $value Stored value.
	 */
	private static function divi_stamp_shaped( $value ): bool {
		if ( is_int( $value ) ) {
			return true;
		}

		if ( ! is_string( $value ) ) {
			return false;
		}

		return 1 === preg_match( '/^[0-9a-fA-F]{4,64}$/', $value );
	}

	/**
	 * A Divi option value without the `last_saved` wrapper its own API adds.
	 *
	 * @param mixed $value Stored value.
	 *
	 * @return mixed
	 */
	private static function divi_normalize( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}

		unset( $value['last_saved'] );

		return $value;
	}

	/**
	 * Whether this request is a page render rather than an operator action.
	 *
	 * WP-CLI, cron, AJAX/REST (`admin-ajax.php`, the REST API and Divi's Visual
	 * Builder) and `wp-admin` all count as deliberate actions: they purge. Only a
	 * plain front-end request is excluded, because there the write is something the
	 * theme did while printing the page.
	 */
	private static function is_front_end_render(): bool {
		if ( function_exists( 'is_admin' ) && is_admin() ) {
			return false;
		}

		if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
			return false;
		}

		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			return false;
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return false;
		}

		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return false;
		}

		return true;
	}

	/**
	 * A comment was inserted or changed: its post changes.
	 *
	 * @param mixed $comment_id Comment ID.
	 * @param mixed $comment    Comment object.
	 */
	public static function on_comment( $comment_id = 0, $comment = null ): void {
		$post_id = 0;

		if ( is_object( $comment ) && isset( $comment->comment_post_ID ) ) {
			$post_id = (int) $comment->comment_post_ID;
		}

		self::purge_post_id( $post_id );
	}

	/**
	 * @param mixed $comment_id Comment ID.
	 * @param mixed $new_status New status.
	 * @param mixed $old_status Old status.
	 */
	public static function on_comment_status( $comment_id = 0, $new_status = '', $old_status = '' ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- The transition_comment_status signature is fixed by WordPress.
		self::purge_comment( (int) $comment_id );
	}

	/**
	 * @param mixed $comment_id Comment ID.
	 */
	public static function on_comment_edited( $comment_id = 0 ): void {
		self::purge_comment( (int) $comment_id );
	}

	/**
	 * A term was created, edited or deleted: purge the term archive and the posts
	 * that list it, degrading to a full purge when there are too many.
	 *
	 * @param mixed $term_id  Term ID.
	 * @param mixed $tt_id    Term taxonomy ID.
	 * @param mixed $taxonomy Taxonomy name.
	 */
	public static function on_term_change( $term_id = 0, $tt_id = 0, $taxonomy = '' ): void {
		$paths = array();
		$link  = get_term_link( (int) $term_id, (string) $taxonomy );

		if ( is_string( $link ) && '' !== $link ) {
			$paths[] = self::to_path( $link );
		}

		$related = self::posts_of_term( (int) $term_id, (string) $taxonomy );

		if ( count( $related ) > self::MAX_RELATED ) {
			self::purge_all();

			return;
		}

		foreach ( $related as $post ) {
			$paths = array_merge( $paths, self::paths_for_post( $post ) );
		}

		self::purge_paths( $paths );
	}

	/**
	 * @param mixed $post_id Attachment ID.
	 */
	public static function on_attachment( $post_id = 0 ): void {
		self::purge_posts_featuring( (int) $post_id );
	}

	/**
	 * @param mixed $meta    Attachment metadata.
	 * @param mixed $post_id Attachment ID.
	 */
	public static function on_attachment_meta( $meta = array(), $post_id = 0 ): void {
		self::purge_posts_featuring( (int) $post_id );
	}

	/**
	 * @param mixed $product Product object or ID.
	 */
	public static function on_product_object( $product = null ): void {
		$id = is_object( $product ) && isset( $product->get_id ) ? (int) $product->get_id() : (int) $product;

		self::purge_post_id( $id );
	}

	/**
	 * @param mixed $product_id Product ID.
	 * @param mixed $status     Stock status.
	 */
	public static function on_product_id( $product_id = 0, $status = '' ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- The stock-status hook signature is fixed by WooCommerce.
		self::purge_post_id( (int) $product_id );
	}

	/*
	 * ---------------------------------------------------------------------
	 * Path matrix
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Every canonical path a visitor could have cached for this post (G4.1).
	 *
	 * @param \WP_Post $post          Post that changed.
	 * @param string   $previous_slug Slug the post had before the change, if any.
	 * @return list<string>
	 */
	public static function paths_for_post( \WP_Post $post, string $previous_slug = '' ): array {
		if ( self::is_internal_type( $post->post_type ) ) {
			return array();
		}

		$type = get_post_type_object( $post->post_type );

		if ( $type instanceof \WP_Post_Type && ! $type->public ) {
			return array();
		}

		// Plain permalinks (`?p=123`) are never cached: every page is a query
		// string, so only the home can hold list content.
		if ( '' === (string) get_option( 'permalink_structure', '' ) ) {
			return 'post' === $post->post_type ? array( '/' ) : array();
		}

		$paths = array();
		$link  = get_permalink( $post );

		if ( is_string( $link ) && '' !== $link ) {
			$paths[] = self::to_path( $link );

			if ( '' !== $previous_slug ) {
				$previous = self::replace_last_segment( self::to_path( $link ), $previous_slug );

				if ( '' !== $previous ) {
					$paths[] = $previous;
				}
			}
		}

		foreach ( self::old_slug_paths( $post ) as $old_path ) {
			$paths[] = $old_path;
		}

		$front_mode    = (string) get_option( 'show_on_front', 'posts' );
		$front_page_id = (int) get_option( 'page_on_front' );
		$blog_page_id  = (int) get_option( 'page_for_posts' );

		if ( 'post' === $post->post_type ) {
			// A posts-on-front home lists new posts; a sticky post is pinned there.
			if ( 'page' !== $front_mode || is_sticky( $post->ID ) ) {
				$paths[] = '/';
			}

			// A static front page with a separate posts page: that page lists posts.
			if ( 'page' === $front_mode && $blog_page_id > 0 ) {
				$blog_link = get_permalink( $blog_page_id );

				if ( is_string( $blog_link ) && '' !== $blog_link ) {
					$paths[] = self::to_path( $blog_link );
				}
			}
		} elseif ( 'page' === $post->post_type ) {
			if ( 'page' === $front_mode && $front_page_id === $post->ID ) {
				// Editing the static front page changes the home.
				$paths[] = '/';
			}

			// A hierarchical page is listed in each of its ancestors.
			$ancestor = (int) $post->post_parent;
			$guard    = 0;

			while ( $ancestor > 0 && $guard < 20 ) {
				$ancestor_link = get_permalink( $ancestor );

				if ( is_string( $ancestor_link ) && '' !== $ancestor_link ) {
					$paths[] = self::to_path( $ancestor_link );
				}

				$ancestor_post = get_post( $ancestor );
				$ancestor      = $ancestor_post instanceof \WP_Post ? (int) $ancestor_post->post_parent : 0;
				++$guard;
			}
		}

		if ( $type instanceof \WP_Post_Type && ! empty( $type->has_archive ) ) {
			$archive = get_post_type_archive_link( $post->post_type );

			if ( is_string( $archive ) && '' !== $archive ) {
				$archive_path = self::to_path( $archive );

				foreach ( self::paginated( $archive_path, self::MAX_PAGES ) as $path ) {
					$paths[] = $path;
				}
			}
		}

		// Every public taxonomy the type uses: each term archive lists the post.
		foreach ( self::public_taxonomies( $post->post_type ) as $taxonomy ) {
			foreach ( (array) get_the_terms( $post, $taxonomy ) as $term ) {
				if ( ! $term instanceof \WP_Term ) {
					continue;
				}

				$term_link = get_term_link( $term );

				if ( ! is_string( $term_link ) || '' === $term_link ) {
					continue;
				}

				$term_path = self::to_path( $term_link );

				foreach ( self::paginated( $term_path, self::MAX_PAGES ) as $path ) {
					$paths[] = $path;
				}
			}
		}

		// The author archive, when the site has them.
		$author = (int) $post->post_author;

		if ( $author > 0 ) {
			$author_link = get_author_posts_url( $author );

			if ( is_string( $author_link ) && '' !== $author_link ) {
				foreach ( self::paginated( self::to_path( $author_link ), self::MAX_PAGES ) as $path ) {
					$paths[] = $path;
				}
			}
		}

		// Date archives of the post.
		$timestamp = strtotime( (string) $post->post_date );

		if ( false !== $timestamp ) {
			$date_links = array();

			if ( function_exists( 'get_year_link' ) ) {
				$date_links[] = get_year_link( (int) gmdate( 'Y', $timestamp ) );
			}

			if ( function_exists( 'get_month_link' ) ) {
				$date_links[] = get_month_link( (int) gmdate( 'Y', $timestamp ), (int) gmdate( 'm', $timestamp ) );
			}

			foreach ( $date_links as $date_link ) {
				if ( is_string( $date_link ) && '' !== $date_link ) {
					$paths[] = self::to_path( $date_link );
				}
			}
		}

		return array_values( array_unique( array_filter( $paths ) ) );
	}

	/*
	 * ---------------------------------------------------------------------
	 * Deleting
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Delete the stored pages of these paths and tell the hosting layers.
	 *
	 * The key is derived from the path (G3.4): a page lives at
	 * `pages/<host>/<generation>/<key>.php`, and both variants of a page share
	 * the path. A path already purged in this request is not purged again, which
	 * is what makes a post in two categories cost one pass.
	 *
	 * @param list<string> $paths Site-relative paths, always starting with "/".
	 * @return int Pages deleted.
	 */
	public static function purge_paths( array $paths ): int {
		if ( array() === $paths ) {
			return 0;
		}

		$root       = Engine::root();
		$generation = Engine::generation();
		$hosts      = self::hosts();
		$deleted    = 0;
		$seen       = array();

		foreach ( $paths as $path ) {
			$path = (string) $path;

			if ( '' === $path || ! str_starts_with( $path, '/' ) ) {
				continue;
			}

			if ( isset( self::$purged[ $path ] ) ) {
				continue;
			}

			self::$purged[ $path ] = true;
			$seen[ $path ]         = true;

			foreach ( $hosts as $host ) {
				foreach ( self::SCHEMES as $scheme ) {
					foreach ( self::VARIANTS as $variant ) {
						$key  = self::key( $scheme, $host, $path, $variant );
						$base = Paths::page_path( $root, $host, $generation, $key );

						// A page and its sidecar, plus anything the engine adds to the
						// same key (a compressed copy, for example).
						foreach ( array( $base, $base . '.meta.php', $base . '.gz' ) as $file ) {
							// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged
							if ( is_file( $file ) && @unlink( $file ) ) {
								++$deleted;
							}
						}

						// G3.7: with varying cookies, the key carries a fingerprint the purge
						// cannot compute (it is per visitor). Every copy of this path has to go,
						// so the sidecars are read and matched on what they record.
						$deleted += self::purge_varied( $root, $host, $generation, $path, $scheme, $variant );
					}
				}

				// G5.2: the static copy is served by the web server and would keep
				// answering after a purge of `pages/`.
				if ( class_exists( Server::class ) ) {
					Server::remove_static( $path );
				}
			}

			// G2.5: the local file is gone; the layer in front still has a copy.
			if ( class_exists( HostingCaches::class ) ) {
				HostingCaches::purge_url( home_url( $path ) );
			}
		}

		if ( $deleted > 0 ) {
			self::log( sprintf( 'targeted: %d file(s) for %s', $deleted, implode( ', ', array_slice( array_keys( $seen ), 0, 5 ) ) ) );
		}

		// G4.3: what was just thrown away is exactly what has to be warmed again.
		if ( array() !== $seen ) {
			Preloader::enqueue_paths( array_keys( $seen ) );
		}

		return $deleted;
	}

	/**
	 * Remove every cached page, bump the generation and notify the hosting
	 * cache, so anything left in flight can never be served.
	 */
	public static function purge_all(): int {
		$dir     = Engine::root() . '/pages';
		$deleted = 0;

		if ( is_dir( $dir ) ) {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::CHILD_FIRST
			);

			foreach ( $iterator as $file ) {
				if ( ! $file instanceof \SplFileInfo ) {
					continue;
				}

				if ( $file->isDir() ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged
					@rmdir( $file->getPathname() );
					continue;
				}

				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged
				@unlink( $file->getPathname() );
				++$deleted;
			}
		}

		Engine::bump_generation();

		// G5.2: the static copies are outside the generation scheme, so they are
		// removed by their own writer (which keeps the tree guards).
		if ( class_exists( Server::class ) ) {
			$deleted += Server::purge_static();
		}

		// The counters belong to the generation that was just invalidated.
		if ( class_exists( Stats::class ) ) {
			Stats::delete();
		}

		$notified = class_exists( HostingCaches::class )
			? HostingCaches::purge_all()
			: array(
				'layers' => array(),
				'errors' => array(),
			);

		self::log(
			sprintf(
				'full: %d file(s) removed · capas avisadas: %s',
				$deleted,
				array() === $notified['layers'] ? 'ninguna' : implode( ', ', $notified['layers'] )
			)
		);

		foreach ( $notified['errors'] as $error ) {
			self::log( 'hosting-cache: ' . $error );
		}

		return $deleted;
	}

	/**
	 * Path the engine is keyed by, derived the same way the engine derives it.
	 *
	 * The formula is mirrored from `Paths::key()` plus the variant, which is what
	 * lets a purge work without reading a single sidecar. The mirror is pinned by
	 * a test. `$vary` is the fingerprint of the varying cookies (G3.7): when the
	 * operator configured any, a path has one entry per combination and the caller
	 * must reach all of them (`purge_paths()` does).
	 */
	public static function key( string $scheme, string $host, string $path, string $variant, string $vary = '' ): string {
		$key = $scheme . '|' . $host . '|' . $path . '|' . $variant;

		if ( '' !== $vary ) {
			$key .= '|' . $vary;
		}

		return sha1( $key );
	}

	/**
	 * Delete every stored copy of a path whose key carries a cookie fingerprint.
	 *
	 * Only runs when `vary_cookies` is configured: without it the key is exactly
	 * the one `purge_paths()` already computed. Reads the sidecars of the current
	 * generation and matches the path, scheme and variant they record — a fingerprint
	 * cannot be guessed, and leaving one of them behind would serve a stale page.
	 *
	 * @param string $root       Cache root.
	 * @param string $host       Normalised host.
	 * @param int    $generation Current generation.
	 * @param string $path       Canonical path.
	 * @param string $scheme     `http` or `https`.
	 * @param string $variant    `desktop` or `mobile`.
	 */
	private static function purge_varied( string $root, string $host, int $generation, string $path, string $scheme, string $variant ): int {
		if ( array() === RuntimeConfig::sanitize_list( RuntimeConfig::get( 'vary_cookies', array() ) ) ) {
			return 0;
		}

		$dir = dirname( Paths::page_path( $root, $host, $generation, 'x' ) );

		if ( ! is_dir( $dir ) ) {
			return 0;
		}

		$entries = @scandir( $dir );
		$deleted = 0;

		foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
			if ( ! str_ends_with( $entry, '.meta.php' ) ) {
				continue;
			}

			$meta_file = $dir . '/' . $entry;

			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$meta = self::read_meta( $meta_file );

			if ( null === $meta ) {
				continue;
			}

			if ( ( $meta['path'] ?? '' ) !== $path || ( $meta['scheme'] ?? '' ) !== $scheme || ( $meta['variant'] ?? '' ) !== $variant ) {
				continue;
			}

			$page = substr( $meta_file, 0, -strlen( '.meta.php' ) ) . '.php';

			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged
			if ( is_file( $page ) && @unlink( $page ) ) {
				++$deleted;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged
			if ( @unlink( $meta_file ) ) {
				++$deleted;
			}
		}

		return $deleted;
	}

	/**
	 * The three fields of a page sidecar this class needs, or null when unreadable.
	 *
	 * Read as text and never included or evaluated: the sidecar starts with
	 * `<?php exit; ?>` (it must print nothing when requested over HTTP), so
	 * including it would exit the request that is purging. Only three scalar values
	 * are extracted, and they were written by `var_export()` of strings the engine
	 * had already sanitised.
	 *
	 * @param string $file Absolute path.
	 * @return array{path: string, scheme: string, variant: string}|null
	 */
	private static function read_meta( string $file ): ?array {
		if ( ! is_file( $file ) ) {
			return null;
		}

		$raw = @file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged

		if ( ! is_string( $raw ) || ! str_contains( $raw, 'return array' ) ) {
			return null;
		}

		$meta = array();

		foreach ( array( 'path', 'scheme', 'variant' ) as $key ) {
			if ( 1 !== preg_match( "/'" . $key . "'\\s*=>\\s*'((?:[^'\\\\]|\\\\.)*)'/", $raw, $matches ) ) {
				return null;
			}

			$meta[ $key ] = stripcslashes( $matches[1] );
		}

		return $meta;
	}

	/*
	 * ---------------------------------------------------------------------
	 * Helpers
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Site status codes (`publish`) and the internal types that never have a page.
	 */
	private static function is_internal_type( string $post_type ): bool {
		$internal = array(
			'revision',
			'nav_menu_item',
			'custom_css',
			'customize_changeset',
			'oembed_cache',
			'wp_block',
			'wp_navigation',
			'wp_global_styles',
			'attachment',
			'wp_template',
			'wp_template_part',
			'wp_font_family',
			'wp_font_face',
		);

		if ( in_array( $post_type, $internal, true ) ) {
			return true;
		}

		return 1 === preg_match( '/^wp_/', $post_type );
	}

	/**
	 * Public taxonomies the post type uses.
	 *
	 * @return list<string>
	 */
	private static function public_taxonomies( string $post_type ): array {
		$taxonomies = array();

		foreach ( (array) get_object_taxonomies( $post_type ) as $name ) {
			$taxonomy = get_taxonomy( $name );

			if ( is_object( $taxonomy ) && ! $taxonomy->public ) {
				continue;
			}

			$taxonomies[] = (string) $name;
		}

		return $taxonomies;
	}

	/**
	 * A listing path plus its paginated pages, capped.
	 *
	 * @param string $path Base path.
	 * @param int    $max  Highest page number to enumerate.
	 * @return list<string>
	 */
	private static function paginated( string $path, int $max ): array {
		$paths = array( $path );

		if ( ! str_ends_with( $path, '/' ) ) {
			return $paths;
		}

		for ( $page = 2; $page <= $max; $page++ ) {
			$paths[] = $path . 'page/' . $page . '/';
		}

		return $paths;
	}

	/**
	 * Paths built from the old slugs WordPress remembers for this post.
	 *
	 * @return list<string>
	 */
	private static function old_slug_paths( \WP_Post $post ): array {
		if ( ! function_exists( 'get_post_meta' ) ) {
			return array();
		}

		$link = get_permalink( $post );

		if ( ! is_string( $link ) || '' === $link ) {
			return array();
		}

		$current = self::to_path( $link );
		$old     = get_post_meta( $post->ID, '_wp_old_slug', true );
		$slugs   = array();

		if ( is_string( $old ) && '' !== $old ) {
			$slugs = array( $old );
		} elseif ( is_array( $old ) ) {
			$slugs = array_values( array_filter( $old, 'is_string' ) );
		}

		$paths = array();

		foreach ( array_slice( $slugs, 0, self::MAX_PAGES ) as $slug ) {
			$path = self::replace_last_segment( $current, $slug );

			if ( '' !== $path ) {
				$paths[] = $path;
			}
		}

		return $paths;
	}

	/**
	 * Same path with its last segment replaced by another slug.
	 */
	private static function replace_last_segment( string $path, string $slug ): string {
		$slug = trim( $slug, '/' );

		if ( '' === $slug || 1 === preg_match( '#[/?\\\\.]#', $slug ) ) {
			return '';
		}

		$trimmed = rtrim( $path, '/' );
		$slash   = strrpos( $trimmed, '/' );

		if ( false === $slash ) {
			return '';
		}

		return substr( $trimmed, 0, $slash + 1 ) . $slug . '/';
	}

	/**
	 * Hosts the engine stores pages for.
	 *
	 * @return list<string>
	 */
	private static function hosts(): array {
		$hosts = array();

		foreach ( (array) RuntimeConfig::get( 'hosts', array() ) as $host ) {
			$normalized = Paths::normalize_host( (string) $host );

			if ( '' !== $normalized ) {
				$hosts[] = $normalized;
			}
		}

		// A purge must never silently do nothing because the allow-list was never
		// synced (a fresh install, or a purge that runs before any admin request).
		// The site's own hosts are the ones the engine would have stored.
		if ( array() === $hosts && function_exists( 'home_url' ) ) {
			foreach ( array( home_url( '/' ), site_url( '/' ) ) as $url ) {
				$normalized = Paths::normalize_host( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );

				if ( '' !== $normalized ) {
					$hosts[] = $normalized;
				}
			}
		}

		return array_values( array_unique( $hosts ) );
	}

	/**
	 * Posts of a term, capped by the caller.
	 *
	 * @return list<\WP_Post>
	 */
	private static function posts_of_term( int $term_id, string $taxonomy ): array {
		$posts = get_posts(
			array(
				'numberposts' => self::MAX_RELATED + 1,
				'post_type'   => 'any',
				'post_status' => 'publish',
				'fields'      => 'all',
				'tax_query'   => array(
					array(
						'taxonomy' => $taxonomy,
						'terms'    => $term_id,
						'field'    => 'term_id',
					),
				),
			)
		);

		return array_values( array_filter( (array) $posts, static fn( $post ): bool => $post instanceof \WP_Post ) );
	}

	/**
	 * Purge the posts that use an attachment, or everything when there are many.
	 */
	private static function purge_posts_featuring( int $attachment_id ): void {
		if ( $attachment_id <= 0 || ! function_exists( 'get_posts' ) ) {
			return;
		}

		$posts = get_posts(
			array(
				'numberposts' => self::MAX_RELATED + 1,
				'post_type'   => 'any',
				'post_status' => 'publish',
				'fields'      => 'all',
				'meta_query'  => array(
					array(
						'key'   => '_thumbnail_id',
						'value' => (string) $attachment_id,
					),
				),
			)
		);

		$posts = array_values( array_filter( (array) $posts, static fn( $post ): bool => $post instanceof \WP_Post ) );

		if ( count( $posts ) > self::MAX_RELATED ) {
			self::purge_all();

			return;
		}

		$paths = array();

		foreach ( $posts as $post ) {
			$paths = array_merge( $paths, self::paths_for_post( $post ) );
		}

		self::purge_paths( $paths );
	}

	/**
	 * Purge one post by ID, tolerating an ID that is not a post.
	 */
	private static function purge_post_id( int $post_id ): void {
		if ( $post_id <= 0 ) {
			return;
		}

		$post = get_post( $post_id );

		if ( $post instanceof \WP_Post ) {
			self::purge_paths( self::paths_for_post( $post ) );
		}
	}

	/**
	 * Purge the post a comment belongs to.
	 */
	private static function purge_comment( int $comment_id ): void {
		if ( $comment_id <= 0 || ! function_exists( 'get_comment' ) ) {
			return;
		}

		$comment = get_comment( $comment_id );
		$post_id = $comment instanceof \WP_Comment ? (int) $comment->comment_post_ID : 0;

		self::purge_post_id( $post_id );
	}

	/**
	 * Site-relative path of a URL.
	 *
	 * @param string $url Absolute or relative URL.
	 */
	private static function to_path( string $url ): string {
		$path = wp_parse_url( $url, PHP_URL_PATH );

		if ( ! is_string( $path ) || '' === $path ) {
			$path = '/';
		}

		return $path;
	}

	/**
	 * Forget the per-request memo. Tests use it; a request never does.
	 */
	public static function forget_memo(): void {
		self::$purged = array();
	}

	/**
	 * Record what a purge did, when the debug log is on.
	 *
	 * @param string $message Message.
	 */
	private static function log( string $message ): void {
		Log::write( 'purge: ' . $message );
	}
}
