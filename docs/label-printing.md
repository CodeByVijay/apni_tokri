# Admin Bluetooth label printing (50×30 mm dynamic product sticker)

Pre-printed packaging already carries Veggie Tokri / FSSAI / QR branding. Thermal output is **product information only** (premium black-and-white layout), sized to fit the ~52×32&nbsp;mm void on the artwork at **203 DPI**.

Integrated on **Admin → Orders → Order detail** in the **Order items & pricing** section.

**Admin session (all Orders pages):** `admin-label-print-ble.js`, `admin-label-print-native.js`, and `admin-label-print-session.js` load from the admin layout footer. A sticky **Label printer** bar provides **Connect** / **Reconnect** / **Disconnect** for the shared `AtLabelBle` session (`AtLabelPrintSession`).

**Order detail modal:** scripts load `bootstrap` → `cpcl` → `queue` → `ui` → `diagnostics`. The modal reuses the global session (no second connection). Init failures appear in **Connection trace** (`AtLabelPrintInit`).

**Page navigation:** Admin order links use **full page loads**. Live GATT does not survive reload; the session restores the saved Seznik via `getDevices()` + `ensurePrinterConnected()` when supported (no picker). On a single order detail page, the connection stays up across products, Print All, and modal open/close until **Disconnect** or physical loss.

## Features

- Per-line **Print** (one physical label per unit of quantity).
- **Print all labels** for the full order with queue review.
- **Web Bluetooth** CPCL pipeline with GATT write-channel discovery (no fixed UUID assumption).
- **PDF / print sheet** fallback at `admin/orders/label-sheet.php` (browser Print → Save as PDF).
- Audit log in `order_label_print_logs` (requires migration `1.46.0_order_label_print_logs`).

## Deployment (cPanel)

1. Upload changed PHP, JS, CSS, and partials.
2. Run migration SQL from `database/migrations/1.46.0_order_label_print_logs.sql` (phpMyAdmin or install migrator).
3. Confirm `settings.schema_version` is `1.46.0-order-label-print-logs` (app `Install::SCHEMA_VERSION` matches).
4. Site must be served over **HTTPS** for Web Bluetooth.

## Testing

| Environment | Web Bluetooth | Notes |
|-------------|---------------|-------|
| Android Chrome | Supported | Primary target; pair Seznik in system settings first if needed |
| Windows 11 Chrome / Edge | Supported | Enable Bluetooth; user gesture for device picker |
| Ubuntu Chrome / Chromium | Often supported | Depends on BlueZ / Chromium build |
| iOS Safari | Not supported | Use PDF fallback |
| Firefox (desktop) | Not supported | Use PDF fallback |

### Printer (Seznik 2in1)

1. Open order detail → **Connect printer** once (user gesture / device picker). The app saves **device id and name** in `localStorage` (`vt_label_ble_device_v1`) and reuses the saved **write channel** (`vt_label_ble_char_v1`).
2. Use the **Label printer** strip in the admin header for **Connect printer** (one-time picker with `optionalServices`). After a **full page reload**, live GATT is gone — tap **Reconnect** (user gesture). That runs `getDevices()` → fresh `gatt.connect()` → service/characteristic rediscovery. If **Reconnect details** shows authorized devices `0`, use **Connect printer** again. Close OpenLabel or other apps holding the printer if GATT connect fails.
3. If **getPrimaryServices** fails with “No Services found in device”, the app falls back to **`getPrimaryService(uuid)`** for each Seznik service declared in `optionalServices` (trace shows per-UUID OK/FAIL and characteristic properties). Re-pick the printer in the chooser if services stay unauthorized.
3. If GATT fails with Chrome’s “Unknown error when connecting to the device”, open **Connection trace**, copy the trace, and check: another app (e.g. OpenLabel) holding the printer, stale pairing, or a concurrent connect attempt (`connectInFlight`).
3. Use **Retry GATT** (same device, no picker) after closing other Bluetooth apps or **Disconnect** then connect again.
4. Expand **BLE write channel** — select the characteristic that produces output on **Test print** (safe `VT TEST` CPCL only).
3. Adjust **DPI** if scale is wrong (default **203** — matches `cpcl_dpi_default` and 50 mm → ~400 dots width).
4. Use **Test print** before production labels.
5. **Send to printer** runs the queue sequentially.

