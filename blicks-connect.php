<?php
/**
 * Plugin Name:       Blicks Connect
 * Plugin URI:        https://github.com/blicks-dev/blicks-connect
 * Description:       One MCP endpoint for your whole site. Connect an AI app and choose exactly what it may read and change. Works with any block theme; Blicks is not required.
 * Version:           0.3.0
 * Author:            Blicks
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       blicks-connect
 * Requires at least: 6.9
 * Requires PHP:      8.1
 * Update URI:        https://github.com/blicks-dev/blicks-connect
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'BLICKS_CONNECT_VERSION', '0.3.0' );
define( 'BLICKS_CONNECT_FILE', __FILE__ );

require_once __DIR__ . '/vendor/autoload_packages.php';

register_activation_hook( __FILE__, [ BlicksConnect\Audit::class, 'install' ] );
register_deactivation_hook(
	__FILE__,
	static function (): void {
		wp_clear_scheduled_hook( BlicksConnect\Audit::CRON );
	}
);

BlicksConnect\Plugin::boot();
