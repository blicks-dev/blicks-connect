<?php
/**
 * Content abilities: pages, posts and other post types the connection covers.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\Abilities;

use BlicksConnect\Connection;
use BlicksConnect\VariantStore;
use WP_Error;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Seven abilities in the content area. Each one checks, in this order: the connection's level
 * (in the registry), the post's type and id against the profile, the post's status at the
 * drafts level, and the account's own capability. Every write saves a revision of the post as it
 * was first and returns its id, so a person can always go back.
 */
final class Content {

	private const STATUSES_DRAFTS = [ 'draft', 'pending' ];
	private const STATUSES_LIVE = [ 'draft', 'pending', 'publish', 'private', 'future' ];

	public static function define(): void {
		$id = Support::id( __( 'The post id.', 'blicks-connect' ) );

		Registry::define(
			'content-list',
			[
				'label'       => __( 'List content', 'blicks-connect' ),
				'description' => __( 'Pages and posts this connection covers, newest change first: id, type, title, status, last change, link. Filter by post type, status or a search term.', 'blicks-connect' ),
				'area'        => 'content',
				'level'       => 'read',
				'readonly'    => true,
				'input'       => [
					'type'                 => 'object',
					'properties'           => [
						'postType' => [ 'type' => 'string' ],
						'status'   => [
							'type' => 'string',
							'enum' => [ 'any', 'draft', 'pending', 'publish', 'private', 'future' ],
						],
						'search'   => [ 'type' => 'string' ],
						'page'     => [
							'type'    => 'integer',
							'minimum' => 1,
						],
						'perPage'  => [
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 100,
						],
					],
					'additionalProperties' => false,
				],
				'run'         => [ self::class, 'list' ],
			]
		);

		Registry::define(
			'content-get',
			[
				'label'       => __( 'Get content', 'blicks-connect' ),
				'description' => __( 'One post or variant: title, status, excerpt and its full block markup (post_content), as saved.', 'blicks-connect' ),
				'area'        => 'content',
				'level'       => 'read',
				'readonly'    => true,
				'input'       => Support::object( [ 'id' => $id ], [ 'id' ] ),
				'run'         => [ self::class, 'get' ],
			]
		);

		Registry::define(
			'content-create-draft',
			[
				'label'       => __( 'Create a draft', 'blicks-connect' ),
				'description' => __( 'A new draft of a covered post type, with block markup as content. Copy block shapes from site-get-block-examples: the editor rejects markup its blocks would not write themselves. Returns the new id.', 'blicks-connect' ),
				'area'        => 'content',
				'level'       => 'drafts',
				'input'       => Support::object(
					[
						'postType' => [
							'type'    => 'string',
							'default' => 'page',
						],
						'title'    => [ 'type' => 'string' ],
						'content'  => [ 'type' => 'string' ],
						'excerpt'  => [ 'type' => 'string' ],
						'parentId' => [
							'type'    => 'integer',
							'minimum' => 0,
						],
						'template' => [
							'type'        => 'string',
							'enum'        => [ 'full-width', 'theme' ],
							'default'     => 'full-width',
							'description' => 'Pages only: "full-width" uses Blicks\' full-width template when the site has it (no theme sidebar); "theme" keeps the theme\'s page layout.',
						],
					],
					[ 'title' ]
				),
				'run'         => [ self::class, 'createDraft' ],
			]
		);

		Registry::define(
			'content-update',
			[
				'label'       => __( 'Update content', 'blicks-connect' ),
				'description' => __( 'Change a post\'s title, excerpt or block markup. Content replaces the whole post body. A revision of the post as it was is saved first; its id is returned. Also writes a variant from variant-create, which keeps no revisions.', 'blicks-connect' ),
				'area'        => 'content',
				'level'       => 'drafts',
				'input'       => Support::object(
					[
						'id'      => $id,
						'title'   => [ 'type' => 'string' ],
						'content' => [ 'type' => 'string' ],
						'excerpt' => [ 'type' => 'string' ],
					],
					[ 'id' ]
				),
				'run'         => [ self::class, 'update' ],
			]
		);

		Registry::define(
			'content-set-status',
			[
				'label'       => __( 'Set status', 'blicks-connect' ),
				'description' => __( 'Move a post between draft and pending review. With live access, also publish or make private.', 'blicks-connect' ),
				'area'        => 'content',
				'level'       => 'drafts',
				'input'       => Support::object(
					[
						'id'     => $id,
						'status' => [
							'type' => 'string',
							'enum' => self::STATUSES_LIVE,
						],
					],
					[ 'id', 'status' ]
				),
				'run'         => [ self::class, 'setStatus' ],
			]
		);

		Registry::define(
			'content-list-revisions',
			[
				'label'       => __( 'List revisions', 'blicks-connect' ),
				'description' => __( 'Saved versions of a post, newest first: revision id, date, author.', 'blicks-connect' ),
				'area'        => 'content',
				'level'       => 'read',
				'readonly'    => true,
				'input'       => Support::object( [ 'id' => $id ], [ 'id' ] ),
				'run'         => [ self::class, 'listRevisions' ],
			]
		);

		Registry::define(
			'content-restore-revision',
			[
				'label'       => __( 'Restore a revision', 'blicks-connect' ),
				'description' => __( 'Put a post back to a saved revision. The current version is saved as a revision first, so this can be undone too.', 'blicks-connect' ),
				'area'        => 'content',
				'level'       => 'drafts',
				'input'       => Support::object(
					[
						'id'         => $id,
						'revisionId' => Support::id( __( 'A revision id from content-list-revisions.', 'blicks-connect' ) ),
					],
					[ 'id', 'revisionId' ]
				),
				'run'         => [ self::class, 'restoreRevision' ],
			]
		);
	}

