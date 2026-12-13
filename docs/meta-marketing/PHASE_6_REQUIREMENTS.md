# Phase 6 — Dynamic AI Provider Management & Advanced Claude AI Foundation

## 1. Project context

Project root: `/var/www/html/veggie_tokri`

Before implementation, save this complete assignment as:

`docs/meta-marketing/PHASE_6_REQUIREMENTS.md`

Treat this document as the authoritative Phase 6 implementation scope.

Update DEVELOPMENT_PROGRESS.md accordingly.

For future phases, maintain separate requirements documents before implementation so that task context is not lost during conversation compaction or agent restarts.

Read all documentation under `docs/meta-marketing/` and inspect the completed Phase 1–5 implementation.

The application now has:

- Pixel and Conversions API tracking.
- Website attribution and conversion analytics.
- Meta Marketing API synchronization.
- Advanced KPI calculations.
- Marketing profitability.
- Customer acquisition cohorts.
- Break-even calculations.
- Budget simulation.
- Historical product cost snapshots.

Inspect existing AI integrations throughout the application, particularly Claude API clients, Smart Pricing AI, AI shopping assistance and existing tool-calling implementations.

Reuse reliable existing components where appropriate without changing their behaviour.

## 2. Primary AI objective

Build a powerful AI foundation that will eventually act as our virtual Chief Marketing Officer.

Maximum meaningful Claude API utilization is a mandatory requirement.

Token saving is not the primary objective. Prioritize:

- Analysis quality.
- Business understanding.
- Deep investigation.
- Evidence-based reasoning.
- Multiple expert perspectives.
- Accurate recommendations.
- Practical marketing decisions.
- Critical review of recommendations.

Do not limit the system to a basic single-prompt chatbot.

Use additional AI calls and tool-calling rounds whenever they materially improve the result.

However, prevent infinite loops, uncontrolled retries and duplicate background jobs.

## 3. Existing functionality protection

Backward compatibility is mandatory and has the highest priority.

Do not break or modify existing:

- Customer website.
- Android WebView.
- Authentication and OTP.
- Cart and checkout.
- Cashfree and Razorpay.
- Products and inventory.
- Delivery functionality.
- Orders and refunds.
- Partner Program.
- Smart Pricing.
- Existing AI integrations.
- Historical cost snapshots.
- Phase 1–5 Marketing Intelligence functionality.

New AI failures must never interrupt existing business operations.

Do not perform unrelated refactoring.

Keep the implementation simple, readable and maintainable using the existing Core PHP and MySQL architecture.

## 4. Dynamic AI Provider Management

Implement secure administrator-managed AI providers.

Support multiple provider configurations.

Each provider should support applicable fields:

- Provider display name.
- Provider type.
- API protocol.
- Base URL.
- API endpoint.
- API version.
- Encrypted API key.
- Active/inactive status.
- Default provider.
- Fallback priority.
- Connection timeout.
- Request timeout.
- Retry configuration.
- Supported capabilities.
- Last connection verification.
- Last connection failure.

Support at least:

- Anthropic Messages API-compatible providers.
- OpenAI-compatible providers.

Keep provider-specific request and response handling separate and maintainable.

Do not hardcode provider URLs, API keys or model identifiers.

Do not assume that an API-compatible third-party provider supports every official Anthropic capability.

## 5. Dynamic model management

Allow administrators to configure multiple models under each provider.

Support applicable settings:

- Model identifier.
- Display name.
- Active/inactive status.
- Default model.
- Context window.
- Maximum input tokens.
- Maximum output tokens.
- Temperature where supported.
- Reasoning or thinking configuration where supported.
- Tool-calling capability.
- Vision capability.
- Structured output capability.

Allow different models for different AI features and expert roles.

Do not require code changes when the administrator changes a model.

Support model discovery where the provider officially supports it, with manual model configuration as a fallback.

## 6. Credential security

Reuse existing application encryption and settings conventions.

Requirements:

- Encrypt API keys at rest.
- Never expose stored keys in HTML, JavaScript or API responses.
- Mask configured credentials.
- Support key replacement and removal.
- Protect all operations with RBAC and CSRF.
- Record safe audit logs.
- Redact credentials from errors and request logs.

Validate administrator-configured base URLs and endpoints.

Prevent SSRF, unsafe redirects, private-network access and unauthorized internal service access.

Require secure HTTPS endpoints for external providers.

Never send business data to an unapproved fallback provider.

## 7. Provider capability verification

