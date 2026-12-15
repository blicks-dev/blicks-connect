<?php
/**
 * Setting up a whole site: its colours and fonts, its name and tagline, and its front page.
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
 * `blicks-connect/site-styles-get`, `site-styles-set` and `site-identity-set`.
 *
 * All three are site-wide, so all three need the connection's account to be an administrator
 * (`manage_options`) on top of the connection's own areas: a connection never does more than its
 * account can. Colours and fonts are Blicks' design system, so they need Blicks active. Setting
 * the front page changes what every visitor sees first, so it also needs live content access, and
 * the page must be published and one this connection covers.
 */
final class SiteSetup {

	/** The type-role property a connection may set. Sizes, weights and spacing stay with the site. */
	private const ROLE_PROPS = [ 'fontFamily' ];

	private const HEX = '/^#[0-9a-fA-F]{6}$/';

	public static function define(): void {
		Registry::define(
			'site-styles-get',
			[
				'label'       => __( 'Read colours and fonts', 'blicks-connect' ),
				'description' => __( 'The site\'s Blicks design system colours (token slug => hex) and the fonts it can use (slugs), for choosing a look before building pages. Needs Blicks active.', 'blicks-connect' ),
				'area'        => 'design',
				'level'       => 'read',
				'readonly'    => true,
				'input'       => Support::object( [] ),
				'run'         => [ self::class, 'get' ],
			]
		);

		Registry::define(
			'site-styles-set',
			[
				'label'       => __( 'Set colours and fonts', 'blicks-connect' ),
				'description' => __( 'Save colours and fonts site-wide in the Blicks design system, as its Save button does. colors: token slug => #rrggbb. typeRoles: role (display, h1-h6, body, lead, small, caption) => { fontFamily: a font slug from site-styles-get }. Every page that uses the tokens changes at once.', 'blicks-connect' ),
				'area'        => 'design',
				'level'       => 'write',
				'input'       => Support::object(
					[
						'colors'    => [
							'type'                 => 'object',
							'additionalProperties' => [ 'type' => 'string' ],
						],
						'typeRoles' => [
							'type'                 => 'object',
							'additionalProperties' => [ 'type' => 'object' ],
						],
					]
				),
				'run'         => [ self::class, 'set' ],
			]
		);

		Registry::define(
			'site-identity-set',
			[
				'label'       => __( 'Set the site name and front page', 'blicks-connect' ),
				'description' => __( 'Change the site name (title), the tagline, and which published page is the front page. The front page needs live content access.', 'blicks-connect' ),
				'area'        => 'design',
				'level'       => 'write',
				'input'       => Support::object(
					[
						'title'       => [ 'type' => 'string' ],
						'tagline'     => [ 'type' => 'string' ],
						'frontPageId' => Support::id( __( 'A published page to show as the front page.', 'blicks-connect' ) ),
					]
				),
				'run'         => [ self::class, 'identity' ],
			]
		);
	}

	private static function admin(): ?WP_Error {
		return current_user_can( 'manage_options' ) ? null : Registry::denyPost( __( 'The account this connection acts as is not an administrator, so it cannot change site-wide settings.', 'blicks-connect' ) );
	}

	private static function blicks(): ?WP_Error {
		return null !== Blicks::version() ? null : new WP_Error( 'blicks_connect_no_blicks', __( 'Colours and fonts are kept by the Blicks plugin, which is not active on this site.', 'blicks-connect' ), [ 'status' => 400 ] );
	}

	/** @return array<string, mixed>|WP_Error */
	public static function get( array $input, Connection $connection ): array|WP_Error {
		$refused = self::blicks() ?? self::admin();

		if ( null !== $refused ) {
			return $refused;
		}

		$system = Support::rest( 'GET', '/blicks/v1/design-system' );

		if ( is_wp_error( $system ) ) {
			return $system;
		}

		$fonts = [];

		foreach ( (array) ( $system['fontLibrary'] ?? [] ) as $font ) {
			if ( is_array( $font ) && is_string( $font['slug'] ?? null ) && '' !== $font['slug'] ) {
				$fonts[] = $font['slug'];
			}
		}

		$colors = [];

		foreach ( (array) ( $system['values']['color'] ?? [] ) as $slug => $value ) {
			if ( is_string( $slug ) && is_string( $value ) ) {
				$colors[ $slug ] = $value;
			}
		}

		return [
			'fonts'  => $fonts,
			'colors' => $colors,
		];
	}

