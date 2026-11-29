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

## Pull-to-refresh while overlays are open

The storefront delivery-location modal disables page pull-to-refresh in web code (`overscroll-behavior`, fixed body lock, touch guard). If the app wraps the site in `SwipeRefreshLayout`, also expose:

```kotlin
@JavascriptInterface
fun setPullToRefreshEnabled(enabled: Boolean) { /* toggle SwipeRefreshLayout */ }
```

Register it as `window.VeggieTokriAndroid` on the WebView. The site calls `setPullToRefreshEnabled(false)` when the delivery modal opens and `true` when it closes.

See `app/src/main/java/com/veggietokri/app/DeliveryModalWebBridge.kt` for the Kotlin stub. **Without this bridge, SwipeRefreshLayout in the production APK can still reload the page on modal overscroll** — the web boundary handler cannot fully replace native PTR.
