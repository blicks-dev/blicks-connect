<?php
/**
 * What an agent reads before it builds: the design tokens, the blocks, real block markup.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\Abilities;

use BlicksConnect\Connection;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `site-get-design`, `site-list-blocks`, `site-get-block-examples`.
 *
 * The blocks and their examples need only an active connection: they describe the software, not
 * the site's content. The design tokens need read access to site design.
 */
final class Site {

	/** Where the captured examples live, relative to the plugin. */
	public const EXAMPLES = 'resources/block-examples.json';

	public static function define(): void {
		Registry::define(
			'site-get-design',
			[
				'label'       => __( 'Get site design', 'blicks-connect' ),
				'description' => __( 'The theme\'s design tokens: colour palette, gradients, font sizes, font families, spacing sizes and layout widths, each with the slug to use in block attributes (for example "textColor":"contrast" or var:preset|spacing|40). Also the site\'s own global style changes and their id, for site-update-global-styles.', 'blicks-connect' ),
				'area'        => 'design',
				'level'       => 'read',
				'readonly'    => true,
				'run'         => [ self::class, 'getDesign' ],
			]
		);

		Registry::define(
			'site-list-blocks',
			[
				'label'       => __( 'List blocks', 'blicks-connect' ),
				'description' => __( 'The blocks registered on this site. Without names: name, title and a one-line description of each. With names: each block\'s attributes (type, default, enum), supports, and which blocks it may contain or sit in.', 'blicks-connect' ),
				'area'        => '',
				'level'       => '',
				'readonly'    => true,
				'input'       => Support::object(
					[
						'names'  => [
							'type'     => 'array',
							'items'    => [ 'type' => 'string' ],
							'maxItems' => 30,
						],
						'search' => [ 'type' => 'string' ],
					]
				),
				'run'         => [ self::class, 'listBlocks' ],
			]
		);

		Registry::define(
			'site-get-block-examples',
			[
				'label'       => __( 'Get block examples', 'blicks-connect' ),
				'description' => __( 'Real saved markup for core blocks in common variations, captured from the block editor, and, with Blicks Kits active, for every Kits block and layout and its Loop starter cards. Copy these shapes exactly when writing content: the editor rejects a block whose HTML differs from what it would write. Without names: the list of examples available. Names may be example names or block names.', 'blicks-connect' ),
				'area'        => '',
				'level'       => '',
				'readonly'    => true,
				'input'       => Support::object(
					[
						'names' => [
							'type'     => 'array',
							'items'    => [ 'type' => 'string' ],
							'maxItems' => 30,
						],
					]
				),
				'run'         => [ self::class, 'getBlockExamples' ],
			]
		);
	}

	/** @return array<string, mixed> */
	public static function getDesign( array $input, Connection $connection ): array {
		$settings = wp_get_global_settings();
		$pick = static function ( array $path ) use ( $settings ): array {
			$value = _wp_array_get( $settings, $path, [] );

			if ( ! is_array( $value ) ) {
				return [];
			}

			// Presets are grouped by origin (default, theme, custom); the agent needs the slugs.
			$out = [];

			foreach ( [ 'default', 'theme', 'custom' ] as $origin ) {
				foreach ( (array) ( $value[ $origin ] ?? [] ) as $preset ) {
					if ( is_array( $preset ) && isset( $preset['slug'] ) ) {
						$out[ $preset['slug'] ] = array_intersect_key( $preset, array_flip( [ 'slug', 'name', 'color', 'gradient', 'size', 'fontFamily' ] ) ) + [ 'origin' => $origin ];
					}
				}
			}

			return array_values( $out );
		};

		$userId = class_exists( 'WP_Theme_JSON_Resolver' ) ? \WP_Theme_JSON_Resolver::get_user_global_styles_post_id() : 0;
		$user = $userId > 0 ? json_decode( (string) get_post_field( 'post_content', $userId ), true ) : [];

		return [
			'palette'       => $pick( [ 'color', 'palette' ] ),
			'gradients'     => $pick( [ 'color', 'gradients' ] ),
			'fontSizes'     => $pick( [ 'typography', 'fontSizes' ] ),
			'fontFamilies'  => $pick( [ 'typography', 'fontFamilies' ] ),
			'spacingSizes'  => $pick( [ 'spacing', 'spacingSizes' ] ),
			'layout'        => (array) ( $settings['layout'] ?? [] ),
			'globalStyles'  => [
				'id'       => $userId,
				'styles'   => (array) ( $user['styles'] ?? [] ),
				'settings' => (array) ( $user['settings'] ?? [] ),
			],
			'blockTheme'    => wp_is_block_theme(),
		];
	}