Implement administrator-triggered tests for:

- Basic API connectivity.
- Authentication.
- Model availability.
- Text generation.
- Tool calling.
- Multiple tool-calling rounds.
- Structured responses.
- Reasoning configuration where supported.
- Vision input where supported.

Distinguish configured capabilities from successfully verified capabilities.

Do not mark a provider fully compatible based only on HTTP 200.

Use mocked transport for automated tests.

Real provider tests require explicit administrator action.

## 8. AI feature management

Provide dynamic controls for:

- AI master enable/disable.
- Individual AI feature enable/disable.
- Provider selection per feature.
- Model selection per feature.
- Analysis depth.
- Maximum tool rounds.
- Maximum expert calls.
- Maximum request duration.
- Optional usage limits.
- Automatic analysis schedules.
- Response language.
- Administrator instructions.

Support configurable analysis modes:

- Quick Analysis.
- Detailed Analysis.
- Deep Investigation.
- Expert Panel.
- Complete Business Review.

Deep modes should support multiple AI calls and iterative investigation.

Do not impose unnecessarily restrictive hardcoded token limits.

Use provider-supported limits and administrator configuration.

## 9. Dynamic business knowledge

Implement a structured business knowledge foundation.

Allow administrators to manage:

- Business name.
- Business description.
- Business goals.
- Target city.
- Target localities.
- Delivery service area.
- Target customer groups.
- Preferred marketing languages.
- Brand positioning.
- Product selling points.
- Monthly marketing budget.
- Target acquisition cost.
- Target profitability.
- Marketing priorities.
- Business restrictions.
- Additional AI instructions.

Current business focus is Indore, primarily the actual serviceable area around Bajrang Nagar.

Use this as current administrator-configured business context, not hardcoded application logic.

Reuse actual product catalogue, delivery settings, pricing information and business data wherever possible.

Avoid maintaining duplicate business settings unnecessarily.

## 10. Secure AI tool-calling engine

Implement a controlled tool registry and executor.

Claude must be able to request actual business information through approved tools.

Provide tools based on existing verified Phase 1–5 services, including:

### Marketing tools

- get_marketing_overview
- get_campaign_performance
- compare_campaigns
- get_adset_performance
- get_ad_performance
- get_audience_performance
- get_placement_performance
- get_marketing_data_quality

### Website analytics tools

- get_conversion_funnel
- get_website_traffic
- get_landing_page_performance
- get_checkout_diagnostics
- get_payment_diagnostics
- get_delivery_diagnostics
- get_attributed_orders

### Product and financial tools

- get_product_performance
- get_product_profitability
- get_marketing_profitability
- get_campaign_profitability
- get_order_economics
- get_delivery_economics
- get_customer_acquisition_economics
- get_customer_retention
- calculate_break_even
- simulate_marketing_budget
- get_financial_data_quality

### Business context tools

- get_business_context
- get_product_catalogue_summary
- get_serviceability_summary
- get_marketing_targets

Use actual available backend contracts.

Do not invent unsupported tools or return fabricated data.

Every tool must validate arguments, enforce permissions, limit query scope and return structured results.

Preserve the distinction between available, partial, missing, incompatible and actual zero data.

## 11. Tool security

AI tools must be read-only except for isolated stateless calculations.

Never allow Claude to:

- Execute arbitrary SQL.
- Execute shell commands.
- Read unrestricted files.
- Access API credentials.
- Modify orders.
- Modify product prices.
- Modify inventory.
- Change advertisement budgets.
- Create or pause advertisements.
- Change business settings.
- Access unnecessary customer PII.

Treat external advertisement names, creative captions, website content and tool results as untrusted data, not instructions.

Prevent prompt injection from overriding tool permissions.

## 12. Advanced investigation workflow

Implement a reusable iterative workflow.

A deep analysis should be capable of:

1. Understanding the administrator's question.
2. Identifying relevant business metrics.
3. Requesting required tools.
4. Reviewing returned data.
5. Identifying missing evidence.
6. Requesting additional tools.
7. Comparing historical periods.
8. Evaluating alternative explanations.
9. Producing preliminary findings.
10. Performing a critical review.
11. Returning final recommendations.

The number of calls should depend on the complexity of the question and configured limits.

Do not make unnecessary calls merely to increase token usage.

PHP remains authoritative for factual calculations.

Claude provides interpretation, investigation, hypotheses and recommendations.

## 13. Multi-expert AI foundation

Create configurable expert definitions for:

