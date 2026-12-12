<?php
/**
 * Blicks Kits: what an agent needs to build with its blocks, when Kits is active.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\Abilities;

use BlicksConnect\Connection;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `kits-get-guide` and `kits-list-trips`, plus Kits examples in `site-get-block-examples` and a
 * trip-context check in {@see Markup::check()}.
 *
 * Kits is read at runtime where it can be: its registered block types (attributes, enums, which
 * read the trip around them through the `blicks/loopItem` context), its Loop sources (from Blicks'
 * `blicks_loop_sources` filter, their fields sampled from a real trip) and its Store. What code
 * cannot say, when to use which block and layout, comes from `resources/kits-guide.json`; the
 * example markup from `resources/kits-examples.json`, built from Kits' goldens by
 * `tools/examples/kits.mjs`.
 *
 * Kits' classes are not an API to this plugin: everything is reached through `class_exists` and
 * `method_exists`, and when Kits or its travel vertical (a host plugin such as WP Travel Engine)
 * is not active, nothing here is offered and nothing else changes.
 */
final class Kits {

	public const GUIDE = 'resources/kits-guide.json';
	public const EXAMPLES = 'resources/kits-examples.json';

	/** Block names of every Kits block start with this. */
	public const BLOCK_PREFIX = 'blicks-kits/';

	/** The context a Blicks Loop card hands its blocks: a block that reads it shows the trip around it. */
	public const ITEM_CONTEXT = 'blicks/loopItem';

	private const VERTICAL = '\\BlicksKits\\Verticals\\Travel\\Vertical';

	/** Post types a trip block may sit on without a Trips Loop: the trip is the page's, or the template's. */
	private const TEMPLATE_TYPES = [ 'wp_template', 'wp_template_part' ];

	public static function define(): void {
		$store = self::store();

		if ( null === $store ) {
			return;
		}

		Registry::define(
			'kits-get-guide',
			[
				'label'       => __( 'Get the Blicks Kits guide', 'blicks-connect' ),
				'description' => __( 'How to build with Blicks Kits travel blocks: the rules (a trip block must sit inside a Trips Loop picking a trip, or on a trip page), each Kits block with what it is for, its layouts, key attributes and example names, the Kits Loop sources with their settings and card fields, and how to bind a card to a field. Call before writing any blicks-kits/* block; then site-get-block-examples for the markup and kits-list-trips for real trip ids.', 'blicks-connect' ),
				'area'        => '',
				'level'       => '',
				'readonly'    => true,
				'input'       => Support::object(
					[
						'blocks' => [
							'type'        => 'array',
							'items'       => [ 'type' => 'string' ],
							'maxItems'    => 30,
							'description' => 'Only these Kits blocks, e.g. ["blicks-kits/trip-dates"]. All when left out.',
						],
					]
				),
				'run'         => [ self::class, 'guide' ],
			]
		);

		Registry::define(
			'kits-list-trips',
			[
				'label'       => __( 'List trips', 'blicks-connect' ),
				'description' => __( 'The site\'s published trips from Blicks Kits: id, title, slug, link, price, length, destinations, the next departure and the first upcoming dates. Use an id or slug as the trip a Trips Loop picks ("sourceArgs":{"which":"pick","trip":<id>}).', 'blicks-connect' ),
				'area'        => 'content',
				'level'       => 'read',
				'readonly'    => true,
				'input'       => Support::object(
					[
						'search'      => [
							'type'        => 'string',
							'description' => 'Words in the title or excerpt.',
						],
						'destination' => [
							'type'        => 'string',
							'description' => 'A destination slug (places inside it count).',
						],
						'activity'    => [ 'type' => 'string' ],
						'month'       => [
							'type'        => 'string',
							'pattern'     => '^\\d{4}-\\d{2}$',
							'description' => 'YYYY-MM: trips with a departure that month.',
						],
						'sort'        => [
							'type' => 'string',
							'enum' => [ 'featured', 'price', 'duration', 'rating', 'title', 'next_departure' ],
						],
						'page'        => [
							'type'    => 'integer',
							'minimum' => 1,
						],
						'perPage'     => [
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 50,
						],
					]
				),
				'run'         => [ self::class, 'listTrips' ],
			]
		);
	}

