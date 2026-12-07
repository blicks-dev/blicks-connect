<?php
/**
 * Site design abilities: templates, template parts, global styles.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\Abilities;

use BlicksConnect\Connection;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Four abilities in the design area. They go through core's own REST controllers, as the Site
 * Editor does, so a theme's file template becomes the site's own copy on first change exactly as
 * it would there, and core's capability check (`edit_theme_options`) applies.
 *
 * Block themes only: a classic theme has no templates to edit.
 */
final class Design {

	private const KINDS = [
		'template'      => '/wp/v2/templates',
		'template-part' => '/wp/v2/template-parts',
	];

	public static function define(): void {
		$kind = [
			'type'    => 'string',
			'enum'    => array_keys( self::KINDS ),
			'default' => 'template-part',
		];
		$id = [
			'type'        => 'string',
			'description' => __( 'The id from design-list-parts, such as "twentytwentyfive//header".', 'blicks-connect' ),
		];

		Registry::define(
			'design-list-parts',
			[
				'label'       => __( 'List templates and parts', 'blicks-connect' ),
				'description' => __( 'The theme\'s templates (page layouts) and template parts (header, footer and the like): id, kind, title, area, and whether the site has changed it from the theme\'s version.', 'blicks-connect' ),
				'area'        => 'design',
				'level'       => 'read',
				'readonly'    => true,
				'input'       => Support::object(
					[
						'kind' => [
							'type'        => 'string',
							'enum'        => array_keys( self::KINDS ),
							'description' => __( 'Only templates, or only template parts. Leave it out for both.', 'blicks-connect' ),
						],
					]
				),
				'run'         => [ self::class, 'listParts' ],
			]
		);

		Registry::define(
			'design-get-part',
			[
				'label'       => __( 'Get a template or part', 'blicks-connect' ),
				'description' => __( 'One template or template part, with its block markup.', 'blicks-connect' ),
				'area'        => 'design',
				'level'       => 'read',
				'readonly'    => true,
				'input'       => Support::object(
					[
						'id'   => $id,
						'kind' => $kind,
					],
					[ 'id' ]
				),
				'run'         => [ self::class, 'getPart' ],
			]
		);

		Registry::define(
			'design-update-part',
			[
				'label'       => __( 'Update a template or part', 'blicks-connect' ),
				'description' => __( 'Replace a template or template part\'s block markup. This changes every page that uses it, at once. The site\'s previous version is kept as a revision; the theme\'s own version can always be restored in the Site Editor.', 'blicks-connect' ),
				'area'        => 'design',
				'level'       => 'write',
				'destructive' => true,
				'input'       => Support::object(
					[
						'id'      => $id,
						'kind'    => $kind,
						'content' => [ 'type' => 'string' ],
					],
					[ 'id', 'content' ]
				),
				'run'         => [ self::class, 'updatePart' ],
			]
		);

		Registry::define(
			'design-update-global-styles',
			[
				'label'       => __( 'Update global styles', 'blicks-connect' ),
				'description' => __( 'Replace the site\'s own global style changes (the Site Editor\'s Styles panel): styles and, optionally, settings in theme.json shape. Read the current ones with site-get-design first and send the whole object back; anything left out returns to the theme\'s value. The previous version is kept as a revision.', 'blicks-connect' ),
				'area'        => 'design',
				'level'       => 'write',
				'destructive' => true,
				'input'       => Support::object(
					[
						'styles'   => [ 'type' => 'object' ],
						'settings' => [ 'type' => 'object' ],
					],
					[ 'styles' ]
				),
				'run'         => [ self::class, 'updateGlobalStyles' ],
			]
		);
	}

	/** @return array<string, mixed>|WP_Error */
	public static function listParts( array $input, Connection $connection ): array|WP_Error {
		$blockTheme = self::requireBlockTheme();

		if ( is_wp_error( $blockTheme ) ) {
			return $blockTheme;
		}

		return self::listFrom( $input, static fn ( string $route ): array|WP_Error => Support::rest( 'GET', $route, [ 'context' => 'edit' ] ) );
	}

	/**
	 * The listing, read through `$fetch` (a route in, core's REST response data out).
	 *
	 * @param callable(string): (array<int, array<string, mixed>>|WP_Error) $fetch
	 * @return array<string, mixed>|WP_Error
	 */
	public static function listFrom( array $input, callable $fetch ): array|WP_Error {
		$kind = (string) ( $input['kind'] ?? '' );
		$kinds = isset( self::KINDS[ $kind ] ) ? [ $kind => self::KINDS[ $kind ] ] : self::KINDS;
		$items = [];

		foreach ( $kinds as $kind => $route ) {
			$data = $fetch( $route );

			if ( is_wp_error( $data ) ) {
				return $data;
			}

			foreach ( $data as $item ) {
				$items[] = [
					'id'      => $item['id'] ?? '',
					'postId'  => (int) ( $item['wp_id'] ?? 0 ),
					'kind'    => $kind,
					'slug'    => $item['slug'] ?? '',
					'title'   => $item['title']['rendered'] ?? ( $item['title']['raw'] ?? '' ),
					'area'    => $item['area'] ?? null,
					'changed' => 'custom' === ( $item['source'] ?? '' ),
				];
			}
		}

		return [ 'items' => $items ];
	}

