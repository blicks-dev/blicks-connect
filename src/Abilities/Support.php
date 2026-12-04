<?php
/**
 * Pieces every ability group shares: post access, revisions, internal REST calls.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\Abilities;

use BlicksConnect\Connection;
use BlicksConnect\Gate;
use BlicksConnect\VariantStore;
use WP_Error;
use WP_Post;
use WP_REST_Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared checks and helpers for the ability groups.
 */
final class Support {

	/**
	 * The post, if this connection may act on it at `$needed` (`read` or `drafts`) and its account
	 * may too. Otherwise the refusal, worded for the agent.
	 */
	public static function post( int $id, string $needed, Connection $connection, bool $variants = false ): WP_Post|WP_Error {
		$post = get_post( $id );

		if ( ! $post instanceof WP_Post || 'trash' === $post->post_status || 'revision' === $post->post_type ) {
			return new WP_Error( 'blicks_connect_not_found', __( 'No post with that id.', 'blicks-connect' ), [ 'status' => 404 ] );
		}

		// A variant is reached only where the ability says so, and only through its page.
		if ( VariantStore::is( $post ) ) {
			return $variants ? self::variant( $post, $connection ) : new WP_Error( 'blicks_connect_not_found', __( 'No post with that id.', 'blicks-connect' ), [ 'status' => 404 ] );
		}

		if ( ! $connection->profile->allowsPost( $post->post_type, $post->ID, $post->post_status, $needed ) ) {
			$reason = 'read' !== $needed && $connection->profile->allowsPost( $post->post_type, $post->ID, $post->post_status, 'read' )
				? __( 'This connection may change drafts and pending posts only, and this one is live. Make a draft copy with content-create-draft, and a person can publish it.', 'blicks-connect' )
				: __( 'This post is outside the content this connection covers.', 'blicks-connect' );

			return Registry::denyPost( $reason );
		}

		$capability = 'read' === $needed && 'publish' === $post->post_status ? 'read_post' : 'edit_post';

		if ( ! current_user_can( $capability, $post->ID ) ) {
			return Registry::denyPost( __( 'The account this connection acts as cannot do that to this post.', 'blicks-connect' ) );
		}

		return $post;
	}

	/**
	 * A variant, if this connection may work on its page's variants and its account may edit the
	 * page. Reading and writing a variant never touch the page, so a page that is live is fine.
	 */
	public static function variant( WP_Post $variant, Connection $connection ): WP_Post|WP_Error {
		$page = VariantStore::page( $variant );

		if ( null === $page ) {
			return new WP_Error( 'blicks_connect_not_found', __( 'That variant\'s page is gone.', 'blicks-connect' ), [ 'status' => 404 ] );
		}

		if ( ! VariantStore::allows( $connection, $page ) ) {
			return Registry::denyPost( __( 'This connection cannot make variants of that page: it needs to read the page and write drafts.', 'blicks-connect' ) );
		}

		if ( ! current_user_can( 'edit_post', $page->ID ) ) {
			return Registry::denyPost( __( 'The account this connection acts as cannot edit that page.', 'blicks-connect' ) );
		}

		return $variant;
	}

	/**
	 * Keep the post as it is now, before a write changes it. Returns the revision holding the
	 * current state: a new one, or the latest when nothing changed since it was made.
	 */
	public static function snapshot( int $postId ): ?int {
		if ( ! wp_revisions_enabled( get_post( $postId ) ) ) {
			return null;
		}

		$revision = wp_save_post_revision( $postId );

		if ( is_int( $revision ) && $revision > 0 ) {
			return $revision;
		}

		$latest = wp_get_post_revisions(
			$postId,
			[
				'posts_per_page' => 1,
				'fields'         => 'ids',
			]
		);

		return [] !== $latest ? (int) reset( $latest ) : null;
	}

	/** Say so when WordPress changed the content on save (kses, for an account without unfiltered_html). */
	public static function savedNote( string $written, int $postId ): ?string {
		$stored = (string) get_post_field( 'post_content', $postId, 'raw' );

		return $stored === $written ? null : __( 'WordPress changed the content as it saved it, most likely removing HTML this account may not post. Read it back with content-get before building on it.', 'blicks-connect' );
	}

	/** @return array<string, mixed> */
	public static function summary( WP_Post $post ): array {
		return [
			'id'       => $post->ID,
			'type'     => $post->post_type,
			'title'    => get_the_title( $post ),
			'status'   => $post->post_status,
			'modified' => mysql_to_rfc3339( $post->post_modified_gmt ),
			'link'     => get_permalink( $post ),
		];
	}

	/**
	 * A core REST request, as the connection's account.
	 *
	 * @param array<string, mixed> $params
	 * @return array<string, mixed>|list<mixed>|WP_Error
	 */
	public static function rest( string $method, string $route, array $params = [] ): array|WP_Error {
		$request = new WP_REST_Request( $method, $route );

		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_body_params( $params );
		}

		$response = Gate::internal( $request );
		$data = rest_get_server()->response_to_data( $response, false );

		if ( $response->is_error() ) {
			return new WP_Error(
				is_array( $data ) ? (string) ( $data['code'] ?? 'rest_error' ) : 'rest_error',
				is_array( $data ) ? (string) ( $data['message'] ?? '' ) : '',
				[ 'status' => $response->get_status() ]
			);
		}

		return is_array( $data ) ? $data : [];
	}

	/**
	 * A refused write, with each reason in the message: MCP clients show the message and drop the
	 * error's data.
	 */
	public static function explain( WP_Error $error ): WP_Error {
		$data = $error->get_error_data();
		$problems = is_array( $data ) ? (array) ( $data['problems'] ?? [] ) : [];

		if ( [] === $problems ) {
			return $error;
		}

		return new WP_Error( $error->get_error_code(), $error->get_error_message() . "\n- " . implode( "\n- ", $problems ), $data );
	}

	/** JSON schema for a positive integer id. */
	public static function id( string $description ): array {
		return [
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => $description,
		];
	}

	/**
	 * @param array<string, mixed> $properties
	 * @param list<string>         $required
	 * @return array<string, mixed>
	 */
	public static function object( array $properties, array $required = [] ): array {
		return [
			'type'                 => 'object',
			'properties'           => $properties,
			'required'             => $required,
			'additionalProperties' => false,
		];
	}
}
