<?php
/**
 * A short-lived link that shows one unpublished post, for a client that cannot sign in a browser.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\Preview;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_Post;
use WP_Query;

/**
 * Draft preview links for agents' clients.
 *
 * An agent writes a draft; the person watching wants to see it rendered. A draft renders only for
 * a signed-in user, and a browser does not send the site's login cookie into a frame on another
 * origin — an agent's own app, say. So a client asks, as an account that can edit the post, for a
 * link carrying an HMAC of the post ID and an expiry, and shows that.
 *
 * **What a link opens:** the front-end view of that one post, for {@see self::TTL} seconds, to
 * whoever holds it. It grants no sign-in and no capability, cannot be stretched to another post or
 * a later time, and never opens a post in the trash. The response is marked uncacheable and
 * `noindex`, and the post's status is not changed, in the database or in the object cache.
 *
 * Signed with `wp_salt( 'nonce' ) . '|blicks-connect-preview'`: nothing is stored, and changing the site's
 * salts ends every link at once.
 */
final class DraftPreview {

	/** How long a link lasts, in seconds. */
	public const TTL = 900;

	/** The query argument that carries the token. */
	public const PARAM = 'blicks_connect_preview';

	/** The token for one post until one moment: `<expiry>.<hmac>`. */
	public static function sign( int $postId, int $expires ): string {
		return $expires . '.' . hash_hmac( 'sha256', $postId . '|' . $expires, wp_salt( 'nonce' ) . '|blicks-connect-preview' );
	}

	/** Does this token open this post at `$now`? */
	public static function check( string $token, int $postId, int $now ): bool {
		$parts = explode( '.', $token );

		if ( 2 !== count( $parts ) || ! ctype_digit( $parts[0] ) || $postId < 1 ) {
			return false;
		}

		$expires = (int) $parts[0];

		// Past its end, or claiming an end further off than any link is ever given.
		if ( $expires < $now || $expires > $now + self::TTL ) {
			return false;
		}

		return hash_equals( self::sign( $postId, $expires ), $token );
	}

	/**
	 * A fresh link for a post.
	 *
	 * @return array{url: string, expires: int}
	 */
	public static function link( WP_Post $post ): array {
		$expires = time() + self::TTL;

		return [
			'url' => add_query_arg(
				[
					'page' === $post->post_type ? 'page_id' : 'p' => $post->ID,
					self::PARAM => self::sign( $post->ID, $expires ),
				],
				home_url( '/' )
			),
			'expires' => $expires,
		];
	}

	/**
	 * On the main front-end query: if the request carries a good token for the post it asks for,
	 * let that one post render for this request.
	 */
	public static function open( WP_Query $query ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the HMAC is the check; there is no session to protect.
		if ( ! $query->is_main_query() || is_admin() || ! isset( $_GET[ self::PARAM ] ) || ! is_string( $_GET[ self::PARAM ] ) ) {
			return;
		}

		$token = sanitize_text_field( wp_unslash( $_GET[ self::PARAM ] ) );
		$postId = absint( $_GET['page_id'] ?? $_GET['p'] ?? 0 );
		// phpcs:enable

		if ( ! self::check( $token, $postId, time() ) ) {
			return;
		}

		// A private, short-lived view: no cache may keep it and no crawler may index it.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the constant page caches look for.
		}

		nocache_headers();

		if ( ! headers_sent() ) {
			header( 'X-Robots-Tag: noindex, nofollow' );
		}

		add_filter( 'redirect_canonical', '__return_false' );
		add_filter( 'show_admin_bar', '__return_false' );
		add_filter( 'posts_results', self::reveal( $postId ), 10, 2 );
	}

	/**
	 * The `posts_results` filter that gets the one named post past WordPress's "is this public?"
	 * check on the main query.
	 *
	 * The post reads as published only for that check. `the_posts` runs right after it and before
	 * WordPress caches the query's posts, so the real status is put back there: with a persistent
	 * object cache, a status left changed would be served to every later visitor.
	 *
	 * @return callable(array<int, mixed>, WP_Query): array<int, mixed>
	 */
	public static function reveal( int $postId ): callable {
		return static function ( array $posts, WP_Query $query ) use ( $postId ): array {
			if ( ! $query->is_main_query() || 1 !== count( $posts ) || ! $posts[0] instanceof WP_Post || $postId !== $posts[0]->ID || 'trash' === $posts[0]->post_status ) {
				return $posts;
			}

			$post = $posts[0];
			$status = $post->post_status;
			$post->post_status = 'publish';

			$restore = static function ( array $shown ) use ( $post, $status, &$restore ): array {
				$post->post_status = $status;
				remove_filter( 'the_posts', $restore, PHP_INT_MIN );

				return $shown;
			};

			// First, so every other `the_posts` filter sees the post as it really is.
			add_filter( 'the_posts', $restore, PHP_INT_MIN );

			return $posts;
		};
	}
}
