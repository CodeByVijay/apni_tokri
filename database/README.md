# Database

- **`database.sql`** — full fresh install baseline (**schema v1.1.0** in seed `settings`; does **not** include Stage 13 CMS columns by itself)
- **`migrations/`** — incremental upgrades for existing installs through **`1.9.0-stage13-cms-1`**

## Project progress

See [PROJECT_PROGRESS.md](../PROJECT_PROGRESS.md). **Current target schema:** **`1.28.0-subscription-credit-lifecycle`** (`Install::SCHEMA_VERSION`). Subscription credit rules: [SUBSCRIPTION_CREDIT_LIFECYCLE.md](../docs/SUBSCRIPTION_CREDIT_LIFECYCLE.md). Fresh installs: use `database/production/apni_tokri_production.sql` or forward migrations — never overwrite a populated DB with the consolidated dump.

## Fresh install

```bash
mysql -u USER -p apni_tokri < database/database.sql
php scripts/verify-install.php
php scripts/seed-catalogue.php
```

## Upgrade from 1.0.0 → 1.1.0 (Stage 6)

```bash
mysql -u USER -p apni_tokri < database/migrations/1.1.0_catalogue_attributes.sql
php scripts/seed-catalogue.php
php scripts/test-stock-concurrency.php
```

Default admin (change password after first login):

- Email: `admin@apnitokri.local` (see SQL seed `admin_users` row)
- Factory password: **not stored in this repository** — delivered via your secure install/onboarding process. After import, sign in once; admin routes enforce a mandatory password change while the account still uses the seeded bcrypt hash.

## Upgrade from 1.1.0 → 1.2.0 (Stage 7)

```bash
mysql -u USER -p apni_tokri < database/migrations/1.2.0_commerce_checkout.sql
```

## Upgrade from 1.2.0 → 1.3.0 (Stage 8)

```bash
mysql -u USER -p apni_tokri < database/migrations/1.3.0_delivery_engine.sql
```

When the database contains products, the storefront uses live catalogue, cart, checkout, and delivery rules.

## Upgrade from 1.3.0 → 1.4.0 (Stage 9)

```bash
mysql -u USER -p apni_tokri < database/migrations/1.4.0_payment_gateways.sql
php scripts/test-payment-stage9.php
```

Configure gateways under **Admin → Settings → Payment gateways**. Webhooks: `/webhooks/razorpay.php` and `/webhooks/cashfree.php`.

## Upgrade from 1.4.0 → 1.5.0 (Stage 10)

```bash
mysql -u USER -p apni_tokri < database/migrations/1.5.0_offers_coupons.sql
php scripts/test-promotions-stage10.php
```

Manage coupons and automatic offers in **Admin → Coupons** and **Admin → Offers**. Usage summary: **Admin → Reports → Coupons**.

## Upgrade from 1.5.0 → 1.6.0 (Stage 11 Phase A)

```bash
mysql -u USER -p apni_tokri < database/migrations/1.6.0_subscription_plan_builder.sql
php scripts/test-subscription-stage11-phase-a.php
```

Admin **Subscriptions → Plans** for the plan builder; default 7/15/30 templates are seeded and editable.

## Upgrade from 1.6.0 → 1.6.1 (Stage 11 Phase B)

```bash
mysql -u USER -p apni_tokri < database/migrations/1.6.1_subscription_checkout.sql
php scripts/test-subscription-stage11-phase-a.php
php scripts/test-subscription-stage11-phase-b.php
```

Storefront: `/subscriptions.php`, checkout via `/subscribe.php` and `/subscription-payment.php`. Reuses Stage 9 payment verification (simulate / Razorpay webhooks on `subscription_payments`).

Migration **1.6.1** uses `information_schema` checks so re-runs do not fail on existing columns (no manual error handling required).

## Upgrade from 1.6.1 → 1.6.2 (Stage 11 Phase C)

```bash
mysql -u USER -p apni_tokri < database/migrations/1.6.2_subscription_menu_baskets.sql
php scripts/test-subscription-stage11-phase-c.php
```

