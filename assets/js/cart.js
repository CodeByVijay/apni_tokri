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
    var n = Number(amount) || 0;
    return '₹' + Math.round(n).toLocaleString('en-IN');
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
    var $fb = $('[data-at-coupon-feedback]');
    if (!$fb.length) return;
    if (!message) {
      $fb.addClass('hidden').removeClass('text-red-600 text-[var(--at-success)]').text('');
      return;
    }
    $fb.removeClass('hidden').toggleClass('text-red-600', !!isError).toggleClass('text-[var(--at-success)]', !isError).text(message);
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

  function setCouponUiApplied(applied, code) {
    var $remove = $('[data-at-coupon-remove]');
    var $input = $('#coupon_code');
    var $form = $('#at-coupon-form');
    var $another = $('[data-at-coupon-another]');
    if (applied && code) {
      $remove.removeClass('hidden');
      $input.val('');
      $form.attr('data-applied-code', code);
      $('[data-at-coupon-head-label]').text(code + ' applied');
      $another.prop('open', false);
      $('[data-at-coupon-another-summary]').removeClass('hidden');
    } else {
      $remove.addClass('hidden');
      $form.removeAttr('data-applied-code');
      if (!applied) {
        $input.val('');
      }
      $('[data-at-coupon-head-label]').text('Have a coupon?');
      $another.prop('open', true);
      $('[data-at-coupon-another-summary]').addClass('hidden');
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

  function refreshDeliveryBanner(totals) {
    var $wrap = $('[data-cart-delivery-banner]');
    var $text = $('[data-cart-delivery-banner-text]');
    var $head = $('[data-cart-delivery-banner-heading]');
    var $progress = $('[data-cart-delivery-progress]');
    var $bar = $('[data-cart-delivery-progress-bar]');
    if (!$wrap.length || !totals) return;

    var quoteMsg = String(totals.delivery_quote_message || '').trim();
    var accurate = !!totals.delivery_quote_accurate;
    var serviceable = totals.delivery_serviceable !== false && totals.delivery_serviceable !== 0 && !!totals.delivery_serviceable;
    var toFree = parseFloat(totals.amount_to_free_delivery) || 0;
    var eligible = !!totals.free_delivery_eligible;
    var fee = parseFloat(totals.delivery_fee) || 0;
    var msg = '';
    var tone = 'muted';
    var showProgress = false;
    var progress = 0;
    var showCta = false;
    var ctaLabel = 'Select delivery address';

    if (quoteMsg) {
      if (isSelectAddressMsg(quoteMsg)) {
        msg = 'Select your delivery address to see your delivery charge.';
        showCta = true;
      } else if (isSelectSlotMsg(quoteMsg)) {
        msg = 'Address saved — choose your delivery slot at checkout to see your delivery charge.';
        showCta = false;
      } else if (isExpansionQuoteMessage(quoteMsg, totals)) {
        tone = 'expansion';
        if ($wrap.length) $wrap.addClass('at-delivery-coverage');
        msg = dlvMsg('cartMessage', quoteMsg);
        if ($head.length) $head.text(dlvMsg('cartHeading', ''));
        showCta = true;
        ctaLabel = 'Change delivery location';
      } else {
        msg = quoteMsg;
        showCta = true;
        ctaLabel = 'Change address';
      }
    } else if (!accurate) {
      msg = 'Select your delivery address to see your delivery charge.';
      showCta = true;
    } else if (!serviceable) {
      tone = 'expansion';
      if ($wrap.length) $wrap.addClass('at-delivery-coverage');
      msg = dlvMsg('cartMessage', '');
      if ($head.length) $head.text(dlvMsg('cartHeading', ''));
      showCta = true;
      ctaLabel = 'Change delivery location';
    } else if (fee <= 0) {
      msg = (eligible && toFree <= 0 ? 'Free delivery unlocked' : 'Free delivery');
      tone = 'success';
      showProgress = eligible;
      progress = 100;
    } else if (eligible && toFree > 0) {
      msg = 'Delivery charge: ' + formatMoney(fee) + ' · Add ' + formatMoney(toFree) + ' more for free delivery';
      tone = 'progress';
      showProgress = true;
      var threshold = parseFloat(totals.free_delivery_threshold) || 0;
      if (threshold > 0) {
        progress = Math.max(4, Math.min(100, Math.round(((threshold - toFree) / threshold) * 100)));
      }
    } else {
      msg = 'Delivery charge: ' + formatMoney(fee);
    }

    var $cta = $('[data-cart-delivery-banner-cta]');
    if ($cta.length) {
      $cta.text(ctaLabel).toggleClass('hidden', !showCta);
    }
    if ($wrap.length) {
      $wrap.attr('data-delivery-banner-tone', tone);
      if (tone !== 'expansion') $wrap.removeClass('at-delivery-coverage');
    }
    if (tone === 'expansion' && $head.length) {
      $head.text(dlvMsg('cartHeading', ''));
      $text.text(msg);
    } else if ($text.length) {
      $text.removeClass('text-[var(--at-success)] at-delivery-coverage__text');
      if (tone === 'success') {
        $text.addClass('text-[var(--at-success)]');
      }
      if (!$text.hasClass('at-delivery-coverage__text')) {
        var $svg = $text.find('svg').first().clone();
        $text.empty();
        if ($svg.length) {
          $text.append($svg).append(document.createTextNode(' ' + msg));
        } else {
          $text.text(msg);
        }
      } else {
        $text.text(msg);
      }
    }
    if ($progress.length) {
      $progress.toggleClass('hidden', !showProgress);
      $progress.attr('aria-valuenow', String(progress));
    }
    if ($bar.length) {
      $bar.css('width', progress + '%');
    }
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
    refreshDeliveryBanner(totals);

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
          $offerRow.find('[data-cart-offer-label]').text(totals.offer_label);
        }
        $('[data-cart-offer-amount]').text('−' + formatMoney(offerDisc));
      } else {
        $offerRow.addClass('hidden');
      }
    }
    var $offerCdWrap = $('[data-cart-offer-countdown-wrap]');
    if ($offerCdWrap.length) {
      var endUnix = parseInt(totals.offer_countdown_end_unix, 10) || 0;
      if (offerDisc > 0 && endUnix > 0) {
        $offerCdWrap.removeClass('hidden');
        var $cd = $offerCdWrap.find('[data-at-offer-countdown]');
        if ($cd.length) {
          $cd.attr('data-countdown-end', String(endUnix));
        }
        if (typeof window.ATOfferCountdownTick === 'function') {
          window.ATOfferCountdownTick();
        }
      } else {
        $offerCdWrap.addClass('hidden');
      }
    }

    var $couponRow = $('[data-cart-coupon-row]');
    if ($couponRow.length) {
      if (couponAppliedFromTotals(totals)) {
        var couponCode = String(totals.coupon_code).trim();
        var couponDisc = parseFloat(totals.coupon_discount) || 0;
        $couponRow.removeClass('hidden').removeAttr('hidden');
        $('[data-cart-coupon-code]').text(couponCode);
        $('[data-cart-coupon-amount]').text('−' + formatMoney(couponDisc));
        setCouponUiApplied(true, couponCode);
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

  function refreshMinimumOrder(totals) {
    if (!totals) {
      return;
    }
    var enabled = !!totals.min_order_enabled;
    var met = minOrderMetFromTotals(totals);
    var $wrap = $('[data-cart-min-order]');
    if (!enabled || met) {
      $wrap.addClass('hidden');
    } else {
      $wrap.removeClass('hidden');
      fillMinOrderSummary($wrap, totals);
    }
    var block = enabled && !met;
    $('[data-cart-checkout-cta]').each(function () {
      var $a = $(this);
      if (block) {
        $a.attr('href', '#').addClass('pointer-events-none opacity-50').attr('aria-disabled', 'true');
      } else if ($a.attr('data-cart-qty-blocked') !== '1') {
        $a.attr('href', baseUrl() + '/checkout').removeClass('pointer-events-none opacity-50').removeAttr('aria-disabled');
      }
    });
  }

  function refreshQuoteMessage(totals) {
    var $msg = $('[data-cart-quote-message]');
    if (!$msg.length || !totals) return;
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
    var blocked = !!(totals.min_order_enabled && !minOrderMetFromTotals(totals));
    if (blocked) {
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
    $blocked.toggleClass('hidden', !blocked);
    $('[data-checkout-pay-allowed]').toggleClass('hidden', blocked);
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
    refreshSummary(totals);
    if (typeof res.data.offers_html === 'string') {
      replaceOffers(res.data.offers_html);
    }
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
      $qty.prop('disabled', false);
      $row.find('[data-qty-step], .js-cart-remove').prop('disabled', false);
    });
  }

  function setOffersBusy(busy) {
    $('[data-at-offers] [data-at-offer-apply], [data-at-offers] [data-at-offer-remove]')
      .prop('disabled', busy)
      .attr('aria-busy', busy ? 'true' : null);
    $('[data-at-offers]').toggleClass('is-busy', busy);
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

  function postCoupon(payload, done) {
    if (couponBusy) return;
    couponBusy = true;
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
        refreshSummary(totals);
        updateCheckoutPayAmounts(totals);
        syncMinOrderBlocked(totals);
        var $couponSub = $('[data-at-coupon-sub]');
        if ($couponSub.length) {
          $couponSub.removeClass('is-applied').text('Select an offer or enter a coupon code');
        }
        if (res.data && typeof res.data.offers_html === 'string') {
          replaceOffers(res.data.offers_html);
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
      postCoupon({ coupon_code: $('#coupon_code').val() });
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
    function closeSheet() {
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
    // Applying from inside the sheet closes it once the request is made.
    $(document).on('click', '[data-at-offers-sheet] [data-at-offer-apply], [data-at-offers-sheet] [data-at-offer-remove]', function () {
      closeSheet();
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
      refreshSummary(totals);
      if (typeof cart.offers_html === 'string') {
        replaceOffers(cart.offers_html);
      }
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
        refreshSummary(totals);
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
  });
})(jQuery);
