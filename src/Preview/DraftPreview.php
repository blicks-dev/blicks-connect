<?php
/**
 * A short-lived link that shows one unpublished post or variant, for a client that cannot sign in a browser.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\Preview;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use BlicksConnect\VariantStore;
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
 *
 * A request it opens also carries the {@see Picker}, for a local app that frames the preview.
 */
final class DraftPreview {

	/** How long a link lasts, in seconds. */
	public const TTL = 900;

	/** The query argument that carries the token. */
	public const PARAM = 'blicks_connect_preview';

	/** The query argument naming the variant to show in the page, when there is one. */
	public const VARIANT = 'blicks_connect_variant';

	/** The query argument naming the header, footer or template a variant stands in for. */
	public const PART = 'blicks_connect_part';

	/**
	 * On a page's preview, drafts of headers, footers or templates to show in it too, as
	 * comma-separated `<variant>:<part>:<token>`: the page and its new header seen together.
	 */
	public const WITH = 'blicks_connect_with';

	/** The token for one post until one moment: `<expiry>.<hmac>`. */
	public static function sign( int $postId, int $expires ): string {
		return $expires . '.' . hash_hmac( 'sha256', $postId . '|' . $expires, wp_salt( 'nonce' ) . '|blicks-connect-preview' );
	}

	/** The token for one variant shown in its page until one moment: `<expiry>.<hmac>`. */
	public static function signVariant( int $variantId, int $pageId, int $expires ): string {
		return $expires . '.' . hash_hmac( 'sha256', 'variant|' . $variantId . '|' . $pageId . '|' . $expires, wp_salt( 'nonce' ) . '|blicks-connect-preview' );
	}