Admin: **Subscriptions → Menu planner**, customer baskets and planned quantity reports. Customer calendar baskets on `subscription-details.php`.

## Upgrade from 1.6.2 → 1.6.3 (Stage 11 Phase D)

```bash
mysql -u USER -p apni_tokri < database/migrations/1.6.3_subscription_lifecycle.sql
php scripts/test-subscription-stage11-phase-d.php
```

**Cron (CLI only, Asia/Kolkata cutoffs):**

```bash
php cron/subscription_auto_confirm_baskets.php
```

Example crontab: `*/10 * * * * php /path/to/Veggie Tokri/cron/subscription_auto_confirm_baskets.php`

Features: auto-confirm after selection deadline, customer skip/carry-forward, pause/resume, admin basket override with customer notification (`customer_notifications`).

## Upgrade from 1.6.3 → 1.6.4 (Stage 11 Phase E)

```bash
mysql -u USER -p apni_tokri < database/migrations/1.6.4_subscription_fulfilment.sql
php scripts/test-subscription-stage11-phase-e.php
php scripts/test-subscription-stage11.php
```

**Cron — generate delivery orders from confirmed baskets:**

```bash
php cron/subscription_generate_deliveries.php
```

Example crontab: `5,20,35,50 * * * * php /path/to/Veggie Tokri/cron/subscription_generate_deliveries.php`

### Inventory reservation (basket confirm → fulfilment)

1. At fulfilment generation, `subscription_stock_reservations` rows are inserted with status **`held`** after a row-level stock check (`FOR UPDATE` on `product_variants`).
2. `InventoryService::availableQty()` subtracts all **`held`** reservations so normal checkout and other subscription days cannot oversell the same units.
3. On successful order creation, stock is decremented via existing `InventoryService::decrement()` and reservations move to **`deducted`**.
4. On failure before order commit, **`held`** reservations are **`released`** (transaction rollback also reverts decrements).

### Substitution workflow

- If stock is insufficient at fulfilment time, the system creates `subscription_basket_substitutions` with status **`pending_customer`** (never silent replace).
- Customer approves/rejects via `ajax/subscription/substitution.php`; extra charges (`price_difference_inr` > 0) cannot be approved in self-service.
- Approved substitutions update basket lines; fulfilment cron retries when `fulfilment_status` returns to **`none`**.

Orders use `order_source = subscription`, `payment_status = paid` (prepaid), and `subscription_delivery_day_id` for traceability. Delivery rows use the existing `deliveries` / admin queue — subscription days stay **`generated`** until the physical delivery workflow marks **`delivered`**.

## Upgrade from 1.6.4 → 1.6.5 (Stage 11 production hardening)

```bash
mysql -u USER -p apni_tokri < database/migrations/1.6.5_subscription_hardening.sql
php scripts/test-subscription-stage11-hardening.php
php scripts/test-subscription-stage11.php
```

**Additional cron (reservation/refund recovery):**

```bash
php cron/subscription_recover_reservations.php
```

Suggested: hourly or every 30 minutes.

### Hardening highlights

- **Reservation recovery:** `SubscriptionReservationRecoveryService` + cron releases stale **`held`** rows; recovers **`deducted`** rows with no completed order; never releases holds for **`generated`** / completed fulfilment.
- **Stock deduction:** `deductHeldLines()` ties decrement to **`held`** reservations (concurrency-safe with fulfilment event locking).
- **Substitution reject:** customer chooses **`partial_delivery`** (plan flag `allow_partial_on_substitution_reject`) or **`cancel_day`** (entitlement credit via `subscription_day_credits` / `deliveries_remaining`).
- **Paid substitution:** `subscription_substitution_payments` + simulate/Razorpay verify; basket updates only after **`captured`** payment.
- **Slot preference:** `preferred_delivery_slot_slug` on subscription + per day; checkout on `subscribe.php`; unavailable preferred slot → **`slot_unavailable`** (no silent change).
- **Entitlement:** `deliveries_remaining` decrements once when admin marks delivery **`delivered`** (`subscription_delivery_entitlement_events` idempotency). Integration hook in `DeliveryAssignmentService::updateStatus`.
- **Restock:** failed/cancelled subscription deliveries restock once via `subscription_stock_restock_events`.