	/** @return array<string, mixed>|WP_Error */
	public static function list( array $input, Connection $connection ): array|WP_Error {
		$types = $connection->profile->postTypes();
		$type = (string) ( $input['postType'] ?? '' );

		if ( '' !== $type && ! in_array( $type, $types, true ) ) {
			return Registry::denyPost( __( 'This connection does not cover that post type.', 'blicks-connect' ) );
		}

		$args = [
			'post_type'      => '' !== $type ? $type : $types,
			'post_status'    => 'any' === ( $input['status'] ?? 'any' ) ? [ 'draft', 'pending', 'publish', 'private', 'future' ] : $input['status'],
			's'              => (string) ( $input['search'] ?? '' ),
			'paged'          => (int) ( $input['page'] ?? 1 ),
			'posts_per_page' => (int) ( $input['perPage'] ?? 20 ),
			'orderby'        => 'modified',
			'order'          => 'DESC',
			'perm'           => 'editable',
		];

		if ( [] !== $connection->profile->postIds() ) {
			$args['post__in'] = $connection->profile->postIds();
		}

		$query = new \WP_Query( $args );
		$items = [];

		foreach ( $query->posts as $post ) {
			if ( $post instanceof WP_Post ) {
				$items[] = Support::summary( $post );
			}
		}

		return [
			'items' => $items,
			'total' => (int) $query->found_posts,
			'pages' => (int) $query->max_num_pages,
		];
	}

	/** @return array<string, mixed>|WP_Error */
	public static function get( array $input, Connection $connection ): array|WP_Error {
		$post = Support::post( (int) ( $input['id'] ?? 0 ), 'read', $connection, true );

		if ( is_wp_error( $post ) ) {
			return $post;
		}

		return Support::summary( $post ) + [
			'excerpt'  => $post->post_excerpt,
			'parentId' => $post->post_parent,
			'content'  => $post->post_content,
			'blocks'   => self::countBlocks( $post->post_content ),
			'editable' => VariantStore::is( $post ) || $connection->profile->allowsPost( $post->post_type, $post->ID, $post->post_status, 'drafts' ),
		];
	}

