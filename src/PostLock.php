<?php
/**
 * Marks a post while a connected app is working on it.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A post lock for apps.
 *
 * WordPress's own lock (`_edit_lock`) is ignored for the account that holds it, and a connection
 * usually acts as the same account the site owner edits with. So an app's work is marked
 * separately, in {@see self::META}, and the block editor shows a notice and holds saving while the
 * mark is fresh. Core's lock is taken too when no other account's editor holds it, so other
 * accounts get WordPress's usual "currently editing" dialog.
 *
 * The mark lapses after {@see self::TTL} unless the app refreshes it, so an app that stops
 * mid-task leaves nothing behind for long.
 */
final class PostLock {

	public const META = '_blicks_connect_lock';

	public const TTL = 180;

	public static function register(): void {
		add_filter( 'heartbeat_received', [ self::class, 'heartbeat' ], 10, 2 );
		add_action( 'enqueue_block_editor_assets', [ self::class, 'editorAssets' ] );
	}

	/**
	 * The mark while it is fresh.
	 *
	 * @return array{by: string, user: int, until: int, edit_lock: string}|null
	 */
	public static function mark( int $postId ): ?array {
		$mark = get_post_meta( $postId, self::META, true );

		return is_array( $mark ) && (int) ( $mark['until'] ?? 0 ) > time() ? $mark : null;
	}

	/**
	 * Who has the post open in the editor, by core's lock, unless that lock is the app's own.
	 *
	 * @return array{user: string, self: bool, seconds: int}|null
	 */
	public static function editor( int $postId, ?array $mark = null ): ?array {
		$raw   = (string) get_post_meta( $postId, '_edit_lock', true );
		$parts = explode( ':', $raw );

		if ( 2 !== count( $parts ) || ( null !== $mark && ( $mark['edit_lock'] ?? '' ) === $raw ) ) {
			return null;
		}

		$age = time() - (int) $parts[0];
		/** This filter is documented in wp-admin/includes/post.php */
		$window = (int) apply_filters( 'wp_check_post_lock_window', 150 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter, read the way core reads it.
		$user   = get_userdata( (int) $parts[1] );

		if ( $age > $window || ! $user ) {
			return null;
		}

		return [
			'user'    => $user->display_name,
			'self'    => get_current_user_id() === $user->ID,
			'seconds' => max( 0, $age ),
		];
	}

	/** @return array{held: bool, until: string|null, editor: array<string, mixed>|null} */
	public static function state( int $postId ): array {
		$mark = self::mark( $postId );

		return [
			'held'   => null !== $mark,
			'until'  => null !== $mark ? gmdate( 'c', (int) $mark['until'] ) : null,
			'editor' => self::editor( $postId, $mark ),
		];
	}

	/** Take or refresh the mark, and core's lock unless another account's editor holds it. */
	public static function take( int $postId, string $by ): array {
		$mark     = self::mark( $postId );
		$editor   = self::editor( $postId, $mark );
		$editLock = $mark['edit_lock'] ?? '';

		if ( null === $editor || $editor['self'] ) {
			// What wp_set_post_lock() writes; that function lives in an admin-only file.
			$editLock = time() . ':' . get_current_user_id();
			update_post_meta( $postId, '_edit_lock', $editLock );
		}

		update_post_meta(
			$postId,
			self::META,
			[
				'by'        => $by,
				'user'      => get_current_user_id(),
				'until'     => time() + self::TTL,
				'edit_lock' => $editLock,
			]
		);

		// Who was in the editor before the take: afterwards core's lock is the app's own.
		return array_merge( self::state( $postId ), [ 'editor' => $editor ] );
	}

	/** Lift the mark, and core's lock while it is still the one the app wrote. */
	public static function release( int $postId ): array {
		$mark = get_post_meta( $postId, self::META, true );

		if ( is_array( $mark ) && '' !== ( $mark['edit_lock'] ?? '' ) && get_post_meta( $postId, '_edit_lock', true ) === $mark['edit_lock'] ) {
			delete_post_meta( $postId, '_edit_lock' );
		}

		delete_post_meta( $postId, self::META );

		return self::state( $postId );
	}

	/**
	 * Each editor heartbeat asks whether an app is still at work on the post it shows.
	 *
	 * @param array<string, mixed> $response
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	public static function heartbeat( array $response, array $data ): array {
		$id = absint( $data['blicks_connect_lock'] ?? 0 );

		if ( $id > 0 && current_user_can( 'edit_post', $id ) ) {
			$mark = self::mark( $id );

			$response['blicks_connect_lock'] = null !== $mark ? [ 'by' => (string) $mark['by'] ] : false;
		}

		return $response;
	}

	/** The notice in the block editor, and the hold on saving, while the mark is fresh. */
	public static function editorAssets(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$post   = get_post();

		if ( null === $screen || 'post' !== $screen->base || ! $post instanceof \WP_Post ) {
			return;
		}

		$mark = self::mark( $post->ID );

		wp_enqueue_script( 'heartbeat' );
		wp_add_inline_script(
			'wp-edit-post',
			'window.blicksConnectLock = ' . wp_json_encode(
				[
					'post' => $post->ID,
					'by'   => null !== $mark ? (string) $mark['by'] : '',
					'text' => [
						/* translators: %s: the name of the connected app. */
						'busy'   => __( '%s is working on this page. Saving here now would overwrite its changes, so saving is paused until it finishes.', 'blicks-connect' ),
						'anyway' => __( 'Edit anyway', 'blicks-connect' ),
						'done'   => __( 'Finished. Reload to see the latest version.', 'blicks-connect' ),
						'reload' => __( 'Reload', 'blicks-connect' ),
					],
				]
			) . ';' . self::editorScript()
		);
	}

	public static function editorScript(): string {
		return <<<'JS'
( function () {
	var state = window.blicksConnectLock, held = false, wasHeld = false, overridden = false;
	var notices = function () { return wp.data.dispatch( 'core/notices' ); };
	var editor = function () { return wp.data.dispatch( 'core/editor' ); };
	function hold( by ) {
		held = wasHeld = true;
		if ( overridden ) { return; }
		editor().lockPostSaving( 'blicks-connect-lock' );
		notices().createWarningNotice( state.text.busy.replace( '%s', by ), {
			id: 'blicks-connect-lock', isDismissible: false,
			actions: [ { label: state.text.anyway, onClick: function () {
				overridden = true;
				editor().unlockPostSaving( 'blicks-connect-lock' );
				notices().removeNotice( 'blicks-connect-lock' );
			} } ]
		} );
	}
	function free() {
		held = false;
		editor().unlockPostSaving( 'blicks-connect-lock' );
		notices().removeNotice( 'blicks-connect-lock' );
		if ( wasHeld ) {
			wasHeld = false;
			notices().createInfoNotice( state.text.done, {
				id: 'blicks-connect-lock-done',
				actions: [ { label: state.text.reload, onClick: function () { window.location.reload(); } } ]
			} );
		}
	}
	wp.domReady( function () {
		if ( state.by ) { hold( state.by ); }
		jQuery( document ).on( 'heartbeat-send', function ( e, data ) { data.blicks_connect_lock = state.post; } );
		jQuery( document ).on( 'heartbeat-tick', function ( e, data ) {
			if ( ! ( 'blicks_connect_lock' in data ) ) { return; }
			if ( data.blicks_connect_lock && ! held ) { overridden = false; hold( data.blicks_connect_lock.by ); }
			else if ( ! data.blicks_connect_lock && held ) { free(); }
		} );
	} );
} )();
JS;
	}
}
