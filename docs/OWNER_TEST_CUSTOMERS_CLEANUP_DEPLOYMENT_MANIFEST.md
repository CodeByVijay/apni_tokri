# Owner test customers cleanup — deployment manifest

**Scope:** CLI-only tooling on production docroot for customers `id=1` (9407005023) and `id=7` (9999955555) only.  
**Schema:** None. **No** sequence reset, stock restock, or shared coupon/product mutations.

---

## Upload these files (minimal set)

| Path | Role |
|------|------|
| `scripts/includes/owner_test_customer_cleanup_lib.php` | Shared classifier + plan builder |
| `scripts/audit-owner-test-customers-readonly.php` | Read-only audit → JSON |
| `scripts/execute-owner-test-customers-cleanup.php` | Dry-run / execute cleanup |
| `scripts/remove-owner-test-cleanup-artifacts.php` | Remove tooling after verification |
| `scripts/sql/owner-test-customers-audit-readonly.sql` | Optional phpMyAdmin SELECT audit |

**Do not upload** to public web roots: `storage/owner-test-customers-cleanup-dry-run.json` (generated on server).  
**Exclude from generic deploy bundles:** `docs/OWNER_TEST_CUSTOMERS_CLEANUP_*.md` (see `docs/PRODUCTION_DEPLOYMENT_EXCLUDE.txt`).

---

## Order classifier (v2 — payment evidence)

Dry-run and execute use **three buckets** (see `order_classification_summary` in audit JSON):

| Bucket | Decision | Action |
|--------|----------|--------|
| **Financial** | `retain_financial` | Keep full order subgraph |
| **Ambiguous** | `retain_ambiguous` | Keep — unresolved gateway/refund/exception |
| **Unpaid test** | `deletable_unpaid_test` | Delete order subgraph only |

**Retain financial** when any of:

- `invoices` row for `order_id`
- `refund_requests` row for `order_id`
- Live-gateway payment (`razorpay` / `cashfree`) with `status` ∈ `captured`, `reconciliation_required`, `refunded`, or `captured_at` set, or `amount_refunded_inr > 0`
- `payment_refunds` on a live-gateway payment with terminal success (`processed`, `completed`, `success`, `refunded`)

**Retain ambiguous** when not already financial, but any of:

- Open `payment_completion_exceptions` for the order
- Live-gateway payment `created` / `pending` / `authorized` **with** `gateway_order_id` or `gateway_payment_id`
- Non-failed, non-terminal `payment_refunds` on live-gateway payments
- Other non-`failed` live-gateway payment statuses not covered above

**Deletable unpaid test:** no financial or ambiguous signals — typical cancelled / failed checkout attempts with only `failed` or context-free `pending` rows.

`orders.payment_status` is **not** used as the sole classifier.

---

## Customer / privacy retention

Always preserved (never deleted by this script):

- `customers` rows 1 & 7
- `customer_registration_consents`, `customer_marketing_preferences` (counts may be **zero** for legacy registrations — audit JSON includes `customer_privacy_retention.investigation_notes`)

---

## Commands (production docroot)

**Read-only audit (run first after upload):**

```bash
php8.3 scripts/audit-owner-test-customers-readonly.php
```

Stdout reports: financial / ambiguous / unpaid-test order counts, deletion estimate, privacy notes.

**Dry-run execute (no mutations):**

```bash
php8.3 scripts/execute-owner-test-customers-cleanup.php --dry-run
```

**Live execute (backup ack required):**

```bash
APNI_TOKRI_OWNER_TEST_CLEANUP_BACKUP_ACK=1 \
APNI_TOKRI_OWNER_TEST_CLEANUP_EXECUTE=1 \
php8.3 scripts/execute-owner-test-customers-cleanup.php --execute
```

**Remove tooling when done:**

```bash
APNI_TOKRI_OWNER_TEST_CLEANUP_EXECUTE=1 \
php8.3 scripts/remove-owner-test-cleanup-artifacts.php --execute
```

---

## Safety

- `/scripts/` denied over HTTP; scripts exit unless `PHP_SAPI === cli`
- Customer IDs resolved from mobile must equal `[1, 7]` or abort
- Deletes scoped to deletable unpaid-test `order_ids` for those customers only
- `customer_subscriptions` present → abort (manual resolution)
- Transaction-wrapped execute path unchanged

---

## Policy reference

Operational notes: `docs/OWNER_TEST_CUSTOMERS_CLEANUP_DRY_RUN_2026-12-06.md` (update classifier section when revising policy).