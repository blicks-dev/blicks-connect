<?php
/**
 * Settings → Blicks Connect.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\Admin;

use BlicksConnect\Areas;
use BlicksConnect\Audit;
use BlicksConnect\Connection;
use BlicksConnect\Connections;
use BlicksConnect\Mcp\Server;
use BlicksConnect\Profile;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The owner's screen: connections, their access areas, and what they did.
 *
 * Plain server-rendered forms posting to `admin-post.php`, each with its own nonce and the
 * `manage_options` capability. Nothing here is reachable over REST, so no connection, however
 * much it is allowed, can create, widen or un-pause a connection.
 */
final class Screen {

	public const SLUG = 'blicks-connect';
	private const CAPABILITY = 'manage_options';
	private const ACTIONS = [ 'update', 'pause', 'resume', 'revoke' ];

	/** Lifetimes offered for a new connection, in days; 0 is no expiry. */
	public const LIFETIMES = [ 7, 30, 90, 365, 0 ];

	/**
	 * The connection just created in this request, with its password, so the page can show the
	 * password once. It is never stored: creating posts back to this page and the answer is
	 * rendered in the same response.
	 *
	 * @var array{password: string, username: string, name: string}|null
	 */
	private static ?array $created = null;

	public static function register(): void {
		add_action( 'admin_menu', [ self::class, 'menu' ] );
		add_action( 'load-settings_page_' . self::SLUG, [ self::class, 'handleCreate' ] );
		add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue' ] );

		foreach ( self::ACTIONS as $action ) {
			add_action( 'admin_post_blicks_connect_' . $action, [ self::class, 'handle' ] );
		}
	}

	public static function menu(): void {
		add_options_page(
			__( 'Blicks Connect', 'blicks-connect' ),
			__( 'Blicks Connect', 'blicks-connect' ),
			self::CAPABILITY,
			self::SLUG,
			[ self::class, 'render' ]
		);
	}

	/** @param array<string, string> $args */
	public static function pageUrl( array $args = [] ): string {
		return self::url( $args );
	}

	private static function url( array $args = [] ): string {
		return add_query_arg( array_merge( [ 'page' => self::SLUG ], $args ), admin_url( 'options-general.php' ) );
	}

	// -------------------------------------------------------------------------------------------
	// Actions
	// -------------------------------------------------------------------------------------------

	public static function handle(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to manage connections.', 'blicks-connect' ), 403 );
		}

		$action = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';
		$action = str_replace( 'blicks_connect_', '', $action );

		if ( ! in_array( $action, self::ACTIONS, true ) ) {
			wp_die( esc_html__( 'Unknown action.', 'blicks-connect' ), 400 );
		}

		check_admin_referer( 'blicks_connect_' . $action );

		$id = isset( $_POST['connection'] ) ? sanitize_text_field( wp_unslash( $_POST['connection'] ) ) : '';
		$notice = match ( $action ) {
			'update' => self::update( $id ),
			'pause'  => self::setPaused( $id, true ),
			'resume' => self::setPaused( $id, false ),
			'revoke' => Connections::revoke( $id ) ? 'revoked' : 'missing',
		};

