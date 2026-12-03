<?php
/**
 * The small, pure parts of the OAuth server: PKCE, redirect addresses, tokens.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\OAuth;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rules with no WordPress in them, kept apart so the unit suite can test them directly.
 */
final class Rules {

	/** Schemes a redirect address may never use, whatever an app registers. */
	private const BLOCKED_SCHEMES = [ 'javascript', 'data', 'file', 'vbscript', 'about', 'blob', 'ftp', 'ws', 'wss' ];

	private const LOOPBACK_HOSTS = [ '127.0.0.1', '[::1]', 'localhost' ];

	/**
	 * Does the PKCE verifier match the challenge? S256 only: OAuth 2.1 drops `plain`.
	 *
	 * RFC 7636: the verifier is 43–128 characters of `[A-Za-z0-9-._~]`, and the challenge is the
	 * unpadded base64url SHA-256 of it.
	 */
	public static function pkceMatches( string $verifier, string $challenge ): bool {
		if ( 1 !== preg_match( '/^[A-Za-z0-9\-._~]{43,128}$/', $verifier ) || '' === $challenge ) {
			return false;
		}

		return hash_equals( $challenge, self::base64url( hash( 'sha256', $verifier, true ) ) );
	}

	public static function isChallenge( string $challenge ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9\-_]{43}$/', $challenge );
	}

	/**
	 * May an app register this redirect address?
	 *
	 * - `https` anywhere.
	 * - `http` only to the loopback address, for apps running on the user's own computer
	 *   (RFC 8252); any port.
	 * - A private-use scheme such as `cursor://`, for native apps, unless it is one of the schemes
	 *   a browser would run or read.
	 *
	 * Never a fragment, never user info.
	 */
	public static function isRedirectUri( string $uri ): bool {
		if ( strlen( $uri ) > 2000 || str_contains( $uri, '#' ) || 1 === preg_match( '/[\s<>"\\\\]/', $uri ) ) {
			return false;
		}

		$parts = wp_parse_url( $uri );

		if ( ! is_array( $parts ) || ! isset( $parts['scheme'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}

		$scheme = strtolower( $parts['scheme'] );

		if ( 'https' === $scheme ) {
			return isset( $parts['host'] ) && '' !== $parts['host'];
		}

		if ( 'http' === $scheme ) {
			return isset( $parts['host'] ) && in_array( strtolower( $parts['host'] ), self::LOOPBACK_HOSTS, true );
		}

		return 1 === preg_match( '/^[a-z][a-z0-9+.\-]*$/', $scheme ) && ! in_array( $scheme, self::BLOCKED_SCHEMES, true );
	}

	/**
	 * Does a redirect address given at sign-in match one the app registered?
	 *
	 * Exact string match, as OAuth 2.1 requires, except that a loopback address may use any port
	 * (RFC 8252 §7.3): a desktop app picks a free port each time.
	 *
	 * @param list<string> $registered
	 */
	public static function redirectMatches( string $given, array $registered ): bool {
		foreach ( $registered as $uri ) {
			if ( hash_equals( $uri, $given ) ) {
				return true;
			}

			if ( self::withoutLoopbackPort( $uri ) === self::withoutLoopbackPort( $given ) && null !== self::withoutLoopbackPort( $given ) ) {
				return true;
			}
		}

		return false;
	}

	/** The address with its port removed, when it is http on loopback; otherwise null. */
	private static function withoutLoopbackPort( string $uri ): ?string {
		$parts = wp_parse_url( $uri );

		if ( ! is_array( $parts ) || 'http' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) || ! in_array( strtolower( (string) ( $parts['host'] ?? '' ) ), self::LOOPBACK_HOSTS, true ) ) {
			return null;
		}

		return 'http://' . strtolower( (string) $parts['host'] ) . ( $parts['path'] ?? '' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
	}

	/** A new random token: 256 bits, base64url. */
	public static function token(): string {
		return self::base64url( random_bytes( 32 ) );
	}

	/**
	 * How a token is stored. Tokens are 256 random bits, so a plain SHA-256 is enough: there is
	 * nothing to guess, and a slow hash would only slow every request.
	 */
	public static function hash( string $token ): string {
		return hash( 'sha256', $token );
	}

	public static function base64url( string $bytes ): string {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- base64url encoding for PKCE and tokens, not obfuscation.
	}
}
