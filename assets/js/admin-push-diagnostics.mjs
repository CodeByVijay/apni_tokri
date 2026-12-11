/**
 * Push notification diagnostics (Admin → Push → Settings only).
 */
const LS_FID = 'at_admin_push_fid';
const LS_CFG = 'at_admin_push_cfg_version';
const LS_PAGE_DIAG = 'at_admin_push_diag';
const LS_BURST = 'at_admin_push_last_burst';
const LS_QUEUE_BURST = 'at_admin_push_last_queue_burst';
const SDK = '13.2.0';

/** @type {string[]} */
let lastBurstTraceIds = [];

function csrf() {
    const el = document.querySelector('meta[name="csrf-token"]');
    return el ? el.getAttribute('content') : '';
}

function maskFid(fid) {
    if (typeof window.ATAdminPushMaskFid === 'function') {
        return window.ATAdminPushMaskFid(fid);
    }
    if (!fid || typeof fid !== 'string') {
        return '—';
    }
    return fid.length <= 10 ? fid.slice(0, 4) + '…' : fid.slice(0, 8) + '…' + fid.slice(-4);
}

function maskEndpoint(endpoint) {
    if (!endpoint || typeof endpoint !== 'string') {
        return '—';
    }
    try {
        const u = new URL(endpoint);
        const path = u.pathname;
        const tail = path.length > 12 ? path.slice(-12) : path;
        return u.origin + '/…' + tail;
    } catch (_e) {
        return endpoint.slice(0, 24) + '…';
    }
}

function setField(id, text) {
    const el = document.getElementById(id);
    if (el) {
        el.textContent = text ?? '—';
    }
}

function browserEnvironment() {
    const ua = navigator.userAgent || '';
    let os = navigator.platform || 'Unknown';
    if (/Android/i.test(ua)) {
        os = 'Android';
    } else if (/iPhone|iPad|iPod/i.test(ua)) {
        os = 'iOS';
    } else if (/Windows/i.test(ua)) {
        os = 'Windows';
    } else if (/Mac OS|Macintosh/i.test(ua)) {
        os = 'macOS';
    } else if (/Linux/i.test(ua)) {
        os = 'Linux';
    }
    const brands =
        navigator.userAgentData && navigator.userAgentData.brands
            ? navigator.userAgentData.brands.map((b) => b.brand).join(', ')
            : '';
    return {
        os,
        platform: navigator.platform || '—',
        mobile: navigator.maxTouchPoints > 0,
        brands: brands || navigator.vendor || '—',
        language: navigator.language || '—',
        uaShort: ua.length > 140 ? ua.slice(0, 140) + '…' : ua,
    };
}

function readCapabilityRows() {
    if (typeof window.ATAdminPushCapabilities === 'function') {
        return window.ATAdminPushCapabilities();
    }
    return { supported: false, issues: ['Diagnostics module loaded before push client.'], checks: [] };
}

function loadPageDiag() {
    try {
        return JSON.parse(localStorage.getItem(LS_PAGE_DIAG) || '[]');
    } catch (_e) {
        return [];
    }
}

function lastEventByName(events, names) {
    const set = new Set(names);
    for (let i = events.length - 1; i >= 0; i -= 1) {
        if (set.has(events[i].event)) {
            return events[i];
        }
    }
    return null;
}

function loadDeliveryTrack() {
    if (typeof window.ATAdminPushDeliveryTrack === 'function') {
        return window.ATAdminPushDeliveryTrack();
    }
    try {
        return JSON.parse(localStorage.getItem('at_admin_push_delivery_track') || '{"jobs":{},"order":[]}');
    } catch (_e) {
        return { jobs: {}, order: [] };
    }
}

function recordFcmAccepted(traceId, detail) {
    if (typeof window.ATAdminPushRecordFcmAccepted === 'function') {
        window.ATAdminPushRecordFcmAccepted(traceId, detail);
    }
}

function phaseHit(job, names) {
    if (!job || !job.phases) {
        return false;
    }
    return names.some((n) => !!job.phases[n]);
}

