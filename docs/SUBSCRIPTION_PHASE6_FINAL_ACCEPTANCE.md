# Subscription Phase 6 — Final acceptance

**Generated:** 2026-12-05 (Asia/Kolkata)  
**Scope:** Phases 1–5 subscription implementation closure, staging verification, production readiness assessment  
**Constraints observed:** No commit, push, deploy, or owner DB migrations applied. Plan ID 6 not modified.

## Readiness summary

| Layer | Status |
|-------|--------|
| Implementation (code paths for Phase 6 asks) | **Substantially complete** — homepage polish, public listing, admin within-budget substitution, storefront data fix, phase2 runtime fix |
| Staging / disposable verification | **Strong** — automated suites below; browser coverage **partial** |
| Production ready | **No** — accounting/GST, live gateway E2E, full viewport browser matrix, and optional PROPOSED migration approval remain |

## Section 1 — Homepage visual polish

| Requirement | Result | Evidence |
|-------------|--------|----------|
| Match homepage typography, cream, forest green, spacing | **PASS** | `at-section--cream`, `at-h2` on intro, `subscription-storefront.css` aligned with design tokens |
| Single plan: horizontal offer + pricing (not tiny centered card) | **PASS** | `subscription-storefront-solo-offer.php` + `index.php` |
| Multi-plan: compact intro + comparable cards | **PASS** | Prior + current CSS grid/swipe retained |
| Preserve customer copy + details modal | **PASS** | Card/modal partials unchanged in behaviour |
| Mobile swipe (multi) | **PASS** | `at-sub-grid--swipe` retained |
| No full homepage redesign | **PASS** | Subscription section only |
| UAT categories / broken images | **PASS (investigation)** | Categories `id` 3–5: `UAT uat-ing-*`, `status=published`, **no cover media** — leftovers from `test-unified-ingredients-acceptance.php` fixtures, not catalogue corruption. **Recommendation:** unpublish or hide from nav/homepage in admin; do not delete without owner confirmation. |

## Section 2 — Admin-managed product substitution

| Requirement | Result | Evidence |
|-------------|--------|----------|
| Staff replace unavailable product within vegetable budget | **PASS** | `SubscriptionSubstitutionService::adminApplyWithinAllowance()` |
| No silent extra charges | **PASS** | Rejects line/basket over allowance; paid flow remains `adminPropose()` + customer approval |
| Stock, basket status, reservations | **PASS** | `FOR UPDATE`, `holdForDay` after swap, fulfilment status cleared |
| Audit + notification | **PASS** | `SubscriptionAudit`, `SubscriptionNotificationDedupeService` |
| Duplicate / concurrent safety | **PASS** | Row lock; idempotent if already `approved` |
| Customer-paid substitution path preserved | **PASS** | `substitution-edit.php` dual actions |
| Reschedule when no replacement | **BLOCKED** | No dedicated admin reschedule-from-substitution UI; skip/carry-forward remains lifecycle path — needs product sign-off |
| Automated test | **PASS** | `scripts/test-subscription-phase6-admin-substitution.php` (6 assertions, disposable DB) |

## Section 3 — Operations dashboard

| Requirement | Result | Evidence |
|-------------|--------|----------|
| Today/tomorrow deliveries, prep, substitutions, payments, renewals, cron | **PASS (read model)** | `SubscriptionOperationsService::dashboard()`, `daily()`, `cronHealth()`; ops board links; **cron health card added** on `operations.php` |
| Prepaid vs collect distinction | **PASS** | Daily board payment column + copy |
| Authenticated browser walk-through | **NOT TESTED** | CLI `test-subscription-operations-read.php` only in this session |

## Section 4 — Actual expenses and profitability

| Requirement | Result | Evidence |
|-------------|--------|----------|
| Estimated vs actual separation | **PASS** | `profitability.php` + finance copy; Smart Pricing labelled as estimates |
| No zero-fallback for missing costs | **PASS** | Smart Pricing warnings / `missing_cost_coverage` |
| Actual expense migration | **BLOCKED** | No owner-approved schema for historical actuals beyond existing order/cost signals |
| Auto price/allowance changes | **PASS** | None introduced |

## Section 5 — Payment and financial lifecycle

| Requirement | Result | Evidence |
|-------------|--------|----------|
| Simulated / mocked flows | **PASS** | Phase 1–3 scripts (`test-subscription-phase1-blockers.php`, phase3 refund/integration/concurrent) |
| Live Razorpay / Cashfree sandbox E2E | **BLOCKED** | Owner credentials / explicit sandbox run not performed this session |
| Duplicate callback / idempotency | **PASS** | Phase 3 concurrent + prepaid protection scripts |

## Section 6 — Schedule, stock, entitlement

| Requirement | Result | Evidence |
|-------------|--------|----------|
| Frequencies + preview = activation rules | **PASS** | `test-subscription-schedule-interval.php`, `test-subscription-plan-schedule-preview.php` |
| Delivery charge policies on storefront | **PASS** | `activeForStorefront()` includes `payment_rules_json` (fixes card/modal policy text) |
| Skip/pause/cancellation credits | **PASS** | Phase 2/3 scripts (not re-run exhaustively this session) |

