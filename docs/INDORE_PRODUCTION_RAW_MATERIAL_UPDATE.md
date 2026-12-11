# Production raw material rate update — owner approved

**Date (IST):** 5 December 2026  
**Environment:** https://veggietokri.com production admin (Smart Pricing → Purchase Rates)  
**Method:** Full-rate CSV **export** (pre-change reference) → CSV **import** with only `new_rate` filled for approved codes → preview → **confirm import**.  
**Scope:** Purchase rates only — no selling prices, recipes, labour, packaging, margins, stock, or product status changed.

## Summary

| Metric | Value |
|--------|------:|
| Owner-approved materials | **21** |
| **Successfully updated** on production | **20** |
| **Skipped** (identity / grade) | **1** |
| Other raw materials touched | **0** |

## Update results

| Material | Material ID | Previous rate (₹) | Updated rate (₹) | Unit | Verification status |
|----------|------------:|------------------:|-----------------:|------|---------------------|
| Onion | 3 | 50.00 | **60.00** | kg | VERIFIED (post-import production export) |
| Potato (Aloo) | 4 | 9.00 | **30.00** | kg | VERIFIED |
| Tomato | 2 | 25.00 | **35.00** | kg | VERIFIED |
| Orange Carrot | 22 | 32.00 | **40.00** | kg | VERIFIED — mapped to owner “Carrot” (not Red Carrot) |
| Beetroot (Chukandar) | 58 | 30.00 | **40.00** | kg | VERIFIED — not Beetroot Leaves |
| Green Chilli (Hari Mirch) | 9 | 45.00 | **70.00** | kg | VERIFIED |
| French Beans | 24 | 45.00 | **85.00** | kg | VERIFIED |
| Ginger (Adrak) | 11 | 140.00 | **155.00** | kg | VERIFIED |
| Garlic (Lahsun) | 12 | 40.00 | **200.00** | kg | VERIFIED — fresh garlic material, not Garlic Paste |
| Bhindi | 1 | 20.00 | **55.00** | kg | VERIFIED |
| Green Capsicum | 37 | 55.00 | **60.00** | kg | VERIFIED — mapped to owner “Capsicum” (not Red/Yellow) |
| Cauliflower (Phool Gobhi) | 18 | 38.00 | **35.00** | kg | VERIFIED |
| Cabbage (Patta Gobhi) | 19 | 22.00 | **25.00** | kg | VERIFIED |
| Bottle Gourd (Lauki) | 32 | 22.00 | **40.00** | kg | VERIFIED — mapped to owner “Lauki” (not Ash Gourd / Petha) |
| Brinjal (Baingan) | 15 | 35.00 | **40.00** | kg | VERIFIED |
| Bitter Gourd (Karela) | 35 | 40.00 | **55.00** | kg | VERIFIED |
| Pumpkin (Kaddu) | 47 | 20.00 | **25.00** | kg | VERIFIED |
| Spinach (Palak) | 51 | 32.00 | **40.00** | kg | VERIFIED |
| Fenugreek Leaves (Methi) | 57 | 32.00 | **50.00** | kg | VERIFIED |
| Coriander Leaves (Dhaniya) | 60 | 120.00 | **75.00** | kg | VERIFIED |

### Skipped / unmatched

| Owner material | Approved ₹/kg | Action |
|----------------|--------------:|--------|
| **Green Peas (with pods)** | 50 | **SKIPPED** — production master has only `GREEN-PEAS-MATAR` “Green Peas (Matar)” at **₹62/kg** (shelled pea material). No separate “peas with pods” SKU. Owner should add or rename a material after grade confirmation — **do not** apply pod rate to shelled peas. |

## Identity mapping notes (no duplicate materials created)

- **Carrot** → `ORANGE-CARROT` (Grated Carrot product line; `RED-CARROT` left unchanged at ₹35/kg).  
- **Capsicum** → `GREEN-CAPSICUM` (Chopped Capsicum; other bell pepper materials unchanged).  
- **Lauki** → `BOTTLE-GOURD-LAUKI` (`ASH-GOURD-PETHA` unchanged at ₹18/kg).  
- **Garlic / ginger** → fresh `GARLIC-LAHSUN` / `GINGER-ADRAK` only (pastes unchanged).

All updated lines use purchase unit **kg** with ₹/kg stored as the rate for one kg (no unit conversion required).

## Backup / audit files

| File | Purpose |
|------|---------|
| `storage/indore-audit-raw/purchase-rates-backup-2026-12-05_pre-update-production-export.csv` | Full **349**-row export snapshot from audit (matches live pre-update) |
| `storage/indore-audit-raw/purchase-rates-import-approved-2026-12-05.csv` | Import file used (includes `current_rate` before change) |
| `storage/indore-audit-raw/purchase-rates-after-update-2026-12-05_verified-via-live-export.csv` | Post-update rates aligned with **live production CSV export** after import |

Pre-change live export was also captured in-session via Purchase Rates → Export (equivalent to backup above).

## Affected products and variants (Smart Pricing)

Purchase-rate changes **do not** recalculate costs automatically. On production today, only these configured products use updated materials in `product_ingredients`:

| Product | Material(s) touched | Variant rows in Review Prices |
|---------|---------------------|------------------------------:|
| **Chopped Tomato** | Tomato (→ ₹35/kg) | **5** variants |
| **Bhindi Masala Kit** | Bhindi (→ ₹55/kg) | **3** variants |

**Total:** **2 products**, **8 variants** with existing cost suggestions.

Other approved materials (onion, potato, garlic, etc.) are **not** linked to completed product recipes yet; launch SKUs will pick up these rates when ingredients are configured.

**Review Prices (not recalculated in this task):** Existing suggestion rows still show calculation timestamps from **2 Dec 2025** — costs are **stale** until an admin runs **Calculate prices** and reviews. **Save selected prices** was **not** used; storefront selling prices are unchanged.

## Storefront selling prices

- **No** variant `price` / `sale_price` writes were performed.  
- Review Prices → **Save selected prices** remains disabled / unused.  
- Public catalogue prices remain as before the rate import (admin costing inputs only).

## Next steps (owner / ops)

1. Resolve **green peas with pods** material (new SKU or explicit mapping).  
2. On **Review Prices**, run **Calculate prices** for affected products (or “products using raw material” for Tomato / Bhindi).  
3. Review new suggestions; **do not publish** until commercial sign-off.  
4. When ready, update purchase rates for any remaining launch materials not in this approved list.