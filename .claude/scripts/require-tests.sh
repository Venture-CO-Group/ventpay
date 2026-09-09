#!/usr/bin/env bash
# SubagentStop: a developer agent must not finish without touching tests.
. "$(dirname "$0")/_lib.sh"
read_payload
load_conf
[ "${VENTURE_REQUIRE_TESTS:-on}" = "off" ] && exit 0

AGENT="$(jget agent_type)"
case "$AGENT" in
  venture-backend|venture-frontend) : ;;
  *) exit 0 ;;
esac

PD="$(project_dir)"
cd "$PD" 2>/dev/null || exit 0
git rev-parse --git-dir >/dev/null 2>&1 || exit 0

# Only nag once per subagent run, so we can never loop.
AID="$(jget agent_id)"
MARK="$PD/.claude/state/tests-warned-${AID:-unknown}"
mkdir -p "$PD/.claude/state" 2>/dev/null
[ -f "$MARK" ] && exit 0

CHANGED="$(git status --porcelain 2>/dev/null | awk '{print $NF}')"
[ -z "$CHANGED" ] && exit 0

CODE="$(printf '%s\n' "$CHANGED" | grep -E '\.(php|vue|ts|tsx|js)$' | grep -vEi '(^|/)(tests?|Tests?|e2e)/|\.(test|spec)\.' || true)"
TESTS="$(printf '%s\n' "$CHANGED" | grep -Ei '(^|/)(tests?|Tests?|e2e)/|\.(test|spec)\.' || true)"

if [ -n "$CODE" ] && [ -z "$TESTS" ]; then
  : > "$MARK"
  echo "BLOKKOLVA: a(z) $AGENT kódot módosított, de egyetlen tesztfájlt sem. A Venture szabály: teszt előbb." >&2
  echo "Érintett kódfájlok:" >&2
  printf '%s\n' "$CODE" | head -10 >&2
  echo "Írd meg a hiányzó tesztet (vagy hívd a venture-test agentet), és utána zárd le a munkát. Ha a változás tényleg tesztet nem igényel (tiszta formázás, komment), mondd ki, miért." >&2
  exit 2
fi
exit 0
