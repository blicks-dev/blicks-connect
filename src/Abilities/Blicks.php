<?php
/**
 * The Blicks plugin's own abilities, offered through this connection when Blicks is active.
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
 * `blicks-connect/blicks-*`: Blicks' block catalog, design system, validator and layout tools,
 * gated by this connection's access areas instead of Blicks' own MCP switch.
 *
 * Blicks declares who may call each ability (`permission` in `CoreAbilities::all()`) and its own
 * provider turns that into a callback behind Blicks' MCP switch. That callback is not used here:
 * the abilities' execute callbacks carry no check of their own, so every gate is applied below, by
 * area, by post and by the connection's account. A permission form this file does not know is
 * left out rather than guessed at.
 *
 * Blicks' ability table is internal to Blicks, not an API. When the class or method is missing,
 * or an entry is not shaped as expected, nothing is offered and nothing fails.
 */
final class Blicks {

	/** Ability names here are `blicks-` plus Blicks' own short name, e.g. `blicks-get-post-layout`. */
	public const NAME_PREFIX = 'blicks-';

	private const SOURCE = '\\Blicks\\Ai\\Abilities\\CoreAbilities';

	/** Statuses that put a post in front of visitors (or editors, for private). */
	private const PUBLIC_STATUSES = [ 'publish', 'future', 'private' ];

	public static function define(): void {
		foreach ( self::plan( self::source() ) as $name => $definition ) {
			Registry::define( $name, $definition );
		}
	}

	/** Is the Blicks ability table there to offer? */
	public static function available(): bool {
		return [] !== self::source();
	}

	/** The Blicks version, when Blicks is active. */
	public static function version(): ?string {
		return defined( 'BLICKS_VERSION' ) && is_string( BLICKS_VERSION ) ? BLICKS_VERSION : null;
	}

	/** @return array<string, array<string, mixed>> Blicks' ability table, or nothing. */
	private static function source(): array {
		if ( ! class_exists( self::SOURCE ) || ! method_exists( self::SOURCE, 'all' ) ) {
			return [];
		}

		$all = call_user_func( [ self::SOURCE, 'all' ] );

		return is_array( $all ) ? $all : [];
	}

	/**
	 * Connect definitions for Blicks' abilities: short name => definition for {@see Registry::define()}.
	 *
	 * @param array<string, mixed> $abilities Blicks' table: `blicks/name` => registration args.
	 * @return array<string, array<string, mixed>>
	 */
	public static function plan( array $abilities ): array {
		$out = [];

		foreach ( $abilities as $full => $args ) {
			if ( ! is_string( $full ) || ! str_starts_with( $full, 'blicks/' ) || ! is_array( $args ) || ! is_callable( $args['execute_callback'] ?? null ) ) {
				continue;
			}

			$short = substr( $full, strlen( 'blicks/' ) );
			$readonly = (bool) ( $args['meta']['annotations']['readonly'] ?? false );
			$gate = self::gate( $short, $args['permission'] ?? null, $readonly );

			if ( null === $gate ) {
				continue;
			}

			$definition = [
				'label'       => is_string( $args['label'] ?? null ) ? $args['label'] : $short,
				'description' => is_string( $args['description'] ?? null ) ? $args['description'] : '',
				'area'        => $gate['area'],
				'level'       => $gate['level'],
				'readonly'    => $readonly,
				'destructive' => (bool) ( $args['meta']['annotations']['destructive'] ?? false ),
				'run'         => self::runner( $gate, $args['execute_callback'] ),
			];

			if ( is_array( $args['input_schema'] ?? null ) ) {
				$definition['input'] = $args['input_schema'];
			}

			if ( is_array( $args['output_schema'] ?? null ) ) {
				$definition['output'] = $args['output_schema'];
			}

			$out[ self::NAME_PREFIX . $short ] = $definition;
		}

		return $out;
	}

	/**
	 * The area, level and post check a Blicks permission maps to, or null to leave it out.
	 *
	 * - a read capability → content read (and `list-posts` is narrowed to covered posts);
	 * - `manage_options` → design write, plus the capability itself;
	 * - a per-post capability → the post check, at read or drafts, or at live when the requested
	 *   status would make the post public;
	 * - a post type's create capability → content drafts, as for a new draft.
	 *
	 * @return array{area: string, level: string, check: string, arg?: string, publishArg?: string, typeArg?: string}|null
	 */
	public static function gate( string $short, mixed $permission, bool $readonly ): ?array {
		if ( 'manage_options' === $permission ) {
			return [
				'area'  => 'design',
				'level' => 'write',
				'check' => 'manage_options',
			];
		}

		if ( is_string( $permission ) ) {
			// A site-wide capability on a tool that writes would bypass the post check: leave it out.
			if ( ! $readonly ) {
				return null;
			}

			return [
				'area'  => 'content',
				'level' => 'read',
				'check' => 'list-posts' === $short ? 'list' : 'none',
			];
		}

		if ( ! is_array( $permission ) ) {
			return null;
		}

		if ( 'edit_post' === ( $permission['cap'] ?? null ) && is_string( $permission['arg'] ?? null ) ) {
			$gate = [
				'area'  => 'content',
				'level' => $readonly ? 'read' : 'drafts',
				'check' => 'post',
				'arg'   => $permission['arg'],
			];

			if ( is_string( $permission['publishArg'] ?? null ) ) {
				$gate['publishArg'] = $permission['publishArg'];
			}

			return $gate;
		}

		if ( 'create_posts' === ( $permission['typeCap'] ?? null ) && is_string( $permission['typeArg'] ?? null ) ) {
			return [
				'area'    => 'content',
				'level'   => 'drafts',
				'check'   => 'create',
				'typeArg' => $permission['typeArg'],
			];
		}

		return null;
	}

