# Meta Marketing API backend contract

Antigravity can use `/admin/meta/ajax/marketing-api.php` with the signed-in admin session, `meta.manage`, and `Accept: application/json`. GET reads local MySQL only. POST uses a form-encoded body and the session CSRF token in `_csrf_token` or the `X-CSRF-Token` header. The application URL helper should prefix the endpoint if installed in a subdirectory. The standalone settings form is at `/admin/meta/marketing-settings.php`.

Successful JSON responses wrap fields in `{ "success": true, "data": {}, "message": "" }`. GET also returns `data.generated_at_utc` in ISO 8601. Other UTC timestamps from storage use `YYYY-MM-DD HH:MM:SS` and may be null. Meta IDs are decimal strings of up to 25 digits. Use strings throughout, even in URLs and chart keys. Account filters also accept an optional `act_` prefix. Database counts may be numbers or integer strings. Amounts and other Meta metric values are decimal strings. Null means unavailable for that field or action. An explicit `"0"` is a reported value.

| GET `report` | Filters | Main fields in `data` |
| --- | --- | --- |
| `connections` (default) | None | `configuration`, `connection_status`, `token_configured`, `token_expiry_source`, `live_reads_enabled_on_host`, `account`, `current_series_key`, `accounts[]`, `supported_attribution_windows[]` |
| `diagnostics` | Optional `account_id` | Worker state, entity counts, current progress, last sync and verification results |
| `series` | Optional `account_id` | `account_id`, `rows[]` with `series_key`, `version`, `currency`, `timezone_name`, `attribution`, `first_report_date`, `last_report_date`, `latest_sync_at` |
| `entities` | Optional `account_id`, `level=campaign\|adset\|ad` (default campaign), `entity_id`, `campaign_id`, `adset_id`, effective `status`, pagination | `account_id`, `level`, `rows[]`, pagination |
| `insights` | `from`, `to`; optional `account_id`, `series_key`, `level`, `dataset`, `entity_id`, `campaign_id`, `adset_id`, named dimensions for that dataset, pagination | Source, reporting identity, status, date/currency/timezone, coverage and rows |
| `attribution` | `from`, `to`; optional `account_id`, pagination and Phase 2 paid-orders filters | The Phase 2 order report plus `meta_account_id`, `website_currency`, and separate first- and last-touch matches per row |

An omitted `account_id` uses the currently configured account. Get the historical accounts selector from `connections.accounts` (up to 100 accounts). `insights` defaults to `level=ad&dataset=base`. An omitted `series_key` uses the current configured series if known; historical accounts with multiple series require an explicit choice. Keep a selected key fixed across subsequent pages. Dates are inclusive `YYYY-MM-DD` and limited to 90 days per request. Meta insight dates use the advertising account's timezone. Website attribution dates use the application's reporting timezone. Pagination fields are `page` (1–100, default 1) and `page_size` (1–100, default 25). An empty page has `rows: []`. Entities order by entity ID, insights by day descending then entity and dimensions, and website orders by capture time then order ID descending. Each individual insight response reads one consistent database snapshot. A refresh may publish between UI page requests.

## Account Connections and write operations

`configuration` has `account_id`, `portfolio_id`, `page_id`, `instagram_id`, `catalogue_id`, `version`, `enabled` (boolean), `frequency_minutes`, `history_days`, `refresh_days` (integers), `attribution_windows` (string array), and `token_expiry_utc` (timestamp or null). `token_configured` is a boolean. `token_expiry_source` is `administrator` or null. `account` is null until an account has been saved. Its fields include `account_id`, `name`, `portfolio_id` (returned by Meta when accessible), `currency`, `timezone_name`, `account_status` (Meta integer or null), `connection_status`, `permission_status`, `verification_applies_to_current_configuration` (boolean), `last_connected_at`, `last_verified_at`, `last_failed_at`, `last_error_code` and `last_error`. Use the revision-applicability flag when labeling historical timestamps. Permission values are `unknown`, `ads_read` and `unavailable`. An inaccessible permission endpoint leaves scope enumeration unavailable even when the Insights probe verifies access.

| Connection status | UI meaning |
| --- | --- |
| `unconfigured` | Save an account first. |
| `configured_missing_token` | Add a usable encrypted read-only token. |
| `configured` | Account and token are saved. Verification of this configuration is pending. |
| `connected` | Meta returned the selected account. The Insights probe has to complete. |
| `verified` | Account identity and Insights access were confirmed for the saved configuration. |
| `expired`, `invalid_token`, `permission_denied` | Follow the safe error in the account or diagnostics. |
| `temporarily_unavailable` | Check diagnostics for a retry time. |
| `excessive_permissions`, `account_mismatch`, `version_mismatch` | Correct the token scope, account selection, or Graph version. |

