<?php
/**
 * What one connection may touch.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A connection's access areas: a level per area, the post types its content level covers, and
 * optionally a list of posts it is limited to. Immutable; anything read from storage or a form
 * goes through {@see self::fromArray()}, which drops what it does not recognise and defaults
 * every missing area to off.
 */
final class Profile {

	/**
	 * @param array<string, string> $levels    area => level, every known area present.
	 * @param list<string>          $postTypes The post types the content area covers.
	 * @param list<int>             $postIds   When not empty, content abilities reach only these.
	 */
	private function __construct(
		private readonly array $levels,
		private readonly array $postTypes,
		private readonly array $postIds,
	) {}

	/** Everything off: the safe default for a new connection. */
	public static function none(): self {
		return self::fromArray( [] );
	}

	/**
	 * @param array<mixed> $data { levels?: array<string, string>, postTypes?: list<string>, postIds?: list<int> }
	 */
	public static function fromArray( array $data ): self {
		$given = is_array( $data['levels'] ?? null ) ? $data['levels'] : [];
		$levels = [];

		foreach ( array_keys( Areas::all() ) as $area ) {
			$level = $given[ $area ] ?? Areas::OFF;
			$levels[ $area ] = is_string( $level ) && Areas::isLevel( $area, $level ) ? $level : Areas::OFF;
		}

		$postTypes = [];

		foreach ( is_array( $data['postTypes'] ?? null ) ? $data['postTypes'] : [ 'page' ] as $type ) {
			$type = is_string( $type ) ? sanitize_key( $type ) : '';

			if ( '' !== $type && ! in_array( $type, $postTypes, true ) ) {
				$postTypes[] = $type;
			}
		}

		$postIds = [];

		foreach ( is_array( $data['postIds'] ?? null ) ? $data['postIds'] : [] as $id ) {
			$id = is_numeric( $id ) ? (int) $id : 0;

			if ( $id > 0 && ! in_array( $id, $postIds, true ) ) {
				$postIds[] = $id;
			}
		}

		return new self( $levels, $postTypes, $postIds );
	}

	/** @return array{levels: array<string, string>, postTypes: list<string>, postIds: list<int>} */
	public function toArray(): array {
		return [
			'levels'    => $this->levels,
			'postTypes' => $this->postTypes,
			'postIds'   => $this->postIds,
		];
	}

	public function level( string $area ): string {
		return $this->levels[ $area ] ?? Areas::OFF;
	}

	/** Does this profile reach at least `$needed` in `$area`? An unknown area or level never passes. */
	public function allows( string $area, string $needed ): bool {
		$need = Areas::rank( $area, $needed );

		return $need > 0 && Areas::rank( $area, $this->level( $area ) ) >= $need;
	}

	/**
	 * May this profile act on a post at `$needed` in the content area?
	 *
	 * The post's type must be one the profile covers, and when the profile lists posts, it must be
	 * one of them. At `drafts`, a published (or scheduled, or private) post may be read but not
	 * changed: a write at that level needs the post to be a draft or pending review.
	 */
	public function allowsPost( string $postType, int $postId, string $postStatus, string $needed ): bool {
		if ( ! $this->allows( 'content', $needed ) ) {
			return false;
		}

		if ( ! in_array( $postType, $this->postTypes, true ) ) {
			return false;
		}

		if ( [] !== $this->postIds && ! in_array( $postId, $this->postIds, true ) ) {
			return false;
		}

		if ( 'read' === $needed || 'live' === $this->level( 'content' ) ) {
			return true;
		}

		return in_array( $postStatus, [ 'draft', 'pending', 'auto-draft' ], true );
	}

	/** @return list<string> */
	public function postTypes(): array {
		return $this->postTypes;
	}

	/** @return list<int> */
	public function postIds(): array {
		return $this->postIds;
	}

	/** True when every area is off. */
	public function isEmpty(): bool {
		foreach ( $this->levels as $level ) {
			if ( Areas::OFF !== $level ) {
				return false;
			}
		}

		return true;
	}
}
