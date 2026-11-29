# Native Android BLE label printing (Veggie Tokri APK)

## Project inspection (baseline)

| Item | Value |
|------|--------|
| Application ID | `com.hexalogic.veggietokri` |
| Kotlin / Gradle | Kotlin 2.0 · AGP 8.7 · Gradle wrapper via Android Studio |
| minSdk | 24 |
| targetSdk / compileSdk | 35 |
| WebView | `MainActivity` → `https://veggietokri.com` |
| Existing bridge | `VeggieTokriAndroid` (pull-to-refresh) |
| Website labels | `admin/orders/view.php` + CPCL JS (unchanged server label data) |

Prior repo state: `android-webview/` was an **incomplete scaffold** (no Gradle project, no `MainActivity`). This change adds a **buildable** module while keeping FCM stubs under `com.veggietokri.app.push`.

## Architecture

```
Admin order detail (WebView)
  → admin-label-print-native.js (AtLabelPrintNative)
  → window.VeggieTokriBluetooth (JavascriptInterface)
  → BlePrintManager (GATT scan/connect/discover/chunked CPCL)
  → Seznik 2in1 (discovered write characteristic, not hardcoded FF02)
```

**Priority:** Native APK bridge → Web Bluetooth (`AtLabelBle`) → PDF sheet.

## Build APK (local)

1. Install Android Studio (Ladybug or newer).
2. Open folder `android-webview/`.
3. Add `app/google-services.json` for FCM (optional for BLE-only debug; required if using push).
4. **Build → Build Bundle(s) / APK(s) → Build APK(s)** (debug).
5. Install: `adb install -r app/build/outputs/apk/debug/app-debug.apk`

Release: configure signing in `app/build.gradle.kts`, then **Build → Generate Signed Bundle/APK**.

## Permissions (runtime)

- Android 12+: `BLUETOOTH_SCAN`, `BLUETOOTH_CONNECT`
- Android 6–11: `ACCESS_FINE_LOCATION` + legacy Bluetooth permissions

Granted via admin **Connect printer** (bridge `requestPermissions`) or **Printer setup** activity.

## Native UI

- **In-app WebView:** existing admin label modal (unchanged layout rules).
- **PrinterSetupActivity:** scan / connect / VT TEST / diagnostic log (developer & warehouse testing).

Launch setup activity from Android Studio or add a deep link later (`veggietokri://printer-setup` — not wired yet).

## Website deploy

Upload:

- `assets/js/admin-label-print-native.js`
- Updated `admin-label-print.js`, `admin-label-print-bootstrap.js`, `admin/orders/view.php`

APK alone is not enough — the site must serve the native adapter script.

## Real-device testing checklist (mandatory sign-off)

**Not verified in CI — complete on a physical phone + Seznik printer.**

- [ ] APK installs on Android 12+ device
- [ ] Login admin → order detail → open label modal
- [ ] Status shows **Native Android Bluetooth active**
- [ ] Grant permissions when prompted
- [ ] **Connect printer** → scan finds `Seznik…`
- [ ] GATT connects; services/characteristics listed in trace or native log
- [ ] Writable characteristic selectable
- [ ] **Test print** → **VT TEST** physically prints
- [ ] One product qty **2** → **2** queue jobs → **2** stickers
- [ ] **Print all labels** matches line quantities
- [ ] 50×30 mm layout acceptable on media
- [ ] PDF fallback still works in Chrome desktop (no bridge)
- [ ] Order management regression (status, invoice) OK

## Hardware testing status

**No physical Seznik validation was performed from this environment.** Treat GATT discovery and CPCL submit as implemented; confirm print on device before production rollout.

## Modified / new files (summary)

### Android (`android-webview/`)

- Gradle: `settings.gradle.kts`, `build.gradle.kts`, `gradle.properties`, `app/build.gradle.kts`
- `MainActivity.kt`, `PrinterSetupActivity.kt`
- `ble/BlePrintManager.kt`, `BlePrintModels.kt`, `BlePermissionHelper.kt`
- `bridge/VeggieTokriBluetoothBridge.kt`
- `web/DeliveryModalWebBridge.kt`
- Layouts, `strings.xml`, `AndroidManifest.xml`

### Website

- `assets/js/admin-label-print-native.js`
- `assets/js/admin-label-print.js`, `admin-label-print-bootstrap.js`
- `admin/orders/view.php`

### Docs

- This file; updated `android-webview/README.md`