	/** Is Kits' travel vertical booted, with a host plugin's trips behind it? */
	public static function available(): bool {
		return null !== self::store();
	}

	/** The Kits version, when Kits is active. */
	public static function version(): ?string {
		return self::available() && defined( 'BLICKS_KITS_VERSION' ) && is_string( BLICKS_KITS_VERSION ) ? BLICKS_KITS_VERSION : null;
	}

	/** Kits' travel Store, or null when Kits or its host plugin is not active. */
	private static function store(): ?object {
		if ( ! class_exists( self::VERTICAL ) || ! method_exists( self::VERTICAL, 'store' ) ) {
			return null;
		}

		$store = call_user_func( [ self::VERTICAL, 'store' ] );

		return is_object( $store ) && method_exists( $store, 'query' ) && method_exists( $store, 'trip' ) ? $store : null;
	}

	/** @return array<string, mixed> */
	public static function guide( array $input, Connection $connection ): array {
		$guide = self::file( self::GUIDE );
		$only = array_values( array_filter( (array) ( $input['blocks'] ?? [] ), 'is_string' ) );
		$examples = self::exampleNames();
		$blocks = [];

		foreach ( \WP_Block_Type_Registry::get_instance()->get_all_registered() as $type ) {
			if ( ! str_starts_with( $type->name, self::BLOCK_PREFIX ) || ( [] !== $only && ! in_array( $type->name, $only, true ) ) ) {
				continue;
			}

			$blocks[] = self::blockEntry(
				$type->name,
				(string) $type->title,
				(string) $type->description,
				(array) $type->uses_context,
				(array) $type->attributes,
				(array) ( $guide['blocks'][ $type->name ] ?? [] ),
				$examples[ $type->name ] ?? []
			);
		}

		$store = self::store();
		$adapter = null !== $store && method_exists( $store, 'adapter' ) ? $store->adapter() : null;

		return [
			'kits'        => self::version(),
			'host'        => is_object( $adapter ) ? [
				'id'       => (string) $adapter->id(),
				'name'     => (string) $adapter->name(),
				'postType' => (string) $adapter->postType(),
			] : null,
			'rules'       => (array) ( $guide['rules'] ?? [] ),
			'blocks'      => $blocks,
			'loopSources' => self::sources( $guide ),
			'binding'     => [
				'how'     => __( 'In a Loop card, bind a block attribute to a field of the item in metadata.bindings, e.g. a Heading\'s content to the trip title.', 'blicks-connect' ),
				'example' => [
					'metadata' => [
						'bindings' => [
							'content' => [
								'source' => 'blicks/item',
								'args'   => [ 'key' => 'title' ],
							],
						],
					],
				],
			],
			'next'        => __( 'site-get-block-examples with an example name (or a block name such as "blicks-kits/trip-info") gives the markup; kits-list-trips gives trip ids; site-list-blocks with names gives every attribute and allowed value.', 'blicks-connect' ),
		];
	}

	/**
	 * One Kits block for the guide: the registered type, with the guide's words over it. A layout the
	 * block registers but the guide does not know is still listed, without words.
	 *
	 * @param list<string>         $usesContext
	 * @param array<string, mixed> $attributes Block type attributes.
	 * @param array<string, mixed> $curated    The guide's entry for the block.
	 * @param list<string>         $examples   Example names for it.
	 * @return array<string, mixed>
	 */
	public static function blockEntry( string $name, string $title, string $description, array $usesContext, array $attributes, array $curated, array $examples ): array {
		$layouts = is_array( $curated['layouts'] ?? null ) ? $curated['layouts'] : [];

		foreach ( (array) ( $attributes['layout']['enum'] ?? [] ) as $layout ) {
			if ( is_string( $layout ) && ! isset( $layouts[ $layout ] ) ) {
				$layouts[ $layout ] = '';
			}
		}

		return [
			'name'          => $name,
			'title'         => $title,
			'use'           => is_string( $curated['use'] ?? null ) ? $curated['use'] : $description,
			'needsTrip'     => in_array( self::ITEM_CONTEXT, $usesContext, true ),
			'layouts'       => (object) $layouts,
			'layoutDefault' => $attributes['layout']['default'] ?? null,
			'keyAttributes' => (object) ( is_array( $curated['keyAttributes'] ?? null ) ? $curated['keyAttributes'] : [] ),
			'examples'      => $examples,
		];
	}