	/** @return array<string, mixed>|WP_Error */
	public static function createDraft( array $input, Connection $connection ): array|WP_Error {
		$type = (string) ( $input['postType'] ?? 'page' );

		if ( ! in_array( $type, $connection->profile->postTypes(), true ) ) {
			return Registry::denyPost( __( 'This connection does not cover that post type.', 'blicks-connect' ) );
		}

		if ( [] !== $connection->profile->postIds() ) {
			return Registry::denyPost( __( 'This connection is limited to certain posts, so it cannot create new ones.', 'blicks-connect' ) );
		}

		$object = get_post_type_object( $type );

		if ( null === $object || ! current_user_can( $object->cap->create_posts ) ) {
			return Registry::denyPost( __( 'The account this connection acts as cannot create that kind of post.', 'blicks-connect' ) );
		}

		$checked = Markup::check( (string) ( $input['content'] ?? '' ), $type );

		if ( is_wp_error( $checked ) ) {
			return Support::explain( $checked );
		}

		$parent = (int) ( $input['parentId'] ?? 0 );

		if ( $parent > 0 && ! current_user_can( 'read_post', $parent ) ) {
			return Registry::denyPost( __( 'The parent page is not one this account can see.', 'blicks-connect' ) );
		}

		$id = wp_insert_post(
			wp_slash(
				[
					'post_type'    => $type,
					'post_status'  => 'draft',
					'post_title'   => sanitize_text_field( (string) $input['title'] ),
					'post_excerpt' => (string) ( $input['excerpt'] ?? '' ),
					'post_content' => $checked['content'],
					'post_parent'  => $parent,
				]
			),
			true
		);

		if ( is_wp_error( $id ) ) {
			return $id;
		}

		$template = self::fullWidth( $type, (string) ( $input['template'] ?? 'full-width' ) );
		if ( '' !== $template ) {
			update_post_meta( $id, '_wp_page_template', $template );
		}

		return [
			'id'       => $id,
			'template' => '' !== $template ? 'full-width' : 'theme',
			'blocks' => $checked['blocks'],
			'note'   => Support::savedNote( $checked['content'], $id ),
		];
	}

	/**
	 * Blicks' full-width page template for a new page, when asked for and the site's Blicks offers it
	 * (Blicks 2.1, classic themes); '' to keep the theme's layout.
	 */
	public static function fullWidth( string $type, string $choice ): string {
		if ( 'page' !== $type || 'theme' === $choice || ! class_exists( \Blicks\Core\FullWidth::class ) ) {
			return '';
		}

		$slug = \Blicks\Core\FullWidth::TEMPLATE;

		return isset( wp_get_theme()->get_page_templates( null, 'page' )[ $slug ] ) ? $slug : '';
	}

	/** @return array<string, mixed>|WP_Error */
	public static function update( array $input, Connection $connection ): array|WP_Error {
		$post = Support::post( (int) ( $input['id'] ?? 0 ), 'drafts', $connection, true );

		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$changes = [ 'ID' => $post->ID ];
		$blocks = null;

		if ( isset( $input['content'] ) ) {
			$checked = Markup::check( (string) $input['content'], VariantStore::is( $post ) ? (string) VariantStore::page( $post )?->post_type : $post->post_type );

			if ( is_wp_error( $checked ) ) {
				return Support::explain( $checked );
			}

			$changes['post_content'] = $checked['content'];
			$blocks = $checked['blocks'];
		}

		if ( isset( $input['title'] ) ) {
			$changes['post_title'] = sanitize_text_field( (string) $input['title'] );
		}

		if ( isset( $input['excerpt'] ) ) {
			$changes['post_excerpt'] = (string) $input['excerpt'];
		}

		if ( 1 === count( $changes ) ) {
			return new WP_Error( 'blicks_connect_nothing', __( 'Give a title, excerpt or content to change.', 'blicks-connect' ), [ 'status' => 400 ] );
		}

		$revision = Support::snapshot( $post->ID );
		$result = wp_update_post( wp_slash( $changes ), true );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return [
			'id'         => $post->ID,
			'revisionId' => $revision,
			'blocks'     => $blocks,
			'note'       => isset( $changes['post_content'] ) ? Support::savedNote( $changes['post_content'], $post->ID ) : null,
		];
	}

