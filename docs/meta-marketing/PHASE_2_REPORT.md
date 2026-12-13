# Phase 2 implementation report

13 December 2026

## Summary and existing flow

Phase 2 adds first-party website attribution, consented conversion telemetry, an order attribution snapshot and reusable backend reports. The settings page uses the existing Marketing → Meta permissions. The UI contract was checked against Antigravity's proposed data shapes. The prototype was left untouched.

The audit confirmed that PHP session regeneration preserves the guest session data used by OTP and cart merge, while payment gateway returns and webhooks converge on authoritative capture records. Partner referral and coupon attribution already have their own order relationship. Cart recovery uses its own operational events and is outside this telemetry path. Delivery quotes, eligibility, fees and order minimums come from storefront services. The Android WebView uses the website session and JavaScript. Continuity depends on whether the user stays in that cookie jar through payment and return.

## Attribution and identity

- Capture supported UTM tags, Meta IDs, site source and placement from eligible landing pages. Keep a canonical path and optional external referrer domain. Keep a short-lived hash of a valid `fbclid` for touch recognition. Omit it and raw tracking query strings from order snapshots and reports.
- Reject duplicate and array-shaped values, unexpanded macros, unsupported fields, boundary-breaking length, control characters and obvious contact-like input. SEO redirects preserve supported tags and a valid partner `ref` value without changing the existing partner service. Manual URL tags and referrers are unverified evidence.
- A non-direct touch is a recognized tag or, when enabled, an external referrer domain on an eligible landing page. Direct revisits preserve prior eligible first and last touches. First touch selects the earliest eligible retained record; last touch selects the latest. Identical landings within 30 minutes collapse. Attribution expires using the admin window, with up to 64 touches retained per visitor.
- Current visit touch describes the active visit's arrival. A fresh direct visit starts with no current marketing touch. Site activity after 30 idle minutes opens a new measurement visit. Reopening a browser with the same valid cookie can preserve the visitor and eligible first/last touches.
- A random HttpOnly cookie identifies an internal browser record. It is scoped to the storefront. The first successful account login can adopt a guest browser's journey. Logout clears the cookie; account switching rotates it. A previous account's owned record never binds to another customer. Authentication, OTP state, guest cart merge and checkout continue through their normal entry points.
- The post-commit storefront order-creation hook inserts one snapshot per order, with the originating visit when analytics consent applies. It stores the eligible first, last and current touches when marketing consent applies. Retried checkouts and payment callbacks do not replace it. Reports use last eligible non-direct touch as the primary order model and retain first touch for comparison. Partner attribution and historical cost snapshots keep their separate relationships. A successful order commit during an analytics failure can leave its website attribution unknown.

### Suggested Meta URL parameters

Enter the following in the Meta Ads Manager URL parameters box. Leave the automatic click identifier to Meta. Keep IDs even when campaign names change.

```text
utm_source={{site_source_name}}&utm_medium=paid_social&utm_campaign={{campaign.id}}&utm_content={{ad.id}}&utm_id={{campaign.id}}&campaign_id={{campaign.id}}&adset_id={{adset.id}}&ad_id={{ad.id}}&site_source_name={{site_source_name}}&placement={{placement}}
```

Test the generated landing URL with approved assets before using it. The deployed ad account's expansion was **NOT VERIFIED**. [Meta URL parameters help](https://www.facebook.com/business/help/1016122818401732) · [Meta dynamic parameter reference](https://www.usedynamite.com/guides/meta-ads-url-parameters)

## Website events and data sources

