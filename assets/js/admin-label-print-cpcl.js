/**
 * CPCL + shared layout for 50×30 mm product stickers.
 * Preview, PDF sheet, and thermal output share buildLabelPlan().
 *
 * Seznik 2in1 baseline (previous working table layout, 203 dpi):
 * - Command set that printed cleanly: !  PAGE-WIDTH  LEFT  LINE  T 1 0  FORM  PRINT
 * - Font 1 (`T 1 0`) is a fixed bitmap. Measured advance is 12 dots/char
 *   (19 chars from x=156 were cut at the 384-dot printhead).
 * - Glyph ink height uses nominal 11 × 1.22 → 14 dots, then 4 dots of clearance
 *   (line advance 18). Font 0 / 4 / 7 are not used on production labels.
 * - Proportional width guesses under-measured real glyphs and pushed text
 *   past the printhead. Width is chars × 12.
 * - INVERSE-LINE x0 y0 x1 y1 thick with y0 ≠ y1 draws a diagonal. That command
 *   is not emitted. A horizontal band, if enabled after a hardware check, is
 *   INVERSE-LINE x0 y0 x1 y0 height.
 */
(function (global) {
    'use strict';

    var LABEL_MM = { w: 50, h: 30 };

    /** 2-inch Seznik head at 203 dpi. Text and the right border must end before this. */
    var PRINTHEAD_DOTS_203 = 384;
    var VERIFIED_FONT = 1;
    var GLYPH_ADVANCE = 12;
    var NOMINAL_FONT_H = 11;
    var GLYPH_HEIGHT_MULT = 1.22;
    var MIN_VERT_CLEARANCE = 4;
    var TEXT_INSET = 4;
    var CELL_INSET = 3;
    var SPLIT_GAP = 10;
    var MARGIN_X = 8;
    var MARGIN_Y = 6;
    var BORDER_W = 2;
    var LINE_W = 1;
    var MIN_WORD_LEN_FOR_CHAR_SPLIT = 6;

    /**
     * Production labels stay black-on-white with LINE borders only.
     * Inverse bands and LINE icons stay off until a physical Seznik proof.
     */
    var CPCL_USE_INVERSE_BANDS = false;
    var CPCL_USE_ICONS = false;

    var FONT_METRICS = {
        1: { h: NOMINAL_FONT_H, w: GLYPH_ADVANCE, adv: GLYPH_ADVANCE },
    };

    var VERIFIED_TIER = FONT_METRICS[1];

    function mmToDots(mm, dpi) {
        return Math.round((mm * dpi) / 25.4);
    }

    function printheadDots(dpi) {
        return Math.round(PRINTHEAD_DOTS_203 * (dpi || 203) / 203);
    }

    function glyphExtentDots(fontH) {
        return Math.ceil((fontH == null ? NOMINAL_FONT_H : fontH) * GLYPH_HEIGHT_MULT);
    }

    function lineAdvanceDots(fontH) {
        return glyphExtentDots(fontH) + MIN_VERT_CLEARANCE;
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
        var adv = GLYPH_ADVANCE;
        if (tier && tier.adv != null) {
            adv = tier.adv;
        } else if (tier && tier.w != null) {
            adv = tier.w;
        }
        return s.length * adv;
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

    function compactGlyphs(text) {
        return asciiSafe(text).replace(/\s+/g, '');
    }

    function textPreserved(original, lines) {
        var src = compactGlyphs(original);
        var out = '';
        (lines || []).forEach(function (ln) {
            out += compactGlyphs(ln);
        });
        return src.length > 0 && src === out;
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

    function customerNameText(label) {
        var name = asciiSafe(String(label.customer_name || '').trim());
        if (name.toLowerCase() === 'guest') {
            return '';
        }
        return name;
    }

    function resolveHeaderCopy(label, opts) {
        var name = customerNameText(label);
        if (opts.showCustomerName && name !== '') {
            return {
                mode: 'customer',
                line1: 'FRESHLY PACKED FOR',
                line2: name,
                line2Emphasis: true,
            };
        }
        return {
            mode: 'default',
            line1: 'FRESHLY PACKED',
            line2: 'Especially For You',
            line2Emphasis: true,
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

    function netWeightDisplay(label) {
        var w = String(label.net_weight == null ? '' : label.net_weight).trim();
        if (w !== '') {
            return asciiSafe(w);
        }
        return 'Not set';
    }

    function wrapWordsDotBased(text, maxWidthDots, tier, maxLines) {
        maxLines = maxLines || 3;
        var budget = Math.max(GLYPH_ADVANCE, maxWidthDots);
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
                if (lines.length >= maxLines || !lineFits(token)) {
                    return false;
                }
                cur = token;
                return true;
            }
            var acc = '';
            var idx;
            for (idx = 0; idx < token.length; idx++) {
                var tryAcc = acc + token.charAt(idx);
                if (lineFits(tryAcc)) {
                    acc = tryAcc;
                } else if (acc) {
                    if (lines.length >= maxLines) return false;
                    lines.push(acc);
                    acc = token.charAt(idx);
                    if (!lineFits(acc)) return false;
                } else {
                    return false;
                }
            }
            if (acc) cur = acc;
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
        var budget = Math.max(GLYPH_ADVANCE, maxWidthDots);
        var words = normalizeWords(text);
        if (words.length <= 1) {
            return wrapWordsDotBased(text, maxWidthDots, tier, 1);
        }
        var best = null;
        var i;
        for (i = 1; i < words.length; i++) {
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

    function fitLines(text, maxWidth, maxLines) {
        var n;
        for (n = 1; n <= maxLines; n++) {
            var wrapped = n === 2
                ? wrapBalancedTwoLines(text, maxWidth, VERIFIED_TIER)
                : wrapWordsDotBased(text, maxWidth, VERIFIED_TIER, n);
            if (!wrapped.complete || !wrapped.lines.length || wrapped.lines.length > n) {
                continue;
            }
            var tooWide = false;
            wrapped.lines.forEach(function (ln) {
                if (measureLineWidthDots(ln, VERIFIED_TIER) > maxWidth) tooWide = true;
            });
            if (!tooWide) {
                return { ok: true, lines: wrapped.lines };
            }
        }
        return { ok: false, lines: [] };
    }

    function textBlockHeight(lineCount) {
        if (lineCount <= 0) return 0;
        return glyphExtentDots(NOMINAL_FONT_H) + (lineCount - 1) * lineAdvanceDots(NOMINAL_FONT_H);
    }

    function frameFor(dpi) {
        var width = mmToDots(LABEL_MM.w, dpi);
        var height = mmToDots(LABEL_MM.h, dpi);
        var head = printheadDots(dpi);
        var x0 = MARGIN_X;
        var y0 = MARGIN_Y;
        var x1 = Math.min(width, head) - MARGIN_X;
        var y1 = height - MARGIN_Y;
        if (x1 - x0 < 120 || y1 - y0 < 80) {
            return { error: 'Label size is smaller than the printer safe area.' };
        }
        return {
            error: null,
            dpi: dpi,
            width: width,
            height: height,
            printhead: head,
            x0: x0,
            y0: y0,
            x1: x1,
            y1: y1,
            innerW: x1 - x0,
            innerH: y1 - y0,
        };
    }

    function contentWidth(frame) {
        return frame.innerW - TEXT_INSET * 2;
    }

    function halfContentWidth(frame) {
        var mid = Math.floor((frame.x0 + frame.x1) / 2);
        var cell = mid - frame.x0;
        return cell - CELL_INSET * 2;
    }

    function distributeBands(specs, y0, y1) {
        var gaps = Math.max(0, specs.length - 1);
        var inner = (y1 - y0) - gaps * LINE_W;
        var minSum = 0;
        var weightSum = 0;
        specs.forEach(function (spec) {
            minSum += spec.min;
            weightSum += spec.weight;
        });
        if (minSum > inner) {
            return null;
        }
        var extra = inner - minSum;
        var heights = [];
        var used = 0;
        specs.forEach(function (spec) {
            var add = weightSum > 0 ? Math.floor(extra * spec.weight / weightSum) : 0;
            heights.push(spec.min + add);
            used += add;
        });
        var rem = extra - used;
        var priority = ['product', 'metrics', 'header', 'packed', 'useBy', 'order'];
        var guard = 0;
        while (rem > 0 && guard < 10000) {
            guard += 1;
            var placed = false;
            var p;
            for (p = 0; p < priority.length && rem > 0; p++) {
                var i;
                for (i = 0; i < specs.length; i++) {
                    if (specs[i].key === priority[p]) {
                        heights[i] += 1;
                        rem -= 1;
                        placed = true;
                        break;
                    }
                }
            }
            if (!placed) break;
        }
        var y = y0;
        var out = {};
        specs.forEach(function (spec, idx) {
            var bandY1 = y + heights[idx];
            out[spec.key] = { y0: y, y1: bandY1, h: heights[idx] };
            y = bandY1;
            if (idx < specs.length - 1) y += LINE_W;
        });
        return out;
    }

    function centerTextY(bandY0, bandY1, lineCount) {
        var block = textBlockHeight(lineCount);
        var slack = (bandY1 - bandY0) - block;
        return bandY0 + Math.max(1, Math.floor(slack / 2));
    }

    function placeCentered(lines, x0, x1, yTop) {
        var glyphs = [];
        var y = yTop;
        var i;
        for (i = 0; i < lines.length; i++) {
            var text = asciiSafe(lines[i]);
            var w = measureLineWidthDots(text, VERIFIED_TIER);
            var avail = x1 - x0;
            if (w > avail) return null;
            var x = x0 + Math.floor((avail - w) / 2);
            glyphs.push({
                text: text,
                x: x,
                y: y,
                w: w,
                h: glyphExtentDots(NOMINAL_FONT_H),
                font: VERIFIED_FONT,
            });
            y += lineAdvanceDots(NOMINAL_FONT_H);
        }
        return glyphs;
    }

    function placeSplit(label, value, x0, x1, y) {
        var left = asciiSafe(label);
        var right = asciiSafe(value);
        var lw = measureLineWidthDots(left, VERIFIED_TIER);
        var rw = measureLineWidthDots(right, VERIFIED_TIER);
        if (lw + SPLIT_GAP + rw > (x1 - x0)) return null;
        var h = glyphExtentDots(NOMINAL_FONT_H);
        return [
            { text: left, x: x0, y: y, w: lw, h: h, font: VERIFIED_FONT },
            { text: right, x: x1 - rw, y: y, w: rw, h: h, font: VERIFIED_FONT },
        ];
    }

    function fitMrpLabel(maxWidth) {
        var full = fitLines('MRP (Incl. taxes)', maxWidth, 1);
        if (full.ok) return full;
        var lineA = 'MRP';
        var lineB = '(Incl. taxes)';
        if (measureLineWidthDots(lineA, VERIFIED_TIER) <= maxWidth
            && measureLineWidthDots(lineB, VERIFIED_TIER) <= maxWidth) {
            return { ok: true, lines: [lineA, lineB] };
        }
        return fitLines('MRP (Incl. taxes)', maxWidth, 2);
    }

    function fail(message, dpi, width, height) {
        return {
            error: message,
            dpi: dpi || 203,
            width: width || 0,
            height: height || 0,
        };
    }

    function buildLabelPlan(label, opts) {
        opts = normalizePlanOpts(opts);
        var dpi = opts.dpi || label.cpcl_dpi_default || 203;
        var frame = frameFor(dpi);
        if (frame.error) {
            return fail(frame.error, dpi);
        }

        var fullW = contentWidth(frame);
        var halfW = halfContentWidth(frame);
        var headerCopy = resolveHeaderCopy(label, opts);
        var tagFit = fitLines(headerCopy.line1, fullW, 1);
        if (!tagFit.ok) {
            return fail('Header line does not fit the printable width.', dpi, frame.width, frame.height);
        }
        var nameFit = fitLines(headerCopy.line2, fullW, 2);
        if (!nameFit.ok) {
            return fail(
                headerCopy.mode === 'customer'
                    ? 'Customer name does not fit at a readable size on a 50×30 mm label.'
                    : 'Header line does not fit the printable width.',
                dpi, frame.width, frame.height
            );
        }
        var headerLines = tagFit.lines.concat(nameFit.lines);

        var productName = asciiSafe(String(label.product_name || '').trim());
        if (productName === '') productName = 'Item';
        var productFit = fitLines(productName, fullW, 3);
        if (!productFit.ok) {
            return fail(
                'Product name does not fit at a readable size — shorten the product name.',
                dpi, frame.width, frame.height
            );
        }

        var netValue = netWeightDisplay(label);
        var mrpValue = formatMrpForLabel(label.mrp_display || '');
        var netLabelFit = fitLines('NET WEIGHT', halfW, 2);
        var netValueFit = fitLines(netValue, halfW, 2);
        var mrpLabelFit = fitMrpLabel(halfW);
        var mrpValueFit = fitLines(mrpValue, halfW, 2);
        if (!netLabelFit.ok || !netValueFit.ok) {
            return fail('Net weight does not fit its column at a readable size.', dpi, frame.width, frame.height);
        }
        if (!mrpLabelFit.ok || !mrpValueFit.ok) {
            return fail('MRP does not fit its column at a readable size.', dpi, frame.width, frame.height);
        }

        var packedValue = compactDate(label.packed_date, label.packed_date_display);
        var useByValue = compactDate(label.best_before, label.best_before_display);
        if (packedValue === '' || useByValue === '') {
            return fail('Packed On and Use By dates are required.', dpi, frame.width, frame.height);
        }

        var orderValue = null;
        if (opts.showOrderNumber) {
            var ord = resolvePublicOrderNumber(label);
            if (!ord.ok) {
                return fail(ord.message, dpi, frame.width, frame.height);
            }
            orderValue = ord.value;
            var orderNeed = measureLineWidthDots('Order No.', VERIFIED_TIER)
                + SPLIT_GAP
                + measureLineWidthDots(orderValue, VERIFIED_TIER);
            if (orderNeed > fullW) {
                return fail('Order number does not fit the label width without truncation.', dpi, frame.width, frame.height);
            }
        }

        var dateNeed = function (labelText, valueText) {
            return measureLineWidthDots(labelText, VERIFIED_TIER)
                + SPLIT_GAP
                + measureLineWidthDots(valueText, VERIFIED_TIER);
        };
        if (dateNeed('Packed On', packedValue) > fullW || dateNeed('USE BY', useByValue) > fullW) {
            return fail('Date text does not fit the label width.', dpi, frame.width, frame.height);
        }

        var metricLines = Math.max(
            netLabelFit.lines.length + netValueFit.lines.length,
            mrpLabelFit.lines.length + mrpValueFit.lines.length
        );
        var padHeader = 4;
        var padBody = 3;
        var specs = [
            { key: 'header', min: textBlockHeight(headerLines.length) + padHeader * 2, weight: 1.15 },
            { key: 'product', min: textBlockHeight(productFit.lines.length) + padHeader * 2, weight: 1.45 },
            { key: 'metrics', min: textBlockHeight(metricLines) + padBody * 2, weight: 1.35 },
            { key: 'packed', min: textBlockHeight(1) + padBody * 2, weight: 1 },
            { key: 'useBy', min: textBlockHeight(1) + padBody * 2, weight: 1 },
        ];
        if (orderValue) {
            specs.push({ key: 'order', min: textBlockHeight(1) + padBody * 2, weight: 1 });
        }
        var bands = distributeBands(specs, frame.y0, frame.y1);
        if (!bands) {
            return fail(
                'Label content exceeds 50×30 mm at a readable size — shorten the text or turn off an optional row.',
                dpi, frame.width, frame.height
            );
        }

        var glyphH = glyphExtentDots(NOMINAL_FONT_H);
        var texts = [];
        var rules = [];

        function addCentered(lines, band, x0, x1, section) {
            var y = centerTextY(band.y0, band.y1, lines.length);
            var placed = placeCentered(lines, x0, x1, y);
            if (!placed) return false;
            placed.forEach(function (g) {
                g.section = section;
                texts.push(g);
            });
            return true;
        }

        var textX0 = frame.x0 + TEXT_INSET;
        var textX1 = frame.x1 - TEXT_INSET;
        if (!addCentered(headerLines, bands.header, textX0, textX1, 'header')) {
            return fail('Header text does not fit its section.', dpi, frame.width, frame.height);
        }
        if (!addCentered(productFit.lines, bands.product, textX0, textX1, 'product')) {
            return fail('Product name does not fit its section.', dpi, frame.width, frame.height);
        }

        var midX = Math.floor((frame.x0 + frame.x1) / 2);
        var leftX0 = frame.x0 + CELL_INSET;
        var leftX1 = midX - CELL_INSET;
        var rightX0 = midX + CELL_INSET;
        var rightX1 = frame.x1 - CELL_INSET;
        var netLines = netLabelFit.lines.concat(netValueFit.lines);
        var mrpLines = mrpLabelFit.lines.concat(mrpValueFit.lines);
        var metricTall = Math.max(netLines.length, mrpLines.length);
        var metricYTall = centerTextY(bands.metrics.y0, bands.metrics.y1, metricTall);
        var metricAdvance = lineAdvanceDots(NOMINAL_FONT_H);
        var metricYLeft = metricYTall + (metricTall - netLines.length) * metricAdvance;
        var metricYRight = metricYTall + (metricTall - mrpLines.length) * metricAdvance;
        var netGlyphs = placeCentered(netLines, leftX0, leftX1, metricYLeft);
        var mrpGlyphs = placeCentered(mrpLines, rightX0, rightX1, metricYRight);
        if (!netGlyphs || !mrpGlyphs) {
            return fail('Weight or MRP text overlaps the center divider.', dpi, frame.width, frame.height);
        }
        netGlyphs.forEach(function (g, idx) {
            g.section = idx < netLabelFit.lines.length ? 'netLabel' : 'netValue';
            texts.push(g);
        });
        mrpGlyphs.forEach(function (g, idx) {
            g.section = idx < mrpLabelFit.lines.length ? 'mrpLabel' : 'mrpValue';
            texts.push(g);
        });

        rules.push({ x1: frame.x0, y1: bands.header.y1, x2: frame.x1, y2: bands.header.y1, w: LINE_W });
        rules.push({ x1: frame.x0, y1: bands.product.y1, x2: frame.x1, y2: bands.product.y1, w: LINE_W });
        rules.push({ x1: frame.x0, y1: bands.metrics.y1, x2: frame.x1, y2: bands.metrics.y1, w: LINE_W });
        rules.push({ x1: midX, y1: bands.metrics.y0, x2: midX, y2: bands.metrics.y1, w: LINE_W });
        rules.push({ x1: frame.x0, y1: bands.packed.y1, x2: frame.x1, y2: bands.packed.y1, w: LINE_W });
        if (bands.order) {
            rules.push({ x1: frame.x0, y1: bands.useBy.y1, x2: frame.x1, y2: bands.useBy.y1, w: LINE_W });
        }

        var packedY = centerTextY(bands.packed.y0, bands.packed.y1, 1);
        var packedGlyphs = placeSplit('Packed On', packedValue, textX0, textX1, packedY);
        if (!packedGlyphs) {
            return fail('Packed On date does not fit the label width.', dpi, frame.width, frame.height);
        }
        packedGlyphs.forEach(function (g, idx) {
            g.section = idx === 0 ? 'packedLabel' : 'packedValue';
            texts.push(g);
        });

        var useY = centerTextY(bands.useBy.y0, bands.useBy.y1, 1);
        var useGlyphs = placeSplit('USE BY', useByValue, textX0, textX1, useY);
        if (!useGlyphs) {
            return fail('Use By date does not fit the label width.', dpi, frame.width, frame.height);
        }
        useGlyphs.forEach(function (g, idx) {
            g.section = idx === 0 ? 'useByLabel' : 'useByValue';
            texts.push(g);
        });

        var orderBand = null;
        if (bands.order) {
            var orderY = centerTextY(bands.order.y0, bands.order.y1, 1);
            var orderGlyphs = placeSplit('Order No.', orderValue, textX0, textX1, orderY);
            if (!orderGlyphs) {
                return fail('Order number does not fit the label width without truncation.', dpi, frame.width, frame.height);
            }
            orderGlyphs.forEach(function (g, idx) {
                g.section = idx === 0 ? 'orderLabel' : 'orderValue';
                texts.push(g);
            });
            orderBand = {
                y0: bands.order.y0,
                y1: bands.order.y1,
                label: 'Order No.',
                value: orderValue,
            };
        }

        var lastKey = orderBand ? 'order' : 'useBy';
        if (bands[lastKey].y1 !== frame.y1) {
            return fail('Label sections did not fill the printable height.', dpi, frame.width, frame.height);
        }

        texts.forEach(function (g) {
            if (g.y < frame.y0 || g.y + g.h > frame.y1 || g.x < frame.x0 || g.x + g.w > frame.x1) {
                g.overflow = true;
            }
        });

        return {
            error: null,
            dpi: dpi,
            width: frame.width,
            height: frame.height,
            labelMm: LABEL_MM,
            x0: frame.x0,
            y0: frame.y0,
            x1: frame.x1,
            y1: frame.y1,
            innerW: frame.innerW,
            innerH: frame.innerH,
            printhead: frame.printhead,
            midX: midX,
            header: {
                y0: bands.header.y0,
                y1: bands.header.y1,
                copy: headerCopy,
                lines: headerLines,
                line1Font: VERIFIED_FONT,
                line2Font: VERIFIED_FONT,
            },
            product: {
                y0: bands.product.y0,
                y1: bands.product.y1,
                font: VERIFIED_FONT,
                fontH: NOMINAL_FONT_H,
                fontAdv: GLYPH_ADVANCE,
                lines: productFit.lines,
            },
            metrics: {
                y0: bands.metrics.y0,
                y1: bands.metrics.y1,
                midX: midX,
                netLabel: 'NET WEIGHT',
                netLabelLines: netLabelFit.lines,
                netValue: netValue,
                netValueLines: netValueFit.lines,
                mrpLabel: 'MRP (Incl. taxes)',
                mrpLabelLines: mrpLabelFit.lines,
                mrpValue: mrpValue,
                mrpValueLines: mrpValueFit.lines,
            },
            packed: {
                y0: bands.packed.y0,
                y1: bands.packed.y1,
                label: 'Packed On',
                value: packedValue,
            },
            useBy: {
                y0: bands.useBy.y0,
                y1: bands.useBy.y1,
                label: 'USE BY',
                value: useByValue,
                inverted: CPCL_USE_INVERSE_BANDS,
            },
            order: orderBand,
            showOrderNumber: opts.showOrderNumber,
            showCustomerName: opts.showCustomerName,
            productNameSource: productName,
            glyphs: texts,
            rules: rules,
            glyphH: glyphH,
            cpclCompatibility: {
                inverseBands: CPCL_USE_INVERSE_BANDS,
                icons: CPCL_USE_ICONS,
                font: VERIFIED_FONT,
                glyphAdvance: GLYPH_ADVANCE,
                glyphHeight: glyphH,
                mrpAscii: true,
                printerSafe: !CPCL_USE_INVERSE_BANDS && !CPCL_USE_ICONS,
                note: CPCL_USE_INVERSE_BANDS
                    ? 'Inverse bands enabled — confirm on the Seznik printer.'
                    : 'Printer-safe layout: font 1, black text, white background, LINE borders. Inverse and icons are off until hardware verification.',
            },
        };
    }

    function pushLine(L, x1, y1, x2, y2, w) {
        L.push('LINE ' + x1 + ' ' + y1 + ' ' + x2 + ' ' + y2 + ' ' + w);
    }

    /**
     * Horizontal inverse bar. Not used while CPCL_USE_INVERSE_BANDS is false.
     * y-end equals y-start; thickness is the band height. A diagonal
     * (y0 to y1) is what painted the thick black slashes.
     */
    function horizontalInverseCommand(x0, y0, x1, y1) {
        var h = Math.max(1, y1 - y0);
        return 'INVERSE-LINE ' + x0 + ' ' + y0 + ' ' + x1 + ' ' + y0 + ' ' + h;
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
        (plan.rules || []).forEach(function (rule) {
            pushLine(L, rule.x1, rule.y1, rule.x2, rule.y2, rule.w);
        });
        (plan.glyphs || []).forEach(function (g) {
            L.push('T ' + VERIFIED_FONT + ' 0 ' + g.x + ' ' + g.y + ' ' + g.text);
        });
        if (CPCL_USE_INVERSE_BANDS) {
            L.push(horizontalInverseCommand(plan.x0, plan.header.y0, plan.x1, plan.header.y1));
            L.push(horizontalInverseCommand(plan.x0, plan.useBy.y0, plan.x1, plan.useBy.y1));
        }
        L.push('FORM');
        L.push('PRINT');
        return L;
    }

    function buildCpcl(label, opts) {
        var plan = buildLabelPlan(label, opts);
        return buildCpclLines(plan).join('\r\n') + '\r\n';
    }

    function buildDiagnosticCpcl(dpi) {
        dpi = dpi || 203;
        var frame = frameFor(dpi);
        var width = frame.width;
        var height = frame.height;
        var x0 = frame.x0;
        var y0 = frame.y0;
        var x1 = frame.x1;
        var y1 = frame.y1;
        var L = [];
        L.push('! 0 ' + dpi + ' ' + dpi + ' ' + height + ' 1');
        L.push('PAGE-WIDTH ' + width);
        L.push('LEFT');
        pushLine(L, x0, y0, x1, y0, BORDER_W);
        pushLine(L, x0, y1, x1, y1, BORDER_W);
        pushLine(L, x0, y0, x0, y1, BORDER_W);
        pushLine(L, x1, y0, x1, y1, BORDER_W);
        var sample = 'F1 0123456789';
        var sampleX = 16;
        var sampleY = 16;
        L.push('T 1 0 ' + sampleX + ' ' + sampleY + ' ' + sample);
        var tick;
        for (tick = 0; tick <= sample.length; tick++) {
            var tx = sampleX + tick * GLYPH_ADVANCE;
            pushLine(L, tx, 34, tx, 44, 1);
        }
        L.push('T 1 0 16 50 ADV12 DOTS');
        var cx = Math.floor((x0 + x1) / 2);
        var cy = Math.floor((y0 + y1) / 2);
        pushLine(L, cx - 24, cy, cx + 24, cy, 1);
        pushLine(L, cx, cy - 16, cx, cy + 16, 1);
        L.push('T 1 0 16 96 HEAD ' + frame.printhead);
        L.push('T 0 0 16 150 F0');
        L.push('T 2 0 80 150 F2');
        L.push('T 1 0 250 150 F1');
        L.push('T 1 0 16 188 BOX ' + x0 + ' ' + y0 + ' ' + x1 + ' ' + y1);
        L.push('FORM');
        L.push('PRINT');
        return L.join('\r\n') + '\r\n';
    }

    function buildTestCpcl(dpi) {
        return buildDiagnosticCpcl(dpi || 203);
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
            width: plan.width,
            height: plan.height,
            showOrderNumber: plan.showOrderNumber,
            showCustomerName: plan.showCustomerName,
            header: plan.header,
            product: plan.product,
            metrics: plan.metrics,
            packed: plan.packed,
            useBy: plan.useBy,
            order: plan.order,
            y0: plan.y0,
            y1: plan.y1,
            glyphH: plan.glyphH,
            warnings: warnings,
            cpclCompatibility: plan.cpclCompatibility,
            productNameSource: plan.productNameSource,
        };
    }

    function escapeHtml(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function bandPercent(band, model, includeTrailingRule) {
        var span = model.y1 - model.y0;
        if (!span) return 0;
        var h = band.y1 - band.y0 + (includeTrailingRule ? LINE_W : 0);
        return (h / span) * 100;
    }

    function linesHtml(lines, cls) {
        return (lines || []).map(function (ln) {
            return '<span class="at-label-v2__line ' + cls + '">' + escapeHtml(ln) + '</span>';
        }).join('');
    }

    function renderPreviewHtml(label, opts) {
        var model = buildPreviewModel(label, opts);
        if (model.error) {
            return '<p class="at-label-preview__error">' + escapeHtml(model.error) + '</p>';
        }
        var compat = model.cpclCompatibility || {};
        var klass = 'at-label-preview__card at-label-v2';
        klass += compat.printerSafe ? ' is-printer-safe' : ' is-inverse';
        var fontCqh = (model.glyphH / model.height) * 100;
        var style = 'font-size:' + fontCqh.toFixed(3) + 'cqh';
        var headerPct = bandPercent(model.header, model, true).toFixed(3);
        var productPct = bandPercent(model.product, model, true).toFixed(3);
        var metricsPct = bandPercent(model.metrics, model, true).toFixed(3);
        var packedPct = bandPercent(model.packed, model, true).toFixed(3);
        var usePct = bandPercent(model.useBy, model, !!model.order).toFixed(3);
        var html = '<article class="' + klass + '" style="' + style + '">'
            + '<header class="at-label-v2__header" style="height:' + headerPct + '%">'
            + '<p class="at-label-v2__header-tag">' + linesHtml([model.header.lines[0]], 'is-tag') + '</p>'
            + '<p class="at-label-v2__header-main is-emphasis">'
            + linesHtml(model.header.lines.slice(1), 'is-name')
            + '</p></header>'
            + '<div class="at-label-v2__product" style="height:' + productPct + '%">'
            + linesHtml(model.product.lines, 'is-product')
            + '</div>'
            + '<div class="at-label-v2__metrics" style="height:' + metricsPct + '%">'
            + '<div class="at-label-v2__metric-box">'
            + '<span class="at-label-v2__metric-label">' + linesHtml(model.metrics.netLabelLines, 'is-meta') + '</span>'
            + '<span class="at-label-v2__metric-value">' + linesHtml(model.metrics.netValueLines, 'is-value') + '</span>'
            + '</div>'
            + '<div class="at-label-v2__metric-box">'
            + '<span class="at-label-v2__metric-label">' + linesHtml(model.metrics.mrpLabelLines, 'is-meta') + '</span>'
            + '<span class="at-label-v2__metric-value">' + linesHtml(model.metrics.mrpValueLines, 'is-value') + '</span>'
            + '</div></div>'
            + '<div class="at-label-v2__packed" style="height:' + packedPct + '%">'
            + '<span class="at-label-v2__date-label">' + escapeHtml(model.packed.label) + '</span>'
            + '<span class="at-label-v2__date-value">' + escapeHtml(model.packed.value) + '</span>'
            + '</div>'
            + '<div class="at-label-v2__useby" style="height:' + usePct + '%">'
            + '<span class="at-label-v2__date-label">' + escapeHtml(model.useBy.label) + '</span>'
            + '<span class="at-label-v2__date-value">' + escapeHtml(model.useBy.value) + '</span>'
            + '</div>';
        if (model.order) {
            var orderPct = bandPercent(model.order, model, false).toFixed(3);
            html += '<div class="at-label-v2__order" style="height:' + orderPct + '%">'
                + '<span class="at-label-v2__order-label">' + escapeHtml(model.order.label) + '</span>'
                + '<span class="at-label-v2__order-value">' + escapeHtml(model.order.value) + '</span>'
                + '</div>';
        }
        html += '</article>';
        return html;
    }

    function formatPlanSummary(label, opts) {
        var plan = buildLabelPlan(label, opts);
        if (plan.error) return 'PLAN ERROR: ' + plan.error;
        var lines = [
            'Printer-safe layout @ ' + plan.dpi + ' dpi page ' + plan.width + 'x' + plan.height
                + ' frame (' + plan.x0 + ',' + plan.y0 + ')-(' + plan.x1 + ',' + plan.y1 + ')'
                + ' head ' + plan.printhead,
            'Header ' + plan.header.y0 + '-' + plan.header.y1
                + ' product ' + plan.product.y0 + '-' + plan.product.y1
                + ' metrics ' + plan.metrics.y0 + '-' + plan.metrics.y1,
        ];
        plan.product.lines.forEach(function (ln, i) {
            lines.push('  Product[' + i + ']: ' + ln);
        });
        return lines.join('\n');
    }

    function rectsOverlap(a, b) {
        return a.x < b.x + b.w && b.x < a.x + a.w && a.y < b.y + b.h && b.y < a.y + a.h;
    }

    function assertLayoutFits(label, opts) {
        var plan = buildLabelPlan(label, opts);
        if (plan.error) {
            return { ok: false, error: plan.error, violations: [plan.error] };
        }
        var violations = [];
        if (!textPreserved(plan.productNameSource, plan.product.lines)) {
            violations.push('Product: layout lines omit characters from the source name');
        }
        if (plan.x1 > plan.printhead - 2) {
            violations.push('Right border x=' + plan.x1 + ' is past the printhead ' + plan.printhead);
        }
        if (plan.x0 < 4 || plan.y0 < 4) {
            violations.push('Safe margin is missing');
        }
        var last = plan.order || plan.useBy;
        if (!last || last.y1 !== plan.y1) {
            violations.push('Sections leave a gap above the bottom border');
        }
        var bands = [plan.header, plan.product, plan.metrics, plan.packed, plan.useBy];
        if (plan.order) bands.push(plan.order);
        var bi;
        for (bi = 0; bi < bands.length; bi++) {
            if (bands[bi].y1 <= bands[bi].y0) {
                violations.push('Empty section');
            }
            if (bi > 0 && bands[bi].y0 < bands[bi - 1].y1) {
                violations.push('Sections overlap');
            }
        }
        (plan.glyphs || []).forEach(function (g) {
            if (g.font !== VERIFIED_FONT) {
                violations.push('Unexpected font ' + g.font);
            }
            if (g.overflow || g.x < plan.x0 || g.x + g.w > plan.x1 || g.y < plan.y0 || g.y + g.h > plan.y1) {
                violations.push('Glyph outside frame: "' + g.text + '"');
            }
            if (/\u2026|\.\.\./.test(g.text)) {
                violations.push('Ellipsis in "' + g.text + '"');
            }
        });
        var i;
        var j;
        for (i = 0; i < plan.glyphs.length; i++) {
            for (j = i + 1; j < plan.glyphs.length; j++) {
                if (rectsOverlap(plan.glyphs[i], plan.glyphs[j])) {
                    violations.push('Overlap "' + plan.glyphs[i].text + '" / "' + plan.glyphs[j].text + '"');
                }
            }
        }
        (plan.rules || []).forEach(function (rule) {
            if (rule.x1 !== rule.x2 && rule.y1 !== rule.y2) {
                violations.push('Diagonal rule');
            }
            if (rule.x1 < plan.x0 || rule.x2 > plan.x1 || rule.y1 < plan.y0 || rule.y2 > plan.y1) {
                violations.push('Rule outside frame');
            }
        });
        if (plan.product.lines.length === 1) {
            var productShare = (plan.product.y1 - plan.product.y0) / plan.innerH;
            if (productShare > 0.28) {
                violations.push('One-line product section is too tall (' + productShare.toFixed(2) + ')');
            }
        }
        var cpcl = '';
        try {
            cpcl = buildCpclLines(plan).join('\n');
        } catch (err) {
            violations.push(err.message);
        }
        if (/INVERSE-LINE/.test(cpcl) && !CPCL_USE_INVERSE_BANDS) {
            violations.push('INVERSE-LINE emitted while disabled');
        }
        if (/^T (?!1 0)/m.test(cpcl)) {
            violations.push('Production CPCL uses a font other than T 1 0');
        }
        var borderCount = 0;
        cpcl.split('\n').forEach(function (line) {
            if (line.indexOf('LINE ' + plan.x0 + ' ' + plan.y0 + ' ' + plan.x1 + ' ' + plan.y0) === 0) borderCount += 1;
            if (line.indexOf('LINE ' + plan.x0 + ' ' + plan.y1 + ' ' + plan.x1 + ' ' + plan.y1) === 0) borderCount += 1;
            if (line.indexOf('LINE ' + plan.x0 + ' ' + plan.y0 + ' ' + plan.x0 + ' ' + plan.y1) === 0) borderCount += 1;
            if (line.indexOf('LINE ' + plan.x1 + ' ' + plan.y0 + ' ' + plan.x1 + ' ' + plan.y1) === 0) borderCount += 1;
            if (/^LINE /.test(line)) {
                var parts = line.split(' ');
                if (parts.length >= 5 && parts[1] !== parts[3] && parts[2] !== parts[4]) {
                    violations.push('Diagonal LINE ' + line);
                }
            }
        });
        if (borderCount < 4) {
            violations.push('Outer border is incomplete (' + borderCount + ')');
        }
        return { ok: violations.length === 0, violations: violations, plan: plan, cpcl: cpcl };
    }

    global.AtLabelCpcl = {
        LABEL_MM: LABEL_MM,
        FONT_METRICS: FONT_METRICS,
        mmToDots: mmToDots,
        asciiSafe: asciiSafe,
        resolvePublicOrderNumber: resolvePublicOrderNumber,
        textWidthDots: measureLineWidthDots,
        measureLineWidthDots: measureLineWidthDots,
        PRODUCT_GLYPH_ADVANCE_DOTS: GLYPH_ADVANCE,
        PRINTHEAD_DOTS: PRINTHEAD_DOTS_203,
        lineAdvanceDots: lineAdvanceDots,
        glyphExtentDots: glyphExtentDots,
        buildLabelPlan: buildLabelPlan,
        buildPreviewModel: buildPreviewModel,
        renderPreviewHtml: renderPreviewHtml,
        formatPlanSummary: formatPlanSummary,
        assertLayoutFits: assertLayoutFits,
        buildCpcl: buildCpcl,
        buildCpclLines: buildCpclLines,
        buildTestCpcl: buildTestCpcl,
        buildDiagnosticCpcl: buildDiagnosticCpcl,
        horizontalInverseCommand: horizontalInverseCommand,
        encodeCpcl: encodeCpcl,
        formatMrpForLabel: formatMrpForLabel,
        CPCL_USE_INVERSE_BANDS: CPCL_USE_INVERSE_BANDS,
        CPCL_USE_ICONS: CPCL_USE_ICONS,
    };
})(typeof window !== 'undefined' ? window : globalThis);