	/** Does this token show this variant in this page at `$now`? */
	public static function checkVariant( string $token, int $variantId, int $pageId, int $now ): bool {
		$parts = explode( '.', $token );

		if ( 2 !== count( $parts ) || ! ctype_digit( $parts[0] ) || $variantId < 1 || $pageId < 1 ) {
			return false;
		}

		$expires = (int) $parts[0];

		if ( $expires < $now || $expires > $now + self::TTL ) {
			return false;
		}

		return hash_equals( self::signVariant( $variantId, $pageId, $expires ), $token );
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
	 * A fresh link for a post. For a variant, the link opens its page with the variant's content
	 * in it, so it renders in the page's own template, as it will look once kept.
	 *
	 * @return array{url: string, expires: int}
	 */
	public static function link( WP_Post $post ): array {
		$expires = time() + self::TTL;
		$page = VariantStore::is( $post ) ? VariantStore::page( $post ) : null;

		// A draft of a header, footer or template has no page of its own: show it on one that uses it.
		if ( null !== $page && VariantStore::isPart( $page ) ) {
			return [
				'url'     => add_query_arg(
					[
						self::PARAM   => self::signVariant( $post->ID, $page->ID, $expires ),
						self::VARIANT => $post->ID,
						self::PART    => $page->ID,
					],
					self::showing( $page )
				),
				'expires' => $expires,
			];
		}

		$target = $page ?? $post;
		$args = [ 'page' === $target->post_type ? 'page_id' : 'p' => $target->ID ];

		if ( null !== $page ) {
			$args[ self::PARAM ] = self::signVariant( $post->ID, $page->ID, $expires );
			$args[ self::VARIANT ] = $post->ID;
		} else {
			$args[ self::PARAM ] = self::sign( $post->ID, $expires );
		}

		if ( 'page' !== $target->post_type && 'post' !== $target->post_type ) {
			$args['post_type'] = $target->post_type;
		}

		return [
			'url'     => add_query_arg( $args, home_url( '/' ) ),
			'expires' => $expires,
		];
	}

	/**
	 * A page of the site that shows a header, footer or template: the front page for a part, and
	 * for a template, a page, a post or a missing address according to what it is for.
	 */
	public static function showing( WP_Post $part ): string {
		$slug = $part->post_name;
		$link = null;

		if ( 'wp_template' === $part->post_type ) {
			$type = 1 === preg_match( '/^page(-|$)/', $slug ) ? 'page' : ( 1 === preg_match( '/^single(-|$)/', $slug ) ? 'post' : null );

			if ( null !== $type ) {
				$first = get_posts(
					[
						'post_type'   => $type,
						'post_status' => 'publish',
						'numberposts' => 1,
						'fields'      => 'ids',
					]
				);
				$link = [] !== $first ? get_permalink( (int) $first[0] ) : null;
			} elseif ( '404' === $slug ) {
				$link = add_query_arg( 'p', 2147483000, home_url( '/' ) );
			}
		}

		return is_string( $link ) && '' !== $link ? $link : home_url( '/' );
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
		$variantId = absint( $_GET[ self::VARIANT ] ?? 0 );
		$partId = absint( $_GET[ self::PART ] ?? 0 );
		$with = isset( $_GET[ self::WITH ] ) && is_string( $_GET[ self::WITH ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::WITH ] ) ) : '';
		// phpcs:enable

		if ( $partId > 0 ) {
			self::openPart( $token, $variantId, $partId );

			return;
		}

		$variant = null;

		if ( $variantId > 0 ) {
			$variant = self::checkVariant( $token, $variantId, $postId, time() ) ? get_post( $variantId ) : null;

			// Signed for this page, and still a variant of it.
			if ( ! $variant instanceof WP_Post || ! VariantStore::is( $variant ) || $postId !== $variant->post_parent ) {
				return;
			}
		} elseif ( ! self::check( $token, $postId, time() ) ) {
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
		Picker::arm();

		if ( $variant instanceof WP_Post ) {
			add_filter( 'the_content', self::swap( $postId, $variant->post_content ), PHP_INT_MIN );
		}

		self::withParts( $with );
	}

	/** On a page's preview: each well-signed draft of a header, footer or template, in place of its part. */
	private static function withParts( string $with ): void {
		foreach ( array_slice( array_filter( explode( ',', $with ) ), 0, 8 ) as $entry ) {
			$bits = explode( ':', $entry );

			if ( 3 !== count( $bits ) || ! ctype_digit( $bits[0] ) || ! ctype_digit( $bits[1] ) ) {
				continue;
			}

			[ $variantId, $partId ] = [ (int) $bits[0], (int) $bits[1] ];
			$variant = self::checkVariant( $bits[2], $variantId, $partId, time() ) ? get_post( $variantId ) : null;
			$part = get_post( $partId );

			if ( $variant instanceof WP_Post && VariantStore::is( $variant ) && $partId === $variant->post_parent && $part instanceof WP_Post && VariantStore::isPart( $part ) ) {
				add_filter( 'the_posts', self::swapPart( $partId, $variant->post_content ), 10, 2 );
			}
		}
	}

	/** A draft of a header, footer or template, shown in place of the original for this request. */
	private static function openPart( string $token, int $variantId, int $partId ): void {
		$variant = self::checkVariant( $token, $variantId, $partId, time() ) ? get_post( $variantId ) : null;
		$part = get_post( $partId );

		if ( ! $variant instanceof WP_Post || ! VariantStore::is( $variant ) || $partId !== $variant->post_parent || ! $part instanceof WP_Post || ! VariantStore::isPart( $part ) ) {
			return;
		}

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the constant page caches look for.
		}

		nocache_headers();

		if ( ! headers_sent() ) {
			header( 'X-Robots-Tag: noindex, nofollow' );
		}

		add_filter( 'redirect_canonical', '__return_false' );
		add_filter( 'show_admin_bar', '__return_false' );
		add_filter( 'the_posts', self::swapPart( $partId, $variant->post_content ), 10, 2 );
		Picker::arm();
	}

	/**
	 * The `the_posts` filter that hands every lookup of the part the variant's markup. Core reads a
	 * customised part, and every template, through a query for its post. The post handed back is a
	 * copy: the cached one is not changed, so the draft cannot reach another visitor.
	 *
	 * @return callable(array<int, mixed>, WP_Query): array<int, mixed>
	 */
	public static function swapPart( int $partId, string $content ): callable {
		return static function ( array $posts, WP_Query $query ) use ( $partId, $content ): array {
			unset( $query );

			foreach ( $posts as $i => $post ) {
				if ( $post instanceof WP_Post && $partId === $post->ID ) {
					$copy = clone $post;
					$copy->post_content = $content;
					$posts[ $i ] = $copy;
				}
			}

			return $posts;
		};
	}

	/**
	 * The `the_content` filter that puts a variant's markup where its page's content would render,
	 * first, so blocks are rendered from it as usual. The page object itself is not changed, so
	 * nothing of the variant can reach the object cache or another visitor.
	 *
	 * @return callable(string): string
	 */
	public static function swap( int $pageId, string $content ): callable {
		return static fn ( string $current ): string => get_the_ID() === $pageId ? $content : $current;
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
