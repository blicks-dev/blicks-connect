<?php
/**
 * The parts of a site a connection can be given, and the levels of each.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The catalogue of access areas.
 *
 * Every area has an ordered list of levels, lowest first, and `off` is always the lowest. An
 * ability names the area and the least level it needs; a connection passes when its level for
 * that area ranks at least as high. Plugins, themes, users and file editing are not areas and
 * never will be: no connection can be given them.
 */
final class Areas {

	public const OFF = 'off';

	/**
	 * Built-in areas: slug => levels, lowest first. Labels come from {@see self::label()}.
	 *
	 * Content's `drafts` sits between `read` and `live`: the connection may create drafts and edit
	 * posts that are not published, and nothing it does is visible to visitors until a person
	 * publishes.
	 */
	private const BUILT_IN = [
		'content'  => [ 'off', 'read', 'drafts', 'live' ],
		'design'   => [ 'off', 'read', 'write' ],
		'menus'    => [ 'off', 'read', 'write' ],
		'media'    => [ 'off', 'read', 'upload' ],
		'settings' => [ 'off', 'read', 'write' ],
	];

	/**
	 * Every area, built-in first, then any an add-on registers through the
	 * `blicks_connect_areas` filter. An add-on area is on or off.
	 *
	 * @return array<string, array{label: string, levels: list<string>}>
	 */
	public static function all(): array {
		$areas = [];

		foreach ( self::BUILT_IN as $slug => $levels ) {
			$areas[ $slug ] = [
				'label'  => self::label( $slug ),
				'levels' => $levels,
			];
		}

		/**
		 * Add-on areas: slug => label. An add-on area has two levels, off and on, and cannot
		 * replace a built-in one.
		 *
		 * @param array<string, string> $extra
		 */
		$extra = apply_filters( 'blicks_connect_areas', [] );

		foreach ( is_array( $extra ) ? $extra : [] as $slug => $label ) {
			$slug = is_string( $slug ) ? sanitize_key( $slug ) : '';

			if ( '' === $slug || isset( $areas[ $slug ] ) ) {
				continue;
			}

			$areas[ $slug ] = [
				'label'  => is_string( $label ) && '' !== $label ? $label : $slug,
				'levels' => [ self::OFF, 'on' ],
			];
		}

		return $areas;
	}

	private static function label( string $slug ): string {
		return match ( $slug ) {
			'content'  => __( 'Content', 'blicks-connect' ),
			'design'   => __( 'Site design', 'blicks-connect' ),
			'menus'    => __( 'Menus', 'blicks-connect' ),
			'media'    => __( 'Media', 'blicks-connect' ),
			'settings' => __( 'Settings', 'blicks-connect' ),
			default    => $slug,
		};
	}

	/** A level's name for people. */
	public static function levelLabel( string $level ): string {
		return match ( $level ) {
			'off'    => __( 'Off', 'blicks-connect' ),
			'read'   => __( 'Read', 'blicks-connect' ),
			'drafts' => __( 'Drafts only', 'blicks-connect' ),
			'live'   => __( 'Live', 'blicks-connect' ),
			'write'  => __( 'Write', 'blicks-connect' ),
			'upload' => __( 'Upload', 'blicks-connect' ),
			'on'     => __( 'On', 'blicks-connect' ),
			default  => $level,
		};
	}

	public static function exists( string $area ): bool {
		return isset( self::all()[ $area ] );
	}

	/** @return list<string> */
	public static function levels( string $area ): array {
		return self::all()[ $area ]['levels'] ?? [ self::OFF ];
	}

	/** A level's rank within its area, or -1 when the area has no such level. */
	public static function rank( string $area, string $level ): int {
		$at = array_search( $level, self::levels( $area ), true );

		return false === $at ? -1 : (int) $at;
	}

	public static function isLevel( string $area, string $level ): bool {
		return self::rank( $area, $level ) >= 0;
	}
}
