<?php
/**
 * The block picker printed on a signed draft preview, for an app on this computer that frames it.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\Preview;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lets a local app that shows a draft preview in a frame point at a block and try new wording in
 * place, so a person can say "this heading" instead of describing it.
 *
 * **When it prints:** only on a request {@see DraftPreview::open()} accepted — a signed, unexpired
 * draft preview link — and only while the `blicks_connect_preview_picker` filter says yes. On any
 * other page of the site, nothing is printed.
 *
 * **What it does:** nothing by itself. The script (`resources/picker.js`) answers only the window
 * that frames the page, and only when that window is on this computer (127.0.0.1, localhost or
 * [::1]). It reports the clicked block's id, kind and first words, and wording typed into a block;
 * it can show new wording in the open page. It saves nothing and sends nothing anywhere else.
 */
final class Picker {

	/** The script file, relative to the plugin's root. */
	public const FILE = 'resources/picker.js';

	/** The `id` of the printed script tag. */
	public const HANDLE = 'blicks-connect-picker';

	/** Whether this request is a draft preview Connect opened. */
	private static bool $armed = false;

	/** Called by {@see DraftPreview} once it has accepted this request's token. */
	public static function arm(): void {
		self::$armed = true;
	}

	/** Back to a request that is not a preview. For tests. */
	public static function reset(): void {
		self::$armed = false;
	}

	/** Should this request carry the picker? */
	public static function wanted(): bool {
		/**
		 * Whether a signed draft preview carries the block picker for a local app that frames it.
		 *
		 * @param bool $on Default true.
		 */
		return self::$armed && true === apply_filters( 'blicks_connect_preview_picker', true );
	}

	/** The script, or an empty string when this request should not carry it. */
	public static function script(): string {
		if ( ! self::wanted() ) {
			return '';
		}

		$file = dirname( __DIR__, 2 ) . '/' . self::FILE;
		$js = is_readable( $file ) ? file_get_contents( $file ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a file of this plugin.

		return is_string( $js ) ? $js : '';
	}

	/** On `wp_footer`: print the script when this request should carry it. */
	public static function print(): void {
		$js = self::script();

		if ( '' !== $js ) {
			wp_print_inline_script_tag( $js, [ 'id' => self::HANDLE ] );
		}
	}
}