function phaseErrors(job) {
    if (!job || !job.phases) {
        return '';
    }
    const err = [];
    for (const [name, val] of Object.entries(job.phases)) {
        if (/fail|skip|error/i.test(name)) {
            err.push(name);
        } else if (val && val.detail && val.detail.error) {
            err.push(name + ':' + val.detail.error);
        }
    }
    return err.join('; ');
}

function renderDeliveryMatrix(traceIds) {
    const tbody = document.getElementById('at-push-diag-matrix-body');
    const summaryEl = document.getElementById('at-push-diag-matrix-summary');
    if (!tbody) {
        return;
    }
    const track = loadDeliveryTrack();
    const ids =
        traceIds && traceIds.length
            ? traceIds
            : (() => {
                  try {
                      const saved = JSON.parse(localStorage.getItem(LS_BURST) || '[]');
                      return Array.isArray(saved) ? saved : [];
                  } catch (_e) {
                      return [];
                  }
              })();
    if (!ids.length) {
        tbody.innerHTML =
            '<tr><td class="p-2 text-at-muted" colspan="6">No burst session yet. Use Run 10× Firebase Burst Test.</td></tr>';
        if (summaryEl) {
            summaryEl.textContent = '';
        }
        return;
    }
    let fcmOk = 0;
    let recvOk = 0;
    let dispOk = 0;
    const rows = ids.map((traceId, idx) => {
        const job = track.jobs[traceId];
        const fcm = phaseHit(job, ['fcm_accepted']);
        const recv = phaseHit(job, ['fg_received', 'bg_received']);
        const disp = phaseHit(job, ['display_ok', 'sw_show_ok']);
        if (fcm) {
            fcmOk += 1;
        }
        if (recv) {
            recvOk += 1;
        }
        if (disp) {
            dispOk += 1;
        }
        const shortId = traceId.length > 28 ? traceId.slice(0, 14) + '…' + traceId.slice(-8) : traceId;
        const errs = phaseErrors(job);
        return `<tr class="border-t">
          <td class="p-2">${idx + 1}</td>
          <td class="p-2 font-mono">${shortId}</td>
          <td class="p-2">${fcm ? '✓' : '—'}</td>
          <td class="p-2">${recv ? '✓' : '—'}</td>
          <td class="p-2">${disp ? '✓' : '—'}</td>
          <td class="p-2 text-amber-900">${errs || '—'}</td>
        </tr>`;
    });
    tbody.innerHTML = rows.join('');
    if (summaryEl) {
        summaryEl.textContent = `Summary: FCM accepted ${fcmOk}/${ids.length}, received ${recvOk}/${ids.length}, displayed ${dispOk}/${ids.length} (on this browser only).`;
    }
}

function formatEventLine(entry) {
    const detail =
        entry.detail === null || entry.detail === undefined
            ? ''
            : typeof entry.detail === 'object'
              ? JSON.stringify(entry.detail)
              : String(entry.detail);
    return `${entry.t}  ${entry.event}${detail ? '  ' + detail : ''}`;
}

function swMessage(type, timeoutMs = 2500) {
    return new Promise((resolve) => {
        if (!('serviceWorker' in navigator)) {
            resolve(null);
            return;
        }
        navigator.serviceWorker.ready
            .then((reg) => {
                const worker = reg.active || reg.waiting || reg.installing;
                if (!worker) {
                    resolve(null);
                    return;
                }
                const ch = new MessageChannel();
                let settled = false;
                ch.port1.onmessage = (ev) => {
                    if (!settled) {
                        settled = true;
                        resolve(ev.data);
                    }
                };
                try {
                    worker.postMessage({ type }, [ch.port2]);
                } catch (e) {
                    resolve({ error: String(e) });
                    return;
                }
                setTimeout(() => {
                    if (!settled) {
                        settled = true;
                        resolve(null);
                    }
                }, timeoutMs);
            })
            .catch(() => resolve(null));
    });
}

