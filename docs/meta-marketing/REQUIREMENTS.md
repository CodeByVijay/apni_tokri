# AI Marketing Intelligence requirements

## Product scope

The Meta Ads admin module will provide a marketing overview, advanced KPIs, campaign/ad set/ad performance, audience/platform/placement reporting, website funnel analytics, ad-attributed orders, marketing profitability and product promotion analysis. It will also cover customer psychology and retention, creative review, campaign recommendations, budget and forecasting guidance, strategy, root cause investigations, an AI Action Center, experiments and historical learning, and market and competitor intelligence. Later work includes Meta account connections, Pixel and Conversions API diagnostics, and catalogue synchronization.

Claude is intended to support individual KPIs, charts, campaigns, ads and business decisions. Meta Ads Manager remains responsible for ad creation, publishing, targeting, budget changes, pausing, resuming and billing. The portal uses read-only advertising capabilities and gives execution guidance.

Phase 1 covers consent, privacy, environment and dataset isolation, browser events, verified Purchase eligibility, asynchronous Conversions API delivery, diagnostics and regression testing. Phase 2 covers independent website attribution and the conversion funnel. Subsequent work adds reporting, catalogue synchronization and AI features in their designated phases.

## Dynamic AI Provider Management

This is a mandatory design requirement documented in Phase 1. Implement the backend and admin controls in the dedicated Claude AI Foundation phase. Antigravity owns the premium provider management UI separately.

### Provider configurations

Support multiple configurations and model profiles. Each provider has a name, API base URL, endpoint settings, encrypted API key, supported API protocol and version, selected model and available model configurations, active status, timeout, retry settings and optional daily request and token limits. Model profiles can configure maximum input and output tokens, reasoning and temperature where supported. Record verified connection and capability status. Support a default provider and model and an optional fallback provider.

Keep keys, provider URLs, model names, secret-bearing authentication headers and provider-specific business settings out of PHP, JavaScript and prompt templates. Supported protocol adapters must let administrators change providers or models without code changes, redeployment or changes to business logic.

### Admin controls

- Add, edit, activate, deactivate and safely remove providers. Replace keys without disclosing the stored values.
- Select the default and optional fallback. Route individual features to specific providers and model profiles.
- Enable or disable the entire AI system and individual features. Set analysis schedules, instructions, business knowledge, analysis depth and response language.
- View API requests, token usage, failures and response times. Test connectivity, tool calling, structured outputs, reasoning and vision where supported.
- Configure all limits and schedules. Save validated configuration so subsequent requests and jobs use the updated settings without redeployment.

### Security and reliability

Reuse encrypted application settings where suitable. Restrict configuration and test operations through RBAC and CSRF protection. Omit keys from frontend JavaScript, HTML, logs, audit history and API responses. Audit administrative changes using safe metadata. Validate outbound URLs and block SSRF, unsafe redirects and access to internal resources. Require HTTPS for production. Keep configuration changes outside AI tool permissions.

Surface inactive and unavailable configurations and handle failures gracefully. A fallback can receive business data only with explicit authorization. Provider failures must be isolated from checkout, payments, orders and normal analytics.

### AI utilization

Prioritize analysis quality and maximum meaningful AI use over token savings. Support multi-stage analysis, specialized experts, critical review and dynamic tool calls. Bound workflow steps, retries and background work. Deduplicate equivalent requests where doing so preserves analysis quality. See [AI workflows](AI_WORKFLOWS.md).

## Phase 2 website attribution and customer conversion

The website measures consented visitor and session behavior independently of Meta Pixel, CAPI and Partner Program attribution. Admins can enable analytics and attribution separately and control retention, diagnostics, and external referrer collection. Historical attribution is attached once at storefront order creation. Verified payments determine paid-order totals. Cashfree and Razorpay test and simulated transactions are excluded from production payment reports.

Report strict sequential funnel stages and observed stage counts separately. Expose data coverage, report dates, missing denominators and verified payment status. Provide privacy-safe backend reports for landing pages, products and variants, acquisition, order attribution, delivery and checkout/payment diagnostics. The next Meta API phase adds actual advertising spend and Meta-reported conversions. See [Phase 2 report](PHASE_2_REPORT.md) and [backend data contract](WEBSITE_DATA_CONTRACT.md).

## Phase 3 read-only Meta Marketing API

Administrators with `meta.manage` can configure a Meta ad account, its optional asset identifiers, an explicit Graph API version, and an encrypted Marketing API `ads_read` token. The token is distinct from CAPI. Saving credentials, connecting to an account and verifying Insights access have separate states. Production access requires the deployment live-read gate and an approved read-only account. Existing commerce, website tracking and other AI services must continue when Meta requests fail.

A bounded background worker maintains account metadata, campaign/ad set/ad history and separately stored daily insight and breakdown datasets. It resumes through pagination and rate-limit delays. Administrators can set frequency, historical coverage, recent refresh and requested attribution windows. Reports show local coverage, unavailable fields, partial sync, currency, timezone and freshness. Keep overlapping metric scopes and Meta conversions separate from first-party paid orders. Match website entity IDs to local Meta observations using exact account-scoped identifiers. Preserve unmatched tags and existing first-touch, last-touch and Partner records.

See [Phase 3 report](PHASE_3_REPORT.md) and [Meta backend contract](META_DATA_CONTRACT.md).

## Phase 4 reusable marketing KPIs

The calculation service centralizes advertising delivery and action metrics, first-party funnel and capture facts, and attributable revenue, CPA, ROAS and blended acquisition cost. Compare bounded periods with explicit date boundaries, currencies, attribution basis and freshness. Do not pair mismatched spend and payment scopes. Keep daily reach and native ROAS in their valid direct scopes, deduplicate website orders and customers, and show missing or partial data explicitly. Product and landing reports use observed activity with current catalogue metadata where available. See the [KPI backend contract](KPI_DATA_CONTRACT.md) and [Phase 4 report](PHASE_4_REPORT.md).

## Phase 5 financial intelligence

Calculate verified storefront economics from historical item snapshots, confirmed refund evidence, recorded Partner reversals and verified merchant expenses. Maintain separate product margin, order contribution and attribution-scoped marketing contribution. Preserve unknown expenses, money units, matching scope and observation periods. Show observed customer acquisition and retention with sample and maturity counts, and evaluate administration scenarios independently of historical amounts. See the [financial data contract](FINANCIAL_DATA_CONTRACT.md).

## Separate marketing objectives

The [future Partner Acquisition requirements](PARTNER_ACQUISITION_REQUIREMENTS.md) extend the shared Marketing Intelligence roadmap. Customer acquisition and product sales retain their own events, spend, reporting and AI workflows. Partner recruitment has separate registration, approval, activation, first credited order and contribution measures.
