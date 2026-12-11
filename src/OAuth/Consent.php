<?php
/**
 * The consent screen an app is sent to when it asks to connect.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\OAuth;

use BlicksConnect\Admin\Screen;
use BlicksConnect\Connections;
use BlicksConnect\Profile;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings → Blicks Connect, `view=authorize`: the OAuth authorization step.
 *
 * It lives in wp-admin so WordPress signs the owner in first. The owner sees which app is asking
 * and where it will send them back, picks the access areas exactly as for a password connection,
 * and approves or denies. Approving issues a one-use code; the connection exists only once the
 * app exchanges that code with its PKCE verifier.
 *
 * Requests with an unknown client or an unregistered redirect address are shown an error and
 * never redirected (OAuth 2.1 §4.1.2.1): the address cannot be trusted.
 */
final class Consent {

	private const CAPABILITY = 'manage_options';

	private const ACTION = 'blicks_connect_authorize';

	/** The request parameters carried from the authorization endpoint to the approval. */
	private const PARAMS = [ 'response_type', 'client_id', 'redirect_uri', 'state', 'code_challenge', 'code_challenge_method', 'resource' ];

	public static function register(): void {
		add_action( 'load-settings_page_' . Screen::SLUG, [ self::class, 'handle' ] );
	}

	/**
	 * Read and check an authorization request.
	 *
	 * @param array<string, mixed> $source $_GET or $_POST, unslashed.
	 * @return array{clientId: string, client: array<string, mixed>, redirectUri: string, state: string, challenge: string}|WP_Error
	 *         On error, data `redirect` says whether the error may be sent back to the app.
	 */
	public static function parse( array $source ): array|WP_Error {
		$get = static fn ( string $key ): string => isset( $source[ $key ] ) && is_string( $source[ $key ] ) ? $source[ $key ] : '';

		$clientId = $get( 'client_id' );
		$client = Clients::get( $clientId );

		if ( null === $client ) {
			return self::error( 'invalid_client', __( 'This app is not registered with this site. Start the connection again from the app.', 'blicks-connect' ), false );
		}

		$redirectUri = $get( 'redirect_uri' );

		if ( '' === $redirectUri || ! Rules::redirectMatches( $redirectUri, (array) $client['redirectUris'] ) ) {
			return self::error( 'invalid_request', __( 'The app asked to send you back to an address it did not register. For your safety, nothing was approved.', 'blicks-connect' ), false );
		}

		if ( 'code' !== $get( 'response_type' ) ) {
			return self::error( 'unsupported_response_type', __( 'Only response_type=code is supported.', 'blicks-connect' ) );
		}

		if ( 'S256' !== $get( 'code_challenge_method' ) || ! Rules::isChallenge( $get( 'code_challenge' ) ) ) {
			return self::error( 'invalid_request', __( 'PKCE with code_challenge_method=S256 is required.', 'blicks-connect' ) );
		}

		$resource = $get( 'resource' );

		if ( '' !== $resource && ! Endpoints::isOurResource( $resource ) ) {
			return self::error( 'invalid_target', __( 'This site can only grant access to its own Blicks Connect endpoint.', 'blicks-connect' ) );
		}

		return [
			'clientId'    => $clientId,
			'client'      => $client,
			'redirectUri' => $redirectUri,
			'state'       => $get( 'state' ),
			'challenge'   => $get( 'code_challenge' ),
		];
	}

	/** Approve or deny, posted from the consent form, before the page renders. */
	public static function handle(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only routes the request; the nonce is checked below before anything is used.
		$action = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';

		if ( self::ACTION !== $action ) {
			self::bounceBadRequest();

			return;
		}

		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Only a site administrator can connect apps.', 'blicks-connect' ), 403 );
		}

		check_admin_referer( self::ACTION );

		$posted = [];

		foreach ( self::PARAMS as $key ) {
			// Raw values: redirect addresses and state are compared and sent back exactly as the app
			// gave them; each is checked in parse() and never printed unescaped.
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$posted[ $key ] = isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : '';
		}

