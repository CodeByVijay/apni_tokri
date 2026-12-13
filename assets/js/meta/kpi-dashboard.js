(function () {
  'use strict';

  var root = null;
  var kpiUrl = '';
  var reportUrl = '';
  var financeUrl = '';
  var defsCache = null;
  var latestOverview = null;
  var latestTrend = null;
  var latestWebFunnel = null;
  var latestPartner = null;
  var activeTab = 'combined';
  var requestVersion = 0;

  function esc(s) {
    var d = document.createElement('div');
    d.textContent = s === null || s === undefined ? '' : String(s);
    return d.innerHTML;
  }

  function fetchJson(url, params) {
    var qs = new URLSearchParams(params || {});
    return fetch(url + '?' + qs.toString(), {
      headers: { Accept: 'application/json' },
      credentials: 'same-origin'
    }).then(function (r) {
      return r.json().then(function (json) {
        if (!r.ok || !json || !json.success) {
          throw new Error((json && json.error && json.error.message) || (json && json.message) || 'Report unavailable.');
        }
        return json.data;
      });
    });
  }

  function fetchKpi(params) {
    return fetchJson(kpiUrl, params);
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

  function fmtInr(v) {
    if (v === null || v === undefined || !Number.isFinite(Number(v))) return 'Unavailable';
    return '₹' + Number(v).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }

  function fmtCount(v) {
    if (v === null || v === undefined || !Number.isFinite(Number(v))) return 'Unavailable';
    return Number(v).toLocaleString('en-IN');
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
      calculation_unavailable: ['Unavailable', 'neutral'],
      not_connected: ['Not Connected', 'neutral']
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

  function setCardState(card, valueText, badgeLabel, badgeType, subText, unavailable) {
    if (!card) return;
    var valEl = card.querySelector('[data-kpi-val]');
    var badgeEl = card.querySelector('[data-kpi-badge]');
    var deltaEl = card.querySelector('[data-kpi-prev]');
    if (valEl) {
      valEl.textContent = valueText;
      valEl.classList.toggle('vt-kpi-val--muted', !!unavailable);
    }
    if (badgeEl) {
      badgeEl.textContent = badgeLabel;
      badgeEl.className = 'vt-badge vt-badge--' + (badgeType || 'neutral');
    }
    if (deltaEl && subText !== undefined) {
      deltaEl.textContent = subText;
    }
    card.classList.toggle('vt-kpi-card--unavailable', !!unavailable);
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
      var noteEl = card.querySelector('.vt-kpi-note');
      var infoBtn = card.querySelector('[data-kpi-info-toggle]');

      if (!m) {
        setCardState(card, 'Unavailable', 'Unavailable', 'neutral', '', true);
        return;
      }

      var formatted = fmtMetricValue(m);
      var b = stateBadge(m.state);
      setCardState(card, formatted, b[0], b[1], fmtDelta(comparisons[id]), formatted === 'Unavailable');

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
  }

  function renderWebFunnel(funnelData) {
    var stageLabels = {
      eligible_sessions: 'Website Sessions',
      product_view: 'Product Views',
      add_to_cart: 'Add to Cart',
      checkout_started: 'Initiate Checkout',
      payment_initiated: 'Payment Initiated',
      paid_session: 'Completed Purchases'
    };

    var stages = (funnelData && funnelData.funnel) || [];
    var stageMap = {};
    stages.forEach(function (s) { stageMap[s.stage] = s; });

    document.querySelectorAll('[data-web-funnel-kpi]').forEach(function (card) {
      var key = card.getAttribute('data-web-funnel-kpi');
      var st = stageMap[key];
      if (!funnelData || !st || st.count === null || st.count === undefined) {
        setCardState(card, 'Unavailable', 'Unavailable', 'neutral', 'No eligible sessions in range', true);
        return;
      }
      var sub = st.rate !== null && st.rate !== undefined ? (Number(st.rate).toFixed(1) + '% step rate') : '';
      setCardState(card, fmtCount(st.count), 'Observed', 'good', sub, false);
    });

    var container = document.getElementById('vt-w-funnel-bars');
    if (!container) return;
    var visibleStages = stages.filter(function (s) { return stageLabels[s.stage]; });
    if (!funnelData || !visibleStages.length || visibleStages.every(function (s) { return s.count === null; })) {
      container.innerHTML = '<div class="vt-chart-state vt-chart-state--empty" style="display:flex;">' +
        '<strong>No consented funnel sessions in period</strong>' +
        '<span>Storefront funnel stages appear once consented visits are recorded.</span></div>';
      return;
    }

    var maxCount = Math.max.apply(null, visibleStages.map(function (s) { return Number(s.count || 0); }).concat([1]));
    container.innerHTML = visibleStages.map(function (s) {
      var cnt = Number(s.count || 0);
      var w = Math.max(4, Math.round((cnt / maxCount) * 100));
      var rateTxt = (s.rate !== null && s.rate !== undefined) ? (Number(s.rate).toFixed(1) + '%') : '—';
      return '<div class="vt-funnel-row">' +
        '<div><strong>' + esc(stageLabels[s.stage]) + '</strong></div>' +
        '<div class="vt-funnel-bar-bg"><div class="vt-funnel-bar-fill" style="width:' + w + '%;">' + esc(fmtCount(cnt)) + '</div></div>' +
        '<div>' + esc(fmtCount(cnt)) + '</div>' +
        '<div style="color:var(--vt-muted);">' + esc(rateTxt) + '</div>' +
      '</div>';
    }).join('');
  }

  function renderPartnerDashboard(partnerData) {
    var f = (partnerData && partnerData.funnel) || {};
    var gm = (partnerData && partnerData.generated_orders && partnerData.generated_orders.metrics) || {};
    var mVal = function (obj) { return (obj && typeof obj === 'object' && 'value' in obj) ? obj.value : obj; };

    var reg = mVal(f.registrations);
    var app = mVal(f.approvals);
    var act = mVal(f.activations);
    var currAct = mVal(f.currently_active);
    var firstOrd = mVal(f.first_credited_order);
    var r2a = mVal(f.registration_to_activation_rate);

    var ordM = gm.verified_paid_orders || null;
    var revM = gm.net_revenue || null;

    var cardsMap = {
      registrations: reg !== null && reg !== undefined
        ? [fmtCount(reg), 'Observed', 'good', 'Cohort by registration date', false]
        : ['Unavailable', 'Unavailable', 'neutral', 'Partner data unavailable', true],
      approvals: app !== null && app !== undefined
        ? [fmtCount(app), 'Observed', 'good', 'Approved in observation window', false]
        : ['Unavailable', 'Unavailable', 'neutral', 'Partner data unavailable', true],
      currently_active: currAct !== null && currAct !== undefined
        ? [fmtCount(currAct), 'Active', 'good', 'Activated in cohort: ' + fmtCount(act), false]
        : ['Unavailable', 'Unavailable', 'neutral', 'Partner data unavailable', true],
      active_rate: r2a !== null && r2a !== undefined
        ? [Number(r2a).toFixed(1) + '%', 'Observed', 'good', 'Registration to activation rate', false]
        : ['Unavailable', 'Unavailable', 'neutral', 'No registrations in cohort', true],
      partner_orders: ordM && ordM.value !== null && ordM.value !== undefined
        ? [fmtCount(ordM.value), stateBadge(ordM.state)[0], stateBadge(ordM.state)[1], 'Verified partner-attributed orders', false]
        : ['Unavailable', 'Unavailable', 'neutral', 'Partner order attribution unavailable', true],
      partner_revenue: revM && revM.value !== null && revM.value !== undefined
        ? [fmtInr(revM.value), stateBadge(revM.state)[0], stateBadge(revM.state)[1], 'Refund-adjusted partner revenue', false]
        : ['Unavailable', 'Unavailable', 'neutral', 'Partner revenue unavailable', true]
    };

    document.querySelectorAll('[data-partner-kpi]').forEach(function (card) {
      var id = card.getAttribute('data-partner-kpi');
      if (cardsMap[id]) {
        var c = cardsMap[id];
        setCardState(card, c[0], c[1], c[2], c[3], c[4]);
      }
    });

    // Partner Funnel Bars
    var pFunnelEl = document.getElementById('vt-p-funnel-bars');
    if (pFunnelEl) {
      if (!partnerData || reg === null || reg === undefined) {
        pFunnelEl.innerHTML = '<div class="vt-chart-state vt-chart-state--unavailable" style="display:flex;">' +
          '<strong>Partner funnel unavailable</strong>' +
          '<span>Partner Hub recruitment data could not be loaded for this period.</span></div>';
      } else {
        var pStages = [
          ['Registration Completed', Number(reg || 0)],
          ['Partner Approval', Number(app || 0)],
          ['Partner Activation', Number(act || 0)],
          ['First Partner Order', Number(firstOrd || 0)]
        ];
        var pMax = Math.max.apply(null, pStages.map(function (x) { return x[1]; }).concat([1]));
        pFunnelEl.innerHTML = pStages.map(function (st) {
          var w = st[1] > 0 ? Math.max(4, Math.round((st[1] / pMax) * 100)) : 0;
          var pct = Number(reg || 0) > 0 ? ((st[1] / Number(reg)) * 100).toFixed(1) + '%' : '0.0%';
          return '<div class="vt-funnel-row">' +
            '<div><strong>' + esc(st[0]) + '</strong></div>' +
            '<div class="vt-funnel-bar-bg"><div class="vt-funnel-bar-fill" style="width:' + w + '%;background:linear-gradient(90deg,#e88325 0%,#f5a623 100%);">' + esc(fmtCount(st[1])) + '</div></div>' +
            '<div>' + esc(fmtCount(st[1])) + '</div>' +
            '<div style="color:var(--vt-muted);">' + esc(pct) + '</div>' +
          '</div>';
        }).join('');
      }
    }

    // Approved vs Pending Partners Doughnut
    var mixCard = document.getElementById('vt-p-mix-chart-card');
    var mixCanvas = document.getElementById('vt-p-mix-chart');
    if (mixCard && mixCanvas && window.VTMetaCharts) {
      if (!partnerData || reg === null || reg === undefined) {
        mixCard.setAttribute('data-state', 'unavailable');
      } else if (Number(reg) <= 0) {
        mixCard.setAttribute('data-state', 'empty');
      } else {
        var approved = Number(app || 0);
        var pending = Math.max(0, Number(reg) - approved);
        mixCard.setAttribute('data-state', 'ready');
        if (!mixCard.closest('[hidden]')) {
          window.VTMetaCharts.renderDoughnutChart(
            mixCanvas,
            ['Approved Partners', 'Pending / Unapproved'],
            [approved, pending],
            mixCard.querySelector('[data-chart-legend]'),
            230
          );
        }
      }
    }
  }

  function renderCombinedOverview(overviewData, partnerData) {
    var metrics = (overviewData && overviewData.current && overviewData.current.metrics) || {};
    var f = (partnerData && partnerData.funnel) || {};
    var gm = (partnerData && partnerData.generated_orders && partnerData.generated_orders.metrics) || {};
    var mVal = function (obj) { return (obj && typeof obj === 'object' && 'value' in obj) ? obj.value : obj; };

    var webSpendM = metrics.spend || {};
    var webCustM = metrics.new_purchasing_customers || {};
    var webOrdersM = metrics.attributed_paid_orders || {};
    var webRevM = metrics.attributed_net_revenue || {};
    var webRoasM = metrics.website_net_roas || {};

    var pRegs = mVal(f.registrations);
    var pActive = mVal(f.currently_active);
    var pOrders = gm.verified_paid_orders ? gm.verified_paid_orders.value : null;
    var pRev = gm.net_revenue ? gm.net_revenue.value : null;

    var webOrdersVal = webOrdersM.value !== null && webOrdersM.value !== undefined ? Number(webOrdersM.value) : null;
    var pOrdersVal = pOrders !== null && pOrders !== undefined ? Number(pOrders) : null;
    var totalOrders = (webOrdersVal !== null || pOrdersVal !== null)
      ? ((webOrdersVal || 0) + (pOrdersVal || 0))
      : null;

    var webRevVal = webRevM.value !== null && webRevM.value !== undefined ? Number(webRevM.value) : null;
    var pRevVal = pRev !== null && pRev !== undefined ? Number(pRev) : null;
    var totalRev = (webRevVal !== null || pRevVal !== null)
      ? ((webRevVal || 0) + (pRevVal || 0))
      : null;

    var combMap = {
      total_spend: webSpendM.value !== null && webSpendM.value !== undefined
        ? [fmtMetricValue(webSpendM), stateBadge(webSpendM.state)[0], stateBadge(webSpendM.state)[1], 'Website Meta spend (Partner spend not connected)', false]
        : ['Unavailable', 'Unavailable', 'neutral', 'Meta spend unavailable', true],
      total_customers: webCustM.value !== null && webCustM.value !== undefined
        ? [fmtCount(webCustM.value), stateBadge(webCustM.state)[0], stateBadge(webCustM.state)[1], 'New verified storefront customers', false]
        : ['Unavailable', 'Unavailable', 'neutral', 'Customer data unavailable', true],
      total_partner_regs: pRegs !== null && pRegs !== undefined
        ? [fmtCount(pRegs), 'Observed', 'good', 'Partner Hub registrations completed', false]
        : ['Unavailable', 'Unavailable', 'neutral', 'Partner data unavailable', true],
      active_partners: pActive !== null && pActive !== undefined
        ? [fmtCount(pActive), 'Active', 'good', 'Currently active partners', false]
        : ['Unavailable', 'Unavailable', 'neutral', 'Partner data unavailable', true],
      total_orders: totalOrders !== null
        ? [fmtCount(totalOrders), 'Combined', 'good', 'Web: ' + fmtCount(webOrdersVal) + ' · Partner: ' + fmtCount(pOrdersVal), false]
        : ['Unavailable', 'Unavailable', 'neutral', 'Order metrics unavailable', true],
      total_revenue: totalRev !== null
        ? [fmtInr(totalRev), 'Combined', 'good', 'Web: ' + fmtInr(webRevVal) + ' · Partner: ' + fmtInr(pRevVal), false]
        : ['Unavailable', 'Unavailable', 'neutral', 'Revenue metrics unavailable', true],
      overall_roas: (webRoasM.value !== null && webRoasM.value !== undefined && Number(webSpendM.value || 0) > 0)
        ? [fmtMetricValue(webRoasM), stateBadge(webRoasM.state)[0], stateBadge(webRoasM.state)[1], 'Based on verified Website spend & net revenue', false]
        : ['Unavailable', 'Unavailable', 'neutral', 'Requires reliable spend data', true]
    };

    document.querySelectorAll('[data-comb-kpi]').forEach(function (card) {
      var id = card.getAttribute('data-comb-kpi');
      if (combMap[id]) {
        var c = combMap[id];
        setCardState(card, c[0], c[1], c[2], c[3], c[4]);
      }
    });

    // Comparison Cards
    var setCmp = function (attr, key, val) {
      var el = document.querySelector('[' + attr + '="' + key + '"]');
      if (el) el.textContent = val;
    };
    setCmp('data-cmp-web', 'spend', fmtMetricValue(webSpendM));
    setCmp('data-cmp-web', 'orders', fmtCount(webOrdersVal));
    setCmp('data-cmp-web', 'customers', fmtCount(webCustM.value));
    setCmp('data-cmp-web', 'revenue', fmtInr(webRevVal) + (webRoasM.value != null ? (' (' + fmtMetricValue(webRoasM) + ')') : ''));

    setCmp('data-cmp-partner', 'registrations', fmtCount(pRegs));
    setCmp('data-cmp-partner', 'active', fmtCount(pActive));
    setCmp('data-cmp-partner', 'orders', fmtCount(pOrdersVal));
    setCmp('data-cmp-partner', 'revenue', fmtInr(pRevVal));

    // Revenue Share Split Bar
    var webShare = Math.max(0, webRevVal || 0);
    var partnerShare = Math.max(0, pRevVal || 0);
    var sumShare = webShare + partnerShare;
    var webBar = document.getElementById('vt-split-web-bar');
    var pBar = document.getElementById('vt-split-partner-bar');
    var webLbl = document.getElementById('vt-split-web-label');
    var pLbl = document.getElementById('vt-split-partner-label');

    if (sumShare > 0) {
      var webPct = (webShare / sumShare) * 100;
      var pPct = 100 - webPct;
      if (webBar) webBar.style.width = webPct.toFixed(1) + '%';
      if (pBar) pBar.style.width = pPct.toFixed(1) + '%';
      if (webLbl) webLbl.textContent = 'Website: ' + fmtInr(webShare) + ' (' + webPct.toFixed(1) + '%)';
      if (pLbl) pLbl.textContent = 'Partner Hub: ' + fmtInr(partnerShare) + ' (' + pPct.toFixed(1) + '%)';
    } else {
      if (webBar) webBar.style.width = '0%';
      if (pBar) pBar.style.width = '0%';
      if (webLbl) webLbl.textContent = 'Website: ' + fmtInr(webRevVal);
      if (pLbl) pLbl.textContent = 'Partner Hub: ' + fmtInr(pRevVal);
    }
  }

  function renderTrendCharts(groupsData, overviewData) {
    var rows = ((groupsData && groupsData.groups && groupsData.groups.rows) || []).slice().reverse();
    var labels = rows.map(function (r) { return r.report_date; });
    var metrics = (overviewData && overviewData.current && overviewData.current.metrics) || {};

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
        if (!card.closest('[hidden]')) {
          window.VTMetaCharts.renderBarChart(
            canvas,
            labels,
            vals,
            seriesLabel,
            card.querySelector('.vt-chart-tooltip'),
            card.querySelector('[data-chart-legend]'),
            230
          );
        }
      }
    }

    drawTrend('vt-p4-spend-chart-card', 'vt-p4-spend-chart', 'spend', 'Ad Spend');
    drawTrend('vt-w-rev-chart-card', 'vt-w-rev-chart', 'attributed_net_revenue', 'Net Revenue');

    var effSel = document.getElementById('vt-p4-eff-metric');
    var effKey = (effSel && effSel.value) || 'link_ctr';
    drawTrend('vt-p4-eff-chart-card', 'vt-p4-eff-chart', effKey, effSel ? effSel.options[effSel.selectedIndex].text : 'CTR (%)');

    var convSel = document.getElementById('vt-p4-conv-metric');
    var convKey = (convSel && convSel.value) || 'meta_roas';
    drawTrend('vt-p4-conv-chart-card', 'vt-p4-conv-chart', convKey, convSel ? convSel.options[convSel.selectedIndex].text : 'Meta ROAS');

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
        if (!custCard.closest('[hidden]')) {
          window.VTMetaCharts.renderDoughnutChart(
            custCanvas,
            ['New Customers', 'Returning Customers'],
            [Number(nVal), Number(rVal)],
            custCard.querySelector('[data-chart-legend]'),
            230
          );
        }
      }
    }
  }

  function switchTab(tabName) {
    activeTab = tabName;
    document.querySelectorAll('.vt-channel-tab[data-vt-tab]').forEach(function (btn) {
      var isTarget = btn.getAttribute('data-vt-tab') === tabName;
      btn.classList.toggle('is-active', isTarget);
      btn.setAttribute('aria-selected', isTarget ? 'true' : 'false');
    });
    ['combined', 'website', 'partner'].forEach(function (name) {
      var panel = document.getElementById('vt-panel-' + name);
      if (panel) panel.hidden = (name !== tabName);
    });
    // Redraw canvases that were previously inside hidden panels
    if (tabName === 'website' && latestTrend && latestOverview) {
      renderTrendCharts(latestTrend, latestOverview);
    } else if (tabName === 'partner' && latestPartner) {
      renderPartnerDashboard(latestPartner);
    }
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

    var partnerParams = { report: 'partner_acquisition', period: params.period, observation_days: '30' };
    if (params.period === 'custom') {
      partnerParams.from = params.from;
      partnerParams.to = params.to;
    }

    var defPromise = defsCache ? Promise.resolve(defsCache) : fetchKpi({ report: 'definitions' }).then(function (d) { defsCache = d; return d; });
    defPromise.then(function () {
      var partnerPromise = financeUrl
        ? fetchJson(financeUrl, partnerParams).catch(function () { return null; })
        : Promise.resolve(null);

      return Promise.all([
        fetchKpi(Object.assign({ report: 'overview' }, params)),
        fetchKpi(Object.assign({ report: 'groups', group_by: 'date', level: 'account', dataset: 'base' }, params)),
        partnerPromise
      ]);
    }).then(function (res) {
      if (request !== requestVersion) return;
      latestOverview = res[0];
      latestTrend = res[1];
      latestPartner = res[2];

      renderOverviewKpis(latestOverview);
      renderTrendCharts(latestTrend, latestOverview);
      renderPartnerDashboard(latestPartner);
      renderCombinedOverview(latestOverview, latestPartner);

      var period = (latestOverview && latestOverview.periods && latestOverview.periods.current) || {};
      if (reportUrl && period.from && period.to) {
        fetchJson(reportUrl, { report: 'funnel', from: period.from, to: period.to })
          .then(function (funnelData) {
            if (request !== requestVersion) return;
            latestWebFunnel = funnelData;
            renderWebFunnel(latestWebFunnel);
          })
          .catch(function () {
            if (request !== requestVersion) return;
            renderWebFunnel(null);
          });
      } else {
        renderWebFunnel(null);
      }

      var effSel = document.getElementById('vt-p4-eff-metric');
      var convSel = document.getElementById('vt-p4-conv-metric');
      if (effSel && !effSel.dataset.bound) {
        effSel.dataset.bound = '1';
        effSel.addEventListener('change', function () { renderTrendCharts(latestTrend, latestOverview); });
      }
      if (convSel && !convSel.dataset.bound) {
        convSel.dataset.bound = '1';
        convSel.addEventListener('change', function () { renderTrendCharts(latestTrend, latestOverview); });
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
    reportUrl = root.getAttribute('data-report-url') || '';
    financeUrl = root.getAttribute('data-finance-url') || '';
    if (!kpiUrl) return;
    if (root.getAttribute('data-active-page') !== 'overview') return;

    document.querySelectorAll('.vt-channel-tab[data-vt-tab]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        switchTab(btn.getAttribute('data-vt-tab'));
      });
    });

    document.querySelectorAll('[data-vt-switch-tab]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        switchTab(btn.getAttribute('data-vt-switch-tab'));
        window.scrollTo({ top: 0, behavior: 'smooth' });
      });
    });

    var periodEl = document.getElementById('vt-p4-period');
    var attrEl = document.getElementById('vt-p4-attr');
    var applyBtn = document.getElementById('vt-p4-apply');
    if (periodEl) periodEl.addEventListener('change', function () { if (periodEl.value !== 'custom') loadOverview(); });
    if (attrEl) attrEl.addEventListener('change', loadOverview);
    if (applyBtn) applyBtn.addEventListener('click', loadOverview);

    loadOverview();
  });
})();
