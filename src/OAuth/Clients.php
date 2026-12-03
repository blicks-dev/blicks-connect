<?php
/**
 * Apps that registered themselves with the OAuth server.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\OAuth;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registered OAuth clients (RFC 7591 dynamic registration).
 *
 * Registering grants nothing: a client is a name and a list of redirect addresses, and it reaches
 * the site only after the owner signs in and approves it on the consent screen. Anyone can
 * register, as MCP clients expect, so the list is capped and a client never used to sign in is
 * dropped after a day.
 *
 * All clients are public (no secret), and must use PKCE.
 */
final class Clients {

	public const OPTION = 'blicks_connect_oauth_clients';
	private const MAX = 200;

	/** Registrations one address may make in an hour. */
	private const PER_ADDRESS = 20;
	private const MAX_REDIRECTS = 10;
	private const UNUSED_TTL = DAY_IN_SECONDS;

	/** @return array<string, array{name: string, redirectUris: list<string>, created: int, used: int}> */
	public static function all(): array {
		$stored = get_option( self::OPTION, [] );

		return is_array( $stored ) ? $stored : [];
	}

	/** @return array{name: string, redirectUris: list<string>, created: int, used: int}|null */
	public static function get( string $clientId ): ?array {
		$client = self::all()[ $clientId ] ?? null;

		return is_array( $client ) ? $client : null;
	}

	/**
	 * Register a client from an RFC 7591 request body.
	 *
	 * @param array<string, mixed> $request
	 * @return array<string, mixed>|WP_Error The registration response, or an RFC 7591 error.
	 */
	public static function register( array $request ): array|WP_Error {
		$uris = $request['redirect_uris'] ?? null;

		if ( ! is_array( $uris ) || [] === $uris || count( $uris ) > self::MAX_REDIRECTS ) {
			return self::error( 'invalid_redirect_uri', __( 'Give between one and ten redirect_uris.', 'blicks-connect' ) );
		}

		$clean = [];

		foreach ( $uris as $uri ) {
			if ( ! is_string( $uri ) || ! Rules::isRedirectUri( $uri ) ) {
				return self::error( 'invalid_redirect_uri', __( 'Redirect addresses must be https, http on this computer (loopback), or an app\'s own scheme.', 'blicks-connect' ) );
			}

			$clean[] = $uri;
		}

		$auth = $request['token_endpoint_auth_method'] ?? 'none';

		if ( 'none' !== $auth ) {
			return self::error( 'invalid_client_metadata', __( 'Only public clients are supported: token_endpoint_auth_method must be "none", and PKCE is required.', 'blicks-connect' ) );
		}

		foreach ( (array) ( $request['grant_types'] ?? [ 'authorization_code' ] ) as $grant ) {
			if ( ! in_array( $grant, [ 'authorization_code', 'refresh_token' ], true ) ) {
				return self::error( 'invalid_client_metadata', __( 'Only the authorization_code and refresh_token grants are supported.', 'blicks-connect' ) );
			}
		}

		$name = is_string( $request['client_name'] ?? null ) ? sanitize_text_field( $request['client_name'] ) : '';
		$name = '' !== $name ? mb_substr( $name, 0, 80 ) : __( 'Unnamed app', 'blicks-connect' );

		// At most PER_ADDRESS registrations an hour from one address, so one sender cannot fill
		// every waiting slot and block other apps.
		$address = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$throttle = 'blicks_connect_reg_' . md5( $address );
		$recent = (int) get_transient( $throttle );

		if ( $recent >= self::PER_ADDRESS ) {
			return self::error( 'temporarily_unavailable', __( 'Too many apps registered from this address. Try again in an hour.', 'blicks-connect' ), 429 );
		}

		set_transient( $throttle, $recent + 1, HOUR_IN_SECONDS );

		$all = self::pruned( self::all() );

		if ( count( $all ) >= self::MAX ) {
			return self::error( 'temporarily_unavailable', __( 'Too many apps are waiting to be approved on this site. Try again tomorrow.', 'blicks-connect' ), 503 );
		}

		$id = wp_generate_uuid4();
		$all[ $id ] = [
			'name'         => $name,
			'redirectUris' => $clean,
			'created'      => time(),
			'used'         => 0,
		];

		update_option( self::OPTION, $all, false );

		return [
			'client_id'                  => $id,
			'client_id_issued_at'        => $all[ $id ]['created'],
			'client_name'                => $name,
			'redirect_uris'              => $clean,
			'grant_types'                => [ 'authorization_code', 'refresh_token' ],
			'response_types'             => [ 'code' ],
			'token_endpoint_auth_method' => 'none',
		];
	}

	/** Mark a client as used, so it is not dropped as abandoned. */
	public static function markUsed( string $clientId ): void {
		$all = self::all();

		if ( isset( $all[ $clientId ] ) ) {
			$all[ $clientId ]['used'] = time();
			update_option( self::OPTION, $all, false );
		}
	}

	/**
	 * Drop clients registered more than a day ago and never used to sign in.
	 *
	 * @param array<string, array<string, mixed>> $all
	 * @return array<string, array<string, mixed>>
	 */
	private static function pruned( array $all ): array {
		$cutoff = time() - self::UNUSED_TTL;

		return array_filter( $all, static fn ( array $client ): bool => (int) ( $client['used'] ?? 0 ) > 0 || (int) ( $client['created'] ?? 0 ) > $cutoff );
	}

	private static function error( string $code, string $description, int $status = 400 ): WP_Error {
		return new WP_Error(
			$code,
			$description,
			[
				'status'            => $status,
				'error_description' => $description,
			]
		);
	}
}
