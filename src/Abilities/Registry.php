<?php
/**
 * The plugin's abilities, each bound to an access area.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\Abilities;

use BlicksConnect\Connection;
use BlicksConnect\Gate;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers each ability with the WordPress Abilities API, wrapped so it can only run for an
 * active connection whose profile reaches the ability's area and level.
 *
 * The check is made in the ability's own `permission_callback`, so it holds however the ability is
 * reached: through this plugin's MCP endpoint, another MCP server, or a direct `execute()` call.
 * The endpoint also hides abilities a connection cannot use (see {@see \BlicksConnect\Mcp\Server}),
 * but hiding is a convenience; this is the gate.
 */
final class Registry {

	public const CATEGORY = 'blicks-connect';
	public const PREFIX = 'blicks-connect/';

	/**
	 * Definitions by full ability name.
	 *
	 * @var array<string, array{label: string, description: string, area: string, level: string, input: array<string, mixed>, output: array<string, mixed>, run: callable, readonly: bool, destructive: bool}>
	 */
	private static array $definitions = [];

	/** The code of the last refusal in this request, for the audit log. */
	private static string $lastDenial = '';

	/** The last refusal's code, cleared as it is read. */
	public static function takeDenial(): string {
		$code = self::$lastDenial;
		self::$lastDenial = '';

		return $code;
	}

	private static function deny( string $code, string $message ): WP_Error {
		self::$lastDenial = $code;

		return new WP_Error( $code, $message, [ 'status' => 403 ] );
	}

	public static function register(): void {
		add_action( 'wp_abilities_api_categories_init', [ self::class, 'registerCategory' ] );
		add_action( 'wp_abilities_api_init', [ self::class, 'registerAbilities' ] );
	}

	/**
	 * Describe one ability. Call before `wp_abilities_api_init`.
	 *
	 * @param string $name  Short name, e.g. `get-site-info`; the full name gets the plugin prefix.
	 * @param array{label: string, description: string, area: string, level: string, input?: array<string, mixed>, output?: array<string, mixed>, run: callable, readonly?: bool, destructive?: bool} $definition
	 *        `area` '' means every active connection may call it. `run` receives the input and the connection.
	 */
	public static function define( string $name, array $definition ): void {
		self::$definitions[ self::PREFIX . $name ] = [
			'label'       => $definition['label'],
			'description' => $definition['description'],
			'area'        => $definition['area'],
			'level'       => $definition['level'],
			// No `properties` key: core's validator indexes `properties` as an array, so an empty
			// stdClass there is a fatal error the moment a caller sends any argument. Without it, an
			// argument is refused as an unknown property. The MCP adapter drops empty properties anyway.
			'input'       => $definition['input'] ?? [
				'type'                 => 'object',
				'additionalProperties' => false,
			],
			'output'      => $definition['output'] ?? [ 'type' => 'object' ],
			'run'         => $definition['run'],
			'readonly'    => $definition['readonly'] ?? false,
			'destructive' => $definition['destructive'] ?? false,
		];
	}

	/** @return list<string> Full ability names. */
	public static function names(): array {
		return array_keys( self::$definitions );
	}

	/** @return array{area: string, level: string}|null */
	public static function requirement( string $ability ): ?array {
		$definition = self::$definitions[ $ability ] ?? null;

		return null === $definition ? null : [
			'area'  => $definition['area'],
			'level' => $definition['level'],
		];
	}

	public static function registerCategory(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}

		wp_register_ability_category(
			self::CATEGORY,
			[
				'label'       => __( 'Blicks Connect', 'blicks-connect' ),
				'description' => __( 'Site abilities offered to connected apps, each limited by the connection\'s access areas.', 'blicks-connect' ),
			]
		);
	}

	public static function registerAbilities(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		foreach ( self::$definitions as $name => $definition ) {
			wp_register_ability(
				$name,
				[
					'label'               => $definition['label'],
					'description'         => $definition['description'],
					'category'            => self::CATEGORY,
					'input_schema'        => $definition['input'],
					'output_schema'       => $definition['output'],
					'permission_callback' => static fn (): bool|WP_Error => self::permits( $definition['area'], $definition['level'] ),
					'execute_callback'    => static fn ( mixed $input = null ): mixed => self::run( $definition, is_array( $input ) ? $input : [] ),
					'meta'                => [
						// Not on any default MCP server: only this plugin's endpoint, which
						// requires a connection, offers these.
						'mcp'          => [
							'public' => false,
							'type'   => 'tool',
						],
						'annotations'  => [
							'readonly'    => $definition['readonly'],
							'destructive' => $definition['destructive'],
						],
						'show_in_rest' => false,
					],
				]
			);
		}
	}

	/**
	 * May the current request run an ability needing `$level` in `$area`?
	 *
	 * Only an active connection may; then its profile must reach the level. The connection's own
	 * account is checked by each ability where it matters (editing a given post, say), so a
	 * connection never does more than its account can.
	 */
	public static function permits( string $area, string $level ): bool|WP_Error {
		$connection = Gate::active();

		if ( null === $connection ) {
			return self::deny( 'blicks_connect_no_connection', __( 'These abilities are only for a Blicks Connect connection.', 'blicks-connect' ) );
		}

		if ( '' !== $area && ! $connection->profile->allows( $area, $level ) ) {
			return self::deny(
				'blicks_connect_area',
				/* translators: 1: an access level such as "write", 2: an access area such as "design". */
				sprintf( __( 'This connection does not have %1$s access to %2$s. The site owner can change that under Settings → Blicks Connect.', 'blicks-connect' ), $level, $area )
			);
		}

		return true;
	}

	/**
	 * Refuse a post the profile does not reach. For abilities that act on one post, after
	 * {@see \BlicksConnect\Profile::allowsPost()} or the account's own capability says no.
	 */
	public static function denyPost( string $message ): WP_Error {
		return self::deny( 'blicks_connect_post', $message );
	}

	/** @param array{run: callable} $definition */
	private static function run( array $definition, array $input ): mixed {
		$connection = Gate::active();

		if ( ! $connection instanceof Connection ) {
			return new WP_Error( 'blicks_connect_no_connection', __( 'These abilities are only for a Blicks Connect connection.', 'blicks-connect' ), [ 'status' => 403 ] );
		}

		return ( $definition['run'] )( $input, $connection );
	}
}