## Upgrade from 1.6.5 → 1.6.6 (Stage 11 production readiness)

```bash
mysql -u USER -p apni_tokri < database/migrations/1.6.6_production_readiness.sql
php scripts/test-subscription-stage11-production-readiness.php
php scripts/test-subscription-stage11.php
```

Refund timestamp columns, recovery audit support, and production-readiness checks. **Gateway deferral (§11.10 in requirements):** Razorpay staging credentials, paid-substitution Checkout UI, substitution webhook branch, full test-mode E2E, and live refund APIs (Stage 12) remain pending after this migration.

## Upgrade from 1.6.6 → 1.7.0 (Stage 12 Phase A)

```bash
mysql -u USER -p apni_tokri < database/migrations/1.7.0_stage12_reviews_support_refunds.sql
php scripts/test-trust-stage12.php
```

Reviews, testimonials, support tickets, refund requests, and gateway refund records. Admin **Reviews**, **Refunds**, **Support**, **Testimonials** use live tables when schema is current.

## Upgrade from 1.7.0 → 1.7.1 (Stage 12 Phase B)

```bash
mysql -u USER -p apni_tokri < database/migrations/1.7.1_stage12_phase_b.sql
php scripts/test-trust-stage12-phase-b.php
```

Refund webhooks (Razorpay/Cashfree), support message attachments, subscription refund rows on `payment_refunds`, customer support inbox (`my-support.php`), homepage featured testimonials, admin **Refunds → Reconciliation** dashboard.

## Upgrade from 1.7.1 → 1.8.0 (Delivery D1 — zones & slot schema prep)

**Depends on:** 1.7.1  
**Rollback:** `database/migrations/rollback/1.8.0_rollback.sql` (manual; set `delivery.zone_resolution_mode` to `pincode_legacy` first)

```bash
mysql -u USER -p apni_tokri < database/migrations/1.8.0_delivery_zones_slots.sql
php scripts/test-delivery-d1.php
php scripts/test-delivery-stage8.php
```

Adds distance/hybrid zone columns, delivery policy fields on `delivery_store`, slot columns for D2, nullable `product_variants.weight_kg`, and setting `delivery.zone_resolution_mode=pincode_legacy` (default). Admin: **Settings → Delivery → Zones / Policies**. Checkout and slot locking unchanged until D2–D4.

## Upgrade from 1.8.0 → 1.8.0-d2 (Delivery D2 — slot CRUD & reservations)

**Depends on:** 1.8.0  
**Rollback:** `database/migrations/rollback/1.8.0_d2_rollback.sql`

```bash
mysql -u USER -p apni_tokri < database/migrations/1.8.0_d2_slot_management.sql
php scripts/test-delivery-d2.php
php scripts/test-delivery-stage8.php
```

Adds `delivery_slot_reservations` (checkout holds), `allowed_provider_slugs_json` on slots, row-locked capacity (paid orders + active holds), admin **Settings → Delivery → Slots**, and cron `delivery_slot_release_expired.php`.

## Upgrade from 1.8.0-d2 → 1.8.0-d2-hardening

**Depends on:** 1.8.0-d2  
**Pre-check:** `SELECT order_id, COUNT(*) c FROM delivery_slot_reservations WHERE order_id IS NOT NULL GROUP BY order_id HAVING c > 1;` must return no rows.

**Rollback:** `database/migrations/rollback/1.8.0_d2_hardening_rollback.sql` (drops `payment_completion_exceptions` only). Full reservation history loss only if you also run `1.8.0_d2_rollback.sql`.

```bash
mysql -u USER -p apni_tokri < database/migrations/1.8.0_d2_hardening.sql
php scripts/test-delivery-d2-hardening.php
```

Adds `UNIQUE(order_id)` on reservations, `payment_completion_exceptions`, PDO `+05:30`, payment slot-failure reconciliation, admin **Payments → Completion exceptions**.

