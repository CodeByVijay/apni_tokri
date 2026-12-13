(function () {
  'use strict';

  var root = null;
  var kpiUrl = '';
  var defsCache = null;
  var latestTrend = null;
  var requestVersion = 0;

  function esc(s) {
    var d = document.createElement('div');
    d.textContent = s === null || s === undefined ? '' : String(s);
    return d.innerHTML;
  }

  function fetchKpi(params) {
    var qs = new URLSearchParams(params || {});
    return fetch(kpiUrl + '?' + qs.toString(), {
      headers: { Accept: 'application/json' },
      credentials: 'same-origin'
    }).then(function (r) {
      return r.json().then(function (json) {
        if (!r.ok || !json || !json.success) {
          throw new Error((json && json.error && json.error.message) || (json && json.message) || 'KPI report unavailable.');
        }
        return json.data;
      });
    });
  }

  function fmtMetricValue(m) {
    if (!m || m.value === null || m.value === undefined) return 'Unavailable';
    var v = Number(m.value);
    if (m.unit === 'currency' || m.currency) {
      var sym = (!m.currency || m.currency === 'INR') ? '₹' : (m.currency + ' ');
      return sym + v.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }
    if (m.unit === 'percent') return v.toFixed(2) + '%';
    if (m.unit === 'times') return v.toFixed(2) + 'x';
    if (m.unit === 'ratio') return v.toFixed(2);
    return v.toLocaleString('en-IN');
  }

  function stateBadge(state) {
    var map = {
      available: ['Available', 'good'],
      actual_zero: ['Zero', 'neutral'],
      partial_data: ['Partial Data', 'info'],
      stale_data: ['Stale Sync', 'warn'],
      tracking_disabled: ['Disabled', 'neutral'],
      account_not_connected: ['Not Connected', 'warn'],
      sync_pending: ['Sync Pending', 'info'],
      unsupported_metric: ['Unsupported', 'neutral'],
      incompatible_scope: ['Multi-Day N/A', 'neutral'],
      insufficient_sample: ['Low Sample', 'warn'],
      calculation_unavailable: ['Unavailable', 'neutral']
    };
    return map[state] || [String(state || 'Unavailable').replace(/_/g, ' '), 'neutral'];
  }

  function fmtDelta(cmp) {
    if (!cmp) return '';
    if (cmp.percent_change !== null && cmp.percent_change !== undefined) {
      var p = Number(cmp.percent_change);
      return (p >= 0 ? '+' : '') + p.toFixed(1) + '% vs prev';
    }
    if (cmp.state === 'previous_zero' && cmp.absolute_change !== null) {
      return 'Prev: 0 (new activity)';
    }
    return '';
  }

  function renderOverviewKpis(data) {
    var metrics = (data && data.current && data.current.metrics) || {};
    var comparisons = (data && data.comparison) || {};
    var period = (data && data.periods && data.periods.current) || {};
    var defs = (defsCache && defsCache.definitions) || {};

    var banner = document.getElementById('vt-kpi-scope-banner');
    if (banner && period.from && period.to) {
      banner.className = 'vt-alert vt-alert--info';
      banner.innerHTML = '<div><strong>Reporting Period:</strong> <span>' + esc(period.from) + ' to ' + esc(period.to) +
        ' (' + esc(period.timezone || 'Asia/Kolkata') + ') · Attribution: <strong>' + esc(data.attribution_view || 'primary') + '</strong>' +
        (period.includes_today ? ' · Includes partial today data' : '') + '</span></div>';
      banner.hidden = false;
    }

    document.querySelectorAll('[data-p4-kpi]').forEach(function (card) {
      var id = card.getAttribute('data-p4-kpi');
      var m = metrics[id];
      var valEl = card.querySelector('[data-kpi-val]');
      var badgeEl = card.querySelector('[data-kpi-badge]');
      var deltaEl = card.querySelector('[data-kpi-prev]');
      var noteEl = card.querySelector('.vt-kpi-note');
      var infoBtn = card.querySelector('[data-kpi-info-toggle]');

      if (!m) {
        if (valEl) { valEl.textContent = 'Unavailable'; valEl.classList.add('vt-kpi-val--muted'); }
        return;
      }

      var formatted = fmtMetricValue(m);
      if (valEl) {
        valEl.textContent = formatted;
        valEl.classList.toggle('vt-kpi-val--muted', formatted === 'Unavailable');
      }
      card.classList.toggle('vt-kpi-card--unavailable', formatted === 'Unavailable');

      var b = stateBadge(m.state);
      if (badgeEl) {
        badgeEl.textContent = b[0];
        badgeEl.className = 'vt-badge vt-badge--' + b[1];
      }
      if (deltaEl) {
        deltaEl.textContent = fmtDelta(comparisons[id]);
      }

      var def = defs[id] || {};
      var tipParts = [];
      if (def.formula) tipParts.push('Formula: ' + def.formula);
      if (m.source) tipParts.push('Source: ' + m.source);
      if (m.attribution_basis) {
        var basisLabel = typeof m.attribution_basis === 'object'
          ? (m.attribution_basis.mode || m.attribution_basis.period || '')
          : m.attribution_basis;
        if (basisLabel) tipParts.push('Basis: ' + String(basisLabel).replace(/_/g, ' '));
      }
      if (m.freshness_utc) tipParts.push('Freshness: ' + m.freshness_utc + ' UTC');
      if (id === 'reach' && formatted === 'Unavailable') {
        tipParts.push('Multi-day aggregate reach is unavailable because daily reach cannot be summed across days.');
      } else if (m.reason) {
        tipParts.push('Note: ' + String(m.reason).replace(/_/g, ' '));
      }
      var tip = tipParts.join(' · ');
      if (noteEl && tip) noteEl.textContent = tip;
      if (infoBtn && tip) infoBtn.setAttribute('title', tip);
    });

    // New vs Returning Customers Doughnut
    var custCard = document.getElementById('vt-p4-cust-chart-card');
    var custCanvas = document.getElementById('vt-p4-cust-chart');
    if (custCard && custCanvas && window.VTMetaCharts) {
      var nVal = metrics.new_purchasing_customers && metrics.new_purchasing_customers.value;
      var rVal = metrics.returning_purchasing_customers && metrics.returning_purchasing_customers.value;
      if (nVal == null || rVal == null) {
        custCard.setAttribute('data-state', 'unavailable');
      } else if (Number(nVal) + Number(rVal) <= 0) {
        custCard.setAttribute('data-state', 'empty');
      } else {
        custCard.setAttribute('data-state', 'ready');
        window.VTMetaCharts.renderDoughnutChart(
          custCanvas,
          ['New Customers', 'Returning Customers'],
          [Number(nVal), Number(rVal)],
          custCard.querySelector('[data-chart-legend]'),
          220
        );
      }
    }
  }

  function renderTrendCharts(groupsData) {
    var rows = ((groupsData && groupsData.groups && groupsData.groups.rows) || []).slice().reverse();
    var labels = rows.map(function (r) { return r.report_date; });

    function drawTrend(cardId, canvasId, metricKey, seriesLabel) {
      var card = document.getElementById(cardId);
      var canvas = document.getElementById(canvasId);
      if (!card || !canvas || !window.VTMetaCharts) return;
      var vals = rows.map(function (r) {
        var m = r.metrics && r.metrics[metricKey];
        return m && m.value != null ? Number(m.value) : null;
      });
      if (!labels.length) {
        card.setAttribute('data-state', 'empty');
      } else if (vals.every(function (v) { return v === null; })) {
        card.setAttribute('data-state', 'unavailable');
      } else {
        card.setAttribute('data-state', 'ready');
        window.VTMetaCharts.renderBarChart(
          canvas,
          labels,
          vals,
          seriesLabel,
          card.querySelector('.vt-chart-tooltip'),
          card.querySelector('[data-chart-legend]'),
          220
        );
      }
    }

    drawTrend('vt-p4-spend-chart-card', 'vt-p4-spend-chart', 'spend', 'Ad Spend');

    var effSel = document.getElementById('vt-p4-eff-metric');
    var effKey = (effSel && effSel.value) || 'link_ctr';
    drawTrend('vt-p4-eff-chart-card', 'vt-p4-eff-chart', effKey, effSel ? effSel.options[effSel.selectedIndex].text : 'CTR (%)');

    var convSel = document.getElementById('vt-p4-conv-metric');
    var convKey = (convSel && convSel.value) || 'meta_roas';
    drawTrend('vt-p4-conv-chart-card', 'vt-p4-conv-chart', convKey, convSel ? convSel.options[convSel.selectedIndex].text : 'Meta ROAS');
  }

  function loadOverview() {
    var request = ++requestVersion;
    var periodEl = document.getElementById('vt-p4-period');
    var attrEl = document.getElementById('vt-p4-attr');
    var fromEl = document.getElementById('vt-filter-from');
    var toEl = document.getElementById('vt-filter-to');

    var params = {
      period: (periodEl && periodEl.value) || 'last_7_days',
      attribution_view: (attrEl && attrEl.value) || 'primary'
    };
    if (params.period === 'custom') {
      if (!fromEl || !toEl || !fromEl.value || !toEl.value) return;
      params.from = fromEl.value;
      params.to = toEl.value;
    }

    var defPromise = defsCache ? Promise.resolve(defsCache) : fetchKpi({ report: 'definitions' }).then(function (d) { defsCache = d; return d; });
    defPromise.then(function () {
      return Promise.all([
        fetchKpi(Object.assign({ report: 'overview' }, params)),
        fetchKpi(Object.assign({ report: 'groups', group_by: 'date', level: 'account', dataset: 'base' }, params))
      ]);
    }).then(function (res) {
      if (request !== requestVersion) return;
      latestTrend = res[1];
      renderOverviewKpis(res[0]);
      renderTrendCharts(latestTrend);
      var effSel = document.getElementById('vt-p4-eff-metric');
      var convSel = document.getElementById('vt-p4-conv-metric');
      if (effSel && !effSel.dataset.bound) {
        effSel.dataset.bound = '1';
        effSel.addEventListener('change', function () { renderTrendCharts(latestTrend); });
      }
      if (convSel && !convSel.dataset.bound) {
        convSel.dataset.bound = '1';
        convSel.addEventListener('change', function () { renderTrendCharts(latestTrend); });
      }
    }).catch(function (err) {
      if (request !== requestVersion) return;
      var banner = document.getElementById('vt-kpi-scope-banner');
      if (banner) {
        banner.className = 'vt-alert vt-alert--warn';
        banner.textContent = err.message || 'KPI report unavailable.';
        banner.hidden = false;
      }
    });
  }

  document.addEventListener('DOMContentLoaded', function () {
    root = document.querySelector('.meta-marketing');
    if (!root) return;
    kpiUrl = root.getAttribute('data-kpi-url') || '';
    if (!kpiUrl) return;
    if (root.getAttribute('data-active-page') !== 'overview') return;

    var periodEl = document.getElementById('vt-p4-period');
    var attrEl = document.getElementById('vt-p4-attr');
    var applyBtn = document.getElementById('vt-p4-apply');
    if (periodEl) periodEl.addEventListener('change', function () { if (periodEl.value !== 'custom') loadOverview(); });
    if (attrEl) attrEl.addEventListener('change', loadOverview);
    if (applyBtn) applyBtn.addEventListener('click', loadOverview);

    loadOverview();
  });
})();
