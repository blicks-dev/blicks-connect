<?php
/**
 * Keep the plugin's own routes reachable on a site whose REST API is closed to visitors.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Security, maintenance and "coming soon" plugins often close the REST API to logged-out visitors
 * through `rest_authentication_errors`. An app signs in to Blicks Connect logged out, with its own
 * credential, so such a block stops every connection before the plugin can check it.
 *
 * The site owner installed Blicks Connect to let an app in, so the block is lifted for the
 * plugin's own routes only, which check every request themselves: the MCP endpoint takes only an
 * active connection, and the sign-in routes need no account. The rest of the REST API stays
 * closed. A failed credential is never lifted: a wrong or revoked password, a refused connection
 * or a bad cookie nonce still fails the request.
 */
final class OpenRoutes {

	public const NAMESPACE_PREFIX = '/blicks-connect/';

	public static function register(): void {
		add_filter( 'rest_authentication_errors', [ self::class, 'filter' ], PHP_INT_MAX );
	}

	/**
	 * @param mixed $result What earlier filters decided: null, true, or a WP_Error.
	 * @return mixed
	 */
	public static function filter( mixed $result ): mixed {
		$route = isset( $GLOBALS['wp']->query_vars['rest_route'] ) ? (string) $GLOBALS['wp']->query_vars['rest_route'] : '';
		$status = $GLOBALS['wp_rest_application_password_status'] ?? null;

		return self::decide( $result, $route, $status instanceof \WP_Error );
	}

	/**
	 * Lift another plugin's block for one of this plugin's routes; leave everything else alone.
	 *
	 * @param mixed  $result           What earlier filters decided.
	 * @param string $route            The REST route asked for.
	 * @param bool   $credentialFailed Did an application password sign-in fail on this request?
	 * @return mixed
	 */
	public static function decide( mixed $result, string $route, bool $credentialFailed ): mixed {
		if ( ! $result instanceof \WP_Error || $credentialFailed ) {
			return $result;
		}

		if ( ! str_starts_with( '/' . ltrim( $route, '/' ), self::NAMESPACE_PREFIX ) ) {
			return $result;
		}

		$code = (string) $result->get_error_code();

		if ( 'rest_cookie_invalid_nonce' === $code || str_starts_with( $code, 'blicks_connect_' ) ) {
			return $result;
		}

		return null;
	}
}
