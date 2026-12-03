<?php
/**
 * A record of every call a connection makes.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The audit log: one row per ability call, allowed or refused, kept for 90 days.
 *
 * A table, not an option or post meta: an agent can make hundreds of calls in an afternoon. Rows
 * hold what was called and how it ended, never the input or the output, so the log cannot leak
 * page content or anything a tool returned.
 */
final class Audit {

	private const SCHEMA = 1;
	private const SCHEMA_OPTION = 'blicks_connect_audit_schema';
	public const KEEP_DAYS = 90;
	public const CRON = 'blicks_connect_audit_prune';

	public static function register(): void {
		add_action( 'plugins_loaded', [ self::class, 'maybeUpgrade' ] );
		add_action( self::CRON, [ self::class, 'prune' ] );
		add_action( 'init', [ self::class, 'schedule' ] );
	}

	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}

	public static function table(): string {
		global $wpdb;

		return $wpdb->prefix . 'blicks_connect_log';
	}

	/** Create or update the table. Runs on activation and whenever the schema number moves. */
	public static function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table = self::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				created datetime NOT NULL,
				connection_id varchar(36) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				ability varchar(191) NOT NULL DEFAULT '',
				outcome varchar(20) NOT NULL DEFAULT '',
				detail varchar(255) NOT NULL DEFAULT '',
				duration_ms int(10) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY created (created),
				KEY connection_id (connection_id)
			) {$charset};"
		);

		update_option( self::SCHEMA_OPTION, self::SCHEMA, false );
	}

	public static function maybeUpgrade(): void {
		if ( (int) get_option( self::SCHEMA_OPTION, 0 ) < self::SCHEMA ) {
			self::install();
		}
	}

	/**
	 * Record one call.
	 *
	 * @param string $outcome `ok`, `denied` or `error`.
	 * @param string $detail  A short, content-free note: an error code, a post id.
	 */
	public static function record( ?Connection $connection, string $ability, string $outcome, string $detail = '', int $durationMs = 0 ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- A write to the plugin's own log table; nothing to cache.
		$wpdb->insert(
			self::table(),
			[
				'created'       => current_time( 'mysql', true ),
				'connection_id' => null !== $connection ? $connection->id : '',
				'user_id'       => get_current_user_id(),
				'ability'       => substr( $ability, 0, 191 ),
				'outcome'       => substr( $outcome, 0, 20 ),
				'detail'        => substr( $detail, 0, 255 ),
				'duration_ms'   => max( 0, $durationMs ),
			],
			[ '%s', '%s', '%d', '%s', '%s', '%s', '%d' ]
		);
	}

	/**
	 * The newest rows, optionally for one connection.
	 *
	 * @return list<array{created: string, connection_id: string, user_id: int, ability: string, outcome: string, detail: string, duration_ms: int}>
	 */
	public static function recent( int $limit = 100, string $connectionId = '' ): array {
		global $wpdb;

		$table = self::table();
		$limit = max( 1, min( 500, $limit ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table; the name is not user input.
		$rows = '' === $connectionId
			? $wpdb->get_results( $wpdb->prepare( "SELECT created, connection_id, user_id, ability, outcome, detail, duration_ms FROM {$table} ORDER BY id DESC LIMIT %d", $limit ), ARRAY_A )
			: $wpdb->get_results( $wpdb->prepare( "SELECT created, connection_id, user_id, ability, outcome, detail, duration_ms FROM {$table} WHERE connection_id = %s ORDER BY id DESC LIMIT %d", $connectionId, $limit ), ARRAY_A );
		// phpcs:enable

		$out = [];

		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$out[] = [
				'created'       => (string) $row['created'],
				'connection_id' => (string) $row['connection_id'],
				'user_id'       => (int) $row['user_id'],
				'ability'       => (string) $row['ability'],
				'outcome'       => (string) $row['outcome'],
				'detail'        => (string) $row['detail'],
				'duration_ms'   => (int) $row['duration_ms'],
			];
		}

		return $out;
	}

	/** Drop rows older than {@see self::KEEP_DAYS}. */
	public static function prune(): void {
		global $wpdb;

		$table = self::table();
		$before = gmdate( 'Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_IN_SECONDS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created < %s", $before ) );
	}

	/** Remove the table and the schema marker. For uninstall only. */
	public static function drop(): void {
		global $wpdb;

		$table = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall removes the plugin's own table.
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		delete_option( self::SCHEMA_OPTION );
		wp_clear_scheduled_hook( self::CRON );
	}
}
