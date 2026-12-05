/* Shared OTP wait countdown for login + verify resend (data-*-until unix timestamp). */
(function (root) {
  'use strict';

  function pad(n) {
    return n < 10 ? '0' + n : String(n);
  }

  function formatMmSs(sec) {
    return pad(Math.floor(sec / 60)) + ':' + pad(sec % 60);
  }

  /**
   * @param {HTMLElement|null} rootEl
   * @param {{ button?: string, untilAttr?: string, labelPrefix?: string, readyLabel?: string }} opts
   */
  function init(rootEl, opts) {
    if (!rootEl) {
      return;
    }
    var btn =
      opts.button && opts.button.charAt(0) === '#'
        ? document.querySelector(opts.button)
        : rootEl.querySelector(opts.button || 'button[type="submit"]');
    if (!btn) {
      return;
    }
    var untilAttr = opts.untilAttr || 'data-send-until';
    var until = parseInt(rootEl.getAttribute(untilAttr) || '0', 10);
    var readyLabel = opts.readyLabel || 'Send OTP';
    var prefix = opts.labelPrefix || 'Send OTP in ';
    var timerId = null;

    function tick() {
      var rem = until > 0 ? Math.max(0, until - Math.floor(Date.now() / 1000)) : 0;
      if (rem > 0) {
        btn.disabled = true;
        btn.setAttribute('aria-disabled', 'true');
        btn.textContent = prefix + formatMmSs(rem);
      } else {
        btn.disabled = false;
        btn.removeAttribute('aria-disabled');
        btn.textContent = readyLabel;
        if (timerId !== null) {
          clearInterval(timerId);
          timerId = null;
        }
      }
    }

    function setUntil(unix) {
      until = unix;
      rootEl.setAttribute(untilAttr, String(unix));
      tick();
      if (until > Math.floor(Date.now() / 1000) && timerId === null) {
        timerId = setInterval(tick, 1000);
      }
    }

    tick();
    if (until > Math.floor(Date.now() / 1000)) {
      timerId = setInterval(tick, 1000);
    }

    return { setUntil: setUntil, tick: tick };
  }

  root.AtOtpWaitTimer = { init: init, formatMmSs: formatMmSs };
})(typeof window !== 'undefined' ? window : this);