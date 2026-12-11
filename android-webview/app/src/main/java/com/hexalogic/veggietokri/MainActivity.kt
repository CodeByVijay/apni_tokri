package com.hexalogic.veggietokri

import android.os.Bundle
import android.webkit.WebChromeClient
import android.webkit.WebSettings
import android.webkit.WebView
import android.webkit.WebViewClient
import androidx.activity.enableEdgeToEdge
import androidx.appcompat.app.AppCompatActivity
import androidx.core.graphics.Insets
import androidx.core.view.ViewCompat
import androidx.core.view.WindowInsetsCompat
import androidx.lifecycle.lifecycleScope
import androidx.swiperefreshlayout.widget.SwipeRefreshLayout
import com.hexalogic.veggietokri.ble.BlePermissionHelper
import com.hexalogic.veggietokri.ble.BlePrintManager
import com.hexalogic.veggietokri.bridge.VeggieTokriBluetoothBridge
import com.hexalogic.veggietokri.databinding.ActivityMainBinding
import com.hexalogic.veggietokri.web.DeliveryModalWebBridge

class MainActivity : AppCompatActivity() {

    private lateinit var binding: ActivityMainBinding
    private lateinit var bleManager: BlePrintManager
    private lateinit var bluetoothBridge: VeggieTokriBluetoothBridge

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        enableEdgeToEdge()
        binding = ActivityMainBinding.inflate(layoutInflater)
        setContentView(binding.root)
        ViewCompat.setOnApplyWindowInsetsListener(binding.root) { view, insets ->
            val handledTypes = WindowInsetsCompat.Type.systemBars() or
                WindowInsetsCompat.Type.displayCutout() or WindowInsetsCompat.Type.ime()
            val padding = insets.getInsets(handledTypes)
            view.setPadding(padding.left, padding.top, padding.right, padding.bottom)
            WindowInsetsCompat.Builder(insets).setInsets(handledTypes, Insets.NONE).build()
        }
        ViewCompat.requestApplyInsets(binding.root)

        bleManager = BlePrintManager(applicationContext)
        setupWebView(binding.webView, binding.swipeRefresh)
    }

    private fun setupWebView(webView: WebView, swipeRefresh: SwipeRefreshLayout) {
        webView.settings.javaScriptEnabled = true
        webView.settings.domStorageEnabled = true
        webView.settings.mixedContentMode = WebSettings.MIXED_CONTENT_NEVER_ALLOW
        webView.webChromeClient = WebChromeClient()

        webView.addJavascriptInterface(
            DeliveryModalWebBridge(swipeRefresh),
            "VeggieTokriAndroid",
        )
        bluetoothBridge = VeggieTokriBluetoothBridge(webView, this, bleManager, lifecycleScope)
        webView.addJavascriptInterface(bluetoothBridge, VeggieTokriBluetoothBridge.INTERFACE_NAME)

        swipeRefresh.setOnRefreshListener {
            webView.reload()
        }
        webView.webViewClient = object : WebViewClient() {
            override fun onPageFinished(view: WebView?, url: String?) {
                swipeRefresh.isRefreshing = false
            }
        }

        val startUrl = BuildConfig.STORE_ORIGIN + "/"
        webView.loadUrl(startUrl)
    }

    override fun onRequestPermissionsResult(
        requestCode: Int,
        permissions: Array<out String>,
        grantResults: IntArray,
    ) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults)
        val granted = BlePermissionHelper.hasAll(this)
        bluetoothBridge.onPermissionsResult(granted)
    }

    override fun onDestroy() {
        bleManager.disconnect()
        bleManager.stopScan()
        super.onDestroy()
    }
}
