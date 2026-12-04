<?php
/**
 * The OAuth server's public endpoints, and Bearer sign-in on the MCP endpoint.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\OAuth;

use BlicksConnect\Admin\Screen;
use BlicksConnect\Connection;
use BlicksConnect\Mcp\Server;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * OAuth 2.1 as the MCP authorization spec expects it:
 *
 * - `/.well-known/oauth-protected-resource` (RFC 9728) names this site as the authorization server
 *   for the MCP endpoint, and a 401 from the endpoint points to it in `WWW-Authenticate`.
 * - `/.well-known/oauth-authorization-server` (RFC 8414) lists the endpoints below.
 * - `register` (RFC 7591), `authorize` (redirects to the consent screen), `token` and `revoke`
 *   (RFC 7009) under `/wp-json/blicks-connect/oauth/`.
 *
 * A Bearer token is accepted on the MCP endpoint and nowhere else.
 */
final class Endpoints {

	public const ROUTE_NAMESPACE = 'blicks-connect';

	/** The connection signed in with a Bearer token in this request, if any. */
	private static ?Connection $bearer = null;

	/** Was a Bearer token sent and refused? Then the 401 says `invalid_token`. */
	private static bool $badToken = false;

	public static function register(): void {
		add_action( 'rest_api_init', [ self::class, 'routes' ] );
		add_action( 'parse_request', [ self::class, 'wellKnown' ], 0 );
		add_filter( 'determine_current_user', [ self::class, 'bearerUser' ], 30 );
		add_filter( 'rest_post_dispatch', [ self::class, 'challenge' ], 10, 3 );
	}

	public static function issuer(): string {
		return untrailingslashit( home_url() );
	}

	public static function bearerConnection(): ?Connection {
		return self::$bearer;
	}

	// -------------------------------------------------------------------------------------------
	// Discovery
	// -------------------------------------------------------------------------------------------

	/** @return array<string, mixed> */
	public static function resourceMetadata(): array {
		return [
			'resource'                 => Server::url(),
			'authorization_servers'    => [ self::issuer() ],
			'bearer_methods_supported' => [ 'header' ],
			'resource_name'            => get_bloginfo( 'name' ),
		];
	}

	/** @return array<string, mixed> */
	public static function serverMetadata(): array {
		return [
			'issuer'                                => self::issuer(),
			'authorization_endpoint'                => rest_url( self::ROUTE_NAMESPACE . '/oauth/authorize' ),
			'token_endpoint'                        => rest_url( self::ROUTE_NAMESPACE . '/oauth/token' ),
			'registration_endpoint'                 => rest_url( self::ROUTE_NAMESPACE . '/oauth/register' ),
			'revocation_endpoint'                   => rest_url( self::ROUTE_NAMESPACE . '/oauth/revoke' ),
			'response_types_supported'              => [ 'code' ],
			'grant_types_supported'                 => [ 'authorization_code', 'refresh_token' ],
			'code_challenge_methods_supported'      => [ 'S256' ],
			'token_endpoint_auth_methods_supported' => [ 'none' ],
			'revocation_endpoint_auth_methods_supported' => [ 'none' ],
			'scopes_supported'                      => [],
			'service_documentation'                 => 'https://blicks.dev',
		];
	}

	/**
	 * Answer the two discovery documents at the site root, before WordPress routes the request.
	 * Both the bare paths and the path-suffixed forms clients derive from a resource or issuer
	 * with a path are accepted.
	 */
	public static function wellKnown(): void {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$home = untrailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );

