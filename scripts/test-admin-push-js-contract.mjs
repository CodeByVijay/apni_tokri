/**
 * Static contract test for admin push JS (no browser). Run: node scripts/test-admin-push-js-contract.mjs
 */
import fs from 'fs';
import path from 'path';
import { fileURLToPath } from 'url';

const root = path.dirname(fileURLToPath(import.meta.url)) + '/..';
const adminPath = path.join(root, 'assets/js/admin-push-notifications.mjs');
const swPath = path.join(root, 'firebase-messaging-sw.js');

function fail(msg) {
    console.error('FAIL', msg);
    process.exitCode = 1;
}

function ok(msg) {
    console.log('OK', msg);
}

const admin = fs.readFileSync(adminPath, 'utf8');
const sw = fs.readFileSync(swPath, 'utf8');

if (admin.includes('push-display-utils')) {
    fail('admin module must not import push-display-utils (single-file deploy)');
} else {
    ok('admin has no push-display-utils import');
}

if (admin.includes('SHOW_PUSH')) {
    fail('admin must not depend on SHOW_PUSH postMessage');
} else {
    ok('admin has no SHOW_PUSH');
}

if (!admin.includes('reg.showNotification') && !admin.includes('.showNotification(title')) {
    fail('admin must call registration.showNotification for foreground');
} else {
    ok('admin uses registration.showNotification');
}

if (!admin.includes('onMessage(messagingInstance')) {
    fail('admin must register onMessage');
} else {
    ok('admin registers onMessage');
}

if (!admin.includes('new Notification')) {
    fail('admin should keep new Notification as desktop fallback');
} else {
    ok('admin has Notification API fallback');
}

if (sw.includes('SHOW_PUSH')) {
    fail('SW should not rely on SHOW_PUSH after regression fix');
} else {
    ok('SW has no SHOW_PUSH handler');
}

if (!sw.includes('onBackgroundMessage')) {
    fail('SW must attach onBackgroundMessage');
} else {
    ok('SW has onBackgroundMessage');
}

if (!sw.includes('ensureMessagingReady')) {
    fail('SW must cold-start Firebase');
} else {
    ok('SW cold-start init present');
}

if (!sw.includes('GET_SW_DIAG')) {
    fail('SW should expose GET_SW_DIAG for diagnostics');
} else {
    ok('SW diagnostics reader present');
}

if (process.exitCode) {
    console.log('\nSummary: FAILED');
    process.exit(1);
}
console.log('\nSummary: all checks passed');