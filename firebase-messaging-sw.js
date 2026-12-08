/* eslint-disable no-undef */
/**
 * Firebase Cloud Messaging service worker (Web Push).
 * Firebase JS SDK 13.2.0 compat — admin + customer background delivery.
 */
importScripts('https://www.gstatic.com/firebasejs/13.2.0/firebase-app-compat.js');
importScripts('https://www.gstatic.com/firebasejs/13.2.0/firebase-messaging-compat.js');
/** Official pattern: load project config synchronously before any push can arrive. */
try {
    importScripts(new URL('ajax/push-sw-bootstrap.php', self.location.href).href);
} catch (bootstrapErr) {
    self.__AT_PUSH_BOOTSTRAP = null;
    try {
        console.warn('[AT_PUSH_SW] bootstrap importScripts failed', bootstrapErr);
    } catch (_e) {
        // ignore
    }
}

let messaging = null;
let currentConfigVersion = '';
let defaultNotificationIcon = '';
let backgroundHandlerAttached = false;
/** @type {Promise<boolean>|null} */
let messagingReadyPromise = null;

const SW_DIAG_DB = 'at-push-diag-v1';
const SW_DIAG_STORE = 'events';
const SW_DIAG_MAX = 80;

function sanitizeSwDetail(detail) {
    if (detail === null || detail === undefined) {
        return detail;
    }
    if (typeof detail === 'string') {
        return detail.length > 240 ? detail.slice(0, 240) + '…' : detail;
    }
    if (typeof detail !== 'object') {
        return detail;
    }
    const out = {};
    Object.keys(detail).forEach((key) => {
        if (/fid|token|vapid|apikey|secret/i.test(key)) {
            out[key] = '[redacted]';
        } else {
            out[key] = detail[key];
        }
    });
    return out;
}

function openSwDiagDb() {
    return new Promise((resolve, reject) => {
        const req = indexedDB.open(SW_DIAG_DB, 1);
        req.onerror = () => reject(req.error);
        req.onupgradeneeded = () => {
            const db = req.result;
            if (!db.objectStoreNames.contains(SW_DIAG_STORE)) {
                db.createObjectStore(SW_DIAG_STORE, { keyPath: 'id', autoIncrement: true });
            }
        };
        req.onsuccess = () => resolve(req.result);
    });
}

function persistSwDiag(entry) {
    openSwDiagDb()
        .then((db) => {
            const tx = db.transaction(SW_DIAG_STORE, 'readwrite');
            tx.objectStore(SW_DIAG_STORE).add(entry);
            return new Promise((resolve, reject) => {
                tx.oncomplete = () => resolve(db);
                tx.onerror = () => reject(tx.error);
            });
        })
        .then((db) => {
            const tx = db.transaction(SW_DIAG_STORE, 'readwrite');
            const store = tx.objectStore(SW_DIAG_STORE);
            const countReq = store.count();
            countReq.onsuccess = () => {
                const extra = countReq.result - SW_DIAG_MAX;
                if (extra <= 0) {
                    return;
                }
                const cursorReq = store.openCursor();
                let removed = 0;
                cursorReq.onsuccess = () => {
                    const cursor = cursorReq.result;
                    if (!cursor || removed >= extra) {
                        return;
                    }
                    cursor.delete();
                    removed += 1;
                    cursor.continue();
                };
            };
        })
        .catch(() => {});
}

function readSwDiag(limit) {
    return openSwDiagDb()
        .then((db) => {
            return new Promise((resolve, reject) => {
                const tx = db.transaction(SW_DIAG_STORE, 'readonly');
                const req = tx.objectStore(SW_DIAG_STORE).getAll();
                req.onsuccess = () => {
                    const rows = Array.isArray(req.result) ? req.result : [];
                    resolve(rows.slice(-limit));
                };
                req.onerror = () => reject(req.error);
            });
        })
        .catch(() => []);
}

function pushSwDiag(event, detail) {
    const payload = sanitizeSwDetail(detail || '');
    try {
        console.info('[AT_PUSH_SW]', event, payload || '');
    } catch (_e) {
        // ignore
    }
    persistSwDiag({
        t: new Date().toISOString(),
        event: String(event),
        detail: payload,
    });
}

function pushConfigUrl() {
    const scope = self.registration?.scope || new URL('./', self.location.href).href;
    return new URL('ajax/push-config.php', scope).href;
}

function payloadIcon(payload) {
    return (
        (payload.notification && payload.notification.icon) ||
        (payload.data && payload.data.icon) ||
        defaultNotificationIcon ||
        undefined
    );
}

function payloadDeliveryKey(payload) {
    const data = (payload && payload.data) || {};
    const key = data.job_id || data.push_trace_id;
    return key ? String(key) : '';
}

