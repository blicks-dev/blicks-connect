<?php
/**
 * Variant abilities: build alternatives of a page privately, then keep one.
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
 * Three abilities in the content area. A variant is written with content-update, read with
 * content-get and shown with preview-link, like a post; these make, keep and remove them.
 */
final class Variants {

	public static function define(): void {
		$page = Support::id( __( 'The page or post the variants belong to.', 'blicks-connect' ) );
		$variant = Support::id( __( 'A variant id from variant-create.', 'blicks-connect' ) );

		Registry::define(
			'variant-create',
			[
				'label'       => __( 'Create a variant', 'blicks-connect' ),
				'description' => __( 'A private copy of a page or post to build an alternative on, without touching the page or adding to the Pages screen. It starts as a copy of the page\'s content, or of the content given. Write it with content-update and show it with preview-link, which renders it inside the page\'s own template. Then keep one with variant-keep. Up to 6 per page; variants untouched for a day are removed. Give the postId of a header, footer or template (from design-list-parts) for a draft of it: preview-link shows it on a real page of the site, and design-update-part puts it live. That needs design read access; such a variant lasts 30 days.', 'blicks-connect' ),
				'area'        => 'content',
				'level'       => 'drafts',
				'input'       => Support::object(
					[
						'pageId'  => $page,
						'content' => [ 'type' => 'string' ],
					],
					[ 'pageId' ]
				),
				'run'         => [ self::class, 'create' ],
			]
		);

		Registry::define(
			'variant-keep',
			[
				'label'       => __( 'Keep a variant', 'blicks-connect' ),
				'description' => __( 'Put a variant\'s content on its page, then remove all of that page\'s variants. A revision of the page as it was is saved first; its id is returned. Writing the page needs what content-update on it needs: drafts access for a draft, live access for a published page.', 'blicks-connect' ),
				'area'        => 'content',
				'level'       => 'drafts',
				'destructive' => true,
				'input'       => Support::object( [ 'id' => $variant ], [ 'id' ] ),
				'run'         => [ self::class, 'keep' ],
			]
		);

		Registry::define(
			'variant-discard',
			[
				'label'       => __( 'Discard variants', 'blicks-connect' ),
				'description' => __( 'Remove variants for good: one, by id, or every variant of a page, by pageId. The page is not changed.', 'blicks-connect' ),
				'area'        => 'content',
				'level'       => 'drafts',
				'destructive' => true,
				'input'       => Support::object(
					[
						'id'     => $variant,
						'pageId' => $page,
					]
				),
				'run'         => [ self::class, 'discard' ],
			]
		);
	}

	/** @return array<string, mixed>|WP_Error */
	public static function create( array $input, Connection $connection ): array|WP_Error {
		$page = self::page( (int) ( $input['pageId'] ?? 0 ), $connection );

		if ( is_wp_error( $page ) ) {
			return $page;
		}

		if ( count( VariantStore::of( $page->ID ) ) >= VariantStore::PER_PAGE ) {
			return new WP_Error(
				'blicks_connect_variants_full',
				/* translators: %d: how many variants a page may have. */
				sprintf( __( 'This page already has %d variants. Keep or discard some first.', 'blicks-connect' ), VariantStore::PER_PAGE ),
				[ 'status' => 409 ]
			);
		}

		$content = $page->post_content;
		$blocks = null;

		if ( isset( $input['content'] ) ) {
			$checked = Markup::check( (string) $input['content'], $page->post_type );

			if ( is_wp_error( $checked ) ) {
				return Support::explain( $checked );
			}

			$content = $checked['content'];
			$blocks = $checked['blocks'];
		}

		$id = VariantStore::create( $page, $content, get_current_user_id() );

		if ( is_wp_error( $id ) ) {
			return $id;
		}

		return [
			'id'     => $id,
			'pageId' => $page->ID,
			'blocks' => $blocks,
			'note'   => Support::savedNote( $content, $id ),
		];
	}

