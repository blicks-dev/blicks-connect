<?php
/**
 * Preview tokens for a variant shown in its page.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\Tests\Unit;

use BlicksConnect\Preview\DraftPreview;
use PHPUnit\Framework\TestCase;

final class VariantPreviewTest extends TestCase {

	private const NOW = 1_800_000_000;

	public function test_a_token_shows_its_variant_in_its_page(): void {
		$token = DraftPreview::signVariant( 7, 3, self::NOW + 60 );

		$this->assertTrue( DraftPreview::checkVariant( $token, 7, 3, self::NOW ) );
	}

	public function test_it_cannot_be_moved_to_another_variant_or_page(): void {
		$token = DraftPreview::signVariant( 7, 3, self::NOW + 60 );

		$this->assertFalse( DraftPreview::checkVariant( $token, 8, 3, self::NOW ) );
		$this->assertFalse( DraftPreview::checkVariant( $token, 7, 4, self::NOW ) );
	}

	public function test_it_ends_and_cannot_claim_a_longer_life(): void {
		$this->assertFalse( DraftPreview::checkVariant( DraftPreview::signVariant( 7, 3, self::NOW - 1 ), 7, 3, self::NOW ) );
		$this->assertFalse( DraftPreview::checkVariant( DraftPreview::signVariant( 7, 3, self::NOW + DraftPreview::TTL + 1 ), 7, 3, self::NOW ) );
	}

	public function test_page_and_variant_tokens_never_stand_in_for_each_other(): void {
		$page = DraftPreview::sign( 3, self::NOW + 60 );
		$variant = DraftPreview::signVariant( 7, 3, self::NOW + 60 );

		$this->assertFalse( DraftPreview::checkVariant( $page, 7, 3, self::NOW ) );
		$this->assertFalse( DraftPreview::check( $variant, 3, self::NOW ) );
		$this->assertFalse( DraftPreview::check( $variant, 7, self::NOW ) );
	}
}
