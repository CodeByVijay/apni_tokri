(function () {
  'use strict';

  var root = null;
  var apiUrl = '';
  var csrfToken = '';

  function esc(str) {
    var d = document.createElement('div');
    d.textContent = str === null || str === undefined ? '' : String(str);
    return d.innerHTML;
  }

  function isoDate(d) {
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
  }

  function getRange() {
    var end = new Date();
    var start = new Date();
    start.setDate(end.getDate() - 6);
    var fromEl = document.getElementById('vt-meta-from');
    var toEl = document.getElementById('vt-meta-to');
    if (fromEl && !fromEl.value) fromEl.value = isoDate(start);
    if (toEl && !toEl.value) toEl.value = isoDate(end);
    return {
      from: (fromEl && fromEl.value) || isoDate(start),
      to: (toEl && toEl.value) || isoDate(end)
    };
  }

  function apiGet(params) {
    var qs = new URLSearchParams(params || {});
    return fetch(apiUrl + '?' + qs.toString(), {
      headers: { Accept: 'application/json' },
      credentials: 'same-origin'
    }).then(function (r) {
      return r.json().then(function (json) {
        if (!r.ok || !json || !json.success) {
          var msg = (json && json.error && json.error.message) || (json && json.message) || 'Meta Marketing API request failed.';
          throw new Error(msg);
        }
        return json.data;
      });
    });
  }

  function apiPost(formData) {
    return fetch(apiUrl, {
      method: 'POST',
      headers: {
        Accept: 'application/json',
        'X-CSRF-Token': csrfToken
      },
      credentials: 'same-origin',
      body: new URLSearchParams(formData)
    }).then(function (r) {
      return r.json().then(function (json) {
        if (!r.ok || !json || !json.success) {
          var msg = (json && json.error && json.error.message) || (json && json.message) || 'Action could not be completed.';
          throw new Error(msg);
        }
        return json;
      });
    });
  }

  function fmtNum(v) {
    if (v === null || v === undefined || v === '') return 'Unavailable';
    return Number(v).toLocaleString('en-IN');
  }

  function fmtMoney(v, cur) {
    if (v === null || v === undefined || v === '') return 'Unavailable';
    var sym = (!cur || cur === 'INR') ? '₹' : (cur + ' ');
    return sym + Number(v).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }

  function statusBadge(st) {
    var map = {
      verified: ['Connection Verified', 'good'],
      connected: ['Connected (Probe Pending)', 'info'],
      configured: ['Configured (Unverified)', 'warn'],
      configured_missing_token: ['Missing Read-Only Token', 'warn'],
      unconfigured: ['Not Configured', 'neutral'],
      expired: ['Token Expired', 'danger'],
      invalid_token: ['Invalid Credentials', 'danger'],
      permission_denied: ['Missing Permissions', 'danger'],
      excessive_permissions: ['Excessive Permissions', 'danger'],
      account_mismatch: ['Account Mismatch', 'danger'],
      version_mismatch: ['API Version Mismatch', 'danger'],
      temporarily_unavailable: ['Temporarily Unavailable', 'warn']
    };
    var item = map[st] || [String(st || 'Unknown').replace(/_/g, ' '), 'neutral'];
    return '<span class="vt-badge vt-badge--' + item[1] + '">' + esc(item[0]) + '</span>';
  }

  function showMsg(id, msg, type) {
    var el = document.getElementById(id);
    if (!el) return;
    el.className = 'vt-alert vt-alert--' + (type || 'info');
    el.textContent = msg;
    el.hidden = false;
  }

  function initConnections() {
    var form = document.getElementById('vt-meta-conn-form');
    var feedbackId = 'vt-meta-conn-feedback';

    function refreshStatus() {
      Promise.all([
        apiGet({ report: 'connections' }),
        apiGet({ report: 'diagnostics' })
      ]).then(function (res) {
        var conn = res[0], diag = res[1];
        var stWrap = document.getElementById('vt-conn-status-badge');
        if (stWrap) stWrap.innerHTML = statusBadge(conn.connection_status);

        var acctEl = document.getElementById('vt-conn-account-meta');
        if (acctEl) {
          var a = conn.account;
          acctEl.innerHTML = a
            ? '<strong>' + esc(a.name || a.account_id) + '</strong> · ID: <code>' + esc(a.account_id) + '</code> · ' + esc(a.currency || '—') + ' · ' + esc(a.timezone_name || '—') +
              '<br><small>Last verified: ' + esc(a.last_verified_at || 'Never') + ' · Last failure: ' + esc(a.last_failed_at || 'None') + (a.last_error ? ' (' + esc(a.last_error) + ')' : '') + '</small>'
            : 'No verified account metadata recorded yet.';
        }

        var tokNote = document.getElementById('vt-conn-token-note');
        if (tokNote) {
          tokNote.textContent = conn.token_configured
            ? 'Encrypted token saved. Leave blank to keep existing token on the same account.'
            : 'No readable token is saved.';
        }
        var rmBtn = document.getElementById('vt-meta-remove-token');
        if (rmBtn) rmBtn.disabled = !conn.token_configured;

        var syncBox = document.getElementById('vt-sync-diag-grid');
        if (syncBox && diag) {
          var ec = diag.entity_counts || {};
          var ct = diag.current_task || {};
          syncBox.innerHTML = [
            ['Job Status', esc(diag.status || 'idle')],
            ['Next Scheduled Sync', esc(diag.due_at || '—')],
            ['Last Success', esc(diag.last_success_at || 'Never')],
            ['Last Failed', esc(diag.last_failed_at || 'None')],
            ['Latest Synced Date', esc(diag.last_synced_date || '—')],
            ['Entities (Cmp / AdSet / Ad)', esc((ec.campaign || 0) + ' / ' + (ec.adset || 0) + ' / ' + (ec.ad || 0))],
            ['Processed Insights', esc(ct.insight_rows !== undefined ? ct.insight_rows : '—')],
            ['Retry / Rate %', esc((diag.retry_count || 0) + ' retries · ' + (diag.rate_percent !== null && diag.rate_percent !== undefined ? diag.rate_percent + '%' : '—'))]
          ].map(function (pair) {
            return '<div class="vt-card" style="padding:10px 12px;"><div style="font-size:11.5px;color:var(--vt-muted);">' + pair[0] + '</div><strong style="font-size:13.5px;">' + pair[1] + '</strong></div>';
          }).join('');
        }
      }).catch(function (err) {
        showMsg(feedbackId, err.message, 'warn');
      });
    }

    if (form) {
      form.addEventListener('submit', function (ev) {
        ev.preventDefault();
        var fd = new FormData(form);
        fd.set('action', 'save');
        apiPost(fd).then(function (res) {
          showMsg(feedbackId, res.message || 'Configuration saved.', 'good');
          refreshStatus();
        }).catch(function (err) {
          showMsg(feedbackId, err.message, 'danger');
        });
      });
    }

    ['vt-meta-verify-btn', 'vt-meta-sync-btn', 'vt-meta-remove-token'].forEach(function (id) {
      var btn = document.getElementById(id);
      if (!btn) return;
      btn.addEventListener('click', function () {
        var action = btn.getAttribute('data-meta-action');
        if (action === 'remove_token' && !window.confirm('Remove stored Marketing API token and disable sync? Historical data will be preserved.')) {
          return;
        }
        var fd = new FormData();
        fd.set('action', action);
        apiPost(fd).then(function (res) {
          showMsg(feedbackId, res.message || 'Request completed.', 'info');
          refreshStatus();
        }).catch(function (err) {
          showMsg(feedbackId, err.message, 'danger');
        });
      });
    });

    refreshStatus();
  }

  function actionVal(breakout, key, field) {
    if (!breakout || !breakout[key] || !breakout[key][field]) return null;
    return breakout[key][field].value !== undefined ? breakout[key][field].value : null;
  }

  function initEntitiesInsights(level) {
    var tbody = document.getElementById('vt-meta-rows-body');
    var msgId = 'vt-meta-report-banner';
    var range = getRange();
    var page = 1;
    var acctSel = document.getElementById('vt-meta-account-sel');

    function populateAccounts(conn) {
      if (!acctSel || acctSel.options.length > 0) return;
      var accts = conn.accounts || [];
      if (!accts.length && conn.configuration && conn.configuration.account_id) {
        accts = [{ account_id: conn.configuration.account_id, name: conn.configuration.account_id }];
      }
      accts.forEach(function (a) {
        var opt = document.createElement('option');
        opt.value = a.account_id;
        opt.textContent = (a.name || a.account_id) + ' (' + a.account_id + ')';
        acctSel.appendChild(opt);
      });
    }

    function load() {
      var r = getRange();
      var urlParams = new URLSearchParams(window.location.search);
      var campaignFilter = (document.getElementById('vt-meta-campaign-filter') && document.getElementById('vt-meta-campaign-filter').value) || urlParams.get('campaign_id') || '';
      var adsetFilter = urlParams.get('adset_id') || '';
      var searchQ = ((document.getElementById('vt-meta-search') && document.getElementById('vt-meta-search').value) || '').toLowerCase();
      var statusF = (document.getElementById('vt-meta-status-filter') && document.getElementById('vt-meta-status-filter').value) || '';
      var acctId = (acctSel && acctSel.value) || '';

      var entParams = { report: 'entities', level: level, page: page, page_size: 25 };
      var insParams = { report: 'insights', level: level, dataset: 'base', from: r.from, to: r.to, page: page, page_size: 25 };
      if (acctId) { entParams.account_id = acctId; insParams.account_id = acctId; }
      if (campaignFilter) { entParams.campaign_id = campaignFilter; insParams.campaign_id = campaignFilter; }
      if (adsetFilter) { entParams.adset_id = adsetFilter; insParams.adset_id = adsetFilter; }
      if (statusF) entParams.status = statusF;

      var kpiUrl = (root && root.getAttribute('data-kpi-url')) || '';
      var kpiParams = { report: 'groups', group_by: 'entity', level: level, period: 'custom', from: r.from, to: r.to, page: page, page_size: 25 };
      if (acctId) kpiParams.account_id = acctId;
      if (campaignFilter) kpiParams.campaign_id = campaignFilter;
      if (adsetFilter) kpiParams.adset_id = adsetFilter;

      var kpiPromise = kpiUrl
        ? fetch(kpiUrl + '?' + new URLSearchParams(kpiParams).toString(), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then(function (resp) { return resp.ok ? resp.json() : null; })
            .then(function (j) { return (j && j.success) ? j.data : null; })
            .catch(function () { return null; })
        : Promise.resolve(null);

      Promise.all([
        apiGet({ report: 'connections' }),
        apiGet(entParams),
        apiGet(insParams),
        kpiPromise
      ]).then(function (res) {
        var conn = res[0], entities = res[1], insights = res[2], kpiData = res[3];
        populateAccounts(conn);
        var cur = (kpiData && kpiData.scope && kpiData.scope.currency) || insights.currency || (conn.account && conn.account.currency) || 'INR';

        var kpiMap = {};
        (((kpiData && kpiData.groups && kpiData.groups.rows) || [])).forEach(function (kr) {
          kpiMap[kr.entity_id] = kr.metrics || {};
        });

        if (insights.status === 'unavailable' && !(entities.rows || []).length) {
          showMsg(msgId, 'No synchronized Meta ' + level + ' data in this period. Configure your Meta connection and run a sync.', 'warn');
        } else {
          showMsg(msgId, 'Source: Meta Marketing API · Status: ' + (insights.status || 'available') + ' · Days published: ' + (insights.days_published || 0) + '/' + (insights.days_requested || 0) + ' · Currency: ' + cur, 'info');
        }

        var entMap = {};
        (entities.rows || []).forEach(function (e) { entMap[e.entity_id] = e; });

        var agg = {};
        (insights.rows || []).forEach(function (row) {
          var id = row.entity_id;
          if (!agg[id]) {
            agg[id] = { entity_id: id, campaign_id: row.campaign_id, adset_id: row.adset_id, spend: 0, impressions: 0, reach: 0, clicks: 0, link_clicks: 0, purchases: 0, hasPurchases: false, value: 0, lpv: 0, video_plays: 0 };
          }
          var m = row.metrics || {};
          agg[id].spend += Number(m.spend || 0);
          agg[id].impressions += Number(m.impressions || 0);
          agg[id].reach += Number(m.reach || 0);
          agg[id].clicks += Number(m.clicks || 0);
          agg[id].link_clicks += Number(m.inline_link_clicks || 0);
          var pur = actionVal(row.action_breakout, 'purchase', 'count');
          var val = actionVal(row.action_breakout, 'purchase', 'value');
          var lpv = actionVal(row.action_breakout, 'landing_page_views', 'count');
          if (pur !== null) { agg[id].purchases += Number(pur); agg[id].hasPurchases = true; }
          if (val !== null) agg[id].value += Number(val);
          if (lpv !== null) agg[id].lpv += Number(lpv);
          if (m.video_play_actions && m.video_play_actions[0]) agg[id].video_plays += Number(m.video_play_actions[0].value || 0);
        });

        var list = Object.keys(entMap).length ? Object.keys(entMap).map(function (id) {
          return Object.assign({ entity: entMap[id] }, agg[id] || { entity_id: id, spend: 0, impressions: 0, link_clicks: 0, purchases: 0, hasPurchases: false, value: 0, lpv: 0, video_plays: 0 });
        }) : Object.values(agg).map(function (a) { return Object.assign({ entity: { entity_id: a.entity_id, name: a.entity_id, effective_status: 'UNKNOWN', attributes: {} } }, a); });

        if (searchQ) {
          list = list.filter(function (item) {
            return String((item.entity && item.entity.name) || item.entity_id).toLowerCase().indexOf(searchQ) !== -1;
          });
        }

        if (tbody) {
          tbody.innerHTML = list.length ? list.map(function (item) {
            var e = item.entity || {};
            var attrs = e.attributes || {};
            var km = kpiMap[item.entity_id] || null;
            var kVal = function (key) { return km && km[key] && km[key].value !== null && km[key].value !== undefined ? Number(km[key].value) : null; };
            var spendVal = kVal('spend') !== null ? kVal('spend') : item.spend;
            var impVal = kVal('impressions') !== null ? kVal('impressions') : item.impressions;
            var lcVal = kVal('link_clicks') !== null ? kVal('link_clicks') : item.link_clicks;
            var ctrVal = kVal('link_ctr');
            var cpcVal = kVal('link_cpc');
            var cpmVal = kVal('cpm');
            var purVal = kVal('meta_purchases') !== null ? kVal('meta_purchases') : (item.hasPurchases ? item.purchases : null);
            var cpaVal = kVal('meta_cost_per_purchase');
            var roasVal = kVal('meta_roas');
            var ctrTxt = ctrVal !== null ? ctrVal.toFixed(2) + '%' : 'Unavailable';
            var cpcTxt = cpcVal !== null ? fmtMoney(cpcVal, cur) : 'Unavailable';
            var cpmTxt = cpmVal !== null ? fmtMoney(cpmVal, cur) : 'Unavailable';
            var cpaTxt = cpaVal !== null ? fmtMoney(cpaVal, cur) : 'Unavailable';
            var roasTxt = roasVal !== null ? roasVal.toFixed(2) + 'x' : 'Unavailable';
            var wOrd = kVal('attributed_paid_orders');
            var wRev = kVal('attributed_net_revenue');
            var wCpa = kVal('website_cpa');
            var wRoas = kVal('website_net_roas');
            var wHtml = (wOrd !== null)
              ? ('<strong>' + fmtNum(wOrd) + '</strong> (' + (wRev !== null ? fmtMoney(wRev, 'INR') : '—') + ')<br><small style="color:var(--vt-muted);">CPA: ' + (wCpa !== null ? fmtMoney(wCpa, 'INR') : '—') + ' · ROAS: ' + (wRoas !== null ? wRoas.toFixed(2) + 'x' : '—') + '</small>')
              : '<span class="vt-badge vt-badge--neutral" title="' + esc((km && km.attributed_paid_orders && km.attributed_paid_orders.reason) || 'Website attribution unavailable for this scope') + '">Unavailable</span>';
            var drillHref = level === 'campaign'
              ? '?page=ad-sets&campaign_id=' + encodeURIComponent(item.entity_id)
              : (level === 'adset' ? '?page=ads&adset_id=' + encodeURIComponent(item.entity_id) : '#');
            var creativeBtn = level === 'ad'
              ? '<button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" data-creative-preview="' + esc(JSON.stringify(attrs.creative || {})) + '">Creative</button>'
              : '<a href="' + drillHref + '" class="vt-btn vt-btn--secondary vt-btn--sm">Drill Down</a>';
            return '<tr>' +
              '<td><strong>' + esc(e.name || item.entity_id) + '</strong><br><small style="color:var(--vt-muted);">ID: ' + esc(item.entity_id) + (attrs.objective ? ' · ' + esc(attrs.objective) : '') + (attrs.optimization_goal ? ' · ' + esc(attrs.optimization_goal) : '') + '</small></td>' +
              '<td><span class="vt-badge vt-badge--info">' + esc(e.effective_status || e.configured_status || '—') + '</span></td>' +
              '<td>' + fmtMoney(spendVal, cur) + '</td>' +
              '<td>' + fmtNum(impVal) + '</td>' +
              '<td>' + fmtNum(lcVal) + ' (' + ctrTxt + ')</td>' +
              '<td>' + cpcTxt + ' / ' + cpmTxt + '</td>' +
              '<td>' + (purVal !== null ? fmtNum(purVal) : 'Unavailable') + ' (' + cpaTxt + ')</td>' +
              '<td>' + roasTxt + '</td>' +
              '<td>' + wHtml + '</td>' +
              '<td>' + creativeBtn + '</td>' +
              '</tr>';
          }).join('') : '<tr><td colspan="10">No ' + esc(level) + ' records matched your filters.</td></tr>';
        }

        var chartCard = document.getElementById('vt-meta-chart-card');
        var canvas = document.getElementById('vt-meta-chart');
        if (chartCard && canvas && window.VTMetaCharts) {
          if (!list.length) {
            chartCard.setAttribute('data-state', 'empty');
          } else {
            chartCard.setAttribute('data-state', 'ready');
            var top = list.slice(0, 8);
            window.VTMetaCharts.renderBarChart(
              canvas,
              top.map(function (i) { return (i.entity && i.entity.name) || i.entity_id; }),
              top.map(function (i) { return Number(i.spend || 0); }),
              'Ad Spend (' + cur + ')',
              chartCard.querySelector('.vt-chart-tooltip'),
              chartCard.querySelector('[data-chart-legend]'),
              220
            );
          }
        }
      }).catch(function (err) {
        showMsg(msgId, err.message, 'warn');
      });
    }

    var applyBtn = document.getElementById('vt-meta-apply');
    if (applyBtn) applyBtn.addEventListener('click', function () { page = 1; load(); });
    var searchEl = document.getElementById('vt-meta-search');
    if (searchEl) searchEl.addEventListener('input', load);
    var statusEl = document.getElementById('vt-meta-status-filter');
    if (statusEl) statusEl.addEventListener('change', load);

    document.addEventListener('click', function (ev) {
      var btn = ev.target.closest('[data-creative-preview]');
      if (!btn) return;
      var c = {};
      try { c = JSON.parse(btn.getAttribute('data-creative-preview') || '{}'); } catch (e) {}
      var modal = document.getElementById('vt-creative-modal');
      var body = document.getElementById('vt-creative-modal-body');
      if (modal && body) {
        body.innerHTML = '<p><strong>Creative Name:</strong> ' + esc(c.name || 'Unavailable') + '</p>' +
          '<p><strong>Creative ID:</strong> <code>' + esc(c.id || '—') + '</code></p>' +
          '<p><strong>Type:</strong> ' + esc(c.object_type || '—') + '</p>' +
          '<p><strong>Destination URL (sanitized):</strong> <code>' + esc(c.destination_url || 'Unavailable') + '</code></p>';
        modal.classList.add('is-open');
      }
    });

    load();
  }

  function initBreakdowns(pageType) {
    var r = getRange();
    if (pageType === 'placements') {
      Promise.all([
        apiGet({ report: 'insights', level: 'ad', dataset: 'platform', from: r.from, to: r.to, page_size: 50 }),
        apiGet({ report: 'insights', level: 'ad', dataset: 'placement', from: r.from, to: r.to, page_size: 50 })
      ]).then(function (res) {
        var plat = res[0], place = res[1];
        var pMap = {};
        (plat.rows || []).forEach(function (row) {
          var k = (row.dimensions && row.dimensions.publisher_platform) || 'unknown';
          if (!pMap[k]) pMap[k] = { spend: 0, impressions: 0, link_clicks: 0 };
          pMap[k].spend += Number((row.metrics && row.metrics.spend) || 0);
          pMap[k].impressions += Number((row.metrics && row.metrics.impressions) || 0);
          pMap[k].link_clicks += Number((row.metrics && row.metrics.inline_link_clicks) || 0);
        });
        var pb = document.getElementById('vt-plat-body');
        var keys = Object.keys(pMap);
        if (pb) {
          pb.innerHTML = keys.length ? keys.map(function (k) {
            return '<tr><td><strong>' + esc(k) + '</strong></td><td>' + fmtMoney(pMap[k].spend, plat.currency) + '</td><td>' + fmtNum(pMap[k].impressions) + '</td><td>' + fmtNum(pMap[k].link_clicks) + '</td></tr>';
          }).join('') : '<tr><td colspan="4">No platform breakdown rows synchronized.</td></tr>';
        }
        var card = document.getElementById('vt-plat-chart-card');
        var canvas = document.getElementById('vt-plat-chart');
        if (card && canvas && window.VTMetaCharts) {
          if (!keys.length) card.setAttribute('data-state', 'empty');
          else {
            card.setAttribute('data-state', 'ready');
            window.VTMetaCharts.renderBarChart(canvas, keys, keys.map(function (k) { return pMap[k].spend; }), 'Spend', card.querySelector('.vt-chart-tooltip'), card.querySelector('[data-chart-legend]'), 220);
          }
        }
        var plb = document.getElementById('vt-place-body');
        var plMap = {};
        (place.rows || []).forEach(function (row) {
          var d = row.dimensions || {};
          var k = (d.publisher_platform || 'unknown') + ' · ' + (d.platform_position || 'unknown');
          if (!plMap[k]) plMap[k] = { spend: 0, impressions: 0, link_clicks: 0 };
          plMap[k].spend += Number((row.metrics && row.metrics.spend) || 0);
          plMap[k].impressions += Number((row.metrics && row.metrics.impressions) || 0);
          plMap[k].link_clicks += Number((row.metrics && row.metrics.inline_link_clicks) || 0);
        });
        var plKeys = Object.keys(plMap);
        if (plb) {
          plb.innerHTML = plKeys.length ? plKeys.map(function (k) {
            return '<tr><td><strong>' + esc(k) + '</strong></td><td>' + fmtMoney(plMap[k].spend, place.currency) + '</td><td>' + fmtNum(plMap[k].impressions) + '</td><td>' + fmtNum(plMap[k].link_clicks) + '</td></tr>';
          }).join('') : '<tr><td colspan="4">No placement breakdown rows synchronized.</td></tr>';
        }
      }).catch(function (err) {
        showMsg('vt-meta-report-banner', err.message, 'warn');
      });
    } else if (pageType === 'audience') {
      Promise.all([
        apiGet({ report: 'insights', level: 'ad', dataset: 'audience', from: r.from, to: r.to, page_size: 50 }),
        apiGet({ report: 'insights', level: 'ad', dataset: 'device', from: r.from, to: r.to, page_size: 50 }),
        apiGet({ report: 'insights', level: 'ad', dataset: 'region', from: r.from, to: r.to, page_size: 50 })
      ]).then(function (res) {
        var aud = res[0], dev = res[1], reg = res[2];
        var ab = document.getElementById('vt-meta-aud-body');
        var aMap = {};
        (aud.rows || []).forEach(function (row) {
          var d = row.dimensions || {};
          var k = (d.age || 'unknown') + ' / ' + (d.gender || 'unknown');
          if (!aMap[k]) aMap[k] = { spend: 0, impressions: 0, link_clicks: 0 };
          aMap[k].spend += Number((row.metrics && row.metrics.spend) || 0);
          aMap[k].impressions += Number((row.metrics && row.metrics.impressions) || 0);
          aMap[k].link_clicks += Number((row.metrics && row.metrics.inline_link_clicks) || 0);
        });
        var aKeys = Object.keys(aMap);
        if (ab) {
          ab.innerHTML = aKeys.length ? aKeys.map(function (k) {
            return '<tr><td><strong>' + esc(k) + '</strong></td><td>' + fmtMoney(aMap[k].spend, aud.currency) + '</td><td>' + fmtNum(aMap[k].impressions) + '</td><td>' + fmtNum(aMap[k].link_clicks) + '</td></tr>';
          }).join('') : '<tr><td colspan="4">No Meta demographic breakdown rows synchronized.</td></tr>';
        }
        var db = document.getElementById('vt-meta-dev-body');
        if (db) {
          db.innerHTML = (dev.rows || []).length ? dev.rows.map(function (row) {
            return '<tr><td>' + esc((row.dimensions && row.dimensions.device_platform) || '—') + '</td><td>' + fmtMoney(row.metrics && row.metrics.spend, dev.currency) + '</td><td>' + fmtNum(row.metrics && row.metrics.impressions) + '</td></tr>';
          }).join('') : '<tr><td colspan="3">No device breakdown rows synchronized.</td></tr>';
        }
        var rb = document.getElementById('vt-meta-reg-body');
        if (rb) {
          rb.innerHTML = (reg.rows || []).length ? reg.rows.map(function (row) {
            return '<tr><td>' + esc((row.dimensions && row.dimensions.region) || '—') + '</td><td>' + fmtMoney(row.metrics && row.metrics.spend, reg.currency) + '</td><td>' + fmtNum(row.metrics && row.metrics.impressions) + '</td></tr>';
          }).join('') : '<tr><td colspan="3">No region breakdown rows synchronized.</td></tr>';
        }
      }).catch(function () {});
    }
  }

  function initOverviewMeta() {
    var r = getRange();
    Promise.all([
      apiGet({ report: 'connections' }),
      apiGet({ report: 'diagnostics' }),
      apiGet({ report: 'insights', level: 'account', dataset: 'base', from: r.from, to: r.to, page_size: 30 })
    ]).then(function (res) {
      var conn = res[0], diag = res[1], ins = res[2];
      var setText = function (id, val, badge) {
        var card = document.querySelector('[data-meta-kpi="' + id + '"]');
        if (!card) return;
        var v = card.querySelector('[data-kpi-val]');
        var b = card.querySelector('[data-kpi-badge]');
        if (v) v.textContent = val;
        if (b && badge) b.textContent = badge;
      };
      setText('conn', String(conn.connection_status || 'unconfigured').replace(/_/g, ' '), conn.token_configured ? 'Token Saved' : 'No Token');
      setText('sync', String(diag.status || 'idle'), diag.last_synced_date || 'Pending');

      var rows = ins.rows || [];
      if (!rows.length) return;
      var spend = 0, imp = 0, clicks = 0, pur = 0, val = 0;
      rows.forEach(function (row) {
        var m = row.metrics || {};
        spend += Number(m.spend || 0);
        imp += Number(m.impressions || 0);
        clicks += Number(m.inline_link_clicks || 0);
        var p = actionVal(row.action_breakout, 'purchase', 'count');
        var v = actionVal(row.action_breakout, 'purchase', 'value');
        if (p !== null) pur += Number(p);
        if (v !== null) val += Number(v);
      });
      setText('spend', fmtMoney(spend, ins.currency), 'Meta');
      setText('impressions', fmtNum(imp), 'Meta');
      setText('clicks', fmtNum(clicks), 'Meta');
      setText('purchases', fmtNum(pur), 'Meta-Reported');
      setText('value', fmtMoney(val, ins.currency), 'Meta-Reported');
    }).catch(function () {});
  }

  document.addEventListener('DOMContentLoaded', function () {
    root = document.querySelector('.meta-marketing');
    if (!root) return;
    apiUrl = root.getAttribute('data-marketing-url') || '';
    csrfToken = root.getAttribute('data-csrf-token') || '';
    var marketingReady = root.getAttribute('data-marketing-ready') === '1';
    var page = root.getAttribute('data-active-page') || '';
    if (!apiUrl || !marketingReady) return;

    if (page === 'meta-connections') initConnections();
    else if (page === 'campaigns') initEntitiesInsights('campaign');
    else if (page === 'ad-sets') initEntitiesInsights('adset');
    else if (page === 'ads') initEntitiesInsights('ad');
    else if (page === 'placements') initBreakdowns('placements');
    else if (page === 'audience') initBreakdowns('audience');
    else if (page === 'overview') initOverviewMeta();
  });
})();
