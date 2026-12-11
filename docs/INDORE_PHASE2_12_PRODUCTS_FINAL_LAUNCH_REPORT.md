# Indore Phase-2 — 12 Product Final Launch Report

**Generated:** 2026-12-06 (UTC)  
**Scope:** Product IDs 28, 31, 32, 34, 40, 46, 49, 50, 51, 52, 53, 59 only  
**Production:** https://veggietokri.com  

---

## Executive summary

| Outcome | Status |
|--------|--------|
| 12 products configured (recipe, wastage, Smart Pricing calc, content, SEO) | **Complete** |
| 48 product photographs generated, optimized, QA-passed | **Complete** |
| Production image upload (targeted replace, backups) | **Complete** (12/12) |
| Products activated (`published`) | **Complete** (12/12) |
| Live PDP verification (4 gallery images, add-to-cart, prices) | **Complete** (12/12) |
| Samosa Filling Kit (59) Smart Pricing **review publish** | **Resolved** (peas material display name + review publish) |

**Production catalogue (IDs 1–67):** **57 published**, **10 draft** (not the 58/9 target — see §Catalogue reconciliation).

---

## Products launched

| ID | Slug | English name | Live URL |
|---:|------|--------------|----------|
| 28 | `diced-beetroot` | Diced Beetroot | https://veggietokri.com/product/diced-beetroot |
| 31 | `cucumber-slices-kheera` | Cucumber Slices (Kheera) | https://veggietokri.com/product/cucumber-slices-kheera |
| 32 | `sliced-radish-mooli` | Sliced Radish (Mooli) | https://veggietokri.com/product/sliced-radish-mooli |
| 34 | `fresh-sweet-corn-kernels` | Fresh Sweet Corn Kernels | https://veggietokri.com/product/fresh-sweet-corn-kernels |
| 40 | `chopped-drumstick-sahjan` | Chopped Drumstick (Sahjan) | https://veggietokri.com/product/chopped-drumstick-sahjan |
| 46 | `cleaned-mint-leaves-pudina` | Cleaned Mint Leaves (Pudina) | https://veggietokri.com/product/cleaned-mint-leaves-pudina |
| 49 | `sliced-button-mushrooms` | Sliced Button Mushrooms | https://veggietokri.com/product/sliced-button-mushrooms |
| 50 | `sev-tamatar-sabzi-kit` | Sev Tamatar Sabzi Kit | https://veggietokri.com/product/sev-tamatar-sabzi-kit |
| 51 | `baingan-bharta-kit` | Baingan Bharta Kit | https://veggietokri.com/product/baingan-bharta-kit |
| 52 | `aloo-paratha-stuffing-kit` | Aloo Paratha Stuffing Kit | https://veggietokri.com/product/aloo-paratha-stuffing-kit |
| 53 | `dal-dhokli-kit` | Dal Dhokli Kit | https://veggietokri.com/product/dal-dhokli-kit |
| 59 | `samosa-filling-kit` | Samosa Filling Kit | https://veggietokri.com/product/samosa-filling-kit |

All twelve show **admin gallery = 4** and **storefront PDP gallery = 4** after upload (mushrooms re-uploaded to remove duplicate legacy images).

---

## Configuration references

| Artifact | Path |
|----------|------|
| Phase-2 matrix (recipes, wastage, SKUs) | `storage/indore-audit-raw/phase2_matrix_data.php` |
| Production configure log | `storage/indore-audit-raw/launch-config-log-2026-12-06-*.jsonl` |
| Content / SEO / activation log | `storage/indore-audit-raw/phase2-content-log-2026-12-06-*.jsonl` |
| Published pricing CSV | `docs/INDORE_PHASE2_12_PUBLISHED_PRICING.csv` |
| Pricing report | `docs/INDORE_PHASE2_12_PUBLISHED_PRICING_REPORT.md` |
| Image generation catalogue | `docs/VEGGIE_TOKRI_IMAGE_GENERATION_PHASE2_12.csv` |

**Smart Pricing:** Product margins — fresh cuts ~30%, mint ~35%, RTC kits ~35% (`phase2MarginForPid`). Site **regular_price_markup_pct** left at **25%** (not changed to 15% policy — same as phase-1 launch scripts).

**Inventory:** Existing production variant stock largely remains at prior placeholder values (e.g. 50). Physical stock was **not** fabricated; treat configured stock as system values only.

---

## Pricing summary

