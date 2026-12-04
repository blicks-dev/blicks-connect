<?php
/**
 * Updates from GitHub releases.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\Tests\Unit;

use BlicksConnect\Updates\Updater;
use PHPUnit\Framework\TestCase;

final class UpdaterTest extends TestCase {

	private const BASENAME = 'blicks-connect/blicks-connect.php';

	/** @var array<string, mixed> */
	private array $cache = [];

	/** @var list<string> */
	private array $requests = [];

	/**
	 * An updater whose GitHub answers with $release (or $code).
	 *
	 * @param array<string, mixed>|null $release Release JSON.
	 */
	private function updater( ?array $release, int $code = 200 ): Updater {
		return new Updater(
			self::BASENAME,
			'0.1.0',
			function ( string $url ) use ( $release, $code ) {
				$this->requests[] = $url;
				return [
					'response' => [ 'code' => $code ],
					'body'     => (string) json_encode( $release ),
				];
			},
			fn ( string $key ) => $this->cache[ $key ] ?? false,
			function ( string $key, mixed $value ) {
				$this->cache[ $key ] = $value;
				return true;
			},
			function ( string $key ) {
				unset( $this->cache[ $key ] );
				return true;
			}
		);
	}

	/** @return array<string, mixed> */
	private static function release( array $over = [] ): array {
		return array_merge(
			[
				'tag_name'     => 'v0.2.0',
				'draft'        => false,
				'prerelease'   => false,
				'body'         => "## What's changed\n* Faster **lists** by @someone in https://github.com/blicks-dev/blicks-connect/pull/3",
				'published_at' => '2026-12-05T10:00:00Z',
				'assets'       => [
					[
						'name'                 => 'blicks-connect.zip',
						'browser_download_url' => 'https://github.com/blicks-dev/blicks-connect/releases/download/v0.2.0/blicks-connect.zip',
					],
				],
			],
			$over
		);
	}

	public function test_offers_the_latest_release_for_this_plugin(): void {
		$update = $this->updater( self::release() )->check( false, [], self::BASENAME );

		$this->assertSame( '0.2.0', $update['version'] );
		$this->assertSame( 'https://github.com/blicks-dev/blicks-connect/releases/download/v0.2.0/blicks-connect.zip', $update['package'] );
		$this->assertSame( 'blicks-connect', $update['slug'] );
		$this->assertSame( '8.1', $update['requires_php'] );
		$this->assertSame( [ 'https://api.github.com/repos/blicks-dev/blicks-connect/releases/latest' ], $this->requests );
	}

	public function test_leaves_other_github_plugins_alone(): void {
		$this->assertSame( 'theirs', $this->updater( self::release() )->check( 'theirs', [], 'other/other.php' ) );
		$this->assertSame( [], $this->requests );
	}

	public function test_skips_prereleases_drafts_and_odd_tags(): void {
		foreach ( [ [ 'prerelease' => true ], [ 'draft' => true ], [ 'tag_name' => 'v0.2.0-rc.1' ], [ 'tag_name' => 'latest' ] ] as $over ) {
			$this->cache = [];
			$this->assertFalse( $this->updater( self::release( $over ) )->check( false, [], self::BASENAME ), json_encode( $over ) );
		}
	}

	public function test_refuses_a_package_from_anywhere_but_this_repository(): void {
		$release = self::release(
			[
				'assets' => [
					[
						'name'                 => 'blicks-connect.zip',
						'browser_download_url' => 'https://evil.example/blicks-connect.zip',
					],
				],
			]
		);

		$this->assertFalse( $this->updater( $release )->check( false, [], self::BASENAME ) );
	}

	public function test_a_release_without_its_zip_is_not_offered_yet(): void {
		$this->assertFalse( $this->updater( self::release( [ 'assets' => [] ] ) )->check( false, [], self::BASENAME ) );
	}

	public function test_a_failure_is_cached_so_github_is_not_asked_on_every_page(): void {
		$updater = $this->updater( null, 503 );

		$this->assertFalse( $updater->check( false, [], self::BASENAME ) );
		$this->assertFalse( $updater->check( false, [], self::BASENAME ) );
		$this->assertCount( 1, $this->requests );
	}

	public function test_flush_forgets_the_cached_release(): void {
		$updater = $this->updater( self::release() );
		$updater->check( false, [], self::BASENAME );
		$updater->flush();
		$updater->check( false, [], self::BASENAME );

		$this->assertCount( 2, $this->requests );
	}

	public function test_details_modal_shows_escaped_release_notes(): void {
		$release = self::release( [ 'body' => "* <script>alert(1)</script> **bold**" ] );
		$info = $this->updater( $release )->details( false, 'plugin_information', (object) [ 'slug' => 'blicks-connect' ] );

		$this->assertSame( '0.2.0', $info->version );
		$this->assertStringNotContainsString( '<script>', $info->sections['changelog'] );
		$this->assertStringContainsString( '<strong>bold</strong>', $info->sections['changelog'] );
		$this->assertFalse( $this->updater( $release )->details( false, 'plugin_information', (object) [ 'slug' => 'akismet' ] ) );
	}
}
