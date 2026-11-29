package com.hexalogic.veggietokri.ble

import android.annotation.SuppressLint
import android.bluetooth.BluetoothAdapter
import android.bluetooth.BluetoothDevice
import android.bluetooth.BluetoothGatt
import android.bluetooth.BluetoothGattCallback
import android.bluetooth.BluetoothGattCharacteristic
import android.bluetooth.BluetoothGattService
import android.bluetooth.BluetoothManager
import android.bluetooth.BluetoothProfile
import android.bluetooth.le.BluetoothLeScanner
import android.bluetooth.le.ScanCallback
import android.bluetooth.le.ScanResult
import android.bluetooth.le.ScanSettings
import android.content.Context
import android.content.SharedPreferences
import android.os.Build
import android.os.Handler
import android.os.Looper
import android.util.Log
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job

import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import kotlinx.coroutines.suspendCancellableCoroutine
import kotlinx.coroutines.withContext
import java.util.UUID
import java.util.concurrent.ConcurrentHashMap
import kotlin.coroutines.resume
import kotlin.coroutines.resumeWithException

/**
 * Native Seznik / generic BLE CPCL writer. Discovers services; does not hardcode FF02.
 */
class BlePrintManager(private val context: Context) {

    companion object {
        private const val TAG = "VtBlePrint"
        private const val PREFS = "vt_ble_print_prefs"
        private const val KEY_WRITE = "write_char_key"
        private const val CHUNK_DEFAULT = 180
        private const val CONNECT_TIMEOUT_MS = 20_000L
        private const val SCAN_TIMEOUT_MS = 12_000L
        val SEZNIK_SERVICE_HINTS: List<UUID> = listOf(
            UUID.fromString("0000ff00-0000-1000-8000-00805f9b34fb"),
            UUID.fromString("0000fee7-0000-1000-8000-00805f9b34fb"),
            UUID.fromString("000018f0-0000-1000-8000-00805f9b34fb"),
            UUID.fromString("e7810a71-73ae-499d-8c15-faa9aef0c3f2"),
            UUID.fromString("49535343-fe7d-4ae5-8fa9-9fafd205e455"),
        )
    }

    interface LogListener {
        fun onLog(line: String)
    }

    private val mainHandler = Handler(Looper.getMainLooper())
    private val scope = CoroutineScope(Dispatchers.IO + Job())
    private val prefs: SharedPreferences = context.getSharedPreferences(PREFS, Context.MODE_PRIVATE)
    private val bluetoothManager: BluetoothManager? =
        context.getSystemService(Context.BLUETOOTH_SERVICE) as? BluetoothManager
    private val adapter: BluetoothAdapter? = bluetoothManager?.adapter

    private var gatt: BluetoothGatt? = null
    private var connectedDevice: BluetoothDevice? = null
    private var connectionState: String = "disconnected"
    private var lastError: String = ""
    private var mtu: Int = 23
    private var writeCharacteristic: BluetoothGattCharacteristic? = null
    private var writeKey: String = ""
    private val servicesCache = mutableListOf<BleServiceInfo>()
    private val writeCandidates = mutableListOf<BleCharacteristicInfo>()
    private val scanResults = ConcurrentHashMap<String, BleDeviceItem>()
    private var logListener: LogListener? = null
  @Volatile private var printInFlight = false

    fun setLogListener(listener: LogListener?) {
        logListener = listener
    }

    fun log(line: String) {
        Log.i(TAG, line)
        mainHandler.post { logListener?.onLog(line) }
    }

    fun isBluetoothAvailable(): Boolean = adapter != null

    fun getAdapterEnabled(): Boolean = adapter?.isEnabled == true

    fun getConnectionStatus(): BleConnectionStatus = BleConnectionStatus(
        state = connectionState,
        deviceName = connectedDevice?.name ?: "",
        deviceAddress = connectedDevice?.address ?: "",
        gattConnected = gatt?.let { bluetoothManager?.getConnectionState(connectedDevice, BluetoothProfile.GATT) == BluetoothProfile.STATE_CONNECTED } == true,
        selectedWriteKey = writeKey,
        lastError = lastError,
        mtu = mtu,
    )

    fun getServices(): List<BleServiceInfo> = servicesCache.toList()

    fun getWriteCandidates(): List<BleCharacteristicInfo> = writeCandidates.toList()

    @SuppressLint("MissingPermission")
    fun stopScan() {
        try {
            adapter?.bluetoothLeScanner?.stopScan(scanCallback)
        } catch (e: Exception) {
            log("stopScan: ${e.message}")
        }
    }

    private val scanCallback = object : ScanCallback() {
        override fun onScanResult(callbackType: Int, result: ScanResult?) {
            val dev = result?.device ?: return
            val name = dev.name ?: "Unknown"
            if (name.isBlank() && result.rssi == 0) return
            val item = BleDeviceItem(dev.address, name, result.rssi)
            scanResults[dev.address] = item
        }

        override fun onScanFailed(errorCode: Int) {
            lastError = "Scan failed: $errorCode"
            log(lastError)
            connectionState = "failed"
        }
    }

