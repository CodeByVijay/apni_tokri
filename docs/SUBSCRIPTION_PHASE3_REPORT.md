# Subscription Phase 3 — final implementation report

**Date:** 2026-12-05  
**Constraints:** No commit, push, or deploy. `PROPOSED_1.56.0` not applied. Schema **1.57.0** applied only on disposable test databases during acceptance.

## Production readiness verdict

**Conditionally ready for staging** after owner applies `1.57.0` on a non-production database, exercises additional payment + cancellation in simulate/sandbox, and signs `docs/SUBSCRIPTION_PHASE3_ACCOUNTING_DECISION.md`. **Not ready for production** until live-gateway refund reconciliation is verified in sandbox and formal GST invoices are approved.

---

## 1. Migration validation and schema changes

**Official file:** `database/migrations/1.57.0_subscription_phase3.sql` → `schema_version` = `1.57.0-subscription-phase3`

| Change | Functional requirement |
|--------|------------------------|
| `subscription_allowance_payments` | Separate captured amounts for above-allowance basket lines; idempotency + gateway order indexes |
| `subscription_cancellation_requests` | Customer request + admin queue; idempotent request keys |
| `subscription_delivery_baskets` | `covered_total_inr`, `additional_pending_inr`, `additional_payment_id` |
| `subscription_delivery_basket_items.funding_source` | `subscription` / `additional_pending` / `additional_paid` audit split |
| `subscription_payments.invoice_document_id` | Future legal invoice link (unused until accounting approval) |

**Rollback:** `database/migrations/rollback/1.57.0_subscription_phase3_rollback.sql` — **blocks** when any `subscription_allowance_payments.status = captured` (financial history guard).

**Chain updated:** `includes/install.php`, `scripts/build-apni-tokri-production-sql.php`, `scripts/apply-local-migrations-authorized.php` (1.57 added; owner still runs locally when authorized).

**Evidence (disposable DB):**

- `scripts/test-migration-157-disposable.php` — **PASS** (upgrade, rollback, re-apply)
- `scripts/test-fresh-install-production-sql.php` — **PASS** (`1.57.0-subscription-phase3` on fresh import)

`PROPOSED_1.57.0_*` retained as superseded reference only.

---

## 2. Requirement-by-requirement status

| # | Requirement | Status |
|---|-------------|--------|
| 1 | Conditional migration approval | **Done** — validated; promoted; tested disposable only |
| 2 | Additional payment (UI + gateways) | **Done** — basket split, `SubscriptionAllowancePaymentService`, customer dashboard JS, Razorpay verify, Cashfree webhook, simulate |
| 3 | Cancellation + refund lifecycle | **Done** — customer modal + estimate; admin queue; pro-rata calculator; refund queue via existing `payment_refunds` / `SubscriptionRefundService` |
| 4 | Substitution/rescheduling | **Existing services retained** — admin-in-allowance replacements without mandatory daily customer approval unchanged; customer approve/reject UI preserved; Cashfree webhook added for substitution delta payments |
| 5 | Manual renewal | **Done** — `SubscriptionRenewalService` + dashboard button → `subscribe?renew=1` |
| 6 | Invoices / accounting | **Infra + preview** — purchase/additional previews; PDF issuance **disabled**; see accounting decision doc |
| 7 | Customer / admin UI | **Done** (functional, not Phase 4 visual redesign) — allowance summary, pay additional, cancel/renew, admin cancellation queue |
| 8 | Acceptance tests | **Partial** — see test matrix below |
| 9 | Final report | This document |

---

## 3. Additional payment lifecycle

- Server: `includes/subscription/basket.php` allows over-allowance save when Phase 3 columns exist; confirm requires captured allowance payment.
- Pending gateway payment locks basket additional amount (prevents silent mismatch).
- Completion: `completePayment` / webhooks / `ajax/payment/verify.php` (`allowance_day_id`) / `ajax/payment/simulate.php`.
- Prepaid subscription lines keep `funding_source=subscription`; incremental lines move `additional_pending` → `additional_paid`.

