<?php
/**
 * Wires the plugin into WordPress.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The plugin's single entry point. Each part registers its own hooks.
 */
final class Plugin {

	private static bool $booted = false;

	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}

		self::$booted = true;

		Audit::register();
		Gate::register();
		Abilities\SiteInfo::define();
		Abilities\Site::define();
		Abilities\Content::define();
		Abilities\Design::define();
		Abilities\Media::define();
		Abilities\Menus::define();
		Abilities\Previews::define();
		Abilities\Previews::register();
		Abilities\Registry::register();
		Mcp\Server::register();
		OAuth\Endpoints::register();
		Updates\Updater::register( BLICKS_CONNECT_FILE );

		if ( is_admin() ) {
			Admin\Screen::register();
			OAuth\Consent::register();
		}
	}
}
