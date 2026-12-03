<?php
/**
 * Removes everything the plugin stored: connections, their passwords, and the audit log.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/vendor/autoload_packages.php';

foreach ( BlicksConnect\Connections::all() as $blicks_connect_connection ) {
	BlicksConnect\Connections::revoke( $blicks_connect_connection->id );
}

delete_option( BlicksConnect\Connections::OPTION );
delete_option( BlicksConnect\OAuth\Clients::OPTION );
BlicksConnect\Audit::drop();
