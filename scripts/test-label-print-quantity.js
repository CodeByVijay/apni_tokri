#!/usr/bin/env node
'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const jsPath = path.join(__dirname, '../assets/js/admin-label-print.js');
const code = fs.readFileSync(jsPath, 'utf8');
const sandbox = { document: { getElementById: function () { return null; } }, window: {} };
sandbox.globalThis = sandbox;
sandbox.window = sandbox;

try {
    vm.runInNewContext(code, sandbox);
} catch (e) {
    console.error('Load admin-label-print.js:', e.message);
    process.exit(1);
}

const T = sandbox.AtLabelPrintUi && sandbox.AtLabelPrintUi.test;
if (!T) {
    console.error('AtLabelPrintUi.test export missing');
    process.exit(1);
}

let failed = 0;

function ok(cond, msg) {
    if (!cond) {
        failed += 1;
        console.log('FAIL ' + msg);
    } else {
        console.log('OK ' + msg);
    }
}

ok(T.parsePrintQty('2') === 2, 'parse 2');
ok(T.parsePrintQty('0') === null, 'reject 0');
ok(T.parsePrintQty('-3') === null, 'reject negative');
ok(T.parsePrintQty('2.5') === 2, 'truncate decimal parseInt behaviour');
ok(T.parsePrintQty('abc') === null, 'reject non-numeric');

const apiLabels = [
    { order_item_id: 10, product_name: 'Chole Preparation Kit', copy_index: 1, copy_total: 2, order_number: 'VT-X' },
    { order_item_id: 10, product_name: 'Chole Preparation Kit', copy_index: 2, copy_total: 2, order_number: 'VT-X' },
];
const bases = T.collapseLabelsToBases(apiLabels);
ok(bases.length === 1 && bases[0].ordered_quantity === 2, 'collapse keeps ordered 2');

const print5 = T.expandBasesWithQuantities(bases, { 10: 5 });
ok(print5.length === 5, 'ordered 2 print 5 => 5 jobs');
ok(print5.every(function (lb) { return lb.product_name === 'Chole Preparation Kit'; }), 'same product data');
ok(print5[0].copy_index === 1 && print5[4].copy_index === 5 && print5[4].copy_total === 5, 'copy indices');

const print1 = T.expandBasesWithQuantities(bases, { 10: 1 });
ok(print1.length === 1, 'ordered 2 print 1 => 1 job');

const multiApi = [
    { order_item_id: 1, product_name: 'A', copy_index: 1, copy_total: 2, order_number: 'O' },
    { order_item_id: 1, product_name: 'A', copy_index: 2, copy_total: 2, order_number: 'O' },
    { order_item_id: 2, product_name: 'B', copy_index: 1, copy_total: 5, order_number: 'O' },
    { order_item_id: 2, product_name: 'B', copy_index: 2, copy_total: 5, order_number: 'O' },
    { order_item_id: 2, product_name: 'B', copy_index: 3, copy_total: 5, order_number: 'O' },
    { order_item_id: 2, product_name: 'B', copy_index: 4, copy_total: 5, order_number: 'O' },
    { order_item_id: 2, product_name: 'B', copy_index: 5, copy_total: 5, order_number: 'O' },
];
const multiBases = T.collapseLabelsToBases(multiApi);
const mixed = T.expandBasesWithQuantities(multiBases, { 1: 3, 2: 1 });
ok(mixed.length === 4, 'print all adjusted: 3+1=4 labels');
ok(mixed.filter(function (l) { return l.order_item_id === 1; }).length === 3, 'item 1 => 3');
ok(mixed.filter(function (l) { return l.order_item_id === 2; }).length === 1, 'item 2 ordered 5 print 1');

process.exit(failed ? 1 : 0);