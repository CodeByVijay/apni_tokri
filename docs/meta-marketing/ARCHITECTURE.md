# Marketing Intelligence architecture

## Phase 1 tracking

The module uses the existing Core PHP, MySQL, admin layout and storefront. Settings and diagnostics stay under `admin/meta/`. Consent, event building and CAPI delivery stay under `includes/meta/`. The storefront uses isolated tracking scripts and an authenticated, CSRF-protected consent save endpoint.

```mermaid
flowchart LR
    Checkout["Consented storefront checkout"] --> Capture["Verified gateway capture"]
    Capture --> Transaction["Paid transaction and outbox insert"]
    Transaction --> Payment["Normal payment response"]
    Transaction --> Worker["CLI worker"]
    Worker --> Checks["Destination, consent and payment recheck"]
    Checks --> Meta["Meta dataset"]
    Transaction --> Browser["One-time browser Purchase claim"]
    Browser --> Meta
```

### Destination policy

| Application environment | Admin mode | Browser | Server Purchase |
| --- | --- | --- | --- |
| Production | Production | Pinned production Pixel with marketing consent | Captured live prepaid payment, approved production dataset and blank test code |
| Staging or testing | Test | Off | Captured Cashfree sandbox or Razorpay test payment, separate pinned test dataset and required test code |
| Development, unknown or explicitly disabled | Any or disabled | Off | Off |

The deployment-owned `meta_tracking.production_dataset_id` and `meta_tracking.test_dataset_id` in the local application config are independent of copied settings rows. Test deployments need both distinct IDs and their own test credential. Production can omit the test ID. Production tracking also requires `database.role = production`; a staging or testing configuration marked with that role cannot dispatch. Browser tracking requires the configured storefront HTTPS host. The configured Pixel and effective dataset must agree when both production channels are enabled. Checkout and the queue seal the mode, environment, dataset and test-code routing. The worker quarantines unverifiable destinations, never rebinds old records, and uses the encrypted credential for the currently approved destination. A copied database by itself cannot activate the production destination on staging. Operators must still deploy separate environment configuration, databases, keys and gateway credentials.

### Consent, context and delivery

The version-2 browser preference supplies separate analytics and marketing choices. Account Purchase requires a current browser marketing decision and a server-issued grant recorded for that customer. A server-side withdrawal invalidates the grant and suppresses pending payloads. The worker locks the live consent row through dispatch. A withdrawal committed before dispatch blocks the request, and a request already in flight can complete. A new grant cannot authorize a row from the previous grant. An unchecked or expired cookie, an unconfirmed account decision or missing context fails closed for Purchase.

Checkout stores a short-lived grant reference, destination and User-Agent only when required for an eligible checkout. Capture or a scheduled sweep removes this context, with a one-day ceiling for abandoned contexts during normal worker operation. Payloads include User-Agent and hashed contact matching data where available. Raw contact information, IP, address data, order identifier in the event URL, search terms and referrer history are excluded from CAPI payloads. The worker scrubs accepted, suppressed, quarantined, terminal and expired payloads. Retryable payloads are retained for up to the seven-day delivery window during normal worker operation. These limits apply to active storage. Historical backups and third-party data follow their separate retention policies.

Browser Purchase uses the same deterministic event name, ID, contents, INR currency and captured gross order value as the outbox. The original checkout session has one opportunity within 30 minutes of capture, enforced by a database claim. The application cannot verify whether the SDK delivered the browser attempt. The worker suppresses events more than 47 hours after a browser claim to leave room within Meta's documented deduplication window. Confirmed cancellation or any recorded refund before dispatch suppresses pending Purchase. A sale already accepted stays a historical gross capture. Edits, refunds and cancellations do not create replacement purchases. COD, simulated, assisted, ambiguous legacy and subscription payments are outside this rule.

The worker accepts only explicit receipt of the submitted event. Acceptance, attribution, and eventual reported conversions are distinct. Retries are bounded with exponential delay and longer rate-limit backoff. A lease protects each row and can be reclaimed after two minutes. The worker serializes sends and setting changes through a database advisory lock. Crash or timeout after an upstream accept can still require a retry under the same event ID. Settings and diagnostics use existing authentication, `meta.manage`, CSRF protection, encrypted credential storage and redacted audit logging.

