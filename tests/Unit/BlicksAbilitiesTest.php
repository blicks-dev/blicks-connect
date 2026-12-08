<?php
/**
 * Blicks' abilities offered through a connection: which gate each permission maps to.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\Tests\Unit;

use BlicksConnect\Abilities\Blicks;
use BlicksConnect\Connection;
use BlicksConnect\Profile;
use PHPUnit\Framework\TestCase;

final class BlicksAbilitiesTest extends TestCase {

	/** The shapes `CoreAbilities::all()` declares, trimmed to what the mapping reads. */
	private static function table(): array {
		$run = static fn ( array $input = [] ): array => [ 'ran' => true ];
		$entry = static fn ( mixed $permission, bool $readonly, bool $destructive = false ): array => [
			'label'            => 'Label',
			'description'      => 'Description',
			'input_schema'     => [ 'type' => 'object' ],
			'execute_callback' => $run,
			'permission'       => $permission,
			'meta'             => [
				'annotations' => [
					'readonly'    => $readonly,
					'destructive' => $destructive,
				],
			],
		];
		$onPost = [
			'cap' => 'edit_post',
			'arg' => 'id',
		];

		return [
			'blicks/list-blocks'        => $entry( 'edit_posts', true ),
			'blicks/list-posts'         => $entry( 'edit_posts', true ),
			'blicks/save-animation'     => $entry( 'manage_options', false ),
			'blicks/get-post-layout'    => $entry( $onPost, true ),
			'blicks/update-post-layout' => $entry( $onPost, false, true ),
			'blicks/create-page'        => $entry(
				[
					'typeCap' => 'create_posts',
					'typeArg' => 'postType',
				],
				false
			),
			'blicks/set-post-status'    => $entry( $onPost + [ 'publishArg' => 'status' ], false, true ),
		];
	}

	public function test_each_permission_maps_to_an_area_and_level(): void {
		$plan = Blicks::plan( self::table() );

		$this->assertSame(
			[
				'blicks-list-blocks'        => [ 'content', 'read' ],
				'blicks-list-posts'         => [ 'content', 'read' ],
				'blicks-save-animation'     => [ 'design', 'write' ],
				'blicks-get-post-layout'    => [ 'content', 'read' ],
				'blicks-update-post-layout' => [ 'content', 'drafts' ],
				'blicks-create-page'        => [ 'content', 'drafts' ],
				'blicks-set-post-status'    => [ 'content', 'drafts' ],
			],
			array_map( static fn ( array $d ): array => [ $d['area'], $d['level'] ], $plan )
		);
		$this->assertTrue( $plan['blicks-update-post-layout']['destructive'] );
		$this->assertTrue( $plan['blicks-get-post-layout']['readonly'] );
	}

	public function test_publishing_is_checked_at_live(): void {
		$gate = Blicks::gate( 'set-post-status', [ 'cap' => 'edit_post', 'arg' => 'id', 'publishArg' => 'status' ], false );

		$this->assertSame( 'post', $gate['check'] );
		$this->assertSame( 'status', $gate['publishArg'] );
	}

	public function test_unknown_or_unsafe_permissions_are_left_out(): void {
		$this->assertNull( Blicks::gate( 'x', null, true ) );
		$this->assertNull( Blicks::gate( 'x', [ 'cap' => 'delete_users' ], false ) );
		// A site-wide capability on a writing tool would skip the post check.
		$this->assertNull( Blicks::gate( 'x', 'edit_posts', false ) );

		$plan = Blicks::plan(
			[
				'blicks/odd'      => [ 'execute_callback' => 'strlen', 'permission' => [ 'role' => 'x' ] ],
				'other/thing'     => [ 'execute_callback' => 'strlen', 'permission' => 'edit_posts', 'meta' => [ 'annotations' => [ 'readonly' => true ] ] ],
				'blicks/no-run'   => [ 'permission' => 'edit_posts' ],
			]
		);

		$this->assertSame( [], $plan );
	}

	public function test_nothing_is_offered_without_blicks(): void {
		$this->assertFalse( Blicks::available() );
	}

	public function test_listing_refuses_an_uncovered_type(): void {
		$connection = self::connection( [ 'levels' => [ 'content' => 'read' ] ] );
		$gate = Blicks::gate( 'list-posts', 'edit_posts', true );

		$this->assertNull( Blicks::refusal( $gate, [], $connection ) );
		$this->assertSame( 'blicks_connect_post', Blicks::refusal( $gate, [ 'postType' => 'post' ], $connection )->get_error_code() );
	}

	public function test_listing_keeps_only_covered_posts(): void {
		$connection = self::connection(
			[
				'levels'  => [ 'content' => 'read' ],
				'postIds' => [ 2 ],
			]
		);
		$result = Blicks::narrow(
			[
				'postType' => 'page',
				'total'    => 3,
				'posts'    => [
					[ 'id' => 1, 'status' => 'publish' ],
					[ 'id' => 2, 'status' => 'draft' ],
					[ 'id' => 3, 'status' => 'draft' ],
				],
			],
			$connection
		);

		$this->assertSame( [ 2 ], array_column( $result['posts'], 'id' ) );
		$this->assertSame( 1, $result['total'] );
	}

	private static function connection( array $profile ): Connection {
		return new Connection( 'c1', 1, 'Test', 'password', 'uuid', Profile::fromArray( $profile ), 0, 0, false, 0 );
	}
}
