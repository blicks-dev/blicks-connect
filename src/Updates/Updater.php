<?php
/**
 * Updates Blicks Connect from its GitHub releases.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\Updates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Offers the latest GitHub release on the Plugins screen and installs it from there.
 *
 * Blicks Connect is not on WordPress.org. The release workflow attaches `blicks-connect.zip` to
 * a GitHub Release on the public repository, and this class reads `/releases/latest`. Nothing is
 * needed on the site: the API and the asset are public.
 *
 * Two hooks:
 *
 * - `update_plugins_github.com`: the per-host hook core fires for a plugin whose `Update URI`
 *   points at github.com (WordPress 5.8+). The same header stops api.wordpress.org from offering
 *   a same-named plugin over this one. The hook is shared by every plugin pointing at github.com,
 *   so it answers only for this plugin's basename.
 * - `plugins_api`: the "View details" modal, which would otherwise ask WordPress.org and fail.
 *
 * The package URL is the asset's public `browser_download_url`, which core's own downloader
 * fetches as is. Prereleases never reach a site: `/releases/latest` skips them, so an `-rc` tag
 * is safe to push.
 */
final class Updater {

	public const REPO  = 'blicks-dev/blicks-connect';
	public const HOST  = 'github.com';
	public const ASSET = 'blicks-connect.zip';
	public const SLUG  = 'blicks-connect';

	private const CACHE_KEY   = 'blicks_connect_release';
	private const TTL         = 6 * HOUR_IN_SECONDS;
	private const FAILURE_TTL = 30 * MINUTE_IN_SECONDS;
	private const TIMEOUT     = 15;
	private const API         = 'https://api.github.com/repos/' . self::REPO;

	/** Only a download from this repository's releases is accepted as the package. */
	private const DOWNLOADS = 'https://github.com/' . self::REPO . '/releases/download/';

	/** @var callable(string, array<string, mixed>): mixed */
	private $get;

	/** @var callable(string): mixed */
	private $cacheGet;

	/** @var callable(string, mixed, int): mixed */
	private $cacheSet;

	/** @var callable(string): mixed */
	private $cacheDelete;

	/**
	 * @param string        $basename    Plugin basename, `blicks-connect/blicks-connect.php`.
	 * @param string        $version     Installed version.
	 * @param callable|null $get         `wp_remote_get`-shaped. Injected by tests.
	 * @param callable|null $cacheGet    `get_site_transient`-shaped.
	 * @param callable|null $cacheSet    `set_site_transient`-shaped.
	 * @param callable|null $cacheDelete `delete_site_transient`-shaped.
	 */
	public function __construct(
		private string $basename,
		private string $version,
		?callable $get = null,
		?callable $cacheGet = null,
		?callable $cacheSet = null,
		?callable $cacheDelete = null
	) {
		$this->get         = $get ?? 'wp_remote_get';
		$this->cacheGet    = $cacheGet ?? 'get_site_transient';
		$this->cacheSet    = $cacheSet ?? 'set_site_transient';
		$this->cacheDelete = $cacheDelete ?? 'delete_site_transient';
	}

	public static function register( string $file ): void {
		$updater = new self( plugin_basename( $file ), BLICKS_CONNECT_VERSION );

		add_filter( 'update_plugins_' . self::HOST, [ $updater, 'check' ], 10, 3 );
		add_filter( 'plugins_api', [ $updater, 'details' ], 10, 3 );
		add_action( 'upgrader_process_complete', [ $updater, 'flush' ] );
	}

	/**
	 * The latest published release, or null when there is none or GitHub is unreachable.
	 *
	 * @return array{version: string, package: string, url: string, changelog: string, published: string, requires: string, requiresPhp: string}|null
	 */
	public function release( bool $fresh = false ): ?array {
		if ( ! $fresh ) {
			$cached = ( $this->cacheGet )( self::CACHE_KEY );

			if ( is_array( $cached ) ) {
				return isset( $cached['version'] ) ? $cached : null;
			}
		}

		$release = $this->fetch();

		// A failure is cached too, briefly: every admin page load would otherwise wait on GitHub.
		( $this->cacheSet )( self::CACHE_KEY, $release ?? [ 'none' => true ], null === $release ? self::FAILURE_TTL : self::TTL );

		return $release;
	}

