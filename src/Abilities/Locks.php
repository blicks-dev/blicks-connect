<?php
/**
 * The post-lock ability: mark a post while an app works on it.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\Abilities;

use BlicksConnect\Connection;
use BlicksConnect\PostLock;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One ability, three actions: take (or refresh), release, status.
 */
final class Locks {

	public static function define(): void {
		Registry::define(
			'content-lock',
			[
				'label'       => __( 'Lock a post while working on it', 'blicks-connect' ),
				'description' => __( 'Mark a post as being worked on, so anyone who opens it in the block editor is told and saving there is paused. take marks it (or refreshes the mark); the mark lapses after 3 minutes unless taken again, so refresh it every minute while working and release it when done. status only reads. Every answer says whether someone has the post open in the editor (editor), which you should mention before writing over their work.', 'blicks-connect' ),
				'area'        => 'content',
				'level'       => 'drafts',
				'input'       => Support::object(
					[
						'id'     => Support::id( __( 'The post id.', 'blicks-connect' ) ),
						'action' => [
							'type' => 'string',
							'enum' => [ 'take', 'release', 'status' ],
						],
					],
					[ 'id', 'action' ]
				),
				'run'         => [ self::class, 'run' ],
			]
		);
	}

	/** @return array<string, mixed>|WP_Error */
	public static function run( array $input, Connection $connection ): array|WP_Error {
		$action = (string) ( $input['action'] ?? '' );
		// Reading the post is enough to be told who is in it; marking it needs write access.
		$post = Support::post( (int) ( $input['id'] ?? 0 ), 'status' === $action ? 'read' : 'drafts', $connection );

		if ( is_wp_error( $post ) ) {
			return $post;
		}

		if ( 'status' !== $action && ! current_user_can( 'edit_post', $post->ID ) ) {
			return Registry::denyPost( __( 'The account this connection acts as cannot edit this post.', 'blicks-connect' ) );
		}

		return match ( $action ) {
			'take'    => PostLock::take( $post->ID, $connection->name ),
			'release' => PostLock::release( $post->ID ),
			default   => PostLock::state( $post->ID ),
		};
	}
}
