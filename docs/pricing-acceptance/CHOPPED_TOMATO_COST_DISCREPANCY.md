# Chopped Tomato — ₹10 cost discrepancy investigation (2026-12-01)

## Question

Chopped Tomato (product id **12** on production): manual stack sums to **₹21.18** per 100g pack but `total_cost` shows **₹31.18**. Same **+₹10** on 250g / 500g / 1kg.

## Verdict

**No packaging double-count bug** in `PricingCalculator`. Global **₹10/packet** and pack-size defaults **₹10 each** are **alternatives** in `PricingCostSettings::resolvePackagingChargeFromRows()` — only one value enters `total_cost`.

```506:517:includes/pricing/price_calculator.php
        $packRes = PricingCostSettings::resolvePackagingChargeFromRows($vcost, $prod, $cat, $global, $ctx['packDefaults']);
        $packaging = (float) $packRes['value'];
        $prepCharge = $vcost !== null && $vcost['prep_charge'] !== null ? (float) $vcost['prep_charge'] : 0.0;
        $otherCharge = $vcost !== null && $vcost['other_charge'] !== null ? (float) $vcost['other_charge'] : 0.0;
        // ...
        $totalCost = $rawMaterialCost + $processingCost + $packaging + $prepCharge + $otherCharge;
```

```316:334:includes/pricing/cost_settings.php
    public static function resolvePackagingChargeFromRows(...): array
    {
        // variant → product → category → pack_default (qty match) → global
        // first match wins; never cumulative
```

## 100g breakdown (live-like settings)

| Component | Amount | Source |
|-----------|--------|--------|
| Raw material (incl. wastage) | ₹2.94 | 100g usable, 15% wastage, Tomato ₹25/kg |
| Labour | ₹5.00 | Global, per packet |
| Cutting | ₹0.24 | Global, ₹2/kg purchased × 0.1176 kg |
| Other (global) | ₹3.00 | Global, per packet |
| Packaging | ₹10.00 | **pack_default** (100g); global ₹10 **not** added again |
| **Total** | **₹21.18** | |

Disposable DB regression with these globals + pack defaults: `total_cost = 21.17647…`, `packaging_charge.source = pack_default`.

## Source of the extra ₹10 (₹31.18)

The offset is **exactly ₹10 on every pack size** (not scaling with kg). That pattern matches a **per-packet variant override** in `variant_cost_settings`, not a second packaging line:

- **`prep_charge` = ₹10**, or
- **`other_charge` = ₹10** (separate from global “Other charges” ₹3 in `pricing.cost.other_*`)

Reproduced in tests: base total **₹21.18** → **₹31.18** when either variant field is ₹10 (`scripts/test-pricing-calculator.php`, Chopped Tomato parity block).

**Owner check on production (product 12):**

```sql
SELECT v.name, vc.qty, vc.qty_unit, vc.packaging_charge, vc.prep_charge, vc.other_charge
FROM product_variants v
LEFT JOIN variant_cost_settings vc ON vc.variant_id = v.id
WHERE v.product_id = 12
ORDER BY v.sort_order, v.id;
```

Clear unintended `prep_charge` / `other_charge` in **Cost & pricing → Variant cost configuration** (advanced), then recalculate.

## UI / breakdown

- Global “Other charges” (₹3) is under `charges.other` in the snapshot.
- Variant `other_charge` is a **separate** column; omitting it from a manual sum causes a **fixed +₹10** gap.
- `PricingDisplay::renderBreakdownPanel()` now lists processing subtotal, packaging source, variant prep/other, and total.

## Stale suggestions

When inputs change, `PricingReview::storeResults()` compares `input_fingerprint` (hash of recipe, rates, overrides, pack defaults, rounding). Mismatch supersedes open rows to **`needs_recalculation`** or inserts fresh rows. Publish re-checks fingerprint (`price_review.php` publish path).

## Tests

```bash
php8.3 scripts/run-in-disposable-db.php scripts/test-pricing-calculator.php
```

**No selling prices, stock, or recipes changed. Deploy only after owner approval.**