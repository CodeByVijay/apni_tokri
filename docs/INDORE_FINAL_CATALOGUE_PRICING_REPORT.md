# Final catalogue pricing & profitability

Generated: 2026-12-05 (production)

## Scope

| Bucket | Variants | Reference |
|--------|----------|-----------|
| Launch matrix (unchanged) | **78** | `docs/INDORE_LAUNCH_PUBLISHED_PRICING.csv` |
| Prior legacy / non-matrix | **30** | `docs/INDORE_CATALOGUE_REMAINING_PRICING_REPORT.csv` |
| **New this session** (PIDs 7, 17, 18, 57) | **12** | Rows in `docs/INDORE_FINAL_CATALOGUE_PRICING_REPORT.csv` |
| **108 locked** prior finalized | Verified **0 drift** after SGP restore |

**Consolidated non-matrix + new RTC rows:** `docs/INDORE_FINAL_CATALOGUE_PRICING_REPORT.csv` (**42** data rows)

Backups: `storage/indore-audit-raw/pre-four-catalogue-backup-2026-12-05.xlsx`, `post-four-catalogue-export-2026-12-05.xlsx`

## Four products — owner-approved recipes

| PID | Product | Margin | Composition (net weight %) |
|-----|---------|--------|----------------------------|
| 7 | Fried Rice & Noodles Veg Mix | 35% | Carrot 25, cabbage 25, French beans 20, capsicum 20, spring onion 10 |
| 17 | Fresh Salad Mix | **30%** | Cucumber 40, carrot 25, beetroot 15, tomato 20 |
| 18 | Sambhar Vegetable Mix | 35% | Lauki 20, pumpkin 20, drumstick 15, brinjal 15, carrot 15, tomato 15 |
| 57 | Bharwa Shimla Mirch Kit | 35% | Capsicum 60, potato 30, onion 10 |

All packs scaled by variant net weight; Smart Pricing + end-59 rounding; regular price set equal to list (no fake compare-at).

**Purchase rates:** All linked materials have active production purchase rates (no missing-rate blockers). French beans uses protected production rate ₹85/kg.

**PID 57 note:** Legacy PDP text listed coriander/chilli; owner-approved recipe is three vegetables only — attributes/description updated and `ingredients_legacy_confirm` applied for costing.

## Published prices (new / updated)

### PID 7 — Fried Rice Veg Mix

| Pack | Cost | Was (eff.) | Now |
|------|------|------------|-----|
| 100g | ₹11.28 | ₹23 | **₹19** |
| 200g | ₹20.57 | ₹32 | **₹35** |
| 400g | ₹33.13 | ₹51 | **₹55** |

### PID 17 — Salad Mix

| Pack | Cost | Was | Now |
|------|------|-----|-----|
| 200g | ₹13.29 | ₹45 | **₹19** |
| 400g | ₹18.59 | ₹82 | **₹29** |
| 500g | ₹21.23 | ₹99 | **₹35** |

### PID 18 — Sambhar Mix

| Pack | Cost | Was | Now |
|------|------|-----|-----|
| 250g | ₹12.09 | ₹36 | **₹19** |
| 500g | ₹20.17 | ₹63 | **₹35** |
| 1kg | ₹35.34 | ₹119 | **₹55** |

### PID 57 — Bharwa Shimla Mirch

| Pack | Cost | Was | Now |
|------|------|-----|-----|
| 2-serving (300g) | ₹15.96 | ₹59 | **₹25** |
| 4-serving (600g) | ₹23.92 | ₹109 | **₹39** |
| 6-serving (900g) | ₹31.87 | ₹189 | **₹55** |

## Chole (19) & Paneer Bhurji veg (21)

- **Prices unchanged** (part of prior 30 locked rows).
- Product copy updated on production: **vegetable-only preparation kits**; chickpeas / paneer / spices / oil explicitly **not included** (verified on Chole PDP).

## Attributes & SEO

- Six standard attributes + customer-facing **Ingredients** on PIDs 7, 17, 18, 57.
- SEO meta title/description set; **robots index** enabled where it was missing.

## Correction during verification

Fresh Shelled Green Peas (PID 16) four variants had drifted on export (stale sale/compare-at). Restored to locked values: **250g ₹45**, **500g ₹82**, **1kg ₹155**, **2kg ₹299**.

## Policies unchanged

Stock, publication status, global pricing settings, coupons/offers, images — not modified.