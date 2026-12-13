# Marketing AI workflow and conversation contract

Use the existing authenticated [Phase 6 endpoint](AI_PROVIDER_DATA_CONTRACT.md) with `meta.manage` and `reports.view`. POST requires the session CSRF header. Configuration and provider verification also require `settings.manage`. The background worker checks the original administrator's current permissions. The reporting pages themselves make no provider calls.

| Operation | Inputs or response |
| --- | --- |
| POST `create_conversation` | `data.title` (1–160 characters). Returns `id`. |
| POST `analyse` | `data.question` (1–6,000 characters), optional `feature`, `mode`, `experts[]`, `conversation_id`, `context`, and `idempotency_key`. An explicit `model_id` override also requires settings permission. Returns 202 with `job_id`. |
| POST `cancel` | `data.id`. Cancels only the requesting administrator's queued, running or retrying job. In-flight requests may finish at the provider; the worker suppresses publication after cancellation. |
| GET `report=jobs&page=1` | The caller's jobs, optionally scoped by `conversation_id`. |
| GET `report=job&id=…` | Owned job, public state, stage, safe last error, context, normalized terminal result and recent stage events. |
| GET `report=conversations&page=1` | The caller's conversation titles and timestamps. |
| GET `report=conversation&id=…&page=1` | Owned conversation metadata and its chronological material, paginated newest first. Saved questions and validated results form the conversation journal. |

`context` accepts inclusive `from`/`to`, `account_id`, `series_key`, `campaign_id`, `adset_id`, `ad_id`, `product_id`, `variant_id`, `order_id`, and `attribution_view`. Only approved, bounded tools interpret the context. The selected order identifier remains on the server. Follow-ups use up to four recent completed questions and summaries from the same owner and conversation. GET lists paginate 25 rows at a time and cap the requested page at 100. Mode values are `quick`, `detailed`, `deep`, `panel`, and `complete`. The modes set different expert stage ceilings subject to administrator caps. The investigator may request more evidence within those limits and compare prior periods. Short or simple investigations may need only the final strategist. Deeper workflows select configured experts, critical review and final consolidation.

Final result fields are `executive_summary`, `key_findings[]` with `statement`, `basis=confirmed|hypothesis`, and `evidence_refs[]`; `identified_problems[]`, `possible_causes[]`, `alternative_explanations[]`, `recommended_actions[]` with `action`, `expected_benefit`, `risk`, `success_measure`, and `evidence_refs[]`; `confidence_limitations[]`, `missing_information[]` and `follow_up_questions[]`. The server adds `evidence` keyed by reference ID, the stage plan, route metadata and generation timestamp. Evidence contains only approved tool data, source scope and timestamps. Important confirmed findings require an existing substantive evidence reference. A hypothesis can cite the evidence relevant to testing it. Output validation checks structure and referenced evidence, and does not independently verify the prose's entire semantic interpretation. Raw reasoning is never displayed or persisted. A provider may require opaque thinking blocks for same-stage continuation; they stay in that worker's memory.

### Execution, budget, and failure behaviour

- Job states are `queued`, `running`, `retry`, `completed`, `failed`, `cancelled`. Expert slugs, final synthesis, verification, tool rounds and retries appear as actual stage activity. A successful test job can contain individual failed assertions. Review the check states and verification source.
- The CLI claims one eligible stage per invocation under a MySQL advisory lock, uses a durable lease, and checkpoints evidence and safe stage summaries before yielding. An interrupted stage can resume. A request already accepted by a vendor can be billed again after interruption; its first local usage reservation persists and the published stage remains idempotent.
- Identical pending jobs are deduplicated. Explicit idempotency keys permanently identify a request within its owner, conversation and operation, and conflicting input is rejected. Scheduling uses UTC interval slots and the saving administrator's current privileges.
- A provider fallback requires a feature-specific opt-in plus an explicit profile list, active and verified route, and provider business-data authorization. Failed provider turns and partial work do not follow the request to a fallback. A context or destination security failure is not automatically retried at another provider. Rate limits and temporary failures use configured bounded delays and retries. PHP preserves missing inputs instead of treating them as zero.
- Usage caps apply independently at the provider, feature, and global level. Requests reserve their input/output budget before calling the vendor. Anthropic-compatible token counting is available when configured. Without an exact adapter, serialized request bytes provide a conservative preflight. Provider-reported tokens replace reservations for quota accounting where available. Reported counters remain nullable. Transport has bounded request/response sizes and timeout. Neither approved evidence nor credentials are sent when the host gate is off.

Typical queued response:

```json
{"success":true,"data":{"job_id":42},"message":""}
```

Typical structured finding in a completed job:

```json
{"statement":"Three verified paid orders were included.","basis":"confirmed","evidence_refs":["E1"]}
```

Operations return 401 for no session, 403 for RBAC/CSRF, 405 for unsupported methods, 409 for unavailable operations or conflicting idempotency keys, 413 for excessive request sizes, 422 for invalid JSON or validation errors, and 503 for unavailable schema or storage. See the [tool registry](AI_TOOL_REGISTRY.md) for actual supported tools and [provider contract](AI_PROVIDER_DATA_CONTRACT.md) for model and capability setup.

## Phase 7 campaign investigations

The [campaign investigation endpoint](AI_CAMPAIGN_INTELLIGENCE_CONTRACT.md) submits specialized jobs to this queue. Campaign job reads include `investigation` and their result contains the expanded recommendation contract and `review_status`. Regular Phase 6 conversations, jobs and result fields retain their existing shape. Use the same cancellation, ownership, expert, quota and provider controls. Automatic rules use the existing CLI worker and start disabled.
