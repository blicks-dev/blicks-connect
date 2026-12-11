<?php
/**
 * PHPUnit bootstrap for the unit suite.
 *
 * Unit tests run without WordPress: the few core functions the tested classes call are stubbed
 * here.
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
	define( 'HOUR_IN_SECONDS', 3600 );
}

if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( string $text, string $domain = 'default' ): string { // phpcs:ignore
		return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = 'default' ): string { // phpcs:ignore
		return $text;
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( string $key ): string { // phpcs:ignore
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) );
	}
}

/** `$GLOBALS['blicks_connect_test_filters'][ $hook ]`, when set, is a callable applied to the value. */
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed { // phpcs:ignore
		$filter = $GLOBALS['blicks_connect_test_filters'][ $hook ] ?? null;
		return is_callable( $filter ) ? $filter( $value, ...$args ) : $value;
	}
}

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( string $url, int $component = -1 ): mixed { // phpcs:ignore
		return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
	}
}

/** `$GLOBALS['blicks_connect_test_home']` sets home_url()'s base. No rest_url() stub on purpose. */
if ( ! function_exists( 'home_url' ) ) {
	function home_url( string $path = '' ): string { // phpcs:ignore
		return rtrim( $GLOBALS['blicks_connect_test_home'] ?? 'https://example.test', '/' ) . '/' . ltrim( $path, '/' );
	}
	function rest_get_url_prefix(): string { // phpcs:ignore
		return 'wp-json';
	}
	function untrailingslashit( string $value ): string { // phpcs:ignore
		return rtrim( $value, '/\\' );
	}
	function wp_unslash( mixed $value ): mixed { // phpcs:ignore
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
	function sanitize_text_field( string $value ): string { // phpcs:ignore
		return trim( $value );
	}
}

if ( ! function_exists( 'wp_salt' ) ) {
	function wp_salt( string $scheme = 'auth' ): string { // phpcs:ignore
		return 'test-salt-' . $scheme;
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( mixed $thing ): bool { // phpcs:ignore
		return $thing instanceof \WP_Error;
	}
}

/** For DraftPreview::open() and Picker: `$GLOBALS['blicks_connect_test_admin']` makes is_admin() true. */
if ( ! function_exists( 'is_admin' ) ) {
	function is_admin(): bool { // phpcs:ignore
		return ! empty( $GLOBALS['blicks_connect_test_admin'] );
	}
	function absint( mixed $value ): int { // phpcs:ignore
		return abs( (int) $value );
	}
	function nocache_headers(): void {} // phpcs:ignore
	function add_filter( string $hook, mixed $callback, int $priority = 10, int $args = 1 ): bool { // phpcs:ignore
		return true;
	}
	function wp_print_inline_script_tag( string $data, array $attributes = [] ): void { // phpcs:ignore
		echo '<script id="' . $attributes['id'] . '">' . $data . '</script>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}
}

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once dirname( __DIR__ ) . '/tools/phpunit/vendor/autoload.php';

if ( ! class_exists( 'WP_Error' ) ) {
	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
	class WP_Error { // phpcs:ignore
		public function __construct( private string $code = '', private string $message = '', private mixed $data = null ) {}

		public function get_error_code(): string {
			return $this->code;
		}

		public function get_error_message(): string {
			return $this->message;
		}

		public function get_error_data(): mixed {
			return $this->data;
		}
	}
}

if ( ! class_exists( 'WP_Query' ) ) {
	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
	class WP_Query { // phpcs:ignore
		public function __construct( private bool $main = true ) {}

		public function is_main_query(): bool {
			return $this->main;
		}
	}
}
