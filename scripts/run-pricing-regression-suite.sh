#!/usr/bin/env bash
# Run all Smart Pricing regression scripts (disposable DB).
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"
RUNNER=(php8.3 scripts/run-in-disposable-db.php)
TESTS=(
  scripts/test-pricing-calculator.php
  scripts/test-pricing-cost-settings.php
  scripts/test-pricing-audit.php
  scripts/test-pricing-bulk-history.php
  scripts/test-pricing-review.php
  scripts/test-pricing-publication-regression.php
  scripts/test-pricing-accept-save-all.php
  scripts/test-pricing-ux-phase.php
  scripts/test-catalogue-format-price.php
  scripts/test-pricing-whole-rupee.php
)
FAIL=0
for t in "${TESTS[@]}"; do
  echo "========== $t =========="
  if ! "${RUNNER[@]}" "$t"; then
    FAIL=$((FAIL + 1))
  fi
done
php8.3 scripts/verify-admin-product-pricing-quick-setup.php || true
if [[ "$FAIL" -ne 0 ]]; then
  echo "${FAIL} pricing test script(s) failed"
  exit 1
fi
echo "All pricing regression scripts passed."