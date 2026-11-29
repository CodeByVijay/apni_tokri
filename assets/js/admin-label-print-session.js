/**
 * Admin-wide label printer session — one GATT manager per live page (same origin).
 * Survives modal open/close and product/order prints on the same document.
 * Full page navigation reloads JS; use saved device + getDevices() to restore without requestDevice().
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
    var restoreAttempted = false;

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
        if (phase === 'connecting' && st.hasSavedPrinter && !st.gattConnected) {
            return STATE_LABELS.reconnecting;
        }
        if (STATE_LABELS[phase]) {
            var base = STATE_LABELS[phase];
            var name = displayName(st);
            if (name && (phase === 'connected' || phase === 'printing' || phase === 'submitted')) {
                return name + ': ' + (phase === 'connected' ? 'Connected' : base);
            }
            if (name && phase === 'disconnected' && st.hasSavedPrinter) {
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
            connect: root.querySelector('[data-at-session-connect]'),
            reconnect: root.querySelector('[data-at-session-reconnect]'),
            disconnect: root.querySelector('[data-at-session-disconnect]'),
        };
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

        if (els.device) {
            els.device.textContent = name ? name : '';
        }
        if (els.state) {
            els.state.textContent = statusLabel(st);
            els.state.classList.toggle('is-failed', phase === 'failed');
        }
        if (els.connect) {
            els.connect.hidden = connected;
            els.connect.disabled = !!(st.connectInFlight || (queueRef && queueRef.isRunning && queueRef.isRunning()));
        }
        if (els.disconnect) {
            els.disconnect.hidden = !(st.gattConnected || st.hasCharacteristic);
        }
        if (els.reconnect) {
            var showReconnect = !connected && !st.hasCharacteristic
                && (st.hasSavedPrinter || st.deviceId)
                && (phase === 'disconnected' || phase === 'failed');
            els.reconnect.hidden = !showReconnect;
            els.reconnect.disabled = !!(st.connectInFlight);
        }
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
        renderBar();

        if (phase === 'disconnected' || phase === 'failed') {
            if (queueRef && queueRef.isRunning && queueRef.isRunning()) {
                queueRef.cancelPending();
            }
        }
        notifySubscribers(phase, st);
    }

    function onConnectClick() {
        var api = resolveApi();
        if (!api || typeof api.connect !== 'function') return;
        renderBar();
        api.connect().then(function () {
            handleBlePhase('connected');
        }).catch(function () {
            handleBlePhase('failed');
        });
    }

    function onReconnectClick() {
        var api = resolveApi();
        if (!api) return;
        var attempt = typeof api.ensurePrinterConnected === 'function'
            ? api.ensurePrinterConnected({ reason: 'admin_bar_reconnect' })
            : api.reconnect();
        Promise.resolve(attempt).then(function () {
            handleBlePhase('connected');
        }).catch(function () {
            handleBlePhase('failed');
        });
    }

    function onDisconnectClick() {
        var api = resolveApi();
        if (!api || typeof api.disconnect !== 'function') return;
        api.disconnect();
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

    function tryRestoreSavedConnection() {
        if (restoreAttempted) return;
        restoreAttempted = true;
        var api = resolveApi();
        if (!api || typeof api.ensurePrinterConnected !== 'function') return;
        var st = api.getState();
        if (st.gattConnected && st.hasCharacteristic) {
            renderBar();
            return;
        }
        if (!st.hasSavedPrinter || !st.supportsGetDevices) {
            renderBar();
            return;
        }
        if (st.connectInFlight) return;
        api.ensurePrinterConnected({ reason: 'admin_page_load' })
            .then(function () {
                handleBlePhase('connected');
            })
            .catch(function () {
                handleBlePhase('disconnected');
            });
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
        tryRestoreSavedConnection();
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
            var api = resolveApi();
            if (!api || typeof api.ensurePrinterConnected !== 'function') {
                return Promise.reject(new Error('Bluetooth module not ready.'));
            }
            return api.ensurePrinterConnected(opts);
        },
        connect: function () {
            var api = resolveApi();
            return api && api.connect ? api.connect() : Promise.reject(new Error('Bluetooth module not ready.'));
        },
        disconnect: function () {
            var api = resolveApi();
            if (api && api.disconnect) api.disconnect();
            handleBlePhase('disconnected');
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