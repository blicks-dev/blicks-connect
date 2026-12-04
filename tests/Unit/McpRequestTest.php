<?php
/**
 * Spotting an MCP request before WordPress has parsed the route.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\Tests\Unit;

use BlicksConnect\OAuth\Endpoints;
use PHPUnit\Framework\TestCase;

/**
 * Another plugin can ask for the current user while plugins load, before `$wp_rewrite` exists.
 * The Bearer check then runs this, so it must not touch rest_url(), which would be a fatal error
 * on every request. The bootstrap stubs no rest_url() at all, so calling it fails the test.
 */
final class McpRequestTest extends TestCase {

	protected function tearDown(): void {
		unset( $_SERVER['REQUEST_URI'], $_GET['rest_route'], $GLOBALS['blicks_connect_test_home'] );
	}

	private static function isMcp( string $uri, string $home = 'https://example.test' ): bool {
		$_SERVER['REQUEST_URI']              = $uri;
		$GLOBALS['blicks_connect_test_home'] = $home;

		return ( new \ReflectionMethod( Endpoints::class, 'isMcpRequest' ) )->invoke( null );
	}

	public function test_pretty_permalinks(): void {
		$this->assertTrue( self::isMcp( '/wp-json/blicks-connect/mcp' ) );
		$this->assertTrue( self::isMcp( '/wp-json/blicks-connect/mcp/' ) );
		$this->assertFalse( self::isMcp( '/wp-json/wp/v2/posts' ) );
		$this->assertFalse( self::isMcp( '/blog/wp-json/blicks-connect/mcp' ) );
		$this->assertFalse( self::isMcp( '/' ) );
	}

	public function test_site_in_a_subfolder(): void {
		$this->assertTrue( self::isMcp( '/blog/wp-json/blicks-connect/mcp', 'https://example.test/blog' ) );
		$this->assertFalse( self::isMcp( '/wp-json/blicks-connect/mcp', 'https://example.test/blog' ) );
	}

	public function test_index_permalinks_and_rest_route(): void {
		$this->assertTrue( self::isMcp( '/index.php/wp-json/blicks-connect/mcp' ) );

		$_GET['rest_route'] = '/blicks-connect/mcp';
		$this->assertTrue( self::isMcp( '/?rest_route=/blicks-connect/mcp' ) );
	}
}
