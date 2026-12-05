#!/usr/bin/env node
/**
 * Headless layout checks for admin-label-print-cpcl.js (premium 50×30 mm layout).
 */
'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const cpclPath = path.join(__dirname, '../assets/js/admin-label-print-cpcl.js');
const code = fs.readFileSync(cpclPath, 'utf8');
const sandbox = { TextEncoder };
sandbox.globalThis = sandbox;
sandbox.window = sandbox;
vm.runInNewContext(code, sandbox);
const AtLabelCpcl = sandbox.AtLabelCpcl;

const baseLabel = {
    product_name: 'Chole Preparation Kit with Fresh Chopped Vegetables',
    net_weight: '500 g',
    mrp_display: '₹79',
    packed_date: '2026-11-29',
    best_before: '2026-12-01',
    customer_name: 'Priya Sharma',
    order_number: 'VT-261128-FCC519',
    order_id: 99999,
};

const comboCases = [
    { name: 'Customer OFF + Order OFF', opts: { dpi: 203, showOrderNumber: false, showCustomerName: false } },
    { name: 'Customer ON + Order OFF', opts: { dpi: 203, showOrderNumber: false, showCustomerName: true } },
    { name: 'Customer OFF + Order ON', opts: { dpi: 203, showOrderNumber: true, showCustomerName: false } },
    { name: 'Customer ON + Order ON', opts: { dpi: 203, showOrderNumber: true, showCustomerName: true } },
];

let failed = 0;

comboCases.forEach(function (tc) {
    const res = AtLabelCpcl.assertLayoutFits(baseLabel, tc.opts);
    const plan = res.plan;
    const ok = res.ok && plan && !plan.error;
    if (!ok) {
        failed += 1;
    }
    console.log((ok ? 'OK' : 'FAIL') + ' ' + tc.name);
    if (!ok) {
        (res.violations || [res.error]).forEach(function (v) { console.log('  ! ' + v); });
        return;
    }
    const mode = plan.header.copy.mode;
  const expectCustomerHeader = tc.opts.showCustomerName && String(baseLabel.customer_name).trim() !== '';
    if (expectCustomerHeader && mode !== 'customer') {
        failed += 1;
        console.log('  ! expected customer header mode');
    }
    if (!expectCustomerHeader && mode !== 'default') {
        failed += 1;
        console.log('  ! expected default header mode');
    }
    if (tc.opts.showOrderNumber && !plan.order) {
        failed += 1;
        console.log('  ! missing order row');
    }
    if (!tc.opts.showOrderNumber && plan.order) {
        failed += 1;
        console.log('  ! unexpected order row');
    }
    if (!textPreserved(plan)) {
        failed += 1;
        console.log('  ! product name not preserved');
    }
});

function textPreserved(plan) {
    const joined = plan.product.lines.join(' ');
    const src = String(plan.productNameSource || '').replace(/\s+/g, ' ').trim();
    return joined.replace(/\s+/g, ' ').trim() === src;
}

const edgeCases = [
    {
        name: 'empty customer + customer toggle ON uses default header',
        label: Object.assign({}, baseLabel, { customer_name: '' }),
        opts: { dpi: 203, showCustomerName: true, showOrderNumber: false },
        expectHeader: 'default',
    },
    {
        name: 'long product name',
        label: Object.assign({}, baseLabel, {
            product_name: 'Premium Artisan Vegetable Medley Preparation Kit with Fresh Chopped Vegetables',
        }),
        opts: { dpi: 203, showCustomerName: false, showOrderNumber: false },
    },
    {
        name: 'long customer name',
        label: Object.assign({}, baseLabel, {
            customer_name: 'Priya Sharma Kulkarni Venkatesan',
        }),
        opts: { dpi: 203, showCustomerName: true, showOrderNumber: false },
    },
];

edgeCases.forEach(function (tc) {
    const res = AtLabelCpcl.assertLayoutFits(tc.label, tc.opts);
    const ok = res.ok && res.plan && !res.plan.error;
    if (!ok) {
        failed += 1;
        console.log('FAIL ' + tc.name);
        (res.violations || [res.error]).forEach(function (v) { console.log('  ! ' + v); });
        return;
    }
    console.log('OK ' + tc.name);
    if (tc.expectHeader && res.plan.header.copy.mode !== tc.expectHeader) {
        failed += 1;
        console.log('  ! header mode ' + res.plan.header.copy.mode);
    }
});

const cpcl = AtLabelCpcl.buildCpcl(baseLabel, comboCases[3].opts);
if (!/INVERSE-LINE/.test(cpcl)) {
    failed += 1;
    console.log('FAIL CPCL missing INVERSE-LINE');
} else {
    console.log('OK CPCL includes INVERSE-LINE bands');
}
if (!/Rs\. 79\.00/.test(cpcl)) {
    failed += 1;
    console.log('FAIL CPCL MRP ASCII formatting');
} else {
    console.log('OK CPCL MRP uses Rs. formatting');
}

const w = AtLabelCpcl.mmToDots(50, 203);
const h = AtLabelCpcl.mmToDots(30, 203);
if (w < 390 || w > 410 || h < 235 || h > 245) {
    failed += 1;
    console.log('FAIL dimensions ' + w + 'x' + h);
} else {
    console.log('OK dimensions ~50×30 mm @ 203 dpi (' + w + 'x' + h + ')');
}

process.exit(failed ? 1 : 0);