# Phase 1 implementation report

13 December 2026

## Executive summary

Phase 1 moves Meta CAPI delivery outside payment requests, binds Purchase events to approved environments and datasets, and checks consent and payment eligibility again before dispatch. Admin diagnostics show delivery state and distinguish Meta acceptance from attribution. The Claude AI Foundation requirements now include runtime provider administration, security, capability verification and quality-first usage. Antigravity owns the premium provider management UI.

## Confirmed causes and changes

The December 13 Meta Ads Integration Audit reviewed revision `012644f`. Source review confirmed the following issues.

| Before | Phase 1 |
| --- | --- |
| Payment completion and admin retry could call Meta directly. | The verified payment transaction writes the outbox. A CLI worker handles delivery, backoff, leases and retention. Admins can stop both channels from Connection & status. |
| A worker used whatever Dataset, credential and test code were configured at send time. Sandbox could be interpreted as live, and the development gate included a hardcoded host exception. | Deployment pins and explicit modes constrain eligible destinations. Checkout and queue rows carry their own destinations and environment. The worker quarantines ambiguous or conflicting records. |
| A structurally valid local cookie and old checkout snapshot could authorize delivery. Withdrawal only ran when storefront pages were rendered. | A CSRF-protected endpoint records a current account grant or withdrawal. The worker locks and checks consent at dispatch. Checkout captures less context and the worker scrubs old data. |
| HTTP success with zero events could be counted as a successful send. | The worker requires the provider to explicitly accept the submitted event and keeps separate success and failure diagnostics. |
| Local paid status and browser storage alone could trigger Purchase on a later order visit. Razorpay's signed return did not verify capture, and storefront webhooks accepted weak success evidence. | Razorpay storefront returns look up capture status and storefront webhook handling checks payment state. Browser and server use one Purchase record and stable ID. The original checkout browser claims a short-lived opportunity once. |
| Product keys diverged, cart events reflected requested lines, checkout refreshes emitted again, and optional Google tags ignored consent. | Storefront events share variant keys and use accepted quantity and price. Checkout has a session guard. Search results load no optional trackers to protect free text. GA4 and GTM have explicit consent gates. |

