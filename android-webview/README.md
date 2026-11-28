# Veggie Tokri Android WebView (FCM scaffold)

This folder is a **reference skeleton** for the Android WebView wrapper. It is not wired into CI in this repository.

- Minimum SDK: **24** (adjust in `app/build.gradle.kts`)
- Target / compile SDK: **35**
- Native **Firebase Cloud Messaging** is required; Web Push inside WebView does **not** replace Android notifications.

## Build (local)

1. Open `android-webview/` in Android Studio.
2. Add `app/google-services.json` from the Firebase console (**do not commit**).
3. Sync Gradle and run **Build → Build Bundle(s) / APK(s) → Build APK(s)** (debug only).

See `docs/firebase-push/ANDROID-SETUP.md` for full integration steps.

## Pull-to-refresh while overlays are open

The storefront delivery-location modal disables page pull-to-refresh in web code (`overscroll-behavior`, fixed body lock, touch guard). If the app wraps the site in `SwipeRefreshLayout`, also expose:

```kotlin
@JavascriptInterface
fun setPullToRefreshEnabled(enabled: Boolean) { /* toggle SwipeRefreshLayout */ }
```

Register it as `window.VeggieTokriAndroid` on the WebView. The site calls `setPullToRefreshEnabled(false)` when the delivery modal opens and `true` when it closes.

See `app/src/main/java/com/veggietokri/app/DeliveryModalWebBridge.kt` for the Kotlin stub. **Without this bridge, SwipeRefreshLayout in the production APK can still reload the page on modal overscroll** — the web boundary handler cannot fully replace native PTR.