async function gatherDiagnostics() {
    const env = browserEnvironment();
    const cap = readCapabilityRows();
    const perm =
        typeof Notification !== 'undefined'
            ? Notification.permission
            : 'unsupported';
    const fid = localStorage.getItem(LS_FID) || '';
    const cfgVer = localStorage.getItem(LS_CFG) || '';

    let sw = {
        registered: false,
        scope: '—',
        controller: '—',
        active: '—',
        waiting: '—',
    };
    let pushSub = { present: false, endpoint: '—' };
    if ('serviceWorker' in navigator) {
        try {
            const reg = await navigator.serviceWorker.getRegistration('/');
            if (reg) {
                sw.registered = true;
                sw.scope = reg.scope;
                sw.active = reg.active ? shortScriptUrl(reg.active.scriptURL) : '—';
                sw.waiting = reg.waiting ? shortScriptUrl(reg.waiting.scriptURL) : '—';
            }
            sw.controller = navigator.serviceWorker.controller
                ? shortScriptUrl(navigator.serviceWorker.controller.scriptURL)
                : '—';
            const ready = reg || (await navigator.serviceWorker.ready);
            if (ready && ready.pushManager) {
                const sub = await ready.pushManager.getSubscription();
                if (sub) {
                    pushSub.present = true;
                    pushSub.endpoint = maskEndpoint(sub.endpoint);
                }
            }
        } catch (e) {
            sw.error = String(e);
        }
    }

    let firebase = { apps: 0, handlers: !!window.__atAdminPushHandlers };
    try {
        const { getApps } = await import(`https://www.gstatic.com/firebasejs/${SDK}/firebase-app.js`);
        firebase.apps = getApps().length;
    } catch (e) {
        firebase.error = String(e);
    }

    let cfg = null;
    try {
        const res = await fetch((window.AT_BASE || '') + '/ajax/push-config.php', {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        });
        const json = await res.json();
        cfg = json && json.success ? json.data : null;
    } catch (e) {
        cfg = { error: String(e) };
    }

    const swStatus = (await swMessage('GET_SW_STATUS')) || {};
    const swEvents = (await swMessage('GET_SW_DIAG')) || [];
    const pageEvents = loadPageDiag();

    const lastFg = lastEventByName(pageEvents, ['foreground_onMessage']);
    const lastBg = lastEventByName(swEvents, ['background_onMessage', 'push_event']);
    const lastDisplay = lastEventByName(pageEvents, [
        'display_ok',
        'display_failed',
        'display_registration_failed',
        'display_skip',
    ]);
    const lastSwShow = lastEventByName(swEvents, ['show_ok', 'show_failed', 'show_attempt']);

    const errors = [];
    for (const e of [...pageEvents, ...swEvents]) {
        const name = e.event || '';
        if (/fail|error|skip|invalid/i.test(name)) {
            errors.push(formatEventLine(e));
        }
    }

    return {
        env,
        cap,
        perm,
        fid,
        cfgVer,
        sw,
        pushSub,
        firebase,
        cfg,
        swStatus,
        swEvents,
        pageEvents,
        lastFg,
        lastBg,
        lastDisplay,
        lastSwShow,
        errors: errors.slice(-12),
    };
}

function shortScriptUrl(url) {
    if (!url) {
        return '—';
    }
    try {
        const u = new URL(url, location.origin);
        return u.pathname.split('/').pop() || url;
    } catch (_e) {
        return url;
    }
}

