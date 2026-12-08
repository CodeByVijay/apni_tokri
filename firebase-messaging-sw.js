/* eslint-disable no-undef */
/**
 * Firebase Cloud Messaging service worker (Web Push).
 * Firebase JS SDK 13.2.0 compat — admin + customer background delivery.
 */
importScripts('https://www.gstatic.com/firebasejs/13.2.0/firebase-app-compat.js');
importScripts('https://www.gstatic.com/firebasejs/13.2.0/firebase-messaging-compat.js');

let messaging = null;
let currentConfigVersion = '';
let defaultNotificationIcon = '';
let backgroundHandlerAttached = false;
/** @type {Promise<boolean>|null} */
let messagingReadyPromise = null;

/** @type {Map<string, number>} */
const recentNotificationKeys = new Map();
const DEDUPE_MS = 10000;

function pushSwDiag(event, detail) {
    try {
        console.info('[AT_PUSH_SW]', event, detail || '');
    } catch (_e) {
        // ignore
    }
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

function notificationTag(payload) {
    const data = payload.data || {};
    if (data.job_id) {
        return 'at-push-job-' + String(data.job_id);
    }
    if (data.event_id) {
        return 'at-push-ev-' + String(data.event_id);
    }
    const title = (payload.notification && payload.notification.title) || '';
    const body = (payload.notification && payload.notification.body) || '';
    return 'at-push-' + title + '|' + body;
}

function shouldSkipDuplicate(key) {
    const now = Date.now();
    const last = recentNotificationKeys.get(key);
    if (last !== undefined && now - last < DEDUPE_MS) {
        return true;
    }
    recentNotificationKeys.set(key, now);
    if (recentNotificationKeys.size > 40) {
        recentNotificationKeys.forEach((ts, k) => {
            if (now - ts > DEDUPE_MS * 2) {
                recentNotificationKeys.delete(k);
            }
        });
    }
    return false;
}

function showPushNotification(payload, source) {
    const tag = notificationTag(payload);
    if (shouldSkipDuplicate(tag)) {
        pushSwDiag('show_skipped_duplicate', { source, tag });
        return Promise.resolve();
    }
    const title = (payload.notification && payload.notification.title) || 'Veggie Tokri';
    const options = {
        body: (payload.notification && payload.notification.body) || '',
        data: payload.data || {},
        icon: payloadIcon(payload),
        tag,
        renotify: true,
    };
    pushSwDiag('show_attempt', { source, tag, title });
    return self.registration
        .showNotification(title, options)
        .then(() => {
            pushSwDiag('show_ok', { source, tag });
        })
        .catch((err) => {
            pushSwDiag('show_failed', { source, tag, error: String(err) });
        });
}

function attachBackgroundHandler() {
    if (!messaging || backgroundHandlerAttached) {
        return;
    }
    backgroundHandlerAttached = true;
    messaging.onBackgroundMessage((payload) => {
        pushSwDiag('background_onMessage', { hasNotification: !!(payload && payload.notification) });
        return showPushNotification(payload, 'fcm_background');
    });
}

function applyPushConfig(data) {
    if (!data || !data.firebase || !data.vapidKey) {
        return Promise.resolve(false);
    }
    const nextVersion = data.configVersion || '';
    if (nextVersion && nextVersion === currentConfigVersion && messaging) {
        defaultNotificationIcon = data.notificationIcon || defaultNotificationIcon;
        return Promise.resolve(true);
    }
    currentConfigVersion = nextVersion;
    defaultNotificationIcon = data.notificationIcon || defaultNotificationIcon;
    backgroundHandlerAttached = false;
    messagingReadyPromise = null;
    if (firebase.apps.length) {
        return firebase
            .app()
            .delete()
            .catch(() => {})
            .then(() => {
                firebase.initializeApp(data.firebase);
                messaging = firebase.messaging();
                attachBackgroundHandler();
                return true;
            });
    }
    firebase.initializeApp(data.firebase);
    messaging = firebase.messaging();
    attachBackgroundHandler();
    return Promise.resolve(true);
}

function ensureMessagingReady() {
    if (messaging && backgroundHandlerAttached) {
        return Promise.resolve(true);
    }
    if (!messagingReadyPromise) {
        messagingReadyPromise = loadConfigFromNetwork();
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
                return false;
            }
            return applyPushConfig(json.data);
        })
        .catch(() => false);
}

self.addEventListener('install', (event) => {
    event.waitUntil(self.skipWaiting());
});

self.addEventListener('activate', (event) => {
    event.waitUntil(Promise.all([self.clients.claim(), ensureMessagingReady()]).then(() => undefined));
});

self.addEventListener('push', (event) => {
    event.waitUntil(ensureMessagingReady());
});

self.addEventListener('message', (event) => {
    const data = event.data || {};
    if (data.type === 'PUSH_INIT' && data.firebase && data.vapidKey) {
        applyPushConfig(data);
        return;
    }
    if (data.type === 'SHOW_PUSH' && data.payload) {
        event.waitUntil(showPushNotification(data.payload, data.source || 'page'));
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

ensureMessagingReady();