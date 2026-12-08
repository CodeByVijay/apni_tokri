/**
 * Admin web push — FID registration (server session identifies admin).
 * Foreground display: registration.showNotification() (mobile + desktop); desktop fallback new Notification().
 */
const SDK = '13.2.0';
const LS_FID = 'at_admin_push_fid';
const LS_CFG = 'at_admin_push_cfg_version';
const LS_DIAG = 'at_admin_push_diag';
const LS_DELIVERY = 'at_admin_push_delivery_track';

function maskFid(fid) {
    if (!fid || typeof fid !== 'string') {
        return '—';
    }
    if (fid.length <= 10) {
        return fid.slice(0, 4) + '…';
    }
    return fid.slice(0, 8) + '…' + fid.slice(-4);
}

function sanitizeDiagDetail(detail) {
    if (detail === null || detail === undefined) {
        return detail;
    }
    if (typeof detail === 'string') {
        return detail.length > 240 ? detail.slice(0, 240) + '…' : detail;
    }
    if (typeof detail !== 'object') {
        return detail;
    }
    const out = Array.isArray(detail) ? [...detail] : { ...detail };
    for (const key of Object.keys(out)) {
        if (/fid|token|vapid|apikey|secret|password/i.test(key)) {
            const v = out[key];
            out[key] = typeof v === 'string' ? maskFid(v) : '[redacted]';
        }
    }
    return out;
}

function csrf() {
    const el = document.querySelector('meta[name="csrf-token"]');
    return el ? el.getAttribute('content') : '';
}

function pushDiag(event, detail) {
    const entry = {
        t: new Date().toISOString(),
        event,
        detail: sanitizeDiagDetail(detail ?? null),
    };
    try {
        console.info('[AT_ADMIN_PUSH]', entry);
    } catch (_e) {
        // ignore
    }
    try {
        const arr = JSON.parse(localStorage.getItem(LS_DIAG) || '[]');
        arr.push(entry);
        while (arr.length > 80) {
            arr.shift();
        }
        localStorage.setItem(LS_DIAG, JSON.stringify(arr));
    } catch (_e) {
        // ignore
    }
}

function detectPushCapabilities() {
    const checks = [];
    const issues = [];
    const add = (code, label, ok) => {
        checks.push({ code, label, ok });
        if (!ok) {
            issues.push(label);
        }
    };
    add('secure', 'Secure context (HTTPS)', window.isSecureContext);
    add('sw', 'Service workers', 'serviceWorker' in navigator);
    add('notification', 'Notifications API', 'Notification' in window);
    add('push', 'Push API (PushManager)', 'PushManager' in window);
    const standalone =
        typeof window.matchMedia === 'function' &&
        (window.matchMedia('(display-mode: standalone)').matches ||
            window.matchMedia('(display-mode: fullscreen)').matches ||
            navigator.standalone === true);
    if (navigator.maxTouchPoints > 0 && !('PushManager' in window)) {
        checks.push({
            code: 'pwa_hint',
            label: standalone ? 'Installed web app' : 'Install to Home Screen may be required',
            ok: standalone,
        });
        if (!standalone) {
            issues.push('Web Push may require adding this site to your home screen on this device.');
        }
    }
    return { supported: issues.length === 0, issues, checks };
}

function applyCapabilityUi() {
    const cap = detectPushCapabilities();
    const capEl = document.getElementById('at-admin-push-capability');
    const enableBtn = document.getElementById('at-admin-push-enable');
    const statusEl = document.getElementById('at-admin-push-status');
    if (capEl) {
        if (!cap.supported) {
            capEl.textContent = cap.issues.join(' ');
            capEl.hidden = false;
        } else {
            capEl.hidden = true;
            capEl.textContent = '';
        }
    }
    if (!cap.supported && enableBtn) {
        enableBtn.disabled = true;
        if (statusEl) {
            statusEl.textContent = 'Push is not available in this browser.';
        }
    }
    pushDiag('capabilities', { supported: cap.supported });
    return cap;
}

function deliveryKeyFromPayload(payload) {
    const data = payload?.data || {};
    const key = data.job_id || data.push_trace_id;
    return key ? String(key) : '';
}

function loadDeliveryTrack() {
    try {
        const raw = localStorage.getItem(LS_DELIVERY);
        if (!raw) {
            return { jobs: {}, order: [] };
        }
        const parsed = JSON.parse(raw);
        if (!parsed || typeof parsed !== 'object') {
            return { jobs: {}, order: [] };
        }
        parsed.jobs = parsed.jobs && typeof parsed.jobs === 'object' ? parsed.jobs : {};
        parsed.order = Array.isArray(parsed.order) ? parsed.order : [];
        return parsed;
    } catch (_e) {
        return { jobs: {}, order: [] };
    }
}