function notificationTag(payload) {
    const data = payload.data || {};
    if (data.job_id) {
        return 'at-push-job-' + String(data.job_id);
    }
    if (data.push_trace_id) {
        return 'at-push-trace-' + String(data.push_trace_id);
    }
    if (data.event_id) {
        return 'at-push-ev-' + String(data.event_id);
    }
    return 'at-push-ephemeral-' + Date.now() + '-' + Math.random().toString(36).slice(2, 8);
}

function notifyClientsDelivery(phase, payload, detail) {
    const jobKey = payloadDeliveryKey(payload);
    if (!jobKey || !self.clients || !self.clients.matchAll) {
        return;
    }
    self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((list) => {
        list.forEach((client) => {
            client.postMessage({
                type: 'AT_PUSH_DELIVERY',
                phase,
                jobKey,
                detail: detail || null,
            });
        });
    });
}

function extractPushContent(payload) {
    const n = (payload && payload.notification) || {};
    const d = (payload && payload.data) || {};
    return {
        title: n.title || d.title || 'Veggie Tokri',
        body: n.body || d.body || '',
    };
}

function pushAckUrl() {
    const scope = self.registration?.scope || new URL('./', self.location.href).href;
    return new URL('ajax/push-ack-admin.php', scope).href;
}

function postServerAck(payload, stage) {
    const data = (payload && payload.data) || {};
    const logId = parseInt(data.delivery_log_id, 10);
    const token = data.ack_token;
    if (!logId || !token) {
        return;
    }
    fetch(pushAckUrl(), {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({
            delivery_log_id: logId,
            ack_token: token,
            stage: stage,
        }),
    }).catch(() => {});
}

function showBackgroundNotification(payload) {
    const jobKey = payloadDeliveryKey(payload);
    const content = extractPushContent(payload);
    const title = content.title;
    const options = {
        body: content.body,
        data: payload.data || {},
        icon: payloadIcon(payload),
        tag: notificationTag(payload),
        renotify: true,
    };
    postServerAck(payload, 'device_received');
    pushSwDiag('show_attempt', { source: 'fcm_background', tag: options.tag, jobKey, title });
    return self.registration.showNotification(title, options).then(
        () => {
            pushSwDiag('show_ok', { tag: options.tag, jobKey });
            postServerAck(payload, 'display_ok');
            notifyClientsDelivery('sw_show_ok', payload, { tag: options.tag });
        },
        (err) => {
            pushSwDiag('show_failed', { tag: options.tag, jobKey, error: String(err) });
            notifyClientsDelivery('sw_show_failed', payload, { error: String(err) });
        }
    );
}

function attachBackgroundHandler() {
    if (!messaging || backgroundHandlerAttached) {
        return;
    }
    backgroundHandlerAttached = true;
    messaging.onBackgroundMessage((payload) => {
        const jobKey = payloadDeliveryKey(payload);
        pushSwDiag('background_onMessage', {
            hasNotification: !!(payload && payload.notification),
            jobKey,
            dataKeys: payload && payload.data ? Object.keys(payload.data) : [],
        });
        notifyClientsDelivery('bg_received', payload, {});
        return showBackgroundNotification(payload);
    });
}

function firebaseOptionsMatch(data) {
    if (!data || !data.firebase || !firebase.apps.length) {
        return false;
    }
    const opts = firebase.apps[0].options || {};
    const incoming = data.firebase;
    return (
        String(opts.projectId || '') === String(incoming.projectId || '') &&
        String(opts.appId || '') === String(incoming.appId || '')
    );
}

function initMessagingFromConfigData(data, source) {
    if (!data || !data.firebase) {
        return false;
    }
    defaultNotificationIcon = data.notificationIcon || defaultNotificationIcon;
    currentConfigVersion = data.configVersion || currentConfigVersion;
    if (!firebase.apps.length) {
        firebase.initializeApp(data.firebase);
    }
    if (!messaging) {
        messaging = firebase.messaging();
    }
    if (!backgroundHandlerAttached) {
        attachBackgroundHandler();
    }
    pushSwDiag('firebase_ready', { configVersion: currentConfigVersion, source: source || 'unknown' });
    return backgroundHandlerAttached;
}

function bootstrapFirebaseSynchronously() {
    const data = self.__AT_PUSH_BOOTSTRAP;
    if (!data || !data.enabled || !data.firebase) {
        pushSwDiag('bootstrap_skipped', { reason: 'missing_or_disabled' });
        return false;
    }
    const ok = initMessagingFromConfigData(data, 'importScripts');
    if (ok) {
        messagingReadyPromise = Promise.resolve(true);
    }
    return ok;
}