| Event | Factual source and counting |
| --- | --- |
| Website visit, landing page view | A consented storefront route or eligible action opens a session; a supported visible entry route supplies the landing path. |
| Product view, variant selection, cart view | Valid product and catalogue variant references. Product and variant views deduplicate within each visit. Browser selection is authorized by the session's product view and checked against published catalogue data. |
| Add, update, remove | Successful persisted cart mutations. Quantity reflects the actual delta on add, the committed quantity on update or the removed quantity on delete. No-op and rejected operations do not create conversions. |
| Checkout started, serviceability, quote displayed | Checkout GET with a basket, server serviceability results and actual quote results served to checkout. Quote groups use the saved configured delivery-band bounds, fee, value and eligibility. |
| Coupon applied or rejected, OTP and checkout failures | Cart endpoint result and existing login/checkout error paths. Diagnostics store bounded categories and never the submitted code, phone, OTP, address or raw error message. |
| Payment initiated, failed or cancelled | Successful Cashfree/Razorpay payment session publication and verified provider results or payment expiry. Retry and webhook duplicates collapse by the local payment/order record. A provider session can contain more than one card or bank attempt. |
| Successful paid order | An authoritative live Cashfree/Razorpay capture on a storefront order. Reports select the earliest qualifying capture per order, independently of browser returns and repeated webhooks. |
| Order cancellation, confirmed refund | Committed customer/admin cancellations or verified refund completion through existing services. Original paid totals remain historical. Confirmed refunds appear separately, and do not add a Purchase. |
| Product unavailable, insufficient stock, out of coverage, minimum not met | Existing product and checkout validation results with known context. A result requiring more information is kept distinct from a definitive out-of-coverage observation. |

No Phase 2 event dispatches a Pixel or CAPI request. Some interactions cannot be measured, such as rejected requests before consent, a client disappearing mid-flow, or product pages for which no stable product ID is available.

## Consent, retention and AI data

Internal analytics requires the analytics choice. Attribution requires the marketing choice. Failure diagnostics additionally require the admin diagnostics switch. Operational checkout and payment processing do not depend on these choices. In production, a new measurement identity requires HTTPS. Marketing withdrawal clears that browser identity's stored touches and redacts its existing order attribution. Analytics withdrawal deletes its linked sessions and events, preserving operational order/payment records. An explicit browser preference save applies immediately when the service is available. An expired preference is observed on the next eligible request. An offline or inaccessible earlier cookie, including an identity rotated after logout, cannot identify prior records for immediate withdrawal. Retention expires those records. Service availability and browser storage affect completeness. Coarse device classification is optional evidence; raw user agents are outside Phase 2 storage.

The retention worker removes expired events, visits, snapshots and visitor records, and prunes expired touch history. Collection starts disabled and is independent from retention. Paid-order reports recognize documented live gateway capture fields and keep unknown and partial attribution visible. Future AI services receive aggregated scopes and should omit customer identities and click identifiers. See [data contract](WEBSITE_DATA_CONTRACT.md).

## Formulas and checked examples

- A visit cohort contains eligible sessions started in the selected date range. Strict progression is visit → product view → add to cart → checkout → quoted delivery → payment initiation → verified paid session. Require chronological events in the same visit and link payment to the original order and session. A capture within seven days may occur after the report date. The strict funnel intentionally excludes quick-add or other paths that skip stages. Independent observed stage totals cover those interactions.
- Stage rate is qualified sessions divided by preceding qualified sessions. Abandonment excludes downstream qualification within the follow-up window. Use null for unavailable or zero denominators. For two visits made by one measured visitor, with only one satisfying the full sequence, the strict stage counts are 2, 1, 1, 1, 1, 1, 1. Overall conversion is 50%, the first step's abandonment is 50%, and subsequent qualified stage abandonment is 0%.
- If the shopper makes two verified purchases worth ₹200 each and receives a confirmed ₹10 refund, the payment report counts two paid orders, one purchasing customer, ₹400 gross captured and ₹10 confirmed refunds. Cancellation is shown separately. Attribution filters count each order once under its last touch. A customer with a first-time purchase in the selected results belongs to the new group. Remaining identified customers are returning according to available verified history.
- A product viewed and subsequently added in the same eligible session has one viewing session, one matched add and a 100% product view-to-cart rate. Reports maintain distinct order and quantity measures for purchases. Delivery reports use observations after a quote, including linked payment progression and paid orders. This does not establish that a fee caused abandonment.

