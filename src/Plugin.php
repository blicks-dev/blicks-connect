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
		OpenRoutes::register();
		VariantStore::register();
		PostLock::register();
		// On init, not now: the definitions hold translated labels, and loading translations
		// before init is a notice that, with WP_DEBUG on, breaks every JSON response.
		add_action( 'init', [ self::class, 'defineAbilities' ], 0 );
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

	/** Describe every ability. Runs on `init`, before the Abilities API asks for them. */
	public static function defineAbilities(): void {
		Abilities\SiteInfo::define();
		Abilities\Site::define();
		Abilities\Content::define();
		Abilities\Design::define();
		Abilities\SiteSetup::define();
		Abilities\Media::define();
		Abilities\Menus::define();
		Abilities\Previews::define();
		Abilities\Variants::define();
		Abilities\Locks::define();
		Abilities\Blicks::define();
	}
}
