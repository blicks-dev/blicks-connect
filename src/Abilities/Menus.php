<?php
/**
 * Menu abilities: the block themes' navigation menus (`wp_navigation` posts).
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\Abilities;

use BlicksConnect\Connection;
use WP_Error;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Two abilities in the menus area. Navigation menus use `edit_theme_options`, as in the Site Editor.
 */
final class Menus {

	private const TYPE = 'wp_navigation';

	public static function define(): void {
		Registry::define(
			'menus-get',
			[
				'label'       => __( 'Get menus', 'blicks-connect' ),
				'description' => __( 'Without an id: the site\'s navigation menus (id, title). With an id: that menu\'s block markup (core/navigation-link and core/navigation-submenu blocks). A core/navigation block shows a menu with {"ref":<id>}.', 'blicks-connect' ),
				'area'        => 'menus',
				'level'       => 'read',
				'readonly'    => true,
				'input'       => Support::object( [ 'id' => Support::id( __( 'A menu id.', 'blicks-connect' ) ) ] ),
				'run'         => [ self::class, 'get' ],
			]
		);

		Registry::define(
			'menus-update',
			[
				'label'       => __( 'Update a menu', 'blicks-connect' ),
				'description' => __( 'Replace a navigation menu\'s links, or create a menu when no id is given. Content is block markup: core/navigation-link blocks with "label" and "url", core/navigation-submenu for dropdowns. A change shows on every page that uses the menu. The previous version is kept as a revision.', 'blicks-connect' ),
				'area'        => 'menus',
				'level'       => 'write',
				'input'       => Support::object(
					[
						'id'      => Support::id( __( 'The menu to change; leave out to create one.', 'blicks-connect' ) ),
						'title'   => [ 'type' => 'string' ],
						'content' => [ 'type' => 'string' ],
					],
					[ 'content' ]
				),
				'run'         => [ self::class, 'update' ],
			]
		);
	}

	/** @return array<string, mixed>|WP_Error */
	public static function get( array $input, Connection $connection ): array|WP_Error {
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			return Registry::denyPost( __( 'The account this connection acts as cannot manage menus.', 'blicks-connect' ) );
		}

		$id = (int) ( $input['id'] ?? 0 );

		if ( $id > 0 ) {
			$menu = self::menu( $id );

			return is_wp_error( $menu ) ? $menu : [
				'id'      => $menu->ID,
				'title'   => get_the_title( $menu ),
				'content' => $menu->post_content,
			];
		}

		$items = [];

		foreach ( get_posts(
			[
				'post_type'      => self::TYPE,
				'post_status'    => [ 'publish', 'draft' ],
				'posts_per_page' => 50,
			]
		) as $menu ) {
			$items[] = [
				'id'    => $menu->ID,
				'title' => get_the_title( $menu ),
			];
		}

		return [ 'items' => $items ];
	}

	/** @return array<string, mixed>|WP_Error */
	public static function update( array $input, Connection $connection ): array|WP_Error {
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			return Registry::denyPost( __( 'The account this connection acts as cannot manage menus.', 'blicks-connect' ) );
		}

		$checked = Markup::check( (string) ( $input['content'] ?? '' ) );

		if ( is_wp_error( $checked ) ) {
			return Support::explain( $checked );
		}

		$id = (int) ( $input['id'] ?? 0 );
		$fields = [ 'post_content' => $checked['content'] ];

		if ( isset( $input['title'] ) ) {
			$fields['post_title'] = sanitize_text_field( (string) $input['title'] );
		}

		if ( $id > 0 ) {
			$menu = self::menu( $id );

			if ( is_wp_error( $menu ) ) {
				return $menu;
			}

			$revision = Support::snapshot( $menu->ID );
			$result = wp_update_post( wp_slash( [ 'ID' => $menu->ID ] + $fields ), true );
		} else {
			$revision = null;
			$result = wp_insert_post(
				wp_slash(
					$fields + [
						'post_type'   => self::TYPE,
						'post_status' => 'publish',
						'post_title'  => __( 'Menu', 'blicks-connect' ),
					]
				),
				true
			);
		}

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return [
			'id'         => (int) $result,
			'revisionId' => $revision,
			'blocks'     => $checked['blocks'],
		];
	}

	private static function menu( int $id ): WP_Post|WP_Error {
		$menu = get_post( $id );

		return $menu instanceof WP_Post && self::TYPE === $menu->post_type && 'trash' !== $menu->post_status
			? $menu
			: new WP_Error( 'blicks_connect_not_found', __( 'No menu with that id.', 'blicks-connect' ), [ 'status' => 404 ] );
	}
}
