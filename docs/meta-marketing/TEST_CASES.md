# Phase 1 verification

Run PHP integration tests only against a disposable database. The Meta test refuses an ordinary application database and replaces the transport before enabling any test destinations. Synthetic payment-shaped values and Meta responses exercise real MySQL order, consent and outbox behavior.

```sh
php scripts/run-in-disposable-db.php scripts/test-meta-capi.php
node scripts/test-meta-browser.mjs
```

| Coverage | Expected result | Verification |
| --- | --- | --- |
| Development, staging, testing and production | Destinations must match deployment pins and the allowed mode. Sandbox initiation never enables a production Purchase. Test mode requires a test code. | PASS, disposable MySQL and mocked transport |
| Dataset/test-code change and old outbox rows | Existing rows stay bound. Ambiguous legacy rows are quarantined and scrubbed. | PASS, worker integration and isolated migration |
| Granted, denied, expired, withdrawn and re-granted consent | No checkout context without a current grant. A withdrawal committed before dispatch suppresses even a claimed row. A subsequent grant cannot resurrect it. | PASS, disposable MySQL with concurrent worker, mocked DOM and local HTTP |
| Meta response and retry | Positive receipt is accepted. Zero acceptance, network/timeout, rate limit and transient errors are retryable. Invalid credentials and permanent rejections produce safe terminal diagnostics. | PASS, mocked transport and response classification; zero-event backoff verified with MySQL |
| Worker concurrency and lease expiry | Two workers submit once. An expired lease is reclaimed. | PASS, independent PHP processes and disposable MySQL |
| Payment idempotency and outage isolation | A verified gateway transition commits once. Repeated verification and a racing Razorpay webhook share the same event. Payment completion performs no Meta I/O. A failed payment can later complete after verified capture. | PASS, local integration with mocked transport |
| Browser Purchase | A matching checkout session can claim once within the capture window. Refresh and historical or different-session visits cannot claim. Browser and server use the same event ID and item IDs. | PASS, disposable MySQL; browser dispatch covered with mocked DOM |
| Storefront cancellation and refund | Ineligible order/payment state suppresses queued Purchase. No replacement Purchase is generated. | PASS, disposable MySQL |
| Meta configuration access and redaction | Anonymous, unauthorized and CSRF-invalid requests are rejected. Keys are encrypted and absent from rendered responses, diagnostic errors and settings audit payloads. | PASS, local HTTP and synthetic error fixtures |
| Clean install, legacy migration and rollback | Clean schema installs with tracking disabled. In-place upgrade preserves historical metadata and quarantines pending legacy rows. Rollback disables both channels and quarantines remaining rows. | PASS, isolated MySQL |
| Meta Events Manager acceptance, overlap deduplication and attribution | Verify using approved test assets and synthetic transactions. | NOT VERIFIED, requires authorized account and test Dataset |
| Production cPanel, live gateway accounts, deployed GTM container and live browser/device behavior | Validate each on the actual deployment before enabling production tracking. | NOT VERIFIED |

See [Development progress](DEVELOPMENT_PROGRESS.md) for regression results, deployment and test Dataset checklists.

## Phase 2 website measurement

Run the PHP test through the disposable-DB runner. It uses synthetic order, capture and catalogue fixtures and the application's fixed-code OTP test mode.

```sh
php scripts/run-in-disposable-db.php scripts/test-website-conversion.php
```

