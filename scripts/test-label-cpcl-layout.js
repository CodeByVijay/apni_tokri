#!/usr/bin/env node
/**
 * Headless layout checks for admin-label-print-cpcl.js (no physical printer).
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

const cases = [
    {
        name: 'Fresh Salad Mix 500g',
        label: {
            product_name: 'Fresh Salad Mix',
            net_weight: '500 g',
            mrp_display: 'Rs 49.00/-',
            packed_date: '2026-11-29',
            best_before: '2026-12-01',
            order_number: 'VT-261128-FCC519',
            order_id: 99999,
        },
        opts: { dpi: 203, showOrderNumber: false },
    },
    {
        name: 'Bharwa Shimla Mirch Kit pack',
        label: {
            product_name: 'Bharwa Shimla Mirch Kit',
            net_weight: '6-serving family pack',
            pack_description: '6-serving family pack',
            mrp_display: 'Rs219',
            packed_date: '2026-11-29',
            best_before: '2026-12-01',
        },
        opts: { dpi: 203, showOrderNumber: false },
    },
    {
        name: 'Chole Preparation Kit 500g',
        label: {
            product_name: 'Chole Preparation Kit',
            net_weight: '500 g',
            mrp_display: 'Rs 99/-',
            packed_date: '2026-11-29',
            best_before: '2026-12-01',
        },
        opts: { dpi: 203, showOrderNumber: false },
    },
    {
        name: 'Long product + long pack (net wt)',
        label: {
            product_name: 'Premium Artisan Vegetable Medley Preparation Kit',
            net_weight: '8-serving extra large family celebration pack',
            mrp_display: 'Rs 399/-',
            packed_date: '2026-11-29',
            best_before: '2026-12-01',
        },
        opts: { dpi: 203, showOrderNumber: false },
    },
    {
        name: 'Order number ON',
        label: {
            product_name: 'Fresh Salad Mix',
            net_weight: '500 g',
            mrp_display: 'Rs 49.00/-',
            packed_date: '2026-11-29',
            best_before: '2026-12-01',
            order_number: 'VT-261128-FCC519',
            order_id: 99999,
        },
        opts: { dpi: 203, showOrderNumber: true },
    },
];

let failed = 0;
cases.forEach(function (tc) {
    const res = AtLabelCpcl.assertLayoutFits(tc.label, tc.opts);
    const productRow = res.plan && res.plan.rows ? res.plan.rows[0] : null;
    const netRow = res.plan && res.plan.rows ? res.plan.rows.find(function (r) { return r.label === 'Net Wt.'; }) : null;
    const dupPack = productRow && netRow && productRow.valueLines.join(' ').indexOf('6-serving') >= 0
        && netRow.valueLines.join(' ').indexOf('6-serving') >= 0
        && tc.name.indexOf('Bharwa') >= 0;
    const ok = res.ok && !dupPack;
    if (!ok) failed += 1;
    console.log((ok ? 'OK' : 'FAIL') + ' ' + tc.name);
    if (productRow) {
        console.log('  Product lines: ' + JSON.stringify(productRow.valueLines));
    }
    if (netRow) {
        console.log('  Net Wt. lines: ' + JSON.stringify(netRow.valueLines));
    }
    if (!res.ok && res.violations) {
        res.violations.forEach(function (v) { console.log('  ! ' + v); });
    }
    if (dupPack) {
        console.log('  ! pack duplicated on Product and Net Wt.');
    }
    if (tc.name.indexOf('Bharwa') >= 0 && res.plan && res.ok) {
        console.log('--- CPCL Bharwa ---');
        console.log(AtLabelCpcl.buildCpcl(tc.label, tc.opts));
        console.log('---');
    }
    if (tc.name.indexOf('Long product') >= 0 && res.plan) {
        console.log('--- CPCL sample (long name) ---');
        console.log(AtLabelCpcl.formatPlanSummary(tc.label, tc.opts));
        console.log('---');
    }
});

process.exit(failed ? 1 : 0);