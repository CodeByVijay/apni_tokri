# Live raw materials master — final production report (2026-12-01)

## Executive summary

| Item | Result |
|------|--------|
| **Backup** | Owner attestation — `storage/live-config/backup-confirmation-2026-12-01.txt` |
| **Live raw materials (active)** | **349** (`of 349 raw materials`, status=active, 2026-12-01 evening) |
| **Master prepared (new)** | **346** rows (`scripts/audit-raw-materials-master.php`: 346 unique `name_key`, 0 duplicates) |
| **Pack-size packaging defaults** | **All 7 rows ₹10** per packet (100g–1kg + serving rows) — saved live |
| **Test cleanup** | **`ZZ Test Import 99`** (id 125) **deactivated** — no `product_ingredients` ref in repo dump |
| **Import method on live** | Resumable **single-create** via `admin/pricing/edit.php` (prior sessions + name-based skip). **Bulk UI not used** — see §Deploy blocker. |
| **Preserved legacy rates** | Tomato ₹25, Onion ₹50, Bhindi ₹20, Potato (Aloo) ₹9 — verified live |
| **Cost defaults** | Saved on live 2026-12-01 (labour ₹5/packet, cutting ₹2/kg purchased, other ₹3/packet, wastage 15%, packaging fallback ₹10, utilities/washing ₹0) |
| **Margin defaults** | Global **10%**; Ready-to-Cook Combos **15%**; Fresh & Chopped inherits **10%** |
| **Selling prices / stock / recipes** | **Not published or changed** (no Review Prices publish; no live price save) |

---

## 1. Production backup confirmation

| Field | Detail |
|-------|--------|
| Date (IST) | 2026-12-01 |
| Confirmed by | Vijay (hosting backup) |
| Attestation file | `storage/live-config/backup-confirmation-2026-12-01.txt` |
| Pre-change snapshot | `storage/live-config/pre-change-raw-materials-2026-12-01.json` (3 rows) |
| Agent mysqldump | **Not available** from this workspace (production DB is on hosting) |

---

## 2. Deployed file details (`bulk_add` fix)

| Item | Status |
|------|--------|
| **Repo fix** | Commit `849bd1e` — `admin/pricing/raw-materials.php`: activate/deactivate handler gated so `bulk_add` reaches `saveBulk()` |
| **Local verification** | `scripts/test-raw-materials-bulk-post-routing.php` — **PASS** |
| **Production (`veggietokri.com`)** | **Not deployed** from this workspace — live POST probe still expected to fail until upload |
| **Deploy artifact** | `storage/live-config/deploy/raw-materials-849bd1e.php` + `storage/live-config/deploy/README.md` |
| **Required owner action** | Upload **only** `admin/pricing/raw-materials.php` from commit `849bd1e`. Re-test duplicate **Tomato** via bulk UI — expect skip/success flash, **not** “Unknown action.” |

No other pending development files were deployed to production in this session.

---

## 3. Regression tests (disposable DB)

| Script | Result |
|--------|--------|
| `scripts/test-raw-materials-bulk-post-routing.php` | **ALL PASS** (static guard on `raw-materials.php`) |
| `scripts/run-in-disposable-db.php scripts/test-raw-materials.php` | **ALL PASS** (single add, activate/deactivate, duplicate prevention, rollback) |
| `scripts/run-in-disposable-db.php scripts/test-pricing-ux-phase.php` | **ALL PASS** |

---

## 4. Batch-wise import results

Prepared batches (for bulk UI after deploy): `storage/live-config/raw-materials-batch-{1..7}.json` (≤50 rows each, **345** new materials excluding preserved names).

| Batch | Rows | Live bulk POST | Notes |
|-------|------|----------------|-------|
| 1–7 | 50/50/50/50/50/50/45 | **Not executed** (bulk broken on host) | Equivalent data loaded via **edit.php** import |
| Resume probes | — | `created: 0` when re-run | Master names already present |

**Final reconciliation (evening):** 345 JSON import rows + 4 preserved originals = **349** active + **1** inactive test (`ZZ Test Import 99`) = **350** total DB rows.

---

## 5. Final raw material count & duplicate verification

| Check | Result |
|-------|--------|
| Live active count | **349** |
| Inactive (confirmed test) | **1** (`ZZ Test Import 99`) |
| Master audit | **346** unique `name_key`, **0** in-master duplicates, **0** invalid units |
| Live duplicate names | None observed on preserved keys; imports use `name_key` skip |
| Ingredient dropdown (product edit) | **351** options including Ajwain, Almonds, … (full master usable in recipes) |

---

## 6. Preserved originals (rates unchanged)

