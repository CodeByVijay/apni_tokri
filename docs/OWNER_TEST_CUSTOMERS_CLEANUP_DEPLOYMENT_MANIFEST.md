# Owner test customers cleanup — deployment manifest

**Scope:** Temporary CLI tooling on production docroot for customers `id=1` (9407005023) and `id=7` (9999955555) only.  
**Schema:** None. **No** sequence reset, stock restock, or shared coupon/product mutations.

Remove all listed files from production after verification (`remove-owner-test-cleanup-artifacts.php`).

---

## Upload these files (minimal set)

| Path | Role |
|------|------|
| `scripts/includes/owner_test_customer_cleanup_lib.php` | DB evidence classifier + plan builder |
| `scripts/includes/owner_test_gateway_verify_lib.php` | Read-only gateway verification + merged plan |
| `scripts/verify-owner-test-customers-gateway-readonly.php` | **Gateway verify** (GET APIs only) |
| `scripts/audit-owner-test-customers-readonly.php` | Audit JSON (applies gateway verify when present) |
| `scripts/execute-owner-test-customers-cleanup.php` | Dry-run / execute cleanup |
| `scripts/remove-owner-test-cleanup-artifacts.php` | Remove tooling after verification |
| `scripts/sql/owner-test-customers-audit-readonly.sql` | Optional phpMyAdmin SELECT audit |

**Generated on server (do not commit / keep off public URLs):**

- `storage/owner-test-customers-cleanup-dry-run.json`
- `storage/owner-test-customers-gateway-verify.json`

**Exclude from generic deploy bundles:** `docs/OWNER_TEST_CUSTOMERS_CLEANUP_*.md`

---

## Verification workflow (production docroot)

### 1) DB-only audit (baseline)

```bash
php scripts/audit-owner-test-customers-readonly.php
```

Expect three buckets: financial / ambiguous / unpaid test deletable.

### 2) Gateway verification (required before execute)

Read-only calls via configured `RazorpayGateway` / `CashfreeGateway`. Verifies:

- All **ambiguous** orders (e.g. 30 on current production dry-run)
- **Deletable** orders that still have `gateway_order_id` / `gateway_payment_id`

```bash
php scripts/verify-owner-test-customers-gateway-readonly.php
```

**Output:** `storage/owner-test-customers-gateway-verify.json`

- `post_gateway_plan_summary` — merged counts after gateway evidence
- `order_verifications[]` — sanitized gateway payloads (no secrets)
- `retained_document_snapshots` — invoice `snapshot_json` + order `delivery_snapshot_json` checks
- `execution_ready` — `true` only when no blocking API/snapshot issues

Exit code `0` = ready; `2` = blocking issues (do not execute).

### 3) Re-audit with gateway plan applied

```bash
php scripts/audit-owner-test-customers-readonly.php
```

Audit JSON includes `gateway_verification` and uses the merged plan when the verify file exists.

### 4) Dry-run execute (no mutations)

```bash
php scripts/execute-owner-test-customers-cleanup.php --dry-run --require-gateway-verify
```

Uses gateway-merged deletion set; refuses without `execution_ready` verify JSON.

### 5) Live execute (after backup ack)

```bash
APNI_TOKRI_OWNER_TEST_CLEANUP_BACKUP_ACK=1 \
APNI_TOKRI_OWNER_TEST_CLEANUP_EXECUTE=1 \
php scripts/execute-owner-test-customers-cleanup.php --execute --require-gateway-verify
```

`--execute` always requires gateway verification (`execution_ready=true`).

### 6) Remove tooling

```bash
APNI_TOKRI_OWNER_TEST_CLEANUP_EXECUTE=1 \
php scripts/remove-owner-test-cleanup-artifacts.php --execute
```

---

## Classifier summary

| Stage | Source |
|-------|--------|
| DB v2 | `owner_test_classify_order()` — invoices, captures, exceptions, not `payment_status` alone |
| Gateway | `verify-owner-test-customers-gateway-readonly.php` — live Razorpay/Cashfree GET status |
| Final | DB financial rows always retained; gateway can upgrade deletable→retain or confirm terminal unpaid |

**Never deleted:** customers 1 & 7, `customer_registration_consents`, `customer_marketing_preferences`, all invoices, financial order subgraphs.

**Address cleanup:** deletes `customer_addresses` only; retained invoices use immutable `invoices.snapshot_json`; invoiced orders keep `orders.delivery_snapshot_json` (checked in gateway verify step).

---

## Safety

- `/scripts/` denied over HTTP; CLI-only guards
- Customer IDs must resolve to `[1, 7]`
- No gateway mutations (GET-only via existing gateway classes)
- No credentials in verify JSON (masked gateway IDs only)
- `customer_subscriptions` present → execute aborts