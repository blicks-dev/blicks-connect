<?php
/**
 * Which discovery document a request path asks this site for.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\Tests\Unit;

use BlicksConnect\OAuth\Endpoints;
use PHPUnit\Framework\TestCase;

/**
 * On a subdirectory multisite every `/.well-known/...` request reaches the main site. It must
 * describe itself only for its own paths, never for a suffix that names another site.
 */
final class DiscoveryTest extends TestCase {

	private const RESOURCE = '/.well-known/oauth-protected-resource';
	private const SERVER   = '/.well-known/oauth-authorization-server';

	public function test_root_site_answers_bare_and_own_suffix(): void {
		$mcp = '/wp-json/blicks-connect/mcp';

		$this->assertSame( 'resource', Endpoints::discoveryFor( self::RESOURCE, '', $mcp ) );
		$this->assertSame( 'resource', Endpoints::discoveryFor( self::RESOURCE . $mcp, '', $mcp ) );
		$this->assertSame( 'resource', Endpoints::discoveryFor( self::RESOURCE . $mcp . '/', '', $mcp ) );
		$this->assertSame( 'server', Endpoints::discoveryFor( self::SERVER, '', $mcp ) );
	}

	public function test_root_site_refuses_another_sites_suffix(): void {
		$mcp = '/wp-json/blicks-connect/mcp';

		$this->assertNull( Endpoints::discoveryFor( self::RESOURCE . '/shop/wp-json/blicks-connect/mcp', '', $mcp ) );
		$this->assertNull( Endpoints::discoveryFor( self::SERVER . '/shop', '', $mcp ) );
		$this->assertNull( Endpoints::discoveryFor( '/.well-known/other', '', $mcp ) );
	}

	public function test_subdirectory_site_answers_its_own_forms(): void {
		$mcp = '/shop/wp-json/blicks-connect/mcp';

		$this->assertSame( 'resource', Endpoints::discoveryFor( '/shop' . self::RESOURCE, '/shop', $mcp ) );
		$this->assertSame( 'resource', Endpoints::discoveryFor( self::RESOURCE . $mcp, '/shop', $mcp ) );
		$this->assertSame( 'server', Endpoints::discoveryFor( '/shop' . self::SERVER, '/shop', $mcp ) );
		$this->assertSame( 'server', Endpoints::discoveryFor( self::SERVER . '/shop', '/shop', $mcp ) );
		$this->assertNull( Endpoints::discoveryFor( self::SERVER . '/blog', '/shop', $mcp ) );
	}
}
