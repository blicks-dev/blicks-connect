#!/bin/bash
# Build the WordPress.org zip: the files .distignore keeps, with production dependencies only.
#
#   tools/release/build.sh [out-dir]   → <out-dir>/blicks-connect.zip (default: dist/)
set -euo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
out="${1:-$root/dist}"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

mkdir -p "$work/blicks-connect" "$out"
rsync -a --exclude-from="$root/.distignore" --exclude=/vendor/ --exclude=/dist/ \
	--exclude=.DS_Store --exclude=.phpunit.result.cache --exclude=/.omc/ \
	"$root/" "$work/blicks-connect/"

( cd "$work/blicks-connect" && composer install --no-dev --optimize-autoloader --no-interaction --quiet )
rm -f "$work/blicks-connect/composer.lock"

rm -f "$out/blicks-connect.zip"
( cd "$work" && zip -qr "$out/blicks-connect.zip" blicks-connect )
echo "$out/blicks-connect.zip ($(du -h "$out/blicks-connect.zip" | cut -f1))"
