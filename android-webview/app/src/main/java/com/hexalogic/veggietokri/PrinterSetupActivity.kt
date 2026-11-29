package com.hexalogic.veggietokri

import android.os.Bundle
import android.widget.ArrayAdapter
import android.widget.Toast
import androidx.appcompat.app.AppCompatActivity
import androidx.lifecycle.lifecycleScope
import com.hexalogic.veggietokri.ble.BlePermissionHelper
import com.hexalogic.veggietokri.ble.BlePrintManager
import com.hexalogic.veggietokri.databinding.ActivityPrinterSetupBinding
import kotlinx.coroutines.launch

/**
 * Native admin helper for BLE diagnosis (scan, connect, test VT TEST).
 */
class PrinterSetupActivity : AppCompatActivity() {

    private lateinit var binding: ActivityPrinterSetupBinding
    private lateinit var manager: BlePrintManager
    private var devices: List<Pair<String, String>> = emptyList()

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        binding = ActivityPrinterSetupBinding.inflate(layoutInflater)
        setContentView(binding.root)
        manager = BlePrintManager(applicationContext)
        manager.setLogListener { line -> appendLog(line) }

        binding.btnPermissions.setOnClickListener {
            if (!BlePermissionHelper.hasAll(this)) {
                BlePermissionHelper.request(this, 4401)
            } else {
                toast("Permissions already granted")
            }
        }
        binding.btnScan.setOnClickListener { scan() }
        binding.btnConnect.setOnClickListener { connectSelected() }
        binding.btnDisconnect.setOnClickListener {
            manager.disconnect()
            appendLog("Disconnected")
        }
        binding.btnTest.setOnClickListener {
            lifecycleScope.launch {
                try {
                    manager.testPrint()
                    toast("VT TEST submitted — confirm on printer")
                } catch (e: Exception) {
                    toast(e.message ?: "Test failed")
                }
            }
        }
    }

    private fun scan() {
        if (!BlePermissionHelper.hasAll(this)) {
            toast("Grant Bluetooth permissions first")
            return
        }
        lifecycleScope.launch {
            try {
                val found = manager.scanDevices()
                devices = found.map { it.address to (it.name.ifBlank { it.address }) }
                val names = devices.map { it.second }
                binding.listDevices.adapter = ArrayAdapter(this@PrinterSetupActivity, android.R.layout.simple_list_item_single_choice, names)
                binding.listDevices.choiceMode = android.widget.ListView.CHOICE_MODE_SINGLE
                appendLog("Scan: ${devices.size} device(s)")
            } catch (e: Exception) {
                appendLog("Scan failed: ${e.message}")
            }
        }
    }

    private fun connectSelected() {
        val idx = binding.listDevices.checkedItemPosition
        if (idx < 0 || idx >= devices.size) {
            toast("Select a device")
            return
        }
        val address = devices[idx].first
        lifecycleScope.launch {
            try {
                val status = manager.connect(address)
                appendLog("Connected: ${status.deviceName} gatt=${status.gattConnected}")
                appendLog("Writable chars: ${manager.getWriteCandidates().size}")
            } catch (e: Exception) {
                appendLog("Connect failed: ${e.message}")
            }
        }
    }

    private fun appendLog(line: String) {
        binding.logOutput.append(line)
        binding.logOutput.append('\n')
    }

    private fun toast(msg: String) {
        Toast.makeText(this, msg, Toast.LENGTH_SHORT).show()
    }
}