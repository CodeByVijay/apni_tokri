/**
 * Admin-wide label printer session — one GATT manager per live page (same origin).
 * Full page reload drops live GATT; Reconnect (user gesture) uses getDevices() + fresh session.
 */
(function (global) {
    'use strict';

    var SESSION_FLAG = '__atLabelPrintSessionBooted';

    var STATE_LABELS = {
        disconnected: 'Not connected',
        discovering: 'Discovering…',
        selected: 'Device selected',
        connecting: 'Connecting…',
        reconnecting: 'Reconnecting…',
        connected: 'Connected',
        failed: 'Printer unavailable',
        printing: 'Printing',
        submitted: 'Print sent',
    };

    var queueRef = null;
    /** @type {Array<function(string, object): void>} */
    var subscribers = [];
    var barBound = false;
    var reconnectInFlight = false;

    function resolveApi() {
        if (global.AtLabelPrintNative
            && typeof global.AtLabelPrintNative.isActive === 'function'
            && global.AtLabelPrintNative.isActive()) {
            return global.AtLabelPrintNative;
        }
        return global.AtLabelBle || null;
    }

    function displayName(st) {
        if (!st) return '';
        return st.deviceName || st.savedPrinterName || '';
    }

    function statusLabel(st) {
        if (!st) return STATE_LABELS.disconnected;
        var phase = st.connectionState || 'disconnected';
        if (reconnectInFlight || (phase === 'connecting' && st.hasSavedPrinter && !st.gattConnected)) {
            return STATE_LABELS.reconnecting;
        }
        if (STATE_LABELS[phase]) {
            var base = STATE_LABELS[phase];
            var name = displayName(st);
            if (name && (phase === 'connected' || phase === 'printing' || phase === 'submitted')) {
                return name + ': ' + (phase === 'connected' ? 'Connected' : base);
            }
            if (name && (phase === 'disconnected' || phase === 'failed') && st.hasSavedPrinter) {
                return name + ': Disconnected';
            }
            return base;
        }
        return String(phase);
    }

    function barEls() {
        var root = global.document && document.getElementById('at-admin-printer-bar');
        if (!root) {
            return null;
        }
        return {
            root: root,
            device: root.querySelector('[data-at-session-device]'),
            state: root.querySelector('[data-at-session-state]'),
            error: root.querySelector('[data-at-session-error]'),
            diag: root.querySelector('[data-at-session-diag]'),
            connect: root.querySelector('[data-at-session-connect]'),
            reconnect: root.querySelector('[data-at-session-reconnect]'),
            disconnect: root.querySelector('[data-at-session-disconnect]'),
        };
    }

    function renderDiagnostic() {
        var els = barEls();
        var api = resolveApi();
        if (!els || !els.diag || !api || typeof api.formatReconnectDiagnosticReport !== 'function') {
            return;
        }
        els.diag.textContent = api.formatReconnectDiagnosticReport();
    }

    function showBarError(err) {
        var els = barEls();
        var api = resolveApi();
        if (!els || !els.error) return;
        var msg = '';
        if (err && err.message) {
            msg = err.message;
        } else if (api && api.getState) {
            var st = api.getState();
            msg = st.lastError || '';
        }
        if (api && api.connectionHintForError && err) {
            var hint = api.connectionHintForError(err);
            if (hint) msg += ' ' + hint;
        }
        if (!msg) {
            els.error.hidden = true;
            els.error.textContent = '';
            return;
        }
        els.error.hidden = false;
        els.error.textContent = msg;
    }

    function clearBarError() {
        var els = barEls();
        if (!els || !els.error) return;
        els.error.hidden = true;
        els.error.textContent = '';
    }

    function renderBar() {
        var els = barEls();
        var api = resolveApi();
        if (!els) return;

        if (!api || (!api.isSupported || !api.isSupported()) && !(global.AtLabelPrintNative && global.AtLabelPrintNative.isActive())) {
            els.root.hidden = true;
            return;
        }
        if (api.isSecureContextOk && !api.isSecureContextOk()) {
            els.root.hidden = true;
            return;
        }

        els.root.hidden = false;
        var st = api.getState ? api.getState() : {};
        var phase = st.connectionState || 'disconnected';
        var name = displayName(st);
        var connected = !!(st.gattConnected && st.hasCharacteristic);
        var busy = !!(reconnectInFlight || st.connectInFlight || (queueRef && queueRef.isRunning && queueRef.isRunning()));

        if (els.device) {
            els.device.textContent = name ? name : '';
        }
        var uiState = 'disconnected';
        var shortLabel = 'Disconnected';
        if (reconnectInFlight || (phase === 'connecting' && !st.gattConnected)
            || phase === 'reconnecting' || phase === 'discovering') {
            uiState = 'reconnecting';
            shortLabel = 'Reconnecting…';
        } else if (phase === 'failed') {
            uiState = 'failed';
            shortLabel = 'Connection failed';
        } else if (connected) {
            uiState = 'connected';
            shortLabel = phase === 'printing' ? 'Printing' : (phase === 'submitted' ? 'Print sent' : 'Connected');
        }
        els.root.setAttribute('data-at-printer-state', uiState);
        if (els.state) {
            els.state.textContent = shortLabel;
            els.state.classList.toggle('is-failed', phase === 'failed');
        }
        if (els.connect) {
            els.connect.hidden = connected;
            els.connect.disabled = busy;
        }
        if (els.disconnect) {
            els.disconnect.hidden = !(st.gattConnected && st.hasCharacteristic);
            els.disconnect.disabled = busy;
        }
        if (els.reconnect) {
            var showReconnect = !connected
                && (st.hasSavedPrinter || st.deviceId)
                && (phase === 'disconnected' || phase === 'failed' || phase === 'connecting');
            if (connected) showReconnect = false;
            els.reconnect.hidden = !showReconnect;
            els.reconnect.disabled = busy;
            if (els.reconnect && !busy) {
                els.reconnect.textContent = reconnectInFlight ? 'Reconnecting…' : 'Reconnect';
            }
        }
        renderDiagnostic();
    }

    function notifySubscribers(phase, st) {
        subscribers.forEach(function (fn) {
            try {
                fn(phase, st);
            } catch (e) { /* ignore */ }
        });
    }

    function handleBlePhase(phase) {
        var api = resolveApi();
        var st = api && api.getState ? api.getState() : {};
        if (phase === 'connected' && st.gattConnected && st.hasCharacteristic) {
            reconnectInFlight = false;
            clearBarError();
        }
        renderBar();

        if (phase === 'disconnected' || phase === 'failed') {
            if (queueRef && queueRef.isRunning && queueRef.isRunning()) {
                queueRef.cancelPending();
            }
        }
        notifySubscribers(phase, st);
    }

    function runEnsure(opts) {
        var api = resolveApi();
        if (!api || typeof api.ensurePrinterConnected !== 'function') {
            return Promise.reject(new Error('Bluetooth module not ready.'));
        }
        if (reconnectInFlight || (api.getState && api.getState().connectInFlight)) {
            return Promise.reject(new Error('Connection already in progress.'));
        }
        reconnectInFlight = true;
        clearBarError();
        setStateConnecting();
        renderBar();
        return api.ensurePrinterConnected(opts).then(function (res) {
            reconnectInFlight = false;
            handleBlePhase('connected');
            return res;
        }).catch(function (err) {
            reconnectInFlight = false;
            showBarError(err);
            handleBlePhase('failed');
            throw err;
        });
    }

    function setStateConnecting() {
        var api = resolveApi();
        if (api && api.getState) {
            var st = api.getState();
            if (!st.gattConnected) {
                notifySubscribers('connecting', st);
            }
        }
    }

    function onConnectClick() {
        var api = resolveApi();
        if (!api || typeof api.connect !== 'function') return;
        clearBarError();
        reconnectInFlight = false;
        renderBar();
        api.connect().then(function () {
            handleBlePhase('connected');
        }).catch(function (err) {
            showBarError(err);
            handleBlePhase('failed');
        });
    }

    function onReconnectClick() {
        if (reconnectInFlight) return;
        runEnsure({ reason: 'admin_bar_reconnect', fresh: true });
    }

    function onDisconnectClick() {
        var api = resolveApi();
        if (!api || typeof api.disconnect !== 'function') return;
        reconnectInFlight = false;
        api.disconnect();
        clearBarError();
        handleBlePhase('disconnected');
    }

    function bindBarOnce() {
        if (barBound) return;
        var els = barEls();
        if (!els) return;
        barBound = true;
        if (els.connect) els.connect.addEventListener('click', onConnectClick);
        if (els.reconnect) els.reconnect.addEventListener('click', onReconnectClick);
        if (els.disconnect) els.disconnect.addEventListener('click', onDisconnectClick);
    }

    function attachBleHooks() {
        var api = global.AtLabelBle;
        if (!api || typeof api.onStateChange !== 'function') return;
        api.onStateChange(handleBlePhase);
    }

    function boot() {
        if (global[SESSION_FLAG]) return;
        global[SESSION_FLAG] = true;
        bindBarOnce();
        attachBleHooks();
        renderBar();
        renderDiagnostic();
    }

    function whenReady(fn) {
        if (global.document && document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', fn);
        } else {
            fn();
        }
    }

    whenReady(function () {
        if (resolveApi()) {
            boot();
            return;
        }
        var tries = 0;
        var timer = setInterval(function () {
            tries += 1;
            if (resolveApi()) {
                clearInterval(timer);
                boot();
            } else if (tries > 120) {
                clearInterval(timer);
            }
        }, 50);
    });

    global.AtLabelPrintSession = {
        resolveApi: resolveApi,
        getState: function () {
            var api = resolveApi();
            return api && api.getState ? api.getState() : null;
        },
        ensurePrinterConnected: function (opts) {
            return runEnsure(opts || { fresh: true });
        },
        connect: function () {
            var api = resolveApi();
            return api && api.connect ? api.connect() : Promise.reject(new Error('Bluetooth module not ready.'));
        },
        disconnect: function () {
            onDisconnectClick();
        },
        registerQueue: function (q) {
            queueRef = q || null;
        },
        subscribe: function (fn) {
            if (typeof fn !== 'function') return function () {};
            subscribers.push(fn);
            var api = resolveApi();
            var st = api && api.getState ? api.getState() : {};
            try {
                fn(st.connectionState || 'disconnected', st);
            } catch (e) { /* ignore */ }
            return function () {
                var idx = subscribers.indexOf(fn);
                if (idx >= 0) subscribers.splice(idx, 1);
            };
        },
        renderBar: renderBar,
        statusLabel: statusLabel,
    };
})(typeof window !== 'undefined' ? window : globalThis);