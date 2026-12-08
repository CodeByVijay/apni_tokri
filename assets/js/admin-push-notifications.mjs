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
    const { getMessaging, register, onRegistered, onUnregistered, unregister } = await import(
        `https://www.gstatic.com/firebasejs/${SDK}/firebase-messaging.js`
    );
    return { initializeApp, getApp, getApps, getMessaging, register, onRegistered, onUnregistered, unregister };
}

async function sendFidToServer(cfg, fid, permission) {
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

async function removeFidFromServer(cfg, fid) {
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
    const { initializeApp, getApp, getApps, getMessaging, onRegistered, onUnregistered } = messagingApi;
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
            await removeFidFromServer(cfg, fid);
            localStorage.removeItem(LS_FID);
        });
    }
    const reg = await navigator.serviceWorker.register(cfg.serviceWorkerUrl);
    reg.active?.postMessage({
        type: 'PUSH_INIT',
        firebase: cfg.firebase,
        vapidKey: cfg.vapidKey,
        configVersion: cfg.configVersion,
    });
    return messagingInstance;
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
    await register(messaging, { vapidKey: cfg.vapidKey, serviceWorkerRegistration: await navigator.serviceWorker.ready });
}

export async function disableAdminPush() {
    const cfg = await fetchConfig();
    if (!cfg) return;
    const messaging = await ensureMessaging(cfg);
    const { unregister } = messagingApi;
    await unregister(messaging);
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
                if (statusEl) statusEl.textContent = e instanceof Error ? e.message : 'Could not enable notifications.';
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
            } catch (e) {
                if (statusEl) statusEl.textContent = 'Could not disable notifications.';
            } finally {
                disableBtn.disabled = false;
            }
        });
    }
}

bindButtons();