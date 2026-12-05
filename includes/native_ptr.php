<?php

declare(strict_types=1);

/**
 * Inline bootstrap: apply default native PTR state before deferred footer scripts run.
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
      function applyDefault() {
        attempts += 1;
        try {
          var b = w.VeggieTokriAndroid;
          if (b && typeof b.setPullToRefreshEnabled === 'function') {
            b.setPullToRefreshEnabled(true);
            w.__atNativePtrBootstrap = { ok: true, at: Date.now(), attempts: attempts, enabled: true };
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
        if (applyDefault() || attempts >= maxAttempts) {
          stop();
        }
      }
      applyDefault();
      iv = setInterval(tick, 80);
      w.addEventListener('pageshow', function () {
        attempts = 0;
        if (!iv) {
          iv = setInterval(tick, 80);
        }
        applyDefault();
      });
    })(window);
    </script>
    <?php
}