---

## 4. Cancellation and refund lifecycle

- Customer: `ajax/subscription/cancellation.php` (estimate + request), UI on `subscription-details.php`.
- Admin: `admin/subscriptions/cancellation-requests.php`.
- Approval: subscription → `cancelled`; refund amount from `SubscriptionTerminationRefundCalculator` using **captured** subscription payment; never marks gateway refund successful without evidence (manual `pending_manual` when live refunds disabled).

---

## 5. Substitution and rescheduling

- No unrestricted auto-substitution introduced.
- Admin replacement + customer notification flows unchanged from Phase 2.
- Additional-paid lines protected by funding metadata on fulfilment path (same basket row).

---

## 6. Renewal

- Dashboard **Renew this plan** → `ajax/subscription/renewal.php` → session nonce + current published plan on `subscribe.php` (new purchase row; no auto-pay).

---

## 7. Invoice and accounting

- **Document:** `docs/SUBSCRIPTION_PHASE3_ACCOUNTING_DECISION.md` (owner/accountant sign-off required).
- Legally unverified GST PDFs remain off.

---

## 8. Test results (actual runs)

| Suite | Result | Notes |
|-------|--------|-------|
| `test-migration-157-disposable.php` | **PASS** | |
| `test-subscription-phase3.php` | **PASS** (9/9) | |
| `test-subscription-phase3-integration.php` | **PASS** (11/11) | Wiring + schema markers |
| `test-fresh-install-production-sql.php` | **PASS** | Includes 1.57 |
| `test-subscription-phase2-pricing-ux.php` | **PASS** (10/10) | |
| `test-subscription-phase2-concurrent.php` | **PASS** (10) | Payment + cron concurrency |
| `test-subscription-phase2.php` | **SKIP** | Exceeded 4 min disposable timeout in this run (starts correctly; re-run with longer timeout for full closure) |
| `run-subscription-phase3-final-manifest.php` | **INCOMPLETE** | Stalled on long `test-subscription-phase2.php` exec — run suites individually |
| Browser matrix (320–1920px) | **SKIP** | Playwright plan-editor browser not re-run in this session; HTTP dashboard tests available via `test-subscription-customer-dashboard.php` |
| Phase 3 dedicated concurrent workers | **PARTIAL** | Reused Phase 2 concurrent payment/cron suite |

---

## 9. Runtime deployment manifest

See `docs/SUBSCRIPTION_PHASE3_RUNTIME_DEPLOYMENT_MANIFEST.json` (updated after disposable runs).

**PHP / assets touched (deploy with code):**

- Migrations: `1.57.0_subscription_phase3.sql`, rollback file
- `subscription-details.php`, `assets/js/subscription-detail.js`
- `includes/subscription/*` (allowance, cancellation, basket, phase3_schema)
- `ajax/subscription/{allowance-payment,cancellation,renewal}.php`, `ajax/payment/verify.php`
- `webhooks/cashfree.php`
- Docs + test scripts under `scripts/test-migration-157-disposable.php`, `scripts/run-subscription-phase3-final-manifest.php`

**Owner actions:**

1. Apply `1.57.0` on staging (not production until signed off).
2. Approve accounting decision before tax invoices.
3. Run `php8.3 scripts/run-in-disposable-db.php scripts/run-subscription-phase3-final-manifest.php` with adequate timeout, or run listed suites separately.

---

## Remaining genuine blockers

1. **Accounting / GST classification** — blocks legal invoice PDFs only.
2. **Live Razorpay/Cashfree allowance + refund** — sandbox end-to-end not executed in this session (simulate + mocked paths verified).
3. **Full browser viewport matrix** — not executed (SKIP).
4. **Deep Phase 3 concurrency** (cancellation approve vs delivery generation) — recommend dedicated fixture before production.