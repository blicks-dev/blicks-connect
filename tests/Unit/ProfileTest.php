<?php
/**
 * Access areas and profiles.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\Tests\Unit;

use BlicksConnect\Areas;
use BlicksConnect\Connection;
use BlicksConnect\Profile;
use PHPUnit\Framework\TestCase;

final class ProfileTest extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['blicks_connect_test_filters'] );
	}

	public function test_a_new_profile_has_every_area_off(): void {
		$profile = Profile::none();

		foreach ( array_keys( Areas::all() ) as $area ) {
			$this->assertSame( 'off', $profile->level( $area ) );
		}

		$this->assertTrue( $profile->isEmpty() );
		$this->assertSame( [ 'page' ], $profile->postTypes() );
	}

	public function test_a_level_allows_itself_and_everything_below_it(): void {
		$profile = Profile::fromArray( [ 'levels' => [ 'content' => 'drafts' ] ] );

		$this->assertTrue( $profile->allows( 'content', 'read' ) );
		$this->assertTrue( $profile->allows( 'content', 'drafts' ) );
		$this->assertFalse( $profile->allows( 'content', 'live' ) );
		$this->assertFalse( $profile->allows( 'design', 'read' ) );
	}

	public function test_off_is_never_a_passing_requirement(): void {
		$profile = Profile::fromArray( [ 'levels' => [ 'design' => 'write' ] ] );

		$this->assertFalse( $profile->allows( 'design', 'off' ) );
	}

	public function test_unknown_areas_and_levels_are_dropped_and_never_pass(): void {
		$profile = Profile::fromArray( [ 'levels' => [ 'plugins' => 'write', 'design' => 'admin' ] ] );

		$this->assertSame( 'off', $profile->level( 'design' ) );
		$this->assertArrayNotHasKey( 'plugins', $profile->toArray()['levels'] );
		$this->assertFalse( $profile->allows( 'plugins', 'write' ) );
		$this->assertFalse( $profile->allows( 'design', 'admin' ) );
	}

	public function test_drafts_reads_published_posts_but_only_changes_unpublished_ones(): void {
		$profile = Profile::fromArray( [ 'levels' => [ 'content' => 'drafts' ] ] );

		$this->assertTrue( $profile->allowsPost( 'page', 5, 'publish', 'read' ) );
		$this->assertFalse( $profile->allowsPost( 'page', 5, 'publish', 'drafts' ) );
		$this->assertTrue( $profile->allowsPost( 'page', 5, 'draft', 'drafts' ) );
		$this->assertTrue( $profile->allowsPost( 'page', 5, 'pending', 'drafts' ) );
		$this->assertFalse( $profile->allowsPost( 'page', 5, 'future', 'drafts' ) );
	}

	public function test_live_changes_published_posts(): void {
		$profile = Profile::fromArray( [ 'levels' => [ 'content' => 'live' ] ] );

		$this->assertTrue( $profile->allowsPost( 'page', 5, 'publish', 'drafts' ) );
		$this->assertTrue( $profile->allowsPost( 'page', 5, 'publish', 'live' ) );
	}

	public function test_post_types_and_post_ids_limit_content(): void {
		$profile = Profile::fromArray(
			[
				'levels'    => [ 'content' => 'live' ],
				'postTypes' => [ 'page', 'post', 'page' ],
				'postIds'   => [ 12, '48', 0, -3, 12 ],
			]
		);

		$this->assertSame( [ 'page', 'post' ], $profile->postTypes() );
		$this->assertSame( [ 12, 48 ], $profile->postIds() );
		$this->assertTrue( $profile->allowsPost( 'post', 48, 'publish', 'live' ) );
		$this->assertFalse( $profile->allowsPost( 'post', 49, 'publish', 'live' ) );
		$this->assertFalse( $profile->allowsPost( 'product', 12, 'publish', 'live' ) );
	}

	public function test_a_profile_round_trips_through_storage(): void {
		$data = [
			'levels'    => [ 'content' => 'drafts', 'menus' => 'read' ],
			'postTypes' => [ 'page' ],
			'postIds'   => [ 7 ],
		];

		$again = Profile::fromArray( Profile::fromArray( $data )->toArray() );

		$this->assertSame( 'drafts', $again->level( 'content' ) );
		$this->assertSame( 'read', $again->level( 'menus' ) );
		$this->assertSame( [ 7 ], $again->postIds() );
	}

	public function test_add_on_areas_are_on_or_off_and_cannot_replace_built_in_ones(): void {
		$GLOBALS['blicks_connect_test_filters']['blicks_connect_areas'] = static fn (): array => [
			'blicks'  => 'Blicks blocks',
			'content' => 'Hijacked',
			''        => 'Empty',
		];

		$areas = Areas::all();

		$this->assertSame( [ 'off', 'on' ], $areas['blicks']['levels'] );
		$this->assertSame( [ 'off', 'read', 'drafts', 'live' ], $areas['content']['levels'] );
		$this->assertSame( 'Content', $areas['content']['label'] );
		$this->assertArrayNotHasKey( '', $areas );
		$this->assertTrue( Profile::fromArray( [ 'levels' => [ 'blicks' => 'on' ] ] )->allows( 'blicks', 'on' ) );
	}

	public function test_a_paused_or_expired_connection_is_not_active(): void {
		$connection = Connection::fromArray(
			[
				'id'      => 'abc',
				'userId'  => 1,
				'expires' => 1000,
			]
		);

		$this->assertNotNull( $connection );
		$this->assertTrue( $connection->isActive( 999 ) );
		$this->assertFalse( $connection->isActive( 1000 ) );
		$this->assertFalse( $connection->with( paused: true )->isActive( 999 ) );
	}

	public function test_a_connection_without_an_id_or_account_is_rejected(): void {
		$this->assertNull( Connection::fromArray( [ 'id' => '', 'userId' => 1 ] ) );
		$this->assertNull( Connection::fromArray( [ 'id' => 'abc', 'userId' => 0 ] ) );
	}
}
