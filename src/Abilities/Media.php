<?php
/**
 * Media abilities: list the library, add an image from a public address.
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
 * Two abilities in the media area. Uploads take images only, from public addresses only.
 */
final class Media {

	private const IMAGE_TYPES = [ 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif' ];

	public static function define(): void {
		Registry::define(
			'media-list',
			[
				'label'       => __( 'List media', 'blicks-connect' ),
				'description' => __( 'Images and files in the media library, newest first: id, url, alt text, title, type and size. Use the id and url in image blocks.', 'blicks-connect' ),
				'area'        => 'media',
				'level'       => 'read',
				'readonly'    => true,
				'input'       => Support::object(
					[
						'search'   => [ 'type' => 'string' ],
						'mimeType' => [
							'type'        => 'string',
							'description' => __( 'For example "image".', 'blicks-connect' ),
						],
						'page'     => [
							'type'    => 'integer',
							'minimum' => 1,
						],
						'perPage'  => [
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 100,
						],
					]
				),
				'run'         => [ self::class, 'list' ],
			]
		);

		Registry::define(
			'media-upload-from-url',
			[
				'label'       => __( 'Upload an image from a URL', 'blicks-connect' ),
				'description' => __( 'Download an image (JPEG, PNG, GIF, WebP or AVIF) from a public web address into the media library, with alt text. Addresses on private networks are refused. Returns the new id and url.', 'blicks-connect' ),
				'area'        => 'media',
				'level'       => 'upload',
				'input'       => Support::object(
					[
						'url'   => [
							'type'   => 'string',
							'format' => 'uri',
						],
						'alt'   => [ 'type' => 'string' ],
						'title' => [ 'type' => 'string' ],
					],
					[ 'url', 'alt' ]
				),
				'run'         => [ self::class, 'uploadFromUrl' ],
			]
		);
	}

	/** @return array<string, mixed>|WP_Error */
	public static function list( array $input, Connection $connection ): array|WP_Error {
		if ( ! current_user_can( 'upload_files' ) ) {
			return Registry::denyPost( __( 'The account this connection acts as cannot use the media library.', 'blicks-connect' ) );
		}

		$query = new \WP_Query(
			[
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				's'              => (string) ( $input['search'] ?? '' ),
				'post_mime_type' => (string) ( $input['mimeType'] ?? '' ),
				'paged'          => (int) ( $input['page'] ?? 1 ),
				'posts_per_page' => (int) ( $input['perPage'] ?? 20 ),
				'orderby'        => 'date',
				'order'          => 'DESC',
			]
		);

		$items = [];

		foreach ( $query->posts as $post ) {
			if ( $post instanceof WP_Post ) {
				$items[] = self::describe( $post );
			}
		}

		return [
			'items' => $items,
			'total' => (int) $query->found_posts,
		];
	}

	/** @return array<string, mixed>|WP_Error */
	public static function uploadFromUrl( array $input, Connection $connection ): array|WP_Error {
		if ( ! current_user_can( 'upload_files' ) ) {
			return Registry::denyPost( __( 'The account this connection acts as cannot upload files.', 'blicks-connect' ) );
		}

		$url = (string) ( $input['url'] ?? '' );

		if ( ! self::isPublicUrl( $url ) ) {
			return new WP_Error( 'blicks_connect_url', __( 'Give a public http or https address. Addresses on this server or a private network are refused.', 'blicks-connect' ), [ 'status' => 400 ] );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		// download_url() fetches with wp_safe_remote_get(), which refuses private addresses again
		// after any redirect.
		$file = download_url( $url, 30 );

		if ( is_wp_error( $file ) ) {
			return new WP_Error( 'blicks_connect_download', __( 'The image could not be downloaded: ', 'blicks-connect' ) . $file->get_error_message(), [ 'status' => 400 ] );
		}

		$name = sanitize_file_name( (string) wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );
		$type = wp_check_filetype_and_ext( $file, '' !== $name ? $name : 'image', null );
		$mime = (string) ( $type['type'] ?? '' );

		if ( '' === $mime ) {
			$detected = wp_get_image_mime( $file );
			$mime = is_string( $detected ) ? $detected : '';
		}

		if ( ! in_array( $mime, self::IMAGE_TYPES, true ) || filesize( $file ) > wp_max_upload_size() ) {
			wp_delete_file( $file );

			return new WP_Error( 'blicks_connect_file', __( 'Only JPEG, PNG, GIF, WebP and AVIF images, within the site\'s upload size limit, can be added this way.', 'blicks-connect' ), [ 'status' => 400 ] );
		}

		$extension = (string) wp_get_default_extension_for_mime_type( $mime );
		$extension = '' !== $extension ? $extension : 'jpg';

		if ( '' === $name || ! str_ends_with( strtolower( $name ), '.' . $extension ) ) {
			$name = ( '' !== $name ? pathinfo( $name, PATHINFO_FILENAME ) : 'image' ) . '.' . $extension;
		}

		$id = media_handle_sideload(
			[
				'name'     => $name,
				'tmp_name' => $file,
			],
			0,
			isset( $input['title'] ) ? sanitize_text_field( (string) $input['title'] ) : null
		);

		if ( is_wp_error( $id ) ) {
			wp_delete_file( $file );

			return $id;
		}

		update_post_meta( $id, '_wp_attachment_image_alt', sanitize_text_field( (string) ( $input['alt'] ?? '' ) ) );
		$post = get_post( $id );

		return $post instanceof WP_Post ? self::describe( $post ) : [ 'id' => $id ];
	}

	/**
	 * Is this an http(s) address whose host resolves only to public IP addresses?
	 *
	 * Stricter than core's wp_http_validate_url(), which also lets through the site's own host
	 * whatever it resolves to: on a server reached at a private address, that would let a
	 * connection make the server fetch from its own network.
	 */
	public static function isPublicUrl( string $url ): bool {
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$host = trim( strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ), '[]' );

		if ( ! in_array( $scheme, [ 'http', 'https' ], true ) || '' === $host || false === wp_http_validate_url( $url ) ) {
			return false;
		}

		$ips = filter_var( $host, FILTER_VALIDATE_IP ) ? [ $host ] : gethostbynamel( $host );
		$public = is_array( $ips ) && [] !== $ips;

		foreach ( $public ? $ips : [] as $ip ) {
			if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
				$public = false;
			}
		}

		/**
		 * Filters whether media-upload-from-url may fetch an address. For sandboxes whose DNS
		 * answers with private addresses for every host (WordPress Playground does), to allow the
		 * public hosts they trust.
		 *
		 * @param bool   $public Whether every address the host resolves to is public.
		 * @param string $url    The address asked for.
		 */
		return true === apply_filters( 'blicks_connect_public_url', $public, $url );
	}

	/** @return array<string, mixed> */
	private static function describe( WP_Post $post ): array {
		$meta = wp_get_attachment_metadata( $post->ID );

		return [
			'id'     => $post->ID,
			'url'    => wp_get_attachment_url( $post->ID ),
			'alt'    => (string) get_post_meta( $post->ID, '_wp_attachment_image_alt', true ),
			'title'  => get_the_title( $post ),
			'type'   => $post->post_mime_type,
			'width'  => is_array( $meta ) ? ( $meta['width'] ?? null ) : null,
			'height' => is_array( $meta ) ? ( $meta['height'] ?? null ) : null,
		];
	}
}