	/** @return array<string, mixed>|WP_Error */
	public static function keep( array $input, Connection $connection ): array|WP_Error {
		$variant = Support::post( (int) ( $input['id'] ?? 0 ), 'drafts', $connection, true );

		if ( is_wp_error( $variant ) ) {
			return $variant;
		}

		if ( ! VariantStore::is( $variant ) ) {
			return new WP_Error( 'blicks_connect_not_variant', __( 'That is not a variant. Use content-update to change a post.', 'blicks-connect' ), [ 'status' => 400 ] );
		}

		$parent = VariantStore::page( $variant );

		// Putting a theme part live is a design change: the design area's own ability, at its own level.
		if ( null !== $parent && VariantStore::isPart( $parent ) ) {
			return new WP_Error( 'blicks_connect_part_variant', __( 'That is a draft of a header, footer or template. Put it live with design-update-part, giving it the variant\'s content.', 'blicks-connect' ), [ 'status' => 400 ] );
		}

		// Writing the page itself: the same check as content-update on it.
		$page = Support::post( (int) $variant->post_parent, 'drafts', $connection );

		if ( is_wp_error( $page ) ) {
			return $page;
		}

		$checked = Markup::check( $variant->post_content, $page->post_type );

		if ( is_wp_error( $checked ) ) {
			return Support::explain( $checked );
		}

		$revision = Support::snapshot( $page->ID );
		$result = wp_update_post(
			wp_slash(
				[
					'ID'           => $page->ID,
					'post_content' => $checked['content'],
				]
			),
			true
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return [
			'pageId'     => $page->ID,
			'revisionId' => $revision,
			'blocks'     => $checked['blocks'],
			'removed'    => VariantStore::removeAll( $page->ID ),
			'note'       => Support::savedNote( $checked['content'], $page->ID ),
		];
	}

	/** @return array<string, mixed>|WP_Error */
	public static function discard( array $input, Connection $connection ): array|WP_Error {
		$id = (int) ( $input['id'] ?? 0 );

		if ( $id > 0 ) {
			$variant = Support::post( $id, 'drafts', $connection, true );

			if ( is_wp_error( $variant ) ) {
				return $variant;
			}

			if ( ! VariantStore::is( $variant ) ) {
				return new WP_Error( 'blicks_connect_not_variant', __( 'That is not a variant; only variants can be discarded.', 'blicks-connect' ), [ 'status' => 400 ] );
			}

			return [ 'removed' => false !== wp_delete_post( $variant->ID, true ) ? 1 : 0 ];
		}

		$page = self::page( (int) ( $input['pageId'] ?? 0 ), $connection );

		if ( is_wp_error( $page ) ) {
			return $page;
		}

		return [ 'removed' => VariantStore::removeAll( $page->ID ) ];
	}

	/** The page, if this connection may work on its variants. */
	private static function page( int $id, Connection $connection ): WP_Post|WP_Error {
		if ( $id < 1 ) {
			return new WP_Error( 'blicks_connect_nothing', __( 'Give the id of a variant or of its page.', 'blicks-connect' ), [ 'status' => 400 ] );
		}

		$part = get_post( $id );

		// A header, footer or template is not content: the design area covers it, checked in allows().
		if ( $part instanceof WP_Post && VariantStore::isPart( $part ) ) {
			if ( ! wp_is_block_theme() ) {
				return new WP_Error( 'blicks_connect_classic_theme', __( 'The active theme is a classic theme: it has no templates to edit.', 'blicks-connect' ), [ 'status' => 400 ] );
			}

			$page = $part;
		} else {
			$page = Support::post( $id, 'read', $connection );
		}

		if ( is_wp_error( $page ) ) {
			return $page;
		}

		if ( ! VariantStore::allows( $connection, $page ) ) {
			return Registry::denyPost( __( 'This connection cannot make variants of that page: it needs to read the page and write drafts.', 'blicks-connect' ) );
		}

		if ( ! current_user_can( 'edit_post', $page->ID ) ) {
			return Registry::denyPost( __( 'The account this connection acts as cannot edit that page.', 'blicks-connect' ) );
		}

		return $page;
	}
}
