<?php
/**
 * One app's grant to one site.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A connection: an app, the account it acts as, what it may touch, and for how long.
 *
 * It signs in with an application password the plugin made for it (`kind` `password`), or, from
 * the OAuth milestone on, with tokens (`kind` `oauth`). Either way the profile decides what it may
 * do, and it can never do more than its account can.
 */
final class Connection {

	/**
	 * @param array{clientId?: string, accessHash?: string, accessExpires?: int, refreshHash?: string, refreshExpires?: int, previousRefreshHash?: string} $oauth
	 *        For an OAuth connection: its client and the hashes of its current tokens. Never a token itself.
	 */
	public function __construct(
		public readonly string $id,
		public readonly int $userId,
		public readonly string $name,
		public readonly string $kind,
		public readonly string $passwordUuid,
		public readonly Profile $profile,
		public readonly int $created,
		public readonly int $expires,
		public readonly bool $paused,
		public readonly int $lastUsed,
		public readonly array $oauth = [],
	) {}

	/** @param array<mixed> $row */
	public static function fromArray( array $row ): ?self {
		$id = is_string( $row['id'] ?? null ) ? $row['id'] : '';
		$userId = is_numeric( $row['userId'] ?? null ) ? (int) $row['userId'] : 0;

		if ( '' === $id || $userId <= 0 ) {
			return null;
		}

		return new self(
			$id,
			$userId,
			is_string( $row['name'] ?? null ) ? $row['name'] : '',
			'oauth' === ( $row['kind'] ?? '' ) ? 'oauth' : 'password',
			is_string( $row['passwordUuid'] ?? null ) ? $row['passwordUuid'] : '',
			Profile::fromArray( is_array( $row['profile'] ?? null ) ? $row['profile'] : [] ),
			is_numeric( $row['created'] ?? null ) ? (int) $row['created'] : 0,
			is_numeric( $row['expires'] ?? null ) ? (int) $row['expires'] : 0,
			! empty( $row['paused'] ),
			is_numeric( $row['lastUsed'] ?? null ) ? (int) $row['lastUsed'] : 0,
			is_array( $row['oauth'] ?? null ) ? $row['oauth'] : [],
		);
	}

	/** @return array<string, mixed> */
	public function toArray(): array {
		return [
			'id'           => $this->id,
			'userId'       => $this->userId,
			'name'         => $this->name,
			'kind'         => $this->kind,
			'passwordUuid' => $this->passwordUuid,
			'profile'      => $this->profile->toArray(),
			'created'      => $this->created,
			'expires'      => $this->expires,
			'paused'       => $this->paused,
			'lastUsed'     => $this->lastUsed,
			'oauth'        => $this->oauth,
		];
	}

	public function isExpired( int $now ): bool {
		return $this->expires > 0 && $now >= $this->expires;
	}

	/** May it be used right now? Not paused and not expired. */
	public function isActive( int $now ): bool {
		return ! $this->paused && ! $this->isExpired( $now );
	}

	public function with( ?Profile $profile = null, ?bool $paused = null, ?int $lastUsed = null, ?string $name = null, ?array $oauth = null ): self {
		return new self(
			$this->id,
			$this->userId,
			$name ?? $this->name,
			$this->kind,
			$this->passwordUuid,
			$profile ?? $this->profile,
			$this->created,
			$this->expires,
			$paused ?? $this->paused,
			$lastUsed ?? $this->lastUsed,
			$oauth ?? $this->oauth,
		);
	}
}
