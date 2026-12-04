(function ($) {
  'use strict';

  /** Match PHP catalogue_format_price: whole rupees compact; paise show 2 decimals. */
  var promoBadgeClass = {
    sale: 'at-badge--sale',
    limited: 'at-badge--limited',
    extra: 'at-badge--info',
    new: 'at-badge--green',
    bestseller: 'at-badge--bestseller',
    combo: 'at-badge--neutral'
  };

  function parsePromoSpec(raw) {
    if (!raw) return null;
    try {
      var spec = typeof raw === 'string' ? JSON.parse(raw) : raw;
      return spec && typeof spec === 'object' ? spec : null;
    } catch (e) {
      return null;
    }
  }

  function renderCardPromoStack($card, spec) {
    var $stack = $card.find('[data-card-promo-stack]');
    if (!$stack.length) return;
    $stack.empty();
    if (!spec) return;
    function appendBadge(entry, role, index) {
      if (!entry || !entry.type || !entry.label) return;
      var mod = promoBadgeClass[entry.type] || 'at-badge--neutral';
      var extra = role === 'dominant' && entry.type === 'sale' ? ' data-card-discount' : '';
      var idxAttr = index > 0 ? ' data-promo-index="' + index + '"' : '';
      $(
        '<span class="at-badge ' +
          mod +
          '" data-card-promo-badge data-promo-role="' +
          role +
          '" data-promo-type="' +
          entry.type +
          '"' +
          extra +
          idxAttr +
          '></span>'
      )
        .text(entry.label)
        .appendTo($stack);
    }
    appendBadge(spec.dominant, 'dominant', 0);
    var secs = spec.secondaries || [];
    for (var i = 0; i < secs.length; i++) {
      appendBadge(secs[i], 'secondary', i + 1);
    }
    $stack.attr('data-card-promo-spec', JSON.stringify(spec));
  }

  function formatCatalogueMoney(amount) {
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

  function initHomeVariantCards() {
    if (typeof window.matchMedia !== 'function') return;
    var mobile = window.matchMedia('(max-width: 767.98px)');

    function optionCanQuickAdd($option) {
      var stock = parseInt($option.data('stock'), 10) || 0;
      var displayPrice = parseFloat($option.data('price-value')) || 0;
      var orderCap = parseInt($option.data('order-cap'), 10) || 0;
      var orderMin = parseInt($option.data('order-min'), 10) || 1;

      return $option.data('orderable') === 1 &&
        displayPrice > 0 &&
        stock >= 1 &&
        orderCap >= 1 &&
        orderMin <= 1;
    }

    function optionIsPurchasable($option) {
      return $option.length > 0 && $option.data('purchasable') === 1;
    }

    function rememberServerState($card, $picker) {
      if ($card.data('serverVariantState')) return;
      var $select = $picker.find('[data-card-variant-select]');
      var $add = $picker.find('.js-demo-add-cart');
      var $was = $card.find('.at-price__was');
      var $discount = $card.find('[data-card-discount]');
      var $stockline = $card.find('[data-card-stock]');

      $card.data('serverVariantState', {
        unit: $card.find('.at-product-card__unit').text(),
        price: $card.find('.at-price__now').text(),
        regular: $was.text(),
        regularHidden: typeof $was.attr('hidden') !== 'undefined',
        discount: $discount.text(),
        discountHidden: typeof $discount.attr('hidden') !== 'undefined',
        promoSpec: $card.find('[data-card-promo-stack]').attr('data-card-promo-spec') || '',
        stock: $stockline.text(),
        stockHidden: typeof $stockline.attr('hidden') !== 'undefined',
        stockOut: $stockline.hasClass('at-stockline--out'),
        variantId: $add.data('variant-id'),
        pdpUrl: $add.data('pdp-url'),
        addHtml: $add.html(),
        selectedValue: $select.val(),
        addDisabled: $add.prop('disabled')
      });
    }

    function restoreServerState($card, $picker) {
      var state = $card.data('serverVariantState');
      if (!state) return;
      var $select = $picker.find('[data-card-variant-select]');
      var $add = $picker.find('.js-demo-add-cart');
      var $was = $card.find('.at-price__was');
      var $discount = $card.find('[data-card-discount]');
      var $stockline = $card.find('[data-card-stock]');

      $card.find('.at-product-card__unit').text(state.unit);
      $card.find('.at-price__now').text(state.price);
      $was.text(state.regular);
      if (state.regularHidden) $was.attr('hidden', 'hidden'); else $was.removeAttr('hidden');
      if ($discount.length) {
        $discount.text(state.discount);
        if (state.discountHidden) $discount.attr('hidden', 'hidden'); else $discount.removeAttr('hidden');
      }
      if (state.promoSpec) {
        renderCardPromoStack($card, parsePromoSpec(state.promoSpec));
      }
      $stockline.text(state.stock).toggleClass('at-stockline--out', !!state.stockOut);
      if (state.stockHidden) $stockline.attr('hidden', 'hidden'); else $stockline.removeAttr('hidden');
      $select.val(state.selectedValue);
      $add.html(state.addHtml);
      if (state.pdpUrl) {
        $add.data('pdp-url', state.pdpUrl).attr('data-pdp-url', state.pdpUrl);
      } else {
        $add.removeData('pdp-url').removeAttr('data-pdp-url');
      }
      $add.data('variant-id', state.variantId).attr('data-variant-id', state.variantId).prop('disabled', !!state.addDisabled);
    }

    function syncVariant($card, $select, $add) {
      var $option = $select.find('option:selected');
      if (!optionCanQuickAdd($option) && !optionIsPurchasable($option)) {
        var $next = $select.find('option').filter(function () {
          return optionCanQuickAdd($(this));
        }).first();
        if (!$next.length) {
          $next = $select.find('option[data-purchasable="1"]').first();
        }
        if ($next.length) {
          $select.val($next.attr('value'));
          $option = $next;
        }
      }
      if (!$option.length || (!optionCanQuickAdd($option) && !optionIsPurchasable($option))) {
        $add.prop('disabled', true)
          .removeAttr('data-variant-id').removeData('variant-id')
          .removeAttr('data-pdp-url').removeData('pdp-url');
        return;
      }

      var stock = parseInt($option.data('stock'), 10) || 0;
      var lowStock = parseInt($option.data('low-stock'), 10) || 5;
      var $was = $card.find('.at-price__was');
      var $discount = $card.find('[data-card-discount]');
      var $stockline = $card.find('[data-card-stock]');
      var discount = parseInt($option.data('discount'), 10) || 0;
      var promoSpec = parsePromoSpec($option.attr('data-promo-spec'));
      var serverState = $card.data('serverVariantState') || {};

      if (optionCanQuickAdd($option)) {
        $add.data('variant-id', $select.val()).attr('data-variant-id', $select.val());
        $add.removeData('pdp-url').removeAttr('data-pdp-url');
        $add.prop('disabled', false);
        if (serverState.addHtml) $add.html(serverState.addHtml);
      } else {
        $add.removeData('variant-id').attr('data-variant-id', '');
        $add.data('pdp-url', $option.data('pdp-url')).attr('data-pdp-url', $option.data('pdp-url'));
        $add.prop('disabled', false).text('View');
      }
      $card.find('.at-product-card__unit').text($option.data('label') || 'Select a pack');
      $card.find('.at-price__now').text($option.data('price'));

      if ($option.data('sale') === 1 || $option.data('sale') === '1') {
        $was.text($option.data('regular')).removeAttr('hidden');
      } else {
        $was.attr('hidden', 'hidden');
      }

      if (promoSpec) {
        renderCardPromoStack($card, promoSpec);
        var endsAt = parseInt($option.attr('data-offer-ends-at'), 10) || 0;
        if (endsAt > 0) {
          $card
            .find('[data-card-promo-badge][data-promo-type="limited"], [data-card-promo-badge][data-promo-type="extra"]')
            .attr('data-offer-ends-at', String(endsAt));
          var $ao = $card.find('[data-card-auto-offer]');
          if ($ao.length) {
            $ao.attr('data-offer-ends-at', String(endsAt));
          }
        }
      } else if ($discount.length) {
        if (discount > 0) {
          $discount.text(discount + '% off').removeAttr('hidden');
        } else {
          $discount.attr('hidden', 'hidden');
        }
      }

      if (stock <= 0) {
        $stockline.text('Out of stock').addClass('at-stockline--out').removeAttr('hidden');
      } else       if (stock <= lowStock) {
        $stockline.text('Only ' + stock + ' left').removeClass('at-stockline--out').removeAttr('hidden');
      } else {
        $stockline.attr('hidden', 'hidden');
      }

      var $autoOffer = $card.find('[data-card-auto-offer]');
      if ($autoOffer.length) {
        var offerHead = String($option.data('auto-offer-headline') || '');
        var offerPack = String($option.data('auto-offer-pack') || '');
        var offerQual = String($option.data('auto-offer-qual') || '');
        var $headEl = $autoOffer.find('[data-card-auto-offer-headline]');
        var $packEl = $autoOffer.find('[data-card-auto-offer-pack]');
        var $qualEl = $autoOffer.find('[data-card-auto-offer-qual]');
        if (offerHead) {
          $headEl.text(offerHead).removeAttr('hidden');
        } else {
          $headEl.text('').attr('hidden', 'hidden');
        }
        if (offerQual) {
          $qualEl.text(offerQual).removeAttr('hidden');
        } else {
          $qualEl.text('').attr('hidden', 'hidden');
        }
        if (offerHead || offerPack || offerQual) {
          $autoOffer.removeAttr('hidden');
        } else {
          $autoOffer.attr('hidden', 'hidden');
        }
        if (offerPack) {
          $packEl.text(offerPack).removeAttr('hidden');
        } else {
          $packEl.attr('hidden', 'hidden').text('');
        }
      }
    }

    function syncMode() {
      $('.at-product-card [data-card-variant-picker]').each(function () {
        var $picker = $(this);
        var $card = $picker.closest('.at-product-card');
        var $options = $card.find('.at-product-card__options');
        var $select = $picker.find('[data-card-variant-select]');
        var $add = $picker.find('.js-demo-add-cart');

        if (!$select.length || !$add.length) return;
        rememberServerState($card, $picker);

        if (mobile.matches) {
          if (!$picker.data('variantBound')) {
            $select.on('change', function () {
              var $opt = $select.find('option:selected');
              var orderMin = parseInt($opt.data('order-min'), 10) || 1;
              var pdpUrl = $opt.data('pdp-url');
              if (orderMin > 1 && optionIsPurchasable($opt) && pdpUrl) {
                window.location.href = pdpUrl;
                return;
              }
              syncVariant($card, $select, $add);
            });
            $picker.data('variantBound', true);
          }
          $options.attr('hidden', 'hidden');
          $picker.removeAttr('hidden');
          syncVariant($card, $select, $add);
        } else {
          $picker.attr('hidden', 'hidden');
          $options.removeAttr('hidden');
          restoreServerState($card, $picker);
        }
      });
    }

    if (typeof mobile.addEventListener === 'function') {
      mobile.addEventListener('change', syncMode);
    } else if (typeof mobile.addListener === 'function') {
      mobile.addListener(syncMode);
    }
    window.addEventListener('pageshow', function (ev) {
      if (ev.persisted) syncMode();
    });
    syncMode();
  }

  function initGallery() {
    var $gallery = $('[data-at-gallery]');
    if (!$gallery.length) return;

    var images = [];
    try {
      images = JSON.parse($('#at-gallery-data').text() || '[]');
    } catch (e) {
      images = [];
    }
    var index = 0;
    var initialIndex = parseInt($gallery.attr('data-initial-index'), 10);
    if (isNaN(initialIndex) || initialIndex < 0) {
      initialIndex = 0;
    }
    var $main = $('#at-gallery-main');
    var productName = $main.attr('alt') || 'Product image';

    function show(i) {
      if (!images.length) return;
      index = (i + images.length) % images.length;
      $main.attr('src', images[index]);
      $('.at-gallery-thumb').removeClass('border-brand-green').addClass('border-transparent');
      $('.at-gallery-thumb[data-index="' + index + '"]').removeClass('border-transparent').addClass('border-brand-green');
      $gallery.find('.at-gallery__dots i').removeClass('is-on').eq(index).addClass('is-on');
    }

    $('.at-gallery-thumb').on('click', function () {
      show(parseInt($(this).data('index'), 10));
    });
    $('.at-gallery-prev').on('click', function (e) {
      e.stopPropagation();
      show(index - 1);
    });
    $('.at-gallery-next').on('click', function (e) {
      e.stopPropagation();
      show(index + 1);
    });

    var touchStartX = 0;
    var lightboxOpen = false;
    $gallery.on('touchstart', function (e) {
      if (lightboxOpen) return;
      touchStartX = e.originalEvent.changedTouches[0].screenX;
    });
    $gallery.on('touchend', function (e) {
      if (lightboxOpen) return;
      if (e.originalEvent.changedTouches.length !== 1) return;
      var dx = e.originalEvent.changedTouches[0].screenX - touchStartX;
      if (Math.abs(dx) > 40) {
        show(dx > 0 ? index - 1 : index + 1);
      }
    });

    var $stage = $gallery.find('[data-at-gallery-stage]');

    function prefersFinePointer() {
      return window.matchMedia('(hover: hover) and (pointer: fine)').matches;
    }

    /* --- Touch / mobile full-screen viewer --- */
    var $lightbox = null;
    var lbState = { scale: 1, tx: 0, ty: 0, lastTap: 0 };

    function applyLbTransform($pan) {
      $pan.css(
        'transform',
        'translate(' + lbState.tx + 'px,' + lbState.ty + 'px) scale(' + lbState.scale + ')'
      );
    }

    function closeLightbox() {
      if (!$lightbox || !$lightbox.length) return;
      $lightbox.attr('hidden', 'hidden');
      $('body').removeClass('at-gallery-lightbox-open');
      lightboxOpen = false;
      $(document).off('keydown.atGalleryLb');
    }

    function lbSetImage(idx) {
      if (!$lightbox || !images.length) return;
      index = (idx + images.length) % images.length;
      show(index);
      lbState.scale = 1;
      lbState.tx = 0;
      lbState.ty = 0;
      $lightbox.find('.at-gallery-lightbox__pan img').attr('src', images[index]).attr('alt', productName);
      if (images.length > 1) {
        $lightbox.find('.at-gallery-lightbox__title').text('Image ' + (index + 1) + ' of ' + images.length);
      } else {
        $lightbox.find('.at-gallery-lightbox__title').text(productName);
      }
      applyLbTransform($lightbox.find('.at-gallery-lightbox__pan'));
    }

    function ensureLightbox() {
      if ($lightbox) return;
      $lightbox = $(
        '<div class="at-gallery-lightbox" hidden role="dialog" aria-modal="true" aria-label="Product image viewer">' +
          '<div class="at-gallery-lightbox__bar">' +
          '<p class="at-gallery-lightbox__title"></p>' +
          '<button type="button" class="at-gallery-lightbox__close at-focusable" aria-label="Close image viewer">&times;</button>' +
          '</div>' +
          '<div class="at-gallery-lightbox__stage">' +
          (images.length > 1
            ? '<button type="button" class="at-gallery-lightbox__nav at-gallery-lightbox__nav--prev at-focusable" aria-label="Previous image">‹</button>' +
              '<button type="button" class="at-gallery-lightbox__nav at-gallery-lightbox__nav--next at-focusable" aria-label="Next image">›</button>'
            : '') +
          '<div class="at-gallery-lightbox__pan"><img src="" alt=""></div>' +
          '</div>' +
          '<p class="at-gallery-lightbox__hint">Pinch or double-tap to zoom · Drag to pan</p>' +
          '</div>'
      );
      $('body').append($lightbox);
      $lightbox.find('.at-gallery-lightbox__close').on('click', closeLightbox);
      $lightbox.on('click', function (e) {
        if ($(e.target).is('.at-gallery-lightbox')) closeLightbox();
      });
      if (images.length > 1) {
        $lightbox.find('.at-gallery-lightbox__nav--prev').on('click', function (e) {
          e.stopPropagation();
          lbSetImage(index - 1);
        });
        $lightbox.find('.at-gallery-lightbox__nav--next').on('click', function (e) {
          e.stopPropagation();
          lbSetImage(index + 1);
        });
      }
      var $pan = $lightbox.find('.at-gallery-lightbox__pan');
      var pinchStart = null;
      $pan.on('touchstart', function (e) {
        var ev = e.originalEvent;
        if (ev.touches.length === 2) {
          pinchStart = {
            dist: Math.hypot(
              ev.touches[0].clientX - ev.touches[1].clientX,
              ev.touches[0].clientY - ev.touches[1].clientY
            ),
            scale: lbState.scale,
          };
        } else if (ev.touches.length === 1) {
          pinchStart = {
            mode: 'pan',
            x: ev.touches[0].clientX,
            y: ev.touches[0].clientY,
            tx: lbState.tx,
            ty: lbState.ty,
          };
        }
      });
      $pan.on('touchmove', function (e) {
        var ev = e.originalEvent;
        if (!pinchStart) return;
        if (ev.touches.length === 2 && pinchStart.dist) {
          e.preventDefault();
          var dist = Math.hypot(
            ev.touches[0].clientX - ev.touches[1].clientX,
            ev.touches[0].clientY - ev.touches[1].clientY
          );
          lbState.scale = Math.min(4, Math.max(1, pinchStart.scale * (dist / pinchStart.dist)));
          applyLbTransform($pan);
        } else if (ev.touches.length === 1 && pinchStart.mode === 'pan' && lbState.scale > 1) {
          e.preventDefault();
          lbState.tx = pinchStart.tx + (ev.touches[0].clientX - pinchStart.x);
          lbState.ty = pinchStart.ty + (ev.touches[0].clientY - pinchStart.y);
          applyLbTransform($pan);
        }
      });
      $pan.on('touchend touchcancel', function () {
        pinchStart = null;
        if (lbState.scale <= 1.05) {
          lbState.scale = 1;
          lbState.tx = 0;
          lbState.ty = 0;
          applyLbTransform($pan);
        }
      });
      $pan.on('dblclick', function (e) {
        e.preventDefault();
        lbState.scale = lbState.scale > 1 ? 1 : 2;
        if (lbState.scale === 1) {
          lbState.tx = 0;
          lbState.ty = 0;
        }
        applyLbTransform($pan);
      });
    }

    function openLightbox(startIndex) {
      if (!images.length) return;
      ensureLightbox();
      lbSetImage(startIndex);
      $lightbox.removeAttr('hidden');
      $('body').addClass('at-gallery-lightbox-open');
      lightboxOpen = true;
      $(document).on('keydown.atGalleryLb', function (ev) {
        if (ev.key === 'Escape') closeLightbox();
      });
    }

    $('.js-gallery-zoom').on('click', function (e) {
      e.stopPropagation();
      e.preventDefault();
      if (prefersFinePointer()) {
        $stage.toggleClass('is-zoomed');
        if (!$stage.hasClass('is-zoomed')) $main.css('transform-origin', 'center');
      } else {
        openLightbox(index);
      }
    });

    if (prefersFinePointer()) {
      $stage.on('click', function (e) {
        if ($(e.target).closest('button').length) return;
        $stage.toggleClass('is-zoomed');
      });
      $stage.on('mousemove', function (e) {
        if (!$stage.hasClass('is-zoomed')) return;
        var r = this.getBoundingClientRect();
        $main.css(
          'transform-origin',
          ((e.clientX - r.left) / r.width) * 100 + '% ' + ((e.clientY - r.top) / r.height) * 100 + '%'
        );
      });
      $stage.on('mouseleave', function () {
        $stage.removeClass('is-zoomed');
        $main.css('transform-origin', 'center');
      });
    } else {
      $stage.on('click', function (e) {
        if ($(e.target).closest('button').length) return;
        openLightbox(index);
      });
    }

    if (images.length) {
      if (initialIndex >= images.length) {
        initialIndex = 0;
      }
      show(initialIndex);
    }
  }

  function csrfToken() {
    return $('meta[name="csrf-token"]').attr('content') || '';
  }

  function cartAjaxUrl(route) {
    if (typeof window.AT_BASE === 'string') {
      return window.AT_BASE + '/ajax/cart/' + route;
    }
    var path = window.location.pathname;
    var idx = path.indexOf('/ajax/');
    var base = idx !== -1 ? path.substring(0, idx) : path.substring(0, path.lastIndexOf('/'));
    return base + '/ajax/cart/' + route;
  }

  function initVariantPicker() {
    var $form = $('[data-at-product-form]');
    if (!$form.length) return;

    var $price = $('#at-product-price');
    var $regular = $('#at-product-price-regular');
    var $saveBadge = $('#at-product-save-badge');
    var $stock = $('#at-product-stock-msg');
    var $add = $('#at-add-cart');
    var $buy = $('#at-buy-now');
    var $stickyAdd = $('[data-sticky-add]');
    var cartUrl = String($form.data('cart-url') || '');
    var productSlug = String($form.data('product-slug') || '');

    var variantsInCart = [];
    try {
      variantsInCart = JSON.parse($form.attr('data-variants-in-cart') || '[]');
    } catch (e) {
      variantsInCart = [];
    }
    variantsInCart = variantsInCart.map(String);

    var addBtnHtml = $add.html();
    var stickyAddText = $stickyAdd.length ? $stickyAdd.text() : 'Add to cart';

    function selectedVariantId() {
      var $variant = $form.find('input[name=variant_id]:checked');
      if (!$variant.length) {
        $variant = $form.find('input[name=variant_id]').first();
      }
      return $variant.length ? String($variant.val()) : '';
    }

    function variantInCart(variantId) {
      return variantsInCart.indexOf(String(variantId)) !== -1;
    }

    function setPdpCartButtonMode(inCart) {
      if (!$add.length) return;
      if (inCart) {
        $add.attr('data-pdp-cart-mode', 'go').html(addBtnHtml.replace(/Add to cart/i, 'Go to cart'));
        if ($stickyAdd.length) {
          $stickyAdd.text('Go to cart');
        }
      } else {
        $add.attr('data-pdp-cart-mode', 'add').html(addBtnHtml);
        if ($stickyAdd.length) {
          $stickyAdd.text(stickyAddText);
        }
      }
    }

    function refreshPdpCartButton() {
      var vid = selectedVariantId();
      setPdpCartButtonMode(vid !== '' && variantInCart(vid));
    }

    function fetchVariantsInCart(done) {
      if (!productSlug) {
        if (typeof done === 'function') done();
        return;
      }
      $.ajax({
        url: cartAjaxUrl('variants-in-product'),
        method: 'POST',
        dataType: 'json',
        data: {
          _csrf_token: csrfToken(),
          product_slug: productSlug
        }
      })
        .done(function (res) {
          if (res && res.success && res.data && res.data.variants_in_cart) {
            variantsInCart = res.data.variants_in_cart.map(String);
          }
          if (typeof done === 'function') done();
        })
        .fail(function () {
          if (typeof done === 'function') done();
        });
    }

    $form.data('pdpRefreshCartButton', function () {
      fetchVariantsInCart(refreshPdpCartButton);
    });
    $form.data('pdpApplyVariantsInCart', function (ids) {
      if (ids && ids.length) {
        variantsInCart = ids.map(String);
      } else {
        var vid = selectedVariantId();
        if (vid && variantsInCart.indexOf(vid) === -1) {
          variantsInCart.push(vid);
        }
      }
      refreshPdpCartButton();
    });

    function updateFromVariant($opt, resetQuantity) {
      var price = parseFloat($opt.data('price'));
      var regular = parseFloat($opt.data('regular'));
      var onSale = $opt.data('sale') === 1 || $opt.data('sale') === '1';
      var stock = parseInt($opt.data('stock'), 10);
      var low = parseInt($opt.data('low'), 10);
      var orderCap = parseInt($opt.data('order-cap'), 10);
      var orderMin = parseInt($opt.data('order-min'), 10) || 1;
      if (!orderCap || orderCap < 0) {
        orderCap = Math.max(0, stock);
      }
      if (orderCap > 0 && orderMin > orderCap) {
        orderMin = orderCap;
      }
      var $qty = $('#qty');
      var $hint = $('#at-product-qty-hint');
      if ($qty.length) {
        if (orderCap > 0) {
          $qty.attr('max', orderCap);
          $qty.attr('min', orderMin);
          if (resetQuantity) {
            $qty.val(orderMin);
          } else {
            var cur = parseInt($qty.val(), 10) || orderMin;
            if (cur > orderCap) {
              $qty.val(orderCap);
            } else if (cur < orderMin) {
              $qty.val(orderMin);
            }
          }
          $qty.attr('data-pdp-min-toast', 'Minimum ' + orderMin + ' units required for this variant.');
        }
      }
      if ($hint.length) {
        $hint.text(orderMin > 1 ? 'Minimum order: ' + orderMin + ' units.' : '');
      }

      $price.text(formatCatalogueMoney(price));
      var variantOnSale = onSale && regular > price && price > 0 && regular > 0;
      if (variantOnSale) {
        $regular.removeClass('hidden').text(formatCatalogueMoney(regular));
      } else {
        $regular.addClass('hidden').text('');
      }
      if ($saveBadge.length) {
        if (variantOnSale) {
          var saveAmt = regular - price;
          var savePct = Math.round((saveAmt / regular) * 100);
          $saveBadge
            .removeClass('hidden')
            .text(
              'You save ' +
                formatCatalogueMoney(saveAmt) +
                ' (' +
                savePct +
                '%)'
            );
        } else {
          $saveBadge.addClass('hidden').text('');
        }
      }

      $stock.removeClass('at-stockline at-stockline--out text-[var(--at-success)]');
      if (stock <= 0) {
        $stock.addClass('at-stockline at-stockline--out').text('Out of stock for this size');
        $add.prop('disabled', true);
        $buy.prop('disabled', true);
      } else if (stock <= low) {
        $stock.addClass('at-stockline').text('Only ' + stock + ' left in stock (demo inventory)');
        $add.prop('disabled', false);
        $buy.prop('disabled', false);
      } else {
        $stock.text('In stock').addClass('font-semibold text-[var(--at-success)]');
        $add.prop('disabled', false);
        $buy.prop('disabled', false);
      }
      $('#at-sticky-price').text($price.text());
      $stickyAdd.prop('disabled', stock <= 0);
      var $ingDd = $('#at-pdp-ingredients-value');
      if ($ingDd.length) {
        var ingText = $opt.attr('data-ingredients');
        if (typeof ingText === 'string' && ingText !== '') {
          $ingDd.text(ingText);
        }
      }
      refreshPdpCartButton();
      refreshPdpAutoOffer($opt);
    }

    function pdpOfferTimedExpired(pdp) {
      if (!pdp) return false;
      var endUnix = parseInt(pdp.countdown_end_unix, 10) || 0;
      return endUnix > 0 && endUnix * 1000 <= Date.now();
    }

    function purgeExpiredPdpMapEntry(map, vid, endUnix) {
      if (!map[vid]) return;
      var pdp = map[vid].pdp;
      if (!pdp) return;
      var eu = parseInt(pdp.countdown_end_unix, 10) || 0;
      if (!endUnix || eu === endUnix || eu * 1000 <= Date.now()) {
        delete map[vid].pdp;
        if (!map[vid].hint) {
          delete map[vid];
        }
      }
    }

    function refreshPdpAutoOffer($opt) {
      var $block = $('#at-pdp-auto-offer');
      if (!$block.length) return;
      var map = {};
      try {
        map = JSON.parse($block.attr('data-pdp-offer-map') || '{}');
      } catch (e) {
        map = {};
      }
      var vid = $opt && $opt.length ? String($opt.val()) : '';
      var entry = vid !== '' ? map[vid] : null;
      if (entry && entry.pdp && pdpOfferTimedExpired(entry.pdp)) {
        purgeExpiredPdpMapEntry(map, vid, parseInt(entry.pdp.countdown_end_unix, 10) || 0);
        $block.attr('data-pdp-offer-map', JSON.stringify(map));
        entry = vid !== '' ? map[vid] : null;
      }
      var pdp = entry && entry.pdp ? entry.pdp : null;
      var hint = entry && entry.hint ? entry.hint : '';
      var $head = $block.find('[data-pdp-offer-headline]');
      var $cond = $block.find('[data-pdp-offer-conditions]');
      var $valid = $block.find('[data-pdp-offer-validity]');
      var $foot = $block.find('[data-pdp-offer-foot]');
      var $hint = $block.find('[data-pdp-offer-hint]');
      var $cdWrap = $block.find('[data-pdp-offer-countdown-wrap]');
      var $cd = $cdWrap.find('[data-at-offer-countdown]');
      if (!pdp && !hint) {
        $block.attr('hidden', 'hidden');
        return;
      }
      $block.removeAttr('hidden');
      if (pdp) {
        $head.text(pdp.headline || '').removeAttr('hidden');
        if (pdp.conditions) {
          $cond.text(pdp.conditions).removeAttr('hidden');
        } else {
          $cond.attr('hidden', 'hidden').text('');
        }
        var endUnix = parseInt(pdp.countdown_end_unix, 10) || 0;
        if (endUnix > 0 && endUnix * 1000 <= Date.now()) {
          purgeExpiredPdpMapEntry(map, vid, endUnix);
          $block.attr('data-pdp-offer-map', JSON.stringify(map));
          refreshPdpAutoOffer($opt);
          return;
        }
        if (endUnix > 0 && $cdWrap.length) {
          $cdWrap.removeClass('hidden').removeAttr('hidden');
          if ($cd.length) {
            $cd.attr('data-countdown-end', String(endUnix)).removeClass('hidden').removeAttr('hidden');
          }
          $valid.attr('hidden', 'hidden').text('');
          if (typeof window.ATOfferCountdownTick === 'function') {
            window.ATOfferCountdownTick();
          }
        } else {
          $cdWrap.addClass('hidden').attr('hidden', 'hidden');
          if ($cd.length) {
            $cd.attr('data-countdown-end', '0').addClass('hidden').attr('hidden', 'hidden');
          }
          if (pdp.validity) {
            $valid.text(pdp.validity).removeAttr('hidden');
          } else {
            $valid.attr('hidden', 'hidden').text('');
          }
        }
        $foot.text(pdp.foot || '').removeAttr('hidden');
      } else {
        $head.attr('hidden', 'hidden').text('');
        $cond.attr('hidden', 'hidden').text('');
        $cdWrap.addClass('hidden').attr('hidden', 'hidden');
        if ($cd.length) {
          $cd.attr('data-countdown-end', '0');
        }
        $valid.attr('hidden', 'hidden').text('');
        $foot.attr('hidden', 'hidden').text('');
      }
      if (hint) {
        $hint.text(hint).removeAttr('hidden');
      } else {
        $hint.attr('hidden', 'hidden').text('');
      }
    }

    $form.find('input[name=variant_id]').on('change', function () {
      updateFromVariant($(this), true);
      fetchVariantsInCart(refreshPdpCartButton);
    });
    var $checked = $form.find('input[name=variant_id]:checked');
    if (!$checked.length) {
      $checked = $form.find('input[name=variant_id]').first();
    }
    if ($checked.length) updateFromVariant($checked);
    else refreshPdpCartButton();

    document.addEventListener('at:offer-countdown-expired', function (ev) {
      var detail = (ev && ev.detail) || {};
      if (detail.context !== 'pdp') {
        return;
      }
      var $block = $('#at-pdp-auto-offer');
      if (!$block.length) {
        return;
      }
      var map = {};
      try {
        map = JSON.parse($block.attr('data-pdp-offer-map') || '{}');
      } catch (e) {
        map = {};
      }
      Object.keys(map).forEach(function (vid) {
        purgeExpiredPdpMapEntry(map, vid, detail.endUnix || 0);
      });
      $block.attr('data-pdp-offer-map', JSON.stringify(map));
      var $sel = $form.find('input[name=variant_id]:checked');
      if ($sel.length) {
        refreshPdpAutoOffer($sel);
      }
    });

    window.addEventListener('pageshow', function (ev) {
      if (!ev.persisted) return;
      fetchVariantsInCart(refreshPdpCartButton);
    });
  }

  function toast(msg, type) {
    var ui = (window.VeggieTokri && window.VeggieTokri.toast) ? window.VeggieTokri : window.ApniTokri;
    if (ui && ui.toast) {
      ui.toast(msg, type);
    }
  }

  function initProductShare() {
    var $root = $('[data-at-product-share]');
    if (!$root.length) return;
    var $data = $('#at-product-share-data');
    var config = {};
  try {
      config = JSON.parse($data.text() || '{}');
    } catch (e) {
      config = {};
    }
    var hasNativeShare = typeof navigator !== 'undefined' && typeof navigator.share === 'function';
    var $menu = $root.find('[data-at-product-share-menu]');
    var $trigger = $root.find('[data-at-product-share-trigger]');

    function toastUi(msg, type) {
      var ui = window.VeggieTokri || window.ApniTokri;
      if (ui && typeof ui.toast === 'function') {
        ui.toast(msg, type || 'success');
      }
    }

    function openMenu() {
      $menu.removeClass('hidden').prop('hidden', false);
      $trigger.attr('aria-expanded', 'true');
    }

    function closeMenu() {
      $menu.addClass('hidden').prop('hidden', true);
      $trigger.attr('aria-expanded', 'false');
    }

    function copyLink() {
      var url = String(config.url || '').trim();
      if (!url) return;
      function onCopied() {
        toastUi('Link copied to clipboard');
        closeMenu();
      }
      if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
        navigator.clipboard.writeText(url).then(onCopied).catch(function () {
          fallbackCopy(url, onCopied);
        });
      } else {
        fallbackCopy(url, onCopied);
      }
    }

    function fallbackCopy(text, done) {
      var $ta = $('<textarea readonly></textarea>').val(text).css({ position: 'fixed', left: '-9999px' });
      $('body').append($ta);
      $ta[0].select();
      try {
        document.execCommand('copy');
        if (typeof done === 'function') done();
      } catch (err) {
        toastUi('Could not copy link', 'error');
      }
      $ta.remove();
    }

    $trigger.on('click', function () {
      var menuOpen = $trigger.attr('aria-expanded') === 'true';
      if (hasNativeShare && !menuOpen) {
        navigator.share({
          title: config.title || document.title,
          text: config.text || '',
          url: config.url || window.location.href
        }).catch(function (err) {
          if (err && err.name === 'AbortError') return;
          openMenu();
        });
        return;
      }
      if (menuOpen) {
        closeMenu();
      } else {
        openMenu();
      }
    });

    $root.on('click', '[data-at-share-copy]', function (e) {
      e.preventDefault();
      copyLink();
    });

    $(document).on('click', function (e) {
      if (!$root.is(e.target) && !$root.has(e.target).length) {
        closeMenu();
      }
    });

    $(document).on('keydown', function (e) {
      if (e.key === 'Escape') closeMenu();
    });
  }

  $(function () {
    initGallery();
    initProductShare();
    initVariantPicker();
    initHomeVariantCards();

    $('.js-demo-add-cart').on('click', function (e) {
      if ($(this).prop('disabled')) return;
      e.preventDefault();
      var $btn = $(this);
      var pdpUrl = $btn.data('pdp-url');
      if (pdpUrl && !$btn.data('variant-id')) {
        window.location.href = pdpUrl;
        return;
      }
      var slug = $btn.data('product');
      var variantId = $btn.data('variant-id');
      var qty = 1;
      if (!slug || !variantId) {
        toast('Select a variant first.', 'error');
        return;
      }
      var cartApi = window.VeggieTokriCart || window.ApniTokriCart;
      if (cartApi) {
        cartApi.add(slug, variantId, qty, function (err, res) {
          if (err) {
            toast(err.message, 'error');
          } else {
            toast(res.message || 'Added to cart');
            if ($btn.hasClass('at-product-card__add')) {
              var original = $btn.html();
              $btn.addClass('is-done').text('Added ✓');
              setTimeout(function () { $btn.removeClass('is-done').html(original); }, 1600);
            }
          }
        });
      }
    });

    $('#at-add-cart').on('click', function (e) {
      if ($(this).prop('disabled')) return;
      e.preventDefault();
      var $form = $('[data-at-product-form]');
      if (!$form.length) return;

      if ($(this).attr('data-pdp-cart-mode') === 'go') {
        var goUrl = String($form.data('cart-url') || '');
        if (goUrl) {
          window.location.href = goUrl;
        }
        return;
      }

      var slug = $form.data('product-slug');
      var $variant = $form.find('input[name=variant_id]:checked');
      if (!$variant.length) {
        $variant = $form.find('input[name=variant_id]').first();
      }
      var variantId = $variant.val();
      var qty = parseInt($('#qty').val(), 10) || 1;
      if (!slug || !variantId) {
        toast('Select a variant first.', 'error');
        return;
      }
      var cartApi = window.VeggieTokriCart || window.ApniTokriCart;
      if (!cartApi) return;
      cartApi.add(slug, variantId, qty, function (err, res) {
        if (err) {
          toast(err.message, 'error');
        } else {
          toast(res.message || 'Added to cart');
          var apply = $form.data('pdpApplyVariantsInCart');
          if (typeof apply === 'function') {
            if (res && res.data && res.data.variants_in_cart) {
              apply(res.data.variants_in_cart);
            } else {
              apply(null);
              var refresh = $form.data('pdpRefreshCartButton');
              if (typeof refresh === 'function') refresh();
            }
          }
        }
      });
    });
    $('#at-buy-now').on('click', function (e) {
      if ($(this).prop('disabled')) return;
      e.preventDefault();
      var $form = $('[data-at-product-form]');
      var slug = $form.data('product-slug');
      var $variant = $form.find('input[name=variant_id]:checked');
      if (!$variant.length) $variant = $form.find('input[name=variant_id]').first();
      if (!(window.VeggieTokriCart || window.ApniTokriCart) || !slug) {
        toast('Demo: checkout flow.');
        return;
      }
      (window.VeggieTokriCart || window.ApniTokriCart).add(slug, $variant.val(), parseInt($('#qty').val(), 10) || 1, function (err) {
        if (!err) window.location.href = $form.data('checkout-url');
        else toast(err.message, 'error');
      });
    });
  });
})(jQuery);
