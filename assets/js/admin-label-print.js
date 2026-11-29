/**
 * Admin order detail — label print modal, preview, queue, BLE / PDF.
 */
(function (global) {
    'use strict';

    function initAdminLabelPrint() {
    var root = document.getElementById('at-label-print-root');
    if (!root) {
        throw new Error('Label print modal root (#at-label-print-root) not found in DOM.');
    }

    var configEl = document.getElementById('at-label-print-config');
  /** @type {{ orderId: number, apiData: string, apiLog: string, sheetUrl: string, csrf: string, csrfName: string }} */
    var config = {};
    if (configEl) {
        try {
            config = JSON.parse(configEl.textContent || '{}');
        } catch (e) {
            config = {};
        }
    }

    var els = {
        backdrop: root.querySelector('.at-label-print__backdrop'),
        close: root.querySelectorAll('[data-at-label-close]'),
        connect: root.querySelector('[data-at-label-connect]'),
        disconnect: root.querySelector('[data-at-label-disconnect]'),
        test: root.querySelector('[data-at-label-test]'),
        start: root.querySelector('[data-at-label-start]'),
        cancelQ: root.querySelector('[data-at-label-cancel-queue]'),
        pdf: root.querySelector('[data-at-label-pdf]'),
        state: root.querySelector('[data-at-label-state]'),
        deviceName: root.querySelector('[data-at-label-device-name]'),
        deviceMeta: root.querySelector('[data-at-label-device-meta]'),
        bleError: root.querySelector('[data-at-label-ble-error]'),
        reconnect: root.querySelector('[data-at-label-reconnect]'),
        bleLog: root.querySelector('[data-at-label-ble-log]'),
        bleLogCopy: root.querySelector('[data-at-label-ble-log-copy]'),
        bleLogCopyStatus: root.querySelector('[data-at-label-ble-log-copy-status]'),
        bleSupport: root.querySelector('[data-at-label-ble-support]'),
        charSelect: root.querySelector('[data-at-label-char-select]'),
        dpi: root.querySelector('[data-at-label-dpi]'),
        preview: root.querySelector('[data-at-label-preview]'),
        previewNote: root.querySelector('[data-at-label-preview-note]'),
        showOrderNumber: root.querySelector('[data-at-label-show-order-number]'),
        queue: root.querySelector('[data-at-label-queue]'),
        queueSummary: root.querySelector('[data-at-label-queue-summary]'),
    };

    var STORAGE_SHOW_ORDER = 'vt_label_show_order_number_v1';

    function resolveBleApi() {
        if (global.AtLabelPrintNative && typeof global.AtLabelPrintNative.isActive === 'function'
            && global.AtLabelPrintNative.isActive()) {
            return global.AtLabelPrintNative;
        }
        return global.AtLabelBle;
    }

    var currentLabels = [];
    var currentItemFilter = null;
    var printBusy = false;
    if (!global.AtLabelQueue || typeof global.AtLabelQueue.create !== 'function') {
        throw new Error('AtLabelQueue module not loaded (admin-label-print-queue.js).');
    }
    var queue = global.AtLabelQueue.create({
        onUpdate: renderQueue,
        onJobStart: function (job, idx, total) {
            setConnBadge('Printing (' + (idx + 1) + '/' + total + ')');
            logJob(job, 'printing');
        },
        onJobDone: function (job) {
            logJob(job, 'submitted_ble');
        },
        onJobFail: function (job) {
            logJob(job, 'failed', job.error);
        },
    });

    var STATE_LABELS = {
        disconnected: 'Not connected',
        discovering: 'Discovering devices…',
        selected: 'Device selected',
        connecting: 'Connecting GATT…',
        connected: 'Connected',
        failed: 'Connection failed',
        printing: 'Printing',
        submitted: 'Print submitted',
    };

    function setConnBadge(textOrKey) {
        if (!els.state) return;
        var label = STATE_LABELS[textOrKey] || textOrKey;
        els.state.textContent = label;
        var stKey = textOrKey;
        if (STATE_LABELS[textOrKey]) {
            els.state.setAttribute('data-at-ble-phase', textOrKey);
        }
        els.state.classList.toggle('is-failed', stKey === 'failed' || stKey === 'Connection failed' || textOrKey === 'failed');
    }

    function resolveBleErrorView(err, phase) {
        var api = resolveBleApi();
        if (!api) return null;
        var st = api.getState();
        var resolvedPhase = phase || (st.lastErrorDetail && st.lastErrorDetail.phase) || 'connect';
        var ser = err ? api.serializeError(err) : null;
        if ((!ser || !ser.message) && st.lastErrorDetail && st.lastErrorDetail.error) {
            ser = st.lastErrorDetail.error;
        }
        if (!ser) {
            return null;
        }
        return { phase: resolvedPhase, ser: ser, err: err };
    }

    function renderBleError(err, phase) {
        var api = resolveBleApi();
        if (!els.bleError || !api) return;
        if (!err) {
            var stOnly = api.getState();
            if (!stOnly.lastErrorDetail || !stOnly.lastErrorDetail.error) {
                els.bleError.classList.add('hidden');
                els.bleError.innerHTML = '';
                return;
            }
        }
        var view = resolveBleErrorView(err, phase);
        if (!view) {
            els.bleError.classList.add('hidden');
            els.bleError.innerHTML = '';
            return;
        }
        var ser = view.ser;
        var hint = view.err && api.connectionHintForError ? api.connectionHintForError(view.err) : '';
        var title = view.phase + (ser.name ? ' — ' + ser.name : '');
        var html = '<strong>' + escapeHtml(title) + '</strong>'
            + '<p class="mt-1 mb-0"><code>message:</code> ' + escapeHtml(ser.message || '(empty message)') + '</p>';
        if (ser.name) {
            html += '<p class="text-xs mt-1 mb-0"><code>DOMException.name:</code> ' + escapeHtml(ser.name) + '</p>';
        }
        if (ser.code !== null && ser.code !== undefined && ser.code !== '') {
            html += '<p class="text-xs mt-1 mb-0"><code>code:</code> ' + escapeHtml(String(ser.code)) + '</p>';
        }
        if (ser.cause) {
            html += '<p class="text-xs mt-1 mb-0"><code>cause:</code> '
                + escapeHtml((ser.cause.name || 'Error') + ': ' + (ser.cause.message || '')) + '</p>';
        }
        if (ser.raw && ser.raw !== ser.message) {
            html += '<p class="text-xs mt-1 mb-0"><code>toString():</code> ' + escapeHtml(ser.raw) + '</p>';
        }
        if (ser.stack) {
            html += '<pre class="text-xs mt-1 mb-0 at-label-ble-log" style="max-height:6rem">'
                + escapeHtml(ser.stack) + '</pre>';
        }
        html += '<p class="text-xs at-muted mt-1 mb-0">Also logged in DevTools console as <code>[vt-ble]</code> (not Network/XHR).</p>';
        if (hint) {
            html += '<p class="text-xs mt-1 mb-0">' + escapeHtml(hint) + '</p>';
        }
        els.bleError.innerHTML = html;
        els.bleError.classList.remove('hidden');
    }

    function renderBleTrace() {
        if (!els.bleLog) return;
        var parts = [];
        if (global.AtLabelPrintInit && typeof global.AtLabelPrintInit.formatInitReport === 'function') {
            parts.push(global.AtLabelPrintInit.formatInitReport());
        }
        var api = resolveBleApi();
        if (api && typeof api.formatConnectionReport === 'function') {
            parts.push(api.formatConnectionReport());
        }
        els.bleLog.textContent = parts.join('\n\n') || '(no connection attempts yet)';
    }

    function renderDeviceMeta() {
        var api = resolveBleApi();
        if (!api) return;
        var st = api.getState();
        if (els.deviceName) {
            els.deviceName.textContent = st.deviceName ? 'Device: ' + st.deviceName : '';
        }
        if (els.deviceMeta) {
            var parts = [];
            if (st.deviceId) parts.push('id: ' + st.deviceId);
            parts.push('gatt.connected: ' + (st.gattConnected ? 'true' : 'false'));
            if (st.writableCandidates != null) parts.push('writable chars: ' + st.writableCandidates);
            els.deviceMeta.textContent = parts.length ? parts.join(' · ') : '';
        }
    }

    function openModal() {
        root.hidden = false;
        document.body.classList.add('at-label-print-open');
    }

    function closeModal() {
        root.hidden = true;
        document.body.classList.remove('at-label-print-open');
    }

    function getDpi() {
        var v = els.dpi ? parseInt(els.dpi.value, 10) : 203;
        if (v < 180 || v > 300) v = 203;
        return v;
    }

    function getLabelPlanOptions() {
        return {
            dpi: getDpi(),
            showOrderNumber: !!(els.showOrderNumber && els.showOrderNumber.checked),
        };
    }

    function initShowOrderCheckbox() {
        if (!els.showOrderNumber) return;
        try {
            els.showOrderNumber.checked = localStorage.getItem(STORAGE_SHOW_ORDER) === '1';
        } catch (e) {
            els.showOrderNumber.checked = false;
        }
    }

    function persistShowOrderCheckbox() {
        if (!els.showOrderNumber) return;
        try {
            localStorage.setItem(STORAGE_SHOW_ORDER, els.showOrderNumber.checked ? '1' : '0');
        } catch (e) { /* ignore */ }
    }

    function renderBleSupport() {
        if (!els.bleSupport) return;
        if (global.AtLabelPrintNative && global.AtLabelPrintNative.isActive()) {
            els.bleSupport.textContent = 'Native Android Bluetooth active (Veggie Tokri APK). Web Bluetooth is not used.';
            return;
        }
        if (!global.AtLabelBle) {
            var init = global.AtLabelPrintInit;
            var detail = init && init.modules && init.modules.ble && init.modules.ble.message
                ? init.modules.ble.message
                : 'See Connection trace for initialization errors.';
            els.bleSupport.textContent = 'Bluetooth module failed to load. ' + detail;
            return;
        }
        if (!window.AtLabelBle.isSecureContextOk()) {
            els.bleSupport.textContent = 'Use HTTPS to enable Web Bluetooth.';
        } else if (!window.AtLabelBle.isSupported()) {
            els.bleSupport.textContent = 'Web Bluetooth is not supported here. Use PDF / print sheet fallback.';
        } else {
            els.bleSupport.textContent = 'Web Bluetooth available. Connect from a user gesture (Chrome / Edge on Android, Windows, Ubuntu).';
        }
        if (els.dpi && window.AtLabelBle) {
            els.dpi.value = String(window.AtLabelBle.loadSavedDpi());
        }
    }

    function renderPreview(label) {
        if (!els.preview || !label) {
            if (els.preview) els.preview.innerHTML = '<p class="text-sm at-muted">No preview</p>';
            if (els.previewNote) els.previewNote.textContent = '';
            return;
        }
        var opts = getLabelPlanOptions();
        var model = global.AtLabelCpcl && global.AtLabelCpcl.buildPreviewModel
            ? global.AtLabelCpcl.buildPreviewModel(label, opts)
            : null;
        if (els.previewNote) {
            if (model && model.error) {
                els.previewNote.textContent = model.error;
                els.previewNote.classList.add('at-label-preview__note--error');
            } else if (model && model.limitations && model.limitations.length) {
                els.previewNote.textContent = model.limitations.join(' ');
                els.previewNote.classList.remove('at-label-preview__note--error');
            } else {
                els.previewNote.textContent = opts.showOrderNumber
                    ? 'Using public order number: ' + (label.order_number || '')
                    : 'Five-row layout (order number hidden).';
                els.previewNote.classList.remove('at-label-preview__note--error');
            }
        }
        if (model && model.error) {
            els.preview.innerHTML = '<p class="text-sm at-label-preview__error">' + escapeHtml(model.error) + '</p>';
            updateActionButtons();
            return;
        }
        var rows = model ? model.rows : [];
        var rowHtml = rows.map(function (row) {
            var val = (row.valueLines && row.valueLines.length)
                ? row.valueLines.map(function (ln) { return escapeHtml(ln); }).join('<br>')
                : escapeHtml(row.value || '');
            var compact = row.compact ? ' at-label-preview__cell--compact' : '';
            return '<tr class="at-label-preview__row">'
                + '<th scope="row" class="at-label-preview__cell at-label-preview__cell--label">' + escapeHtml(row.label) + '</th>'
                + '<td class="at-label-preview__cell at-label-preview__cell--value' + compact + '">' + val + '</td>'
                + '</tr>';
        }).join('');
        els.preview.innerHTML =
            '<article class="at-label-preview__card">'
            + '<table class="at-label-preview__table" role="presentation"><tbody>'
            + rowHtml
            + '</tbody></table>'
            + '</article>';
        updateActionButtons();
    }

    function escapeHtml(s) {
        return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;');
    }

    function renderQueue(snapshot) {
        snapshot = snapshot || { jobs: [], total: 0, activeIndex: -1 };
        if (els.queueSummary) {
            els.queueSummary.textContent = snapshot.total + ' label' + (snapshot.total === 1 ? '' : 's');
        }
        if (!els.queue) return;
        els.queue.innerHTML = '';
        snapshot.jobs.forEach(function (job, idx) {
            var li = document.createElement('li');
            li.className = 'at-label-queue__item is-' + job.status;
            var title = job.label && job.label.product_name ? job.label.product_name : 'Label';
            if (job.label && job.label.copy_total > 1) {
                title += ' (' + job.label.copy_index + '/' + job.label.copy_total + ')';
            }
            li.innerHTML = '<span class="at-label-queue__idx">Job ' + (idx + 1) + '/' + snapshot.total + '</span>'
                + '<span class="at-label-queue__title">' + escapeHtml(title) + '</span>'
                + '<span class="at-label-queue__status">' + escapeHtml(job.status) + '</span>';
            if (job.status === 'failed') {
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'at-btn at-btn--ghost at-btn--sm';
                btn.textContent = 'Retry';
                btn.addEventListener('click', function () { queue.retryJob(idx); });
                li.appendChild(btn);
            }
            els.queue.appendChild(li);
        });
        if (els.cancelQ) {
            els.cancelQ.hidden = !snapshot.running;
        }
        updateActionButtons();
    }

    function updateActionButtons() {
        var api = resolveBleApi();
        var ble = api && api.getState();
        var canBle = ble && ble.hasCharacteristic && currentLabels.length > 0;
        var phase = ble ? ble.connectionState : 'disconnected';
        var planOpts = getLabelPlanOptions();
        var planBlocked = false;
        if (planOpts.showOrderNumber && currentLabels.length && global.AtLabelCpcl) {
            var chk = global.AtLabelCpcl.resolvePublicOrderNumber(currentLabels[0]);
            planBlocked = !chk.ok;
        }
        if (els.start) {
            els.start.disabled = printBusy || !canBle || queue.isRunning() || currentLabels.length === 0
                || planBlocked;
        }
        var showDisconnect = ble && phase !== 'disconnected' && phase !== 'discovering' && (ble.deviceId || ble.gattConnected);
        if (els.disconnect) els.disconnect.hidden = !showDisconnect;
        if (els.test) els.test.hidden = !ble || !ble.hasCharacteristic;
        if (els.connect) {
            var bleApi = resolveBleApi();
            var bleReady = !!bleApi && typeof bleApi.connect === 'function';
            els.connect.disabled = !bleReady || printBusy || queue.isRunning() || (ble && ble.connectInFlight);
            els.connect.setAttribute('aria-disabled', els.connect.disabled ? 'true' : 'false');
            els.connect.textContent = phase === 'failed' && ble && ble.deviceId ? 'Choose device again' : 'Connect printer';
        }
        if (els.reconnect) {
            els.reconnect.hidden = !(ble && ble.deviceId && !ble.gattConnected
                && (phase === 'failed' || phase === 'selected'));
        }
        renderDeviceMeta();
        if (ble && STATE_LABELS[phase]) {
            setConnBadge(phase);
        }
    }

    function fetchLabels(orderItemId) {
        var url = config.apiData
            + '?order_id=' + encodeURIComponent(String(config.orderId));
        if (orderItemId) {
            url += '&order_item_id=' + encodeURIComponent(String(orderItemId));
        }
        return fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (payload) {
                if (!payload || !payload.success) {
                    var msg = payload && payload.error && payload.error.message ? payload.error.message : 'Could not load labels.';
                    throw new Error(msg);
                }
                return payload.data.labels || [];
            });
    }

    function logJob(job, status, errMsg) {
        if (!config.apiLog || !job.label) return;
        var lb = job.label;
        var body = new URLSearchParams();
        body.set(config.csrfName, config.csrf);
        body.set('order_id', String(lb.order_id || config.orderId));
        body.set('order_item_id', String(lb.order_item_id || 0));
        body.set('label_copy_index', String(lb.copy_index || 1));
        body.set('labels_in_job', String(currentLabels.length));
        if (lb.product_id) body.set('product_id', String(lb.product_id));
        if (lb.variant_id) body.set('variant_id', String(lb.variant_id));
        body.set('job_status', status);
        body.set('connection_method', 'ble');
        var api = resolveBleApi();
        var st = api && api.getState();
        if (st && st.deviceName) body.set('device_name', st.deviceName);
        if (errMsg) body.set('error_message', errMsg);
        fetch(config.apiLog, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body.toString(),
        }).catch(function () { /* non-blocking */ });
    }

    function openPrintFlow(orderItemId) {
        if (printBusy) return;
        printBusy = true;
        currentItemFilter = orderItemId || null;
        fetchLabels(orderItemId)
            .then(function (labels) {
                currentLabels = labels;
                if (!labels.length) {
                    throw new Error('No labels to print.');
                }
                renderPreview(labels[0]);
                queue.setJobs(labels.map(function (lb, i) {
                    return { id: 'l-' + i, label: lb };
                }));
                openModal();
            })
            .catch(function (err) {
                window.alert(err && err.message ? err.message : 'Could not prepare labels.');
            })
            .finally(function () {
                printBusy = false;
                updateActionButtons();
            });
    }

    function populateCharSelect() {
        var api = resolveBleApi();
        if (!els.charSelect || !api) return;
        var list = api.listCandidates();
        els.charSelect.innerHTML = '';
        if (!list.length) {
            var opt = document.createElement('option');
            opt.value = '';
            opt.textContent = 'No writable characteristics found';
            els.charSelect.appendChild(opt);
            els.charSelect.disabled = true;
            return;
        }
        list.forEach(function (c) {
            var o = document.createElement('option');
            o.value = c.key;
            o.textContent = c.label + (c.writeWithoutResponse ? ' (WNR)' : ' (WR)');
            els.charSelect.appendChild(o);
        });
        els.charSelect.disabled = false;
        var st = api.getState();
        if (st.hasCharacteristic) {
            var saved = localStorage.getItem('vt_label_ble_char_v1');
            if (saved) els.charSelect.value = saved;
        }
    }

    function afterBleSuccess() {
        renderBleError(null);
        populateCharSelect();
        renderBleTrace();
        updateActionButtons();
    }

    function afterBleFailure(err, fallbackPhase) {
        var api = resolveBleApi();
        var st = api ? api.getState() : {};
        var phase = (st.lastErrorDetail && st.lastErrorDetail.phase) || fallbackPhase || 'connect';
        if (err && err.name === 'NotFoundError') {
            renderBleError(null);
            setConnBadge('disconnected');
        } else {
            setConnBadge('failed');
            if (err) {
                console.error('[vt-ble] UI caught connection failure (original exception):', err);
            }
            renderBleError(err, phase);
        }
        renderBleTrace();
        updateActionButtons();
    }

    function onConnect() {
        var api = resolveBleApi();
        if (!api) return;
        renderBleError(null);
        api.connect()
            .then(afterBleSuccess)
            .catch(function (err) {
                afterBleFailure(err, 'requestDevice');
            });
    }

    function onReconnect() {
        var api = resolveBleApi();
        if (!api) return;
        renderBleError(null);
        api.reconnect()
            .then(afterBleSuccess)
            .catch(function (err) {
                afterBleFailure(err, 'gatt.connect');
            });
    }

    function onDisconnect() {
        var api = resolveBleApi();
        if (api) api.disconnect();
        setConnBadge('disconnected');
        renderBleError(null);
        if (els.deviceName) els.deviceName.textContent = '';
        if (els.deviceMeta) els.deviceMeta.textContent = '';
        renderBleTrace();
        updateActionButtons();
    }

    function onTestPrint() {
        var api = resolveBleApi();
        if (!window.AtLabelCpcl || !api) return;
        var dpi = getDpi();
        if (api.saveDpi) api.saveDpi(dpi);
        var bytes = window.AtLabelCpcl.encodeCpcl(window.AtLabelCpcl.buildTestCpcl(dpi, getLabelPlanOptions()));
        api.writeCpcl(bytes)
            .then(function () {
                setConnBadge('Print submitted (test)');
                window.alert('Test CPCL submitted. Confirm a small test label on the printer.');
            })
            .catch(function (err) {
                window.alert(err && err.message ? err.message : 'Test print failed');
            })
            .finally(updateActionButtons);
    }

    function onSendQueue() {
        var api = resolveBleApi();
        if (queue.isRunning() || !window.AtLabelCpcl || !api) return;
        var dpi = getDpi();
        if (api.saveDpi) api.saveDpi(dpi);
        var planOpts = getLabelPlanOptions();
        queue.start(function (index, job) {
            var cpcl = window.AtLabelCpcl.buildCpcl(job.label, planOpts);
            var bytes = window.AtLabelCpcl.encodeCpcl(cpcl);
            return api.writeCpcl(bytes).then(function () {
                if (index < currentLabels.length - 1) {
                    return new Promise(function (resolve) { setTimeout(resolve, 400); });
                }
            });
        }).then(function () {
            setConnBadge('Print submitted');
        }).finally(updateActionButtons);
    }

    function onPdf() {
        var url = config.sheetUrl + '?order_id=' + encodeURIComponent(String(config.orderId));
        if (currentItemFilter) {
            url += '&order_item_id=' + encodeURIComponent(String(currentItemFilter));
        }
        if (els.showOrderNumber && els.showOrderNumber.checked) {
            url += '&show_order_number=1';
        }
        window.open(url, '_blank', 'noopener');
    }

    document.querySelectorAll('[data-at-label-print-item]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            if (btn.disabled) return;
            var itemId = parseInt(btn.getAttribute('data-order-item-id'), 10);
            openPrintFlow(itemId || null);
        });
    });

    var printAll = document.querySelector('[data-at-label-print-all]');
    if (printAll) {
        printAll.addEventListener('click', function () {
            openPrintFlow(null);
        });
    }

    els.close.forEach(function (node) {
        node.addEventListener('click', closeModal);
    });
    if (els.connect) els.connect.addEventListener('click', onConnect);
    if (els.reconnect) els.reconnect.addEventListener('click', onReconnect);
    if (els.disconnect) els.disconnect.addEventListener('click', onDisconnect);
    if (els.bleLogCopy) {
        els.bleLogCopy.addEventListener('click', function () {
            var api = resolveBleApi();
            if (!api || !navigator.clipboard) return;
            var text = api.formatConnectionReport();
            navigator.clipboard.writeText(text).then(function () {
                if (els.bleLogCopyStatus) els.bleLogCopyStatus.textContent = 'Trace copied.';
            }).catch(function () {
                if (els.bleLogCopyStatus) els.bleLogCopyStatus.textContent = 'Copy from the trace panel below.';
            });
        });
    }
    if (window.AtLabelBle) {
        window.AtLabelBle.onStateChange(function (phase) {
            if (STATE_LABELS[phase]) setConnBadge(phase);
            renderDeviceMeta();
            renderBleTrace();
            updateActionButtons();
        });
    }
    if (els.test) els.test.addEventListener('click', onTestPrint);
    if (els.start) els.start.addEventListener('click', onSendQueue);
    if (els.cancelQ) els.cancelQ.addEventListener('click', function () { queue.cancelPending(); });
    if (els.pdf) els.pdf.addEventListener('click', onPdf);
    if (els.charSelect) {
        els.charSelect.addEventListener('change', function () {
            var key = els.charSelect.value;
            var api = resolveBleApi();
            if (!key || !api) return;
            api.selectCharacteristicByKey(key)
                .then(function () {
                    renderBleTrace();
                    updateActionButtons();
                })
                .catch(function (err) {
                    renderBleError(err, 'selectCharacteristic');
                    renderBleTrace();
                    updateActionButtons();
                });
        });
    }
    if (els.dpi) {
        els.dpi.addEventListener('change', function () {
            var api = resolveBleApi();
            if (api && api.saveDpi) api.saveDpi(getDpi());
            if (currentLabels.length) renderPreview(currentLabels[0]);
        });
    }
    if (els.showOrderNumber) {
        els.showOrderNumber.addEventListener('change', function () {
            persistShowOrderCheckbox();
            if (currentLabels.length) renderPreview(currentLabels[0]);
        });
    }

    initShowOrderCheckbox();
    renderBleSupport();
    setConnBadge('disconnected');
    renderBleTrace();
    updateActionButtons();
    }

    global.AtLabelPrintUi = { init: initAdminLabelPrint };
})(typeof window !== 'undefined' ? window : this);