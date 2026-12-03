<?php
/**
 * Writes every tool call on the endpoint to the audit log.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\Mcp;

use BlicksConnect\Abilities\Registry;
use BlicksConnect\Audit;
use BlicksConnect\Connections;
use BlicksConnect\Gate;
use WP\MCP\Infrastructure\Observability\Contracts\McpObservabilityHandlerInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The adapter reports each request it handles; tool calls become audit rows.
 *
 * This is the one place every call passes through, allowed or refused, so the log is complete:
 * a call refused by the access check, one that failed while running, and one that worked all land
 * here with the time it took.
 */
final class Observer implements McpObservabilityHandlerInterface {

	public function record_event( string $event, array $tags = [], ?float $duration_ms = null ): void {
		if ( 'mcp.request' !== $event || 'tools/call' !== ( $tags['method'] ?? '' ) || Server::ID !== ( $tags['server_id'] ?? '' ) ) {
			return;
		}

		$connection = Gate::current();
		$ability = (string) ( $tags['ability_name'] ?? $tags['tool_name'] ?? '' );
		$failure = (string) ( $tags['failure_reason'] ?? '' );
		$code = (string) ( $tags['error_code'] ?? '' );

		if ( 'success' === ( $tags['status'] ?? '' ) ) {
			$outcome = 'ok';
			$detail = '';
		} else {
			// A refusal by the access check says so through the registry; anything else that
			// went wrong is an error.
			$denial = Registry::takeDenial();
			$outcome = '' !== $denial ? 'denied' : 'error';
			$detail = trim( ( '' !== $denial ? $denial : $code ) . ' ' . $failure );
		}

		Audit::record( $connection, $ability, $outcome, $detail, (int) round( $duration_ms ?? 0 ) );

		if ( null !== $connection ) {
			Connections::touch( $connection );
		}
	}
}
