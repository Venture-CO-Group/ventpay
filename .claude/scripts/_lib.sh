#!/usr/bin/env bash
# Shared helpers for venture-kit hooks.
# Reads the hook stdin payload once into $HOOK_JSON and exposes jget().

read_payload() { HOOK_JSON="$(cat)"; export HOOK_JSON; }

# jget <dotted.path> -> value or empty string
jget() {
  printf '%s' "$HOOK_JSON" | python3 -c '
import sys, json
try:
    d = json.load(sys.stdin)
except Exception:
    sys.exit(0)
for k in sys.argv[1].split("."):
    if isinstance(d, dict):
        d = d.get(k, "")
    else:
        d = ""
        break
print(d if isinstance(d, str) else json.dumps(d))
' "$1" 2>/dev/null
}

project_dir() {
  if [ -n "$CLAUDE_PROJECT_DIR" ]; then printf '%s' "$CLAUDE_PROJECT_DIR"; else pwd; fi
}

load_conf() {
  local d; d="$(project_dir)"
  [ -f "$d/.claude/venture.conf" ] && . "$d/.claude/venture.conf"
  return 0
}

deny() { echo "$1" >&2; exit 2; }