## Upgrade from 1.8.0-d2-hardening → 1.8.0-d3-manual (D3 manual courier)

**Depends on:** 1.8.0-d2-hardening  
**Rollback:** `database/migrations/rollback/1.8.0_d3_manual_delivery_rollback.sql`

```bash
mysql -u USER -p apni_tokri < database/migrations/1.8.0_d3_manual_delivery.sql
php scripts/test-delivery-d3.php
php scripts/test-delivery-d2-hardening.php
```

Manual delivery statuses (`pending_dispatch` → `ready` → `dispatched` → `delivered`), courier name + booking reference, admin **Deliveries → Manage**, customer delivery timeline, `delivery_sms_logs` + simulate SMS (enable `sms.enabled` and configure provider for live sends). Legacy `queued`/`assigned` rows migrate to `pending_dispatch` with history notes preserved.

## D3 audit hardening (same schema **1.8.0-d3-manual**)

**Depends on:** 1.8.0-d3-manual  
**Rollback:** `database/migrations/rollback/1.8.0_d3_hardening_rollback.sql`

```bash
mysql -u USER -p apni_tokri < database/migrations/1.8.0_d3_hardening.sql
php scripts/test-delivery-d3-hardening.php
```

Adds `delivery_sms_send_locks` (atomic SMS claim per delivery/event), configurable HTTP SMS success contract (`sms.http.*` settings), customer-visible history privacy (internal remarks `customer_visible=0`), admin SMS log masking. Live HTTP SMS still requires real provider credentials and staging validation — not claimed production-ready without that.

## Upgrade from 1.8.0-d3-manual → 1.8.0-d4-checkout (D4 checkout snapshot)

**Depends on:** 1.8.0-d3-manual (apply D3 hardening migration first if not already applied)  
**Rollback:** none (version bump only; `delivery_snapshot_json` column exists from earlier schema)

```bash
mysql -u USER -p apni_tokri < database/migrations/1.8.0_d4_checkout_snapshot.sql
php scripts/test-delivery-d4.php
```

Persists immutable checkout delivery quote on `orders.delivery_snapshot_json`. Payment completion revalidates slot/zone against snapshot policy.

## Upgrade from 1.8.0-d4-checkout → 1.8.0-d4-hardening (D4 audit hardening)

**Depends on:** 1.8.0-d4-checkout  
**Rollback:** `database/migrations/rollback/1.8.0_d4_hardening_rollback.sql`

```bash
mysql -u USER -p apni_tokri < database/migrations/1.8.0_d4_hardening.sql
php scripts/test-delivery-d4.php
```

Adds `payment_completion_exceptions.failure_category` (delivery | inventory | address_drift | other), inventory/address-drift reconciliation, cart preview quote alignment, manual-fallback provider allow-list enforcement.

## Upgrade from 1.8.0-d4-hardening → 1.8.0-d5-subscription (D5 subscription fulfilment)

**Depends on:** 1.8.0-d4-hardening  
**Rollback:** `database/migrations/rollback/1.8.0_d5_subscription_fulfilment_rollback.sql` (schema label only)

```bash
mysql -u USER -p apni_tokri < database/migrations/1.8.0_d5_subscription_fulfilment.sql
php scripts/test-subscription-d5.php
```

Subscription cron fulfilment uses `DeliveryQuoteService` + the same `delivery_snapshot_json` contract as checkout (no duplicate zone/fee logic). See `docs/subscription-fulfilment-delivery.md`.

## Upgrade to 1.8.0-stage12-c2-1 (Stage 12 Phase C.2.1 — review moderation history)

**Depends on:** 1.7.0+ (`product_reviews`); typical installs at **1.8.0-d5-subscription**.  
**Rollback:** `database/migrations/rollback/1.7.2_stage12_review_moderation_history_rollback.sql` (drops `review_moderation_history` and reverts schema label).

```bash
mysql -u USER -p apni_tokri < database/migrations/1.7.2_stage12_review_moderation_history.sql
php scripts/test-trust-stage12-phase-c2-1.php
```