function saveDeliveryTrack(state) {
    try {
        while (state.order.length > 120) {
            const drop = state.order.shift();
            if (drop && state.jobs[drop]) {
                delete state.jobs[drop];
            }
        }
        localStorage.setItem(LS_DELIVERY, JSON.stringify(state));
    } catch (_e) {
        // ignore
    }
}

function recordDeliveryPhase(jobKey, phase, detail) {
    if (!jobKey) {
        return;
    }
    const state = loadDeliveryTrack();
    if (!state.jobs[jobKey]) {
        state.jobs[jobKey] = { phases: {} };
        state.order.push(jobKey);
    }
    state.jobs[jobKey].phases[phase] = {
        t: new Date().toISOString(),
        detail: sanitizeDiagDetail(detail ?? null),
    };
    state.jobs[jobKey].updated = new Date().toISOString();
    saveDeliveryTrack(state);
    pushDiag('delivery_' + phase, { jobKey, detail: sanitizeDiagDetail(detail ?? null) });
}

function recordFcmAccepted(jobKey, detail) {
    if (!jobKey) {
        return;
    }
    recordDeliveryPhase(jobKey, 'fcm_accepted', detail);
}

function notificationTag(payload) {
    const data = payload?.data || {};
    if (data.job_id) {
        return 'at-push-job-' + String(data.job_id);
    }
    if (data.push_trace_id) {
        return 'at-push-trace-' + String(data.push_trace_id);
    }
    if (data.business_event_id) {
        return 'at-push-biz-' + String(data.business_event_id);
    }
    if (data.event_id) {
        return 'at-push-ev-' + String(data.event_id);
    }
    return 'at-push-ephemeral-' + Date.now() + '-' + Math.random().toString(36).slice(2, 8);
}

function extractPushContent(payload) {
    const n = payload?.notification || {};
    const d = payload?.data || {};
    return {
        title: n.title || d.title || 'Veggie Tokri',
        body: n.body || d.body || '',
    };
}

async function postServerAck(payload, stage) {
    const data = payload?.data || {};
    const logId = parseInt(data.delivery_log_id, 10);
    const token = data.ack_token;
    if (!logId || !token) {
        return;
    }
    try {
        await fetch((window.AT_BASE || '') + '/ajax/push-ack-admin.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify({
                delivery_log_id: logId,
                ack_token: token,
                stage,
            }),
        });
    } catch (_e) {
        // ignore
    }
}

function buildShowOptions(payload, defaultIcon) {
    const content = extractPushContent(payload);
    const title = content.title;
    const body = content.body;
    const icon =
        (payload?.notification && payload.notification.icon) ||
        (payload?.data && payload.data.icon) ||
        defaultIcon ||
        undefined;
    const data = payload?.data && typeof payload.data === 'object' ? { ...payload.data } : {};
    const options = {
        body,
        data,
        tag: notificationTag(payload),
        renotify: true,
    };
    if (icon) {
        options.icon = icon;
    }
    return { title, options };
}

async function showForegroundNotification(payload) {
    const jobKey = deliveryKeyFromPayload(payload);
    pushDiag('foreground_onMessage', {
        hasNotification: !!(payload && payload.notification),
        jobKey: jobKey || null,
        dataKeys: payload?.data ? Object.keys(payload.data) : [],
        visible: document.visibilityState,
    });
    if (jobKey) {
        recordDeliveryPhase(jobKey, 'fg_received', { visible: document.visibilityState });
    }
    postServerAck(payload, 'device_received');
    if (typeof Notification === 'undefined' || Notification.permission !== 'granted') {
        pushDiag('display_skip', 'permission_not_granted');
        if (jobKey) {
            recordDeliveryPhase(jobKey, 'display_skip', { reason: 'permission' });
        }
        return;
    }
    const defaultIcon = window.__atAdminPushDefaultIcon || '';
    const { title, options } = buildShowOptions(payload, defaultIcon);

    if ('serviceWorker' in navigator) {
        try {
            const reg = await navigator.serviceWorker.ready;
            await reg.showNotification(title, options);
            pushDiag('display_ok', { path: 'registration', jobKey: jobKey || null, tag: options.tag });
            if (jobKey) {
                recordDeliveryPhase(jobKey, 'display_ok', { path: 'registration', tag: options.tag });
            }
            postServerAck(payload, 'display_ok');
            return;
        } catch (e) {
            pushDiag('display_registration_failed', { error: String(e), jobKey: jobKey || null });
            if (jobKey) {
                recordDeliveryPhase(jobKey, 'display_fail', { path: 'registration', error: String(e) });
            }
        }
    }

    try {
        new Notification(title, options);
        pushDiag('display_ok', { path: 'notification_api', jobKey: jobKey || null });
        if (jobKey) {
            recordDeliveryPhase(jobKey, 'display_ok', { path: 'notification_api' });
        }
        postServerAck(payload, 'display_ok');
    } catch (e) {
        pushDiag('display_failed', { error: String(e), jobKey: jobKey || null });
        if (jobKey) {
            recordDeliveryPhase(jobKey, 'display_fail', { path: 'notification_api', error: String(e) });
        }
    }
}

