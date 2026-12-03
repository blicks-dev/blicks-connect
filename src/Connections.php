<?php
/**
 * Where connections are kept.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect;

use WP_Application_Passwords;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The connection store: one option, not autoloaded, keyed by connection id.
 *
 * A site has a handful of connections, not thousands, so an option is enough and needs no table.
 * The application password a connection signs in with is an ordinary WordPress one, tagged with
 * this plugin's app id; WordPress keeps only its hash. Revoking a connection deletes that password,
 * so a revoked connection cannot sign in again even if its record were somehow restored.
 */
final class Connections {

	public const OPTION = 'blicks_connect_connections';

	/** The `app_id` every connection password carries, so the plugin can tell its own apart. */
	public const APP_ID = 'a3f1c2d4-6b7e-4f80-9a1b-2c3d4e5f6a7b';

	/** Default lifetime of a new connection. */
	public const DEFAULT_DAYS = 30;

	/** @return array<string, Connection> */
	public static function all(): array {
		$stored = get_option( self::OPTION, [] );
		$all = [];

		foreach ( is_array( $stored ) ? $stored : [] as $row ) {
			$connection = is_array( $row ) ? Connection::fromArray( $row ) : null;

			if ( null !== $connection ) {
				$all[ $connection->id ] = $connection;
			}
		}

		return $all;
	}

	public static function get( string $id ): ?Connection {
		return self::all()[ $id ] ?? null;
	}

	/** The connection that owns this application password, if it is one of ours. */
	public static function findByPassword( int $userId, string $uuid ): ?Connection {
		foreach ( self::all() as $connection ) {
			if ( $connection->userId === $userId && '' !== $uuid && hash_equals( $connection->passwordUuid, $uuid ) ) {
				return $connection;
			}
		}

		return null;
	}

	/** Is this application password record one the plugin made? */
	public static function isOurItem( array $item ): bool {
		return self::APP_ID === ( $item['app_id'] ?? null );
	}

	/**
	 * Create a connection and its application password. The plain password is in the result and
	 * nowhere else, ever.
	 *
	 * @return array{password: string, connection: Connection}|WP_Error
	 */
	public static function create( int $userId, string $name, Profile $profile, int $days ): array|WP_Error {
		$name = trim( sanitize_text_field( $name ) );

		if ( '' === $name ) {
			return new WP_Error( 'blicks_connect_name', __( 'Give the connection a name, such as the app it is for.', 'blicks-connect' ), [ 'status' => 400 ] );
		}

		$user = get_userdata( $userId );

		if ( ! $user || ! wp_is_application_passwords_available_for_user( $user ) ) {
			return new WP_Error( 'blicks_connect_passwords_off', __( 'Application passwords are turned off for this account or site, so a connection cannot sign in.', 'blicks-connect' ), [ 'status' => 409 ] );
		}

		$created = WP_Application_Passwords::create_new_application_password(
			$userId,
			[
				/* translators: %s: the connection's name. */
				'name'   => sprintf( __( 'Blicks Connect · %s', 'blicks-connect' ), $name ),
				'app_id' => self::APP_ID,
			]
		);

		if ( is_wp_error( $created ) ) {
			return $created;
		}

		[ $password, $item ] = $created;
		$now = time();

		$connection = new Connection(
			wp_generate_uuid4(),
			$userId,
			$name,
			'password',
			(string) $item['uuid'],
			$profile,
			$now,
			$days > 0 ? $now + $days * DAY_IN_SECONDS : 0,
			false,
			0,
		);

		self::save( $connection );

		return [
			'password'   => WP_Application_Passwords::chunk_password( $password ),
			'connection' => $connection,
		];
	}

	public static function save( Connection $connection ): void {
		$all = self::all();
		$all[ $connection->id ] = $connection;
		self::write( $all );
	}

	/** Delete the connection and the password it signs in with. */
	public static function revoke( string $id ): bool {
		$all = self::all();
		$connection = $all[ $id ] ?? null;

		if ( null === $connection ) {
			return false;
		}

		if ( '' !== $connection->passwordUuid ) {
			WP_Application_Passwords::delete_application_password( $connection->userId, $connection->passwordUuid );
		}

		unset( $all[ $id ] );
		self::write( $all );

		return true;
	}

	/**
	 * Remember when a connection was last used. At most once a minute per connection, so a busy
	 * agent does not rewrite the option on every call.
	 *
	 * The copy this request signed in with may be stale by the time the call ends: the owner may
	 * have revoked or paused the connection meanwhile. So the record is read again, uncached, and
	 * only its last-used time changes; a connection that is gone stays gone.
	 */
	public static function touch( Connection $connection ): void {
		$now = time();

		if ( $now - $connection->lastUsed < MINUTE_IN_SECONDS ) {
			return;
		}

		wp_cache_delete( self::OPTION, 'options' );
		$all = self::all();
		$current = $all[ $connection->id ] ?? null;

		if ( null === $current ) {
			return;
		}

		$all[ $connection->id ] = $current->with( lastUsed: $now );
		self::write( $all );
	}

	/** @param array<string, Connection> $all */
	private static function write( array $all ): void {
		$rows = [];

		foreach ( $all as $connection ) {
			$rows[ $connection->id ] = $connection->toArray();
		}

		update_option( self::OPTION, $rows, false );
	}
}
