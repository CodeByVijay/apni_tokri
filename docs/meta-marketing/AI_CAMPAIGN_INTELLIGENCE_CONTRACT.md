# Campaign intelligence backend contract

Phase 7 adds an endpoint at `/admin/meta/ajax/campaign-intelligence.php`. It uses the existing administrator session, `meta.manage` and `reports.view`. Changes and job submissions require the session CSRF token in `X-CSRF-Token`. Configuration reads and writes also require `settings.manage`. The existing [Phase 6 API](AI_WORKFLOW_CONTRACT.md) polls, lists and cancels owner-scoped jobs and serves conversations. The campaign endpoint queues work and returns promptly.

## Operations

| Request | Response or arguments |
| --- | --- |
| GET `report=workflows` | `workflows` maps investigation types to their Phase 6 feature, default experts, focus and comparison flag. `recommendation_types` lists the supported action slugs. |
| GET `report=configuration` | Decision gate settings and trigger configurations, including the trigger's scheduling administrator. |
| POST `investigate` | `type`, `scope`, optional `metric`, `question`, `mode`, `conversation_id`, `idempotency_key`, and `model_id`. Explicit model overrides require settings permission. Returns HTTP 202 and `data.job_id`. |
| POST `save_decision_policy` | Global threshold values as a replacement object. Omitted thresholds are unset and prevent a spend-change recommendation. |
| POST `save_trigger` | Trigger kind and configuration as a replacement object. `enabled` defaults to false. |

POST body uses `{"action":"…","data":{…}}`. Responses use the existing JSON envelope. Error statuses include 401 for no session, 403 for permissions/CSRF, 405 for an unsupported method, 409 for unavailable operations, 413 for payloads above 64 KiB, 422 for input errors and 503 for unavailable storage.

```json
{"action":"investigate","data":{"type":"discrepancy","scope":{"account_id":"11001","level":"campaign","entity_id":"21001","from":"2026-06-10","to":"2026-06-16","attribution_view":"last_touch"},"idempotency_key":"discrepancy-21001-20260616"}}
```

`scope` requires a stored `account_id`. `level` is `account` (default), `campaign`, `adset`, or `ad`. Most entity investigations require one exact `entity_id`. `compare_entities` accepts two to five distinct same-level `entity_ids`. `rank_entities` requires a non-account level with no individual IDs. The optional `series_key` must belong to the account. Use both inclusive `from` and `to` or omit both for the previous seven closed days. The limit is 90 days and the backend resolves the preceding comparable period. Attribution is `primary` (last touch), `first_touch` or `last_touch`. `metric` selects a supported server metric. It is required for `explain_metric`. Client-supplied numerical facts have no bearing on evidence or decisions.

## Results

Poll `GET /admin/meta/ajax/ai-foundation.php?report=job&id=…`. The ordinary Phase 6 analysis shape continues to work. A campaign job includes `investigation` with type, normalized scope and metric, plus `trigger` for automatic work. The completed result includes the existing summary, findings and source evidence, actual expert stages, provider and model route IDs, generation and evidence timestamps and `review_status=pending_review`. `hypothesis_assessments[]` contains working hypotheses, supporting and counter-evidence references, missing information, and a validation step.

Each expanded `recommended_actions[]` contains the type, account and exact target, priority, action, reasoning summary, supporting metrics, evidence IDs, alternative explanations, expected benefit, risk, limitations, missing information, manual action, success measure, and review period. Supporting metrics are attached by PHP from the cited evidence and matching target. `financial_impact` is nullable and contains historical contribution and break-even evidence where defensible. It is an estimate for the observed scope, with a stated basis. Novel forecast percentages are excluded from expected benefits. If a proposed spending decision fails the gate, the backend returns `wait_for_more_data`, the original type in `withheld_type`, and the missing conditions in `decision_safety.limitations`.

| Action types |
| --- |
| `continue`, `monitor`, `wait_for_more_data`, `scale_gradually`, `reduce_budget`, `pause_for_review` |
| `replace_creative`, `test_new_creative`, `change_audience_strategy`, `review_placement_strategy` |
| `improve_landing_page`, `improve_product_offer`, `improve_delivery_economics` |
| `investigate_tracking`, `investigate_checkout`, `investigate_payment_failures`, `retest_after_correction` |

All actions are advisory. Advertisement changes take place manually in Meta Ads Manager. Review status prepares a later Action Center. Acceptance, rejection, experiment tracking and outcome learning are outside this release.

## Decision policy and automation

The decision policy accepts `minimum_closed_days` (1–90), `minimum_clicks` (1–100 million), `minimum_conversions` (1–10 million), `minimum_spend` (0 or greater in reporting currency), `minimum_entity_age_days` (1–3650), `maturity_delay_days` (0–60), and `maximum_sync_age_hours` (1–720). Spend proposals additionally require an exact measured entity, compatible and fresh period-aligned Meta spend, complete historical expenses, no detected recent metadata change, and positive measured attributed contribution for scaling or a measured loss for a reduction/review. Missing entity age, cost, measurement or sample evidence blocks the recommendation.

| Trigger kind | Local signal | Investigation |
| --- | --- | --- |
| `meta_sync` | New successful sync checkpoint | Account review |
| `new_campaign` | New tracked first observation followed by a successful sync | Exact campaign review |
| `performance_change` | Absolute relative KPI change between comparable complete periods | Unexpected change |
| `negative_contribution` | Recorded negative contribution after ads above the amount threshold | Financial review |
| `tracking_deterioration` | Decline in measured production CAPI acceptance percentage points | Discrepancy |
| `financial_deterioration` | Decline in evidence completeness percentage points for tracked components | Profitability |
| `morning_review`, `evening_review`, `weekly_review` | Configured application-local time and optionally ISO weekday | Account review, period comparison, or expert review |

Set `trigger`, `enabled`, `account_id`, `cooldown_minutes` (1–10080, default 360), `poll_minutes` (5–1440, default 15), and `lookback_days` (1–30, default 7). Clock rules require `local_time` in HH:MM and weekly rules accept `weekday` (1–7, Monday default). Threshold rules require `minimum_observations` (1–1 million), plus `threshold` in percent, percentage points, or currency for a loss. The performance rule accepts `metric` of `attributed_net_revenue`, `website_net_roas`, `website_cpa`, `attributed_paid_orders`, or `link_ctr`. There is one independently configured rule per trigger kind. The rule uses the saving administrator's permissions and the destination feature's existing quota, model and schedule settings. Disabling a rule stops its queued work. One automatic investigation per account may remain open at a time. Cooldowns and fingerprints prevent repeated requests for the same source event or clock slot. Meta checkpoints are polled by the AI worker, with no AI calls from the Meta sync worker or regular dashboard.
