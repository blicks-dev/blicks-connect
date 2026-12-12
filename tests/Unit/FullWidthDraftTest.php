<?php

declare(strict_types=1);

namespace BlicksConnect\Tests\Unit;

use BlicksConnect\Abilities\Content;
use PHPUnit\Framework\TestCase;

/**
 * New pages default to Blicks' full-width template; only pages, and never when the author keeps the
 * theme's layout. (With Blicks 2.1 loaded the slug is checked against the theme's page templates.)
 */
final class FullWidthDraftTest extends TestCase {

	public function test_only_pages_and_never_when_the_theme_layout_is_kept(): void {
		$this->assertSame( '', Content::fullWidth( 'post', 'full-width' ) );
		$this->assertSame( '', Content::fullWidth( 'page', 'theme' ) );
	}

	public function test_without_blicks_full_width_the_theme_layout_stays(): void {
		if ( class_exists( \Blicks\Core\FullWidth::class ) ) {
			$this->markTestSkipped( 'Blicks 2.1 is loaded here.' );
		}
		$this->assertSame( '', Content::fullWidth( 'page', 'full-width' ) );
	}
}
