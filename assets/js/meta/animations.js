(function () {
  'use strict';

  var prefersReduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  document.addEventListener('visibilitychange', function () {
    document.body.classList.toggle('is-tab-paused', document.hidden);
  });

  window.VTMetaAnimations = {
    prefersReduced: prefersReduced
  };
})();
