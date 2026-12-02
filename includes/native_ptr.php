<?php

declare(strict_types=1);

/**
 * Inline bootstrap: disable native SwipeRefreshLayout before deferred footer scripts run.
 * Safe no-op in normal browsers; pairs with assets/js/native-ptr.js.
 */
function native_ptr_emit_head_bootstrap(): void
{
    ?>
    <script <?= Security::cspNonceAttr() ?>>
    (function (w) {
      'use strict';
      var attempts = 0;
      var maxAttempts = 50;
      var iv = null;
      function applyOff() {
        attempts += 1;
        try {
          var b = w.VeggieTokriAndroid;
          if (b && typeof b.setPullToRefreshEnabled === 'function') {
            b.setPullToRefreshEnabled(false);
            w.__atNativePtrBootstrap = { ok: true, at: Date.now(), attempts: attempts };
            return true;
          }
        } catch (e) {
          w.__atNativePtrBootstrap = { ok: false, at: Date.now(), attempts: attempts, err: String(e && e.message ? e.message : e) };
        }
        return false;
      }
      function stop() {
        if (iv) {
          clearInterval(iv);
          iv = null;
        }
      }
      function tick() {
        if (applyOff() || attempts >= maxAttempts) {
          stop();
        }
      }
      applyOff();
      iv = setInterval(tick, 80);
      w.addEventListener('pageshow', function () {
        attempts = 0;
        if (!iv) {
          iv = setInterval(tick, 80);
        }
        applyOff();
      });
    })(window);
    </script>
    <?php
}