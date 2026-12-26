#!/bin/sh
# Fetch the pinned @venture/crypto-core shared library (ADR 0014) for one platform and verify it.
#
#   infra/crypto-core/fetch.sh <asset> <destination>
#   e.g. infra/crypto-core/fetch.sh libventure_crypto_core-darwin-arm64.dylib storage/crypto-core/libventure_crypto_core.dylib
#
# The release tag (VERSION) and every asset's SHA-256 (SHA256SUMS) are committed here: the download is refused
# unless it matches byte for byte. The repository is private, so a GitHub token is needed — $GITHUB_TOKEN, or
# the token inside $COMPOSER_AUTH (the Docker build's secret), or `gh auth token`. It is never printed.
# shellcheck disable=SC2016 # the PHP one-liners are single-quoted on purpose: their $variables are PHP's
set -eu

asset="${1:?asset name}"
dest="${2:?destination path}"
here="$(cd "$(dirname "$0")" && pwd)"
tag="$(tr -d ' \n' < "$here/VERSION")"
expected="$(awk -v a="$asset" '$2 == a { print $1 }' "$here/SHA256SUMS")"
[ -n "$expected" ] || { echo "crypto-core: $asset is not pinned in SHA256SUMS" >&2; exit 1; }

token="${GITHUB_TOKEN:-}"
if [ -z "$token" ] && [ -n "${COMPOSER_AUTH:-}" ]; then
    token="$(printf '%s' "$COMPOSER_AUTH" | php -r '$a = json_decode(stream_get_contents(STDIN), true); echo $a["github-oauth"]["github.com"] ?? "";')"
fi
if [ -z "$token" ] && command -v gh >/dev/null 2>&1; then
    token="$(gh auth token 2>/dev/null || true)"
fi
[ -n "$token" ] || { echo "crypto-core: no GitHub token (GITHUB_TOKEN, COMPOSER_AUTH or gh auth login)" >&2; exit 1; }

api="https://api.github.com/repos/Venture-CO-Group/venture-crypto-core"
# The token reaches curl on stdin (-H @-), never on its command line (visible in ps).
auth() { printf 'Authorization: Bearer %s\n' "$token"; }

# curl's own status is checked (sh has no pipefail): a refused token or a 404 is reported as that, not as "asset not found".
release="$(auth | curl -fsS --retry 3 --max-time 30 -H @- -H 'Accept: application/vnd.github+json' "$api/releases/tags/$tag")" ||
    { echo "crypto-core: could not read release $tag (the token cannot see the repository, or the network failed)" >&2; exit 1; }
id="$(printf '%s' "$release" | php -r '
    $r = json_decode(stream_get_contents(STDIN), true);
    foreach ($r["assets"] ?? [] as $a) { if ($a["name"] === $argv[1]) { echo $a["id"]; } }' "$asset")"
[ -n "$id" ] || { echo "crypto-core: $asset not found in release $tag" >&2; exit 1; }

tmp="$(mktemp)"
trap 'rm -f "$tmp"' EXIT
auth | curl -fsSL --retry 3 --max-time 120 -H @- -H 'Accept: application/octet-stream' \
    "$api/releases/assets/$id" -o "$tmp"

if command -v sha256sum >/dev/null 2>&1; then actual="$(sha256sum "$tmp" | awk '{ print $1 }')"; else actual="$(shasum -a 256 "$tmp" | awk '{ print $1 }')"; fi
[ "$actual" = "$expected" ] || { echo "crypto-core: checksum mismatch for $asset ($actual)" >&2; exit 1; }

mkdir -p "$(dirname "$dest")"
rm -f "$dest"
cp "$tmp" "$dest"
chmod 0444 "$dest"
echo "crypto-core $tag: $asset verified -> $dest"
