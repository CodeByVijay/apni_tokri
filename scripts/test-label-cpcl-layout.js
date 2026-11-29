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

/**
 * Regression: full product name must survive layout (word-boundary wrap only), and every Product
 * line must end before the printhead limit (384 dots @ Seznik 2in1) using fixed-advance dot widths.
 */
const PRODUCT_NAMES = [
    'Chole Preparation Kit',
    'Fresh Salad Mix',
    'Bharwa Shimla Mirch Kit',
    'Premium Artisan Vegetable Medley Preparation Kit',
];
const ADV = AtLabelCpcl.PRODUCT_GLYPH_ADVANCE_DOTS;
const HEAD_LIMIT = AtLabelCpcl.PRINTHEAD_DOTS - 6;
console.log('\n=== Product-name regression (advance ' + ADV + ' dots/char, head limit ' + HEAD_LIMIT + ') ===');
[false, true].forEach(function (withOrder) {
    PRODUCT_NAMES.forEach(function (name) {
        const label = {
            product_name: name,
            net_weight: '500 g',
            mrp_display: 'Rs 99/-',
            packed_date: '2026-11-29',
            best_before: '2026-12-01',
            order_number: 'VT-261128-FCC519',
            order_id: 99999,
        };
        const opts = { dpi: 203, showOrderNumber: withOrder };
        const res = AtLabelCpcl.assertLayoutFits(label, opts);
        const problems = [];
        if (!res.ok) {
            (res.violations || [res.error]).forEach(function (v) { problems.push(v); });
        }
        let row = null;
        if (res.plan && res.plan.rows) {
            row = res.plan.rows[0];
            const joined = row.valueLines.join(' ');
            if (joined !== name) {
                problems.push('name not preserved: "' + joined + '" != "' + name + '"');
            }
            row.valueLines.forEach(function (ln) {
                const w = ln.length * ADV;
                const endX = res.plan.valueTextX + w;
                if (endX > HEAD_LIMIT) {
                    problems.push('line "' + ln + '" ends at dot ' + endX + ' > ' + HEAD_LIMIT);
                }
                if (ln !== ln.trim() || ln.split(' ').some(function (w2) { return w2 === ''; })) {
                    problems.push('malformed line "' + ln + '"');
                }
            });
            const expectedRows = withOrder ? 6 : 5;
            if (res.plan.rows.length !== expectedRows) {
                problems.push('row count ' + res.plan.rows.length + ' != ' + expectedRows);
            }
            ['Net Wt.', 'MRP', 'Packed On', 'Use By'].forEach(function (k) {
                const r = res.plan.rows.find(function (x) { return x.label === k; });
                if (!r) { problems.push('missing row ' + k); return; }
                if (r.valueFontAdv != null) { problems.push(k + ' unexpectedly uses product metrics'); }
            });
        }
        const ok = problems.length === 0;
        if (!ok) {
            failed += 1;
        }
        console.log((ok ? 'OK ' : 'FAIL ') + (withOrder ? '[6 rows] ' : '[5 rows] ') + name);
        if (row) {
            console.log('  lines=' + JSON.stringify(row.valueLines)
                + ' dots=' + row.valueLines.map(function (l) { return l.length * ADV; }).join('+')
                + ' endX=' + row.valueLines.map(function (l) { return res.plan.valueTextX + l.length * ADV; }).join('+')
                + ' rowH=' + row.rowH + ' font=' + row.valueFont);
        }
        problems.forEach(function (p) { console.log('  ! ' + p); });
        if (!withOrder) {
            console.log('  --- layout ---');
            console.log(AtLabelCpcl.formatPlanSummary(label, opts).split('\n').map(function (l) { return '  ' + l; }).join('\n'));
            console.log('  --- CPCL ---');
            console.log(AtLabelCpcl.buildCpcl(label, opts).split('\r\n').map(function (l) { return '  ' + l; }).join('\n'));
        }
    });
});

process.exit(failed ? 1 : 0);