| POST `action` | Form fields and effect |
| --- | --- |
| `save` | `account_id`, `version` required. Optional asset IDs as above. `enabled=1` enables sync. `frequency_minutes=15–1440` (default 360), `history_days=1–730` (default 30), `refresh_days=1–30` (default 7, bounded by history). Send repeated `attribution_windows[]` from the supported list or no selections for Meta defaults. Send optional `token_expiry_utc` as `YYYY-MM-DDTHH:MM` in UTC. Blank `read_token` keeps the existing key on the same account. On an account switch, supply a new token to enable sync. An account switch with a blank key and sync disabled clears the active token. |
| `remove_token` | Removes the credential, disables sync and preserves account history. |
| `verify` | Queues an account and Insights probe. Requires a configured, current token. Can run while regular sync is disabled. |
| `sync` | Queues a synchronization cycle. Requires a current token and sync enabled. An existing job is reused when appropriate. |

Verification and sync return HTTP 202 with `data.status="queued"`. Save and removal return 200. Use the next GET to update the display. Do not prefill the token field, cache its value, or send it in a GET. Credential replacement and removing the token are independent from CAPI.

## Campaign, ad set and ad performance

Use `entities` for names and metadata, keyed by `account_id`, level and ID. Use `insights` for performance at the corresponding level. Entity rows have `entity_id`, `entity_level`, `campaign_id`, `adset_id`, `name`, `configured_status`, `effective_status`, `attributes`, and `synced_at`. Parent IDs, names and optional status fields may be null. Archived or deleted entities may be present. Previously stored IDs are kept even if the current upstream list omits them. An insight may exist before entity metadata is available.

`attributes` includes source timestamps `created_time`, `updated_time`, `start_time`, `end_time`, `objective`, `optimization_goal`, `billing_event` and budget fields `daily_budget_minor`, `lifetime_budget_minor`, `spend_cap_minor`. Budget units follow Meta's account currency conventions. Entity metadata is the latest observed state. Ad sets can contain `targeting` with age limits, genders, platforms, placements, device platforms, country codes and available configured regions/cities. They can also contain `attribution_spec[]` with `event_type` and `window_days`. Ads can contain `creative` with `id`, `name`, `object_type`, and `destination_url`. The URL is display metadata stripped of query and fragment. Render it as text, or use an escaped link with the usual external-link safeguards. It is never fetched by the integration.

### Insights datasets

| `dataset` | `level` | `dimensions` keys |
| --- | --- | --- |
| `base` | `account`, `campaign`, `adset`, `ad` | Empty object |
| `platform` | `ad` | `publisher_platform` (Facebook, Instagram and other values as delivered) |
| `placement` | `ad` | `publisher_platform`, `platform_position` |
| `audience` | `ad` | `age`, `gender` |
| `device` | `ad` | `device_platform` |
| `region` | `ad` | `region` |
| `hour` | `ad` | `hourly_stats_aggregated_by_advertiser_time_zone` |

Each row has `entity_id`, `campaign_id`, `adset_id`, `report_date`, `synced_at`, `dimensions`, `metrics` and `action_breakout`. Dimension values are source strings or null. All datasets request `spend` in account currency, `impressions`, `clicks` (all clicks) and `inline_link_clicks`. Base additionally requests `reach`, `frequency`, `ctr` (Meta percent), `cpc` (cost per all click), `cpm`, `outbound_clicks`, `actions`, `action_values`, `cost_per_action_type`, `purchase_roas`, `website_purchase_roas`, `video_play_actions`, `video_p25_watched_actions`, `video_p50_watched_actions`, `video_p75_watched_actions`, `video_p95_watched_actions`, `video_p100_watched_actions` and `video_thruplay_watched_actions`. Action arrays contain `action_type`, nullable `value`, and nullable fields `1d_click`, `7d_click`, `1d_view`, `1d_ev`. Array slots are null when the field is unavailable and empty when Meta explicitly returned no usable action rows.

