<?php
/**
 * A one-use link that opens one post in the editor, signed in, for a client's own browser.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\Preview;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use BlicksConnect\Connection;
use BlicksConnect\Connections;
use BlicksConnect\VariantStore;
use WP_Post;

/**
 * Editor links for agents' clients.
 *
 * Whether the editor accepts a block as valid can only be seen in the editor, and the editor needs
 * a signed-in browser. A client that checks an agent's work in a headless browser of its own has
 * an application password, which signs REST requests in and nothing else. So it asks, with that
 * password, for a link; opening the link signs that browser in as the same account and lands on
 * that post's edit screen.
 *
 * **This turns an application password into a browser session**, which WordPress on its own never
 * does. It is kept as narrow as the job allows:
 *
 * - **off unless the site turns it on** with the `blicks_connect_editor_links` filter. A
 *   connection is fenced to its access areas; a browser session is not — it can do whatever the
 *   account can in wp-admin. So the owner opts in, knowing that;
 * - only for a connection whose content area reaches the post at the drafts level, and an account
 *   that can edit the post, checked when the link is made and again when it is opened;
 * - the link lasts {@see self::TTL} seconds, works once, and names the account and the post, so
 *   it cannot be pointed at another screen;
 * - the session it starts ends after {@see self::SESSION} seconds.
 *
 * Signed with `wp_salt( 'auth' ) . '|blicks-connect-editor'`: nothing secret is stored, and a token made
 * for a draft preview ({@see DraftPreview}) can never pass as one of these.
 */
final class EditorLink {

	/** How long a link can be opened, in seconds. */
	public const TTL = 60;

	/** How long the session it starts lasts, in seconds. */
	public const SESSION = 3600;

	/** The query argument that carries the token. */
	public const PARAM = 'blicks_connect_editor';

	/** May this site hand out editor links at all? */
	public static function allowed(): bool {
		/**
		 * Filters whether Blicks Connect hands out one-use editor sign-in links. Off by default: the
		 * session such a link starts is not limited to the connection's access areas.
		 *
		 * @param bool $allowed Whether the links are on. Default false.
		 */
		return true === apply_filters( 'blicks_connect_editor_links', false );
	}

	/** `<connection>.<user>.<post>.<expiry>.<hmac>` */
	public static function sign( string $connectionId, int $userId, int $postId, int $expires ): string {
		$payload = $connectionId . '.' . $userId . '.' . $postId . '.' . $expires;

		return $payload . '.' . hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) . '|blicks-connect-editor' );
	}

	/**
	 * A fresh link for a connection's account and a post.
	 *
	 * @return array{url: string, expires: int}
	 */
	public static function link( Connection $connection, WP_Post $post ): array {
		$expires = time() + self::TTL;

		return [
			'url' => add_query_arg( self::PARAM, self::sign( $connection->id, $connection->userId, $post->ID, $expires ), home_url( '/' ) ),
			'expires' => $expires,
		];
	}

	/**
	 * Who a token signs in and which post it opens — or null if it opens nothing.
	 *
	 * Checks the signature, the time, that the connection that asked is still active and still
	 * reaches the post at the drafts level, that the account can still edit it, and that the token
	 * has not been used. A token that passes is spent by this call.
	 *
	 * @return array{user: int, post: int}|null
	 */
	public static function redeem( string $token, int $now ): ?array {
		$parts = explode( '.', $token );

		if ( 5 !== count( $parts ) || '' === $parts[0] || ! ctype_digit( $parts[1] ) || ! ctype_digit( $parts[2] ) || ! ctype_digit( $parts[3] ) ) {
			return null;
		}

		$connectionId = $parts[0];
		[ $userId, $postId, $expires ] = array_map( 'intval', array_slice( $parts, 1, 3 ) );

		if ( $userId < 1 || $postId < 1 || $expires < $now || $expires > $now + self::TTL ) {
			return null;
		}

		if ( ! hash_equals( self::sign( $connectionId, $userId, $postId, $expires ), $token ) ) {
			return null;
		}

		$post = get_post( $postId );
		$connection = Connections::get( $connectionId );

		if ( ! $post instanceof WP_Post || 'trash' === $post->post_status || false === get_userdata( $userId ) || ! user_can( $userId, 'edit_post', $postId ) ) {
			return null;
		}

		// Revoked, paused or narrowed since the link was made: it opens nothing.
		if ( null === $connection || $connection->userId !== $userId || ! $connection->isActive( $now ) ) {
			return null;
		}

		// A variant is reached through its page; anything else through its own access.
		if ( VariantStore::is( $post ) ) {
			$page = VariantStore::page( $post );

			if ( null === $page || ! VariantStore::allows( $connection, $page ) || ! user_can( $userId, 'edit_post', $page->ID ) ) {
				return null;
			}
		} elseif ( ! $connection->profile->allowsPost( $post->post_type, $post->ID, $post->post_status, 'drafts' ) ) {
			return null;
		}

		// Spent from here on. Kept a little past the token's own end, then it expires by itself.
		$spent = 'blicks_connect_editor_' . md5( $token );

		if ( false !== get_transient( $spent ) || ! set_transient( $spent, 1, self::TTL * 2 ) ) {
			return null;
		}

		return [
			'user' => $userId,
			'post' => $postId,
		];
	}

	/**
	 * On `init`: if the request carries a good token, sign that browser in and send it to the
	 * post's edit screen. Anything else falls through to the ordinary page.
	 */
	public static function open(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the signed, one-use token is the check; there is no session yet to protect.
		if ( ! isset( $_GET[ self::PARAM ] ) || ! is_string( $_GET[ self::PARAM ] ) || ! self::allowed() ) {
			return;
		}

		$claim = self::redeem( sanitize_text_field( wp_unslash( $_GET[ self::PARAM ] ) ), time() );
		// phpcs:enable

		if ( null === $claim ) {
			return;
		}

		$short = static fn (): int => self::SESSION;

		add_filter( 'auth_cookie_expiration', $short, PHP_INT_MAX );
		wp_set_auth_cookie( $claim['user'], false );
		remove_filter( 'auth_cookie_expiration', $short, PHP_INT_MAX );

		$user = get_userdata( $claim['user'] );

		if ( false !== $user ) {
			// A sign-in like any other, so two-factor and login-audit plugins see it and may stop it.
			do_action( 'wp_login', $user->user_login, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own hook.
		}

		nocache_headers();

		if ( ! headers_sent() ) {
			header( 'Referrer-Policy: no-referrer' );
		}

		// Built here, not from the request: the link names a post, never a destination.
		wp_safe_redirect( admin_url( 'post.php?post=' . $claim['post'] . '&action=edit' ) );
		exit;
	}
}
