# Subscription Phase 4 — customer experience report

**Date:** 2026-12-05  
**Baseline:** Phase 1–3 behaviour unchanged (payments, allowance, entitlements, prepaid fallback).  
**Schema:** none.  
**Deploy:** not committed or deployed.

## Verdict

Presentation updates are in place for homepage, listing, purchase summary, payment copy, my subscriptions, and a collapsed optional customize section on the dashboard. **Production visual sign-off is not complete** because the required viewport interaction matrix was not executed in this session.

## Page changes

| Page | Change |
|------|--------|
| Homepage `#subscriptions` | Heading “Fresh vegetables. Delivered regularly.” Benefit list. Shared plan cards. No “Popular” badge. Single-plan grid uses `at-plans--single`. |
| `subscriptions.php` | Three-step explanation, FAQ, empty state, same plan cards. |
| `subscribe.php` | Financial rows follow included / upfront / deducted policies using server pricing fields only. |
| `subscription-payment.php` | Customer copy; amount layout unchanged. |
| `my-subscriptions.php` | Customer language, “Manage subscription”, “Explore plans”. |
| `subscription-details.php` | Customize basket collapsed in `<details>`. Reassurance that daily selection is not required. Phase 3 payment and cancellation remain. |

Plan card data comes from `SubscriptionCheckoutService::publicPlanCard()` including potential total product allowance (gross daily allowance × delivery count), not hardcoded prices.

## Tests

| Check | Result |
|-------|--------|
| PHP syntax of edited pages | Run during closure |
| `test-subscription-customer-dashboard.php` | **PASS** (disposable DB, after copy change) |
| Viewport browser matrix | **SKIP** |
| Screenshots | **Not captured** |

## Preserved

Gateway verification, activation, prepaid fallback, cancellation, and refund rules were not recalculated for this phase.

## Phase 6

See `docs/SUBSCRIPTION_PHASE6_ACCEPTANCE_CHECKLIST.md`.

## Manifest

`docs/SUBSCRIPTION_PHASE4_RUNTIME_DEPLOYMENT_MANIFEST.json`