### Browser measurement

PageView fires once per document. ViewContent uses the selected product variant, including changes made on the product page. AddToCart uses the accepted cart mutation's variant, added quantity and unit price. InitiateCheckout uses the quoted cart total and a short per-session basket guard to prevent refresh and address redirects from repeating the event. Search routes omit third-party tags and set a no-referrer policy because an SDK can read the full URL as well as any supplied parameters. The future catalogue must use the same variant retailer ID (`v` plus the immutable variant ID) with a separate product group ID. Product-only views can use the product fallback key, and do not match a variant until a variant is selected.

Direct GA4 requires analytics consent. A GTM container requires both permissions because it may contain marketing tags. Withdrawal disables direct GA4 on the page and triggers a fresh page load for an active GTM container after account preference saving. Review published GTM tags and Meta automatic tracking settings on the actual account before activation. Browser preferences are device-local. Server-side withdrawal across devices relies on a signed-in preference save and browser tabs reevaluate account state on the next request. Offline or manually cleared cookies cannot immediately inform the server. Previously injected third-party scripts and requests already in flight have their own lifecycle.

## Factual calculations and AI

PHP and SQL calculate factual metrics. Claude consumes well-defined facts and returns evidence-based analysis and guidance. Missing values stay missing. Report Meta-attributed purchases separately from website-attributed paid orders, unique customers separately from order count, and customer acquisition cost separately from cost per order. Query reach at the displayed aggregation level so overlapping audiences are not summed. Use historical cost snapshots where available. Deduct discounts, refunds, delivery expenses and partner commissions once. Every KPI needs a documented formula, source, date range, timezone, currency, attribution window where relevant, and test cases.

Keep future feature pages, components, endpoints and assets within the module directories as they are added. Phase 2 owns independent website attribution and the conversion funnel. Raw customer identifiers and tracking payloads are excluded from AI inputs.

## Dynamic AI Provider Management

The following architecture is reserved for the **Claude AI Foundation** phase. The premium admin UI is a separate Antigravity deliverable.

- Keep provider and model configuration in admin-managed records. Each provider stores name, base URL, endpoint settings, protocol, version, encrypted key reference, active status, default/fallback selection, timeout, retries, optional daily request/token limits and capability status. Model profiles store model names and applicable token ceilings, reasoning settings and temperature. Protocol adapters normalize requests, tools, structured outputs and capabilities. Select configurations at execution time so changes take effect without redeploying. Store no provider URLs, model names, credentials, secret-bearing headers or provider-specific business configuration in PHP, JavaScript or prompts.
- An authorized administrator manages provider and model lifecycle, replacement keys, global and feature flags, per-feature routing, schedules, instructions, business knowledge, analysis depth and response language. Reject dangling references or require deliberate reassignment before removal. Verification uses synthetic data to exercise connection, tool calls, structured output, reasoning and vision where supported. Record request and response times, token usage, failures and capability outcomes using sanitized diagnostics.
- Reuse the application's encrypted settings mechanism for secrets where suitable. Restrict admin operations and probes through RBAC and CSRF. Audit administrative changes without secret values, and expose only credential status to browsers and API consumers. Require HTTPS in production, validate URL components and the addresses actually contacted, block internal/private/loopback/link-local and metadata destinations, pin vetted addresses through connection establishment, and reject unsafe redirects. Preserve TLS hostname verification. Apply these rules to capability probes and normal traffic.
- Resolve only active, supported provider/model combinations. Report unavailable routes and use a configured fallback only when that data and feature are explicitly authorized for the fallback provider. Keep provider administration outside AI tool permissions and keep untrusted outputs away from routing, secrets and network settings. Run provider traffic independently from checkout, payments, orders and normal analytics.
- Prefer detailed multi-stage analysis with specialized experts, critical review and dynamic calls to read-only business tools. Administrators configure daily usage limits, schedules, analysis depth, retries and other execution bounds. Use bounded background jobs, deduplicate repeated requests when equivalent and stop exhausted or looping tool calls. See [Requirements](REQUIREMENTS.md) and [AI workflows](AI_WORKFLOWS.md).

