<?php
/**
 * Blicks Kits context: detection, the guide and examples, the trips listing and the trip check.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\Tests\Unit;

use BlicksConnect\Abilities\Kits;
use BlicksConnect\Abilities\Registry;
use BlicksConnect\Connection;
use BlicksConnect\Profile;
use BlicksKits\Verticals\Travel\Vertical;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/Fakes/KitsVertical.php';

final class KitsTest extends TestCase {

	/** Kits' blocks on feat/kits (`Blocks::NAMES`). */
	private const BLOCKS = [ 'trip-dates', 'book-trip', 'trip-filters', 'trip-search', 'trips-heading', 'trip-info', 'whats-included', 'itinerary', 'trip-map', 'trip-sections', 'gallery', 'price' ];

	/** The ones whose block type reads `blicks/loopItem`: they show the trip around them. */
	private const NEEDS_TRIP = [ 'blicks-kits/trip-dates', 'blicks-kits/book-trip', 'blicks-kits/trip-info', 'blicks-kits/whats-included', 'blicks-kits/itinerary', 'blicks-kits/trip-map', 'blicks-kits/gallery', 'blicks-kits/price' ];

	protected function tearDown(): void {
		Vertical::$store = null;
	}

	/** Runs first: Registry's definitions last the whole run. */
	public function test_nothing_is_offered_without_a_host_plugin(): void {
		Kits::define();

		$this->assertFalse( Kits::available() );
		$this->assertNull( Kits::version() );
		$this->assertNull( Registry::requirement( 'blicks-connect/kits-list-trips' ) );
		$this->assertSame( [], Kits::problems( [ [ 'blockName' => 'blicks-kits/trip-info' ] ], 'page' ) );
	}

	public function test_with_kits_the_guide_is_open_and_trips_need_content_read(): void {
		Vertical::$store = self::store( [] );
		Kits::define();

		$this->assertTrue( Kits::available() );
		$this->assertSame( [ 'area' => '', 'level' => '' ], Registry::requirement( 'blicks-connect/kits-get-guide' ) );
		$this->assertSame( [ 'area' => 'content', 'level' => 'read' ], Registry::requirement( 'blicks-connect/kits-list-trips' ) );

		$this->assertFalse( self::connection( [] )->profile->allows( 'content', 'read' ) );
		$this->assertTrue( self::connection( [ 'levels' => [ 'content' => 'read' ] ] )->profile->allows( 'content', 'read' ) );
	}

	public function test_trips_are_listed_with_what_an_agent_picks_by(): void {
		$queried = [];
		Vertical::$store = self::store(
			[
				[
					'id'              => 101,
					'title'           => 'Annapurna Base Camp',
					'url'             => 'https://example.test/trip/annapurna-base-camp/',
					'price'           => [ 'amount' => 1200, 'currency' => 'USD', 'display' => '$1,200' ],
					'on_sale'         => false,
					'duration_label'  => '12 days',
					'destinations'    => [ [ 'name' => 'Nepal', 'slug' => 'nepal' ] ],
					'activities'      => [],
					'next_departure'  => '2027-03-01',
					'departure_dates' => [ '2027-03-01', '2027-03-15', '2027-04-01', '2027-04-15', '2027-05-01', '2027-05-15' ],
				],
			],
			$queried
		);

		$result = Kits::listTrips( [ 'search' => 'annapurna', 'perPage' => 5 ], self::connection( [ 'levels' => [ 'content' => 'read' ] ] ) );
		$trip = $result['trips'][0];

		$this->assertSame( 1, $result['total'] );
		$this->assertSame( 'annapurna', $queried['search'] );
		$this->assertSame( 5, $queried['per_page'] );
		$this->assertSame( 101, $trip['id'] );
		$this->assertSame( 'annapurna-base-camp', $trip['slug'] );
		$this->assertSame( '$1,200', $trip['price'] );
		$this->assertSame( [ 'Nepal' ], $trip['destinations'] );
		$this->assertSame( 6, $trip['departures']['count'] );
		$this->assertCount( 5, $trip['departures']['first'] );
	}

	public function test_a_trip_block_needs_a_trip_around_it(): void {
		$outside = self::problems( '<!-- wp:blicks-kits/trip-info --><!-- wp:blicks/loop {"source":"blicks-kits/facts"} /--><!-- /wp:blicks-kits/trip-info -->' );

		$this->assertCount( 1, $outside );
		$this->assertStringContainsString( 'At 0 (blicks-kits/trip-info)', $outside[0] );
		$this->assertStringContainsString( 'Trips Loop picking a trip', $outside[0] );

		$this->assertSame( [], self::problems( '<!-- wp:blicks/loop {"source":"blicks-kits/trips","sourceArgs":{"which":"pick","trip":101}} --><!-- wp:blicks-kits/trip-map /--><!-- /wp:blicks/loop -->' ) );
		// A list of trips gives each card its trip too.
		$this->assertSame( [], self::problems( '<!-- wp:blicks/loop {"source":"blicks-kits/trips"} --><!-- wp:blicks-kits/book-trip /--><!-- /wp:blicks/loop -->' ) );
		// On a trip page or template (or where the post type is unknown) the page gives the trip.
		$this->assertSame( [], self::problems( '<!-- wp:blicks-kits/trip-map /-->', true ) );
		// Archive blocks need no trip.
		$this->assertSame( [], self::problems( '<!-- wp:blicks-kits/trip-search /--><!-- wp:blicks-kits/trip-filters /-->' ) );
	}

	public function test_a_trip_loop_needs_a_trip_and_a_picked_trip_must_exist(): void {
		$this->assertStringContainsString( 'blicks-kits/departures source', self::problems( '<!-- wp:blicks/loop {"source":"blicks-kits/departures"} /-->' )[0] );

		$this->assertStringContainsString( 'needs "trip"', self::problems( '<!-- wp:blicks/loop {"source":"blicks-kits/trips","sourceArgs":{"which":"pick"}} /-->' )[0] );
		$this->assertStringContainsString( 'no published trip 999', self::problems( '<!-- wp:blicks/loop {"source":"blicks-kits/trips","sourceArgs":{"which":"pick","trip":999}} /-->', true )[0] );
		$this->assertSame( [], self::problems( '<!-- wp:blicks/loop {"source":"blicks-kits/trips","sourceArgs":{"which":"pick","trip":"everest-base-camp"}} /-->' ) );
	}

	public function test_the_guide_covers_every_kits_block_and_source(): void {
		$guide = self::json( Kits::GUIDE );

		foreach ( self::BLOCKS as $block ) {
			$entry = $guide['blocks'][ 'blicks-kits/' . $block ] ?? null;
			$this->assertIsArray( $entry, $block );
			$this->assertNotSame( '', $entry['use'] ?? '', $block );
		}

		foreach ( [ 'trips', 'departures', 'facts', 'places', 'reviews', 'lines', 'days' ] as $source ) {
			$this->assertArrayHasKey( 'blicks-kits/' . $source, $guide['sources'] );
		}

		$this->assertSame( [ 'blicks-kits/trips' ], $guide['tripSources'] );
	}

	public function test_every_example_parses_and_sits_in_a_trip(): void {
		$examples = self::json( Kits::EXAMPLES )['examples'];
		$covered = array_unique( array_column( $examples, 'block' ) );

		foreach ( self::BLOCKS as $block ) {
			$this->assertContains( 'blicks-kits/' . $block, $covered, "No example for {$block}." );
		}

		$this->assertCount( count( $examples ), array_unique( array_column( $examples, 'name' ) ), 'Example names are unique.' );

		foreach ( $examples as $example ) {
			$blocks = self::parse( $example['markup'] );
			$this->assertNotSame( [], $blocks, $example['name'] );
			$this->assertSame( [], self::check( $blocks, false ), $example['name'] );

			if ( str_contains( $example['markup'], '"trip":10' ) ) {
				$this->assertStringContainsString( 'kits-list-trips', $example['description'], $example['name'] );
			}
		}
	}

	public function test_a_block_lists_layouts_the_guide_does_not_know(): void {
		$entry = Kits::blockEntry(
			'blicks-kits/trip-map',
			'Trip map',
			'The trip as a route.',
			[ 'blicks/loopItem', 'postId' ],
			[ 'layout' => [ 'type' => 'string', 'enum' => [ 'transit', 'new' ], 'default' => 'transit' ] ],
			[ 'layouts' => [ 'transit' => 'Transit line.' ] ],
			[ 'trip-map-transit' ]
		);

		$this->assertTrue( $entry['needsTrip'] );
		$this->assertSame( [ 'transit' => 'Transit line.', 'new' => '' ], (array) $entry['layouts'] );
		$this->assertSame( 'The trip as a route.', $entry['use'] );
		$this->assertFalse( Kits::blockEntry( 'blicks-kits/trip-search', '', '', [], [], [], [] )['needsTrip'] );
	}

	/** @return list<string> */
	private static function problems( string $markup, bool $tripPage = false ): array {
		return self::check( self::parse( $markup ), $tripPage );
	}

	/** @return list<string> */
	private static function check( array $blocks, bool $tripPage ): array {
		$guide = self::json( Kits::GUIDE );

		return Kits::contextProblems( $blocks, self::NEEDS_TRIP, $guide['needsTrip'], $guide['tripSources'], $tripPage, static fn ( int|string $trip ): bool => 999 !== $trip );
	}

	/**
	 * Block comments into parse_blocks()' shape, failing on unbalanced comments or bad JSON.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function parse( string $markup ): array {
		$root = [ 'innerBlocks' => [] ];
		$stack = [ &$root ];

		preg_match_all( '/<!--\s+(\/)?wp:([a-z0-9-]+\/[a-z0-9-]+)\s+(\{.*?\}\s+)?(\/)?-->/s', $markup, $matches, PREG_SET_ORDER );

		foreach ( $matches as $m ) {
			[ , $closer, $name ] = $m;
			$json = trim( $m[3] ?? '' );

			if ( '/' === $closer ) {
				$open = array_pop( $stack );
				self::assertSame( $name, $open['blockName'] ?? null, "Unbalanced: closing {$name}." );
				continue;
			}

			$attrs = '' === $json ? [] : json_decode( $json, true );
			self::assertIsArray( $attrs, "Bad JSON in {$name}." );
			$parent = &$stack[ count( $stack ) - 1 ];
			$parent['innerBlocks'][] = [
				'blockName'   => $name,
				'attrs'       => $attrs,
				'innerBlocks' => [],
			];

			if ( '/' !== ( $m[4] ?? '' ) ) {
				$stack[] = &$parent['innerBlocks'][ count( $parent['innerBlocks'] ) - 1 ];
			}

			unset( $parent );
		}

		self::assertCount( 1, $stack, 'Unclosed block.' );

		return $root['innerBlocks'];
	}

	private static function json( string $relative ): array {
		return json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $relative ), true );
	}

	/** A Store that answers query() with these trips and records the arguments. */
	private static function store( array $trips, array &$queried = [] ): object {
		return new class( $trips, $queried ) {
			public function __construct( private array $trips, private array &$queried ) {}

			public function query( array $args ): array {
				$this->queried = $args;

				return [
					'items' => $this->trips,
					'total' => count( $this->trips ),
					'pages' => 1,
					'page'  => 1,
				];
			}

			public function trip( int $id ): ?array {
				return null;
			}
		};
	}

	private static function connection( array $profile ): Connection {
		return new Connection( 'c1', 1, 'Test', 'password', 'uuid', Profile::fromArray( $profile ), 0, 0, false, 0 );
	}
}
