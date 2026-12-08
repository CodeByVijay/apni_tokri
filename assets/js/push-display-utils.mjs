/**
 * Shared web push display + capability detection (admin + customer modules).
 * Uses feature detection only — no browser-name branching.
 */

const DEDUPE_CHANNEL = 'at-push-display-dedupe';

/**
 * @returns {{ supported: boolean, issues: Array<{ code: string, message: string }>, hints: string[] }}
 */
export function detectPushCapabilities() {
    const issues = [];
    const hints = [];

    if (typeof window === 'undefined') {
        issues.push({ code: 'no_window', message: 'Not running in a browser.' });
        return { supported: false, issues, hints };
    }
    if (!window.isSecureContext) {
        issues.push({
            code: 'insecure',
            message: 'Push requires HTTPS (or localhost). Open the admin site over a secure connection.',
        });
    }
    if (!('serviceWorker' in navigator)) {
        issues.push({
            code: 'no_service_worker',
            message: 'This browser does not support service workers, which are required for web push.',
        });
    }
    if (!('Notification' in window)) {
        issues.push({
            code: 'no_notification',
            message: 'This browser does not expose the Notifications API.',
        });
    }
    if (!('PushManager' in window)) {
        issues.push({
            code: 'no_push_manager',
            message: 'Web Push is not available in this browser context.',
        });
        if (navigator.maxTouchPoints > 0 && typeof window.matchMedia === 'function') {
            const standalone =
                window.matchMedia('(display-mode: standalone)').matches ||
                window.matchMedia('(display-mode: fullscreen)').matches ||
                navigator.standalone === true;
            if (!standalone) {
                hints.push(
                    'On some mobile devices you must install the site to your home screen (PWA) before push works.'
                );
            }
        }
    }

    const supported = issues.length === 0;
    return { supported, issues, hints };
}

export function capabilitySummary(cap) {
    if (cap.supported) {
        return '';
    }
    const lines = cap.issues.map((i) => i.message);
    if (cap.hints.length) {
        lines.push(...cap.hints);
    }
    return lines.join(' ');
}

export function notificationTagFromPayload(payload) {
    const data = payload?.data || {};
    if (data.job_id) {
        return 'at-push-job-' + String(data.job_id);
    }
    if (data.event_id) {
        return 'at-push-ev-' + String(data.event_id);
    }
    const title = (payload?.notification && payload.notification.title) || '';
    const body = (payload?.notification && payload.notification.body) || '';
    return 'at-push-' + title + '|' + body;
}

/**
 * @returns {{ title: string, options: NotificationOptions }}
 */
export function buildNotificationShowOptions(payload, defaultIcon) {
    const title = (payload?.notification && payload.notification.title) || 'Veggie Tokri';
    const body = (payload?.notification && payload.notification.body) || '';
    const icon =
        (payload?.notification && payload.notification.icon) ||
        (payload?.data && payload.data.icon) ||
        defaultIcon ||
        undefined;
    const data = payload?.data && typeof payload.data === 'object' ? { ...payload.data } : {};
    const options = {
        body,
        data,
        tag: notificationTagFromPayload(payload),
        renotify: true,
    };
    if (icon) {
        options.icon = icon;
    }
    return { title, options };
}

function markTabDedupe(tag) {
    try {
        if (typeof BroadcastChannel === 'undefined') {
            return false;
        }
        const ch = new BroadcastChannel(DEDUPE_CHANNEL);
        ch.postMessage({ tag, t: Date.now() });
        ch.close();
    } catch (_e) {
        // ignore
    }
    return false;
}

let lastLocalTag = '';
let lastLocalTagAt = 0;

function shouldSkipTabDedupe(tag) {
    const now = Date.now();
    if (lastLocalTag === tag && now - lastLocalTagAt < 8000) {
        return true;
    }
    lastLocalTag = tag;
    lastLocalTagAt = now;
    return false;
}

if (typeof window !== 'undefined' && typeof BroadcastChannel !== 'undefined') {
    try {
        const listen = new BroadcastChannel(DEDUPE_CHANNEL);
        listen.onmessage = (ev) => {
            const tag = ev?.data?.tag;
            if (typeof tag === 'string') {
                lastLocalTag = tag;
                lastLocalTagAt = Date.now();
            }
        };
    } catch (_e) {
        // ignore
    }
}

async function waitForActiveWorker(reg, timeoutMs = 5000) {
    if (reg.active) {
        return reg.active;
    }
    const start = Date.now();
    while (Date.now() - start < timeoutMs) {
        if (reg.active) {
            return reg.active;
        }
        await new Promise((r) => setTimeout(r, 50));
    }
    return reg.active || reg.waiting || reg.installing || null;
}

/**
 * Show a push via the service worker (required for Android foreground + cross-tab dedupe).
 * Never uses page-level `new Notification()`.
 *
 * @param {object} payload FCM payload
 * @param {string} defaultIcon absolute icon URL
 * @param {(event: string, detail?: unknown) => void} [diag]
 */
export async function displayPushViaServiceWorker(payload, defaultIcon, diag) {
    if (typeof Notification === 'undefined' || Notification.permission !== 'granted') {
        diag?.('display_skip', 'permission_not_granted');
        return { ok: false, reason: 'permission' };
    }
    if (!('serviceWorker' in navigator)) {
        diag?.('display_skip', 'no_service_worker');
        return { ok: false, reason: 'no_sw' };
    }

    const tag = notificationTagFromPayload(payload);
    if (shouldSkipTabDedupe(tag)) {
        diag?.('display_skip', 'tab_dedupe');
        return { ok: true, skipped: true, reason: 'tab_dedupe' };
    }
    markTabDedupe(tag);

    const { title, options } = buildNotificationShowOptions(payload, defaultIcon);
    const reg = await navigator.serviceWorker.ready;
    const worker = await waitForActiveWorker(reg);

    if (worker) {
        try {
            worker.postMessage({ type: 'SHOW_PUSH', payload, source: 'page_foreground' });
            diag?.('display_delegated_sw', { tag });
            return { ok: true, path: 'sw_message' };
        } catch (e) {
            diag?.('display_postMessage_failed', String(e));
        }
    }

    try {
        await reg.showNotification(title, options);
        diag?.('display_ok', 'registration_fallback');
        return { ok: true, path: 'registration_fallback' };
    } catch (e) {
        diag?.('display_failed', String(e));
        return { ok: false, reason: String(e) };
    }
}