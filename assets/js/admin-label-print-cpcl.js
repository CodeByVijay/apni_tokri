/**
 * CPCL + shared layout for 50×30 mm Veggie Tokri labels (preview and printer).
 *
 * CPCL uses font 0 only with fixed row geometry so physical output matches the
 * browser table preview. Large bitmap fonts (e.g. T 7, T 4) caused overlap on
 * Seznik-class printers because line advance was smaller than glyph height.
 */
(function (global) {
    'use strict';

    var LABEL_MM = { w: 50, h: 30 };

    /** @type {Record<number, {h:number,w:number}>} CPCL font 0 metrics at 203 dpi (dots). */
    var FONT_METRICS = {
        0: { h: 16, w: 8 },
    };
    var BODY_FONT = 0;
    var BORDER_W = 2;
    var LINE_W = 1;

    var ROW_DEFS = [
        { key: 'Product Name', field: 'product_name', wrap: true },
        { key: 'Net Weight', field: 'net_weight', wrap: false },
        { key: 'MRP (Rs)', keyDisplay: 'MRP (\u20B9)', field: 'mrp_display', wrap: false, asciiValue: true },
        { key: 'Packed On', field: 'packed_date', wrap: false, date: true, displayField: 'packed_date_display' },
        { key: 'Use By', field: 'best_before', wrap: false, date: true, displayField: 'best_before_display' },
    ];

    function mmToDots(mm, dpi) {
        return Math.round((mm * dpi) / 25.4);
    }

    function asciiSafe(text) {
        var s = String(text == null ? '' : text);
        if (/^[\x20-\x7E]+$/.test(s)) {
            return s;
        }
        return s.replace(/[^\x20-\x7E]/g, function (ch) {
            var map = { '\u20B9': 'Rs', '\u2013': '-', '\u2014': '-', '\u2212': '-' };
            return map[ch] || '';
        }).replace(/\s+/g, ' ').trim();
    }

    function compactDate(ymd, displayFallback) {
        var s = String(ymd || '');
        if (/^\d{4}-\d{2}-\d{2}$/.test(s)) {
            var p = s.split('-');
            return p[2] + '/' + p[1] + '/' + p[0];
        }
        return String(displayFallback || ymd || '').trim();
    }

    function wrapLines(text, maxLen, maxLines) {
        maxLines = maxLines || 2;
        var words = asciiSafe(text).split(/\s+/).filter(Boolean);
        var lines = [];
        var cur = '';
        words.forEach(function (w) {
            var next = cur ? cur + ' ' + w : w;
            if (next.length <= maxLen) {
                cur = next;
            } else {
                if (cur) lines.push(cur);
                cur = w.length > maxLen ? w.slice(0, Math.max(1, maxLen - 1)) + '.' : w;
            }
        });
        if (cur) lines.push(cur);
        if (!lines.length) lines.push(' ');
        return lines.slice(0, maxLines);
    }

    function fieldValue(label, def) {
        if (def.date) {
            return compactDate(label[def.field], label[def.displayField || '']);
        }
        var raw = label[def.field];
        if (def.asciiValue) {
            return asciiSafe(raw || '');
        }
        return String(raw == null ? '' : raw).trim();
    }

    function displayValue(label, def) {
        if (def.date) {
            var compact = compactDate(label[def.field], label[def.displayField || '']);
            if (compact) return compact;
        }
        if (def.asciiValue) {
            return String(label[def.field] == null ? '' : label[def.field]).trim();
        }
        return String(label[def.field] == null ? '' : label[def.field]).trim();
    }

    /**
     * Shared geometry for preview + CPCL (dots).
     * @param {object} label
     * @param {{ dpi?: number, includeBrand?: boolean, includeBatch?: boolean }} opts
     */
    function buildLabelPlan(label, opts) {
        opts = opts || {};
        var dpi = opts.dpi || label.cpcl_dpi_default || 203;
        var width = mmToDots(LABEL_MM.w, dpi);
        var height = mmToDots(LABEL_MM.h, dpi);
        var margin = Math.max(4, Math.round((0.9 * dpi) / 25.4));
        var pad = Math.max(3, Math.round((0.6 * dpi) / 25.4));
        var x0 = margin;
        var y0 = margin;
        var x1 = width - margin;
        var y1 = height - margin;
        var innerW = x1 - x0;
        var font = FONT_METRICS[BODY_FONT];
        var labelColW = Math.round(innerW * 0.38);
        var colSplitX = x0 + labelColW;
        var valueColW = innerW - labelColW;
        var valueMaxChars = Math.max(8, Math.floor((valueColW - pad * 2) / font.w));

        var includeBrand = opts.includeBrand !== false;
        var batchRaw = String(label.batch_number || '').trim();
        var includeBatch = opts.includeBatch !== false && batchRaw !== '';
        var brandText = includeBrand ? asciiSafe(label.brand_name || 'VEGGIE TOKRI').toUpperCase() : '';

        var brandBand = includeBrand ? font.h + pad : 0;
        var batchBand = includeBatch ? font.h + pad : 0;
        var tableY0 = y0 + brandBand;
        var tableY1 = y1 - batchBand;
        var tableH = Math.max(font.h * ROW_DEFS.length + pad, tableY1 - tableY0);

        var rowHeights = [];
        var productLines = wrapLines(label.product_name || '', valueMaxChars, 2);
        var extraProduct = productLines.length > 1 ? font.h + 2 : 0;
        var baseRowH = Math.floor((tableH - extraProduct) / ROW_DEFS.length);
        var remainder = tableH - extraProduct - baseRowH * ROW_DEFS.length;

        ROW_DEFS.forEach(function (def, idx) {
            var h = baseRowH + (idx < remainder ? 1 : 0);
            if (idx === 0) h += extraProduct;
            rowHeights.push(h);
        });

        var rows = [];
        var yCursor = tableY0;
        ROW_DEFS.forEach(function (def, idx) {
            var rh = rowHeights[idx];
            var valueLines;
            if (def.wrap) {
                valueLines = productLines;
            } else {
                var v = fieldValue(label, def);
                valueLines = [v || ' '];
            }
            var lineBlockH = valueLines.length * font.h + Math.max(0, valueLines.length - 1) * 2;
            var textY = yCursor + Math.max(2, Math.floor((rh - lineBlockH) / 2));
            rows.push({
                label: def.keyDisplay || def.key,
                labelCpcl: def.key,
                value: displayValue(label, def),
                valueLines: def.wrap ? productLines.slice() : [displayValue(label, def) || ' '],
                cpclValueLines: valueLines,
                yTop: yCursor,
                yBottom: yCursor + rh,
                textY: textY,
                rowH: rh,
            });
            yCursor += rh;
        });

        var brandX = x0 + pad;
        var brandY = y0 + Math.max(1, Math.floor((brandBand - font.h) / 2));
        if (includeBrand && brandText) {
            var brandLen = brandText.length * font.w;
            brandX = Math.max(x0 + pad, Math.floor(x0 + (innerW - brandLen) / 2));
        }

        var batchY = includeBatch ? y1 - batchBand : 0;
        var batchTextY = includeBatch ? batchY + Math.max(1, Math.floor((batchBand - font.h) / 2)) : 0;

        return {
            dpi: dpi,
            width: width,
            height: height,
            labelMm: LABEL_MM,
            margin: margin,
            pad: pad,
            x0: x0,
            y0: y0,
            x1: x1,
            y1: y1,
            tableY0: tableY0,
            tableY1: tableY1,
            colSplitX: colSplitX,
            labelTextX: x0 + pad,
            valueTextX: colSplitX + pad,
            labelColW: labelColW,
            valueColW: valueColW,
            valueMaxChars: valueMaxChars,
            font: BODY_FONT,
            fontH: font.h,
            fontW: font.w,
            brand: brandText,
            brandX: brandX,
            brandY: brandY,
            includeBrand: includeBrand && !!brandText,
            batch: batchRaw,
            batchDisplay: batchRaw,
            batchY: batchY,
            batchTextY: batchTextY,
            includeBatch: includeBatch,
            rows: rows,
        };
    }

    function buildCpclLines(plan) {
        var L = [];
        L.push('! 0 ' + plan.dpi + ' ' + plan.dpi + ' ' + plan.height + ' 1');
        L.push('PAGE-WIDTH ' + plan.width);
        L.push('LEFT');
        L.push('BOX ' + plan.x0 + ' ' + plan.y0 + ' ' + plan.x1 + ' ' + plan.y1 + ' ' + BORDER_W);
        if (plan.includeBrand) {
            if (plan.tableY0 > plan.y0 + plan.fontH) {
                L.push('LINE ' + plan.x0 + ' ' + plan.tableY0 + ' ' + plan.x1 + ' ' + plan.tableY0 + ' ' + LINE_W);
            }
            L.push('T ' + plan.font + ' 0 ' + plan.brandX + ' ' + plan.brandY + ' ' + plan.brand);
        }
        L.push('LINE ' + plan.colSplitX + ' ' + plan.tableY0 + ' ' + plan.colSplitX + ' ' + plan.tableY1 + ' ' + LINE_W);
        plan.rows.forEach(function (row, idx) {
            if (idx > 0) {
                L.push('LINE ' + plan.x0 + ' ' + row.yTop + ' ' + plan.x1 + ' ' + row.yTop + ' ' + LINE_W);
            }
            L.push('T ' + plan.font + ' 0 ' + plan.labelTextX + ' ' + row.textY + ' ' + asciiSafe(row.labelCpcl || row.label));
            row.cpclValueLines.forEach(function (vl, li) {
                var vy = row.textY + li * (plan.fontH + 2);
                L.push('T ' + plan.font + ' 0 ' + plan.valueTextX + ' ' + vy + ' ' + vl);
            });
        });
        if (plan.includeBatch) {
            L.push('LINE ' + plan.x0 + ' ' + plan.batchY + ' ' + plan.x1 + ' ' + plan.batchY + ' ' + LINE_W);
            L.push('T ' + plan.font + ' 0 ' + plan.labelTextX + ' ' + plan.batchTextY + ' Batch');
            L.push('T ' + plan.font + ' 0 ' + plan.valueTextX + ' ' + plan.batchTextY + ' ' + asciiSafe(plan.batch));
        }
        L.push('FORM');
        L.push('PRINT');
        return L;
    }

    /**
     * @param {object} label
     * @param {{ dpi?: number }} opts
     * @returns {string}
     */
    function buildCpcl(label, opts) {
        var plan = buildLabelPlan(label, opts);
        return buildCpclLines(plan).join('\r\n') + '\r\n';
    }

    function buildTestCpcl(dpi) {
        dpi = dpi || 203;
        return buildCpcl({
            brand_name: 'VEGGIE TOKRI',
            product_name: 'Fresh Salad Mix',
            net_weight: '500 g',
            mrp_display: 'Rs 49.00/-',
            packed_date: '2026-11-29',
            best_before: '2026-12-01',
            packed_date_display: '29/11/2026',
            best_before_display: '01/12/2026',
            batch_number: 'VT-TEST-1-1',
            cpcl_dpi_default: dpi,
        }, { dpi: dpi });
    }

    function encodeCpcl(cpclText) {
        return new TextEncoder().encode(cpclText);
    }

    /**
     * Preview model aligned with CPCL row content (Unicode allowed in values).
     */
    function buildPreviewModel(label, opts) {
        var plan = buildLabelPlan(label, opts);
        return {
            brand: plan.includeBrand ? (label.brand_name || plan.brand) : '',
            rows: plan.rows.map(function (r) {
                return { label: r.label, value: r.value, valueLines: r.valueLines };
            }),
            batch: plan.includeBatch ? plan.batchDisplay : '',
            mm: LABEL_MM,
            dpi: plan.dpi,
        };
    }

    function formatPlanSummary(label, opts) {
        var plan = buildLabelPlan(label, opts);
        var lines = [
            'Label ' + LABEL_MM.w + 'x' + LABEL_MM.h + ' mm @ ' + plan.dpi + ' dpi',
            'Dots: ' + plan.width + ' x ' + plan.height + ', margin ' + plan.margin + ', font ' + plan.font + ' (h=' + plan.fontH + ')',
            'Columns: label ' + plan.labelColW + ' dots, value ' + plan.valueColW + ' dots (split @ ' + plan.colSplitX + ')',
        ];
        plan.rows.forEach(function (r, i) {
            lines.push('Row ' + (i + 1) + ' y=' + r.yTop + '..' + r.yBottom + ' h=' + r.rowH + ' | ' + r.label + ' => ' + r.valueLines.join(' / '));
        });
        if (plan.includeBatch) {
            lines.push('Batch @ y=' + plan.batchTextY + ': ' + plan.batch);
        }
        return lines.join('\n');
    }

    global.AtLabelCpcl = {
        LABEL_MM: LABEL_MM,
        FONT_METRICS: FONT_METRICS,
        mmToDots: mmToDots,
        asciiSafe: asciiSafe,
        buildLabelPlan: buildLabelPlan,
        buildPreviewModel: buildPreviewModel,
        formatPlanSummary: formatPlanSummary,
        buildCpcl: buildCpcl,
        buildTestCpcl: buildTestCpcl,
        encodeCpcl: encodeCpcl,
    };
})(typeof window !== 'undefined' ? window : globalThis);