	/**
	 * The design-system change from an ability's input: hex colours only, and only the font of a
	 * known role. Blicks checks the slugs and roles again when it saves.
	 *
	 * @return array{tokens?: array{color: array<string, string>}, typeRoles?: array<string, array<string, string>>}|WP_Error
	 */
	public static function payload( array $input ): array|WP_Error {
		$out = [];
		$colors = [];

		foreach ( (array) ( $input['colors'] ?? [] ) as $slug => $value ) {
			if ( ! is_string( $slug ) || '' === sanitize_key( $slug ) || ! is_string( $value ) || 1 !== preg_match( self::HEX, $value ) ) {
				return new WP_Error( 'blicks_connect_color', __( 'Each colour needs a token slug and a #rrggbb value.', 'blicks-connect' ), [ 'status' => 400 ] );
			}
			$colors[ sanitize_key( $slug ) ] = strtolower( $value );
		}

		if ( [] !== $colors ) {
			$out['tokens'] = [ 'color' => $colors ];
		}

		$roles = [];

		foreach ( (array) ( $input['typeRoles'] ?? [] ) as $role => $props ) {
			if ( ! is_string( $role ) || ! is_array( $props ) ) {
				continue;
			}
			foreach ( self::ROLE_PROPS as $prop ) {
				if ( is_string( $props[ $prop ] ?? null ) && '' !== $props[ $prop ] ) {
					$roles[ sanitize_key( $role ) ][ $prop ] = sanitize_text_field( $props[ $prop ] );
				}
			}
		}

		if ( [] !== $roles ) {
			$out['typeRoles'] = $roles;
		}

		if ( [] === $out ) {
			return new WP_Error( 'blicks_connect_nothing', __( 'Give colours or fonts to set.', 'blicks-connect' ), [ 'status' => 400 ] );
		}

		return $out;
	}

	/** @return array<string, mixed>|WP_Error */
	public static function set( array $input, Connection $connection ): array|WP_Error {
		$refused = self::blicks() ?? self::admin();

		if ( null !== $refused ) {
			return $refused;
		}

		$payload = self::payload( $input );

		if ( is_wp_error( $payload ) ) {
			return $payload;
		}

		$saved = Support::rest( 'PATCH', '/blicks/v1/design-system', $payload );

		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return [
			'colors'    => array_keys( $payload['tokens']['color'] ?? [] ),
			'typeRoles' => array_keys( $payload['typeRoles'] ?? [] ),
		];
	}

	/** @return array<string, mixed>|WP_Error */
	public static function identity( array $input, Connection $connection ): array|WP_Error {
		$refused = self::admin();

		if ( null !== $refused ) {
			return $refused;
		}

		$settings = [];

		if ( isset( $input['title'] ) ) {
			$settings['title'] = sanitize_text_field( (string) $input['title'] );
		}

		if ( isset( $input['tagline'] ) ) {
			$settings['description'] = sanitize_text_field( (string) $input['tagline'] );
		}

		$front = (int) ( $input['frontPageId'] ?? 0 );

		if ( $front > 0 ) {
			if ( ! $connection->profile->allows( 'content', 'live' ) ) {
				return Registry::denyPost( __( 'Choosing the front page needs live content access. The site owner can change that under Settings → Blicks Connect.', 'blicks-connect' ) );
			}

			$page = get_post( $front );

			if ( null === $page || 'page' !== $page->post_type || 'publish' !== $page->post_status ) {
				return new WP_Error( 'blicks_connect_front', __( 'The front page must be a published page.', 'blicks-connect' ), [ 'status' => 400 ] );
			}

			if ( ! $connection->profile->allowsPost( $page->post_type, $page->ID, $page->post_status, 'read' ) ) {
				return Registry::denyPost( __( 'That page is not one this connection covers.', 'blicks-connect' ) );
			}

			$settings['show_on_front'] = 'page';
			$settings['page_on_front'] = $front;
		}

		if ( [] === $settings ) {
			return new WP_Error( 'blicks_connect_nothing', __( 'Give a title, tagline or front page to set.', 'blicks-connect' ), [ 'status' => 400 ] );
		}

		$saved = Support::rest( 'POST', '/wp/v2/settings', $settings );

		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return [
			'title'       => (string) get_option( 'blogname' ),
			'tagline'     => (string) get_option( 'blogdescription' ),
			'frontPageId' => 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : null,
		];
	}
}
