#!/usr/bin/env bash
# Routine maintenance that needs the schema owner, from the host's cron.
#
#   owner-maintenance.sh [--dry-run]
#
# The owner's password (owner.env) reaches only the `ops` container, never the
# scheduler, so the retention prunes that run on `pgsql_owner` cannot be in the
# application's own schedule: they would fail with a connection error every
# time (HUMAN-QUEUE #174). This runs `ventpay:run-owner-maintenance` — every
# routine prune in sequence, each step isolated, a non-zero exit if any failed —
# in the deployed release's `ops` container, the same way the runbook runs any
# `ops` command. `ventpay:prune-fiscal` and `ventpay:prune-merchant-fiscal` are
# NOT part of it: they stay manual (#174 (a)).
#
# Host crontab (daily; the retention windows are days and months, so once a
# day is all any of them needs). Cron mails a non-zero exit to its MAILTO:
#
#   20 3 * * * /srv/apps/ventpay/owner-maintenance.sh >>/var/log/ventpay-owner-maintenance.log 2>&1
#
# Reaches the box with update-scripts.sh.
set -euo pipefail

APP_DIR="${APP_DIR:-$(cd "$(dirname "$0")" && pwd)}"

die() { echo "owner-maintenance: $*" >&2; exit 1; }

cd "$APP_DIR"
tag="$(cat .deployed-tag 2>/dev/null || true)"
[ -n "$tag" ] || die "no deployed release (.deployed-tag); nothing run"

# mkdir is atomic everywhere. A run that is still going is not started twice.
mkdir .owner-maintenance.lock 2>/dev/null || die "a run is already in progress (remove $APP_DIR/.owner-maintenance.lock if it is stale)"
trap 'rmdir "$APP_DIR/.owner-maintenance.lock" 2>/dev/null || true' EXIT

echo "owner-maintenance: $(date -u +%FT%TZ) release $tag" >&2
VENTPAY_TAG="$tag" VENTPAY_COLOR=ops docker compose -p ventpay-ops -f compose.prod.yml --profile ops run --rm --no-deps -T ops artisan ventpay:run-owner-maintenance "$@"
