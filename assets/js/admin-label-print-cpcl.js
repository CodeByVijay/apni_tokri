/**
 * CPCL + shared layout for 50×30 mm dynamic product stickers (paste into branded packaging window).
 * No logo, FSSAI, batch, or marketing — product table only.
 */
(function (global) {
    'use strict';

    /** Printable area 50×30 mm; ~1.25 mm margin keeps content inside ~52×32 mm reserved void on artwork. */
    var LABEL_MM = { w: 50, h: 30 };

    /**
     * Measured CPCL monospace metrics (dots @ 203 dpi). Font 1 is narrower/shorter than font 0 on Seznik-class CPCL.
     */
    var FONT_METRICS = {
        0: { h: 18, w: 7 },
        1: { h: 15, w: 6 },
    };
    /** Fitting tiers: emit smaller CPCL font when a single-line value does not fit at tier 0. */
    var FIT_TIERS = [
        { font: 1, h: 15, w: 6 },
        { font: 1, h: 15, w: 5 },
        { font: 0, h: 18, w: 5 },
    ];
    var LABEL_FONT = 1;
    var BORDER_W = 1;
    var LINE_W = 1;
    var LINE_GAP = 2;
    var CELL_PAD_Y = 4;
    var MM_MARGIN = 1.25;
    var MM_PAD = 0.9;
    var MM_BOTTOM = 0.55;

    var BASE_ROW_DEFS = [
        { key: 'Product', field: 'product_name', fit: 'product' },
        { key: 'Net Wt.', field: 'net_weight', fit: 'plain' },
        { key: 'MRP', keyDisplay: 'MRP', field: 'mrp_display', fit: 'mrp', asciiValue: true },
        { key: 'Packed On', field: 'packed_date', fit: 'plain', date: true, displayField: 'packed_date_display' },
        { key: 'Use By', field: 'best_before', fit: 'plain', date: true, displayField: 'best_before_display' },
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

    function textWidthDots(text, tier) {
        var w = tier && tier.w != null ? tier.w : FONT_METRICS[LABEL_FONT].w;
        return asciiSafe(text).length * w;
    }

    function resolvePublicOrderNumber(label) {
        var pub = String(label.order_number || '').trim();
        var oid = label.order_id != null ? String(label.order_id) : '';
        if (pub === '') {
            return { ok: false, message: 'Public order number (order_number) is missing from label data.' };
        }
        if (oid !== '' && pub === oid) {
            return { ok: false, message: 'Refusing to print internal order_id as Order No.' };
        }
        if (/^\d{1,8}$/.test(pub)) {
            return { ok: false, message: 'Refusing to print numeric-only value as Order No. (expected e.g. VT-261128-FCC519).' };
        }
        return { ok: true, value: pub };
    }

    function wrapWordsToWidth(text, maxWidthDots, tier, maxLines) {
        maxLines = maxLines || 2;
        var w = tier && tier.w ? tier.w : FONT_METRICS[LABEL_FONT].w;
        var maxChars = Math.max(4, Math.floor(maxWidthDots / w));
        var words = asciiSafe(text).split(/\s+/).filter(Boolean);
        var lines = [];
        var cur = '';
        words.forEach(function (word) {
            var next = cur ? cur + ' ' + word : word;
            if (next.length <= maxChars) {
                cur = next;
            } else {
                if (cur) lines.push(cur);
                if (word.length > maxChars) {
                    lines.push(word.slice(0, maxChars));
                    cur = '';
                } else {
                    cur = word;
                }
            }
        });
        if (cur) lines.push(cur);
        if (!lines.length) lines.push(' ');
        return lines.slice(0, maxLines);
    }

    /**
     * Pick CPCL font tier + wrapped lines; width from glyph metrics (len × w).
     */
    function fitValueCell(text, maxWidthDots, mode) {
        var maxLines = mode === 'product' ? 2 : 1;
        var i;
        var tier;
        var lines;
        for (i = 0; i < FIT_TIERS.length; i++) {
            tier = FIT_TIERS[i];
            if (mode === 'product') {
                lines = wrapWordsToWidth(text, maxWidthDots, tier, maxLines);
            } else {
                lines = [asciiSafe(text) || ' '];
            }
            var ok = true;
            var j;
            for (j = 0; j < lines.length; j++) {
                if (textWidthDots(lines[j], tier) > maxWidthDots) {
                    ok = false;
                    break;
                }
            }
            if (ok) {
                return {
                    font: tier.font,
                    tierIndex: i,
                    lines: lines,
                    fontH: tier.h,
                    fontW: tier.w,
                    blockH: lines.length * tier.h + Math.max(0, lines.length - 1) * LINE_GAP,
                    limitation: '',
                };
            }
        }
        tier = FIT_TIERS[FIT_TIERS.length - 1];
        if (mode === 'product') {
            lines = wrapWordsToWidth(text, maxWidthDots, tier, maxLines);
        } else {
            lines = [asciiSafe(text) || ' '];
        }
        var widest = 0;
        lines.forEach(function (ln) {
            widest = Math.max(widest, textWidthDots(ln, tier));
        });
        return {
            font: tier.font,
            tierIndex: FIT_TIERS.length - 1,
            lines: lines,
            fontH: tier.h,
            fontW: tier.w,
            blockH: lines.length * tier.h + Math.max(0, lines.length - 1) * LINE_GAP,
            limitation: widest > maxWidthDots
                ? 'Value wider than value column at smallest tier; confirm on printer.'
                : '',
        };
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
            return compactDate(label[def.field], label[def.displayField || '']);
        }
        if (def.asciiValue) {
            return String(label[def.field] == null ? '' : label[def.field]).trim();
        }
        return String(label[def.field] == null ? '' : label[def.field]).trim();
    }

    function buildRowSpecs(label, opts, valueColInnerW) {
        var specs = [];
        var limitations = [];
        BASE_ROW_DEFS.forEach(function (def) {
            var raw = fieldValue(label, def);
            var fit = fitValueCell(raw, valueColInnerW, def.fit === 'product' ? 'product' : 'plain');
            if (fit.limitation) limitations.push(def.key + ': ' + fit.limitation);
            specs.push({
                label: def.keyDisplay || def.key,
                labelCpcl: def.key,
                value: displayValue(label, def),
                fit: fit,
                minRowH: fit.blockH + CELL_PAD_Y * 2,
            });
        });
        if (opts.showOrderNumber) {
            var ord = resolvePublicOrderNumber(label);
            if (!ord.ok) {
                return { error: ord.message, rows: [], limitations: [] };
            }
            var ordFit = fitValueCell(ord.value, valueColInnerW, 'order');
            if (ordFit.limitation) limitations.push('Order No.: ' + ordFit.limitation);
            specs.push({
                label: 'Order No.',
                labelCpcl: 'Order No.',
                value: ord.value,
                fit: ordFit,
                minRowH: ordFit.blockH + CELL_PAD_Y * 2,
                orderNumber: ord.value,
            });
        }
        return { rows: specs, limitations: limitations, error: null };
    }

    /**
     * @param {object} label
     * @param {{ dpi?: number, showOrderNumber?: boolean }} opts
     */
    function buildLabelPlan(label, opts) {
        opts = opts || {};
        var dpi = opts.dpi || label.cpcl_dpi_default || 203;
        var width = mmToDots(LABEL_MM.w, dpi);
        var height = mmToDots(LABEL_MM.h, dpi);
        var margin = Math.max(7, mmToDots(MM_MARGIN, dpi));
        var pad = Math.max(6, mmToDots(MM_PAD, dpi));
        var bottomInset = Math.max(4, mmToDots(MM_BOTTOM, dpi));
        var x0 = margin;
        var y0 = margin;
        var x1 = width - margin;
        var y1 = height - margin - bottomInset;
        var innerW = x1 - x0;
        var labelColW = Math.round(innerW * 0.35);
        var colSplitX = x0 + labelColW;
        var valueColW = innerW - labelColW;
        var valueColInnerW = valueColW - pad * 2;
        var labelTextX = x0 + pad;
        var valueTextX = colSplitX + pad;

        var tableY0 = y0;
        var tableY1 = y1;
        var tableH = tableY1 - tableY0;

        var built = buildRowSpecs(label, opts, valueColInnerW);
        if (built.error) {
            return {
                dpi: dpi,
                width: width,
                height: height,
                error: built.error,
                rows: [],
                showOrderNumber: !!opts.showOrderNumber,
            };
        }

        var labelMetrics = FONT_METRICS[LABEL_FONT];
        var specs = built.rows;
        var totalMin = 0;
        specs.forEach(function (s) {
            totalMin += Math.max(s.minRowH, s.fit.blockH + labelMetrics.h + CELL_PAD_Y * 2);
        });

        var extra = Math.max(0, tableH - totalMin);
        var bonusEach = specs.length ? Math.floor(extra / specs.length) : 0;
        var bonusRem = specs.length ? extra - bonusEach * specs.length : 0;

        var rows = [];
        var yCursor = tableY0;
        specs.forEach(function (spec, idx) {
            var rh = Math.max(
                spec.minRowH,
                spec.fit.blockH + labelMetrics.h + CELL_PAD_Y * 2
            ) + bonusEach + (idx < bonusRem ? 1 : 0);
            var valueBlockH = spec.fit.blockH;
            var labelTextY = yCursor + Math.max(CELL_PAD_Y, Math.floor((rh - labelMetrics.h) / 2));
            var valueTextY = yCursor + Math.max(CELL_PAD_Y, Math.floor((rh - valueBlockH) / 2));
            var valueLines = spec.fit.lines.slice();
            rows.push({
                label: spec.label,
                labelCpcl: spec.labelCpcl,
                value: spec.value,
                valueLines: valueLines,
                cpclValueLines: valueLines.map(function (ln) { return asciiSafe(ln); }),
                valueFont: spec.fit.font,
                valueFontH: spec.fit.fontH,
                valueFontW: spec.fit.fontW,
                fitTierIndex: spec.fit.tierIndex,
                labelFont: LABEL_FONT,
                labelTextY: labelTextY,
                textY: valueTextY,
                yTop: yCursor,
                yBottom: yCursor + rh,
                rowH: rh,
                limitation: spec.fit.limitation,
            });
            yCursor += rh;
        });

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
            labelTextX: labelTextX,
            valueTextX: valueTextX,
            labelColW: labelColW,
            valueColW: valueColW,
            valueColInnerW: valueColInnerW,
            labelFont: LABEL_FONT,
            labelFontH: labelMetrics.h,
            showOrderNumber: !!opts.showOrderNumber,
            rows: rows,
            limitations: built.limitations,
            error: null,
        };
    }

    function buildCpclLines(plan) {
        if (plan.error) {
            throw new Error(plan.error);
        }
        var L = [];
        L.push('! 0 ' + plan.dpi + ' ' + plan.dpi + ' ' + plan.height + ' 1');
        L.push('PAGE-WIDTH ' + plan.width);
        L.push('LEFT');
        L.push('BOX ' + plan.x0 + ' ' + plan.y0 + ' ' + plan.x1 + ' ' + plan.y1 + ' ' + BORDER_W);
        L.push('LINE ' + plan.colSplitX + ' ' + plan.tableY0 + ' ' + plan.colSplitX + ' ' + plan.tableY1 + ' ' + LINE_W);
        plan.rows.forEach(function (row, idx) {
            if (idx > 0) {
                L.push('LINE ' + plan.x0 + ' ' + row.yTop + ' ' + plan.x1 + ' ' + row.yTop + ' ' + LINE_W);
            }
            L.push('T ' + row.labelFont + ' 0 ' + plan.labelTextX + ' ' + row.labelTextY + ' '
                + asciiSafe(row.labelCpcl || row.label));
            row.cpclValueLines.forEach(function (vl, li) {
                var vy = row.textY + li * (row.valueFontH + LINE_GAP);
                L.push('T ' + row.valueFont + ' 0 ' + plan.valueTextX + ' ' + vy + ' ' + vl);
            });
        });
        L.push('FORM');
        L.push('PRINT');
        return L;
    }

    function buildCpcl(label, opts) {
        var plan = buildLabelPlan(label, opts);
        return buildCpclLines(plan).join('\r\n') + '\r\n';
    }

    function buildTestCpcl(dpi, opts) {
        opts = opts || {};
        dpi = dpi || 203;
        return buildCpcl({
            product_name: 'Fresh Salad Mix',
            net_weight: '500 g',
            mrp_display: 'Rs 49.00/-',
            packed_date: '2026-11-29',
            best_before: '2026-12-01',
            order_number: 'VT-261128-FCC519',
            order_id: 99999,
            cpcl_dpi_default: dpi,
        }, {
            dpi: dpi,
            showOrderNumber: opts.showOrderNumber === true,
        });
    }

    function encodeCpcl(cpclText) {
        return new TextEncoder().encode(cpclText);
    }

    function buildPreviewModel(label, opts) {
        var plan = buildLabelPlan(label, opts);
        if (plan.error) {
            return {
                error: plan.error,
                rows: [],
                mm: LABEL_MM,
                dpi: plan.dpi,
                showOrderNumber: !!opts.showOrderNumber,
            };
        }
        return {
            rows: plan.rows.map(function (r) {
                return {
                    label: r.label,
                    value: r.value,
                    valueLines: r.valueLines,
                    compact: r.fitTierIndex >= 1 || r.valueLines.length > 1,
                    valueFont: r.valueFont,
                };
            }),
            limitations: plan.limitations,
            mm: LABEL_MM,
            dpi: plan.dpi,
            showOrderNumber: plan.showOrderNumber,
        };
    }

    function formatPlanSummary(label, opts) {
        var plan = buildLabelPlan(label, opts);
        if (plan.error) {
            return 'PLAN ERROR: ' + plan.error;
        }
        var lines = [
            'Dynamic sticker ' + LABEL_MM.w + 'x' + LABEL_MM.h + ' mm @ ' + plan.dpi + ' dpi (no branding/batch)',
            'Dots: ' + plan.width + ' x ' + plan.height + ', margin ' + plan.margin + ' (~' + MM_MARGIN + 'mm), value inner ' + plan.valueColInnerW,
            'Order No. row: ' + (plan.showOrderNumber ? 'ON' : 'OFF'),
        ];
        plan.rows.forEach(function (r, i) {
            lines.push('Row ' + (i + 1) + ' y=' + r.yTop + '..' + r.yBottom + ' h=' + r.rowH
                + ' valueFont=' + r.valueFont + ' tier=' + r.fitTierIndex
                + ' | ' + r.label + ' => ' + r.valueLines.join(' / '));
        });
        if (plan.limitations && plan.limitations.length) {
            lines.push('Limits: ' + plan.limitations.join('; '));
        }
        return lines.join('\n');
    }

    global.AtLabelCpcl = {
        LABEL_MM: LABEL_MM,
        FONT_METRICS: FONT_METRICS,
        FIT_TIERS: FIT_TIERS,
        mmToDots: mmToDots,
        asciiSafe: asciiSafe,
        resolvePublicOrderNumber: resolvePublicOrderNumber,
        textWidthDots: textWidthDots,
        buildLabelPlan: buildLabelPlan,
        buildPreviewModel: buildPreviewModel,
        formatPlanSummary: formatPlanSummary,
        buildCpcl: buildCpcl,
        buildTestCpcl: buildTestCpcl,
        encodeCpcl: encodeCpcl,
    };
})(typeof window !== 'undefined' ? window : globalThis);