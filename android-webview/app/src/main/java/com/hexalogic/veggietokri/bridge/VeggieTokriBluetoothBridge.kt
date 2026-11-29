package com.hexalogic.veggietokri.bridge

import android.webkit.WebView
import com.hexalogic.veggietokri.BuildConfig
import com.hexalogic.veggietokri.ble.BlePermissionHelper
import com.hexalogic.veggietokri.ble.BlePrintManager
import com.hexalogic.veggietokri.ble.BlePrintManager.Companion.SEZNIK_SERVICE_HINTS
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.launch
import org.json.JSONArray
import org.json.JSONObject
import java.net.URI
import java.util.UUID

/**
 * JS interface: window.VeggieTokriBluetooth — async via _dispatchCallback(requestId, json).
 */
class VeggieTokriBluetoothBridge(
    private val webView: WebView,
    private val activity: android.app.Activity,
    private val manager: BlePrintManager,
    private val scope: CoroutineScope,
) {

    companion object {
        const val INTERFACE_NAME = "VeggieTokriBluetooth"
        private const val JS_DISPATCH = "window.AtLabelPrintNative && window.AtLabelPrintNative._dispatchCallback"
    }

    @android.webkit.JavascriptInterface
    fun isAvailable(): String = JSONObject()
        .put("available", manager.isBluetoothAvailable())
        .put("enabled", manager.getAdapterEnabled())
        .toString()

    @android.webkit.JavascriptInterface
    fun getBluetoothState(): String = manager.getConnectionStatus().toJson().toString()

    @android.webkit.JavascriptInterface
    fun requestPermissions(requestId: String) {
        if (!isTrustedOrigin()) {
            dispatch(requestId, error = "Untrusted origin")
            return
        }
        val granted = BlePermissionHelper.hasAll(activity)
        dispatch(
            requestId,
            JSONObject()
                .put("success", granted)
                .put("granted", granted)
                .put("needsPrompt", !granted),
        )
        if (!granted) {
            BlePermissionHelper.request(activity, REQ_BLE_PERMS)
        }
    }

    @android.webkit.JavascriptInterface
    fun scanDevices(requestId: String) {
        if (!guard(requestId)) return
        scope.launch(Dispatchers.Main) {
            try {
                val devices = manager.scanDevices()
                val arr = JSONArray()
                devices.forEach { arr.put(JSONObject().put("id", it.address).put("name", it.name).put("rssi", it.rssi)) }
                dispatch(requestId, JSONObject().put("success", true).put("devices", arr))
            } catch (e: Exception) {
                manager.log("scanDevices error: ${e.message}")
                dispatch(requestId, JSONObject().put("success", false).put("error", e.message))
            }
        }
    }

    @android.webkit.JavascriptInterface
    fun connect(requestId: String, deviceId: String) {
        if (!guard(requestId)) return
        scope.launch(Dispatchers.Main) {
            try {
                val status = manager.connect(deviceId)
                dispatch(requestId, JSONObject().put("success", true).put("status", status.toJson()))
            } catch (e: Exception) {
                dispatch(requestId, JSONObject().put("success", false).put("error", e.message))
            }
        }
    }

    @android.webkit.JavascriptInterface
    fun disconnect(requestId: String) {
        if (!guard(requestId)) return
        manager.disconnect()
        dispatch(requestId, JSONObject().put("success", true))
    }

    @android.webkit.JavascriptInterface
    fun getServices(requestId: String) {
        if (!guard(requestId)) return
        val arr = JSONArray()
        manager.getServices().forEach { arr.put(it.toJson()) }
        dispatch(requestId, JSONObject().put("success", true).put("services", arr))
    }

    @android.webkit.JavascriptInterface
    fun getCharacteristics(requestId: String) {
        if (!guard(requestId)) return
        val arr = JSONArray()
        manager.getWriteCandidates().forEach { arr.put(it.toJson()) }
        dispatch(requestId, JSONObject().put("success", true).put("writable", arr))
    }

    @android.webkit.JavascriptInterface
    fun selectWriteCharacteristic(requestId: String, serviceUuid: String, characteristicUuid: String) {
        if (!guard(requestId)) return
        val ok = manager.selectWriteCharacteristic(serviceUuid, characteristicUuid)
        dispatch(
            requestId,
            JSONObject().put("success", ok).put("selected", ok),
        )
    }

    @android.webkit.JavascriptInterface
    fun testPrint(requestId: String) {
        if (!guard(requestId)) return
        scope.launch(Dispatchers.Main) {
            try {
                manager.testPrint()
                dispatch(requestId, JSONObject().put("success", true).put("submitted", true))
            } catch (e: Exception) {
                dispatch(requestId, JSONObject().put("success", false).put("error", e.message))
            }
        }
    }

    @android.webkit.JavascriptInterface
    fun printLabel(requestId: String, cpclData: String) {
        if (!guard(requestId)) return
        scope.launch(Dispatchers.Main) {
            try {
                manager.printCpcl(cpclData)
                dispatch(requestId, JSONObject().put("success", true).put("submitted", true))
            } catch (e: Exception) {
                dispatch(requestId, JSONObject().put("success", false).put("error", e.message))
            }
        }
    }

    @android.webkit.JavascriptInterface
    fun getConnectionStatus(): String = manager.getConnectionStatus().toJson().toString()

    @android.webkit.JavascriptInterface
    fun getServiceHints(): String {
        val arr = JSONArray()
        SEZNIK_SERVICE_HINTS.forEach { arr.put(it.toString()) }
        return arr.toString()
    }

    private fun guard(requestId: String): Boolean {
        if (!isTrustedOrigin()) {
            dispatch(requestId, error = "Untrusted origin — bridge disabled")
            return false
        }
        if (!BlePermissionHelper.hasAll(activity)) {
            dispatch(requestId, error = "Bluetooth permissions not granted")
            return false
        }
        return true
    }

    private fun isTrustedOrigin(): Boolean {
        val url = webView.url ?: return false
        return try {
            val host = URI(url).host?.lowercase() ?: return false
            host == "veggietokri.com" || host.endsWith(".veggietokri.com")
        } catch (_: Exception) {
            false
        }
    }

    private fun dispatch(requestId: String, payload: JSONObject? = null, error: String? = null) {
        val body = payload ?: JSONObject()
        if (error != null) {
            body.put("success", false)
            body.put("error", error)
        }
        val json = body.toString()
        val safeId = requestId.replace("'", "")
        val script = "try{$JS_DISPATCH('$safeId',$json);}catch(e){console.error('[VtBle]',e);}"
        webView.post { webView.evaluateJavascript(script, null) }
    }

    fun onPermissionsResult(granted: Boolean) {
        webView.evaluateJavascript(
            "window.AtLabelPrintNative && window.AtLabelPrintNative._onPermissionsResult($granted)",
            null,
        )
    }

    private val REQ_BLE_PERMS = 9192
}