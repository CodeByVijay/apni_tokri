/**
 * Web Bluetooth GATT layer with discovery for CPCL write channels.
 */
(function (global) {
    'use strict';

    var STORAGE_KEY_CHAR = 'vt_label_ble_char_v1';
    var STORAGE_KEY_DPI = 'vt_label_ble_dpi_v1';
    var STORAGE_KEY_DEVICE = 'vt_label_ble_device_v1';

    /** Observed on Seznik 2in1 via nRF Connect (16-bit UUIDs as canonical 128-bit). */
    var SEZNIK_PRIMARY_SERVICES = [
        '0000ff00-0000-1000-8000-00805f9b34fb',
        '0000fee7-0000-1000-8000-00805f9b34fb',
        '000018f0-0000-1000-8000-00805f9b34fb',
        'e7810a71-73ae-499d-8c15-faa9aef0c3f2',
        '49535343-fe7d-4ae5-8fa9-9fafd205e455',
    ];

    var CANDIDATE_SERVICE_HINTS = SEZNIK_PRIMARY_SERVICES.concat([
        '00001800-0000-1000-8000-00805f9b34fb',
        '00001801-0000-1000-8000-00805f9b34fb',
    ]);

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
        /** @type {{ method: string, services: object[] }|null} */
        gattDiscovery: null,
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

    /** Single in-flight ensurePrinterConnected promise (avoids reconnect storms). */
    var ensurePromise = null;

    /** @type {{ getDevicesSupported: boolean, authorizedCount: number, savedId: string, matchedId: string, matchMethod: string, gatt: string, services: string, writable: string, status: string, errorName: string, errorMessage: string }|null} */
    var lastReconnectDiag = null;

    var CONSOLE_TAG = '[vt-ble]';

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
     * @returns {{ name: string, message: string, stack: string, raw: string, code: string|number|null, cause: object|null }}
     */
    function serializeError(err) {
        if (!err) {
            return { name: 'Error', message: '', stack: '', raw: '', code: null, cause: null };
        }
        var e = /** @type {{
         *   name?: string, message?: string, stack?: string, code?: number,
         *   cause?: unknown, toString?: function(): string
         * }} */ (err);
        var code = null;
        if (typeof e.code === 'number' || typeof e.code === 'string') {
            code = e.code;
        }
        var cause = null;
        if (e.cause) {
            cause = serializeError(e.cause);
        }
        return {
            name: e.name || 'Error',
            message: e.message || String(err),
            stack: e.stack || '',
            raw: typeof e.toString === 'function' ? e.toString() : String(err),
            code: code,
            cause: cause,
        };
    }

    /**
     * Browser console diagnostics (Web Bluetooth is not visible in Network tab).
     * @param {'log'|'info'|'warn'|'error'} level
     */
    function bleConsole(level, phase, message, detail, err) {
        if (typeof console === 'undefined') {
            return;
        }
        var fn = console[level] || console.log;
        var payload = { phase: phase, detail: detail || {} };
        if (err) {
            try {
                fn.call(console, CONSOLE_TAG, phase + ': ' + message, payload, err);
            } catch (e) {
                fn.call(console, CONSOLE_TAG, phase + ': ' + message, payload, serializeError(err));
            }
        } else {
            fn.call(console, CONSOLE_TAG, phase + ': ' + message, payload);
        }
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
        if (connectionLog.length > 100) {
            connectionLog.shift();
        }
        if (err) {
            bleConsole('error', phase, ok ? 'phase note' : 'FAILED', detail, err);
        } else if (!ok) {
            bleConsole('warn', phase, 'FAILED (no exception object)', detail, null);
        } else {
            bleConsole('info', phase, 'OK', detail, null);
        }
        return entry;
    }

    function inferFailurePhase() {
        if (state.connectionState === STATE_CONNECTING || state.connectionState === STATE_SELECTED) {
            return 'gatt.connect';
        }
        if (state.connectionState === STATE_DISCOVERING) {
            return 'requestDevice';
        }
        if (state.connectionState === STATE_CONNECTED) {
            return 'getPrimaryServices';
        }
        if (state.lastErrorDetail && state.lastErrorDetail.phase) {
            return state.lastErrorDetail.phase;
        }
        return 'connect';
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

    /**
     * @returns {{ id: string, name: string, savedAt?: string }|null}
     */
    function loadSavedDevice() {
        try {
            var raw = localStorage.getItem(STORAGE_KEY_DEVICE);
            if (!raw) return null;
            var parsed = JSON.parse(raw);
            if (!parsed || !parsed.id) return null;
            return {
                id: String(parsed.id),
                name: parsed.name ? String(parsed.name) : '',
                savedAt: parsed.savedAt ? String(parsed.savedAt) : '',
            };
        } catch (e) {
            return null;
        }
    }

    /**
     * Persist printer identity for this origin (id + name only).
     * @param {BluetoothDevice|null} device
     */
    function savePrinterDevice(device) {
        if (!device || !device.id) return;
        try {
            localStorage.setItem(STORAGE_KEY_DEVICE, JSON.stringify({
                id: device.id,
                name: device.name || '',
                savedAt: nowIso(),
            }));
        } catch (e) { /* ignore */ }
        applySavedDeviceMeta(device);
    }

    function supportsGetDevices() {
        return isSupported() && typeof navigator.bluetooth.getDevices === 'function';
    }

    function applySavedDeviceMeta(liveDevice) {
        if (liveDevice) {
            state.deviceMeta = deviceSnapshot(liveDevice);
            return;
        }
        var saved = loadSavedDevice();
        if (saved) {
            state.deviceMeta = {
                name: saved.name || '',
                id: saved.id,
                gattConnected: false,
            };
        } else if (!state.device) {
            state.deviceMeta = null;
        }
    }

    function sessionReady() {
        return !!(
            state.device
            && state.device.gatt
            && state.device.gatt.connected
            && state.characteristic
        );
    }

    /**
     * @param {string} deviceId
     * @returns {Promise<BluetoothDevice|null>}
     */
    /**
     * @returns {Promise<{ device: BluetoothDevice|null, matchMethod: string, authorized: Array<{id: string, name: string}> }>}
     */
    function findAuthorizedDeviceById(deviceId, savedName) {
        if (!deviceId) {
            return Promise.resolve({ device: null, matchMethod: 'none', authorized: [] });
        }
        if (!supportsGetDevices()) {
            return Promise.resolve({ device: null, matchMethod: 'unsupported', authorized: [] });
        }
        return navigator.bluetooth.getDevices().then(function (devices) {
            var list = devices || [];
            var authorized = list.map(function (d) {
                return { id: d.id || '', name: d.name || '' };
            });
            logPhase('getDevices', true, {
                count: list.length,
                seekId: deviceId,
                ids: authorized.map(function (a) { return a.id; }),
            }, null);
            if (!list.length) {
                return { device: null, matchMethod: 'empty', authorized: authorized };
            }
            var i;
            var seek = String(deviceId);
            for (i = 0; i < list.length; i++) {
                if (list[i].id === seek) {
                    return { device: list[i], matchMethod: 'id', authorized: authorized };
                }
            }
            for (i = 0; i < list.length; i++) {
                if (String(list[i].id).toLowerCase() === seek.toLowerCase()) {
                    return { device: list[i], matchMethod: 'id_case_insensitive', authorized: authorized };
                }
            }
            if (savedName) {
                var sn = String(savedName).trim().toLowerCase();
                for (i = 0; i < list.length; i++) {
                    if (String(list[i].name || '').trim().toLowerCase() === sn) {
                        return { device: list[i], matchMethod: 'name', authorized: authorized };
                    }
                }
                var partial = list.filter(function (d) {
                    return String(d.name || '').toLowerCase().indexOf(sn) >= 0;
                });
                if (partial.length === 1) {
                    return { device: partial[0], matchMethod: 'name_partial', authorized: authorized };
                }
            }
            if (list.length === 1) {
                return { device: list[0], matchMethod: 'single_authorized', authorized: authorized };
            }
            return { device: null, matchMethod: 'not_found', authorized: authorized };
        }).catch(function (err) {
            logPhase('getDevices', false, { seekId: deviceId }, err);
            return { device: null, matchMethod: 'error', authorized: [], error: err };
        });
    }

    /**
     * Drop runtime GATT handles after reload/disconnect; keep saved printer in localStorage.
     * @param {{ dropDevice?: boolean }} [opts]
     */
    function clearRuntimeGattSession(opts) {
        opts = opts || {};
        state.connectInFlight = false;
        state.characteristic = null;
        state.writeCandidates = [];
        state.gattDiscovery = null;
        state.server = null;
        if (opts.dropDevice) {
            removeDisconnectListener();
            state.device = null;
        }
    }

    function removeDisconnectListener() {
        if (state.device && state.disconnectListener) {
            try {
                state.device.removeEventListener('gattserverdisconnected', state.disconnectListener);
            } catch (e) { /* ignore */ }
        }
        state.disconnectListener = null;
    }

    function onDeviceDisconnect(event) {
        logPhase('gattserverdisconnected', true, {
            device: deviceSnapshot(state.device),
            reason: 'BluetoothDevice gattserverdisconnected event',
            priorConnectionState: state.connectionState,
            eventType: event && event.type ? event.type : 'gattserverdisconnected',
        }, null);
        bleConsole('warn', 'gattserverdisconnected', 'device disconnected', {
            priorConnectionState: state.connectionState,
            device: deviceSnapshot(state.device),
        }, null);
        state.characteristic = null;
        state.server = null;
        state.writeCandidates = [];
        state.gattDiscovery = null;
        if (state.deviceMeta) {
            state.deviceMeta.gattConnected = false;
        } else {
            applySavedDeviceMeta();
        }
        if (state.connectionState === STATE_PRINTING) {
            state.lastError = 'Printer disconnected during print.';
            state.lastErrorDetail = {
                phase: 'gattserverdisconnected',
                error: serializeError(new Error(state.lastError)),
            };
            setState(STATE_FAILED);
        } else if (state.connectionState !== STATE_SUBMITTED) {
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
        state.gattDiscovery = null;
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
        applySavedDeviceMeta();
        setState(STATE_DISCONNECTED);
        logPhase('disconnect', true, { cleared: true, savedPrinterKept: !!loadSavedDevice() }, null);
    }

    function sleep(ms) {
        return new Promise(function (resolve) { setTimeout(resolve, ms); });
    }

    function optionalServicesList() {
        var seen = {};
        var list = [];
        CANDIDATE_SERVICE_HINTS.concat(['battery_service', 'device_information']).forEach(function (u) {
            var key = normUuid(u);
            if (!seen[key]) {
                seen[key] = true;
                list.push(u);
            }
        });
        return list;
    }

    function charPropsSummary(props) {
        var flags = [];
        if (props.read) flags.push('read');
        if (props.write) flags.push('write');
        if (props.writeWithoutResponse) flags.push('writeWithoutResponse');
        if (props.notify) flags.push('notify');
        if (props.indicate) flags.push('indicate');
        if (props.broadcast) flags.push('broadcast');
        if (props.authenticatedSignedWrites) flags.push('authenticatedSignedWrites');
        return flags;
    }

    function pushWriteCandidate(service, ch, props) {
        state.writeCandidates.push({
            serviceUuid: service.uuid,
            characteristicUuid: ch.uuid,
            write: !!props.write,
            writeWithoutResponse: !!props.writeWithoutResponse,
            notify: !!(props.notify || props.indicate),
            key: charKey({ service: service, uuid: ch.uuid }),
            label: service.uuid.slice(0, 8) + '… / ' + ch.uuid.slice(0, 13) + '…',
        });
    }

    /**
     * @returns {Promise<object>}
     */
    function enumerateServiceCharacteristics(service) {
        return service.getCharacteristics().then(function (chars) {
            var rows = [];
            chars.forEach(function (ch) {
                var props = ch.properties || {};
                var summary = {
                    uuid: ch.uuid,
                    properties: charPropsSummary(props),
                    write: !!(props.write || props.writeWithoutResponse),
                    notify: !!(props.notify || props.indicate),
                };
                rows.push(summary);
                if (props.write || props.writeWithoutResponse) {
                    pushWriteCandidate(service, ch, props);
                }
            });
            var detail = {
                serviceUuid: service.uuid,
                count: chars.length,
                characteristics: rows,
            };
            logPhase('getCharacteristics', true, detail, null);
            bleConsole('info', 'getCharacteristics', 'enumerated', detail, null);
            return detail;
        }).catch(function (err) {
            logPhase('getCharacteristics', false, { serviceUuid: service.uuid }, err);
            bleConsole('error', 'getCharacteristics', 'failure for service', { serviceUuid: service.uuid }, err);
            return {
                serviceUuid: service.uuid,
                count: 0,
                characteristics: [],
                error: serializeError(err),
            };
        });
    }

    /**
     * Query each known primary service by UUID (authorized via optionalServices).
     * @returns {Promise<void>}
     */
    function discoverServicesByKnownUuids() {
        if (!state.server) {
            return Promise.reject(new Error('No GATT server for fallback discovery.'));
        }
        state.gattDiscovery = { method: 'getPrimaryService_individual', services: [] };
        var chain = Promise.resolve();
        SEZNIK_PRIMARY_SERVICES.forEach(function (uuid) {
            chain = chain.then(function () {
                return state.server.getPrimaryService(uuid).then(function (service) {
                    logPhase('getPrimaryService', true, { serviceUuid: uuid, found: true }, null);
                    return enumerateServiceCharacteristics(service).then(function (detail) {
                        state.gattDiscovery.services.push(detail);
                    });
                }).catch(function (err) {
                    logPhase('getPrimaryService', false, { serviceUuid: uuid, found: false }, err);
                    state.gattDiscovery.services.push({
                        serviceUuid: uuid,
                        count: 0,
                        characteristics: [],
                        notFound: true,
                        error: serializeError(err),
                    });
                });
            });
        });
        return chain;
    }

    function assertGattConnected(phase) {
        var device = state.device;
        var connected = !!(device && device.gatt && device.gatt.connected);
        var serverUp = !!(state.server && state.server.connected);
        logPhase('gatt.connected_check', !!connected, {
            phase: phase,
            deviceGattConnected: connected,
            serverConnected: serverUp,
            device: deviceSnapshot(device),
        }, connected ? null : new Error('GATT not connected before ' + phase));
        if (!connected) {
            return Promise.reject(new Error('GATT not connected before ' + phase + '.'));
        }
        return Promise.resolve();
    }

    function pickSavedOrDefaultCharacteristic() {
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
    }

    function failConnect(err, phase) {
        var ser = serializeError(err);
        state.lastError = ser.message;
        state.lastErrorDetail = { phase: phase, error: ser };
        setState(STATE_FAILED);
        logPhase(phase, false, { device: deviceSnapshot(state.device) }, err);
        bleConsole('error', phase, 'failConnect (rethrowing original)', { device: deviceSnapshot(state.device) }, err);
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
            bleConsole('info', 'gatt.connect', 'start', {
                attempt: n,
                device: deviceSnapshot(device),
                gattPresent: !!(device && device.gatt),
            }, null);
            return device.gatt.connect().then(function (server) {
                bleConsole('info', 'gatt.connect', 'success', {
                    attempt: n,
                    device: deviceSnapshot(device),
                    serverConnected: !!(server && server.connected),
                }, null);
                logPhase('gatt.connect', true, {
                    device: deviceSnapshot(device),
                    attempt: n,
                    serverConnected: !!(server && server.connected),
                }, null);
                return server;
            }).catch(function (err) {
                logPhase('gatt.connect', false, { device: deviceSnapshot(device), attempt: n }, err);
                bleConsole('error', 'gatt.connect', 'failure (original DOMException preserved)', {
                    attempt: n,
                    device: deviceSnapshot(device),
                }, err);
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
        bleConsole('info', 'requestDevice', 'calling navigator.bluetooth.requestDevice', {
            acceptAllDevices: true,
            optionalServicesCount: optionalServices.length,
            optionalServices: optionalServices,
        }, null);
        logPhase('requestDevice.options', true, {
            acceptAllDevices: true,
            optionalServices: optionalServices,
            note: 'Web Bluetooth requires printer services in optionalServices when using acceptAllDevices',
        }, null);
        var requestPromise;
        try {
            requestPromise = navigator.bluetooth.requestDevice({
                optionalServices: optionalServices,
                acceptAllDevices: true,
            });
        } catch (syncErr) {
            bleConsole('error', 'requestDevice', 'synchronous throw', {}, syncErr);
            return failConnect(syncErr, 'requestDevice');
        }
        return requestPromise.then(function (device) {
            bleConsole('info', 'requestDevice', 'resolved — user selected device', {
                device: deviceSnapshot(device),
            }, null);
            logPhase('requestDevice', true, { device: deviceSnapshot(device) }, null);
            setState(STATE_SELECTED);
            return device;
        }).catch(function (err) {
            bleConsole('error', 'requestDevice', 'rejected', {}, err);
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
        state.gattDiscovery = null;
        if (!state.server) {
            logPhase('getPrimaryServices', false, { reason: 'no_server' }, new Error('No GATT server'));
            return Promise.resolve([]);
        }
        return assertGattConnected('service_discovery').then(function () {
            bleConsole('info', 'getPrimaryServices', 'start', { device: deviceSnapshot(state.device) }, null);
            return state.server.getPrimaryServices();
        }).then(function (services) {
            if (!services || services.length === 0) {
                logPhase('getPrimaryServices', false, {
                    count: 0,
                    note: 'empty — trying getPrimaryService per known UUID',
                }, new Error('No services in getPrimaryServices() result'));
                return discoverServicesByKnownUuids();
            }
            state.gattDiscovery = { method: 'getPrimaryServices', services: [] };
            bleConsole('info', 'getPrimaryServices', 'success', {
                count: services.length,
                uuids: services.map(function (s) { return s.uuid; }),
            }, null);
            logPhase('getPrimaryServices', true, {
                count: services.length,
                uuids: services.map(function (s) { return s.uuid; }),
            }, null);
            return Promise.all(services.map(function (service) {
                return enumerateServiceCharacteristics(service).then(function (detail) {
                    state.gattDiscovery.services.push(detail);
                });
            }));
        }).catch(function (err) {
            bleConsole('warn', 'getPrimaryServices', 'failed — fallback to getPrimaryService(uuid)', {}, err);
            logPhase('getPrimaryServices', false, { fallback: 'getPrimaryService_individual' }, err);
            return discoverServicesByKnownUuids();
        }).then(function () {
            var svcCount = state.gattDiscovery && state.gattDiscovery.services
                ? state.gattDiscovery.services.filter(function (s) { return s.count > 0 || (s.characteristics && s.characteristics.length); }).length
                : 0;
            bleConsole('info', 'characteristic_discovery', 'complete', {
                writableCandidates: state.writeCandidates.length,
                servicesWithChars: svcCount,
                method: state.gattDiscovery && state.gattDiscovery.method,
            }, null);
            logPhase('characteristic_discovery', true, {
                writableCandidates: state.writeCandidates.length,
                method: state.gattDiscovery && state.gattDiscovery.method,
                gattDiscovery: state.gattDiscovery,
            }, null);
            if (!state.writeCandidates.length) {
                var discoveryErr = new Error(
                    'No writable characteristics found. Check Connection trace for service UUIDs and properties, '
                    + 'then pick a write channel manually after Test print.'
                );
                state.lastError = discoveryErr.message;
                state.lastErrorDetail = { phase: 'characteristic_discovery', error: serializeError(discoveryErr) };
                logPhase('characteristic_discovery', false, { writableCandidates: 0 }, discoveryErr);
                if (lastReconnectDiag) {
                    lastReconnectDiag.services = 'Failure';
                    lastReconnectDiag.writable = 'Not found';
                }
                return null;
            }
            if (lastReconnectDiag) {
                lastReconnectDiag.services = 'Success';
            }
            var selectP = pickSavedOrDefaultCharacteristic();
            if (selectP && typeof selectP.then === 'function') {
                return selectP.then(function (ch) {
                    if (lastReconnectDiag) {
                        lastReconnectDiag.writable = ch ? 'Found' : 'Not found';
                    }
                    return ch;
                });
            }
            if (lastReconnectDiag) {
                lastReconnectDiag.writable = 'Not found';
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
            if (!server || !server.connected) {
                return failConnect(new Error('GATT server.reported as disconnected immediately after connect().'), 'gatt.connected_check');
            }
            state.server = server;
            state.deviceMeta = deviceSnapshot(state.device);
            if (state.device && state.device.gatt && !state.device.gatt.connected) {
                return failConnect(new Error('device.gatt.connected is false after connect().'), 'gatt.connected_check');
            }
            logPhase('gatt.connected', true, {
                device: state.deviceMeta,
                serverConnected: server.connected,
            }, null);
            setState(STATE_CONNECTED);
            return discoverWriteCharacteristics();
        }).then(function () {
            state.connectInFlight = false;
            if (state.device && state.device.gatt && state.device.gatt.connected) {
                setState(STATE_CONNECTED);
                if (state.characteristic) {
                    savePrinterDevice(state.device);
                }
            }
            return state.device;
        }).catch(function (err) {
            if (state.connectInFlight) {
                state.connectInFlight = false;
            }
            if (state.connectionState !== STATE_FAILED && state.connectionState !== STATE_DISCONNECTED) {
                if (!(err && err.name === 'NotFoundError')) {
                    return failConnect(err, inferFailurePhase());
                }
            }
            throw err;
        });
    }

    /**
     * GATT connect + service discovery on a known BluetoothDevice (no picker).
     * @returns {Promise<BluetoothDevice>}
     */
    function attachGattSession(device) {
        if (!device || !device.gatt) {
            return Promise.reject(new Error('Device has no GATT interface.'));
        }
        clearRuntimeGattSession({ dropDevice: false });
        state.device = device;
        state.deviceMeta = deviceSnapshot(device);
        attachDisconnectListener(device);
        if (device.gatt.connected) {
            try {
                device.gatt.disconnect();
            } catch (e) { /* ignore — fresh connect after reload */ }
        }
        return gattConnect(device).then(function (server) {
            if (!server || !server.connected) {
                return failConnect(new Error('GATT server disconnected after connect.'), 'gatt.connected_check');
            }
            state.server = server;
            state.deviceMeta = deviceSnapshot(device);
            return discoverWriteCharacteristics();
        }).then(function () {
            if (!state.characteristic) {
                var noCh = new Error('No writable characteristic after GATT session.');
                noCh.name = 'NoWritableChannelError';
                return Promise.reject(noCh);
            }
            setState(STATE_CONNECTED);
            savePrinterDevice(device);
            return device;
        });
    }

    /**
     * @returns {Promise<BluetoothDevice>}
     */
    function reconnectExistingDevice() {
        if (!state.device || !state.device.gatt) {
            return Promise.reject(new Error('No device in session to reconnect.'));
        }
        if (state.connectInFlight) {
            return Promise.reject(new Error('Connection already in progress.'));
        }
        state.connectInFlight = true;
        setState(STATE_CONNECTING);
        logPhase('reconnect', true, { device: deviceSnapshot(state.device) }, null);
        return attachGattSession(state.device).then(function (d) {
            state.connectInFlight = false;
            setState(STATE_CONNECTED);
            if (lastReconnectDiag) {
                lastReconnectDiag.gatt = 'Success';
                lastReconnectDiag.status = 'Connected';
            }
            return d;
        }).catch(function (err) {
            state.connectInFlight = false;
            if (lastReconnectDiag) {
                lastReconnectDiag.gatt = 'Failure';
                lastReconnectDiag.status = 'Failed';
                lastReconnectDiag.errorName = serializeError(err).name;
                lastReconnectDiag.errorMessage = serializeError(err).message;
            }
            return failConnect(err, 'reconnect');
        });
    }

    /**
     * Re-open GATT on the last selected or saved authorized device (no requestDevice).
     * @returns {Promise<BluetoothDevice>}
     */
    function reconnect() {
        if (state.device && state.device.gatt) {
            return reconnectExistingDevice();
        }
        return ensurePrinterConnected({ reason: 'reconnect', fresh: true }).then(function () {
            return state.device;
        });
    }

    function setReconnectDiag(patch) {
        if (!lastReconnectDiag) {
            lastReconnectDiag = {
                getDevicesSupported: supportsGetDevices(),
                authorizedCount: 0,
                savedId: '',
                matchedId: '',
                matchMethod: '',
                matchedName: '',
                gatt: 'Pending',
                services: 'Pending',
                writable: 'Pending',
                status: 'Pending',
                errorName: '',
                errorMessage: '',
            };
        }
        Object.keys(patch || {}).forEach(function (k) {
            lastReconnectDiag[k] = patch[k];
        });
    }

    function doEnsurePrinterConnected(options) {
        options = options || {};
        if (sessionReady()) {
            logPhase('ensurePrinterConnected', true, { reused: true, reason: options.reason || '' }, null);
            return Promise.resolve({ ok: true, reused: true });
        }

        var saved = loadSavedDevice();
        setReconnectDiag({
            getDevicesSupported: supportsGetDevices(),
            savedId: saved && saved.id ? saved.id : '',
            matchedName: saved && saved.name ? saved.name : '',
            status: 'Reconnecting',
            gatt: 'Pending',
            services: 'Pending',
            writable: 'Pending',
            errorName: '',
            errorMessage: '',
        });

        if (options.fresh || !state.device || !state.device.gatt || !state.device.gatt.connected) {
            clearRuntimeGattSession({ dropDevice: true });
        }

        if (state.device && state.device.gatt && state.device.gatt.connected) {
            return discoverWriteCharacteristics().then(function () {
                if (!state.characteristic) {
                    var errCh = new Error('Connected but no write channel. Check Advanced diagnostics.');
                    setReconnectDiag({ writable: 'Not found', services: 'Failure', status: 'Failed', errorMessage: errCh.message });
                    return Promise.reject(errCh);
                }
                setReconnectDiag({ services: 'Success', writable: 'Found', status: 'Connected', gatt: 'Success' });
                setState(STATE_CONNECTED);
                return { ok: true, reused: true };
            });
        }

        if (!saved || !saved.id) {
            var errNoSave = new Error('No saved printer. Tap Connect printer to pair once.');
            errNoSave.name = 'NoSavedPrinterError';
            setReconnectDiag({ status: 'Failed', errorName: errNoSave.name, errorMessage: errNoSave.message });
            return Promise.reject(errNoSave);
        }
        if (!supportsGetDevices()) {
            var errNoApi = new Error('Automatic reconnect is not supported in this browser. Tap Connect printer.');
            errNoApi.name = 'GetDevicesUnsupportedError';
            setReconnectDiag({ status: 'Failed', errorName: errNoApi.name, errorMessage: errNoApi.message });
            return Promise.reject(errNoApi);
        }

        setState(STATE_CONNECTING);
        logPhase('ensurePrinterConnected', true, {
            savedId: saved.id,
            savedName: saved.name,
            reason: options.reason || 'ensure',
            fresh: !!options.fresh,
        }, null);

        return findAuthorizedDeviceById(saved.id, saved.name).then(function (result) {
            var device = result.device;
            setReconnectDiag({
                authorizedCount: result.authorized ? result.authorized.length : 0,
                matchMethod: result.matchMethod || '',
                matchedId: device && device.id ? device.id : '',
                matchedName: device && device.name ? device.name : (saved.name || ''),
            });
            if (result.error) {
                var errGd = new Error('getDevices() failed: ' + serializeError(result.error).message);
                errGd.name = 'GetDevicesError';
                setReconnectDiag({ status: 'Failed', errorName: errGd.name, errorMessage: errGd.message });
                throw errGd;
            }
            if (!device) {
                setState(STATE_DISCONNECTED);
                applySavedDeviceMeta();
                var err;
                if (result.matchMethod === 'empty') {
                    err = new Error(
                        'No authorized Bluetooth devices for this site after reload. '
                        + 'Tap Connect printer and pick the Seznik in the browser dialog.'
                    );
                } else {
                    err = new Error(
                        'Saved printer not in authorized list (' + (result.authorized ? result.authorized.length : 0)
                        + ' device(s)). Tap Connect printer to authorize again.'
                    );
                }
                err.name = 'SavedDeviceNotFoundError';
                setReconnectDiag({ status: 'Failed', errorName: err.name, errorMessage: err.message });
                return Promise.reject(err);
            }

            state.connectInFlight = true;
            return attachGattSession(device).then(function () {
                state.connectInFlight = false;
                setState(STATE_CONNECTED);
                setReconnectDiag({
                    gatt: 'Success',
                    services: 'Success',
                    writable: state.characteristic ? 'Found' : 'Not found',
                    status: state.characteristic ? 'Connected' : 'Failed',
                });
                if (!state.characteristic) {
                    var errW = new Error('GATT connected but no writable characteristic.');
                    errW.name = 'NoWritableChannelError';
                    return Promise.reject(errW);
                }
                return { ok: true, reconnected: true };
            }).catch(function (attachErr) {
                state.connectInFlight = false;
                clearRuntimeGattSession({ dropDevice: true });
                if (state.connectionState === STATE_CONNECTING) {
                    setState(STATE_FAILED);
                }
                var ser = serializeError(attachErr);
                state.lastError = ser.message;
                state.lastErrorDetail = { phase: inferFailurePhase(), error: ser };
                setReconnectDiag({
                    gatt: lastReconnectDiag && lastReconnectDiag.gatt === 'Success' ? 'Success' : 'Failure',
                    services: /characteristic|service/i.test(ser.message) ? 'Failure' : lastReconnectDiag.services,
                    writable: 'Not found',
                    status: 'Failed',
                    errorName: ser.name,
                    errorMessage: ser.message,
                });
                return Promise.reject(attachErr);
            });
        });
    }

    /**
     * Reuse an active GATT session, or reconnect to the saved authorized device via getDevices().
     * Never calls requestDevice() — user gesture is required for first-time pairing only.
     * @param {{ reason?: string }} [options]
     * @returns {Promise<{ ok: boolean, reused?: boolean, reconnected?: boolean }>}
     */
    function ensurePrinterConnected(options) {
        if (!isSupported()) {
            return Promise.reject(new Error('Web Bluetooth is not available in this browser.'));
        }
        if (!isSecureContextOk()) {
            return Promise.reject(new Error('Bluetooth requires HTTPS.'));
        }
        if (ensurePromise) {
            return ensurePromise;
        }
        ensurePromise = doEnsurePrinterConnected(options).then(function (result) {
            ensurePromise = null;
            return result;
        }).catch(function (err) {
            ensurePromise = null;
            throw err;
        });
        return ensurePromise;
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
                if (entry.error.code !== null && entry.error.code !== undefined && entry.error.code !== '') {
                    lines.push('  error.code: ' + entry.error.code);
                }
                if (entry.error.cause) {
                    lines.push('  error.cause: ' + JSON.stringify(entry.error.cause));
                }
                if (entry.error.stack) {
                    lines.push('  stack: ' + entry.error.stack.split('\n').slice(0, 8).join('\n  '));
                }
            }
            lines.push('');
        });
        if (state.gattDiscovery && state.gattDiscovery.services) {
            lines.push('');
            lines.push('GATT discovery summary (' + state.gattDiscovery.method + '):');
            state.gattDiscovery.services.forEach(function (svc) {
                lines.push('  Service ' + svc.serviceUuid + (svc.notFound ? ' (not found)' : ''));
                if (svc.error) {
                    lines.push('    error: ' + svc.error.name + ' — ' + svc.error.message);
                }
                (svc.characteristics || []).forEach(function (c) {
                    lines.push('    Char ' + c.uuid + ' [' + (c.properties || []).join(', ') + ']'
                        + (c.write ? ' WRITE' : '') + (c.notify ? ' NOTIFY' : ''));
                });
            });
            lines.push('');
        }
        if (state.lastErrorDetail) {
            lines.push('Last failure phase: ' + state.lastErrorDetail.phase);
            lines.push(JSON.stringify(state.lastErrorDetail.error, null, 2));
        }
        return lines.join('\n').trim();
    }

    function formatReconnectDiagnosticReport() {
        var saved = loadSavedDevice();
        var d = lastReconnectDiag || {};
        var st = getState();
        var lines = [
            'Reconnect diagnostic',
            'getDevices() supported: ' + (supportsGetDevices() ? 'Yes' : 'No'),
            'Saved printer in localStorage: ' + (saved && saved.id ? 'Yes' : 'No'),
            'Saved name: ' + (saved && saved.name ? saved.name : '(none)'),
            'Saved id: ' + (saved && saved.id ? saved.id : '(none)'),
            'Authorized devices from getDevices(): ' + (d.authorizedCount != null ? d.authorizedCount : '?'),
            'Match method: ' + (d.matchMethod || '(none)'),
            'Matched device: ' + (d.matchedName || st.deviceName || '(none)'),
            'GATT connect: ' + (d.gatt || 'Pending'),
            'Service discovery: ' + (d.services || 'Pending'),
            'Writable characteristic: ' + (d.writable || 'Pending'),
            'Final status: ' + (st.gattConnected && st.hasCharacteristic ? 'Connected' : (d.status || st.connectionState)),
        ];
        if (d.errorName || d.errorMessage) {
            lines.push('Error: ' + (d.errorName || 'Error') + ' — ' + (d.errorMessage || st.lastError || ''));
        } else if (st.lastError) {
            lines.push('Last error: ' + st.lastError);
        }
        return lines.join('\n');
    }

    function connectionHintForError(err) {
        var msg = (err && err.message) ? err.message : '';
        if (/no services found/i.test(msg) || /no authorized gatt services/i.test(msg)) {
            return 'Service discovery failed: reconnect so the device picker grants optionalServices again. '
                + 'Connection trace should list getPrimaryService results per UUID.';
        }
        if (/unknown error when connecting/i.test(msg) || /failed to connect/i.test(msg)) {
            return 'Typical causes: printer connected to OpenLabel or another app, Bluetooth off, or stale pairing. '
                + 'Close other apps, Disconnect here, toggle phone Bluetooth, and try Connect again.';
        }
        if (err && err.name === 'ConnectionBusyError') {
            return 'Wait for the current attempt to finish before connecting again.';
        }
        if (err && err.name === 'GetDevicesUnsupportedError') {
            return 'Tap Connect printer — this browser cannot auto-reconnect.';
        }
        if (err && err.name === 'SavedDeviceNotFoundError') {
            return 'Tap Connect printer to grant Bluetooth access again.';
        }
        return '';
    }

    function getState() {
        var snap = state.device ? deviceSnapshot(state.device) : state.deviceMeta;
        var saved = loadSavedDevice();
        var displayName = snap && snap.name ? snap.name : (saved && saved.name ? saved.name : '');
        var displayId = snap && snap.id ? snap.id : (saved && saved.id ? saved.id : '');
        return {
            connectionState: state.connectionState,
            deviceName: displayName,
            deviceId: displayId,
            gattConnected: !!(state.device && state.device.gatt && state.device.gatt.connected),
            lastError: state.lastError,
            lastErrorDetail: state.lastErrorDetail,
            hasCharacteristic: !!state.characteristic,
            savedDpi: loadSavedDpi(),
            connectInFlight: state.connectInFlight,
            writableCandidates: state.writeCandidates.length,
            gattDiscovery: state.gattDiscovery,
            hasSavedPrinter: !!(saved && saved.id),
            savedPrinterName: saved && saved.name ? saved.name : '',
            supportsGetDevices: supportsGetDevices(),
            reconnectDiagnostic: lastReconnectDiag,
        };
    }

    function onStateChange(fn) {
        onStateChangeHook = typeof fn === 'function' ? fn : null;
    }

    applySavedDeviceMeta();

    try {
        global.AtLabelBle = {
            isSupported: isSupported,
            isSecureContextOk: isSecureContextOk,
            connect: connect,
            reconnect: reconnect,
            disconnect: disconnect,
            ensurePrinterConnected: ensurePrinterConnected,
            supportsGetDevices: supportsGetDevices,
            loadSavedDevice: loadSavedDevice,
            discoverWriteCharacteristics: discoverWriteCharacteristics,
            listCandidates: listCandidates,
            selectCharacteristicByKey: selectCharacteristicByKey,
            writeCpcl: writeCpcl,
            getState: getState,
            getConnectionLog: getConnectionLog,
            formatConnectionReport: formatConnectionReport,
            formatReconnectDiagnosticReport: formatReconnectDiagnosticReport,
            clearRuntimeGattSession: clearRuntimeGattSession,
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
        if (typeof console !== 'undefined' && console.info) {
            console.info('[vt-ble-init] AtLabelBle exported from admin-label-print-ble.js');
        }
    } catch (exportErr) {
        if (typeof console !== 'undefined' && console.error) {
            console.error('[vt-ble-init] AtLabelBle export failed', exportErr);
        }
        throw exportErr;
    }
})(typeof window !== 'undefined' ? window : globalThis);