    @SuppressLint("MissingPermission")
    suspend fun scanDevices(): List<BleDeviceItem> = withContext(Dispatchers.Main) {
        if (adapter == null || !adapter!!.isEnabled) {
            throw IllegalStateException("Bluetooth adapter unavailable or disabled.")
        }
        scanResults.clear()
        connectionState = "scanning"
        log("BLE scan start")
        val scanner: BluetoothLeScanner = adapter!!.bluetoothLeScanner
        val settings = ScanSettings.Builder()
            .setScanMode(ScanSettings.SCAN_MODE_LOW_LATENCY)
            .build()
        scanner.startScan(null, settings, scanCallback)
        delay(SCAN_TIMEOUT_MS)
        scanner.stopScan(scanCallback)
        connectionState = "disconnected"
        val list = scanResults.values.sortedBy { it.name }
        log("BLE scan found ${list.size} device(s)")
        list
    }

    @SuppressLint("MissingPermission")
    suspend fun connect(address: String): BleConnectionStatus = withContext(Dispatchers.Main) {
        if (adapter == null || !adapter!!.isEnabled) {
            throw IllegalStateException("Bluetooth disabled.")
        }
        connectionState = "connecting"
        lastError = ""
        log("connect($address)")
        disconnect()
        val device = adapter!!.getRemoteDevice(address)
        connectedDevice = device
        val status = suspendCancellableCoroutine { cont ->
            var finished = false
            val callback = object : BluetoothGattCallback() {
                override fun onConnectionStateChange(gatt: BluetoothGatt, status: Int, newState: Int) {
                    when (newState) {
                        BluetoothProfile.STATE_CONNECTED -> {
                            log("GATT connected mtu negotiate")
                            gatt.requestMtu(512)
                        }
                        BluetoothProfile.STATE_DISCONNECTED -> {
                            connectionState = "disconnected"
                            if (!finished) {
                                finished = true
                                if (status == BluetoothGatt.GATT_SUCCESS) {
                                    cont.resumeWithException(
                                        IllegalStateException("GATT disconnected during connect (status=$status)"),
                                    )
                                } else {
                                    cont.resumeWithException(
                                        IllegalStateException("GATT connect failed status=$status"),
                                    )
                                }
                            }
                        }
                    }
                    if (status != BluetoothGatt.GATT_SUCCESS && newState != BluetoothProfile.STATE_CONNECTED) {
                        lastError = "Connection state error status=$status"
                    }
                }

                override fun onMtuChanged(gatt: BluetoothGatt, mtuSize: Int, status: Int) {
                    mtu = if (status == BluetoothGatt.GATT_SUCCESS) mtuSize - 3 else 20
                    log("MTU=$mtuSize payload~$mtu")
                    gatt.discoverServices()
                }

                override fun onServicesDiscovered(gatt: BluetoothGatt, status: Int) {
                    if (status != BluetoothGatt.GATT_SUCCESS) {
                        if (!finished) {
                            finished = true
                            cont.resumeWithException(
                                IllegalStateException("discoverServices failed status=$status"),
                            )
                        }
                        return
                    }
                    processDiscoveredServices(gatt)
                    pickDefaultWriteCharacteristic()
                    connectionState = "connected"
                    if (!finished) {
                        finished = true
                        cont.resume(getConnectionStatus())
                    }
                }
            }
            gatt = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
                device.connectGatt(context, false, callback, BluetoothDevice.TRANSPORT_LE)
            } else {
                @Suppress("DEPRECATION")
                device.connectGatt(context, false, callback)
            }
            mainHandler.postDelayed({
                if (!finished) {
                    finished = true
                    cont.resumeWithException(IllegalStateException("GATT connect timeout"))
                }
            }, CONNECT_TIMEOUT_MS)
            cont.invokeOnCancellation { disconnect() }
        }
        status
    }

    private fun processDiscoveredServices(gatt: BluetoothGatt) {
        servicesCache.clear()
        writeCandidates.clear()
        val services = gatt.services ?: emptyList()
        log("discovered ${services.size} service(s)")
        for (service in services) {
            val chars = mutableListOf<BleCharacteristicInfo>()
            for (ch in service.characteristics) {
                val props = ch.properties
                val propList = mutableListOf<String>()
                if (props and BluetoothGattCharacteristic.PROPERTY_READ != 0) propList.add("read")
                if (props and BluetoothGattCharacteristic.PROPERTY_WRITE != 0) propList.add("write")
                if (props and BluetoothGattCharacteristic.PROPERTY_WRITE_NO_RESPONSE != 0) {
                    propList.add("writeWithoutResponse")
                }
                if (props and BluetoothGattCharacteristic.PROPERTY_NOTIFY != 0) propList.add("notify")
                if (props and BluetoothGattCharacteristic.PROPERTY_INDICATE != 0) propList.add("indicate")
                val canWrite = props and BluetoothGattCharacteristic.PROPERTY_WRITE != 0
                val canWnr = props and BluetoothGattCharacteristic.PROPERTY_WRITE_NO_RESPONSE != 0
                val info = BleCharacteristicInfo(
                    serviceUuid = service.uuid.toString(),
                    uuid = ch.uuid.toString(),
                    properties = propList,
                    canWrite = canWrite,
                    canWriteNoResponse = canWnr,
                    canNotify = props and BluetoothGattCharacteristic.PROPERTY_NOTIFY != 0
                        || props and BluetoothGattCharacteristic.PROPERTY_INDICATE != 0,
                )
                chars.add(info)
                if (canWrite || canWnr) {
                    writeCandidates.add(info)
                }
            }
            servicesCache.add(BleServiceInfo(service.uuid.toString(), chars))
        }
    }

    private fun pickDefaultWriteCharacteristic() {
        val saved = prefs.getString(KEY_WRITE, "") ?: ""
        val pick = when {
            saved.isNotBlank() -> writeCandidates.find { charKey(it) == saved }
            else -> writeCandidates.firstOrNull { it.serviceUuid.contains("49535343", true) }
                ?: writeCandidates.firstOrNull()
        }
        if (pick != null) {
            selectWriteCharacteristic(pick.serviceUuid, pick.uuid)
        }
    }

    private fun charKey(info: BleCharacteristicInfo): String =
        "${info.serviceUuid}|${info.uuid}".lowercase()

    @SuppressLint("MissingPermission")
    fun selectWriteCharacteristic(serviceUuid: String, characteristicUuid: String): Boolean {
        val g = gatt ?: return false
        val service = g.getService(UUID.fromString(serviceUuid)) ?: return false
        val ch = service.getCharacteristic(UUID.fromString(characteristicUuid)) ?: return false
        val props = ch.properties
        if (props and BluetoothGattCharacteristic.PROPERTY_WRITE == 0
            && props and BluetoothGattCharacteristic.PROPERTY_WRITE_NO_RESPONSE == 0
        ) {
            return false
        }
        writeCharacteristic = ch
        writeKey = "${serviceUuid}|${characteristicUuid}".lowercase()
        prefs.edit().putString(KEY_WRITE, writeKey).apply()
        log("selected write $writeKey")
        return true
    }

    @SuppressLint("MissingPermission")
    fun disconnect() {
        printInFlight = false
        try {
            gatt?.disconnect()
            gatt?.close()
        } catch (e: Exception) {
            log("disconnect: ${e.message}")
        }
        gatt = null
        writeCharacteristic = null
        connectedDevice = null
        connectionState = "disconnected"
        log("disconnected")
    }

    suspend fun testPrint(): Unit = printCpcl(TEST_CPCL)

    suspend fun printCpcl(cpcl: String): Unit = withContext(Dispatchers.IO) {
        if (printInFlight) {
            throw IllegalStateException("Print already in progress.")
        }
        val ch = writeCharacteristic ?: throw IllegalStateException("No write characteristic selected.")
        val g = gatt ?: throw IllegalStateException("GATT not connected.")
        printInFlight = true
        connectionState = "printing"
        try {
            val bytes = cpcl.toByteArray(Charsets.US_ASCII)
            val chunkSize = mtu.coerceAtLeast(20).coerceAtMost(512)
            var offset = 0
            while (offset < bytes.size) {
                val end = (offset + chunkSize).coerceAtMost(bytes.size)
                val slice = bytes.copyOfRange(offset, end)
                val written = writeChunk(g, ch, slice)
                if (!written) {
                    throw IllegalStateException("BLE write failed at offset $offset")
                }
                offset = end
                delay(if (ch.writeType == BluetoothGattCharacteristic.WRITE_TYPE_NO_RESPONSE) 35L else 20L)
            }
            connectionState = "submitted"
            log("CPCL submitted ${bytes.size} bytes (not physical print confirmation)")
        } finally {
            printInFlight = false
            if (connectionState == "printing") connectionState = "connected"
        }
    }

    @SuppressLint("MissingPermission")
    private fun writeChunk(gatt: BluetoothGatt, ch: BluetoothGattCharacteristic, data: ByteArray): Boolean {
        ch.writeType = if (ch.properties and BluetoothGattCharacteristic.PROPERTY_WRITE_NO_RESPONSE != 0) {
            BluetoothGattCharacteristic.WRITE_TYPE_NO_RESPONSE
        } else {
            BluetoothGattCharacteristic.WRITE_TYPE_DEFAULT
        }
        return if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            gatt.writeCharacteristic(ch, data, ch.writeType) == BluetoothGatt.GATT_SUCCESS
        } else {
            @Suppress("DEPRECATION")
            ch.value = data
            @Suppress("DEPRECATION")
            gatt.writeCharacteristic(ch)
        }
    }

    private val TEST_CPCL =
        "! 0 203 203 240 1\r\nT 7 0 20 30 VT TEST\r\nT 0 0 20 60 Native BLE\r\nFORM\r\nPRINT\r\n"
}