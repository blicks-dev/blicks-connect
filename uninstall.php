<?php
/**
 * Removes everything the plugin stored: connections, their passwords, variants and the audit log.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/vendor/autoload_packages.php';

/** Everything one site stored: connections and their passwords, OAuth clients, the audit log. */
$blicks_connect_uninstall = static function (): void {
	foreach ( BlicksConnect\Connections::all() as $connection ) {
		BlicksConnect\Connections::revoke( $connection->id );
	}

	delete_option( BlicksConnect\Connections::OPTION );
	delete_option( BlicksConnect\OAuth\Clients::OPTION );
	BlicksConnect\VariantStore::removeEverything();
	BlicksConnect\Audit::drop();
};

if ( is_multisite() ) {
	foreach ( get_sites(
		[
			'fields' => 'ids',
			'number' => 0,
		]
	) as $blicks_connect_site ) {
		switch_to_blog( (int) $blicks_connect_site );
		$blicks_connect_uninstall();
		restore_current_blog();
	}
} else {
	$blicks_connect_uninstall();
}
