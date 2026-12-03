# Blicks Connect

One MCP endpoint for a whole WordPress site, with access areas the site owner controls.
Works on any WordPress 6.9+ site; Blicks is not required.

## Develop

```bash
composer install
composer install -d tools/phpunit
composer test     # unit tests
composer lint     # WordPress coding standards
```

The plugin bundles the WordPress MCP Adapter through Composer. Run `composer install --no-dev`
before building a release zip.

## Licence

GPL-2.0-or-later. See [LICENSE](LICENSE).
