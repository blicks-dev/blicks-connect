<?php
/**
 * Which connection is making this request, and whether it may.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect;

use BlicksConnect\Mcp\Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The checks that make a connection's profile binding.
 *
 * A connection password is an ordinary WordPress application password, and WordPress accepts one
 * on every REST route and on XML-RPC. Left at that, a connection could skip its profile by posting
 * straight to `/wp/v2/posts`. Two fences close that: {@see self::limitSignIn()} refuses the sign-in
 * itself outside the MCP endpoint, or when the connection is paused, expired or gone, and
 * {@see self::limitRoutes()} refuses every REST route but the endpoint's. The approach is the one
 * Blicks uses for its own agent passwords.
 *
 * Other application passwords on the account are untouched: only the plugin's own, by `app_id`.
 */
final class Gate {

	/** Depth of internal REST calls made by an ability, which the route fence lets through. */
	private static int $internal = 0;

	/**
	 * Run a core REST request from inside an ability. The request runs as the connection's account,
	 * with core's own capability checks; only the fence that keeps a connection on the MCP route is
	 * lifted, and only for this call. The ability has already checked the connection's area.
	 */
	public static function internal( \WP_REST_Request $request ): \WP_REST_Response {
		++self::$internal;

		try {
			return rest_do_request( $request );
		} finally {
			--self::$internal;
		}
	}

	public static function register(): void {
		add_action( 'wp_authenticate_application_password_errors', [ self::class, 'limitSignIn' ], 10, 3 );
		add_filter( 'rest_pre_dispatch', [ self::class, 'limitRoutes' ], PHP_INT_MAX, 3 );
	}

	/**
	 * The connection behind the current request, or null when it was not made with one of the
	 * plugin's passwords. Paused and expired connections are returned too; callers check
	 * {@see Connection::isActive()}.
	 */
	public static function current(): ?Connection {
		$bearer = OAuth\Endpoints::bearerConnection();

		if ( null !== $bearer ) {
			return get_current_user_id() === $bearer->userId ? $bearer : null;
		}

		if ( ! function_exists( 'rest_get_authenticated_app_password' ) ) {
			return null;
		}

		$uuid = rest_get_authenticated_app_password();
		$userId = get_current_user_id();

		if ( ! is_string( $uuid ) || '' === $uuid || $userId <= 0 ) {
			return null;
		}

		return Connections::findByPassword( $userId, $uuid );
	}

	/** The current connection, only when it may be used right now. */
	public static function active(): ?Connection {
		$connection = self::current();

		return null !== $connection && $connection->isActive( time() ) ? $connection : null;
	}

	/**
	 * May the endpoint be used at all? Only by an active connection: a browser session or another
	 * application password has no profile, so it gets no tools.
	 */
	public static function mayUseEndpoint(): bool {
		return is_user_logged_in() && null !== self::active();
	}

	/**
	 * Refuse a connection's sign-in outside the MCP endpoint, and refuse it everywhere while the
	 * connection is paused, expired or deleted.
	 *
	 * An action, not a filter: WordPress hands over its error collector and fails the sign-in if
	 * anything was added to it.
	 *
	 * @param mixed $error WordPress's error collector for this sign-in.
	 * @param mixed $user
	 * @param mixed $item  The application password record being used.
	 */
	public static function limitSignIn( mixed $error, mixed $user, mixed $item ): void {
		if ( ! $error instanceof \WP_Error || ! is_array( $item ) || ! Connections::isOurItem( $item ) ) {
			return;
		}

		$userId = $user instanceof \WP_User ? $user->ID : 0;
		$connection = Connections::findByPassword( $userId, (string) ( $item['uuid'] ?? '' ) );

		if ( null === $connection ) {
			$error->add( 'blicks_connect_gone', __( 'This connection no longer exists.', 'blicks-connect' ), [ 'status' => 401 ] );
		} elseif ( $connection->paused ) {
			$error->add( 'blicks_connect_paused', __( 'This connection is paused by the site owner.', 'blicks-connect' ), [ 'status' => 401 ] );
		} elseif ( $connection->isExpired( time() ) ) {
			$error->add( 'blicks_connect_expired', __( 'This connection has expired. Ask the site owner for a new one.', 'blicks-connect' ), [ 'status' => 401 ] );
		} elseif ( ! self::isEndpointRequest() ) {
			// Refused at sign-in, not only at dispatch: any API another plugin opens to
			// application passwords (a GraphQL endpoint, say) never passes `rest_pre_dispatch`.
			$error->add( 'blicks_connect_only', __( 'This password works only for the Blicks Connect MCP endpoint.', 'blicks-connect' ), [ 'status' => 401 ] );
		}
	}

	/**
	 * Refuse every REST route but the endpoint to a request signed in with a connection password.
	 * Last, and whatever `$result` already holds: an earlier filter (a REST cache, say) may have
	 * answered the request already, and that answer must not reach a connection either.
	 *
	 * @param mixed $result
	 * @param mixed $server
	 * @param mixed $request
	 * @return mixed
	 */
	public static function limitRoutes( mixed $result, mixed $server, mixed $request ): mixed {
		if ( self::$internal > 0 || ! $request instanceof \WP_REST_Request || null === self::current() ) {
			return $result;
		}

		if ( Server::isRoute( (string) $request->get_route() ) ) {
			return $result;
		}

		return new \WP_Error( 'blicks_connect_only', __( 'This password works only for the Blicks Connect MCP endpoint.', 'blicks-connect' ), [ 'status' => 403 ] );
	}

	/** Is this a REST request for the endpoint? Decided from the route WordPress parsed. */
	private static function isEndpointRequest(): bool {
		if ( ! defined( 'REST_REQUEST' ) || ! REST_REQUEST || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return false;
		}

		$wp = $GLOBALS['wp'] ?? null;
		$route = is_object( $wp ) && isset( $wp->query_vars['rest_route'] ) ? (string) $wp->query_vars['rest_route'] : '';

		return Server::isRoute( '/' . trim( $route, '/' ) );
	}
}
