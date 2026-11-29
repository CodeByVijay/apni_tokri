/**
 * Temporary Web Bluetooth environment diagnostics (no device requests).
 */
(function () {
    'use strict';

    var root = document.getElementById('at-label-print-root');
    if (!root) return;

    var runBtn = root.querySelector('[data-at-label-diag-run]');
    var copyBtn = root.querySelector('[data-at-label-diag-copy]');
    var tbody = root.querySelector('[data-at-label-diag-tbody]');
    var reportEl = root.querySelector('[data-at-label-diag-report]');
    var copyStatus = root.querySelector('[data-at-label-diag-copy-status]');
    var lastReportText = '';

    function statusClass(st) {
        if (st === 'PASS') return 'is-pass';
        if (st === 'FAIL') return 'is-fail';
        return 'is-unknown';
    }

    function safeStr(v) {
        if (v === null) return 'null';
        if (v === undefined) return 'undefined';
        return String(v);
    }

    function bluetoothPolicyAllows() {
        var policy = document.permissionsPolicy || document.featurePolicy;
        if (!policy || typeof policy.allowsFeature !== 'function') {
            return { value: 'API not exposed', status: 'UNKNOWN' };
        }
        try {
            var allowed = policy.allowsFeature('bluetooth');
            return {
                value: allowed ? 'allowed' : 'disallowed',
                status: allowed ? 'PASS' : 'FAIL',
            };
        } catch (e) {
            return { value: 'Error: ' + (e.message || 'allowsFeature failed'), status: 'UNKNOWN' };
        }
    }

    function collectDiagnostics() {
        var ua = typeof navigator !== 'undefined' && navigator.userAgent ? navigator.userAgent : '';
        var secure = typeof window !== 'undefined' && window.isSecureContext === true;
        var protocol = typeof location !== 'undefined' && location.protocol ? location.protocol : '';
        var btType = typeof navigator !== 'undefined' ? typeof navigator.bluetooth : 'undefined';
        var btBool = !!(typeof navigator !== 'undefined' && navigator.bluetooth);
        var rdType = 'undefined';
        try {
            rdType = typeof (navigator && navigator.bluetooth && navigator.bluetooth.requestDevice);
        } catch (e) {
            rdType = 'error';
        }
        var topSelf = typeof window !== 'undefined' ? window.top === window.self : false;
        var vis = typeof document !== 'undefined' ? document.visibilityState : '';
        var policy = bluetoothPolicyAllows();

        var apiPass = secure && btBool && rdType === 'function' && protocol === 'https:' && topSelf
            && policy.status !== 'FAIL';
        if (policy.status === 'UNKNOWN' && secure && btBool && rdType === 'function' && protocol === 'https:' && topSelf) {
            apiPass = true;
        }

        return [
            {
                key: 'browser_userAgent',
                label: 'Browser userAgent',
                value: ua || '(empty)',
                status: 'UNKNOWN',
            },
            {
                key: 'isSecureContext',
                label: 'window.isSecureContext',
                value: safeStr(secure),
                status: secure ? 'PASS' : 'FAIL',
            },
            {
                key: 'location_protocol',
                label: 'location.protocol',
                value: protocol || '(empty)',
                status: protocol === 'https:' ? 'PASS' : (protocol === 'http:' ? 'FAIL' : 'UNKNOWN'),
            },
            {
                key: 'typeof_bluetooth',
                label: 'typeof navigator.bluetooth',
                value: btType,
                status: btType !== 'undefined' ? 'PASS' : 'FAIL',
            },
            {
                key: 'boolean_bluetooth',
                label: 'Boolean(navigator.bluetooth)',
                value: safeStr(btBool),
                status: btBool ? 'PASS' : 'FAIL',
            },
            {
                key: 'typeof_requestDevice',
                label: 'typeof navigator.bluetooth?.requestDevice',
                value: rdType,
                status: rdType === 'function' ? 'PASS' : 'FAIL',
            },
            {
                key: 'top_equals_self',
                label: 'window.top === window.self',
                value: safeStr(topSelf),
                status: topSelf ? 'PASS' : 'FAIL',
            },
            {
                key: 'visibilityState',
                label: 'document.visibilityState',
                value: vis || '(empty)',
                status: vis === 'visible' ? 'PASS' : (vis ? 'UNKNOWN' : 'UNKNOWN'),
            },
            {
                key: 'permissions_policy_bluetooth',
                label: 'Bluetooth Permissions Policy',
                value: policy.value,
                status: policy.status,
            },
            {
                key: 'bluetooth_api_availability',
                label: 'Browser Bluetooth API availability',
                value: apiPass ? 'Available (checks passed)' : 'Unavailable or blocked',
                status: apiPass ? 'PASS' : 'FAIL',
            },
        ];
    }

    function renderRows(rows) {
        if (!tbody) return;
        tbody.innerHTML = '';
        rows.forEach(function (row) {
            var tr = document.createElement('tr');
            tr.className = 'at-label-diag__row';
            tr.innerHTML = '<th scope="row" class="at-label-diag__label">' + escapeHtml(row.label) + '</th>'
                + '<td class="at-label-diag__value"><code>' + escapeHtml(row.value) + '</code></td>'
                + '<td class="at-label-diag__status ' + statusClass(row.status) + '">' + row.status + '</td>';
            tbody.appendChild(tr);
        });
    }

    function escapeHtml(s) {
        return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;');
    }

    function buildReportText(rows) {
        var lines = [
            'Veggie Tokri — Web Bluetooth diagnostics',
            'URL: ' + (location.href || ''),
            'Generated: ' + new Date().toISOString(),
            '',
        ];
        rows.forEach(function (row) {
            lines.push('[' + row.status + '] ' + row.label);
            lines.push('  ' + row.value);
            lines.push('');
        });
        return lines.join('\n').trim();
    }

    function runDiagnostics() {
        var rows = collectDiagnostics();
        renderRows(rows);
        lastReportText = buildReportText(rows);
        if (reportEl) {
            reportEl.textContent = lastReportText;
        }
        if (copyBtn) {
            copyBtn.disabled = lastReportText === '';
        }
    }

    function copyReport() {
        if (!lastReportText) {
            runDiagnostics();
        }
        if (copyStatus) {
            copyStatus.textContent = '';
        }
        if (!navigator.clipboard || !navigator.clipboard.writeText) {
            if (copyStatus) {
                copyStatus.textContent = 'Clipboard not available in this browser.';
            }
            return;
        }
        navigator.clipboard.writeText(lastReportText).then(function () {
            if (copyStatus) {
                copyStatus.textContent = 'Copied to clipboard.';
            }
        }).catch(function () {
            if (copyStatus) {
                copyStatus.textContent = 'Could not copy — select text in the report box below.';
            }
        });
    }

    if (runBtn) {
        runBtn.addEventListener('click', runDiagnostics);
    }
    if (copyBtn) {
        copyBtn.addEventListener('click', copyReport);
        copyBtn.disabled = true;
    }
})();