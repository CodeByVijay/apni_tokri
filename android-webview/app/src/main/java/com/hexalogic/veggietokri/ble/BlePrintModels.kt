package com.hexalogic.veggietokri.ble

import org.json.JSONArray
import org.json.JSONObject

data class BleDeviceItem(
    val address: String,
    val name: String,
    val rssi: Int = 0,
)

data class BleCharacteristicInfo(
    val serviceUuid: String,
    val uuid: String,
    val properties: List<String>,
    val canWrite: Boolean,
    val canWriteNoResponse: Boolean,
    val canNotify: Boolean,
) {
    fun toJson(): JSONObject = JSONObject()
        .put("serviceUuid", serviceUuid)
        .put("uuid", uuid)
        .put("properties", JSONArray(properties))
        .put("write", canWrite)
        .put("writeWithoutResponse", canWriteNoResponse)
        .put("notify", canNotify)
}

data class BleServiceInfo(
    val uuid: String,
    val characteristics: List<BleCharacteristicInfo>,
) {
    fun toJson(): JSONObject = JSONObject()
        .put("uuid", uuid)
        .put("characteristics", JSONArray(characteristics.map { it.toJson() }))
}

data class BleConnectionStatus(
    val state: String,
    val deviceName: String = "",
    val deviceAddress: String = "",
    val gattConnected: Boolean = false,
    val selectedWriteKey: String = "",
    val lastError: String = "",
    val mtu: Int = 23,
) {
    fun toJson(): JSONObject = JSONObject()
        .put("state", state)
        .put("deviceName", deviceName)
        .put("deviceAddress", deviceAddress)
        .put("gattConnected", gattConnected)
        .put("selectedWriteKey", selectedWriteKey)
        .put("lastError", lastError)
        .put("mtu", mtu)
}