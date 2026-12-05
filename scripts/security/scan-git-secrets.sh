#!/usr/bin/env bash
# Read-only Git secret pattern scan (names/commits only — never prints matching lines).
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"

echo "=== Git secret scan (read-only) ==="
echo "Branches: $(git branch -a 2>/dev/null | wc -l) refs"
echo "Tags: $(git tag -l 2>/dev/null | wc -l)"
echo ""

scan() {
  local label="$1"
  local pattern="$2"
  echo "--- $label ---"
  if ! git rev-parse --git-dir >/dev/null 2>&1; then
    echo "Not a git repository"
    return
  fi
  local commits
  commits="$(git log --all --oneline -i -S "$pattern" 2>/dev/null | head -8 || true)"
  if [[ -z "$commits" ]]; then
    echo "No history hits"
  else
    echo "$commits"
  fi
  local tracked
  tracked="$(git grep -l -E "$pattern" -- ':!*.md' ':!docs/**' 2>/dev/null | head -10 || true)"
  if [[ -n "$tracked" ]]; then
    echo "Tracked files (HEAD) matching pattern:"
    echo "$tracked"
  fi
  echo ""
}

scan 'config.local.php path' 'config.local.php'
scan 'Razorpay live key prefix' 'rzp_live_'
scan 'Stripe live prefix' 'sk_live_'
scan 'BEGIN PRIVATE KEY' 'BEGIN PRIVATE KEY'
scan 'VT_ADMIN_PASS' 'VT_ADMIN_PASS'

if git ls-files --error-unmatch storage/secrets/master.key >/dev/null 2>&1; then
  echo "--- TRACKED master.key ---"
  echo "WARNING: storage/secrets/master.key is still in the Git index (git rm --cached when approved)."
else
  echo "--- master.key ---"
  echo "Not tracked on HEAD (OK)"
fi

if git rev-list --all -- includes/config.local.php 2>/dev/null | head -1 | grep -q .; then
  echo "--- config.local.php blobs ---"
  echo "WARNING: includes/config.local.php exists in Git history — see PRE_LAUNCH_SECRET_ROTATION_RUNBOOK.md"
else
  echo "--- config.local.php blobs ---"
  echo "No reachable blobs on current refs (history may still exist on mirrors)"
fi

echo "Done."