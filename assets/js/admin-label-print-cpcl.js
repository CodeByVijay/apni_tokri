/**
 * CPCL + shared layout for 50×30 mm dynamic product stickers (paste into branded packaging window).
 */
(function (global) {
    'use strict';

    var LABEL_MM = { w: 50, h: 30 };

    /** Dot-width budgets for CPCL `T` on Seznik @ 203 DPI (conservative for physical print). */
    var PRINT_WIDTH_SAFETY = 1.14;
    var MIN_LABEL_VALUE_GAP = 8;
    var LABEL_ROW_FONT = 1;
    var LABEL_ROW_METRICS = { font: 1, h: 11, w: 10 };
    var FONT_METRICS = {
        0: { h: 13, w: 13 },
        1: { h: 11, w: 10 },
    };
    /** ~12% smaller than prior tiers; stricter width on later tiers. */
    var FIT_TIERS = [
        { font: 1, h: 11, w: 11 },
        { font: 1, h: 11, w: 10 },
        { font: 1, h: 10, w: 9 },
    ];
    /** Slightly smaller glyphs when Product / Net Wt. need multiple lines. */
    var MULTI_LINE_FIT_TIERS = [
        { font: 1, h: 10, w: 10 },
        { font: 1, h: 10, w: 9 },
        { font: 1, h: 9, w: 8 },
    ];
    /**
     * Product value uses real printer-dot metrics (NOT the proportional estimate used elsewhere).
     * CPCL `T 1 0` is a fixed bitmap font: glyph size never changes with a tier's `w`, and every
     * character (including i/l/t) advances the same distance. Calibrated on Seznik 2in1 @ 203 dpi:
     * "Chole Preparation K" (19 chars) starting at x=156 was cut at x=384 (48 mm printhead) =>
     * advance 12 dots/char. Width = chars * advance, no per-letter multipliers.
     */
    var PRODUCT_GLYPH_ADVANCE_DOTS = 12;
    var PRODUCT_TIERS = [
        { font: 1, h: 11, w: 10, adv: PRODUCT_GLYPH_ADVANCE_DOTS },
    ];
    /** Printable width of the 2-inch printhead in dots; text must end before this (+ margin). */
    var PRINTHEAD_DOTS = 384;
    var PRODUCT_PRINT_RIGHT_MARGIN = 6;
    var LABEL_ROW_TIERS = [
        { font: 1, h: 11, w: 10 },
        { font: 1, h: 11, w: 9 },
        { font: 1, h: 10, w: 8 },
    ];
    var CHAR_WIDTH_MULT = {
        'i': 0.72, 'l': 0.72, 'I': 0.75, 'j': 0.72, 't': 0.82, 'f': 0.82,
        'M': 1.12, 'W': 1.12, 'm': 1.05, 'w': 1.05,
        ' ': 0.55, '-': 0.7,
    };
    var VALUE_RIGHT_INSET = 14;
    var LABEL_COL_FRAC = 0.34;
    var LABEL_VALUE_GAP = 10;
    var MIN_WORD_LEN_FOR_CHAR_SPLIT = 6;
    var LABEL_FONT = 1;
    var BORDER_W = 2;
    var LINE_W = 1;
    /** Minimum dots between ink extents of consecutive CPCL text lines (Seznik font 1 prints tall). */
    var MIN_VERT_CLEARANCE = 4;
    var GLYPH_HEIGHT_MULT = 1.22;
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

    function measureLineWidthDots(text, tier) {
        var s = asciiSafe(text);
        if (tier && tier.adv != null) {
            return s.length * tier.adv;
        }
        var base = tier && tier.w != null ? tier.w : FONT_METRICS[LABEL_FONT].w;
        var sum = 0;
        var i;
        for (i = 0; i < s.length; i++) {
            var ch = s[i];
            var mult = CHAR_WIDTH_MULT[ch];
            sum += base * (mult != null ? mult : 1);
        }
        return Math.ceil(sum * PRINT_WIDTH_SAFETY);
    }

    function textWidthDots(text, tier) {
        return measureLineWidthDots(text, tier);
    }

    function effectiveValueWidth(maxWidthDots) {
        return Math.max(24, maxWidthDots - VALUE_RIGHT_INSET);
    }

    function normalizeWords(text) {
        return asciiSafe(text).split(/\s+/).filter(Boolean);
    }

    function wordsFromLines(lines) {
        var out = [];
        lines.forEach(function (ln) {
            normalizeWords(ln).forEach(function (w) { out.push(w); });
        });
        return out;
    }

    function textPreserved(original, lines) {
        var a = normalizeWords(original).join('\0');
        var b = wordsFromLines(lines).join('\0');
        return a === b;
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

    /**
     * Word wrap using dot width — never drops words; may split a single long token across lines.
     * @returns {{ lines: string[], complete: boolean }}
     */
    function wrapWordsDotBased(text, maxWidthDots, tier, maxLines) {
        maxLines = maxLines || 2;
        var budget = effectiveValueWidth(maxWidthDots);
        var words = normalizeWords(text);
        var lines = [];
        var cur = '';

        function lineFits(candidate) {
            return measureLineWidthDots(candidate, tier) <= budget;
        }

        function flushCur() {
            if (!cur) return;
            lines.push(cur);
            cur = '';
        }

        function splitLongToken(token) {
            if (token.length < MIN_WORD_LEN_FOR_CHAR_SPLIT) {
                if (lines.length >= maxLines) {
                    return false;
                }
                if (lineFits(token)) {
                    cur = token;
                    return true;
                }
                return false;
            }
            var acc = '';
            var idx;
            for (idx = 0; idx < token.length; idx++) {
                var tryAcc = acc + token.charAt(idx);
                if (lineFits(tryAcc)) {
                    acc = tryAcc;
                } else {
                    if (acc) {
                        if (lines.length >= maxLines) {
                            return false;
                        }
                        lines.push(acc);
                        acc = token.charAt(idx);
                    } else {
                        if (lines.length >= maxLines) {
                            return false;
                        }
                        lines.push(token.charAt(idx));
                        acc = '';
                    }
                }
            }
            if (acc) {
                cur = acc;
            }
            return true;
        }

        var wi;
        for (wi = 0; wi < words.length; wi++) {
            var word = words[wi];
            var next = cur ? cur + ' ' + word : word;
            if (lineFits(next)) {
                cur = next;
                continue;
            }
            if (cur) {
                flushCur();
                if (lines.length >= maxLines) {
                    return { lines: lines, complete: false };
                }
                next = word;
                if (lineFits(next)) {
                    cur = word;
                    continue;
                }
            }
            if (!splitLongToken(word)) {
                return { lines: lines, complete: false };
            }
        }
        if (cur) {
            if (lines.length >= maxLines) {
                return { lines: lines, complete: false };
            }
            lines.push(cur);
        }
        if (!lines.length) {
            lines.push(' ');
        }
        return { lines: lines, complete: textPreserved(text, lines) };
    }

    /**
     * Split at a word boundary so both lines fit; pick the break with the narrowest longest line.
     */
    function wrapBalancedTwoLines(text, maxWidthDots, tier) {
        var budget = effectiveValueWidth(maxWidthDots);
        var words = normalizeWords(text);
        if (words.length <= 1) {
            var one = wrapWordsDotBased(text, maxWidthDots, tier, 1);
            return one;
        }
        if (words.length === 3) {
            var l1three = words[0] + ' ' + words[1];
            var l2three = words[2];
            if (measureLineWidthDots(l1three, tier) <= budget
                && measureLineWidthDots(l2three, tier) <= budget) {
                return {
                    lines: [l1three, l2three],
                    complete: textPreserved(text, [l1three, l2three]),
                };
            }
        }
        var splitOrder = [];
        var wi;
        for (wi = 1; wi < words.length; wi++) {
            splitOrder.push(wi);
        }
        if (words.length === 3) {
            splitOrder = [2, 1];
        }
        var best = null;
        var si;
        for (si = 0; si < splitOrder.length; si++) {
            var i = splitOrder[si];
            var l1 = words.slice(0, i).join(' ');
            var l2 = words.slice(i).join(' ');
            var w1 = measureLineWidthDots(l1, tier);
            var w2 = measureLineWidthDots(l2, tier);
            if (w1 <= budget && w2 <= budget) {
                var score = Math.max(w1, w2);
                var balance = Math.abs(i - words.length / 2);
                if (!best || score < best.score
                    || (score === best.score && balance < best.balance)
                    || (score === best.score && balance === best.balance && i > best.split)) {
                    best = { lines: [l1, l2], score: score, split: i, balance: balance };
                }
            }
        }
        if (best) {
            return { lines: best.lines, complete: textPreserved(text, best.lines) };
        }
        return wrapWordsDotBased(text, maxWidthDots, tier, 2);
    }

    function linesFitInWidth(lines, maxWidthDots, tier) {
        var budget = effectiveValueWidth(maxWidthDots);
        var i;
        for (i = 0; i < lines.length; i++) {
            if (measureLineWidthDots(lines[i], tier) > budget) {
                return false;
            }
        }
        return true;
    }

    /** Printed ink height for one CPCL `T` line (y = top of glyph box on Seznik). */
    function glyphExtentDots(fontH) {
        return Math.ceil(fontH * GLYPH_HEIGHT_MULT);
    }

    /** Vertical distance between baselines / line tops for multi-line value cells. */
    function lineAdvanceDots(fontH) {
        return glyphExtentDots(fontH) + MIN_VERT_CLEARANCE;
    }

    function blockHeight(lines, tier) {
        var fontH = tier.h;
        if (!lines.length) {
            return glyphExtentDots(fontH);
        }
        if (lines.length === 1) {
            return glyphExtentDots(fontH);
        }
        return glyphExtentDots(fontH) + (lines.length - 1) * lineAdvanceDots(fontH);
    }

    function tiersForFit(mode, maxLines) {
        if (mode === 'product') {
            return PRODUCT_TIERS;
        }
        var multi = mode === 'product' || mode === 'netweight';
        if (multi && maxLines > 1) {
            return MULTI_LINE_FIT_TIERS;
        }
        return FIT_TIERS;
    }

    function valueLineYCoords(textY, fontH, lineCount) {
        var ys = [];
        var li;
        for (li = 0; li < lineCount; li++) {
            ys.push(textY + li * lineAdvanceDots(fontH));
        }
        return ys;
    }

    /**
     * @param {string} text
     * @param {number} maxWidthDots
     * @param {'product'|'netweight'|'plain'|'mrp'|'order'} mode
     */
    function fitValueCell(text, maxWidthDots, mode) {
        var safe = asciiSafe(text) || ' ';
        var multi = mode === 'product' || mode === 'netweight';
        var maxLineCap = multi ? 3 : 1;
        var lineAttempts = [1];
        if (mode === 'product') {
            lineAttempts = [1, 2, 3];
        } else if (mode === 'netweight') {
            lineAttempts = [1, 2, 3];
        }
        var valueBudget = effectiveValueWidth(maxWidthDots);
        var ti;
        var tier;
        var ai;
        var ml;
        for (ai = 0; ai < lineAttempts.length; ai++) {
            ml = lineAttempts[ai];
            if (ml > maxLineCap) {
                continue;
            }
            var tierList = tiersForFit(mode, ml);
            for (ti = 0; ti < tierList.length; ti++) {
                tier = tierList[ti];
                var wrapped;
                if (multi) {
                    if (ml === 2) {
                        wrapped = wrapBalancedTwoLines(safe, maxWidthDots, tier);
                    } else {
                        wrapped = wrapWordsDotBased(safe, maxWidthDots, tier, ml);
                    }
                } else {
                    wrapped = { lines: [safe], complete: lineFitsPlain(safe, maxWidthDots, tier) };
                    if (!wrapped.complete) {
                        continue;
                    }
                }
                if (!wrapped.complete) {
                    continue;
                }
                if (!linesFitInWidth(wrapped.lines, maxWidthDots, tier)) {
                    continue;
                }
                var wordCount = normalizeWords(safe).length;
                if (mode === 'product' && ml === 1 && wordCount >= 4) {
                    continue;
                }
                if (mode === 'netweight' && ml === 1 && wordCount >= 3) {
                    continue;
                }
                return {
                    font: tier.font,
                    tierIndex: ti,
                    lines: wrapped.lines,
                    fontH: tier.h,
                    fontW: tier.w,
                    fontAdv: tier.adv,
                    blockH: blockHeight(wrapped.lines, tier),
                    lineCount: wrapped.lines.length,
                    textComplete: true,
                    limitation: '',
                };
            }
        }
        var err = new Error('Could not fit value in column without clipping: ' + safe.slice(0, 40));
        return {
            font: FIT_TIERS[FIT_TIERS.length - 1].font,
            tierIndex: FIT_TIERS.length - 1,
            lines: [safe],
            fontH: FIT_TIERS[FIT_TIERS.length - 1].h,
            fontW: FIT_TIERS[FIT_TIERS.length - 1].w,
            blockH: blockHeight([safe], FIT_TIERS[FIT_TIERS.length - 1]),
            lineCount: 1,
            textComplete: false,
            limitation: err.message,
        };
    }

    function lineFitsPlain(text, maxWidthDots, tier) {
        return measureLineWidthDots(text, tier) <= effectiveValueWidth(maxWidthDots);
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

    function displayValueFromFit(fit) {
        return fit.lines.join(' / ');
    }

    function buildRowSpecs(label, opts, valueColInnerW) {
        var specs = [];
        var limitations = [];
        BASE_ROW_DEFS.forEach(function (def) {
            var fit;
            var raw = fieldValue(label, def);
            if (def.fit === 'product') {
                fit = fitValueCell(raw, valueColInnerW, 'product');
            } else if (def.fit === 'netweight') {
                fit = fitValueCell(raw, valueColInnerW, 'netweight');
            } else {
                fit = fitValueCell(raw, valueColInnerW, 'plain');
            }
            if (!fit.textComplete) {
                return {
                    error: def.key + ': text does not fit — ' + (fit.limitation || 'layout overflow'),
                    rows: [],
                    limitations: [],
                };
            }
            if (fit.limitation) {
                limitations.push(def.key + ': ' + fit.limitation);
            }
            specs.push({
                label: def.keyDisplay || def.key,
                labelCpcl: def.key,
                value: displayValueFromFit(fit),
                valueLines: fit.lines.slice(),
                fit: fit,
            });
        });
        if (opts.showOrderNumber) {
            var ord = resolvePublicOrderNumber(label);
            if (!ord.ok) {
                return { error: ord.message, rows: [], limitations: [] };
            }
            var ordFit = fitValueCell(ord.value, valueColInnerW, 'order');
            if (ordFit.limitation) {
                limitations.push('Order No.: ' + ordFit.limitation);
            }
            specs.push({
                label: 'Order No.',
                labelCpcl: 'Order No.',
                value: displayValueFromFit(ordFit),
                valueLines: ordFit.lines.slice(),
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

    /**
     * Min height from glyph blocks; leftover table height goes to single-line rows (MRP, dates, order).
     * @returns {number[]|null} null if content cannot fit without clipping.
     */
    function computeRowHeights(tableH, specs, labelFontH) {
        var minHeights = specs.map(function (spec) {
            return Math.max(
                spec.fit.blockH + CELL_PAD * 2,
                labelFontH + CELL_PAD * 2
            );
        });
        var sumMin = 0;
        minHeights.forEach(function (h) { sumMin += h; });
        if (sumMin > tableH) {
            return null;
        }
        var heights = minHeights.slice();
        var extra = tableH - sumMin;
        var flexRows = [];
        specs.forEach(function (spec, idx) {
            if (spec.fit.lineCount === 1) {
                flexRows.push(idx);
            }
        });
        var i;
        if (extra > 0 && flexRows.length) {
            var per = Math.floor(extra / flexRows.length);
            var rem = extra - per * flexRows.length;
            for (i = 0; i < flexRows.length; i++) {
                heights[flexRows[i]] += per + (i < rem ? 1 : 0);
            }
        } else if (extra > 0) {
            var rowCount = specs.length;
            var bonus = rowCount ? Math.floor(extra / rowCount) : 0;
            var remEven = rowCount ? extra - bonus * rowCount : 0;
            for (i = 0; i < rowCount; i++) {
                heights[i] += bonus + (i < remEven ? 1 : 0);
            }
        }
        return heights;
    }

    function centerTextY(rowTop, rowH, blockH) {
        var y = rowTop + Math.floor((rowH - blockH) / 2);
        return Math.max(rowTop + 1, y);
    }

    function pickLabelRowMetrics(specs, labelColInnerW) {
        var longest = '';
        specs.forEach(function (spec) {
            var t = String(spec.labelCpcl || spec.label || '');
            if (t.length > longest.length) {
                longest = t;
            }
        });
        var i;
        var tier;
        for (i = 0; i < LABEL_ROW_TIERS.length; i++) {
            tier = LABEL_ROW_TIERS[i];
            if (measureLineWidthDots(longest, tier) <= labelColInnerW) {
                return tier;
            }
        }
        return LABEL_ROW_TIERS[LABEL_ROW_TIERS.length - 1];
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
        var labelColW = Math.round(innerW * LABEL_COL_FRAC);
        var colSplitX = x0 + labelColW;
        var valueColW = innerW - labelColW;
        var labelColInnerW = Math.max(40, labelColW - pad - 2);
        var valueColInnerW = Math.max(48, valueColW - LABEL_VALUE_GAP - pad * 2);
        var labelTextX = x0 + pad;
        var valueTextX = colSplitX + LABEL_VALUE_GAP + pad;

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
        var labelMetrics = pickLabelRowMetrics(specs, labelColInnerW);
        var rowHeights = computeRowHeights(tableH, specs, labelMetrics.h);
        if (!rowHeights) {
            return {
                dpi: dpi,
                width: width,
                height: height,
                error: 'Label table height insufficient for multi-line rows — shorten text or reduce line count.',
                rows: [],
                showOrderNumber: !!opts.showOrderNumber,
                layoutRowCount: rowCount,
            };
        }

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
            var fontH = spec.fit.fontH;
            var labelTextY = centerTextY(yTop, rh, glyphExtentDots(labelMetrics.h));
            var valueTextY = centerTextY(yTop, rh, valueBlockH);
            var valueLineYs = valueLineYCoords(valueTextY, fontH, valueLines.length);
            var lastInkBottom = valueLineYs[valueLineYs.length - 1] + glyphExtentDots(fontH);
            if (lastInkBottom + TEXT_SAFE_BOTTOM > yBottom) {
                valueTextY = Math.max(yTop + CELL_PAD, yBottom - TEXT_SAFE_BOTTOM - valueBlockH);
                valueLineYs = valueLineYCoords(valueTextY, fontH, valueLines.length);
            }
            if (labelTextY + glyphExtentDots(labelMetrics.h) + TEXT_SAFE_BOTTOM > yBottom) {
                labelTextY = Math.max(yTop + 1, yBottom - TEXT_SAFE_BOTTOM - glyphExtentDots(labelMetrics.h));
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
                valueFontAdv: spec.fit.fontAdv,
                fitTierIndex: spec.fit.tierIndex,
                labelFont: labelMetrics.font,
                labelFontH: labelMetrics.h,
                labelFontW: labelMetrics.w,
                labelTextY: labelTextY,
                textY: valueTextY,
                valueLineYs: valueLineYs,
                valueLineAdvance: lineAdvanceDots(fontH),
                valueGlyphExtent: glyphExtentDots(fontH),
                yTop: yTop,
                yBottom: yBottom,
                rowH: rh,
                valueColMaxX: x1 - pad,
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
            labelFont: labelMetrics.font,
            labelFontH: labelMetrics.h,
            labelFontW: labelMetrics.w,
            labelColInnerW: labelColInnerW,
            labelValueGap: LABEL_VALUE_GAP,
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
                var vy = row.valueLineYs && row.valueLineYs.length > li
                    ? row.valueLineYs[li]
                    : row.textY + li * lineAdvanceDots(row.valueFontH);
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
                + ' valueColInnerW=' + plan.valueColInnerW,
        ];
        var budget = effectiveValueWidth(plan.valueColInnerW);
        plan.rows.forEach(function (r, i) {
            var tier = { font: r.valueFont, h: r.valueFontH, w: r.valueFontW, adv: r.valueFontAdv };
            var dotWs = r.valueLines.map(function (ln) {
                return measureLineWidthDots(ln, tier);
            });
            var yDetail = (r.valueLineYs || []).map(function (y, li) {
                return 'y' + li + '=' + y;
            }).join(' ');
            lines.push('Row ' + (i + 1) + ' [' + r.yTop + '–' + r.yBottom + '] h=' + r.rowH
                + ' font=' + r.valueFont + ' adv=' + r.valueLineAdvance + ' tier=' + r.fitTierIndex
                + ' dots=' + dotWs.join('+') + '/' + budget + ' ' + yDetail
                + ' | ' + r.label + ' => ' + r.valueLines.join(' | '));
        });
        if (plan.limitations && plan.limitations.length) {
            lines.push('Limits: ' + plan.limitations.join('; '));
        }
        return lines.join('\n');
    }

    function assertLayoutFits(label, opts) {
        var plan = buildLabelPlan(label, opts);
        if (plan.error) {
            return { ok: false, error: plan.error };
        }
        var violations = [];
        var budget = effectiveValueWidth(plan.valueColInnerW);
        var fieldMap = {
            Product: fieldValue(label, { fit: 'product' }),
            'Net Wt.': netWeightDisplay(label),
        };
        var labelTier = {
            font: plan.labelFont,
            h: plan.labelFontH,
            w: plan.labelFontW || LABEL_ROW_METRICS.w,
        };
        plan.rows.forEach(function (r) {
            var tier = { font: r.valueFont, h: r.valueFontH, w: r.valueFontW, adv: r.valueFontAdv };
            var labelW = measureLineWidthDots(r.labelCpcl || r.label, labelTier);
            var gap = plan.valueTextX - (plan.labelTextX + labelW);
            if (gap < MIN_LABEL_VALUE_GAP) {
                violations.push(r.label + ': label/value gap ' + gap + ' dots < ' + MIN_LABEL_VALUE_GAP);
            }
            r.valueLines.forEach(function (ln) {
                var w = measureLineWidthDots(ln, tier);
                if (r.label === 'Product' && plan.valueTextX + w > PRINTHEAD_DOTS - PRODUCT_PRINT_RIGHT_MARGIN) {
                    violations.push('Product: line ends at dot ' + (plan.valueTextX + w) + ' > printhead limit '
                        + (PRINTHEAD_DOTS - PRODUCT_PRINT_RIGHT_MARGIN) + ' (“' + ln + '”)');
                }
                if (w > budget) {
                    violations.push(r.label + ': dots ' + w + ' > budget ' + budget + ' (“' + ln + '”)');
                }
            });
            if (fieldMap[r.label] != null && !textPreserved(fieldMap[r.label], r.valueLines)) {
                violations.push(r.label + ': CPCL lines omit text from source');
            }
            if (r.yBottom > plan.y1) {
                violations.push(r.label + ': row below table bottom');
            }
            if (r.yTop < plan.y0) {
                violations.push(r.label + ': row above table top');
            }
            var ext = r.valueGlyphExtent || glyphExtentDots(r.valueFontH);
            var adv = r.valueLineAdvance || lineAdvanceDots(r.valueFontH);
            var lineYs = r.valueLineYs || valueLineYCoords(r.textY, r.valueFontH, r.valueLines.length);
            var labelExt = glyphExtentDots(plan.labelFontH);
            if (r.labelTextY + labelExt > r.yBottom - TEXT_SAFE_BOTTOM) {
                violations.push(r.label + ': label ink below row (' + (r.labelTextY + labelExt) + ' > ' + (r.yBottom - TEXT_SAFE_BOTTOM) + ')');
            }
            if (r.labelTextY < r.yTop + CELL_PAD) {
                violations.push(r.label + ': label above row top');
            }
            var prevBottom = -1;
            lineYs.forEach(function (yTopLine, li) {
                var inkBottom = yTopLine + ext;
                if (prevBottom >= 0 && yTopLine < prevBottom + MIN_VERT_CLEARANCE) {
                    violations.push(r.label + ': value lines ' + (li - 1) + '/' + li + ' overlap vertically (gap '
                        + (yTopLine - prevBottom) + ' < ' + MIN_VERT_CLEARANCE + ')');
                }
                if (inkBottom > r.yBottom - TEXT_SAFE_BOTTOM) {
                    violations.push(r.label + ': line ' + li + ' exceeds row bottom (' + inkBottom + ' > ' + (r.yBottom - TEXT_SAFE_BOTTOM) + ')');
                }
                if (yTopLine < r.yTop + CELL_PAD) {
                    violations.push(r.label + ': line ' + li + ' above row top');
                }
                prevBottom = inkBottom;
            });
            if (lineYs.length > 1 && adv < ext + MIN_VERT_CLEARANCE) {
                violations.push(r.label + ': line advance ' + adv + ' insufficient for glyph extent ' + ext);
            }
        });
        return { ok: violations.length === 0, violations: violations, plan: plan };
    }

    global.AtLabelCpcl = {
        LABEL_MM: LABEL_MM,
        FONT_METRICS: FONT_METRICS,
        FIT_TIERS: FIT_TIERS,
        mmToDots: mmToDots,
        asciiSafe: asciiSafe,
        resolvePublicOrderNumber: resolvePublicOrderNumber,
        textWidthDots: textWidthDots,
        measureLineWidthDots: measureLineWidthDots,
        PRODUCT_GLYPH_ADVANCE_DOTS: PRODUCT_GLYPH_ADVANCE_DOTS,
        PRINTHEAD_DOTS: PRINTHEAD_DOTS,
        lineAdvanceDots: lineAdvanceDots,
        glyphExtentDots: glyphExtentDots,
        buildLabelPlan: buildLabelPlan,
        buildPreviewModel: buildPreviewModel,
        formatPlanSummary: formatPlanSummary,
        assertLayoutFits: assertLayoutFits,
        buildCpcl: buildCpcl,
        buildTestCpcl: buildTestCpcl,
        encodeCpcl: encodeCpcl,
    };
})(typeof window !== 'undefined' ? window : globalThis);