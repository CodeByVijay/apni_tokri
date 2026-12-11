# Remaining active catalogue — pricing report

Generated: 2026-12-05 (production)

## Summary

| Scope | Count |
|-------|------:|
| Published legacy packs on launch parents (`INDORE_LAUNCH_LEGACY_VARIANTS_APPENDIX.csv`) | 24 |
| Non-launch published products (outside 40-product matrix) | 6 (PIDs 7, 17, 18, 19, 21, 57) |
| Legacy/non-matrix variants costed and published this session | **30** |
| Launch matrix SKUs repriced | **0** (78 preserved) |
| Matrix price drift vs `INDORE_LAUNCH_PUBLISHED_PRICING.csv` | **0** |

**Backups / exports**

- Pre-update: `storage/indore-audit-raw/pre-catalogue-pricing-backup-2026-12-05.xlsx`
- Post-update: `storage/indore-audit-raw/post-catalogue-pricing-export-2026-12-05.xlsx`
- Consolidated rows: `docs/INDORE_CATALOGUE_REMAINING_PRICING_REPORT.csv`
- Runner (ops): `storage/indore-audit-raw/launch_production_catalogue_pricing.php`

## Priority variants (verified on storefront)

| Product | Pack | Was | Now | Notes |
|---------|------|-----|-----|-------|
| Chopped Tomato | 2kg | ₹95 | **₹145** | Above cost; PDP confirmed |
| Chopped Tomato | 5kg | ₹219 | **₹335** | Above cost; PDP confirmed |
| Bhindi Masala Kit | 6-serving | ₹55 | **₹115** | 900g simple costing; PDP confirmed |
| Chopped Onion | 100g | ₹19 | **₹19** | End-59 minimum at 25% policy |
| Chopped Capsicum | 100g | ₹19 | **₹19** | End-59 minimum at 30% policy |

Published legacy lines also had regular price set equal to list (no inflated compare-at from 15% global markup).

## Owner blockers (genuine — no invented recipes)

| PID | Product | Action needed |
|-----|---------|---------------|
| 7 | Fried Rice Mix | Provide / approve full multi-ingredient Smart Pricing recipe |
| 17 | Salad Mix | Provide / approve recipe |
| 18 | Sambhar Kit | Provide / approve recipe |
| 57 | Bharwa Shimla Mirch Kit | Provide / approve recipe |

**Notes (priced with owner-visible assumptions)**

- **Chole (19):** Linked PDP-listed green chilli; chickpeas/spices still outside veg mix costing.
- **Paneer Bhurji veg (21):** Veg-only mirror of PDP copy; paneer/spices excluded.

## Policies unchanged

Stock, draft products, global margin settings, coupons/offers, SEO/images — not modified (except prior-session **VTAFG73X** disable unchanged).