		wp_safe_redirect( self::url( [ 'notice' => $notice ] ) );
		exit;
	}

	/** Create a connection posted from the form on this page, before the page renders. */
	public static function handleCreate(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked below before anything is read.
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only routes the request; the nonce is checked below before anything is used.
		$action = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';

		if ( 'post' !== $method || 'blicks_connect_create' !== $action ) {
			return;
		}

		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to manage connections.', 'blicks-connect' ), 403 );
		}

		check_admin_referer( 'blicks_connect_create' );

		$name = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		$userId = isset( $_POST['user'] ) ? absint( $_POST['user'] ) : get_current_user_id();
		$days = isset( $_POST['days'] ) ? absint( $_POST['days'] ) : Connections::DEFAULT_DAYS;

		if ( ! in_array( $days, self::LIFETIMES, true ) ) {
			$days = Connections::DEFAULT_DAYS;
		}

		if ( ! get_userdata( $userId ) || ( get_current_user_id() !== $userId && ! current_user_can( 'edit_user', $userId ) ) ) {
			wp_safe_redirect( self::url( [ 'notice' => 'user' ] ) );
			exit;
		}

		$result = Connections::create( $userId, $name, self::profileFromPost(), $days );

		if ( is_wp_error( $result ) ) {
			set_transient( self::errorKey(), $result->get_error_message(), MINUTE_IN_SECONDS );
			wp_safe_redirect( self::url( [ 'notice' => 'error' ] ) );
			exit;
		}

		self::$created = [
			'password' => $result['password'],
			'username' => (string) get_userdata( $userId )->user_login,
			'name'     => $result['connection']->name,
		];
	}

	private static function update( string $id ): string {
		$connection = Connections::get( $id );

		if ( null === $connection ) {
			return 'missing';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in handle().
		$name = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : $connection->name;

		Connections::save( $connection->with( profile: self::profileFromPost(), name: '' !== $name ? $name : $connection->name ) );

		return 'updated';
	}

	private static function setPaused( string $id, bool $paused ): string {
		$connection = Connections::get( $id );

		if ( null === $connection ) {
			return 'missing';
		}

		Connections::save( $connection->with( paused: $paused ) );

		return $paused ? 'paused' : 'resumed';
	}

	public static function profileFromPost(): Profile {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in handle().
		$levels = isset( $_POST['levels'] ) && is_array( $_POST['levels'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['levels'] ) ) : [];
		$types = isset( $_POST['postTypes'] ) && is_array( $_POST['postTypes'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['postTypes'] ) ) : [];
		$ids = isset( $_POST['postIds'] ) ? sanitize_text_field( wp_unslash( $_POST['postIds'] ) ) : '';
		// phpcs:enable

		return Profile::fromArray(
			[
				'levels'    => $levels,
				'postTypes' => array_values( array_intersect( $types, array_keys( self::postTypes() ) ) ),
				'postIds'   => array_map( 'intval', (array) preg_split( '/[\s,]+/', $ids, -1, PREG_SPLIT_NO_EMPTY ) ),
			]
		);
	}

	private static function errorKey(): string {
		return 'blicks_connect_error_' . get_current_user_id();
	}

	/** @return array<string, string> Post types a connection's content area can cover: slug => label. */
	public static function postTypes(): array {
		$types = [];

		foreach ( get_post_types( [ 'show_in_rest' => true ], 'objects' ) as $type ) {
			if ( 'attachment' === $type->name || str_starts_with( $type->name, 'wp_' ) || ! $type->show_ui ) {
				continue;
			}

			$types[ $type->name ] = (string) $type->labels->name;
		}

		return $types;
	}

	// -------------------------------------------------------------------------------------------
	// Views
	// -------------------------------------------------------------------------------------------

	/** Icons the screen draws, as SVG path data on a 24px grid. Fixed markup, never input. */
	private const ICONS = [
		'plus'    => '<path d="M12 5v14M5 12h14"/>',
		'copy'    => '<rect x="8" y="8" width="12" height="12" rx="2"/><path d="M16 8V6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h2"/>',
		'check'   => '<circle cx="12" cy="12" r="9"/><path d="m8 12 3 3 5-6"/>',
		'warning' => '<path d="M12 3 2 20h20L12 3z"/><path d="M12 10v4M12 17v.5"/>',
		'error'   => '<circle cx="12" cy="12" r="9"/><path d="M12 7.5v5.5M12 16v.5"/>',
		'info'    => '<circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8v.5"/>',
		'back'    => '<path d="M9 6 3 12l6 6M3 12h13a5 5 0 0 1 5 5v1"/>',
		'link'    => '<path d="M10 14a4 4 0 0 0 5.66 0l3-3a4 4 0 0 0-5.66-5.66l-1 1"/><path d="M14 10a4 4 0 0 0-5.66 0l-3 3a4 4 0 0 0 5.66 5.66l1-1"/>',
	];

	/** Print one of {@see self::ICONS}, hidden from assistive technology. */
	public static function icon( string $name ): void {
		if ( ! isset( self::ICONS[ $name ] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup from a class constant.
		echo '<svg class="bc-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false">' . self::ICONS[ $name ] . '</svg>';
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only view switches.
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		$id = isset( $_GET['connection'] ) ? sanitize_text_field( wp_unslash( $_GET['connection'] ) ) : '';
		$notice = isset( $_GET['notice'] ) ? sanitize_key( wp_unslash( $_GET['notice'] ) ) : '';
		$log = isset( $_GET['log'] ) ? sanitize_text_field( wp_unslash( $_GET['log'] ) ) : '';
		// phpcs:enable

		if ( 'authorize' === $view ) {
			\BlicksConnect\OAuth\Consent::render();

			return;
		}

		$editing = 'edit' === $view ? Connections::get( $id ) : null;

		echo '<div class="wrap">';
		// WordPress places other plugins' notices after this line; the screen's own follow it.
		echo '<hr class="wp-header-end">';
		echo '<div class="bc">';

		if ( null !== self::$created ) {
			self::renderSecret( self::$created );
		} elseif ( 'new' === $view ) {
			self::renderForm( null, $notice );
		} elseif ( null !== $editing ) {
			self::renderForm( $editing, $notice );
		} else {
			self::renderList( $notice, $log );
		}

		echo '</div></div>';
	}

	/** The page head: an optional trail back to the list, the title, one sentence, one action. */
	private static function renderHead( string $title, string $lead, bool $trail = false, string $action = '' ): void {
		echo '<div class="bc-head"><div>';

		if ( $trail ) {
			printf(
				'<div class="bc-crumb"><a href="%s">%s</a> / %s</div>',
				esc_url( self::url() ),
				esc_html__( 'Blicks Connect', 'blicks-connect' ),
				esc_html( $title )
			);
		}

		echo '<h1>' . esc_html( $title ) . '</h1>';
		echo '<p>' . esc_html( $lead ) . '</p>';
		echo '</div>';

		if ( '' !== $action ) {
			printf( '<a class="bc-btn is-primary" href="%s">', esc_url( self::url( [ 'view' => 'new' ] ) ) );
			self::icon( 'plus' );
			echo esc_html( $action ) . '</a>';
		}

		echo '</div>';

		if ( ! Server::available() ) {
			self::alert( 'error', __( 'The MCP endpoint cannot start: this site needs WordPress 6.9 or later, which includes the Abilities API.', 'blicks-connect' ) );
		}
	}

	/**
	 * A message in the screen's own style.
	 *
	 * @param string $type `success`, `warn`, `error` or `info`.
	 */
	private static function alert( string $type, string $message, string $title = '' ): void {
		$icon = [
			'success' => 'check',
			'warn'    => 'warning',
			'error'   => 'error',
		][ $type ] ?? 'info';

		printf( '<div class="bc-alert is-%s" role="%s">', esc_attr( $type ), 'error' === $type ? 'alert' : 'status' );
		self::icon( $icon );
		echo '<p>';

		if ( '' !== $title ) {
			echo '<strong>' . esc_html( $title ) . '</strong>';
		}

		echo esc_html( $message ) . '</p></div>';
	}

	private static function renderNotice( string $notice ): void {
		$messages = [
			'updated' => [ 'success', __( 'Connection updated. The new access areas apply from its next call.', 'blicks-connect' ) ],
			'paused'  => [ 'success', __( 'Connection paused. It cannot sign in until you resume it.', 'blicks-connect' ) ],
			'resumed' => [ 'success', __( 'Connection resumed.', 'blicks-connect' ) ],
			'revoked' => [ 'success', __( 'Connection revoked and its password deleted.', 'blicks-connect' ) ],
			'missing' => [ 'error', __( 'That connection no longer exists.', 'blicks-connect' ) ],
			'user'    => [ 'error', __( 'You cannot create a connection for that account.', 'blicks-connect' ) ],
		];

		if ( 'error' === $notice ) {
			$message = (string) get_transient( self::errorKey() );
			delete_transient( self::errorKey() );
			$messages['error'] = [ 'error', '' !== $message ? $message : __( 'The connection could not be created.', 'blicks-connect' ) ];
		}

		if ( isset( $messages[ $notice ] ) ) {
			self::alert( ...$messages[ $notice ] );
		}
	}

	/**
	 * A button that copies the text of the element `$target` names. Hidden until the script runs,
	 * since it does nothing without it.
	 */
	private static function copyButton( string $target, string $label ): void {
		printf( '<button type="button" class="bc-btn is-small" data-bc-copy="%s" hidden>', esc_attr( $target ) );
		self::icon( 'copy' );
		printf(
			'<span class="bc-copy-label">%s</span><span class="screen-reader-text"> %s</span></button>',
			esc_html__( 'Copy', 'blicks-connect' ),
			esc_html( $label )
		);
	}

	/** @param array{password: string, username: string, name: string} $secret */
	private static function renderSecret( array $secret ): void {
		$config = wp_json_encode(
			[
				'mcpServers' => [
					self::serverKey() => [
						'type'    => 'http',
						'url'     => Server::url(),
						'headers' => [
							'Authorization' => 'Basic ' . base64_encode( $secret['username'] . ':' . str_replace( ' ', '', $secret['password'] ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic auth header, not obfuscation.
						],
					],
				],
			],
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
		);

		self::renderHead(
			/* translators: %s: the connection's name. */
			sprintf( __( '%s is connected', 'blicks-connect' ), $secret['name'] ),
			__( 'Paste these details into the app now.', 'blicks-connect' ),
			true
		);

		echo '<div class="bc-stack">';
		self::alert(
			'warn',
			__( 'It is not stored in a form anyone can read back. If you lose it, revoke this connection and add a new one.', 'blicks-connect' ),
			__( 'The password is shown only this once.', 'blicks-connect' )
		);

		$rows = [
			'bc-secret-endpoint' => [ __( 'Endpoint', 'blicks-connect' ), Server::url(), '' ],
			'bc-secret-username' => [ __( 'Username', 'blicks-connect' ), $secret['username'], '' ],
			'bc-secret-password' => [ __( 'Password', 'blicks-connect' ), $secret['password'], ' is-secret' ],
		];

		echo '<div class="bc-panel"><dl class="bc-creds">';

		foreach ( $rows as $key => [ $label, $value, $class ] ) {
			echo '<div class="bc-cred">';
			printf( '<dt>%s</dt><dd id="%s"%s>%s</dd><dd>', esc_html( $label ), esc_attr( $key ), '' !== $class ? ' class="' . esc_attr( trim( $class ) ) . '"' : '', esc_html( $value ) );
			self::copyButton( $key, $label );
			echo '</dd></div>';
		}

		echo '</dl></div>';

		echo '<div class="bc-code"><div class="bc-code-head"><span>' . esc_html__( 'MCP client config · JSON', 'blicks-connect' ) . '</span>';
		self::copyButton( 'bc-secret-config', __( 'MCP client config', 'blicks-connect' ) );
		echo '</div>';
		printf( '<pre id="bc-secret-config" tabindex="0" aria-label="%s">%s</pre></div>', esc_attr__( 'MCP client config', 'blicks-connect' ), esc_html( (string) $config ) );

		printf( '<div class="bc-actions"><a class="bc-btn is-primary" href="%s">%s</a></div>', esc_url( self::url() ), esc_html__( 'I have copied them', 'blicks-connect' ) );
		echo '</div>';
	}

	/** The key the site goes under in an MCP client's config: the site's name as a slug. */
	private static function serverKey(): string {
		$key = sanitize_title( (string) get_bloginfo( 'name' ) );

		return '' !== $key ? $key : 'site';
	}

	private static function renderList( string $notice, string $log ): void {
		$connections = Connections::all();
		$now = time();

		self::renderHead(
			__( 'Blicks Connect', 'blicks-connect' ),
			__( 'Let an AI app work on this site through MCP. Each connection reaches only the areas you choose, and you can pause or revoke it at any time.', 'blicks-connect' ),
			false,
			__( 'Add connection', 'blicks-connect' )
		);
		self::renderNotice( $notice );

		echo '<div class="bc-endpoint"><strong>' . esc_html__( 'Endpoint', 'blicks-connect' ) . '</strong>';
		echo '<code id="bc-endpoint">' . esc_html( Server::url() ) . '</code>';
		self::copyButton( 'bc-endpoint', __( 'Endpoint', 'blicks-connect' ) );
		echo '</div>';

		if ( [] === $connections ) {
			echo '<div class="bc-empty"><p>' . esc_html__( 'No connections yet. A connection lets one AI app use this site through MCP, limited to the areas you choose.', 'blicks-connect' ) . '</p>';
			printf( '<a class="bc-btn is-primary" href="%s">', esc_url( self::url( [ 'view' => 'new' ] ) ) );
			self::icon( 'plus' );
			echo esc_html__( 'Add connection', 'blicks-connect' ) . '</a></div>';
		} else {
			printf( '<ul class="bc-conns" aria-label="%s">', esc_attr__( 'Connections', 'blicks-connect' ) );

			foreach ( $connections as $connection ) {
				self::renderConnection( $connection, $now );
			}

			echo '</ul>';
		}

		self::renderLog( $connections, isset( $connections[ $log ] ) ? $log : '', $now );
	}

	private static function renderConnection( Connection $connection, int $now ): void {
		$user = get_userdata( $connection->userId );
		$active = $connection->isActive( $now );
		$editUrl = self::url(
			[
				'view'       => 'edit',
				'connection' => $connection->id,
			]
		);

		[ $tone, $status ] = self::status( $connection, $now );

		$meta = [
			/* translators: %s: a WordPress username. */
			sprintf( __( 'As %s', 'blicks-connect' ), $user ? $user->user_login : '—' ),
			'oauth' === $connection->kind ? __( 'Signed in with OAuth', 'blicks-connect' ) : __( 'Password', 'blicks-connect' ),
			self::expiry( $connection, $now ),
			$connection->lastUsed > 0
				/* translators: %s: how long ago, e.g. "4 mins". */
				? sprintf( __( 'Used %s ago', 'blicks-connect' ), human_time_diff( $connection->lastUsed, $now ) )
				: __( 'Never used', 'blicks-connect' ),
		];

		printf( '<li class="bc-conn%s">', $active ? '' : ' is-inactive' );

		echo '<div class="bc-conn-name">';
		printf( '<a href="%s">%s</a>', esc_url( $editUrl ), esc_html( $connection->name ) );
		printf( '<span class="bc-badge has-dot is-%s">%s</span>', esc_attr( $tone ), esc_html( $status ) );
		echo '<div class="bc-conn-meta">' . esc_html( implode( ' · ', $meta ) ) . '</div>';
		echo '</div>';

		printf( '<ul class="bc-chips" aria-label="%s">', esc_attr__( 'Access', 'blicks-connect' ) );

		$any = false;

		foreach ( Areas::all() as $slug => $area ) {
			$level = $connection->profile->level( $slug );

			if ( Areas::OFF === $level ) {
				continue;
			}

			$any = true;
			printf(
				'<li%s>%s <strong>%s</strong></li>',
				'live' === $level ? ' class="is-live"' : '',
				esc_html( $area['label'] ),
				esc_html( Areas::levelLabel( $level ) )
			);
		}

		if ( ! $any ) {
			echo '<li>' . esc_html__( 'Site info only', 'blicks-connect' ) . '</li>';
		}

		echo '</ul>';

		echo '<div class="bc-conn-actions">';
		printf(
			'<a class="bc-btn is-small is-ghost" href="%s">%s<span class="screen-reader-text"> %s</span></a>',
			esc_url( $editUrl ),
			esc_html__( 'Edit', 'blicks-connect' ),
			esc_html( $connection->name )
		);

		if ( ! $connection->isExpired( $now ) ) {
			self::actionButton( $connection->paused ? 'resume' : 'pause', $connection, $connection->paused ? __( 'Resume', 'blicks-connect' ) : __( 'Pause', 'blicks-connect' ) );
		}

		self::actionButton( 'revoke', $connection, __( 'Revoke', 'blicks-connect' ), __( 'Revoke this connection? The app loses access at once and its password is deleted.', 'blicks-connect' ) );
		echo '</div></li>';
	}

	/** @param array<string, Connection> $connections */
	private static function renderLog( array $connections, string $only, int $now ): void {
		$rows = Audit::recent( 50, $only );

		echo '<div class="bc-section-head"><h2 id="bc-activity">' . esc_html__( 'Recent activity', 'blicks-connect' ) . '</h2>';

		if ( count( $connections ) > 1 || '' !== $only ) {
			printf( '<form class="bc-filter" method="get" action="%s">', esc_url( admin_url( 'options-general.php' ) ) );
			printf( '<input type="hidden" name="page" value="%s">', esc_attr( self::SLUG ) );
			echo '<label for="bc-log">' . esc_html__( 'Show', 'blicks-connect' ) . '</label><select id="bc-log" name="log">';
			echo '<option value="">' . esc_html__( 'All connections', 'blicks-connect' ) . '</option>';

			foreach ( $connections as $connection ) {
				printf( '<option value="%s"%s>%s</option>', esc_attr( $connection->id ), selected( $only, $connection->id, false ), esc_html( $connection->name ) );
			}

			echo '</select><button type="submit" class="bc-btn is-small">' . esc_html__( 'Filter', 'blicks-connect' ) . '</button></form>';
		}

		echo '</div>';

		if ( [] === $rows ) {
			echo '<div class="bc-empty"><p>' . esc_html(
				'' !== $only
					? __( 'This connection has made no calls yet.', 'blicks-connect' )
					: __( 'Nothing yet. Every call a connection makes is listed here, allowed or refused, for 90 days.', 'blicks-connect' )
			) . '</p></div>';

			return;
		}

		$outcomes = [
			'ok'     => [ 'success', __( 'Allowed', 'blicks-connect' ) ],
			'denied' => [ 'error', __( 'Refused', 'blicks-connect' ) ],
			'error'  => [ 'warn', __( 'Error', 'blicks-connect' ) ],
		];

		echo '<div class="bc-table-wrap"><table class="bc-table" aria-labelledby="bc-activity"><thead><tr>';

		foreach ( [ __( 'When', 'blicks-connect' ), __( 'Connection', 'blicks-connect' ), __( 'Ability', 'blicks-connect' ), __( 'Result', 'blicks-connect' ), __( 'Detail', 'blicks-connect' ), __( 'Time', 'blicks-connect' ) ] as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}

		echo '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			$name = isset( $connections[ $row['connection_id'] ] ) ? $connections[ $row['connection_id'] ]->name : __( '(removed)', 'blicks-connect' );
			$at = strtotime( $row['created'] . ' UTC' );
			[ $tone, $label ] = $outcomes[ $row['outcome'] ] ?? [ '', $row['outcome'] ];

			echo '<tr>';
			printf(
				'<td class="bc-when"><time datetime="%s" title="%s">%s</time></td>',
				esc_attr( false !== $at ? gmdate( 'c', $at ) : '' ),
				esc_attr( $row['created'] . ' UTC' ),
				/* translators: %s: how long ago, e.g. "4 mins". */
				esc_html( false !== $at ? sprintf( __( '%s ago', 'blicks-connect' ), human_time_diff( $at, $now ) ) : $row['created'] )
			);
			echo '<td>' . esc_html( $name ) . '</td>';
			echo '<td class="bc-ability"><code>' . esc_html( $row['ability'] ) . '</code></td>';
			printf( '<td><span class="bc-badge%s">%s</span></td>', '' !== $tone ? ' is-' . esc_attr( $tone ) : '', esc_html( $label ) );
			echo '<td class="bc-detail">' . esc_html( $row['detail'] ) . '</td>';
			echo '<td class="bc-num">' . esc_html( $row['duration_ms'] . ' ms' ) . '</td>';
			echo '</tr>';
		}

		echo '</tbody></table></div>';
	}

	/** The screen's stylesheet and script, from the plugin's own files. */
	public static function enqueue( string $hook ): void {
		if ( 'settings_page_' . self::SLUG !== $hook ) {
			return;
		}

		wp_enqueue_style( 'blicks-connect-admin', plugins_url( 'resources/admin.css', BLICKS_CONNECT_FILE ), [], BLICKS_CONNECT_VERSION );
		wp_enqueue_script( 'blicks-connect-admin', plugins_url( 'resources/admin.js', BLICKS_CONNECT_FILE ), [ 'wp-a11y' ], BLICKS_CONNECT_VERSION, true );
		wp_localize_script(
			'blicks-connect-admin',
			'blicksConnectAdmin',
			[
				'copied'     => __( 'Copied', 'blicks-connect' ),
				'copyFailed' => __( 'Could not copy. Select the text and copy it yourself.', 'blicks-connect' ),
			]
		);
	}

	private static function actionButton( string $action, Connection $connection, string $label, string $confirm = '' ): void {
		printf( '<form class="bc-inline-form" method="post" action="%s">', esc_url( admin_url( 'admin-post.php' ) ) );
		printf( '<input type="hidden" name="action" value="%s">', esc_attr( 'blicks_connect_' . $action ) );
		printf( '<input type="hidden" name="connection" value="%s">', esc_attr( $connection->id ) );
		// Not wp_nonce_field(): it gives every field the id `_wpnonce`, repeated once per button.
		printf( '<input type="hidden" name="_wpnonce" value="%s">', esc_attr( wp_create_nonce( 'blicks_connect_' . $action ) ) );
		printf(
			'<button type="submit" class="bc-btn is-small is-ghost%s"%s>%s<span class="screen-reader-text"> %s</span></button>',
			'revoke' === $action ? ' is-danger' : '',
			'' !== $confirm ? ' data-bc-confirm="' . esc_attr( $confirm ) . '"' : '',
			esc_html( $label ),
			esc_html( $connection->name )
		);
		echo '</form>';
	}

	private static function renderForm( ?Connection $connection, string $notice ): void {
		$profile = null !== $connection ? $connection->profile : Profile::none();
		$action = null !== $connection ? 'update' : 'create';

		self::renderHead(
			null !== $connection ? $connection->name : __( 'Add connection', 'blicks-connect' ),
			null !== $connection
				? __( 'Change what this connection may reach. It applies from the app’s next call.', 'blicks-connect' )
				: __( 'You get a username and password for the app at the end. Start with less; you can widen it later.', 'blicks-connect' ),
			true
		);
		self::renderNotice( $notice );

		// Creating posts back to this page, so the new password is shown in the answer and never
		// stored; every other action goes through admin-post.php.
		printf( '<form method="post" action="%s">', esc_url( null !== $connection ? admin_url( 'admin-post.php' ) : self::url() ) );
		printf( '<input type="hidden" name="action" value="%s">', esc_attr( 'blicks_connect_' . $action ) );

		if ( null !== $connection ) {
			printf( '<input type="hidden" name="connection" value="%s">', esc_attr( $connection->id ) );
		}

		wp_nonce_field( 'blicks_connect_' . $action );

		echo '<div class="bc-stack"><div class="bc-panel"><h2>' . esc_html__( 'Connection', 'blicks-connect' ) . '</h2>';
		printf(
			'<div class="bc-row"><label class="bc-label" for="bc-name">%s<span class="bc-help">%s</span></label><div><input type="text" id="bc-name" name="name" required value="%s" placeholder="%s"></div></div>',
			esc_html__( 'Name', 'blicks-connect' ),
			esc_html__( 'The app this connection is for, so you can tell them apart.', 'blicks-connect' ),
			esc_attr( null !== $connection ? $connection->name : '' ),
			esc_attr__( 'Claude Desktop', 'blicks-connect' )
		);

		if ( null === $connection ) {
			printf(
				'<div class="bc-row"><label class="bc-label" for="bc-user">%s<span class="bc-help">%s</span></label><div>',
				esc_html__( 'Acts as', 'blicks-connect' ),
				esc_html__( 'It can never do more than this account. Choose the least powerful one that does the job.', 'blicks-connect' )
			);
			wp_dropdown_users(
				[
					'name'             => 'user',
					'id'               => 'bc-user',
					'selected'         => get_current_user_id(),
					'capability'       => [ 'edit_posts' ],
					'include_selected' => true,
				]
			);
			echo '</div></div>';

			self::renderLifetime();
		} else {
			$user = get_userdata( $connection->userId );
			$now = time();

			printf(
				'<div class="bc-row"><span class="bc-label">%s</span><div class="bc-label">%s <span class="bc-help">%s</span></div></div>',
				esc_html__( 'Acts as', 'blicks-connect' ),
				esc_html( $user ? $user->user_login : '—' ),
				esc_html( self::expiry( $connection, $now ) . ' · ' . ( 'oauth' === $connection->kind ? __( 'Signed in with OAuth', 'blicks-connect' ) : __( 'Password', 'blicks-connect' ) ) )
			);
		}

		echo '</div>';

		self::renderAreas( $profile );

		echo '</div><div class="bc-actions">';
		printf( '<button type="submit" class="bc-btn is-primary">%s</button>', esc_html( null !== $connection ? __( 'Save changes', 'blicks-connect' ) : __( 'Create connection', 'blicks-connect' ) ) );
		printf( '<a class="bc-btn is-ghost" href="%s">%s</a>', esc_url( self::url() ), esc_html__( 'Cancel', 'blicks-connect' ) );
		echo '</div></form>';
	}

	/**
	 * A row of radio buttons styled as one segmented control.
	 *
	 * @param array<string, string> $options value => label.
	 * @param array<string, string> $means   value => what that choice allows, said under the row.
	 */
	private static function segmented( string $id, string $name, string $legend, array $options, string $current, array $means = [] ): void {
		printf(
			'<fieldset class="bc-seg" id="%s"%s><legend>%s</legend>',
			esc_attr( $id ),
			[] !== $means ? ' aria-describedby="' . esc_attr( $id . '-means' ) . '"' : '',
			esc_html( $legend )
		);

		foreach ( $options as $value => $label ) {
			printf(
				'<label><input type="radio" name="%s" value="%s"%s%s><span>%s</span></label>',
				esc_attr( $name ),
				esc_attr( (string) $value ),
				checked( $current, (string) $value, false ),
				isset( $means[ $value ] ) ? ' data-bc-means="' . esc_attr( $means[ $value ] ) . '"' : '',
				esc_html( $label )
			);
		}

		echo '</fieldset>';

		if ( [] !== $means ) {
			printf( '<p class="bc-means" id="%s" aria-live="polite">%s</p>', esc_attr( $id . '-means' ), esc_html( $means[ $current ] ?? '' ) );
		}
	}

	/** The "Expires after" row, shared with the OAuth consent screen. */
	public static function renderLifetime(): void {
		$options = [];

		foreach ( self::LIFETIMES as $days ) {
			$options[ (string) $days ] = match ( $days ) {
				0       => __( 'Never', 'blicks-connect' ),
				365     => __( '1 year', 'blicks-connect' ),
				/* translators: %d: number of days. */
				default => sprintf( _n( '%d day', '%d days', $days, 'blicks-connect' ), $days ),
			};
		}

		echo '<div class="bc-row"><span class="bc-label" id="bc-days-label" aria-hidden="true">' . esc_html__( 'Expires after', 'blicks-connect' ) . '</span><div>';
		self::segmented( 'bc-days', 'days', __( 'Expires after', 'blicks-connect' ), $options, (string) Connections::DEFAULT_DAYS );
		echo '</div></div>';
	}

	/** The access panel, one row per area; shared with the OAuth consent screen. */
	public static function renderAreas( Profile $profile ): void {
		echo '<div class="bc-panel"><h2>' . esc_html__( 'Access', 'blicks-connect' ) . '</h2>';
		echo '<p class="bc-sub">' . esc_html__( 'Site info is always readable. Plugins, themes, users and files never are.', 'blicks-connect' ) . '</p>';

		foreach ( Areas::all() as $slug => $area ) {
			$builtIn = '' !== self::areaHelp( $slug );
			$options = [];
			$means = [];

			foreach ( $area['levels'] as $level ) {
				$options[ $level ] = Areas::levelLabel( $level );
				$means[ $level ] = self::levelHelp( $slug, $level );
			}

			echo '<div class="bc-row bc-area">';
			printf( '<span class="bc-label" aria-hidden="true">%s', esc_html( $area['label'] ) );

			if ( $builtIn ) {
				echo '<span class="bc-help">' . esc_html( self::areaHelp( $slug ) ) . '</span>';
			} else {
				echo '<span class="bc-tag">' . esc_html__( 'Add-on', 'blicks-connect' ) . '</span>';
			}

			echo '</span><div>';
			self::segmented( 'bc-' . $slug, 'levels[' . $slug . ']', $area['label'], $options, $profile->level( $slug ), $means );

			if ( 'content' === $slug ) {
				self::renderScope( $profile );
			}

			echo '</div></div>';
		}

		echo '</div>';
	}

	/** Content's narrowing: which post types, and optionally which posts. */
	private static function renderScope( Profile $profile ): void {
		echo '<div class="bc-scope"><fieldset class="bc-checks"><legend>' . esc_html__( 'Post types', 'blicks-connect' ) . '</legend>';

		foreach ( self::postTypes() as $type => $label ) {
			printf(
				'<label><input type="checkbox" name="postTypes[]" value="%s"%s> %s</label>',
				esc_attr( $type ),
				checked( in_array( $type, $profile->postTypes(), true ), true, false ),
				esc_html( $label )
			);
		}

		echo '</fieldset><div>';
		printf(
			'<label for="bc-post-ids">%s <span class="bc-help">%s</span></label><input type="text" id="bc-post-ids" name="postIds" value="%s" placeholder="12, 48" inputmode="numeric">',
			esc_html__( 'Only these post IDs', 'blicks-connect' ),
			esc_html__( 'Optional. Separate IDs with commas.', 'blicks-connect' ),
			esc_attr( implode( ', ', $profile->postIds() ) )
		);
		echo '</div></div>';
	}

	/** What a built-in area covers; empty for an add-on area. */
	private static function areaHelp( string $slug ): string {
		return match ( $slug ) {
			'content' => __( 'Posts, pages and other post types.', 'blicks-connect' ),
			'design'  => __( 'Templates, template parts and global styles.', 'blicks-connect' ),
			'menus'   => __( 'Navigation menus.', 'blicks-connect' ),
			'media'   => __( 'The media library.', 'blicks-connect' ),
			default   => '',
		};
	}

	/** What one level of an area lets the app do, said under the area's buttons. */
	private static function levelHelp( string $slug, string $level ): string {
		return match ( $slug . ':' . $level ) {
			'content:off'    => __( 'The app cannot see your posts.', 'blicks-connect' ),
			'content:read'   => __( 'It can read posts, but not change them.', 'blicks-connect' ),
			'content:drafts' => __( 'It can create drafts and edit unpublished posts. A person publishes.', 'blicks-connect' ),
			'content:live'   => __( 'It can also change and publish live posts. Visitors see its edits at once.', 'blicks-connect' ),
			'design:off'     => __( 'No access to templates or styles.', 'blicks-connect' ),
			'design:read'    => __( 'It can read templates, template parts and styles.', 'blicks-connect' ),
			'design:write'   => __( 'It can change templates, template parts and global styles.', 'blicks-connect' ),
			'menus:off'      => __( 'No access to menus.', 'blicks-connect' ),
			'menus:read'     => __( 'It can read menus.', 'blicks-connect' ),
			'menus:write'    => __( 'It can change menus.', 'blicks-connect' ),
			'media:off'      => __( 'No access to the media library.', 'blicks-connect' ),
			'media:read'     => __( 'It can browse the media library.', 'blicks-connect' ),
			'media:upload'   => __( 'It can also add images to the library.', 'blicks-connect' ),
			default          => Areas::OFF === $level
				? __( 'Off.', 'blicks-connect' )
				: __( 'On, as the add-on that added this area defines it.', 'blicks-connect' ),
		};
	}

	/** @return array{0: string, 1: string} The badge tone and the status in words. */
	private static function status( Connection $connection, int $now ): array {
		if ( $connection->isExpired( $now ) ) {
			return [ 'neutral', __( 'Expired', 'blicks-connect' ) ];
		}

		if ( $connection->paused ) {
			return [ 'warn', __( 'Paused', 'blicks-connect' ) ];
		}

		return [ 'success', __( 'Active', 'blicks-connect' ) ];
	}

	private static function expiry( Connection $connection, int $now ): string {
		if ( $connection->expires <= 0 ) {
			return __( 'No expiry', 'blicks-connect' );
		}

		return $connection->isExpired( $now )
			/* translators: %s: how long ago, e.g. "5 days". */
			? sprintf( __( 'Expired %s ago', 'blicks-connect' ), human_time_diff( $connection->expires, $now ) )
			/* translators: %s: how long until it expires, e.g. "3 weeks". */
			: sprintf( __( 'Expires in %s', 'blicks-connect' ), human_time_diff( $now, $connection->expires ) );
	}
}