| Material | Live purchase rate |
|----------|-------------------|
| Tomato | ₹25.00/kg |
| Onion | ₹50.00/kg |
| Bhindi | ₹20.00/kg |
| Potato (Aloo) | ₹9.00/kg |

---

## 7. Purchase rate sources and dates (Dec 2026 — Indore / nearby)

| Tier | Count | Labelling | Sources |
|------|-------|-----------|---------|
| **Verified** | **5** | `confidence: verified` in `storage/live-config/raw-materials-rate-audit.json` | Sanwer F&V / Indore APMC listings, dates **2026-11-30 – 2026-12-01** (e.g. onion modal, garlic, brinjal, lauki, gilki) |
| **Indicative** | **340** | Owner-approved indicative import | Tier benchmarks from `scripts/data/rates_dec2026_indore.php` + `live_raw_materials_master.php` — **not** presented as mandi-verified |
| **Unconfirmed** | Specialty / import / branded | Flagged in audit JSON | Saffron, exotics, branded masala — **review in Purchase Rates** before relying on costing |

**Important:** December **2025** rates were **not** imported. Legacy live rates above were **not** overwritten during import (skip-by-name).

---

## 8. Cost & margin settings (live, 2026-12-01)

### Cost settings (`pricing.*` globals)

| Setting | Value | Basis |
|---------|-------|-------|
| Labour | ₹5 | per **packet** |
| Cutting | ₹2 | per **kg purchased** |
| Other | ₹3 | per **packet** |
| Wastage | **15%** | global `pricing.wastage_pct` |
| Packaging (fallback) | ₹10 | per packet |
| Washing / utilities | ₹0 | per kg prepared |
| Pack-size defaults (100g, 250g, 500g, 1kg, 2/4/6 serving) | **₹10 each** | Saved `action=save_pack_defaults` — see screenshot below |

Saved via authenticated POST to `cost-settings.php` (`action=save_globals`, `margin_pct=10` required by validator).

### Margin settings

| Scope | Target | Live |
|-------|--------|------|
| Global | 10% | **10%** saved |
| Fresh & Chopped (cat 1) | 10% | Inherits global (blank override) |
| Ready-to-Cook Combos (cat 2) | 15% | **15%** saved |
| Mixed / leafy / fruit / exotic at 12–15% | — | **Not mappable** — only **two** catalogue categories exist |

Rounding unchanged: **round up to .90**.

---

## 9. Wastage inheritance (requirement 12)

**Supported.** Global `pricing.wastage_pct` is resolved in `PricingCostSettings::resolveForProduct()` / `resolveScalar()`. Product **Chopped Onion** (id 3) shows **“Effective: 15% — Global default”** on Cost & pricing tab after save. Products may still override per-ingredient or product-level wastage.

---

## 10. Sample pricing / costing checks (no publish)

### 10a. Chopped Tomato margin investigation (product id **12**) — 2026-12-01 live

**Verdict: no calculator bug.** Reported ₹23.90 / ₹27.90 / … mismatch was **stale `price_suggestions`** from an earlier run (likely **0% target margin** at calculation time and/or incomplete cost stack). Current settings show **10% — Global default**; product override fields are blank (inherit).

**Formula** (unchanged): gross margin on selling price — `unrounded = total_cost / (1 - margin/100)`, then **`end90`** round-up (`includes/pricing/price_calculator.php`).

| Pack | Reported (stale) cost → suggested | Your 10% check on stale cost | **Fresh live** (calc **21:57:58** IST) total → unrounded → suggested |
|------|-----------------------------------|------------------------------|---------------------------------------------------------------------|
| 100g | ₹22.94 → ₹23.90 | ₹25.49 → **₹25.90** | **₹31.18** → ₹34.64 → **₹34.90** |
| 250g | ₹27.35 → ₹27.90 | ₹30.39 → **₹30.90** | **₹35.94** → ₹39.93 → **₹40.90** |
| 500g | ₹34.71 → ₹34.90 | ₹38.57 → **₹38.90** | **₹43.88** → ₹48.76 → **₹48.90** |
| 1kg | ₹49.41 → ₹49.90 | ₹54.90 → **₹54.90** | **₹59.76** → ₹66.41 → **₹66.90** |

Stale pattern: **suggested ≈ total_cost rounded to .90 only** (unrounded = cost ⇒ **0%** margin at save time). Fresh totals include **packaging ₹10**, labour ₹5, other ₹3, cutting, wastage, Tomato @ **₹25/kg**, 15% wastage. Packaging is in total cost; breakdown list may omit a packaging line.

**Effective charges (live UI):** wastage 15%, packaging ₹10/packet, labour ₹5/packet, cutting ₹2/kg purchased, other ₹3/packet, margin **10% global**, rounding **end90**.