| Check | Result | Evidence |
| --- | --- | --- |
| UTM and Meta tags, invalid values, SEO redirects, first/last touch, direct revisits, expiry and partial attribution | PASS | Disposable MySQL suite plus a local HTTP redirect with Meta tags and a Partner referral code |
| Analytics/marketing consent, purpose-specific withdrawal, logout, account switching and identity | PASS | Disposable MySQL fixture through the real measurement and authentication services |
| Guest cart, OTP, verified account continuity and repeated events | PASS | Successful guest mutation, actual fixed-code OTP verification, catalogue validation, session continuity, checkout refresh and browser event dedupe |
| Product and variant, delivery serviceability and quotes, coupon rejection | PASS | Local HTTP probes verified actual storefront service outputs, including quote delivery and configured fees |
| Payment, refund and cancellation reporting, immutable snapshots, duplicate callbacks and later-date outcomes | PASS | Synthetic known captures and report assertions plus the Phase 1 webhook and verification race regression |
| Funnel formulas and date boundaries | PASS | Typed no-data states, two-visits/one-customer fixture, 50% strict conversion, same-item view-to-cart rate and offset date boundaries |
| Clean install, migration, rollback and expiry cleanup | PASS | Disposable MySQL 8; clean schema, incremental application after Phase 1, old event/visitor deletion and expired touch pruning |
| Storefront regression and failure isolation | PASS | Actual cart mutation continues when the analytics event table is unavailable |
| Admin authorization and settings | PASS | Live local HTTP returned 401 without admin authentication, 403 for a restricted role and missing CSRF, and verified an authorized save, successful report and input validation |
| Phase 1 and existing commerce regressions | PASS | 47 Phase 1 checks, mocked consent DOM, cart pricing and checkout idempotency, guest checkout, OTP, Cashfree expiry, Razorpay/Cashfree lifecycle suite, Partner attribution and commissions, Smart Pricing and 39 cost snapshot/audit checks |
| Real ad-account parameters, production gateway/cron/reporting and Android WebView handoff | NOT VERIFIED | Requires approved deployment, devices and account assets |

The Phase 2 automated suite passed **39 checks**. The existing OTP HTTP regression passed its assertions. Its shutdown hook reported that the disposable database had already been removed before restoring its temporary settings. The production application database was outside the test environment.

## Phase 3 Meta Marketing synchronization

Run `php scripts/run-in-disposable-db.php scripts/test-meta-marketing.php` against local disposable MySQL. The test uses an in-process mocked Meta transport. Keep the deployment live-read gate off for local runs.

| Case | Expected result | Local result |
| --- | --- | --- |
| Configuration, encryption, key rotation or removal, and account change | Valid settings are accepted and credentials stay encrypted and separate from CAPI. Removing or replacing credentials preserves published history. An enabled account change requires a replacement token. | PASS |
| Admin access, CSRF, response and audit masking | Anonymous and unauthorized sessions are denied. A POST requires CSRF. The encrypted token is absent from response HTML, JSON and audit entries. Verification and sync queue successfully. Direct worker HTTP returns 404. | PASS |
| Missing/excessive scope, malformed or expired credentials, account, version and currency mismatch | Verification records a safe specific status. Invalid data does not replace published rows. Account/Insights verification is explicit. | PASS |
| Real transport gate | A queued job with live reads disabled fails locally before the HTTP transport. | PASS |
| Pagination, rate limit, timeout, server error, concurrency and recovery | Cursor traversal handles an empty intermediate page. A different worker cannot contend for the lock. Scheduled retries wait. A failed page leaves previous public data visible. Expired cursors can be restarted. | PASS |
| Updated metrics, duplicate sync and historical dates | Late corrections replace the same logical observations. Older dates backfill separately. Refresh time, account currency and timezone are visible. | PASS |
| Archives, reduced results, unsupported dimensions and missing actions | Keep historical identifiers. Report unsupported breakdowns explicitly. Retain complete observations over a reduced refresh. Distinguish zero, empty and null. Preserve distinct click and action fields. | PASS |
| Attribution series and website orders | Separate windows, accounts and currencies. Match entity IDs and flag mismatched parents. Unmatched IDs and original order snapshots remain available. | PASS |
| Earlier Phases and business regression | Phase 1 and Phase 2 suites, local checkout/payment, independent Partner referral and commissions, pricing and historical costs, and existing AI protection pass. | PASS |
| Live API and deployed cron | Confirm Meta app access, real account fields and permission scopes, closed-day totals and cadence after approval. | NOT VERIFIED |