	/**
	 * @param array{area: string, level: string, check: string, arg?: string, publishArg?: string, typeArg?: string} $gate
	 */
	private static function runner( array $gate, callable $execute ): callable {
		return static function ( array $input, Connection $connection ) use ( $gate, $execute ): mixed {
			$refusal = self::refusal( $gate, $input, $connection );

			if ( null !== $refusal ) {
				return $refusal;
			}

			$result = $execute( $input );

			return 'list' === $gate['check'] && is_array( $result ) ? self::narrow( $result, $connection ) : $result;
		};
	}

	/**
	 * Why this connection may not run the ability with this input, or null when it may.
	 *
	 * @param array{area: string, level: string, check: string, arg?: string, publishArg?: string, typeArg?: string} $gate
	 */
	public static function refusal( array $gate, array $input, Connection $connection ): ?WP_Error {
		switch ( $gate['check'] ) {
			case 'manage_options':
				return current_user_can( 'manage_options' ) ? null : Registry::denyPost( __( 'The account this connection acts as cannot change site-wide settings.', 'blicks-connect' ) );

			case 'list':
				$type = is_string( $input['postType'] ?? null ) ? $input['postType'] : 'page';

				return in_array( $type, $connection->profile->postTypes(), true ) ? null : Registry::denyPost( __( 'This connection does not cover that post type.', 'blicks-connect' ) );

			case 'post':
				$id = (int) ( $input[ $gate['arg'] ?? 'id' ] ?? 0 );
				$status = isset( $gate['publishArg'] ) && is_string( $input[ $gate['publishArg'] ] ?? null ) ? $input[ $gate['publishArg'] ] : null;
				$public = null !== $status && in_array( $status, self::PUBLIC_STATUSES, true );
				$post = Support::post( $id, $public ? 'live' : $gate['level'], $connection );

				if ( is_wp_error( $post ) ) {
					return $post;
				}

				if ( ! self::blicksAllowsType( $post->post_type ) ) {
					return Registry::denyPost( __( 'Blicks does not work on that kind of post.', 'blicks-connect' ) );
				}

				if ( $public && ! current_user_can( 'publish_post', $post->ID ) ) {
					return Registry::denyPost( __( 'The account this connection acts as cannot publish this post.', 'blicks-connect' ) );
				}

				return null;

			case 'create':
				$type = is_string( $input[ $gate['typeArg'] ?? 'postType' ] ?? null ) ? $input[ $gate['typeArg'] ?? 'postType' ] : 'page';

				if ( ! in_array( $type, $connection->profile->postTypes(), true ) ) {
					return Registry::denyPost( __( 'This connection does not cover that post type.', 'blicks-connect' ) );
				}

				if ( [] !== $connection->profile->postIds() ) {
					return Registry::denyPost( __( 'This connection is limited to certain posts, so it cannot create new ones.', 'blicks-connect' ) );
				}

				$object = get_post_type_object( $type );

				return null !== $object && current_user_can( $object->cap->create_posts ) ? null : Registry::denyPost( __( 'The account this connection acts as cannot create that kind of post.', 'blicks-connect' ) );

			case 'none':
				return null;
		}

		return Registry::denyPost( __( 'This connection cannot use that ability.', 'blicks-connect' ) );
	}

	/**
	 * `list-posts` without the posts this connection does not cover. Counts are recomputed so they
	 * reveal nothing past the profile.
	 *
	 * @param array<string, mixed> $result
	 * @return array<string, mixed>
	 */
	public static function narrow( array $result, Connection $connection ): array {
		if ( ! is_array( $result['posts'] ?? null ) ) {
			return $result;
		}

		$type = is_string( $result['postType'] ?? null ) ? $result['postType'] : 'page';
		$kept = array_values(
			array_filter(
				$result['posts'],
				static fn ( mixed $row ): bool => is_array( $row )
					&& $connection->profile->allowsPost( $type, (int) ( $row['id'] ?? 0 ), (string) ( $row['status'] ?? '' ), 'read' )
			)
		);

		$result['posts'] = $kept;

		if ( [] !== $connection->profile->postIds() ) {
			$result['total'] = count( $kept );
		}

		return $result;
	}

	/** Blicks keeps its own list of post types an agent may touch; respect it where it exists. */
	private static function blicksAllowsType( string $type ): bool {
		$posts = '\\Blicks\\Mcp\\Posts';

		if ( ! class_exists( $posts ) || ! method_exists( $posts, 'isAllowedType' ) ) {
			return true;
		}

		return (bool) call_user_func( [ $posts, 'isAllowedType' ], $type );
	}
}
