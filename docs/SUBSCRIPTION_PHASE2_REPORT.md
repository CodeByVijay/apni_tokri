# Subscription Phase 2 — Implementation & Acceptance Report

Date: 2026-12-05  
Scope: Delivery policies, checkout address verification, Smart Subscription Pricing (admin), fulfilment reliability fixes (H2/H3/H5/H6), shared disposable DB for HTTP tests.  
No commit, push, or deploy performed.

## Summary

Phase 2 adds three subscription delivery charge policies with server-side checkout quoting, mandatory owned/serviceable delivery address before payment, immutable purchased pricing in `plan_snapshot_json`, Smart Pricing–aware admin estimates, and operational fixes for substitution rejection atomicity, cancellation credit schedule top-up, and admin visibility of stalled substitutions.

## Implementation

| Area | Files / behaviour |
|------|-------------------|
| Delivery policies | `includes/subscription/delivery_policy.php` — included / upfront / allowance deduction; fixed and zone (empty-basket) quotes |
| Smart pricing | `includes/subscription/smart_pricing.php` — menu day-1 costing via `PricingCalculator`, conservative allowance scenario, manual ratio, margin math |
| Plan persistence | `payment_rules_json.delivery_policy` + `smart_pricing` via `SubscriptionPlanValidator` |
| Checkout | `SubscriptionCheckoutService::beginPurchase(..., $addressId)` — validates address, builds pricing, enriches snapshot |
| Subscribe UI | `subscribe.php` — address picker, server recalc on address/slot change, payable summary |
| Payment UI | `subscription-payment.php` — policy lines, allowance, address snapshot |
| Basket allowance | `SubscriptionBasketService::dailyAllowance()` → net allowance from snapshot |
| Fulfilment address | Snapshot `checkout_context.customer_address_id` first; `legacyDefaultAddress()` for legacy only |
| Admin plan editor | Delivery + Smart Pricing sections in `subscription-plan-form.php`; live summary from PHP |
| Stalled subs (H2) | `SubscriptionFulfilmentService::searchStalledSubstitutionsForAdmin()` + `admin/subscriptions/stalled-substitutions.php` |
| H5 | `SubscriptionRefundService::applyDayCancellationCredit` calls `ensureScheduleCoversRemainingCredits` |
| H6 | `handleRejection()` validates partial policy and non-empty basket **before** status `rejected` |
| H3 | Existing `resolveDueSubscriptions()` in fulfilment/auto_confirm crons (unchanged, verified in Phase 1 suite) |
| HTTP/CLI same DB | `includes/test_db_pointer.php` + `.runtime/apni_tokri_http_test_db.json` + `ajax/health/test-db-identity.php` |

## Delivery policy examples (₹999 plan, 7 deliveries, ₹200 gross allowance, ₹30 fixed delivery)

| Mode | Payable | Net product allowance |
|------|---------|------------------------|
| Included | ₹999 | ₹200 |
| Upfront | ₹1209 | ₹200 |
| Deduct from allowance | ₹999 | ₹170 |

## Tests executed (disposable DB)

| Suite | Result |
|-------|--------|
| `scripts/test-subscription-phase2.php` | **9 passed, 0 failed** |
| `scripts/test-subscription-phase1-blockers.php` | **23 passed, 0 failed, 0 skipped** |
| `scripts/test-subscription-customer-dashboard.php` | **All checks passed** (HTTP DB identity aligned) |

Not run in this cycle (environment / time): multi-viewport Playwright layout matrix; live Cashfree sandbox charges (use simulate/webhook paths only).

## Migration

Production can run Phase 2 **without** schema changes — purchased terms live in `plan_snapshot_json` (`checkout_pricing`, `checkout_context`, `delivery_policy`).

Optional proposed index column (owner approval only):  
`database/migrations/PROPOSED_1.56.0_subscription_phase2_delivery_context.sql`

## Production cron

No new crons. Continue existing subscription fulfilment / auto-confirm jobs that already call `resolveDueSubscriptions()` for pause resume.

## Remaining business decisions

1. Approve or reject optional `subscription_checkout_address_id` column migration.  
2. Zone-based upfront quotes use empty-basket deterministic fee — confirm acceptable vs mandatory fixed rate for all zones.  
3. Unattended substitution timeout/fallback (H2) — admin visibility added; automatic cancel/refund policy still needs owner policy if customers never respond.  
4. Cashfree sandbox E2E on production-like credentials when available.

## Production readiness verdict

**Conditionally ready** for delivery-policy checkout and pricing protection after owner review of zone-quote behaviour and substitution stall policy. HTTP acceptance regression for customer dashboard is **closed** on this host when tests run via `run-in-disposable-db.php`. Full viewport browser pass and live gateway sandbox remain recommended before go-live.

## Deployment manifest (runtime files touched)

- `includes/subscription/delivery_policy.php` (new)
- `includes/subscription/smart_pricing.php` (new)
- `includes/test_db_pointer.php` (new)
- `includes/config.php`, `includes/bootstrap.php`
- `includes/subscription/plan.php`, `checkout.php`, `basket.php`, `refund.php`, `substitution.php`, `fulfilment.php`
- `subscribe.php`, `subscription-payment.php`
- `admin/subscriptions/plan-edit.php`, `stalled-substitutions.php`
- `includes/partials/admin/subscription-plan-form.php`
- `ajax/health/test-db-identity.php` (new)
- `scripts/test-subscription-phase2.php` (new)
- `scripts/run-in-disposable-db.php`, `scripts/test-subscription-customer-dashboard.php`