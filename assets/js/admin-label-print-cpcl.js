/**
 * CPCL generator for 50×30 mm Veggie Tokri labels.
 */
(function (global) {
    'use strict';

    var LABEL_MM = { w: 50, h: 30 };

    function mmToDots(mm, dpi) {
        return Math.round((mm * dpi) / 25.4);
    }

    function asciiSafe(text) {
        var s = String(text == null ? '' : text);
        if (/^[\x20-\x7E]+$/.test(s)) {
            return s;
        }
        return s.replace(/[^\x20-\x7E]/g, function (ch) {
            var map = { '\u20B9': 'Rs', '\u2013': '-', '\u2014': '-' };
            return map[ch] || '';
        }).replace(/\s+/g, ' ').trim();
    }

    function wrapLines(text, maxLen) {
        var words = asciiSafe(text).split(/\s+/).filter(Boolean);
        var lines = [];
        var cur = '';
        words.forEach(function (w) {
            var next = cur ? cur + ' ' + w : w;
            if (next.length <= maxLen) {
                cur = next;
            } else {
                if (cur) lines.push(cur);
                cur = w.length > maxLen ? w.slice(0, maxLen - 1) + '.' : w;
            }
        });
        if (cur) lines.push(cur);
        return lines.length ? lines.slice(0, 2) : [' '];
    }

    /**
     * @param {object} label - server label payload
     * @param {{ dpi?: number }} opts
     * @returns {string}
     */
    function buildCpcl(label, opts) {
        opts = opts || {};
        var dpi = opts.dpi || label.cpcl_dpi_default || 203;
        var width = mmToDots(LABEL_MM.w, dpi);
        var height = mmToDots(LABEL_MM.h, dpi);
        var qty = 1;
        var brand = asciiSafe(label.brand_name || 'VEGGIE TOKRI');
        var productLines = wrapLines(label.product_name || '', 22);
        var net = asciiSafe(label.net_weight || '');
        var mrp = asciiSafe(label.mrp_display || '');
        var packed = asciiSafe(label.packed_date_display || label.packed_date || '');
        var best = asciiSafe(label.best_before_display || label.best_before || '');
        var batch = asciiSafe(label.batch_number || '');

        var y = 8;
        var lines = [];
        lines.push('! 0 ' + dpi + ' ' + dpi + ' ' + height + ' ' + qty);
        lines.push('PAGE-WIDTH ' + width);
        lines.push('LEFT');
        lines.push('T 4 0 0 ' + y + ' ' + brand);
        y += 22;
        lines.push('BOX 0 ' + (height - 36) + ' 28 28 2');
        lines.push('T 0 2 4 ' + (height - 28) + ' VEG');
        productLines.forEach(function (pl) {
            lines.push('T 7 0 0 ' + y + ' ' + pl);
            y += 24;
        });
        y += 4;
        lines.push('T 0 0 0 ' + y + ' Net: ' + net);
        lines.push('T 0 0 ' + Math.round(width * 0.52) + ' ' + y + ' MRP: ' + mrp);
        y += 18;
        lines.push('T 0 0 0 ' + y + ' Pkd: ' + packed);
        lines.push('T 0 0 ' + Math.round(width * 0.52) + ' ' + y + ' Use by: ' + best);
        y += 18;
        lines.push('T 0 0 0 ' + y + ' ' + batch);
        lines.push('FORM');
        lines.push('PRINT');

        return lines.join('\r\n') + '\r\n';
    }

    function buildTestCpcl(dpi) {
        dpi = dpi || 203;
        var height = mmToDots(LABEL_MM.h, dpi);
        return '! 0 ' + dpi + ' ' + dpi + ' ' + height + ' 1\r\n'
            + 'T 7 0 20 30 VT TEST\r\n'
            + 'T 0 0 20 60 50x30mm\r\n'
            + 'FORM\r\nPRINT\r\n';
    }

    function encodeCpcl(cpclText) {
        return new TextEncoder().encode(cpclText);
    }

    global.AtLabelCpcl = {
        LABEL_MM: LABEL_MM,
        mmToDots: mmToDots,
        asciiSafe: asciiSafe,
        buildCpcl: buildCpcl,
        buildTestCpcl: buildTestCpcl,
        encodeCpcl: encodeCpcl,
    };
})(typeof window !== 'undefined' ? window : globalThis);