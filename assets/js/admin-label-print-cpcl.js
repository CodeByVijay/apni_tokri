/**
 * CPCL + shared layout for 50×30 mm dynamic product stickers (paste into branded packaging window).
 */
(function (global) {
    'use strict';

    var LABEL_MM = { w: 50, h: 30 };

    var FONT_METRICS = {
        0: { h: 15, w: 5 },
        1: { h: 13, w: 5 },
    };
    var FIT_TIERS = [
        { font: 1, h: 13, w: 5 },
        { font: 1, h: 13, w: 4 },
        { font: 0, h: 15, w: 4 },
    ];
    var LABEL_FONT = 1;
    var BORDER_W = 2;
    var LINE_W = 1;
    var LINE_GAP = 2;
    var TEXT_SAFE_BOTTOM = 2;
    var MM_MARGIN_X = 0.85;
    var MM_MARGIN_TOP = 0.6;
    var MM_MARGIN_BOTTOM = 0.75;
    var MM_COL_PAD = 0.75;

    var BASE_ROW_DEFS = [
        { key: 'Product', field: 'product_name', fit: 'product' },
        { key: 'Net Wt.', field: 'net_weight', fit: 'netweight' },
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

    function fitProductRow(label, maxWidthDots) {
        var name = String(label.product_name == null ? '' : label.product_name).trim();
        var pack = String(label.pack_description == null ? '' : label.pack_description).trim();
        if (!pack) {
            return fitValueCell(name, maxWidthDots, 'product');
        }
        var i;
        var tier;
        for (i = 0; i < FIT_TIERS.length; i++) {
            tier = FIT_TIERS[i];
            var nameLine = wrapWordsToWidth(name, maxWidthDots, tier, 1)[0] || asciiSafe(name) || ' ';
            if (textWidthDots(name, tier) <= maxWidthDots) {
                nameLine = asciiSafe(name);
            }
            var packLine = asciiSafe(pack);
            var lines = [nameLine, packLine];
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
                    blockH: lines.length * tier.h + (lines.length - 1) * LINE_GAP,
                    limitation: '',
                };
            }
        }
        tier = FIT_TIERS[FIT_TIERS.length - 1];
        var nameOne = wrapWordsToWidth(name, maxWidthDots, tier, 1)[0] || asciiSafe(name) || ' ';
        var packLine = asciiSafe(pack);
        var linesFinal = [nameOne, packLine];
        var widest = 0;
        linesFinal.forEach(function (ln) {
            widest = Math.max(widest, textWidthDots(ln, tier));
        });
        return {
            font: tier.font,
            tierIndex: FIT_TIERS.length - 1,
            lines: linesFinal,
            fontH: tier.h,
            fontW: tier.w,
            blockH: linesFinal.length * tier.h + LINE_GAP,
            limitation: widest > maxWidthDots
                ? 'Product/pack may exceed value width at smallest font.'
                : '',
        };
    }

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

    function netWeightValue(label) {
        return String(label.net_weight == null ? '' : label.net_weight).trim();
    }

    function netWeightDisplay(label) {
        var w = netWeightValue(label);
        if (w !== '') {
            return asciiSafe(w);
        }
        if (label.net_weight_missing) {
            return 'Not set';
        }
        return 'Not set';
    }

    function productDisplayLines(label) {
        var name = String(label.product_name == null ? '' : label.product_name).trim();
        var pack = String(label.pack_description == null ? '' : label.pack_description).trim();
        if (!pack) {
            return [name];
        }
        return [name, pack];
    }

    function fieldValue(label, def) {
        if (def.fit === 'product') {
            return String(label.product_name == null ? '' : label.product_name).trim();
        }
        if (def.fit === 'netweight') {
            return netWeightDisplay(label);
        }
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
        if (def.fit === 'product') {
            return productDisplayLines(label).join(' / ');
        }
        if (def.fit === 'netweight') {
            return netWeightDisplay(label);
        }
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
            var fit;
            if (def.fit === 'product') {
                fit = fitProductRow(label, valueColInnerW);
            } else if (def.fit === 'netweight') {
                fit = fitValueCell(netWeightDisplay(label), valueColInnerW, 'plain');
            } else {
                fit = fitValueCell(fieldValue(label, def), valueColInnerW, 'plain');
            }
            if (fit.limitation) limitations.push(def.key + ': ' + fit.limitation);
            specs.push({
                label: def.keyDisplay || def.key,
                labelCpcl: def.key,
                value: displayValue(label, def),
                valueLines: def.fit === 'product' ? fit.lines.slice() : [displayValue(label, def)],
                fit: fit,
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
                orderNumber: ord.value,
            });
        }
        return {
            rows: specs,
            limitations: limitations,
            error: null,
            layoutRowCount: specs.length,
        };
    }

    var CELL_PAD = 4;

    /** Min height from glyph block; remaining table height distributed evenly. */
    function computeRowHeights(tableH, specs, labelFontH) {
        var minHeights = specs.map(function (spec) {
            return Math.max(
                spec.fit.blockH + CELL_PAD * 2,
                labelFontH + CELL_PAD * 2
            );
        });
        var sumMin = 0;
        minHeights.forEach(function (h) { sumMin += h; });
        var rowCount = specs.length;
        var heights = minHeights.slice();
        if (sumMin >= tableH) {
            var scale = tableH / sumMin;
            heights = minHeights.map(function (h, idx) {
                return Math.max(minHeights[idx], Math.floor(h * scale));
            });
            var used = 0;
            heights.forEach(function (h) { used += h; });
            var fix = tableH - used;
            if (fix !== 0 && heights.length) {
                heights[heights.length - 1] += fix;
            }
            if (heights[heights.length - 1] < minHeights[minHeights.length - 1]) {
                heights[heights.length - 1] = minHeights[minHeights.length - 1];
            }
            return heights;
        }
        var extra = tableH - sumMin;
        var bonus = rowCount ? Math.floor(extra / rowCount) : 0;
        var rem = rowCount ? extra - bonus * rowCount : 0;
        var i;
        for (i = 0; i < rowCount; i++) {
            heights[i] += bonus + (i < rem ? 1 : 0);
        }
        return heights;
    }

    function centerTextY(rowTop, rowH, blockH) {
        var y = rowTop + Math.floor((rowH - blockH) / 2);
        return Math.max(rowTop + 1, y);
    }

    function buildLabelPlan(label, opts) {
        opts = opts || {};
        var dpi = opts.dpi || label.cpcl_dpi_default || 203;
        var width = mmToDots(LABEL_MM.w, dpi);
        var height = mmToDots(LABEL_MM.h, dpi);
        var marginX = Math.max(5, mmToDots(MM_MARGIN_X, dpi));
        var marginTop = Math.max(4, mmToDots(MM_MARGIN_TOP, dpi));
        var marginBottom = Math.max(5, mmToDots(MM_MARGIN_BOTTOM, dpi));
        var pad = Math.max(5, mmToDots(MM_COL_PAD, dpi));
        var x0 = marginX;
        var y0 = marginTop;
        var x1 = width - marginX;
        var y1 = height - marginBottom;
        var innerW = x1 - x0;
        var labelColW = Math.round(innerW * 0.35);
        var colSplitX = x0 + labelColW;
        var valueColW = innerW - labelColW;
        var valueColInnerW = valueColW - pad * 2;
        var labelTextX = x0 + pad;
        var valueTextX = colSplitX + pad;

        var tableH = y1 - y0;

        var built = buildRowSpecs(label, opts, valueColInnerW);
        if (built.error) {
            return {
                dpi: dpi,
                width: width,
                height: height,
                error: built.error,
                rows: [],
                showOrderNumber: !!opts.showOrderNumber,
                layoutRowCount: opts.showOrderNumber ? 6 : 5,
            };
        }

        var specs = built.rows;
        var rowCount = specs.length;
        var labelMetrics = FONT_METRICS[LABEL_FONT];
        var rowHeights = computeRowHeights(tableH, specs, labelMetrics.h);

        var rows = [];
        var yCursor = y0;
        specs.forEach(function (spec, idx) {
            var rh = rowHeights[idx];
            var yTop = yCursor;
            var yBottom = yTop + rh;
            if (idx === rowCount - 1) {
                yBottom = y1;
                rh = yBottom - yTop;
            }
            var valueBlockH = spec.fit.blockH;
            var valueLines = spec.fit.lines.slice();
            var labelTextY = centerTextY(yTop, rh, labelMetrics.h);
            var valueTextY;
            if (valueLines.length > 1) {
                valueTextY = yTop + CELL_PAD;
            } else {
                valueTextY = centerTextY(yTop, rh, valueBlockH);
            }
            var maxValY = valueTextY + valueBlockH;
            if (maxValY + TEXT_SAFE_BOTTOM > yBottom) {
                valueTextY = Math.max(yTop + CELL_PAD, yBottom - TEXT_SAFE_BOTTOM - valueBlockH);
            }
            if (labelTextY + labelMetrics.h + TEXT_SAFE_BOTTOM > yBottom) {
                labelTextY = Math.max(yTop + 1, yBottom - TEXT_SAFE_BOTTOM - labelMetrics.h);
            }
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
                yTop: yTop,
                yBottom: yBottom,
                rowH: rh,
                limitation: spec.fit.limitation,
            });
            yCursor = yBottom;
        });

        return {
            dpi: dpi,
            width: width,
            height: height,
            labelMm: LABEL_MM,
            marginX: marginX,
            marginTop: marginTop,
            marginBottom: marginBottom,
            pad: pad,
            x0: x0,
            y0: y0,
            x1: x1,
            y1: y1,
            tableH: tableH,
            tableY0: y0,
            tableY1: y1,
            colSplitX: colSplitX,
            labelTextX: labelTextX,
            valueTextX: valueTextX,
            labelColW: labelColW,
            valueColW: valueColW,
            valueColInnerW: valueColInnerW,
            labelFont: LABEL_FONT,
            labelFontH: labelMetrics.h,
            showOrderNumber: !!opts.showOrderNumber,
            layoutRowCount: rowCount,
            uniformRowH: rowCount ? Math.floor(tableH / rowCount) : 0,
            rows: rows,
            limitations: built.limitations,
            error: null,
        };
    }

    function pushLine(L, x1, y1, x2, y2, w) {
        L.push('LINE ' + x1 + ' ' + y1 + ' ' + x2 + ' ' + y2 + ' ' + w);
    }

    /** Full rectangle on all four sides (Seznik often needs explicit left/right). */
    function emitTableFrame(plan, L) {
        var x0 = plan.x0;
        var y0 = plan.y0;
        var x1 = plan.x1;
        var y1 = plan.y1;
        var bw = BORDER_W;
        pushLine(L, x0, y0, x1, y0, bw);
        pushLine(L, x0, y1, x1, y1, bw);
        pushLine(L, x0, y0, x0, y1, bw);
        pushLine(L, x1, y0, x1, y1, bw);
        pushLine(L, plan.colSplitX, y0, plan.colSplitX, y1, LINE_W);
    }

    function buildCpclLines(plan) {
        if (plan.error) {
            throw new Error(plan.error);
        }
        var L = [];
        L.push('! 0 ' + plan.dpi + ' ' + plan.dpi + ' ' + plan.height + ' 1');
        L.push('PAGE-WIDTH ' + plan.width);
        L.push('LEFT');
        emitTableFrame(plan, L);
        plan.rows.forEach(function (row, idx) {
            if (idx > 0) {
                pushLine(L, plan.x0, row.yTop, plan.x1, row.yTop, LINE_W);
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
                layoutRowCount: opts.showOrderNumber ? 6 : 5,
            };
        }
        var warnings = Array.isArray(label.label_warnings) ? label.label_warnings.slice() : [];
        return {
            rows: plan.rows.map(function (r) {
                return {
                    label: r.label,
                    value: r.value,
                    valueLines: r.valueLines,
                    compact: r.fitTierIndex >= 1 || r.valueLines.length > 1,
                    valueFont: r.valueFont,
                    rowH: r.rowH,
                };
            }),
            warnings: warnings,
            limitations: plan.limitations,
            mm: LABEL_MM,
            dpi: plan.dpi,
            showOrderNumber: plan.showOrderNumber,
            layoutRowCount: plan.layoutRowCount,
            uniformRowH: plan.uniformRowH,
        };
    }

    function formatPlanSummary(label, opts) {
        var plan = buildLabelPlan(label, opts);
        if (plan.error) {
            return 'PLAN ERROR: ' + plan.error;
        }
        var lines = [
            'Layout ' + (plan.showOrderNumber ? 'B (6 rows)' : 'A (5 rows)') + ' @ ' + plan.dpi + ' dpi',
            'Table frame: (' + plan.x0 + ',' + plan.y0 + ')–(' + plan.x1 + ',' + plan.y1 + ') h=' + plan.tableH
                + ' uniform~' + plan.uniformRowH,
            'Font label=' + plan.labelFont + ' h=' + plan.labelFontH + ', value tiers ' + FIT_TIERS.length,
        ];
        plan.rows.forEach(function (r, i) {
            lines.push('Row ' + (i + 1) + ' y=' + r.yTop + '..' + r.yBottom + ' h=' + r.rowH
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