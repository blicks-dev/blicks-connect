<?php
/**
 * Authorization codes, access tokens and refresh tokens.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\OAuth;

use BlicksConnect\Connection;
use BlicksConnect\Connections;
use BlicksConnect\Profile;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The token side of the OAuth server.
 *
 * Every token is a random 256-bit string, stored only as a hash on its connection. Access tokens
 * last an hour; refresh tokens 30 days and rotate on every use. A refresh token used a second time
 * means it was copied, so the whole connection is revoked (OAuth 2.1 §4.3.1). A connection can never
 * outlive its own expiry, whatever the tokens say.
 */
final class Tokens {

	public const ACCESS_TTL = HOUR_IN_SECONDS;
	public const REFRESH_TTL = 30 * DAY_IN_SECONDS;
	private const CODE_TTL = MINUTE_IN_SECONDS;

	/**
	 * Issue a one-use authorization code for what the owner approved.
	 *
	 * @param array{clientId: string, redirectUri: string, challenge: string, userId: int, name: string, profile: array<string, mixed>, days: int} $grant
	 */
	public static function issueCode( array $grant ): string {
		$code = Rules::token();
		set_transient( self::codeKey( $code ), $grant, self::CODE_TTL );

		return $code;
	}

	/**
	 * Exchange a code for the first tokens, creating the connection. The code works once: it is
	 * deleted before anything is checked, so a replay finds nothing.
	 *
	 * @return array<string, mixed>|WP_Error The token response, or an OAuth error.
	 */
	public static function exchangeCode( string $code, string $clientId, string $redirectUri, string $verifier ): array|WP_Error {
		$key = self::codeKey( $code );
		$grant = get_transient( $key );
		delete_transient( $key );

		if ( ! is_array( $grant ) ) {
			return self::error( 'invalid_grant', __( 'The authorization code is unknown, used or expired.', 'blicks-connect' ) );
		}

		if ( ! hash_equals( (string) $grant['clientId'], $clientId ) || ! hash_equals( (string) $grant['redirectUri'], $redirectUri ) ) {
			return self::error( 'invalid_grant', __( 'The code was issued to a different client or redirect address.', 'blicks-connect' ) );
		}

		if ( ! Rules::pkceMatches( $verifier, (string) $grant['challenge'] ) ) {
			return self::error( 'invalid_grant', __( 'The PKCE code_verifier does not match.', 'blicks-connect' ) );
		}

		$now = time();
		$days = (int) $grant['days'];
		$connection = new Connection(
			wp_generate_uuid4(),
			(int) $grant['userId'],
			(string) $grant['name'],
			'oauth',
			'',
			Profile::fromArray( (array) $grant['profile'] ),
			$now,
			$days > 0 ? $now + $days * DAY_IN_SECONDS : 0,
			false,
			$now,
			[ 'clientId' => $clientId ],
		);

		Clients::markUsed( $clientId );

		return self::issue( $connection );
	}

	/**
	 * Rotate a refresh token: a new pair for the old one. Reuse of an already-rotated refresh token
	 * revokes the connection.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function refresh( string $refreshToken, string $clientId ): array|WP_Error {
		$hash = Rules::hash( $refreshToken );
		$now = time();

		foreach ( Connections::all() as $connection ) {
			$oauth = $connection->oauth;

			if ( 'oauth' !== $connection->kind || ! hash_equals( (string) ( $oauth['clientId'] ?? '' ), $clientId ) ) {
				continue;
			}

			if ( '' !== (string) ( $oauth['previousRefreshHash'] ?? '' ) && hash_equals( (string) $oauth['previousRefreshHash'], $hash ) ) {
				Connections::revoke( $connection->id );

				return self::error( 'invalid_grant', __( 'This refresh token was already used, so the connection has been revoked for safety. Connect the app again.', 'blicks-connect' ) );
			}

			if ( ! hash_equals( (string) ( $oauth['refreshHash'] ?? '' ), $hash ) ) {
				continue;
			}

			if ( (int) ( $oauth['refreshExpires'] ?? 0 ) <= $now ) {
				return self::error( 'invalid_grant', __( 'The refresh token has expired. Connect the app again.', 'blicks-connect' ) );
			}

			if ( ! $connection->isActive( $now ) ) {
				return self::error( 'invalid_grant', __( 'This connection is paused or has expired.', 'blicks-connect' ) );
			}

			return self::issue( $connection );
		}

		return self::error( 'invalid_grant', __( 'The refresh token is unknown.', 'blicks-connect' ) );
	}

	/** The connection an access token belongs to, if the token is current. */
	public static function findByAccessToken( string $token ): ?Connection {
		if ( '' === $token ) {
			return null;
		}

		$hash = Rules::hash( $token );
		$now = time();

		foreach ( Connections::all() as $connection ) {
			$oauth = $connection->oauth;

			if ( 'oauth' === $connection->kind && hash_equals( (string) ( $oauth['accessHash'] ?? '' ), $hash ) ) {
				return (int) ( $oauth['accessExpires'] ?? 0 ) > $now ? $connection : null;
			}
		}

		return null;
	}

	/**
	 * Revoke by token (RFC 7009). Either token ends the whole connection: an app that signs out
	 * wants to be gone. Unknown tokens are not an error.
	 */
	public static function revoke( string $token ): void {
		$hash = Rules::hash( $token );

		foreach ( Connections::all() as $connection ) {
			$oauth = $connection->oauth;

			if ( 'oauth' !== $connection->kind ) {
				continue;
			}

			foreach ( [ 'accessHash', 'refreshHash' ] as $field ) {
				if ( '' !== (string) ( $oauth[ $field ] ?? '' ) && hash_equals( (string) $oauth[ $field ], $hash ) ) {
					Connections::revoke( $connection->id );

					return;
				}
			}
		}
	}

	/** @return array<string, mixed> */
	private static function issue( Connection $connection ): array {
		$now = time();
		$access = Rules::token();
		$refresh = Rules::token();
		$refreshExpires = $now + self::REFRESH_TTL;

		if ( $connection->expires > 0 ) {
			$refreshExpires = min( $refreshExpires, $connection->expires );
		}

		$oauth = $connection->oauth;
		$oauth['previousRefreshHash'] = (string) ( $oauth['refreshHash'] ?? '' );
		$oauth['accessHash'] = Rules::hash( $access );
		$oauth['accessExpires'] = $now + self::ACCESS_TTL;
		$oauth['refreshHash'] = Rules::hash( $refresh );
		$oauth['refreshExpires'] = $refreshExpires;

		Connections::save( $connection->with( oauth: $oauth ) );

		return [
			'access_token'  => $access,
			'token_type'    => 'Bearer',
			'expires_in'    => self::ACCESS_TTL,
			'refresh_token' => $refresh,
		];
	}

	private static function codeKey( string $code ): string {
		return 'blicks_connect_code_' . Rules::hash( $code );
	}

	private static function error( string $code, string $description ): WP_Error {
		return new WP_Error(
			$code,
			$description,
			[
				'status'            => 400,
				'error_description' => $description,
			]
		);
	}
}
