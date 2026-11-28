package com.veggietokri.app

import android.webkit.JavascriptInterface
import androidx.swiperefreshlayout.widget.SwipeRefreshLayout

/**
 * Reference bridge for the production WebView wrapper (not compiled in this scaffold).
 * Register on the WebView: addJavascriptInterface(DeliveryModalWebBridge(swipeRefresh), "VeggieTokriAndroid")
 */
class DeliveryModalWebBridge(
    private val swipeRefresh: SwipeRefreshLayout?
) {
    @JavascriptInterface
    fun setPullToRefreshEnabled(enabled: Boolean) {
        swipeRefresh?.post { swipeRefresh.isEnabled = enabled }
    }
}