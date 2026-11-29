/**
 * Label print stack — load verification, error capture, UI boot.
 */
(function (global) {
    'use strict';

    var REGISTRY_KEY = 'AtLabelPrintInit';

    function nowIso() {
        return new Date().toISOString();
    }

    function serializeError(err) {
        if (!err) {
            return { name: 'Error', message: '', stack: '', file: '', line: 0, column: 0 };
        }
        var e = err;
        return {
            name: e.name || 'Error',
            message: e.message || String(err),
            stack: e.stack || '',
            file: e.fileName || e.filename || '',
            line: e.lineNumber || e.lineno || 0,
            column: e.columnNumber || e.colno || 0,
        };
    }

    function ensureRegistry() {
        if (!global[REGISTRY_KEY]) {
            global[REGISTRY_KEY] = {
                ready: false,
                modules: {},
                errors: [],
                log: [],
                bootAt: nowIso(),
            };
        }
        return global[REGISTRY_KEY];
    }

    var reg = ensureRegistry();

    if (!reg._errorHook) {
        reg._errorHook = true;
        global.addEventListener('error', function (event) {
            var src = event.filename || '';
            if (src.indexOf('admin-label-print') === -1) {
                return;
            }
            var entry = {
                ts: nowIso(),
                phase: 'script_error',
                file: src,
                line: event.lineno || 0,
                column: event.colno || 0,
                error: serializeError(event.error || { message: event.message }),
            };
            reg.errors.push(entry);
            reg.log.push('[FAIL] ' + entry.phase + ' ' + entry.file + ':' + entry.line + ' ' + entry.error.message);
            if (typeof console !== 'undefined' && console.error) {
                console.error('[vt-ble-init]', entry);
            }
        });
    }

    function expectModule(key, globalName, file) {
        var obj = global[globalName];
        if (obj && (key !== 'ble' || typeof obj.connect === 'function')) {
            reg.modules[key] = { ok: true, global: globalName, file: file };
            return true;
        }
        var prior = reg.modules[key];
        if (prior && prior.ok) {
            return true;
        }
        reg.modules[key] = {
            ok: false,
            global: globalName,
            file: file,
            message: globalName + ' is undefined after ' + file + ' load',
        };
        reg.errors.push({
            ts: nowIso(),
            phase: 'module_missing',
            file: file,
            error: { name: 'ModuleLoadError', message: reg.modules[key].message, stack: '' },
        });
        reg.log.push('[FAIL] module_missing ' + file + ' → ' + globalName);
        return false;
    }

    function formatInitReport() {
        var lines = [
            'Veggie Tokri — label print module initialization',
            'ready: ' + reg.ready,
            'bootAt: ' + reg.bootAt,
            '',
        ];
        Object.keys(reg.modules).forEach(function (k) {
            var m = reg.modules[k];
            lines.push('Module ' + k + ': ' + (m.ok ? 'OK' : 'FAIL') + ' (' + (m.file || '') + ')');
            if (!m.ok && m.message) {
                lines.push('  ' + m.message);
            }
        });
        if (reg.errors.length) {
            lines.push('');
            lines.push('Errors:');
            reg.errors.forEach(function (e) {
                lines.push('  [' + e.phase + '] ' + (e.file || '') + (e.line ? ':' + e.line : ''));
                if (e.error) {
                    lines.push('    ' + e.error.name + ': ' + e.error.message);
                    if (e.error.stack) {
                        lines.push('    ' + e.error.stack.split('\n').slice(0, 4).join('\n    '));
                    }
                }
            });
        }
        return lines.join('\n');
    }

    function applyUiBootFailure() {
        var root = global.document && document.getElementById('at-label-print-root');
        if (!root) {
            return;
        }
        var support = root.querySelector('[data-at-label-ble-support]');
        var bleLog = root.querySelector('[data-at-label-ble-log]');
        var connect = root.querySelector('[data-at-label-connect]');
        var bleErr = root.querySelector('[data-at-label-ble-error]');
        var report = formatInitReport();
        if (support) {
            var bleMod = reg.modules.ble;
            support.textContent = bleMod && bleMod.ok
                ? support.textContent
                : 'Bluetooth module failed to load. See Connection trace for details.';
        }
        if (bleLog) {
            bleLog.textContent = report;
        }
        if (connect) {
            connect.disabled = true;
            connect.setAttribute('aria-disabled', 'true');
        }
        var bleOk = (reg.modules.ble && reg.modules.ble.ok) || (reg.modules.ble_native && reg.modules.ble_native.ok);
        if (bleErr && !bleOk) {
            var last = reg.errors[reg.errors.length - 1];
            var msg = last && last.error ? last.error.message : (reg.modules.ble && reg.modules.ble.message) || 'Unknown init failure';
            var name = last && last.error ? last.error.name : 'ModuleLoadError';
            bleErr.classList.remove('hidden');
            bleErr.innerHTML = '<strong>init — ' + escapeHtml(name) + '</strong>'
                + '<p class="mt-1 mb-0">' + escapeHtml(msg) + '</p>'
                + '<p class="text-xs at-muted">Full report is in Connection trace below.</p>';
        }
    }

    function escapeHtml(s) {
        return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;');
    }

    function boot() {
        var cpcl = expectModule('cpcl', 'AtLabelCpcl', 'admin-label-print-cpcl.js');
        var ble = expectModule('ble', 'AtLabelBle', 'admin-label-print-ble.js');
        var nativeBle = !!(global.AtLabelPrintNative && typeof global.AtLabelPrintNative.isActive === 'function'
            && global.AtLabelPrintNative.isActive());
        if (nativeBle) {
            reg.modules.ble_native = { ok: true, file: 'VeggieTokriBluetooth APK bridge' };
            reg.log.push('[OK] native AtLabelPrintNative');
        }
        var queue = expectModule('queue', 'AtLabelQueue', 'admin-label-print-queue.js');
        var ui = expectModule('ui', 'AtLabelPrintUi', 'admin-label-print.js');
        reg.ready = cpcl && (ble || nativeBle) && queue && ui;
        if (reg.ready && typeof global.AtLabelPrintUi.init === 'function') {
            try {
                global.AtLabelPrintUi.init();
                reg.modules.ui_runtime = { ok: true, file: 'admin-label-print.js', phase: 'init' };
            } catch (e) {
                reg.ready = false;
                reg.modules.ui_runtime = { ok: false, file: 'admin-label-print.js', phase: 'init', message: e.message };
                reg.errors.push({ ts: nowIso(), phase: 'ui_init', file: 'admin-label-print.js', error: serializeError(e) });
                if (typeof console !== 'undefined' && console.error) {
                    console.error('[vt-ble-init] AtLabelPrintUi.init threw', e);
                }
                applyUiBootFailure();
            }
        } else {
            applyUiBootFailure();
        }
        if (typeof console !== 'undefined' && console.info) {
            console.info('[vt-ble-init] boot complete', { ready: reg.ready, modules: reg.modules });
        }
    }

    reg.formatInitReport = formatInitReport;
    reg.refresh = boot;

    if (global.document && document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})(typeof window !== 'undefined' ? window : globalThis);