function renderDiagnostics(data) {
    const { env, cap, perm, fid, cfgVer, sw, pushSub, firebase, cfg, swStatus } = data;
    setField('at-diag-os', `${env.os} (${env.mobile ? 'mobile/tablet' : 'desktop'})`);
    setField('at-diag-browser', env.brands);
    setField('at-diag-ua', env.uaShort);
    setField('at-diag-permission', perm);

    const capLines = (cap.checks || []).map((c) => `${c.ok ? '✓' : '✗'} ${c.label}`);
    setField('at-diag-capabilities', capLines.length ? capLines.join('\n') : cap.issues.join('\n') || '—');

    setField(
        'at-diag-firebase',
        firebase.error
            ? `Error: ${firebase.error}`
            : `Apps: ${firebase.apps}, handlers: ${firebase.handlers ? 'yes' : 'no'}, server config: ${cfg && cfg.enabled ? 'enabled' : 'off/missing'}`
    );

    setField(
        'at-diag-sw',
        sw.registered
            ? `Scope: ${sw.scope}\nController: ${sw.controller}\nActive: ${sw.active}\nWaiting: ${sw.waiting}${sw.error ? '\nError: ' + sw.error : ''}`
            : 'No registration for scope /'
    );

    setField(
        'at-diag-sw-firebase',
        `SW Firebase: ${swStatus.hasMessaging ? 'yes' : 'no'}, background handler: ${swStatus.backgroundHandlerAttached ? 'yes' : 'no'}, config: ${swStatus.configVersion || cfgVer || '—'}`
    );

    setField('at-diag-push-sub', pushSub.present ? `Subscribed (${pushSub.endpoint})` : 'No push subscription on this registration');

    setField('at-diag-fid', fid ? `${maskFid(fid)} (local)` : 'Not stored locally — use Enable on this device');

    setField(
        'at-diag-last-fg',
        data.lastFg ? formatEventLine(data.lastFg) : 'None recorded in this browser'
    );
    setField(
        'at-diag-last-bg',
        data.lastBg ? formatEventLine(data.lastBg) : 'None recorded in service worker log'
    );
  const displayParts = [];
    if (data.lastDisplay) {
        displayParts.push('Page: ' + formatEventLine(data.lastDisplay));
    }
    if (data.lastSwShow) {
        displayParts.push('SW: ' + formatEventLine(data.lastSwShow));
    }
    setField('at-diag-last-display', displayParts.length ? displayParts.join('\n') : '—');

    setField('at-diag-errors', data.errors.length ? data.errors.join('\n') : 'None');

    const merged = [
        '=== Page (persisted) ===',
        ...data.pageEvents.slice(-25).map(formatEventLine),
        '=== Service worker (persisted) ===',
        ...(Array.isArray(data.swEvents) ? data.swEvents.slice(-25).map(formatEventLine) : []),
    ];
    const logEl = document.getElementById('at-push-diag-log');
    if (logEl) {
        logEl.textContent = merged.join('\n') || 'No events yet.';
    }
    renderDeliveryMatrix(lastBurstTraceIds);
}

async function refreshDiagnostics() {
    const btn = document.getElementById('at-push-diag-refresh');
    if (btn) {
        btn.disabled = true;
    }
    try {
        const data = await gatherDiagnostics();
        renderDiagnostics(data);
    } catch (e) {
        setField('at-diag-errors', String(e));
    } finally {
        if (btn) {
            btn.disabled = false;
        }
    }
}

async function testLocalNotification() {
    const btn = document.getElementById('at-push-diag-test-local');
    if (btn) {
        btn.disabled = true;
    }
    const resultEl = document.getElementById('at-push-diag-action-result');
    try {
        if (typeof Notification === 'undefined' || Notification.permission !== 'granted') {
            throw new Error('Notification permission is not granted.');
        }
        if (!('serviceWorker' in navigator)) {
            throw new Error('Service workers not supported.');
        }
        const reg = await navigator.serviceWorker.ready;
        const icon = window.__atAdminPushDefaultIcon || undefined;
        await reg.showNotification('Veggie Tokri — local test', {
            body: 'Service worker showNotification at ' + new Date().toLocaleString(),
            tag: 'at-diag-local-' + Date.now(),
            renotify: true,
            icon,
            data: { click_url: (window.AT_BASE || '') + '/admin/push/settings.php' },
        });
        if (resultEl) {
            resultEl.textContent = 'Local test: showNotification resolved OK. If you see no banner, the OS/browser blocked display.';
        }
    } catch (e) {
        if (resultEl) {
            resultEl.textContent = 'Local test failed: ' + (e instanceof Error ? e.message : String(e));
        }
    } finally {
        if (btn) {
            btn.disabled = false;
        }
        await refreshDiagnostics();
    }
}

