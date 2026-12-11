/**
 * Native Android VeggieTokriBluetooth bridge adapter (APK WebView).
 * Falls back to AtLabelBle when bridge is absent.
 */
(function (global) {
    'use strict';

    var pending = {};
    var seq = 0;
    var connectionLog = [];
    var state = {
        connectionState: 'disconnected',
        deviceName: '',
        deviceId: '',
        gattConnected: false,
        lastError: '',
        writeCandidates: [],
        selectedKey: '',
    };

    function bridge() {
        return global.VeggieTokriBluetooth || null;
    }

    function isActive() {
        if (!bridge()) return false;
        try {
            var info = JSON.parse(bridge().isAvailable());
            return !!info.available;
        } catch (e) {
            return false;
        }
    }

    function nativeCall(method, args) {
        return new Promise(function (resolve, reject) {
            var b = bridge();
            if (!b || typeof b[method] !== 'function') {
                reject(new Error('Native method missing: ' + method));
                return;
            }
            var requestId = 'nat-' + (++seq);
            pending[requestId] = { resolve: resolve, reject: reject, method: method };
            var t = setTimeout(function () {
                if (pending[requestId]) {
                    delete pending[requestId];
                    reject(new Error('Native call timeout: ' + method));
                }
            }, 60000);
            pending[requestId].timer = t;
            try {
                if (args && args.length) {
                    b[method].apply(b, [requestId].concat(args));
                } else {
                    b[method](requestId);
                }
            } catch (e) {
                clearTimeout(t);
                delete pending[requestId];
                reject(e);
            }
        });
    }

    function logPhase(phase, ok, detail, err) {
        connectionLog.push({
            ts: new Date().toISOString(),
            phase: phase,
            ok: ok,
            detail: detail || {},
            error: err ? { message: err.message || String(err), name: err.name || 'Error' } : null,
        });
    }

    function _dispatchCallback(requestId, payload) {
        var p = pending[requestId];
        if (!p) return;
        clearTimeout(p.timer);
        delete pending[requestId];
        if (!payload || payload.success === false) {
            p.reject(new Error((payload && payload.error) || 'Native call failed'));
            return;
        }
        p.resolve(payload);
    }

    function _onPermissionsResult(granted) {
        logPhase('permissions', granted, { granted: granted }, null);
    }

    function mapCandidates(writable) {
        return (writable || []).map(function (c) {
            var key = (c.serviceUuid + '|' + c.uuid).toLowerCase();
            return {
                serviceUuid: c.serviceUuid,
                characteristicUuid: c.uuid,
                key: key,
                label: c.serviceUuid.slice(0, 8) + '… / ' + c.uuid.slice(0, 13) + '…',
                write: c.write,
                writeWithoutResponse: c.writeWithoutResponse,
            };
        });
    }

    function syncStatus() {
        try {
            var st = JSON.parse(bridge().getConnectionStatus());
            state.connectionState = st.state || 'disconnected';
            state.deviceName = st.deviceName || '';
            state.deviceId = st.deviceAddress || '';
            state.gattConnected = !!st.gattConnected;
            state.lastError = st.lastError || '';
            state.selectedKey = st.selectedWriteKey || '';
        } catch (e) { /* ignore */ }
    }

    function connect() {
        state.connectionState = 'discovering';
        return nativeCall('requestPermissions').then(function () {
            return nativeCall('scanDevices');
        }).then(function (payload) {
            var devices = payload.devices || [];
            logPhase('scanDevices', true, { count: devices.length }, null);
            var pick = devices.find(function (d) {
                return /seznik|printer/i.test(d.name || '');
            }) || devices[0];
            if (!pick) throw new Error('No BLE printers found during native scan.');
            state.connectionState = 'connecting';
            return nativeCall('connect', [pick.id]);
        }).then(function (payload) {
            syncStatus();
            return nativeCall('getCharacteristics');
        }).then(function (payload) {
            state.writeCandidates = mapCandidates(payload.writable);
            logPhase('getCharacteristics', true, { writable: state.writeCandidates.length }, null);
            state.connectionState = 'connected';
            return { name: state.deviceName, id: state.deviceId };
        }).catch(function (err) {
            state.connectionState = 'failed';
            state.lastError = err.message || String(err);
            logPhase('connect', false, {}, err);
            throw err;
        });
    }

    function reconnect() {
        if (!state.deviceId) return connect();
        state.connectionState = 'connecting';
        return nativeCall('connect', [state.deviceId]).then(function () {
            syncStatus();
            state.connectionState = 'connected';
        });
    }

    function ensurePrinterConnected() {
        syncStatus();
        if (state.gattConnected && state.selectedKey) {
            return Promise.resolve({ ok: true, reused: true });
        }
        if (state.deviceId) {
            return reconnect().then(function () {
                return { ok: true, reconnected: true };
            });
        }
        return connect().then(function () {
            return { ok: true, reconnected: true };
        });
    }

    function disconnect() {
        return nativeCall('disconnect').then(function () {
            state.connectionState = 'disconnected';
            state.gattConnected = false;
            state.deviceName = '';
            state.deviceId = '';
        });
    }

    function listCandidates() {
        return state.writeCandidates.slice();
    }

    function selectCharacteristicByKey(key) {
        var entry = state.writeCandidates.find(function (c) { return c.key === key; });
        if (!entry) return Promise.reject(new Error('Unknown characteristic'));
        return nativeCall('selectWriteCharacteristic', [entry.serviceUuid, entry.characteristicUuid]).then(function () {
            state.selectedKey = key;
        });
    }

    function writeCpcl(data) {
        var bytes = data;
        var cpcl;
        if (bytes instanceof Uint8Array) {
            cpcl = new TextDecoder('utf-8').decode(bytes);
        } else {
            cpcl = String(bytes);
        }
        state.connectionState = 'printing';
        return nativeCall('printLabel', [cpcl]).then(function () {
            state.connectionState = 'submitted';
        }).catch(function (err) {
            state.connectionState = 'failed';
            throw err;
        });
    }

    function formatConnectionReport() {
        var lines = ['Veggie Tokri — Native Android BLE trace', ''];
        connectionLog.forEach(function (e) {
            lines.push('[' + e.ts + '] ' + e.phase + ' ' + (e.ok ? 'OK' : 'FAIL'));
            if (e.error) lines.push('  ' + e.error.name + ': ' + e.error.message);
        });
        return lines.join('\n');
    }

    global.AtLabelPrintNative = {
        isActive: isActive,
        _dispatchCallback: _dispatchCallback,
        _onPermissionsResult: _onPermissionsResult,
        isSupported: isActive,
        isSecureContextOk: function () { return true; },
        connect: connect,
        reconnect: reconnect,
        ensurePrinterConnected: ensurePrinterConnected,
        disconnect: disconnect,
        listCandidates: listCandidates,
        selectCharacteristicByKey: selectCharacteristicByKey,
        writeCpcl: writeCpcl,
        getState: function () {
            syncStatus();
            return {
                connectionState: state.connectionState,
                deviceName: state.deviceName,
                deviceId: state.deviceId,
                gattConnected: state.gattConnected,
                lastError: state.lastError,
                hasCharacteristic: !!state.selectedKey,
                writableCandidates: state.writeCandidates.length,
                hasSavedPrinter: !!state.deviceId,
                savedPrinterName: state.deviceName || '',
                supportsGetDevices: false,
            };
        },
        formatConnectionReport: formatConnectionReport,
        serializeError: function (err) {
            return { name: err.name || 'Error', message: err.message || String(err), stack: err.stack || '' };
        },
        connectionHintForError: function () { return ''; },
        onStateChange: function () {},
        saveDpi: function () {},
        loadSavedDpi: function () { return 203; },
        STATE: {
            disconnected: 'disconnected',
            connected: 'connected',
            failed: 'failed',
            printing: 'printing',
            submitted: 'submitted',
        },
    };
})(typeof window !== 'undefined' ? window : globalThis);