Adds append-only `review_moderation_history` for admin review approve/reject/reply actions. Admin moderation reports UI is Phase C.2.2.

## Upgrade to 1.9.0-stage13-cms-1 (Stage 13 Phase 1 — CMS foundation)

**Depends on:** 1.8.0-stage12-c3-1 (or any install with `cms_pages`).  
**Rollback:** `database/migrations/rollback/1.9.0_stage13_cms_foundation_rollback.sql`

```bash
mysql -u USER -p apni_tokri < database/migrations/1.9.0_stage13_cms_foundation.sql
php scripts/test-cms-sanitizer-stage13.php
php scripts/test-cms-stage13-phase1.php
```

Adds `cms_page_versions`, CMS SEO/visibility columns, FAQ category `is_active`, FAQ fulltext/search index, and **draft** placeholder rows for legal slugs (footer-compatible: `terms`, `refund-policy`, etc.) — placeholders are **not published**.

**Stage 13 regression (Phases 1–9):**

```bash
php scripts/test-cms-sanitizer-stage13.php
php scripts/test-cms-stage13-phase1.php
php scripts/test-cms-stage13-phase2.php
php scripts/test-faq-stage13-phase3.php
php scripts/test-seo-stage13-phase4.php
php scripts/test-seo-redirects-stage13-phase5.php
php scripts/test-sitemap-stage13-phase6.php
php scripts/test-structured-data-stage13-phase7.php
php scripts/test-homepage-trust-stage13-phase8.php
php scripts/test-stage13-integration-phase9.php
```

Later phases (5–8) use existing tables (`seo_redirects`, `settings`, catalogue CMS columns); **no additional migrations** after 1.9.0 for Stage 13.

## Upgrade to 1.10.0-stage14-rbac-1 (Stage 14 Phase 1 — RBAC)

**Depends on:** 1.9.0-stage13-cms-1  
**Rollback:** `database/migrations/rollback/1.10.0_stage14_rbac_phase1_rollback.sql` (schema label only)

```bash
mysql -u USER -p apni_tokri < database/migrations/1.10.0_stage14_rbac_phase1.sql
php scripts/test-rbac-stage14-phase1.php
```

Idempotently seeds `admin_role_permissions` for system roles **order_manager**, **inventory_manager**, **support**, and **finance** (by slug). See `docs/rbac-permission-matrix.md`.

## Upgrade to 1.8.0-stage12-c3-1 (Stage 12 Phase C.3 Step 4 — webhook processing lease)

**Depends on:** 1.8.0-stage12-c2-1 (or any install with `payment_webhook_events`).  
**Rollback:** `database/migrations/rollback/1.8.0_stage12_c3_webhook_lease_rollback.sql`

```bash
mysql -u USER -p apni_tokri < database/migrations/1.8.0_stage12_c3_webhook_lease.sql
php scripts/test-trust-stage12-phase-c3.php
```

Adds `processing_started_at` and `worker_token` on `payment_webhook_events` for Cashfree lease fencing. Default lease TTL: 600 seconds (`payment.webhook_processing_lease_seconds` optional).

## Stage 12 Phase C.3 — Cashfree refund webhook hardening

Refund validation, merchant `order_id` for Cashfree refund API, official refund status mapping (API 2023-08-01).

Live Cashfree staging verification is still required before production sign-off (signed refund webhook end-to-end).

## Upgrade to 1.21.0-security-phase1 (Security remediation phase 1)

**Depends on:** 1.20.0-invoices  
**Rollback:** `database/migrations/rollback/1.21.0_security_remediation_phase1_rollback.sql`

```bash
mysql -u USER -p apni_tokri < database/migrations/1.21.0_security_remediation_phase1.sql
php scripts/test-security-remediation-phase1.php
```

Adds `admin_users.auth_epoch`, `admin_login_attempts`, `admin_password_reset_tokens`, `support_guest_ticket_attempts`.

## Upgrade to 1.22.0-startmessaging-sms (StartMessaging SMS settings)

