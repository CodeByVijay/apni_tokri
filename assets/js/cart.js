(function ($) {
  'use strict';

  function csrfToken() {
    return $('meta[name="csrf-token"]').attr('content') || '';
  }

  function baseUrl() {
    if (typeof window.AT_BASE === 'string') {
      return window.AT_BASE;
    }
    var path = window.location.pathname;
    var idx = path.indexOf('/ajax/');
    if (idx !== -1) {
      return path.substring(0, idx);
    }
    var last = path.lastIndexOf('/');
    return last > 0 ? path.substring(0, last) : '';
  }

  /** Extensionless cart AJAX paths (avoid .php 302 redirects that drop POST bodies). */
  function cartAjaxUrl(route) {
    return baseUrl() + '/ajax/cart/' + route;
  }

  function formatMoney(amount) {
    var n = Math.round((Number(amount) || 0) * 100) / 100;
    var whole = Math.abs(n - Math.round(n)) < 0.00001;
    return (
      '₹' +
      n.toLocaleString('en-IN', {
        minimumFractionDigits: whole ? 0 : 2,
        maximumFractionDigits: whole ? 0 : 2,
      })
    );
  }

  function updateHeaderCount(count) {
    var $badge = $('[data-at-cart-count]');
    if (!$badge.length) return;
    if (count > 0) {
      $badge.text(count).removeClass('hidden');
    } else {
      $badge.addClass('hidden');
    }
  }

  /** Cart page heading shows line count (distinct from header badge qty sum). */
  function updateCartHeadingLineCount() {
    var n = $('.at-line-item[data-line-key]').length;
    var $h1 = $('.at-pagehead .at-h1').first();
    if (!$h1.length) return;
    var $countSpan = $h1.find('[data-cart-page-line-count]');
    if (n === 0) {
      $countSpan.remove();
      return;
    }
    var label = '(' + n + ' item' + (n === 1 ? '' : 's') + ')';
    if ($countSpan.length) {
      $countSpan.text(label);
    } else {
      $h1.append(
        ' <span class="at-muted text-lg font-sans font-semibold" data-cart-page-line-count>' +
          label +
          '</span>'
      );
    }
  }

  function showEmptyCartUi() {
    var $container = $('.at-container.at-cart-page--sticky').first();
    if (!$container.length) {
      $container = $('.at-container').has('.at-line-item').first();
    }
    if (!$container.length) return;
    $container.removeClass('at-cart-page--sticky');
    $('.at-steps-bar').addClass('hidden');
    $('[data-at-cart-sticky]').addClass('hidden');
    var $grid = $container.children('.grid').first();
    var tpl = document.getElementById('at-cart-empty-template');
    if ($grid.length && tpl && tpl.content) {
      $grid.replaceWith($(tpl.content.cloneNode(true)));
    }
    updateCartHeadingLineCount();
  }

  window.ApniTokriCart = {
    add: function (productSlug, variantId, qty, done) {
      $.ajax({
        url: cartAjaxUrl('add'),
        method: 'POST',
        dataType: 'json',
        data: {
          _csrf_token: csrfToken(),
          product_slug: productSlug,
          variant_id: variantId,
          qty: qty || 1
        }
      }).done(function (res) {
        if (res.success && res.data && res.data.count !== undefined) {
          updateHeaderCount(res.data.count);
          // Meta AddToCart — server-built payload, only on confirmed success.
          if (res.data.meta_add_to_cart) {
            document.dispatchEvent(new CustomEvent('at:meta:event', {
              detail: { name: 'AddToCart', params: res.data.meta_add_to_cart }
            }));
          }
        }
        if (typeof done === 'function') done(null, res);
      }).fail(function (xhr) {
        var msg = 'Could not add to cart.';
        try {
          var j = JSON.parse(xhr.responseText);
          if (j.error && j.error.message) msg = j.error.message;
        } catch (e) {}
        if (typeof done === 'function') done(new Error(msg));
      });
    }
  };
  window.VeggieTokriCart = window.VeggieTokriCart || window.ApniTokriCart;

  function toast(msg, type) {
    var ui = (window.VeggieTokri && window.VeggieTokri.toast) ? window.VeggieTokri : window.ApniTokri;
    if (ui && ui.toast) {
      ui.toast(msg, type);
    }
  }

  function showCouponFeedback(message, isError) {
    var $sheetFb = $('[data-at-offers-sheet].is-open [data-at-offers-sheet-feedback]');
    if ($sheetFb.length) {
      $sheetFb.toggleClass('hidden', !message).text(message || '');
      return;
    }
    var $fb = $('[data-at-coupon-feedback]');
    if (!$fb.length) return;
    if (!message) {
      $fb.addClass('hidden').removeClass('text-red-600 text-[var(--at-success)]').text('');
      return;
    }
    $fb.removeClass('hidden').toggleClass('text-red-600', !!isError).toggleClass('text-[var(--at-success)]', !isError).text(message);
    if (isError) {
      $('[data-at-coupon-another]').prop('open', true);
    }
  }

  function couponAppliedFromTotals(totals) {
    if (!totals) return false;
    var code = String(totals.coupon_code || '').trim();
    var disc = parseFloat(totals.coupon_discount) || 0;
    return code !== '' && disc > 0;
  }

  function hideCouponSummaryRow() {
    var $couponRow = $('[data-cart-coupon-row]');
    if ($couponRow.length) {
      $couponRow.addClass('hidden').attr('hidden', 'hidden');
    }
  }

  function syncCouponApplyVisibility() {
    var $form = $('#at-coupon-form');
    var $apply = $('[data-at-coupon-apply]');
    if (!$form.length || !$apply.length) return;
    var applied = String($form.attr('data-applied-code') || '').trim().toUpperCase();
    var val = String($('#coupon_code').val() || '').trim().toUpperCase();
    $apply.toggleClass('hidden', applied !== '' && val === applied);
  }

  function setCouponUiApplied(applied, code, discount) {
    var $input = $('#coupon_code');
    var $form = $('#at-coupon-form');
    var $another = $('[data-at-coupon-another]');
    var wasApplied = !!$form.attr('data-applied-code');
    var $card = $('[data-at-coupon-applied]');
    if (applied && code) {
      $card.removeClass('hidden');
      $('[data-at-coupon-applied-code]').text(code);
      var disc = parseFloat(discount) || 0;
      $('[data-at-coupon-applied-save]').text(disc > 0 ? formatMoney(disc) : '');
      $('[data-at-coupon-applied-save-wrap]').toggleClass('hidden', disc <= 0);
      if (!wasApplied) {
        $input.val('');
        $another.prop('open', false);
      }
      $form.attr('data-applied-code', code);
      $('[data-at-coupon-head-label]').text('Have another coupon?');
      $('[data-at-coupon-head-sub]').text('Replace it with a different code');
    } else {
      $card.addClass('hidden');
      $form.removeAttr('data-applied-code');
      if (wasApplied) {
        $input.val('');
      }
      $('[data-at-coupon-head-label]').text('Have a coupon code?');
      $('[data-at-coupon-head-sub]').text('Apply a code and save more on your order');
    }
    syncCouponApplyVisibility();
  }
  function isSelectAddressMsg(m) {
    var t = String(m || '').toLowerCase();
    return t.indexOf('select a delivery address') !== -1 ||
      t.indexOf('select delivery address') !== -1 ||
      t.indexOf('select your delivery address') !== -1 ||
      t.indexOf('select an address') !== -1 ||
      t.indexOf('delivery address for an accurate') !== -1 ||
      t.indexOf('update your saved delivery address') !== -1 ||
      t.indexOf('update your delivery address') !== -1 ||
      t.indexOf('delivery address with a confirmed location') !== -1;
  }

  function isSelectSlotMsg(m) {
    return String(m || '').toLowerCase().indexOf('delivery slot') !== -1;
  }

  function isSummaryQuoteReady(totals) {
    if (!totals) return false;
    var quoteMsg = String(totals.delivery_quote_message || '').trim();
    var serviceable = totals.delivery_serviceable !== false && totals.delivery_serviceable !== 0 && !!totals.delivery_serviceable;
    return !!totals.delivery_quote_accurate && serviceable && quoteMsg === '';
  }

  function summaryPendingMessage(totals) {
    if (!totals || isSummaryQuoteReady(totals)) return '';
    var quoteMsg = String(totals.delivery_quote_message || '').trim();
    if (quoteMsg) {
      if (isSelectAddressMsg(quoteMsg)) {
        return 'Select an address to calculate delivery charge.';
      }
      if (isSelectSlotMsg(quoteMsg)) {
        return 'Choose a delivery slot at checkout to calculate delivery charge.';
      }
      return quoteMsg;
    }
    if (!totals.delivery_quote_accurate) {
      return 'Select an address to calculate delivery charge.';
    }
    if (!totals.delivery_serviceable) {
      return dlvMsg('cartMessage', 'We\u2019re working to bring Veggie Tokri to your neighbourhood. Your cart is saved, so you can continue shopping and place your order when delivery becomes available.');
    }
    return '';
  }

  var DLV_MSG = {};
  try {
    var _dlvEl = document.getElementById('at-delivery-msgs');
    if (_dlvEl) DLV_MSG = JSON.parse(_dlvEl.textContent || '{}');
  } catch (e) { DLV_MSG = {}; }
  function dlvMsg(key, fallback) {
    return DLV_MSG[key] != null && DLV_MSG[key] !== '' ? DLV_MSG[key] : fallback;
  }

  function isExpansionQuoteMessage(msg, totals) {
    var t = String(msg || '');
    if (!t) return false;
  return t === dlvMsg('cartMessage', '') || t === dlvMsg('generalMessage', '') || t.indexOf('not delivering to this location just yet') !== -1 || t.indexOf('not serviceable just yet') !== -1 || (totals && totals.delivery_serviceable === false && totals.delivery_quote_accurate);
  }

  /**
   * Free-delivery progress is rendered by the server (CartDeliveryBanner + cart-delivery-progress.php)
   * and returned with every cart/coupon/address/quote response, so the client never recalculates it.
   * The new markup replaces the old node; the bar animates from its previous width.
   */
  /** Soft loading state while a cart / coupon / quote request is in flight; the replaced node clears it. */
  function setDeliveryBannerLoading(loading) {
    $('[data-cart-benefits-bundle]').toggleClass('is-loading', !!loading).attr('aria-busy', loading ? 'true' : null);
    $('[data-cart-delivery-banner]').toggleClass('is-loading', !!loading).attr('aria-busy', loading ? 'true' : null);
    $('[data-cart-min-order-banner]').toggleClass('is-loading', !!loading).attr('aria-busy', loading ? 'true' : null);
  }

  function syncBenefitsBundleVisibility() {
    $('[data-cart-benefits-bundle]').each(function () {
      var $bundle = $(this);
      var $min = $bundle.find('[data-cart-min-order-banner]');
      var $del = $bundle.find('[data-cart-delivery-banner]');
      var showDel = $del.length && !$del.hasClass('hidden');
      var show = $min.length > 0 || showDel;
      $bundle.toggleClass('hidden', !show).attr('hidden', show ? null : 'hidden');
      $bundle.toggleClass('at-benefits-bundle--dual', $min.length > 0 && showDel);
    });
  }

  function hasConfirmedApplicableMinimum(totals) {
    if (!totals || !totals.min_order_enabled) {
      return false;
    }
    if (!totals.delivery_quote_accurate) {
      return false;
    }
    if (
      totals.delivery_serviceable === false ||
      totals.delivery_serviceable === 0 ||
      totals.delivery_serviceable === '0'
    ) {
      return false;
    }
    return String(totals.delivery_quote_message || '').trim() === '';
  }

  function minOrderBlocksCheckout(totals) {
    if (!totals || !totals.min_order_enabled || minOrderMetFromTotals(totals)) {
      return false;
    }
    return hasConfirmedApplicableMinimum(totals);
  }

  function needsLocationCheckoutCta(totals) {
    if (!totals) {
      return false;
    }
    return !totals.delivery_quote_accurate && !minOrderBlocksCheckout(totals);
  }

  function isPendingLocationBanner() {
    var $b = $('[data-cart-delivery-banner]').first();
    return $b.length && $b.attr('data-delivery-banner-state') === 'pending_location';
  }

  function refreshMinOrderBanner(data) {
    if (!data) return;
    var html = data.min_order_banner_html;
    $('[data-cart-min-order-host]').each(function () {
      var $host = $(this);
      if (typeof html !== 'string' || $.trim(html) === '') {
        $host.empty();
        return;
      }
      var $old = $host.find('[data-cart-min-order-banner]').first();
      var prevW = $old.find('[data-cart-min-order-progress-bar]')[0];
      var from = prevW ? prevW.style.width : null;
      var $new = $($.parseHTML($.trim(html))).filter('[data-cart-min-order-banner]').first();
      if (!$new.length) {
        $host.empty();
        return;
      }
      if ($old.length) {
        $old.replaceWith($new);
      } else {
        $host.append($new);
      }
      var bar = $new.find('[data-cart-min-order-progress-bar]')[0];
      var marker = $new.find('.at-dlvp__marker')[0];
      if (bar && from) {
        var target = bar.style.width;
        var targetLeft = marker ? marker.style.left : null;
        bar.style.width = from;
        if (marker) marker.style.left = from;
        window.requestAnimationFrame(function () {
          window.requestAnimationFrame(function () {
            bar.style.width = target;
            if (marker && targetLeft !== null) marker.style.left = targetLeft;
          });
        });
      }
    });
    syncBenefitsBundleVisibility();
  }

  function refreshDeliveryBanner(data) {
    if (!data) return;
    $('[data-cart-delivery-banner]').each(function () {
      var $old = $(this);
      var compact = $old.hasClass('at-dlvp--compact') || $old.hasClass('at-checkout-delivery-progress');
      var html = compact ? data.delivery_banner_html_compact : data.delivery_banner_html;
      if (typeof html !== 'string' || html === '') return;
      var prevW = $old.find('[data-cart-delivery-progress-bar]')[0];
      var from = prevW ? prevW.style.width : null;
      var $new = $($.parseHTML($.trim(html))).filter('[data-cart-delivery-banner]').first();
      if (!$new.length) return;
      if ($old.attr('data-no-cta')) {
        // Checkout: the address block lives on the page, and coverage has its own banner.
        $new.attr('data-no-cta', '1').find('[data-cart-delivery-banner-cta]').remove();
        if ($new.attr('data-delivery-banner-tone') === 'expansion') $new.addClass('hidden');
      }
      $old.replaceWith($new);
      var bar = $new.find('[data-cart-delivery-progress-bar]')[0];
      var truck = $new.find('.at-dlvp__truck')[0];
      if (bar && from) {
        var target = bar.style.width;
        var targetLeft = truck ? truck.style.left : null;
        bar.style.width = from;
        if (truck) truck.style.left = from;
        window.requestAnimationFrame(function () {
          window.requestAnimationFrame(function () {
            bar.style.width = target;
            if (truck && targetLeft !== null) truck.style.left = targetLeft;
          });
        });
      }
    });
    syncBenefitsBundleVisibility();
  }

  function refreshSummary(totals) {
    if (!totals) return;
    $('[data-cart-subtotal]').text(formatMoney(totals.subtotal));
    var quoteReady = isSummaryQuoteReady(totals);
    var deliveryLabel = '—';
    if (quoteReady) {
      deliveryLabel = parseFloat(totals.delivery_fee) <= 0 ? 'Free' : formatMoney(totals.delivery_fee);
    }
    $('[data-cart-delivery]').text(deliveryLabel);
    $('[data-cart-total-label]').text(quoteReady ? 'Total payable' : 'Items payable');
    $('[data-cart-total-note]').toggleClass('hidden', quoteReady);
    $('[data-cart-sticky-label]').text(quoteReady ? 'Total payable' : 'Items payable');
    $('[data-cart-total]').text(formatMoney(totals.total));
    var totalSavings = parseFloat(totals.total_savings) || 0;
    var $tsRow = $('[data-cart-total-savings-row]');
    if ($tsRow.length) {
      $tsRow.toggleClass('hidden', totalSavings <= 0);
      $('[data-cart-total-savings]').text(totalSavings > 0 ? formatMoney(totalSavings) : '');
    }

    var productSavings = parseFloat(totals.product_savings) || 0;
    var $productSavingsRow = $('[data-cart-product-savings-row]');
    if ($productSavingsRow.length) {
      if (productSavings > 0) {
        $productSavingsRow.removeClass('hidden');
        $('[data-cart-product-savings]').text(formatMoney(productSavings));
      } else {
        $productSavingsRow.addClass('hidden');
        $('[data-cart-product-savings]').text('');
      }
    }

    var offerDisc = parseFloat(totals.offer_discount) || 0;
    var $offerRow = $('[data-cart-offer-row]');
    if ($offerRow.length) {
      if (offerDisc > 0) {
        $offerRow.removeClass('hidden');
        if (totals.offer_label) {
          $offerRow.find('[data-cart-offer-label]').text('Automatic offer — ' + String(totals.offer_label).trim());
        }
        $('[data-cart-offer-amount]').text('−' + formatMoney(offerDisc));
      } else {
        $offerRow.addClass('hidden');
      }
    }
    var endUnix = parseInt(totals.offer_countdown_end_unix, 10) || 0;
    var showOfferCountdown = offerDisc > 0 && endUnix > 0;
    var onCheckout = $('[data-checkout-summary]').length > 0;
    var $autoCdWrap = $('[data-cart-auto-applied-countdown-wrap]');
    var $summaryCdWrap = $('[data-cart-summary-offer-countdown-wrap]');
    var autoApplied = $('[data-cart-auto-applied]').length > 0;
    var autoCountdownNode = $autoCdWrap.find('[data-at-offer-countdown]');
    var useAutoPrimary = !onCheckout && autoApplied && $autoCdWrap.length > 0 && autoCountdownNode.length > 0;
    window.AT_lastCartTotals = totals;

    function syncCountdownWrap($wrap, visible) {
      if (!$wrap.length) {
        return;
      }
      if (visible) {
        $wrap.removeClass('hidden').removeAttr('hidden');
        var $cd = $wrap.find('[data-at-offer-countdown]');
        if ($cd.length) {
          $cd.attr('data-countdown-end', String(endUnix)).removeClass('hidden').removeAttr('hidden');
        }
      } else {
        $wrap.addClass('hidden').attr('hidden', 'hidden');
        var $cdHide = $wrap.find('[data-at-offer-countdown]');
        if ($cdHide.length) {
          $cdHide.attr('data-countdown-end', '0');
        }
      }
    }

    if (showOfferCountdown) {
      if (useAutoPrimary) {
        syncCountdownWrap($autoCdWrap, true);
        syncCountdownWrap($summaryCdWrap, false);
      } else {
        syncCountdownWrap($autoCdWrap, false);
        syncCountdownWrap($summaryCdWrap, true);
      }
      if (typeof window.ATOfferCountdownTick === 'function') {
        window.ATOfferCountdownTick();
      }
    } else {
      syncCountdownWrap($autoCdWrap, false);
      syncCountdownWrap($summaryCdWrap, false);
    }

    var $couponRow = $('[data-cart-coupon-row]');
    if ($couponRow.length) {
      if (couponAppliedFromTotals(totals)) {
        var couponCode = String(totals.coupon_code).trim();
        var couponDisc = parseFloat(totals.coupon_discount) || 0;
        $couponRow.removeClass('hidden').removeAttr('hidden');
        $('[data-cart-coupon-code]').text(couponCode);
        $('[data-cart-coupon-amount]').text('−' + formatMoney(couponDisc));
        setCouponUiApplied(true, couponCode, couponDisc);
      } else {
        $couponRow.addClass('hidden').attr('hidden', 'hidden');
        $('[data-cart-coupon-code]').text('');
        $('[data-cart-coupon-amount]').text('');
        setCouponUiApplied(false, '');
      }
    }

    var $free = $('[data-cart-free-delivery]');
    if ($free.length) {
      var canShowFreeHint =
        quoteReady &&
        totals.free_delivery_eligible &&
        parseFloat(totals.amount_to_free_delivery) > 0;
      if (canShowFreeHint) {
        $free
          .removeClass('hidden')
          .text(
            'Add ' +
              formatMoney(totals.amount_to_free_delivery) +
              ' more for free delivery.'
          );
      } else {
        $free.addClass('hidden');
      }
    }
    refreshQuoteMessage(totals);
    refreshMinimumOrder(totals);
  }

  function minOrderMetFromTotals(totals) {
    if (!totals) {
      return true;
    }
    if (!totals.min_order_enabled) {
      return true;
    }
    return totals.min_order_met === true || totals.min_order_met === 1 || totals.min_order_met === '1';
  }

  function fillMinOrderSummary($wrap, totals) {
    if (!$wrap || !$wrap.length) {
      return;
    }
    var minAmt = parseFloat(totals.min_order_amount_inr) || 0;
    var merch = parseFloat(totals.min_order_merchandise_inr) || 0;
    var shortfall = parseFloat(totals.min_order_shortfall) || 0;
    $wrap
      .find('[data-cart-min-order-min]')
      .text(formatMoney(minAmt));
    $wrap
      .find('[data-cart-min-order-merch]')
      .text(formatMoney(merch));
    $wrap
      .find('[data-cart-min-order-remaining]')
      .html(
        'Add <span class="font-bold tabular-nums">' +
          formatMoney(shortfall) +
          '</span> more in products to place your order.'
      );
  }

  function refreshCartCheckoutCtas(totals) {
    if (!$('[data-cart-checkout-cta]').length) {
      return;
    }
    var minBlock = minOrderBlocksCheckout(totals);
    var location = needsLocationCheckoutCta(totals);
    $('[data-cart-checkout-cta]').each(function () {
      var $a = $(this);
      if ($a.attr('data-cart-qty-blocked') === '1') {
        return;
      }
      var fallback = String($a.attr('data-cart-checkout-fallback-href') || baseUrl() + '/checkout');
      var labelHtml = $a.data('checkout-label-html');
      if (!labelHtml) {
        labelHtml = $a.html();
        $a.data('checkout-label-html', labelHtml);
      }
      var sticky = $a.hasClass('at-cart-sticky__cta');
      if (location) {
        $a
          .attr('data-cart-checkout-mode', 'location')
          .attr('href', '#')
          .attr('data-at-open-modal', '#at-delivery-modal')
          .removeClass('pointer-events-none opacity-50')
          .removeAttr('aria-disabled');
        $a.text(sticky ? 'Select location' : 'Select Delivery Location');
        return;
      }
      $a.removeAttr('data-at-open-modal');
      if (minBlock) {
        $a
          .attr('data-cart-checkout-mode', 'checkout')
          .attr('href', '#')
          .addClass('pointer-events-none opacity-50')
          .attr('aria-disabled', 'true')
          .html(labelHtml);
      } else {
        $a
          .attr('data-cart-checkout-mode', 'checkout')
          .attr('href', fallback)
          .removeClass('pointer-events-none opacity-50')
          .removeAttr('aria-disabled')
          .html(labelHtml);
      }
    });
  }

  function refreshMinimumOrder(totals) {
    if (!totals) {
      return;
    }
    var confirmed = hasConfirmedApplicableMinimum(totals);
    var met = minOrderMetFromTotals(totals);
    var enabled = !!totals.min_order_enabled;
    var showLegacy =
      enabled && !met && confirmed && false;
    var $wrap = $('[data-cart-min-order]');
    if (!showLegacy) {
      $wrap.addClass('hidden').attr('hidden', 'hidden');
    } else {
      $wrap.removeClass('hidden').removeAttr('hidden');
      fillMinOrderSummary($wrap, totals);
    }
    refreshCartCheckoutCtas(totals);
  }

  function refreshQuoteMessage(totals) {
    var $msg = $('[data-cart-quote-message]');
    if (!$msg.length || !totals) return;
    if (isPendingLocationBanner()) {
      $msg.addClass('hidden').text('');
      return;
    }
    var text = summaryPendingMessage(totals);
    if (text) {
      $msg.removeClass('hidden').text(text);
    } else {
      $msg.addClass('hidden').text('');
    }
  }

  /* Address selection changed: show a clear error instead of a stale fee. */
  function showDeliveryQuoteError(msg) {
    var $text = $('[data-cart-delivery-banner-text]');
    if ($text.length) {
      var $svg = $text.find('svg').first().clone();
      $text.removeClass('text-[var(--at-success)]');
      $text.empty();
      if ($svg.length) {
        $text.append($svg).append(document.createTextNode(' ' + msg));
      } else {
        $text.text(msg);
      }
    }
    var $qm = $('[data-cart-quote-message]');
    if ($qm.length) {
      $qm.removeClass('hidden').text(msg);
    }
  }

  function updateCheckoutPayAmounts(totals) {
    if (!totals) return;
    var amt = formatMoney(totals.total);
    $('[data-checkout-pay-amount]').text(amt);
    $('[data-checkout-pay-card-amount]').text(amt);
    $('[data-checkout-sticky-total]').text(amt);
  }

  function syncMinOrderBlocked(totals) {
    if (!totals) return;
    var $blocked = $('[data-checkout-pay-blocked]');
    if (!$blocked.length) return;
    var minBlock = minOrderBlocksCheckout(totals);
    if (minBlock) {
      var shortfall = parseFloat(totals.min_order_shortfall) || 0;
      var minAmt = parseFloat(totals.min_order_amount_inr) || 0;
      var merch = parseFloat(totals.min_order_merchandise_inr) || 0;
      $blocked
        .find('[data-checkout-pay-blocked-shortfall]')
        .text(formatMoney(shortfall));
      $blocked
        .find('[data-checkout-pay-blocked-min]')
        .text(formatMoney(minAmt));
      $blocked
        .find('[data-checkout-pay-blocked-merch]')
        .text(formatMoney(merch));
    }
    $blocked
      .toggleClass('hidden', !minBlock || hasConfirmedApplicableMinimum(totals))
      .attr('hidden', !minBlock || hasConfirmedApplicableMinimum(totals) ? 'hidden' : null);
    $('[data-checkout-pay-allowed]').toggleClass('hidden', minBlock);
  }

  function parseAjaxError(xhr, fallback) {
    var msg = fallback || 'Something went wrong. Please try again.';
    try {
      var j = JSON.parse(xhr.responseText);
      if (j.error && j.error.message) msg = j.error.message;
    } catch (e) {}
    return msg;
  }

  var couponBusy = false;
  var qtyBusy = false;
  var cartMutationSeq = 0;
  var pendingUndo = null;
  var undoTimer = null;

  function hideUndoBar() {
    clearTimeout(undoTimer);
    pendingUndo = null;
    $('[data-cart-undo]').addClass('hidden');
  }

  function showUndoBar(item) {
    var $bar = $('[data-cart-undo]');
    if (!$bar.length || !item || !item.productSlug || !item.variantId) return;
    clearTimeout(undoTimer);
    pendingUndo = item;
    var title = item.name || 'Item';
    if (item.label) {
      title += ' (' + item.label + ')';
    }
    $bar.find('[data-cart-undo-text]').text('Removed "' + title + '" from your cart.');
    $bar.find('[data-cart-undo-btn]').prop('disabled', false).text('Undo');
    $bar.removeClass('hidden');
    undoTimer = setTimeout(hideUndoBar, 8000);
  }

  function applyCartMutationResponse($row, res, seq) {
    if (seq !== undefined && seq !== cartMutationSeq) {
      return;
    }
    if (!res || !res.success || !res.data) return;
    var totals = res.data.totals || null;
    if (typeof res.data.offers_html === 'string') {
      replaceOffers(res.data.offers_html);
    }
    if (typeof res.data.auto_offer_html === 'string') {
      replaceAutoOffer(res.data.auto_offer_html);
    }
    refreshSummary(totals);
    refreshDeliveryBanner(res.data);
    refreshMinOrderBanner(res.data);
    refreshQuoteMessage(totals);
    syncMinOrderBlocked(totals);
    if (res.data.count !== undefined) {
      updateHeaderCount(res.data.count);
    }
    if ($row && $row.length) {
      var qty = parseInt($row.find('.js-cart-qty').val(), 10) || 1;
      var unit = parseFloat($row.data('unit-price')) || 0;
      $row.find('[data-cart-line-total]').text(formatMoney(unit * qty));
    }
  }

  function postCartLine(action, lineKey, extra, $row, prevQty) {
    if (qtyBusy) return;
    qtyBusy = true;
    setDeliveryBannerLoading(true);
    var seq = ++cartMutationSeq;
    var $qty = $row.find('.js-cart-qty');
    $qty.prop('disabled', true);
    $row.find('[data-qty-step], .js-cart-remove').prop('disabled', true);

    $.ajax({
      url: cartAjaxUrl(action),
      method: 'POST',
      dataType: 'json',
      data: $.extend({ _csrf_token: csrfToken(), line_key: lineKey }, extra || {})
    }).done(function (res) {
      if (seq !== cartMutationSeq) {
        return;
      }
      if (res.success) {
        if (action === 'remove') {
          var removedSnapshot = {
            productSlug: String($row.attr('data-product-slug') || '').trim(),
            variantId: String($row.attr('data-variant-id') || '').trim(),
            qty: parseInt($qty.val(), 10) || 1,
            name: String($row.attr('data-item-name') || '').trim(),
            label: String($row.attr('data-item-label') || '').trim()
          };
          applyCartMutationResponse($row, res, seq);
          $row.remove();
          updateCartHeadingLineCount();
          if ($('.at-line-item[data-line-key]').length === 0) {
            showEmptyCartUi();
          }
          showUndoBar(removedSnapshot);
          return;
        }
        hideUndoBar();
        applyCartMutationResponse($row, res, seq);
      } else {
        var errMsg = res.error && res.error.message ? res.error.message : 'Update failed';
        if (prevQty !== undefined && $qty.length) {
          $qty.val(prevQty);
        }
        toast(errMsg, 'error');
      }
    }).fail(function (xhr) {
      if (prevQty !== undefined && $qty.length) {
        $qty.val(prevQty);
      }
      toast(parseAjaxError(xhr, 'Update failed'), 'error');
    }).always(function () {
      qtyBusy = false;
      setDeliveryBannerLoading(false);
      $qty.prop('disabled', false);
      $row.find('[data-qty-step], .js-cart-remove').prop('disabled', false);
    });
  }

  function setOffersBusy(busy) {
    $('[data-at-offer-apply], [data-at-offer-remove]')
      .prop('disabled', busy)
      .attr('aria-busy', busy ? 'true' : null);
    $('[data-at-offers]').toggleClass('is-busy', busy);
    if (!busy) {
      $('[data-at-offer-apply].is-loading').each(function () {
        $(this).removeClass('is-loading').text($(this).data('label') || 'Apply');
      });
    }
  }

  /** Swap automatic-offer messaging (coupons remain in data-at-offers-wrap). */
  function replaceAutoOffer(html) {
    var $host = $('[data-cart-auto-offer-host]');
    if (!$host.length) return;
    var trimmed = typeof html === 'string' ? html.trim() : '';
    if (!trimmed) {
      $host.empty();
      return;
    }
    var $cur = $host.children('[data-cart-auto-offer-wrap]');
    if ($cur.length) {
      $cur.replaceWith(trimmed);
    } else {
      $host.html(trimmed);
    }
  }

  /** Swap the server-rendered offers block without a reload; keep scroll position. */
  function replaceOffers(html) {
    var y = window.pageYOffset;
    var sheetOpen = $('[data-at-offers-sheet].is-open').length > 0;
    var $wrap = $('[data-at-offers-wrap]');
    if (!$wrap.length) return;
    $('body > [data-at-offers-sheet]').remove();
    $wrap.html(html);
    if (sheetOpen) {
      // Applying from the sheet closes it; the customer sees the result in the summary.
      $('body').removeClass('overflow-hidden');
    }
    window.scrollTo(0, y);
  }

  var offerExpiryRefreshSeq = 0;
  var offerExpiryRefreshBusy = false;

  function totalsSignature(totals) {
    if (!totals) {
      return '';
    }
    return [
      totals.offer_id || '',
      totals.offer_discount || 0,
      totals.offer_countdown_end_unix || 0,
      totals.total || 0,
      totals.coupon_code || '',
      totals.coupon_discount || 0,
    ].join('|');
  }

  function applyOfferExpiryPayload(res, seq, prevSig) {
    if (seq !== offerExpiryRefreshSeq) {
      return;
    }
    offerExpiryRefreshBusy = false;
    if (!res || !res.success || !res.data) {
      toast('Could not refresh offer pricing. Please check your cart.', 'error');
      return;
    }
    var totals = res.data.totals || null;
    var newSig = totalsSignature(totals);
    cartMutationSeq += 1;
    if (typeof res.data.offers_html === 'string') {
      replaceOffers(res.data.offers_html);
    }
    if (typeof res.data.auto_offer_html === 'string') {
      replaceAutoOffer(res.data.auto_offer_html);
    }
    refreshSummary(totals);
    refreshDeliveryBanner(res.data);
    refreshMinOrderBanner(res.data);
    refreshQuoteMessage(totals);
    syncMinOrderBlocked(totals);
    if (res.data.count !== undefined) {
      updateHeaderCount(res.data.count);
    }
    if (prevSig && newSig !== prevSig) {
      toast('Offer pricing has been updated.', 'success');
    }
  }

  function refreshCartAfterOfferExpiry() {
    if (offerExpiryRefreshBusy || qtyBusy || couponBusy) {
      return;
    }
    offerExpiryRefreshBusy = true;
    var seq = ++offerExpiryRefreshSeq;
    var prevSig = totalsSignature(window.AT_lastCartTotals || null);
    setDeliveryBannerLoading(true);
    $.ajax({
      url: cartAjaxUrl('refresh.php'),
      method: 'POST',
      dataType: 'json',
      data: { _csrf_token: csrfToken() },
    })
      .done(function (res) {
        setDeliveryBannerLoading(false);
        applyOfferExpiryPayload(res, seq, prevSig);
      })
      .fail(function () {
        if (seq !== offerExpiryRefreshSeq) {
          return;
        }
        setDeliveryBannerLoading(false);
        offerExpiryRefreshBusy = false;
        toast('Could not refresh offer pricing. Please try again.', 'error');
      });
  }

  document.addEventListener('at:offer-countdown-expired', function (ev) {
    var detail = (ev && ev.detail) || {};
    if (!detail.requiresPricingRefresh) {
      return;
    }
    var ctx = detail.context || '';
    if (ctx !== 'cart-applied' && ctx !== 'cart-summary' && ctx !== 'checkout-summary') {
      return;
    }
    var dedupeKey = detail.dedupeKey || '';
    if (dedupeKey && window.AT_lastOfferExpiryHandledKey === dedupeKey) {
      return;
    }
    if (dedupeKey) {
      window.AT_lastOfferExpiryHandledKey = dedupeKey;
    }
    if ($('[data-checkout-summary]').length) {
      if (offerExpiryRefreshBusy || qtyBusy || couponBusy) {
        return;
      }
      offerExpiryRefreshBusy = true;
      window.AT_pendingOfferExpiryCheckout = {
        prevSig: totalsSignature(window.AT_lastCartTotals || null),
      };
      $('#checkout-proceed-pay').attr('data-at-quote-ready', '0');
      if (typeof window.AT_CHECKOUT_SYNC_PAY === 'function') {
        window.AT_CHECKOUT_SYNC_PAY();
      }
      if (typeof window.AT_CHECKOUT_REFRESH_QUOTE === 'function') {
        window.AT_CHECKOUT_REFRESH_QUOTE();
      } else {
        offerExpiryRefreshBusy = false;
        window.AT_pendingOfferExpiryCheckout = null;
      }
      return;
    }
    if ($('[data-cart-auto-offer-host]').length || $('.at-line-item[data-line-key]').length) {
      refreshCartAfterOfferExpiry();
    }
  });

  function postCoupon(payload, done) {
    if (couponBusy) return;
    couponBusy = true;
    setDeliveryBannerLoading(true);
    var seq = ++cartMutationSeq;
    var $btn = $('[data-at-coupon-apply]');
    var prevLabel = $btn.text();
    $btn.prop('disabled', true).attr('aria-busy', 'true').text('Applying…');
    setOffersBusy(true);
    showCouponFeedback('', false);

    $.ajax({
      url: cartAjaxUrl('coupon'),
      method: 'POST',
      dataType: 'json',
      data: $.extend({ _csrf_token: csrfToken() }, payload)
    }).done(function (res) {
      if (seq !== cartMutationSeq) {
        return;
      }
      if (res.success) {
        var totals = res.data && res.data.totals ? res.data.totals : null;
        if (res.data && typeof res.data.offers_html === 'string') {
          replaceOffers(res.data.offers_html);
        }
        if (res.data && typeof res.data.auto_offer_html === 'string') {
          replaceAutoOffer(res.data.auto_offer_html);
        }
        refreshSummary(totals);
        refreshDeliveryBanner(res.data);
        refreshMinOrderBanner(res.data);
        refreshQuoteMessage(totals);
        updateCheckoutPayAmounts(totals);
        syncMinOrderBlocked(totals);
        var $couponSub = $('[data-at-coupon-sub]');
        if ($couponSub.length) {
          $couponSub.removeClass('is-applied').text('Select an offer or enter a coupon code');
        }
        // On checkout, re-run the delivery quote so the pay button and
        // summary reflect server-validated totals incl. the coupon change.
        if (typeof window.AT_CHECKOUT_REFRESH_QUOTE === 'function') {
          window.AT_CHECKOUT_REFRESH_QUOTE();
        }
        var okMsg = res.message || 'Coupon updated.';
        if (couponAppliedFromTotals(totals)) {
          okMsg = 'Coupon ' + String(totals.coupon_code).trim() + ' applied — you save ' + formatMoney(totals.coupon_discount) + '.';
        }
        showCouponFeedback('', false);
        toast(okMsg, 'success');
        if (typeof done === 'function') done(null, res);
      } else {
        var errMsg = res.error && res.error.message ? res.error.message : 'Coupon could not be applied.';
        showCouponFeedback(errMsg, true);
        toast(errMsg, 'error');
        hideCouponSummaryRow();
        if (typeof done === 'function') done(new Error(errMsg));
      }
    }).fail(function (xhr) {
      if (seq !== cartMutationSeq) {
        return;
      }
      var errMsg = parseAjaxError(xhr, 'Could not apply coupon. Check your connection and try again.');
      showCouponFeedback(errMsg, true);
      toast(errMsg, 'error');
      hideCouponSummaryRow();
      if (typeof done === 'function') done(new Error(errMsg));
    }).always(function () {
      couponBusy = false;
      setDeliveryBannerLoading(false);
      $btn.prop('disabled', false).removeAttr('aria-busy').text(prevLabel);
      setOffersBusy(false);
    });
  }

  $(function () {
    $('.js-cart-qty').on('focus', function () {
      $(this).data('prev-qty', $(this).val());
    });
    $('.js-cart-qty').on('change', function () {
      var $row = $(this).closest('[data-line-key]');
      var prevQty = $(this).data('prev-qty');
      var nextQty = $(this).val();
      if (prevQty !== undefined && String(nextQty) === String(prevQty)) {
        return;
      }
      var cap = parseInt($row.data('qty-cap'), 10) || parseInt($(this).attr('max'), 10) || 0;
      var floor = parseInt($row.data('qty-min'), 10) || parseInt($(this).attr('min'), 10) || 1;
      var requested = parseInt(nextQty, 10) || floor;
      if (requested < floor) {
        var minMsg = String($row.attr('data-qty-decrease-toast') || '').trim();
        if (minMsg) {
          toast(minMsg, 'error');
        }
        $(this).val(prevQty !== undefined ? prevQty : floor);
        return;
      }
      if (cap > 0 && requested > cap) {
        var limitMsg = String($row.attr('data-qty-limit-toast') || '').trim();
        if (limitMsg) {
          toast(limitMsg, 'error');
        }
        $(this).val(prevQty !== undefined ? prevQty : cap);
        return;
      }
      postCartLine('update', $row.data('line-key'), { qty: nextQty }, $row, prevQty);
      $(this).data('prev-qty', nextQty);
    });

    $('.js-cart-remove').on('click', function () {
      var $row = $(this).closest('[data-line-key]');
      postCartLine('remove', $row.data('line-key'), {}, $row);
    });

    $('#at-coupon-form').on('submit', function (e) {
      e.preventDefault();
      var typed = String($('#coupon_code').val() || '').trim();
      if (typed === '') {
        showCouponFeedback('Enter a coupon code to apply.', true);
        $('#coupon_code').trigger('focus');
        return;
      }
      postCoupon({ coupon_code: typed });
    });
    $('#coupon_code').on('input', syncCouponApplyVisibility);

    // Offer cards (delegated: the block is re-rendered after apply/remove).
    $(document).on('click', '[data-at-offer-apply]', function () {
      var code = String($(this).data('code') || '');
      if (!code) return;
      $('#coupon_code').val(code);
      postCoupon({ coupon_code: code });
    });
    $(document).on('click', '[data-at-offer-remove]', function () {
      postCoupon({ remove: '1' });
    });

    var lastFocus = null;
    function openSheet() {
      var $s = $('[data-at-offers-sheet]');
      if (!$s.length) return;
      lastFocus = document.activeElement;
      // Fixed-position sheet must not live inside an animated/transformed ancestor.
      if (!$s.parent().is('body')) $s.appendTo('body');
      $s.addClass('is-open').attr('aria-hidden', 'false');
      $('body').addClass('overflow-hidden');
      $s.find('[data-at-offers-close]').trigger('focus');
    }
    function closeSheet(force) {
      if (couponBusy && force !== true) return; // never dismiss while a coupon request is running
      $('[data-at-offers-sheet]').removeClass('is-open').attr('aria-hidden', 'true');
      $('body').removeClass('overflow-hidden');
      if (lastFocus && lastFocus.focus) lastFocus.focus();
    }
    $(document).on('click', '[data-at-offers-open]', openSheet);
    $(document).on('click', '[data-at-offers-close]', closeSheet);
    $(document).on('click', '[data-at-offers-sheet]', function (e) {
      if (e.target === this) closeSheet();
    });
    $(document).on('keydown', function (e) {
      if (e.key === 'Escape' && $('[data-at-offers-sheet].is-open').length) closeSheet();
    });
    // Applying from the sheet keeps it open with a loading state; success re-renders the offers (closing it).
    $(document).on('click', '[data-at-offers-sheet] [data-at-offer-apply]', function () {
      var $b = $(this);
      $b.data('label', $b.text()).addClass('is-loading').text('Applying…');
      $('[data-at-offers-sheet-feedback]').addClass('hidden').text('');
    });

    $('[data-at-coupon-remove]').on('click', function () {
      postCoupon({ remove: '1' });
    });

    $(document).on('click', '[data-cart-undo-btn]', function () {
      if (!pendingUndo) return;
      var snap = pendingUndo;
      clearTimeout(undoTimer);
      var $btn = $(this);
      $btn.prop('disabled', true).text('Restoring…');
      window.ApniTokriCart.add(snap.productSlug, snap.variantId, snap.qty, function (err) {
        if (err) {
          hideUndoBar();
          toast(err.message || 'Could not restore item.', 'error');
          return;
        }
        window.location.reload();
      });
    });

    // Live delivery-quote refresh after the header address selector stores a
    // new session address. The payload is computed server-side post-selection;
    // stale responses are already dropped by the selector's own sequence guard.
    $(document).on('at:delivery-address-changed', function (e, cart, cartError) {
      if (!$('[data-cart-delivery-banner-text]').length && !$('[data-cart-delivery]').length) return;
      if (cartError) {
        showDeliveryQuoteError(cartError);
        return;
      }
      var totals = cart && cart.totals ? cart.totals : null;
      if (!totals) return; // empty cart — no quote UI on this page
      if (typeof cart.offers_html === 'string') {
        replaceOffers(cart.offers_html);
      }
      if (typeof cart.auto_offer_html === 'string') {
        replaceAutoOffer(cart.auto_offer_html);
      }
      refreshSummary(totals);
      refreshDeliveryBanner(cart);
      refreshMinOrderBanner(cart);
      refreshQuoteMessage(totals);
      syncMinOrderBlocked(totals);
      if (cart.count !== undefined) {
        updateHeaderCount(cart.count);
      }
    });

    function initCheckoutQuote() {
      var cfg = window.AT_CHECKOUT;
      if (!cfg || !cfg.quoteUrl) return;

      var quoteSeq = 0;
      var quoteBusy = false;
      var $summary = $('[data-checkout-summary]');
      var $alert = $('[data-checkout-quote-error]');

      function syncCheckoutPayState() {
        var $btn = $('#checkout-proceed-pay');
        var $sticky = $('#checkout-sticky-pay');
        if (!$btn.length || $btn.attr('data-at-checkout-hard-disabled') === '1') {
          if ($sticky.length) $sticky.prop('disabled', true);
          return;
        }
        var gatewayOk = $btn.attr('data-at-gateway-ready') === '1';
        var quoteOk = $btn.attr('data-at-quote-ready') === '1';
        var quoteReady = gatewayOk && quoteOk && !quoteBusy;
        $btn.prop('disabled', !quoteReady);
        if ($sticky.length) {
          $sticky.prop('disabled', !quoteReady);
          $sticky.toggleClass('is-loading', quoteBusy);
          $sticky.attr('aria-busy', quoteBusy ? 'true' : 'false');
        }
      }

      function setQuoteLoading(loading) {
        quoteBusy = loading;
      setDeliveryBannerLoading(loading);
        if ($summary.length) {
          $summary.attr('aria-busy', loading ? 'true' : 'false');
          $summary.toggleClass('opacity-60', loading);
        }
        syncCheckoutPayState();
      }

      window.AT_CHECKOUT_SYNC_PAY = syncCheckoutPayState;

      function applyQuoteResponse(res, seq) {
        if (seq !== quoteSeq) return;
        setQuoteLoading(false);
        if (!res || !res.success || !res.data || !res.data.totals) {
          var failMsg = (res && res.error && res.error.message) || 'Could not update delivery quote.';
          if ($alert.length) $alert.removeClass('hidden').text(failMsg);
          $('#checkout-proceed-pay').attr('data-at-quote-ready', '0');
          syncCheckoutPayState();
          return;
        }
        var totals = res.data.totals;
        var checkout = res.data.checkout || {};
        if (typeof res.data.offers_html === 'string') {
          replaceOffers(res.data.offers_html);
        }
        if (typeof res.data.auto_offer_html === 'string') {
          replaceAutoOffer(res.data.auto_offer_html);
        }
        refreshSummary(totals);
        refreshDeliveryBanner(res.data);
        refreshMinOrderBanner(res.data);
        refreshQuoteMessage(totals);
        updateCheckoutPayAmounts(totals);
        syncMinOrderBlocked(totals);
        if ($alert.length) {
          if (checkout.quote_expansion && checkout.quote_heading) {
            $('[data-checkout-coverage-banner]').addClass('hidden');
            $alert.removeClass('hidden at-alert--error at-alert--warning').addClass('at-alert at-alert--expansion text-sm mb-3')
              .html('<p class="at-delivery-coverage__heading mb-1">' + $('<span>').text(checkout.quote_heading).html() + '</p><p class="at-delivery-coverage__text mb-0">' + $('<span>').text(checkout.quote_message || '').html() + '</p>');
          } else if (checkout.quote_message) {
            $alert.removeClass('hidden at-alert--expansion').addClass('at-alert at-alert--warning text-sm mb-3').text(checkout.quote_message);
          } else {
            $alert.addClass('hidden').text('').removeClass('at-alert--expansion');
            $('[data-checkout-coverage-banner]').removeClass('hidden');
          }
        }
        $('#checkout-proceed-pay').attr('data-at-quote-ready', checkout.can_pay ? '1' : '0');
        syncCheckoutPayState();
        if (window.AT_pendingOfferExpiryCheckout) {
          var pending = window.AT_pendingOfferExpiryCheckout;
          window.AT_pendingOfferExpiryCheckout = null;
          offerExpiryRefreshBusy = false;
          var newSig = totalsSignature(totals);
          if (pending.prevSig && newSig !== pending.prevSig) {
            toast('Offer pricing has been updated. Please review your total before paying.', 'success');
          }
        }
      }

      function selectedAddressId() {
        var $r = $('input[name="address_id"][form="checkout-form"]:checked');
        return $r.length ? String($r.val()) : '';
      }

      function selectedSlot() {
        var $r = $('input[name="delivery_slot"][form="checkout-form"]:checked');
        if ($r.length) return String($r.val());
        var $h = $('input[name="delivery_slot"][form="checkout-form"][type="hidden"]');
        return $h.length ? String($h.val()) : 'auto';
      }

      function selectedDeliveryDate() {
        var $h = $('#checkout-delivery-date');
        if ($h.length && $h.val()) return String($h.val());
        var $r = $('input[name="delivery_slot"][form="checkout-form"]:checked');
        if ($r.length && $r.attr('data-delivery-date')) return String($r.attr('data-delivery-date'));
        return '';
      }

      function fetchQuote() {
        var addressId = selectedAddressId();
        if (!addressId) {
          $('#checkout-proceed-pay').attr('data-at-quote-ready', '0');
          syncCheckoutPayState();
          return;
        }
        var seq = ++quoteSeq;
        setQuoteLoading(true);
        var postData = {
          _csrf_token: cfg.csrf || csrfToken(),
          address_id: addressId,
          delivery_slot: selectedSlot()
        };
        var slotDate = selectedDeliveryDate();
        if (slotDate) postData.delivery_date = slotDate;
        $.ajax({
          url: cfg.quoteUrl,
          method: 'POST',
          dataType: 'json',
          data: postData
        })
          .done(function (res) {
            applyQuoteResponse(res, seq);
          })
          .fail(function (xhr) {
            if (seq !== quoteSeq) return;
            setQuoteLoading(false);
            if (window.AT_pendingOfferExpiryCheckout) {
              window.AT_pendingOfferExpiryCheckout = null;
              offerExpiryRefreshBusy = false;
            }
            var failMsg = parseAjaxError(xhr, 'Could not update delivery quote.');
            if ($alert.length) $alert.removeClass('hidden').text(failMsg);
            // A rejected slot/date (full, expired, weekday-blocked) must not stay
            // silently selected — clear it so the customer picks a valid window.
            if (/slot|delivery date/i.test(failMsg)) {
              $('input[name="delivery_slot"][form="checkout-form"]').prop('checked', false);
              $('#checkout-delivery-date').val('');
            }
            $('#checkout-proceed-pay').attr('data-at-quote-ready', '0');
            syncCheckoutPayState();
          });
      }

      var addressPersistSeq = 0;
      $(document).on('change', 'input[name="address_id"][form="checkout-form"]', function () {
        var addressId = String($(this).val() || '');
        var seq = ++addressPersistSeq;
        function runQuote() {
          if (seq !== addressPersistSeq) return;
          fetchQuote();
        }
        if (typeof window.AT_persistSavedAddress === 'function' && addressId !== '') {
          window.AT_persistSavedAddress(addressId, runQuote);
        } else {
          runQuote();
        }
      });
      $(document).on('change', 'input[name="delivery_slot"][form="checkout-form"]', fetchQuote);
      window.AT_CHECKOUT_REFRESH_QUOTE = fetchQuote;
      syncCheckoutPayState();
    }

    initCheckoutQuote();
    syncBenefitsBundleVisibility();

    var cartCheckoutNavBusy = false;

    function restoreCartCheckoutCtas() {
      cartCheckoutNavBusy = false;
      $('[data-cart-checkout-cta]').each(function () {
        var $a = $(this);
        var orig = $a.data('checkout-label-html');
        if (orig) {
          $a.html(orig);
        }
        $a.removeClass('is-loading').removeAttr('aria-busy aria-label');
      });
    }

    function setCartCheckoutNavLoading(loading) {
      $('[data-cart-checkout-cta][data-cart-checkout-mode="checkout"]').each(function () {
        var $a = $(this);
        if ($a.attr('data-cart-qty-blocked') === '1') {
          return;
        }
        if (loading) {
          if (!$a.data('checkout-label-html')) {
            $a.data('checkout-label-html', $a.html());
          }
          $a.addClass('is-loading').attr('aria-busy', 'true').attr('aria-label', 'Opening checkout...');
        } else {
          var orig = $a.data('checkout-label-html');
          if (orig) {
            $a.html(orig);
          }
          $a.removeClass('is-loading').removeAttr('aria-busy aria-label');
        }
      });
    }

    $(document).on('click', '[data-cart-checkout-cta][data-cart-checkout-mode="checkout"]', function (e) {
      var $a = $(this);
      if (
        $a.attr('aria-disabled') === 'true' ||
        $a.hasClass('pointer-events-none') ||
        $a.attr('data-cart-qty-blocked') === '1'
      ) {
        return;
      }
      if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) {
        return;
      }
      var href = String($a.attr('href') || '');
      if (!href || href === '#') {
        e.preventDefault();
        return;
      }
      if (cartCheckoutNavBusy) {
        e.preventDefault();
        return;
      }
      e.preventDefault();
      cartCheckoutNavBusy = true;
      setCartCheckoutNavLoading(true);
      window.location.assign(href);
    });

    window.addEventListener('pageshow', function () {
      restoreCartCheckoutCtas();
    });
  });
})(jQuery);