## Section 7 — Cron and unattended fulfilment

| Requirement | Result | Evidence |
|-------------|--------|----------|
| Job scripts present + documented | **PASS** | See deployment manifest cron section |
| Advisory locking / duplicate prevention | **PASS** | Phase 1 blockers + phase2 concurrent (prior passes) |
| Production cron install | **NOT TESTED** | Per restriction — commands documented only |

**Recommended production cron (Asia/Kolkata, PHP 8.3+):**

```cron
0,10,20,30,40,50 * * * * /usr/bin/php /var/www/html/veggie_tokri/cron/subscription_auto_confirm_baskets.php >> /var/log/veggie_tokri/subscription-auto-confirm.log 2>&1
5,20,35,50 * * * * /usr/bin/php /var/www/html/veggie_tokri/cron/subscription_generate_deliveries.php >> /var/log/veggie_tokri/subscription-generate-deliveries.log 2>&1
15 * * * * /usr/bin/php /var/www/html/veggie_tokri/cron/subscription_recover_reservations.php >> /var/log/veggie_tokri/subscription-recover-reservations.log 2>&1
```

Monitor via **Admin → Subscriptions → Background jobs** (`cron-health.php`).

## Section 8 — Accounting and subscription terms

| Requirement | Result | Evidence |
|-------------|--------|----------|
| Tax invoices disabled pending accountant | **PASS** | `docs/SUBSCRIPTION_PHASE3_ACCOUNTING_DECISION.md` unchanged |
| Published subscription terms link | **PASS** (dev DB) | `/page/subscription-terms` linked from real plan modal; disposable fixtures show fallback when CMS page absent |

## Section 9 — Regression and concurrency testing

| Script | Result | Notes |
|--------|--------|-------|
| `test-subscription-phase2.php` | **PASS** | 18 checks, ~11s disposable DB |
| Phase 2 timeout root cause | **FIXED** | Infinite `summarizePlan` allowance recheck recursion (`smart_pricing.php`) |
| `test-subscription-phase6-admin-substitution.php` | **PASS** | 6 checks |
| `test-subscription-phase2-h6.php` | **PASS** | 6 checks |
| `test-subscription-phase3-concurrent.php` | **PASS** | |
| `test-subscription-phase3.php` | **PASS** | 9 passed |
| `test-subscription-operations-read.php` | **PASS** | |
| `test-subscription-schedule-interval.php` | **PASS** | |
| `test-subscription-plan-schedule-preview.php` | **PASS** | |
| Full Phase 1–5 manifest re-run | **NOT TESTED** | Single batch subset only this session |
| Storefront cart/checkout unrelated regressions | **NOT TESTED** | Out of scope for timed batch |

## Section 10 — Browser acceptance

| Area | Result | Evidence |
|------|--------|----------|
| Homepage 1/2/3 plan fixtures + modals + delivery policies | **PASS** | Prior session screenshots + disposable fixture verification |
| Viewports 320–1920 full matrix | **NOT TESTED** | |
| Admin authenticated flows (board, substitution resolve) | **NOT TESTED** | |
| Customer purchase → payment → dashboard E2E | **NOT TESTED** | |
| Public `/subscriptions` listing | **PASS** | Login gate removed; loads for guests |

## Section 11 — Migration and deployment

| Item | Result |
|------|--------|
| Official chain through `1.57.0_subscription_phase3.sql` | **PASS** (disposable apply in phase3 tests) |
| `PROPOSED_1.56.0_subscription_phase2_delivery_context.sql` | **BLOCKED** | Not applied per instruction |
| `PROPOSED_1.57.0_subscription_phase3.sql` | **BLOCKED** | Not applied |
| Consolidated manifest | **PASS** | `SUBSCRIPTION_FINAL_RUNTIME_DEPLOYMENT_MANIFEST.json` |

## Changed files (Phase 6 delta)

- `includes/subscription/plan.php` — storefront SELECT includes `payment_rules_json`
- `includes/subscription/smart_pricing.php` — recursion guard; manual-ratio performance; conservative cache cap
- `includes/subscription/substitution.php` — `adminApplyWithinAllowance()`
- `includes/partials/subscription-storefront-solo-offer.php` (new)
- `includes/partials/subscription-storefront-intro.php`, plan card/detail (prior)
- `index.php`, `subscriptions.php`
- `assets/css/subscription-storefront.css`
- `admin/subscriptions/substitution-edit.php`, `stalled-substitutions.php`, `daily.php`, `operations.php`
- `scripts/test-subscription-phase6-admin-substitution.php` (new)

## Remaining production blockers

1. Accountant approval of `SUBSCRIPTION_PHASE3_ACCOUNTING_DECISION.md` before GST invoices  
2. Live/sandbox Razorpay and Cashfree payment + refund E2E  
3. Full browser viewport + authenticated admin/customer matrices  
4. Owner decision on unpublishing UAT ingredient-test categories (ids 3–5)  
5. Optional: admin reschedule UX when substitution stock is exhausted  

**Phase 6 checklist items remain open for production sign-off** — this document does not close the Phase 6 program gate.