**Depends on:** 1.21.0-security-phase1  
**Rollback:** `database/migrations/rollback/1.22.0_startmessaging_sms_rollback.sql`

```bash
mysql -u USER -p apni_tokri < database/migrations/1.22.0_startmessaging_sms.sql
php scripts/test-startmessaging-sms.php
```

No DDL — seeds `sms.startmessaging.variable_app_name` and `sms.startmessaging.variable_expiry` defaults. API keys, StartMessaging template IDs, and provider selection remain admin-configured (never in SQL).

## Upgrade to 1.42.0-zone-min-order (Zone-wise minimum order amount)

**Depends on:** 1.41.0 (any install with `delivery_zones`)  
**Rollback:** `database/migrations/rollback/1.42.0_delivery_zone_min_order_rollback.sql`

```bash
mysql -u USER -p apni_tokri < database/migrations/1.42.0_delivery_zone_min_order.sql
```

Adds nullable `delivery_zones.minimum_order_amount`. NULL (or a non-positive value) falls back to the existing Marketing tab global minimum order amount — existing areas keep NULL and are unchanged. Idempotent (safe to re-run).

## Upgrade to 1.47.0-raw-materials (Smart Pricing Engine Phase 1)

**Depends on:** 1.46.0 (any install with `admin_roles` / `admin_permissions` / `admin_users`)  
**Rollback:** `database/migrations/rollback/1.47.0_raw_materials_rollback.sql` (drops all raw material data)

```bash
mysql -u USER -p apni_tokri < database/migrations/1.47.0_raw_materials.sql
php scripts/run-in-disposable-db.php scripts/test-raw-materials.php
```

Adds `raw_materials` (name, unique normalized name key, unique code, purchase unit, current purchase rate, active flag, created/updated audit columns) and `raw_material_rates` (append-only rate history with acting admin). Seeds `pricing.manage` permission granted to `super_admin` and `inventory_manager` roles. Admin: **Catalogue → Pricing management → Raw materials**. Updating a purchase rate never changes product selling prices in Phase 1. Idempotent (safe to re-run).

Regenerate consolidated installer after schema bumps:

```bash
php scripts/build-apni-tokri-production-sql.php
php scripts/validate-apni-tokri-production-sql.php
```
## Upgrade to 1.48.0-pricing-cost-settings (Smart Pricing Engine Phase 2)

**Depends on:** 1.47.0 (raw materials)  
**Rollback:** `database/migrations/rollback/1.48.0_pricing_cost_settings_rollback.sql` (drops all Phase 2 pricing configuration)

```bash
mysql -u USER -p apni_tokri < database/migrations/1.48.0_pricing_cost_settings.sql
php scripts/run-in-disposable-db.php scripts/test-pricing-cost-settings.php
```

Adds `category_pricing_settings` and `product_pricing_settings` (NULL-able overrides for labour/cutting/washing/utilities/other charges + basis, wastage, packaging, margin — NULL inherits, explicit 0 is kept), `variant_cost_settings` (pack qty/unit, recipe multiplier, packaging/prep/other per variant, cascades with variants), `product_ingredients` (raw material mapping; `variant_scope` 0 = base recipe, a variant id = variant-specific row), `pricing_pack_defaults` (packaging charge per finished pack size), and seeded global defaults in `settings` (`pricing.cost.*`, `pricing.wastage_pct`, `pricing.packaging_charge`, `pricing.margin_pct`). Admin: **Catalogue → Pricing management → Cost settings / Margin settings**, plus a Pricing settings section on category edit and a Cost & pricing tab on product edit. Configuration only — no selling prices are written. Idempotent (safe to re-run).
## Upgrade to 1.49.0-price-review (Smart Pricing Engine Phase 4)

**Depends on:** 1.48.0 (pricing cost settings)  
**Rollback:** `database/migrations/rollback/1.49.0_price_review_rollback.sql` (drops review tables — destroys recorded price history)

```bash
mysql -u USER -p apni_tokri < database/migrations/1.49.0_price_review.sql
php scripts/run-in-disposable-db.php scripts/test-pricing-review.php
```

