/**
 * Veggie Tokri — Android WebView native pull-to-refresh (SwipeRefreshLayout).
 * No-op in normal browsers. Site policy: native PTR disabled unless a future feature opts in.
 */
(function (window) {
  'use strict';

  /** @type {boolean} Keep SwipeRefreshLayout off for storefront + admin (CSS handles in-browser PTR). */
  var SITE_DEFAULT_ENABLED = false;

  function bridgeApply(enabled) {
    try {
      var bridge = window.VeggieTokriAndroid;
      if (bridge && typeof bridge.setPullToRefreshEnabled === 'function') {
        bridge.setPullToRefreshEnabled(!!enabled);
        return true;
      }
    } catch (err) {
      /* Bridge absent or WebView security — safe to ignore */
    }
    return false;
  }

  function dispatchPtrEvent(enabled) {
    try {
      window.dispatchEvent(
        new CustomEvent('veggietokri:pull-to-refresh', { detail: { enabled: !!enabled } })
      );
    } catch (e) {
      /* CustomEvent unsupported — ignore */
    }
  }

  function syncSiteDefault() {
    bridgeApply(SITE_DEFAULT_ENABLED);
    dispatchPtrEvent(SITE_DEFAULT_ENABLED);
  }

  window.VeggieTokriNativePtr = {
    siteDefaultEnabled: SITE_DEFAULT_ENABLED,
    apply: bridgeApply,
    sync: syncSiteDefault,
  };

  syncSiteDefault();

  window.addEventListener('pageshow', function () {
    syncSiteDefault();
  });
})(window);