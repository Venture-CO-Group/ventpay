#!/usr/bin/env bash
# Deploy a released ventPay image to the trust box, blue/green.
#
#   deploy.sh <tag>        e.g. deploy.sh v1.0.0
#
# Only CI-built images from GHCR, pinned to a version tag (or a full commit
# SHA for an emergency rollback); never :latest, never a local build.
#
#   1. pull the image                     - fails: nothing changed
#   2. data stack (Redis) + archive volume - shared by both colours; a no-op once there
#   3. config/route/view/event:cache      - one-off container; proves the release
#                                           boots with this .env (a live Stripe key
#                                           with PAYMENTS_LIVE=false fails here).
#                                           Fails: nothing changed
#   4. pg_dump of the app database        - the way back if a migration misbehaves
#   5. migrate --force --isolated         - one-off, as the schema OWNER (owner.env);
#                                           expand-only (repo rule), so the serving
#                                           colour keeps working on the new schema
#   6. ventpay:verify-deployment          - the runtime role has no BYPASSRLS, secrets
#                                           are usable. Fails: the old colour keeps serving
#   7. start the release on the idle colour next to the serving one; wait for health
#   8. healthy   -> drain the old colour (its /up turns 503, the edge's health check
#                   moves traffic to the new one), then stop it gracefully
#      unhealthy -> discard the new colour; the old one never stopped serving
#
# Idempotent: deploying the running tag again converges to the same state.
# Never removes a volume. Never changes a live switch: those live in .env and
# only a human edits them.
set -euo pipefail

IMAGE="ghcr.io/venture-co-group/ventpay"
APP_DIR="${APP_DIR:-$(cd "$(dirname "$0")" && pwd)}"
BACKUP_DIR="${BACKUP_DIR:-/srv/backups/pg}"
PG_CONTAINER="${PG_CONTAINER:-trust-postgres}"
WAIT_TIMEOUT="${WAIT_TIMEOUT:-180}"
# Long enough for the edge (2 s health interval) to mark a draining colour down
# and for in-flight requests to finish before it is stopped.
DRAIN_SECONDS="${DRAIN_SECONDS:-8}"

log() { printf '%s [deploy] %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$*" | tee -a "$APP_DIR/deploy.log" >&2; }
die() {
    log "FAILED: $*"
    exit 1
}

tag="${1:-}"
if ! [[ "$tag" =~ ^v[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$ || "$tag" =~ ^[0-9a-f]{40}$ ]]; then
    echo "usage: deploy.sh <tag>   (vX.Y.Z or a full 40-char commit SHA; never 'latest')" >&2
    exit 2
fi

cd "$APP_DIR"
[ -f .env ] || die ".env missing in $APP_DIR (init-env.sh)"
[ -f owner.env ] || die "owner.env missing in $APP_DIR (init-env.sh); migrations need the schema owner"
if [ ! -f compose.prod.yml ] || [ ! -f compose.data.yml ]; then
    die "compose files missing in $APP_DIR"
fi
# Compose interpolation prefers the caller's environment over .env; the values
# the colours and the data stack read must come from .env alone.
unset APP_URL TRUSTED_PROXIES REDIS_PASSWORD MEILISEARCH_KEY BROADCAST_CONNECTION REVERB_APP_ID REVERB_APP_KEY REVERB_APP_SECRET REVERB_APP_MAX_CONNECTIONS

# mkdir is atomic everywhere (flock is not on every platform).
mkdir .deploy.lock 2>/dev/null || die "another deploy is running (remove $APP_DIR/.deploy.lock if it is stale)"
trap 'rmdir "$APP_DIR/.deploy.lock" 2>/dev/null || true' EXIT

previous="$(cat .deployed-tag 2>/dev/null || true)"
active="$(cat .active-color 2>/dev/null || true)"
if [ -z "$active" ]; then
    # No recorded colour must mean nothing runs; otherwise the state was lost and
    # guessing could leave an old colour serving forever.
    for c in blue green; do
        if [ -n "$(docker ps -q --filter "label=com.docker.compose.project=ventpay-$c")" ]; then
            die ".active-color is missing but ventpay-$c is running; write the serving colour into .active-color first"
        fi
    done
fi
if [ "$active" = blue ]; then next=green; else next=blue; fi

# Realtime (M7.2) is an opt-in profile of the colour: the `reverb` service runs only
# when the owner has put BROADCAST_CONNECTION=reverb in .env (the same line that makes
# the application publish to it) — one switch, not two that can disagree.
broadcast_connection="$(sed -n 's/^BROADCAST_CONNECTION=//p' .env | tail -1 | tr -d "\"'\r")"
colour_profiles=()
if [ "$broadcast_connection" = reverb ]; then colour_profiles=(--profile realtime); fi
colour() { # colour <name> <tag> <compose args...>
    local name="$1" release="$2"
    shift 2
    VENTPAY_TAG="$release" VENTPAY_COLOR="$name" docker compose -p "ventpay-$name" -f compose.prod.yml ${colour_profiles[@]+"${colour_profiles[@]}"} "$@"
}
# Meilisearch (M7.1) is an opt-in profile of the data stack: it runs only when the
# owner has put SEARCH_DRIVER=meilisearch in .env. Anything else leaves it stopped.
# meili.env holds the MASTER key (ops and the meilisearch container only); it must
# exist for compose to read, empty until set-secret.sh MEILISEARCH_MASTER_KEY fills it.
[ -f meili.env ] || (umask 077 && : >meili.env)
chmod 600 meili.env
search_driver="$(sed -n 's/^SEARCH_DRIVER=//p' .env | tail -1 | tr -d "\"'\r")"
data_profiles=()
if [ "$search_driver" = meilisearch ]; then data_profiles=(--profile search); fi
data() { docker compose -p ventpay-data -f compose.data.yml ${data_profiles[@]+"${data_profiles[@]}"} "$@"; }
ops() { colour ops "$tag" --profile ops run --rm --no-deps -T ops artisan "$@"; }

