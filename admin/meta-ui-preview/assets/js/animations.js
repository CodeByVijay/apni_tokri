(function () {
  'use strict';

  var prefersReduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  function showToast(message) {
    var stack = document.getElementById('vt-toast-stack');
    if (!stack) return;
    var el = document.createElement('div');
    el.className = 'vt-toast vt-animate-in';
    el.innerHTML = '<span></span><button type="button" style="background:transparent;border:0;color:#fdebc8;cursor:pointer;font-weight:700;" aria-label="Dismiss">✕</button>';
    el.querySelector('span').textContent = message;
    el.querySelector('button').addEventListener('click', function () {
      el.remove();
    });
    stack.appendChild(el);
    setTimeout(function () {
      if (el.parentNode) el.remove();
    }, 3600);
  }

  function animateCounters() {
    if (prefersReduced) return;
    var nodes = document.querySelectorAll('[data-counter-target]');
    nodes.forEach(function (el) {
      var target = parseFloat(el.getAttribute('data-counter-target') || '0');
      var prefix = el.getAttribute('data-counter-prefix') || '';
      var suffix = el.getAttribute('data-counter-suffix') || '';
      if (!isFinite(target) || target <= 0) return;

      var isDecimal = String(target).indexOf('.') !== -1;
      var duration = 550;
      var start = performance.now();

      function frame(now) {
        if (document.hidden) return;
        var p = Math.min(1, (now - start) / duration);
        var eased = 1 - Math.pow(1 - p, 3);
        var val = target * eased;
        var formatted = isDecimal
          ? val.toFixed(2)
          : Math.round(val).toLocaleString('en-IN');
        el.textContent = prefix + formatted + suffix;
        if (p < 1) {
          requestAnimationFrame(frame);
        } else {
          el.textContent = prefix + (isDecimal ? target.toFixed(2) : Math.round(target).toLocaleString('en-IN')) + suffix;
        }
      }
      requestAnimationFrame(frame);
    });
  }

  document.addEventListener('visibilitychange', function () {
    document.body.classList.toggle('is-tab-paused', document.hidden);
  });

  window.VTMotion = {
    showToast: showToast,
    animateCounters: animateCounters,
    prefersReduced: prefersReduced
  };
})();