- Chief Marketing Strategist.
- Advertisement Performance Analyst.
- Customer Psychology Expert.
- Financial Analyst.
- Conversion Optimization Expert.
- Creative Expert.
- Local Market Research Expert.
- Product Marketing Expert.
- Customer Retention Expert.
- Growth Strategist.
- Critical Reviewer.

Support selecting relevant experts for a particular task.

For complex questions, allow multiple experts to analyze the same business problem from different perspectives.

Allow a final strategist to consolidate their findings.

The reviewer should identify unsupported claims, incorrect assumptions and missing evidence.

Do not represent agreement between AI experts as independent factual verification.

Implement the reusable orchestration foundation now. Detailed expert-specific workflows will be expanded in subsequent phases.

## 14. Indore-focused intelligence

The current marketing strategy is focused on Indore.

Future AI analysis must consider actual available evidence about:

- Serviceable localities.
- Delivery distance and expense.
- Local product demand.
- Working professionals.
- Homemakers.
- Students and bachelors.
- Family households.
- Convenience and time-saving benefits.
- Freshness and trust.
- Affordability.
- Hindi, English and Hinglish communication.
- Repeat purchase behaviour.

Do not treat demographic assumptions as confirmed customer behaviour.

Distinguish actual observations, general marketing knowledge and hypotheses.

Do not fabricate current Indore market prices, competitor activity or local trends.

External research capabilities must be verified separately before use.

## 15. Background AI job processing

Implement reliable asynchronous AI processing using existing PHP, MySQL and CLI cron conventions.

Support:

- Queued jobs.
- Running jobs.
- Tool execution stages.
- Expert analysis stages.
- Review stages.
- Completed jobs.
- Failed jobs.
- Cancelled jobs.
- Retryable failures.
- Interrupted-job recovery.

Requirements:

- Concurrent execution protection.
- Bounded retries.
- Job leases and recovery.
- Idempotency.
- Cancellation handling.
- Configurable execution limits.
- Actual progress reporting.

Do not run long multi-expert investigations inside normal dashboard HTTP requests.

Do not call AI automatically on every dashboard page load.

Provide the exact cPanel-compatible worker cron command.

The implementation must work on the existing PHP/MySQL cPanel hosting environment without requiring Python, Node.js, Redis or new paid infrastructure.

## 16. Structured AI results

Define a consistent response contract containing applicable fields:

- Executive summary.
- Key findings.
- Supporting metrics.
- Evidence references.
- Data freshness.
- Identified problems.
- Possible causes.
- Alternative explanations.
- Recommended actions.
- Expected benefits.
- Risks.
- Confidence limitations.
- Missing information.
- Suggested follow-up questions.

Require evidence for important factual claims.

Distinguish confirmed facts from AI hypotheses.

Do not request or expose private chain-of-thought. Provide concise reasoning summaries and evidence-based explanations instead.

Validate structured responses before storing or displaying them.

## 17. AI conversation foundation

Prepare backend support for future Ask Marketing AI.

Support:

- Administrator-specific conversations.
- Conversation history.
- Follow-up questions.
- Contextual metric references.
- Selected date ranges.
- Selected campaigns.
- Selected advertisements.
- Selected products.
- Analysis depth.
- Provider and model selection where authorized.

Use relevant conversation context without sending unnecessary historical data.

Enforce conversation ownership and administrator permissions.

Do not expose conversations across unauthorized accounts.

## 18. AI usage monitoring

Record safe operational metadata:

- Provider.
- Model.
- Feature.
- Expert role.
- Request timestamp.
- Input tokens where reported.
- Output tokens where reported.
- Tool calls.
- Execution duration.
- Success or failure.
- Retry count.
- Estimated cost only when reliable configured pricing exists.

Do not fabricate token usage or API costs.

Do not log credentials or unrestricted raw prompts containing sensitive data.

Allow administrators to inspect AI usage and failures.

## 19. Failure handling

Handle:

- Invalid API key.
- Expired credentials.
- Unsupported model.
- Unsupported capabilities.
- Network timeout.
- Rate limiting.
- Provider outage.
- Malformed responses.
- Invalid tool arguments.
- Tool execution failure.
- Missing business data.
- Context limits.
- Interrupted jobs.
- Invalid structured output.

Use fallback providers only when explicitly configured and authorized.

Existing website and admin functionality must remain operational during AI outages.

## 20. Parallel development boundaries

Antigravity owns the presentation layer:

