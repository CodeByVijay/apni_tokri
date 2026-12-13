(function () {
  'use strict';

  var root = null;
  var aiUrl = '';
  var campUrl = '';
  var finUrl = '';
  var metaUrl = '';
  var csrfToken = '';

  function esc(s) {
    var d = document.createElement('div');
    d.textContent = s === null || s === undefined ? '' : String(s);
    return d.innerHTML;
  }

  function jsonGet(url, params) {
    var qs = new URLSearchParams(params || {});
    return fetch(url + '?' + qs.toString(), {
      headers: { Accept: 'application/json' },
      credentials: 'same-origin'
    }).then(function (r) {
      return r.json().then(function (j) {
        if (!r.ok || !j || !j.success) {
          var err = new Error((j && j.error && j.error.message) || (j && j.message) || ('Request failed (' + r.status + ')'));
          err.status = r.status;
          throw err;
        }
        return j.data;
      });
    });
  }

  function jsonPost(url, action, data) {
    return fetch(url, {
      method: 'POST',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-CSRF-Token': csrfToken
      },
      credentials: 'same-origin',
      body: JSON.stringify({ action: action, data: data || {} })
    }).then(function (r) {
      return r.json().then(function (j) {
        if (!r.ok || !j || !j.success) {
          var err = new Error((j && j.error && j.error.message) || (j && j.message) || ('Action failed (' + r.status + ')'));
          err.status = r.status;
          throw err;
        }
        return j;
      });
    });
  }

  function showBanner(id, msg, type) {
    var el = document.getElementById(id);
    if (!el) return;
    el.className = 'vt-alert vt-alert--' + (type || 'info');
    el.textContent = msg;
    el.hidden = false;
  }

  function fmtMoney(v, cur) {
    if (v === null || v === undefined) return 'Unavailable';
    var n = Number(v);
    if (!Number.isFinite(n)) return 'Unavailable';
    var sym = (!cur || cur === 'INR') ? '₹' : (cur + ' ');
    return (n < 0 ? '−' : '') + sym + Math.abs(n).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }

  function fmtNum(v) {
    if (v === null || v === undefined) return 'Unavailable';
    var n = Number(v);
    return Number.isFinite(n) ? n.toLocaleString('en-IN') : 'Unavailable';
  }

  function badgeHtml(text, kind) {
    return '<span class="vt-badge vt-badge--' + (kind || 'neutral') + '">' + esc(text) + '</span>';
  }

  /* ===================== 1. OVERVIEW AI COMMAND CENTER ===================== */
  function initOverviewCommandCenter() {
    var grid = document.getElementById('vt-cc-grid');
    var statusBadge = document.getElementById('vt-cc-ai-status');
    if (!grid || !aiUrl) return;

    jsonGet(aiUrl, { report: 'workspace', scope: 'owner', period: 'last_7_days' }).then(function (ws) {
      var cfg = ws.configuration;
      var jobs = ws.jobs || {};
      var recs = ws.recommendations || {};
      var convs = ws.conversations || {};
      var usage = ws.usage || {};
      var usageTotals = usage.totals || {};
      var pendingRecs = (recs.by_status && recs.by_status.pending_review) || 0;
      var aiOn = cfg ? !!cfg.enabled : null;

      if (statusBadge) {
        if (aiOn === true) {
          statusBadge.textContent = cfg.live_requests_enabled ? 'AI Active (Live Gate On)' : 'AI Active (Live Gate Off)';
          statusBadge.className = 'vt-badge vt-badge--good';
        } else if (aiOn === false) {
          statusBadge.textContent = 'AI Master Disabled';
          statusBadge.className = 'vt-badge vt-badge--warn';
        } else {
          statusBadge.textContent = 'Analyst Scope';
          statusBadge.className = 'vt-badge vt-badge--info';
        }
      }

      var provAct = cfg && cfg.providers ? (cfg.providers.active || 0) : 0;
      var modAct = cfg && cfg.models ? (cfg.models.active || 0) : 0;
      var cards = [
        ['AI Investigations (7d)', jobs.total !== undefined ? jobs.total : '0', 'Jobs created in period'],
        ['Pending Recommendations', pendingRecs, 'Completed jobs awaiting review'],
        ['AI Conversations (7d)', convs.total !== undefined ? convs.total : '0', 'Owned threads'],
        ['Providers / Models', !cfg ? 'Restricted' : (provAct + ' / ' + modAct), !cfg ? 'Requires Settings permission' : ((cfg.enabled_experts || 0) + ' experts enabled')],
        ['AI Tokens (7d)', usage.state === 'restricted' ? 'Restricted' : fmtNum(usageTotals.total_tokens), usage.state === 'restricted' ? 'Settings permission required' : ((usageTotals.requests_total || 0) + ' requests')]
      ];
      grid.innerHTML = cards.map(function (c) {
        return '<article class="vt-kpi-card">' +
          '<div class="vt-kpi-top"><h4 class="vt-kpi-name">' + esc(c[0]) + '</h4></div>' +
          '<div class="vt-kpi-val-row"><div class="vt-kpi-val-group">' +
            '<div class="vt-kpi-val">' + esc(c[1]) + '</div>' +
            '<div class="vt-kpi-delta">' + esc(c[2]) + '</div>' +
          '</div></div></article>';
      }).join('');
    }).catch(function (err) {
      if (statusBadge) {
        statusBadge.textContent = err.status === 403 ? 'Restricted' : 'Unavailable';
        statusBadge.className = 'vt-badge vt-badge--neutral';
      }
      grid.innerHTML = '<div class="vt-alert vt-alert--info" style="grid-column:1/-1;">' + esc(err.message) + '</div>';
    });
  }

  /* ===================== 2. AI PROVIDERS & ROUTING ===================== */
  function initAiProviders() {
    var cfgData = null;
    var providerForm = document.getElementById('vt-ai-prov-form');
    var providerDetails = providerForm.querySelector('details');
    var providerFields = providerForm.querySelectorAll('[data-provider-config]');
    var providerCapabilities = providerForm.querySelectorAll('[data-provider-capability]');
    var modelForm = document.getElementById('vt-ai-model-form');

    function revealEditor(el, focusId) {
      if (!el) return;
      el.hidden = false;
      el.scrollIntoView({ behavior: 'smooth', block: 'start' });
      setTimeout(function () {
        var target = focusId ? document.getElementById(focusId) : null;
        if (target && !target.disabled) target.focus({ preventScroll: true });
      }, 220);
    }

    function pollJob(jobId, label) {
      var box = document.getElementById('vt-ai-prov-job-status');
      if (box) {
        box.hidden = false;
        box.className = 'vt-alert vt-alert--info';
        box.textContent = label + ' queued (Job #' + jobId + ') — waiting for worker…';
        box.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
      }
      var stopAt = Date.now() + 5 * 60 * 1000;
      function poll() {
        jsonGet(aiUrl, { report: 'job', id: jobId }).then(function (j) {
          if (['completed', 'failed', 'cancelled'].includes(j.status)) {
            var detail = j.error_message || '';
            if (j.kind === 'discover' && j.status === 'completed' && j.result) {
              var totalFound = (j.result.models || []).length;
              var newlyImported = j.result.imported_count ?? 0;
              var alreadyConfigured = Math.max(0, totalFound - newlyImported);
              detail = totalFound + ' discovered (' + newlyImported + ' newly registered, ' + alreadyConfigured + ' already configured).';
              if (j.result.truncated) detail += ' The provider list was truncated.';
            }
            showBanner('vt-ai-prov-job-status', label + ' ' + j.status + (detail ? ': ' + detail : ''), j.status === 'completed' ? 'good' : 'warn');
            return load();
          }
          if (box) {
            box.textContent = label + ' in progress (' + j.status + ', Job #' + jobId + ')…';
          }
          if (Date.now() < stopAt) {
            setTimeout(poll, 3000);
          } else {
            showBanner('vt-ai-prov-job-status', label + ' is ' + j.status + ' (Job #' + jobId + '). Refresh this page to see available models.', 'info');
          }
        }).catch(function (err) { showBanner('vt-ai-prov-job-status', err.message, 'warn'); });
      }
      setTimeout(poll, 1500);
    }

    function fillProviderSelects(providers, models, globalCfg) {
      var gp = document.getElementById('ai-glob-provider');
      var gm = document.getElementById('ai-glob-model');
      var mp = document.getElementById('mod-provider');
      if (gp) {
        gp.innerHTML = '<option value="">None</option>' + providers.map(function (p) {
          return '<option value="' + esc(p.id) + '">' + esc(p.name) + ' (' + esc(p.protocol) + ')</option>';
        }).join('');
        gp.value = globalCfg.default_provider_id || '';
      }
      if (mp) {
        var selectedProvider = mp.value;
        mp.innerHTML = providers.map(function (p) {
          return '<option value="' + esc(p.id) + '">' + esc(p.name) + '</option>';
        }).join('');
        if (providers.some(function (p) { return String(p.id) === selectedProvider; })) mp.value = selectedProvider;
      }
      if (gm) {
        gm.innerHTML = '<option value="">None</option>' + models.map(function (m) {
          return '<option value="' + esc(m.id) + '">' + esc(m.name) + ' [' + esc(m.identifier) + ']</option>';
        }).join('');
        gm.value = globalCfg.default_model_id || '';
      }
    }

    function renderProviders(providers) {
      var tbody = document.getElementById('vt-ai-providers-body');
      if (!tbody) return;
      tbody.innerHTML = providers.length ? providers.map(function (p) {
        var config = p.config || {};
        return '<tr>' +
          '<td><strong>' + esc(p.name) + '</strong><span class="vt-table-sub">ID #' + esc(p.id) + '</span></td>' +
          '<td><code>' + esc(p.protocol) + '</code><span class="vt-table-sub">' + esc(config.base_url) + esc(config.endpoint) + '</span></td>' +
          '<td>' + (p.key_configured ? badgeHtml('Key Stored', 'good') : badgeHtml('No Key', 'warn')) + '</td>' +
          '<td>' + (p.active ? badgeHtml('Active', 'good') : badgeHtml('Inactive', 'neutral')) + '<span class="vt-table-sub">Priority ' + esc(config.fallback_priority) + '</span></td>' +
          '<td>' + (p.last_verification ? badgeHtml('Verified', 'good') : badgeHtml('Unverified', 'neutral')) + '</td>' +
          '<td><div class="vt-table-actions">' +
            '<button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" data-prov-edit="' + esc(p.id) + '">Edit</button>' +
            '<button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" data-prov-discover="' + esc(p.id) + '">Discover</button>' +
            (p.key_configured ? '<button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" data-prov-rmkey="' + esc(p.id) + '">Remove Key</button>' : '') +
            '<button type="button" class="vt-btn vt-btn--danger vt-btn--sm" data-prov-del="' + esc(p.id) + '">Delete</button>' +
          '</div></td>' +
        '</tr>';
      }).join('') : '<tr><td colspan="6">No AI providers configured yet. Click "+ Add Provider" to connect Anthropic or an OpenAI-compatible API.</td></tr>';

      tbody.querySelectorAll('[data-prov-edit]').forEach(function (b) {
        b.addEventListener('click', function () {
          var p = (cfgData.providers || []).find(function (x) { return String(x.id) === b.getAttribute('data-prov-edit'); });
          if (!p) return;
          var config = p.config || {};
          providerForm.reset();
          providerDetails.open = false;
          document.getElementById('vt-ai-prov-editor-title').textContent = 'Editing Provider: ' + p.name;
          document.getElementById('prov-id').value = p.id;
          document.getElementById('prov-name').value = p.name;
          document.getElementById('prov-protocol').value = p.protocol;
          document.getElementById('prov-api-key').value = '';
          document.getElementById('prov-active').value = p.active ? '1' : '0';
          providerFields.forEach(function (field) {
            var name = field.dataset.providerConfig;
            if (!(name in config)) return;
            var value = config[name];
            field.value = typeof value === 'boolean' ? (value ? '1' : '0') : (value ?? '');
          });
          providerCapabilities.forEach(function (field) {
            field.checked = config.capabilities?.[field.dataset.providerCapability] === true;
          });
          revealEditor(document.getElementById('vt-ai-prov-editor'), 'prov-name');
        });
      });
      tbody.querySelectorAll('[data-prov-discover]').forEach(function (b) {
        b.addEventListener('click', function () {
          jsonPost(aiUrl, 'discover', { provider_id: Number(b.getAttribute('data-prov-discover')) }).then(function (r) {
            pollJob(r.data.job_id, 'Model discovery');
          }).catch(function (e) { showBanner('vt-ai-prov-banner', e.message, 'danger'); });
        });
      });
      tbody.querySelectorAll('[data-prov-rmkey]').forEach(function (b) {
        b.addEventListener('click', function () {
          jsonPost(aiUrl, 'remove_key', { id: Number(b.getAttribute('data-prov-rmkey')) }).then(function () {
            showBanner('vt-ai-prov-banner', 'API key removed and provider deactivated.', 'good');
            load();
          }).catch(function (e) { showBanner('vt-ai-prov-banner', e.message, 'danger'); });
        });
      });
      tbody.querySelectorAll('[data-prov-del]').forEach(function (b) {
        b.addEventListener('click', function () {
          jsonPost(aiUrl, 'remove_provider', { id: Number(b.getAttribute('data-prov-del')) }).then(function () {
            showBanner('vt-ai-prov-banner', 'Provider removed.', 'good');
            load();
          }).catch(function (e) { showBanner('vt-ai-prov-banner', e.message, 'danger'); });
        });
      });
    }

    function modelNeedsLimits(model) {
      var config = model.config || {};
      return [config.context_window, config.max_input_tokens, config.max_output_tokens].some(function (limit) { return limit == null; });
    }

    function renderModels(models, providers) {
      var tbody = document.getElementById('vt-ai-models-body');
      if (!tbody) return;
      var pMap = {};
      providers.forEach(function (p) { pMap[p.id] = p.name; });
      tbody.innerHTML = models.length ? models.map(function (m) {
        var config = m.config || {};
        var needsLimits = modelNeedsLimits(m);
        var ver = m.verification_current ? badgeHtml('Verified Current', 'good') : (m.verification?.checked_at_utc ? badgeHtml('Verification Stale', 'warn') : badgeHtml('Unverified', 'neutral'));
        var price = config.input_price_per_million == null && config.output_price_per_million == null
          ? 'Not set'
          : esc(config.price_currency) + ' ' + esc(config.input_price_per_million ?? 'Not set') + ' / ' + esc(config.output_price_per_million ?? 'Not set');
        return '<tr>' +
          '<td><strong>' + esc(m.name) + '</strong><span class="vt-table-sub"><code>' + esc(m.identifier) + '</code></span></td>' +
          '<td>' + esc(pMap[m.provider_id] || ('#' + m.provider_id)) + '</td>' +
          '<td>' + (needsLimits ? badgeHtml('Limits Needed', 'warn') : fmtNum(config.context_window) + ' / ' + fmtNum(config.max_output_tokens)) + '</td>' +
          '<td>' + price + '</td>' +
          '<td>' + ver + '</td>' +
          '<td>' + (m.active ? badgeHtml('Active', 'good') : badgeHtml('Inactive', 'neutral')) + '</td>' +
          '<td><div class="vt-table-actions">' +
            '<button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" data-mod-configure="' + esc(m.id) + '">Configure</button>' +
            (needsLimits ? '' : '<button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" data-mod-verify="' + esc(m.id) + '">Verify</button>') +
            '<button type="button" class="vt-btn vt-btn--danger vt-btn--sm" data-mod-del="' + esc(m.id) + '">Delete</button>' +
          '</div></td>' +
        '</tr>';
      }).join('') : '<tr><td colspan="7">No models configured yet.</td></tr>';

      tbody.querySelectorAll('[data-mod-configure]').forEach(function (b) {
        b.addEventListener('click', function () {
          var model = models.find(function (m) { return String(m.id) === b.getAttribute('data-mod-configure'); });
          if (model) openModelEditor(model);
        });
      });
      tbody.querySelectorAll('[data-mod-verify]').forEach(function (b) {
        b.addEventListener('click', function () {
          jsonPost(aiUrl, 'verify', { model_id: Number(b.getAttribute('data-mod-verify')) }).then(function (r) {
            pollJob(r.data.job_id, 'Model verification');
          }).catch(function (e) { showBanner('vt-ai-prov-banner', e.message, 'danger'); });
        });
      });
      tbody.querySelectorAll('[data-mod-del]').forEach(function (b) {
        b.addEventListener('click', function () {
          jsonPost(aiUrl, 'remove_model', { id: Number(b.getAttribute('data-mod-del')) }).then(function () {
            showBanner('vt-ai-prov-banner', 'Model removed.', 'good');
            load();
          }).catch(function (e) { showBanner('vt-ai-prov-banner', e.message, 'danger'); });
        });
      });
    }

    function renderFeatures(features, models, modes) {
      var tbody = document.getElementById('vt-ai-features-body');
      if (!tbody) return;
      var keys = Object.keys(features || {});
      var mOpts = '<option value="">Inherit Default</option>' + models.map(function (m) {
        return '<option value="' + esc(m.id) + '">' + esc(m.name) + '</option>';
      }).join('');
      var modeOpts = (modes || ['standard', 'deep']).map(function (md) {
        return '<option value="' + esc(md) + '">' + esc(md) + '</option>';
      }).join('');

      tbody.innerHTML = keys.map(function (fk) {
        var f = features[fk] || {};
        var label = fk.replace(/_/g, ' ').replace(/\b\w/g, function (ch) { return ch.toUpperCase(); });
        return '<tr data-feat-row="' + esc(fk) + '">' +
          '<td><strong>' + esc(label) + '</strong></td>' +
          '<td><select class="vt-select vt-select--inline" data-f-en><option value="1"' + (f.enabled ? ' selected' : '') + '>Enabled</option><option value="0"' + (!f.enabled ? ' selected' : '') + '>Disabled</option></select></td>' +
          '<td><select class="vt-select vt-select--inline" data-f-mod>' + mOpts + '</select></td>' +
          '<td><select class="vt-select vt-select--inline" data-f-fb><option value="1"' + (f.allow_fallback_business_data ? ' selected' : '') + '>Allowed</option><option value="0"' + (!f.allow_fallback_business_data ? ' selected' : '') + '>Blocked</option></select></td>' +
          '<td><select class="vt-select vt-select--inline" data-f-mode>' + modeOpts + '</select></td>' +
          '<td><button type="button" class="vt-btn vt-btn--primary vt-btn--sm" data-f-save="' + esc(fk) + '">Save</button></td>' +
        '</tr>';
      }).join('');

      keys.forEach(function (fk) {
        var tr = tbody.querySelector('[data-feat-row="' + fk + '"]');
        var f = features[fk] || {};
        if (tr) {
          tr.querySelector('[data-f-mod]').value = f.model_id || '';
          tr.querySelector('[data-f-mode]').value = f.mode || 'standard';
        }
      });

      tbody.querySelectorAll('[data-f-save]').forEach(function (b) {
        b.addEventListener('click', function () {
          var fk = b.getAttribute('data-f-save');
          var tr = tbody.querySelector('[data-feat-row="' + fk + '"]');
          var payload = {
            kind: 'feature',
            feature: fk,
            enabled: tr.querySelector('[data-f-en]').value === '1',
            model_id: tr.querySelector('[data-f-mod]').value ? Number(tr.querySelector('[data-f-mod]').value) : null,
            allow_fallback_business_data: tr.querySelector('[data-f-fb]').value === '1',
            mode: tr.querySelector('[data-f-mode]').value
          };
          jsonPost(aiUrl, 'save_settings', payload).then(function () {
            showBanner('vt-ai-prov-banner', 'Feature routing saved for ' + fk + '.', 'good');
          }).catch(function (e) { showBanner('vt-ai-prov-banner', e.message, 'danger'); });
        });
      });
    }

    function load() {
      jsonGet(aiUrl, { report: 'configuration' }).then(function (data) {
        cfgData = data;
        var gate = document.getElementById('vt-ai-live-gate-badge');
        if (gate) {
          gate.textContent = data.live_requests_enabled ? 'Host Live Requests: Enabled' : 'Host Live Requests: Disabled';
          gate.className = 'vt-badge ' + (data.live_requests_enabled ? 'vt-badge--good' : 'vt-badge--warn');
        }
        var g = data.global || {};
        document.getElementById('ai-glob-enabled').value = g.enabled ? '1' : '0';
        document.getElementById('ai-glob-max-req').value = g.max_requests_daily || 200;
        document.getElementById('ai-glob-max-tok').value = g.max_tokens_daily || 500000;
        document.getElementById('ai-glob-max-pend').value = g.max_pending_jobs_per_admin || 5;
        var providers = data.providers || [];
        var models = data.models || [];
        var routingModels = models.filter(function (model) { return !modelNeedsLimits(model); });
        fillProviderSelects(providers, routingModels, g);
        renderProviders(providers);
        renderModels(models, providers);
        renderFeatures(data.features || {}, routingModels, data.modes || ['standard', 'deep']);
      }).catch(function (err) {
        showBanner('vt-ai-prov-banner', err.message, 'warn');
      });
    }

    document.getElementById('vt-ai-global-save')?.addEventListener('click', function () {
      jsonPost(aiUrl, 'save_settings', {
        kind: 'global',
        enabled: document.getElementById('ai-glob-enabled').value === '1',
        default_provider_id: document.getElementById('ai-glob-provider').value ? Number(document.getElementById('ai-glob-provider').value) : null,
        default_model_id: document.getElementById('ai-glob-model').value ? Number(document.getElementById('ai-glob-model').value) : null,
        max_requests_daily: Number(document.getElementById('ai-glob-max-req').value || 200),
        max_tokens_daily: Number(document.getElementById('ai-glob-max-tok').value || 500000),
        max_pending_jobs_per_admin: Number(document.getElementById('ai-glob-max-pend').value || 5)
      }).then(function () {
        showBanner('vt-ai-prov-banner', 'Global AI settings saved.', 'good');
        load();
      }).catch(function (e) { showBanner('vt-ai-prov-banner', e.message, 'danger'); });
    });

    document.getElementById('vt-ai-prov-new-btn')?.addEventListener('click', function () {
      providerForm.reset();
      providerDetails.open = false;
      document.getElementById('prov-id').value = '';
      document.getElementById('vt-ai-prov-editor-title').textContent = 'Add Provider';
      revealEditor(document.getElementById('vt-ai-prov-editor'), 'prov-name');
    });
    document.getElementById('vt-ai-prov-cancel')?.addEventListener('click', function () { document.getElementById('vt-ai-prov-editor').hidden = true; });
    document.getElementById('vt-ai-prov-cancel-footer')?.addEventListener('click', function () { document.getElementById('vt-ai-prov-editor').hidden = true; });
    document.getElementById('vt-ai-prov-save')?.addEventListener('click', function () {
      if (providerDetails.querySelector(':invalid')) providerDetails.open = true;
      if (!providerForm.reportValidity()) return;
      var payload = {
        name: document.getElementById('prov-name').value.trim(),
        protocol: document.getElementById('prov-protocol').value,
        active: document.getElementById('prov-active').value === '1',
        capabilities: {}
      };
      providerFields.forEach(function (field) {
        var name = field.dataset.providerConfig;
        var value = field.value.trim();
        if (field.type === 'number') {
          payload[name] = value === '' ? null : field.valueAsNumber;
        } else if (name === 'allow_business_data') {
          payload[name] = value === '1';
        } else if (name === 'models_endpoint' || name === 'tokens_endpoint') {
          payload[name] = value || null;
        } else {
          payload[name] = value;
        }
      });
      providerCapabilities.forEach(function (field) {
        payload.capabilities[field.dataset.providerCapability] = field.checked;
      });
      var id = document.getElementById('prov-id').value;
      if (id) payload.id = Number(id);
      var key = document.getElementById('prov-api-key').value.trim();
      if (key) payload.api_key = key;

      jsonPost(aiUrl, 'save_provider', payload).then(function () {
        document.getElementById('vt-ai-prov-editor').hidden = true;
        document.getElementById('prov-api-key').value = '';
        showBanner('vt-ai-prov-banner', 'Provider saved with encrypted credentials.', 'good');
        load();
      }).catch(function (e) { showBanner('vt-ai-prov-banner', e.message, 'danger'); });
    });

    function openModelEditor(model) {
      modelForm.reset();
      document.getElementById('mod-id').value = model?.id ?? '';
      document.getElementById('vt-ai-model-editor-title').textContent = model ? ('Configuring Model: ' + (model.name || model.identifier)) : 'Add Model';
      document.getElementById('mod-provider').disabled = Boolean(model);
      if (model) {
        var config = model.config || {};
        document.getElementById('mod-provider').value = model.provider_id;
        document.getElementById('mod-identifier').value = model.identifier;
        document.getElementById('mod-name').value = model.name;
        document.getElementById('mod-ctx').value = config.context_window ?? '';
        document.getElementById('mod-max-in').value = config.max_input_tokens ?? '';
        document.getElementById('mod-max-out').value = config.max_output_tokens ?? '';
        document.getElementById('mod-in-price').value = config.input_price_per_million ?? '';
        document.getElementById('mod-out-price').value = config.output_price_per_million ?? '';
        document.getElementById('mod-currency').value = config.price_currency ?? '';
        document.getElementById('mod-active').value = model.active ? '1' : '0';
      }
      revealEditor(document.getElementById('vt-ai-model-editor'), model ? 'mod-name' : 'mod-identifier');
    }

    document.getElementById('vt-ai-model-new-btn')?.addEventListener('click', function () { openModelEditor(); });
    document.getElementById('vt-ai-model-cancel')?.addEventListener('click', function () { document.getElementById('vt-ai-model-editor').hidden = true; });
    document.getElementById('vt-ai-model-cancel-footer')?.addEventListener('click', function () { document.getElementById('vt-ai-model-editor').hidden = true; });
    document.getElementById('vt-ai-model-save')?.addEventListener('click', function () {
      if (!modelForm.reportValidity()) return;
      var payload = {
        provider_id: Number(document.getElementById('mod-provider').value),
        identifier: document.getElementById('mod-identifier').value.trim(),
        name: document.getElementById('mod-name').value.trim(),
        context_window: document.getElementById('mod-ctx').valueAsNumber,
        max_input_tokens: document.getElementById('mod-max-in').valueAsNumber,
        max_output_tokens: document.getElementById('mod-max-out').valueAsNumber,
        active: document.getElementById('mod-active').value === '1',
        price_currency: document.getElementById('mod-currency').value.trim()
      };
      var id = document.getElementById('mod-id').value;
      if (id) payload.id = Number(id);
      var ip = document.getElementById('mod-in-price').value;
      var op = document.getElementById('mod-out-price').value;
      if (ip !== '') payload.input_price_per_million = Number(ip);
      if (op !== '') payload.output_price_per_million = Number(op);

      jsonPost(aiUrl, 'save_model', payload).then(function () {
        document.getElementById('vt-ai-model-editor').hidden = true;
        showBanner('vt-ai-prov-banner', 'Model saved.', 'good');
        load();
      }).catch(function (e) { showBanner('vt-ai-prov-banner', e.message, 'danger'); });
    });

    load();
  }

  /* ===================== 3. AI EXPERTS & BUSINESS STRATEGY ===================== */
  function initAiSettings() {
    function load() {
      Promise.all([
        jsonGet(aiUrl, { report: 'configuration' }),
        jsonGet(aiUrl, { report: 'tools' })
      ]).then(function (res) {
        var cfg = res[0];
        var toolsData = res[1];
        var k = cfg.knowledge || {};
        document.getElementById('know-name').value = k.name || '';
        document.getElementById('know-city').value = k.city || '';
        document.getElementById('know-service-area').value = k.service_area || '';
        document.getElementById('know-localities').value = k.localities || '';
        document.getElementById('know-segments').value = k.customer_groups || '';
        document.getElementById('know-languages').value = k.languages || '';
        document.getElementById('know-budget').value = k.monthly_budget || '';
        document.getElementById('know-cac').value = k.target_cac || '';
        document.getElementById('know-profit').value = k.target_profitability || '';
        document.getElementById('know-goals').value = k.goals || '';
        document.getElementById('know-instructions').value = k.instructions || '';

        var experts = cfg.experts || {};
        var models = cfg.models || [];
        var mOpts = '<option value="">Inherit Feature/Global Default</option>' + models.map(function (m) {
          return '<option value="' + esc(m.id) + '">' + esc(m.name) + '</option>';
        }).join('');
        var tbody = document.getElementById('vt-ai-experts-body');
        if (tbody) {
          var slugs = Object.keys(experts);
          tbody.innerHTML = slugs.map(function (slug) {
            var ex = experts[slug] || {};
            return '<tr data-exp-row="' + esc(slug) + '">' +
              '<td><strong>' + esc(ex.name || slug) + '</strong><br><small><code>' + esc(slug) + '</code></small></td>' +
              '<td><select class="vt-select vt-select--inline" data-ex-en><option value="1"' + (ex.enabled ? ' selected' : '') + '>Enabled</option><option value="0"' + (!ex.enabled ? ' selected' : '') + '>Disabled</option></select></td>' +
              '<td><select class="vt-select vt-select--inline" data-ex-mod>' + mOpts + '</select></td>' +
              '<td><input type="text" class="vt-input" data-ex-inst value="' + esc(ex.instructions || '') + '" placeholder="Expert instructions…"></td>' +
              '<td><button type="button" class="vt-btn vt-btn--primary vt-btn--sm" data-ex-save="' + esc(slug) + '">Save</button></td>' +
            '</tr>';
          }).join('');
          slugs.forEach(function (slug) {
            var tr = tbody.querySelector('[data-exp-row="' + slug + '"]');
            if (tr) tr.querySelector('[data-ex-mod]').value = (experts[slug] && experts[slug].model_id) || '';
          });
          tbody.querySelectorAll('[data-ex-save]').forEach(function (b) {
            b.addEventListener('click', function () {
              var slug = b.getAttribute('data-ex-save');
              var tr = tbody.querySelector('[data-exp-row="' + slug + '"]');
              jsonPost(aiUrl, 'save_settings', {
                kind: 'expert',
                expert: slug,
                enabled: tr.querySelector('[data-ex-en]').value === '1',
                model_id: tr.querySelector('[data-ex-mod]').value ? Number(tr.querySelector('[data-ex-mod]').value) : null,
                instructions: tr.querySelector('[data-ex-inst]').value
              }).then(function () {
                showBanner('vt-ai-set-banner', 'Saved expert configuration: ' + slug, 'good');
              }).catch(function (e) { showBanner('vt-ai-set-banner', e.message, 'danger'); });
            });
          });
        }

        var tools = toolsData.tools || [];
        var cnt = document.getElementById('vt-ai-tools-count');
        var list = document.getElementById('vt-ai-tools-list');
        if (cnt) cnt.textContent = String(tools.length);
        if (list) {
          list.innerHTML = tools.map(function (t) {
            return '<div style="padding:8px 10px;border:1px solid var(--vt-line);border-radius:8px;font-size:12.5px;"><code>' + esc(t.name) + '</code> — ' + esc(t.description || '') + '</div>';
          }).join('');
        }
      }).catch(function (err) { showBanner('vt-ai-set-banner', err.message, 'warn'); });
    }

    document.getElementById('vt-ai-apply-planned-preset')?.addEventListener('click', function () {
      document.getElementById('know-budget').value = '3500';
      document.getElementById('know-goals').value = 'Initial testing strategy (future use only): Partner Recruitment 60%, Customer Acquisition 40% (₹500/day × 7 days = ₹3,500). Subsequent planned strategy: Customer Acquisition 70%, Partner Recruitment 30%. Evaluate actual performance before recommending any budget change.';
    });

    document.getElementById('vt-ai-know-save')?.addEventListener('click', function () {
      var kPayload = {
        kind: 'knowledge',
        name: document.getElementById('know-name').value.trim(),
        city: document.getElementById('know-city').value.trim(),
        service_area: document.getElementById('know-service-area').value.trim(),
        localities: document.getElementById('know-localities').value.trim(),
        customer_groups: document.getElementById('know-segments').value.trim(),
        languages: document.getElementById('know-languages').value.trim(),
        goals: document.getElementById('know-goals').value.trim(),
        instructions: document.getElementById('know-instructions').value.trim()
      };
      var bVal = document.getElementById('know-budget').value.trim();
      var cVal = document.getElementById('know-cac').value.trim();
      var pVal = document.getElementById('know-profit').value.trim();
      if (bVal !== '') kPayload.monthly_budget = Number(bVal);
      if (cVal !== '') kPayload.target_cac = Number(cVal);
      if (pVal !== '') kPayload.target_profitability = Number(pVal);
      jsonPost(aiUrl, 'save_settings', kPayload).then(function () {
        showBanner('vt-ai-set-banner', 'Business strategy profile saved (planning assumptions only).', 'good');
      }).catch(function (e) { showBanner('vt-ai-set-banner', e.message, 'danger'); });
    });

    load();
  }

  /* ===================== 4. ASK AI & INVESTIGATIONS ===================== */
  function initAskAi() {
    var activeConvId = null;
    var activeJobId = null;
    var jobsPage = 1;
    var pollTimer = null;

    var urlQ = new URLSearchParams(window.location.search);
    if (urlQ.get('question')) {
      var qEl = document.getElementById('ask-question');
      if (qEl) qEl.value = urlQ.get('question');
    }

    function loadWorkflowsAndAccounts() {
      jsonGet(campUrl, { report: 'workflows' }).then(function (w) {
        var sel = document.getElementById('ask-type');
        if (!sel) return;
        var wfs = w.workflows || {};
        Object.keys(wfs).forEach(function (k) {
          var opt = document.createElement('option');
          opt.value = k;
          opt.textContent = k.replace(/_/g, ' ') + ' (' + (wfs[k].focus || 'Investigation') + ')';
          sel.appendChild(opt);
        });
      }).catch(function () {});

      if (metaUrl) {
        jsonGet(metaUrl, { report: 'connections' }).then(function (conn) {
          var sel = document.getElementById('ask-account');
          if (!sel) return;
          (conn.accounts || []).forEach(function (a) {
            var opt = document.createElement('option');
            opt.value = a.account_id;
            opt.textContent = (a.name || a.account_id) + ' (' + a.account_id + ')';
            sel.appendChild(opt);
          });
        }).catch(function () {});
      }
    }

    function loadConversations() {
      jsonGet(aiUrl, { report: 'conversations', page: 1 }).then(function (data) {
        var box = document.getElementById('vt-ai-conv-list');
        var rows = data.rows || [];
        if (!box) return;
        box.innerHTML = rows.length ? rows.map(function (c) {
          var active = String(activeConvId) === String(c.id);
          return '<button type="button" class="vt-conv-item' + (active ? ' is-active' : '') + '" data-conv-open="' + esc(c.id) + '">' +
            '<span class="vt-conv-item-title">' + esc(c.title) + '</span>' +
            '<span class="vt-conv-item-id">#' + esc(c.id) + '</span></button>';
        }).join('') : '<div class="vt-ask-empty">No conversations yet. Enter a title above and click New to start a thread.</div>';

        box.querySelectorAll('[data-conv-open]').forEach(function (b) {
          b.addEventListener('click', function () { openConversation(Number(b.getAttribute('data-conv-open'))); });
        });
      }).catch(function () {});
    }

    function openConversation(cid) {
      activeConvId = cid;
      document.getElementById('vt-ai-clear-conv-btn').hidden = false;
      loadConversations();
      jsonGet(aiUrl, { report: 'conversation', id: cid, page: 1 }).then(function (data) {
        var conv = data.conversation || {};
        document.getElementById('vt-ai-active-conv-label').textContent = 'Replying in Conversation #' + cid + ': ' + (conv.title || '');
        var msgs = data.messages || [];
        var box = document.getElementById('vt-ai-conv-messages');
        box.innerHTML = msgs.length ? msgs.map(function (m) {
          var sum = (m.result && m.result.summary) ? m.result.summary : (m.error_message || ('Status: ' + m.status));
          var stClass = m.status === 'completed' ? 'good' : (m.status === 'failed' || m.status === 'cancelled' ? 'danger' : 'info');
          return '<div class="vt-ask-turn">' +
            '<div class="vt-ask-turn-q"><span>Q: ' + esc(m.question || 'Investigation') + '</span>' + badgeHtml(m.status, stClass) + '</div>' +
            '<div class="vt-ask-turn-sum">' + esc(sum) + '</div>' +
            '<div><button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" data-job-open="' + esc(m.id) + '">Inspect Evidence (Job #' + esc(m.id) + ')</button></div>' +
          '</div>';
        }).join('') : '<div class="vt-ask-empty">No messages in this thread yet. Submit a question on the right.</div>';

        box.querySelectorAll('[data-job-open]').forEach(function (b) {
          b.addEventListener('click', function () { loadJob(Number(b.getAttribute('data-job-open'))); });
        });
      }).catch(function (e) { showBanner('vt-ai-ask-banner', e.message, 'warn'); });
    }

    function loadJob(jobId) {
      activeJobId = jobId;
      var panel = document.getElementById('vt-ai-job-panel');
      if (panel) {
        panel.hidden = false;
        panel.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
      }
      if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }

      function fetchOnce() {
        jsonGet(aiUrl, { report: 'job', id: jobId }).then(function (j) {
          document.getElementById('vt-ai-job-title').textContent = 'Job #' + j.id + ' — ' + (j.investigation && j.investigation.type ? j.investigation.type : j.feature);
          document.getElementById('vt-ai-job-meta').textContent = 'Stage: ' + (j.stage || '—') + ' · Attempts: ' + (j.attempts || 0) + ' · Created: ' + (j.created_at || '—');
          var jb = document.getElementById('vt-ai-job-badge');
          jb.textContent = j.status;
          jb.className = 'vt-badge vt-badge--' + (j.status === 'completed' ? 'good' : (j.status === 'failed' || j.status === 'cancelled' ? 'danger' : 'info'));

          var openState = ['queued', 'running', 'retry'].indexOf(j.status) !== -1;
          document.getElementById('vt-ai-job-cancel').hidden = !openState;
          if (!openState && pollTimer) { clearInterval(pollTimer); pollTimer = null; }

          var body = document.getElementById('vt-ai-job-body');
          var r = j.result || null;
          if (!r) {
            body.innerHTML = j.error_message
              ? '<div class="vt-alert vt-alert--danger">' + esc(j.error_message) + '</div>'
              : '<p style="font-size:13px;">Waiting for background AI worker (status: ' + esc(j.status) + ', stage: ' + esc(j.stage || 'queued') + ').</p>';
          } else {
            var ev = r.evidence || {};
            var findings = (r.findings || []).map(function (f) { return '<li>' + esc(typeof f === 'string' ? f : (f.text || f.finding || JSON.stringify(f))) + '</li>'; }).join('');
            var recs = (r.recommended_actions || []).map(function (a) {
              return '<div style="padding:8px;border:1px solid var(--vt-line);border-radius:8px;"><strong>' + esc(a.type || a.action || 'Action') + ':</strong> ' + esc(a.reasoning_summary || a.manual_action || '') + '</div>';
            }).join('');
            var evHtml = Object.keys(ev).map(function (ek) {
              return '<details style="font-size:12px;"><summary><code>' + esc(ek) + '</code> — ' + esc(ev[ek].tool || '') + ' (' + esc(ev[ek].observed_at_utc || '') + ')</summary><pre style="white-space:pre-wrap;font-size:11px;margin-top:4px;">' + esc(JSON.stringify(ev[ek].data, null, 2)) + '</pre></details>';
            }).join('');
            body.innerHTML = '<div style="display:grid;gap:10px;">' +
              '<div><strong>Executive Summary:</strong><p style="margin:4px 0;">' + esc(r.summary || '—') + '</p></div>' +
              (findings ? '<div><strong>Findings:</strong><ul style="margin:4px 0;padding-left:18px;">' + findings + '</ul></div>' : '') +
              (recs ? '<div style="display:grid;gap:6px;"><strong>Recommended Actions:</strong>' + recs + '</div>' : '') +
              (evHtml ? '<div style="display:grid;gap:6px;"><strong>Tool Evidence:</strong>' + evHtml + '</div>' : '') +
            '</div>';
          }

          var stages = j.stages || [];
          if (stages.length) {
            body.innerHTML += '<details style="margin-top:10px;"><summary style="font-size:12.5px;cursor:pointer;">Worker Stage Trace (' + stages.length + ')</summary>' +
              '<ul style="font-size:12px;margin-top:6px;">' + stages.map(function (s) {
                return '<li><code>' + esc(s.created_at) + '</code> [' + esc(s.stage) + '] ' + esc(s.event) + (s.detail ? (' — ' + esc(s.detail)) : '') + '</li>';
              }).join('') + '</ul></details>';
          }
        }).catch(function (e) { showBanner('vt-ai-ask-banner', e.message, 'warn'); });
      }

      fetchOnce();
      pollTimer = setInterval(fetchOnce, 2500);
    }

    function loadJobs() {
      jsonGet(aiUrl, { report: 'jobs', page: jobsPage }).then(function (data) {
        var tbody = document.getElementById('vt-ai-jobs-body');
        var rows = data.rows || [];
        tbody.innerHTML = rows.length ? rows.map(function (j) {
          var stClass = j.status === 'completed' ? 'good' : (j.status === 'failed' || j.status === 'cancelled' ? 'danger' : (j.status === 'running' ? 'warn' : 'info'));
          return '<tr>' +
            '<td><strong>#' + esc(j.id) + '</strong></td>' +
            '<td><strong>' + esc(j.feature) + '</strong>' + (j.investigation && j.investigation.type ? ('<span class="vt-table-sub">' + esc(j.investigation.type) + '</span>') : '') + '</td>' +
            '<td>' + esc((j.question || '—').slice(0, 90)) + '</td>' +
            '<td>' + badgeHtml(j.status, stClass) + (j.stage ? '<span class="vt-table-sub">' + esc(j.stage) + '</span>' : '') + '</td>' +
            '<td><small>' + esc(j.created_at || '—') + '</small></td>' +
            '<td><button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" data-job-view="' + esc(j.id) + '">Inspect</button></td>' +
          '</tr>';
        }).join('') : '<tr><td colspan="6">No jobs submitted yet.</td></tr>';
        tbody.querySelectorAll('[data-job-view]').forEach(function (b) {
          b.addEventListener('click', function () { loadJob(Number(b.getAttribute('data-job-view'))); });
        });
        document.getElementById('vt-ai-jobs-prev').disabled = jobsPage <= 1;
        document.getElementById('vt-ai-jobs-next').disabled = rows.length < 25;
      }).catch(function (e) { showBanner('vt-ai-ask-banner', e.message, 'warn'); });
    }

    document.getElementById('vt-ai-conv-create')?.addEventListener('click', function () {
      var title = document.getElementById('vt-ai-conv-title').value.trim();
      if (!title) return;
      jsonPost(aiUrl, 'create_conversation', { title: title }).then(function (r) {
        document.getElementById('vt-ai-conv-title').value = '';
        openConversation(r.data.id);
      }).catch(function (e) { showBanner('vt-ai-ask-banner', e.message, 'danger'); });
    });

    document.getElementById('vt-ai-clear-conv-btn')?.addEventListener('click', function () {
      activeConvId = null;
      document.getElementById('vt-ai-clear-conv-btn').hidden = true;
      document.getElementById('vt-ai-active-conv-label').textContent = 'Standalone request (or select a conversation on the left)';
      loadConversations();
    });

    document.getElementById('vt-ai-submit-btn')?.addEventListener('click', function () {
      var type = document.getElementById('ask-type').value;
      var q = document.getElementById('ask-question').value.trim();
      var from = document.getElementById('ask-from').value;
      var to = document.getElementById('ask-to').value;
      if (type === '_general') {
        if (!q) { showBanner('vt-ai-ask-banner', 'Enter a business question first.', 'warn'); return; }
        var payload = { question: q };
        if (activeConvId) payload.conversation_id = activeConvId;
        if (from && to) payload.context = { from: from, to: to };
        jsonPost(aiUrl, 'analyse', payload).then(function (r) {
          showBanner('vt-ai-ask-banner', 'Queued analysis Job #' + r.data.job_id, 'good');
          loadJob(r.data.job_id);
          loadJobs();
        }).catch(function (e) { showBanner('vt-ai-ask-banner', e.message, 'danger'); });
      } else {
        var acct = document.getElementById('ask-account').value;
        var lvl = document.getElementById('ask-level').value;
        var eid = document.getElementById('ask-entity-id').value.trim();
        var scope = { level: lvl };
        if (acct) scope.account_id = acct;
        if (eid && lvl !== 'account') scope.entity_id = eid;
        if (from && to) { scope.from = from; scope.to = to; }
        var invPayload = { type: type, scope: scope };
        if (q) invPayload.question = q;
        if (activeConvId) invPayload.conversation_id = activeConvId;
        jsonPost(campUrl, 'investigate', invPayload).then(function (r) {
          showBanner('vt-ai-ask-banner', 'Queued investigation Job #' + r.data.job_id, 'good');
          loadJob(r.data.job_id);
          loadJobs();
        }).catch(function (e) { showBanner('vt-ai-ask-banner', e.message, 'danger'); });
      }
    });

    document.getElementById('vt-ai-job-refresh')?.addEventListener('click', function () { if (activeJobId) loadJob(activeJobId); });
    document.getElementById('vt-ai-job-cancel')?.addEventListener('click', function () {
      if (!activeJobId) return;
      jsonPost(aiUrl, 'cancel', { id: activeJobId }).then(function () {
        loadJob(activeJobId);
        loadJobs();
      }).catch(function (e) { showBanner('vt-ai-ask-banner', e.message, 'danger'); });
    });
    document.getElementById('vt-ai-jobs-prev')?.addEventListener('click', function () { if (jobsPage > 1) { jobsPage--; loadJobs(); } });
    document.getElementById('vt-ai-jobs-next')?.addEventListener('click', function () { jobsPage++; loadJobs(); });

    loadWorkflowsAndAccounts();
    loadConversations();
    loadJobs();
    if (urlQ.get('job_id')) loadJob(Number(urlQ.get('job_id')));
  }

  /* ===================== 5. AI ACTION CENTER ===================== */
  function initActionCenter() {
    var page = 1;
    function load() {
      var params = {
        report: 'recommendations',
        period: document.getElementById('vt-rec-period').value,
        page: page
      };
      var st = document.getElementById('vt-rec-status').value;
      if (st) params.status = st;

      jsonGet(aiUrl, params).then(function (data) {
        var rows = data.rows || [];
        var list = document.getElementById('vt-rec-list');
        document.getElementById('vt-rec-page-info').textContent = 'Page ' + data.page + ' (' + rows.length + ' of ' + (data.total || 0) + ')';
        document.getElementById('vt-rec-prev').disabled = page <= 1;
        document.getElementById('vt-rec-next').disabled = rows.length < (data.page_size || 25);

        if (!rows.length) {
          list.innerHTML = '<section class="vt-card"><strong>No recommendations in this period/status.</strong><p class="vt-card-sub">Run an investigation in Ask AI &amp; Investigations to generate evidence-linked recommendations.</p></section>';
          return;
        }

        list.innerHTML = rows.map(function (row) {
          var a = row.action || {};
          var rev = row.review || { status: 'pending_review', history: [] };
          var stKind = rev.status === 'completed' ? 'good' : (rev.status === 'accepted' ? 'info' : (rev.status === 'rejected' ? 'danger' : 'warn'));
          var btns = '';
          if (rev.status === 'pending_review') {
            btns = '<button type="button" class="vt-btn vt-btn--primary vt-btn--sm" data-rec-act="accepted" data-job="' + row.job_id + '" data-idx="' + row.action_index + '" data-exp="pending_review">Accept</button>' +
              '<button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" data-rec-act="rejected" data-job="' + row.job_id + '" data-idx="' + row.action_index + '" data-exp="pending_review">Reject</button>';
          } else if (rev.status === 'accepted') {
            btns = '<button type="button" class="vt-btn vt-btn--primary vt-btn--sm" data-rec-act="completed" data-job="' + row.job_id + '" data-idx="' + row.action_index + '" data-exp="accepted">Mark Completed</button>' +
              '<button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" data-rec-act="rejected" data-job="' + row.job_id + '" data-idx="' + row.action_index + '" data-exp="accepted">Reject</button>';
          }
          return '<article class="vt-card vt-animate-in">' +
            '<div class="vt-card-head">' +
              '<div>' + badgeHtml(rev.status.replace(/_/g, ' '), stKind) + ' <strong style="margin-left:6px;">' + esc(a.action || a.type || 'Recommendation') + '</strong>' +
              (a.target ? (' <small style="color:var(--vt-muted);">Target: ' + esc(typeof a.target === 'string' ? a.target : JSON.stringify(a.target)) + '</small>') : '') + '</div>' +
              '<div style="display:flex;gap:6px;flex-wrap:wrap;">' + btns +
                '<a href="?page=ask-ai&job_id=' + esc(row.job_id) + '" class="vt-btn vt-btn--secondary vt-btn--sm">Evidence (Job #' + esc(row.job_id) + ')</a>' +
              '</div>' +
            '</div>' +
            '<div style="display:grid;gap:4px;font-size:13px;">' +
              '<div><strong>Why / Reasoning:</strong> ' + esc(a.reasoning_summary || '—') + '</div>' +
              (a.manual_action ? '<div><strong>Manual Action:</strong> ' + esc(a.manual_action) + '</div>' : '') +
              (a.confidence_limitations ? '<div><strong>Confidence &amp; Limitations:</strong> ' + esc(a.confidence_limitations) + '</div>' : '') +
              (a.success_measure ? '<div><strong>Success Measure:</strong> ' + esc(a.success_measure) + '</div>' : '') +
            '</div>' +
          '</article>';
        }).join('');

        list.querySelectorAll('[data-rec-act]').forEach(function (b) {
          b.addEventListener('click', function () {
            jsonPost(aiUrl, 'set_recommendation_status', {
              job_id: Number(b.getAttribute('data-job')),
              action_index: Number(b.getAttribute('data-idx')),
              expected_status: b.getAttribute('data-exp'),
              status: b.getAttribute('data-rec-act')
            }).then(function () {
              showBanner('vt-rec-banner', 'Recommendation status updated to ' + b.getAttribute('data-rec-act') + '.', 'good');
              load();
            }).catch(function (e) { showBanner('vt-rec-banner', e.message, 'danger'); });
          });
        });
      }).catch(function (e) { showBanner('vt-rec-banner', e.message, 'warn'); });
    }

    document.getElementById('vt-rec-apply')?.addEventListener('click', function () { page = 1; load(); });
    document.getElementById('vt-rec-prev')?.addEventListener('click', function () { if (page > 1) { page--; load(); } });
    document.getElementById('vt-rec-next')?.addEventListener('click', function () { page++; load(); });
    load();
  }

  /* ===================== 6. AI AUTOMATION & TRIGGERS ===================== */
  function initAutomation() {
    function loadConfig() {
      jsonGet(campUrl, { report: 'configuration' }).then(function (data) {
        var pol = data.decisions || {};
        document.getElementById('pol-days').value = pol.minimum_closed_days || '';
        document.getElementById('pol-clicks').value = pol.minimum_clicks || '';
        document.getElementById('pol-conv').value = pol.minimum_conversions || '';
        document.getElementById('pol-spend').value = pol.minimum_spend || '';
        document.getElementById('pol-age').value = pol.minimum_entity_age_days || '';
        document.getElementById('pol-sync').value = pol.maximum_sync_age_hours || '';

        var trigs = data.triggers || {};
        var tbody = document.getElementById('vt-trig-config-body');
        var keys = Object.keys(trigs);
        tbody.innerHTML = keys.map(function (tk) {
          var t = trigs[tk] || {};
          return '<tr data-trig-row="' + esc(tk) + '">' +
            '<td><strong>' + esc(tk.replace(/_/g, ' ')) + '</strong><br><small style="color:var(--vt-muted);">' + esc(t.investigation_type || '') + '</small></td>' +
            '<td><select class="vt-select vt-select--inline" data-t-en><option value="1"' + (t.enabled ? ' selected' : '') + '>Enabled</option><option value="0"' + (!t.enabled ? ' selected' : '') + '>Disabled</option></select></td>' +
            '<td><input type="text" class="vt-input vt-input--inline" data-t-acct value="' + esc(t.account_id || '') + '" placeholder="Account ID"></td>' +
            '<td><input type="number" class="vt-input vt-input--inline" data-t-cool value="' + esc(t.cooldown_minutes || 60) + '" placeholder="Cooldown (m)"><br><input type="text" class="vt-input vt-input--inline" style="margin-top:4px;" data-t-time value="' + esc(t.local_time || '') + '" placeholder="HH:MM (if clock)"></td>' +
            '<td><input type="number" step="0.01" class="vt-input vt-input--inline" data-t-thr value="' + esc(t.threshold !== null && t.threshold !== undefined ? t.threshold : '') + '" placeholder="Threshold"><br><input type="number" class="vt-input vt-input--inline" style="margin-top:4px;" data-t-obs value="' + esc(t.minimum_observations !== null && t.minimum_observations !== undefined ? t.minimum_observations : '') + '" placeholder="Min obs"></td>' +
            '<td><button type="button" class="vt-btn vt-btn--primary vt-btn--sm" data-t-save="' + esc(tk) + '">Save</button></td>' +
          '</tr>';
        }).join('');

        tbody.querySelectorAll('[data-t-save]').forEach(function (b) {
          b.addEventListener('click', function () {
            var tk = b.getAttribute('data-t-save');
            var tr = tbody.querySelector('[data-trig-row="' + tk + '"]');
            var payload = {
              trigger: tk,
              enabled: tr.querySelector('[data-t-en]').value === '1',
              account_id: tr.querySelector('[data-t-acct]').value.trim(),
              cooldown_minutes: Number(tr.querySelector('[data-t-cool]').value || 60)
            };
            var lt = tr.querySelector('[data-t-time]').value.trim();
            var thr = tr.querySelector('[data-t-thr]').value;
            var obs = tr.querySelector('[data-t-obs]').value;
            if (lt) payload.local_time = lt;
            if (thr !== '') payload.threshold = Number(thr);
            if (obs !== '') payload.minimum_observations = Number(obs);

            jsonPost(campUrl, 'save_trigger', payload).then(function () {
              showBanner('vt-auto-banner', 'Trigger saved: ' + tk, 'good');
            }).catch(function (e) { showBanner('vt-auto-banner', e.message, 'danger'); });
          });
        });
      }).catch(function (e) { showBanner('vt-auto-banner', e.message, 'warn'); });
    }

    function loadHistory() {
      jsonGet(campUrl, {
        report: 'trigger_history',
        period: document.getElementById('vt-trig-hist-period').value,
        scope: document.getElementById('vt-trig-hist-scope').value,
        page: 1
      }).then(function (data) {
        var rows = data.rows || [];
        var tbody = document.getElementById('vt-trig-history-body');
        tbody.innerHTML = rows.length ? rows.map(function (r) {
          return '<tr>' +
            '<td><code>' + esc(r.trigger_kind || '—') + '</code></td>' +
            '<td>' + esc(r.investigation_type || '—') + '</td>' +
            '<td>' + badgeHtml(r.status || 'unknown', r.status === 'completed' ? 'good' : (r.status === 'failed' ? 'danger' : 'info')) + ' (' + esc(r.stage || '') + ')</td>' +
            '<td>' + (r.job_id ? ('<a href="?page=ask-ai&job_id=' + esc(r.job_id) + '">Job #' + esc(r.job_id) + '</a>') : ('Audit #' + esc(r.audit_id || '—'))) + '</td>' +
            '<td><small>' + esc(r.created_at || '—') + '</small></td>' +
          '</tr>';
        }).join('') : '<tr><td colspan="5">No trigger executions recorded in this period.</td></tr>';
      }).catch(function (e) { showBanner('vt-auto-banner', e.message, 'warn'); });
    }

    document.getElementById('vt-pol-save')?.addEventListener('click', function () {
      var payload = {};
      [['pol-days','minimum_closed_days'],['pol-clicks','minimum_clicks'],['pol-conv','minimum_conversions'],['pol-spend','minimum_spend'],['pol-age','minimum_entity_age_days'],['pol-sync','maximum_sync_age_hours']].forEach(function (pair) {
        var v = document.getElementById(pair[0]).value;
        if (v !== '') payload[pair[1]] = Number(v);
      });
      jsonPost(campUrl, 'save_decision_policy', payload).then(function () {
        showBanner('vt-auto-banner', 'Decision policy thresholds saved.', 'good');
      }).catch(function (e) { showBanner('vt-auto-banner', e.message, 'danger'); });
    });

    document.getElementById('vt-trig-hist-refresh')?.addEventListener('click', loadHistory);
    document.getElementById('vt-trig-hist-period')?.addEventListener('change', loadHistory);
    document.getElementById('vt-trig-hist-scope')?.addEventListener('change', loadHistory);
    loadConfig();
    loadHistory();
  }

  /* ===================== 7. AI USAGE & COST ===================== */
  function initUsage() {
    var page = 1;
    function load() {
      jsonGet(aiUrl, {
        report: 'usage',
        summary: 1,
        period: document.getElementById('vt-use-period').value,
        scope: document.getElementById('vt-use-scope').value,
        group_by: document.getElementById('vt-use-group').value,
        page: page
      }).then(function (data) {
        var sum = data.summary || {};
        var costs = (sum.cost_by_currency || []).map(function (c) { return fmtMoney(c.estimated_cost, c.currency); }).join(' · ') || 'Unavailable';
        var sGrid = document.getElementById('vt-use-summary-grid');
        sGrid.innerHTML = [
          ['Total Requests', fmtNum(sum.requests_total)],
          ['Input Tokens', fmtNum(sum.input_tokens)],
          ['Output Tokens', fmtNum(sum.output_tokens)],
          ['Total Tokens', fmtNum(sum.total_tokens)],
          ['Estimated Cost', costs],
          ['Failed Requests', fmtNum(sum.failed_requests)]
        ].map(function (it) {
          return '<div class="vt-kpi-card"><div class="vt-kpi-top"><span class="vt-kpi-name">' + esc(it[0]) + '</span></div><div class="vt-kpi-val">' + esc(it[1]) + '</div></div>';
        }).join('');

        var grpRows = data.grouped_rows || [];
        document.getElementById('vt-use-grouped-body').innerHTML = grpRows.length ? grpRows.map(function (g) {
          var gc = (g.cost_by_currency || []).map(function (c) { return fmtMoney(c.estimated_cost, c.currency); }).join(' · ') || 'Unavailable';
          return '<tr><td><strong>' + esc(g.group_label || g.group_key || '—') + '</strong></td><td>' + fmtNum(g.requests_total) + '</td><td>' + fmtNum(g.input_tokens) + '</td><td>' + fmtNum(g.output_tokens) + '</td><td>' + fmtNum(g.total_tokens) + '</td><td>' + esc(gc) + '</td></tr>';
        }).join('') : '<tr><td colspan="6">No grouped usage rows in this period.</td></tr>';

        var rows = data.rows || [];
        document.getElementById('vt-use-ledger-body').innerHTML = rows.length ? rows.map(function (r) {
          return '<tr>' +
            '<td><small>' + esc(r.created_at || '—') + '</small></td>' +
            '<td><strong>' + esc(r.provider_name || '—') + '</strong><br><small>' + esc(r.model_name || 'Discovery/System') + '</small></td>' +
            '<td>' + esc(r.feature || '—') + ' / <code>' + esc(r.expert || '—') + '</code></td>' +
            '<td>' + fmtNum(r.input_tokens) + ' / ' + fmtNum(r.output_tokens) + '</td>' +
            '<td>' + esc(r.duration_ms || 0) + ' ms ' + badgeHtml(r.status || '—', r.status === 'completed' ? 'good' : 'warn') + '</td>' +
            '<td>' + (r.estimated_cost !== null ? fmtMoney(r.estimated_cost, r.cost_currency) : 'Unavailable') + '</td>' +
          '</tr>';
        }).join('') : '<tr><td colspan="6">No usage rows in this period.</td></tr>';
        document.getElementById('vt-use-prev').disabled = page <= 1;
        document.getElementById('vt-use-next').disabled = rows.length < (data.page_size || 25);
      }).catch(function (e) { showBanner('vt-use-banner', e.message, 'warn'); });
    }

    document.getElementById('vt-use-apply')?.addEventListener('click', function () { page = 1; load(); });
    document.getElementById('vt-use-prev')?.addEventListener('click', function () { if (page > 1) { page--; load(); } });
    document.getElementById('vt-use-next')?.addEventListener('click', function () { page++; load(); });
    load();
  }

  /* ===================== 8. PARTNER ACQUISITION ===================== */
  function initPartnerAcquisition() {
    function load() {
      jsonGet(finUrl, {
        report: 'partner_acquisition',
        period: document.getElementById('vt-pa-period').value,
        observation_days: document.getElementById('vt-pa-obs').value
      }).then(function (data) {
        var f = data.funnel || {};
        var ra = data.recruitment_attribution || {};
        var gm = (data.generated_orders && data.generated_orders.metrics) || {};

        var mVal = function (obj) { return (obj && typeof obj === 'object' && 'value' in obj) ? obj.value : obj; };
        var r2a = mVal(f.registration_to_activation_rate);
        var a2o = mVal(f.activation_to_first_order_rate);
        var fCards = [
          ['1. Portal Visits', 'Pending', 'Hub visit attribution not instrumented'],
          ['2. Registration Started', 'Pending', 'Hub step telemetry not instrumented'],
          ['3. Registration Completed', fmtNum(mVal(f.registrations)), 'Cohort by registration date'],
          ['4. Partner Approved', fmtNum(mVal(f.approvals)), 'Approved in observation window'],
          ['5. Partner Activated', fmtNum(mVal(f.activations)), 'Currently active: ' + fmtNum(mVal(f.currently_active))],
          ['6. First Partner Order', fmtNum(mVal(f.first_credited_order)), 'Reg-to-activation: ' + (r2a !== null && r2a !== undefined ? Number(r2a).toFixed(1) + '%' : 'Unavailable')],
          ['7. Verified Partner Orders', gm.verified_paid_orders ? fmtNum(gm.verified_paid_orders.value) : 'Unavailable', 'Activation-to-1st-order: ' + (a2o !== null && a2o !== undefined ? Number(a2o).toFixed(1) + '%' : 'Unavailable')]
        ];
        document.getElementById('vt-pa-funnel-grid').innerHTML = fCards.map(function (c) {
          var isPend = c[1] === 'Pending' || c[1] === 'Unavailable';
          return '<div class="vt-kpi-card' + (isPend ? ' vt-kpi-card--unavailable' : '') + '"><div class="vt-kpi-top"><span class="vt-kpi-name">' + esc(c[0]) + '</span>' + badgeHtml(isPend ? 'Pending' : 'Observed', isPend ? 'neutral' : 'good') + '</div><div class="vt-kpi-val">' + esc(c[1]) + '</div><div style="font-size:11.5px;color:var(--vt-muted);">' + esc(c[2]) + '</div></div>';
        }).join('');

        var aCards = [
          ['Partner Registration Cost', 'Pending', ra.reason || 'Objective-specific recruitment spend unavailable'],
          ['Cost Per Approved Partner', 'Pending', 'Requires recruitment ad attribution'],
          ['Cost Per Active Partner', 'Pending', 'Requires recruitment ad attribution'],
          ['Recruitment Ad Spend', 'Unavailable', 'Never mixed with storefront customer spend']
        ];
        document.getElementById('vt-pa-attr-grid').innerHTML = aCards.map(function (c) {
          return '<div class="vt-kpi-card vt-kpi-card--unavailable"><div class="vt-kpi-top"><span class="vt-kpi-name">' + esc(c[0]) + '</span>' + badgeHtml(c[1], 'neutral') + '</div><div class="vt-kpi-val vt-kpi-val--muted">' + esc(c[1]) + '</div><div style="font-size:11.5px;color:var(--vt-muted);">' + esc(c[2]) + '</div></div>';
        }).join('');

        var oKeys = [
          ['verified_paid_orders', 'Partner-Generated Orders', 'count'],
          ['gross_captured_revenue', 'Gross Captured Revenue', 'currency'],
          ['confirmed_refunds', 'Confirmed Refunds', 'currency'],
          ['net_revenue', 'Net Partner Revenue', 'currency'],
          ['partner_commissions', 'Partner Commissions', 'currency'],
          ['partner_reversals', 'Commission Reversals', 'currency'],
          ['contribution_before_ads', 'Partner Order Contribution', 'currency']
        ];
        document.getElementById('vt-pa-orders-grid').innerHTML = oKeys.map(function (k) {
          var m = gm[k[0]] || { value: null, state: 'unavailable' };
          var v = k[2] === 'count' ? fmtNum(m.value) : fmtMoney(m.value, 'INR');
          return '<div class="vt-kpi-card"><div class="vt-kpi-top"><span class="vt-kpi-name">' + esc(k[1]) + '</span>' + badgeHtml(m.state || 'unavailable', m.state === 'available' ? 'good' : 'neutral') + '</div><div class="vt-kpi-val">' + esc(v) + '</div></div>';
        }).join('');
      }).catch(function (e) { showBanner('vt-pa-banner', e.message, 'warn'); });
    }

    document.getElementById('vt-pa-apply')?.addEventListener('click', load);
    load();
  }

  document.addEventListener('DOMContentLoaded', function () {
    root = document.querySelector('.meta-marketing');
    if (!root) return;
    aiUrl = root.getAttribute('data-ai-url') || '';
    campUrl = root.getAttribute('data-campaign-ai-url') || '';
    finUrl = root.getAttribute('data-finance-url') || '';
    metaUrl = root.getAttribute('data-marketing-url') || '';
    csrfToken = root.getAttribute('data-csrf-token') || '';
    var page = root.getAttribute('data-active-page') || '';

    if (page === 'overview') initOverviewCommandCenter();
    else if (page === 'ai-providers') initAiProviders();
    else if (page === 'ai-settings') initAiSettings();
    else if (page === 'ask-ai') initAskAi();
    else if (page === 'ai-action-center') initActionCenter();
    else if (page === 'ai-automation') initAutomation();
    else if (page === 'ai-usage') initUsage();
    else if (page === 'partner-acquisition') initPartnerAcquisition();
  });
})();
