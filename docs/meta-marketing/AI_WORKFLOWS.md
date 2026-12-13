# AI workflows

The dedicated Claude AI Foundation phase adds the AI runtime. Administrators control provider/model routing, global and feature switches, schedules, instructions, business knowledge, analysis depth, language and limits as specified in [Requirements](REQUIREMENTS.md).

1. Assemble a dated evidence set from validated PHP and SQL metrics, with definitions, coverage gaps, attribution windows and data freshness.
2. Choose specialized analyses appropriate to the question, such as acquisition, creative, retention, budget planning or profitability. Allow each stage to request additional evidence through scoped, read-only business tools with validated inputs and outputs.
3. Critically review conclusions against the underlying metrics, identify alternative explanations and record uncertainty. Return evidence-based reasoning summaries, prioritized actions and the metric or experiment that would validate each action.
4. Record approved business context, experiment decisions and outcomes with provenance so future analyses can learn from them. Treat imported evidence and tool outputs as data, and keep customer identifiers and secrets outside the AI boundary.
5. Run scheduled analysis in background jobs with configurable concurrency, time, step, retry and usage limits. Stop looping tools and avoid repeatedly analyzing unchanged inputs when an existing result answers the question. Use additional passes when they materially improve the analysis.

Recommendations are advisory. Advertisement publishing and budget changes take place in Ads Manager. Provider failures affect only the corresponding AI workflow.

## Phase 2 data available for future tools

Reuse the read-only report service for conversion funnel and abandonment, delivery and checkout diagnostics, payment failure, landing pages, product conversion, attributed orders, customer acquisition and repeat purchasing. These reports expose observed behavior and verified payment facts, alongside coverage and date semantics. Apply authorization, aggregation and appropriate minimum cohort sizes before exposing data to a provider. Supply source, medium and campaign groups and aggregate product or delivery performance. Exclude visitor identifiers, customer identifiers, click tokens or hashes, individual order references, search queries, addresses, coordinates and OTP inputs. See [backend data contract](WEBSITE_DATA_CONTRACT.md).

## Phase 3 data available for future tools

Read Meta performance through a single account, series, reporting level and dataset at a time. Provide attribution window, timezone, currency, freshness and day-level coverage to any future AI tool. Use independent data views for creative, budget, audience and placement analysis. Keep Meta conversions distinct from verified website payment facts. Use serviceability data and aggregate delivery quotes or paid outcomes for analysis of the actual service area. Regional Meta demographics describe aggregated audiences and cannot establish where an individual customer lives or whether they can be served. The [Meta backend contract](META_DATA_CONTRACT.md) specifies the available data. The next KPI phase can expose approved calculations before those data are used in specialized reviews or multi-stage intelligence.

## Phase 4 factual KPI tools

Use the protected KPI service as the evidence source for overview, account or exact campaign/ad set/ad details, comparisons, audience and placement, conversion funnel, customer acquisition, attributable revenue, products and data quality. Persist the selector, source, reporting period, denominator, coverage and freshness when citing a metric. Request the smallest compatible factual breakdown needed for the investigation. Use multi-expert analysis and critical review to interpret evidence after the Claude foundation provides controlled provider and tool configuration. See the [KPI backend contract](KPI_DATA_CONTRACT.md).

## Phase 5 financial tool evidence

Use the financial reporting service for order and campaign contribution, product/variant economics, observed acquisition cohorts, delivery evidence, break-even and budget simulation. Cite the period, currency, covered orders and open data gaps for any cost claim. Carry the acquisition-only evidence basis or the blended spend label and report cohort maturity. Keep actual ledgers and administrator assumptions separate in forecasts or recommendations. The [financial data contract](FINANCIAL_DATA_CONTRACT.md) defines the inputs and calculations.

## Phase 6 implemented runtime

Quick through complete review modes use the approved [tool registry](AI_TOOL_REGISTRY.md), configured expert stages, a critical reviewer in deep modes where budget permits, and final structured synthesis. The [workflow contract](AI_WORKFLOW_CONTRACT.md) defines evidence references, owner-scoped follow-ups, stage execution and cancellation.