	/** @return array<string, mixed>|WP_Error */
	public static function setStatus( array $input, Connection $connection ): array|WP_Error {
		$status = (string) ( $input['status'] ?? '' );
		$live = 'live' === $connection->profile->level( 'content' );

		if ( ! in_array( $status, $live ? self::STATUSES_LIVE : self::STATUSES_DRAFTS, true ) ) {
			return Registry::denyPost( __( 'With drafts-only access a post can only move between draft and pending review. A person publishes.', 'blicks-connect' ) );
		}

		$post = Support::post( (int) ( $input['id'] ?? 0 ), 'drafts', $connection );

		if ( is_wp_error( $post ) ) {
			return $post;
		}

		if ( in_array( $status, [ 'publish', 'future', 'private' ], true ) ) {
			$object = get_post_type_object( $post->post_type );

			if ( null === $object || ! current_user_can( $object->cap->publish_posts ) ) {
				return Registry::denyPost( __( 'The account this connection acts as cannot publish this kind of post.', 'blicks-connect' ) );
			}
		}

		$result = wp_update_post(
			[
				'ID'          => $post->ID,
				'post_status' => $status,
			],
			true
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$after = get_post( $post->ID );

		return $after instanceof WP_Post ? Support::summary( $after ) : [ 'id' => $post->ID ];
	}

	/** @return array<string, mixed>|WP_Error */
	public static function listRevisions( array $input, Connection $connection ): array|WP_Error {
		$post = Support::post( (int) ( $input['id'] ?? 0 ), 'read', $connection );

		if ( is_wp_error( $post ) ) {
			return $post;
		}

		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return Registry::denyPost( __( 'The account this connection acts as cannot see this post\'s revisions.', 'blicks-connect' ) );
		}

		$items = [];

		foreach ( wp_get_post_revisions( $post->ID, [ 'posts_per_page' => 50 ] ) as $revision ) {
			$author = get_userdata( (int) $revision->post_author );
			$items[] = [
				'revisionId' => $revision->ID,
				'date'       => mysql_to_rfc3339( $revision->post_modified_gmt ),
				'author'     => $author ? $author->display_name : '',
				'autosave'   => wp_is_post_autosave( $revision ) !== false,
			];
		}

		return [
			'id'        => $post->ID,
			'revisions' => $items,
		];
	}

	/** @return array<string, mixed>|WP_Error */
	public static function restoreRevision( array $input, Connection $connection ): array|WP_Error {
		// A variant too: undoing a write to it touches nothing but the variant.
		$post = Support::post( (int) ( $input['id'] ?? 0 ), 'drafts', $connection, true );

		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$revisionId = (int) ( $input['revisionId'] ?? 0 );
		$revision = wp_get_post_revision( $revisionId );

		if ( ! $revision instanceof WP_Post || (int) $revision->post_parent !== $post->ID ) {
			return new WP_Error( 'blicks_connect_not_found', __( 'That revision does not belong to this post.', 'blicks-connect' ), [ 'status' => 404 ] );
		}

		$before = Support::snapshot( $post->ID );
		$restored = wp_restore_post_revision( $revision->ID );

		if ( ! $restored ) {
			return new WP_Error( 'blicks_connect_restore', __( 'The revision could not be restored.', 'blicks-connect' ), [ 'status' => 500 ] );
		}

		return [
			'id'         => $post->ID,
			'restored'   => $revision->ID,
			'revisionId' => $before,
		];
	}

	private static function countBlocks( string $content ): int {
		$count = 0;
		$walk = static function ( array $blocks ) use ( &$walk, &$count ): void {
			foreach ( $blocks as $block ) {
				if ( null !== ( $block['blockName'] ?? null ) ) {
					++$count;
				}

				$walk( (array) ( $block['innerBlocks'] ?? [] ) );
			}
		};
		$walk( parse_blocks( $content ) );

		return $count;
	}
}
