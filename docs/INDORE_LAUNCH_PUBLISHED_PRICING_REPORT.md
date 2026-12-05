# Indore launch — published pricing report

Generated: 2026-12-05 (production session)

## Summary

- **78 / 78** launch-matrix variants received product-level target margins, Smart Pricing accept/custom decisions, and `review_publish` saves.
- **0** matrix variants skipped (all had valid production costs after `save_pricing_calc` refresh).
- **25** launch products remain **draft** (status unchanged); only variant prices were updated where those SKUs exist.
- **15** published launch parents were processed first; no stock, recipe, or product-status changes were made.
- **Global regular-price markup** left at **45%** (unchanged). **Global product margin** defaults were not changed; only per-product `margin_pct` overrides on the 40 launch products.
- **Achieved gross margin range (matrix variants):** 25.5% – 72.8% (several SKUs kept prior profitable sale prices above the rounded target).
- **Below target margin after rounding:** 0 matrix variants.

Backups:

- `storage/indore-audit-raw/pre-price-publish-backup-2026-12-05.xlsx` + `.json`
- `storage/indore-audit-raw/post-price-publish-export-2026-12-05.xlsx`
- `storage/indore-audit-raw/launch-price-publish-log-2026-12-05-150412.jsonl`

Automation: `storage/indore-audit-raw/launch_production_publish_prices.php` (margins → `review_calculate` → accept/custom → matrix-only `review_publish`).

## Product-level target margins applied

| Tier | Margin | Launch products (product ID) |
|------|--------|------------------------------|
| Daily essentials | 25% | 3, 5, 12, 60, 61 (onion, potato, tomato families) |
| Other fresh-cut / prepared | 30% | Remaining fresh-cut singles (e.g. 1, 13–16, 22–30, 33, 45) |
| Leafy | 35% | 36, 37, 63, 64 |
| Herbs & aromatics | 35% | 2, 4, 38, 47, 62, 67 |
| Ready-to-cook kits | 35% | 6, 8, 9, 10, 11, 20, 54, 55, 56, 65, 66 |

## Gross vs net profit

CSV columns **gross_profit_per_pack** and **actual_gross_margin** are **gross product** figures: effective selling price minus verified **total product cost** (materials, wastage, labour, packaging). They do **not** include delivery subsidies, payment gateway fees, discounts from coupons, rent, payroll, or other business overhead — **not net business profit**.

## Regular (compare-at) vs sale pricing

- Published **sale** prices match approved Smart Pricing amounts (end-59 where newly calculated; several SKUs retained higher legacy sale prices when already above target margin).
- Published **regular** prices follow `PricingReview::publicationPair()` using site-wide **45%** markup above sale (whole-rupee ceil). This produces large “% off” badges on the storefront (e.g. ~31–32% off) even when no separate coupon applies.
- Owner policy requested **≤15%** compare-at markup or **regular = sale** when no genuine higher price exists. The supported publish workflow does **not** expose per-SKU compare-at caps without changing `pricing.regular_price_markup_pct`; that global setting was **intentionally not modified** so non-launch products are unaffected.
- **Implication:** Strikethrough regular prices on updated launch SKUs reflect the 45% global rule, not historical shelf prices. Sale prices are the commercially meaningful figures.

## Below-cost checks (matrix)

Post-export reconciliation: all **78** matrix SKUs show `production_verification_status = export_match` — effective sale ≥ total product cost on every updated matrix variant.

## Legacy variant safety (not modified)

Sellable variants on **published** launch parents that are **outside** the 78-SKU matrix were **not** published via this run. Notable live risks:

| Product | Variant | SKU | Effective sale | Issue |
|---------|---------|-----|----------------|--------|
| Chopped Onion (3) | 100g | VT-FC-CO-100 | ₹19 | ₹20/₹19 placeholder; still default variant on PDP |
| Chopped Onion (3) | 250g | VT-FC-CO-250 | ₹36 | Legacy pack; not in launch matrix |
| Chopped Capsicum (13) | 100g | VT-FC-CC-100 | ₹19 | Placeholder pricing |
| Chopped Tomato (12) | 250g | VT-FC-CT-250 | ₹19 | Placeholder; not in launch matrix |
| Chopped Tomato (12) | 2kg | (no SKU) | ₹95 | Legacy bulk; not in matrix |
| Chopped Tomato (12) | 5kg | (no SKU) | ₹219 | Legacy bulk; not in matrix |
| Chopped Capsicum (13) | 1kg | VT-FC-CC-1000 | ₹119 | Legacy pack; per-kg value inconsistent with 500g matrix price |

Recommend a follow-up (separate approval) to deactivate or repricing legacy packs, or redirect default PDP selection to matrix packs.

## Storefront verification (read-only)

| PDP | Matrix pack | Expected sale (export) | Observed on PDP |
|-----|-------------|------------------------|-----------------|
| [Chopped Onion](https://veggietokri.com/product/chopped-onion) | 500g | ₹65 | 500g · ₹65 ✓ |
| [Chopped Onion](https://veggietokri.com/product/chopped-onion) | 1 kg | ₹115 | 1 kg · ₹115 ✓ |
| [Chopped Tomato](https://veggietokri.com/product/chopped-tomato) | 500g | ₹45 | 500g · ₹45 ✓ |
| [Chopped Tomato](https://veggietokri.com/product/chopped-tomato) | 1 kg | ₹75 | 1kg · ₹75 ✓ |

Legacy packs on those PDPs still show old prices (e.g. onion 100g ₹19) as expected.

## Promotion / coupon risk (settings unchanged)

- No offer or coupon rules were edited.
- Card badges showing **25–32% off** on launch items are predominantly **regular-vs-sale** presentation from the **45%** global markup, not automatic stackable coupons (`data-auto-offer-headline` empty on sampled cards).
- If percentage **checkout coupons** are later applied on top of sale prices, re-check **legacy ₹19** packs and any SKU where sale was kept artificially high — stack could theoretically approach cost on small packs.

## Representative matrix outcomes

- **Below-cost fixes:** e.g. Chopped Onion 1 kg raised from placeholder list ₹20 to sale **₹115** (cost ₹85.67, ~25.5% margin).
- **Profitable holds:** e.g. Peeled & Diced Potato 500g kept sale **₹51** (target end-59 would be lower; margin ~44.5%).
- **RTC:** Daily Sabzi Mix 500g published **₹63** (cost ₹36.80, ~41.6% gross margin).

Full per-SKU detail: `docs/INDORE_LAUNCH_PUBLISHED_PRICING.csv`.