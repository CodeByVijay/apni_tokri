(function () {
  'use strict';

  var firedExpiryKeys = Object.create(null);

  function pad2(n) {
    n = Math.max(0, Math.floor(n));
    return n < 10 ? '0' + n : String(n);
  }

  function remainingParts(ms) {
    if (ms <= 0) {
      return null;
    }
    var totalSec = Math.floor(ms / 1000);
    var days = Math.floor(totalSec / 86400);
    totalSec %= 86400;
    var hours = Math.floor(totalSec / 3600);
    totalSec %= 3600;
    var mins = Math.floor(totalSec / 60);
    var secs = totalSec % 60;
    return {
      days: days,
      hours: hours,
      mins: mins,
      secs: secs,
      text:
        pad2(days) +
        ' Days ' +
        pad2(hours) +
        ' Hours ' +
        pad2(mins) +
        ' Minutes ' +
        pad2(secs) +
        ' Seconds',
    };
  }

  function applyParts(el, parts) {
    var value = el.querySelector('[data-at-offer-countdown-value]');
    if (value) {
      value.textContent = parts.text;
    }
    var days = el.querySelector('[data-at-offer-countdown-days]');
    var hours = el.querySelector('[data-at-offer-countdown-hours]');
    var mins = el.querySelector('[data-at-offer-countdown-mins]');
    var secs = el.querySelector('[data-at-offer-countdown-secs]');
    if (days && hours && mins && secs) {
      days.textContent = pad2(parts.days);
      hours.textContent = pad2(parts.hours);
      mins.textContent = pad2(parts.mins);
      secs.textContent = pad2(parts.secs);
    } else if (value) {
      value.textContent = parts.text;
    }
  }

  function hideCountdownNode(el) {
    el.classList.add('hidden');
    el.setAttribute('hidden', 'hidden');
    var timerWrap = el.closest('.at-offer-deal__timer');
    if (timerWrap) {
      timerWrap.classList.add('hidden');
    }
    var pdpWrapHide = el.closest('[data-pdp-offer-countdown-wrap]');
    if (pdpWrapHide) {
      pdpWrapHide.classList.add('hidden');
      pdpWrapHide.setAttribute('hidden', 'hidden');
    }
    var cartAutoWrapHide = el.closest('[data-cart-auto-applied-countdown-wrap]');
    if (cartAutoWrapHide) {
      cartAutoWrapHide.classList.add('hidden');
      cartAutoWrapHide.setAttribute('hidden', 'hidden');
    }
    var summaryWrapHide = el.closest('[data-cart-summary-offer-countdown-wrap]');
    if (summaryWrapHide) {
      summaryWrapHide.classList.add('hidden');
      summaryWrapHide.setAttribute('hidden', 'hidden');
    }
  }

  function expireDealCard(el) {
    var card = el.closest('.at-offer-deal');
    if (!card || card.classList.contains('at-offer-deal--expired')) {
      return;
    }
    card.classList.add('at-offer-deal--expired');
    var badge = card.querySelector('.at-offer-deal__badge');
    if (badge) {
      badge.textContent = 'Offer ended';
    }
    var timer = card.querySelector('.at-offer-deal__timer');
    if (timer) {
      timer.classList.add('hidden');
    }
    var validity = card.querySelector('.at-offer-deal__meta--light');
    if (validity) {
      validity.textContent = 'This offer has ended.';
    }
  }

  function hideOfferEndsAtNode(node) {
    if (!node || node.getAttribute('data-offer-expired-handled') === '1') {
      return;
    }
    node.setAttribute('data-offer-expired-handled', '1');
    if (node.matches('[data-card-auto-offer]')) {
      node.setAttribute('hidden', 'hidden');
      return;
    }
    if (node.matches('[data-card-promo-badge]')) {
      var type = node.getAttribute('data-promo-type') || '';
      if (type === 'limited' || type === 'extra') {
        node.classList.add('hidden');
        node.setAttribute('hidden', 'hidden');
      }
    }
  }

  function dispatchExpired(el, endSec) {
    if (!endSec || el.getAttribute('data-countdown-expired-fired') === '1') {
      return;
    }
    el.setAttribute('data-countdown-expired-fired', '1');
    var offerId = el.getAttribute('data-countdown-offer-id') || '';
    var context = el.getAttribute('data-countdown-context') || '';
    var dedupeKey = (offerId !== '' ? 'o' + offerId : 'e') + ':' + endSec;
    if (firedExpiryKeys[dedupeKey]) {
      return;
    }
    firedExpiryKeys[dedupeKey] = true;
    var needsPricing = el.getAttribute('data-countdown-pricing-refresh') === '1';
    document.dispatchEvent(
      new CustomEvent('at:offer-countdown-expired', {
        detail: {
          offerId: offerId,
          endUnix: endSec,
          context: context,
          dedupeKey: dedupeKey,
          requiresPricingRefresh: needsPricing,
          el: el,
        },
      })
    );
    el.setAttribute('data-countdown-end', '0');
    if (context === 'deal-home') {
      expireDealCard(el);
    }
  }

  function tickOfferEndsAt(nowMs) {
    document.querySelectorAll('[data-offer-ends-at]').forEach(function (node) {
      var endSec = parseInt(node.getAttribute('data-offer-ends-at'), 10);
      if (!endSec || endSec * 1000 > nowMs) {
        return;
      }
      hideOfferEndsAtNode(node);
    });
  }

  function tick() {
    var now = Date.now();
    tickOfferEndsAt(now);
    document.querySelectorAll('[data-at-offer-countdown]').forEach(function (el) {
      var endSec = parseInt(el.getAttribute('data-countdown-end'), 10);
      if (!endSec) {
        return;
      }
      var parts = remainingParts(endSec * 1000 - now);
      if (!parts) {
        hideCountdownNode(el);
        dispatchExpired(el, endSec);
        return;
      }
      el.classList.remove('hidden');
      el.removeAttribute('hidden');
      var timerWrapShow = el.closest('.at-offer-deal__timer');
      if (timerWrapShow) {
        timerWrapShow.classList.remove('hidden');
      }
      var pdpWrapShow = el.closest('[data-pdp-offer-countdown-wrap]');
      if (pdpWrapShow) {
        pdpWrapShow.classList.remove('hidden');
        pdpWrapShow.removeAttribute('hidden');
      }
      var cartAutoWrapShow = el.closest('[data-cart-auto-applied-countdown-wrap]');
      if (cartAutoWrapShow) {
        cartAutoWrapShow.classList.remove('hidden');
        cartAutoWrapShow.removeAttribute('hidden');
      }
      var summaryWrapShow = el.closest('[data-cart-summary-offer-countdown-wrap]');
      if (summaryWrapShow && !summaryWrapShow.classList.contains('hidden')) {
        summaryWrapShow.removeAttribute('hidden');
      }
      applyParts(el, parts);
    });
  }

  window.ATOfferCountdownTick = tick;
  window.ATOfferCountdownClearExpiryKey = function (key) {
    if (key && firedExpiryKeys[key]) {
      delete firedExpiryKeys[key];
    }
  };

  function init() {
    tick();
    setInterval(tick, 1000);
    document.addEventListener('visibilitychange', function () {
      if (!document.hidden) {
        tick();
      }
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();