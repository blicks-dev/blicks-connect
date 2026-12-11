<?php
/**
 * Preview abilities: a link to see a draft, and an opt-in link into the editor.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\Abilities;

use BlicksConnect\Connection;
use BlicksConnect\Preview\DraftPreview;
use BlicksConnect\Preview\EditorLink;
use BlicksConnect\Preview\Picker;
use BlicksConnect\VariantStore;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Two abilities that let a client show or check a post in a browser.
 */
final class Previews {

	public static function register(): void {
		add_action( 'init', [ EditorLink::class, 'open' ] );
		add_action( 'pre_get_posts', [ DraftPreview::class, 'open' ] );
		add_action( 'wp_footer', [ Picker::class, 'print' ], 99 );
	}

	public static function define(): void {
		$id = Support::id( __( 'The post id.', 'blicks-connect' ) );

		Registry::define(
			'preview-link',
			[
				'label'       => __( 'Get a preview link', 'blicks-connect' ),
				'description' => __( 'A link that shows one post as visitors would see it, drafts included, for 15 minutes, to whoever opens it. For a variant, it shows the variant inside its page, in the page\'s own template. It signs nobody in. Use it to show the person your work.', 'blicks-connect' ),
				'area'        => 'content',
				'level'       => 'read',
				'readonly'    => true,
				'input'       => Support::object( [ 'id' => $id ], [ 'id' ] ),
				'run'         => [ self::class, 'previewLink' ],
			]
		);

		Registry::define(
			'preview-editor-link',
			[
				'label'       => __( 'Get an editor link', 'blicks-connect' ),
				'description' => __( 'A one-use link, valid for 60 seconds, that signs a browser in and opens the post in the block editor, so a client can see whether the editor accepts every block. Only if the site owner has turned editor links on.', 'blicks-connect' ),
				'area'        => 'content',
				'level'       => 'drafts',
				'readonly'    => true,
				'input'       => Support::object( [ 'id' => $id ], [ 'id' ] ),
				'run'         => [ self::class, 'editorLink' ],
			]
		);
	}

	/** @return array<string, mixed>|WP_Error */
	public static function previewLink( array $input, Connection $connection ): array|WP_Error {
		$post = Support::post( (int) ( $input['id'] ?? 0 ), 'read', $connection, true );

		if ( is_wp_error( $post ) ) {
			return $post;
		}

		if ( ! VariantStore::is( $post ) && ! current_user_can( 'edit_post', $post->ID ) ) {
			return Registry::denyPost( __( 'The account this connection acts as cannot preview this post.', 'blicks-connect' ) );
		}

		$link = DraftPreview::link( $post );

		return [
			'url'     => $link['url'],
			'expires' => gmdate( 'c', $link['expires'] ),
		];
	}

	/** @return array<string, mixed>|WP_Error */
	public static function editorLink( array $input, Connection $connection ): array|WP_Error {
		if ( ! EditorLink::allowed() ) {
			return Registry::denyPost( __( 'Editor links are off on this site. The site owner can turn them on; until then, use preview-link to show the page.', 'blicks-connect' ) );
		}

		$post = Support::post( (int) ( $input['id'] ?? 0 ), 'drafts', $connection, true );

		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$link = EditorLink::link( $connection, $post );

		return [
			'url'     => $link['url'],
			'expires' => gmdate( 'c', $link['expires'] ),
		];
	}
}