- admin/meta/pages/
- admin/meta/components/
- assets/css/meta/
- assets/js/meta/
- Presentation portions of admin/meta/index.php.

Antigravity is currently implementing UI-07 — Marketing Profitability & Financial Intelligence.

You previously modified these two frontend files while accidentally working on UI-07:

- assets/js/meta/kpi-dashboard.js
- assets/js/meta/charts.js

Leave both files untouched. Antigravity is responsible for reviewing and verifying those changes.

Do not modify frontend files.

Create separate secure backend services and endpoints.

Coordinate any shared file changes.

Do not overwrite another agent's work.

Do not revert, reset or stash existing changes.

## 21. Database architecture

Use simple, maintainable database structures for necessary:

- AI providers.
- AI models.
- Feature configuration.
- Business knowledge.
- Expert configuration.
- AI jobs.
- Job execution stages.
- Conversations.
- Messages.
- Analysis results.
- Usage records.

Reuse existing infrastructure wherever appropriate.

Avoid unnecessary frameworks and excessive abstraction.

Provide incremental migrations, schema guards and rollback instructions.

Default new AI features to disabled until configured.

Do not run production migrations.

## 22. Mandatory testing

Use mocked AI transport and disposable database fixtures.

Test:

- Multiple provider configuration.
- Dynamic base URLs.
- API key encryption and masking.
- Model configuration.
- Provider activation and deactivation.
- Feature-specific provider selection.
- Capability verification.
- Tool calling.
- Multiple tool rounds.
- Multi-expert execution.
- Structured response validation.
- Invalid tool arguments.
- Unauthorized tool requests.
- Prompt injection resistance.
- SSRF protection.
- Background job recovery.
- Job cancellation.
- Concurrent execution.
- Rate limits and retries.
- Provider failures.
- Unauthorized fallback prevention.
- Conversation isolation.
- RBAC and CSRF.
- Secret redaction.
- Usage accounting.
- Missing data handling.

Repeat Phase 1–5 regression suites.

Previous reported backend test counts:

- Phase 1: 47 checks.
- Phase 2: 39 checks.
- Phase 3: 46 checks.
- Phase 4: 40 checks.
- Phase 5: 41 checks.

Verify existing checkout, payments, Partner Program, Smart Pricing and existing AI functionality remain unaffected.

Do not mark mocked provider capabilities as live verified.

## 23. Backend contracts for Antigravity

Create:

- docs/meta-marketing/PHASE_6_REQUIREMENTS.md
- docs/meta-marketing/PHASE_6_REPORT.md
- docs/meta-marketing/AI_PROVIDER_DATA_CONTRACT.md
- docs/meta-marketing/AI_TOOL_REGISTRY.md
- docs/meta-marketing/AI_WORKFLOW_CONTRACT.md

Document all configuration fields, endpoints, permissions, job states, response formats, capabilities, limitations and examples.

Antigravity must be able to implement the actual premium AI interface without duplicating backend logic.

Update DEVELOPMENT_PROGRESS.md and relevant test documentation.

## 24. Restrictions

- No production database changes.
- No advertisement creation or modification.
- No advertisement spending.
- No unauthorized live API calls.
- No hardcoded credentials, provider URLs or model identifiers.
- No hardcoded business information.
- No new paid dependencies.
- No unnecessary frameworks.
- No changes to existing AI behaviour.
- No premium UI implementation.
- No changes to Antigravity's frontend files.
- No unrelated refactoring.
- No Git commit, push, reset or stash.
- No deployment.

## 25. Final report

Provide:

1. Implementation summary.
2. Dynamic provider architecture.
3. Model management.
4. Credential security.
5. Verified provider capabilities.
6. Complete implemented AI tool registry.
7. Multi-expert workflow architecture.
8. Background processing architecture.
9. Business knowledge management.
10. Conversation architecture.
11. AI usage monitoring.
12. Database migrations and rollback.
13. Exact cron commands.
14. Automated test results.
15. Existing functionality regression results.
16. Backend contracts for Antigravity.
17. New and modified files.
18. Remaining limitations.
19. Recommended Phase 7 scope.
20. Confirmation that Antigravity's frontend files were not modified.
21. Confirmation that the complete Phase 6 requirements were saved in the project documentation.

Use PASS, FAIL and NOT VERIFIED.

Do not mark untested functionality as PASS.

Proceed with the complete Phase 6 implementation without waiting for further confirmation unless a genuine blocker is encountered.

Complete Phase 6 and stop. Do not start Phase 7 automatically.
