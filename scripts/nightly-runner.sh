#!/usr/bin/env bash
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$REPO_ROOT"

TRACK=""
ROUND=""
DRY_RUN=0

while [ $# -gt 0 ]; do
  case "$1" in
    --track) TRACK="$2"; shift 2 ;;
    --round) ROUND="$2"; shift 2 ;;
    --dry-run) DRY_RUN=1; shift ;;
    *) echo "Ismeretlen argumentum: $1"; exit 1 ;;
  esac
done

M0_DONE=0
if git tag --list | grep -qx "m0"; then
  M0_DONE=1
fi

if [ -n "$TRACK" ] && [ "$M0_DONE" -eq 0 ]; then
  echo "HIBA: az M0 még nincs lezárva (nincs 'm0' tag). Párhuzamos track nem indítható."
  echo "Futtasd track nélkül; a runner az M0 packeteket veszi sorra."
  exit 1
fi

if [ -z "$TRACK" ]; then
  SCOPE="M0"
else
  case "$TRACK" in
    A) SCOPE="M1" ;;
    B) SCOPE="M2" ;;
    C) SCOPE="M3" ;;
    *) echo "Érvénytelen track: $TRACK (A, B vagy C)"; exit 1 ;;
  esac
fi

NEXT_PACKET="$(grep -E "^\| ${SCOPE}\." BACKLOG.md | grep "⬜" | head -n 1 || true)"

if [ -z "$NEXT_PACKET" ]; then
  echo "Nincs nyitott packet a(z) ${SCOPE} fázisban."
  exit 0
fi

PACKET_ID="$(echo "$NEXT_PACKET" | awk -F'|' '{print $2}' | xargs)"
PACKET_NAME="$(echo "$NEXT_PACKET" | awk -F'|' '{print $3}' | xargs)"
BRANCH="$(echo "$NEXT_PACKET" | awk -F'|' '{print $4}' | tr -d '`' | xargs)"

echo "Packet:  $PACKET_ID — $PACKET_NAME"
echo "Ág:      $BRANCH"
echo "Scope:   $SCOPE"
[ -n "$ROUND" ] && echo "Kör:     $ROUND"

if [ "$DRY_RUN" -eq 1 ]; then
  echo "(dry-run: nem történik változtatás)"
  exit 0
fi

SCOPE_LC="$(echo "$SCOPE" | tr '[:upper:]' '[:lower:]')"
WORKTREE="../ventpay-${SCOPE_LC}-$(echo "$BRANCH" | tr '/' '-')"

if [ ! -d "$WORKTREE" ]; then
  git worktree add -b "$BRANCH" "$WORKTREE" main
fi

cd "$WORKTREE"

PROMPT="Olvasd el a CLAUDE.md-t, a docs/ventpay-fejlesztesi-terv.md ${PACKET_ID} packetjét,
és a hivatkozott spec-fejezeteket. Hajtsd végre a packetet pontosan a leírt promptot követve:
teszt előbb, majd implementáció, majd 'make check'. Ne lépj át emberi kaput, ne billents
éles kapcsolót, ne módosíts aranyminta-fixture-t. Írj PLAN-t először."

claude --dangerously-skip-permissions -p "$PROMPT" || {
  echo "A packet futása hibával zárult. A worktree megmarad átnézésre: $WORKTREE"
  exit 1
}

if ! make check; then
  echo "make check piros. PR nem nyílik."
  exit 1
fi

git add -A
git commit -m "${PACKET_ID}: ${PACKET_NAME}" || echo "Nincs commitolandó változás."
git push -u origin "$BRANCH"
gh pr create --fill --base main --head "$BRANCH" || echo "A PR létrehozása kihagyva."

echo "Kész. Auto-merge NINCS — a PR emberi review-ra vár."
