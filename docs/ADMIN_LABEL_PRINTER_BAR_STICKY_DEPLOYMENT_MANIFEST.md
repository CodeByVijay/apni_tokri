# Admin label printer bar — sticky restoration deployment manifest

## Summary

Restores the shared **Label Printer** bar (`#at-admin-printer-bar`) so it stays visible below the admin topbar while scrolling long order and invoice detail pages on mobile and tablet. No JavaScript, layout, or Bluetooth/session changes.

**Root cause:** `print lable flow 1.3` (`0eed871`) dropped sticky positioning when the bar was moved out of `.at-admin-topbar`. Site-wide `body { overflow-x: hidden }` also makes `<body>` a scroll container so `position: sticky` does not engage on document scroll until `overflow-x` is `clip` on pages that render the bar (same technique as `body:has(.at-sp)` in subscription storefront CSS).

## Runtime files (deploy together)

| File | Action |
|------|--------|
| `assets/css/apni-tokri.css` | **Modified** — sticky bar + scoped `overflow-x: clip` for bar pages \<1024px |

## Pages affected (via shared partial only)

- `/admin/orders/view.php`
- `/admin/invoices/view.php`

No other routes load `#at-admin-printer-bar`.

## Post-deploy checks

1. Open a populated order detail page; scroll the item list — printer bar remains directly under the topbar.
2. Confirm **Connect printer**, **Reconnect**, **Disconnect**, and **Reconnect details** still work (or unsupported-browser messaging unchanged).
3. Open the label print modal — bar must not cover the modal (z-index unchanged vs modals).
4. Spot-check widths: 320, 360, 390, 430, 768, 1024, 1280, 1440 px.

## QA artifacts (local)

- `docs/screenshots/printer-bar-sticky/before-390-scrolled.png`
- `docs/screenshots/printer-bar-sticky/after-390-scrolled.png`

## Database / migrations

None.

## Cron / jobs

None.