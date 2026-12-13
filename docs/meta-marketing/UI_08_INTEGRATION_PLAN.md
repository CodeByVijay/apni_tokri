# UI-08 integration plan

1. Add the AI routes to the existing Marketing Intelligence navigation and load presentation assets on the AI pages. Keep the original overview and reporting pages in place. Reuse the module's green/cream styles, responsive rail, cards, badges and typography.
2. Connect a same-origin client to `ai-foundation.php` and `campaign-intelligence.php`. Pass the session CSRF token on writes. Gate reports on Meta and Reports access, and settings/usage on Settings access. Use real endpoint envelopes and write-only credential inputs.
3. Wire provider, model, expert, route, fallback, knowledge and decision-policy configuration. Use the actual inventory and tool registry. Display configured capabilities separately from verification results, including configuration drift and mock provenance.
4. Wire investigations and conversations to queued work, persistent results, worker states, cancellation, history and references. Render recommendations from owned completed jobs and show recommendations as advisory. Filter automatic activity by the stored trigger on those jobs. Clearly label this as visible history, not an exhaustive execution audit.
5. Add overview/usage panels and separate acquisition objectives. Label any usage sums as covering the loaded records, retain currency separation, and show unavailable usage and price values. Present Partner milestones as pending and use existing customer reporting links.
6. Verify all current and AI routes locally via Playwright with disposable SQL. Exercise RBAC, CSRF, provider creation/edit/masking, history and evidence, trigger switches, polling and cancellation. Check 360, 390, 768 and desktop viewports, console/network and normal dashboard. Save screenshots and report exact unsupported functionality.

## Contract limits

- No recommendation acceptance, rejection, completion or experiment endpoint.
- No authoritative next-trigger time or global trigger execution history. Jobs expose owner-scoped trigger, state and timestamp.
- Jobs, conversations and usage are paginated without all-time totals. There is no usage summary endpoint or per-conversation usage endpoint. Settings-authorized row data can be grouped over the displayed page.
- An automatic retry state and cancellation are available. A failed job can be resubmitted as a fresh request subject to permissions and limits. There is no API to retry the same job manually.
- No Partner acquisition reporting backend in Phase 1–7. Keep storefront customer purchases, ROAS and CAC separate.

## Current integration

The existing management and business-settings pages show placeholders. The Action Center and Ask Marketing AI pages route to the under-development view. The separate UI preview uses fixture providers and simulate-only interactions. No provider, expert, investigation, recommendation, trigger, usage or Partner acquisition experience is wired into the signed-in module at this baseline.

[AI provider API](AI_PROVIDER_DATA_CONTRACT.md) · [AI jobs and conversations](AI_WORKFLOW_CONTRACT.md) · [Campaign investigations](AI_CAMPAIGN_INTELLIGENCE_CONTRACT.md) · [Partner acquisition scope](PARTNER_ACQUISITION_REQUIREMENTS.md)

## Local baseline verification

Playwright opened 20 signed-in routes in a disposable MySQL fixture. Every route returned HTTP 200. After configuring a local fixture Meta account and serving the existing admin JavaScript dependencies, the run reported zero uncaught JavaScript exceptions and zero failed local responses. The current Action Center placeholder fit 360, 390, 768 and 1440 px. A fixture without a selected Meta account revealed existing 422 reporting requests on some legacy pages. External Google Fonts were blocked during the check.

The existing API saved a fixture provider and confirmed that the credential stayed out of the save response and inventory. Configuration and usage correctly denied the report-only role. A request without CSRF was rejected. Workflow, jobs, conversation and tool reads returned the existing data contracts. This baseline did not verify any new UI interactions.
