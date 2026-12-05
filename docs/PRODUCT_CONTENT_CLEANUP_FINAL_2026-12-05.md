# Product content cleanup — 46 finalized products (5 Dec 2026)

## Summary

| Item | Status |
|------|--------|
| All **46** finalized catalogue products updated on **live production** | Done |
| **17** previously flagged audit rows | Resolved |
| Post-save verification (`verify_customer_content_all.php`) | **0 issues** |
| `docs/VEGGIE_TOKRI_IMAGE_GENERATION_CATALOGUE.csv` | Regenerated (46 rows) |
| Recipes, prices, stock, variants, slugs, status, app/UI | **Not changed** |

**Logs / exports**

- Content saves: `storage/indore-audit-raw/content-cleanup-all-log-2026-12-05-164332.jsonl` (+ attr-only pass `…-165118.jsonl`)
- Material display names: `storage/indore-audit-raw/customer-material-names-log-2026-12-05-164930.jsonl`
- Live snapshot: `storage/indore-audit-raw/live-catalogue-export-final-content.json`
- Verification CSV: `docs/PRODUCT_CONTENT_CLEANUP_VERIFICATION_2026-12-05.csv`

## What changed (customer-facing only)

- **Ingredients attributes** added or aligned for all singles and kits (grocery wording, cut style where relevant).
- **Placeholders removed** (e.g. “Preserve the existing approved…”, “subject to final approved recipe”, internal food-safety / validation lines).
- **Brand**: “Apni Tokri” → “Veggie Tokri” where present.
- **Internal material names** on storefront sync updated via production raw-material **display names** (e.g. potato, cauliflower, **Fresh shelled green peas** on RTC packs using peas material **#351**).
- **Allergens**: placeholder “Cross-contact…” removed from attribute set (no invented allergen claims).
- **Shelf life**: provisional technical wording simplified to “Keep refrigerated; use soon after delivery” where applicable; confirmed shelf-life strings preserved.
- **SEO**: meta title/description set or refreshed per product; published PDPs checked for kits **8**, **56**.

## Previously flagged products (17) — outcome

| PIDs | Fix |
|------|-----|
| 2–5, 12–16, 7, 17, 18 | Ingredients attribute + body sync |
| 8–11, 20 | Placeholders replaced with recipe-based ingredient lists + not-included lines |
| (54–57 done earlier) | Owner-confirmed pack copy retained |

## Unresolved / owner-awareness (not guessed)

1. **PID 20 — Dal Tadka Preparation Kit**  
   Saved production recipe (costing) is **tomato, onion, garlic, ginger** only. Older copy mentioned **green chilli**; customer content now **matches the saved recipe**. If packs physically include chilli, recipe/costing must be updated separately before copy can claim it.

2. **Shelled peas — two raw materials on production**  
   - **#351** (`GREEN-PEAS-WITH-PODS-WHOLE`): used on RTC storefront ingredient sync → renamed **Fresh shelled green peas**.  
   - **#23** (`GREEN-PEAS-MATAR`): kept as **Green peas (shelled, costing)** for internal costing UI after name-key collision.  
   Operational purchase/peas-pod vs shelled accounting is unchanged; only display names were adjusted.

## Tooling (local repo, not deployed)

- `storage/indore-audit-raw/customer_facing_content_specs.php` — copy rules from finalized recipes
- `storage/indore-audit-raw/launch_production_content_cleanup_all.php` — production save (optional `VT_ATTR_ONLY=1`)
- `storage/indore-audit-raw/launch_production_customer_material_names.php` — raw material display names by code
- `storage/indore-audit-raw/verify_customer_content_all.php` — post-export QA

No git commits, pushes, or application deployments were made.