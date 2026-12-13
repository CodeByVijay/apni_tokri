# Marketing AI provider and configuration backend

Phase 6 scope is defined in [the authoritative assignment](PHASE_6_REQUIREMENTS.md). This endpoint is separate from storefront AI, pricing, tracking, and the Phase 1–5 reports.

Use `/admin/meta/ajax/ai-foundation.php` with a signed-in administrator and `Accept: application/json`. The base permissions are `meta.manage` and `reports.view`. Configuration inventory, provider changes, capability tests, discovery and usage also require `settings.manage`. POST uses JSON with `X-CSRF-Token` from the current admin session. GET is read-only and uses the existing `{success,data,message}` envelope. POST takes `{"action":"…","data":{…}}`. Sensitive values are write-only. The bootstrap and Phase 6 cron do not send requests until the host explicitly allows live AI traffic and an authorized administrator queues a test or enables a feature schedule.

| Configuration operation | Data |
| --- | --- |
| GET `report=configuration` | `providers[]`, `models[]`, `global`, `features`, `experts`, `knowledge`, `modes`, `live_requests_enabled` |
| `save_provider` | Omit `id` to add a provider. Supply the full configuration below. Omit `api_key` to keep it on the same base URL and protocol. |
| `remove_key` | `id` of provider. Removes encrypted access and deactivates the provider. |
| `remove_provider`, `remove_model` | `id`. Reassign default, feature, expert, and fallback references first. Removal deactivates the record and preserves historical usage records. |
| `save_model` | Omit `id` to add a profile or supply it to edit a profile on the same provider. |
| `save_settings` | `kind=global|feature|expert|knowledge` plus the relevant settings. These are replacement objects. |
| `verify` / `discover` | `model_id` for verification or `provider_id` for discovery. Queue operations return HTTP 202 and `job_id`. Discovery registers newly returned models as inactive and unverified. The completed job preserves `result.models` and adds `result.imported_count`. |
| GET `report=usage&page=1` | 25 rows per page. Records provider/model IDs and names, feature, expert, job ID, UTC request time, input/output tokens if reported, tool call count, duration in milliseconds, retry number, state, and estimated configured cost/currency where available. |

## Provider fields

`name` and optional `type` are administrator display labels. Protocol values are `anthropic_messages` and `openai_chat`. Supply `base_url` (external HTTPS hostname, optional prefix and standard TLS port), `endpoint` (absolute path within that base), and optional `models_endpoint`. `tokens_endpoint` is optional for Anthropic-compatible Messages token counting. `api_version` is required for Anthropic as a version date in its protocol header. It is informational for OpenAI-compatible Chat Completions. `auth_style` is `key` or `bearer` for Anthropic and `bearer` for OpenAI Chat. Supply booleans `active`, `allow_business_data`, and `capabilities.{tools,vision,structured,reasoning}`. Initial flags are false. `fallback_priority` sorts lower numbers first, default 100. `connect_timeout` is 1–30 seconds (default 5), `timeout` total cURL time is 1–120 seconds (default 40), `retries` 0–5 (default 2), `retry_delay` 15–1800 seconds (default 60). Optional `max_requests_daily` and `max_tokens_daily` use UTC days.

Providers expose `key_configured`, the credential status used for masking. The saved key and hash are absent from all browser responses. Replacing the key or editing technical fields invalidates the old verification. Changing the base URL or protocol requires submitting a replacement credential. Provider inventory includes the selected provider default model, global-default status, last model verification and last request failure when available.

