/**
 * Checkout — collapsible delivery address and slot pickers (summary always visible).
 */
(function () {
  'use strict';

  function $(sel, root) {
    return (root || document).querySelector(sel);
  }
  function $$(sel, root) {
    return Array.prototype.slice.call((root || document).querySelectorAll(sel));
  }

  function setPickExpanded(pick, expanded) {
    if (!pick) return;
    pick.classList.toggle('is-expanded', expanded);
    pick.setAttribute('data-collapsed', expanded ? 'false' : 'true');
    var panel = $('[data-checkout-pick-panel]', pick);
    var expandRow = $('[data-checkout-pick-expand]', pick);
    var kind = pick.getAttribute('data-checkout-pick') || '';
    $$('[data-checkout-pick-toggle]', pick).forEach(function (btn) {
      btn.setAttribute('aria-expanded', expanded ? 'true' : 'false');
    });
    if (kind) {
      $$('[data-checkout-pick-target="' + kind + '"]').forEach(function (btn) {
        btn.setAttribute('aria-expanded', expanded ? 'true' : 'false');
      });
    }
    if (panel) {
      if (expanded) {
        panel.removeAttribute('hidden');
      } else {
        panel.setAttribute('hidden', '');
      }
    }
    if (expandRow) {
      expandRow.hidden = expanded;
    }
  }

  function syncAddressSummary(pick) {
    var summary = $('[data-checkout-address-summary]', pick);
    var bodyHost = summary ? $('[data-checkout-pick-summary-body]', summary) : null;
    var titleHost = summary ? $('[data-checkout-pick-summary-title]', summary) : null;
    var sel = document.querySelector('input[name="address_id"][form="checkout-form"]:checked');
    if (!bodyHost || !sel) return;
    var card = sel.closest('.at-addr-card');
    if (!card) return;
    var srcBody = $('.at-addr-card__body', card);
    if (srcBody) {
      bodyHost.innerHTML = srcBody.innerHTML;
    }
    if (titleHost) {
      var srcTitle = $('.at-addr-card__title', card);
      var label = srcTitle ? srcTitle.cloneNode(true) : null;
      if (label) {
        $$('.at-badge', label).forEach(function (b) {
          if (/^default$/i.test((b.textContent || '').trim())) return;
          b.remove();
        });
        titleHost.innerHTML = '';
        titleHost.appendChild(label);
        var selBadge = document.createElement('span');
        selBadge.className = 'at-badge at-badge--success';
        selBadge.textContent = 'Selected';
        titleHost.appendChild(document.createTextNode(' '));
        titleHost.appendChild(selBadge);
      }
    }
  }

  function syncSlotSummary(pick) {
    var summary = $('[data-checkout-slot-summary]', pick);
    if (!summary) return;
    var dayEl = $('[data-checkout-slot-day]', summary);
    var windowEl = $('[data-checkout-slot-window]', summary);
    var nameEl = $('[data-checkout-slot-name]', summary);
    var checked = document.querySelector('input[name="delivery_slot"][form="checkout-form"]:checked');
    if (!checked) return;
    var card = checked.closest('.at-slot-card');
    if (!card) return;
    var group = card.closest('.at-slot-group');
    if (group) {
      var day = $('.at-slot-group__day', group);
      var date = $('.at-slot-group__date', group);
      var head = '';
      if (day) head += day.textContent.trim();
      if (date) head += (head ? ' ' : '') + date.textContent.trim();
      if (dayEl) dayEl.textContent = head;
    }
    var win = $('.at-slot-card__window', card);
    if (windowEl && win) windowEl.textContent = win.textContent.trim();
    var meta = $('.at-slot-card__meta', card);
    if (nameEl) {
      if (meta && meta.textContent.trim()) {
        nameEl.textContent = meta.textContent.replace(/\s*·\s*/g, ' · ').trim();
        nameEl.hidden = false;
      } else {
        nameEl.textContent = '';
        nameEl.hidden = true;
      }
    }
  }

  function initPick(pick) {
    var startOpen = pick.getAttribute('data-checkout-pick-open') === '1';
    setPickExpanded(pick, startOpen);

    function togglePick() {
      setPickExpanded(pick, !pick.classList.contains('is-expanded'));
    }
    $$('[data-checkout-pick-toggle]', pick).forEach(function (btn) {
      btn.addEventListener('click', togglePick);
    });
    var kind = pick.getAttribute('data-checkout-pick') || '';
    if (kind) {
      $$('[data-checkout-pick-target="' + kind + '"]').forEach(function (btn) {
        btn.addEventListener('click', togglePick);
      });
    }
    $$('[data-checkout-pick-close]', pick).forEach(function (btn) {
      btn.addEventListener('click', function () {
        setPickExpanded(pick, false);
      });
    });

    if (kind === 'address') {
      syncAddressSummary(pick);
    } else if (kind === 'slot') {
      syncSlotSummary(pick);
    }
  }

  document.addEventListener('change', function (e) {
    var t = e.target;
    if (!t || !t.matches) return;
    if (t.matches('input[name="address_id"][form="checkout-form"]')) {
      var pick = document.querySelector('[data-checkout-pick="address"]');
      if (pick) syncAddressSummary(pick);
    }
    if (t.matches('input[name="delivery_slot"][form="checkout-form"]')) {
      var slotPick = document.querySelector('[data-checkout-pick="slot"]');
      if (slotPick) syncSlotSummary(slotPick);
    }
  });

  document.addEventListener('DOMContentLoaded', function () {
    $$('[data-checkout-pick]').forEach(initPick);
  });
})();