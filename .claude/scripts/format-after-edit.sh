#!/usr/bin/env bash
# PostToolUse: Edit|Write — formats what was just written and flags sensitive paths.
. "$(dirname "$0")/_lib.sh"
read_payload
load_conf
[ "${VENTURE_FORMAT:-on}" = "off" ] && exit 0

F="$(jget tool_input.file_path)"
[ -z "$F" ] && exit 0
[ -f "$F" ] || exit 0
PD="$(project_dir)"
cd "$PD" 2>/dev/null || exit 0

case "$F" in
  *.php)
    [ -x ./vendor/bin/pint ] && ./vendor/bin/pint --quiet "$F" >/dev/null 2>&1
    ;;
  *.vue|*.ts|*.tsx|*.js|*.mjs|*.css|*.scss|*.json)
    [ -x ./node_modules/.bin/prettier ] && ./node_modules/.bin/prettier --write "$F" >/dev/null 2>&1
    [ -x ./node_modules/.bin/eslint ] && ./node_modules/.bin/eslint --fix "$F" >/dev/null 2>&1
    ;;
esac

# Sensitive area -> remind the main thread that a second reviewer is mandatory.
SENSITIVE=""
case "$F" in
  *[Cc]rypto*|*[Kk]ms*|*[Vv]ault*|*[Pp]assword*|*[Aa]uth*|*[Tt]oken*|*[Kk]ey*|*[Pp]ayment*|*[Bb]illing*|*[Ii]nvoice*|*[Ss]ubscription*|*[Ss]ign*)
    SENSITIVE="1" ;;
esac

if [ -n "$SENSITIVE" ]; then
  python3 - "$F" <<'PY'
import json, sys
p = sys.argv[1]
print(json.dumps({
  "hookSpecificOutput": {
    "hookEventName": "PostToolUse",
    "additionalContext": (
      f"[venture-kit] Érzékeny terület módosult: {p}. "
      "A PR-kapu itt kötelezően tartalmazza a venture-security második reviewert. "
      "Kripto változás esetén KAT vektorok nélkül nincs átengedés."
    )
  }
}))
PY
fi
exit 0
