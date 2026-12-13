(function () {
  'use strict';

  var root = null;
  var apiBase = '';

  function isoDate(d) {
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
  }

  function defaultDates(days) {
    var end = new Date();
    var start = new Date();
    start.setDate(end.getDate() - (days - 1));
    return { from: isoDate(start), to: isoDate(end) };
  }

  function esc(str) {
    var d = document.createElement('div');
    d.textContent = str === null || str === undefined ? '' : String(str);
    return d.innerHTML;
  }

  function fmtNum(v) {
    if (v === null || v === undefined) return 'Unavailable';
    return Number(v).toLocaleString('en-IN');
  }

  function fmtInr(v) {
    if (v === null || v === undefined) return 'Unavailable';
    return '₹' + Number(v).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }

  function fmtPct(v) {
    if (v === null || v === undefined) return 'Unavailable';
    return Number(v).toFixed(2) + '%';
  }

  function fetchReport(report, params) {
    var qs = new URLSearchParams(params || {});
    qs.set('report', report);
    return fetch(apiBase + '?' + qs.toString(), {
      headers: { Accept: 'application/json' },
      credentials: 'same-origin'
    }).then(function (r) {
      return r.json().then(function (json) {
        if (!r.ok || !json || !json.success) {
          var err = new Error((json && (json.error || json.message)) || 'Could not load website report.');
          err.code = (json && json.code) || 'error';
          throw err;
        }
        return json.data;
      });
    });
  }

  function setStatusBanner(data) {
    var banner = document.getElementById('vt-analytics-availability');
    var freshness = document.getElementById('vt-data-freshness');
    if (freshness && data && data.generated_at_utc) {
      freshness.textContent = 'Updated: ' + data.generated_at_utc.replace('T', ' ').slice(0, 19) + ' UTC · Currency: ' + (data.currency || 'INR');
    }
    if (!banner || !data) return;

    if (!data.analytics_enabled) {
      banner.className = 'vt-alert vt-alert--warn';
      banner.innerHTML = '<div><strong>Website Measurement Disabled:</strong> <span>Turn on consented website analytics in Website Measurement Settings to begin collecting session, funnel, and attribution data.</span></div>' +
        '<a href="' + esc(root.getAttribute('data-settings-url') || '#') + '" class="vt-btn vt-btn--primary vt-btn--sm">Enable Website Measurement</a>';
      banner.hidden = false;
    } else if (data.status === 'unavailable') {
      banner.className = 'vt-alert vt-alert--info';
      banner.innerHTML = '<div><strong>No Eligible Data Yet:</strong> <span>Website measurement is enabled, but no consented sessions were recorded in the selected date range.</span></div>';
      banner.hidden = false;
    } else {
      banner.className = 'vt-alert vt-alert--info';
      banner.innerHTML = '<div><strong>Consented Measurement Scope:</strong> <span>Metrics reflect consented website journeys and verified live INR gateway captures.</span></div>';
      banner.hidden = false;
    }
  }

  function setErrorBanner(err) {
    var banner = document.getElementById('vt-analytics-availability');
    var freshness = document.getElementById('vt-data-freshness');
    if (freshness) freshness.textContent = 'Unavailable';
    if (banner) {
      banner.className = 'vt-alert vt-alert--warn';
      banner.innerHTML = '<div><strong>Website Analytics Unavailable:</strong> <span>' + esc(err.message || 'Unable to load website analytics.') + '</span></div>';
      banner.hidden = false;
    }
    document.querySelectorAll('[data-live-kpi]').forEach(function (card) {
      setKpi(card.getAttribute('data-live-kpi'), 'Unavailable', '', 'Unavailable', 'neutral');
    });
    document.querySelectorAll('.vt-chart-card').forEach(function (card) {
      card.setAttribute('data-state', 'unavailable');
    });
    var funnelBars = document.getElementById('vt-funnel-bars');
    if (funnelBars) {
      funnelBars.innerHTML = '<div class="vt-empty-state"><strong>Funnel data unavailable</strong><br><span>' + esc(err.message || '') + '</span></div>';
    }
    ['vt-observed-stages-body', 'vt-quote-outcomes-body', 'vt-diag-delivery-body', 'vt-diag-checkout-body', 'vt-diag-payment-body', 'vt-orders-body', 'vt-products-body', 'vt-landings-body'].forEach(function (id) {
      var tb = document.getElementById(id);
      if (tb) tb.innerHTML = '<tr><td colspan="12">Unavailable</td></tr>';
    });
  }

  function getRangeParams() {
    var fromEl = document.getElementById('vt-filter-from');
    var toEl = document.getElementById('vt-filter-to');
    var def = defaultDates(7);
    return {
      from: (fromEl && fromEl.value) || def.from,
      to: (toEl && toEl.value) || def.to
    };
  }

  function initDateControls(onChange) {
    var presetEl = document.getElementById('vt-filter-preset');
    var fromEl = document.getElementById('vt-filter-from');
    var toEl = document.getElementById('vt-filter-to');
    var applyBtn = document.getElementById('vt-filter-apply');
    if (!fromEl || !toEl) return;

    var def = defaultDates(7);
    if (!fromEl.value) fromEl.value = def.from;
    if (!toEl.value) toEl.value = def.to;

    if (presetEl) {
      presetEl.addEventListener('change', function () {
        var days = parseInt(presetEl.value, 10);
        if (!days) return;
        var d = defaultDates(days);
        fromEl.value = d.from;
        toEl.value = d.to;
        onChange();
      });
    }
    if (applyBtn) applyBtn.addEventListener('click', onChange);
  }

  function setKpi(id, valueText, prevText, statusLabel, statusType) {
    var card = document.querySelector('[data-live-kpi="' + id + '"]');
    if (!card) return;
    var valEl = card.querySelector('[data-kpi-val]');
    var prevEl = card.querySelector('[data-kpi-prev]');
    var badgeEl = card.querySelector('[data-kpi-badge]');
    if (valEl) {
      valEl.textContent = valueText;
      valEl.classList.toggle('vt-kpi-val--muted', valueText === 'Unavailable' || valueText === 'Disabled');
    }
    if (prevEl) prevEl.textContent = prevText ? ('Previous: ' + prevText) : '';
    if (badgeEl && statusLabel) {
      badgeEl.textContent = statusLabel;
      badgeEl.className = 'vt-badge vt-badge--' + (statusType || 'neutral');
    }
  }

  function loadOverview() {
    var range = getRangeParams();
    Promise.all([
      fetchReport('funnel', range),
      fetchReport('orders', Object.assign({ page: 1, page_size: 5 }, range))
    ]).then(function (res) {
      var funnel = res[0];
      var orders = res[1];
      setStatusBanner(funnel);

      var disabled = !funnel.analytics_enabled;
      var stageMap = {};
      (funnel.funnel || []).forEach(function (s) { stageMap[s.stage] = s.count; });
      var prevMap = {};
      ((funnel.previous && funnel.previous.funnel) || []).forEach(function (s) { prevMap[s.stage] = s.count; });

      var badgeLabel = disabled ? 'Disabled' : (funnel.status === 'unavailable' ? 'No Data' : 'Consented');
      var badgeType = disabled ? 'neutral' : (funnel.status === 'unavailable' ? 'neutral' : 'info');

      setKpi('visitors', disabled ? 'Disabled' : fmtNum(funnel.unique_visitors), funnel.previous ? fmtNum(funnel.previous.unique_visitors) : '', badgeLabel, badgeType);
      setKpi('sessions', disabled ? 'Disabled' : fmtNum(funnel.eligible_sessions), funnel.previous ? fmtNum(funnel.previous.eligible_sessions) : '', badgeLabel, badgeType);
      setKpi('product_viewers', disabled ? 'Disabled' : fmtNum(stageMap.product_view), prevMap.product_view !== undefined ? fmtNum(prevMap.product_view) : '', badgeLabel, badgeType);
      setKpi('cart_sessions', disabled ? 'Disabled' : fmtNum(stageMap.add_to_cart), prevMap.add_to_cart !== undefined ? fmtNum(prevMap.add_to_cart) : '', badgeLabel, badgeType);
      setKpi('checkout_sessions', disabled ? 'Disabled' : fmtNum(stageMap.checkout_started), prevMap.checkout_started !== undefined ? fmtNum(prevMap.checkout_started) : '', badgeLabel, badgeType);
      setKpi('conversion_rate', disabled ? 'Disabled' : fmtPct(funnel.overall_conversion_rate), funnel.previous ? fmtPct(funnel.previous.overall_conversion_rate) : '', badgeLabel, badgeType);

      var t = orders.totals || {};
      var pt = orders.previous || {};
      setKpi('paid_orders', fmtNum(t.paid_orders), fmtNum(pt.paid_orders), 'Verified', 'good');
      setKpi('purchasing_customers', fmtNum(t.purchasing_customers), '', 'Verified', 'good');
      setKpi('attributed_orders', fmtNum(t.attributed_orders), fmtNum(pt.attributed_orders), orders.attribution_enabled ? 'Attributed' : 'Attribution Off', orders.attribution_enabled ? 'info' : 'neutral');
      setKpi('attributed_sales', fmtInr(t.gross_paid_inr), fmtInr(pt.gross_paid_inr), 'Gross Paid', 'good');

      var chartCard = document.getElementById('vt-overview-funnel-chart-card');
      var canvas = document.getElementById('vt-overview-funnel-chart');
      if (chartCard && canvas && window.VTMetaCharts) {
        if (disabled || funnel.status === 'unavailable' || !(funnel.funnel || []).length) {
          chartCard.setAttribute('data-state', 'empty');
        } else {
          chartCard.setAttribute('data-state', 'ready');
          var labels = funnel.funnel.map(function (s) { return s.stage.replace(/_/g, ' '); });
          var vals = funnel.funnel.map(function (s) { return Number(s.count || 0); });
          window.VTMetaCharts.renderBarChart(canvas, labels, vals, 'Sessions', chartCard.querySelector('.vt-chart-tooltip'), chartCard.querySelector('[data-chart-legend]'), 220);
        }
      }
    }).catch(setErrorBanner);
  }

  function loadFunnelPage() {
    var range = getRangeParams();
    Promise.all([
      fetchReport('funnel', range),
      fetchReport('delivery', range),
      fetchReport('checkout', range),
      fetchReport('payment', range)
    ]).then(function (res) {
      var funnel = res[0], delivery = res[1], checkout = res[2], payment = res[3];
      setStatusBanner(funnel);

      var listEl = document.getElementById('vt-funnel-bars');
      var overallEl = document.getElementById('vt-funnel-overall');
      if (overallEl) {
        overallEl.textContent = 'Overall conversion: ' + fmtPct(funnel.overall_conversion_rate) +
          (funnel.followup_complete === false ? ' · Note: 7-day purchase follow-up window is still open for recent sessions.' : '');
      }
      if (listEl) {
        var rows = funnel.funnel || [];
        var maxCount = Math.max(1, Number((rows[0] && rows[0].count) || 1));
        if (!rows.length || funnel.status === 'unavailable') {
          listEl.innerHTML = '<div class="vt-empty-state"><strong>No sequential funnel sessions in this period.</strong></div>';
        } else {
          listEl.innerHTML = rows.map(function (r) {
            var c = Number(r.count || 0);
            var w = Math.max(4, Math.round((c / maxCount) * 100));
            return '<div class="vt-funnel-row"><strong>' + esc(r.stage.replace(/_/g, ' ')) + '</strong>' +
              '<div class="vt-funnel-bar-bg"><div class="vt-funnel-bar-fill" style="width:' + w + '%;">' + fmtNum(c) + '</div></div>' +
              '<span>Rate: ' + (r.rate === null ? '—' : fmtPct(r.rate)) + '</span>' +
              '<span style="color:var(--vt-muted);">Drop: ' + (r.drop === null ? '—' : fmtPct(r.drop)) + '</span></div>';
          }).join('');
        }
      }

      var obsBody = document.getElementById('vt-observed-stages-body');
      if (obsBody) {
        var obs = funnel.observed_stages || [];
        obsBody.innerHTML = obs.length
          ? obs.map(function (o) {
              return '<tr><td><strong>' + esc(o.event_name.replace(/_/g, ' ')) + '</strong></td><td>' + fmtNum(o.sessions) + '</td><td>' + fmtNum(o.visitors) + '</td></tr>';
            }).join('')
          : '<tr><td colspan="3">No independently observed stage events in this period.</td></tr>';
      }

      function renderDiag(tbodyId, events, emptyMsg) {
        var tb = document.getElementById(tbodyId);
        if (!tb) return;
        tb.innerHTML = (events && events.length)
          ? events.map(function (e) {
              return '<tr><td>' + esc(e.event_name.replace(/_/g, ' ')) + '</td><td>' + esc(e.reason || '—') + '</td><td>' + fmtNum(e.event_count) + '</td><td>' + fmtNum(e.sessions) + '</td></tr>';
            }).join('')
          : '<tr><td colspan="4">' + esc(emptyMsg) + '</td></tr>';
      }
      renderDiag('vt-diag-delivery-body', delivery.events, 'No delivery diagnostic events recorded.');
      renderDiag('vt-diag-checkout-body', checkout.events, 'No checkout diagnostic events recorded.');
      renderDiag('vt-diag-payment-body', payment.events, 'No payment diagnostic events recorded.');

      var quoteBody = document.getElementById('vt-quote-outcomes-body');
      if (quoteBody) {
        var qs = delivery.quote_outcomes || [];
        quoteBody.innerHTML = qs.length
          ? qs.map(function (q) {
              return '<tr><td>' + esc(q.zone_id || 'Default') + '</td><td>' + fmtInr((q.fee_paise || 0) / 100) + '</td><td>' + (q.free_delivery ? 'Yes' : 'No') + '</td><td>' + (q.minimum_met ? 'Yes' : 'No') + '</td><td>' + fmtNum(q.quoted_sessions) + '</td><td>' + fmtNum(q.progressed_sessions) + '</td><td>' + fmtNum(q.paid_sessions) + '</td></tr>';
            }).join('')
          : '<tr><td colspan="7">No delivery quote outcomes recorded in this period.</td></tr>';
      }
    }).catch(setErrorBanner);
  }

  var ordersPage = 1;
  function loadOrdersPage() {
    var range = getRangeParams();
    var form = document.getElementById('vt-orders-filters');
    var params = Object.assign({ page: ordersPage, page_size: 20 }, range);
    if (form) {
      new FormData(form).forEach(function (v, k) {
        if (String(v).trim() !== '') params[k] = String(v).trim();
      });
    }
    fetchReport('orders', params).then(function (data) {
      setStatusBanner(data);
      var t = data.totals || {};
      setKpi('ord_paid', fmtNum(t.paid_orders), '', 'Paid', 'good');
      setKpi('ord_attr', fmtNum(t.attributed_orders), '', 'Attributed', 'info');
      setKpi('ord_gross', fmtInr(t.gross_paid_inr), '', 'Gross INR', 'good');
      setKpi('ord_refund', fmtInr(t.confirmed_refund_inr), '', 'Refunds', 'warn');

      var tbody = document.getElementById('vt-orders-body');
      if (tbody) {
        var rows = data.rows || [];
        tbody.innerHTML = rows.length
          ? rows.map(function (r) {
              var lt = r.last_touch || {};
              var ft = r.first_touch || {};
              var tags = lt.tags || {};
              return '<tr>' +
                '<td><strong>#' + esc(r.order_id) + '</strong></td>' +
                '<td>' + esc((r.paid_at_utc || '').replace('T', ' ').slice(0, 16)) + '</td>' +
                '<td><span class="vt-badge vt-badge--neutral">' + esc(r.order_status) + '</span></td>' +
                '<td>' + esc(r.customer_type || '—') + '</td>' +
                '<td><strong>' + fmtInr(r.gross_paid_inr) + '</strong></td>' +
                '<td>' + fmtInr(r.confirmed_refund_inr) + '</td>' +
                '<td>' + esc(lt.source || '—') + ' / ' + esc(lt.medium || '—') + '</td>' +
                '<td>' + esc(tags.utm_campaign || tags.campaign_id || '—') + '</td>' +
                '<td>' + esc(tags.adset_id || '—') + ' / ' + esc(tags.ad_id || '—') + '</td>' +
                '<td>' + esc(ft.source || '—') + '</td>' +
                '<td>' + esc(r.device_category || '—') + '</td>' +
                '<td><span class="vt-badge vt-badge--info">' + esc(r.attribution_status) + '</span></td>' +
                '</tr>';
            }).join('')
          : '<tr><td colspan="12">No paid orders matched these filters.</td></tr>';
      }
      var pageLabel = document.getElementById('vt-orders-page-label');
      if (pageLabel) pageLabel.textContent = 'Page ' + data.page;
    }).catch(setErrorBanner);
  }

  var productsPage = 1;
  function loadProductsPage() {
    var range = getRangeParams();
    var groupEl = document.getElementById('vt-products-group');
    var groupBy = groupEl ? groupEl.value : 'product';
    var financeUrl = root ? (root.getAttribute('data-finance-url') || '') : '';
    var finPromise = financeUrl
      ? fetch(financeUrl + '?' + new URLSearchParams(Object.assign({ report: 'groups', group_by: groupBy, period: 'custom', page: 1, page_size: 100 }, range)).toString(), {
          headers: { Accept: 'application/json' },
          credentials: 'same-origin'
        }).then(function (r) { return r.ok ? r.json() : null; }).then(function (j) { return (j && j.success) ? j.data : null; }).catch(function () { return null; })
      : Promise.resolve(null);

    Promise.all([
      fetchReport('products', Object.assign({ group_by: groupBy, page: productsPage, page_size: 20 }, range)),
      finPromise
    ]).then(function (both) {
      var data = both[0];
      var finData = both[1];
      var finMap = {};
      (((finData && finData.groups && finData.groups.rows) || [])).forEach(function (fr) {
        finMap[String(fr.group_key)] = fr;
      });
      setStatusBanner(data);
      var tbody = document.getElementById('vt-products-body');
      var rows = data.rows || [];
      if (tbody) {
        var availBadge = function (st) {
          if (st === 'available') return '<span class="vt-badge vt-badge--good">Available</span>';
          if (st === 'out_of_stock') return '<span class="vt-badge vt-badge--warn">Out of Stock</span>';
          if (st === 'deleted_or_unknown') return '<span class="vt-badge vt-badge--neutral">Archived / Deleted</span>';
          return '<span class="vt-badge vt-badge--neutral">' + esc(st || 'Unavailable') + '</span>';
        };
        tbody.innerHTML = rows.length
          ? rows.map(function (r) {
              var name = r.product_name || ('Archived / Unknown Item #' + r.item_id);
              var thumb = r.thumbnail_url
                ? '<img src="' + esc(r.thumbnail_url) + '" alt="" style="width:36px;height:36px;object-fit:cover;border-radius:7px;border:1px solid var(--vt-line);flex-shrink:0;">'
                : '<span style="width:36px;height:36px;border-radius:7px;border:1px dashed var(--vt-line-strong);background:var(--vt-paper);display:inline-flex;align-items:center;justify-content:center;font-size:11px;color:var(--vt-muted);flex-shrink:0;">—</span>';
              var fr = finMap[String(r.item_id)] || null;
              var fm = (fr && fr.metrics) || {};
              var profHtml = '<span class="vt-badge vt-badge--neutral">Unavailable</span>';
              if (fm.gross_product_profit && fm.gross_product_profit.value !== null && fm.gross_product_profit.value !== undefined) {
                var gp = Number(fm.gross_product_profit.value);
                var gm = (fm.gross_product_margin && fm.gross_product_margin.value !== null) ? Number(fm.gross_product_margin.value).toFixed(1) + '%' : '—';
                var hc = (fm.historical_product_cost && fm.historical_product_cost.value !== null) ? fmtInr(fm.historical_product_cost.value) : '—';
                profHtml = '<strong class="' + (gp < 0 ? 'vt-val--neg' : 'vt-val--pos') + '">' + (gp < 0 ? '−' : '') + fmtInr(Math.abs(gp)) + '</strong> <small>(' + gm + ')</small><br><small style="color:var(--vt-muted);">Cost: ' + hc + '</small>';
              } else if (fm.net_product_sales && fm.net_product_sales.value !== null && fm.net_product_sales.value !== undefined) {
                profHtml = '<span class="vt-badge vt-badge--neutral">Cost Missing</span><br><small style="color:var(--vt-muted);">Net: ' + fmtInr(fm.net_product_sales.value) + '</small>';
              }
              return '<tr>' +
                '<td><div style="display:flex;align-items:center;gap:10px;">' + thumb + '<div><strong>' + esc(name) + '</strong><br><small style="color:var(--vt-muted);">ID #' + esc(r.item_id) + '</small></div></div></td>' +
                '<td>' + esc(r.variant_label || '—') + '</td>' +
                '<td>' + availBadge(r.availability_status) + '</td>' +
                '<td>' + fmtNum(r.viewing_sessions) + '</td>' +
                '<td>' + fmtNum(r.cart_sessions) + '</td>' +
                '<td>' + fmtPct(r.view_to_cart_rate) + '</td>' +
                '<td>' + fmtNum(r.paid_orders) + '</td>' +
                '<td>' + fmtNum(r.paid_units) + '</td>' +
                '<td>' + profHtml + '</td>' +
                '</tr>';
            }).join('')
          : '<tr><td colspan="9">No product activity recorded in this period.</td></tr>';
      }
      var chartCard = document.getElementById('vt-products-chart-card');
      var canvas = document.getElementById('vt-products-chart');
      if (chartCard && canvas && window.VTMetaCharts) {
        if (!rows.length) {
          chartCard.setAttribute('data-state', 'empty');
        } else {
          chartCard.setAttribute('data-state', 'ready');
          var top = rows.slice(0, 8);
          window.VTMetaCharts.renderBarChart(
            canvas,
            top.map(function (r) { return r.product_name || ('#' + r.item_id); }),
            top.map(function (r) { return Number(r.viewing_sessions || 0); }),
            'Viewing Sessions',
            chartCard.querySelector('.vt-chart-tooltip'),
            chartCard.querySelector('[data-chart-legend]'),
            220
          );
        }
      }
    }).catch(setErrorBanner);
  }

  function loadAudiencePage() {
    var range = getRangeParams();
    Promise.all([
      fetchReport('acquisition', range),
      fetchReport('landings', Object.assign({ page: 1, page_size: 20 }, range))
    ]).then(function (res) {
      var acq = res[0], landings = res[1];
      setStatusBanner(landings);
      var t = acq.totals || {};
      setKpi('acq_new', fmtNum(t.new_customers), '', 'New', 'good');
      setKpi('acq_ret', fmtNum(t.returning_customers), '', 'Returning', 'info');
      setKpi('acq_guest', fmtNum(t.orders_without_customer), '', 'No Customer ID', 'neutral');

      var tbody = document.getElementById('vt-landings-body');
      var rows = landings.rows || [];
      if (tbody) {
        tbody.innerHTML = rows.length
          ? rows.map(function (r) {
              return '<tr><td><code>' + esc(r.landing_path) + '</code></td><td>' + fmtNum(r.eligible_sessions) + '</td><td>' + fmtNum(r.visitors) + '</td></tr>';
            }).join('')
          : '<tr><td colspan="3">No landing page sessions recorded in this period.</td></tr>';
      }
    }).catch(setErrorBanner);
  }

  document.addEventListener('DOMContentLoaded', function () {
    root = document.querySelector('.meta-marketing');
    if (!root) return;
    apiBase = root.getAttribute('data-report-url') || '';
    if (!apiBase) return;

    var page = root.getAttribute('data-active-page') || '';
    initDateControls(function () {});
    var websiteReady = root.getAttribute('data-website-ready') === '1';
    if (!websiteReady && ['overview', 'funnel', 'orders', 'products', 'audience'].indexOf(page) !== -1) {
      setErrorBanner(new Error('Website measurement storage is not initialized yet. Apply the website analytics migration to enable these reports.'));
      return;
    }
    if (page === 'overview') {
      initDateControls(loadOverview);
      loadOverview();
    } else if (page === 'funnel') {
      initDateControls(loadFunnelPage);
      loadFunnelPage();
    } else if (page === 'orders') {
      initDateControls(function () { ordersPage = 1; loadOrdersPage(); });
      var form = document.getElementById('vt-orders-filters');
      if (form) form.addEventListener('submit', function (ev) { ev.preventDefault(); ordersPage = 1; loadOrdersPage(); });
      var prevBtn = document.getElementById('vt-orders-prev');
      var nextBtn = document.getElementById('vt-orders-next');
      if (prevBtn) prevBtn.addEventListener('click', function () { if (ordersPage > 1) { ordersPage--; loadOrdersPage(); } });
      if (nextBtn) nextBtn.addEventListener('click', function () { ordersPage++; loadOrdersPage(); });
      loadOrdersPage();
    } else if (page === 'products') {
      initDateControls(function () { productsPage = 1; loadProductsPage(); });
      var grp = document.getElementById('vt-products-group');
      if (grp) grp.addEventListener('change', function () { productsPage = 1; loadProductsPage(); });
      loadProductsPage();
    } else if (page === 'audience') {
      initDateControls(loadAudiencePage);
      loadAudiencePage();
    }
  });
})();
