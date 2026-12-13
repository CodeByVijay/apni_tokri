# Phase 6 implementation report

Implemented the Dynamic AI Provider Management and Advanced Claude AI Foundation backend on the existing Core PHP and MySQL architecture. The complete assignment is saved in [PHASE_6_REQUIREMENTS.md](PHASE_6_REQUIREMENTS.md). Phase 6 changed no presentation file, including Antigravity's UI-07 files and the two earlier frontend edits. The module has its own admin endpoint and CLI worker. Storefront and Smart Pricing AI integrations retain their existing clients and permissions.

## Providers, models and security

- Administrators can manage multiple Anthropic Messages-compatible and OpenAI Chat Completions-compatible providers. The two adapters use dynamic base URLs, endpoints and model IDs. Profiles configure context, token, temperature and supported reasoning options. Providers have active status, configurable budget, timeout, retry and fallback preferences. Optional model discovery lists available identifiers; profiles are activated explicitly.
- The existing encrypted settings service stores write-only keys. This phase requires Meta/report permissions plus settings permission for provider and model administration. POST actions use the application's CSRF checks. Audit and usage records contain safe identifiers, status and operational metadata. Rotating the credential or changing protocol settings invalidates the verification. Removing a referenced provider or model requires reassignment.
- The HTTP layer accepts canonical HTTPS provider URLs and relative endpoint paths. It validates all A/AAAA and CNAME results, pins the connection to a vetted public address, checks the peer address and certificate, and disables redirects and proxies. Verification requests use synthetic fixtures. Mocked tests assert connectivity, authentication, text, model selection, single/multiple tools, JSON structure, reasoning and vision, with distinct check states. They do not confer live verification. [Anthropic Messages API](https://platform.claude.com/docs/en/api/http/messages) · [OpenAI Chat Completions API](https://developers.openai.com/api/reference/resources/chat/subresources/completions/methods/create) · [OWASP SSRF guidance](https://cheatsheetseries.owasp.org/cheatsheets/Server_Side_Request_Forgery_Prevention_Cheat_Sheet.html)

## Workflow and analysis

All 30 read-only/stateless tools are listed with their input scopes in the [tool registry](AI_TOOL_REGISTRY.md). They reuse the Phase 2–5 factual reporting and financial calculations, current catalogue/zone summaries and administrator-maintained business context. Financial metrics remain computed by PHP and SQL. Tool execution checks current owner permissions and selected scope. Order economics requires explicit selection and Orders permission. Tool results exclude raw customer identifiers, addresses, session data and payment references. Unknown tools and invalid or incompatible scopes produce safe errors for the investigation.

Quick, detailed, deep, expert panel, and complete review modes select bounded expert stages. The registry contains eleven configurable roles. Experts and reviewers can ask tools for more evidence and compare periods. The final strategist consolidates checked observations and alternative explanations. Structured results distinguish confirmed observations and hypotheses, require substantive reference IDs for confirmed findings, and provide limitations, actions, success measures, risks, and follow-up. The engine verifies schema and reference integrity. It does not certify each sentence as independently fact-checked or treat expert agreement as additional evidence.

Business knowledge manages goals, geography, service areas, audiences, languages, brand, budget, acquisition and profit targets, priorities and constraints. It preserves the distinction between administrative context, current application facts and hypotheses. The backend has no external current-market research tool, so it does not assume local trends or competitor data. Conversation jobs are owner-scoped. The record contains sanitized questions, selected report context and validated results, with a bounded amount of recent context for follow-ups.

## Background execution and usage

The worker claims one job stage per invocation under a MySQL advisory lock, renews a database lease, and records actual expert, tool-round, review, retry and completion events. Stored checkpoints retain safe notes and approved evidence. Recovered jobs can resume the last incomplete stage. Cancellation suppresses publication, even if a provider request is already in flight. Explicit idempotency keys and queued fingerprints suppress duplicates. Daily UTC usage limits and pending-job ceilings are administrator-configurable. Scheduling requires an enabled feature and current permissions for the administrator who configured it.

Fallback requires explicit feature permission, a configured candidate, current provider/model verification, and the provider's business-data approval. It starts without forwarding the failed provider's unfinished dialogue. Requests reserve token budgets before dispatch. Accounting keeps missing usage null and estimates costs only when configured rates can be applied. Timings, count, type, provider, expert, failures and retries are available through the paginated usage endpoint. Neither raw provider responses nor unrestricted prompts or private reasoning are logged.

## Database upgrade and operations

Apply [1.78.0](../../database/migrations/1.78.0_marketing_ai_foundation.sql) after Phase 5. It adds providers, models, conversations, jobs, stage events and usage. Settings reuse encrypted application storage. Saved conversation jobs also serve as the message/result journal. The consolidated installer includes the migration. The [operational rollback](../../database/migrations/rollback/1.78.0_marketing_ai_foundation_rollback.sql) disables the AI switch and cancels open work while retaining evidence, results and financial history. Stop the cron and disable the host gate before rollback.

Exact cPanel schedule and command for the supplied root:

```cron
* * * * * /usr/bin/php /var/www/html/veggie_tokri/cron/process_marketing_ai.php
```

Enter only `/usr/bin/php /var/www/html/veggie_tokri/cron/process_marketing_ai.php` in cPanel's Command field. Confirm the PHP 8.2+ CLI path, cURL, PDO MySQL, Sodium, mbstring and the host's TLS CA bundle. Add `'marketing_ai' => ['allow_live_requests' => true]` to private `includes/config.local.php` only on the explicitly approved deployment. Keep features disabled for the first synthetic provider tests. Review capability limitations, access, sanitized usage and compatible source evidence before enabling business-data routes or schedules.

## Verification

The Phase 6 suite passed all 44 checks against disposable MySQL and mocked provider transports.

| Check | Result | Evidence |
| --- | --- | --- |
| Provider/model routing, encrypted credentials, security checks and mock capabilities | PASS | Disposable MySQL suite with two protocol doubles. Model discovery, text, tools, structured output, reasoning and vision tested. |
| Jobs, all 30 tools, evidence validation, experts, retries, rate limits, cancellation, interruption, idempotency and conversation ownership | PASS | Deterministic worker/test fixtures and an independent worker lock connection. |
| Administrator HTTP authentication, permissions, CSRF, verification queue and masking | PASS | Isolated HTTP routes tested with synthetic sessions. |
| Clean schema, incremental upgrade, repeat migration and nondestructive rollback | PASS | Disposable MySQL migrations and retained result fixture. |
| Phase 1 tracking | PASS | 47 checks and mocked browser tracking. |
| Phase 2 conversion | PASS | 39 checks. |
| Phase 3 Meta synchronization | PASS | 46 checks using mocked Meta transport. |
| Phase 4 Marketing KPIs | PASS | 40 checks. |
| Phase 5 finance | PASS | 41 checks. |
| Checkout, authentication handoff and Cashfree/Razorpay | PASS | Cart prices, checkout idempotency, guest login, payment expiry and lifecycle suites. |
| Partner, historical snapshots, Smart Pricing and existing AI | PASS | Local tagged referral, coupon precedence, two captures and actual Partner reversal; pricing calculator and 39 cost-snapshot checks; existing provider-double AI protection. |
| Live provider capabilities, real provider pricing and request latency | NOT VERIFIED | Only mocked vendor endpoints used. |
| cPanel deployment, Android device and Antigravity interface integration | NOT VERIFIED | CLI and HTTP were exercised only in the local environment. |

There are no outstanding local FAIL results recorded for the accepted build.

## Antigravity contracts and files

- [Provider configuration, capability, and usage API](AI_PROVIDER_DATA_CONTRACT.md)
- [Tool schemas and permitted evidence](AI_TOOL_REGISTRY.md)
- [Background jobs, conversations, and structured results](AI_WORKFLOW_CONTRACT.md)

New runtime files are in `includes/meta/ai/` (`http.php`, `jobs.php`, `load.php`, `protocol.php`, `safety.php`, `store.php`, `tools.php`, and `worker.php`), `admin/meta/ajax/ai-foundation.php`, and `cron/process_marketing_ai.php`. The two migration files are linked above. The implementation also adds `scripts/test-marketing-ai.php`, `PHASE_6_REQUIREMENTS.md`, this report, and the three backend contracts.

Updated files are `database/production/apni_tokri_production.sql`, `scripts/build-apni-tokri-production-sql.php`, `database/README.md`, and `docs/meta-marketing/{DEVELOPMENT_PROGRESS,ARCHITECTURE,AI_WORKFLOWS,TEST_CASES}.md`.

## Remaining limits and Phase 7 scope

Provider compatibility and practical latency depend on the selected account/relay/model. Discovery reads one bounded vendor page with manual configuration available. For providers without exact token counting, preflight uses a conservative estimate. A request accepted before a transport interruption may consume a second provider call if its stage is retried. Output validation checks schema and evidence references; human review is still required for material financial or marketing decisions. Model checks need to be re-run when technical settings change.

Phase 7 can build and evaluate use-case-specific strategy and review workflows and an approved experiment/action feedback loop. It can separately verify any external research sources, operationalize evidence-based recommendations, and collect real authorized provider benchmarks. Phase 6 stops at the reusable backend.