	/** @return array<string, mixed>|WP_Error */
	public static function getPart( array $input, Connection $connection ): array|WP_Error {
		$route = self::route( $input );

		if ( is_wp_error( $route ) ) {
			return $route;
		}

		$item = Support::rest( 'GET', $route, [ 'context' => 'edit' ] );

		if ( is_wp_error( $item ) ) {
			return $item;
		}

		return [
			'id'      => $item['id'] ?? '',
			'postId'  => (int) ( $item['wp_id'] ?? 0 ),
			'slug'    => $item['slug'] ?? '',
			'title'   => $item['title']['raw'] ?? '',
			'area'    => $item['area'] ?? null,
			'changed' => 'custom' === ( $item['source'] ?? '' ),
			'content' => $item['content']['raw'] ?? '',
		];
	}

	/** @return array<string, mixed>|WP_Error */
	public static function updatePart( array $input, Connection $connection ): array|WP_Error {
		$route = self::route( $input );

		if ( is_wp_error( $route ) ) {
			return $route;
		}

		$checked = Markup::check( (string) ( $input['content'] ?? '' ) );

		if ( is_wp_error( $checked ) ) {
			return Support::explain( $checked );
		}

		$current = Support::rest( 'GET', $route, [ 'context' => 'edit' ] );

		if ( is_wp_error( $current ) ) {
			return $current;
		}

		$revision = ! empty( $current['wp_id'] ) ? Support::snapshot( (int) $current['wp_id'] ) : null;
		$item = Support::rest( 'POST', $route, [ 'content' => $checked['content'] ] );

		if ( is_wp_error( $item ) ) {
			return $item;
		}

		return [
			'id'         => $item['id'] ?? '',
			'postId'     => (int) ( $item['wp_id'] ?? 0 ),
			'revisionId' => $revision,
			'blocks'     => $checked['blocks'],
		];
	}

	/** @return array<string, mixed>|WP_Error */
	public static function updateGlobalStyles( array $input, Connection $connection ): array|WP_Error {
		$blockTheme = self::requireBlockTheme();

		if ( is_wp_error( $blockTheme ) ) {
			return $blockTheme;
		}

		$id = \WP_Theme_JSON_Resolver::get_user_global_styles_post_id();

		if ( $id <= 0 ) {
			return new WP_Error( 'blicks_connect_global_styles', __( 'This site has no global styles record to change.', 'blicks-connect' ), [ 'status' => 500 ] );
		}

		$body = [ 'styles' => (array) ( $input['styles'] ?? [] ) ];

		// Custom CSS is not a design token: a connection may change styles, never add code.
		if ( self::hasCss( $body['styles'] ) || self::hasCss( (array) ( $input['settings'] ?? [] ) ) ) {
			return new WP_Error( 'blicks_connect_css', __( 'Custom CSS cannot be changed through Blicks Connect. Leave out every "css" key; the site owner can add CSS in the Site Editor.', 'blicks-connect' ), [ 'status' => 400 ] );
		}

		if ( isset( $input['settings'] ) ) {
			$body['settings'] = (array) $input['settings'];
		}

		$revision = Support::snapshot( $id );
		$item = Support::rest( 'POST', '/wp/v2/global-styles/' . $id, $body );

		if ( is_wp_error( $item ) ) {
			return $item;
		}

		return [
			'id'         => $id,
			'revisionId' => $revision,
		];
	}

	/** Is there a `css` key anywhere in this theme.json-shaped array? */
	private static function hasCss( array $tree ): bool {
		foreach ( $tree as $key => $value ) {
			if ( 'css' === $key || ( is_array( $value ) && self::hasCss( $value ) ) || ( is_object( $value ) && self::hasCss( (array) $value ) ) ) {
				return true;
			}
		}

		return false;
	}

	/** @return string|WP_Error The REST route for the template or part named in the input. */
	private static function route( array $input ): string|WP_Error {
		$blockTheme = self::requireBlockTheme();

		if ( is_wp_error( $blockTheme ) ) {
			return $blockTheme;
		}

		$id = (string) ( $input['id'] ?? '' );
		$kind = (string) ( $input['kind'] ?? 'template-part' );

		if ( 1 !== preg_match( '#^[A-Za-z0-9_\-.]+//[A-Za-z0-9_\-.]+$#', $id ) || ! isset( self::KINDS[ $kind ] ) ) {
			return new WP_Error( 'blicks_connect_bad_id', __( 'Use an id from design-list-parts, such as "twentytwentyfive//header", with its kind.', 'blicks-connect' ), [ 'status' => 400 ] );
		}

		return self::KINDS[ $kind ] . '/' . $id;
	}

	private static function requireBlockTheme(): bool|WP_Error {
		return wp_is_block_theme() ? true : new WP_Error( 'blicks_connect_classic_theme', __( 'The active theme is a classic theme: it has no templates or global styles to edit.', 'blicks-connect' ), [ 'status' => 400 ] );
	}
}
