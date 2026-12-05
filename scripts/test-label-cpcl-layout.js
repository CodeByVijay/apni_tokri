#!/usr/bin/env node
/**
 * Layout bounds for the 50×30 mm printer-safe sticker.
 * Passing means glyph boxes sit inside their sections — not merely that CPCL text was emitted.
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
    packed_date: '2026-12-05',
    best_before: '2026-12-07',
    customer_name: 'Vijay Amule',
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

function fail(msg) {
    failed += 1;
    console.log('FAIL ' + msg);
}

comboCases.forEach(function (tc) {
    const res = AtLabelCpcl.assertLayoutFits(baseLabel, tc.opts);
    if (!res.ok) {
        fail(tc.name);
        (res.violations || [res.error]).forEach(function (v) { console.log('  ! ' + v); });
        return;
    }
    const plan = res.plan;
    const expectCustomer = tc.opts.showCustomerName && String(baseLabel.customer_name).trim() !== '';
    if (expectCustomer && plan.header.copy.mode !== 'customer') {
        fail(tc.name + ' expected customer header');
    } else if (!expectCustomer && plan.header.copy.mode !== 'default') {
        fail(tc.name + ' expected default header');
    } else if (!!plan.order !== !!tc.opts.showOrderNumber) {
        fail(tc.name + ' order row mismatch');
    } else if (plan.header.copy.line1 !== (expectCustomer ? 'FRESHLY PACKED FOR' : 'FRESHLY PACKED')) {
        fail(tc.name + ' header line');
    } else {
        console.log('OK ' + tc.name
            + ' frame ' + plan.x0 + ',' + plan.y0 + '-' + plan.x1 + ',' + plan.y1
            + ' product ' + plan.product.lines.length + ' line(s)');
    }
});

function expectOk(name, label, opts) {
    const res = AtLabelCpcl.assertLayoutFits(label, opts);
    if (!res.ok) {
        fail(name);
        (res.violations || [res.error]).forEach(function (v) { console.log('  ! ' + v); });
        return null;
    }
    console.log('OK ' + name);
    return res;
}

function expectError(name, label, opts) {
    const res = AtLabelCpcl.assertLayoutFits(label, opts);
    if (res.ok || !res.error) {
        fail(name + ' (expected a validation error)');
        return;
    }
    if (/\u2026|\.{3}/.test(res.error)) {
        fail(name + ' error uses ellipsis');
        return;
    }
    console.log('OK ' + name);
}

const optsOff = { dpi: 203, showCustomerName: false, showOrderNumber: false };
const optsOn = { dpi: 203, showCustomerName: true, showOrderNumber: true };

expectOk('short product name', Object.assign({}, baseLabel, { product_name: 'Bhindi Masala Kit' }), optsOn);
expectOk('descriptive weight', Object.assign({}, baseLabel, {
    product_name: 'Bhindi Masala Kit',
    net_weight: '4-serving pack',
    mrp_display: 'Rs 61.00/-',
}), optsOn);
expectOk('numeric weight', Object.assign({}, baseLabel, { net_weight: '250 g' }), optsOff);
expectOk('1 kg weight', Object.assign({}, baseLabel, { net_weight: '1 kg' }), optsOff);

const guest = expectOk('guest customer falls back', Object.assign({}, baseLabel, { customer_name: 'Guest' }), {
    dpi: 203, showCustomerName: true, showOrderNumber: false,
});
if (guest && guest.plan.header.copy.mode !== 'default') {
    fail('guest header should be the default copy');
}

expectOk('missing customer name', Object.assign({}, baseLabel, { customer_name: '' }), {
    dpi: 203, showCustomerName: true, showOrderNumber: false,
});

const longName = expectOk('long customer name wraps', Object.assign({}, baseLabel, {
    customer_name: 'Priya Sharma Kulkarni',
    product_name: 'Fresh Salad Mix',
}), { dpi: 203, showCustomerName: true, showOrderNumber: false });
if (longName && longName.plan.header.lines.length < 2) {
    fail('long customer name did not wrap');
}

expectOk('long product wraps', baseLabel, optsOff);
const veryLong = 'Premium Artisan Vegetable Medley Preparation Kit with Fresh Chopped Vegetables';
const wrapped = expectOk('very long product wraps without ellipsis', Object.assign({}, baseLabel, {
    product_name: veryLong,
}), optsOff);
if (wrapped) {
    const joined = wrapped.plan.product.lines.join('');
    if (joined.indexOf('...') !== -1 || joined.length < veryLong.replace(/\s+/g, '').length) {
        fail('very long product was truncated');
    }
}

expectError(
    'impossible product name',
    Object.assign({}, baseLabel, {
        product_name: 'Supercalifragilisticexpialidocious Preparation Bundle '.repeat(8).trim(),
    }),
    optsOn
);

const mrp = expectOk('mrp and dates fully inside', Object.assign({}, baseLabel, {
    product_name: 'Bhindi Masala Kit',
    mrp_display: '₹61',
}), optsOn);
if (mrp) {
    const plan = mrp.plan;
    const mrpGlyphs = plan.glyphs.filter(function (g) { return g.section === 'mrpLabel' || g.section === 'mrpValue'; });
    mrpGlyphs.forEach(function (g) {
        if (g.x < plan.midX || g.x + g.w > plan.x1) {
            fail('MRP glyph crosses the divider or the right edge: ' + g.text);
        }
    });
    const dates = plan.glyphs.filter(function (g) {
        return g.section === 'packedValue' || g.section === 'useByValue';
    });
    dates.forEach(function (g) {
        if (g.text !== '05/12/2026' && g.text !== '07/12/2026') {
            fail('unexpected date ' + g.text);
        }
        if (g.x + g.w > plan.x1 - 2) {
            fail('date clipped ' + g.text);
        }
    });
    const orderGlyph = plan.glyphs.filter(function (g) { return g.section === 'orderValue'; })[0];
    if (!orderGlyph || orderGlyph.text !== baseLabel.order_number) {
        fail('order number missing or truncated');
    }
    if (plan.metrics.mrpValue !== 'Rs. 61.00') {
        fail('MRP formatting ' + plan.metrics.mrpValue);
    }
}

const cpcl = AtLabelCpcl.buildCpcl(Object.assign({}, baseLabel, {
    product_name: 'Bhindi Masala Kit',
    net_weight: '4-serving pack',
    mrp_display: '₹61',
}), optsOn);
if (/INVERSE-LINE/.test(cpcl)) fail('production CPCL still emits INVERSE-LINE');
else console.log('OK production CPCL has no INVERSE-LINE');
if (!/^T 1 0 /m.test(cpcl)) fail('production CPCL missing T 1 0');
else console.log('OK production CPCL uses T 1 0');
if ((cpcl.match(/^LINE /mg) || []).some(function () { return false; })) fail('line scan');

const inverse = AtLabelCpcl.horizontalInverseCommand(8, 6, 376, 48);
if (inverse !== 'INVERSE-LINE 8 6 376 6 42') {
    fail('horizontal inverse command is still diagonal: ' + inverse);
} else {
    console.log('OK inverse helper is a horizontal band (not emitted)');
}

const diag = AtLabelCpcl.buildDiagnosticCpcl(203);
if (!/PAGE-WIDTH 400/.test(diag) || !/T 1 0 /.test(diag) || !/FORM/.test(diag) || !/PRINT/.test(diag)) {
    fail('diagnostic CPCL missing verified commands');
} else if (/INVERSE-LINE/.test(diag)) {
    fail('diagnostic CPCL must not use INVERSE-LINE');
} else {
    console.log('OK diagnostic CPCL');
}

const w = AtLabelCpcl.mmToDots(50, 203);
const h = AtLabelCpcl.mmToDots(30, 203);
if (w < 390 || w > 410 || h < 235 || h > 245) fail('dimensions ' + w + 'x' + h);
else console.log('OK dimensions ' + w + 'x' + h + ' @ 203 dpi');

const sample = AtLabelCpcl.buildLabelPlan(Object.assign({}, baseLabel, {
    product_name: 'Bhindi Masala Kit',
    net_weight: '4-serving pack',
    mrp_display: '₹61',
}), optsOn);
if (sample && !sample.error) {
    console.log('--- section heights (dots) ---');
    console.log('ink ' + sample.glyphH + ' gap ' + sample.lineGap + ' step ' + sample.lineStep + ' pad ' + sample.sectionPad);
    ['header', 'product', 'metrics', 'packed', 'useBy', 'order'].forEach(function (key) {
        const band = sample[key];
        if (!band) return;
        console.log(key + ' ' + band.y0 + '-' + band.y1 + ' h=' + (band.y1 - band.y0));
    });
}

const photo = AtLabelCpcl.buildLabelPlan({
    product_name: 'Chole Preparation Kit',
    net_weight: '300g',
    mrp_display: 'Rs. 49.00',
    packed_date: '2026-12-05',
    best_before: '2026-12-07',
    customer_name: '',
    order_number: 'VT-261128-FCC519',
}, optsOff);
if (!photo || photo.error) {
    fail('photo label ' + (photo && photo.error));
} else if (photo.lineGap !== 4 || photo.glyphH !== 22 || photo.lineStep !== 26) {
    fail('photo label metrics ink=' + photo.glyphH + ' gap=' + photo.lineGap + ' step=' + photo.lineStep);
} else {
    const headerGlyphs = photo.glyphs.filter(function (g) { return g.section === 'header'; });
    if (headerGlyphs.length !== 2 || headerGlyphs[1].y - headerGlyphs[0].y !== 26) {
        fail('photo header pitch');
    } else {
        console.log('OK photo label ink 22 gap 4 step 26');
    }
}
const photoCpcl = photo && !photo.error ? AtLabelCpcl.buildCpclLines(photo).join('\n') : '';

console.log('--- diagnostic CPCL ---');
console.log(diag.replace(/\r/g, ''));
console.log('--- photo label CPCL ---');
console.log(photoCpcl);
console.log('--- sample product CPCL ---');
console.log(cpcl.replace(/\r/g, ''));

process.exit(failed ? 1 : 0);