Adds `price_suggestions` (persistent review rows: price/cost snapshot at calculation time, input fingerprint, status pending/accepted/rejected/custom/applied/needs_recalculation/needs_configuration, custom price + reason, sale-resolution choice; cascades with products/variants), `price_history` (append-only structured selling price history, no FKs so rows survive catalogue deletion), and seeds the `pricing.publish` permission granted to `super_admin` and `inventory_manager`. Admin: **Catalogue → Pricing management → Review prices**, plus review actions on the product Cost & pricing tab. Idempotent (safe to re-run).

### 1.50.0 — `1.50.0_pricing_bulk_history.sql` (Phase 5)

Adds `raw_material_rates.source` + `import_id` (manual/CSV origin), `price_history.restored_from_history_id` (restoration self-reference), and `pricing_imports` (minimal CSV import log — individual rate changes stay in `raw_material_rates` and reference the import). Powers **Pricing management → Purchase rates** (daily bulk updates + CSV import/export) and **Pricing management → History** (selling prices with Restore Old Price, purchase rates, CSV imports). Idempotent (INFORMATION_SCHEMA-guarded ALTERs, safe to re-run). Rollback drops the import log and metadata columns — destructive to import/restoration origin data only; rate and price history rows survive.

## Meta tracking foundation

Apply [1.74.0](migrations/1.74.0_meta_tracking_foundation.sql) once to existing installations after the installed migration chain. The consolidated clean installer already contains its schema. Follow the [Phase 1 deployment and rollback instructions](../docs/meta-marketing/DEVELOPMENT_PROGRESS.md) before enabling either channel.

## Website attribution and conversion

Apply [1.75.0](migrations/1.75.0_website_conversion.sql) once to existing installations after 1.74.0. The consolidated clean installer includes the Phase 2 schema with collection disabled. Use the [Phase 2 deployment and retention guide](../docs/meta-marketing/PHASE_2_REPORT.md) before activation.

## Meta Marketing API synchronization

Apply [1.76.0](migrations/1.76.0_meta_marketing_sync.sql) to existing installations after 1.75.0. New installations use the updated consolidated schema. The migration adds Meta account metadata, entities, report coverage, insight observations and resumable worker state. It does not share credentials with CAPI. The [operational rollback](migrations/rollback/1.76.0_meta_marketing_sync_rollback.sql) disables synchronization and clears queued work while retaining published observations and credential storage. See the [Phase 3 report](../docs/meta-marketing/PHASE_3_REPORT.md) for deployment and the cPanel cron command.

## Marketing financial evidence

Apply [1.77.0](migrations/1.77.0_marketing_financial_evidence.sql) after the Meta synchronization schema when the deployment needs reconciled delivery or gateway expense reporting. Historical production costs use [1.73.0](migrations/1.73.0_order_item_cost_snapshots.sql). The consolidated installer includes both. See the [financial evidence contract](../docs/meta-marketing/FINANCIAL_DATA_CONTRACT.md#actual-expense-evidence) and [Phase 5 rollout](../docs/meta-marketing/PHASE_5_REPORT.md#production-verification).

## Marketing AI Foundation

Apply [1.78.0](migrations/1.78.0_marketing_ai_foundation.sql) after Phase 5 for the protected provider and workflow backend. See the [Phase 6 report](../docs/meta-marketing/PHASE_6_REPORT.md) for the optional CLI schedule and [operational rollback](migrations/rollback/1.78.0_marketing_ai_foundation_rollback.sql).

## Campaign investigation observation migration

[1.79.0](migrations/1.79.0_campaign_investigation_observations.sql) adds a nullable first-observed UTC value to Meta entities. Historical rows retain NULL. New observations support the optional new-campaign trigger. Apply only to an approved database after Phase 6. The [operational rollback](migrations/rollback/1.79.0_campaign_investigation_observations_rollback.sql) disables campaign-specific automation and cancels open investigation work while retaining evidence and previous results. Stop the AI worker first.