	/** @return array<string, mixed> */
	public static function listBlocks( array $input, Connection $connection ): array {
		$types = \WP_Block_Type_Registry::get_instance()->get_all_registered();
		$names = array_values( array_filter( (array) ( $input['names'] ?? [] ), 'is_string' ) );
		$search = strtolower( (string) ( $input['search'] ?? '' ) );

		if ( [] === $names ) {
			$out = [];

			foreach ( $types as $type ) {
				$text = $type->name . ' ' . $type->title . ' ' . $type->description;

				if ( '' !== $search && ! str_contains( strtolower( $text ), $search ) ) {
					continue;
				}

				$out[] = [
					'name'        => $type->name,
					'title'       => $type->title,
					'description' => $type->description,
					'dynamic'     => $type->is_dynamic(),
				];
			}

			return [ 'blocks' => $out ];
		}

		$out = [];

		foreach ( $names as $name ) {
			$type = $types[ $name ] ?? null;

			if ( null === $type ) {
				$out[] = [
					'name'  => $name,
					'error' => __( 'Not registered on this site.', 'blicks-connect' ),
				];
				continue;
			}

			$attributes = [];

			foreach ( (array) $type->attributes as $key => $definition ) {
				if ( ! is_array( $definition ) || 'lock' === $key || 'metadata' === $key ) {
					continue;
				}

				$attributes[ $key ] = array_intersect_key( $definition, array_flip( [ 'type', 'default', 'enum', 'source', 'selector', 'attribute' ] ) );
			}

			$out[] = [
				'name'          => $type->name,
				'title'         => $type->title,
				'description'   => $type->description,
				'dynamic'       => $type->is_dynamic(),
				'attributes'    => $attributes,
				'supports'      => (array) $type->supports,
				'parent'        => $type->parent,
				'ancestor'      => $type->ancestor,
				'allowedBlocks' => $type->allowed_blocks ?? null,
				'styles'        => array_column( (array) $type->styles, 'name' ),
			];
		}

		return [ 'blocks' => $out ];
	}

	/** @return array<string, mixed> */
	public static function getBlockExamples( array $input, Connection $connection ): array {
		$all = self::examples();
		$names = array_values( array_filter( (array) ( $input['names'] ?? [] ), 'is_string' ) );

		if ( [] === $names ) {
			$index = [];

			foreach ( $all['examples'] as $example ) {
				$index[ $example['block'] ][] = $example['name'];
			}

			return [
				'capturedWith' => $all['wordpress'],
				'available'    => $index,
				'hint'         => __( 'Ask again with names, such as ["core/cover","core/columns"], for the markup.', 'blicks-connect' ),
			];
		}

		$examples = array_values( array_filter( $all['examples'], static fn ( array $example ): bool => in_array( $example['block'], $names, true ) || in_array( $example['name'], $names, true ) ) );

		return [
			'capturedWith' => $all['wordpress'],
			'examples'     => $examples,
		];
	}

	/** @return array{WordPress: string, examples: list<array{name: string, block: string, description?: string, markup: string}>} */
	private static function examples(): array {
		$file = dirname( __DIR__, 2 ) . '/' . self::EXAMPLES;
		$data = is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A file inside the plugin.

		$data = is_array( $data ) && isset( $data['examples'] ) ? $data : [
			'wordpress' => '',
			'examples'  => [],
		];

		if ( Kits::available() ) {
			$data['examples'] = array_merge( $data['examples'], Kits::examples() );
		}

		return $data;
	}
}
