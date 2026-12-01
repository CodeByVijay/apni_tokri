# Live catalogue — cost override audit (2026-12-01)

**Environment:** https://veggietokri.com (authenticated admin session)  
**Standard costing (shop defaults verified on Cost settings):**

| Setting | Live value |
|---------|------------|
| Wastage | 15% |
| Global packaging fallback | ₹10/packet |
| Pack-size packaging | ₹10 each (100g–1kg rows) |
| Labour | ₹5/packet |
| Cutting | ₹2/kg purchased |
| Other | ₹3/packet |
| Washing / utilities | ₹0 |

Margins: **10%** global · **15%** Ready-to-Cook category (per Margin settings).

---

## Executive summary

| Metric | Count |
|--------|------:|
| Products scanned (catalogue edit URLs) | 59 |
| Products with **variant** prep/other/packaging overrides | **1** (Chopped Tomato, id **12**) |
| Product-level charge overrides (labour, packaging, etc.) | **0** |
| Category overrides conflicting with standard | **0** detected via product edit HTML scrape |

**Root cause of Chopped Tomato ₹31.18 vs ₹21.18:** legacy **variant** rows, not double global packaging:

- `prep_charge` = **₹5** (standard: inherit **₹0**)
- `other_charge` = **₹5** (standard: inherit **₹0**; global “other” **₹3** is separate)
- `packaging_charge` = **₹10** (**redundant** — same as pack-size default; safe to clear to inherit `pack_default`)

**+₹10** = prep ₹5 + variant other ₹5. Global labour ₹5 and global other ₹3 are **not** duplicated.

---

## Product / variant conflict list (live)

### Chopped Tomato — product **12**

| Variant id | Variant (pack) | Override field | Stored value | Verdict |
|-----------:|----------------|----------------|-------------:|---------|
| 33 | 100g | prep_charge | ₹5.00 | **Redundant** → clear (inherit ₹0) |
| 33 | 100g | other_charge | ₹5.00 | **Redundant** → clear (use global ₹3 only) |
| 33 | 100g | packaging_charge | ₹10.00 | **Redundant** → clear (inherit pack default ₹10) |
| 34 | 250g | prep_charge | ₹5.00 | Redundant |
| 34 | 250g | other_charge | ₹5.00 | Redundant |
| 34 | 250g | packaging_charge | ₹10.00 | Redundant |
| 35 | 500g | prep_charge | ₹5.00 | Redundant |
| 35 | 500g | other_charge | ₹5.00 | Redundant |
| 35 | 500g | packaging_charge | ₹10.00 | Redundant |
| 36 | 1kg | prep_charge | ₹5.00 | Redundant |
| 36 | 1kg | other_charge | ₹5.00 | Redundant |
| 36 | 1kg | packaging_charge | ₹10.00 | Redundant |

**Product-level overrides:** none (all charges show “Effective: … — Global default”).

**Intentional product-specific charges:** none identified on this SKU.

---

## Other configured products

Automated scrape of all **59** product edit pages: **no other product** had non-empty `vcost[*][prep_charge|other_charge|packaging_charge]` input values.

Sampled SKUs with costing panels but **blank** variant charges (inherit only): Chopped Onion (3), Veg Pulao Mix (6), Cut Lauki (1), Pav Bhaji (8), etc.

**Veg Pulao Mix (6):** ingredient/recipe empty on live — costing incomplete; **do not** clear or recalc recipe (per owner instruction).

---

## Before cost (Chopped Tomato, calc 2026-12-01 21:57:58)

| Pack | Total cost (stored) | Notes |
|------|--------------------:|-------|
| 100g | ₹31.18 | Includes variant prep + other |
| 250g | ₹35.94 | +₹10 vs ₹25.94 expected stack |
| 500g | ₹43.88 | +₹10 |
| 1kg | ₹59.76 | +₹10 |

**After clearing redundant variant overrides + Save & calculate prices (applied on live 2026-12-01 22:18 IST):**

| Pack | Expected total | Expected suggested @ 10% + end90 |
|------|---------------:|----------------------------------:|
| 100g | ₹21.18 | ₹23.90 |
| 250g | ₹25.94 | ₹28.90 |
| 500g | ₹33.88 | ₹37.90 |
| 1kg | ₹49.76 | ₹55.90 |

Reconcile 100g: raw ₹2.94 + labour ₹5 + cutting ₹0.24 + global other ₹3 + packaging ₹10 = **₹21.18**.

---

## Approved cleanup procedure (no recipe / selling price / stock changes)

**Product 12 only** (unless owner extends to more SKUs):

1. **Products → Chopped Tomato → Cost & pricing**
2. Check **Show advanced ingredient & charge overrides**
3. Pack sizes table: for **each** variant, clear **Packaging ₹**, **Prep ₹**, **Other ₹** (leave blank so labels show pack default / global inheritance)
4. **Save & calculate prices** (not Save product for unrelated fields)
5. Re-open **Breakdown** — confirm no “Prep charge (variant)” / “Other charge (variant)” lines; total **₹21.18** on 100g
6. Re-accept suggestions if needed; **do not Save prices** until owner wants storefront updates

**CLI (on server DB, after approval):**

```bash
PRICING_OVERRIDE_APPLY=1 php8.3 scripts/audit-pricing-overrides.php --apply-approved
```

(Only clears fields flagged `redundant_legacy_*` in the audit script; deploy script + run on production host.)

**Read-only admin report (after deploy):** `/admin/pricing/audit-overrides.php`

---

## Stale suggestions

After override cleanup, run **Save & calculate prices** per product (or central **Calculate prices**). Fingerprints on `price_suggestions` will refresh; reviewed rows may become **Needs recalculation** until recalc — by design.

**Do not** publish selling prices as part of this cleanup unless separately approved.

---

## Screenshots

| File | Description |
|------|-------------|
| `live-audit/chopped-tomato-vcost-before-2026-12-01.png` | Advanced pack table: packaging 10, prep 5, other 5 (before cleanup) |
| `live-audit/chopped-tomato-pack-overrides-after-2026-12-01.png` | Pack table: blank packaging/prep/other (inherit ₹10 / ₹0 / ₹0) |
| `live-audit/chopped-tomato-review-after-2026-12-01.png` | Price review + 100g breakdown (no variant prep/other lines) |

---

## Tooling added in repo (not on live until deploy)

- `scripts/audit-pricing-overrides.php` — full catalogue JSON report
- `admin/pricing/audit-overrides.php` — read-only admin table
- Calculator packaging double-count **warning removed** (per owner request)