See the [Phase 3 report](PHASE_3_REPORT.md) for exact commands and fixture values.

## Phase 4 marketing KPI engine

| Evidence | Result |
| --- | --- |
| Weighted CTR, CPC and CPM, native daily reach/frequency, conversion counts, costs, landing page views and native/weighted ROAS | PASS |
| Verified captures and refund adjustments, AOV, distinct new/returning customers, blended CAC, website CPA and website ROAS | PASS |
| Zero and missing observations, small denominators, previous zero, current-day query cutoff, bounded presets and stale synchronization | PASS |
| Single account/series isolation, currency and timezone mismatches, exact first/last-touch ID hierarchy, unallocated breakdown totals | PASS |
| Strict/observed funnel, measured serviceability, quote follow-through, landing rows, catalogue thumbnails and deleted product/variant metadata | PASS |
| Local authenticated HTTP, earlier phase regressions, checkout/payment, Partner attribution and historical cost snapshots | PASS |
| Live reporting account, production timing and completed UI integration | NOT VERIFIED |

See [Phase 4 verification](PHASE_4_REPORT.md#verification) for exact commands.

## Phase 5 financial intelligence

Run `php scripts/run-in-disposable-db.php scripts/test-marketing-finance.php` on local disposable MySQL. Use the source fixtures and expected results in the [Phase 5 report](PHASE_5_REPORT.md).

| Behavior | Result |
| --- | --- |
| Historical cost stability, discounts/coupons, partial and full refunds, paid cancellation, multi-variant and changed quantities | PASS |
| Delivery charged versus expense, gateway evidence, explicit zero and missing expenses, Partner ledger reversals | PASS |
| Contribution, margins, break-even CAC/CPA/ROAS, negative economics, recovery targets, and zero denominators | PASS |
| Exact Meta attribution, ISO currency and reporting periods, verified acquisition scope and blended spend | PASS |
| Observed cohort entrants, multiple paid orders, repeat purchase, maturity, and payback | PASS |
| Simulation scenarios, restricted admin roles, CSRF and importer validation | PASS |
| Phase 1–4 and relevant checkout, payments, Partner, Smart Pricing and historical cost snapshot regressions | PASS |
| Actual production expense records, real acquisition designations and end-to-end dashboard | NOT VERIFIED |

## Phase 6 Marketing AI

Run `php scripts/run-in-disposable-db.php scripts/test-marketing-ai.php`. Vendor capabilities use protocol doubles and disposable records. Keep live requests off for these tests.

| Case | Result |
| --- | --- |
| Multiple provider and model configurations, dynamic destinations, encrypted key handling and origin change constraints | PASS |
| Synthetic capability verification and discovery over both adapters | PASS |
| All 30 underlying report contracts, tool permission, local order selection, malformed input, prompt injection, structured output and missing versus zero evidence | PASS |
| Expert roles, critical review, tool rounds, scheduled deduplication, independent database lock, interrupted job, retry and cancellation | PASS |
| Fallback authorization, UTC usage limits, token/estimated cost evidence, job/conversation isolation | PASS |
| Local HTTP permissions and CSRF, Phase 1–5 regressions, checkout/payments, Partner, Smart Pricing and existing AI | PASS |
| Live provider capability and deployment verification | NOT VERIFIED |

See the [Phase 6 report](PHASE_6_REPORT.md#verification).

## Phase 7 campaign intelligence

Run `php scripts/run-in-disposable-db.php scripts/test-marketing-campaign-intelligence.php`. Only mocked AI transports and disposable marketing, cost, payment and tracking fixtures are used. Coverage includes grouped entity attribution, safe decisions, a multi-expert job, invalid tool selection, output validation and proactive rules. See the [Phase 7 report](PHASE_7_REPORT.md) for verified regressions and deployment limits.