Phase 1 keeps Graph API `v26.0`, which Meta's Graph API lifecycle lists as released July 29, 2026. CAPI parameter and deduplication behavior still require account verification. [Graph API version schedule](https://developers.facebook.com/docs/graph-api/changelog/versions) · [CAPI data parameters](https://developers.facebook.com/docs/marketing-api/conversions-api/parameters/v25.0/) · [Meta deduplication](https://developers.facebook.com/documentation/ads-commerce/conversions-api/deduplicate-pixel-and-server-events)

## Phase 2 website attribution and conversion

Website analytics has its own storage, consent checks and admin controls. The browser carries a random first-party identifier. Verified login can bind a guest browser to its first account. Logging out clears the identifier and switching accounts rotates it. Commerce services continue to own factual events and data. Browser variant selection uses the same storefront session and verifies the variant against a product the session viewed.

An order stores its eligible first and latest non-direct touches, current touch and originating analytics visit. It also retains the verified commerce records already stored by the application. Reporting joins those records to one verified live capture per order. Landing parameters and platform labels supplied by a browser remain unverified.

See [the Phase 2 report](PHASE_2_REPORT.md) for privacy, retention and deployment, and the [backend contract](WEBSITE_DATA_CONTRACT.md) for metric definitions and queries.

## Phase 3 Meta Marketing synchronization

The protected admin entry points save settings, manage the encrypted read token and queue verify/sync commands. Local reports only query MySQL. A separate CLI worker checks account identity and permitted Insights access, reads campaign/ad set/ad edges and fetches bounded daily slices. Outbound traffic uses only the fixed HTTPS Graph host on an explicitly selected version. A database lock covers worker execution and configuration mutations. A durable checkpoint and generation-based publication keep a partial page refresh from replacing a prior complete insight slice.

Historical series carry the selected account, Graph version, timezone, currency and requested attribution windows. Report dates use the Meta account timezone. Ad-level breakdown datasets have independent coverage and no shared totals. Entity metadata uses stable upstream IDs within an account. First-party website attribution continues to report actual captures and uses Meta IDs only for local entity lookup. Existing Phase 1 tracking and Phase 2 collection have their own controls and storage. See [Phase 3 report](PHASE_3_REPORT.md) and [Meta backend contract](META_DATA_CONTRACT.md).

## Phase 4 marketing KPI calculation

The protected KPI endpoint queries the active generation of one local Meta series, plus Phase 2 consented observations and the verified capture selection shared with website reports. SQL handles bounded grouping, exact Meta entity lookup and customer/order deduplication. PHP applies a common formula catalogue, reports metric availability and performs period comparisons. Cross-source ratios require complete spend dates and compatible account, entity, currency and day boundaries. They use a first-party snapshot model on paid capture dates. Catalogue enrichment batches metadata separately from historical observations and uses the standard media resolver. See the [KPI backend contract](KPI_DATA_CONTRACT.md).

## Phase 5 financial reporting

A protected local reporting service selects the same verified captures and Meta scope as Phase 4. SQL reconciles order components, paginates finance groups and reads immutable cost snapshots, refund evidence, actual reconciled delivery/gateway costs and Partner observations. PHP centralizes contribution, break-even, cohort payback and stateless assumptions. Optional expenses are imported through an isolated CLI, and each correction links to a separate evidence reference. Existing business transaction paths retain their own calculation and storage services. See the [financial data contract](FINANCIAL_DATA_CONTRACT.md).

## Phase 6 provider and workflow backend

Phase 6 adds isolated provider adapters, encrypted keys, a bounded local reporting tool registry, an authenticated async API and a leased CLI execution service. Workflows read authoritative reporting facts through supported services and store validated evidence-linked results. The OAuth/checkout/customer AI paths do not load the new runtime. See [the Phase 6 report](PHASE_6_REPORT.md) and [workflow contract](AI_WORKFLOW_CONTRACT.md).
