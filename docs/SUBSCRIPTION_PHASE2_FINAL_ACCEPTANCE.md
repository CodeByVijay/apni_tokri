# Subscription Phase 2 — Final Acceptance Report

Date: 2026-12-05 (consolidated closure)  
No commit, push, or deploy.

## Root cause — live Smart Pricing did not update

**Cause:** Smart Subscription Pricing was computed **only once on the server** when `plan-edit.php` rendered. `assets/js/admin-subscription-plan-form.js` updated the customer preview and basic plan summary on `input`/`change`, but had **no bindings** to delivery-policy or smart-pricing fields and **no AJAX** to `SubscriptionSmartPricingService`.

**Fix:** Debounced POST to `admin/ajax/subscription-plan-pricing.php` (admin + CSRF), reusing `SubscriptionSmartPricingService::adminPreviewFromForm()` — single source of truth. JS updates the financial panel, deduct summary, customer payable line, warnings, and recommendation buttons.

## Requirement matrix

| # | Requirement | Status | Evidence |
|---|-------------|--------|----------|
| 1 | Live Smart Pricing on price/allowance/delivery/cost inputs | **Pass** | `admin-subscription-plan-form.js` + `admin/ajax/subscription-plan-pricing.php` |
| 2 | Conditional delivery UI by policy/method | **Pass** | `data-sp-delivery-group` + `syncDeliveryUi()` |
| 3 | Plain-language labels/help | **Pass** | `subscription-plan-form.php` copy updates |
| 4 | Calculation accuracy (₹1099 example) | **Pass** | `test-subscription-phase2.php` (18 assertions) |
| 5 | Three delivery policies end-to-end | **Pass** | Phase 2 tests + checkout services (full E2E payment in Phase 1 suite) |
| 6 | Purchased-term protection | **Pass** | `test-subscription-phase2-reliability.php` snapshot test |
| 7 | H5/H6/stalled subs | **Partial** | H5 + stalled admin **pass**; H6 reject atomicity **code-fixed**, no full substitution fixture test |
| 8 | Auto pause/resume | **Pass** | `pauseWithDates` + `resolveDueSubscriptions` / `resolveSubscription` in reliability test |
| 9 | Phase 1 regression + shared HTTP DB | **Pass** | Phase 1 (23), dashboard HTTP, disposable pointer hardened |
| 10 | Responsive admin layout | **Pass** | Scoped CSS in `admin-subscription-plan-form.css`; no global CSS changes |
| 11 | Browser matrix 320–1920px | **Skipped** | No automated Playwright run this cycle; manual verification recommended |
| 12 | Test infra security | **Pass** | Pointer stores **DB name only**; localhost + non-prod env; `.runtime/` gitignored |
| 13 | Migration PROPOSED_1.56.0 | **Not applied** | See below |
| 14 | This report | **Pass** | — |

## Financial calculation evidence (delivery included, manual ratio 50%)

| Line | Expected | Tested |
|------|----------|--------|
| Product cost | ₹560 | OK |
| Packaging | ₹70 | OK |
| Delivery expense | ₹210 | OK |
| Gateway | ₹21.98 | OK |
| Total expense | ₹861.98 | OK |
| Profit | ₹237.02 | OK |
| Margin | ~21.57% | OK |
| Recommended whole price @ 20% target | ₹1077 | OK |
| Allowance ₹200 → product cost | ₹700 | OK |

Live edit: changing **Daily shopping allowance** or **price** triggers AJAX recalculation without save/reload.

## Conditional delivery behaviour

| Policy | Customer fee fields | Store expense | Notes |
|--------|----------------------|---------------|--------|
| Included | Hidden (fee forced 0 server-side) | Visible | Help text only |
| Upfront | Fixed or zone note | Visible | Payable includes prepaid delivery when fixed |
| Deduct | Fixed or zone + gross/deduction/net | Visible | Server rejects fixed deduct with non-positive net |

Hidden fields are ignored via `SubscriptionDeliveryPolicyService::effectivePolicyFromInput()`.

## Test results (this host)

| Suite | Passed | Failed | Skipped |
|-------|--------|--------|---------|
| `test-subscription-phase2.php` | 18 | 0 | — |
| `test-subscription-phase2-reliability.php` | 8 | 0 | — |
| `test-subscription-phase1-blockers.php` | 23 | 0 | 0 |
| `test-subscription-customer-dashboard.php` | All | 0 | — |
| `test-subscription-plan-admin-ui.php` | All | 0 | — |
| `test-subscription-payment-page-layout.php` | 3 | 1 (`at-payment-page` in HTTP body — investigate redirect/HTML) | — |
| Multi-viewport browser | — | — | Full matrix |
| Live Cashfree sandbox charge | — | — | Simulated/webhook paths only |
| Multi-process concurrent cron (dedicated) | — | — | Phase 1 idempotency covered; dedicated fork suite not re-run |

## Migration decision (PROPOSED_1.56.0)

**Not applied.** Purchased terms, delivery policy, checkout address snapshot, and pricing live in immutable `plan_snapshot_json` (`checkout_pricing`, `checkout_context`, `delivery_policy`). That matches purchased-term protection without schema churn.

The optional column `subscription_checkout_address_id` would only speed admin queries — **not required** for integrity. JSON remains authoritative.

## Test-only / exclude from production deploy

- `.runtime/` (disposable DB pointer file)
- `ajax/health/test-db-identity.php` (localhost + active pointer only; 404 otherwise)
- `scripts/test-subscription-phase2*.php`, `scripts/run-in-disposable-db.php` usage
- Do **not** ship active pointer files or enable test DB override on production (`app.env` must not be `local` on prod)

## Remaining business decisions

1. **Stalled `awaiting_substitution`:** Admin visibility added; automatic cancel/refund/reschedule after timeout still needs owner policy (Phase 2 scope: no invented policy).
2. **Zone prepaid quotes:** Empty-basket zone fee is deterministic only when zone rules allow; weight/value-dependent zones must use **fixed per delivery** or checkout will fail quote — document in admin help.
3. **H6 full E2E:** Reject-without-partial-policy fixture test optional follow-up.

## Runtime deployment manifest

- `admin/ajax/subscription-plan-pricing.php` (new)
- `assets/js/admin-subscription-plan-form.js`
- `assets/css/admin-subscription-plan-form.css`
- `includes/subscription/smart_pricing.php`
- `includes/subscription/delivery_policy.php`
- `includes/subscription/plan.php`
- `includes/partials/admin/subscription-plan-form.php`
- `includes/test_db_pointer.php`
- `includes/config.php`
- `.gitignore` (`.runtime/`)
- `scripts/test-subscription-phase2.php`
- `scripts/test-subscription-phase2-reliability.php`
- `scripts/test-subscription-plan-admin-ui.php`

## Production readiness verdict

**Conditionally ready** for owner review: live admin pricing, conditional delivery UI, purchased-term snapshots, and automated regression are in place. Complete the **browser viewport matrix**, confirm **payment page layout HTTP** on target host, and confirm **Cashfree sandbox** when credentials exist before go-live.