		foreach ( [ '', $home ] as $prefix ) {
			if ( str_starts_with( $path, $prefix . '/.well-known/oauth-protected-resource' ) ) {
				self::sendJson( self::resourceMetadata() );
			}

			if ( str_starts_with( $path, $prefix . '/.well-known/oauth-authorization-server' ) ) {
				self::sendJson( self::serverMetadata() );
			}
		}
	}

	/** @param array<string, mixed> $body */
	private static function sendJson( array $body ): never {
		status_header( 200 );
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Access-Control-Allow-Origin: *' );
		header( 'Cache-Control: public, max-age=3600' );
		echo wp_json_encode( $body, JSON_UNESCAPED_SLASHES );
		exit;
	}

	// -------------------------------------------------------------------------------------------
	// REST routes
	// -------------------------------------------------------------------------------------------

	public static function routes(): void {
		$public = '__return_true';

		register_rest_route(
			self::ROUTE_NAMESPACE,
			'/oauth/register',
			[
				'methods'             => 'POST',
				'callback'            => [ self::class, 'registerClient' ],
				'permission_callback' => $public,
			]
		);
		register_rest_route(
			self::ROUTE_NAMESPACE,
			'/oauth/authorize',
			[
				'methods'             => 'GET',
				'callback'            => [ self::class, 'authorize' ],
				'permission_callback' => $public,
			]
		);
		register_rest_route(
			self::ROUTE_NAMESPACE,
			'/oauth/token',
			[
				'methods'             => 'POST',
				'callback'            => [ self::class, 'token' ],
				'permission_callback' => $public,
			]
		);
		register_rest_route(
			self::ROUTE_NAMESPACE,
			'/oauth/revoke',
			[
				'methods'             => 'POST',
				'callback'            => [ self::class, 'revokeToken' ],
				'permission_callback' => $public,
			]
		);
	}

	public static function registerClient( WP_REST_Request $request ): WP_REST_Response {
		$body = $request->get_json_params();
		$result = Clients::register( is_array( $body ) ? $body : [] );

		return is_wp_error( $result ) ? self::oauthError( $result ) : new WP_REST_Response( $result, 201 );
	}

	/**
	 * The authorization endpoint: hand the request to the consent screen in wp-admin, where
	 * WordPress signs the owner in first if needed. Nothing is checked here; the screen checks it
	 * all before showing anything.
	 */
	public static function authorize( WP_REST_Request $request ): WP_REST_Response {
		$keep = [ 'response_type', 'client_id', 'redirect_uri', 'state', 'code_challenge', 'code_challenge_method', 'resource', 'scope' ];
		$args = [ 'view' => 'authorize' ];

		foreach ( $keep as $key ) {
			$value = $request->get_param( $key );

			if ( is_string( $value ) ) {
				$args[ $key ] = rawurlencode( $value );
			}
		}

		$response = new WP_REST_Response( null, 302 );
		$response->header( 'Location', add_query_arg( $args, Screen::pageUrl() ) );

		return $response;
	}

	public static function token( WP_REST_Request $request ): WP_REST_Response {
		$grant = (string) $request->get_param( 'grant_type' );
		$clientId = (string) $request->get_param( 'client_id' );

		if ( null === Clients::get( $clientId ) ) {
			return self::oauthError( new WP_Error( 'invalid_client', __( 'Unknown client_id.', 'blicks-connect' ), [ 'status' => 401 ] ) );
		}

		$resource = $request->get_param( 'resource' );

		if ( is_string( $resource ) && ! self::isOurResource( $resource ) ) {
			return self::oauthError( new WP_Error( 'invalid_target', __( 'Tokens here are only for this site\'s Blicks Connect endpoint.', 'blicks-connect' ), [ 'status' => 400 ] ) );
		}

		$result = match ( $grant ) {
			'authorization_code' => Tokens::exchangeCode(
				(string) $request->get_param( 'code' ),
				$clientId,
				(string) $request->get_param( 'redirect_uri' ),
				(string) $request->get_param( 'code_verifier' )
			),
			'refresh_token'      => Tokens::refresh( (string) $request->get_param( 'refresh_token' ), $clientId ),
			default              => new WP_Error( 'unsupported_grant_type', __( 'Use authorization_code or refresh_token.', 'blicks-connect' ), [ 'status' => 400 ] ),
		};

		if ( is_wp_error( $result ) ) {
			return self::oauthError( $result );
		}

		$response = new WP_REST_Response( $result, 200 );
		$response->header( 'Cache-Control', 'no-store' );
		$response->header( 'Pragma', 'no-cache' );

		return $response;
	}

	public static function revokeToken( WP_REST_Request $request ): WP_REST_Response {
		Tokens::revoke( (string) $request->get_param( 'token' ) );

		return new WP_REST_Response( null, 200 );
	}

	/** Is this the MCP endpoint's address, as a client would name it? */
	public static function isOurResource( string $resource ): bool {
		return untrailingslashit( $resource ) === untrailingslashit( Server::url() );
	}

	/** An OAuth error body: `{ error, error_description }`, not WordPress's REST error shape. */
	private static function oauthError( WP_Error $error ): WP_REST_Response {
		$data = $error->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 400;

		$response = new WP_REST_Response(
			[
				'error'             => $error->get_error_code(),
				'error_description' => $error->get_error_message(),
			],
			$status
		);
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	// -------------------------------------------------------------------------------------------
	// Bearer sign-in
	// -------------------------------------------------------------------------------------------

	/**
	 * Sign a request in from its Bearer token, on the MCP endpoint only. Any other route, and a
	 * request that already has a user, is left alone.
	 *
	 * @param mixed $userId
	 * @return mixed
	 */
	public static function bearerUser( mixed $userId ): mixed {
		if ( ! empty( $userId ) || ! self::isMcpRequest() ) {
			return $userId;
		}

		$token = self::bearerToken();

		if ( '' === $token ) {
			return $userId;
		}

		$connection = Tokens::findByAccessToken( $token );

		if ( null === $connection || ! $connection->isActive( time() ) || ! get_userdata( $connection->userId ) ) {
			self::$badToken = true;

			return $userId;
		}

		self::$bearer = $connection;

		return $connection->userId;
	}

	/**
	 * Point a refused MCP request at the discovery document, as the MCP spec requires, so a client
	 * knows where to sign in.
	 *
	 * @param mixed $response
	 * @param mixed $server
	 * @param mixed $request
	 * @return mixed
	 */
	public static function challenge( mixed $response, mixed $server, mixed $request ): mixed {
		if ( ! $response instanceof \WP_HTTP_Response || ! $request instanceof WP_REST_Request || ! Server::isRoute( (string) $request->get_route() ) ) {
			return $response;
		}

		if ( 401 !== $response->get_status() && 403 !== $response->get_status() ) {
			return $response;
		}

		$metadata = home_url( '/.well-known/oauth-protected-resource' );
		$value = 'Bearer resource_metadata="' . esc_url_raw( $metadata ) . '"';

		if ( self::$badToken ) {
			$value .= ', error="invalid_token", error_description="The access token is invalid or expired"';
		}

		$response->set_status( 401 );
		$response->header( 'WWW-Authenticate', $value );

		return $response;
	}

	private static function bearerToken(): string {
		$header = '';

		foreach ( [ 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ] as $key ) {
			if ( isset( $_SERVER[ $key ] ) ) {
				$header = sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) );
				break;
			}
		}

		return 1 === preg_match( '/^Bearer\s+([A-Za-z0-9\-._~+\/]+=*)$/', $header, $match ) ? $match[1] : '';
	}

	/**
	 * Is this request for the MCP endpoint? Decided from the raw request, because WordPress asks
	 * who the user is before it has parsed the REST route.
	 */
	private static function isMcpRequest(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Routing only.
		$route = isset( $_GET['rest_route'] ) ? sanitize_text_field( wp_unslash( $_GET['rest_route'] ) ) : '';

		if ( '' === $route ) {
			$uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
			$path = (string) wp_parse_url( $uri, PHP_URL_PATH );

			// Not rest_url(): it needs $wp_rewrite, which does not exist yet when a plugin asks for
			// the current user while plugins load, and calling it then is a fatal error.
			$home = untrailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
			$rest = '/' . trim( rest_get_url_prefix(), '/' );
			$route = '';

			foreach ( [ $home . $rest, $home . '/index.php' . $rest ] as $prefix ) {
				if ( str_starts_with( $path, $prefix . '/' ) ) {
					$route = substr( $path, strlen( $prefix ) );
					break;
				}
			}

			if ( '' === $route ) {
				return false;
			}
		}

		return Server::isRoute( '/' . trim( $route, '/' ) );
	}
}
