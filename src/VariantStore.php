<?php
/**
 * Private copies of a page that an app builds alternatives on.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_Post;

/**
 * Variants: a hidden post type for alternative versions of a page, or of a theme part.
 *
 * An app that offers several takes on one change builds each on its own copy. Copies made as
 * ordinary drafts filled the site's Pages and Posts screens and were left behind when the app was
 * done. A variant is a post of this type instead: not public, not in any admin list, not in search
 * or menus, with the page it belongs to as its parent.
 *
 * - **Access comes from the page.** A connection may work on a variant when it may read the page
 *   and write drafts, and its account may edit the page. Keeping a variant writes the page, so
 *   that needs what writing the page needs.
 * - **It previews as the page.** {@see Preview\DraftPreview} renders the page itself with the
 *   variant's content in it, so it shows in the page's own template.
 * - **It is temporary.** Keeping one removes the page's other variants; the daily cleanup removes
 *   any left untouched for a day.
 *
 * - **A header, footer or template can have one too.** WordPress gives theme parts no draft, so an
 *   app builds on a variant of the part's post instead. Making and writing it needs design read
 *   and content drafts access, since nothing on the site changes; putting it live is
 *   design-update-part, which needs design write. It previews on a real page of the site with the
 *   variant in place of the part. An app may come back to it later, so it lasts
 *   {@see self::PART_LIFETIME}.
 *
 * The type has an edit screen (no menu) only so an app can open a variant in the block editor to
 * check its blocks, through an editor link the site owner has turned on.
 */
final class VariantStore {

	/** The post type. At most 20 characters. */
	public const TYPE = 'blicks_cn_variant';

	/** How many variants one page may have at a time. */
	public const PER_PAGE = 6;

	/** A variant left untouched this long is removed by the daily cleanup. */
	public const LIFETIME = DAY_IN_SECONDS;

	/** A variant of a header, footer or template left untouched this long is removed. */
	public const PART_LIFETIME = 30 * DAY_IN_SECONDS;

	/** The theme part post types a variant may belong to. */
	public const PART_TYPES = [ 'wp_template', 'wp_template_part' ];

	public static function register(): void {
		add_action( 'init', [ self::class, 'registerType' ], 0 );
		add_action( Audit::CRON, [ self::class, 'prune' ] );
		add_action( 'before_delete_post', [ self::class, 'removeWithPage' ] );
	}

	public static function registerType(): void {
		register_post_type(
			self::TYPE,
			[
				'label'               => __( 'Page variants', 'blicks-connect' ),
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'show_ui'             => true,
				'show_in_menu'        => false,
				'show_in_nav_menus'   => false,
				'show_in_admin_bar'   => false,
				// The block editor needs it; the routes still need an account that can edit.
				'show_in_rest'        => true,
				'rewrite'             => false,
				'query_var'           => false,
				'can_export'          => false,
				'delete_with_user'    => true,
				'hierarchical'        => false,
				'capability_type'     => 'page',
				'map_meta_cap'        => true,
				// Revisions: each write can be undone, as on the page itself.
				'supports'            => [ 'title', 'editor', 'custom-fields', 'revisions' ],
			]
		);
	}

	public static function is( WP_Post $post ): bool {
		return self::TYPE === $post->post_type;
	}

	/** Is this a header, footer or template rather than a page or post? */
	public static function isPart( WP_Post $post ): bool {
		return in_array( $post->post_type, self::PART_TYPES, true );
	}

	/** The page a variant belongs to, or null when it is gone. */
	public static function page( WP_Post $variant ): ?WP_Post {
		$page = $variant->post_parent > 0 ? get_post( $variant->post_parent ) : null;

		return $page instanceof WP_Post && 'trash' !== $page->post_status && ! self::is( $page ) && 'revision' !== $page->post_type ? $page : null;
	}

