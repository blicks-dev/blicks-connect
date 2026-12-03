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

	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only view switches.
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		$id = isset( $_GET['connection'] ) ? sanitize_text_field( wp_unslash( $_GET['connection'] ) ) : '';
		$notice = isset( $_GET['notice'] ) ? sanitize_key( wp_unslash( $_GET['notice'] ) ) : '';
		// phpcs:enable

		if ( 'authorize' === $view ) {
			\BlicksConnect\OAuth\Consent::render();

			return;
		}

		echo '<div class="wrap">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Blicks Connect', 'blicks-connect' ) . '</h1>';

		if ( '' === $view ) {
			printf( ' <a href="%s" class="page-title-action">%s</a>', esc_url( self::url( [ 'view' => 'new' ] ) ), esc_html__( 'Add connection', 'blicks-connect' ) );
		}

		echo '<hr class="wp-header-end">';

		if ( ! Server::available() ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'The MCP endpoint cannot start: this site needs WordPress 6.9 or later, which includes the Abilities API.', 'blicks-connect' ) . '</p></div>';
		}

		self::renderNotice( $notice );

		if ( null !== self::$created ) {
			self::renderSecret( self::$created );
			self::renderList();
		} elseif ( 'new' === $view ) {
			self::renderForm( null );
		} elseif ( 'edit' === $view && null !== Connections::get( $id ) ) {
			self::renderForm( Connections::get( $id ) );
		} else {
			self::renderList();
		}

		echo '</div>';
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
			[ $type, $message ] = $messages[ $notice ];
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $type ), esc_html( $message ) );
		}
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

		echo '<div class="notice notice-success"><p><strong>';
		/* translators: %s: the connection's name. */
		printf( esc_html__( 'Connection "%s" created. Copy these details now: the password is shown only once.', 'blicks-connect' ), esc_html( $secret['name'] ) );
		echo '</strong></p>';
		echo '<table class="form-table" role="presentation"><tbody>';
		printf( '<tr><th>%s</th><td><code>%s</code></td></tr>', esc_html__( 'Endpoint', 'blicks-connect' ), esc_html( Server::url() ) );
		printf( '<tr><th>%s</th><td><code>%s</code></td></tr>', esc_html__( 'Username', 'blicks-connect' ), esc_html( $secret['username'] ) );
		printf( '<tr><th>%s</th><td><code>%s</code></td></tr>', esc_html__( 'Password', 'blicks-connect' ), esc_html( $secret['password'] ) );
		printf(
			'<tr><th>%s</th><td><textarea class="large-text code" rows="10" readonly data-blicks-connect-select>%s</textarea></td></tr>',
			esc_html__( 'MCP client config', 'blicks-connect' ),
			esc_textarea( (string) $config )
		);
		echo '</tbody></table></div>';
	}

	/** The key the site goes under in an MCP client's config: the site's name as a slug. */
	private static function serverKey(): string {
		$key = sanitize_title( (string) get_bloginfo( 'name' ) );

		return '' !== $key ? $key : 'site';
	}

	private static function renderList(): void {
		$connections = Connections::all();
		$now = time();

		if ( [] === $connections ) {
			echo '<p>' . esc_html__( 'No connections yet. A connection lets one AI app use this site through MCP, limited to the areas you choose.', 'blicks-connect' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr>';

			foreach ( [ __( 'Name', 'blicks-connect' ), __( 'Acts as', 'blicks-connect' ), __( 'Access', 'blicks-connect' ), __( 'Status', 'blicks-connect' ), __( 'Last used', 'blicks-connect' ), '' ] as $heading ) {
				echo '<th>' . esc_html( $heading ) . '</th>';
			}

			echo '</tr></thead><tbody>';

			foreach ( $connections as $connection ) {
				$user = get_userdata( $connection->userId );

				echo '<tr>';
				printf(
					'<td><strong><a href="%s">%s</a></strong>%s</td>',
					esc_url(
						self::url(
							[
								'view' => 'edit',
								'connection' => $connection->id,
							]
						)
					),
					esc_html( $connection->name ),
					'oauth' === $connection->kind ? ' <span class="description">' . esc_html__( '(signed in with OAuth)', 'blicks-connect' ) . '</span>' : ''
				);
				echo '<td>' . esc_html( $user ? $user->user_login : '—' ) . '</td>';
				echo '<td>' . esc_html( self::summary( $connection->profile ) ) . '</td>';
				echo '<td>' . esc_html( self::status( $connection, $now ) ) . '</td>';
				echo '<td>' . esc_html( $connection->lastUsed > 0 ? human_time_diff( $connection->lastUsed, $now ) . ' ' . __( 'ago', 'blicks-connect' ) : __( 'Never', 'blicks-connect' ) ) . '</td>';
				echo '<td>';
				self::actionButton( $connection->paused ? 'resume' : 'pause', $connection->id, $connection->paused ? __( 'Resume', 'blicks-connect' ) : __( 'Pause', 'blicks-connect' ) );
				self::actionButton( 'revoke', $connection->id, __( 'Revoke', 'blicks-connect' ), __( 'Revoke this connection? The app loses access at once and its password is deleted.', 'blicks-connect' ) );
				echo '</td></tr>';
			}

			echo '</tbody></table>';
		}

		self::renderLog( $connections );
	}

	/** @param array<string, Connection> $connections */
	private static function renderLog( array $connections ): void {
		$rows = Audit::recent( 50 );

		echo '<h2>' . esc_html__( 'Recent activity', 'blicks-connect' ) . '</h2>';

		if ( [] === $rows ) {
			echo '<p>' . esc_html__( 'Nothing yet. Every call a connection makes is listed here, allowed or refused, for 90 days.', 'blicks-connect' ) . '</p>';

			return;
		}

		echo '<table class="widefat striped"><thead><tr>';

		foreach ( [ __( 'When (UTC)', 'blicks-connect' ), __( 'Connection', 'blicks-connect' ), __( 'Ability', 'blicks-connect' ), __( 'Result', 'blicks-connect' ), __( 'Detail', 'blicks-connect' ), __( 'Time', 'blicks-connect' ) ] as $heading ) {
			echo '<th>' . esc_html( $heading ) . '</th>';
		}

		echo '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			$name = isset( $connections[ $row['connection_id'] ] ) ? $connections[ $row['connection_id'] ]->name : __( '(removed)', 'blicks-connect' );

			echo '<tr>';
			echo '<td>' . esc_html( $row['created'] ) . '</td>';
			echo '<td>' . esc_html( $name ) . '</td>';
			echo '<td><code>' . esc_html( $row['ability'] ) . '</code></td>';
			echo '<td>' . esc_html( $row['outcome'] ) . '</td>';
			echo '<td>' . esc_html( $row['detail'] ) . '</td>';
			echo '<td>' . esc_html( $row['duration_ms'] . ' ms' ) . '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
	}

	/** The screen's two small behaviours: select the config on click, confirm before revoking. */
	public static function enqueue( string $hook ): void {
		if ( 'settings_page_' . self::SLUG !== $hook ) {
			return;
		}

		wp_register_script( 'blicks-connect-admin', false, [], BLICKS_CONNECT_VERSION, true );
		wp_enqueue_script( 'blicks-connect-admin' );
		wp_add_inline_script(
			'blicks-connect-admin',
			"document.addEventListener('click',function(e){var t=e.target;if(!(t instanceof Element))return;if(t.matches('[data-blicks-connect-select]')){t.select();}var b=t.closest('[data-blicks-connect-confirm]');if(b&&!window.confirm(b.getAttribute('data-blicks-connect-confirm'))){e.preventDefault();}});"
		);
	}

	private static function actionButton( string $action, string $id, string $label, string $confirm = '' ): void {
		printf( '<form method="post" action="%s" style="display:inline">', esc_url( admin_url( 'admin-post.php' ) ) );
		printf( '<input type="hidden" name="action" value="%s">', esc_attr( 'blicks_connect_' . $action ) );
		printf( '<input type="hidden" name="connection" value="%s">', esc_attr( $id ) );
		wp_nonce_field( 'blicks_connect_' . $action );
		printf(
			'<button type="submit" class="button button-small%s"%s>%s</button> ',
			'revoke' === $action ? ' button-link-delete' : '',
			'' !== $confirm ? ' data-blicks-connect-confirm="' . esc_attr( $confirm ) . '"' : '',
			esc_html( $label )
		);
		echo '</form>';
	}

	private static function renderForm( ?Connection $connection ): void {
		$profile = null !== $connection ? $connection->profile : Profile::none();
		$action = null !== $connection ? 'update' : 'create';

		echo '<h2>' . esc_html( null !== $connection ? __( 'Edit connection', 'blicks-connect' ) : __( 'Add connection', 'blicks-connect' ) ) . '</h2>';
		// Creating posts back to this page, so the new password is shown in the answer and never
		// stored; every other action goes through admin-post.php.
		printf( '<form method="post" action="%s">', esc_url( null !== $connection ? admin_url( 'admin-post.php' ) : self::url() ) );
		printf( '<input type="hidden" name="action" value="%s">', esc_attr( 'blicks_connect_' . $action ) );

		if ( null !== $connection ) {
			printf( '<input type="hidden" name="connection" value="%s">', esc_attr( $connection->id ) );
		}

		wp_nonce_field( 'blicks_connect_' . $action );

		echo '<table class="form-table" role="presentation"><tbody>';
		printf(
			'<tr><th><label for="bc-name">%s</label></th><td><input id="bc-name" name="name" class="regular-text" required value="%s" placeholder="%s"><p class="description">%s</p></td></tr>',
			esc_html__( 'Name', 'blicks-connect' ),
			esc_attr( null !== $connection ? $connection->name : '' ),
			esc_attr__( 'Claude Desktop', 'blicks-connect' ),
			esc_html__( 'The app this connection is for, so you can tell them apart.', 'blicks-connect' )
		);

		if ( null === $connection ) {
			echo '<tr><th><label for="bc-user">' . esc_html__( 'Acts as', 'blicks-connect' ) . '</label></th><td>';
			wp_dropdown_users(
				[
					'name'             => 'user',
					'id'               => 'bc-user',
					'selected'         => get_current_user_id(),
					'capability'       => [ 'edit_posts' ],
					'include_selected' => true,
				]
			);
			echo '<p class="description">' . esc_html__( 'The connection can never do more than this account can. Choose the least powerful account that does the job.', 'blicks-connect' ) . '</p></td></tr>';

			self::renderLifetime();
		}

		self::renderAreas( $profile );

		echo '</tbody></table>';
		submit_button( null !== $connection ? __( 'Save changes', 'blicks-connect' ) : __( 'Create connection', 'blicks-connect' ) );
		printf( '<a href="%s">%s</a>', esc_url( self::url() ), esc_html__( 'Back to connections', 'blicks-connect' ) );
		echo '</form>';
	}

	/** The "Expires after" row, shared with the OAuth consent screen. */
	public static function renderLifetime(): void {
		echo '<tr><th><label for="bc-days">' . esc_html__( 'Expires after', 'blicks-connect' ) . '</label></th><td><select id="bc-days" name="days">';

		foreach ( self::LIFETIMES as $days ) {
			printf(
				'<option value="%d"%s>%s</option>',
				(int) $days,
				selected( Connections::DEFAULT_DAYS, $days, false ),
				esc_html(
					0 === $days
						? __( 'Never', 'blicks-connect' )
						/* translators: %d: number of days. */
						: sprintf( _n( '%d day', '%d days', $days, 'blicks-connect' ), $days )
				)
			);
		}

		echo '</select></td></tr>';
	}

	/** One row per access area, shared with the OAuth consent screen. */
	public static function renderAreas( Profile $profile ): void {
		foreach ( Areas::all() as $slug => $area ) {
			printf( '<tr><th><label for="bc-%1$s">%2$s</label></th><td><select id="bc-%1$s" name="levels[%1$s]">', esc_attr( $slug ), esc_html( $area['label'] ) );

			foreach ( $area['levels'] as $level ) {
				printf( '<option value="%s"%s>%s</option>', esc_attr( $level ), selected( $profile->level( $slug ), $level, false ), esc_html( Areas::levelLabel( $level ) ) );
			}

			echo '</select>';

			if ( 'content' === $slug ) {
				echo '<fieldset style="margin-top:8px"><legend class="screen-reader-text">' . esc_html__( 'Post types', 'blicks-connect' ) . '</legend>';

				foreach ( self::postTypes() as $type => $label ) {
					printf(
						'<label style="margin-right:12px"><input type="checkbox" name="postTypes[]" value="%s"%s> %s</label>',
						esc_attr( $type ),
						checked( in_array( $type, $profile->postTypes(), true ), true, false ),
						esc_html( $label )
					);
				}

				echo '</fieldset>';
				printf(
					'<p><label>%s <input name="postIds" class="regular-text" value="%s" placeholder="12, 48"></label></p>',
					esc_html__( 'Only these post IDs (optional):', 'blicks-connect' ),
					esc_attr( implode( ', ', $profile->postIds() ) )
				);
				echo '<p class="description">' . esc_html__( 'Drafts only: the app can create drafts and edit unpublished posts; a person publishes. Live: it can also change published posts.', 'blicks-connect' ) . '</p>';
			}

			echo '</td></tr>';
		}
	}

	private static function summary( Profile $profile ): string {
		if ( $profile->isEmpty() ) {
			return __( 'Site info only', 'blicks-connect' );
		}

		$parts = [];

		foreach ( Areas::all() as $slug => $area ) {
			$level = $profile->level( $slug );

			if ( Areas::OFF !== $level ) {
				$parts[] = $area['label'] . ': ' . Areas::levelLabel( $level );
			}
		}

		return implode( ' · ', $parts );
	}

	private static function status( Connection $connection, int $now ): string {
		if ( $connection->paused ) {
			return __( 'Paused', 'blicks-connect' );
		}

		if ( $connection->isExpired( $now ) ) {
			return __( 'Expired', 'blicks-connect' );
		}

		return $connection->expires > 0
			/* translators: %s: how long until the connection expires, e.g. "3 weeks". */
			? sprintf( __( 'Active · expires in %s', 'blicks-connect' ), human_time_diff( $now, $connection->expires ) )
			: __( 'Active · no expiry', 'blicks-connect' );
	}
}