**Hardware verification:** CPCL channel mapping is device-specific. Successful BLE write does not prove physical print — confirm on the printer. OpenLabel on Android is the reference environment.

### Regression

- Order detail, invoice view, thermal/PDF invoice download, and status actions should be unchanged.

## Security

- `orders` module permission required.
- Label data and logs are validated server-side (`AdminLabelPrintService`).
- Log POST requires CSRF token.

## Label layout (modal options)

- **Print Order Number** — optional footer row; uses public `order_number` (e.g. `VT-261128-FCC519`), never `order_id`. Unchecked by default; not persisted.
- **Print Customer Name** — optional header line with the customer name from `customers.name`. If enabled but the name is empty (guest / missing), the default header is used (`FRESHLY PACKED` / `Especially For You`). Unchecked by default; not persisted.
- Packed On / Use By remain editable in the modal (server shelf-life defaults still apply on first open).

Preview, CPCL, and `admin/orders/label-sheet.php` share `AtLabelCpcl.buildLabelPlan()`.

## Known limitations

- CPCL uses ASCII-safe text (Unicode product names may transliterate or drop glyphs). MRP prints as `Rs. xx.xx` on thermal.
- Production labels use only the Seznik-verified command set: `!`, `PAGE-WIDTH`, `LEFT`, `LINE`, `T 1 0`, `FORM`, `PRINT`. Font 1 advance is **12 dots**. Ink height is **22 dots** (the 14-dot estimate put the next line 18 dots down, and those lines collided on the Seznik). A normal label keeps a **4-dot** gap (step **26**). A three-line product can drop that gap to 1 dot so the lines still do not share pixels. There is no verified smaller font, so headings stay on font 1; only spacing changes. Font 0 and font 2 stay off product labels.
- The 2-inch printhead is **384 dots** at 203 dpi. The 50 mm page is ~400 dots wide, so the outer border is inset to x = 376 (`384 - 8`). A border drawn at the full page width is clipped and the right edge disappears.
- **INVERSE-LINE is off.** The previous command `INVERSE-LINE x0 y0 x1 y1 thick` (y0 ≠ y1) is a diagonal and printed as thick black slashes. The horizontal form, kept in `horizontalInverseCommand()` but not emitted, is `INVERSE-LINE x0 y0 x1 y0 height`. Leaf, calendar, and clock icons are also off. Preview and PDF follow this printer-safe black-on-white layout. Turn the flags on only after a physical proof.
- `MRP (Incl. taxes)` is 17 characters. Half of the printable width holds 14 characters at 12 dots, so the heading prints on two lines: `MRP` and `(Incl. taxes)`.
- Font 1 is the only verified size, so the product name cannot be a larger bitmap than the dates. It is centered on its own full-width row. A larger product font needs a measured Seznik font id before it can be enabled.
- **Test print** sends `buildDiagnosticCpcl()` (font-1 ruler, four borders, center cross, short `T 0` / `T 2` probes). It is not a product label. Do not treat a successful BLE write as a physical proof.
- **Net weight** prefers `product_variants.weight_kg`. Product name is centered and wrapped (no ellipsis). No brand/FSSAI/QR on this sticker.
- No automatic retry after uncertain failure — use explicit **Retry** on failed queue jobs only.
- Browsers without **`getDevices()`** require **Connect printer** each session; saved id/name still shows in the UI.
- Modal **Use By** auto-offset (+2 days when Packed On changes) may differ from server product-type shelf days — unchanged from prior behaviour (out of scope for layout work).