(function () {
  'use strict';

  function initNavigation() {
    var toggle = document.getElementById('vt-sidebar-toggle');
    var backdrop = document.getElementById('vt-backdrop');
    var body = document.body;

    if (toggle) {
      toggle.addEventListener('click', function () {
        var isMobile = window.innerWidth < 1024;
        if (isMobile) {
          var open = body.classList.toggle('is-mobile-nav-open');
          toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        } else {
          var collapsed = body.classList.toggle('is-sidebar-collapsed');
          toggle.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
        }
      });
    }

    if (backdrop) {
      backdrop.addEventListener('click', function () {
        body.classList.remove('is-mobile-nav-open');
        if (toggle) toggle.setAttribute('aria-expanded', 'false');
      });
    }

    document.querySelectorAll('.vt-nav-group-btn').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var group = btn.closest('.vt-nav-group');
        if (!group) return;
        var collapsed = group.classList.toggle('is-collapsed');
        btn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
      });
    });
  }

  function initModalsAndForms() {
    var modal = document.getElementById('vt-chart-modal');
    var modalClose = document.getElementById('vt-chart-modal-close');
    if (modal && modalClose) {
      modalClose.addEventListener('click', function () {
        modal.classList.remove('is-open');
        modal.setAttribute('aria-hidden', 'true');
      });
      modal.addEventListener('click', function (ev) {
        if (ev.target === modal) {
          modal.classList.remove('is-open');
          modal.setAttribute('aria-hidden', 'true');
        }
      });
    }

    document.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape') {
        if (modal) modal.classList.remove('is-open');
        var drawer = document.getElementById('vt-ai-drawer');
        if (drawer) drawer.classList.remove('is-open');
        document.body.classList.remove('is-mobile-nav-open');
      }
    });

    document.addEventListener('click', function (ev) {
      var metaBtn = ev.target.closest('[data-open-meta-manager]');
      if (metaBtn && window.VTMotion) {
        window.VTMotion.showToast('Placement: Opens Meta Ads Manager in production (disabled in prototype).');
      }
      var toastBtn = ev.target.closest('[data-proto-toast]');
      if (toastBtn && window.VTMotion) {
        window.VTMotion.showToast(toastBtn.getAttribute('data-proto-toast'));
      }
    });

    document.querySelectorAll('form[data-proto-form]').forEach(function (form) {
      form.addEventListener('submit', function (ev) {
        ev.preventDefault();
        if (form.checkValidity() && window.VTMotion) {
          window.VTMotion.showToast('Validated locally (prototype only — nothing saved).');
        }
      });
    });

    var strategyForm = document.getElementById('vt-strategy-form');
    if (strategyForm) {
      strategyForm.addEventListener('submit', function (ev) {
        ev.preventDefault();
        if (window.VTMotion) {
          window.VTMotion.showToast('Updated prototype strategy example from your brief.');
        }
      });
    }

    // Action Center state buttons & filter tabs
    document.querySelectorAll('[data-action-filter]').forEach(function (tab) {
      tab.addEventListener('click', function () {
        document.querySelectorAll('[data-action-filter]').forEach(function (t) { t.classList.remove('is-active'); });
        tab.classList.add('is-active');
        var f = tab.getAttribute('data-action-filter');
        document.querySelectorAll('.vt-action-card').forEach(function (card) {
          var b = card.getAttribute('data-bucket');
          var s = card.getAttribute('data-status');
          card.style.display = (f === 'all' || b === f || s === f) ? '' : 'none';
        });
      });
    });

    document.querySelectorAll('[data-action-set]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var card = btn.closest('.vt-action-card');
        var newStatus = btn.getAttribute('data-action-set');
        if (!card) return;
        card.setAttribute('data-status', newStatus);
        var badge = card.querySelector('[data-action-status-badge]');
        if (badge) badge.textContent = newStatus.charAt(0).toUpperCase() + newStatus.slice(1);
        if (window.VTMotion) window.VTMotion.showToast('Action marked as ' + newStatus + ' (session only).');
      });
    });

    document.querySelectorAll('[data-action-result]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        if (window.VTMotion) window.VTMotion.showToast('Experiment result logging is simulated in this prototype.');
      });
    });
  }

  document.addEventListener('DOMContentLoaded', function () {
    initNavigation();
    initModalsAndForms();
    if (window.VTDashboard) window.VTDashboard.initDashboard();
    if (window.VTCharts) window.VTCharts.initAllCharts();
    if (window.VTAI) window.VTAI.initAI();
    if (window.VTMotion) window.VTMotion.animateCounters();
  });
})();
