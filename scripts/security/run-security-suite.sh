#!/usr/bin/env bash
# Run the Veggie Tokri security regression suite (local / disposable DB).
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"

PHP_BIN="${PHP_BIN:-php}"
RUNNER="$ROOT/scripts/run-in-disposable-db.php"

echo "=== Veggie Tokri security suite ==="
echo "PHP: $($PHP_BIN -v | head -1)"

TOTAL_FAIL=0
run_static() {
  local script="$1"
  echo ""
  echo "--- $script ---"
  if ! "$PHP_BIN" "$script"; then
  TOTAL_FAIL=$((TOTAL_FAIL + 1))
  fi
}

BACKUP_DIR="$ROOT/storage/backups"
mkdir -p "$BACKUP_DIR"
STAMP="$(date +%Y%m%d-%H%M%S)"
if command -v mysqldump >/dev/null 2>&1; then
  DB_NAME="$("$PHP_BIN" -r "
    require '$ROOT/includes/bootstrap.php';
    echo App::config()['database']['name'] ?? '';
  " 2>/dev/null || true)"
  if [[ -n "$DB_NAME" && "$DB_NAME" != veggie_tokri* ]]; then
    echo "Skipping mysqldump (unexpected DB name: $DB_NAME)"
  elif [[ -n "$DB_NAME" ]]; then
    DUMP="$BACKUP_DIR/pre-security-audit-${STAMP}.sql"
    echo "Backing up database $DB_NAME to $DUMP (schema+data, best effort)..."
    mysqldump --single-transaction --quick "$DB_NAME" >"$DUMP" 2>/dev/null || echo "mysqldump skipped (credentials/permissions)"
  fi
fi

run_static "$ROOT/scripts/security/audit-sql-security.php"
run_static "$ROOT/scripts/security/test-input-security.php"
run_static "$ROOT/scripts/security/test-file-upload.php"
run_static "$ROOT/scripts/security/audit-sensitive-files.php"
run_static "$ROOT/scripts/security/check-production-deploy.php"
run_static "$ROOT/scripts/security/test-cron-http-gate.php"

if [[ -f "$RUNNER" ]]; then
  echo ""
  echo "--- disposable DB integration ---"
  for s in test-authentication.php test-authorization.php test-commerce-security.php test-customer-auth-fail-closed.php test-idor-extended.php test-checkout-payment.php; do
    echo ""
    echo "--- $s (disposable) ---"
    if ! "$PHP_BIN" "$RUNNER" "$ROOT/scripts/security/$s"; then
      TOTAL_FAIL=$((TOTAL_FAIL + 1))
    fi
  done
else
  echo "WARN: $RUNNER missing — skipping DB integration scripts"
fi

if [[ -f "$ROOT/scripts/test-bulk-import-download-security.php" ]]; then
  echo ""
  echo "--- existing: test-bulk-import-download-security.php ---"
  if ! "$PHP_BIN" "$ROOT/scripts/test-bulk-import-download-security.php"; then
    TOTAL_FAIL=$((TOTAL_FAIL + 1))
  fi
fi

# Reuse existing security-adjacent regressions when present
for extra in test-cart-price-validation.php test-admin-session-timeout.php test-customer-session-timeout.php; do
  if [[ -f "$ROOT/scripts/$extra" ]]; then
    echo ""
    echo "--- existing: $extra ---"
    if [[ "$extra" == test-bulk-import-download-security.php ]]; then
      "$PHP_BIN" "$ROOT/scripts/$extra" || TOTAL_FAIL=$((TOTAL_FAIL + 1))
    else
      "$PHP_BIN" "$RUNNER" "$ROOT/scripts/$extra" || TOTAL_FAIL=$((TOTAL_FAIL + 1))
    fi
  fi
done

echo ""
if [[ "$TOTAL_FAIL" -gt 0 ]]; then
  echo "Security suite completed with $TOTAL_FAIL failing script(s)."
  exit 1
fi
echo "Security suite: all scripts passed."
exit 0