## Schema and performance

[Migration 1.75.0](../../database/migrations/1.75.0_website_conversion.sql) adds `website_visitors`, `website_visits`, `website_funnel_events` and `website_order_attribution`. Foreign-key cleanup severs links or deletes expired analytics events while preserving operational commerce records. The consolidated installer includes this migration. Existing deployments apply it once after 1.74.0 and do not backfill historical attribution. [Rollback SQL](../../database/migrations/rollback/1.75.0_website_conversion_rollback.sql) disables Phase 2 collection without dropping history or altering Phase 1. Stop the Phase 2 cron for rollback. Existing schema can be reused on redeployment.

Website tables store UTC timestamps. Immutable commerce timestamps retain the established database clock. Reports convert date boundaries into the right clock and use half-open ranges. Reports use bounded indexed selects, SQL aggregation and pagination. The application never loads raw event history to calculate rates. Browser mutation traffic has a per-session event budget. Tracking writes are best effort and run outside the purchase transaction. Production-volume query plans, cron timing, hosting timezone and long-lived WebView behavior remain **NOT VERIFIED**.

## Phase 2 files

- Measurement and reports in `includes/meta/website_{analytics,attribution,reports,settings}.php`, `ajax/privacy/website-analytics.php`, `assets/js/website-analytics.js`, `admin/meta/website-settings.php`, `admin/meta/ajax/website-report.php` and `admin/meta/sections/overview.php`.
- Storefront integration in bootstrap, auth, public layout and footer, product/category/CMS pages, login and OTP verification, checkout, SEO redirects, cart and pricing services, cart coupon and checkout/delivery endpoints.
- Payment and fulfilment integration in the payment service and signed gateway webhooks, cancellation handling and confirmed refund completion.
- Data and verification in the 1.75.0 forward/rollback migrations, consolidated clean installer, installer builder, website retention cron, website conversion test script and Marketing Intelligence documentation.

## Deployment checklist and readiness

1. Rehearse the additive schema and rollback against a clone of the deployment and check MySQL 8 CTE, JSON and foreign-key compatibility. Apply the migration in the normal deployment window. Keep both analytics switches off for the first smoke check.
2. Verify admin role permissions and CSRF, the configured reporting timezone, website cookie path and HTTPS. Confirm the read-only API shows the expected coverage and that disabled collection produces no new website events.
3. Enable the intended purposes individually. Review the privacy copy and supported ad parameters with the business owner. Exercise one synthetic landing, consent change, guest cart, OTP, quote and gateway return. Confirm referrals and coupon precedence remain intact.
4. Schedule the retention worker hourly and keep cron output private. The command for the supplied root is:

   ```sh
   /usr/bin/php /var/www/html/veggie_tokri/cron/purge_website_analytics.php
   ```

   Use the deployed absolute PHP and project paths in cPanel. The schedule is `0 * * * *`. Confirm logs, runtimes and retention progress on the actual host.
5. Check production cohort coverage, Android handoff, real gateway metadata, approved tag expansion and report query plans before relying on these metrics for spending decisions.

**Production readiness is NOT VERIFIED.** No production migration, live Meta event/API call, Claude API call or ad spending was performed. The recommended next phase is read-only Meta account and Insights integration to reconcile website orders with Meta-reported conversions and actual advertising spend.

## Verification results

**PASS** on disposable MySQL 8 for 39 Phase 2 assertions and 47 Phase 1 assertions. Local HTTP verified a real product/cart route, delivery quotes, a rejected coupon, authenticated reports, CSRF, RBAC and preservation of a tagged partner referral through an SEO redirect. A separate Partner fixture verified that source attribution, coupon precedence and commission accounting coexist on the same paid orders. The cart, checkout, gateway lifecycle, OTP, pricing and historical cost snapshot regressions passed their assertions.

See [Phase 2 verification](TEST_CASES.md#phase-2-website-measurement) for results and [backend data contract](WEBSITE_DATA_CONTRACT.md) for Antigravity's field-level handoff.
