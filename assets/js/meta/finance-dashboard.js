(function () {
  'use strict';

  var root = null;
  var financeUrl = '';
  var csrfToken = '';
  var defsCache = null;
  var reqVersion = 0;
  var latestTrendRows = [];
  var curGroupPage = 1;
  var latestGroupRows = [];

  function esc(s) {
    var d = document.createElement('div');
    d.textContent = s === null || s === undefined ? '' : String(s);
    return d.innerHTML;
  }

  function fetchFin(params) {
    var qs = new URLSearchParams(params || {});
    return fetch(financeUrl + '?' + qs.toString(), {
      headers: { Accept: 'application/json' },
      credentials: 'same-origin'
    }).then(function (r) {
      return r.json().then(function (json) {
        if (!r.ok || !json || !json.success) {
          throw new Error((json && json.error && json.error.message) || (json && json.message) || 'Financial report unavailable.');
        }
        return json.data;
      });
    });
  }

  function postSimulate(scenarios) {
    return fetch(financeUrl + '?report=simulate', {
      method: 'POST',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-CSRF-Token': csrfToken
      },
      credentials: 'same-origin',
      body: JSON.stringify({ scenarios: scenarios })
    }).then(function (r) {
      return r.json().then(function (json) {
        if (!r.ok || !json || !json.success) {
          throw new Error((json && json.error && json.error.message) || (json && json.message) || 'Simulation failed.');
        }
        return json.data;
      });
    });
  }

  function fmtFinVal(m, currency) {
    if (!m || m.value === null || m.value === undefined) return 'Unavailable';
    var v = Number(m.value);
    if (!Number.isFinite(v)) return 'Unavailable';
    var neg = v < 0;
    var abs = Math.abs(v);
    var cur = m.currency || currency || 'INR';
    var sym = cur === 'INR' ? '₹' : (cur + ' ');
    var prefix = neg ? '−' : '';
    var unit = m.unit || '';
    if (unit === 'currency' || unit === 'inr' || unit === '') {
      if (unit === 'percent') return prefix + abs.toFixed(2) + '%';
      if (unit === 'multiple' || unit === 'times') return prefix + abs.toFixed(2) + 'x';
      if (unit === 'count' || unit === 'orders' || unit === 'days') return prefix + abs.toLocaleString('en-IN');
      return prefix + sym + abs.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }
    if (unit === 'percent') return prefix + abs.toFixed(2) + '%';
    if (unit === 'multiple' || unit === 'times' || unit === 'ratio') return prefix + abs.toFixed(2) + 'x';
    if (unit === 'days' || unit === 'count' || unit === 'orders') return prefix + abs.toLocaleString('en-IN');
    return prefix + sym + abs.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }

  function stateBadge(state, val) {
    if (val !== null && val !== undefined && Number(val) < 0 && (state === 'available' || state === 'partial_data')) {
      return ['Negative / Loss', 'danger'];
    }
    var map = {
      available: ['Available', 'good'],
      actual_zero: ['Recorded Zero', 'neutral'],
      partial_data: ['Partial Data', 'info'],
      stale_data: ['Stale Sync', 'warn'],
      incompatible_scope: ['Scope N/A', 'neutral'],
      insufficient_sample: ['Low Sample', 'warn'],
      unavailable: ['Unavailable', 'neutral'],
      calculation_unavailable: ['Unavailable', 'neutral']
    };
    return map[state] || [String(state || 'Unavailable').replace(/_/g, ' '), 'neutral'];
  }

  function fmtDelta(cmp) {
    if (!cmp) return '';
    if (cmp.percent_change !== null && cmp.percent_change !== undefined) {
      var p = Number(cmp.percent_change);
      return (p >= 0 ? '+' : '−') + Math.abs(p).toFixed(1) + '% vs prev';
    }
    if (cmp.state === 'previous_zero' && cmp.absolute_change !== null) {
      return 'Prev: 0 (new activity)';
    }
    return '';
  }

  function bindInfoToggles(container) {
    (container || document).querySelectorAll('[data-kpi-info-toggle]').forEach(function (btn) {
      if (btn.dataset.bound) return;
      btn.dataset.bound = '1';
      btn.addEventListener('click', function () {
        var card = btn.closest('.vt-kpi-card');
        var note = card && card.querySelector('.vt-kpi-note');
        if (!note) return;
        var open = note.hidden;
        note.hidden = !open;
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
      });
    });
  }

  function renderMetricCards(selectorAttr, metrics, comparisons, defs, currency) {
    document.querySelectorAll('[' + selectorAttr + ']').forEach(function (card) {
      var id = card.getAttribute(selectorAttr);
      var m = metrics[id] || { value: null, state: 'unavailable' };
      var def = (defs && defs[id]) || {};
      if (!m.unit && def.unit) m = Object.assign({ unit: def.unit }, m);
      var valEl = card.querySelector('[data-kpi-val]');
      var badgeEl = card.querySelector('[data-kpi-badge]');
      var prevEl = card.querySelector('[data-kpi-prev]');
      var noteEl = card.querySelector('.vt-kpi-note');
      var infoBtn = card.querySelector('[data-kpi-info-toggle]');

      var txt = fmtFinVal(m, currency);
      var isNeg = m.value !== null && m.value !== undefined && Number(m.value) < 0;
      if (valEl) {
        valEl.textContent = txt;
        valEl.classList.toggle('vt-kpi-val--muted', txt === 'Unavailable');
        valEl.classList.toggle('vt-val--neg', isNeg);
      }
      card.classList.toggle('vt-kpi-card--unavailable', txt === 'Unavailable');
      card.classList.toggle('vt-kpi-card--negative', isNeg);

      var b = stateBadge(m.state, m.value);
      if (badgeEl) {
        badgeEl.textContent = b[0];
        badgeEl.className = 'vt-badge vt-badge--' + b[1];
      }
      if (prevEl) {
        prevEl.textContent = fmtDelta(comparisons && comparisons[id]);
      }

      var parts = [];
      if (def.formula || m.formula) parts.push('Formula: ' + (def.formula || m.formula));
      if (m.source || def.source) parts.push('Source: ' + (m.source || def.source));
      if (m.coverage && m.coverage.observations) {
        parts.push('Coverage: ' + (m.coverage.covered || 0) + '/' + m.coverage.observations + ' orders');
        if (m.coverage.known_sum !== null && m.coverage.known_sum !== undefined) {
          parts.push('Known subtotal: ₹' + Number(m.coverage.known_sum).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }));
        }
      }
      if (m.reason) parts.push('Status detail: ' + String(m.reason).replace(/_/g, ' '));
      var tip = parts.join(' · ');
      if (noteEl && tip) noteEl.textContent = tip;
      if (infoBtn && tip) infoBtn.setAttribute('title', tip);
    });
  }

  function renderProfitabilityOverview(data) {
    var metrics = (data && data.current && data.current.metrics) || {};
    var comparisons = (data && data.comparison) || {};
    var period = (data && data.periods && data.periods.current) || {};
    var quality = (data && data.current && data.current.quality) || {};
    var defs = (defsCache && defsCache.definitions) || {};

    var banner = document.getElementById('vt-fin-scope-banner');
    if (banner && period.from && period.to) {
      var sample = (data.current && data.current.sample) || {};
      banner.className = 'vt-alert vt-alert--info';
      banner.innerHTML = '<div><strong>Reporting Period:</strong> ' + esc(period.from) + ' to ' + esc(period.to) +
        ' (' + esc(period.timezone || 'Asia/Kolkata') + ') · <strong>Paid Orders:</strong> ' + esc(sample.paid_orders || 0) +
        ' · <strong>Freshness:</strong> ' + esc(data.freshness_utc || '—') + '</div>';
      banner.hidden = false;
    }

    renderMetricCards('data-fin-kpi', metrics, comparisons, defs, data.currency || 'INR');

    // Mix Chart
    var mixCard = document.getElementById('vt-fin-mix-chart-card');
    var mixCanvas = document.getElementById('vt-fin-mix-chart');
    if (mixCard && mixCanvas && window.VTMetaCharts) {
      var keys = ['refund_adjusted_revenue', 'historical_product_cost', 'delivery_expense', 'gateway_charges', 'partner_commissions', 'ad_spend', 'contribution_after_ads'];
      var lbls = ['Net Rev', 'Prod Cost', 'Delivery', 'Gateway', 'Partner', 'Ad Spend', 'Contrib'];
      var vals = keys.map(function (k) {
        var m = metrics[k];
        return m && m.value !== null && m.value !== undefined && Number.isFinite(Number(m.value)) ? Number(m.value) : null;
      });
      if (vals.every(function (v) { return v === null; })) {
        mixCard.setAttribute('data-state', 'empty');
      } else {
        mixCard.setAttribute('data-state', 'ready');
        window.VTMetaCharts.renderBarChart(
          mixCanvas, lbls, vals, 'INR',
          mixCard.querySelector('.vt-chart-tooltip'),
          mixCard.querySelector('[data-chart-legend]'), 220
        );
      }
    }

    // Financial Data Health
    var freshEl = document.getElementById('vt-fin-evidence-fresh');
    if (freshEl) {
      var ef = quality.expense_freshness_utc;
      freshEl.textContent = ef ? ('Evidence: ' + ef + ' UTC') : 'No Expense Evidence Imported';
      freshEl.className = 'vt-badge ' + (ef ? 'vt-badge--good' : 'vt-badge--warn');
    }

    var healthGrid = document.getElementById('vt-fin-health-grid');
    if (healthGrid) {
      var smp = (data.current && data.current.sample) || {};
      var items = [
        ['Paid Orders', smp.paid_orders || 0, 'neutral'],
        ['Costed Item Lines', (smp.costed_lines || 0) + ' / ' + (smp.item_lines || 0), (smp.costed_lines || 0) === (smp.item_lines || 0) ? 'good' : 'warn'],
        ['Qty Mismatches', smp.quantity_mismatches || 0, (smp.quantity_mismatches || 0) > 0 ? 'warn' : 'good'],
        ['Refunded Orders', smp.refunds || 0, 'info'],
        ['Unresolved Partner Reviews', smp.unresolved_partner_reviews || 0, (smp.unresolved_partner_reviews || 0) > 0 ? 'warn' : 'good']
      ];
      healthGrid.innerHTML = items.map(function (it) {
        return '<div class="vt-kpi-card"><div class="vt-kpi-top"><span class="vt-kpi-name">' + esc(it[0]) + '</span><span class="vt-badge vt-badge--' + it[2] + '">' + esc(it[1]) + '</span></div></div>';
      }).join('');
    }

    var missEl = document.getElementById('vt-fin-missing-list');
    if (missEl) {
      var missing = quality.missing_components || [];
      if (missing.length) {
        missEl.innerHTML = '<div><strong>Missing Financial Evidence:</strong> ' + esc(missing.map(function (x) { return String(x).replace(/_/g, ' '); }).join(', ')) + '. Metrics that depend on missing facts remain Unavailable (never shown as zero).</div>';
        missEl.hidden = false;
      } else {
        missEl.hidden = true;
      }
    }
  }

  function renderDailyTrend(rows) {
    var card = document.getElementById('vt-fin-trend-chart-card');
    var canvas = document.getElementById('vt-fin-trend-chart');
    var sel = document.getElementById('vt-fin-trend-metric');
    if (!card || !canvas || !window.VTMetaCharts) return;
    var metricKey = (sel && sel.value) || 'contribution_before_ads';
    var ordered = (rows || []).slice().reverse();
    var labels = ordered.map(function (r) { return r.group_key || ''; });
    var vals = ordered.map(function (r) {
      var m = r.metrics && r.metrics[metricKey];
      return m && m.value !== null && m.value !== undefined && Number.isFinite(Number(m.value)) ? Number(m.value) : null;
    });
    if (!labels.length) {
      card.setAttribute('data-state', 'empty');
    } else if (vals.every(function (v) { return v === null; })) {
      card.setAttribute('data-state', 'unavailable');
    } else {
      card.setAttribute('data-state', 'ready');
      window.VTMetaCharts.renderBarChart(
        canvas, labels, vals, sel ? sel.options[sel.selectedIndex].text : metricKey,
        card.querySelector('.vt-chart-tooltip'),
        card.querySelector('[data-chart-legend]'), 220
      );
    }
  }

  function renderGroupTable(rows, groupBy) {
    var tbody = document.getElementById('vt-fin-groups-body');
    if (!tbody) return;
    var q = (document.getElementById('vt-fin-search') && document.getElementById('vt-fin-search').value || '').trim().toLowerCase();
    var filtered = (rows || []).filter(function (r) {
      if (!q) return true;
      return JSON.stringify(r).toLowerCase().indexOf(q) !== -1;
    });
    if (!filtered.length) {
      tbody.innerHTML = '<tr><td colspan="8">No financial breakdown rows match the selected filters.</td></tr>';
      return;
    }
    tbody.innerHTML = filtered.map(function (r) {
      var m = r.metrics || {};
      var label = r.label || r.product_name || r.group_key || '—';
      var sub = r.variant_label ? ('Variant: ' + r.variant_label) : (r.current_zone_policy ? ('Zone: ' + (r.current_zone_policy.name || r.group_key)) : '');
      var thumbHtml = r.thumbnail_url ? ('<img src="' + esc(r.thumbnail_url) + '" alt="" style="width:32px;height:32px;object-fit:cover;border-radius:6px;margin-right:8px;vertical-align:middle;">') : '';
      var ordCount = (r.sample && r.sample.paid_orders !== undefined) ? r.sample.paid_orders : '—';
      var rev = fmtFinVal(m.refund_adjusted_revenue || m.net_product_sales);
      var pCost = fmtFinVal(m.historical_product_cost || m.known_product_cost);
      var delCust = fmtFinVal(m.delivery_charged);
      var delAct = fmtFinVal(m.delivery_expense);
      var gw = fmtFinVal(m.gateway_charges);
      var pt = fmtFinVal(m.partner_commissions);
      var contribM = m.contribution_before_ads || m.gross_product_profit;
      var contrib = fmtFinVal(contribM);
      var contribNeg = contribM && contribM.value !== null && Number(contribM.value) < 0;
      var oid = r.order_id || r.group_key;
      var detailBtn = (groupBy === 'order' && oid)
        ? ('<button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" data-inspect-order="' + esc(oid) + '">Inspect</button>')
        : '—';
      return '<tr>' +
        '<td>' + thumbHtml + '<strong>' + esc(label) + '</strong>' + (sub ? ('<br><span style="font-size:11.5px;color:var(--vt-muted);">' + esc(sub) + '</span>') : '') + '</td>' +
        '<td>' + esc(ordCount) + '</td>' +
        '<td>' + esc(rev) + '</td>' +
        '<td>' + esc(pCost) + '</td>' +
        '<td>' + esc(delCust) + ' / ' + esc(delAct) + '</td>' +
        '<td>' + esc(gw) + ' / ' + esc(pt) + '</td>' +
        '<td class="' + (contribNeg ? 'vt-val--neg' : '') + '"><strong>' + esc(contrib) + '</strong>' + (contribNeg ? ' <span class="vt-badge vt-badge--danger">Loss</span>' : '') + '</td>' +
        '<td>' + detailBtn + '</td>' +
      '</tr>';
    }).join('');

    tbody.querySelectorAll('[data-inspect-order]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        openOrderModal(btn.getAttribute('data-inspect-order'));
      });
    });
  }

  function openOrderModal(orderId) {
    var modal = document.getElementById('vt-fin-order-modal');
    var body = document.getElementById('vt-fin-order-body');
    if (!modal || !body) return;
    body.innerHTML = '<p>Loading order economics…</p>';
    modal.classList.add('is-open');
    modal.setAttribute('aria-hidden', 'false');

    var params = getFinFilterParams();
    params.report = 'order';
    params.order_id = orderId;
    fetchFin(params).then(function (data) {
      var ord = data.order || {};
      var m = (data.current && data.current.metrics) || {};
      var items = data.items || [];
      body.innerHTML = '<div style="margin-bottom:10px;font-size:13px;"><strong>Order:</strong> ' + esc(ord.order_number || ('#' + orderId)) +
        ' · <strong>Status:</strong> ' + esc(ord.status || '—') +
        ' · <strong>Net Revenue:</strong> ' + esc(fmtFinVal(m.refund_adjusted_revenue)) +
        ' · <strong>Contribution Before Ads:</strong> ' + esc(fmtFinVal(m.contribution_before_ads)) + '</div>' +
        '<div class="vt-table-wrap"><table class="vt-table"><thead><tr><th>Item</th><th>Qty</th><th>Net Sales</th><th>Hist. Cost</th><th>Gross Profit</th></tr></thead><tbody>' +
        (items.length ? items.map(function (it) {
          var im = it.metrics || {};
          return '<tr><td>' + esc(it.product_name || ('Product #' + it.product_id)) + '</td><td>' + esc(it.quantity || 0) + '</td><td>' + esc(fmtFinVal(im.net_product_sales)) + '</td><td>' + esc(fmtFinVal(im.historical_product_cost)) + '</td><td>' + esc(fmtFinVal(im.gross_product_profit)) + '</td></tr>';
        }).join('') : '<tr><td colspan="5">No item lines returned.</td></tr>') +
        '</tbody></table></div>';
    }).catch(function (err) {
      body.innerHTML = '<div class="vt-alert vt-alert--warn">' + esc(err.message) + '</div>';
    });
  }

  function getFinFilterParams() {
    var period = (document.getElementById('vt-fin-period') && document.getElementById('vt-fin-period').value) || 'last_7_days';
    var fromEl = document.getElementById('vt-fin-from');
    var toEl = document.getElementById('vt-fin-to');
    var p = {
      period: period,
      scope: (document.getElementById('vt-fin-scope') && document.getElementById('vt-fin-scope').value) || 'business',
      attribution_view: (document.getElementById('vt-fin-attr') && document.getElementById('vt-fin-attr').value) || 'primary'
    };
    var ct = document.getElementById('vt-fin-cust-type') && document.getElementById('vt-fin-cust-type').value;
    if (ct) p.customer_type = ct;
    if (period === 'custom') {
      if (!fromEl || !toEl || !fromEl.value || !toEl.value) return null;
      p.from = fromEl.value;
      p.to = toEl.value;
    }
    return p;
  }

  function loadProfitability() {
    var baseParams = getFinFilterParams();
    if (!baseParams) return;
    var req = ++reqVersion;
    var groupBy = (document.getElementById('vt-fin-group-by') && document.getElementById('vt-fin-group-by').value) || 'date';

    var defPromise = defsCache ? Promise.resolve(defsCache) : fetchFin({ report: 'definitions' }).then(function (d) { defsCache = d; return d; });
    defPromise.then(function () {
      return Promise.all([
        fetchFin(Object.assign({ report: 'overview' }, baseParams)),
        fetchFin(Object.assign({ report: 'groups', group_by: 'date' }, baseParams)),
        fetchFin(Object.assign({ report: 'groups', group_by: groupBy, page: curGroupPage, page_size: 25 }, baseParams))
      ]);
    }).then(function (res) {
      if (req !== reqVersion) return;
      renderProfitabilityOverview(res[0]);
      latestTrendRows = (res[1] && res[1].groups && res[1].groups.rows) || [];
      renderDailyTrend(latestTrendRows);
      latestGroupRows = (res[2] && res[2].groups && res[2].groups.rows) || [];
      renderGroupTable(latestGroupRows, groupBy);

      var prevBtn = document.getElementById('vt-fin-prev');
      var nextBtn = document.getElementById('vt-fin-next');
      var infoEl = document.getElementById('vt-fin-page-info');
      if (infoEl) infoEl.textContent = 'Page ' + curGroupPage + ' (' + latestGroupRows.length + ' rows)';
      if (prevBtn) prevBtn.disabled = curGroupPage <= 1;
      if (nextBtn) nextBtn.disabled = latestGroupRows.length < 25;
    }).catch(function (err) {
      if (req !== reqVersion) return;
      var banner = document.getElementById('vt-fin-scope-banner');
      if (banner) {
        banner.className = 'vt-alert vt-alert--warn';
        banner.textContent = err.message || 'Financial report unavailable.';
        banner.hidden = false;
      }
    });
  }

  function loadRetention() {
    var fromEl = document.getElementById('vt-coh-from');
    var toEl = document.getElementById('vt-coh-to');
    if (fromEl && !fromEl.value) {
      var d1 = new Date();
      d1.setDate(d1.getDate() - 30);
      fromEl.value = d1.toISOString().slice(0, 10);
    }
    if (toEl && !toEl.value) {
      var d2 = new Date();
      d2.setDate(d2.getDate() - 1);
      toEl.value = d2.toISOString().slice(0, 10);
    }
    if (!fromEl || !toEl || !fromEl.value || !toEl.value) return;

    var req = ++reqVersion;
    var obs = (document.getElementById('vt-coh-obs') && document.getElementById('vt-coh-obs').value) || '30';
    var scope = (document.getElementById('vt-coh-scope') && document.getElementById('vt-coh-scope').value) || 'business';

    var defPromise = defsCache ? Promise.resolve(defsCache) : fetchFin({ report: 'definitions' }).then(function (d) { defsCache = d; return d; });
    defPromise.then(function () {
      return fetchFin({ report: 'cohort', entry_from: fromEl.value, entry_to: toEl.value, observation_days: obs, scope: scope });
    }).then(function (data) {
      if (req !== reqVersion) return;
      var c = data.cohort || {};
      var banner = document.getElementById('vt-coh-banner');
      if (banner) {
        banner.className = 'vt-alert vt-alert--info';
        banner.textContent = 'Entry Cohort: ' + (c.entry_from || '') + ' to ' + (c.entry_to || '') + ' · Observation: ' + (c.observation_days || obs) + ' days · As of: ' + (c.as_of_utc || '—');
        banner.hidden = false;
      }
      var sGrid = document.getElementById('vt-coh-sample-grid');
      if (sGrid) {
        sGrid.innerHTML = [
          ['Cohort Customers', c.customers || 0],
          ['Matured Customers', c.matured_customers || 0],
          ['Repeat Customers', c.repeat_customers || 0],
          ['Observed Orders', c.observed_orders || 0]
        ].map(function (it) {
          return '<div class="vt-kpi-card"><div class="vt-kpi-top"><span class="vt-kpi-name">' + esc(it[0]) + '</span></div><div class="vt-kpi-val">' + esc(it[1]) + '</div></div>';
        }).join('');
      }
      var metrics = c.metrics || {};
      renderMetricCards('data-coh-kpi', metrics, {}, (defsCache && defsCache.definitions) || {}, 'INR');

      var chCard = document.getElementById('vt-coh-chart-card');
      var chCanvas = document.getElementById('vt-coh-chart');
      if (chCard && chCanvas && window.VTMetaCharts) {
        var fVal = metrics.first_order_contribution && metrics.first_order_contribution.value;
        var rVal = metrics.repeat_order_contribution && metrics.repeat_order_contribution.value;
        if (fVal === null && rVal === null) {
          chCard.setAttribute('data-state', c.customers > 0 ? 'unavailable' : 'empty');
        } else {
          chCard.setAttribute('data-state', 'ready');
          window.VTMetaCharts.renderBarChart(
            chCanvas,
            ['First-Order Contribution', 'Repeat-Order Contribution'],
            [fVal !== null ? Number(fVal) : null, rVal !== null ? Number(rVal) : null],
            'INR',
            chCard.querySelector('.vt-chart-tooltip'),
            chCard.querySelector('[data-chart-legend]'),
            220
          );
        }
      }
    }).catch(function (err) {
      if (req !== reqVersion) return;
      var banner = document.getElementById('vt-coh-banner');
      if (banner) {
        banner.className = 'vt-alert vt-alert--warn';
        banner.textContent = err.message || 'Cohort report unavailable.';
        banner.hidden = false;
      }
    });
  }

  function runSimulation() {
    var errEl = document.getElementById('vt-sim-error');
    if (errEl) errEl.hidden = true;

    function numVal(id) {
      var el = document.getElementById(id);
      if (!el || el.value === '') return null;
      var n = Number(el.value);
      return Number.isFinite(n) ? n : null;
    }

    var base = {
      ad_budget: numVal('sim-ad-budget') || 0,
      gross_product_aov: numVal('sim-aov') || 0,
      product_margin_pct: numVal('sim-margin') || 0,
      delivery_expense_per_order: numVal('sim-delivery-exp') || 0,
      discount_per_order: numVal('sim-discount') || 0,
      gateway_charge_per_order: numVal('sim-gateway') || 0
    };
    var expOrders = numVal('sim-orders');
    if (expOrders !== null) {
      base.expected_orders = Math.round(expOrders);
    } else {
      base.expected_sessions = Math.round(numVal('sim-sessions') || 0);
      base.conversion_rate_pct = numVal('sim-conv-rate') || 0;
    }
    if (numVal('sim-delivery-chg') !== null) base.delivery_charged_per_order = numVal('sim-delivery-chg');
    if (numVal('sim-partner') !== null) base.partner_commission_per_order = numVal('sim-partner');
    if (numVal('sim-new-cust') !== null) base.expected_new_customers = Math.round(numVal('sim-new-cust'));
    if (numVal('sim-target-margin') !== null) base.target_margin_pct = numVal('sim-target-margin');

    var conservative = Object.assign({}, base, {
      delivery_expense_per_order: Number((base.delivery_expense_per_order * 1.1).toFixed(2))
    });
    if (conservative.expected_orders !== undefined) {
      conservative.expected_orders = Math.max(0, Math.round(conservative.expected_orders * 0.8));
    } else {
      conservative.conversion_rate_pct = Number((conservative.conversion_rate_pct * 0.8).toFixed(2));
    }

    var optimistic = Object.assign({}, base, {
      delivery_expense_per_order: Number((base.delivery_expense_per_order * 0.95).toFixed(2))
    });
    if (optimistic.expected_orders !== undefined) {
      optimistic.expected_orders = Math.round(optimistic.expected_orders * 1.2);
    } else {
      optimistic.conversion_rate_pct = Number((optimistic.conversion_rate_pct * 1.2).toFixed(2));
    }

    postSimulate({ conservative: conservative, expected: base, optimistic: optimistic }).then(function (data) {
      var scenarios = (data && data.scenarios) || {};
      var cardsEl = document.getElementById('vt-sim-cards');
      var order = ['conservative', 'expected', 'optimistic'];
      var titles = { conservative: 'Conservative', expected: 'Expected Baseline', optimistic: 'Optimistic' };
      if (cardsEl) {
        cardsEl.innerHTML = order.map(function (k) {
          var s = scenarios[k];
          if (!s) return '';
          var a = s.amounts || {};
          var be = s.break_even || {};
          var contrib = Number(a.contribution_after_ads || 0);
          var neg = contrib < 0;
          return '<article class="vt-card vt-animate-in">' +
            '<div class="vt-card-head"><h4 class="vt-card-title">' + titles[k] + '</h4><span class="vt-badge ' + (neg ? 'vt-badge--danger' : 'vt-badge--good') + '">' + (neg ? 'Loss' : 'Positive') + '</span></div>' +
            '<div style="display:grid;gap:6px;font-size:13px;">' +
            '<div><strong>Expected Orders:</strong> ' + esc(s.expected_orders) + '</div>' +
            '<div><strong>Est. Revenue:</strong> ₹' + Number(a.revenue || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + '</div>' +
            '<div><strong>Expenses (After Ads):</strong> ₹' + Number(a.expenses_after_ads || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + '</div>' +
            '<div class="' + (neg ? 'vt-val--neg' : 'vt-val--pos') + '"><strong>Est. Contribution After Ads:</strong> ' + (neg ? '−' : '') + '₹' + Math.abs(contrib).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + '</div>' +
            '<div><strong>Est. ROAS:</strong> ' + (a.expected_roas !== null ? Number(a.expected_roas).toFixed(2) + 'x' : 'Unavailable') + ' · <strong>Est. CAC:</strong> ' + (a.expected_acquisition_cost !== null ? '₹' + Number(a.expected_acquisition_cost).toFixed(2) : 'Unavailable') + '</div>' +
            '<div><strong>Break-Even CPA:</strong> ' + (be.break_even_cpa !== null ? '₹' + Number(be.break_even_cpa).toFixed(2) : 'Unavailable') + ' · <strong>Break-Even ROAS:</strong> ' + (be.break_even_roas !== null ? Number(be.break_even_roas).toFixed(2) + 'x' : 'Unavailable') + '</div>' +
            '<div><strong>Recovery Orders:</strong> ' + (be.required_orders !== null ? esc(be.required_orders) : 'No finite target') + '</div>' +
            '</div></article>';
        }).join('');
      }

      var chCard = document.getElementById('vt-sim-chart-card');
      var chCanvas = document.getElementById('vt-sim-chart');
      if (chCard && chCanvas && window.VTMetaCharts) {
        chCard.setAttribute('data-state', 'ready');
        window.VTMetaCharts.renderBarChart(
          chCanvas,
          ['Conservative', 'Expected', 'Optimistic'],
          order.map(function (k) { return scenarios[k] && scenarios[k].amounts ? Number(scenarios[k].amounts.contribution_after_ads) : null; }),
          'Est. Contribution After Ads (INR)',
          chCard.querySelector('.vt-chart-tooltip'),
          chCard.querySelector('[data-chart-legend]'),
          220
        );
      }
    }).catch(function (err) {
      if (errEl) {
        errEl.textContent = err.message || 'Simulation failed.';
        errEl.hidden = false;
      }
    });
  }

  document.addEventListener('DOMContentLoaded', function () {
    root = document.querySelector('.meta-marketing');
    if (!root) return;
    financeUrl = root.getAttribute('data-finance-url') || '';
    csrfToken = root.getAttribute('data-csrf-token') || '';
    var page = root.getAttribute('data-active-page') || '';
    if (!financeUrl) return;

    bindInfoToggles(root);

    if (page === 'profitability') {
      document.getElementById('vt-fin-apply')?.addEventListener('click', function () { curGroupPage = 1; loadProfitability(); });
      document.getElementById('vt-fin-period')?.addEventListener('change', function () { curGroupPage = 1; loadProfitability(); });
      document.getElementById('vt-fin-scope')?.addEventListener('change', function () { curGroupPage = 1; loadProfitability(); });
      document.getElementById('vt-fin-attr')?.addEventListener('change', function () { curGroupPage = 1; loadProfitability(); });
      document.getElementById('vt-fin-cust-type')?.addEventListener('change', function () { curGroupPage = 1; loadProfitability(); });
      document.getElementById('vt-fin-group-by')?.addEventListener('change', function () { curGroupPage = 1; loadProfitability(); });
      document.getElementById('vt-fin-trend-metric')?.addEventListener('change', function () { renderDailyTrend(latestTrendRows); });
      document.getElementById('vt-fin-search')?.addEventListener('input', function () {
        var gb = (document.getElementById('vt-fin-group-by') && document.getElementById('vt-fin-group-by').value) || 'date';
        renderGroupTable(latestGroupRows, gb);
      });
      document.getElementById('vt-fin-prev')?.addEventListener('click', function () { if (curGroupPage > 1) { curGroupPage--; loadProfitability(); } });
      document.getElementById('vt-fin-next')?.addEventListener('click', function () { curGroupPage++; loadProfitability(); });
      document.getElementById('vt-fin-order-close')?.addEventListener('click', function () {
        var m = document.getElementById('vt-fin-order-modal');
        if (m) { m.classList.remove('is-open'); m.setAttribute('aria-hidden', 'true'); }
      });
      loadProfitability();
    } else if (page === 'retention') {
      document.getElementById('vt-coh-apply')?.addEventListener('click', loadRetention);
      document.getElementById('vt-coh-obs')?.addEventListener('change', loadRetention);
      document.getElementById('vt-coh-scope')?.addEventListener('change', loadRetention);
      loadRetention();
    } else if (page === 'budget-forecasting') {
      document.getElementById('vt-sim-run')?.addEventListener('click', runSimulation);
      runSimulation();
    }
  });
})();
