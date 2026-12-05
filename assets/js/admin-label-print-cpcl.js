/**
 * CPCL + shared layout for 50×30 mm premium product stickers (branded packaging window).
 * Preview, PDF sheet, and thermal output share buildLabelPlan().
 */
(function (global) {
    'use strict';

    var LABEL_MM = { w: 50, h: 30 };

    var PRINT_WIDTH_SAFETY = 1.14;
    var PRODUCT_GLYPH_ADVANCE_DOTS = 12;
    var PRINTHEAD_DOTS = 384;
    var PRODUCT_PRINT_RIGHT_MARGIN = 6;

    var FONT_METRICS = {
        0: { h: 13, w: 13 },
        1: { h: 11, w: 10 },
    };

    var CHAR_WIDTH_MULT = {
        'i': 0.72, 'l': 0.72, 'I': 0.75, 'j': 0.72, 't': 0.82, 'f': 0.82,
        'M': 1.12, 'W': 1.12, 'm': 1.05, 'w': 1.05,
        ' ': 0.55, '-': 0.7,
    };

    var MIN_VERT_CLEARANCE = 4;
    var GLYPH_HEIGHT_MULT = 1.22;
    var TEXT_SAFE = 2;
    var BORDER_W = 2;
    var LINE_W = 1;
    var MIN_WORD_LEN_FOR_CHAR_SPLIT = 6;

    /**
     * CPCL INVERSE-LINE (Zebra / Citizen / many mobile CPCL printers including Seznik-class devices).
     * Text is drawn first, then a thick INVERSE-LINE flips ink inside the band (white on black).
     * Physical verification on target hardware is still required.
     */
    var CPCL_USE_INVERSE_BANDS = true;

    var HEADER_FONT = 1;
    var HEADER_NAME_FONT = 0;
    var PRODUCT_FONT = 0;
    var METRIC_LABEL_FONT = 1;
    var METRIC_VALUE_FONT = 0;
    var FOOTER_FONT = 1;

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

    function glyphExtentDots(fontH) {
        return Math.ceil(fontH * GLYPH_HEIGHT_MULT);
    }

    function lineAdvanceDots(fontH) {
        return glyphExtentDots(fontH) + MIN_VERT_CLEARANCE;
    }

    function measureLineWidthDots(text, tier) {
        var s = asciiSafe(text);
        if (tier && tier.adv != null) {
            return s.length * tier.adv;
        }
        var base = tier && tier.w != null ? tier.w : FONT_METRICS[1].w;
        var sum = 0;
        var i;
        for (i = 0; i < s.length; i++) {
            var ch = s[i];
            var mult = CHAR_WIDTH_MULT[ch];
            sum += base * (mult != null ? mult : 1);
        }
        return Math.ceil(sum * PRINT_WIDTH_SAFETY);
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

    function normalizePlanOpts(opts) {
        opts = opts || {};
        return {
            dpi: opts.dpi || 203,
            showOrderNumber: opts.showOrderNumber === true,
            showCustomerName: opts.showCustomerName === true,
        };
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

    function resolveHeaderCopy(label, opts) {
        var name = asciiSafe(String(label.customer_name || '').trim());
        if (opts.showCustomerName && name !== '') {
            return {
                mode: 'customer',
                line1: 'FRESHLY PACKED FOR',
                line2: name,
                line2Emphasis: true,
                leaves: true,
            };
        }
        return {
            mode: 'default',
            line1: 'FRESHLY PACKED',
            line2: 'Especially For You',
            line2Emphasis: true,
            leaves: true,
        };
    }

    function formatMrpForLabel(mrpDisplay) {
        var raw = asciiSafe(mrpDisplay);
        var stripped = raw.replace(/^Rs\.?\s*/i, '').replace(/\/-\s*$/, '').replace(/,/g, '').trim();
        var num = parseFloat(stripped);
        if (!isFinite(num)) {
            return raw.indexOf('Rs') === 0 ? raw : 'Rs. ' + raw;
        }
        return 'Rs. ' + num.toFixed(2);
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

    function centerXForLine(text, x0, x1, tier) {
        var w = measureLineWidthDots(text, tier);
        var mid = Math.floor((x0 + x1) / 2);
        var x = mid - Math.floor(w / 2);
        return Math.max(x0 + TEXT_SAFE, x);
    }

    function centerXFixedAdvance(text, x0, x1, advance) {
        var w = text.length * advance;
        var mid = Math.floor((x0 + x1) / 2);
        return Math.max(x0 + TEXT_SAFE, mid - Math.floor(w / 2));
    }

    function wrapWordsDotBased(text, maxWidthDots, tier, maxLines) {
        maxLines = maxLines || 3;
        var budget = Math.max(24, maxWidthDots - 8);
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
                if (lineFits(word)) {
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

    function wrapBalancedTwoLines(text, maxWidthDots, tier) {
        var budget = Math.max(24, maxWidthDots - 8);
        var words = normalizeWords(text);
        if (words.length <= 1) {
            return wrapWordsDotBased(text, maxWidthDots, tier, 1);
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
            if (measureLineWidthDots(l1, tier) <= budget && measureLineWidthDots(l2, tier) <= budget) {
                var score = Math.max(measureLineWidthDots(l1, tier), measureLineWidthDots(l2, tier));
                if (!best || score < best.score) {
                    best = { lines: [l1, l2], score: score };
                }
            }
        }
        if (best) {
            return { lines: best.lines, complete: textPreserved(text, best.lines) };
        }
        return wrapWordsDotBased(text, maxWidthDots, tier, 2);
    }

    function fitProductBlock(productName, innerW, maxHeightDots) {
        var tierList = [
            { font: 0, h: 13, w: 13, adv: PRODUCT_GLYPH_ADVANCE_DOTS },
            { font: 1, h: 11, w: 10, adv: PRODUCT_GLYPH_ADVANCE_DOTS },
            { font: 1, h: 10, w: 9, adv: 11 },
            { font: 1, h: 9, w: 8, adv: 10 },
        ];
        var lineAttempts = [1, 2, 3];
        var ai;
        var ti;
        for (ai = 0; ai < lineAttempts.length; ai++) {
            var maxLines = lineAttempts[ai];
            for (ti = 0; ti < tierList.length; ti++) {
                var tier = tierList[ti];
                var wrapped;
                if (maxLines === 1) {
                    wrapped = wrapWordsDotBased(productName, innerW, tier, 1);
                } else if (maxLines === 2) {
                    wrapped = wrapBalancedTwoLines(productName, innerW, tier);
                } else {
                    wrapped = wrapWordsDotBased(productName, innerW, tier, 3);
                }
                if (!wrapped.complete) {
                    continue;
                }
                var blockH = glyphExtentDots(tier.h)
                    + (wrapped.lines.length - 1) * lineAdvanceDots(tier.h);
                if (blockH > maxHeightDots) {
                    continue;
                }
                var wordCount = normalizeWords(productName).length;
                if (maxLines === 1 && wordCount >= 4) {
                    continue;
                }
                return {
                    ok: true,
                    font: tier.font,
                    fontH: tier.h,
                    fontW: tier.w,
                    fontAdv: tier.adv,
                    lines: wrapped.lines,
                    blockH: blockH,
                };
            }
        }
        return {
            ok: false,
            error: 'Product name does not fit at a readable size — shorten the product name or print fewer optional rows.',
        };
    }

    function pushLine(L, x1, y1, x2, y2, w) {
        L.push('LINE ' + x1 + ' ' + y1 + ' ' + x2 + ' ' + y2 + ' ' + w);
    }

    function pushInverseBand(L, x0, y0, x1, y1) {
        if (!CPCL_USE_INVERSE_BANDS) {
            pushLine(L, x0, y0, x1, y0, LINE_W);
            pushLine(L, x0, y1, x1, y1, LINE_W);
            return;
        }
        var h = y1 - y0;
        var thick = Math.max(LINE_W, Math.floor(h / 2) + 1);
        L.push('INVERSE-LINE ' + x0 + ' ' + y0 + ' ' + x1 + ' ' + y1 + ' ' + thick);
    }

    function emitLeafLines(L, x, y) {
        pushLine(L, x + 3, y, x, y + 6, 1);
        pushLine(L, x + 3, y, x + 6, y + 6, 1);
        pushLine(L, x + 1, y + 5, x + 5, y + 5, 1);
    }

    function emitCalendarIcon(L, x, y) {
        pushLine(L, x, y + 2, x + 7, y + 2, 1);
        pushLine(L, x, y + 2, x, y + 8, 1);
        pushLine(L, x + 7, y + 2, x + 7, y + 8, 1);
        pushLine(L, x, y + 8, x + 7, y + 8, 1);
        pushLine(L, x + 3, y, x + 3, y + 4, 1);
        pushLine(L, x + 5, y, x + 5, y + 4, 1);
    }

    function emitClockIcon(L, x, y) {
        pushLine(L, x + 4, y + 1, x + 4, y + 4, 1);
        pushLine(L, x + 4, y + 4, x + 7, y + 4, 1);
        pushLine(L, x + 2, y + 5, x + 6, y + 5, 1);
        pushLine(L, x + 1, y + 6, x + 7, y + 6, 1);
    }

    function buildLabelPlan(label, opts) {
        opts = normalizePlanOpts(opts);
        var dpi = opts.dpi || label.cpcl_dpi_default || 203;
        var width = mmToDots(LABEL_MM.w, dpi);
        var height = mmToDots(LABEL_MM.h, dpi);
        var pad = Math.max(6, mmToDots(0.85, dpi));
        var x0 = pad;
        var y0 = pad;
        var x1 = width - pad;
        var y1 = height - pad;
        var innerW = x1 - x0;

        var headerCopy = resolveHeaderCopy(label, opts);
        var orderBlock = null;
        if (opts.showOrderNumber) {
            var ord = resolvePublicOrderNumber(label);
            if (!ord.ok) {
                return {
                    error: ord.message,
                    dpi: dpi,
                    width: width,
                    height: height,
                    showOrderNumber: true,
                    showCustomerName: opts.showCustomerName,
                };
            }
            orderBlock = { value: ord.value };
        }

        var headerH = 36;
        var metricsH = 40;
        var packedH = 17;
        var useByH = 19;
        var orderH = orderBlock ? 16 : 0;
        var dividerH = 4;
        var fixedBelowProduct = metricsH + packedH + useByH + orderH + dividerH * 2;
        var productMaxH = (y1 - y0) - headerH - fixedBelowProduct - dividerH;
        if (productMaxH < glyphExtentDots(9)) {
            return {
                error: 'Label height insufficient for required sections.',
                dpi: dpi,
                width: width,
                height: height,
            };
        }

        var productName = asciiSafe(String(label.product_name || '').trim()) || ' ';
        var productFit = fitProductBlock(productName, innerW, productMaxH);
        if (!productFit.ok) {
            return {
                error: productFit.error,
                dpi: dpi,
                width: width,
                height: height,
                showOrderNumber: opts.showOrderNumber,
                showCustomerName: opts.showCustomerName,
            };
        }

        var y = y0;
        var header = {
            y0: y,
            y1: y + headerH,
            copy: headerCopy,
            line1Font: HEADER_FONT,
            line2Font: headerCopy.line2Emphasis ? HEADER_NAME_FONT : HEADER_FONT,
        };
        y = header.y1 + LINE_W;

        var product = {
            y0: y,
            y1: y + productFit.blockH + 6,
            font: productFit.font,
            fontH: productFit.fontH,
            fontAdv: productFit.fontAdv,
            lines: productFit.lines,
        };
        y = product.y1 + LINE_W;

        var metricsY0 = y;
        var metricsY1 = metricsY0 + metricsH;
        var midX = Math.floor((x0 + x1) / 2);
        var metrics = {
            y0: metricsY0,
            y1: metricsY1,
            midX: midX,
            netLabel: 'NET WEIGHT',
            netValue: netWeightDisplay(label),
            mrpLabel: 'MRP (Incl. taxes)',
            mrpValue: formatMrpForLabel(label.mrp_display || ''),
        };
        y = metricsY1 + LINE_W;

        var packed = {
            y0: y,
            y1: y + packedH,
            label: 'Packed On',
            value: compactDate(label.packed_date, label.packed_date_display),
        };
        y = packed.y1 + LINE_W;

        var useBy = {
            y0: y,
            y1: y + useByH,
            label: 'USE BY',
            value: compactDate(label.best_before, label.best_before_display),
            inverted: true,
        };
        y = useBy.y1;

        var order = null;
        if (orderBlock) {
            order = {
                y0: y + LINE_W,
                y1: y + LINE_W + orderH,
                label: 'Order No.',
                value: orderBlock.value,
            };
            y = order.y1;
        }

        if (y > y1 + 2) {
            return {
                error: 'Label content exceeds 50×30 mm — reduce text length or disable optional rows.',
                dpi: dpi,
                width: width,
                height: height,
            };
        }

        return {
            error: null,
            dpi: dpi,
            width: width,
            height: height,
            labelMm: LABEL_MM,
            x0: x0,
            y0: y0,
            x1: x1,
            y1: y1,
            innerW: innerW,
            header: header,
            product: product,
            metrics: metrics,
            packed: packed,
            useBy: useBy,
            order: order,
            showOrderNumber: opts.showOrderNumber,
            showCustomerName: opts.showCustomerName,
            productNameSource: productName,
            cpclCompatibility: {
                inverseBands: CPCL_USE_INVERSE_BANDS,
                icons: 'cpcl-line-art',
                mrpAscii: true,
                note: 'INVERSE-LINE and LINE icons follow standard CPCL; confirm on Seznik hardware.',
            },
        };
    }

    function textYCenteredInBand(y0, y1, fontH) {
        var ext = glyphExtentDots(fontH);
        return Math.max(y0 + 1, y0 + Math.floor((y1 - y0 - ext) / 2));
    }

    function buildCpclLines(plan) {
        if (plan.error) {
            throw new Error(plan.error);
        }
        var L = [];
        L.push('! 0 ' + plan.dpi + ' ' + plan.dpi + ' ' + plan.height + ' 1');
        L.push('PAGE-WIDTH ' + plan.width);
        L.push('LEFT');

        pushLine(L, plan.x0, plan.y0, plan.x1, plan.y0, BORDER_W);
        pushLine(L, plan.x0, plan.y1, plan.x1, plan.y1, BORDER_W);
        pushLine(L, plan.x0, plan.y0, plan.x0, plan.y1, BORDER_W);
        pushLine(L, plan.x1, plan.y0, plan.x1, plan.y1, BORDER_W);

        var h = plan.header;
        var line1Tier = { font: h.line1Font, h: FONT_METRICS[h.line1Font].h, w: FONT_METRICS[h.line1Font].w };
        var line2Tier = { font: h.line2Font, h: FONT_METRICS[h.line2Font].h, w: FONT_METRICS[h.line2Font].w };
        var hY1 = textYCenteredInBand(h.y0, h.y1, line1Tier.h);
        var hY2 = hY1 + lineAdvanceDots(line1Tier.h);
        var l1 = asciiSafe(h.copy.line1);
        var l2 = asciiSafe(h.copy.line2);
        if (h.copy.leaves) {
            emitLeafLines(L, plan.x0 + 4, h.y0 + 6);
            emitLeafLines(L, plan.x1 - 10, h.y0 + 6);
        }
        L.push('T ' + line1Tier.font + ' 0 ' + centerXForLine(l1, plan.x0, plan.x1, line1Tier) + ' ' + hY1 + ' ' + l1);
        L.push('T ' + line2Tier.font + ' 0 ' + centerXForLine(l2, plan.x0, plan.x1, line2Tier) + ' ' + hY2 + ' ' + l2);
        pushInverseBand(L, plan.x0, h.y0, plan.x1, h.y1);

        pushLine(L, plan.x0, plan.product.y1, plan.x1, plan.product.y1, LINE_W);

        var p = plan.product;
        var pTier = { font: p.font, h: p.fontH, w: FONT_METRICS[p.font].w, adv: p.fontAdv };
        var pY = p.y0 + 3;
        p.lines.forEach(function (ln) {
            var x = p.fontAdv
                ? centerXFixedAdvance(ln, plan.x0, plan.x1, p.fontAdv)
                : centerXForLine(ln, plan.x0, plan.x1, pTier);
            L.push('T ' + p.font + ' 0 ' + x + ' ' + pY + ' ' + asciiSafe(ln));
            pY += lineAdvanceDots(p.fontH);
        });

        var m = plan.metrics;
        pushLine(L, plan.x0, m.y0, plan.x1, m.y0, LINE_W);
        pushLine(L, plan.x0, m.y1, plan.x1, m.y1, LINE_W);
        pushLine(L, m.midX, m.y0, m.midX, m.y1, LINE_W);

        var lblTier = { font: METRIC_LABEL_FONT, h: FONT_METRICS[METRIC_LABEL_FONT].h, w: FONT_METRICS[METRIC_LABEL_FONT].w };
        var valTier = { font: METRIC_VALUE_FONT, h: FONT_METRICS[METRIC_VALUE_FONT].h, w: FONT_METRICS[METRIC_VALUE_FONT].w };
        var lblY = m.y0 + 3;
        var valY = lblY + lineAdvanceDots(lblTier.h) + 2;
        L.push('T ' + METRIC_LABEL_FONT + ' 0 ' + centerXForLine(m.netLabel, plan.x0, m.midX, lblTier) + ' ' + lblY + ' ' + m.netLabel);
        L.push('T ' + METRIC_VALUE_FONT + ' 0 ' + centerXForLine(m.netValue, plan.x0, m.midX, valTier) + ' ' + valY + ' ' + m.netValue);
        L.push('T ' + METRIC_LABEL_FONT + ' 0 ' + centerXForLine(m.mrpLabel, m.midX, plan.x1, lblTier) + ' ' + lblY + ' ' + asciiSafe(m.mrpLabel));
        L.push('T ' + METRIC_VALUE_FONT + ' 0 ' + centerXForLine(m.mrpValue, m.midX, plan.x1, valTier) + ' ' + valY + ' ' + m.mrpValue);

        var pk = plan.packed;
        pushLine(L, plan.x0, pk.y1, plan.x1, pk.y1, LINE_W);
        var pkY = textYCenteredInBand(pk.y0, pk.y1, FONT_METRICS[FOOTER_FONT].h);
        emitCalendarIcon(L, plan.x0 + 4, pk.y0 + 4);
        L.push('T ' + FOOTER_FONT + ' 0 ' + (plan.x0 + 14) + ' ' + pkY + ' ' + pk.label);
        var pkVal = pk.value;
        var pkValW = measureLineWidthDots(pkVal, { w: FONT_METRICS[FOOTER_FONT].w });
        L.push('T ' + FOOTER_FONT + ' 0 ' + Math.max(plan.x0 + 80, plan.x1 - pkValW - 4) + ' ' + pkY + ' ' + pkVal);

        var ub = plan.useBy;
        var ubY = textYCenteredInBand(ub.y0, ub.y1, FONT_METRICS[FOOTER_FONT].h);
        emitClockIcon(L, plan.x0 + 4, ub.y0 + 5);
        L.push('T ' + FOOTER_FONT + ' 0 ' + (plan.x0 + 14) + ' ' + ubY + ' ' + ub.label);
        var ubValW = measureLineWidthDots(ub.value, { w: FONT_METRICS[FOOTER_FONT].w });
        L.push('T ' + FOOTER_FONT + ' 0 ' + Math.max(plan.x0 + 80, plan.x1 - ubValW - 4) + ' ' + ubY + ' ' + ub.value);
        pushInverseBand(L, plan.x0, ub.y0, plan.x1, ub.y1);

        if (plan.order) {
            var o = plan.order;
            pushLine(L, plan.x0, o.y0, plan.x1, o.y0, LINE_W);
            var oY = textYCenteredInBand(o.y0, o.y1, FONT_METRICS[FOOTER_FONT].h);
            L.push('T ' + FOOTER_FONT + ' 0 ' + (plan.x0 + 4) + ' ' + oY + ' ' + o.label);
            var oValW = measureLineWidthDots(o.value, { w: FONT_METRICS[FOOTER_FONT].w });
            L.push('T ' + FOOTER_FONT + ' 0 ' + Math.max(plan.x0 + 70, plan.x1 - oValW - 4) + ' ' + oY + ' ' + o.value);
        }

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
            customer_name: 'Priya Sharma',
            order_number: 'VT-261128-FCC519',
            order_id: 99999,
            cpcl_dpi_default: dpi,
        }, normalizePlanOpts({
            dpi: dpi,
            showOrderNumber: opts.showOrderNumber === true,
            showCustomerName: opts.showCustomerName === true,
        }));
    }

    function encodeCpcl(cpclText) {
        return new TextEncoder().encode(cpclText);
    }

    function buildPreviewModel(label, opts) {
        var plan = buildLabelPlan(label, opts);
        if (plan.error) {
            return {
                error: plan.error,
                mm: LABEL_MM,
                dpi: plan.dpi,
                showOrderNumber: !!(opts && opts.showOrderNumber),
                showCustomerName: !!(opts && opts.showCustomerName),
            };
        }
        var warnings = Array.isArray(label.label_warnings) ? label.label_warnings.slice() : [];
        return {
            error: null,
            mm: LABEL_MM,
            dpi: plan.dpi,
            showOrderNumber: plan.showOrderNumber,
            showCustomerName: plan.showCustomerName,
            header: plan.header,
            product: plan.product,
            metrics: plan.metrics,
            packed: plan.packed,
            useBy: plan.useBy,
            order: plan.order,
            warnings: warnings,
            cpclCompatibility: plan.cpclCompatibility,
            productNameSource: plan.productNameSource,
        };
    }

    function formatPlanSummary(label, opts) {
        var plan = buildLabelPlan(label, opts);
        if (plan.error) {
            return 'PLAN ERROR: ' + plan.error;
        }
        var lines = [
            'Premium layout @ ' + plan.dpi + ' dpi (' + plan.width + 'x' + plan.height + ' dots)',
            'Header: ' + plan.header.copy.mode + ' | product lines: ' + plan.product.lines.length,
            'Order row: ' + (plan.order ? 'yes' : 'no'),
        ];
        plan.product.lines.forEach(function (ln, i) {
            lines.push('  Product[' + i + ']: ' + ln);
        });
        return lines.join('\n');
    }

    function assertLayoutFits(label, opts) {
        var plan = buildLabelPlan(label, opts);
        if (plan.error) {
            return { ok: false, error: plan.error, violations: [plan.error] };
        }
        var violations = [];
        if (!textPreserved(plan.productNameSource, plan.product.lines)) {
            violations.push('Product: layout lines omit words from source name');
        }
        plan.product.lines.forEach(function (ln) {
            if (plan.product.fontAdv) {
                var endX = centerXFixedAdvance(ln, plan.x0, plan.x1, plan.product.fontAdv) + ln.length * plan.product.fontAdv;
                if (endX > PRINTHEAD_DOTS - PRODUCT_PRINT_RIGHT_MARGIN) {
                    violations.push('Product line exceeds printhead: "' + ln + '"');
                }
            }
        });
        if (plan.order && opts && opts.showOrderNumber) {
            var ord = resolvePublicOrderNumber(label);
            if (!ord.ok) {
                violations.push(ord.message);
            }
        }
        return { ok: violations.length === 0, violations: violations, plan: plan };
    }

    global.AtLabelCpcl = {
        LABEL_MM: LABEL_MM,
        FONT_METRICS: FONT_METRICS,
        mmToDots: mmToDots,
        asciiSafe: asciiSafe,
        resolvePublicOrderNumber: resolvePublicOrderNumber,
        textWidthDots: measureLineWidthDots,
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
        formatMrpForLabel: formatMrpForLabel,
        CPCL_USE_INVERSE_BANDS: CPCL_USE_INVERSE_BANDS,
    };
})(typeof window !== 'undefined' ? window : globalThis);