	/**
	 * May this connection work on variants of this page? Read the page, write drafts.
	 * The account's own right to edit the page is checked by the caller, who knows the user.
	 */
	public static function allows( Connection $connection, WP_Post $page ): bool {
		if ( self::isPart( $page ) ) {
			return $connection->profile->allows( 'content', 'drafts' ) && $connection->profile->allows( 'design', 'read' );
		}

		return $connection->profile->allows( 'content', 'drafts' )
			&& $connection->profile->allowsPost( $page->post_type, $page->ID, $page->post_status, 'read' );
	}

	/**
	 * A page's variants, oldest first.
	 *
	 * @return list<WP_Post>
	 */
	public static function of( int $pageId ): array {
		if ( $pageId < 1 ) {
			return [];
		}

		$posts = get_posts(
			[
				'post_type'        => self::TYPE,
				'post_parent'      => $pageId,
				'post_status'      => 'any',
				'numberposts'      => -1,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'suppress_filters' => true,
			]
		);

		return array_values( array_filter( $posts, static fn ( $post ): bool => $post instanceof WP_Post ) );
	}

	/** A new variant of a page. */
	public static function create( WP_Post $page, string $content, int $userId ): int|\WP_Error {
		return wp_insert_post(
			wp_slash(
				[
					'post_type'    => self::TYPE,
					'post_status'  => 'draft',
					'post_parent'  => $page->ID,
					'post_author'  => $userId,
					/* translators: %s: the page's title. */
					'post_title'   => sprintf( __( 'Variant of %s', 'blicks-connect' ), get_the_title( $page ) ),
					'post_content' => $content,
				]
			),
			true
		);
	}

	/**
	 * Remove a page's variants for good. They are copies; nothing of them belongs in the trash.
	 *
	 * @param list<int> $keep Ids to leave alone.
	 * @return int How many went.
	 */
	public static function removeAll( int $pageId, array $keep = [] ): int {
		$removed = 0;

		foreach ( self::of( $pageId ) as $variant ) {
			if ( ! in_array( $variant->ID, $keep, true ) && false !== wp_delete_post( $variant->ID, true ) ) {
				++$removed;
			}
		}

		return $removed;
	}

	/** Daily: remove variants nobody has touched for {@see self::LIFETIME} ({@see self::PART_LIFETIME} for a theme part's). */
	public static function prune(): void {
		$old = get_posts(
			[
				'post_type'        => self::TYPE,
				'post_status'      => 'any',
				'numberposts'      => 100,
				'suppress_filters' => true,
				// The local column: WordPress leaves post_modified_gmt empty on a draft until it is
				// first edited, which would read as untouched since 0000 and remove a new variant.
				'date_query'       => [
					[
						'column' => 'post_modified',
						'before' => wp_date( 'Y-m-d H:i:s', time() - self::LIFETIME ),
					],
				],
			]
		);

		$partCutoff = wp_date( 'Y-m-d H:i:s', time() - self::PART_LIFETIME );

		foreach ( $old as $variant ) {
			if ( ! $variant instanceof WP_Post ) {
				continue;
			}

			$page = self::page( $variant );

			if ( null !== $page && self::isPart( $page ) && $variant->post_modified > $partCutoff ) {
				continue;
			}

			wp_delete_post( $variant->ID, true );
		}
	}

	/** When a page is deleted for good, its variants go with it. */
	public static function removeWithPage( int $postId ): void {
		$post = get_post( $postId );

		if ( $post instanceof WP_Post && ! self::is( $post ) && 'revision' !== $post->post_type ) {
			self::removeAll( $postId );
		}
	}

	/** Remove every variant on the site. Used on uninstall. */
	public static function removeEverything(): void {
		do {
			$ids = get_posts(
				[
					'post_type'        => self::TYPE,
					'post_status'      => 'any',
					'numberposts'      => 100,
					'fields'           => 'ids',
					'suppress_filters' => true,
				]
			);

			foreach ( $ids as $id ) {
				wp_delete_post( (int) $id, true );
			}
		} while ( [] !== $ids );
	}
}
