<?php
/**
 * What the server can check about block markup an agent writes.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\Abilities;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The server-side half of the markup check (the spec's layer 2).
 *
 * WordPress accepts a static block only if its HTML matches what the block's JavaScript `save()`
 * would write, and PHP cannot run `save()`. What PHP can check, it does, and any failure refuses
 * the whole write:
 *
 * - the write stays under {@see self::MAX_BLOCKS};
 * - there is no loose HTML between blocks (the editor would turn it into a Classic block);
 * - every block is registered on this site;
 * - attributes kept in the block comment have the types `block.json` declares;
 * - with Blicks Kits active, a block that shows one trip has a trip around it ({@see Kits::problems()}).
 *
 * The content is then stored in WordPress's own serialisation, so the comment JSON is canonical.
 * Core's kses filters still run on save for an account without `unfiltered_html`;
 * {@see Support::savedNote()} reports when they changed anything. The full check, in the editor, is
 * the client's (see `preview-editor-link`).
 */
final class Markup {

	public const MAX_BLOCKS = 1500;

	/**
	 * The result of a check: canonical markup and the number of blocks, or why it was refused.
	 *
	 * @param string $postType The post type written to, '' when unknown (a template part, a menu).
	 */
	public static function check( string $content, string $postType = '' ): array|WP_Error {
		$blocks = parse_blocks( $content );
		$problems = [];
		$count = 0;

		self::walk( $blocks, '', $problems, $count );
		array_push( $problems, ...Kits::problems( $blocks, $postType ) );

		if ( $count > self::MAX_BLOCKS ) {
			/* translators: 1: number of blocks written, 2: the limit. */
			array_unshift( $problems, sprintf( __( '%1$d blocks is more than the %2$d one write may hold. Split the page or write it in parts.', 'blicks-connect' ), $count, self::MAX_BLOCKS ) );
		}

		if ( [] !== $problems ) {
			return new WP_Error(
				'blicks_connect_markup',
				__( 'The block markup was refused; nothing was saved.', 'blicks-connect' ),
				[
					'status'   => 400,
					'problems' => array_slice( $problems, 0, 20 ),
				]
			);
		}

		return [
			'content' => serialize_blocks( $blocks ),
			'blocks'  => $count,
		];
	}

	/**
	 * @param array<int, array<string, mixed>> $blocks
	 * @param list<string>                     $problems
	 */
	private static function walk( array $blocks, string $path, array &$problems, int &$count ): void {
		$registry = \WP_Block_Type_Registry::get_instance();

		foreach ( $blocks as $index => $block ) {
			$name = $block['blockName'] ?? null;
			$where = '' === $path ? (string) $index : $path . '.' . $index;

			if ( null === $name ) {
				if ( '' !== trim( (string) ( $block['innerHTML'] ?? '' ) ) ) {
					/* translators: %s: position of the block, such as "2" or "0.3". */
					$problems[] = sprintf( __( 'At %s: HTML outside any block. Wrap it in a block, such as core/html or core/paragraph.', 'blicks-connect' ), $where );
				}

				continue;
			}

			++$count;
			$type = $registry->get_registered( $name );

			if ( null === $type ) {
				/* translators: 1: position, 2: block name. */
				$problems[] = sprintf( __( 'At %1$s: %2$s is not a block on this site. List the blocks with site-list-blocks.', 'blicks-connect' ), $where, $name );
			} else {
				foreach ( self::attributeProblems( $type, (array) ( $block['attrs'] ?? [] ) ) as $problem ) {
					/* translators: 1: position, 2: block name, 3: what is wrong. */
					$problems[] = sprintf( __( 'At %1$s (%2$s): %3$s', 'blicks-connect' ), $where, $name, $problem );
				}
			}

			self::walk( (array) ( $block['innerBlocks'] ?? [] ), $where, $problems, $count );
		}
	}

	/**
	 * Attributes in the comment whose type does not match the block's schema. Attributes the block
	 * reads from its HTML (`source`) are not in the comment and are not checked here. Unknown
	 * attributes are left alone: block supports (style, className, layout…) add many.
	 *
	 * @param array<string, mixed> $attrs
	 * @return list<string>
	 */
	public static function attributeProblems( \WP_Block_Type $type, array $attrs ): array {
		$problems = [];
		$schema = (array) $type->attributes;

		foreach ( $attrs as $key => $value ) {
			$definition = $schema[ $key ] ?? null;

			if ( ! is_array( $definition ) || isset( $definition['source'] ) || ! isset( $definition['type'] ) ) {
				continue;
			}

			$valid = rest_validate_value_from_schema( $value, array_intersect_key( $definition, array_flip( [ 'type', 'enum', 'items', 'properties' ] ) ), $key );

			if ( is_wp_error( $valid ) ) {
				$problems[] = $valid->get_error_message();
			}
		}

		return $problems;
	}
}
