#!/usr/bin/env bash
# PreToolUse: Bash — destructive-command guard + the commit test gate.
. "$(dirname "$0")/_lib.sh"
read_payload
load_conf
CMD="$(jget tool_input.command)"
[ -z "$CMD" ] && exit 0
PD="$(project_dir)"
cd "$PD" 2>/dev/null || exit 0

# --- 1. outright destructive ---
case "$CMD" in
  *"rm -rf /"*|*"rm -rf ~"*|*"rm -rf \$HOME"*|*":(){"*)
    deny "BLOKKOLVA: destruktív parancs. Ha tényleg ezt akarod, futtasd kézzel." ;;
esac

# --- 2. database wipe outside local ---
case "$CMD" in
  *migrate:fresh*|*db:wipe*|*migrate:reset*)
    APP_ENV_VAL="$(grep -E '^APP_ENV=' .env 2>/dev/null | head -1 | cut -d= -f2 | tr -d '"'"'"' ')"
    if [ -n "$APP_ENV_VAL" ] && [ "$APP_ENV_VAL" != "local" ] && [ "$APP_ENV_VAL" != "testing" ]; then
      deny "BLOKKOLVA: adatbázis-törlő parancs, miközben APP_ENV=$APP_ENV_VAL. Ez csak local/testing környezetben mehet."
    fi ;;
esac

# --- 3. never push straight to main ---
case "$CMD" in
  *"git push"*)
    BR="$(git rev-parse --abbrev-ref HEAD 2>/dev/null)"
    case "$CMD" in
      *" main"*|*" master"*|*":main"*|*":master"*)
        deny "BLOKKOLVA: közvetlen push a main/master ágra. Feature branch (feat/phaseN-<név>) + PR. Auto-merge soha." ;;
    esac
    if [ "$BR" = "main" ] || [ "$BR" = "master" ]; then
      deny "BLOKKOLVA: a(z) $BR ágon állsz. Válts feature branchre: git checkout -b feat/phaseN-<név>"
    fi ;;
esac

# --- 4. the commit test gate ---
case "$CMD" in
  *"git commit"*)
    [ "${VENTURE_GATE:-on}" = "off" ] && exit 0

    CHANGED="$(git diff --cached --name-only 2>/dev/null; git diff --name-only 2>/dev/null)"
    [ -z "$CHANGED" ] && exit 0

    # docs-only commits skip the gate
    if ! printf '%s\n' "$CHANGED" | grep -qvE '(\.md$|\.txt$|^docs/|^README|^CHANGELOG)'; then
      exit 0
    fi

    TEST_CMD="${VENTURE_TEST_CMD:-}"
    if [ -z "$TEST_CMD" ]; then
      if [ -f composer.json ] && grep -q '"test"' composer.json; then TEST_CMD="composer test"
      elif [ -x ./vendor/bin/pest ]; then TEST_CMD="./vendor/bin/pest"
      elif [ -f package.json ] && grep -q '"test"' package.json; then TEST_CMD="npm test --silent"
      fi
    fi
    [ -z "$TEST_CMD" ] && exit 0

    OUT="$(eval "$TEST_CMD" 2>&1)" && exit 0
    printf '%s\n' "$OUT" | tail -40 >&2
    deny "BLOKKOLVA: commit tiltva, a tesztek nem zöldek ($TEST_CMD). Javítsd a hibát — tesztet gyengíteni vagy skippelni nem megoldás. Ha egy teszt maga hibás, állj meg és kérdezz. (Kapu kikapcsolása: VENTURE_GATE=off a .claude/venture.conf-ban.)"
    ;;
esac
exit 0
