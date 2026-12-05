# Product content consistency verification (5 Dec 2026)

**Scope:** Customer-facing copy only for PIDs 54, 56, 57; audit of remaining launch catalogue; image-generation catalogue CSV.  
**Not changed:** prices, stock, recipes, margins, variants, slugs, publication status, application code, UI. No deploy, commits, or pushes.

## Live data sources

| Source | Path / URL | When |
|--------|------------|------|
| Pre-correction bulk export | `storage/indore-audit-raw/live-catalogue-export-2026-12-05.xlsx` | 5 Dec 2026 (admin) |
| Post-correction bulk export | `storage/indore-audit-raw/live-catalogue-export-2026-12-05-post-content.xlsx` + `.json` | After content saves |
| Save log | `storage/indore-audit-raw/content-consistency-log-2026-12-05-163953.jsonl` | `save_general`, `save_attributes`, `save_seo` → true for 54, 56, 57 |
| Storefront check | `https://veggietokri.com/product/bhindi-masala-kit`, `.../bharwa-shimla-mirch-kit` | 5 Dec 2026 |

**Owner confirmation (5 Dec 2026):** Physical packs for 54 / 56 / 57 match the task spec (veg-only MKK; bhindi-only BMK; capsicum + potato + onion BSK, not pre-stuffed). Costing recipes were not used as pack proof.

---

## PID 54 — Masala Khichdi Kit (`draft`, storefront 404)

| Field | Before (live export) | After (live export + admin copy) |
|-------|----------------------|----------------------------------|
| Short description | Rice, moong dal and vegetables… rice and dal in a separate dry pouch | Vegetable prep kit — potato, green peas, carrot and onion only |
| Long description | Implied rice/dal pouch in pack | Vegetables only; rice, moong dal, spices, oil, salt **not included** |
| Ingredients attribute | Misaligned with veg-only pack | Potato, green peas, carrot, onion (material names in export) |
| Preparation | — | Add rice, moong dal and spices at home |
| SEO meta description | (empty in export) | Set via admin: rice/dal/spices not included |

---

## PID 56 — Bhindi Masala Kit (`published`)

| Field | Before | After |
|-------|--------|-------|
| Short description | Okra with onion, tomato and coriander… | Fresh bhindi only — cleaned, chopped, dry after wash |
| Long description | Listed aromatics as in-pack | Bhindi only; onion, tomato, chilli, coriander, oil, masala **not included** |
| Ingredients attribute | Bhindi + implied extras in copy | **Bhindi (okra) only** |
| Preparation | — | Cook with own onion, tomato, spices, oil |
| SEO / OG | Claimed onion/tomato/coriander | Live: meta + OG match bhindi-only / not-included list |

---

## PID 57 — Bharwa Shimla Mirch Kit (`published`)

| Field | Before | After |
|-------|--------|-------|
| Short description | Homemade stuffed capsicum with prepared stuffing vegetables | Hollowed capsicum + potato/onion stuffing veg; **not pre-stuffed** |
| Long description | Vague stuffing | Hollowed capsicum separate from potato/onion; chilli/coriander/ginger/masala/oil **not included** |
| Ingredients attribute | Six-item “Main Ingredients” style in older snapshots | **Green capsicum, potato, onion** |
| Preparation | — | Stuff at home; cook with own masala |
| SEO / OG | — | Live: not pre-stuffed; capsicum + potato/onion |

---

## Remaining 43 products (report only — no edits)

Audit file: `docs/PRODUCT_CONTENT_AUDIT_REMAINING_2026-12-05.csv`

**17 of 43** flagged for follow-up (owner confirmation before any copy change):

| PID | Name | Flags (summary) |
|-----|------|-----------------|
| 2, 3, 4, 5, 12–18 | Singles / salad / sambhar mix | Body lists ingredients but no **Ingredients** attribute |
| 7, 18 | Fried rice mix, Sambhar mix | Same |
| 8, 11 | Pav bhaji, Daily sabzi | Placeholder-style ingredient wording in attribute |
| 9, 10, 20 | Poha topping, Upma mix, Dal tadka | Draft/published + missing attribute and/or placeholders |

No additional mismatches were auto-corrected.

---

## Image generation catalogue

**Regenerated:** `docs/VEGGIE_TOKRI_IMAGE_GENERATION_CATALOGUE.csv` (46 product rows, 5 Dec 2026)

- **Data:** `live-catalogue-export-2026-12-05-post-content.json` (fallback: older `catalogue-sheets-post-launch-config.json`).
- **Generator:** `storage/indore-audit-raw/generate_image_generation_catalogue.php`
- **Pack photography:** Every row’s “Recommended image appearance” includes the approved **Veggie Tokri transparent tub + green label** brief (reference: live homepage pack shots — e.g. chopped onion/tomato; same system for diced pumpkin/kaddu hero when used).
- **Proportions column:** Operational recipe baseline for visual weighting only; not asserted as customer pack contents.

---

## Summary

| Item | Status |
|------|--------|
| Live production verified (Dec 2026 exports + published PDPs) | Done |
| Owner-confirmed pack copy published for 54, 56, 57 | Done |
| Cross-field alignment (description, attributes, preparation, SEO) | Done for 54, 56, 57 |
| Audit of other launch products | 17 flagged, unchanged pending owner |
| Image CSV regenerated with packaging style | Done |