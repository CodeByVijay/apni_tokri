/**
 * Veggie Tokri — Android WebView native pull-to-refresh (SwipeRefreshLayout).
 * No-op in normal browsers.
 *
 * Policy: native PTR follows siteDefaultEnabled when no overlay suppresses it.
 * The delivery-location modal calls forceDisable / releaseForce so SwipeRefreshLayout
 * does not steal vertical gestures while the modal is open.
 */
(function (window, document) {
  'use strict';

  var POLICY_ID = 'delivery-overlay-v1';
  var TOP_EPSILON_PX = 3;
  var BRIDGE_RETRY_MS = 80;
  var BRIDGE_RETRY_MAX = 50;
  var KEEPALIVE_MS = 15000;

  var bridgeOk = null;
  var bridgeAttempts = 0;
  var lastApplyAt = 0;
  var lastAppliedEnabled = null;
  var overlaySuppressDepth = 0;
  var navCount = 0;
  var lastPageshowType = '';
  var reloadSeenAt = 0;

  function diagEnabled() {
    try {
      if (/(?:^|[?&])at_ptr_diag=0(?:&|$)/.test(window.location.search)) {
        window.sessionStorage.removeItem('at_ptr_diag');
        return false;
      }
      if (/(?:^|[?&])at_ptr_diag=1(?:&|$)/.test(window.location.search)) {
        window.sessionStorage.setItem('at_ptr_diag', '1');
        return true;
      }
      return window.sessionStorage.getItem('at_ptr_diag') === '1';
    } catch (e) {
      return /(?:^|[?&])at_ptr_diag=1(?:&|$)/.test(window.location.search);
    }
  }

  function isScrollable(el) {
    if (!el) return false;
    return el.scrollHeight > el.clientHeight + TOP_EPSILON_PX;
  }

  /** Diagnostic: active vertical scroll surface (admin uses an inner pane on mobile). */
  function scrollRoot() {
    var adminContent = document.querySelector('.at-admin-content');
    if (adminContent && isScrollable(adminContent)) {
      return { el: adminContent, kind: 'at-admin-content' };
    }
    var se = document.scrollingElement || document.documentElement;
    return { el: se, kind: 'document' };
  }

  function scrollTopOf(root) {
    if (!root || !root.el) return 0;
    return root.el.scrollTop || 0;
  }

  function atScrollTop() {
    return scrollTopOf(scrollRoot()) <= TOP_EPSILON_PX;
  }

  function bridgePresent() {
    try {
      var bridge = window.VeggieTokriAndroid;
      return !!(bridge && typeof bridge.setPullToRefreshEnabled === 'function');
    } catch (e) {
      return false;
    }
  }

  function scriptTagInfo() {
    var scripts = document.querySelectorAll('script[src*="native-ptr.js"]');
    var srcs = [];
    for (var i = 0; i < scripts.length; i++) {
      var s = scripts[i].getAttribute('src') || '';
      if (s) srcs.push(s);
    }
    return { count: srcs.length, srcs: srcs, policyId: POLICY_ID };
  }

  var siteDefaultEnabled = true;

  function desiredPtrEnabled() {
    if (overlaySuppressDepth > 0) {
      return false;
    }
    return siteDefaultEnabled !== false;
  }

  function bridgeApplyRaw(enabled) {
    var target = !!enabled;
    bridgeAttempts += 1;
    var ok = false;
    try {
      var bridge = window.VeggieTokriAndroid;
      if (bridge && typeof bridge.setPullToRefreshEnabled === 'function') {
        bridge.setPullToRefreshEnabled(target);
        ok = true;
        lastAppliedEnabled = target;
      }
    } catch (err) {
      ok = false;
    }
    bridgeOk = ok;
    lastApplyAt = Date.now();
    return ok;
  }

  /**
   * @param {boolean} enabled requested PTR state (honored unless overlay suppresses)
   */
  function bridgeApply(enabled) {
    if (overlaySuppressDepth > 0) {
      enabled = false;
    }
    return bridgeApplyRaw(enabled);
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

  function syncNativePtr() {
    var enabled = desiredPtrEnabled();
    bridgeApplyRaw(enabled);
    dispatchPtrEvent(enabled);
    if (diagEnabled()) {
      renderDiagPanel();
    }
  }

  function forceDisableNativePtr() {
    overlaySuppressDepth += 1;
    bridgeApplyRaw(false);
    dispatchPtrEvent(false);
    if (diagEnabled()) {
      renderDiagPanel();
    }
  }

  function releaseNativePtrForce() {
    if (overlaySuppressDepth > 0) {
      overlaySuppressDepth -= 1;
    }
    syncNativePtr();
  }

  var retryIv = null;
  var retryCount = 0;

  function stopBridgeRetry() {
    if (retryIv) {
      clearInterval(retryIv);
      retryIv = null;
    }
  }

  function startBridgeRetry() {
    if (retryIv) return;
    retryCount = 0;
    retryIv = setInterval(function () {
      retryCount += 1;
      syncNativePtr();
      if (bridgeOk === true || retryCount >= BRIDGE_RETRY_MAX) {
        stopBridgeRetry();
      }
    }, BRIDGE_RETRY_MS);
  }

  function navTypeLabel() {
    try {
      var entries = performance.getEntriesByType('navigation');
      if (entries && entries[0] && entries[0].type) {
        return String(entries[0].type);
      }
    } catch (e1) {
      /* */
    }
    try {
      if (performance.navigation) {
        var t = performance.navigation.type;
        if (t === 0) return 'navigate';
        if (t === 1) return 'reload';
        if (t === 2) return 'back_forward';
      }
    } catch (e2) {
      /* */
    }
    return 'unknown';
  }

  function isLikelyAndroidWebView() {
    var ua = navigator.userAgent || '';
    return /Android/i.test(ua) && /\bwv\b|Version\/[\d.]+.*Chrome/i.test(ua);
  }

  var nativePtrApi = {
    get siteDefaultEnabled() {
      return siteDefaultEnabled;
    },
    set siteDefaultEnabled(v) {
      siteDefaultEnabled = !!v;
    },
    policyId: POLICY_ID,
    atTop: atScrollTop,
    scrollRoot: scrollRoot,
    apply: bridgeApply,
    sync: syncNativePtr,
    forceDisable: forceDisableNativePtr,
    releaseForce: releaseNativePtrForce,
    getDiagnostics: function () {
      var root = scrollRoot();
      var navType = navTypeLabel();
      return {
        policy: 'native_ptr_delivery_overlay',
        policyId: POLICY_ID,
        bridgePresent: bridgePresent(),
        lastBridgeCallReturnedOk: bridgeOk,
        bridgeCallProvesNativeDisabled: false,
        bridgeAttempts: bridgeAttempts,
        overlaySuppressDepth: overlaySuppressDepth,
        desiredEnabled: desiredPtrEnabled(),
        lastAppliedEnabled: lastAppliedEnabled,
        lastApplyAt: lastApplyAt,
        bootstrap: window.__atNativePtrBootstrap || null,
        scriptTag: scriptTagInfo(),
        scrollRootKind: root.kind,
        scrollTop: scrollTopOf(root),
        atTop: atScrollTop(),
        navigationType: navType,
        unexpectedReloadSuspected: navType === 'reload' && reloadSeenAt > 0,
        reloadSeenAt: reloadSeenAt || null,
        pageshowCount: navCount,
        lastPageshowType: lastPageshowType,
        likelyAndroidWebView: isLikelyAndroidWebView(),
      };
    },
  };

  window.VeggieTokriNativePtr = nativePtrApi;

  var diagEl = null;
  function renderDiagPanel() {
    if (!diagEnabled()) {
      if (diagEl && diagEl.parentNode) {
        diagEl.parentNode.removeChild(diagEl);
      }
      diagEl = null;
      return;
    }
    var d = window.VeggieTokriNativePtr.getDiagnostics();
    if (!diagEl) {
      diagEl = document.createElement('button');
      diagEl.type = 'button';
      diagEl.setAttribute('aria-label', 'PTR diagnostics');
      diagEl.style.cssText =
        'position:fixed;z-index:2147483646;right:8px;bottom:calc(8px + env(safe-area-inset-bottom,0px));' +
        'max-width:min(42vw,9rem);min-height:44px;padding:6px 10px;border-radius:999px;border:2px solid #1b4a2e;' +
        'background:#fff;font:600 10px/1.25 system-ui,sans-serif;color:#1b4a2e;box-shadow:0 2px 8px rgba(0,0,0,.15);';
      diagEl.addEventListener('click', function () {
        var payload = JSON.stringify(window.VeggieTokriNativePtr.getDiagnostics(), null, 2);
        try {
          if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(payload);
          }
        } catch (e) {
          /* */
        }
        if (window.console && console.info) {
          console.info('[at-ptr-diag]', window.VeggieTokriNativePtr.getDiagnostics());
        }
        window.alert(
          'PTR diagnostics copied (if clipboard allowed). Bridge OK does not prove SwipeRefreshLayout is off—confirm by testing gestures.'
        );
      });
      document.body.appendChild(diagEl);
    }
    var label = !d.bridgePresent
      ? 'NO bridge'
      : d.lastBridgeCallReturnedOk
        ? 'bridge called'
        : 'bridge FAIL';
    diagEl.textContent = label + ' · ptr ' + (d.desiredEnabled ? 'on' : 'off');
    diagEl.style.borderColor =
      d.bridgePresent && d.lastBridgeCallReturnedOk ? '#245c3a' : '#b42318';
    diagEl.style.color =
      d.bridgePresent && d.lastBridgeCallReturnedOk ? '#245c3a' : '#b42318';
  }

  var diagScrollBound = false;

  function onDiagScrollOrResize() {
    if (diagEnabled()) {
      renderDiagPanel();
    }
  }

  function ensureDiagScrollListeners() {
    if (!diagEnabled() || diagScrollBound) {
      return;
    }
    diagScrollBound = true;
    window.addEventListener('scroll', onDiagScrollOrResize, { passive: true, capture: true });
    window.addEventListener('resize', onDiagScrollOrResize, { passive: true });
    document.addEventListener('scroll', onDiagScrollOrResize, { passive: true, capture: true });
  }

  window.addEventListener('pageshow', function (ev) {
    navCount += 1;
    lastPageshowType = ev && ev.persisted ? 'persisted-bfcache' : 'normal';
    if (navTypeLabel() === 'reload') {
      reloadSeenAt = Date.now();
    }
    startBridgeRetry();
    syncNativePtr();
  });

  window.addEventListener('load', function () {
    syncNativePtr();
    startBridgeRetry();
  });

  setInterval(function () {
    if (!bridgePresent()) {
      startBridgeRetry();
    } else {
      syncNativePtr();
    }
  }, KEEPALIVE_MS);

  syncNativePtr();
  startBridgeRetry();

  if (diagEnabled()) {
    ensureDiagScrollListeners();
    if (document.body) {
      renderDiagPanel();
    } else {
      document.addEventListener('DOMContentLoaded', renderDiagPanel);
    }
  }
})(window, document);