package com.hexalogic.veggietokri.web

import android.webkit.JavascriptInterface
import androidx.swiperefreshlayout.widget.SwipeRefreshLayout

class DeliveryModalWebBridge(
    private val swipeRefresh: SwipeRefreshLayout?,
) {
    @JavascriptInterface
    fun setPullToRefreshEnabled(enabled: Boolean) {
        swipeRefresh?.post { swipeRefresh.isEnabled = enabled }
    }
}