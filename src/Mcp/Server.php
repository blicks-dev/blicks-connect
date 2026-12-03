<?php
/**
 * The plugin's MCP endpoint.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\Mcp;

use BlicksConnect\Abilities\Registry;
use BlicksConnect\Gate;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `/wp-json/blicks-connect/mcp`, served by the bundled WordPress MCP Adapter.
 *
 * Every ability is listed as a tool of its own, not behind the adapter's three meta-tools, so an
 * agent needs no discovery round trips. The transport admits only an active connection, and the
 * tool list shows only what that connection's profile allows.
 */
final class Server {

	public const ID = 'blicks-connect';
	public const ROUTE_NAMESPACE = 'blicks-connect';
	public const ROUTE = 'mcp';

	public static function register(): void {
		add_action( 'plugins_loaded', [ self::class, 'boot' ], 5 );
		add_action( 'mcp_adapter_init', [ self::class, 'create' ] );
		add_filter( 'mcp_adapter_tools_list', [ self::class, 'visibleTools' ], 10, 2 );
	}

	public static function restPath(): string {
		return '/' . self::ROUTE_NAMESPACE . '/' . self::ROUTE;
	}

	public static function isRoute( string $route ): bool {
		$path = self::restPath();

		return $path === $route || str_starts_with( $route, $path . '/' );
	}

	public static function url(): string {
		return rest_url( self::ROUTE_NAMESPACE . '/' . self::ROUTE );
	}

	public static function available(): bool {
		return class_exists( 'WP_Ability' )
			&& function_exists( 'wp_register_ability' )
			&& class_exists( '\WP\MCP\Core\McpAdapter' )
			&& class_exists( '\WP\MCP\Transport\HttpTransport' );
	}

	/**
	 * Start the adapter. Without the standalone MCP Adapter plugin, its default server is turned
	 * off: it would offer every public ability on the site to any signed-in account, a door this
	 * plugin's owner did not ask to open.
	 */
	public static function boot(): void {
		if ( ! self::available() ) {
			return;
		}

		if ( ! defined( 'WP_MCP_DIR' ) ) {
			add_filter( 'mcp_adapter_create_default_server', '__return_false', 5 );
		}

		\WP\MCP\Core\McpAdapter::instance();
	}

	/** @param mixed $adapter */
	public static function create( $adapter ): void {
		if ( ! is_object( $adapter ) || ! method_exists( $adapter, 'create_server' ) || ! self::signatureFits( $adapter ) ) {
			return;
		}

		$adapter->create_server(
			self::ID,
			self::ROUTE_NAMESPACE,
			self::ROUTE,
			__( 'Blicks Connect', 'blicks-connect' ),
			__( 'This WordPress site, limited to what the site owner allowed this connection.', 'blicks-connect' ),
			defined( 'BLICKS_CONNECT_VERSION' ) ? BLICKS_CONNECT_VERSION : '0.0.0',
			[ \WP\MCP\Transport\HttpTransport::class ],
			defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ? \WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler::class : \WP\MCP\Infrastructure\ErrorHandling\NullMcpErrorHandler::class,
			Observer::class,
			Registry::names(),
			[],
			[],
			[ Gate::class, 'mayUseEndpoint' ]
		);
	}

	/**
	 * Does the loaded adapter take the arguments this plugin passes, in this order?
	 *
	 * Another plugin may load a different adapter version first. The thirteenth argument is the
	 * permission check that keeps the endpoint to connections only; an adapter that would drop or
	 * misread it must not get a server at all.
	 */
	private static function signatureFits( object $adapter ): bool {
		try {
			$params = ( new \ReflectionMethod( $adapter, 'create_server' ) )->getParameters();
		} catch ( \ReflectionException ) {
			return false;
		}

		return isset( $params[12] ) && 'transport_permission_callback' === $params[12]->getName()
			&& 'error_handler' === $params[7]->getName() && 'tools' === $params[9]->getName();
	}

	/**
	 * Show a connection only the tools its profile allows.
	 *
	 * @param mixed $tools  Tool descriptions.
	 * @param mixed $server The MCP server answering.
	 * @return mixed
	 */
	public static function visibleTools( mixed $tools, mixed $server ): mixed {
		if ( ! is_array( $tools ) || ! is_object( $server ) || ! method_exists( $server, 'get_server_id' ) || self::ID !== $server->get_server_id() ) {
			return $tools;
		}

		$connection = Gate::active();

		if ( null === $connection ) {
			return [];
		}

		return array_values(
			array_filter(
				$tools,
				static function ( mixed $tool ) use ( $server, $connection ): bool {
					$ability = self::abilityOf( $tool, $server );
					$need = null === $ability ? null : Registry::requirement( $ability );

					return null !== $need && ( '' === $need['area'] || $connection->profile->allows( $need['area'], $need['level'] ) );
				}
			)
		);
	}

	private static function abilityOf( mixed $tool, object $server ): ?string {
		$name = is_object( $tool ) && method_exists( $tool, 'getName' ) ? (string) $tool->getName() : '';

		if ( '' === $name || ! method_exists( $server, 'get_mcp_tool' ) ) {
			return null;
		}

		$mcpTool = $server->get_mcp_tool( $name );
		$context = is_object( $mcpTool ) && method_exists( $mcpTool, 'get_observability_context' ) ? $mcpTool->get_observability_context() : [];

		return is_string( $context['ability_name'] ?? null ) ? $context['ability_name'] : null;
	}
}
