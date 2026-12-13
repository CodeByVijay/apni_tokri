# Phase 7 — Advanced AI Campaign Decision & Investigation Intelligence

## 1. Project context

Project root: `/var/www/html/veggie_tokri`

Save this complete assignment as `docs/meta-marketing/PHASE_7_REQUIREMENTS.md` before implementation.

Read all previous phase documentation, particularly:

- PHASE_6_REQUIREMENTS.md
- PHASE_6_REPORT.md
- AI_PROVIDER_DATA_CONTRACT.md
- AI_TOOL_REGISTRY.md
- AI_WORKFLOW_CONTRACT.md
- KPI_DATA_CONTRACT.md
- FINANCIAL_DATA_CONTRACT.md
- UI_07_REPORT.md
- DEVELOPMENT_PROGRESS.md

Phase 1–6 backend implementation is complete, with 257 reported automated checks.

Reuse the existing AI provider architecture, model routing, tool registry, multi-expert orchestration, conversations and background job infrastructure.

Do not create duplicate AI infrastructure.

## 2. Primary objective

Build an advanced AI marketing decision engine that behaves like an experienced advertisement performance analyst and Chief Marketing Officer.

The system must go beyond summarizing advertisement metrics.

It must investigate:

- Why advertisements are performing well or poorly.
- Why customers are clicking but not purchasing.
- Whether advertisement expenditure is financially sustainable.
- Whether the problem is advertisement targeting, creative, product, pricing, delivery, checkout or measurement.
- Which campaigns require attention.
- What the administrator should do next.

Maximum meaningful Claude API utilization remains mandatory.

Prioritize investigation quality over token saving.

Use multiple expert calls, iterative tool requests, alternative hypotheses and critical reviews where they materially improve recommendations.

Do not perform redundant AI calls merely to consume tokens.

## 3. Existing functionality protection

Backward compatibility is the highest priority.

Do not break or modify existing customer website, Android WebView, checkout, authentication, payments, products, inventory, delivery, Partner Program, Smart Pricing, historical costs, existing AI integrations or Phase 1–6 functionality.

Keep the implementation simple and maintainable.

Do not perform unrelated refactoring.

## 4. Complete missing entity-level website attribution

UI-07 identified that the existing entity KPI report returns Meta-reported metrics only.

Inspect the actual Phase 2 attribution data and Phase 4 KPI architecture.

Implement defensible first-party website reporting at supported levels:

- Campaign.
- Ad Set.
- Advertisement.

Provide:

- Attributed paid orders.
- Attributed gross revenue.
- Confirmed refunds.
- Attributed net revenue.
- Website-attributed CPA.
- Website-attributed ROAS.
- New and returning customers where supported.
- Attribution coverage.
- Data freshness.
- Attribution basis.
- Reporting scope compatibility.

Use verified stored attribution identifiers.

Do not match records using campaign names alone.

Do not fabricate missing campaign, ad set or advertisement identifiers.

Do not allocate unattributed website orders arbitrarily.

Prevent duplicate order counting across reporting levels.

Preserve existing Meta-reported metrics and API compatibility.

Distinguish unavailable, partial and actual zero results.

Update relevant AI tools to consume these enhanced reporting contracts.

## 5. AI campaign investigation

Implement reusable investigation workflows for:

- Individual campaign analysis.
- Ad Set analysis.
- Individual advertisement analysis.
- Account-wide performance analysis.
- Campaign comparison.
- Advertisement comparison.
- Current versus previous period analysis.
- Best and worst performing entities.
- Unexpected performance changes.

The AI should dynamically request relevant tools rather than receiving every available business record in a single prompt.

Investigations should consider:

- Advertisement objective.
- Spend.
- Impressions.
- Reach where available.
- Frequency where valid.
- Link CTR.
- CPC.
- CPM.
- Landing page views.
- Meta-reported purchases.
- Website-attributed purchases.
- CPA.
- CAC.
- ROAS.
- Revenue.
- Refunds.
- Contribution.
- Customer retention.
- Product profitability.
- Delivery economics.

All factual calculations must come from existing PHP services.

## 6. Root cause investigation

Implement deeper workflows for:

- High spend with low sales.
- High impressions with low clicks.
- High clicks with low landing page views.
- High traffic with low product engagement.
- High product engagement with low add-to-cart activity.
- High cart activity with low checkout completion.
- High checkout activity with payment failures.
- High delivery charges with low conversion.
- Serviceability-related drop-offs.
- Product availability problems.
- Low average order value.
- High refunds.
- Negative contribution.
- High customer acquisition cost.
- Low repeat purchase activity.
- Sudden performance deterioration.

The AI must investigate alternative explanations.

Observed correlations must not be presented as proven causes.

Provide supporting evidence, counter-evidence, missing information and recommended validation steps.

## 7. Meta versus website discrepancy investigation

Create a dedicated workflow to investigate differences between Meta-reported and first-party website results.