Valid DNS answers must all be external globally routable addresses. The actual TLS connection is pinned to a checked address, uses the original hostname and verifies the certificate. Redirects, proxies, internal hostnames, unsafe paths, link-local and cloud virtual service addresses are blocked. Endpoint paths exclude query strings and percent escapes. Upstream error content and authorization headers stay out of diagnostics. [OWASP SSRF guidance](https://cheatsheetseries.owasp.org/cheatsheets/Server_Side_Request_Forgery_Prevention_Cheat_Sheet.html)

## Model profile fields

Supply `provider_id`, `identifier`, `name`, booleans `active` and `default_model`, and matching capability flags. `context_window` (256–10,000,000), `max_input_tokens` (128–9,000,000) and `max_output_tokens` (64–1,000,000) are required. Input plus output must fit in the configured context window. Use the actual limits for the selected provider/model. `temperature` is optional and must be omitted when using explicit thinking. `reasoning` defaults to `off`. Anthropic supports `adaptive` or `budget` where offered, with `thinking_budget` at least 1,024 and smaller than the output limit. OpenAI-compatible Chat profiles may use `minimal`, `low`, `medium`, `high`, `xhigh` or `max` where supported. Their `output_field` selects `max_completion_tokens` (default) or legacy `max_tokens`. Optional `input_price_per_million`, `output_price_per_million` and `price_currency` document operator-supplied rates. Costs are estimates and are null when usage or pricing is absent. [Anthropic Messages API](https://platform.claude.com/docs/en/api/http/messages) · [OpenAI Chat Completions](https://developers.openai.com/api/reference/resources/chat/subresources/completions/methods/create)

Verification status is separate from the profile flags. Inventory has `verification_current` and `verification.{source,checked_at_utc,checks}`. Checks include connectivity, authentication, model, text, tools, multiple tool rounds, structured, reasoning, and vision. An explicit synthetic test asserts response content and tool continuations. Each check reports `passed`, `failed`, `unverified` or `not_configured` with a safe reason. Native structured output, tool use and thinking vary by relay, model, and combination. The provider host, endpoints, and model identifiers are supplied entirely by configuration. A real worker accepts only current `live` verification for the active route. Mock results are labeled `mock`. [Anthropic structured outputs](https://platform.claude.com/docs/en/build-with-claude/structured-outputs) · [OpenAI structured outputs](https://developers.openai.com/api/docs/guides/structured-outputs?api-mode=chat)

Discovery registers up to 100 valid IDs from the first vendor page and reports truncation. Registration is scoped to `(provider_id, identifier)` and preserves existing rows, including removed models. New models have null token limits and prices. Configure token limits before running verification. Discovery does not change defaults, routing or automation. Completed jobs from before automatic registration remain historical records. Run Discover again to add their models to the inventory.

## System, feature, expert, and business settings

- Global `enabled`, optional `default_model_id`, optional `default_provider_id` (uses that provider's active default profile), and optional daily request/token ceilings, and `max_pending_jobs_per_admin` (1–200, default 20). Defaults are disabled and unassigned.
- For `feature=ask|overview|campaign|creative|conversion|profitability|acquisition|retention|strategy`, supply `enabled`, optional `provider_id` and `model_id`, `fallback_model_ids[]`, `allow_fallback_business_data`, `mode=quick|detailed|deep|panel|complete`, `max_tool_rounds` 1–20, `max_expert_calls` 1–15, `max_duration` 30–7,200 seconds, optional daily `max_requests_daily` and `max_tokens_daily`, `language`, `instructions`, and `experts[]`. Optional `schedule_minutes` (15–10,080) enables an automatic request using `schedule_question` and the saving administrator's permissions.
- For `kind=expert`, supply the `expert` slug, `enabled`, `name`, `instructions` and optional `model_id`. The complete list appears in inventory. The final strategist is a workflow requirement.
- For `kind=knowledge`, supported fields are `name`, `description`, `goals`, `city`, `localities`, `service_area`, `customer_groups`, `languages`, `positioning`, `selling_points`, `monthly_budget`, `target_cac`, `target_profitability`, `priorities`, `restrictions`, and `instructions`. Money and target numbers are context inputs, distinct from verified reporting facts. Empty business settings use the established site name where available. Use read-only catalogue and delivery summaries for operational facts. Geographic and demographic notes remain administrator-supplied context and hypotheses.

For the current marketing focus, an administrator can save context such as the example below. Verify real coverage against the current delivery configuration. Keep proposed audience segments separate from observed customer behavior.

```json
{"action":"save_settings","data":{"kind":"knowledge","city":"Indore","localities":"Bajrang Nagar","languages":"Hindi, English, Hinglish"}}
```

The authorized operator can enable a host by setting `'marketing_ai' => ['allow_live_requests' => true]` in private `includes/config.local.php`. Configuration, queued requests and diagnostics stay accessible while the live gate is off. The [workflow contract](AI_WORKFLOW_CONTRACT.md) covers queued analysis and job states.
