# Phase 3 implementation report

Phase 3 adds a read-only Meta Marketing API connection and a resumable worker that stores campaign, ad set, ad and daily performance data in MySQL. The dashboard reads local results and diagnostics. Connection checks and synchronization requests enter the worker queue. Checkout, payment capture, orders, existing analytics and AI have no dependency on the worker. Advertisement operation stays in Meta Ads Manager.

## Meta version, endpoints and permissions

The administrator enters the Graph API version. Use `v26.0` as the documented Phase 3 baseline and confirm its lifecycle before bringing a real account online. The mock suite verifies version routing and rejection of a mismatched returned version. The integration reads `/act_{id}`, its `campaigns`, `adsets`, `ads` and `insights` edges, and `/me/permissions` where supported. Creative fields are requested through the ad edge. The requested permission is `ads_read` with access to the selected ad account. The integration has no authorization flow that requests write scopes. It rejects returned advertising or business write scopes where it can enumerate them. Confirm scope and asset assignment in Meta when enumeration is unavailable. App access level and business asset assignments can affect reads. [Graph API version schedule](https://developers.facebook.com/docs/graph-api/changelog/versions) · [Insights API and permissions](https://developers.facebook.com/docs/marketing-api/insights/v9.0) · [Ad account](https://developers.facebook.com/docs/graph-api/reference/adaccount/) · [Campaign](https://developers.facebook.com/docs/marketing-api/reference/ad-campaign-group/) · [Ad set](https://developers.facebook.com/docs/marketing-api/reference/ad-campaign/) · [Ad](https://developers.facebook.com/docs/marketing-api/reference/ad-group/) · [Creative](https://developers.facebook.com/docs/marketing-api/reference/adcreative/)

## Account settings and security

Use `/admin/meta/marketing-settings.php` or the backend operations in the data contract. Save one active account configuration per installation. The form takes business portfolio, ad account, connected Page and Instagram IDs, optional catalogue ID, Graph version, optional known token expiry in UTC, automatic sync toggle, cadence, historical window, recent refresh window and requested attribution windows. The worker reads account timezone and currency from Meta. Previously configured accounts and reporting series remain available for historical queries.

A separate encrypted app setting stores the Marketing API token. Replacing it writes a new encrypted value. Leaving the field blank on the same account keeps the existing token. Changing accounts requires a replacement token to enable sync for the new account. Removing the token disables synchronization and preserves data. The existing admin login, `meta.manage` permission, CSRF protection and audit service control operations. Audit entries record the administrator, operation and safe metadata. Provider errors become fixed messages, and stored credentials stay out of browser output, diagnostics and audit logs.

Verification confirms the returned ad account ID and compares the portfolio when Meta returns it. A successful account read is followed by permission inspection when available and a minimal Insights probe. Verification carries over only while the saved configuration revision matches. Expiry comes from the administrator's declared expiry or a known Meta expired-token error. Reading an authoritative expiry from Meta's token inspection endpoint would require separate credentials, which Phase 3 does not request. [Meta token inspection requirements](https://developers.facebook.com/docs/graph-api/reference/debug_token)

## Synchronization and data integrity

The cron worker uses a fixed HTTPS Graph host and GET-only cURL transport with TLS peer and hostname checks, redirects and configured proxies disabled, a three-second connection timeout, a six-second total request timeout and a 2 MiB response cap. It rebuilds pagination requests from validated cursors and the original query. An empty page followed by a cursor can continue the chain. A PHP run makes at most 12 requests with a 25-second request-loop budget. A MySQL advisory lock excludes another worker or simultaneous account settings change. Slow calls and backoff stay out of the admin request. Retry status uses bounded exponential delay and Meta usage or retry headers when available. [Graph cursor pagination](https://developers.facebook.com/docs/graph-api/results) · [Meta rate limit guidance](https://developers.facebook.com/docs/graph-api/overview/rate-limiting/)

Each cycle checks the configured account, reads active and available archived/deleted campaign, ad set and ad metadata, then refreshes recent closed days in the account timezone. It picks up to four incomplete older days per cycle inside the configured historical window. Use diagnostics to monitor large backfills across cron runs. Latest entity metadata is upserted and old IDs remain resolvable through renames, deletions or unavailable archives. Missing optional entity attributes can remain null. Creative destinations are stored with query and fragment removed.

Observations are scoped by account, version, currency, timezone, requested attribution windows, date, level and dataset. A logical observation within a slice has a unique entity and breakdown key. Pages stage a new generation and commit their checkpoint with the data. The worker publishes the generation after the final page and can restart an expired cursor once. A failed refresh or narrower replacement leaves the last fully observed data visible when available, with coverage and an older freshness timestamp. A completed request with no rows has its own recorded coverage. The system keeps one visible generation per slice and prunes only abandoned staging data.

### Metrics and breakdowns

| Dataset | Scope | Measures |
| --- | --- | --- |
| Base | Account, campaign, ad set or ad per closed day | Spend, impressions, reach, frequency, all/link/outbound clicks, CTR, CPC, CPM, landing page views, cart, checkout, purchases, action value, cost per action, purchase and website ROAS, supported video plays and engagement |
| Publisher platform and placement | Separate ad/day views for publisher platform and publisher platform plus platform position | Delivery metrics only |
| Audience, device, region and hour | Separate ad/day views for age plus gender, device platform, region and hourly intervals in the ad account timezone | Delivery metrics only |

The delivery measures are spend, impressions, all clicks and inline link clicks. Meta action types and windows remain separate. Reduced field sets and unsupported combinations appear in coverage and diagnostics. Meta manages reporting time and may apply ad-set attribution rules. Requested windows are recorded as requests and can include one-day click, seven-day click, one-day view and one-day engaged view. The local store retains returned fields and does not assume an exclusive count across conversion actions or windows. [Insights fields and parameters](https://developers.facebook.com/docs/graph-api/reference/adaccount/insights/) · [Meta breakdown combinations](https://developers.facebook.com/docs/marketing-api/insights/breakdowns/v19.0) · [Meta attribution guidance](https://developers.facebook.com/docs/marketing-api/insights/best-practices/v2.8)

## Database upgrade and operational rollback

Apply [1.76.0](../../database/migrations/1.76.0_meta_marketing_sync.sql) after Phase 2 on an existing installation. A fresh install uses the updated [consolidated SQL](../../database/production/apni_tokri_production.sql). The five tables cover accounts, entities, insight slices, observations and durable sync state. There are no production database changes from this implementation.

To roll back operations, stop the Phase 3 cron and disable the deployment live-read gate. Apply the [rollback SQL](../../database/migrations/rollback/1.76.0_meta_marketing_sync_rollback.sql) to disable the sync setting and clear queued work, retries and checkpoints. The rollback retains the schema, encrypted token, account history and published insight rows. Remove the token explicitly in the admin if desired while the Phase 3 files are deployed.

### cPanel cron

Set the schedule to every minute so bounded jobs can resume and honor their configured cadence. Confirm the PHP CLI path matches the cPanel host. With the requested project location, the exact cron entry is:

```cron
* * * * * /usr/bin/php /var/www/html/veggie_tokri/cron/sync_meta_marketing.php
```

For the cPanel Command field, enter only `/usr/bin/php /var/www/html/veggie_tokri/cron/sync_meta_marketing.php`. Keep output in cPanel cron email or a private log. The worker prints a UTC timestamp, state and counters.

## Website attribution and local analysis

The Phase 2 paid-order report still counts local verified captures once per order and retains the original first and last touches. Phase 3 adds a read-time decoration against exact Meta IDs for the selected account. Unknown IDs stay visible as unmatched, and hierarchy conflicts are surfaced separately. The join does not alter order snapshots or Partner referral, coupon or commission records. Meta-reported conversion value uses the advertising account currency. First-party captures and refunds use INR. Treat them as separate underlying measures.

Meta's geographic breakdowns provide aggregate regions and the targeting metadata may show configured cities. Neither can establish delivery eligibility or measure an exact neighborhood or radius. For local targeting decisions, use the business's serviceability rules and consented, aggregated website delivery outcomes. Read product demand, paid conversion and delivery economics from first-party operational data. Analyse campaign placement, creative comparison and multilingual outcomes with source provenance and appropriate cohort size. The synchronization engine has no location or delivery-radius assumption.

### Verified storage examples

- In the mock account, an ad/day had INR spend `42.15`, all clicks `11`, and inline link clicks `7`. A later Meta response replaced the spend with `49.99` and the same slice still returned one row. While its refresh was incomplete, readers continued to see `42.15`.
- That source returned landing page views `0` and omitted outbound clicks. The stored fields preserve zero and null respectively. `purchase=2` and `omni_purchase=3` stayed in their source action families. There was no returned website-purchase action.
- An unsupported placement request produced its own unavailability state. A completed region response with no rows produced a reported row count of zero. INR, USD and CAD series and two reporting timezones stayed separate. A currency mismatch left the previously published data intact.
- Exact website campaign/ad set/ad IDs matched local entities. An unknown ad ID was kept, a mismatched parent was flagged, and the original Phase 2 JSON remained intact. The Partner regression verified coupon precedence and a 1,000-paise commission on a 100-INR capture while retaining the independent website attribution.

## Verification results

| Check | Result | Evidence |
| --- | --- | --- |
| Phase 3 sync, connection, data protection, storage and website matching | PASS | 46 assertions against disposable MySQL with mocked Meta transport |
| Admin authentication, RBAC, CSRF, validation, queue operations, masking and cron HTTP protection | PASS | Local HTTP with isolated DB, synthetic sessions and synthetic token |
| Consolidated fresh schema, Phase 2 upgrade and operational rollback | PASS | Isolated MySQL. Rollback cleared queued work and preserved the published fixture |
| Phase 1 Pixel/CAPI and browser consent | PASS | 47 PHP tracking assertions and the mocked browser DOM suite |
| Phase 2 website conversion and authentication | PASS | 39 website conversion assertions, including real local cart/OTP paths and analytics failure isolation |
| Cart, checkout, delivery selection and auth handoff | PASS | Cart price validation, checkout idempotency and guest/login checkout acceptance suites |
| Cashfree and Razorpay payment handling | PASS | Cashfree expiry and shared payment lifecycle hardening suites |
| Partner Program attribution and commissions | PASS | Local tagged referral and coupon precedence, payment capture and resulting commission with the Partner Hub schema |
| Smart Pricing and historical costs | PASS | Pricing calculator suite and 39 cost snapshot/override audit checks |
| Existing AI support protection | PASS | Existing AI unit and security suite with provider doubles |
| Live Meta account access, vendor field coverage and deployed cron | NOT VERIFIED | No live request or production deployment was authorized |
| Physical Android WebView and full admin UI | NOT VERIFIED | Relevant authenticated and storefront paths were checked locally; physical device and end-to-end presentation checks are still pending |

The local suites above had no unresolved FAIL results.

## Antigravity handoff and changed files

Use the [Meta backend contract](META_DATA_CONTRACT.md) for Connections, Campaigns, Ad Sets, Ads, Audience, Platforms/Placements, and job diagnostics. Wire the settings entry point or post directly to its secured endpoint. Render each dataset independently and show source, date, series, freshness and incomplete coverage. For website reports, continue using the [Phase 2 contract](WEBSITE_DATA_CONTRACT.md) and decorate paid orders through the Meta attribution endpoint when selected.

- Runtime additions under `includes/meta/marketing/`: `settings.php`, `client.php`, `data.php`, `worker.php`, `load.php`, `reports.php`.
- Entry points `admin/meta/marketing-settings.php`, `admin/meta/ajax/marketing-api.php`, and `cron/sync_meta_marketing.php`.
- Migration, rollback, consolidated SQL and `scripts/build-apni-tokri-production-sql.php`.
- Test fixture `scripts/test-meta-marketing.php`.
- This report, the Meta contract, and updates to module requirements, architecture, workflow, progress, test and database documentation.

## Production verification checklist

1. Review a database backup and the Phase 2 schema version before applying the additive migration. Confirm PHP CLI extensions cURL, PDO MySQL, Sodium and mbstring, and MySQL 8 JSON and advisory-lock support.
2. Deploy with synchronization disabled and the deployment gate unset. Open the reports and settings using an authorized role. Check that another role receives 403, that the settings page masks existing credentials, and that saves and requests have redacted audit entries.
3. Obtain approval for a real read-only probe. Verify the dedicated token has only the necessary read scope and asset assignment in Meta. Confirm the selected Graph version against Meta's current lifecycle. In private `includes/config.local.php`, set the top-level array entry `'meta_marketing' => ['allow_live_reads' => true]` on the approved deployment. Save the token securely in the admin and queue Verify while automatic sync is off.
4. Run the cPanel worker and confirm verified account identity, timezone, currency, last check and safe handling of optional permission or portfolio metadata. Record the operator's known expiry if applicable.
5. Enable sync with a short history window. Check a closed day in Ads Manager at the same level and timezone, compare account currency and attribution, and record optional fields or breakdowns the live account rejects. Compare the local freshness timestamps, published coverage and counts across two scheduled runs. Review rate limits, normal page loads, rollout monitoring and fallback procedures before enlarging the history window.

## Recommended Phase 4 scope

Build the cross-source KPI service on the read-only Meta and website services. Define reconcilable timezones, currencies and attribution rules for spend, first-party paid revenue, refunds, new-customer CAC, cost per paid order, channel ROAS and contribution margin. Include historical product costs, delivery economics and Partner commissions once. Publish versioned KPI definitions and coverage, and test zero denominators, currency mismatches, overlapping cohorts and delayed conversions. Future Claude workflows can use approved aggregate tools for multi-expert analysis, critical review, creative and budget analysis, customer psychology and investigation of conversion changes. Keep dynamic provider management in the dedicated Claude AI Foundation phase.
