# Blicks Connect

One MCP endpoint for a whole WordPress site, with access areas the site owner controls.
Works on any WordPress 6.9+ site with PHP 8.1+; Blicks is not required.

## Install

**[⬇ Download blicks-connect.zip](https://github.com/blicks-dev/blicks-connect/releases/latest/download/blicks-connect.zip)** (always the latest release)

1. Download `blicks-connect.zip` with the link above, or from the [latest release](https://github.com/blicks-dev/blicks-connect/releases/latest) page.
2. In WordPress, go to Plugins → Add New → Upload Plugin, choose the zip and activate it.
3. Go to Settings → Blicks Connect and add a connection.

New releases show up on the Plugins screen like any other update. Blicks Connect is not on
WordPress.org; updates come from this repository's releases.

## Develop

```bash
composer install
composer install -d tools/phpunit
composer test     # unit tests
composer lint     # WordPress coding standards
```

The plugin bundles the WordPress MCP Adapter through Composer. `tools/release/build.sh` builds
the release zip into `dist/`.

## Release

1. Set the version in the plugin header, `BLICKS_CONNECT_VERSION` and the readme's `Stable tag`.
2. Commit, then push a tag: `git tag v0.2.0 && git push origin v0.2.0`.
3. The release workflow runs the tests and lint on PHP 8.1, builds the zip and publishes the
   GitHub Release. A tag with a suffix (`v0.2.0-rc.1`) becomes a prerelease, which sites are
   never offered.

## Licence

GPL-2.0-or-later, the same as WordPress: version 2 of the GNU GPL, or any later version. See
[LICENSE](LICENSE) for the version 2 text. The release zip also carries
[`wordpress/mcp-adapter`](https://github.com/WordPress/mcp-adapter), `wordpress/php-mcp-schema`
and `automattic/jetpack-autoloader`, all under GPL-2.0-or-later.
