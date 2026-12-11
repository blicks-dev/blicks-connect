<?php
/**
 * When a page carries the preview picker, and when it does not.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\Tests\Unit;

use BlicksConnect\Preview\DraftPreview;
use BlicksConnect\Preview\Picker;
use PHPUnit\Framework\TestCase;
use WP_Query;

final class PickerTest extends TestCase {

	protected function setUp(): void {
		Picker::reset();
		$_GET = [];
		unset( $GLOBALS['blicks_connect_test_admin'], $GLOBALS['blicks_connect_test_filters']['blicks_connect_preview_picker'] );
	}

	protected function tearDown(): void {
		$this->setUp();
	}

	private function printed(): string {
		ob_start();
		Picker::print();

		return (string) ob_get_clean();
	}

	private function open( array $get, bool $main = true ): void {
		$_GET = $get;
		DraftPreview::open( new WP_Query( $main ) );
	}

	public function test_a_signed_preview_carries_the_picker(): void {
		$this->open( [ 'p' => '5', DraftPreview::PARAM => DraftPreview::sign( 5, time() + 60 ) ] );

		$out = $this->printed();

		$this->assertStringStartsWith( '<script id="' . Picker::HANDLE . '">', $out );
		$this->assertStringContainsString( "source: FRAME, type: type", $out );
		$this->assertStringContainsString( "customElements.define('blicks-design-layer'", $out );
	}

	public function test_the_script_answers_only_a_local_framing_window(): void {
		$this->open( [ 'page_id' => '5', DraftPreview::PARAM => DraftPreview::sign( 5, time() + 60 ) ] );

		$js = Picker::script();

		$this->assertStringContainsString( 'e.source !== window.parent', $js );
		$this->assertStringContainsString( 'var LOCAL = /^https?:\/\/(127\.0\.0\.1|localhost|\[::1\])(:\d+)?$/;', $js );
	}

	public function test_an_ordinary_page_prints_nothing(): void {
		$this->open( [ 'p' => '5' ] );

		$this->assertSame( '', $this->printed() );
	}

	public function test_a_bad_expired_or_borrowed_token_prints_nothing(): void {
		$cases = [
			'garbage'  => [ 'p' => '5', DraftPreview::PARAM => 'nope' ],
			'expired'  => [ 'p' => '5', DraftPreview::PARAM => DraftPreview::sign( 5, time() - 1 ) ],
			'borrowed' => [ 'p' => '6', DraftPreview::PARAM => DraftPreview::sign( 5, time() + 60 ) ],
			'array'    => [ 'p' => '5', DraftPreview::PARAM => [ DraftPreview::sign( 5, time() + 60 ) ] ],
		];

		foreach ( $cases as $name => $get ) {
			Picker::reset();
			$this->open( $get );
			$this->assertSame( '', $this->printed(), $name );
		}
	}

	public function test_a_variant_token_with_no_matching_variant_prints_nothing(): void {
		// A page token cannot be passed off as a variant's: checkVariant() refuses it before any lookup.
		$this->open( [ 'page_id' => '5', DraftPreview::VARIANT => '9', DraftPreview::PARAM => DraftPreview::sign( 5, time() + 60 ) ] );

		$this->assertSame( '', $this->printed() );
	}

	public function test_secondary_queries_and_admin_screens_print_nothing(): void {
		$good = [ 'p' => '5', DraftPreview::PARAM => DraftPreview::sign( 5, time() + 60 ) ];

		$this->open( $good, false );
		$this->assertSame( '', $this->printed(), 'not the main query' );

		$GLOBALS['blicks_connect_test_admin'] = true;
		$this->open( $good );
		$this->assertSame( '', $this->printed(), 'admin' );
	}

	public function test_the_site_owner_can_turn_it_off(): void {
		$GLOBALS['blicks_connect_test_filters']['blicks_connect_preview_picker'] = static fn (): bool => false;
		$this->open( [ 'p' => '5', DraftPreview::PARAM => DraftPreview::sign( 5, time() + 60 ) ] );

		$this->assertSame( '', $this->printed() );
	}

	public function test_only_a_true_filter_value_keeps_it_on(): void {
		$GLOBALS['blicks_connect_test_filters']['blicks_connect_preview_picker'] = static fn (): string => 'yes';
		$this->open( [ 'p' => '5', DraftPreview::PARAM => DraftPreview::sign( 5, time() + 60 ) ] );

		$this->assertSame( '', Picker::script() );
	}
}