	/** @return array{version: string, package: string, url: string, changelog: string, published: string, requires: string, requiresPhp: string}|null */
	private function fetch(): ?array {
		$response = ( $this->get )(
			self::API . '/releases/latest',
			[
				'timeout' => self::TIMEOUT,
				'headers' => [
					'Accept'               => 'application/vnd.github+json',
					'X-GitHub-Api-Version' => '2022-11-28',
					'User-Agent'           => 'blicks-connect/' . $this->version,
				],
			]
		);

		if ( ! is_array( $response ) || 200 !== (int) ( $response['response']['code'] ?? 0 ) ) {
			return null;
		}

		$data = json_decode( (string) ( $response['body'] ?? '' ), true );

		if ( ! is_array( $data ) || ! empty( $data['draft'] ) || ! empty( $data['prerelease'] ) ) {
			return null;
		}

		$version = ltrim( (string) ( $data['tag_name'] ?? '' ), 'vV' );

		if ( ! preg_match( '/^\d+\.\d+\.\d+$/', $version ) ) {
			return null;
		}

		foreach ( (array) ( $data['assets'] ?? [] ) as $asset ) {
			$download = is_array( $asset ) ? (string) ( $asset['browser_download_url'] ?? '' ) : '';

			if ( self::ASSET === ( $asset['name'] ?? '' ) && str_starts_with( $download, self::DOWNLOADS ) ) {
				return [
					'version'     => $version,
					'package'     => $download,
					'url'         => 'https://github.com/' . self::REPO . '/releases/tag/' . rawurlencode( (string) $data['tag_name'] ),
					'changelog'   => (string) ( $data['body'] ?? '' ),
					'published'   => (string) ( $data['published_at'] ?? '' ),
					'requires'    => '6.9',
					'requiresPhp' => '8.1',
				];
			}
		}

		// A release whose zip has not been attached yet: the workflow is still running.
		return null;
	}

	/**
	 * Core's update check for this plugin.
	 *
	 * Version comparison is left to core, which files a newer release under `response` and an equal
	 * one under `no_update`; the latter is what makes the Plugins screen say it is up to date.
	 *
	 * @param array<string, mixed>|false $update      Update data, false by default.
	 * @param array<string, mixed>       $plugin_data Plugin headers.
	 * @param string                     $plugin_file Plugin basename.
	 * @return array<string, mixed>|false
	 */
	public function check( $update, $plugin_data, $plugin_file ) {
		if ( $this->basename !== $plugin_file ) {
			return $update;
		}

		// "Check again" on Dashboard → Updates should really check again, not read the cache.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only refresh.
		$release = $this->release( isset( $_GET['force-check'] ) );

		if ( null === $release ) {
			return $update;
		}

		return [
			'id'           => self::HOST . '/' . self::REPO,
			'slug'         => self::SLUG,
			'version'      => $release['version'],
			'url'          => $release['url'],
			'package'      => $release['package'],
			'requires'     => $release['requires'],
			'requires_php' => $release['requiresPhp'],
		];
	}

	/**
	 * The "View details" modal.
	 *
	 * @param mixed  $result Default false.
	 * @param string $action API action.
	 * @param object $args   API arguments.
	 * @return mixed
	 */
	public function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || self::SLUG !== ( $args->slug ?? '' ) ) {
			return $result;
		}

		$release = $this->release();

		if ( null === $release ) {
			return $result;
		}

		return (object) [
			'name'          => 'Blicks Connect',
			'slug'          => self::SLUG,
			'version'       => $release['version'],
			'author'        => 'Blicks',
			'homepage'      => 'https://github.com/' . self::REPO,
			'requires'      => $release['requires'],
			'requires_php'  => $release['requiresPhp'],
			'last_updated'  => $release['published'],
			'download_link' => $release['package'],
			'sections'      => [
				'changelog' => '' === trim( $release['changelog'] )
					? '<p>' . esc_html__( 'No release notes.', 'blicks-connect' ) . '</p>'
					: self::markdown( $release['changelog'] ),
			],
		];
	}

	/** Forget the cached release, so the version just installed is not offered again. */
	public function flush(): void {
		( $this->cacheDelete )( self::CACHE_KEY );
	}

	/**
	 * Just enough Markdown for GitHub's generated release notes: headings, bullets, bold and links.
	 * Everything is escaped first, so the notes cannot inject markup into the admin.
	 */
	public static function markdown( string $text ): string {
		$html = [];
		$list = false;

		foreach ( (array) preg_split( '/\R/', trim( $text ) ) as $line ) {
			$line = htmlspecialchars( trim( (string) $line ), ENT_QUOTES, 'UTF-8' );
			$line = (string) preg_replace( '/\*\*(.+?)\*\*/', '<strong>$1</strong>', $line );
			$line = (string) preg_replace( '#(https?://[^\s<]+)#', '<a href="$1">$1</a>', $line );

			if ( preg_match( '/^[*-]\s+(.*)$/', $line, $m ) ) {
				if ( ! $list ) {
					$html[] = '<ul>';
					$list   = true;
				}
				$html[] = '<li>' . $m[1] . '</li>';
				continue;
			}

			if ( $list ) {
				$html[] = '</ul>';
				$list   = false;
			}

			if ( preg_match( '/^#{1,6}\s+(.*)$/', $line, $m ) ) {
				$html[] = '<h4>' . $m[1] . '</h4>';
			} elseif ( '' !== $line ) {
				$html[] = '<p>' . $line . '</p>';
			}
		}

		if ( $list ) {
			$html[] = '</ul>';
		}

		return implode( "\n", $html );
	}
}
