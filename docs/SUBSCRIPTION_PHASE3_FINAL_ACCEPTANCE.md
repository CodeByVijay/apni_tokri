# Subscription Phase 3 — final acceptance closure

**Date:** 2026-12-05  
**Scope:** Acceptance gaps only (migration 1.57.0 already promoted). No deploy/commit. Disposable DB only for schema apply/tests.

## Production readiness verdict

**Ready for owner staging validation** — prepaid protection, refund queue schema, dashboard HTTP, and Phase 3 concurrency/refund suites pass on disposable DB. **Not ready for production** until: (1) accountant signs `SUBSCRIPTION_PHASE3_ACCOUNTING_DECISION.md`, (2) live Razorpay/Cashfree/sandbox E2E for allowance + cancellation refunds, (3) full `test-subscription-phase2.php` completes within CI timeout (see regression).

---

## 1. Prepaid basket protection (policy compliance)

**Policy:** Optional additional payment must not block prepaid delivery. Unpaid/failed additional → confirm/fulfil **last prepaid-eligible basket** (captured in audit before over-allowance edit); auto-confirm at cutoff restores prepaid or covered lines.

**Implementation:**
- `includes/subscription/prepaid_fallback.php` — audit capture/load
- `includes/subscription/basket.php` — capture before customize; confirm falls back to prepaid; `revertToPrepaidEligibleBasket()`
- `includes/subscription/auto_confirm.php` — over-allowance + unpaid additional → revert prepaid at cutoff

**Evidence:** `scripts/test-subscription-phase3-prepaid-protection.php` — **PASS** (disposable DB)

---

## 2. Dashboard failures (all four resolved)

**Root cause:** `SubscriptionInvoiceService::purchaseInvoicePreview` queried non-existent `customers.full_name`, aborting HTML mid-page (modals/customize never rendered).

**Fix:** `c.name AS customer_name` in `includes/subscription/subscription_invoice.php`.

**Evidence:** `scripts/test-subscription-customer-dashboard.php` — **PASS** (all checks including action labels, skip/restore modals, multi-day controls). HTTP/CLI DB identity verified in-test.

---

## 3. Phase 3 concurrency

**Evidence:** `scripts/test-subscription-phase3-concurrent.php` — **PASS**
- Duplicate simultaneous `completePayment` for allowance (single captured row)
- Duplicate `adminApprove` on cancellation (second rejected)
- Single refund queue row cap

Worker: `scripts/lib/concurrent_allowance_capture_worker.php`

---

## 4. Refund lifecycle

**Fixes:** `payment_refunds` inserts use `gateway` / `gateway_status` (not legacy `status`); `priorRefundsOnSubscriptionPayment` uses `gateway_status`; `blockingFulfilment` SQL ambiguity fixed.

**Evidence:** `scripts/test-subscription-phase3-refund-lifecycle.php` — **PASS** (full-before-first-delivery, prior refunds, pro-rata cap, cancellation queue not auto-SUCCESS)

**Unsupported live path note:** When `GatewayRefundService::liveGatewayRefundsEnabled()` is false, refunds queue as `gateway=manual`, `gateway_status=pending_manual` — owner must reconcile manually or enable live gateway refunds.

---

## 5. Substitution and rescheduling

**Evidence (regression):** `scripts/test-subscription-phase2-h6.php` — substitution reject/partial fixture (run in closure). Existing `SubscriptionSubstitutionService` + admin flows unchanged; no unrestricted auto-substitution added.

---

## 6. Migration safety

**Evidence:** `scripts/test-migration-157-disposable.php` — **PASS** (upgrade, rollback, re-apply)

**Rollback hardening:** `rollback/1.57.0_subscription_phase3_rollback.sql` now blocks when resolved `subscription_cancellation_requests` exist (approved/completed/refund linkage), in addition to captured allowance payments.

**Fresh install:** production SQL bundle includes 1.57.0 (rebuilt earlier in Phase 3 cycle).

---

## 7. Regression testing (disposable DB)

| Suite | Result |
|-------|--------|
| `test-migration-157-disposable.php` | PASS |
| `test-subscription-phase3.php` | PASS (9/9) |
| `test-subscription-phase3-integration.php` | PASS (11/11) |
| `test-subscription-phase3-prepaid-protection.php` | PASS |
| `test-subscription-phase3-concurrent.php` | PASS |
| `test-subscription-phase3-refund-lifecycle.php` | PASS |
| `test-subscription-customer-dashboard.php` | PASS |
| `test-subscription-phase2-pricing-ux.php` | PASS (10/10) |
| `test-subscription-phase1-blockers.php` | PASS (23/0/0) |
| `test-subscription-phase2-concurrent.php` | PASS |
| `test-subscription-phase2-h6.php` | PASS (this run) |
| `test-subscription-phase2.php` | **INCOMPLETE** — 900s timeout after 7 assertions; not classified as pass (runtime > 15 min in this environment) |

Skipped/not run this closure: full storefront browser matrix, `run-subscription-phase3-final-manifest.php` wrapper.

---

## 8. Browser acceptance

**Not executed** in this closure (Playwright/viewport matrix not run). Customer dashboard HTTP tests verify page structure, CSRF, and control strings at default Apache routing. Owner should run plan-editor/subscription browser scripts locally if required.

---

## 9. Accounting decision (full document)

See **`docs/SUBSCRIPTION_PHASE3_ACCOUNTING_DECISION.md`** (included in repo). Tax PDF issuance remains **disabled** pending owner/accountant checkboxes in that file.

---

## 10. Remaining blockers

1. Accountant approval of GST treatment (invoices only).
2. Live/sandbox gateway E2E for allowance + refund webhooks (code paths exist; not exercised against real gateways here).
3. Complete `test-subscription-phase2.php` in CI (increase timeout or optimize suite).
4. Optional browser viewport acceptance.

---

## Runtime manifest

Updated: `docs/SUBSCRIPTION_PHASE3_RUNTIME_DEPLOYMENT_MANIFEST.json`

**Key code touched this closure:**
- `includes/subscription/prepaid_fallback.php` (new)
- `includes/subscription/basket.php`, `auto_confirm.php`
- `includes/subscription/subscription_invoice.php`, `cancellation.php`, `termination_refund.php`, `refund.php`
- `database/migrations/rollback/1.57.0_subscription_phase3_rollback.sql`
- Test scripts: `test-subscription-phase3-prepaid-protection.php`, `test-subscription-phase3-concurrent.php`, `test-subscription-phase3-refund-lifecycle.php`