log "deploying $tag to $next (serving: ${previous:-nothing} on ${active:-no colour})"

# The files beside this script do not come with the image (update-scripts.sh).
# A note, not a stop: a rollback to an older tag runs with newer scripts on
# purpose, and the scripts stay backward compatible with the releases they serve.
scripts_tag="$(cat .scripts-tag 2>/dev/null || true)"
if [ "$scripts_tag" != "$tag" ]; then
    log "note: the deploy files here are from ${scripts_tag:-an unrecorded release}; if $tag changed deploy/, run ./update-scripts.sh $tag first"
fi

# 1. pull
docker pull "$IMAGE:$tag" >/dev/null || die "cannot pull $IMAGE:$tag; nothing changed"
log "pulled $(docker image inspect --format '{{index .RepoDigests 0}}' "$IMAGE:$tag" 2>/dev/null || echo "$IMAGE:$tag")"

# 2. the data stack and the archive volume must exist before any colour or one-off.
data up -d --wait --wait-timeout "$WAIT_TIMEOUT" >/dev/null || die "data stack (Redis) did not become healthy; nothing changed"
docker volume create ventpay-archive >/dev/null || die "cannot create the ventpay-archive volume; nothing changed"

# 3. preflight: the release must boot and cache with the production env.
for cache in config:cache route:cache view:cache event:cache; do
    ops "$cache" >/dev/null || die "$cache failed for $tag; nothing changed"
done
log "preflight caches OK"

# 4. pre-migration dump
db="$(sed -n 's/^DB_DATABASE=//p' .env | tail -1 | tr -d "\"'")"
[[ "$db" =~ ^[a-z][a-z0-9_]{1,30}$ ]] || die "DB_DATABASE missing or invalid in .env; refusing to migrate without a dump"
umask 077
mkdir -p "$BACKUP_DIR/$db"
dump="$BACKUP_DIR/$db/$db-predeploy-$tag-$(date -u +%Y%m%dT%H%M%SZ).dump"
if ! docker exec -u postgres "$PG_CONTAINER" pg_dump -U postgres -Fc "$db" >"$dump.partial"; then
    rm -f "$dump.partial"
    die "pre-migration dump of $db failed; nothing changed"
fi
mv "$dump.partial" "$dump"
log "pre-migration dump: $dump"

# 5. migrate, as the schema owner (ops gets owner.env)
ops migrate --force --isolated --no-interaction --database=pgsql_owner ||
    die "migration failed for $tag; ${active:-nothing} keeps serving $previous. Schema may be partially migrated: RUNBOOK 'Failed migration'"
log "migrations applied"

# 6. what only the real database can answer (role without BYPASSRLS, usable secrets)
ops ventpay:verify-deployment --no-interaction ||
    die "ventpay:verify-deployment failed for $tag; ${active:-nothing} keeps serving $previous"
log "deployment verified"

# 7. start the idle colour next to the serving one
if ! colour "$next" "$tag" up -d --remove-orphans --wait --wait-timeout "$WAIT_TIMEOUT"; then
    log "$tag did not become healthy on $next; discarding it"
    colour "$next" "$tag" --profile '*' down --remove-orphans ||
        log "warning: could not remove the failed $next colour; it receives no traffic while unhealthy, remove it by hand"
    die "$tag is NOT deployed; ${active:-nothing} keeps serving ${previous:-nothing} and was never stopped"
fi
log "$next is healthy on $tag"

# 8. record the new state, then drain and retire the old colour
printf '%s\n' "$tag" >.deployed-tag.tmp && mv .deployed-tag.tmp .deployed-tag
printf '%s\n' "$next" >.active-color.tmp && mv .active-color.tmp .active-color
if [ -n "$active" ] && [ "$active" != "$next" ]; then
    colour "$active" "${previous:-$tag}" exec -T web touch /tmp/ventpay-draining ||
        log "warning: could not mark $active as draining; stopping it anyway"
    sleep "$DRAIN_SECONDS"
    colour "$active" "${previous:-$tag}" --profile '*' down --remove-orphans || log "warning: could not stop $active; stop it by hand"
    log "retired $active ($previous)"
fi
log "deployed $tag on $next"