async function testFirebaseNotification() {
    const btn = document.getElementById('at-push-diag-test-firebase');
    if (btn) {
        btn.disabled = true;
    }
    const resultEl = document.getElementById('at-push-diag-action-result');
    const fid = localStorage.getItem(LS_FID) || '';
    try {
        if (!fid) {
            throw new Error('No local FID. Enable notifications on this device first.');
        }
        const res = await fetch((window.AT_BASE || '') + '/ajax/push-admin-test-device.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-Token': csrf(),
            },
            body: JSON.stringify({
                fid,
                title: 'Veggie Tokri — Firebase test',
                body: 'Diagnostic FCM to this device only at ' + new Date().toLocaleString(),
            }),
        });
        const json = await res.json();
        if (!json || !json.success) {
            throw new Error((json && json.message) || 'Server rejected the test send.');
        }
        const payload = json.data || {};
        if (payload.push_trace_id) {
            recordFcmAccepted(payload.push_trace_id, {
                provider_message_id: payload.provider_message_id || null,
            });
        }
        if (resultEl) {
            resultEl.textContent =
                (json.message || 'FCM accepted.') +
                (payload.push_trace_id ? ' Trace: ' + payload.push_trace_id + '.' : '') +
                ' Watch delivery matrix / event log for receipt vs display.';
        }
    } catch (e) {
        if (resultEl) {
            resultEl.textContent = 'Firebase test failed: ' + (e instanceof Error ? e.message : String(e));
        }
    } finally {
        if (btn) {
            btn.disabled = false;
        }
        setTimeout(() => refreshDiagnostics(), 1500);
    }
}

async function waitForPushInit() {
    const p = window.__atAdminPushInitPromise;
    if (p && typeof p.then === 'function') {
        try {
            await p;
        } catch (_e) {
            // logged in page diag
        }
    }
    await new Promise((r) => setTimeout(r, 400));
}

async function testBurstQueue() {
    const btn = document.getElementById('at-push-diag-queue-burst');
    const resultEl = document.getElementById('at-push-diag-action-result');
    if (btn) {
        btn.disabled = true;
    }
    try {
        if (resultEl) {
            resultEl.textContent = 'Waiting for Firebase / service worker init…';
        }
        await waitForPushInit();
        if (resultEl) {
            resultEl.textContent = 'Enqueueing and processing 10 admin queue jobs (all registered admin devices)…';
        }
        const res = await fetch((window.AT_BASE || '') + '/ajax/push-admin-queue-burst-test.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-Token': csrf(),
            },
            body: JSON.stringify({ count: 10 }),
        });
        const json = await res.json();
        if (!json || !json.success) {
            throw new Error((json && json.message) || 'Queue burst test failed.');
        }
        const data = json.data || {};
        const results = Array.isArray(data.results) ? data.results : [];
        const jobIds = results.map((r) => r.job_id).filter(Boolean);
        lastBurstTraceIds = jobIds;
        try {
            localStorage.setItem(LS_QUEUE_BURST, JSON.stringify(jobIds));
        } catch (_e) {
            // ignore
        }
        for (const row of results) {
            if (row.processed && row.job_id) {
                recordFcmAccepted(String(row.job_id), {
                    source: 'queue_burst',
                    burst_index: row.index,
                });
            }
        }
        const processed = results.filter((r) => r.processed).length;
        if (resultEl) {
            resultEl.textContent =
                `Queue burst: ${processed}/${results.length} jobs processed on server. ` +
                'Watching this browser for receipt/display for 60s…';
        }
        renderDeliveryMatrix(lastBurstTraceIds);
        let ticks = 0;
        const poll = setInterval(() => {
            renderDeliveryMatrix(lastBurstTraceIds);
            refreshDiagnostics();
            ticks += 1;
            if (ticks >= 12) {
                clearInterval(poll);
                if (resultEl) {
                    resultEl.textContent += ' Polling finished — re-run Refresh Diagnostics or compare matrix.';
                }
            }
        }, 5000);
    } catch (e) {
        if (resultEl) {
            resultEl.textContent = 'Queue burst failed: ' + (e instanceof Error ? e.message : String(e));
        }
    } finally {
        if (btn) {
            btn.disabled = false;
        }
    }
}

