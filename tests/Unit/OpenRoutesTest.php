<?php
/**
 * The plugin's own routes stay reachable when another plugin closes the REST API to visitors.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\Tests\Unit;

use BlicksConnect\OpenRoutes;
use PHPUnit\Framework\TestCase;
use WP_Error;

final class OpenRoutesTest extends TestCase {

	public function test_lifts_a_visitor_block_on_its_own_routes(): void {
		$closed = new WP_Error( 'rest_not_logged_in', 'You are not logged in.' );

		$this->assertNull( OpenRoutes::decide( $closed, '/blicks-connect/oauth/token', false ) );
		$this->assertNull( OpenRoutes::decide( $closed, '/blicks-connect/oauth/register', false ) );
		$this->assertNull( OpenRoutes::decide( new WP_Error( 'blicks_demo_gate', 'Not public yet.' ), '/blicks-connect/mcp', false ) );
	}

	public function test_keeps_the_block_everywhere_else(): void {
		$closed = new WP_Error( 'rest_not_logged_in', 'You are not logged in.' );

		$this->assertSame( $closed, OpenRoutes::decide( $closed, '/wp/v2/users', false ) );
		$this->assertSame( $closed, OpenRoutes::decide( $closed, '/', false ) );
		$this->assertSame( $closed, OpenRoutes::decide( $closed, '/blicks-connected/x', false ) );
	}

	public function test_never_lifts_a_failed_credential(): void {
		$this->assertInstanceOf( WP_Error::class, OpenRoutes::decide( new WP_Error( 'incorrect_password', 'Wrong.' ), '/blicks-connect/mcp', true ) );
		$this->assertInstanceOf( WP_Error::class, OpenRoutes::decide( new WP_Error( 'blicks_connect_paused', 'Paused.' ), '/blicks-connect/mcp', false ) );
		$this->assertInstanceOf( WP_Error::class, OpenRoutes::decide( new WP_Error( 'rest_cookie_invalid_nonce', 'Bad nonce.' ), '/blicks-connect/mcp', false ) );
	}

	public function test_leaves_an_open_answer_alone(): void {
		$this->assertNull( OpenRoutes::decide( null, '/blicks-connect/mcp', false ) );
		$this->assertTrue( OpenRoutes::decide( true, '/blicks-connect/mcp', false ) );
	}
}
