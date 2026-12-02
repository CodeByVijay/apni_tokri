/**
 * Searchable material dropdowns (admin pricing) — local, no CDN, no external library.
 *
 * Enhances <select data-at-searchable-material> with a visible search box and live filtering.
 * The native <select> stays in the DOM (visually hidden) so form submission, IDs, `change`
 * events and server-side validation are unchanged.
 *
 *  - The menu is rendered in <body> with fixed positioning, so tables, cards, modals and the
 *    admin scroll containers can never clip it. While open it follows its trigger (page scroll,
 *    resize, sidebar toggle), flips above the trigger when there is no room below, and closes
 *    when the trigger scrolls out of its scroll container.
 *  - Keyboard: focus stays in the search box; ArrowUp/Down/Home/End move the highlighted option,
 *    Enter selects, Escape / Tab close.
 *  - Option text is always written with textContent (never innerHTML).
 */
(function (global) {
  'use strict';

  var OPEN = null;
  var UID = 0;
  var REGISTRY = [];
  var GLOBAL_BOUND = false;
  var MAX_MENU_H = 300;

  function textOf(el) {
    return (el.textContent || '').trim();
  }

  function optionSearchBlob(opt) {
    var parts = [textOf(opt)];
    var label = opt.getAttribute('data-label');
    if (label) parts.push(label);
    var code = opt.getAttribute('data-code');
    if (code) parts.push(code);
    var alt = opt.getAttribute('data-alt');
    if (alt) parts.push(alt);
    return parts.join(' ').toLowerCase();
  }

  function viewportH() {
    return global.visualViewport ? global.visualViewport.height : global.innerHeight;
  }

  function closeOpen() {
    var inst = OPEN;
    if (!inst) return;
    OPEN = null;
    if (inst.raf) {
      global.cancelAnimationFrame(inst.raf);
      inst.raf = 0;
    }
    inst.menu.hidden = true;
    inst.wrap.classList.remove('is-open');
    inst.trigger.setAttribute('aria-expanded', 'false');
  }

  function positionMenu(inst) {
    var r = inst.trigger.getBoundingClientRect();
    var menu = inst.menu;
    var vw = document.documentElement.clientWidth || global.innerWidth;
    var vh = viewportH();
    var width = Math.min(Math.min(Math.max(r.width, 260), 520), vw - 16);
    var left = Math.min(Math.max(8, r.left), Math.max(8, vw - width - 8));
    var spaceBelow = vh - r.bottom - 8;
    var spaceAbove = r.top - 8;
    var below = spaceBelow >= 200 || spaceBelow >= spaceAbove;
    var avail = Math.max(110, Math.min(MAX_MENU_H, below ? spaceBelow : spaceAbove));
    menu.style.position = 'fixed';
    menu.style.zIndex = '10050';
    menu.style.left = left + 'px';
    menu.style.width = width + 'px';
    menu.style.maxHeight = avail + 'px';
    inst.list.style.maxHeight = Math.max(72, avail - inst.search.offsetHeight - 20) + 'px';
    if (below) {
      menu.style.top = (r.bottom + 2) + 'px';
    } else {
      menu.style.top = Math.max(4, r.top - menu.offsetHeight - 2) + 'px';
    }
  }

  /** Scroll containers between the trigger and the viewport (for "trigger scrolled away" detection). */
  function clipAncestors(el) {
    var out = [];
    var p = el.parentElement;
    while (p && p !== document.body && p !== document.documentElement) {
      var cs = global.getComputedStyle(p);
      if (/(auto|scroll|hidden|overlay)/.test(cs.overflowY + cs.overflowX)) out.push(p);
      p = p.parentElement;
    }
    return out;
  }

  function track(inst) {
    var last = '';
    var clips = clipAncestors(inst.trigger);
    function tick() {
      if (OPEN !== inst) return;
      var r = inst.trigger.getBoundingClientRect();
      var key = [r.left, r.top, r.width, r.height, global.innerWidth, viewportH()].join(',');
      if (key !== last) {
        last = key;
        var gone = r.bottom < 0 || r.top > viewportH() || r.right < 0 || r.left > global.innerWidth;
        for (var i = 0; i < clips.length && !gone; i++) {
          var c = clips[i].getBoundingClientRect();
          if (c.height > 0 && (r.bottom < c.top + 2 || r.top > c.bottom - 2)) gone = true;
        }
        if (gone) {
          closeOpen();
          return;
        }
        positionMenu(inst);
      }
      inst.raf = global.requestAnimationFrame(tick);
    }
    inst.raf = global.requestAnimationFrame(tick);
  }

  function patchJquery() {
    var $ = global.jQuery;
    if (!$ || $.fn.__atSsPatched) return;
    $.fn.__atSsPatched = true;
    function resync(set) {
      set.each(function () {
        if (this.tagName === 'SELECT' && this.getAttribute('data-at-ss-mounted') === '1') {
          this.dispatchEvent(new global.CustomEvent('at-ss-sync'));
        }
      });
    }
    var origVal = $.fn.val;
    $.fn.val = function () {
      var r = origVal.apply(this, arguments);
      if (arguments.length) resync(this);
      return r;
    };
    var origProp = $.fn.prop;
    $.fn.prop = function (name) {
      var r = origProp.apply(this, arguments);
      if (arguments.length > 1 && (name === 'selectedIndex' || name === 'value')) resync(this);
      return r;
    };
  }

  function bindGlobal() {
    if (GLOBAL_BOUND) return;
    GLOBAL_BOUND = true;
    document.addEventListener('pointerdown', function (e) {
      if (!OPEN) return;
      if (OPEN.wrap.contains(e.target) || OPEN.menu.contains(e.target)) return;
      closeOpen();
    }, true);
    document.addEventListener('keydown', function (e) {
      if (OPEN && e.key === 'Escape' && !OPEN.menu.contains(e.target)) {
        var t = OPEN.trigger;
        closeOpen();
        t.focus();
      }
    });
  }

  function mount(select) {
    if (!select || select.getAttribute('data-at-ss-mounted') === '1') {
      return;
    }
    patchJquery();
    bindGlobal();
    select.setAttribute('data-at-ss-mounted', '1');
    var uid = ++UID;

    var wrap = document.createElement('div');
    wrap.className = 'at-ss';
    wrap.setAttribute('data-at-ss-wrap', '1');
    select.parentNode.insertBefore(wrap, select);
    wrap.appendChild(select);
    select.classList.add('at-ss-native');
    select.tabIndex = -1;

    var trigger = document.createElement('button');
    trigger.type = 'button';
    trigger.className = 'at-ss-trigger at-focusable';
    trigger.setAttribute('aria-haspopup', 'listbox');
    trigger.setAttribute('aria-expanded', 'false');
    trigger.setAttribute('aria-label', select.getAttribute('aria-label') || 'Choose ingredient');
    var allowEmpty = select.getAttribute('data-at-ss-empty') === '1' || !!select.querySelector('option[value=""]');
    var labelEl = document.createElement('span');
    labelEl.className = 'at-ss-trigger__text';
    trigger.appendChild(labelEl);
    wrap.appendChild(trigger);

    var menu = document.createElement('div');
    menu.className = 'at-ss-menu';
    menu.hidden = true;
    menu.setAttribute('data-at-ss-menu', String(uid));
    var search = document.createElement('input');
    search.type = 'search';
    search.className = 'at-ss-search at-input at-focusable';
    search.setAttribute('autocomplete', 'off');
    search.setAttribute('autocapitalize', 'off');
    search.setAttribute('spellcheck', 'false');
    search.setAttribute('enterkeyhint', 'done');
    search.setAttribute('role', 'combobox');
    search.setAttribute('aria-expanded', 'true');
    search.setAttribute('aria-controls', 'at-ss-list-' + uid);
    search.setAttribute('aria-label', 'Search ingredients');
    search.placeholder = 'Search ingredients…';
    menu.appendChild(search);
    var list = document.createElement('div');
    list.className = 'at-ss-list';
    list.id = 'at-ss-list-' + uid;
    list.setAttribute('role', 'listbox');
    list.setAttribute('aria-label', select.getAttribute('aria-label') || 'Ingredients');
    menu.appendChild(list);
    var empty = document.createElement('p');
    empty.className = 'at-ss-empty';
    empty.setAttribute('role', 'status');
    empty.textContent = 'No ingredients found';
    empty.hidden = true;
    menu.appendChild(empty);
    document.body.appendChild(menu);

    var inst = { select: select, wrap: wrap, trigger: trigger, menu: menu, search: search, list: list, empty: empty, active: -1, raf: 0 };
    REGISTRY.push(inst);
    select.__atSs = inst;

    function selectedLabel() {
      var opt = select.options[select.selectedIndex];
      if (!opt || opt.value === '') {
        return allowEmpty && opt ? (textOf(opt) || 'Choose…') : 'Choose ingredient…';
      }
      return textOf(opt);
    }

    function syncTrigger() {
      var t = selectedLabel();
      labelEl.textContent = t;
      trigger.title = t;
      trigger.classList.toggle('is-placeholder', !select.value);
    }

    function optionEls() {
      return list.querySelectorAll('.at-ss-option');
    }

    function setActive(i, scroll) {
      var opts = optionEls();
      for (var k = 0; k < opts.length; k++) opts[k].classList.remove('is-active');
      if (!opts.length) {
        inst.active = -1;
        search.removeAttribute('aria-activedescendant');
        return;
      }
      inst.active = Math.max(0, Math.min(i, opts.length - 1));
      var el = opts[inst.active];
      el.classList.add('is-active');
      search.setAttribute('aria-activedescendant', el.id);
      if (scroll) {
        var lt = list.scrollTop;
        var lb = lt + list.clientHeight;
        if (el.offsetTop < lt) list.scrollTop = el.offsetTop;
        else if (el.offsetTop + el.offsetHeight > lb) list.scrollTop = el.offsetTop + el.offsetHeight - list.clientHeight;
      }
    }

    function buildList(filter) {
      list.innerHTML = '';
      var q = (filter || '').toLowerCase().trim();
      var count = 0;
      var selectedIdx = -1;
      var frag = document.createDocumentFragment();
      for (var i = 0; i < select.options.length; i++) {
        var opt = select.options[i];
        if (opt.value === '' && !allowEmpty) continue;
        if (q && optionSearchBlob(opt).indexOf(q) === -1) continue;
        var btn = document.createElement('div');
        btn.className = 'at-ss-option';
        btn.id = 'at-ss-opt-' + uid + '-' + count;
        btn.setAttribute('role', 'option');
        btn.setAttribute('data-value', opt.value);
        btn.textContent = textOf(opt) || opt.value;
        if (opt.value === select.value) {
          btn.classList.add('is-selected');
          btn.setAttribute('aria-selected', 'true');
          if (selectedIdx < 0) selectedIdx = count;
        }
        frag.appendChild(btn);
        count++;
      }
      list.appendChild(frag);
      empty.hidden = count > 0;
      list.hidden = count === 0;
      setActive(q ? 0 : (selectedIdx >= 0 ? selectedIdx : 0), true);
      return count;
    }

    function open() {
      closeOpen();
      OPEN = inst;
      search.value = '';
      menu.hidden = false;
      buildList('');
      wrap.classList.add('is-open');
      trigger.setAttribute('aria-expanded', 'true');
      positionMenu(inst);
      var sel = list.querySelector('.is-selected');
      if (sel) list.scrollTop = Math.max(0, sel.offsetTop - 40);
      track(inst);
      global.setTimeout(function () {
        if (OPEN === inst) search.focus();
      }, 0);
    }

    function choose(val) {
      var changed = select.value !== val;
      select.value = val;
      syncTrigger();
      closeOpen();
      trigger.focus();
      if (changed || val === '') {
        select.dispatchEvent(new global.Event('change', { bubbles: true }));
      }
    }

    trigger.addEventListener('click', function (e) {
      e.preventDefault();
      if (OPEN === inst) {
        closeOpen();
      } else {
        open();
      }
    });

    trigger.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        e.preventDefault();
        if (OPEN !== inst) open();
      }
    });

    search.addEventListener('input', function () {
      buildList(search.value);
      list.scrollTop = 0;
    });

    search.addEventListener('keydown', function (e) {
      var n = optionEls().length;
      if (e.key === 'ArrowDown') {
        e.preventDefault();
        setActive(inst.active + 1, true);
      } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        setActive(inst.active - 1, true);
      } else if (e.key === 'Home' && n) {
        e.preventDefault();
        setActive(0, true);
      } else if (e.key === 'End' && n) {
        e.preventDefault();
        setActive(n - 1, true);
      } else if (e.key === 'PageDown' && n) {
        e.preventDefault();
        setActive(inst.active + 8, true);
      } else if (e.key === 'PageUp' && n) {
        e.preventDefault();
        setActive(inst.active - 8, true);
      } else if (e.key === 'Enter') {
        e.preventDefault();
        var opts = optionEls();
        if (inst.active >= 0 && opts[inst.active]) {
          choose(opts[inst.active].getAttribute('data-value') || '');
        }
      } else if (e.key === 'Escape') {
        e.preventDefault();
        e.stopPropagation();
        closeOpen();
        trigger.focus();
      } else if (e.key === 'Tab') {
        closeOpen();
      }
    });

    // Keep focus in the search box when tapping/clicking options (also stops the mobile keyboard flicker).
    list.addEventListener('mousedown', function (e) {
      e.preventDefault();
    });
    list.addEventListener('click', function (e) {
      var btn = e.target.closest ? e.target.closest('.at-ss-option') : null;
      if (!btn) return;
      choose(btn.getAttribute('data-value') || '');
    });
    list.addEventListener('mouseover', function (e) {
      var btn = e.target.closest ? e.target.closest('.at-ss-option') : null;
      if (!btn) return;
      var opts = optionEls();
      for (var i = 0; i < opts.length; i++) {
        if (opts[i] === btn) {
          if (i !== inst.active) setActive(i, false);
          break;
        }
      }
    });

    select.addEventListener('focus', function () {
      // A <label for=…> click or programmatic focus lands on the hidden native select — hand it to the visible trigger.
      trigger.focus();
    });
    select.addEventListener('change', syncTrigger);
    select.addEventListener('at-ss-sync', syncTrigger);
    syncTrigger();
  }

  function prune() {
    for (var i = REGISTRY.length - 1; i >= 0; i--) {
      var inst = REGISTRY[i];
      if (!document.body.contains(inst.select)) {
        if (OPEN === inst) closeOpen();
        if (inst.menu.parentNode) inst.menu.parentNode.removeChild(inst.menu);
        REGISTRY.splice(i, 1);
      }
    }
  }

  function mountAll(root) {
    prune();
    var scope = root && root.querySelectorAll ? root : document;
    var nodes = scope.querySelectorAll('select[data-at-searchable-material]');
    for (var i = 0; i < nodes.length; i++) {
      if (nodes[i].getAttribute('data-at-ss-mounted') !== '1') {
        mount(nodes[i]);
      }
    }
  }

  /** Undo the wrapper on a *cloned* subtree so it can be re-mounted cleanly (no duplicate triggers). */
  function unwrap(root) {
    if (!root || !root.querySelectorAll) return;
    var wraps = root.querySelectorAll('[data-at-ss-wrap]');
    for (var i = 0; i < wraps.length; i++) {
      var w = wraps[i];
      var sel = w.querySelector('select');
      if (!sel) {
        w.parentNode.removeChild(w);
        continue;
      }
      sel.removeAttribute('data-at-ss-mounted');
      sel.removeAttribute('tabindex');
      sel.classList.remove('at-ss-native');
      w.parentNode.replaceChild(sel, w);
    }
  }

  function refresh(select) {
    if (!select) return;
    if (select.__atSs) {
      select.dispatchEvent(new global.CustomEvent('at-ss-sync'));
    } else {
      mount(select);
    }
  }

  global.AtSearchableMaterialSelect = { mount: mount, mountAll: mountAll, unwrap: unwrap, refresh: refresh, close: closeOpen, count: function () { prune(); return REGISTRY.length; } };
})(window);