async function testBurstFirebase() {
    const btn = document.getElementById('at-push-diag-burst');
    const resultEl = document.getElementById('at-push-diag-action-result');
    if (btn) {
        btn.disabled = true;
    }
    const fid = localStorage.getItem(LS_FID) || '';
    try {
        if (!fid) {
            throw new Error('No local FID. Enable notifications on this device first.');
        }
        if (resultEl) {
            resultEl.textContent = 'Waiting for Firebase / service worker init…';
        }
        await waitForPushInit();
        if (resultEl) {
            resultEl.textContent = 'Sending 10 FCM messages (this device only)…';
        }
        const res = await fetch((window.AT_BASE || '') + '/ajax/push-admin-burst-test.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-Token': csrf(),
            },
            body: JSON.stringify({ fid, count: 10 }),
        });
        const json = await res.json();
        if (!json || !json.success) {
            throw new Error((json && json.message) || 'Burst test failed.');
        }
        const data = json.data || {};
        const results = Array.isArray(data.results) ? data.results : [];
        lastBurstTraceIds = results.map((r) => r.push_trace_id).filter(Boolean);
        try {
            localStorage.setItem(LS_BURST, JSON.stringify(lastBurstTraceIds));
        } catch (_e) {
            // ignore
        }
        for (const row of results) {
            if (row.ok && row.push_trace_id) {
                recordFcmAccepted(row.push_trace_id, {
                    provider_message_id: row.provider_message_id || null,
                    burst_index: row.index,
                });
            }
        }
        const accepted = results.filter((r) => r.ok).length;
        if (resultEl) {
            resultEl.textContent =
                `Burst complete: FCM accepted ${accepted}/${results.length} on server. ` +
                'Watching this browser for receipt/display for 60s…';
        }
        renderDeliveryMatrix(lastBurstTraceIds);
        let ticks = 0;
        const poll = setInterval(() => {
            renderDeliveryMatrix(lastBurstTraceIds);
            refreshDiagnostics();
            ticks += 1;
            if (ticks >= 12) {
                clearInterval(poll);
                if (resultEl) {
                    resultEl.textContent += ' Polling finished — re-run Refresh Diagnostics or compare matrix.';
                }
            }
        }, 5000);
    } catch (e) {
        if (resultEl) {
            resultEl.textContent = 'Burst test failed: ' + (e instanceof Error ? e.message : String(e));
        }
    } finally {
        if (btn) {
            btn.disabled = false;
        }
    }
}

function wireDiagnostics() {
    const panel = document.getElementById('at-admin-push-diagnostics');
    if (!panel) {
        return;
    }
    try {
        const savedQueue = JSON.parse(localStorage.getItem(LS_QUEUE_BURST) || '[]');
        const savedFcm = JSON.parse(localStorage.getItem(LS_BURST) || '[]');
        if (Array.isArray(savedQueue) && savedQueue.length > 0) {
            lastBurstTraceIds = savedQueue;
        } else if (Array.isArray(savedFcm)) {
            lastBurstTraceIds = savedFcm;
        }
    } catch (_e) {
        // ignore
    }
    document.getElementById('at-push-diag-refresh')?.addEventListener('click', () => refreshDiagnostics());
    document.getElementById('at-push-diag-test-local')?.addEventListener('click', () => testLocalNotification());
    document.getElementById('at-push-diag-test-firebase')?.addEventListener('click', () =>
        testFirebaseNotification()
    );
    document.getElementById('at-push-diag-burst')?.addEventListener('click', () => testBurstFirebase());
    document.getElementById('at-push-diag-queue-burst')?.addEventListener('click', () => testBurstQueue());
    panel.addEventListener('toggle', () => {
        if (panel.open) {
            refreshDiagnostics();
        }
    });
    if (panel.open) {
        refreshDiagnostics();
    }
}

wireDiagnostics();