`action_breakout` is null outside `base`. Its keys are `landing_page_views`, `add_to_cart`, `initiate_checkout`, `purchase`, `omni_purchase`, and `website_purchase` (Meta type `offsite_conversion.fb_pixel_purchase`). Each has `action_type`, `count`, `value`, `cost_per_action`, `purchase_roas` and `website_purchase_roas`. Each of the last five is a source action object or null. A slot requires exactly one matching action row. Meta purchase types may overlap. Keep types and window values separate. Never add numbers across reporting levels, parallel datasets, action families, attribution windows or currencies. Use account-level reach/frequency for the account day. Reach and frequency across days cannot be formed by adding daily values. Audience, region and device rows are aggregate delivery data.

The response has `status` (`available` if every requested date was fully published, `partial` if only a subset was published or a published day has a coverage issue, `unavailable` when none were published), `days_requested`, `days_published` and `coverage[]`. Coverage is for the selected dataset before entity or dimension filters. A coverage row has `report_date`, `version`, `currency`, `timezone_name`, `attribution` (requested windows and `report_time: "meta_managed"`), `status` (`ready`, `limited`, `unsupported`, `failed` or `pending`), `published_quality` (`full`, `limited` or null), `row_count`, `attempted_at`, `synced_at`, `last_error_code`, and `last_error`. An omitted day has no recorded coverage. A published zero-row day has a freshness timestamp and `row_count: 0`. A failed refresh can leave older rows visible with the older `synced_at` and new error status. `generated_at_utc` is when the dashboard query ran. It is independent of source freshness.

Abbreviated example of a campaign performance response:

```json
{
  "success": true,
  "data": {
    "account_id": "174001",
    "source": "meta_marketing_api",
    "reporting_level": "campaign",
    "dataset": "base",
    "date_from": "2026-12-08",
    "date_to": "2026-12-08",
    "currency": "INR",
    "timezone_name": "Asia/Kolkata",
    "status": "available",
    "days_requested": 1,
    "days_published": 1,
    "page": 1,
    "page_size": 25,
    "coverage": [
      {"report_date": "2026-12-08", "status": "ready", "row_count": 1, "synced_at": "2026-12-09 07:15:00"}
    ],
    "rows": [
      {"entity_id": "181001", "campaign_id": "181001", "adset_id": null, "report_date": "2026-12-08",
       "dimensions": {}, "metrics": {"spend": "49.99", "impressions": "200", "clicks": "11", "inline_link_clicks": "7"}}
    ],
    "generated_at_utc": "2026-12-09T07:16:00+00:00"
  }
}
```

## Diagnostics and errors

`diagnostics` includes `status` (`idle`, `queued`, `running`, `retry`, `complete`, `partial`, `failed`), `requested`, `due_at` for the next scheduled cycle, `retry_at` for an earlier job's hold, `retry_count`, `rate_percent` when upstream rate data is available, `last_completed_at`, `last_success_at`, `last_partial_at`, `last_failed_at`, `last_synced_date`, `last_synced_series_key`, `last_error_code` and `last_error`. `entity_counts` gives local totals for `campaign`, `adset`, and `ad`. Nullable `current_task` exposes `kind`, `phase`, `entity_rows`, `insight_rows`, and `published_slices`. An Insights task also exposes `report_date`, `reporting_level` and `dataset`. `last_result` and `last_verification_result` each contain `kind`, `entity_rows`, `insight_rows`, `published_slices`, and an `issues[]` list with `task`, `code`, and a safe `description`. A processed insight row counts an observation, so it can include a reprocessed row. It is independent of stored or total delivery counts.

The standard failure envelope is `{"success":false,"error":{"code":"invalid_input","message":"…"}}`. Common statuses are 405 method, 422 invalid filter/configuration, 409 worker busy or prerequisite unavailable, and 503 missing schema or operation failure. Existing admin guards also issue 401 `unauthenticated` and 403 `forbidden` or `password_change_required` using `{ok:false,error:"..."}`. Invalid or absent CSRF returns 403 in the standard failure envelope. Record only the safe codes, never raw upstream payloads, authorization headers or cursor contents.

## Website attribution

`attribution` extends the [website data contract](WEBSITE_DATA_CONTRACT.md) with `first_touch_match` and `last_touch_match`. Each has `status` (`no_touch`, `unmatched`, `partial`, `matched` or `conflict`), `submitted_ids` (object keyed by `campaign`, `adset`, `ad`) and `entities` (same keys with matched local rows or null). Only exact IDs checked against the selected account match. Conflicts flag that a known entity disagrees with a submitted parent. The matches verify entity identity, while the Phase 2 touch retains its original URL or referrer evidence. Order IDs, actual INR captures and refunds come from the local Phase 2 report. Keep Partner commissions and Meta-reported action counts separate from these order totals.
