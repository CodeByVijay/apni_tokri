/**
 * Admin web push — FID registration (server session identifies admin).
 */
const SDK = '13.2.0';
const LS_FID = 'at_admin_push_fid';
const LS_CFG = 'at_admin_push_cfg_version';

function csrf() {
    const el = document.querySelector('meta[name="csrf-token"]');
    return el ? el.getAttribute('content') : '';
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

function postPushInit(reg, cfg) {
    const target = reg.active || reg.waiting || reg.installing;
    target?.postMessage({
        type: 'PUSH_INIT',
        firebase: cfg.firebase,
        vapidKey: cfg.vapidKey,
        configVersion: cfg.configVersion,
        notificationIcon: cfg.notificationIcon || '',
    });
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
let lastPostedConfigVersion = '';

function showForegroundNotification(payload) {
    const title = (payload.notification && payload.notification.title) || 'Veggie Tokri';
    const body = (payload.notification && payload.notification.body) || '';
    const fallbackIcon = window.__atAdminPushDefaultIcon || '';
    const icon =
        (payload.notification && payload.notification.icon) ||
        (payload.data && payload.data.icon) ||
        fallbackIcon ||
        '';
    if (Notification.permission !== 'granted') {
        return;
    }
    const options = { body, data: payload.data || {} };
    if (icon) {
        options.icon = icon;
    }
    new Notification(title, options);
}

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
            showForegroundNotification(payload);
        });
    }
    window.__atAdminPushDefaultIcon = cfg.notificationIcon || '';
    const reg = await navigator.serviceWorker.register(cfg.serviceWorkerUrl, { scope: '/' });
    await navigator.serviceWorker.ready;
    const cfgVer = cfg.configVersion || '';
    if (cfgVer !== lastPostedConfigVersion) {
        postPushInit(reg, cfg);
        lastPostedConfigVersion = cfgVer;
    } else {
        postPushInit(reg, cfg);
    }
    return messagingInstance;
}

async function syncRegistrationIfNeeded(cfg, messaging) {
    const storedFid = localStorage.getItem(LS_FID);
    const storedCfg = localStorage.getItem(LS_CFG);
    const cfgVer = cfg.configVersion || '';
    const needsRegister = !storedFid || storedCfg !== cfgVer;
    if (!needsRegister) {
        return;
    }
    const { register } = messagingApi;
    await register(messaging, {
        vapidKey: cfg.vapidKey,
        serviceWorkerRegistration: await navigator.serviceWorker.ready,
    });
}

export async function enableAdminPush() {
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
    } catch (_e) {
        // Permission or network edge cases — do not block admin UI.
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
}

bindButtons();
passiveAdminPushInit();