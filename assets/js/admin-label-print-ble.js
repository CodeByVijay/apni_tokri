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
        '00001800-0000-1000-8000-00805f9b34fb',
        '00001801-0000-1000-8000-00805f9b34fb',
    ];

    /** @type {'disconnected'|'discovering'|'selected'|'connecting'|'connected'|'failed'|'printing'|'submitted'} */
    var STATE_DISCONNECTED = 'disconnected';
    var STATE_DISCOVERING = 'discovering';
    var STATE_SELECTED = 'selected';
    var STATE_CONNECTING = 'connecting';
    var STATE_CONNECTED = 'connected';
    var STATE_FAILED = 'failed';
    var STATE_PRINTING = 'printing';
    var STATE_SUBMITTED = 'submitted';

    var state = {
        device: null,
        server: null,
        characteristic: null,
        writeCandidates: [],
        connectionState: STATE_DISCONNECTED,
        lastError: '',
        lastErrorDetail: null,
        deviceMeta: null,
        connectInFlight: false,
        disconnectListener: null,
    };

    /** @type {Array<{ts: string, phase: string, ok: boolean, detail: object, error: object|null}>} */
    var connectionLog = [];

    /** @type {null|function(string, object)} */
    var onStateChangeHook = null;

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

    function nowIso() {
        return new Date().toISOString();
    }

    /**
     * @param {unknown} err
     * @returns {{ name: string, message: string, stack: string, raw: string }}
     */
    function serializeError(err) {
        if (!err) {
            return { name: 'Error', message: 'Unknown error', stack: '', raw: '' };
        }
        var e = /** @type {{ name?: string, message?: string, stack?: string, toString?: function(): string }} */ (err);
        return {
            name: e.name || 'Error',
            message: e.message || String(err),
            stack: e.stack || '',
            raw: typeof e.toString === 'function' ? e.toString() : String(err),
        };
    }

    function logPhase(phase, ok, detail, err) {
        var entry = {
            ts: nowIso(),
            phase: phase,
            ok: !!ok,
            detail: detail || {},
            error: err ? serializeError(err) : null,
        };
        connectionLog.push(entry);
        if (connectionLog.length > 40) {
            connectionLog.shift();
        }
        return entry;
    }

    function deviceSnapshot(device) {
        if (!device) {
            return null;
        }
        var gatt = device.gatt || null;
        return {
            name: device.name || '',
            id: device.id || '',
            gattConnected: !!(gatt && gatt.connected),
        };
    }

    function setState(next) {
        state.connectionState = next;
        if (typeof onStateChangeHook === 'function') {
            try {
                onStateChangeHook(next, getState());
            } catch (e) { /* ignore */ }
        }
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

    function removeDisconnectListener() {
        if (state.device && state.disconnectListener) {
            try {
                state.device.removeEventListener('gattserverdisconnected', state.disconnectListener);
            } catch (e) { /* ignore */ }
        }
        state.disconnectListener = null;
    }

    function onDeviceDisconnect() {
        logPhase('gattserverdisconnected', true, {
            device: deviceSnapshot(state.device),
        }, null);
        state.characteristic = null;
        state.server = null;
        if (state.connectionState !== STATE_PRINTING && state.connectionState !== STATE_SUBMITTED) {
            setState(STATE_DISCONNECTED);
        }
    }

    function attachDisconnectListener(device) {
        removeDisconnectListener();
        state.disconnectListener = onDeviceDisconnect;
        device.addEventListener('gattserverdisconnected', state.disconnectListener);
    }

    /**
     * Release GATT session; does not clear connection log.
     */
    function disconnect() {
        if (state.connectInFlight) {
            logPhase('disconnect', false, { reason: 'connect_in_flight' }, null);
        }
        state.connectInFlight = false;
        state.characteristic = null;
        state.writeCandidates = [];
        state.lastErrorDetail = null;
        state.lastError = '';
        if (state.device && state.device.gatt) {
            try {
                if (state.device.gatt.connected) {
                    state.device.gatt.disconnect();
                }
            } catch (e) {
                logPhase('disconnect', false, {}, e);
            }
        }
        removeDisconnectListener();
        state.device = null;
        state.server = null;
        state.deviceMeta = null;
        setState(STATE_DISCONNECTED);
        logPhase('disconnect', true, { cleared: true }, null);
    }

    function sleep(ms) {
        return new Promise(function (resolve) { setTimeout(resolve, ms); });
    }

    function optionalServicesList() {
        var list = CANDIDATE_SERVICE_HINTS.slice();
        list.push('battery_service', 'device_information');
        return list;
    }

    function failConnect(err, phase) {
        var ser = serializeError(err);
        state.lastError = ser.message;
        state.lastErrorDetail = { phase: phase, error: ser };
        setState(STATE_FAILED);
        logPhase(phase, false, { device: deviceSnapshot(state.device) }, err);
        state.connectInFlight = false;
        return Promise.reject(err);
    }

    /**
     * @returns {Promise<BluetoothRemoteGATTServer>}
     */
    function gattConnect(device) {
        if (!device || !device.gatt) {
            return Promise.reject(new Error('Device has no GATT interface.'));
        }
        if (device.gatt.connected) {
            logPhase('gatt.connect', true, {
                device: deviceSnapshot(device),
                note: 'already_connected',
            }, null);
            return Promise.resolve(device.gatt);
        }
        setState(STATE_CONNECTING);
        logPhase('gatt.connect', true, { device: deviceSnapshot(device), attempt: 1 }, null);

        function attempt(n) {
            return device.gatt.connect().catch(function (err) {
                logPhase('gatt.connect', false, { device: deviceSnapshot(device), attempt: n }, err);
                if (n < 3 && device.gatt && !device.gatt.connected) {
                    return sleep(400 + n * 350).then(function () {
                        logPhase('gatt.connect', true, { device: deviceSnapshot(device), attempt: n + 1, retry: true }, null);
                        return attempt(n + 1);
                    });
                }
                return Promise.reject(err);
            });
        }

        return attempt(1);
    }

    function requestDevicePhase() {
        setState(STATE_DISCOVERING);
        logPhase('requestDevice', true, { status: 'start' }, null);
        var optionalServices = optionalServicesList();
        return navigator.bluetooth.requestDevice({
            optionalServices: optionalServices,
            acceptAllDevices: true,
        }).then(function (device) {
            logPhase('requestDevice', true, { device: deviceSnapshot(device) }, null);
            setState(STATE_SELECTED);
            return device;
        }).catch(function (err) {
            if (err && err.name === 'NotFoundError') {
                logPhase('requestDevice', false, { cancelled: true }, err);
                setState(STATE_DISCONNECTED);
                state.connectInFlight = false;
                return Promise.reject(err);
            }
            return failConnect(err, 'requestDevice');
        });
    }

    function discoverWriteCharacteristics() {
        state.writeCandidates = [];
        if (!state.server) {
            logPhase('getPrimaryServices', false, { reason: 'no_server' }, new Error('No GATT server'));
            return Promise.resolve([]);
        }
        return state.server.getPrimaryServices().then(function (services) {
            logPhase('getPrimaryServices', true, {
                count: services.length,
                uuids: services.map(function (s) { return s.uuid; }),
            }, null);
            var tasks = services.map(function (service) {
                return service.getCharacteristics().then(function (chars) {
                    logPhase('getCharacteristics', true, {
                        serviceUuid: service.uuid,
                        count: chars.length,
                    }, null);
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
                }).catch(function (err) {
                    logPhase('getCharacteristics', false, { serviceUuid: service.uuid }, err);
                });
            });
            return Promise.all(tasks);
        }).catch(function (err) {
            return failConnect(err, 'getPrimaryServices');
        }).then(function () {
            logPhase('characteristic_discovery', true, {
                writableCandidates: state.writeCandidates.length,
            }, null);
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

    /**
     * Full connect: picker → GATT → service discovery (unchanged selection logic).
     * @returns {Promise<BluetoothDevice>}
     */
    function connect() {
        if (!isSupported()) {
            return Promise.reject(new Error('Web Bluetooth is not available in this browser.'));
        }
        if (!isSecureContextOk()) {
            return Promise.reject(new Error('Bluetooth requires HTTPS.'));
        }
        if (state.connectInFlight) {
            var busy = new Error('A connection attempt is already in progress.');
            busy.name = 'ConnectionBusyError';
            logPhase('connect', false, { connectInFlight: true }, busy);
            return Promise.reject(busy);
        }
        state.connectInFlight = true;
        state.lastError = '';
        state.lastErrorDetail = null;

        if (state.device && state.device.gatt && state.device.gatt.connected) {
            logPhase('connect', true, { note: 'reusing_active_session', device: deviceSnapshot(state.device) }, null);
            state.server = state.device.gatt;
            setState(STATE_CONNECTED);
            state.deviceMeta = deviceSnapshot(state.device);
            return discoverWriteCharacteristics().then(function () {
                state.connectInFlight = false;
                return state.device;
            }).catch(function (err) {
                state.connectInFlight = false;
                return Promise.reject(err);
            });
        }

        return requestDevicePhase().then(function (device) {
            if (state.device && state.device.id && state.device.id !== device.id) {
                logPhase('connect', true, { note: 'replacing_previous_device' }, null);
                removeDisconnectListener();
                if (state.device.gatt && state.device.gatt.connected) {
                    try { state.device.gatt.disconnect(); } catch (e) { /* ignore */ }
                }
                state.device = null;
                state.server = null;
                state.characteristic = null;
            }
            state.device = device;
            state.deviceMeta = deviceSnapshot(device);
            attachDisconnectListener(device);
            return gattConnect(device);
        }).then(function (server) {
            state.server = server;
            state.deviceMeta = deviceSnapshot(state.device);
            logPhase('gatt.connected', true, { device: state.deviceMeta }, null);
            setState(STATE_CONNECTED);
            return discoverWriteCharacteristics();
        }).then(function () {
            state.connectInFlight = false;
            return state.device;
        }).catch(function (err) {
            if (state.connectInFlight) {
                state.connectInFlight = false;
            }
            if (state.connectionState !== STATE_FAILED && state.connectionState !== STATE_DISCONNECTED) {
                if (!(err && err.name === 'NotFoundError')) {
                    failConnect(err, state.lastErrorDetail && state.lastErrorDetail.phase
                        ? state.lastErrorDetail.phase : 'connect');
                }
            }
            throw err;
        });
    }

    /**
     * Re-open GATT on the last selected device without the chooser (user gesture still required to call).
     */
    function reconnect() {
        if (!state.device || !state.device.gatt) {
            return connect();
        }
        if (state.connectInFlight) {
            return Promise.reject(new Error('Connection already in progress.'));
        }
        state.connectInFlight = true;
        setState(STATE_CONNECTING);
        logPhase('reconnect', true, { device: deviceSnapshot(state.device) }, null);
        return gattConnect(state.device).then(function (server) {
            state.server = server;
            setState(STATE_CONNECTED);
            return discoverWriteCharacteristics();
        }).then(function () {
            state.connectInFlight = false;
            return state.device;
        }).catch(function (err) {
            state.connectInFlight = false;
            return failConnect(err, 'reconnect');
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
            logPhase('selectCharacteristic', true, {
                serviceUuid: entry.serviceUuid,
                characteristicUuid: entry.characteristicUuid,
            }, null);
            return ch;
        }).catch(function (err) {
            logPhase('selectCharacteristic', false, { key: key }, err);
            return Promise.reject(err);
        });
    }

    function writeCpcl(data) {
        if (!state.characteristic) {
            return Promise.reject(new Error('No write channel selected. Connect and pick a characteristic.'));
        }
        var ch = state.characteristic;
        var props = ch.properties || {};
        var chunkSize = 180;
        var useWithoutResponse = !!props.writeWithoutResponse;
        var offset = 0;
        setState(STATE_PRINTING);

        function writeNext() {
            if (offset >= data.length) {
                setState(STATE_SUBMITTED);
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
            state.lastError = serializeError(err).message;
            state.lastErrorDetail = { phase: 'writeCpcl', error: serializeError(err) };
            setState(STATE_FAILED);
            logPhase('writeCpcl', false, {}, err);
            throw err;
        });
    }

    function getConnectionLog() {
        return connectionLog.slice();
    }

    function formatConnectionReport() {
        var lines = [
            'Veggie Tokri — BLE connection trace',
            'State: ' + state.connectionState,
            'Device: ' + (state.deviceMeta ? JSON.stringify(state.deviceMeta) : 'none'),
            '',
        ];
        connectionLog.forEach(function (entry) {
            lines.push('[' + entry.ts + '] ' + entry.phase + ' ' + (entry.ok ? 'OK' : 'FAIL'));
            if (entry.detail && Object.keys(entry.detail).length) {
                lines.push('  detail: ' + JSON.stringify(entry.detail));
            }
            if (entry.error) {
                lines.push('  error.name: ' + entry.error.name);
                lines.push('  error.message: ' + entry.error.message);
                if (entry.error.stack) {
                    lines.push('  stack: ' + entry.error.stack.split('\n').slice(0, 4).join(' | '));
                }
            }
            lines.push('');
        });
        if (state.lastErrorDetail) {
            lines.push('Last failure phase: ' + state.lastErrorDetail.phase);
            lines.push(JSON.stringify(state.lastErrorDetail.error, null, 2));
        }
        return lines.join('\n').trim();
    }

    function connectionHintForError(err) {
        var msg = (err && err.message) ? err.message : '';
        if (/unknown error when connecting/i.test(msg) || /failed to connect/i.test(msg)) {
            return 'Typical causes: printer connected to OpenLabel or another app, Bluetooth off, or stale pairing. '
                + 'Close other apps, Disconnect here, toggle phone Bluetooth, and try Connect again.';
        }
        if (err && err.name === 'ConnectionBusyError') {
            return 'Wait for the current attempt to finish before connecting again.';
        }
        return '';
    }

    function getState() {
        var snap = state.device ? deviceSnapshot(state.device) : state.deviceMeta;
        return {
            connectionState: state.connectionState,
            deviceName: snap && snap.name ? snap.name : '',
            deviceId: snap && snap.id ? snap.id : '',
            gattConnected: !!(snap && snap.gattConnected),
            lastError: state.lastError,
            lastErrorDetail: state.lastErrorDetail,
            hasCharacteristic: !!state.characteristic,
            savedDpi: loadSavedDpi(),
            connectInFlight: state.connectInFlight,
            writableCandidates: state.writeCandidates.length,
        };
    }

    function onStateChange(fn) {
        onStateChangeHook = typeof fn === 'function' ? fn : null;
    }

    global.AtLabelBle = {
        isSupported: isSupported,
        isSecureContextOk: isSecureContextOk,
        connect: connect,
        reconnect: reconnect,
        disconnect: disconnect,
        discoverWriteCharacteristics: discoverWriteCharacteristics,
        listCandidates: listCandidates,
        selectCharacteristicByKey: selectCharacteristicByKey,
        writeCpcl: writeCpcl,
        getState: getState,
        getConnectionLog: getConnectionLog,
        formatConnectionReport: formatConnectionReport,
        connectionHintForError: connectionHintForError,
        serializeError: serializeError,
        onStateChange: onStateChange,
        saveDpi: saveDpi,
        loadSavedDpi: loadSavedDpi,
        STATE: {
            DISCONNECTED: STATE_DISCONNECTED,
            DISCOVERING: STATE_DISCOVERING,
            SELECTED: STATE_SELECTED,
            CONNECTING: STATE_CONNECTING,
            CONNECTED: STATE_CONNECTED,
            FAILED: STATE_FAILED,
            PRINTING: STATE_PRINTING,
            SUBMITTED: STATE_SUBMITTED,
        },
    };
})(typeof window !== 'undefined' ? window : globalThis);