async function fetchConfig() {
    const res = await fetch((window.AT_BASE || '') + '/ajax/push-config.php', {
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
    });
    const json = await res.json();
    return json && json.success ? json.data : null;
}

async function loadMessagingApi() {
    const { initializeApp, getApp, getApps } = await import(
        `https://www.gstatic.com/firebasejs/${SDK}/firebase-app.js`
    );
    const {
        getMessaging,
        register,
        onRegistered,
        onUnregistered,
        onMessage,
        unregister,
    } = await import(`https://www.gstatic.com/firebasejs/${SDK}/firebase-messaging.js`);
    return {
        initializeApp,
        getApp,
        getApps,
        getMessaging,
        register,
        onRegistered,
        onUnregistered,
        onMessage,
        unregister,
    };
}

async function postPushInit(reg, cfg) {
    await navigator.serviceWorker.ready;
    const target = reg.active || reg.waiting || reg.installing;
    if (!target) {
        pushDiag('push_init_skip', 'no_sw_client');
        return;
    }
    target.postMessage({
        type: 'PUSH_INIT',
        firebase: cfg.firebase,
        vapidKey: cfg.vapidKey,
        configVersion: cfg.configVersion,
        notificationIcon: cfg.notificationIcon || '',
    });
    pushDiag('push_init_sent', { configVersion: cfg.configVersion || '' });
}

async function sendFidToServer(cfg, fid, permission) {
    const prevFid = localStorage.getItem(LS_FID);
    const prevCfg = localStorage.getItem(LS_CFG);
    if (prevFid === fid && prevCfg === (cfg.configVersion || '')) {
        return;
    }
    await fetch((window.AT_BASE || '') + '/ajax/push-register-admin.php', {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-Token': csrf(),
        },
        body: JSON.stringify({ fid, platform: 'web', target_type: 'fid', permission }),
    });
    localStorage.setItem(LS_FID, fid);
    localStorage.setItem(LS_CFG, cfg.configVersion || '');
    pushDiag('fid_registered_server', { fidPrefix: fid.slice(0, 8) });
}

async function removeFidFromServer(fid) {
    if (!fid) return;
    await fetch((window.AT_BASE || '') + '/ajax/push-unregister-admin.php', {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-Token': csrf(),
        },
        body: JSON.stringify({ fid, platform: 'web', target_type: 'fid' }),
    });
}

let messagingApi = null;
let messagingInstance = null;

async function ensureMessaging(cfg) {
    if (!messagingApi) {
        messagingApi = await loadMessagingApi();
    }
    const { initializeApp, getApp, getApps, getMessaging, onRegistered, onUnregistered, onMessage } =
        messagingApi;
    if (!getApps().length) {
        initializeApp(cfg.firebase);
    }
    if (!messagingInstance) {
        messagingInstance = getMessaging(getApp());
    }
    if (!window.__atAdminPushHandlers) {
        window.__atAdminPushHandlers = true;
        onRegistered(messagingInstance, async (fid) => {
            await sendFidToServer(cfg, fid, Notification.permission);
        });
        onUnregistered(messagingInstance, async (fid) => {
            await removeFidFromServer(fid);
            localStorage.removeItem(LS_FID);
            localStorage.removeItem(LS_CFG);
        });
        onMessage(messagingInstance, (payload) => {
            showForegroundNotification(payload).catch((e) => {
                pushDiag('foreground_handler_error', String(e));
            });
        });
    }
    window.__atAdminPushDefaultIcon = cfg.notificationIcon || '';
    const reg = await navigator.serviceWorker.register(cfg.serviceWorkerUrl, { scope: '/' });
    await postPushInit(reg, cfg);
    pushDiag('messaging_ready', {
        configVersion: cfg.configVersion || '',
        fidLocal: (localStorage.getItem(LS_FID) || '').slice(0, 8),
    });
    return messagingInstance;
}

