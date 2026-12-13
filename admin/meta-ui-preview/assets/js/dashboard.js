(function () {
  'use strict';

  function initDashboard() {
    var dateSel = document.getElementById('vt-date-range');
    var accSel = document.getElementById('vt-account-filter');
    var cmpSel = document.getElementById('vt-campaign-filter');
    var refreshBtn = document.getElementById('vt-refresh-preview');

    [dateSel, accSel, cmpSel].forEach(function (sel) {
      if (!sel) return;
      sel.addEventListener('change', function () {
        if (window.VTMotion) {
          window.VTMotion.showToast('Updated prototype view: ' + sel.options[sel.selectedIndex].text);
        }
      });
    });

    if (refreshBtn) {
      refreshBtn.addEventListener('click', function () {
        if (window.VTMotion) {
          window.VTMotion.animateCounters();
          window.VTMotion.showToast('Refreshed simulated sample data');
        }
      });
    }

    var simSlider = document.getElementById('vt-sim-budget');
    if (simSlider) {
      simSlider.addEventListener('input', function () {
        var budget = parseInt(simSlider.value, 10) || 50000;
        var valEl = document.getElementById('vt-sim-budget-val');
        var ordEl = document.getElementById('vt-sim-orders');
        var conEl = document.getElementById('vt-sim-contrib');
        if (valEl) valEl.textContent = '₹' + budget.toLocaleString('en-IN');
        if (ordEl) ordEl.textContent = String(Math.round(budget / 155.93));
        if (conEl) conEl.textContent = '₹' + Math.round(budget * 0.497).toLocaleString('en-IN');
      });
    }

    document.querySelectorAll('[data-table-search]').forEach(function (input) {
      var tableId = input.getAttribute('data-table-search');
      var table = document.getElementById(tableId);
      if (!table) return;
      input.addEventListener('input', function () {
        var q = input.value.toLowerCase();
        table.querySelectorAll('tbody tr').forEach(function (tr) {
          tr.style.display = tr.textContent.toLowerCase().indexOf(q) !== -1 ? '' : 'none';
        });
      });
    });

    document.querySelectorAll('[data-table-status]').forEach(function (sel) {
      var tableId = sel.getAttribute('data-table-status');
      var table = document.getElementById(tableId);
      if (!table) return;
      sel.addEventListener('change', function () {
        var val = sel.value;
        table.querySelectorAll('tbody tr').forEach(function (tr) {
          tr.style.display = (val === 'all' || tr.getAttribute('data-status') === val) ? '' : 'none';
        });
      });
    });
  }

  window.VTDashboard = { initDashboard: initDashboard };
})();
