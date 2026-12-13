(function () {
  'use strict';

  var PALETTE = ['#245c3a', '#f5a623', '#0f766e', '#1d4e89', '#8a5a00'];

  function getFixtures() {
    var node = document.getElementById('vt-meta-fixtures');
    if (!node) return {};
    try {
      return JSON.parse(node.textContent || '{}');
    } catch (e) {
      return {};
    }
  }

  function setupCanvas(canvas, heightPx) {
    var dpr = Math.min(window.devicePixelRatio || 1, 2);
    var rect = canvas.getBoundingClientRect();
    var w = Math.max(260, Math.floor(rect.width || canvas.parentElement.clientWidth || 400));
    var h = heightPx || 240;
    canvas.width = w * dpr;
    canvas.height = h * dpr;
    canvas.style.height = h + 'px';
    var ctx = canvas.getContext('2d');
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    return { ctx: ctx, w: w, h: h };
  }

  function drawSparklines() {
    document.querySelectorAll('canvas[data-sparkline]').forEach(function (canvas) {
      var raw = [];
      try {
        raw = JSON.parse(canvas.getAttribute('data-sparkline') || '[]');
      } catch (e) {
        raw = [];
      }
      if (!raw.length) return;
      var box = setupCanvas(canvas, 28);
      var ctx = box.ctx, w = box.w, h = box.h;
      var min = Math.min.apply(null, raw);
      var max = Math.max.apply(null, raw);
      var span = max - min || 1;
      ctx.clearRect(0, 0, w, h);
      ctx.beginPath();
      raw.forEach(function (v, idx) {
        var x = (idx / Math.max(1, raw.length - 1)) * (w - 4) + 2;
        var y = h - 4 - ((v - min) / span) * (h - 8);
        if (idx === 0) ctx.moveTo(x, y);
        else ctx.lineTo(x, y);
      });
      ctx.strokeStyle = '#245c3a';
      ctx.lineWidth = 2;
      ctx.stroke();
    });
  }

  function buildSeries(datasetKey, data, metricFilter) {
    if (!data) return { labels: [], series: [] };
    if (datasetKey === 'revenue_spend_trend') {
      var s = [];
      if (!metricFilter || metricFilter === 'both' || metricFilter === 'revenue') {
        s.push({ name: 'Attributed Revenue (₹)', values: data.revenue || [], color: PALETTE[0] });
      }
      if (!metricFilter || metricFilter === 'both' || metricFilter === 'spend') {
        s.push({ name: 'Ad Spend (₹)', values: data.spend || [], color: PALETTE[1] });
      }
      return { labels: data.labels || [], series: s };
    }
    if (datasetKey === 'daily_orders') {
      return {
        labels: data.labels || [],
        series: [
          { name: 'Website Paid Orders', values: data.website_orders || [], color: PALETTE[0] },
          { name: 'Meta Reported Purchases', values: data.meta_purchases || [], color: PALETTE[2] }
        ]
      };
    }
    if (datasetKey === 'platform_performance') {
      return {
        labels: data.labels || [],
        series: [
          { name: 'Verified Orders', values: data.orders || [], color: PALETTE[0] }
        ]
      };
    }
    if (datasetKey === 'placement_performance') {
      return {
        labels: data.labels || [],
        series: [
          { name: 'Orders', values: data.orders || [], color: PALETTE[0] },
          { name: 'CPO (₹)', values: data.cpo || [], color: PALETTE[1] }
        ]
      };
    }
    if (datasetKey === 'age_distribution') {
      return {
        labels: data.labels || [],
        series: [
          { name: 'Orders', values: data.orders || [], color: PALETTE[0] },
          { name: 'CPO (₹)', values: data.cpo || [], color: PALETTE[1] }
        ]
      };
    }
    if (datasetKey === 'gender_distribution' || datasetKey === 'device_distribution') {
      return {
        labels: data.labels || [],
        series: [{ name: 'Share (%)', values: data.share || [], color: PALETTE[0] }]
      };
    }
    if (datasetKey === 'day_time_performance') {
      return {
        labels: data.labels || [],
        series: [{ name: 'Orders', values: data.orders || [], color: PALETTE[2] }]
      };
    }
    if (datasetKey === 'acquisition_retention') {
      return {
        labels: data.labels || [],
        series: [
          { name: 'New Customers', values: data.new_customers || [], color: PALETTE[0] },
          { name: 'Repeat Customers', values: data.repeat_customers || [], color: PALETTE[1] }
        ]
      };
    }
    if (datasetKey === 'budget_utilization') {
      return {
        labels: data.labels || [],
        series: [
          { name: 'Allocated (₹)', values: data.allocated || [], color: '#b7c9be' },
          { name: 'Spent (₹)', values: data.spent || [], color: PALETTE[0] }
        ]
      };
    }
    if (datasetKey === 'experiments') {
      return {
        labels: data.labels || [],
        series: [
          { name: 'Control CPO (₹)', values: data.control_cpo || [], color: '#9aa59d' },
          { name: 'Variant CPO (₹)', values: data.variant_cpo || [], color: PALETTE[0] }
        ]
      };
    }
    return { labels: [], series: [] };
  }

  function renderChart(canvas, type, parsed, tooltipEl, legendEl, heightPx) {
    var box = setupCanvas(canvas, heightPx || 240);
    var ctx = box.ctx, w = box.w, h = box.h;
    ctx.clearRect(0, 0, w, h);

    var labels = parsed.labels;
    var series = parsed.series;
    if (!labels.length || !series.length) return;

    if (legendEl) {
      legendEl.innerHTML = '';
      if (type === 'doughnut') {
        labels.forEach(function (lbl, i) {
          var item = document.createElement('span');
          item.className = 'vt-legend-item';
          item.innerHTML = '<span class="vt-legend-swatch" style="background:' + PALETTE[i % PALETTE.length] + '"></span>' + lbl + ' (' + (series[0].values[i] || 0) + '%)';
          legendEl.appendChild(item);
        });
      } else {
        series.forEach(function (s) {
          var item = document.createElement('span');
          item.className = 'vt-legend-item';
          item.innerHTML = '<span class="vt-legend-swatch" style="background:' + s.color + '"></span>' + s.name;
          legendEl.appendChild(item);
        });
      }
    }

    if (type === 'doughnut') {
      var vals = series[0].values;
      var total = vals.reduce(function (a, b) { return a + b; }, 0) || 1;
      var cx = w / 2, cy = h / 2, r = Math.min(w, h) * 0.36;
      var angle = -Math.PI / 2;
      vals.forEach(function (v, idx) {
        var slice = (v / total) * Math.PI * 2;
        ctx.beginPath();
        ctx.arc(cx, cy, r, angle, angle + slice);
        ctx.arc(cx, cy, r * 0.56, angle + slice, angle, true);
        ctx.closePath();
        ctx.fillStyle = PALETTE[idx % PALETTE.length];
        ctx.fill();
        angle += slice;
      });
      ctx.fillStyle = '#292d29';
      ctx.font = '700 14px system-ui, sans-serif';
      ctx.textAlign = 'center';
      ctx.fillText('100%', cx, cy + 5);
      return;
    }

    var padL = 48, padR = 16, padT = 16, padB = 30;
    var plotW = w - padL - padR;
    var plotH = h - padT - padB;
    var allVals = [];
    series.forEach(function (s) { allVals = allVals.concat(s.values); });
    var maxVal = Math.max.apply(null, allVals) || 1;

    ctx.strokeStyle = '#ece7da';
    ctx.lineWidth = 1;
    ctx.fillStyle = '#66705f';
    ctx.font = '11px system-ui, sans-serif';
    ctx.textAlign = 'right';
    for (var g = 0; g <= 4; g++) {
      var gy = padT + (plotH * g) / 4;
      ctx.beginPath();
      ctx.moveTo(padL, gy);
      ctx.lineTo(w - padR, gy);
      ctx.stroke();
      var tick = Math.round(maxVal * (1 - g / 4));
      ctx.fillText(tick >= 1000 ? (tick / 1000).toFixed(1) + 'k' : String(tick), padL - 6, gy + 4);
    }

    ctx.textAlign = 'center';
    labels.forEach(function (lbl, i) {
      var x = padL + (plotW * (i + 0.5)) / labels.length;
      ctx.fillStyle = '#66705f';
      ctx.fillText(lbl, x, h - 8);
    });

    if (type === 'bar') {
      var groupW = plotW / labels.length;
      var barW = Math.max(8, Math.min(28, (groupW * 0.68) / series.length));
      series.forEach(function (s, sIdx) {
        ctx.fillStyle = s.color;
        s.values.forEach(function (v, i) {
          var bh = (v / maxVal) * plotH;
          var bx = padL + i * groupW + (groupW - barW * series.length) / 2 + sIdx * barW;
          var by = padT + plotH - bh;
          ctx.fillRect(bx, by, barW - 2, bh);
        });
      });
    } else {
      series.forEach(function (s) {
        ctx.beginPath();
        s.values.forEach(function (v, i) {
          var x = padL + (plotW * (i + 0.5)) / labels.length;
          var y = padT + plotH - (v / maxVal) * plotH;
          if (i === 0) ctx.moveTo(x, y);
          else ctx.lineTo(x, y);
        });
        ctx.strokeStyle = s.color;
        ctx.lineWidth = 2.5;
        ctx.stroke();

        s.values.forEach(function (v, i) {
          var x = padL + (plotW * (i + 0.5)) / labels.length;
          var y = padT + plotH - (v / maxVal) * plotH;
          ctx.beginPath();
          ctx.arc(x, y, 3.5, 0, Math.PI * 2);
          ctx.fillStyle = s.color;
          ctx.fill();
        });
      });
    }

    if (tooltipEl) {
      canvas.onmousemove = function (ev) {
        var r = canvas.getBoundingClientRect();
        var mx = ev.clientX - r.left;
        var idx = Math.floor(((mx - padL) / plotW) * labels.length);
        if (idx >= 0 && idx < labels.length) {
          var lines = [labels[idx]];
          series.forEach(function (s) {
            lines.push(s.name + ': ' + (s.values[idx] !== undefined ? s.values[idx].toLocaleString('en-IN') : '—'));
          });
          tooltipEl.textContent = lines.join(' · ');
          tooltipEl.style.left = Math.min(r.width - 180, Math.max(8, mx + 10)) + 'px';
          tooltipEl.style.top = '12px';
          tooltipEl.style.opacity = '1';
        } else {
          tooltipEl.style.opacity = '0';
        }
      };
      canvas.onmouseleave = function () {
        tooltipEl.style.opacity = '0';
      };
    }
  }

  function initAllCharts() {
    var fixtures = getFixtures();
    var chartsData = fixtures.charts || {};
    drawSparklines();

    document.querySelectorAll('.vt-chart-card').forEach(function (card) {
      var canvas = card.querySelector('.vt-chart-canvas');
      var tooltip = card.querySelector('.vt-chart-tooltip');
      var legend = card.querySelector('[data-chart-legend]');
      var metricSel = card.querySelector('[data-chart-metric]');
      var datasetKey = card.getAttribute('data-chart-dataset');
      var type = card.getAttribute('data-chart-type') || 'line';

      function draw() {
        var metricVal = metricSel ? metricSel.value : '';
        var parsed = buildSeries(datasetKey, chartsData[datasetKey], metricVal);
        renderChart(canvas, type, parsed, tooltip, legend, 240);
      }

      draw();
      if (metricSel) metricSel.addEventListener('change', draw);

      var stateBtn = card.querySelector('[data-chart-state-cycle]');
      if (stateBtn) {
        var states = ['ready', 'loading', 'empty', 'unavailable'];
        stateBtn.addEventListener('click', function () {
          var cur = card.getAttribute('data-state') || 'ready';
          var next = states[(states.indexOf(cur) + 1) % states.length];
          card.setAttribute('data-state', next);
          if (next === 'ready') draw();
        });
      }

      var exportBtn = card.querySelector('[data-chart-export]');
      if (exportBtn) {
        exportBtn.addEventListener('click', function () {
          var parsed = buildSeries(datasetKey, chartsData[datasetKey], metricSel ? metricSel.value : '');
          var rows = [['Label'].concat(parsed.series.map(function (s) { return s.name; }))];
          parsed.labels.forEach(function (lbl, i) {
            rows.push([lbl].concat(parsed.series.map(function (s) { return s.values[i]; })));
          });
          var csv = rows.map(function (r) { return r.join(','); }).join('\n');
          var blob = new Blob([csv], { type: 'text/csv' });
          var a = document.createElement('a');
          a.href = URL.createObjectURL(blob);
          a.download = datasetKey + '-prototype.csv';
          a.click();
          if (window.VTMotion) window.VTMotion.showToast('Exported ' + datasetKey + '-prototype.csv');
        });
      }

      var expandBtn = card.querySelector('[data-chart-expand]');
      if (expandBtn) {
        expandBtn.addEventListener('click', function () {
          var modal = document.getElementById('vt-chart-modal');
          var modalTitle = document.getElementById('vt-chart-modal-title');
          var modalCanvas = document.getElementById('vt-chart-modal-canvas');
          if (!modal || !modalCanvas) return;
          modalTitle.textContent = card.querySelector('.vt-card-title').textContent;
          modal.classList.add('is-open');
          modal.setAttribute('aria-hidden', 'false');
          var parsed = buildSeries(datasetKey, chartsData[datasetKey], metricSel ? metricSel.value : '');
          setTimeout(function () {
            renderChart(modalCanvas, type, parsed, null, null, 320);
          }, 50);
        });
      }
    });
  }

  window.VTCharts = { initAllCharts: initAllCharts };
})();