	/**
	 * Kits' Loop sources as Blicks has them, with the guide's words and the fields a card can bind,
	 * read from a real trip where the site has one.
	 *
	 * @param array<string, mixed> $guide
	 * @return list<array<string, mixed>>
	 */
	private static function sources( array $guide ): array {
		$registered = apply_filters( 'blicks_loop_sources', [] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Blicks' own filter, read to see Kits' sources.
		$registered = is_array( $registered ) ? $registered : [];
		$tripSources = (array) ( $guide['tripSources'] ?? [] );
		$needsTrip = (array) ( $guide['needsTrip'] ?? [] );
		$parent = null;
		$out = [];

		// The trips source first: its first trip is the parent the trip's own sources read.
		uksort( $registered, static fn ( $a, $b ): int => (int) ! in_array( $a, $tripSources, true ) <=> (int) ! in_array( $b, $tripSources, true ) );

		foreach ( $registered as $id => $source ) {
			if ( ! is_string( $id ) || ! str_starts_with( $id, self::BLOCK_PREFIX ) || ! is_array( $source ) ) {
				continue;
			}

			$curated = (array) ( $guide['sources'][ $id ] ?? [] );
			$sample = self::sample( $id, $source, in_array( $id, $tripSources, true ), $parent );

			if ( null === $parent && in_array( $id, $tripSources, true ) ) {
				$parent = $sample;
			}

			$out[] = [
				'source'     => $id,
				'label'      => is_string( $source['label'] ?? null ) ? $source['label'] : $id,
				'use'        => (string) ( $curated['use'] ?? '' ),
				'givesTrip'  => in_array( $id, $tripSources, true ),
				'needsTrip'  => in_array( $id, $needsTrip, true ),
				'sourceArgs' => (object) ( $curated['sourceArgs'] ?? [] ),
				'fields'     => null === $sample ? [] : array_keys( array_filter( $sample, static fn ( $v ): bool => ! is_array( $v ) ) ),
				'lists'      => null === $sample ? [] : array_keys( array_filter( $sample, 'is_array' ) ),
			];
		}

		return $out;
	}

	/**
	 * The first item a source gives, to name its fields: one trip picked for the trips source, the
	 * trip's own items for the sources that read it.
	 *
	 * @param array<string, mixed>      $source
	 * @param array<string, mixed>|null $parent
	 * @return array<string, mixed>|null
	 */
	private static function sample( string $id, array $source, bool $givesTrip, ?array $parent ): ?array {
		if ( ! is_callable( $source['items'] ?? null ) ) {
			return null;
		}

		$args = [];

		if ( $givesTrip ) {
			$first = self::store()?->query( [ 'per_page' => 1 ] )['items'][0]['id'] ?? null;

			if ( null === $first ) {
				return null;
			}

			$args = [
				'which' => 'pick',
				'trip'  => (int) $first,
			];
		}

		try {
			$args = is_callable( $source['sanitize'] ?? null ) ? (array) ( $source['sanitize'] )( $args ) : $args;
			$items = ( $source['items'] )( $args, array_filter( [ 'parent' => $parent ] ) );
		} catch ( \Throwable ) {
			// A source that fails here still renders on the page; the guide just lists no fields.
			return null;
		}

		$items = is_array( $items['items'] ?? null ) ? $items['items'] : $items;
		$first = is_array( $items ) ? reset( $items ) : null;

		return is_array( $first ) ? $first : null;
	}

	/** @return array<string, mixed> */
	public static function listTrips( array $input, Connection $connection ): array {
		$store = self::store();

		if ( null === $store ) {
			return [ 'trips' => [] ];
		}

		$found = $store->query(
			array_filter(
				[
					'search'      => (string) ( $input['search'] ?? '' ),
					'destination' => (string) ( $input['destination'] ?? '' ),
					'activity'    => (string) ( $input['activity'] ?? '' ),
					'month'       => (string) ( $input['month'] ?? '' ),
					'sort'        => (string) ( $input['sort'] ?? '' ),
					'page'        => (int) ( $input['page'] ?? 1 ),
					'per_page'    => (int) ( $input['perPage'] ?? 20 ),
				]
			)
		);

		return [
			'total' => (int) ( $found['total'] ?? 0 ),
			'page'  => (int) ( $found['page'] ?? 1 ),
			'pages' => (int) ( $found['pages'] ?? 1 ),
			'trips' => array_map( [ self::class, 'trip' ], (array) ( $found['items'] ?? [] ) ),
		];
	}

	/**
	 * A trip from Kits' Store (travel schema), cut to what an agent picks a trip by.
	 *
	 * @param array<string, mixed> $trip
	 * @return array<string, mixed>
	 */
	public static function trip( array $trip ): array {
		$names = static fn ( mixed $terms ): array => array_values( array_filter( array_map( static fn ( mixed $t ): string => is_array( $t ) ? (string) ( $t['name'] ?? '' ) : '', (array) $terms ) ) );
		$dates = array_values( array_filter( (array) ( $trip['departure_dates'] ?? [] ), 'is_string' ) );
		$url = (string) ( $trip['url'] ?? '' );

		return [
			'id'            => (int) ( $trip['id'] ?? 0 ),
			'title'         => (string) ( $trip['title'] ?? '' ),
			'slug'          => basename( trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' ) ),
			'url'           => $url,
			'price'         => (string) ( $trip['price']['display'] ?? '' ),
			'onSale'        => (bool) ( $trip['on_sale'] ?? false ),
			'duration'      => (string) ( $trip['duration_label'] ?? '' ),
			'destinations'  => $names( $trip['destinations'] ?? [] ),
			'activities'    => $names( $trip['activities'] ?? [] ),
			'nextDeparture' => (string) ( $trip['next_departure'] ?? '' ),
			'departures'    => [
				'count' => count( $dates ),
				'first' => array_slice( $dates, 0, 5 ),
			],
		];
	}

	/**
	 * Kits examples for `site-get-block-examples`.
	 *
	 * @return list<array{name: string, block: string, description?: string, markup: string}>
	 */
	public static function examples(): array {
		return array_values( array_filter( (array) ( self::file( self::EXAMPLES )['examples'] ?? [] ), 'is_array' ) );
	}

	/** @return array<string, list<string>> Example names by block. */
	private static function exampleNames(): array {
		$out = [];

		foreach ( self::examples() as $example ) {
			$out[ (string) $example['block'] ][] = (string) $example['name'];
		}

		return $out;
	}

	/**
	 * Problems with Kits blocks in parsed blocks, for {@see Markup::check()}: what the site's Kits
	 * says needs a trip, and whether a picked trip exists.
	 *
	 * @param array<int, array<string, mixed>> $blocks
	 * @param string                           $postType What the markup is written to; '' unknown.
	 * @return list<string>
	 */
	public static function problems( array $blocks, string $postType ): array {
		$store = self::store();

		if ( null === $store ) {
			return [];
		}

		$guide = self::file( self::GUIDE );
		$needs = [];

		foreach ( \WP_Block_Type_Registry::get_instance()->get_all_registered() as $type ) {
			if ( str_starts_with( $type->name, self::BLOCK_PREFIX ) && in_array( self::ITEM_CONTEXT, (array) $type->uses_context, true ) ) {
				$needs[] = $type->name;
			}
		}

		$adapter = method_exists( $store, 'adapter' ) ? $store->adapter() : null;
		$tripTypes = array_merge( self::TEMPLATE_TYPES, is_object( $adapter ) ? [ (string) $adapter->postType() ] : [] );

		return self::contextProblems(
			$blocks,
			$needs,
			(array) ( $guide['needsTrip'] ?? [] ),
			(array) ( $guide['tripSources'] ?? [] ),
			'' === $postType || in_array( $postType, $tripTypes, true ),
			static fn ( int|string $trip ): bool => is_int( $trip ) ? null !== $store->trip( $trip ) : null !== $store->tripBySlug( $trip )
		);
	}

	/**
	 * Trip blocks and trip Loops with no trip around them, and picked trips that do not exist.
	 *
	 * @param array<int, array<string, mixed>> $blocks      Parsed blocks.
	 * @param list<string>                     $needs       Blocks that show the trip around them.
	 * @param list<string>                     $needSources Loop sources that read the trip around them.
	 * @param list<string>                     $tripSources Loop sources whose card holds a trip.
	 * @param bool                             $tripPage    The page itself gives a trip (or may: unknown).
	 * @param callable(int|string): bool       $tripExists  Is there a published trip with this id or slug?
	 * @return list<string>
	 */
	public static function contextProblems( array $blocks, array $needs, array $needSources, array $tripSources, bool $tripPage, callable $tripExists, string $path = '', bool $inTrip = false ): array {
		$problems = [];
		$fix = __( 'Put it inside a Trips Loop picking a trip (blicks/loop with "source":"blicks-kits/trips" and "sourceArgs":{"which":"pick","trip":<id from kits-list-trips>}), or on a trip page or template.', 'blicks-connect' );

		foreach ( $blocks as $index => $block ) {
			$name = $block['blockName'] ?? null;

			if ( null === $name ) {
				continue;
			}

			$where = '' === $path ? (string) $index : $path . '.' . $index;
			$attrs = (array) ( $block['attrs'] ?? [] );
			$source = 'blicks/loop' === $name && is_string( $attrs['source'] ?? null ) ? $attrs['source'] : '';
			$givesTrip = in_array( $source, $tripSources, true );
			$covered = $inTrip || $tripPage;
			// Once a block is reported, the Loops inside it are not reported again.
			$count = count( $problems );

			if ( ! $covered && in_array( $name, $needs, true ) ) {
				/* translators: 1: position, 2: block name, 3: how to fix it. */
				$problems[] = sprintf( __( 'At %1$s (%2$s): this block shows one trip, and there is no trip around it. %3$s', 'blicks-connect' ), $where, $name, $fix );
			} elseif ( ! $covered && '' !== $source && in_array( $source, $needSources, true ) ) {
				/* translators: 1: position, 2: a Loop source such as blicks-kits/departures, 3: how to fix it. */
				$problems[] = sprintf( __( 'At %1$s (blicks/loop): the %2$s source lists one trip\'s items, and there is no trip around it. %3$s', 'blicks-connect' ), $where, $source, $fix );
			}

			if ( $givesTrip && 'pick' === ( $attrs['sourceArgs']['which'] ?? null ) ) {
				$trip = $attrs['sourceArgs']['trip'] ?? null;
				$trip = is_string( $trip ) && ctype_digit( $trip ) ? (int) $trip : $trip;

				if ( ! is_int( $trip ) && ! ( is_string( $trip ) && '' !== $trip ) ) {
					/* translators: %s: position. */
					$problems[] = sprintf( __( 'At %s (blicks/loop): "which":"pick" needs "trip", a trip id or slug from kits-list-trips.', 'blicks-connect' ), $where );
				} elseif ( ! $tripExists( $trip ) ) {
					/* translators: 1: position, 2: trip id or slug. */
					$problems[] = sprintf( __( 'At %1$s (blicks/loop): there is no published trip %2$s. Pick one from kits-list-trips.', 'blicks-connect' ), $where, (string) $trip );
				}
			}

			array_push( $problems, ...self::contextProblems( (array) ( $block['innerBlocks'] ?? [] ), $needs, $needSources, $tripSources, $tripPage, $tripExists, $where, $inTrip || $givesTrip || count( $problems ) > $count ) );
		}

		return $problems;
	}

	/** @return array<string, mixed> A JSON file inside the plugin, or nothing. */
	private static function file( string $relative ): array {
		$file = dirname( __DIR__, 2 ) . '/' . $relative;
		$data = is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A file inside the plugin.

		return is_array( $data ) ? $data : [];
	}
}
