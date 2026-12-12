<?php
/**
 * The one ability every connection has: what this site is, and what the connection may do.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\Abilities;

use BlicksConnect\Areas;
use BlicksConnect\Connection;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `blicks-connect/get-site-info`. Needs no area: an agent calls it first to learn the site's name,
 * address, theme and WordPress version, and which areas its connection holds, so it can plan
 * within them instead of finding out by refusal.
 */
final class SiteInfo {

	public static function define(): void {
		Registry::define(
			'get-site-info',
			[
				'label'       => __( 'Get site info', 'blicks-connect' ),
				'description' => __( 'The site\'s name, address, WordPress version and active theme, whether Blicks is active (its version, with the blicks-* tools offered), whether Blicks Kits is active (its version, with kits-get-guide and kits-list-trips offered), and the access areas this connection holds (each with its level, the post types content covers, and any posts it is limited to). Call this first.', 'blicks-connect' ),
				'area'        => '',
				'level'       => '',
				'readonly'    => true,
				'output'      => [
					'type'       => 'object',
					'properties' => [
						'name'       => [ 'type' => 'string' ],
						'url'        => [ 'type' => 'string' ],
						'wordpress'  => [ 'type' => 'string' ],
						'blicks'     => [ 'type' => [ 'string', 'null' ] ],
						'kits'       => [ 'type' => [ 'string', 'null' ] ],
						'theme'      => [ 'type' => 'object' ],
						'connection' => [ 'type' => 'object' ],
					],
				],
				'run'         => [ self::class, 'run' ],
			]
		);
	}

	/** @return array<string, mixed> */
	public static function run( array $input, Connection $connection ): array {
		$theme = wp_get_theme();
		$areas = [];

		foreach ( Areas::all() as $slug => $area ) {
			$areas[ $slug ] = [
				'label'  => $area['label'],
				'level'  => $connection->profile->level( $slug ),
				'levels' => $area['levels'],
			];
		}

		return [
			'name'       => get_bloginfo( 'name' ),
			'url'        => home_url( '/' ),
			'wordpress'  => get_bloginfo( 'version' ),
			'blicks'     => Blicks::available() ? Blicks::version() ?? '' : null,
			'kits'       => Kits::available() ? Kits::version() ?? '' : null,
			'theme'      => [
				'name'       => $theme->get( 'Name' ),
				'stylesheet' => $theme->get_stylesheet(),
				'blockTheme' => $theme->is_block_theme(),
			],
			'connection' => [
				'name'      => $connection->name,
				'account'   => (string) wp_get_current_user()->display_name,
				'expires'   => $connection->expires > 0 ? gmdate( 'c', $connection->expires ) : null,
				'areas'     => $areas,
				'postTypes' => $connection->profile->postTypes(),
				'postIds'   => $connection->profile->postIds(),
			],
		];
	}
}
