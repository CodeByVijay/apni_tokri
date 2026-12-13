/**
 * Veggie Tokri — UI behaviours (jQuery): nav, modals, toast, qty stepper, search suggestions
 */
(function ($) {
  'use strict';

  function trapFocus($container) {
    var $focusable = $container.find(
      'a[href], button:not([disabled]), textarea, input, select, [tabindex]:not([tabindex="-1"])'
    );
    if (!$focusable.length) {
      return;
    }
    var first = $focusable[0];
    var last = $focusable[$focusable.length - 1];
    $container.on('keydown.atTrap', function (e) {
      if (e.key !== 'Tab') {
        return;
      }
      if (e.shiftKey && document.activeElement === first) {
        e.preventDefault();
        last.focus();
      } else if (!e.shiftKey && document.activeElement === last) {
        e.preventDefault();
        first.focus();
      }
    });
  }

  function openMobileNav() {
    var $nav = $('#at-mobile-nav');
    $nav.addClass('is-open').attr('aria-hidden', 'false');
    $('#at-menu-toggle').attr('aria-expanded', 'true');
    $('body').addClass('overflow-hidden');
    trapFocus($nav.find('.at-mobile-nav__panel'));
    $nav.find('.at-mobile-nav__panel a').first().focus();
  }

  function closeMobileNav() {
    var $nav = $('#at-mobile-nav');
    $nav.removeClass('is-open').attr('aria-hidden', 'true');
    $('#at-menu-toggle').attr('aria-expanded', 'false');
    $('body').removeClass('overflow-hidden');
    $nav.find('.at-mobile-nav__panel').off('keydown.atTrap');
    $('#at-menu-toggle').focus();
  }

  function openModal(id) {
    var $backdrop = $(id);
    if (!$backdrop.length) {
      return;
    }
    $backdrop.addClass('is-open').attr('aria-hidden', 'false');
    trapFocus($backdrop.find('.at-modal'));
    $backdrop.find('[data-at-modal-close]').first().focus();
  }

  function closeModal($backdrop) {
    // Delivery selector sets data-at-busy while a selection is being saved.
    if ($backdrop.attr('data-at-busy') === '1') {
      return;
    }
    $backdrop.removeClass('is-open').attr('aria-hidden', 'true');
    $backdrop.find('.at-modal').off('keydown.atTrap');
    if (!$('.at-modal-backdrop.is-open').length) {
      $('body').removeClass('at-modal-open');
    }
  }

  $(function () {
    $('#at-menu-toggle').on('click', function () {
      var expanded = $(this).attr('aria-expanded') === 'true';
      if (expanded) {
        closeMobileNav();
      } else {
        openMobileNav();
      }
    });

    $('#at-mobile-nav [data-at-nav-close]').on('click', closeMobileNav);

    // Mobile category accordion (touch-friendly; no hover dependency).
    $(document).on('click', '[data-at-macc-toggle]', function () {
      var $btn = $(this);
      var open = $btn.attr('aria-expanded') === 'true';
      $btn.attr('aria-expanded', open ? 'false' : 'true');
      $('#' + $btn.attr('aria-controls')).prop('hidden', open);
    });

    function syncOrderTrackingCollapse() {
      var desktop = window.matchMedia('(min-width: 768px)').matches;
      $('[data-at-order-tracking]').each(function () {
        var $root = $(this);
        var $panel = $root.find('.at-stepper__panel');
        var $btn = $root.find('[data-at-order-tracking-toggle]');
        if (!$btn.length || !$panel.length) {
          return;
        }
        if (desktop) {
          $root.addClass('is-expanded');
          $root.removeData('tracking-mobile-open');
          $btn.attr('aria-expanded', 'true');
          $panel.attr('aria-hidden', 'false');
          $btn.find('.at-stepper__toggle-text').text('View complete tracking');
        } else {
          if (!$root.data('tracking-mobile-open')) {
            $root.removeClass('is-expanded');
          }
          var expanded = $root.hasClass('is-expanded');
          $btn.attr('aria-expanded', expanded ? 'true' : 'false');
          $panel.attr('aria-hidden', expanded ? 'false' : 'true');
          $btn.find('.at-stepper__toggle-text').text(expanded ? 'Hide tracking' : 'View complete tracking');
        }
      });
    }

    $(document).on('click', '[data-at-order-tracking-toggle]', function () {
      if (window.matchMedia('(min-width: 768px)').matches) {
        return;
      }
      var $btn = $(this);
      var $root = $btn.closest('[data-at-order-tracking]');
      var $panel = $('#' + $btn.attr('aria-controls'));
      var expanded = $root.hasClass('is-expanded');
      $root.toggleClass('is-expanded', !expanded);
      $root.data('tracking-mobile-open', !expanded);
      $btn.attr('aria-expanded', expanded ? 'false' : 'true');
      $panel.attr('aria-hidden', expanded ? 'true' : 'false');
      $btn.find('.at-stepper__toggle-text').text(expanded ? 'View complete tracking' : 'Hide tracking');
    });

    syncOrderTrackingCollapse();
    $(window).on('resize', syncOrderTrackingCollapse);

    $(document).on('click', '[data-at-order-card]', function (e) {
      if ($(e.target).closest('[data-at-order-card-stop]').length) {
        return;
      }
      if ($(e.target).closest('a[href], button').length) {
        return;
      }
      var href = $(this).attr('data-order-href');
      if (href) {
        window.location.href = href;
      }
    });
    $(document).on('keydown', '[data-at-order-card]', function (e) {
      if (e.key !== 'Enter' && e.key !== ' ') {
        return;
      }
      if ($(e.target).closest('a[href], button, input, textarea, select').length) {
        return;
      }
      e.preventDefault();
      var href = $(this).attr('data-order-href');
      if (href) {
        window.location.href = href;
      }
    });

    // Desktop category menu: keep dropdowns inside the viewport (flip left when they would overflow right).
    function positionDnavMenu($item) {
      var $menu = $item.children('.at-dnav__menu');
      if (!$menu.length) {
        return;
      }
      $item.removeClass('is-flip');
      var rect = $menu[0].getBoundingClientRect();
      if (rect.right > window.innerWidth - 8) {
        $item.addClass('is-flip');
      }
    }
    $('[data-at-dnav]').on('mouseenter focusin', '.at-dnav__item.has-children', function () {
      positionDnavMenu($(this));
    });
    // Keyboard / touch: Enter on a focused parent keeps it open via :focus-within; Escape closes.
    $('[data-at-dnav]').on('keydown', function (e) {
      if (e.key === 'Escape') {
        var a = document.activeElement;
        if (a && a.blur) {
          a.blur();
        }
      }
    });
    // Touch laptops/tablets at desktop width: first tap on a parent opens its menu, second follows the link.
    $('[data-at-dnav]').on('touchstart', '.at-dnav__item.has-children > .at-dnav__link', function (e) {
      var $item = $(this).parent();
      if (!$item.hasClass('is-open')) {
        e.preventDefault();
        $item.siblings('.is-open').removeClass('is-open');
        $item.addClass('is-open');
        positionDnavMenu($item);
      }
    });
    $(document).on('touchstart', function (e) {
      if (!$(e.target).closest('[data-at-dnav]').length) {
        $('[data-at-dnav] .is-open').removeClass('is-open');
      }
    });

    $(document).on('keydown', function (e) {
      if (e.key === 'Escape') {
        if ($('#at-mobile-nav').hasClass('is-open')) {
          closeMobileNav();
        }
        $('.at-modal-backdrop.is-open').each(function () {
          closeModal($(this));
        });
      }
    });

    $('[data-at-open-modal]').on('click', function (e) {
      e.preventDefault();
      openModal($(this).data('at-open-modal'));
    });

    $(document).on('click', '[data-at-modal-close]', function () {
      closeModal($(this).closest('.at-modal-backdrop'));
    });

    $('.at-modal-backdrop').on('click', function (e) {
      if (e.target === this) {
        closeModal($(this));
      }
    });
  });

  /* ---------- Toast (shared) ---------- */
  var toastTimer = null;
  function toast(msg, type) {
    var $t = $('#at-toast');
    if (!$t.length) {
      $t = $('<div id="at-toast" role="status" aria-live="polite"></div>');
      $('body').append($t);
    }
    var icon = type === 'error' ? '!' : '✓';
    $t.empty()
      .append($('<span class="at-toast__icon" aria-hidden="true"></span>').text(icon))
      .append($('<span></span>').text(msg))
      .toggleClass('is-error', type === 'error')
      .addClass('is-visible');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { $t.removeClass('is-visible'); }, 2600);
  }
  window.ApniTokri = window.ApniTokri || {};
  window.ApniTokri.toast = toast;
  window.VeggieTokri = window.VeggieTokri || window.ApniTokri;
  if (!window.VeggieTokri.toast) {
    window.VeggieTokri.toast = toast;
  }

  /* ---------- Quantity stepper buttons ---------- */
  function initQtySteppers() {
    $(document).on('click', '[data-qty-step]', function () {
      var $wrap = $(this).closest('.at-qty');
      var $field = $wrap.find('input, select').first();
      var step = parseInt($(this).data('qty-step'), 10) || 0;
      var min = parseInt($field.attr('min') || '1', 10);
      var max = parseInt($field.attr('max') || '99', 10);
      var cur = parseInt($field.val(), 10) || min;
      var next = Math.min(max, Math.max(min, cur + step));
      if (step > 0 && next <= cur) {
        var $cartRow = $(this).closest('.at-line-item');
        if ($cartRow.length) {
          var limitMsg = String($cartRow.attr('data-qty-limit-toast') || '').trim();
          var toastUi = window.VeggieTokri || window.ApniTokri;
          if (limitMsg && toastUi && toastUi.toast) {
            toastUi.toast(limitMsg, 'error');
          }
          return;
        }
      }
      if (step < 0 && next >= cur) {
        var $cartRowDn = $(this).closest('.at-line-item');
        if ($cartRowDn.length) {
          var minMsg = String($cartRowDn.attr('data-qty-decrease-toast') || '').trim();
          var toastUiDn = window.VeggieTokri || window.ApniTokri;
          if (minMsg && toastUiDn && toastUiDn.toast) {
            toastUiDn.toast(minMsg, 'error');
          }
          return;
        }
        if ($field.attr('id') === 'qty') {
          var pdpMinMsg = String($field.attr('data-pdp-min-toast') || '').trim();
          var toastPdp = window.VeggieTokri || window.ApniTokri;
          if (pdpMinMsg && toastPdp && toastPdp.toast) {
            toastPdp.toast(pdpMinMsg, 'error');
          }
          return;
        }
      }
      if ($field.is('select') && !$field.find('option[value="' + next + '"]').length) {
        var $cartRow2 = $(this).closest('.at-line-item');
        if ($cartRow2.length && step > 0) {
          var limitMsg2 = String($cartRow2.attr('data-qty-limit-toast') || '').trim();
          var toastUi2 = window.VeggieTokri || window.ApniTokri;
          if (limitMsg2 && toastUi2 && toastUi2.toast) {
            toastUi2.toast(limitMsg2, 'error');
          }
        }
        return;
      }
      if (next === cur) {
        return;
      }
      $field.val(next).trigger('change');
    });
  }

  /* ---------- Search suggestions ---------- */
  function escapeHtml(str) {
    return String(str).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function initSearchSuggest() {
    var index = [];
    try { index = JSON.parse($('#at-search-index').text() || '[]'); } catch (e) { index = []; }
    if (!index.length) return;

    $('[data-at-search]').each(function () {
      var $form = $(this);
      var $input = $form.find('input[type=search]');
      var $box = $form.find('.at-suggest');
      var active = -1;

      function close() { $box.removeClass('is-open').empty(); active = -1; }

      function render(q) {
        var term = $.trim(q).toLowerCase();
        if (term.length < 1) { close(); return; }
        var hits = index.filter(function (p) { return p.k.indexOf(term) !== -1; }).slice(0, 6);
        var html = '';
        if (hits.length) {
          html += '<div class="at-suggest__label">Products</div>';
          var re = new RegExp('(' + term.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + ')', 'ig');
          hits.forEach(function (p) {
            html += '<a href="' + escapeHtml(p.u) + '" role="option"><img src="' + escapeHtml(p.i) + '" alt="" loading="lazy">' +
              '<span class="flex-1 min-w-0"><span class="block font-semibold truncate">' +
              escapeHtml(p.n).replace(re, '<mark>$1</mark>') + '</span><small>' + escapeHtml(p.c) + '</small></span>' +
              '<span class="font-bold text-sm">' + escapeHtml(p.p) + '</span></a>';
          });
          html += '<a href="' + escapeHtml($form.attr('action')) + '?q=' + encodeURIComponent($.trim(q)) + '" class="!justify-between border-t border-[var(--at-line)] font-bold text-[var(--at-green)]"><span>See all results for “' + escapeHtml($.trim(q)) + '”</span><span>→</span></a>';
        } else {
          html = '<div class="at-suggest__empty">No match for “' + escapeHtml($.trim(q)) + '”. Try “tomato”, “apple” or “pickle”.</div>';
        }
        $box.html(html).addClass('is-open');
        active = -1;
      }

      $input.on('input focus', function () { render($input.val()); });
      $input.on('keydown', function (e) {
        var $items = $box.find('a');
        if (!$box.hasClass('is-open') || !$items.length) return;
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
          e.preventDefault();
          active = (active + (e.key === 'ArrowDown' ? 1 : -1) + $items.length) % $items.length;
          $items.removeClass('is-active').eq(active).addClass('is-active');
        } else if (e.key === 'Enter' && active > -1) {
          e.preventDefault();
          window.location.href = $items.eq(active).attr('href');
        } else if (e.key === 'Escape') {
          close();
        }
      });
      $(document).on('click', function (e) {
        if (!$form[0].contains(e.target)) close();
      });
    });
  }

  /* ---------- Sticky buy bar on product page ---------- */
  function initStickyBuy() {
    var $bar = $('#at-sticky-buy');
    var $anchor = $('#at-add-cart');
    if (!$bar.length || !$anchor.length || !('IntersectionObserver' in window)) return;
    var stickyRaf = 0;
    var stickyVisible = null;
    new IntersectionObserver(function (entries) {
      var show = !entries[0].isIntersecting;
      if (show === stickyVisible) return;
      stickyVisible = show;
      if (stickyRaf) window.cancelAnimationFrame(stickyRaf);
      stickyRaf = window.requestAnimationFrame(function () {
        stickyRaf = 0;
        $bar.toggleClass('is-visible', show);
      });
    }, { rootMargin: '0px 0px -70px 0px', threshold: 0 }).observe($anchor[0]);
    $bar.find('[data-sticky-add]').on('click', function () { $anchor.trigger('click'); });
  }

  function initDeliveryPinCheck() {
    var DLV_MSG = {};
    try {
      var msgEl = document.getElementById('at-delivery-msgs');
      if (msgEl) DLV_MSG = JSON.parse(msgEl.textContent || '{}');
    } catch (e) { DLV_MSG = {}; }
    function dlvMsg(key, fallback) {
      return DLV_MSG[key] != null && DLV_MSG[key] !== '' ? DLV_MSG[key] : fallback;
    }

    var $modal = $('#at-delivery-modal');
    var $btn = $('#at-pin-check-btn');
    var $input = $('#at-pincode');
    var $result = $('#at-pin-result');
    var $heroForm = $('#at-hero-pin-form');
    var $heroInput = $('#hero-pincode');
    var $heroBtn = $('#hero-pin-check');
    var $heroResult = $('#hero-pin-result');
    if (!$modal.length) return;

    var currentPin = ($modal.attr('data-current-pin') || '').replace(/\D/g, '');
    var inFlight = false;

    function baseUrl() {
      if (typeof window.AT_BASE === 'string') return window.AT_BASE;
      var path = window.location.pathname;
      var idx = path.indexOf('/ajax/');
      if (idx !== -1) return path.substring(0, idx);
      var last = path.lastIndexOf('/');
      return last > 0 ? path.substring(0, last) : '';
    }

    function syncInputs(pin) {
      if ($input.length) $input.val(pin);
      if ($heroInput.length) $heroInput.val(pin);
    }

    function updateHeader(pin) {
      $('[data-at-loc-pin]').text(' \u00b7 ' + pin);
    }

    function showHero(pin, state, message) {
      if (!$heroResult.length) return;
      var ok = state === 'ok';
      var err = state === 'invalid';
      var bad = state === 'bad';
      $heroResult.removeClass('hidden is-ok is-bad').addClass(ok ? 'is-ok' : (state === 'loading' ? '' : 'is-bad'));
      var title = state === 'loading' ? 'Checking delivery\u2026' : (ok ? dlvMsg('deliveryAvailable', 'Delivery available') : (err ? 'Enter a valid 6-digit area code' : (bad ? (message || dlvMsg('generalHeading', '')) : dlvMsg('generalHeading', ''))));
      if (ok && pin) title += ' \u2014 ' + pin;
      $heroResult.find('.at-pin-result__status').text(title);
      $heroResult.find('.at-pin-result__msg').text(state === 'loading' || bad || err ? '' : (message || ''));
      $heroResult.find('[data-pin-continue]').toggleClass('hidden', !ok);
      $heroResult.find('[data-pin-change]').toggleClass('hidden', state === 'loading');
    }

    function setBusy(busy) {
      inFlight = busy;
      $btn.prop('disabled', busy);
      $heroBtn.prop('disabled', busy);
    }

    function check(pinRaw, source) {
      if (inFlight) return;
      var pin = (pinRaw || '').replace(/\D/g, '');
      if (pin.length !== 6) {
        var msg = pin.length === 0 ? dlvMsg('invalidAreaEmpty', 'Enter your 6-digit area code.') : dlvMsg('invalidAreaFormat', 'Enter a valid 6-digit area code.');
        if (source === 'modal') {
          $result.text(msg).css('color', 'var(--at-danger)');
        } else {
          showHero(pin, 'invalid', msg);
        }
        return;
      }
      setBusy(true);
      if (source === 'modal') $result.text('Checking\u2026').css('color', '');
      else showHero(pin, 'loading', '');
      $.ajax({
        url: baseUrl() + '/ajax/delivery/check-pin',
        method: 'POST',
        dataType: 'json',
        data: { _csrf_token: $('meta[name="csrf-token"]').attr('content'), pincode: pin }
      }).done(function (res) {
        if (!res || !res.success) {
          var m = (res && res.error && res.error.message) || (res && res.message) || 'Could not check delivery for this area. Try again.';
          if (source === 'modal') $result.text(m).css('color', 'var(--at-danger)');
          else showHero(pin, 'bad', m);
          return;
        }
        var data = res.data || {};
        var ok = !!data.serviceable;
        var userMsg = ok ? (data.message || res.message || '') : (data.message || '');
        currentPin = pin;
        syncInputs(pin);
        if (ok) updateHeader(pin);
        if (source === 'modal') {
          $result.text(userMsg).css('color', ok ? 'var(--at-success)' : 'var(--at-danger)');
        }
        showHero(pin, ok ? 'ok' : 'bad', userMsg);
        if (ok) {
          var uiToast = (window.VeggieTokri && window.VeggieTokri.toast) ? window.VeggieTokri : window.ApniTokri;
          if (uiToast && uiToast.toast && userMsg) {
            uiToast.toast(userMsg, 'success');
          }
        }
      }).fail(function () {
        var m = 'Could not check delivery for this area. Try again.';
        if (source === 'modal') $result.text(m).css('color', 'var(--at-danger)');
        else showHero(pin, 'bad', m);
      }).always(function () {
        setBusy(false);
      });
    }

    // Header / drawer / hero "change" openers: prefill modal with current pin.
    $(document).on('click', '[data-at-open-modal="#at-delivery-modal"]', function () {
      var v = ($heroInput.val() || '').replace(/\D/g, '') || currentPin;
      $input.val(v);
      $result.text('');
    });

    $btn.on('click', function () { check($input.val(), 'modal'); });
    $input.on('keydown', function (e) {
      if (e.key === 'Enter') { e.preventDefault(); check($input.val(), 'modal'); }
    });

    $heroForm.on('submit', function (e) {
      e.preventDefault();
      check($heroInput.val(), 'hero');
    });
    $heroInput.on('input', function () {
      this.value = this.value.replace(/\D/g, '').slice(0, 6);
    });

    $heroResult.on('click', '[data-pin-change]', function () {
      var v = ($heroInput.val() || '').replace(/\D/g, '') || currentPin;
      $input.val(v);
      $result.text('');
      openModal('#at-delivery-modal');
      $input.focus();
    });
  }

  function initPaymentPage() {
    if (typeof window.AT_PAYMENT === 'undefined') return;
    var cfg = window.AT_PAYMENT;
    var csrf = cfg.csrf || $('meta[name="csrf-token"]').attr('content');

    $('#at-pay-simulate button[data-outcome]').on('click', function () {
      var $wrap = $('#at-pay-simulate');
      var outcome = $(this).data('outcome');
      var payload = {
        _csrf_token: csrf,
        payment_token: $wrap.data('token'),
        idempotency_key: $wrap.data('idempotency'),
        outcome: outcome
      };
      if ($wrap.data('subscription')) {
        payload.subscription_number = $wrap.data('subscription');
      } else {
        payload.order_number = $wrap.data('order');
      }
      $.post(cfg.simulateUrl, payload).done(function (res) {
        if (res && res.success && res.data && res.data.redirect) {
          window.location.href = res.data.redirect;
        }
      }).fail(function (xhr) {
        var msg = (xhr.responseJSON && xhr.responseJSON.error && xhr.responseJSON.error.message) || 'Payment failed';
        alert(msg);
      });
    });

    function setPayBusy($btn, busy, msg) {
      if (!$btn || !$btn.length) return;
      if (busy) {
        if (!$btn.data('orig-html')) $btn.data('orig-html', $btn.html());
        $btn.prop('disabled', true).attr('aria-busy', 'true').addClass('is-loading');
        if (msg) $('#at-pay-status').text(msg);
      } else {
        $btn.prop('disabled', false).removeAttr('aria-busy').removeClass('is-loading');
        if ($btn.data('orig-html')) $btn.html($btn.data('orig-html'));
      }
    }

    function openRazorpayCheckout($b) {
      if (!$b || !$b.length) return false;
      if ($b.prop('disabled')) return false;
      if (typeof Razorpay === 'undefined') {
        $b.removeClass('hidden');
        $('#at-pay-status').text('Razorpay is still loading. Try again in a moment.');
        return false;
      }
      if (!$b.data('order-id') || !$b.data('key-id')) {
        $b.removeClass('hidden');
        $('#at-pay-status').text('Razorpay session unavailable. Try again from this page.');
        return false;
      }
      setPayBusy($b, true, 'Opening Razorpay…');
      var rzp = new Razorpay({
        key: $b.data('key-id'),
        amount: $b.data('amount'),
        currency: 'INR',
        name: 'Veggie Tokri',
        order_id: $b.data('order-id'),
        prefill: { name: $b.data('customer-name'), contact: $b.data('customer-mobile') },
        handler: function (response) {
          var verifyPayload = {
            _csrf_token: csrf,
            gateway: 'razorpay',
            idempotency_key: $b.data('idempotency'),
            razorpay_payment_id: response.razorpay_payment_id,
            razorpay_order_id: response.razorpay_order_id,
            razorpay_signature: response.razorpay_signature
          };
          if ($b.data('subscription-number')) {
            verifyPayload.subscription_number = $b.data('subscription-number');
          } else {
            verifyPayload.order_number = $b.data('order-number');
          }
          setPayBusy($b, true, 'Verifying payment…');
          function verifyCapture(attempt) {
            $.post(cfg.verifyUrl, verifyPayload).done(function (res) {
              if (res && res.success && res.data && res.data.redirect) {
                window.location.href = res.data.redirect;
              } else if (res && res.success && res.data && res.data.pending) {
                setPayBusy($b, true, attempt < 3
                  ? (res.data.message || 'Waiting for Razorpay to confirm this payment.')
                  : 'Payment confirmation is still pending. Refresh this page in a moment for the latest status.');
                if (attempt < 3) window.setTimeout(function () { verifyCapture(attempt + 1); }, 1500);
              } else {
                setPayBusy($b, false);
                $b.removeClass('hidden');
                alert((res && res.error && res.error.message) || 'Payment not confirmed yet.');
              }
            }).fail(function () {
              setPayBusy($b, false);
              $b.removeClass('hidden');
              alert('Server could not verify payment.');
            });
          }
          verifyCapture(1);
        },
        modal: {
          ondismiss: function () {
            setPayBusy($b, false);
            $b.removeClass('hidden');
            $('#at-pay-status').text('Payment was cancelled. You can try again.');
          }
        }
      });
      rzp.on('payment.failed', function () {
        setPayBusy($b, false);
        $b.removeClass('hidden');
        $('#at-pay-status').text('Payment failed. Please try again.');
      });
      rzp.open();
      return true;
    }

    $('#at-razorpay-pay').on('click', function () {
      openRazorpayCheckout($(this));
    });

    function openCashfreeCheckout($b) {
      if (!$b || !$b.length) return false;
      if ($b.prop('disabled')) return false;
      var session = $b.data('session');
      if (!session || typeof Cashfree === 'undefined') {
        $b.removeClass('hidden');
        $('#at-pay-status').text('Cashfree session unavailable. Try again or refresh payment status.');
        return false;
      }
      setPayBusy($b, true, 'Opening Cashfree…');
      var mode = (cfg.cashfreeMode === 'production') ? 'production' : 'sandbox';
      var cf = Cashfree({ mode: mode });
      cf.checkout({ paymentSessionId: session, redirectTarget: '_self' }).catch(function () {
        setPayBusy($b, false);
        $b.removeClass('hidden');
        $('#at-pay-status').text('Could not open Cashfree. Try again or refresh payment status.');
      });
      return true;
    }

    $('#at-cashfree-pay').on('click', function () {
      openCashfreeCheckout($(this));
    });

    function waitForScript(readyFn, openFn, $btn) {
      if (readyFn()) {
        openFn($btn);
        return;
      }
      var waited = 0;
      var timer = window.setInterval(function () {
        waited += 50;
        if (readyFn() || waited >= 5000) {
          window.clearInterval(timer);
          openFn($btn);
        }
      }, 50);
    }

    if (cfg.autoLaunchGateway && !cfg.fulfilmentReconciliation) {
      if (cfg.gatewayMode === 'cashfree') {
        var $cfAuto = $('#at-cashfree-pay');
        if ($cfAuto.length) {
          waitForScript(function () { return typeof Cashfree !== 'undefined'; }, openCashfreeCheckout, $cfAuto);
        }
      } else if (cfg.gatewayMode === 'razorpay') {
        var $rzAuto = $('#at-razorpay-pay');
        if ($rzAuto.length) {
          waitForScript(function () { return typeof Razorpay !== 'undefined'; }, openRazorpayCheckout, $rzAuto);
        }
      }
    }

    function cashfreeSyncStatus($btn) {
      var $pay = $('#at-cashfree-pay');
      var $recon = $('#at-payment-reconciliation-check');
      var payload = {
        _csrf_token: csrf,
        gateway: ($recon.length ? ($recon.data('gateway') || 'cashfree') : 'cashfree'),
        order_number: $pay.data('order-number') || $recon.data('order-number') || '',
        idempotency_key: $pay.data('idempotency') || $recon.data('idempotency') || ''
      };
      if (!payload.order_number || !payload.idempotency_key) {
        alert('Payment session unavailable.');
        return;
      }
      if ($btn) {
        $btn.prop('disabled', true);
      }
      $.post(cfg.verifyUrl, payload).done(function (res) {
        if (res && res.success && res.data && res.data.redirect) {
          window.location.href = res.data.redirect;
          return;
        }
        if (res && res.success && res.data && res.data.pending) {
          var pendingMsg = res.data.message || 'Payment is still processing.';
          if ($('#at-pay-status').length) {
            $('#at-pay-status').text(pendingMsg);
          }
          alert(pendingMsg);
          return;
        }
        alert((res && res.error && res.error.message) || 'Payment not confirmed yet.');
      }).fail(function (xhr) {
        var msg = (xhr.responseJSON && xhr.responseJSON.error && xhr.responseJSON.error.message) || 'Could not verify payment.';
        alert(msg);
      }).always(function () {
        if ($btn) {
          $btn.prop('disabled', false);
        }
      });
    }

    $('#at-cashfree-refresh').on('click', function () {
      cashfreeSyncStatus($(this));
    });
  }

  $(function () {
    initQtySteppers();
    initSearchSuggest();
    initStickyBuy();
    initPaymentPage();
    initMobileLogin();
    initOtpVerify();
  });

  function initOtpVerify() {
    // Six-box OTP UI lives in assets/js/otp-input.js (loaded by verify-otp.php).
    if (window.AtOtpInput && typeof window.AtOtpInput.init === 'function') {
      window.AtOtpInput.init(document.getElementById('otp-form'));
    }
  }

  function initMobileLogin() {
    var $input = $('#mobile');
    if (!$input.length) {
      return;
    }
    var $hint = $('#mobile-hint');
    var attempted = false;
    function digitsOnly(raw) {
      var d = (raw || '').replace(/\D/g, '');
      if (d.length >= 12 && d.indexOf('91') === 0) {
        d = d.slice(2);
      }
      if (d.length > 10) {
        d = d.slice(0, 10);
      }
      return d;
    }
    function showError(msg) {
      if ($hint.length) {
        $hint.text(msg).removeClass('hidden');
      }
      $input.addClass('at-input--error').attr('aria-invalid', 'true');
    }
    function clearError() {
      if ($hint.length) {
        $hint.addClass('hidden');
      }
      $input.removeClass('at-input--error').attr('aria-invalid', 'false');
    }
    function check() {
      var d = digitsOnly($input.val());
      if (d === '') {
        return 'Please enter your mobile number.';
      }
      if (!/^[6-9]\d{9}$/.test(d)) {
        return 'Enter a valid 10-digit Indian mobile number.';
      }
      return null;
    }
    function sync() {
      var d = digitsOnly($input.val());
      if ($input.val() !== d) {
        $input.val(d);
      }
      if (!attempted) {
        return check() === null;
      }
      var err = check();
      if (err === null) {
        clearError();
      } else {
        showError(err);
      }
      return err === null;
    }
    $input.on('input', sync);
    $input.on('paste', function (e) {
      e.preventDefault();
      var clip = (e.originalEvent && e.originalEvent.clipboardData)
        ? e.originalEvent.clipboardData.getData('text')
        : '';
      $input.val(digitsOnly(clip));
      sync();
    });
    $input.closest('form').on('submit', function (e) {
      attempted = true;
      if (!sync()) {
        e.preventDefault();
        $input.focus();
      }
    });
    clearError();
  }
})(jQuery);
