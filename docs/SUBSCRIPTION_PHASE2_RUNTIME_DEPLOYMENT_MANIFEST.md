# Subscription Phase 2 — runtime deployment manifest

Updated: 2026-12-05 (pricing UX closure merged into Phase 2 acceptance). **No deploy, migration, commit, or Phase 3 work in this cycle.**

## How to reproduce

```bash
php8.3 scripts/run-in-disposable-db.php scripts/run-subscription-phase2-final-manifest.php
```

Standalone pricing UX checks (no disposable DB required):

```bash
php8.3 scripts/test-subscription-phase2-pricing-ux.php
```

Machine-readable results: [`SUBSCRIPTION_PHASE2_RUNTIME_DEPLOYMENT_MANIFEST.json`](SUBSCRIPTION_PHASE2_RUNTIME_DEPLOYMENT_MANIFEST.json).

## Subscription plan editor — final pricing UX (this cycle)

| Area | Implementation |
|------|----------------|
| Original price validation | Client inline warning + remove action; submit guard; `SubscriptionPlanCompareAt::validateForSave` on save |
| Storefront / subscribe | Defensive `displayCompareAt`; strike-through + savings on `subscriptions.php` and `subscribe.php` |
| Recommendations | Helper text on both apply buttons; buttons disabled when `recommendations.*_available` is false; manual product cost ratio required for allowance recommendation (no silent 50% default) |
| Margin proof | Formula test proves applied recommended net allowance hits target margin (~20%); allowance recommendations unavailable without ratio |
| Layout | Delivery + smart pricing nested under **Pricing and benefits**; mobile `display:contents` order places profit panel after pricing inputs |
| Financial summary | Hero KPIs (profit, margin); target margin + total expenses; single status alert; breakdown in `<details>` |
| Delivery cost | Primary: **Your delivery cost per delivery**; optional override under advanced costing (override wins when &gt; 0, else policy field) |
| Help text | Shortened across plan editor sections |

## Payment layout HTTP failure (resolved)

**Root cause (evidence):** Stale `/tmp/at-subscription-payment-layout-fixture.json` from a prior run while HTTP used a different disposable DB via the active pointer.

**Fix:** Always re-seed at test start, assert CLI/HTTP DB identity, fresh cookie jar for the failure simulate path.

## Cashfree

**Cashfree sandbox credentials were not available / not used.** Tests use mocked HTTP or simulate gateway only.

## Plan id 6

On dev DB, plan **6** (`Test Weekly Plan`, ₹999, compare-at ₹1250) was **not edited**. Disposable browser fixture uses plan **15** (`P2-BROWSER-*`), not plan 6.

## Browser verification (pricing UX merged)

| Item | Result |
|------|--------|
| `test-subscription-phase2-pricing-ux.php` | **PASS** (10 checks) |
| Playwright plan editor matrix (`verify-subscription-plan-editor-browser.{php,mjs}`) | **SKIP/FAIL without disposable DB** or when Playwright missing; script extended for compare-at, recommendation independence, profit hero |
| IDE browser admin login | **BLOCKED** — default verify credentials did not establish session on this host |
| Re-run | Seed `scripts/seed-subscription-plan-editor-browser-fixture.php`, then Playwright or manual plan edit on fixture id (≠ 6) |

## Automated suite summary

**Important:** Full manifest must run inside `run-in-disposable-db.php`. A partial run on the shared dev DB reports multiple FAIL (exit 2) for disposable-only scripts.

| Script | Notes |
|--------|--------|
| `test-subscription-phase2-pricing-ux.php` | PASS on dev (10/10) |
| Other Phase 2 scripts | Require disposable DB — re-run manifest command above |

## New / updated artifacts

- `includes/subscription/compare_at.php`
- `scripts/test-subscription-phase2-pricing-ux.php`
- Form / JS / CSS: `includes/partials/admin/subscription-plan-form.php`, `assets/js/admin-subscription-plan-form.js`, `assets/css/admin-subscription-plan-form.css`
- `subscribe.php` — compare-at display aligned with storefront cards

## Optional migration

`database/migrations/PROPOSED_1.56.0_subscription_phase2_delivery_context.sql` — **not applied**.