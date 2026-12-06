#!/usr/bin/env bash
# Fail if the tree contains files that must not be deployed to production docroot.
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
PHP_BIN="${PHP_BIN:-php}"
exec "$PHP_BIN" "$ROOT/scripts/security/check-production-deploy.php" "$@"