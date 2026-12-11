#!/usr/bin/env node
/**
 * Headless checks for admin label printer bar visibility logic (no Bluetooth hardware).
 * Simulates evaluateEnvironment + renderBar policy from admin-label-print-session.js.
 */
'use strict';

const assert = require('assert');

function evaluateEnvironment(ctx) {
    const { initTimedOut, AtLabelBle, AtLabelPrintNative, hasOrderModal, isSecureContext } = ctx;
    const nativeActive = AtLabelPrintNative
        && typeof AtLabelPrintNative.isActive === 'function'
        && AtLabelPrintNative.isActive();
    if (nativeActive) {
        return { kind: 'ready', api: AtLabelPrintNative };
    }
    const api = AtLabelBle || null;
    if (!api) {
        if (initTimedOut) {
            return {
                kind: 'unavailable',
                message: 'Printer unavailable. Label printing scripts could not be initialized.',
            };
        }
        return { kind: 'loading' };
    }
    if (typeof api.isSecureContextOk === 'function' && !api.isSecureContextOk()) {
        return {
            kind: 'insecure',
            message: 'Secure connection (HTTPS) is required for Bluetooth label printing.',
            api,
        };
    }
    if (typeof api.isSupported === 'function' && !api.isSupported()) {
        const pdfHint = hasOrderModal ? ' Use PDF fallback from the label print dialog.' : '';
        return {
            kind: 'unsupported',
            message: 'Bluetooth printing is not available in this browser.' + pdfHint,
            api,
        };
    }
    return { kind: 'ready', api };
}

function barVisible(env) {
    return env.kind !== 'hidden';
}

const tests = [
    ['loading', { initTimedOut: false, AtLabelBle: null }, 'reconnecting-ui'],
    ['init timeout', { initTimedOut: true, AtLabelBle: null }, 'unavailable'],
    ['unsupported browser', {
        initTimedOut: false,
        hasOrderModal: true,
        AtLabelBle: {
            isSupported: () => false,
            isSecureContextOk: () => true,
        },
    }, 'unsupported'],
    ['insecure http', {
        initTimedOut: false,
        AtLabelBle: {
            isSupported: () => true,
            isSecureContextOk: () => false,
        },
    }, 'insecure'],
    ['ready ble', {
        initTimedOut: false,
        AtLabelBle: {
            isSupported: () => true,
            isSecureContextOk: () => true,
            getState: () => ({ connectionState: 'disconnected' }),
        },
    }, 'ready'],
];

let failed = 0;
for (const [name, ctx, expectKind] of tests) {
    const env = evaluateEnvironment(ctx);
    const ok = env.kind === expectKind;
    if (!ok) {
        console.error('FAIL:', name, 'expected', expectKind, 'got', env.kind);
        failed += 1;
    } else {
        console.log('OK:', name, '→', env.kind);
    }
    assert.ok(barVisible(env), name + ' should keep toolbar visible');
}

if (failed > 0) {
    process.exit(1);
}
console.log('ALL OK — simulated environment states (not physical Bluetooth).');