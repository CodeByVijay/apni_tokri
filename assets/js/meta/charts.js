(function () {
  'use strict';

  var PALETTE = ['#245c3a', '#f5a623', '#0f766e', '#1d4e89', '#8a5a00', '#66705f'];

  function setupCanvas(canvas, heightPx) {
    var dpr = Math.min(window.devicePixelRatio || 1, 2);
    var rect = canvas.getBoundingClientRect();
    var w = Math.max(240, Math.floor(rect.width || (canvas.parentElement ? canvas.parentElement.clientWidth : 400)));
    var h = heightPx || 230;
    canvas.width = w * dpr;
    canvas.height = h * dpr;
    canvas.style.height = h + 'px';
    var ctx = canvas.getContext('2d');
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    return { ctx: ctx, w: w, h: h };
  }

  function renderBarChart(canvas, labels, values, seriesLabel, tooltipEl, legendEl, heightPx) {
    var box = setupCanvas(canvas, heightPx || 230);
    var ctx = box.ctx, w = box.w, h = box.h;
    ctx.clearRect(0, 0, w, h);
    if (!labels.length) return;

    if (legendEl) {
      legendEl.innerHTML = '<span class="vt-legend-item"><span class="vt-legend-swatch" style="background:' + PALETTE[0] + '"></span>' + seriesLabel + '</span>';
    }

    var padL = 54, padR = 14, padT = 14, padB = 34;
    var plotW = w - padL - padR;
    var plotH = h - padT - padB;
    var observed = values.filter(function (value) { return Number.isFinite(value); });
    if (!observed.length) return;
    var maxVal = Math.max.apply(null, observed.concat([0]));
    var minVal = Math.min.apply(null, observed.concat([0]));
    var range = (maxVal - minVal) || 1;
    var zeroY = padT + maxVal / range * plotH;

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
      var tick = Number((maxVal - range * g / 4).toFixed(2));
      ctx.fillText(String(tick), padL - 6, gy + 4);
    }

    var groupW = plotW / labels.length;
    var barW = Math.max(10, Math.min(38, groupW * 0.6));
    values.forEach(function (v, i) {
      var bx = padL + i * groupW + (groupW - barW) / 2;
      if (Number.isFinite(v)) {
        var by = padT + (maxVal - v) / range * plotH;
        ctx.fillStyle = PALETTE[i % PALETTE.length];
        ctx.fillRect(bx, Math.min(zeroY, by), barW, Math.max(1, Math.abs(zeroY - by)));
      }

      ctx.fillStyle = '#66705f';
      ctx.textAlign = 'center';
      var lbl = String(labels[i]);
      if (lbl.length > 12) lbl = lbl.slice(0, 11) + '…';
      ctx.fillText(lbl, padL + i * groupW + groupW / 2, h - 10);
    });

    if (tooltipEl) {
      canvas.onmousemove = function (ev) {
        var r = canvas.getBoundingClientRect();
        var mx = ev.clientX - r.left;
        var idx = Math.floor(((mx - padL) / plotW) * labels.length);
        if (idx >= 0 && idx < labels.length) {
          tooltipEl.textContent = labels[idx] + ': ' + (Number.isFinite(values[idx]) ? values[idx].toLocaleString('en-IN') : 'Unavailable');
          tooltipEl.style.left = Math.min(r.width - 170, Math.max(8, mx + 10)) + 'px';
          tooltipEl.style.top = '10px';
          tooltipEl.style.opacity = '1';
        } else {
          tooltipEl.style.opacity = '0';
        }
      };
      canvas.onmouseleave = function () { tooltipEl.style.opacity = '0'; };
    }
  }

  function renderDoughnutChart(canvas, labels, values, legendEl, heightPx) {
    var box = setupCanvas(canvas, heightPx || 230);
    var ctx = box.ctx, w = box.w, h = box.h;
    ctx.clearRect(0, 0, w, h);
    var total = values.reduce(function (a, b) { return a + b; }, 0);
    if (!labels.length || total <= 0) return;

    if (legendEl) {
      legendEl.innerHTML = labels.map(function (lbl, i) {
        return '<span class="vt-legend-item"><span class="vt-legend-swatch" style="background:' + PALETTE[i % PALETTE.length] + '"></span>' + lbl + ' (' + values[i] + ')</span>';
      }).join('');
    }

    var cx = w / 2, cy = h / 2, r = Math.min(w, h) * 0.36;
    var angle = -Math.PI / 2;
    values.forEach(function (v, idx) {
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
    ctx.font = '700 13px system-ui, sans-serif';
    ctx.textAlign = 'center';
    ctx.fillText(total.toLocaleString('en-IN'), cx, cy + 4);
  }

  window.VTMetaCharts = {
    renderBarChart: renderBarChart,
    renderDoughnutChart: renderDoughnutChart
  };
})();
