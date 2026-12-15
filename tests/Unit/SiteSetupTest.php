<?php
/**
 * What a connection may change in the design system when it sets up a site.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\Tests\Unit;

use BlicksConnect\Abilities\SiteSetup;
use PHPUnit\Framework\TestCase;
use WP_Error;

final class SiteSetupTest extends TestCase {

	public function test_passes_hex_colours_and_role_fonts(): void {
		$payload = SiteSetup::payload(
			[
				'colors'    => [ 'primary' => '#8A4B2D', 'background' => '#faf4ec' ],
				'typeRoles' => [ 'h1' => [ 'fontFamily' => 'besley' ], 'body' => [ 'fontFamily' => 'inter' ] ],
			]
		);

		$this->assertSame( [ 'color' => [ 'primary' => '#8a4b2d', 'background' => '#faf4ec' ] ], $payload['tokens'] );
		$this->assertSame( [ 'h1' => [ 'fontFamily' => 'besley' ], 'body' => [ 'fontFamily' => 'inter' ] ], $payload['typeRoles'] );
	}

	public function test_refuses_a_colour_that_is_not_a_hex(): void {
		$this->assertInstanceOf( WP_Error::class, SiteSetup::payload( [ 'colors' => [ 'primary' => 'red' ] ] ) );
		$this->assertInstanceOf( WP_Error::class, SiteSetup::payload( [ 'colors' => [ 'primary' => '#fff; x: y' ] ] ) );
	}

	public function test_keeps_only_the_font_of_a_role(): void {
		$payload = SiteSetup::payload( [ 'typeRoles' => [ 'h1' => [ 'fontFamily' => 'besley', 'fontSize' => '900px', 'fontWeight' => '100' ] ] ] );

		$this->assertSame( [ 'h1' => [ 'fontFamily' => 'besley' ] ], $payload['typeRoles'] );
	}

	public function test_refuses_an_empty_change(): void {
		$this->assertInstanceOf( WP_Error::class, SiteSetup::payload( [] ) );
		$this->assertInstanceOf( WP_Error::class, SiteSetup::payload( [ 'typeRoles' => [ 'h1' => [ 'fontSize' => '9px' ] ] ] ) );
	}
}