		$request = self::parse( $posted );

		if ( is_wp_error( $request ) ) {
			self::fail( $request, $posted );
		}

		if ( ! isset( $_POST['approve'] ) ) {
			self::sendBack(
				$request['redirectUri'],
				[
					'error' => 'access_denied',
					'state' => $request['state'],
				]
			);
		}

		$name = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		$days = isset( $_POST['days'] ) ? absint( $_POST['days'] ) : Connections::DEFAULT_DAYS;

		if ( ! in_array( $days, Screen::LIFETIMES, true ) ) {
			$days = Connections::DEFAULT_DAYS;
		}

		$code = Tokens::issueCode(
			[
				'clientId'    => $request['clientId'],
				'redirectUri' => $request['redirectUri'],
				'challenge'   => $request['challenge'],
				'userId'      => get_current_user_id(),
				'name'        => '' !== $name ? $name : (string) $request['client']['name'],
				'profile'     => Screen::profileFromPost()->toArray(),
				'days'        => $days,
			]
		);

		self::sendBack(
			$request['redirectUri'],
			[
				'code'  => $code,
				'state' => $request['state'],
			]
		);
	}

	/**
	 * On the GET that shows the screen: a request that is wrong in a way the app should hear about
	 * (no PKCE, say) goes straight back to it, before anything renders.
	 */
	private static function bounceBadRequest(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only; checked in parse().
		if ( ! isset( $_GET['view'] ) || 'authorize' !== $_GET['view'] || ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$query = [];

		foreach ( self::PARAMS as $key ) {
			$query[ $key ] = isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? wp_unslash( $_GET[ $key ] ) : '';
		}
		// phpcs:enable

		$request = self::parse( $query );

		if ( is_wp_error( $request ) ) {
			$data = $request->get_error_data();

			if ( is_array( $data ) && ! empty( $data['redirect'] ) ) {
				self::fail( $request, $query );
			}
		}
	}

	/** The consent form, or why the request was refused. */
	public static function render(): void {
		$query = [];

		foreach ( self::PARAMS as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only; checked in parse(), escaped on output.
			$query[ $key ] = isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? wp_unslash( $_GET[ $key ] ) : '';
		}

		echo '<div class="wrap"><hr class="wp-header-end"><div class="bc is-consent">';

		$request = self::parse( $query );

		if ( is_wp_error( $request ) ) {
			echo '<div class="bc-panel"><h1>' . esc_html__( 'Connect an app', 'blicks-connect' ) . '</h1></div>';
			echo '<div class="bc-alert is-error" role="alert">';
			Screen::icon( 'error' );
			echo '<p>' . esc_html( $request->get_error_message() ) . '</p></div>';
			printf( '<p><a class="bc-btn" href="%s">%s</a></p></div></div>', esc_url( Screen::pageUrl() ), esc_html__( 'Back to connections', 'blicks-connect' ) );

			return;
		}

		$appName = (string) $request['client']['name'];
		$host = (string) wp_parse_url( $request['redirectUri'], PHP_URL_HOST );
		$scheme = (string) wp_parse_url( $request['redirectUri'], PHP_URL_SCHEME );
		$where = '' !== $host ? $host : $scheme . ':';
		$user = wp_get_current_user();
		$initial = function_exists( 'mb_substr' ) ? mb_substr( $appName, 0, 1 ) : substr( $appName, 0, 1 );

		echo '<div class="bc-stack">';
		echo '<div class="bc-panel"><div class="bc-who">';
		printf( '<div class="bc-tile" aria-hidden="true">%s</div><div>', esc_html( strtoupper( $initial ) ) );
		/* translators: %s: the name the app gives itself. */
		echo '<h1>' . esc_html( sprintf( __( '%s wants to connect', 'blicks-connect' ), $appName ) ) . '</h1>';
		printf(
			/* translators: %s: the WordPress account the app will act as. */
			'<p>' . esc_html__( 'It will act as %s on this site.', 'blicks-connect' ) . '</p>',
			'<strong>' . esc_html( $user->display_name ) . '</strong>'
		);
		echo '</div></div><ul class="bc-facts"><li>';
		Screen::icon( 'back' );
		printf(
			/* translators: %s: where the app sends the user back to, a host name or app scheme. */
			'<span>' . esc_html__( 'After you decide, you will be sent back to %s.', 'blicks-connect' ) . '</span>',
			'<code>' . esc_html( $where ) . '</code>'
		);
		echo '</li><li>';
		Screen::icon( 'info' );
		echo '<span>' . esc_html__( 'The name is what the app calls itself; anyone can choose any name. Approve only if you just started this from an app you trust.', 'blicks-connect' ) . '</span>';
		echo '</li></ul></div>';

		printf( '<form method="post" action="%s" class="bc-stack">', esc_url( Screen::pageUrl( [ 'view' => 'authorize' ] ) ) );
		printf( '<input type="hidden" name="action" value="%s">', esc_attr( self::ACTION ) );
		wp_nonce_field( self::ACTION );

		foreach ( self::PARAMS as $key ) {
			printf( '<input type="hidden" name="%s" value="%s">', esc_attr( $key ), esc_attr( $query[ $key ] ) );
		}

		Screen::renderAreas( Profile::none() );

		echo '<div class="bc-panel"><h2>' . esc_html__( 'Connection', 'blicks-connect' ) . '</h2>';
		printf(
			'<div class="bc-row"><label class="bc-label" for="bc-name">%s<span class="bc-help">%s</span></label><div><input type="text" id="bc-name" name="name" required value="%s"></div></div>',
			esc_html__( 'Name', 'blicks-connect' ),
			esc_html__( 'How it is listed under Blicks Connect.', 'blicks-connect' ),
			esc_attr( $appName )
		);
		Screen::renderLifetime();
		echo '</div>';

		echo '<div class="bc-actions">';
		printf( '<button type="submit" name="approve" value="1" class="bc-btn is-primary">%s</button>', esc_html__( 'Approve', 'blicks-connect' ) );
		printf( '<button type="submit" name="deny" value="1" class="bc-btn">%s</button>', esc_html__( 'Deny', 'blicks-connect' ) );
		echo '</div></form></div></div></div>';
	}

	/**
	 * Send the owner back to the app with the result. `iss` names this site, so an app talking to
	 * several servers can tell which one answered (RFC 9207).
	 *
	 * @param array<string, string> $args
	 */
	private static function sendBack( string $redirectUri, array $args ): never {
		$args['iss'] = Endpoints::issuer();
		$args = array_filter( $args, static fn ( string $value ): bool => '' !== $value );
		$location = $redirectUri . ( str_contains( $redirectUri, '?' ) ? '&' : '?' ) . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );

		// Not wp_safe_redirect(): the app's address is on another host, or an app scheme. It was
		// checked against the addresses the app registered in parse().
		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		header( 'Location: ' . $location, true, 302 );
		exit;
	}

	/**
	 * A refused approval: back to the app when its address is trusted, otherwise an error page.
	 *
	 * @param array<string, string> $posted
	 */
	private static function fail( WP_Error $error, array $posted ): never {
		$data = $error->get_error_data();

		if ( is_array( $data ) && ! empty( $data['redirect'] ) ) {
			self::sendBack(
				$posted['redirect_uri'],
				[
					'error'             => $error->get_error_code(),
					'error_description' => $error->get_error_message(),
					'state'             => $posted['state'],
				]
			);
		}

		wp_die( esc_html( $error->get_error_message() ), esc_html__( 'Connect an app', 'blicks-connect' ), [ 'response' => 400 ] );
	}

	private static function error( string $code, string $message, bool $redirect = true ): WP_Error {
		return new WP_Error( $code, $message, [ 'redirect' => $redirect ] );
	}
}
