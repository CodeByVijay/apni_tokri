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
        name: '1 Bharwa Shimla Mirch Kit + 6-serving family pack (5 rows)',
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
        name: '2 Fresh Salad Mix 500g (5 rows)',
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
        name: '3 Long product + 2-line Net Wt. (5 rows)',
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
        name: '4 Order Number OFF (5 rows)',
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
        name: '5 Order Number ON (6 rows)',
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

function checkVerticalSpacing(plan) {
    const issues = [];
    if (!plan || !plan.rows) {
        return issues;
    }
    const extFn = AtLabelCpcl.glyphExtentDots;
    const clearance = 4;
    plan.rows.forEach(function (r) {
        const ext = r.valueGlyphExtent || extFn(r.valueFontH);
        const ys = r.valueLineYs || [];
        let prevBottom = -1;
        ys.forEach(function (y, li) {
            const bottom = y + ext;
            if (prevBottom >= 0 && y < prevBottom + clearance) {
                issues.push(r.label + ': lines ' + (li - 1) + '/' + li + ' too close');
            }
            if (bottom > r.yBottom - 2) {
                issues.push(r.label + ': line ' + li + ' past row bottom');
            }
            prevBottom = bottom;
        });
    });
    return issues;
}

let failed = 0;
cases.forEach(function (tc) {
    const res = AtLabelCpcl.assertLayoutFits(tc.label, tc.opts);
    const vert = res.plan ? checkVerticalSpacing(res.plan) : ['no plan'];
    const productRow = res.plan && res.plan.rows ? res.plan.rows[0] : null;
    const netRow = res.plan && res.plan.rows ? res.plan.rows.find(function (r) { return r.label === 'Net Wt.'; }) : null;
    const ok = res.ok && vert.length === 0;
    if (!ok) {
        failed += 1;
    }
    console.log((ok ? 'OK' : 'FAIL') + ' ' + tc.name);
    if (productRow) {
        console.log('  Product lines: ' + JSON.stringify(productRow.valueLines)
            + ' Ys=' + JSON.stringify(productRow.valueLineYs)
            + ' adv=' + productRow.valueLineAdvance);
    }
    if (netRow) {
        console.log('  Net Wt. lines: ' + JSON.stringify(netRow.valueLines)
            + ' Ys=' + JSON.stringify(netRow.valueLineYs));
    }
    if (!res.ok && res.violations) {
        res.violations.forEach(function (v) { console.log('  ! ' + v); });
    }
    vert.forEach(function (v) { console.log('  ! ' + v); });
    if (res.plan && res.ok) {
        console.log(AtLabelCpcl.formatPlanSummary(tc.label, tc.opts));
    }
    if (tc.name.indexOf('Bharwa') >= 0 && res.plan && res.ok) {
        console.log('--- CPCL Bharwa ---');
        console.log(AtLabelCpcl.buildCpcl(tc.label, tc.opts));
        console.log('---');
    }
});

process.exit(failed ? 1 : 0);