Consider:

- Attribution windows.
- Click-through versus view-through attribution.
- Reporting dates and timezones.
- Tracking consent.
- Missing attribution identifiers.
- Pixel and CAPI health.
- Event acceptance.
- Event deduplication.
- Payment verification.
- Confirmed refunds.
- Data synchronization freshness.
- Incomplete reporting periods.
- Account and entity compatibility.

Do not automatically classify differences as tracking bugs.

Do not recommend pausing advertisements solely because partial website data differs from Meta-reported conversions.

## 8. Financially intelligent marketing decisions

Use actual Phase 5 financial services.

Evaluate:

- Break-even CPA.
- Break-even CAC.
- Break-even ROAS.
- Product margins.
- Delivery subsidy.
- Payment gateway expenses.
- Partner commission expenses.
- Historical costs.
- Refund-adjusted revenue.
- Contribution before advertisements.
- Contribution after advertisements.
- First-order and repeat-order contribution.

Identify financially sustainable and unsustainable advertisement performance.

Do not confuse revenue with profit.

Do not describe contribution as final net profit.

Do not treat missing expenses as zero.

If required financial evidence is missing, clearly limit the recommendation.

## 9. Campaign recommendation engine

Support structured recommendation types:

- Continue.
- Monitor.
- Wait for more data.
- Scale gradually.
- Reduce budget.
- Pause for review.
- Replace creative.
- Test new creative.
- Change audience strategy.
- Review placement strategy.
- Improve landing page.
- Improve product offer.
- Improve delivery economics.
- Investigate tracking.
- Investigate checkout.
- Investigate payment failures.
- Retest after correction.

Each recommendation must include:

- Recommended action.
- Affected campaign, ad set or advertisement.
- Priority.
- Supporting metrics.
- Evidence references.
- Reasoning summary.
- Alternative explanations.
- Expected benefit.
- Financial impact where defensible.
- Risk.
- Confidence limitations.
- Missing information.
- Exact manual action for the administrator.
- Success criteria.
- Suggested review period.

Do not fabricate predicted improvement percentages.

Do not automatically execute advertisement changes.

All actual advertisement changes remain manual in Meta Ads Manager.

## 10. Sample sufficiency and decision safety

Avoid premature recommendations.

Consider:

- Advertisement age.
- Reporting duration.
- Number of clicks.
- Number of conversions.
- Available expenditure.
- Data freshness.
- Attribution delay.
- Learning or delivery status where available.
- Recent configuration changes.
- Financial evidence coverage.
- Historical performance.

Use configurable decision thresholds and actual business context.

Do not hardcode universal CTR, CPA, ROAS or conversion benchmarks.

Do not invent Meta learning status.

Do not recommend increasing spend when the financial impact cannot be evaluated adequately.

## 11. Multi-expert investigation workflows

Reuse Phase 6 expert orchestration.

For complex investigations, select relevant experts dynamically:

- Advertisement Performance Analyst.
- Financial Analyst.
- Conversion Optimization Expert.
- Customer Psychology Expert.
- Creative Expert.
- Product Marketing Expert.
- Customer Retention Expert.
- Local Market Research Expert.
- Growth Strategist.
- Critical Reviewer.
- Chief Marketing Strategist.

Allow experts to request additional approved tools.

Allow the reviewer to challenge unsupported findings.

The final strategist should consolidate evidence, disagreements, uncertainties and recommended actions.

Do not treat multiple AI opinions as independent factual verification.

## 12. Indore-focused intelligence

Use dynamic business context and actual serviceability settings.

Current business focus is Indore, primarily the serviceable area around Bajrang Nagar.

Consider:

- Actual serviceable locations.
- Delivery distance.
- Courier expense.
- Customer-paid delivery charges.
- Minimum order economics.
- Free delivery economics.
- Local product demand.
- Convenience.
- Freshness.
- Affordability.
- Time-saving benefits.
- Working professionals.
- Homemakers.
- Students.
- Bachelors.
- Families.
- Hindi, English and Hinglish communication.

Treat customer segment assumptions as hypotheses unless supported by actual data.

Do not fabricate current local trends, competitor prices or customer preferences.

Do not hardcode city, radius, customer segments or language.

## 13. Contextual AI investigations

Provide secure backend workflows for future UI actions:

- Explain this metric.
- Why is this campaign underperforming?
- Compare these campaigns.
- Investigate low ROAS.
- Investigate high CPA.
- Investigate high CAC.
- Investigate low conversion.
- Review advertisement profitability.
- Investigate high delivery cost.
- Investigate Meta versus website discrepancy.
- Recommend next actions.
- Expert review.
- Ask follow-up questions.

Pass actual selected metric, account, entity, date range and reporting context.

Do not trust client-supplied metric values as authoritative.

Reload and validate data through approved backend services.

## 14. Proactive marketing intelligence

Implement configurable background investigation triggers for:

