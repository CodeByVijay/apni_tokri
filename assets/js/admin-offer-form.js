/* Admin automatic offer form: single/multi pickers, scope panels, live preview. */
(function () {
  'use strict';

  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) { n.className = cls; }
    if (text !== undefined) { n.textContent = text; }
    return n;
  }

  function parseJson(str, fallback) {
    try { return JSON.parse(str || ''); } catch (e) { return fallback; }
  }

  function formVal(name) {
    var nodes = document.querySelectorAll('[name="' + name + '"]');
    for (var i = 0; i < nodes.length; i++) {
      if (nodes[i].type === 'radio' && nodes[i].checked) { return nodes[i].value; }
      if (nodes[i].type !== 'radio' && nodes[i].name === name) { return nodes[i].value; }
    }
    return '';
  }

  function initPicker(root) {
    var inputName = root.getAttribute('data-input-name');
    var single = root.getAttribute('data-single') === '1';
    var source = root.getAttribute('data-source') || 'static';
    var url = root.getAttribute('data-url') || '';
    var type = root.getAttribute('data-type') || '';
    var productField = root.getAttribute('data-product-field') || '';
    var emptyText = root.getAttribute('data-empty') || 'No matches found.';
    var hint = root.getAttribute('data-hint') || '';
    var staticItems = source === 'static' ? parseJson(root.getAttribute('data-items'), []) : [];
    var selected = {};
    var order = [];
    parseJson(root.getAttribute('data-selected'), []).forEach(function (it) {
      selected[it.id] = it; order.push(it.id);
    });

    root.innerHTML = '';
    var chips = el('div', 'at-picker__chips');
    chips.setAttribute('aria-live', 'polite');
    var inputs = el('div');
    inputs.hidden = true;
    var search = el('input', 'at-input at-focusable w-full');
    search.type = 'search';
    search.autocomplete = 'off';
    search.placeholder = root.getAttribute('data-placeholder') || 'Search…';
    var clear = el('button', 'at-btn at-btn--ghost at-btn--sm at-focusable', 'Clear');
    clear.type = 'button';
    var head = el('div', 'at-picker__head');
    head.appendChild(search);
    head.appendChild(clear);
    var status = el('p', 'text-xs at-muted mt-1', hint);
    var results = el('ul', 'at-picker__results');
    results.hidden = true;
    root.appendChild(chips);
    root.appendChild(head);
    root.appendChild(results);
    root.appendChild(status);
    root.appendChild(inputs);

    function render() {
      chips.innerHTML = '';
      inputs.innerHTML = '';
      if (!order.length) {
        chips.appendChild(el('span', 'text-sm at-muted', root.getAttribute('data-none') || 'Nothing selected.'));
      }
      order.forEach(function (id) {
        var it = selected[id];
        var chip = el('span', 'at-picker__chip');
        chip.appendChild(el('span', '', it.label));
        var x = el('button', 'at-picker__chip-x at-focusable', '×');
        x.type = 'button';
        x.setAttribute('aria-label', 'Remove ' + it.label);
        x.addEventListener('click', function () { toggle(it); });
        chip.appendChild(x);
        chips.appendChild(chip);
        var h = document.createElement('input');
        h.type = 'hidden'; h.name = inputName; h.value = String(id);
        inputs.appendChild(h);
      });
      clear.disabled = order.length === 0;
      root.dispatchEvent(new CustomEvent('picker:change', { bubbles: true }));
    }

    function toggle(it) {
      if (selected[it.id]) {
        delete selected[it.id];
        order = order.filter(function (v) { return v !== it.id; });
      } else {
        if (single) {
          selected = {}; order = [];
        }
        selected[it.id] = it; order.push(it.id);
      }
      render();
      showResults(lastItems);
    }

    var lastItems = [];
    var emptyActiveText = root.getAttribute('data-empty-active') || 'No active pack sizes available for this product.';

    function showResults(items) {
      lastItems = items;
      results.innerHTML = '';
      var selectable = items.filter(function (it) { return it.selectable !== false; });
      if (!items.length) {
        results.appendChild(el('li', 'at-picker__empty', emptyText));
      } else if (type === 'variants' && !selectable.length) {
        results.appendChild(el('li', 'at-picker__empty', emptyActiveText));
      }
      items.forEach(function (it) {
        var disabled = it.selectable === false;
        var on = !!selected[it.id];
        var li = el('li', 'at-picker__item' + (on ? ' is-selected' : '') + (disabled ? ' is-disabled' : ''));
        li.tabIndex = disabled ? -1 : 0;
        li.setAttribute('aria-disabled', disabled ? 'true' : 'false');
        li.appendChild(el('span', 'at-picker__check', on ? '✓' : ''));
        var body = el('span', 'at-picker__body');
        body.appendChild(el('strong', '', it.label));
        if (it.sub) { body.appendChild(el('small', 'at-muted', it.sub)); }
        li.appendChild(body);
        li.addEventListener('mousedown', function (e) { e.preventDefault(); });
        if (!disabled) {
          li.addEventListener('click', function () { toggle(it); });
          li.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' || e.key === ' ') {
              e.preventDefault();
              toggle(it);
            }
          });
        }
        results.appendChild(li);
      });
      results.hidden = false;
    }

    function filterStatic(q) {
      q = q.toLowerCase();
      return staticItems.filter(function (it) {
        return !q || (it.label + ' ' + (it.sub || '')).toLowerCase().indexOf(q) !== -1;
      }).slice(0, 50);
    }

    function productIdForVariants() {
      if (!productField) { return 0; }
      var hidden = document.querySelector('input[name="' + productField + '"]');
      return hidden ? parseInt(hidden.value, 10) || 0 : 0;
    }

    var timer = null; var seq = 0;
    function runSearch() {
      var q = search.value.trim();
      if (source === 'static') { showResults(filterStatic(q)); return; }
      if (type === 'customers' && q.length < 2) {
        results.hidden = true; status.textContent = 'Type at least 2 characters.'; return;
      }
      if (type === 'variants') {
        var pid = productIdForVariants();
        if (pid <= 0) {
          results.hidden = true; status.textContent = 'Select a product first.'; return;
        }
      }
      var mine = ++seq;
      status.textContent = 'Searching…';
      var sep = url.indexOf('?') === -1 ? '?' : '&';
      var fetchUrl = url + sep + 'type=' + encodeURIComponent(type) + '&q=' + encodeURIComponent(q);
      if (type === 'variants') {
        fetchUrl += '&product_id=' + encodeURIComponent(String(productIdForVariants()));
      }
      fetch(fetchUrl, {
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
      }).then(function (r) { return r.json(); }).then(function (j) {
        if (mine !== seq) { return; }
        if (!j.success) { status.textContent = j.message || 'Search failed.'; return; }
        status.textContent = hint;
        var items = (j.data.items || []).map(function (r) {
          if (type === 'products') {
            return { id: r.id, label: r.name, sub: [r.sku ? 'SKU ' + r.sku : '', r.category, r.variants].filter(Boolean).join(' · ') };
          }
          if (type === 'variants') {
            var parts = [];
            if (r.sku) { parts.push('SKU ' + r.sku); }
            if (r.selling_price) { parts.push('₹' + r.selling_price); }
            if (r.availability) { parts.push(r.availability); }
            var active = r.is_active !== false && r.selectable !== false;
            if (!active) {
              parts.push(r.unavailable_reason || 'Inactive — cannot select');
            }
            return {
              id: r.id,
              label: r.name,
              sub: parts.join(' · '),
              selectable: active
            };
          }
          return {
            id: r.id,
            label: r.name || r.mobile || ('Customer #' + r.id),
            sub: [r.mobile, r.email].filter(Boolean).join(' · ')
          };
        });
        showResults(items);
      }).catch(function () {
        if (mine === seq) { status.textContent = 'Search failed.'; }
      });
    }

    search.addEventListener('input', function () {
      clearTimeout(timer);
      timer = setTimeout(runSearch, source === 'static' ? 0 : 250);
    });
    search.addEventListener('focus', runSearch);
    document.addEventListener('click', function (e) {
      if (!root.contains(e.target)) { results.hidden = true; }
    });
    clear.addEventListener('click', function () {
      selected = {}; order = []; render();
    });
    if (productField) {
      var productPicker = document.querySelector('[data-at-picker][data-input-name="' + productField + '"]');
      if (productPicker) {
        productPicker.addEventListener('picker:change', function () {
          selected = {}; order = []; render();
          search.value = '';
          if (productIdForVariants() > 0) {
            runSearch();
          } else {
            results.hidden = true;
            status.textContent = 'Select a product first.';
          }
        });
      }
    }
    render();
  }

  function scopeLabels() {
    var scope = formVal('scope');
    var target = formVal('target_id');
    var cat = document.querySelector('[data-show-for-scope="category"] .at-picker__chip span');
    var prod = document.querySelector('[data-show-for-scope="product"] .at-picker__chip span');
    var varPanel = document.querySelector('[data-show-for-scope="variant"]');
    var varLabel = '';
    if (varPanel && !varPanel.hidden) {
      var vchip = varPanel.querySelector('[data-input-name="target_id"] .at-picker__chip span, [data-at-picker][data-input-name="target_id"] .at-picker__chip span');
      if (vchip) { varLabel = vchip.textContent; }
    }
    var apply = 'All products in cart';
    if (scope === 'first_order') { apply = 'All products — first paid order only'; }
    else if (scope === 'category' && cat) { apply = 'Products in: ' + cat.textContent; }
    else if (scope === 'product' && prod) { apply = prod.textContent + ' — all pack sizes'; }
    else if (scope === 'variant' && varLabel) { apply = varLabel; }
    else if (scope === 'category' || scope === 'product' || scope === 'variant') {
      apply = 'Select a target to see details';
    }
    return { scope: scope, apply: apply, target: target };
  }

  function updatePreview() {
    var form = document.getElementById('at-offer-form');
    if (!form) { return; }
    var dtype = formVal('discount_type');
    var val = parseFloat(formVal('discount_value')) || 0;
    var name = formVal('name') || 'Special offer';
    var headline = dtype === 'percent'
      ? (Math.round(val * 100) / 100) + '% OFF'
      : '₹' + val + ' OFF';
    var lab = document.querySelector('[data-preview-headline]');
    var nm = document.querySelector('[data-preview-name]');
    var ap = document.querySelector('[data-preview-apply]');
    if (lab) { lab.textContent = headline; }
    if (nm) { nm.textContent = name; }
    if (ap) { ap.textContent = scopeLabels().apply; }
    var facts = document.querySelector('[data-preview-facts]');
    if (!facts) { return; }
    facts.innerHTML = '';
    var min = parseFloat(formVal('min_cart_value'));
    if (!isNaN(min) && min > 0) {
      facts.appendChild(el('li', '', 'Minimum shopping: ₹' + min + ' (whole cart)'));
    }
    var max = parseFloat(formVal('max_discount'));
    if (dtype === 'percent' && !isNaN(max) && max > 0) {
      facts.appendChild(el('li', '', 'Maximum discount: ₹' + max));
    }
    facts.appendChild(el('li', '', 'Automatically applied in cart. No coupon code required.'));
    var stack = document.querySelector('[name="stack_with_coupons"]');
    if (stack && stack.checked) {
      facts.appendChild(el('li', '', 'May combine with an eligible coupon code.'));
    } else {
      facts.appendChild(el('li', '', 'Cannot be used with coupon codes unless stacking is enabled.'));
    }
    var eligible = scopeLabels().scope === 'store' || scopeLabels().scope === 'first_order' ? 500 : 300;
    var disc = dtype === 'percent' ? Math.min(eligible * val / 100, isNaN(max) ? Infinity : max, eligible) : Math.min(val, eligible);
    facts.appendChild(el('li', 'at-muted text-xs mt-2', 'Example: ₹' + eligible + ' eligible lines → save ₹' + disc.toFixed(2) + ' (₹500 cart assumed).'));
  }

  function clearPickers(panel) {
    if (!panel) { return; }
    panel.querySelectorAll('[data-at-picker] .at-picker__head button').forEach(function (btn) {
      if (!btn.disabled) { btn.click(); }
    });
  }

  function bindScope() {
    var radios = document.querySelectorAll('input[name="scope"]');
    function apply() {
      var v = formVal('scope');
      document.querySelectorAll('[data-show-for-scope]').forEach(function (p) {
        var show = p.getAttribute('data-show-for-scope') === v;
        if (!show) {
          clearPickers(p);
        }
        p.hidden = !show;
      });
      updatePreview();
    }
    radios.forEach(function (r) { r.addEventListener('change', apply); });
    apply();
  }

  function bindCustomers() {
    var radios = document.querySelectorAll('input[name="customer_mode"]');
    function apply() {
      var v = formVal('customer_mode');
      document.querySelectorAll('[data-show-for-customers]').forEach(function (p) {
        p.hidden = p.getAttribute('data-show-for-customers') !== v;
      });
    }
    radios.forEach(function (r) { r.addEventListener('change', apply); });
    apply();
  }

  function bindDiscountType() {
    var type = document.getElementById('offer-discount-type');
    var wrap = document.getElementById('offer-max-discount-wrap');
    function apply() {
      if (type && wrap) { wrap.hidden = type.value !== 'percent'; }
      updatePreview();
    }
    if (type) { type.addEventListener('change', apply); apply(); }
  }

  function init() {
    document.querySelectorAll('[data-at-picker]').forEach(initPicker);
    bindScope();
    bindCustomers();
    bindDiscountType();
    var form = document.getElementById('at-offer-form');
    if (form) {
      form.addEventListener('input', updatePreview);
      form.addEventListener('change', updatePreview);
      form.addEventListener('picker:change', updatePreview);
      form.addEventListener('submit', function () {
        var btn = document.getElementById('at-offer-save');
        if (btn) { btn.disabled = true; btn.textContent = 'Saving…'; }
      });
    }
    updatePreview();
  }

  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
})();