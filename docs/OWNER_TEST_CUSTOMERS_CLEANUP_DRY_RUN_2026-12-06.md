# Owner test customers — cleanup dry-run (policy + server audit)

**Date (IST):** 6 Dec 2026  
**Customers:** `id=1` (9407005023 Vijay Amule), `id=7` (9999955555 Test User)  
**Status:** Tooling ready · **no DELETE executed** · awaiting backup ack + execute approval

---

## Cleanup policy (implemented in CLI tooling)

| Preserve | Remove |
|----------|--------|
| `customers` rows 1 & 7 (identity, active, registration timestamps) | Saved `customer_addresses` (+ `last_selected_address_id` cleared) |
| `customer_registration_consents`, `customer_marketing_preferences` | Carts, cart items, cart activity, cart recovery rows |
| All `invoices` for these customers | Pending `notification_queue` for these customers |
| Orders with **invoice**, **refund_request**, or **razorpay/cashfree** payment/refund | `customer_otp_attempts`, `customer_remember_tokens` |
| Full order subgraph for retained financial orders | Test `support_tickets` (+ messages) |
| | Simulated / non-financial orders only (see classifier below) |
| | Customer notifications, push logs/registrations, reviews, meta CAPI, coupon **assignments** (not shared coupons) |

**Never:** truncate, sequence reset, inventory restock, gateway API calls, other customers.

---

## Order classifier (three buckets)

See **`docs/OWNER_TEST_CUSTOMERS_CLEANUP_DEPLOYMENT_MANIFEST.md`** for the canonical v2 rules.

Dry-run JSON includes `order_classification_summary`:

| Bucket | Meaning |
|--------|---------|
| `financial` | Captured/settled payments, invoices, refund workflow, completed gateway refunds |
| `ambiguous_retained` | Open completion exceptions, in-flight gateway refs, pending refunds |
| `unpaid_test_deletable` | Failed/abandoned attempts with no money collected |

**Not** classified from `orders.payment_status` alone. A live-gateway `payments` row with only `failed` or context-free `pending` does **not** force retention.

## Registration consent / marketing prefs (zero counts)

Audit JSON field `customer_privacy_retention` explains per-customer counts. Zero rows usually means the account predates consent/marketing migrations or was not created via OTP registration — not a script bug. Cleanup **never deletes** those tables for customers 1 & 7.

---

## Server-side read-only audit (required on production)

This agent cannot connect to production MySQL from the dev workspace. Run **on the hosting account** (cPanel Terminal or SSH) from the site docroot:

```bash
php8.3 scripts/audit-owner-test-customers-readonly.php
```

**Artifacts:**

- `storage/owner-test-customers-cleanup-dry-run.json` — exact retention/deletion counts
- Stdout summary: financial orders kept, invoices kept, estimated deletions

**Alternative (phpMyAdmin only):** import/run  
`scripts/sql/owner-test-customers-audit-readonly.sql`  
(SELECT-only; same classification queries)

**Upload checklist** (copy from repo; not a full app deploy):

- `scripts/audit-owner-test-customers-readonly.php`
- `scripts/execute-owner-test-customers-cleanup.php`
- `scripts/remove-owner-test-cleanup-artifacts.php`
- `scripts/includes/owner_test_customer_cleanup_lib.php`
- `scripts/sql/owner-test-customers-audit-readonly.sql` (optional)
- `docs/OWNER_TEST_CUSTOMERS_CLEANUP_DEPLOYMENT_MANIFEST.md` (policy; exclude from docroot)

### HTTP safety

`/scripts/` returns **403** on production (`.htaccess` deny). Scripts also exit unless `PHP_SAPI === cli`.

---

## Dry-run execute (no mutations)

```bash
php8.3 scripts/execute-owner-test-customers-cleanup.php --dry-run
```

---

## Live execute (only after your approval)

Prerequisites:

1. Production DB backup completed (you confirm with env flag).
2. Written approval to proceed.
3. Audit JSON reviewed on production.

```bash
APNI_TOKRI_OWNER_TEST_CLEANUP_BACKUP_ACK=1 \
APNI_TOKRI_OWNER_TEST_CLEANUP_EXECUTE=1 \
php8.3 scripts/execute-owner-test-customers-cleanup.php --execute
```

Post-verification — remove tooling from **production docroot**:

```bash
APNI_TOKRI_OWNER_TEST_CLEANUP_EXECUTE=1 \
php8.3 scripts/remove-owner-test-cleanup-artifacts.php --execute
```

---

## Admin UI cross-check (production, 6 Dec 2026)

High-level only — **authoritative counts are the JSON/SQL audit on the server**.

| Customer | Orders (admin) | Invoices (visible) | Notes |
|----------|----------------|--------------------|-------|
| 7 Test User | 29 | VT/2026-27/00001 + credit note on VT-261206 | 1 captured+refunded order; cart empty |
| 1 Vijay Amule | 12 | AT/2026-27/00001–00008 (+ credit notes) | Cart had lines; mix AT + VT |

Expect **most retained** orders on Vijay to be AT assists with issued tax docs; **most deletable** rows to be pending/failed VT attempts on Test User.

---

## Waiting on owner

1. Run production audit command (or SQL) and keep `storage/owner-test-customers-cleanup-dry-run.json` off public URLs.  
2. Reply: **backup done** (date/time) + **approve execute**.  
3. After successful cleanup + verification: run artifact removal script on production.