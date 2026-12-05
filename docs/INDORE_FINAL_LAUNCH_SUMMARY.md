# Indore final launch assortment — owner summary

**Date:** 5 December 2026  
**Status:** Planning only — **raw material rates not approved**; no production changes.

## Market research position

- **Do not** treat Dec 2025 mandi or quick-commerce snippets as Dec 2026 prices.
- **Preserve production purchase rates** as the costing reference until you confirm **current supplier quotations**.
- **Protected costing** in launch files means **production rate + material buffer** (e.g. onion **₹50 + ₹10 = ₹60/kg** planning ceiling), **not** mandi-downgraded procurement.
- **Verified Dec 2026 market reference:** none collected in automation — columns marked `NOT_VERIFIED_DEC_2026`.

## Smart Pricing assumptions (for review — not auto-applied)

| Setting | Production value (audit) | Used in launch estimates? |
|---------|--------------------------|---------------------------|
| Labour | ₹8 (per kg prepared basis on form) | Yes, in **ESTIMATE** rows only |
| Default wastage | 8% shop default | Overridden per material where noted |
| Packaging | ₹5–₹25 by pack size table | Yes, from shop pack defaults |
| Regular price markup | 45% above sale (publish policy) | **Not** used for 25/30/35% scenario columns |
| Margin targets in scenarios | — | **25%, 30%, 35%** with `end59` rounding (Smart Pricing style) |

**VERIFIED_PRODUCTION costs** exist only for **Chopped Tomato** and **Bhindi Masala Kit** variant breakdowns (11 variant rows from Review Prices).

## Exact counts

| Metric | Count |
|--------|------:|
| **Final launch products** | **40** |
| Existing **published** retained in launch | **15** |
| Existing **draft** recommended to activate | **17** |
| **New** products required (no duplicate existing SKU) | **8** |
| Catalogue products **not** in launch assortment (of 59) | **27** |
| Launch variants **retain active** (existing SKUs) | **27** |
| Launch variants **keep inactive** (trim pack ladder, do not delete) | **88** |
| Launch variants **to add** (incl. new products + 1kg onion) | **22** |
| **Estimated sellable launch variants** (retain + add) | **49** |
| **Launch raw materials** (subset list) | **31** |
| Launch products needing **recipe / costing setup** | **38** (all except partial Tomato + Bhindi kit) |
| **Verified** variant cost rows | **11** |

## New products (gaps in current 59)

1. Peeled Onion  
2. Sliced Onion  
3. Peeled & Chopped Green Chilli  
4. Cleaned Lemon (Wedges)  
5. Cleaned Mustard Greens (Sarson)  
6. Cleaned Bathua  
7. Aloo Matar Preparation Kit  
8. Gajar Matar Preparation Kit  

## Deliverable files

- `INDORE_FINAL_LAUNCH_PRODUCTS.csv` — 40 launch + 27 non-launch appendix  
- `INDORE_FINAL_LAUNCH_VARIANTS.csv` — pack actions per variant  
- `INDORE_LAUNCH_REQUIRED_RAW_MATERIALS.csv` — **31** materials only  
- `INDORE_LAUNCH_RECIPE_CONFIGURATION.csv` — recipes (VERIFIED vs ESTIMATE)  
- `INDORE_LAUNCH_PRICING_APPROVAL.csv` — cost basis + 25/30/35% sale scenarios  

**Regenerator:** `/tmp/indore_final_launch.php`

## Owner approval order

1. Confirm launch **product** list (40) and **variant** matrix (49 sellable).  
2. Obtain **supplier quotations** for materials flagged `YES` in raw materials CSV.  
3. Approve or edit **recipes** and wastage per SKU.  
4. Approve **protected costing rates** and **selling prices** (pricing approval CSV).  
5. Then only: admin updates (rates → recipes → calculate → publish).