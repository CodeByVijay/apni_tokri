/**
 * Admin order detail — label print modal, preview, queue, BLE / PDF.
 */
(function (global) {
    'use strict';

    var MAX_PRINT_QTY = 999;

    function parsePrintQty(raw) {
        var n = parseInt(String(raw), 10);
        if (!isFinite(n) || n < 1) {
            return null;
        }
        return Math.min(MAX_PRINT_QTY, n);
    }

    function collapseLabelsToBases(labels) {
        var seen = {};
        var bases = [];
        labels.forEach(function (lb) {
            var itemId = parseInt(lb.order_item_id, 10);
            if (!itemId || seen[itemId]) {
                return;
            }
            seen[itemId] = true;
            var ordered = parseInt(lb.copy_total, 10) || parseInt(lb.quantity, 10) || 1;
            if (ordered < 1) {
                ordered = 1;
            }
            var base = Object.assign({}, lb);
            base.ordered_quantity = ordered;
            bases.push(base);
        });
        return bases;
    }

    function batchNumberForLabel(orderNumber, orderItemId, copyIndex) {
        var safe = String(orderNumber || '').replace(/[^A-Za-z0-9\-]/g, '');
        return 'VT-' + safe + '-' + orderItemId + '-' + copyIndex;
    }

    function expandBasesWithQuantities(bases, qtyByItem, materializeFn) {
        var out = [];
        bases.forEach(function (base) {
            var itemId = parseInt(base.order_item_id, 10);
            var ordered = parseInt(base.ordered_quantity, 10) || 1;
            var q = qtyByItem[itemId];
            if (q == null) {
                q = ordered;
            }
            var qty = parsePrintQty(q) || 1;
            var c;
            for (c = 1; c <= qty; c++) {
                var lb = materializeFn ? materializeFn(Object.assign({}, base)) : Object.assign({}, base);
                lb.copy_index = c;
                lb.copy_total = qty;
                lb.ordered_quantity = ordered;
                lb.print_quantity = qty;
                lb.batch_number = batchNumberForLabel(lb.order_number, itemId, c);
                out.push(lb);
            }
        });
        return out;
    }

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

    var dialog = root.querySelector('.at-label-print__dialog');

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
        showCustomerName: root.querySelector('[data-at-label-show-customer-name]'),
        packedOn: root.querySelector('[data-at-label-packed-on]'),
        useBy: root.querySelector('[data-at-label-use-by]'),
        dateHint: root.querySelector('[data-at-label-date-hint]'),
        printStatus: root.querySelector('[data-at-label-print-status]'),
        queue: root.querySelector('[data-at-label-queue]'),
        queueSummary: root.querySelector('[data-at-label-queue-summary]'),
        qtySingle: root.querySelector('[data-at-label-qty-single]'),
        qtyMulti: root.querySelector('[data-at-label-qty-multi]'),
        qtyProductName: root.querySelector('[data-at-label-qty-product-name]'),
        qtyInput: root.querySelector('[data-at-label-qty-input]'),
        qtyDec: root.querySelector('[data-at-label-qty-dec]'),
        qtyInc: root.querySelector('[data-at-label-qty-inc]'),
        qtySummary: root.querySelector('[data-at-label-qty-summary]'),
    };

    var useByManuallyEdited = false;
    var USE_BY_OFFSET_DAYS = 2;
    /** @type {Array<object>} one template label per order line */
    var labelBases = [];
    /** @type {Record<number, number>} order_item_id → labels to print */
    var printQtyByItem = {};
    var activeQtyItemId = null;

    function resolveBleApi() {
        if (global.AtLabelPrintSession && typeof global.AtLabelPrintSession.resolveApi === 'function') {
            var shared = global.AtLabelPrintSession.resolveApi();
            if (shared) {
                return shared;
            }
        }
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
        connecting: 'Connecting…',
        reconnecting: 'Reconnecting…',
        connected: 'Connected',
        failed: 'Connection failed',
        printing: 'Printing',
        submitted: 'Print submitted',
    };

    function setConnBadge(textOrKey) {
        if (!els.state) return;
        var label = STATE_LABELS[textOrKey] || textOrKey;
        if (textOrKey === 'connecting') {
            var api = resolveBleApi();
            var st = api && api.getState();
            if (st && st.hasSavedPrinter && !st.gattConnected) {
                label = STATE_LABELS.reconnecting;
                textOrKey = 'reconnecting';
            }
        }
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
                els.bleError.textContent = '';
                return;
            }
        }
        var view = resolveBleErrorView(err, phase);
        if (!view) {
            els.bleError.classList.add('hidden');
            els.bleError.textContent = '';
            return;
        }
        var ser = view.ser;
        var hint = view.err && api.connectionHintForError ? api.connectionHintForError(view.err) : '';
        var simpleMsg = ser.message || '(empty message)';
        if (hint) simpleMsg += ' ' + hint;
        els.bleError.textContent = simpleMsg;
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
        var connected = st.gattConnected && st.hasCharacteristic;
        var printerLabel = st.deviceName || st.savedPrinterName || '';
        if (els.deviceName) {
            if (connected && printerLabel) {
                els.deviceName.textContent = 'Connected: ' + printerLabel;
            } else if (connected) {
                els.deviceName.textContent = 'Connected';
            } else if (printerLabel) {
                els.deviceName.textContent = 'Printer: ' + printerLabel;
            } else {
                els.deviceName.textContent = '';
            }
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
        resetModalFormState();
        currentLabels = [];
        labelBases = [];
        printQtyByItem = {};
        currentItemFilter = null;
        queue.setJobs([]);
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
            showCustomerName: !!(els.showCustomerName && els.showCustomerName.checked),
        };
    }

    function parseYmd(ymd) {
        if (!ymd || !/^\d{4}-\d{2}-\d{2}$/.test(ymd)) return null;
        var p = ymd.split('-');
        return new Date(parseInt(p[0], 10), parseInt(p[1], 10) - 1, parseInt(p[2], 10));
    }

    function formatYmdLocal(d) {
        var y = d.getFullYear();
        var m = String(d.getMonth() + 1).padStart(2, '0');
        var day = String(d.getDate()).padStart(2, '0');
        return y + '-' + m + '-' + day;
    }

    function addCalendarDaysYmd(ymd, days) {
        var d = parseYmd(ymd);
        if (!d) return ymd;
        d.setDate(d.getDate() + days);
        return formatYmdLocal(d);
    }

    function readSessionDates() {
        var packed = els.packedOn ? els.packedOn.value : '';
        var useBy = els.useBy ? els.useBy.value : '';
        return { packed: packed, useBy: useBy };
    }

    function validateSessionDates() {
        var dates = readSessionDates();
        if (!dates.packed || !dates.useBy) {
            return { ok: false, message: 'Packed On and Use By are required.' };
        }
        var p = parseYmd(dates.packed);
        var u = parseYmd(dates.useBy);
        if (!p || !u) {
            return { ok: false, message: 'Invalid date.' };
        }
        if (u.getTime() < p.getTime()) {
            return { ok: false, message: 'Use By cannot be earlier than Packed On.' };
        }
        return { ok: true, dates: dates };
    }

    function materializeLabel(base) {
        if (!base) return base;
        var v = validateSessionDates();
        var packed = v.ok ? v.dates.packed : (base.packed_date || '');
        var useBy = v.ok ? v.dates.useBy : (base.best_before || '');
        return Object.assign({}, base, {
            packed_date: packed,
            best_before: useBy,
        });
    }

    function getPrintQty(orderItemId) {
        var id = parseInt(orderItemId, 10);
        var q = printQtyByItem[id];
        if (q == null) {
            var base = labelBases.find(function (b) { return b.order_item_id === id; });
            q = base ? base.ordered_quantity : 1;
        }
        return parsePrintQty(q) || 1;
    }

    function setPrintQty(orderItemId, qty, silent) {
        var id = parseInt(orderItemId, 10);
        var parsed = parsePrintQty(qty);
        if (!parsed || !id) {
            return false;
        }
        printQtyByItem[id] = parsed;
        if (!silent) {
            renderQuantityUi();
            refreshPreviewAndQueue();
        }
        return true;
    }

    function initPrintQuantitiesFromBases(bases) {
        printQtyByItem = {};
        bases.forEach(function (b) {
            var id = parseInt(b.order_item_id, 10);
            var ordered = parseInt(b.ordered_quantity, 10) || 1;
            printQtyByItem[id] = ordered;
        });
    }

    function labelsForPrint() {
        return expandBasesWithQuantities(labelBases, printQtyByItem, materializeLabel);
    }

    function totalPrintLabelCount() {
        return labelsForPrint().length;
    }

    function formatProductTitle(base) {
        var name = String(base.product_name || '').trim();
        var variant = String(base.variant_name || '').trim();
        if (variant && variant !== name) {
            return name + ' — ' + variant;
        }
        return name || 'Product';
    }

    function renderQuantityUi() {
        var multi = labelBases.length > 1;
        if (els.qtySingle) {
            els.qtySingle.hidden = multi;
        }
        if (els.qtyMulti) {
            els.qtyMulti.hidden = !multi;
        }
        if (els.queueSummary) {
            els.queueSummary.hidden = multi;
        }
        if (!multi && labelBases.length === 1) {
            var base = labelBases[0];
            var itemId = parseInt(base.order_item_id, 10);
            activeQtyItemId = itemId;
            var ordered = parseInt(base.ordered_quantity, 10) || 1;
            var printing = getPrintQty(itemId);
            if (els.qtyProductName) {
                els.qtyProductName.textContent = formatProductTitle(base);
            }
            if (els.qtyInput) {
                els.qtyInput.value = String(printing);
            }
            if (els.qtySummary) {
                els.qtySummary.textContent = 'Ordered: ' + ordered
                    + ' | Printing: ' + printing + ' label' + (printing === 1 ? '' : 's');
            }
            if (els.queueSummary) {
                els.queueSummary.textContent = printing + ' label' + (printing === 1 ? '' : 's');
            }
            return;
        }
        if (multi && els.qtyMulti) {
            els.qtyMulti.innerHTML = '';
            labelBases.forEach(function (base) {
                var itemId = parseInt(base.order_item_id, 10);
                var ordered = parseInt(base.ordered_quantity, 10) || 1;
                var printing = getPrintQty(itemId);
                var row = document.createElement('div');
                row.className = 'at-label-print__qty-row';
                row.setAttribute('data-order-item-id', String(itemId));
                row.innerHTML = '<p class="at-label-print__qty-row-name text-sm">'
                    + escapeHtml(formatProductTitle(base)) + '</p>'
                    + '<p class="text-xs at-muted at-label-print__qty-row-ordered">Ordered: '
                    + escapeHtml(String(ordered)) + '</p>'
                    + '<div class="at-label-print__qty-stepper">'
                    + '<button type="button" class="at-label-print__qty-btn" data-at-label-qty-row-dec aria-label="Decrease">−</button>'
                    + '<input type="number" class="at-input at-label-print__qty-input" data-at-label-qty-row-input'
                    + ' min="1" step="1" inputmode="numeric" pattern="[0-9]*" value="' + printing + '">'
                    + '<button type="button" class="at-label-print__qty-btn" data-at-label-qty-row-inc aria-label="Increase">+</button>'
                    + '</div>'
                    + '<p class="text-xs at-muted">Printing: ' + printing + ' label' + (printing === 1 ? '' : 's') + '</p>';
                els.qtyMulti.appendChild(row);
            });
            if (els.queueSummary) {
                var total = totalPrintLabelCount();
                els.queueSummary.textContent = 'Printing ' + total + ' label' + (total === 1 ? '' : 's') + ' total';
            }
        }
    }

    function resetModalFormState() {
        useByManuallyEdited = false;
        if (els.showOrderNumber) els.showOrderNumber.checked = false;
        if (els.showCustomerName) els.showCustomerName.checked = false;
        if (els.dateHint) {
            els.dateHint.hidden = true;
            els.dateHint.textContent = '';
        }
        setPrintStatus('', false);
        printQtyByItem = {};
        labelBases = [];
        activeQtyItemId = null;
    }

    function setPrintStatus(msg, isError) {
        if (!els.printStatus) return;
        els.printStatus.textContent = msg || '';
        els.printStatus.classList.toggle('at-label-print__status-msg--error', !!isError);
    }

    function syncDateFieldsFromLabel(label) {
        if (!label || !els.packedOn || !els.useBy) return;
        var packed = String(label.packed_date || '').trim();
        if (!/^\d{4}-\d{2}-\d{2}$/.test(packed)) {
            packed = formatYmdLocal(new Date());
        }
        els.packedOn.value = packed;
        var defaultUse = addCalendarDaysYmd(packed, USE_BY_OFFSET_DAYS);
        els.useBy.value = defaultUse;
        useByManuallyEdited = false;
        clearDateHint();
        refreshPreviewAndQueue();
    }

    function clearDateHint() {
        if (!els.dateHint) return;
        els.dateHint.hidden = true;
        els.dateHint.textContent = '';
        els.dateHint.classList.remove('at-label-preview__note--error');
    }

    function showDateHint(msg, isError) {
        if (!els.dateHint) return;
        els.dateHint.hidden = !msg;
        els.dateHint.textContent = msg || '';
        els.dateHint.classList.toggle('at-label-preview__note--error', !!isError);
    }

    function onPackedOnChange() {
        if (!els.packedOn || !els.useBy) return;
        var packed = els.packedOn.value;
        if (!useByManuallyEdited) {
            els.useBy.value = addCalendarDaysYmd(packed, USE_BY_OFFSET_DAYS);
        }
        var v = validateSessionDates();
        if (!v.ok) {
            showDateHint(v.message, true);
        } else {
            clearDateHint();
        }
        refreshPreviewAndQueue();
    }

    function onUseByChange() {
        useByManuallyEdited = true;
        var v = validateSessionDates();
        if (!v.ok) {
            showDateHint(v.message, true);
        } else {
            clearDateHint();
        }
        refreshPreviewAndQueue();
    }

    function refreshPreviewAndQueue() {
        if (!labelBases.length) return;
        var merged = labelsForPrint();
        queue.setJobs(merged.map(function (lb, i) {
            return { id: 'l-' + i, label: lb };
        }));
        renderPreview(merged[0] || materializeLabel(labelBases[0]));
        renderQuantityUi();
        updateActionButtons();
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

    function renderPreviewLeafSvg() {
        return '<svg class="at-label-v2__leaf" viewBox="0 0 10 10" width="10" height="10" aria-hidden="true">'
            + '<path fill="currentColor" d="M5 1C3 4 2 7 2 8s1.5-1 3-1 3 0 3 1-1-4-3-7z"/></svg>';
    }

    function renderPreviewIconCalendar() {
        return '<svg class="at-label-v2__icon" viewBox="0 0 12 12" width="11" height="11" aria-hidden="true">'
            + '<rect x="1" y="2" width="10" height="9" fill="none" stroke="currentColor" stroke-width="1"/>'
            + '<path d="M4 1v2M8 1v2" stroke="currentColor"/></svg>';
    }

    function renderPreviewIconClock() {
        return '<svg class="at-label-v2__icon" viewBox="0 0 12 12" width="11" height="11" aria-hidden="true">'
            + '<circle cx="6" cy="6" r="5" fill="none" stroke="currentColor" stroke-width="1"/>'
            + '<path d="M6 3.5V6h2.5" stroke="currentColor"/></svg>';
    }

    function previewHeaderNote(opts, label, model) {
        var parts = [];
        if (opts.showCustomerName) {
            var nm = String(label.customer_name || '').trim();
            parts.push(nm !== ''
                ? 'Customer header: ' + nm
                : 'Customer name not available — default header shown.');
        }
        if (opts.showOrderNumber) {
            parts.push('Order No. enabled (' + (label.order_number || '') + ').');
        } else {
            parts.push('Order No. hidden.');
        }
        if (model && model.cpclCompatibility) {
            parts.push('Thermal: CPCL INVERSE-LINE bands + LINE icons (verify on printer).');
        }
        return parts.join(' ');
    }

    function renderPreview(label) {
        label = materializeLabel(label);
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
            } else {
                var critical = (model && model.warnings) ? model.warnings.filter(function (w) {
                    return /not configured/i.test(w);
                }) : [];
                if (critical.length) {
                    els.previewNote.textContent = critical.join(' ');
                    els.previewNote.classList.add('at-label-preview__note--error');
                } else {
                    els.previewNote.textContent = previewHeaderNote(opts, label, model);
                    els.previewNote.classList.remove('at-label-preview__note--error');
                }
            }
        }
        if (model && model.error) {
            els.preview.innerHTML = '<p class="text-sm at-label-preview__error">' + escapeHtml(model.error) + '</p>';
            updateActionButtons();
            return;
        }
        var copy = model.header && model.header.copy ? model.header.copy : {};
        var leaf = renderPreviewLeafSvg();
        var productLines = (model.product && model.product.lines) ? model.product.lines : [];
        var productHtml = productLines.map(function (ln) {
            return '<span class="at-label-v2__product-line">' + escapeHtml(ln) + '</span>';
        }).join('');
        var metrics = model.metrics || {};
        var packed = model.packed || {};
        var useBy = model.useBy || {};
        var order = model.order;
        var orderHtml = '';
        if (order) {
            orderHtml = '<div class="at-label-v2__order">'
                + '<span class="at-label-v2__order-label">' + escapeHtml(order.label) + '</span>'
                + '<span class="at-label-v2__order-value">' + escapeHtml(order.value) + '</span>'
                + '</div>';
        }
        els.preview.innerHTML =
            '<article class="at-label-preview__card at-label-v2">'
            + '<header class="at-label-v2__header">'
            + '<div class="at-label-v2__header-leaves">' + leaf + '</div>'
            + '<p class="at-label-v2__header-tag">' + escapeHtml(copy.line1 || '') + '</p>'
            + '<p class="at-label-v2__header-main' + (copy.line2Emphasis ? ' is-emphasis' : '') + '">'
            + escapeHtml(copy.line2 || '') + '</p>'
            + '<div class="at-label-v2__header-leaves is-right">' + leaf + '</div>'
            + '</header>'
            + '<div class="at-label-v2__product">' + productHtml + '</div>'
            + '<div class="at-label-v2__metrics">'
            + '<div class="at-label-v2__metric-box">'
            + '<span class="at-label-v2__metric-label">' + escapeHtml(metrics.netLabel || 'NET WEIGHT') + '</span>'
            + '<span class="at-label-v2__metric-value">' + escapeHtml(metrics.netValue || '') + '</span>'
            + '</div>'
            + '<div class="at-label-v2__metric-box">'
            + '<span class="at-label-v2__metric-label">' + escapeHtml(metrics.mrpLabel || 'MRP (Incl. taxes)') + '</span>'
            + '<span class="at-label-v2__metric-value">' + escapeHtml(metrics.mrpValue || '') + '</span>'
            + '</div>'
            + '</div>'
            + '<div class="at-label-v2__packed">'
            + renderPreviewIconCalendar()
            + '<span class="at-label-v2__date-label">' + escapeHtml(packed.label || 'Packed On') + '</span>'
            + '<span class="at-label-v2__date-value">' + escapeHtml(packed.value || '') + '</span>'
            + '</div>'
            + '<div class="at-label-v2__useby">'
            + renderPreviewIconClock()
            + '<span class="at-label-v2__date-label">' + escapeHtml(useBy.label || 'USE BY') + '</span>'
            + '<span class="at-label-v2__date-value">' + escapeHtml(useBy.value || '') + '</span>'
            + '</div>'
            + orderHtml
            + '</article>';
        updateActionButtons();
    }

    function escapeHtml(s) {
        return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;');
    }

    function renderQueue(snapshot) {
        snapshot = snapshot || { jobs: [], total: 0, activeIndex: -1 };
        if (els.queueSummary && labelBases.length > 1) {
            els.queueSummary.textContent = 'Printing ' + snapshot.total + ' label'
                + (snapshot.total === 1 ? '' : 's') + ' total';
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
        var canBle = ble && ble.hasCharacteristic && labelBases.length > 0 && totalPrintLabelCount() > 0;
        var phase = ble ? ble.connectionState : 'disconnected';
        var planOpts = getLabelPlanOptions();
        var planBlocked = false;
        if (planOpts.showOrderNumber && labelBases.length && global.AtLabelCpcl) {
            var chk = global.AtLabelCpcl.resolvePublicOrderNumber(materializeLabel(labelBases[0]));
            planBlocked = !chk.ok;
        }
        var datesOk = validateSessionDates().ok;
        var printing = queue.isRunning();
        if (dialog) {
            dialog.classList.toggle('is-printing', printing);
        }
        if (els.start) {
            els.start.disabled = printBusy || !canBle || printing || labelBases.length === 0
                || totalPrintLabelCount() === 0 || planBlocked || !datesOk;
            els.start.classList.toggle('is-busy', printing);
            els.start.setAttribute('aria-busy', printing ? 'true' : 'false');
            els.start.textContent = printing ? 'Printing…' : 'Print label';
        }
        if (els.pdf) {
            els.pdf.disabled = printing || printBusy;
        }
        var showDisconnect = ble && phase !== 'disconnected' && phase !== 'discovering' && (ble.deviceId || ble.gattConnected);
        if (els.disconnect) els.disconnect.hidden = !showDisconnect;
        if (els.test) els.test.hidden = !ble || !ble.hasCharacteristic;
        if (els.connect) {
            var bleApi = resolveBleApi();
            var bleReady = !!bleApi && typeof bleApi.connect === 'function';
            var connected = ble && (ble.gattConnected || ble.hasCharacteristic)
                && phase !== 'disconnected' && phase !== 'failed';
            els.connect.hidden = !!connected;
            els.connect.disabled = !bleReady || printBusy || queue.isRunning() || (ble && ble.connectInFlight);
            els.connect.setAttribute('aria-disabled', els.connect.disabled ? 'true' : 'false');
            els.connect.textContent = phase === 'failed' && ble && ble.deviceId ? 'Choose device again' : 'Connect printer';
        }
        if (els.reconnect) {
            var canReconnect = ble && !ble.gattConnected && !ble.hasCharacteristic
                && (ble.deviceId || ble.hasSavedPrinter)
                && (phase === 'failed' || phase === 'disconnected');
            els.reconnect.hidden = !canReconnect;
            els.reconnect.disabled = !api || queue.isRunning() || printBusy || (ble && ble.connectInFlight);
        }
        renderDeviceMeta();
        if (ble && STATE_LABELS[phase]) {
            setConnBadge(phase);
        }
        syncConnectWrapVisibility();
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
        body.set('labels_in_job', String(totalPrintLabelCount()));
        if (lb.ordered_quantity != null) {
            body.set('ordered_quantity', String(lb.ordered_quantity));
        }
        if (lb.print_quantity != null) {
            body.set('print_quantity', String(lb.print_quantity));
        }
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
                resetModalFormState();
                labelBases = collapseLabelsToBases(labels);
                currentLabels = labelBases;
                if (!labelBases.length) {
                    throw new Error('No labels to print.');
                }
                initPrintQuantitiesFromBases(labelBases);
                syncDateFieldsFromLabel(labelBases[0]);
                renderQuantityUi();
                openModal();
                trySilentPrinterReconnect();
            })
            .catch(function (err) {
                window.alert(err && err.message ? err.message : 'Could not prepare labels.');
            })
            .finally(function () {
                printBusy = false;
                updateActionButtons();
            });
    }

    function trySilentPrinterReconnect() {
        var api = resolveBleApi();
        if (!api) return;
        var st = api.getState();
        if (st.gattConnected && st.hasCharacteristic) {
            afterBleSuccess();
            return;
        }
        syncBleUiFromSession();
    }

    function syncBleUiFromSession() {
        var api = resolveBleApi();
        if (!api || !api.getState) {
            setConnBadge('disconnected');
            updateActionButtons();
            return;
        }
        var st = api.getState();
        if (st.gattConnected && st.hasCharacteristic) {
            afterBleSuccess();
            return;
        }
        renderDeviceMeta();
        var phase = st.connectionState || 'disconnected';
        if (STATE_LABELS[phase]) {
            setConnBadge(phase);
        } else {
            setConnBadge('disconnected');
        }
        updateActionButtons();
    }

    function syncConnectWrapVisibility() {
        var connectWrap = root.querySelector('.at-label-print__connect-wrap');
        if (!connectWrap || connectWrap.getAttribute('data-at-bar-managed') === '1') {
            return;
        }
        var api = resolveBleApi();
        var st = api && api.getState ? api.getState() : null;
        var phase = st ? st.connectionState : 'disconnected';
        var connected = !!(st && (st.gattConnected || st.hasCharacteristic)
            && phase !== 'disconnected' && phase !== 'failed');
        connectWrap.hidden = connected;
    }

    function applyGlobalPrinterBarUi() {
        if (!document.querySelector('[data-at-admin-printer-bar]')) return;
        var connectWrap = root.querySelector('.at-label-print__connect-wrap');
        if (connectWrap) {
            connectWrap.setAttribute('data-at-bar-managed', '1');
            connectWrap.hidden = true;
        } else if (els.connect && els.connect.parentElement) {
            els.connect.parentElement.hidden = true;
        }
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
        setConnBadge('connecting');
        var attempt;
        if (global.AtLabelPrintSession && typeof global.AtLabelPrintSession.ensurePrinterConnected === 'function') {
            attempt = global.AtLabelPrintSession.ensurePrinterConnected({ reason: 'user_reconnect' });
        } else if (typeof api.ensurePrinterConnected === 'function') {
            attempt = api.ensurePrinterConnected({ reason: 'user_reconnect', fresh: true });
        } else {
            attempt = api.reconnect();
        }
        Promise.resolve(attempt)
            .then(afterBleSuccess)
            .catch(function (err) {
                afterBleFailure(err, 'ensurePrinterConnected');
            });
    }

    function onDisconnect() {
        var api = resolveBleApi();
        if (api) api.disconnect();
        setConnBadge('disconnected');
        renderBleError(null);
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

    function runPrintQueue(api) {
        var merged = labelsForPrint();
        queue.setJobs(merged.map(function (lb, i) {
            return { id: 'l-' + i, label: lb };
        }));
        queue.prepareForReprint();
        setPrintStatus('Sending to printer…', false);
        return queue.start(function (index, job) {
            var opts = getLabelPlanOptions();
            var label = materializeLabel(job.label);
            job.label = label;
            var cpcl = window.AtLabelCpcl.buildCpcl(label, opts);
            var bytes = window.AtLabelCpcl.encodeCpcl(cpcl);
            return api.writeCpcl(bytes).then(function () {
                if (index < merged.length - 1) {
                    return new Promise(function (resolve) { setTimeout(resolve, 400); });
                }
            });
        }).then(function () {
            setConnBadge('Print submitted');
            setPrintStatus('Print submitted to printer.', false);
        }).catch(function (err) {
            setPrintStatus(err && err.message ? err.message : 'Print failed', true);
            throw err;
        });
    }

    function onSendQueue() {
        var api = resolveBleApi();
        if (queue.isRunning() || !window.AtLabelCpcl || !api) return;
        if (!validateAllPrintQuantities()) {
            return;
        }
        var dateCheck = validateSessionDates();
        if (!dateCheck.ok) {
            showDateHint(dateCheck.message, true);
            return;
        }
        var dpi = getDpi();
        if (api.saveDpi) api.saveDpi(dpi);
        var st = api.getState ? api.getState() : {};
        var ready = st.gattConnected && st.hasCharacteristic;

        function beginQueue() {
            runPrintQueue(api).finally(updateActionButtons);
        }

        if (ready) {
            beginQueue();
            return;
        }

        if (typeof api.ensurePrinterConnected !== 'function') {
            setPrintStatus('Connect printer before printing.', true);
            return;
        }

        setConnBadge('connecting');
        setPrintStatus('Connecting to printer…', false);
        updateActionButtons();
        api.ensurePrinterConnected({ reason: 'print', fresh: !st.gattConnected })
            .then(function () {
                afterBleSuccess();
                beginQueue();
            })
            .catch(function (err) {
                afterBleFailure(err, 'ensurePrinterConnected');
                setPrintStatus(err && err.message ? err.message : 'Could not connect to printer.', true);
                updateActionButtons();
            });
    }

    function onPdf() {
        var url = config.sheetUrl + '?order_id=' + encodeURIComponent(String(config.orderId));
        if (currentItemFilter) {
            url += '&order_item_id=' + encodeURIComponent(String(currentItemFilter));
        }
        if (els.showOrderNumber && els.showOrderNumber.checked) {
            url += '&show_order_number=1';
        }
        if (els.showCustomerName && els.showCustomerName.checked) {
            url += '&show_customer_name=1';
        }
        var dates = readSessionDates();
        if (dates.packed) url += '&packed_on=' + encodeURIComponent(dates.packed);
        if (dates.useBy) url += '&use_by=' + encodeURIComponent(dates.useBy);
        if (labelBases.length === 1) {
            url += '&print_qty=' + encodeURIComponent(String(getPrintQty(labelBases[0].order_item_id)));
        } else {
            labelBases.forEach(function (base) {
                var id = parseInt(base.order_item_id, 10);
                url += '&qty_' + id + '=' + encodeURIComponent(String(getPrintQty(id)));
            });
        }
        window.open(url, '_blank', 'noopener');
    }

    function validateAllPrintQuantities() {
        var ok = true;
        labelBases.forEach(function (base) {
            var id = parseInt(base.order_item_id, 10);
            var q = getPrintQty(id);
            if (q < 1) {
                ok = false;
            }
        });
        if (!ok) {
            setPrintStatus('Print quantity must be at least 1.', true);
        }
        return ok;
    }

    function onQtyInputChange() {
        if (!activeQtyItemId || !els.qtyInput) return;
        var parsed = parsePrintQty(els.qtyInput.value);
        if (!parsed) {
            els.qtyInput.value = String(getPrintQty(activeQtyItemId));
            setPrintStatus('Enter a whole number ≥ 1.', true);
            return;
        }
        setPrintQty(activeQtyItemId, parsed);
        setPrintStatus('', false);
    }

    function onQtyStep(delta) {
        if (!activeQtyItemId) return;
        var next = getPrintQty(activeQtyItemId) + delta;
        if (next < 1) next = 1;
        setPrintQty(activeQtyItemId, next);
    }

    root.addEventListener('click', function (ev) {
        var dec = ev.target.closest('[data-at-label-qty-row-dec]');
        var inc = ev.target.closest('[data-at-label-qty-row-inc]');
        if (!dec && !inc) return;
        var row = ev.target.closest('.at-label-print__qty-row');
        if (!row) return;
        var itemId = parseInt(row.getAttribute('data-order-item-id'), 10);
        if (!itemId) return;
        var next = getPrintQty(itemId) + (inc ? 1 : -1);
        if (next < 1) next = 1;
        setPrintQty(itemId, next);
    });
    root.addEventListener('change', function (ev) {
        var input = ev.target.closest('[data-at-label-qty-row-input]');
        if (!input) return;
        var row = input.closest('.at-label-print__qty-row');
        if (!row) return;
        var itemId = parseInt(row.getAttribute('data-order-item-id'), 10);
        var parsed = parsePrintQty(input.value);
        if (!parsed) {
            input.value = String(getPrintQty(itemId));
            setPrintStatus('Enter a whole number ≥ 1.', true);
            return;
        }
        setPrintQty(itemId, parsed);
        setPrintStatus('', false);
    });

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
    if (global.AtLabelPrintSession && typeof global.AtLabelPrintSession.registerQueue === 'function') {
        global.AtLabelPrintSession.registerQueue(queue);
        global.AtLabelPrintSession.subscribe(function (phase) {
            if (STATE_LABELS[phase]) {
                setConnBadge(phase);
            } else if (phase === 'reconnecting') {
                setConnBadge('connecting');
            }
            renderDeviceMeta();
            renderBleTrace();
            updateActionButtons();
            if (global.AtLabelPrintSession.renderBar) {
                global.AtLabelPrintSession.renderBar();
            }
        });
    } else if (window.AtLabelBle) {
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
            if (labelBases.length) refreshPreviewAndQueue();
        });
    }
    if (els.qtyDec) els.qtyDec.addEventListener('click', function () { onQtyStep(-1); });
    if (els.qtyInc) els.qtyInc.addEventListener('click', function () { onQtyStep(1); });
    if (els.qtyInput) {
        els.qtyInput.addEventListener('change', onQtyInputChange);
        els.qtyInput.addEventListener('blur', onQtyInputChange);
    }
    if (els.showOrderNumber) {
        els.showOrderNumber.addEventListener('change', function () {
            refreshPreviewAndQueue();
        });
    }
    if (els.showCustomerName) {
        els.showCustomerName.addEventListener('change', function () {
            refreshPreviewAndQueue();
        });
    }
    if (els.packedOn) els.packedOn.addEventListener('change', onPackedOnChange);
    if (els.useBy) els.useBy.addEventListener('change', onUseByChange);

    renderBleSupport();
    applyGlobalPrinterBarUi();
    syncBleUiFromSession();
    renderBleTrace();
    }

    global.AtLabelPrintUi = {
        init: initAdminLabelPrint,
        test: {
            parsePrintQty: parsePrintQty,
            collapseLabelsToBases: collapseLabelsToBases,
            expandBasesWithQuantities: expandBasesWithQuantities,
        },
    };
})(typeof window !== 'undefined' ? window : this);