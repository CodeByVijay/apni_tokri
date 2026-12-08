(function () {
  'use strict';

  var source = document.getElementById('at-ai-config');
  if (!source) return;

  var config = JSON.parse(source.textContent);
  var panels = Array.from(document.querySelectorAll('[data-ai-panel]'));
  var dock = document.querySelector('[data-ai-dock]');
  var launcher = document.querySelector('[data-ai-launch]');
  var floating = document.querySelector('[data-ai-panel="floating"]');
  var contact = document.querySelector('[data-ai-panel="contact"]');
  var compact = window.matchMedia('(max-width: 599px), (max-height: 479px) and (max-width: 1023px)');
  var touchTablet = window.matchMedia('(pointer: coarse) and (max-width: 1024px)');
  var csrf = document.querySelector('meta[name="csrf-token"]').content;
  var viewport = window.visualViewport;
  var modal = null;
  var scrollY = 0;
  var hiddenSiblings = [];
  var busy = false;
  var frame = 0;
  var obstacles = document.querySelectorAll('.at-bottom-nav, #at-sticky-buy, [data-at-cart-sticky], .at-checkout-sticky-pay, #at-consent, [data-ai-chat-avoid]');

  function el(tag, className, value) {
    var item = document.createElement(tag);
    if (className) item.className = className;
    if (value) item.textContent = value;
    return item;
  }

  function safeUrl(value, contactLink) {
    if (typeof value !== 'string' || value === '') return '';
    try {
      var url = new URL(value, window.location.href);
      if (url.origin === window.location.origin && /^https?:$/.test(url.protocol)) return url.href;
      if (contactLink && (url.protocol === 'tel:' || (url.origin === 'https://wa.me' && /^\/\d+$/.test(url.pathname)))) {
        return url.href;
      }
    } catch (e) {}
    return '';
  }

  var iconTemplate = document.getElementById('at-ai-icons');
  var reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
  var moneyFormat = new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR' });
  var timeFormat = new Intl.DateTimeFormat(undefined, { hour: 'numeric', minute: '2-digit' });

  function icon(name, className) {
    var source = iconTemplate && iconTemplate.content.querySelector('[data-ai-icon="' + name + '"] svg');
    var copy = source ? source.cloneNode(true) : el('span');
    if (className) copy.setAttribute('class', className);
    return copy;
  }

  function nearBottom(scroll) {
    return scroll.scrollHeight - scroll.clientHeight - scroll.scrollTop < 56;
  }

  function refreshJump(panel) {
    var scroll = panel.querySelector('[data-ai-scroll]');
    panel.querySelector('[data-ai-jump]').hidden = !panel.querySelector('[data-ai-welcome]').hidden || nearBottom(scroll);
  }

  function scrollToEnd(panel, smooth) {
    if (!panel.getClientRects().length) return;
    var scroll = panel.querySelector('[data-ai-scroll]');
    scroll.scrollTo({ top: scroll.scrollHeight, behavior: smooth && !reduceMotion.matches ? 'smooth' : 'instant' });
    refreshJump(panel);
  }

  function updateThread(panel, update, force) {
    var scroll = panel.querySelector('[data-ai-scroll]');
    var position = scroll.scrollTop;
    var follow = force || nearBottom(scroll);
    update();
    if (follow) scrollToEnd(panel, false);
    else {
      scroll.scrollTop = position;
      refreshJump(panel);
    }
  }

  function money(amount) {
    return moneyFormat.format(amount);
  }

  function button(label, className, glyph) {
    var control = el('button', className || 'at-ai-button');
    control.type = 'button';
    if (glyph) control.appendChild(icon(glyph));
    control.appendChild(document.createTextNode(label));
    return control;
  }

  function messageInline(parent, text) {
    var tokens = /\*\*([^*\n]+)\*\*|`([^`\n]+)`|\[([^\]\n]+)\]\(([^\s)]+)\)/g;
    var start = 0;
    var match;
    while ((match = tokens.exec(text))) {
      parent.appendChild(document.createTextNode(text.slice(start, match.index)));
      if (match[1]) parent.appendChild(el('strong', '', match[1]));
      else if (match[2]) parent.appendChild(el('code', '', match[2]));
      else {
        var url = safeUrl(match[4], true);
        if (url) {
          var link = el('a', '', match[3]);
          link.href = url;
          parent.appendChild(link);
        } else parent.appendChild(document.createTextNode(match[3]));
      }
      start = tokens.lastIndex;
    }
    parent.appendChild(document.createTextNode(text.slice(start)));
  }

  function cells(line) {
    return line.trim().replace(/^\||\|$/g, '').split('|').map(function (text) { return text.trim(); });
  }

  function richMessage(text) {
    var output = el('div', 'at-ai-rich');
    var lines = String(text || '').replace(/\r/g, '').split('\n');
    var index = 0;
    while (index < lines.length) {
      var line = lines[index].trim();
      if (!line) {
        index++;
        continue;
      }
      var heading = /^(#{1,6})\s+(.+)$/.exec(line);
      var listItem = /^(?:(\d+)[.)]|[-*•])\s+(.+)$/.exec(line);
      var next = lines[index + 1] || '';
      if (line.includes('|') && next.includes('|') && cells(next).every(function (value) { return /^:?-{3,}:?$/.test(value); })) {
        var columns = cells(line);
        var table = el('table');
        var header = table.createTHead().insertRow();
        columns.forEach(function (column) {
          var cell = el('th');
          cell.scope = 'col';
          messageInline(cell, column);
          header.appendChild(cell);
        });
        var body = table.createTBody();
        index += 2;
        while (index < lines.length && lines[index].includes('|')) {
          var row = body.insertRow();
          var values = cells(lines[index++]);
          columns.forEach(function (column, col) { messageInline(row.insertCell(), values[col] || ''); });
        }
        output.appendChild(table);
        continue;
      }
      if (listItem) {
        var ordered = Boolean(listItem[1]);
        var list = el(ordered ? 'ol' : 'ul');
        if (ordered) list.start = Number(listItem[1]);
        do {
          var item = el('li');
          messageInline(item, listItem[2]);
          list.appendChild(item);
          index++;
          listItem = /^(?:(\d+)[.)]|[-*•])\s+(.+)$/.exec((lines[index] || '').trim());
        } while (listItem && Boolean(listItem[1]) === ordered);
        output.appendChild(list);
        continue;
      }
      var block = el(heading ? (heading[1].length === 1 ? 'h4' : 'h5') : 'p');
      messageInline(block, heading ? heading[2] : line);
      output.appendChild(block);
      index++;
    }
    return output;
  }

  function cardHeading(text, glyph) {
    var heading = el('div', 'at-ai-shopping-head');
    var mark = el('span', 'at-ai-reply-mark');
    mark.appendChild(icon(glyph));
    heading.append(mark, el('h3', '', text));
    return heading;
  }

  function setFeedback(element, text, state) {
    element.textContent = text;
    element.classList.toggle('is-error', state === 'error');
    element.classList.toggle('is-success', state === 'success');
  }

  function nonce() {
    var bytes = new Uint8Array(16);
    window.crypto.getRandomValues(bytes);
    return Array.from(bytes, function (byte) { return byte.toString(16).padStart(2, '0'); }).join('');
  }

  function request(endpoint, values) {
    var data = new URLSearchParams(values);
    data.set('_csrf_token', csrf);
    data.set('scope', config.scope);
    return fetch(endpoint, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
      body: data
    }).then(function (response) {
      return response.json().catch(function () {
        throw new Error(config.fallback);
      }).then(function (result) {
        if (!result.success) {
          var error = new Error(result.error && result.error.message || config.fallback);
          error.retry = response.status >= 500;
          error.status = response.status;
          error.code = result.error && result.error.code;
          if (error.code === 'chat_scope') {
            reset();
            window.location.reload();
          }
          throw error;
        }
        return result.data;
      });
    });
  }

  var shoppingBusy = false;
  var refreshCartPage = false;
  var resumed = null;

  function chatRequest(values) {
    return request(config.endpoint, values).catch(function (error) {
      if (error.status === 403) {
        reset();
        window.location.reload();
      }
      throw error;
    });
  }

  function updateCart(cart) {
    document.querySelectorAll('[data-at-cart-count]').forEach(function (badge) {
      badge.textContent = cart.count;
      badge.classList.toggle('hidden', cart.count === 0);
    });
  }

  function perform(values, control, feedback, onSuccess) {
    if (shoppingBusy) return;
    shoppingBusy = true;
    control.disabled = true;
    control.setAttribute('aria-busy', 'true');
    setFeedback(feedback, values.action === 'add' ? 'Adding to cart…' : 'Updating cart…');
    values.nonce = nonce();
    return request(config.shopEndpoint, values).then(function (result) {
      updateCart(result.cart);
      if (result.done.length && [config.cartUrl, config.checkoutUrl].includes(window.location.pathname)) refreshCartPage = true;
      (result.analytics || []).forEach(function (payload) {
        document.dispatchEvent(new CustomEvent('at:meta:event', { detail: { name: 'AddToCart', params: payload } }));
      });
      var copy = [result.done.length ? (values.action === 'add' ? 'Added to cart.' : 'Cart updated.') : '', result.errors.join(' ')].filter(Boolean).join(' ');
      setFeedback(feedback, copy, result.errors.length ? 'error' : 'success');
      if (onSuccess) onSuccess(result);
    }).catch(function (error) {
      setFeedback(feedback, error.message || 'Check your cart before trying again.', 'error');
    }).finally(function () {
      shoppingBusy = false;
      control.removeAttribute('aria-busy');
      control.disabled = false;
    });
  }

  function productCard(product) {
    var card = el('article', 'at-ai-product');
    var photoFrame = el('div', 'at-ai-product-photo');
    var image = el('img');
    var photo = safeUrl(product.image, false);
    if (photo) {
      image.src = photo;
      image.alt = product.name;
      image.loading = 'lazy';
      image.decoding = 'async';
      image.addEventListener('error', function () { image.replaceWith(icon('basket')); });
      photoFrame.appendChild(image);
    } else photoFrame.appendChild(icon('basket'));
    card.appendChild(photoFrame);

    var details = el('div');
    details.appendChild(el('h4', '', product.name));
    if (product.description) {
      var description = el('p', 'at-ai-description', product.description);
      description.title = product.description;
      details.appendChild(description);
    }
    var price = el('p', 'at-ai-price');
    var priceValue = el('strong', 'at-ai-product-price');
    var stock = el('span', 'at-ai-stock');
    price.append(priceValue, stock);
    details.appendChild(price);
    card.appendChild(details);

    var packRow = el('div', 'at-ai-pack-row');
    var packText = el('span', 'at-ai-pack');
    var select = el('select');
    select.setAttribute('aria-label', 'Pack size for ' + product.name);
    product.packs.forEach(function (pack, index) {
      var option = el('option', '', pack.label + (pack.available ? '' : ' · Unavailable'));
      option.value = String(index);
      select.appendChild(option);
    });
    var view = el('a', 'at-ai-product-view', 'View product');
    view.appendChild(icon('chevron-right'));
    if (product.packs.length > 1) {
      var picker = el('div', 'at-ai-pack-select');
      packText.setAttribute('aria-hidden', 'true');
      picker.append(packText, icon('chevron-down'), select);
      packRow.classList.add('is-multi');
      packRow.append(picker, view);
      card.appendChild(packRow);
    } else {
      packRow.append(packText, view);
      details.appendChild(packRow);
    }

    var qty = el('input', 'at-ai-qty');
    qty.type = 'number';
    qty.inputMode = 'numeric';
    qty.setAttribute('aria-label', 'Quantity for ' + product.name);
    var decrement = button('', 'at-ai-step', 'minus');
    var increment = button('', 'at-ai-step', 'plus');
    decrement.setAttribute('aria-label', 'Decrease quantity for ' + product.name);
    increment.setAttribute('aria-label', 'Increase quantity for ' + product.name);
    var quantity = el('div', 'at-ai-quantity');
    quantity.append(decrement, qty, increment);
    var add = button('Add to cart', 'at-ai-button is-primary', 'plus');
    var controls = el('div', 'at-ai-product-actions');
    if (config.cartActions) {
      controls.append(quantity, add);
      card.appendChild(controls);
    }
    var feedback = el('p', 'at-ai-cart-feedback at-ai-product-feedback');
    feedback.setAttribute('role', 'status');
    card.appendChild(feedback);

    function selection() {
      var pack = product.packs[Number(select.value)];
      if (!pack.available || !qty.checkValidity() || qty.value === '') return null;
      return { slug: product.slug, variant: pack.variant, qty: Number(qty.value), price: pack.price };
    }

    function updateStepper() {
      var value = Number(qty.value);
      decrement.disabled = qty.disabled || value <= Number(qty.min);
      increment.disabled = qty.disabled || value >= Number(qty.max);
    }

    function updatePack(suggested) {
      var pack = product.packs[Number(select.value)];
      priceValue.textContent = money(pack.price);
      stock.textContent = pack.available ? 'Available' : 'Unavailable';
      stock.classList.toggle('is-unavailable', !pack.available);
      packText.textContent = pack.label;
      var url = safeUrl(product.url + '?variant_id=' + encodeURIComponent(pack.variant), false);
      if (url) view.href = url;
      else view.hidden = true;
      qty.min = String(pack.minimum);
      qty.max = String(pack.maximum);
      qty.value = String(Math.min(pack.maximum, Math.max(pack.minimum, suggested || pack.minimum)));
      qty.disabled = !pack.available;
      add.disabled = !pack.available;
      updateStepper();
    }

    select.addEventListener('change', function () {
      setFeedback(feedback, '');
      updatePack();
    });
    qty.addEventListener('input', updateStepper);
    decrement.addEventListener('click', function () {
      qty.stepDown();
      updateStepper();
    });
    increment.addEventListener('click', function () {
      qty.stepUp();
      updateStepper();
    });
    add.addEventListener('click', function () {
      var item = selection();
      if (!item) {
        setFeedback(feedback, 'Choose an available pack and valid quantity.', 'error');
        return;
      }
      perform({ action: 'add', items: JSON.stringify([item]) }, add, feedback);
    });
    updatePack(product.suggested);
    return { element: card, selection: selection };
  }

  function recommendations(message) {
    var area = el('section', 'at-ai-products-area');
    var heading = el('div', 'at-ai-products-head');
    heading.append(
      el('h3', '', message.bundle ? 'Your shopping list' : 'From the shop'),
      el('span', 'at-ai-products-count', message.products.length + (message.products.length === 1 ? ' product' : ' products'))
    );
    area.appendChild(heading);
    var list = el('div', 'at-ai-products');
    var cards = message.products.map(productCard);
    cards.forEach(function (card, index) {
      card.element.hidden = index > 1;
      list.appendChild(card.element);
    });
    area.appendChild(list);
    var controls = el('div', 'at-ai-products-actions');
    var addAll = config.cartActions && message.bundle && cards.length > 1
      ? button('Add all to cart', 'at-ai-button is-primary', 'basket') : null;
    if (cards.length > 2) {
      var revealLabel = 'Show ' + (cards.length - 2) + ' more';
      var reveal = button(revealLabel);
      reveal.setAttribute('aria-expanded', 'false');
      reveal.addEventListener('click', function () {
        var expanded = reveal.getAttribute('aria-expanded') !== 'true';
        reveal.setAttribute('aria-expanded', String(expanded));
        reveal.textContent = expanded ? 'Show fewer' : revealLabel;
        cards.slice(2).forEach(function (card) { card.element.hidden = !expanded; });
        if (addAll) addAll.hidden = !expanded;
      });
      controls.appendChild(reveal);
    }
    if (addAll) {
      var feedback = el('p', 'at-ai-cart-feedback');
      feedback.setAttribute('role', 'status');
      addAll.hidden = cards.length > 2;
      controls.append(addAll, feedback);
      addAll.addEventListener('click', function () {
        var selection = cards.map(function (card) { return card.selection(); });
        if (selection.some(function (item) { return item === null; })) {
          setFeedback(feedback, 'Choose an available pack and quantity for each product.', 'error');
          return;
        }
        perform({ action: 'add', items: JSON.stringify(selection) }, addAll, feedback);
      });
    }
    if (controls.childElementCount) area.appendChild(controls);
    return area;
  }

  var shopPanels = {
    cart: { title: 'Your cart', icon: 'cart', loading: 'Loading your cart…', button: 'View cart' },
    delivery: { title: 'Delivery estimate', icon: 'truck', loading: 'Checking delivery…', button: 'Check delivery' },
    offers: { title: 'Eligible offers', icon: 'tag', loading: 'Checking offers…', button: 'View offers' }
  };

  function showShopping(area, kind, panel) {
    var view = shopPanels[kind];
    area.textContent = '';
    area.appendChild(cardHeading(view.title, view.icon));
    var status = el('p', 'at-ai-cart-feedback');
    status.setAttribute('role', 'status');
    var content = el('div');
    var retry = button('Retry', 'at-ai-button at-ai-retry', 'refresh');
    retry.hidden = true;
    area.append(status, content, retry);

    function load(pin) {
      area.setAttribute('aria-busy', 'true');
      retry.hidden = true;
      setFeedback(status, view.loading);
      content.textContent = '';
      var skeleton = el('div', 'at-ai-skeleton');
      skeleton.setAttribute('aria-hidden', 'true');
      skeleton.append(el('i'), el('i'));
      content.appendChild(skeleton);

      return request(config.shopEndpoint, { action: kind, pincode: pin || '' }).then(function (data) {
        updateThread(panel, function () {
          setFeedback(status, '');
          content.textContent = '';
          if (kind === 'cart') renderCart(content, data, status);
          if (kind === 'delivery') renderDelivery(content, data);
          if (kind === 'offers') renderOffers(content, data.offers);
        });
      }).catch(function (error) {
        updateThread(panel, function () {
          content.textContent = '';
          setFeedback(status, error.message, 'error');
          retry.hidden = false;
        });
      }).finally(function () {
        area.removeAttribute('aria-busy');
      });
    }

    var pin;
    if (kind === 'delivery') {
      var form = el('form', 'at-ai-inline at-ai-shopping-form');
      pin = el('input');
      pin.type = 'text';
      pin.inputMode = 'numeric';
      pin.maxLength = 6;
      pin.pattern = '[1-9][0-9]{5}';
      pin.required = true;
      pin.setAttribute('aria-label', 'Delivery pincode');
      pin.placeholder = '6-digit pincode';
      var check = button('Check coverage');
      check.type = 'submit';
      form.append(pin, check);
      form.addEventListener('submit', function (event) {
        event.preventDefault();
        if (area.hasAttribute('aria-busy')) return;
        check.disabled = true;
        load(pin.value).finally(function () { check.disabled = false; });
      });
      area.insertBefore(form, status);
    }
    retry.addEventListener('click', function () { load(pin ? pin.value : ''); });
    return load('');
  }

  function renderDelivery(content, data) {
    content.appendChild(el('p', '', data.coverage));
    if (data.fee !== null) {
      var fee = el('div', 'at-ai-total');
      fee.append(el('span', '', 'Delivery fee'), el('strong', '', money(data.fee)));
      content.appendChild(fee);
    } else content.appendChild(el('p', 'at-ai-cart-note', 'Your address and cart determine the delivery fee.'));
    if (data.slots.length) {
      var slots = el('ul', 'at-ai-detail-list');
      data.slots.forEach(function (slot) {
        if (!slot.label) return;
        var entry = el('li');
        entry.append(el('strong', '', slot.label), el('span', '', slot.date));
        slots.appendChild(entry);
      });
      content.appendChild(slots);
    }
    content.appendChild(el('p', 'at-ai-cart-note', data.slot_note));
    content.appendChild(shopLink('Open checkout', config.checkoutUrl));
  }

  function renderOffers(content, offers) {
    if (!offers.length) content.appendChild(el('p', 'at-ai-shop-empty', 'No eligible offers for your current cart.'));
    else {
      var list = el('ul', 'at-ai-detail-list');
      offers.forEach(function (offer) {
        var item = el('li');
        item.append(el('strong', '', offer.label + ' · Save ' + money(offer.saving)), el('span', '', offer.detail));
        if (offer.code) item.appendChild(el('code', 'at-ai-offer-code', offer.code));
        list.appendChild(item);
      });
      content.appendChild(list);
    }
    content.appendChild(shopLink('View cart', config.cartUrl));
  }

  function shopLink(label, url) {
    var link = el('a', 'at-ai-link-button', label);
    var destination = safeUrl(url, false);
    if (destination) link.href = destination;
    else link.hidden = true;
    return link;
  }

  function renderCart(content, cart, feedback) {
    content.textContent = '';
    if (!cart.lines.length) {
      content.appendChild(el('p', 'at-ai-shop-empty', 'Your cart is empty.'));
      return;
    }
    cart.lines.forEach(function (line) {
      var row = el('div', 'at-ai-cart-line');
      row.append(el('p', 'at-ai-cart-name', line.name),
        el('p', 'at-ai-cart-note', line.label + ' · ' + money(line.unit_price) + ' each'));
      var actions = el('div', 'at-ai-inline');
      var qty = el('input', 'at-ai-qty');
      qty.type = 'number';
      qty.inputMode = 'numeric';
      qty.min = '1';
      qty.max = '99';
      qty.value = String(line.qty);
      qty.setAttribute('aria-label', 'Cart quantity for ' + line.name);
      var update = button('Update');
      var remove = button('Remove');
      actions.append(qty, update, remove);
      row.appendChild(actions);
      content.appendChild(row);
      function change(value, control) {
        perform({ action: 'change', line: line.line_key, qty: value, before: line.qty }, control, feedback, function (result) {
          renderCart(content, result.cart, feedback);
        });
      }
      update.addEventListener('click', function () {
        if (!qty.checkValidity() || !qty.value) {
          setFeedback(feedback, 'Enter a valid quantity.', 'error');
          return;
        }
        change(qty.value, update);
      });
      remove.addEventListener('click', function () { change(0, remove); });
    });
    var total = el('div', 'at-ai-total');
    total.append(el('span', '', cart.quoted ? 'Cart total' : 'Items payable'), el('strong', '', money(cart.total)));
    content.appendChild(total);
    var links = el('div', 'at-ai-inline');
    links.append(shopLink('View cart page', config.cartUrl), shopLink('Proceed to checkout', config.checkoutUrl));
    content.appendChild(links);
  }

  function confirmCart(message) {
    var area = el('section', 'at-ai-shopping');
    area.appendChild(cardHeading('Review cart changes', 'receipt'));
    var list = el('ul', 'at-ai-detail-list');
    message.confirmation.review.forEach(function (item) {
      var entry = el('li');
      entry.append(el('strong', '', item.label), el('span', '', item.change));
      list.appendChild(entry);
    });
    area.appendChild(list);
    var controls = el('div', 'at-ai-inline');
    var accept = button('Confirm cart changes', 'at-ai-button is-primary', 'check');
    var cancel = button('Cancel');
    var view = shopLink('View cart', config.cartUrl);
    view.hidden = true;
    var notice = el('p', 'at-ai-cart-feedback');
    notice.setAttribute('role', 'status');
    controls.append(accept, cancel, view);
    area.append(controls, notice);
    var used = false;
    accept.addEventListener('click', function () {
      if (used || shoppingBusy) return;
      used = true;
      cancel.disabled = true;
      perform({ action: 'confirm', token: message.confirmation.token }, accept, notice).finally(function () {
        accept.hidden = cancel.hidden = true;
        view.hidden = !view.href;
      });
    });
    cancel.addEventListener('click', function () {
      if (used) return;
      used = true;
      accept.disabled = cancel.disabled = true;
      request(config.shopEndpoint, { action: 'cancel', token: message.confirmation.token }).then(function () {
        accept.hidden = cancel.hidden = true;
        setFeedback(notice, 'Cart changes cancelled.');
      }).catch(function (error) {
        used = false;
        accept.disabled = cancel.disabled = false;
        setFeedback(notice, error.message, 'error');
      });
    });
    return area;
  }

  function replyType(message) {
    var text = message.answer || '';
    if (message.notice === 'cooldown') return { title: 'Chat paused', icon: 'clock', organized: true };
    if (message.notice === 'support') return { title: 'Veggie Tokri Support', icon: 'help', organized: true };
    if (message.notice === 'moderation') {
      return { title: 'Assistant update', icon: 'alert-circle', organized: true };
    }
    if (message.panel && shopPanels[message.panel]) return { title: shopPanels[message.panel].title, icon: shopPanels[message.panel].icon };
    var types = {
      meal_plan: { title: 'Meal plan', icon: 'calendar', organized: true },
      budget: { title: 'Budget picks', icon: 'wallet', organized: true },
      nutrition: { title: 'Food guidance', icon: 'heart', organized: true },
      recipe: { title: 'Kitchen ideas', icon: 'leaf', organized: true },
      ingredients: { title: 'Ingredients', icon: 'leaf', organized: true },
      compare: { title: 'Product comparison', icon: 'basket', organized: true }
    };
    if (message.intent) return types[message.intent] || { title: 'Veggie Tokri', icon: 'leaf' };
    if (/seven-day|day plan|meal plan|भोजन प्लान|भोजन योजना|एक दिन का|ek din ka/i.test(text)) {
      return { title: 'Meal plan', icon: 'calendar', organized: true };
    }
    if (/suggested packs|delivery alag|सुझाए गए पैक/i.test(text)) return { title: 'Budget picks', icon: 'wallet', organized: true };
    if (/cross-contact|protein source|a qualified clinician|फाइबर|प्रोटीन|dietitian/i.test(text)) {
      return { title: 'Food guidance', icon: 'heart', organized: true };
    }
    if (/sabzi|stir|tender|roti|सब्ज़ी|रेसिपी/i.test(text) && /cook|paka|recipe|serve|stir|भून|पका/i.test(text)) {
      return { title: 'Kitchen ideas', icon: 'leaf', organized: true };
    }
    return { title: 'Veggie Tokri', icon: 'leaf' };
  }

  function setTimestamp(article, seconds) {
    var time = article.querySelector('time');
    var date = new Date(seconds * 1000);
    time.textContent = timeFormat.format(date);
    time.dateTime = date.toISOString();
  }

  function append(panel, message, customer, historic, group, onRetry) {
    var turn = el('article', 'at-ai-turn' + (customer ? ' is-customer' : ''));
    var actionArea = null;
    if (customer) {
      turn.append(el('span', 'sr-only', 'You'), el('p', 'at-ai-bubble', message.answer));
      turn.appendChild(el('time', 'at-ai-time'));
      setTimestamp(turn, message.asked_at);
    } else {
      var type = replyType(message);
      if (message.at) turn.dataset.repliedAt = new Date(message.at * 1000).toISOString();
      if (message.notice === 'cooldown' || message.notice === 'moderation') turn.classList.add('is-error');
      if (message.answer) {
        var head = el('div', 'at-ai-reply-head');
        var mark = el('span', 'at-ai-reply-mark');
        mark.appendChild(icon(type.icon));
        head.append(mark, el('span', '', type.title));
        var body = el('div', 'at-ai-reply-body at-ai-bubble' + (type.organized ? ' is-organized' : ''));
        body.appendChild(richMessage(message.answer));
        turn.append(head, body);
      }
      if (message.products && message.products.length) turn.appendChild(recommendations(message));
      if (message.confirmation) turn.appendChild(confirmCart(message));
      else if (message.panel && shopPanels[message.panel]) {
        actionArea = el('section', 'at-ai-shopping');
        turn.appendChild(actionArea);
      }
      if (message.links && message.links.length) {
        var links = el('div', 'at-ai-links');
        message.links.forEach(function (link) {
          var url = safeUrl(link.url, true);
          if (!url) return;
          var anchor = el('a', 'at-ai-link-button', link.label);
          anchor.href = url;
          links.appendChild(anchor);
        });
        if (links.childElementCount) turn.appendChild(links);
      }
      if (message.retry && onRetry) {
        var retry = button('Retry', 'at-ai-button at-ai-retry', 'refresh');
        retry.addEventListener('click', onRetry);
        turn.appendChild(retry);
      }
    }
    (group || panel.querySelector('[data-ai-messages]')).appendChild(turn);
    if (!actionArea) return;
    if (!historic && (panel === modal || (panel === floating ? !panel.hidden : !floating || floating.hidden))) {
      return showShopping(actionArea, message.panel, panel);
    }
    var openAction = button(shopPanels[message.panel].button, 'at-ai-button', shopPanels[message.panel].icon);
    openAction.addEventListener('click', function () { showShopping(actionArea, message.panel, panel); });
    actionArea.appendChild(openAction);
  }

  function quickIcon(question) {
    if (/deliver|pincode|डिलीवरी/i.test(question)) return 'truck';
    if (/budget|under|₹|बजट/i.test(question)) return 'wallet';
    if (/healthy|protein|nutrition|पौष्टिक/i.test(question)) return 'leaf';
    if (/quick|minute|dinner|जल्दी/i.test(question)) return 'clock';
    if (/ready|mix|pack/i.test(question)) return 'box';
    if (/support|help|सहायता/i.test(question)) return 'help';
    return 'basket';
  }

  function supported(question) {
    if (/^\s*my orders\b|order details|order history|track (?:my )?order|ticket (?:details|status)|book (?:a )?(?:delivery )?slot/i.test(question)) return false;
    if (!config.cartActions && /\bcart\b|eligible offers/i.test(question)) return false;
    if (!config.nutrition && /healthy|nutrition|protein|calorie|पौष्टिक/i.test(question)) return false;
    if (!config.kitchen && /meal|recipe|dinner|lunch|banayein|बनाएं/i.test(question)) return false;
    return config.shopping || !/ready.to.cook|\bbudget\b|find vegetables|recommend products/i.test(question);
  }

  function quickStarts(panel, questions, welcome, quick) {
    quick = quick || panel.querySelector('[data-ai-quick]');
    quick.textContent = '';
    questions = questions.filter(supported);
    quick.hidden = questions.length === 0;
    quick.classList.toggle('is-welcome', Boolean(welcome));
    if (questions.length) quick.appendChild(el('p', 'at-ai-quick-title', welcome ? 'Try asking' : 'Continue the conversation'));
    questions.forEach(function (question) {
      var control = button(question, 'at-ai-quick-button');
      if (welcome) {
        var mark = el('span', 'at-ai-quick-icon');
        mark.appendChild(icon(quickIcon(question)));
        control.prepend(mark);
        var next = el('span', 'at-ai-quick-end');
        next.appendChild(icon('chevron-right'));
        control.appendChild(next);
      }
      control.addEventListener('click', function () {
        if (panel === contact && (compact.matches || touchTablet.matches)) activateModal(contact);
        send(question);
      });
      quick.appendChild(control);
    });
  }

  function startExchange(panel, text, timestamp) {
    var group = el('div', 'at-ai-exchange');
    panel.querySelector('[data-ai-messages]').appendChild(group);
    if (typeof text === 'string') append(panel, { answer: text, asked_at: timestamp }, true, false, group);
    return group;
  }

  function finishExchange(panel, group, message, historic, onRetry) {
    append(panel, message, false, historic, group, onRetry);
    var quick = el('div', 'at-ai-quick');
    quickStarts(panel, message.suggestions || [], false, quick);
    if (!quick.hidden) group.appendChild(quick);
    group.appendChild(el('hr', 'at-ai-exchange-separator'));
  }

  function reset() {
    panels.forEach(function (panel) {
      panel.querySelector('[data-ai-messages]').textContent = '';
      panel.querySelector('[data-ai-welcome]').hidden = false;
      panel.querySelector('[data-ai-scroll]').scrollTop = 0;
      quickStarts(panel, config.questions, true);
      refreshJump(panel);
    });
  }

  function resume() {
    if (!resumed) {
      resumed = chatRequest({ action: 'resume' }).then(function (result) {
        if (!result.turns.length) return;
        panels.forEach(function (panel) {
          updateThread(panel, function () {
            panel.querySelector('[data-ai-welcome]').hidden = true;
            panel.querySelector('[data-ai-messages]').appendChild(el('p', 'at-ai-history-label', 'Earlier conversation'));
            quickStarts(panel, []);
            result.turns.forEach(function (turn) {
              var group = startExchange(panel, turn.question, turn.asked_at);
              var retry;
              if (turn.retry && turn.question && !turn.question.includes('[Redacted]')) {
                retry = function () {
                  var groups = new Map(panels.map(function (surface) {
                    return [surface, surface.querySelector('[data-ai-message-id="' + CSS.escape(turn.id) + '"]')];
                  }));
                  send(turn.question, groups, turn.id);
                };
                group.dataset.aiMessageId = turn.id;
              }
              finishExchange(panel, group, turn, true, retry);
            });
          }, true);
        });
      }).catch(function () { resumed = null; });
    }
    return resumed;
  }

  function syncComposer(panel) {
    var form = panel.querySelector('[data-ai-form]');
    form.querySelector('[type="submit"]').disabled = busy || !form.querySelector('input').value.trim();
  }

  function setBusy(value, label) {
    busy = value;
    panels.forEach(function (panel) {
      panel.querySelector('[data-ai-status]').textContent = label || 'Thinking…';
      panel.querySelector('[data-ai-typing]').hidden = !value;
      syncComposer(panel);
      panel.querySelector('[data-ai-clear]').disabled = value;
      panel.querySelector('[data-ai-new]').disabled = value;
    });
  }

  function send(value, retryGroups, retryOf, replayId) {
    var text = value.trim();
    if (!text || busy) return;
    var id = replayId || nonce();
    var timestamp = Date.now() / 1000;
    var groups = retryGroups || new Map();
    setBusy(true);
    resume().then(function () {
      panels.forEach(function (panel) {
        updateThread(panel, function () {
          panel.querySelector('[data-ai-welcome]').hidden = true;
          quickStarts(panel, []);
          if (retryGroups) {
            var group = groups.get(panel);
            group.replaceChildren(group.firstElementChild);
          } else {
            groups.set(panel, startExchange(panel, text, timestamp));
          }
        }, !retryGroups);
      });
      return chatRequest({ message: text, nonce: id, retry_of: retryOf || '', product: config.product });
    }).catch(function (error) {
      var canRetry = error.retry !== false;
      var answer = 'I couldn’t check that right now. Please try again or contact our team.';
      if (/[\u0900-\u097f]/.test(text)) answer = 'अभी मैं यह जानकारी नहीं देख पा रहा हूँ। फिर कोशिश करें या हमारी टीम से बात करें।';
      else if (/\b(kya|hai|batao|mujhe|chahiye|kaise|dikhao|banayein|iski|isme)\b/i.test(text)) {
        answer = 'Abhi main yeh check nahi kar pa raha hoon. Dobara try karein ya hamari team se baat karein.';
      }
      return { answer: canRetry ? answer : error.message || answer, links: config.links, error: true, retry: canRetry, replay: canRetry };
    }).then(function (message) {
      // Keep the previous scroll offset untouched while someone is reading older turns.
      busy = false;
      panels.forEach(function (panel) {
        updateThread(panel, function () {
          panel.querySelector('[data-ai-typing]').hidden = true;
          var group = groups.get(panel);
          if (typeof message.question === 'string') {
            group.firstElementChild.querySelector('.at-ai-bubble').textContent = message.question;
            setTimestamp(group.firstElementChild, message.asked_at);
          }
          finishExchange(panel, group, message, false, function () {
            send(text, groups, message.replay ? retryOf : id, message.replay ? id : undefined);
          });
        });
      });
      setBusy(false);
    });
  }

  function clear(panel, action) {
    if (busy) return;
    setBusy(true, 'Updating conversation…');
    resume().then(function () { return chatRequest({ action: action }); }).then(function () {
      reset();
      panel.querySelector('h2').focus({ preventScroll: true });
    }).catch(function () {
      updateThread(panel, function () {
        append(panel, { answer: 'Could not reset the conversation. Please try again.', error: true }, false);
      });
    }).finally(function () { setBusy(false); });
  }

  function measure() {
    frame = 0;
    if (dock) {
      var reserve = 0;
      var visibleHeight = viewport ? viewport.height : window.innerHeight;
      var visibleBottom = viewport ? viewport.offsetTop + visibleHeight : window.innerHeight;
      var keyboardInset = Math.max(0, window.innerHeight - visibleBottom);
      var dockBox = dock.getBoundingClientRect();
      var rightEdge = dockBox.right;
      var leftEdge = dockBox.left;
      obstacles.forEach(function (obstacle) {
        var item = obstacle.id === 'at-consent' ? obstacle.querySelector('.at-consent__card') : obstacle;
        var rect = item.getBoundingClientRect();
        var style = window.getComputedStyle(obstacle);
        if (rect.width && rect.height && rect.top < visibleBottom && rect.bottom > visibleBottom - visibleHeight / 2 &&
            rect.left < rightEdge && rect.right > leftEdge && style.visibility !== 'hidden') {
          reserve = Math.max(reserve, visibleBottom - rect.top);
        }
      });
      dock.style.setProperty('--ai-obstacle', Math.ceil(reserve) + 'px');
      dock.style.setProperty('--ai-keyboard', Math.ceil(keyboardInset) + 'px');
      dock.style.setProperty('--ai-window', visibleHeight + 'px');
      if (contact && launcher) {
        var embedded = contact.getBoundingClientRect();
        var trigger = launcher.getBoundingClientRect();
        dock.classList.toggle('is-covered', trigger.width > 0 && embedded.width > 0 &&
          trigger.left < embedded.right && trigger.right > embedded.left &&
          trigger.top < embedded.bottom && trigger.bottom > embedded.top);
      }
    }
    if (modal) {
      var height = viewport ? viewport.height : window.innerHeight;
      modal.style.setProperty('--ai-height', height + 'px');
      modal.style.setProperty('--ai-width', (viewport ? viewport.width : window.innerWidth) + 'px');
      modal.style.setProperty('--ai-top', (viewport ? viewport.offsetTop : 0) + 'px');
      modal.style.setProperty('--ai-left', (viewport ? viewport.offsetLeft : 0) + 'px');
      modal.classList.toggle('has-keyboard', window.innerHeight - height > 100);
    }
  }

  function scheduleMeasure() {
    if (!frame) frame = window.requestAnimationFrame(measure);
  }

  function activateModal(panel) {
    if (modal === panel) return;
    modal = panel;
    scrollY = window.scrollY;
    document.body.style.setProperty('--ai-body-top', '-' + scrollY + 'px');
    document.documentElement.classList.add('at-ai-page-locked');
    if (panel === floating) dock.classList.add('is-modal');
    panel.classList.add('is-modal');
    panel.setAttribute('role', 'dialog');
    panel.setAttribute('aria-modal', 'true');
    panel.querySelector('[data-ai-close]').hidden = false;
    if (window.VeggieTokriNativePtr) window.VeggieTokriNativePtr.forceDisable();
    var branch = panel;
    while (branch.parentElement && branch !== document.body) {
      Array.from(branch.parentElement.children).forEach(function (sibling) {
        if (sibling === branch || /^(SCRIPT|STYLE|LINK|TEMPLATE)$/.test(sibling.tagName) || sibling.hasAttribute('inert')) return;
        sibling.setAttribute('inert', '');
        hiddenSiblings.push(sibling);
      });
      branch = branch.parentElement;
    }
    measure();
    refreshJump(panel);
  }

  function releaseModal() {
    var panel = modal;
    if (!panel) return;
    modal = null;
    panel.classList.remove('is-modal', 'has-keyboard');
    panel.removeAttribute('role');
    panel.removeAttribute('aria-modal');
    if (panel === contact) panel.querySelector('[data-ai-close]').hidden = true;
    if (dock) dock.classList.remove('is-modal');
    hiddenSiblings.forEach(function (element) { element.removeAttribute('inert'); });
    hiddenSiblings = [];
    document.documentElement.classList.remove('at-ai-page-locked');
    document.body.style.removeProperty('--ai-body-top');
    window.scrollTo({ top: scrollY, left: 0, behavior: 'instant' });
    if (window.VeggieTokriNativePtr) window.VeggieTokriNativePtr.releaseForce();
    scheduleMeasure();
  }

  function close(panel, minimized) {
    var focus = panel === floating ? launcher : panel.querySelector('h2');
    if (panel === modal) releaseModal();
    if (panel === floating) {
      if (!minimized) panel.querySelector('[data-ai-form] input').value = '';
      syncComposer(panel);
      panel.hidden = true;
      dock.classList.remove('is-open');
      launcher.setAttribute('aria-expanded', 'false');
    }
    focus.focus({ preventScroll: true });
    if (refreshCartPage) window.location.reload();
  }

  function showFloating() {
    floating.hidden = false;
    dock.classList.add('is-open');
    launcher.setAttribute('aria-expanded', 'true');
    if (compact.matches) activateModal(floating);
    floating.querySelector('h2').focus({ preventScroll: true });
    if (floating.querySelector('[data-ai-welcome]').hidden) scrollToEnd(floating, false);
    scheduleMeasure();
  }

  function verifyScope() {
    return chatRequest({ action: 'resume', scope_only: '1' }).catch(function () {
      reset();
      panels.forEach(function (panel) {
        panel.querySelector('[data-ai-form] input').value = '';
        syncComposer(panel);
      });
      resumed = null;
    });
  }

  function openFloating() {
    if (resumed) {
      verifyScope().then(function () {
        showFloating();
        resume();
      });
    } else {
      showFloating();
      resume();
    }
  }

  function responsiveMode() {
    if (modal && !compact.matches && (modal !== contact || !touchTablet.matches)) releaseModal();
    if (compact.matches && !modal && floating && !floating.hidden) activateModal(floating);
    scheduleMeasure();
  }

  function keyboard(event) {
    if (event.key === 'Escape' && (modal || (floating && !floating.hidden && floating.contains(document.activeElement)))) {
      event.preventDefault();
      close(modal || floating);
    }
    if (event.key !== 'Tab' || !modal) return;
    var items = Array.from(modal.querySelectorAll('button, input, select, a[href], [tabindex="0"]')).filter(function (item) {
      return !item.disabled && item.getClientRects().length > 0;
    });
    var first = items[0];
    var last = items[items.length - 1];
    var current = document.activeElement;
    if (event.shiftKey ? current === first || !items.includes(current) : current === last) {
      event.preventDefault();
      (event.shiftKey ? last : first).focus();
    }
  }

  panels.forEach(function (panel) {
    var input = panel.querySelector('[data-ai-form] input');
    var scroll = panel.querySelector('[data-ai-scroll]');
    scroll.addEventListener('scroll', function () { refreshJump(panel); }, { passive: true });
    panel.querySelector('[data-ai-jump]').addEventListener('click', function () {
      scrollToEnd(panel, true);
      scroll.focus({ preventScroll: true });
    });
    input.addEventListener('input', function () { syncComposer(panel); });
    syncComposer(panel);
    panel.querySelector('[data-ai-form]').addEventListener('submit', function (event) {
      event.preventDefault();
      if (busy) return;
      send(input.value);
      input.value = '';
      input.focus({ preventScroll: true });
    });
    panel.querySelector('[data-ai-close]').addEventListener('click', function () { close(panel); });
    panel.querySelector('[data-ai-clear]').addEventListener('click', function () { clear(panel, 'clear'); });
    panel.querySelector('[data-ai-new]').addEventListener('click', function () { clear(panel, 'new'); });
    panel.querySelectorAll('[data-ai-tool]').forEach(function (control) {
      control.addEventListener('click', function () {
        if (control.disabled) return;
        control.disabled = true;
        panel.querySelector('[data-ai-welcome]').hidden = true;
        quickStarts(panel, []);
        var loading;
        updateThread(panel, function () {
          loading = append(panel, { panel: control.dataset.aiTool }, false);
        }, true);
        Promise.resolve(loading).finally(function () { control.disabled = false; });
      });
    });
    var expand = panel.querySelector('[data-ai-expand]');
    if (expand) expand.addEventListener('click', function () {
      var follow = nearBottom(scroll);
      var expanded = dock.classList.toggle('is-expanded');
      var label = expanded ? 'Reduce chat size' : 'Expand chat';
      expand.setAttribute('aria-pressed', String(expanded));
      expand.setAttribute('aria-label', label);
      expand.title = label;
      expand.querySelector('[data-ai-expand-path]').setAttribute('d', expanded ? 'M4 8h4V4m12 4h-4V4M8 20v-4H4m12 4v-4h4' : 'M8 4H4v4m12-4h4v4M4 16v4h4m12-4v4h-4');
      if (follow) scrollToEnd(panel, false);
      else refreshJump(panel);
      scheduleMeasure();
    });
    var minimize = panel.querySelector('[data-ai-minimize]');
    if (minimize) minimize.addEventListener('click', function () { close(panel, true); });
    if (panel === contact) {
      input.addEventListener('focus', function () {
        if (!modal && (compact.matches || touchTablet.matches)) activateModal(panel);
      });
    }
  });
  if (launcher) {
    var label = launcher.querySelector('span');
    label.textContent = 'Ask Veggie Tokri';
    label.setAttribute('data-ai-launch-label', '');
    var launchMark = el('span', 'at-ai-launcher-mark');
    var logo = safeUrl(config.logo, false);
    if (logo) {
      var brand = el('img');
      brand.alt = '';
      brand.src = logo;
      launchMark.appendChild(brand);
    } else launchMark.appendChild(icon('chat'));
    launcher.querySelector('svg').replaceWith(launchMark);
    launcher.addEventListener('click', openFloating);
  }
  window.addEventListener('resize', responsiveMode, { passive: true });
  window.addEventListener('scroll', scheduleMeasure, { passive: true });
  window.addEventListener('pageshow', function (event) {
    if (event.persisted) {
      window.location.reload();
    }
  });
  window.addEventListener('pagehide', function (event) {
    if (event.persisted) panels.forEach(function (panel) { panel.style.visibility = 'hidden'; });
  });
  function verifyVisibleChat() {
    if (document.hidden || !resumed || (!contact && (!floating || floating.hidden))) return;
    panels.forEach(function (panel) { panel.style.visibility = 'hidden'; });
    verifyScope().then(function () {
      if (!document.hidden) panels.forEach(function (panel) { panel.style.visibility = ''; });
    });
  }
  document.addEventListener('visibilitychange', verifyVisibleChat);
  window.addEventListener('focus', verifyVisibleChat);
  if (viewport) {
    viewport.addEventListener('resize', scheduleMeasure, { passive: true });
    viewport.addEventListener('scroll', scheduleMeasure, { passive: true });
  }
  if (compact.addEventListener) compact.addEventListener('change', responsiveMode);
  else compact.addListener(responsiveMode);
  if (dock && typeof ResizeObserver === 'function') {
    var observer = new ResizeObserver(scheduleMeasure);
    obstacles.forEach(function (element) { observer.observe(element); });
    if (contact) observer.observe(contact);
  }
  if (dock && typeof MutationObserver === 'function') {
    var changes = new MutationObserver(scheduleMeasure);
    obstacles.forEach(function (element) { changes.observe(element, { attributes: true }); });
  }
  obstacles.forEach(function (element) { element.addEventListener('transitionend', scheduleMeasure); });
  document.addEventListener('keydown', keyboard);
  reset();
  var revealed = false;
  function reveal() {
    if (revealed) return;
    revealed = true;
    if (dock) dock.hidden = false;
    if (contact) {
      contact.closest('[data-ai-contact-shell]').hidden = false;
      resume();
    }
    responsiveMode();
  }
  var stylesheet = document.querySelector('[data-ai-style]');
  if (stylesheet) {
    var revealWhenStyled = function () {
      if (stylesheet.sheet) reveal();
    };
    stylesheet.addEventListener('load', revealWhenStyled);
    stylesheet.rel = 'stylesheet';
    revealWhenStyled();
    if (!revealed) window.addEventListener('load', revealWhenStyled, { once: true });
  } else {
    reveal();
  }
}());