- **43** matrix variant rows exported (all 12 products × SKUs) with verified costs and live regular/sale pairs.
- **PID 59 follow-up (2026-12-06):** Raw material **#23** renamed from `Green peas (shelled, costing)` to `Green peas shelled (costing)` (comma removed) so ingredient integrity checks do not over-split customer text; `review_custom` + `review_publish` applied for suggestion IDs 1097–1099 (sales **₹35 / ₹59 / ₹85**). Tooling: `storage/indore-audit-raw/phase2_fix_sfk_pricing.php`.

Legacy placeholder SKUs on unrelated products (PID 1, 16) were **not** modified.

---

## Images

| Metric | Value |
|--------|------:|
| Photographs generated | 48 |
| Jobs re-ingested after premature `done` flags | 10 |
| QA failed shots (final) | 0 |
| Production uploads complete | 12 |

**Storage**

- Raw archives: `storage/image-gen/phase-2-12-products/raw/{slug}/`
- WebP output: `storage/image-gen/phase-2-12-products/output/{slug}/` (`*-800.webp`, `*-400.webp`)
- Batch manifest: `storage/image-gen/phase-2-12-products/batch-progress.json`

**QA**

- FSSAI bitmap check vs **21426850003997** on primaries: pass (OCR unavailable; artwork bitmap match)
- QR decode on WebP primaries: **not decodable** in automated tool (artwork bitmap match only — same as phase-1 pipeline)
- Bilingual titles: Pango/HarfBuzz overlay on **primary** shots only

**Contact sheets & manifest**

- Master primary sheet: `storage/image-gen/phase-2-12-products/reports/master-phase2-primary-contact-sheet.jpg`
- Per-product four-shot sheets: `storage/image-gen/phase-2-12-products/reports/{slug}-contact-sheet.jpg`
- Verification JSON: `storage/image-gen/phase-2-12-products/reports/PRE_PRODUCTION_FINAL_CHECKS.json`

**Upload & rollback**

- Upload manifest: `storage/image-gen/upload-manifest-bulk.json`
- Backups: `storage/image-gen/backups/bulk-2026-12-06-* /{slug}/` (`rollback.json`, legacy downloads)

**Example production image IDs (new gallery)**

| Slug | Image IDs |
|------|-----------|
| diced-beetroot | 449–452 |
| cucumber-slices-kheera | 453–456 |
| … | … |
| samosa-filling-kit | 501–504 |

(Full paths and IDs per slug are in `upload-manifest-bulk.json`.)

---

## Live verification (2026-12-06)

Automated admin + PDP checks for all 12 slugs:

- Status: **published**
- Gallery: **4** images admin + **4** on PDP
- Add to cart: available
- Existing phase-1 published products: **not** bulk-touched (upload used `--slug` + `VT_TARGETED_REPLACE=1`)
- Non-launch drafts (**10**): unchanged (see below)

---

## Catalogue reconciliation

| Expected (brief) | Observed |
|------------------|----------|
| 58 published | **57** published |
| 9 drafts | **10** drafts |

**Remaining drafts (IDs 1–67):** 26 Parwal, 35 Broccoli, 39 Kachha Kela, 41 Arbi, 42 Suran, 43 Shakarkandi, 44 Papaya, 48 Lettuce, 58 Handvo Kit, 64 Bathua — **none** of the phase-2 twelve.

The **57 vs 58** gap reflects the **current** full catalogue count on production (IDs 1–67), not a failed activation among the twelve. Baseline “46 published” predates additional live SKUs (e.g. Bhindi/Bharwa/Peeled Onion) and does not sum to 57 with this launch without a full historical snapshot.

**Total products:** 67 (unchanged).

---

## Blockers / follow-up

1. **Compare-at (regular) prices** — global **25%** markup over sale; owner 15% reference policy not applied (intentional, same as phase-1).

2. **QR decode QA** — automated decode failed on primaries; visual/regulatory bitmap checks passed. Spot-check QR with a physical scanner if required for compliance sign-off.

3. **Inventory** — confirm physical stock before marketing “in stock” guarantees.

---

## Restrictions observed

- No application runtime / schema / UI changes deployed  
- No git commit or push  
- No unrelated draft activations  
- Bulk upload pause preserved; only targeted slug uploads with `VT_TARGETED_REPLACE=1`

---

## Related JSON exports

- `storage/image-gen/phase-2-12-products/reports/PHASE2_PIPELINE_SUMMARY.json`
- `docs/INDORE_PHASE2_12_PUBLISHED_PRICING.csv` (43 priced rows; all 12 products)