See [Architecture](ARCHITECTURE.md) for the before-and-after flow, expiry and consent boundaries, test/production routing and Purchase rules. [Razorpay checkout and capture guidance](https://hdfcbank-collectnow-docs.razorpay.com/payments/server-integration/php/integration-steps/) · [Cashfree webhook verification guidance](https://www.cashfree.com/blog/payment-gateway-integration-in-php/)

## Changed files

| Area | Files |
| --- | --- |
| Tracking runtime and controls | `includes/meta/{capi,consent,pixel}.php`, `includes/settings/meta_ads.php`, `includes/config.example.php`, `ajax/privacy/tracking-consent.php`, `cron/process_meta_capi.php`, `admin/meta/index.php`, `admin/meta/sections/{overview,pixel,capi,status}.php` |
| Payment and checkout | `includes/payment/{razorpay,service}.php`, `ajax/payment/verify.php`, `webhooks/cashfree.php`, `includes/commerce/checkout.php`, `payment.php`, `order.php`, `assets/js/apni-tokri.js` |
| Storefront events | `includes/commerce/cart.php`, `ajax/cart/add.php`, `includes/ai_support/shopping.php`, `includes/auth.php`, `includes/layout/head-public.php`, `includes/partials/consent-banner.php`, `assets/js/meta-{consent,events}.js`, `product.php`, `search.php` |
| Schema, test and docs | `database/migrations/1.74.0_meta_tracking_foundation.sql`, its rollback, `database/production/apni_tokri_production.sql`, `scripts/build-apni-tokri-production-sql.php`, `scripts/test-meta-capi.php`, `scripts/test-meta-browser.mjs`, `README.md`, `Apni_Tokri_Requirements.md`, `database/README.md`, and `docs/meta-marketing/` |

## Migration and rollback

- Forward migration adds account consent storage, destination and payment evidence to the outbox, a browser claim, failure history fields and an index for expiring checkout context. It quarantines unbound unsent rows and removes old order tracking metadata. Order business fields and unrelated JSON remain. Legacy delivery history is retained without treating it as verified acceptance.
- Existing deployments apply [1.74.0](../../database/migrations/1.74.0_meta_tracking_foundation.sql) once after their installed migration chain. The bundled clean-install SQL already includes the Meta schema change. Its overall schema baseline stays at 1.65 because it omits unrelated later migrations, while a full installation previously labeled 1.73 advances to the 1.74 label.
- Rollback is operational. Stop the worker, disable tracking through the admin, run the [rollback SQL](../../database/migrations/rollback/1.74.0_meta_tracking_foundation_rollback.sql) and keep both channels off before restoring older code. The rollback keeps additive schema and audit rows so they can be reused on redeployment. Quarantined payloads and removed tracking context are deliberately scrubbed. Avoid replaying legacy events or reapplying the forward DDL over a preserved schema.

## Worker and cPanel schedule

Use **every minute**, `* * * * *`. The exact command for the supplied project root is:

```sh
/usr/bin/php /var/www/html/veggie_tokri/cron/process_meta_capi.php
```

If cPanel uses another document root or PHP CLI, set the corresponding absolute paths. The production account's paths are **NOT VERIFIED**. For a standard cPanel home-root deployment the command takes this form:

```sh
/usr/bin/php /home/CPANEL_ACCOUNT/public_html/cron/process_meta_capi.php
```

Keep cron output private through cPanel email or a private log. Each run selects a bounded batch, observes a 20-second dispatch budget with a five-second per-request timeout, recovers stale leases, and emits aggregate counts. The status page shows the last completed run, oldest waiting row, current environment and destination, credentials and latest acceptance and failure. Automatic retry uses bounded backoff. Manual replay was removed from the admin.

## Verification and regressions

| Check | Result | Evidence |
| --- | --- | --- |
| Source syntax and whitespace | PASS | PHP lint, Node syntax checks and `git diff --check` |
| Tracking eligibility, local consent persistence, late revocation, dataset changes, duplicate payment and worker leases | PASS | 47 automated checks with disposable MySQL 8 and mocked Meta transport, including independent worker and payment processes |
| Browser re-grant, product variant and Google tag rules | PASS | Mocked DOM checks in `scripts/test-meta-browser.mjs` |
| Local admin, authentication, RBAC, CSRF, secrets, worker HTTP denial and Webhook signatures | PASS | Local HTTP probes against disposable MySQL with synthetic sessions, keys and payloads |
| Legacy schema migration, clean installation and rollback containment | PASS | Isolated MySQL rehearsals with legacy pending and historical sent rows |
| Cart, checkout and order creation | PASS | Cart price validation and checkout idempotency suites against disposable MySQL |
| Cashfree, Razorpay and payment workflow | PASS | Expiry and initiation regression suites, signed local Cashfree pending/success events, signed Razorpay verification with mocked authorized/captured gateway responses, and webhook/verification concurrency |
| Partner referral, coupon precedence and commissions | PASS | Local tagged referral capture and real attribution/commission writes in disposable MySQL with the Partner Hub schema |
| Smart Pricing and historical cost snapshots | PASS | Calculator suite and 39 cost snapshot and audit checks |
| Existing admin coverage | PASS for smoke test | Admin landing/dashboard and Meta pages rendered through local HTTP. Full admin browser suite remains NOT VERIFIED. |
| Live Meta, live Cashfree/Razorpay, Events Manager attribution, deployed tag containers and cPanel | NOT VERIFIED | No production database migration, gateway calls, live Meta events, ad spending, commits or pushes were performed. |

See [Test cases](TEST_CASES.md) for the behavior matrix and commands.

## Deployment checklist

1. Record the active database schema, backup policy and private encryption key location. Disable both Meta channels on the old deployment and allow existing payment requests to finish before applying the migration. Pause any old automated send or manual retry procedures.
2. Apply the migration, deploy the PHP and JavaScript changes, and verify the worker can run with tracking disabled. Check PHP CLI version, cURL, Sodium, MySQL DDL/locking support and outbound certificate validation.
3. Configure separate environments and deploy the correct dataset pins and canonical HTTPS URL. Verify `database.role = production` on the production deployment. Use a separate test dataset, Meta token and sandbox payment account on staging. Record who owns each credential.
4. Verify settings authorization and CSRF on the deployment. Review cPanel cron output, queue heartbeat, approved destination, quarantine counts, privacy disclosures and Google/Meta tag settings.
5. Complete the test Dataset checks below. Keep the production flags off until the deployment checks, staging results and account review are approved.

## Test Dataset checklist

1. In a staging or testing deployment, set both the production and separate test dataset pins. Confirm the environment badge. Select Test mode, set the test dataset ID, enter a token scoped to it, and enter a test event code. The staging test worker delivers server events only.
2. Use synthetic checkout data and sandbox/test gateway credentials. Confirm a denied or withdrawn choice produces no server event, then explicitly re-grant and place a new synthetic order. Verify failed and pending gateway states do not emit Purchase.
3. Complete one verified sandbox purchase. Confirm the worker reports accepted receipt in the admin and Meta Events Manager shows the matching Purchase under Test Events with INR and the expected amount. Repeat the return/webhook and confirm the same order produces one outbox row.
4. Check zero-response retry, outage, timeout, worker restart, cancellation and refund paths with the mocks. Confirm changing the test code or dataset does not reroute existing rows. Leave the production destination unused during these checks.
5. Confirm the account's automatic tags and compare eligible events, attribution and source quality before relying on advertising optimization. Actual browser/server overlap and account deduplication remain to be verified with approved assets.

## Readiness and next phase

The tracking foundation passed local and mocked acceptance. Production readiness remains **NOT VERIFIED** until the deployed cron, configuration, gateway and Test Dataset checks succeed. An event already in flight can finish after the visitor chooses withdrawal, and a lost HTTP acknowledgement can lead to a retried event with the same deterministic ID. A missed browser SDK attempt has no acknowledgement signal. Phase 2 adds independent attribution and conversion funnel measurement. Implement Dynamic AI Provider Management during the dedicated Claude AI Foundation phase.

## Phase 2 handoff

See the [Phase 2 implementation report](PHASE_2_REPORT.md), [backend data contract](WEBSITE_DATA_CONTRACT.md) and [Phase 2 verification](TEST_CASES.md#phase-2-website-measurement) for first-party attribution and conversion reporting.

## Phase 3 handoff

The read-only Meta Marketing API backend passed local and mocked acceptance. It adds secure account configuration, isolated background synchronization with local reporting, and exact account-scoped Meta entity matching for website-attributed paid orders. Live Meta access, deployed cron and account-specific fields are **NOT VERIFIED**. The [Phase 3 report](PHASE_3_REPORT.md) records the release and production verification checklist. The [Meta backend contract](META_DATA_CONTRACT.md) defines Antigravity's integration. Phase 4 can build on these source datasets and the [Phase 2 contracts](WEBSITE_DATA_CONTRACT.md) to calculate cross-source KPIs.

## Phase 4 handoff

The marketing KPI engine, period comparisons and product metadata passed deterministic and regression checks locally. The [Phase 4 report](PHASE_4_REPORT.md) lists verified fixture values and local coverage. The [KPI backend contract](KPI_DATA_CONTRACT.md) is the Antigravity integration reference. Live dashboard rendering and production-scale timing are **NOT VERIFIED**. The financial intelligence phase can add contribution metrics from historical item costs, delivery and payment expenses and recorded Partner commissions.

## Phase 5 handoff

The financial calculation engine, evidence coverage, cohort and budget scenario reports passed local checks. The [Phase 5 report](PHASE_5_REPORT.md) records formulas exercised with known fixture values, prior phase regressions and the deployment checklist. The [financial data contract](FINANCIAL_DATA_CONTRACT.md) defines Antigravity's reporting and simulation integration. Actual production gateway and delivery expense coverage, deployed dashboards and live Meta data remain **NOT VERIFIED**.

## Phase 6 scope

The complete [Phase 6 assignment](PHASE_6_REQUIREMENTS.md) is the authoritative requirements document for Dynamic AI Provider Management and the Advanced Claude AI Foundation. Keep future phase assignments in separate requirements documents before implementing them.

## Phase 6 handoff

The provider, model, tool, conversation and worker backend is documented in the [Phase 6 report](PHASE_6_REPORT.md). Antigravity can integrate through the [provider contract](AI_PROVIDER_DATA_CONTRACT.md), [tool registry](AI_TOOL_REGISTRY.md), and [workflow contract](AI_WORKFLOW_CONTRACT.md). Live providers and deployed cron remain **NOT VERIFIED**.

## Phase 7 scope

The [Phase 7 assignment](PHASE_7_REQUIREMENTS.md) defines entity attribution, campaign investigations, evidence-backed recommendations and proactive investigations. Antigravity owns the UI-08 presentation layer.

## Partner acquisition roadmap addition

Inspected Partner Hub registration and authentication, main application approval, storefront referral and coupon attribution, commissions, reversals and payouts. [Partner acquisition requirements for future phases](PARTNER_ACQUISITION_REQUIREMENTS.md) assign objective configuration and lifecycle measurement to Phase 8, followed by distinct Partner reporting, profitability and AI decision workflows. Phase 7 contains campaign investigation work only. Both applications' existing Partner runtime paths are preserved.

## Phase 7 handoff

The [Phase 7 report](PHASE_7_REPORT.md) and [campaign intelligence contract](AI_CAMPAIGN_INTELLIGENCE_CONTRACT.md) describe grouped entity website attribution, historical financial safeguards, campaign investigation jobs and nine opt-in proactive triggers. Thirty-one Phase 7 checks and all 257 Phase 1–6 checks passed locally. Partner acquisition measurement remains assigned to upcoming phases. Live providers, deployed cron and UI-08 remain **NOT VERIFIED**.

## UI-08 backend handoff

The [backend completion report](UI_08_BACKEND_COMPLETION_REPORT.md) specifies workspace totals, recommendation review, trigger history and the separate Partner Acquisition report. Existing Partner lifecycle and credited-order evidence now support the operational funnel, while paid recruitment attribution and cost remain unavailable. Phase 7 first-party campaign attribution was verified over HTTP. Antigravity retains ownership of UI-08.