- Successful new Meta synchronization.
- Significant performance changes.
- Newly observed campaigns.
- Negative contribution.
- Tracking health deterioration.
- Financial data completeness deterioration.
- Morning marketing review.
- Evening performance review.
- Weekly campaign review.

Reuse Phase 6 background jobs and scheduling.

Default automatic AI triggers to disabled until configured.

Use configurable thresholds, cooldown periods and idempotency keys.

Prevent duplicate investigations and overlapping jobs.

Do not trigger expensive investigations on every dashboard page load.

## 15. AI recommendations and evidence storage

Persist validated investigation results with:

- Investigation type.
- Account and entity scope.
- Date range.
- Data freshness.
- Selected experts.
- Provider and model.
- Supporting evidence.
- Findings.
- Recommendations.
- Risks.
- Missing information.
- Review status.
- Generated timestamp.

Prepare the result contract for the future AI Action Center.

Do not implement the complete recommendation acceptance, rejection, outcome learning and experiment management system yet. Those belong to a later phase.

## 16. Security and reliability

Reuse existing RBAC, CSRF, credential encryption, provider authorization, job ownership and tool security.

Treat external campaign names, advertisement captions, creative content and tool responses as untrusted data.

Do not allow prompt injection to override permissions.

Do not send unnecessary customer PII to AI providers.

Do not expose credentials.

Do not allow arbitrary SQL, shell commands or unrestricted file access.

Do not permit AI to modify advertisements, budgets, products, prices, inventory or orders.

Use mocked providers for automated tests.

## 17. Parallel development boundaries

Antigravity is implementing UI-08 — AI Providers, Model Management, Business Knowledge and Ask Marketing AI.

Do not modify:

- admin/meta/pages/
- admin/meta/components/
- assets/css/meta/
- assets/js/meta/
- Presentation portions of admin/meta/index.php.

Create secure backend services and endpoints.

Do not break Phase 6 API contracts while Antigravity is integrating them.

Coordinate any necessary contract extensions.

Do not overwrite, revert, reset or stash another agent's changes.

## 18. Mandatory testing

Use mocked AI providers and disposable MySQL fixtures.

Test:

- Campaign, ad set and advertisement website attribution.
- Missing and invalid attribution identifiers.
- Duplicate prevention.
- Refund-adjusted entity revenue.
- Scope compatibility.
- Campaign investigations.
- Multi-expert investigations.
- Iterative tool calling.
- Evidence-linked recommendations.
- Unsupported claim detection.
- Meta versus website discrepancies.
- Financial profitability analysis.
- Missing financial evidence.
- Negative contribution.
- Insufficient conversion samples.
- Contextual AI actions.
- Background investigation triggers.
- Duplicate job prevention.
- Disabled automatic AI triggers.
- Invalid provider responses.
- RBAC and CSRF.
- Prompt injection resistance.
- Unauthorized tool requests.
- Existing AI provider compatibility.

Repeat all Phase 1–6 regression suites.

Verify checkout, Cashfree, Razorpay, Partner Program, Smart Pricing, historical costs and existing AI integrations remain unaffected.

## 19. Documentation

Create:

- PHASE_7_REQUIREMENTS.md
- PHASE_7_REPORT.md
- AI_CAMPAIGN_INTELLIGENCE_CONTRACT.md
- AI_INVESTIGATION_WORKFLOWS.md

Update:

- AI_TOOL_REGISTRY.md
- KPI_DATA_CONTRACT.md
- AI_WORKFLOW_CONTRACT.md
- DEVELOPMENT_PROGRESS.md
- Relevant test documentation.

Document actual endpoints, supported scopes, request parameters, result structures, recommendation types, job triggers, limitations and frontend integration requirements.

## 20. Restrictions

- No production migrations.
- No unauthorized live AI or Meta API requests.
- No advertisement creation, modification or spending.
- No automatic advertisement actions.
- No hardcoded business information.
- No duplicate calculation engines.
- No unnecessary frameworks.
- No new paid infrastructure.
- No frontend implementation.
- No unrelated refactoring.
- No Git commit, push, reset or stash.
- No deployment.

Do not implement the future administrator expense evidence upload backend in this phase. Preserve it as a separate pending requirement.

## 21. Final report

Provide:

1. Implementation summary.
2. Entity-level website attribution results.
3. Campaign investigation workflows.
4. Root cause investigation workflows.
5. Meta versus website discrepancy investigation.
6. Financial recommendation logic.
7. Multi-expert workflow implementation.
8. Contextual AI actions.
9. Proactive investigation triggers.
10. Security verification.
11. Automated test results.
12. Existing functionality regression results.
13. Database migrations and rollback where applicable.
14. Frontend integration contracts.
15. New and modified files.
16. Remaining limitations.
17. Recommended Phase 8 scope.

Use PASS, FAIL and NOT VERIFIED.

Complete Phase 7 and stop. Do not start Phase 8 automatically.