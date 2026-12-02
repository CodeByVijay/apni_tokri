# Veggie Tokri Android WebView

**Application ID:** `com.hexalogic.veggietokri` · **minSdk 24** · **targetSdk 35**

Production WebView shell for https://veggietokri.com with:

- **Native BLE label printing** (`VeggieTokriBluetooth` JS bridge + `BlePrintManager`)
- **FCM** stubs (`com.veggietokri.app.push`)
- **Delivery modal** pull-to-refresh bridge (`VeggieTokriAndroid`)

## Build APK

1. Open `android-webview/` in Android Studio.
2. Optional: `app/google-services.json` for FCM.
3. **Build → Build APK(s)** (debug).

Full BLE + website integration: `docs/android-bluetooth-label-printing.md`

See `docs/firebase-push/ANDROID-SETUP.md` for push registration.

## Pull-to-refresh (production diagnosis)

**Verified on website (2026-12-02):** `https://veggietokri.com/assets/js/native-ptr.js` matches repo; `?v=` cache-bust on script tags. Long-lived `Cache-Control: immutable` only applies when the URL (including `?v=`) is unchanged.

**Website policy:** gesture-based native PTR must stay **off at every scroll position** (including page top). Admin reload uses the in-toolbar **Refresh** button (`#at-admin-refresh`), not pull-to-refresh.

**If pull-to-refresh still fires in the installed APK:**

1. Open any page with `?at_ptr_diag=1` (persists in `sessionStorage`; clear with `?at_ptr_diag=0`). Owner-only chip (bottom-right). Tap to copy diagnostics (no tokens/secrets).
2. Interpret diagnostics:
   - **`bridgePresent: false`** — APK likely lacks `VeggieTokriAndroid.setPullToRefreshEnabled`. Website cannot stop `SwipeRefreshLayout` without a native bridge or default `swipeRefresh.isEnabled = false`.
   - **`lastBridgeCallReturnedOk: true`** — JS invoked the bridge; this is **not proof** native PTR is disabled (verify by gesture test).
   - **`policyId`** must be `always-disabled-v2` and `scriptTag.srcs` must include current `?v=` from production deploy.
   - **`scrollRootKind`** — `at-admin-content` vs `document` explains which element scrolls (inner admin pane vs storefront document).
3. **`navigationType: reload`** after a stray refresh = full WebView reload (native PTR), not CSS overscroll alone.

**Minimum native fix when bridge is missing:** register `DeliveryModalWebBridge` and/or set `swipeRefresh.isEnabled = false` in `MainActivity.onCreate` (APK rebuild required).

## Pull-to-refresh while overlays are open

The storefront delivery-location modal disables page pull-to-refresh in web code (`overscroll-behavior`, fixed body lock, touch guard). If the app wraps the site in `SwipeRefreshLayout`, also expose:

```kotlin
@JavascriptInterface
fun setPullToRefreshEnabled(enabled: Boolean) { /* toggle SwipeRefreshLayout */ }
```

Register it as `window.VeggieTokriAndroid` on the WebView. The site calls `setPullToRefreshEnabled(false)` on every page (including when the delivery modal opens or closes); it never re-enables gesture PTR.

See `app/src/main/java/com/veggietokri/app/DeliveryModalWebBridge.kt` for the Kotlin stub. **Without this bridge, SwipeRefreshLayout in the production APK can still reload the page on modal overscroll** — the web boundary handler cannot fully replace native PTR.