async function syncRegistrationIfNeeded(cfg, messaging) {
    const storedFid = localStorage.getItem(LS_FID);
    const storedCfg = localStorage.getItem(LS_CFG);
    const cfgVer = cfg.configVersion || '';
    if (storedFid && storedCfg === cfgVer) {
        return;
    }
    const { register } = messagingApi;
    await register(messaging, {
        vapidKey: cfg.vapidKey,
        serviceWorkerRegistration: await navigator.serviceWorker.ready,
    });
}

export async function enableAdminPush() {
    const cap = detectPushCapabilities();
    if (!cap.supported) {
        throw new Error(cap.issues.join(' ') || 'This browser cannot receive web push notifications.');
    }
    const cfg = await fetchConfig();
    if (!cfg || !cfg.enabled) {
        throw new Error('Push is not configured. Add and activate a Firebase project first.');
    }
    const perm = await Notification.requestPermission();
    if (perm !== 'granted') {
        throw new Error('Notification permission was not granted.');
    }
    const messaging = await ensureMessaging(cfg);
    const { register } = messagingApi;
    await register(messaging, {
        vapidKey: cfg.vapidKey,
        serviceWorkerRegistration: await navigator.serviceWorker.ready,
    });
}

export async function disableAdminPush() {
    const cfg = await fetchConfig();
    if (!cfg) return;
    const messaging = await ensureMessaging(cfg);
    const { unregister } = messagingApi;
    await unregister(messaging);
    localStorage.removeItem(LS_FID);
    localStorage.removeItem(LS_CFG);
}

async function passiveAdminPushInit() {
    if (!('Notification' in window) || !('serviceWorker' in navigator)) {
        return;
    }
    applyCapabilityUi();
    if (Notification.permission !== 'granted') {
        return;
    }
    const cfg = await fetchConfig();
    if (!cfg || !cfg.enabled) {
        return;
    }
    try {
        const messaging = await ensureMessaging(cfg);
        await syncRegistrationIfNeeded(cfg, messaging);
    } catch (e) {
        pushDiag('passive_init_failed', String(e));
    }
}

function bindButtons() {
    const enableBtn = document.getElementById('at-admin-push-enable');
    const disableBtn = document.getElementById('at-admin-push-disable');
    const statusEl = document.getElementById('at-admin-push-status');
    if (enableBtn) {
        enableBtn.addEventListener('click', async () => {
            enableBtn.disabled = true;
            try {
                await enableAdminPush();
                if (statusEl) statusEl.textContent = 'Notifications enabled on this device.';
            } catch (e) {
                if (statusEl) {
                    statusEl.textContent =
                        e instanceof Error ? e.message : 'Could not enable notifications.';
                }
            } finally {
                enableBtn.disabled = false;
                applyCapabilityUi();
            }
        });
    }
    if (disableBtn) {
        disableBtn.addEventListener('click', async () => {
            disableBtn.disabled = true;
            try {
                await disableAdminPush();
                if (statusEl) statusEl.textContent = 'Notifications disabled on this device.';
            } catch (_e) {
                if (statusEl) statusEl.textContent = 'Could not disable notifications.';
            } finally {
                disableBtn.disabled = false;
            }
        });
    }
    if (statusEl) {
        statusEl.title =
            'Diagnostics: DevTools console → filter AT_ADMIN_PUSH; or ATAdminPushDiag() in console.';
    }
}

if ('serviceWorker' in navigator) {
    navigator.serviceWorker.addEventListener('message', (event) => {
        const data = event.data || {};
        if (data.type === 'AT_PUSH_DELIVERY' && data.jobKey) {
            recordDeliveryPhase(data.jobKey, data.phase, data.detail);
        }
    });
    if (!window.__atAdminPushControllerHook) {
        window.__atAdminPushControllerHook = true;
        navigator.serviceWorker.addEventListener('controllerchange', () => {
            pushDiag('sw_controllerchange', null);
            if (Notification.permission !== 'granted') {
                return;
            }
            fetchConfig()
                .then((cfg) => (cfg && cfg.enabled ? ensureMessaging(cfg) : null))
                .catch((e) => pushDiag('sw_controllerchange_init_failed', String(e)));
        });
    }
}

applyCapabilityUi();
bindButtons();

const adminPushInitPromise = passiveAdminPushInit();
window.__atAdminPushInitPromise = adminPushInitPromise;

if (typeof window !== 'undefined') {
    window.ATAdminPushDiag = () => {
        try {
            return JSON.parse(localStorage.getItem(LS_DIAG) || '[]');
        } catch (_e) {
            return [];
        }
    };
    window.ATAdminPushMaskFid = maskFid;
    window.ATAdminPushCapabilities = detectPushCapabilities;
    window.ATAdminPushDeliveryTrack = () => loadDeliveryTrack();
    window.ATAdminPushRecordFcmAccepted = recordFcmAccepted;
}