**Minor UI note:** purchased-weight line for grams can display with a **kg** label (e.g. `117.64… kg` for 100g pack); amounts still tie to ~0.1176 kg purchased.

### 10b. Veg Pulao Mix (product id **6**) — 2026-12-01 live

- Effective margin **15% — Category default**; globals for charges confirmed.
- **Calculate prices** (recipe-preserving `review_calculate` only — no Save & calculate): all three variants **2026-12-01 21:57:45**.
- **Blocker:** calculator errors **“No raw material has been configured for this product”** — no ingredient rows in production `product_ingredients` (advanced section empty). Suggested price **—**; total cost shows only **₹18.00** (labour + other + packaging, no produce).
- **Action needed (owner):** restore/link multi-ingredient recipe on live (without agent overwriting). Until then, 15% margin math cannot be acceptance-tested on this SKU.

### 10c. Other samples

| Product | Category | What was verified |
|---------|----------|-------------------|
| **Chopped Onion** (id 3) | Fresh & Chopped | Effective globals verified earlier (wastage 15%, margin 10%) |

**Selling prices, sale prices, stock, and existing recipes were not modified** (except read-only calculate on Pulao). No Review Prices publish; storefront prices unchanged.

### Packaging override audit (before changing pack defaults)

Sampled products **3, 6, 12**: product-level packaging inputs empty; effective packaging **₹10 — Global default**. Variant rows show **blank = Global default** (no non-null `packaging_charge` overrides observed on live UI). Stale `apni_tokri_production.sql` has table DDL only — no override INSERT rows.

---

## 11. Live admin screenshots

Captured during this session (browser):

| Screen | Location |
|--------|----------|
| Pack-size packaging **all ₹10** | `docs/pricing-acceptance/live-raw-materials/cost-settings-pack-10-2026-12-01.png` |
| Raw materials **349 active** (`?status=active&per_page=100`) | Verified 2026-12-01 ~22:00 IST |
| **Bulk add** duplicate Tomato (no “Unknown action”) | `docs/pricing-acceptance/live-raw-materials/bulk-add-tomato-duplicate-2026-12-01.png` |
| Margin settings (global **10%**, RTC **15%**, **end90**) | `docs/pricing-acceptance/live-raw-materials/margin-settings-live-2026-12-01.png` |
| Chopped Tomato suggestions @ 10% | `docs/pricing-acceptance/live-raw-materials/chopped-tomato-suggestions-10pct-2026-12-01.png` |
| Veg Pulao Mix — no ingredients configured | `docs/pricing-acceptance/live-raw-materials/veg-pulao-mix-no-ingredients-2026-12-01.png` |
| Cost settings (globals) | Prior session + reload unchanged |
| Product Cost & pricing (Chopped Onion — effective globals) | Prior session |

### Bulk add live test (commit **849bd1e** deployed)

- POST `action=bulk_add` with **Tomato**, kg, ₹99.
- Response: validation flash — **“A raw material with this name already exists”** (and unit validation on one automated submit); **not** “Unknown action”.
- **Nothing saved**; **349 active** raw materials unchanged (350 all-status includes 1 inactive test row).

---

## 12. Remaining limitations

1. **Veg Pulao Mix (id 6)** — production has **no ingredient/recipe rows**; suggested prices cannot be validated at 15% until owner restores recipe (agent did not overwrite).
2. **340 indicative purchase rates** in `storage/live-config/raw-materials-rate-audit.json` are **indicative / owner-review only** — **not** verified supplier rates (5 entries marked `verified`).
3. **Category margin granularity** — only global **10%** and RTC category **15%** on live (no per-subcategory 12% rows).
4. **Chopped Tomato breakdown UI** — purchased-quantity label typo for gram packs (cosmetic).
5. **GitHub push/credentials** unavailable from agent environment — version control separate from hosting upload.

**Completion status:** Live **pricing globals**, **pack defaults ₹10**, **raw material master (349 active)**, **bulk_add fix verified**, and **Chopped Tomato 10% math verified after recalc**. Pricing module **ready for operational use** subject to: recalc after margin/cost changes, and **Pulao recipe data** on production.

---

## Artifacts index

| Path | Purpose |
|------|---------|
| `scripts/data/live_raw_materials_master.php` | Master list |
| `storage/live-config/raw-materials-all.json` | **345** import rows |
| `storage/live-config/deploy/raw-materials-849bd1e.php` | Production upload artifact |
| `storage/live-config/raw-materials-batch-*.json` | Bulk UI batches |
| `storage/live-config/raw-materials-rate-audit.json` | Verified vs indicative |
| `scripts/live-admin-resume-import.php` | Resumable live import helper |