function applyPushConfig(data) {
    if (!data || !data.firebase || !data.vapidKey) {
        pushSwDiag('config_invalid', {});
        return Promise.resolve(false);
    }
    const nextVersion = data.configVersion || '';
    defaultNotificationIcon = data.notificationIcon || defaultNotificationIcon;

    if (nextVersion !== '' && nextVersion === currentConfigVersion && messaging && backgroundHandlerAttached) {
        return Promise.resolve(true);
    }
    if (firebaseOptionsMatch(data) && messaging) {
        currentConfigVersion = nextVersion;
        backgroundHandlerAttached = false;
        attachBackgroundHandler();
        pushSwDiag('handler_reattach', { configVersion: currentConfigVersion, source: 'push_init' });
        messagingReadyPromise = Promise.resolve(true);
        return Promise.resolve(true);
    }

    currentConfigVersion = nextVersion;
    backgroundHandlerAttached = false;
    messagingReadyPromise = null;
    messaging = null;

    if (firebase.apps.length) {
        return firebase
            .app()
            .delete()
            .catch(() => {})
            .then(() => {
                firebase.initializeApp(data.firebase);
                messaging = firebase.messaging();
                attachBackgroundHandler();
                pushSwDiag('firebase_ready', { configVersion: currentConfigVersion, source: 'push_init_reinit' });
                return true;
            });
    }
    return Promise.resolve(initMessagingFromConfigData(data, 'push_init'));
}

function ensureMessagingReady() {
    if (messaging && backgroundHandlerAttached) {
        return Promise.resolve(true);
    }
    if (firebase.apps.length && messaging && !backgroundHandlerAttached) {
        attachBackgroundHandler();
        if (backgroundHandlerAttached) {
            return Promise.resolve(true);
        }
    }
    if (!messagingReadyPromise) {
        messagingReadyPromise = loadConfigFromNetwork().then((ok) => {
            if (!ok) {
                messagingReadyPromise = null;
            }
            return ok;
        });
    }
    return messagingReadyPromise;
}

function loadConfigFromNetwork() {
    return fetch(pushConfigUrl(), {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
    })
        .then((res) => res.json())
        .then((json) => {
            if (!json || !json.success || !json.data || !json.data.enabled) {
                pushSwDiag('config_fetch_disabled', {});
                return false;
            }
            return applyPushConfig(json.data);
        })
        .catch((err) => {
            pushSwDiag('config_fetch_error', { error: String(err) });
            return false;
        });
}

self.addEventListener('install', (event) => {
    event.waitUntil(self.skipWaiting());
});

self.addEventListener('activate', (event) => {
    const ready =
        messaging && backgroundHandlerAttached
            ? Promise.resolve(true)
            : ensureMessagingReady();
    event.waitUntil(Promise.all([self.clients.claim(), ready]).then(() => undefined));
});

self.addEventListener('push', (event) => {
    if (backgroundHandlerAttached) {
        return;
    }
    event.waitUntil(
        ensureMessagingReady().then((ok) => {
            pushSwDiag('push_wait_init', { ok: !!ok, handler: backgroundHandlerAttached });
        })
    );
});

self.addEventListener('message', (event) => {
    const data = event.data || {};
    if (data.type === 'PUSH_INIT' && data.firebase && data.vapidKey) {
        event.waitUntil(
            applyPushConfig(data).then((ok) => {
                pushSwDiag('push_init_applied', {
                    ok: !!ok,
                    handler: backgroundHandlerAttached,
                    configVersion: currentConfigVersion,
                });
            })
        );
        return;
    }
    if (data.type === 'GET_SW_DIAG') {
        const port = event.ports && event.ports[0];
        event.waitUntil(
            readSwDiag(80).then((rows) => {
                if (port) {
                    port.postMessage(rows);
                }
            })
        );
        return;
    }
    if (data.type === 'GET_SW_STATUS') {
        const port = event.ports && event.ports[0];
        const status = {
            configVersion: currentConfigVersion,
            backgroundHandlerAttached,
            hasMessaging: !!messaging,
        };
        if (port) {
            port.postMessage(status);
        }
    }
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const data = event.notification.data || {};
    const target = data.click_url || data.link || '/';
    event.waitUntil(
        clients.matchAll({ type: 'window', includeUncontrolled: true }).then((windowClients) => {
            for (const client of windowClients) {
                if ('focus' in client) {
                    client.navigate(target);
                    return client.focus();
                }
            }
            if (clients.openWindow) {
                return clients.openWindow(target);
            }
            return undefined;
        })
    );
});

if (!bootstrapFirebaseSynchronously()) {
    ensureMessagingReady();
}