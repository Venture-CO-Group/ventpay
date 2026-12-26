#!/usr/bin/env bash
# Bring the deploy files in /srv/apps/ventpay up to a release.
#
#   update-scripts.sh <tag>        e.g. update-scripts.sh v1.19.0
#
# deploy.sh deploys an IMAGE; the scripts beside it (set-secret.sh, the Stripe
# scripts, the compose files, deploy.sh itself) are plain files on the box and
# do not change with a deploy — the image does not carry them (.dockerignore).
# Run this before `deploy.sh <tag>` whenever a release changes deploy/ (the
# CHANGELOG says so); deploy.sh warns when the files are from another release.
#
# All or nothing: every file is downloaded from the repository AT THE TAG into a
# temporary directory first, the shell scripts are syntax-checked, and only then
# are they moved into place one by one (rename: a script that is running — this
# one included — keeps its old inode). .env, owner.env and the state files are
# never touched. Needs `gh` signed in with read access to the repository (the
# same access 8.1 of the RUNBOOK uses for the first install).
set -euo pipefail

APP_DIR="${APP_DIR:-$(cd "$(dirname "$0")" && pwd)}"
REPO="${REPO:-Venture-CO-Group/ventpay}"
FILES=(deploy.sh init-env.sh set-secret.sh stripe-webhook-endpoint.sh stripe-portal-configuration.sh
    update-scripts.sh owner-maintenance.sh compose.prod.yml compose.data.yml pay.caddy onboard.caddy)

die() { echo "update-scripts: $*" >&2; exit 1; }

tag="${1:-}"
if ! [[ "$tag" =~ ^v[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$ || "$tag" =~ ^[0-9a-f]{40}$ ]]; then
    echo "usage: update-scripts.sh <tag>   (vX.Y.Z or a full 40-char commit SHA)" >&2
    exit 2
fi

# Pin the release to one commit first: a tag name could also name a branch,
# and a tag can be moved — every file below comes from this one commit.
if [[ "$tag" =~ ^[0-9a-f]{40}$ ]]; then
    sha="$tag"
else
    ref="$(gh api "repos/$REPO/git/ref/tags/$tag" --jq '.object.type + " " + .object.sha')" ||
        die "no tag $tag in $REPO; nothing changed"
    read -r kind sha <<<"$ref"
    if [ "$kind" = tag ]; then # annotated: the tag object points at the commit
        sha="$(gh api "repos/$REPO/git/tags/$sha" --jq '.object.sha')" || die "could not resolve tag $tag; nothing changed"
    fi
fi
[[ "$sha" =~ ^[0-9a-f]{40}$ ]] || die "tag $tag did not resolve to a commit; nothing changed"

cd "$APP_DIR"
staging="$(mktemp -d .update.XXXXXX)"
trap 'rm -rf "$APP_DIR/$staging"' EXIT

for f in "${FILES[@]}"; do
    gh api "repos/$REPO/contents/deploy/$f?ref=$sha" -H 'Accept: application/vnd.github.raw' >"$staging/$f" ||
        die "could not download deploy/$f at $tag; nothing changed"
    [ -s "$staging/$f" ] || die "deploy/$f at $tag is empty; nothing changed"
    if [[ "$f" == *.sh ]]; then
        [ "$(head -c 19 "$staging/$f")" = '#!/usr/bin/env bash' ] || die "deploy/$f at $tag is not a bash script; nothing changed"
        bash -n "$staging/$f" || die "deploy/$f at $tag does not parse; nothing changed"
        chmod 755 "$staging/$f"
    else
        chmod 644 "$staging/$f"
    fi
done

# compose.prod.yml's `ops` reads meili.env (the Meilisearch master key, M7.1): present, even if empty,
# before any one-off container runs with the new compose file.
[ -f "$APP_DIR/meili.env" ] || (umask 077 && : >"$APP_DIR/meili.env")

for f in "${FILES[@]}"; do
    mv -f "$staging/$f" "$APP_DIR/$f"
done
printf '%s\n' "$tag" >.scripts-tag.tmp && mv .scripts-tag.tmp .scripts-tag
printf '%s\n' "$sha" >.scripts-sha.tmp && mv .scripts-sha.tmp .scripts-sha
echo "deploy files updated to $tag ($sha, ${#FILES[@]} files); .env untouched" >&2
