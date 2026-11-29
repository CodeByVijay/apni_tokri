/**
 * Web Bluetooth GATT layer with discovery for CPCL write channels.
 */
(function (global) {
    'use strict';

    var STORAGE_KEY_CHAR = 'vt_label_ble_char_v1';
    var STORAGE_KEY_DPI = 'vt_label_ble_dpi_v1';

    var CANDIDATE_SERVICE_HINTS = [
        '49535343-fe7d-4ae5-8fa9-9fafd205e455',
        '0000ff00-0000-1000-8000-00805f9b34fb',
        '0000fee7-0000-1000-8000-00805f9b34fb',
        'e7810a71-73ae-499d-8c15-faa9aef0c3f2',
        '000018f0-0000-1000-8000-00805f9b34fb',
    ];

    var state = {
        device: null,
        server: null,
        characteristic: null,
        writeCandidates: [],
        connectionState: 'disconnected',
        lastError: '',
    };

    function isSupported() {
        return typeof navigator !== 'undefined' && !!navigator.bluetooth;
    }

    function isSecureContextOk() {
        return typeof window !== 'undefined' && window.isSecureContext === true;
    }

    function normUuid(u) {
        return String(u || '').toLowerCase();
    }

    function charKey(c) {
        return normUuid(c.service.uuid) + '|' + normUuid(c.uuid);
    }

    function setState(next) {
        state.connectionState = next;
    }

    function loadSavedCharKey() {
        try {
            return localStorage.getItem(STORAGE_KEY_CHAR) || '';
        } catch (e) {
            return '';
        }
    }

    function saveCharKey(key) {
        try {
            if (key) localStorage.setItem(STORAGE_KEY_CHAR, key);
        } catch (e) { /* ignore */ }
    }

    function loadSavedDpi() {
        try {
            var v = parseInt(localStorage.getItem(STORAGE_KEY_DPI), 10);
            return v >= 180 && v <= 300 ? v : 203;
        } catch (e) {
            return 203;
        }
    }

    function saveDpi(dpi) {
        try {
            localStorage.setItem(STORAGE_KEY_DPI, String(dpi));
        } catch (e) { /* ignore */ }
    }

    function disconnect() {
        state.characteristic = null;
        state.writeCandidates = [];
        if (state.device && state.device.gatt && state.device.gatt.connected) {
            try {
                state.device.gatt.disconnect();
            } catch (e) { /* ignore */ }
        }
        state.device = null;
        state.server = null;
        setState('disconnected');
    }

    function onDeviceDisconnect() {
        state.characteristic = null;
        setState('disconnected');
    }

    /**
     * @returns {Promise<BluetoothDevice>}
     */
    function connect() {
        if (!isSupported()) {
            return Promise.reject(new Error('Web Bluetooth is not available in this browser.'));
        }
        if (!isSecureContextOk()) {
            return Promise.reject(new Error('Bluetooth requires HTTPS.'));
        }
        setState('connecting');
        var optionalServices = CANDIDATE_SERVICE_HINTS.slice();
        optionalServices.push('battery_service', 'device_information');
        return navigator.bluetooth.requestDevice({
            optionalServices: optionalServices,
            acceptAllDevices: true,
        }).then(function (device) {
            state.device = device;
            device.addEventListener('gattserverdisconnected', onDeviceDisconnect);
            return device.gatt.connect();
        }).then(function (server) {
            state.server = server;
            setState('connected');
            return discoverWriteCharacteristics();
        }).then(function () {
            return state.device;
        }).catch(function (err) {
            setState('error');
            state.lastError = err && err.message ? err.message : 'Connection failed';
            throw err;
        });
    }

    function discoverWriteCharacteristics() {
        state.writeCandidates = [];
        if (!state.server) {
            return Promise.resolve([]);
        }
        return state.server.getPrimaryServices().then(function (services) {
            var tasks = services.map(function (service) {
                return service.getCharacteristics().then(function (chars) {
                    chars.forEach(function (ch) {
                        var props = ch.properties || {};
                        if (props.write || props.writeWithoutResponse) {
                            state.writeCandidates.push({
                                serviceUuid: service.uuid,
                                characteristicUuid: ch.uuid,
                                write: !!props.write,
                                writeWithoutResponse: !!props.writeWithoutResponse,
                                key: charKey({ service: service, uuid: ch.uuid }),
                                label: service.uuid.slice(0, 8) + '… / ' + ch.uuid.slice(0, 8) + '…',
                            });
                        }
                    });
                }).catch(function () { /* service locked */ });
            });
            return Promise.all(tasks);
        }).then(function () {
            var saved = loadSavedCharKey();
            var picked = null;
            if (saved) {
                picked = state.writeCandidates.find(function (c) { return c.key === saved; });
            }
            if (!picked && state.writeCandidates.length) {
                picked = state.writeCandidates.find(function (c) {
                    return normUuid(c.serviceUuid).indexOf('49535343') === 0;
                }) || state.writeCandidates[0];
            }
            if (picked) {
                return selectCharacteristicByKey(picked.key);
            }
            return null;
        });
    }

    function listCandidates() {
        return state.writeCandidates.slice();
    }

    function selectCharacteristicByKey(key) {
        if (!state.server || !key) {
            return Promise.reject(new Error('No GATT server.'));
        }
        var entry = state.writeCandidates.find(function (c) { return c.key === key; });
        if (!entry) {
            return Promise.reject(new Error('Unknown characteristic.'));
        }
        return state.server.getPrimaryService(entry.serviceUuid).then(function (service) {
            return service.getCharacteristic(entry.characteristicUuid);
        }).then(function (ch) {
            state.characteristic = ch;
            saveCharKey(key);
            return ch;
        });
    }

    function sleep(ms) {
        return new Promise(function (resolve) { setTimeout(resolve, ms); });
    }

  /**
   * Split buffer into BLE writes with conservative chunk size.
   * @param {Uint8Array} data
   */
    function writeCpcl(data) {
        if (!state.characteristic) {
            return Promise.reject(new Error('No write channel selected. Connect and pick a characteristic.'));
        }
        var ch = state.characteristic;
        var props = ch.properties || {};
        var chunkSize = 180;
        var useWithoutResponse = !!props.writeWithoutResponse;
        var offset = 0;
        setState('printing');

        function writeNext() {
            if (offset >= data.length) {
                setState('submitted');
                return Promise.resolve();
            }
            var slice = data.slice(offset, offset + chunkSize);
            offset += slice.length;
            var p;
            if (useWithoutResponse) {
                p = ch.writeValueWithoutResponse(slice);
            } else if (props.write) {
                p = ch.writeValueWithResponse(slice);
            } else {
                return Promise.reject(new Error('Characteristic is not writable.'));
            }
            return p.then(function () {
                return sleep(useWithoutResponse ? 35 : 15);
            }).then(writeNext);
        }

        return writeNext().catch(function (err) {
            setState('error');
            state.lastError = err && err.message ? err.message : 'Write failed';
            throw err;
        });
    }

    function getState() {
        return {
            connectionState: state.connectionState,
            deviceName: state.device && state.device.name ? state.device.name : '',
            lastError: state.lastError,
            hasCharacteristic: !!state.characteristic,
            savedDpi: loadSavedDpi(),
        };
    }

    global.AtLabelBle = {
        isSupported: isSupported,
        isSecureContextOk: isSecureContextOk,
        connect: connect,
        disconnect: disconnect,
        discoverWriteCharacteristics: discoverWriteCharacteristics,
        listCandidates: listCandidates,
        selectCharacteristicByKey: selectCharacteristicByKey,
        writeCpcl: writeCpcl,
        getState: getState,
        saveDpi: saveDpi,
        loadSavedDpi: loadSavedDpi,
    };
})(typeof window !== 'undefined' ? window : globalThis);