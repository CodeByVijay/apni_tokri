/* Admin subscription plan form: live preview and save guard.
   Does not write back into inputs when another field changes. */
(function () {
  'use strict';

  var NAME_PLACEHOLDER = 'e.g. Weekly Fresh Plan';
  var WEEKDAY_NAMES = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
  var FREQ_HELP = {
    daily: 'One delivery per calendar day until all deliveries are used (must fit in plan validity).',
    alternate: 'Every 2 days from the start date; custom interval is ignored.',
    weekdays: 'Only on ticked weekdays; if none ticked, Monday–Saturday.',
    custom_interval: 'Every N days from the interval field (1 = daily, 2 = alternate).'
  };
  var UNUSED_HELP = {
    expire: 'Customers are told unused allowance expires that day.',
    carry_forward: 'Customers are told allowance carries forward within rules (rupees do not stack).'
  };

  function q(id) { return document.getElementById(id); }

  function readRaw(id) {
    var el = q(id);
    return el ? String(el.value).trim() : '';
  }

  function readNumber(id) {
    var raw = readRaw(id).replace(/,/g, '');
    if (raw === '') { return null; }
    var n = parseFloat(raw);
    return isFinite(n) ? n : null;
  }

  function frequencyType() {
    var sel = q('sp-frequency');
    return sel && sel.value ? sel.value : 'daily';
  }

  function selectedWeekdays() {
    var out = [];
    document.querySelectorAll('[data-sp-weekday]:checked').forEach(function (cb) {
      var n = parseInt(cb.value, 10);
      if (n >= 1 && n <= 7) { out.push(n); }
    });
    return out;
  }

  function formatInr(amount, forceDecimals) {
    var n = Math.round(Number(amount) * 100) / 100;
    if (!isFinite(n)) { return '—'; }
    var digits = (forceDecimals || Math.abs(n - Math.round(n)) >= 0.001) ? 2 : 0;
    var body;
    try {
      body = n.toLocaleString('en-IN', { minimumFractionDigits: digits, maximumFractionDigits: digits });
    } catch (e) {
      body = digits ? n.toFixed(2) : String(Math.round(n));
    }
    return '₹' + body;
  }

  function formatPct(compareAt, price) {
    if (!(compareAt > 0) || !(compareAt > price)) { return null; }
    var pct = ((compareAt - price) / compareAt) * 100;
    return (Math.round(pct * 10) / 10).toFixed(1) + '%';
  }

  var compareAtInvalid = false;

  /** Customer-visible compare-at (matches server SubscriptionPlanCompareAt). */
  function displayCompareAt(price, compareAt) {
    if (price === null || compareAt === null || !isFinite(compareAt) || !isFinite(price)) {
      return null;
    }
    if (compareAt <= price) {
      return null;
    }
    return compareAt;
  }

  function validateCompareAt() {
    var price = readNumber('sp-price');
    var compareRaw = readRaw('sp-compare');
    var compareAt = compareRaw === '' ? null : readNumber('sp-compare');
    var alertEl = q('sp-compare-alert');
    var alertText = q('sp-compare-alert-text');
    var compareInp = q('sp-compare');
    compareAtInvalid = false;
    if (compareRaw !== '' && compareAt !== null && price !== null && compareAt <= price) {
      compareAtInvalid = true;
      if (alertEl) { alertEl.hidden = false; }
      if (alertText) {
        alertText.textContent = 'Original price must be higher than the subscription price (' + formatInr(price) + '), or remove it.';
      }
      if (compareInp) {
        compareInp.setAttribute('aria-invalid', 'true');
        compareInp.classList.add('at-input--invalid');
      }
    } else if (compareRaw !== '' && compareAt === null) {
      compareAtInvalid = true;
      if (alertEl) { alertEl.hidden = false; }
      if (alertText) { alertText.textContent = 'Enter a valid original price or remove it.'; }
      if (compareInp) {
        compareInp.setAttribute('aria-invalid', 'true');
        compareInp.classList.add('at-input--invalid');
      }
    } else {
      if (alertEl) { alertEl.hidden = true; }
      if (compareInp) {
        compareInp.removeAttribute('aria-invalid');
        compareInp.classList.remove('at-input--invalid');
      }
    }
    return !compareAtInvalid;
  }

  function pad(n) { return n < 10 ? '0' + n : String(n); }

  function parseYmd(ymd) {
    var p = String(ymd).split('-');
    return Date.UTC(Number(p[0]), Number(p[1]) - 1, Number(p[2]));
  }

  function formatYmd(utc) {
    var d = new Date(utc);
    return d.getUTCFullYear() + '-' + pad(d.getUTCMonth() + 1) + '-' + pad(d.getUTCDate());
  }

  function addDays(ymd, n) {
    return formatYmd(parseYmd(ymd) + n * 86400000);
  }

  function isoDow(ymd) {
    var js = new Date(parseYmd(ymd)).getUTCDay();
    return js === 0 ? 7 : js;
  }

  function tomorrowKolkata() {
    var fmt = new Intl.DateTimeFormat('en-CA', {
      timeZone: 'Asia/Kolkata',
      year: 'numeric',
      month: '2-digit',
      day: '2-digit'
    });
    var today = fmt.format(new Date());
    return addDays(today, 1);
  }

  function prettyDate(ymd) {
    try {
      return new Intl.DateTimeFormat('en-IN', {
        timeZone: 'Asia/Kolkata',
        weekday: 'short',
        day: 'numeric',
        month: 'short'
      }).format(new Date(ymd + 'T00:00:00+05:30'));
    } catch (e) {
      return ymd;
    }
  }

  function deliveryDates(startYmd, calendarDays, deliveryCount, freq, intervalDays, weekdays) {
    if (calendarDays === null || deliveryCount === null || calendarDays < 1 || deliveryCount < 1) {
      return { ok: false, dates: [], maxCandidates: 0, reason: 'Plan validity and total deliveries must each be at least 1.' };
    }
    var end = addDays(startYmd, calendarDays - 1);
    var cursor = startYmd;
    var candidates = [];
    if (freq === 'daily') {
      while (cursor <= end) {
        candidates.push(cursor);
        cursor = addDays(cursor, 1);
      }
    } else if (freq === 'alternate') {
      while (cursor <= end) {
        candidates.push(cursor);
        cursor = addDays(cursor, 2);
      }
    } else if (freq === 'weekdays') {
      var allowed = weekdays.length ? weekdays.slice() : [1, 2, 3, 4, 5, 6];
      while (cursor <= end) {
        if (allowed.indexOf(isoDow(cursor)) !== -1) { candidates.push(cursor); }
        cursor = addDays(cursor, 1);
      }
    } else if (freq === 'custom_interval') {
      var step = Math.max(1, intervalDays || 1);
      while (cursor <= end) {
        candidates.push(cursor);
        cursor = addDays(cursor, step);
      }
    } else {
      return { ok: false, dates: [], maxCandidates: 0, reason: 'Choose a delivery frequency.' };
    }
    if (candidates.length < deliveryCount) {
      return {
        ok: false,
        dates: candidates,
        maxCandidates: candidates.length,
        reason: 'This frequency can fit about ' + candidates.length + ' deliveries in ' + calendarDays + ' days, but the plan asks for ' + deliveryCount + '.'
      };
    }
    return { ok: true, dates: candidates.slice(0, deliveryCount), maxCandidates: candidates.length, reason: '' };
  }

  function frequencyPhrase(freq, intervalDays, weekdays, deliveryCount) {
    var n = deliveryCount === null ? '—' : String(deliveryCount);
    if (freq === 'alternate') {
      return n + ' deliveries, every alternate day';
    }
    if (freq === 'weekdays') {
      var picked = (weekdays.length ? weekdays : [1, 2, 3, 4, 5, 6]).slice().sort(function (a, b) { return a - b; });
      var names = picked.map(function (d) { return WEEKDAY_NAMES[d - 1] || ''; }).filter(Boolean);
      return n + ' deliveries on ' + (names.join(', ') || 'selected weekdays');
    }
    if (freq === 'custom_interval') {
      var step = Math.max(1, intervalDays || 1);
      if (step === 1) { return n + ' deliveries, every day'; }
      if (step === 2) { return n + ' deliveries, every alternate day'; }
      return n + ' deliveries, every ' + step + ' days';
    }
    return n + ' daily deliveries';
  }

  function syncFrequencyUi() {
    var freq = frequencyType();
    var intervalWrap = q('sp-interval-wrap');
    var weekdaysWrap = q('sp-weekdays-wrap');
    if (weekdaysWrap) { weekdaysWrap.hidden = freq !== 'weekdays'; }
    if (intervalWrap) { intervalWrap.hidden = freq !== 'custom_interval'; }
  }

  function collectWarnings(state, schedule) {
    var warnings = [];
    if (schedule && schedule.reason) { warnings.push(schedule.reason); }
    if (state.compareAt !== null && state.price !== null && state.compareAt > 0 && state.compareAt < state.price) {
      warnings.push('The original price is lower than the subscription price, so customers will not see a crossed-out price.');
    }
    if (state.price === 0) {
      warnings.push('The subscription price is ₹0. Customers still go through prepaid checkout. Confirm this is what you want.');
    }
    if (state.allowance !== null && state.price !== null && state.deliveryCount !== null
      && state.allowance > 0 && state.price > 0 && state.deliveryCount > 0
      && state.allowance * state.deliveryCount > state.price * 3) {
      warnings.push('The potential shopping allowance is much higher than the subscription price. Customers are not promised that full value.');
    }
    return warnings;
  }

  function setText(selector, text) {
    var el = document.querySelector(selector);
    if (el) { el.textContent = text; }
  }

  function fillBullets(items) {
    var ul = document.querySelector('[data-sp-preview-bullets]');
    if (!ul) { return; }
    ul.replaceChildren();
    items.forEach(function (text) {
      var li = document.createElement('li');
      var mark = document.createElement('span');
      mark.className = 'at-sub-plan-bullet-mark';
      mark.setAttribute('aria-hidden', 'true');
      mark.textContent = '✓';
      var label = document.createElement('span');
      label.textContent = text;
      li.appendChild(mark);
      li.appendChild(label);
      ul.appendChild(li);
    });
  }

  function fillSchedule(schedule) {
    var ul = q('sp-schedule-list');
    var note = q('sp-schedule-note');
    if (!ul) { return; }
    ul.replaceChildren();
    var dates = schedule.dates || [];
    var shown = dates.slice(0, 14);
    shown.forEach(function (ymd, i) {
      var li = document.createElement('li');
      var label = document.createElement('span');
      label.textContent = 'Day ' + (i + 1) + ' — Delivery';
      var when = document.createElement('span');
      when.className = 'at-muted';
      when.textContent = prettyDate(ymd);
      li.appendChild(label);
      li.appendChild(when);
      ul.appendChild(li);
    });
    if (note) {
      var extra = '';
      if (dates.length > shown.length) {
        extra = ' Showing the first ' + shown.length + ' of ' + dates.length + ' sample deliveries.';
      }
      if (!schedule.ok && dates.length) {
        extra += ' These are the dates that fit. The rest do not fit in the plan validity.';
      }
      note.textContent = 'Sample starts tomorrow, India time, using the same date rules as the server.' + extra;
    }
  }

  function showWarnings(warnings) {
    var root = q('sp-config-warnings');
    if (!root) { return; }
    root.replaceChildren();
    if (!warnings.length) {
      root.hidden = true;
      return;
    }
    root.hidden = false;
    warnings.forEach(function (msg) {
      var p = document.createElement('p');
      p.className = 'text-sm';
      p.textContent = msg;
      root.appendChild(p);
    });
  }

  function updatePreview() {
    syncFrequencyUi();
    syncDeliveryUi();
    var name = readRaw('sp-name');
    var desc = readRaw('sp-description');
    var calendarDays = readNumber('sp-calendar');
    var deliveryCount = readNumber('sp-delivery-count');
    var price = readNumber('sp-price');
    var compareRaw = readRaw('sp-compare');
    var compareAt = compareRaw === '' ? null : readNumber('sp-compare');
    var allowance = readNumber('sp-allowance');
    var maxLines = readNumber('sp-max-lines');
    var freq = frequencyType();
    var intervalDays = readNumber('sp-interval');
    var weekdays = selectedWeekdays();
    var published = q('sp-active') ? q('sp-active').checked : false;

    var state = {
      calendarDays: calendarDays,
      deliveryCount: deliveryCount,
      price: price,
      compareAt: compareAt,
      allowance: allowance
    };
    var schedule = deliveryDates(
      tomorrowKolkata(),
      calendarDays,
      deliveryCount,
      freq,
      intervalDays === null ? 1 : intervalDays,
      weekdays
    );

    var elName = document.querySelector('[data-sp-preview-name]');
    if (elName) {
      elName.textContent = name !== '' ? name : NAME_PLACEHOLDER;
      elName.classList.toggle('is-placeholder', name === '');
    }
    var elDesc = document.querySelector('[data-sp-preview-desc]');
    if (elDesc) {
      elDesc.textContent = desc;
      elDesc.hidden = desc === '';
    }
    var displayCmp = displayCompareAt(price, compareAt);
    setText('[data-sp-preview-price]', price === null ? '—' : formatInr(price));
    var cmpEl = document.querySelector('[data-sp-preview-compare]');
    if (cmpEl) {
      if (displayCmp !== null) {
        cmpEl.textContent = formatInr(displayCmp);
        cmpEl.hidden = false;
      } else {
        cmpEl.hidden = true;
        cmpEl.textContent = '';
      }
    }
    var saveElPreview = document.querySelector('[data-sp-preview-savings]');
    if (saveElPreview) {
      if (displayCmp !== null && price !== null) {
        var saveAmt = displayCmp - price;
        var pctStr = formatPct(displayCmp, price);
        saveElPreview.textContent = 'Save ' + formatInr(saveAmt) + (pctStr ? ' (' + pctStr + ')' : '');
        saveElPreview.hidden = false;
      } else {
        saveElPreview.hidden = true;
        saveElPreview.textContent = '';
      }
    }

    var status = document.querySelector('[data-sp-preview-status]');
    if (status) {
      status.textContent = published ? 'Published on the website' : 'Draft — not on the website';
      status.classList.toggle('is-live', published);
    }

    var validityText = (calendarDays === null ? '—' : String(calendarDays)) + ' days validity';
    var allowanceText = (allowance === null ? '—' : formatInr(allowance)) + ' daily shopping allowance';
    var linesText = 'Up to ' + (maxLines === null ? '—' : String(maxLines)) + ' product selections per day';
    fillBullets([
      validityText,
      frequencyPhrase(freq, intervalDays === null ? 1 : intervalDays, weekdays, deliveryCount),
      allowanceText,
      linesText
    ]);

    setText('[data-sp-summary-price]', price === null ? '—' : formatInr(price));
    setText('[data-sp-summary-deliveries]', deliveryCount === null ? '—' : String(deliveryCount));
    setText('[data-sp-summary-allowance-daily]', allowance === null ? '—' : formatInr(allowance));
    var totalAllowance = (allowance !== null && deliveryCount !== null) ? allowance * deliveryCount : null;
    setText('[data-sp-summary-allowance-total]', totalAllowance === null ? '—' : formatInr(totalAllowance));
    var perDelivery = (price !== null && deliveryCount) ? price / deliveryCount : null;
    setText('[data-sp-summary-per-delivery]', perDelivery === null ? '—' : formatInr(perDelivery, true));

    var saveEl = document.querySelector('[data-sp-summary-compare-save]');
    var pctEl = document.querySelector('[data-sp-summary-compare-pct]');
    if (displayCmp !== null && price !== null) {
      if (saveEl) { saveEl.textContent = formatInr(displayCmp - price); }
      if (pctEl) { pctEl.textContent = formatPct(displayCmp, price) || '—'; }
    } else if (compareAt === null || compareRaw === '') {
      if (saveEl) { saveEl.textContent = 'Not set'; }
      if (pctEl) { pctEl.textContent = 'Not set'; }
    } else {
      if (saveEl) { saveEl.textContent = 'Not shown'; }
      if (pctEl) { pctEl.textContent = 'Not shown'; }
    }

    fillSchedule(schedule);
    showWarnings(collectWarnings(state, schedule.ok ? { reason: '' } : schedule));
    updateOptionHelps();
    validateCompareAt();
  }

  function updateOptionHelps() {
    var freq = frequencyType();
    var freqEl = q('sp-frequency-selected');
    if (freqEl && FREQ_HELP[freq]) { freqEl.textContent = FREQ_HELP[freq]; }
    var unusedEl = q('sp-unused');
    var unusedKey = unusedEl && unusedEl.value ? unusedEl.value : 'expire';
    var uSel = q('sp-unused-selected');
    if (uSel && UNUSED_HELP[unusedKey]) { uSel.textContent = UNUSED_HELP[unusedKey]; }
  }

  function bindSubmit() {
    var form = q('at-sub-plan-form');
    if (!form) { return; }
    var buttons = document.querySelectorAll('[data-sp-save-btn]');
    if (!buttons.length) { return; }
    form.addEventListener('submit', function (ev) {
      if (!validateCompareAt()) {
        ev.preventDefault();
        var cmp = q('sp-compare');
        if (cmp && cmp.focus) { cmp.focus(); }
        return;
      }
      var busy = false;
      buttons.forEach(function (btn) {
        if (btn.classList.contains('is-loading')) { busy = true; }
      });
      if (busy) {
        ev.preventDefault();
        return;
      }
      buttons.forEach(function (btn) {
        btn.classList.add('is-loading');
        btn.setAttribute('aria-busy', 'true');
        btn.disabled = true;
        var label = btn.querySelector('[data-sp-save-label]');
        if (label) { label.textContent = 'Saving…'; }
      });
    });
    window.addEventListener('pageshow', function (e) {
      if (!e.persisted) { return; }
      buttons.forEach(function (btn) {
        var defaultLabel = btn.getAttribute('data-sp-save-default') || 'Save changes';
        btn.classList.remove('is-loading');
        btn.removeAttribute('aria-busy');
        btn.disabled = false;
        var label = btn.querySelector('[data-sp-save-label]');
        if (label) { label.textContent = defaultLabel; }
      });
    });
  }

  var MODE_INCLUDED = 'included_in_plan';
  var MODE_UPFRONT = 'collected_upfront';
  var MODE_DEDUCT = 'deduct_from_allowance';
  var CHARGE_FIXED = 'fixed_per_delivery';
  var CHARGE_ZONE = 'zone_deterministic';
  var smartFetchTimer = null;
  var smartFetchSeq = 0;
  var lastSmartSummary = null;

  var MODE_HELP = {
    included_in_plan: 'Customers pay no extra delivery fee.',
    collected_upfront: 'Collect all delivery fees when the customer subscribes.',
    deduct_from_allowance: 'Delivery fees reduce the daily shopping allowance.'
  };

  function deliveryMode() {
    var el = q('sp-delivery-mode');
    return el && el.value ? el.value : MODE_INCLUDED;
  }

  function deliveryMethod() {
    var el = q('sp-delivery-method');
    return el && el.value ? el.value : CHARGE_FIXED;
  }

  function csrfToken() {
    var inp = document.querySelector('#at-sub-plan-form input[name="_csrf_token"]');
    return inp ? String(inp.value || '') : '';
  }

  function syncDeliveryUi() {
    var mode = deliveryMode();
    var method = deliveryMethod();
    var showMethod = mode !== MODE_INCLUDED;
    var showFixed = showMethod && method === CHARGE_FIXED;
    var showZone = showMethod && method === CHARGE_ZONE;
  var showDeduct = mode === MODE_DEDUCT;
    document.querySelectorAll('[data-sp-delivery-group="method"]').forEach(function (el) {
      el.hidden = !showMethod;
    });
    document.querySelectorAll('[data-sp-delivery-group="fixed"]').forEach(function (el) {
      el.hidden = !showFixed;
    });
    document.querySelectorAll('[data-sp-delivery-group="zone-note"]').forEach(function (el) {
      el.hidden = !showZone;
    });
    document.querySelectorAll('[data-sp-delivery-group="deduct"]').forEach(function (el) {
      el.hidden = !showDeduct;
    });
    var help = document.querySelector('[data-sp-mode-help]');
    if (help) {
      var text = MODE_HELP[mode] || '';
      help.textContent = text;
      help.hidden = text === '';
    }
  }

  function formatPctVal(n) {
    if (n === null || n === undefined || !isFinite(Number(n))) { return '—'; }
    return (Math.round(Number(n) * 100) / 100).toFixed(2) + '%';
  }

  function setFin(key, value, isPct) {
    var el = document.querySelector('[data-sp-fin="' + key + '"]');
    if (!el) { return; }
    if (value === null || value === undefined || !isFinite(Number(value))) {
      el.textContent = '—';
      return;
    }
    el.textContent = isPct ? formatPctVal(value) : formatInr(value, true);
  }

  function setFinHero(key, value, isPct) {
    var el = document.querySelector('[data-sp-fin-hero="' + key + '"]');
    if (!el) { return; }
    if (value === null || value === undefined || !isFinite(Number(value))) {
      el.textContent = '—';
      el.classList.remove('is-loss', 'is-profit', 'is-warn');
      return;
    }
    el.textContent = isPct ? formatPctVal(value) : formatInr(value, true);
    el.classList.remove('is-loss', 'is-profit', 'is-warn');
    if (isPct) {
      var inputs = lastSmartSummary && lastSmartSummary.inputs ? lastSmartSummary.inputs : {};
      var target = inputs.target_margin_pct;
      if (target !== null && target !== undefined && Number(value) + 0.05 < Number(target)) {
        el.classList.add('is-warn');
      }
    } else if (Number(value) < -0.009) {
      el.classList.add('is-loss');
    } else if (Number(value) > 0.009) {
      el.classList.add('is-profit');
    }
  }

  function setFinKpi(key, value, isPct) {
    var el = document.querySelector('[data-sp-fin-kpi="' + key + '"]');
    if (!el) { return; }
    if (value === null || value === undefined || !isFinite(Number(value))) {
      el.textContent = '—';
      return;
    }
    el.textContent = isPct ? formatPctVal(value) : formatInr(value, true);
  }

  function renderFinStatus(summary) {
    var root = document.querySelector('[data-sp-fin-status]');
    if (!root) { return; }
    root.replaceChildren();
    var totals = summary.totals || {};
    var warnings = summary.warnings || [];
    var profit = Number(totals.estimated_profit_inr);
    var msgs = [];
    if (Array.isArray(summary.missing_cost_coverage) && summary.missing_cost_coverage.length) {
      msgs.push('Some cost inputs are missing — margin may be incomplete.');
    }
    if (isFinite(profit) && profit < -0.01) {
      msgs.push('Estimated loss at the current plan price.');
    } else if (warnings.indexOf('Target margin is not achieved with current inputs.') >= 0) {
      msgs.push('Target margin is not achieved with current inputs.');
    }
    warnings.forEach(function (w) {
      if (w.indexOf('Delivery expense is not set') === 0 && msgs.indexOf(w) < 0) { msgs.push(w); }
      if (w.indexOf('product cost ratio') >= 0 && msgs.indexOf(w) < 0) { msgs.push(w); }
    });
    var rec = summary.recommendations || {};
    if (rec.daily_allowance_requires_manual_ratio && !rec.daily_allowance_available) {
      msgs.push('Set product cost ratio to enable daily allowance recommendations.');
    }
    if (!msgs.length) {
      root.hidden = true;
      return;
    }
    root.hidden = false;
    var div = document.createElement('div');
    div.className = 'at-alert ' + (isFinite(profit) && profit < -0.01 ? 'at-alert--danger' : 'at-alert--warning');
    div.textContent = msgs.join(' ');
    root.appendChild(div);
  }

  function updateRecommendationButtons(summary) {
    var rec = (summary && summary.recommendations) || {};
    var priceBtn = document.querySelector('[data-sp-apply-recommended-price]');
    var allowBtn = document.querySelector('[data-sp-apply-recommended-allowance]');
    if (priceBtn) {
      priceBtn.disabled = !rec.plan_price_available;
    }
    if (allowBtn) {
      allowBtn.disabled = !rec.daily_allowance_available;
    }
  }

  function renderSmartSummary(summary) {
    lastSmartSummary = summary;
    if (!summary) { return; }
    var inputs = summary.inputs || {};
    var totals = summary.totals || {};
    var pack = Number(totals.total_packaging_inr || 0);
    var wast = Number(totals.total_wastage_inr || 0);
    setFin('customer_payment_inr', totals.customer_payment_inr);
    setFin('gross_daily_allowance_inr', inputs.gross_daily_allowance_inr);
    setFin('net_daily_product_allowance_inr', inputs.net_daily_product_allowance_inr);
    setFin('total_potential_product_allowance_inr', totals.total_potential_product_allowance_inr);
    setFin('total_estimated_product_cost_inr', totals.total_estimated_product_cost_inr);
    setFin('packaging_wastage_inr', pack + wast);
    setFin('total_delivery_expense_inr', totals.total_delivery_expense_inr);
    setFin('gateway_charges_inr', totals.gateway_charges_inr);
    setFin('total_estimated_expenses_inr', totals.total_estimated_expenses_inr);
    setFin('estimated_profit_inr', totals.estimated_profit_inr);
    setFin('estimated_margin_pct', totals.estimated_margin_pct, true);
    setFinHero('estimated_profit_inr', totals.estimated_profit_inr);
    setFinHero('estimated_margin_pct', totals.estimated_margin_pct, true);
    setFinKpi('target_margin_pct', inputs.target_margin_pct, true);
    setFinKpi('total_estimated_expenses_inr', totals.total_estimated_expenses_inr);
    setFin('break_even_plan_price_inr', totals.break_even_plan_price_inr);
    setFin('recommended_plan_price_whole_inr', totals.recommended_plan_price_whole_inr);
    setFin('recommended_max_net_daily_allowance_inr', totals.recommended_max_net_daily_allowance_inr);
    setText('[data-sp-summary-customer-payable]', totals.customer_payment_inr === null ? '—' : formatInr(totals.customer_payment_inr));
    if (inputs.net_daily_product_allowance_inr !== null && inputs.net_daily_product_allowance_inr !== undefined) {
      setText('[data-sp-summary-allowance-daily]', formatInr(inputs.net_daily_product_allowance_inr));
    }
    var gross = inputs.gross_daily_allowance_inr;
    var net = inputs.net_daily_product_allowance_inr;
    setText('[data-sp-deduct-gross]', gross === undefined ? '—' : formatInr(gross));
    var perDel = totals.customer_delivery_per_delivery_inr;
    if (perDel === null || perDel === undefined) {
      setText('[data-sp-deduct-fee]', deliveryMethod() === CHARGE_ZONE ? 'Zone rate' : '—');
    } else {
      setText('[data-sp-deduct-fee]', formatInr(perDel));
    }
    setText('[data-sp-deduct-net]', net === undefined ? '—' : formatInr(net));
    var methodEl = document.querySelector('[data-sp-cost-method]');
    if (methodEl) { methodEl.textContent = summary.cost_method_label || '—'; }
    var noteEl = document.querySelector('[data-sp-menu-note]');
    if (noteEl) {
      noteEl.textContent = totals.menu_subscription_cost_note || 'Menu-based costing uses day 1 only when no product cost ratio is set.';
    }
    renderFinStatus(summary);
    updateRecommendationButtons(summary);
  }

  function scheduleSmartPricingFetch() {
    var form = q('at-sub-plan-form');
    if (!form || !form.getAttribute('data-sp-pricing-url')) { return; }
    if (smartFetchTimer) { clearTimeout(smartFetchTimer); }
    smartFetchTimer = setTimeout(fetchSmartPricing, 280);
  }

  function fetchSmartPricing() {
    var form = q('at-sub-plan-form');
    if (!form) { return; }
    var url = form.getAttribute('data-sp-pricing-url');
    if (!url) { return; }
    var seq = ++smartFetchSeq;
    var body = new FormData(form);
    body.set('_csrf_token', csrfToken());
    fetch(url, { method: 'POST', body: body, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then(function (res) { return res.json(); })
      .then(function (json) {
        if (seq !== smartFetchSeq) { return; }
        if (!json || !json.success || !json.data || !json.data.summary) { return; }
        renderSmartSummary(json.data.summary);
      })
      .catch(function () { /* keep last good summary */ });
  }

  function bindCompareClear() {
    var btn = q('sp-compare-clear');
    if (!btn) { return; }
    btn.addEventListener('click', function () {
      var inp = q('sp-compare');
      if (inp) {
        inp.value = '';
        inp.dispatchEvent(new Event('input', { bubbles: true }));
      }
    });
  }

  function bindRecommendationButtons() {
    var form = q('at-sub-plan-form');
    if (!form) { return; }
    var priceBtn = document.querySelector('[data-sp-apply-recommended-price]');
    var allowBtn = document.querySelector('[data-sp-apply-recommended-allowance]');
    if (priceBtn) {
      priceBtn.addEventListener('click', function () {
        if (!lastSmartSummary || !lastSmartSummary.totals) { return; }
        var whole = lastSmartSummary.totals.recommended_plan_price_whole_inr;
        if (whole === null || whole === undefined) { return; }
        var inp = q('sp-price');
        if (inp) {
          inp.value = String(whole);
          inp.dispatchEvent(new Event('input', { bubbles: true }));
        }
      });
    }
    if (allowBtn) {
      allowBtn.addEventListener('click', function () {
        if (!lastSmartSummary || !lastSmartSummary.totals) { return; }
        var maxNet = lastSmartSummary.totals.recommended_max_net_daily_allowance_inr;
        if (maxNet === null || maxNet === undefined) { return; }
        var mode = deliveryMode();
        var gross = maxNet;
        if (mode === MODE_DEDUCT && deliveryMethod() === CHARGE_FIXED) {
          var fee = readNumber('sp-delivery-fixed');
          if (fee !== null) { gross = maxNet + fee; }
        }
        var allowInp = q('sp-allowance');
        if (allowInp) {
          allowInp.value = String(Math.max(0, Math.round(gross * 100) / 100));
          allowInp.dispatchEvent(new Event('input', { bubbles: true }));
        }
      });
    }
  }

  function init() {
    var form = q('at-sub-plan-form');
    if (!form) { return; }
    form.addEventListener('input', function () {
      updatePreview();
      scheduleSmartPricingFetch();
    });
    form.addEventListener('change', function () {
      updatePreview();
      scheduleSmartPricingFetch();
    });
    bindSubmit();
    bindCompareClear();
    bindRecommendationButtons();
    updatePreview();
    scheduleSmartPricingFetch();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
