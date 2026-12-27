#!/usr/bin/env bash
# Refresh third_party/hitechcloud-sdk from the official SDK monorepo (sdk/php) at a commit.
# Usage: bin/fetch-sdk.sh <commit-sha>
set -euo pipefail
commit="${1:?usage: bin/fetch-sdk.sh <commit-sha>}"
root="$(cd "$(dirname "$0")/.." && pwd)"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
curl -sSfL "https://codeload.github.com/hitechcloudvn/hitechcloud-sdk/tar.gz/${commit}" -o "$tmp/sdk.tgz"
mkdir "$tmp/x" && tar -xzf "$tmp/sdk.tgz" -C "$tmp/x" --strip-components=1
dst="$root/third_party/hitechcloud-sdk"
rm -rf "$dst/src" && mkdir -p "$dst"
cp -R "$tmp/x/sdk/php/src" "$dst/src"
cp "$tmp/x/LICENSE" "$dst/LICENSE"
php -r '$c=json_decode(file_get_contents($argv[1]),true); unset($c["require-dev"],$c["autoload-dev"]); $c["version"]="2.1.0"; file_put_contents($argv[2], json_encode($c, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)."\n");' "$tmp/x/sdk/php/composer.json" "$dst/composer.json"
printf 'Copied from https://github.com/hitechcloudvn/hitechcloud-sdk (sdk/php) at commit %s.\nRefresh with bin/fetch-sdk.sh <commit>.\n' "$commit" > "$dst/PINNED"
echo "SDK refreshed to $commit; run composer update hitechcloud/sdk"
