(function () {
  'use strict';

  document.addEventListener('DOMContentLoaded', function () {
    var root = document.querySelector('.meta-marketing');
    if (!root) return;

    var desktopToggle = document.getElementById('vt-rail-toggle');
    var mobileToggle = document.getElementById('vt-mobile-rail-btn');
    var backdrop = document.getElementById('vt-mod-backdrop');

    if (desktopToggle) {
      desktopToggle.addEventListener('click', function () {
        if (window.innerWidth < 1024) {
          root.classList.remove('is-mobile-rail-open');
          if (mobileToggle) mobileToggle.setAttribute('aria-expanded', 'false');
          return;
        }
        var collapsed = root.classList.toggle('is-rail-collapsed');
        desktopToggle.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
      });
    }

    if (mobileToggle) {
      mobileToggle.addEventListener('click', function () {
        var open = root.classList.toggle('is-mobile-rail-open');
        mobileToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
      });
    }

    if (backdrop) {
      backdrop.addEventListener('click', function () {
        root.classList.remove('is-mobile-rail-open');
        if (mobileToggle) mobileToggle.setAttribute('aria-expanded', 'false');
      });
    }

    document.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape' && root.classList.contains('is-mobile-rail-open')) {
        root.classList.remove('is-mobile-rail-open');
        if (mobileToggle) mobileToggle.setAttribute('aria-expanded', 'false');
      }
    });

    root.querySelectorAll('.vt-nav-group-btn').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var group = btn.closest('.vt-nav-group');
        if (!group) return;
        var collapsed = group.classList.toggle('is-collapsed');
        btn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
      });
    });

    root.querySelectorAll('[data-kpi-info-toggle]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var card = btn.closest('.vt-kpi-card');
        var note = card ? card.querySelector('.vt-kpi-note') : null;
        if (!note) return;
        var open = note.hasAttribute('hidden');
        if (open) {
          note.removeAttribute('hidden');
          btn.setAttribute('aria-expanded', 'true');
        } else {
          note.setAttribute('hidden', '');
          btn.setAttribute('aria-expanded', 'false');
        }
      });
    });

    root.querySelectorAll('[data-pc-toggle-token]').forEach(function (btn) {
      var input = document.getElementById(btn.getAttribute('data-pc-toggle-token'));
      if (!input) return;

      input.addEventListener('input', function () {
        delete input.dataset.pcAutoFilled;
      });

      btn.addEventListener('click', function () {
        var isHidden = input.type === 'password';
        if (!isHidden) {
          input.type = 'password';
          btn.textContent = 'Show';
          btn.setAttribute('aria-pressed', 'false');
          if (input.dataset.pcAutoFilled === '1') {
            input.value = '';
            delete input.dataset.pcAutoFilled;
          }
          return;
        }

        if (input.value === '' && btn.getAttribute('data-pc-has-token') === '1') {
          var revealUrl = btn.getAttribute('data-pc-reveal-url') || '';
          var channel = btn.getAttribute('data-pc-channel') || '';
          var csrfMeta = root.getAttribute('data-csrf-token') || '';
          if (!revealUrl || !channel) return;

          btn.disabled = true;
          btn.textContent = 'Loading…';
          var body = new URLSearchParams({
            _csrf_token: csrfMeta,
            meta_action: 'reveal_channel_token',
            channel: channel
          });
          fetch(revealUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
              'Content-Type': 'application/x-www-form-urlencoded',
              Accept: 'application/json'
            },
            body: body.toString()
          }).then(function (r) {
            return r.json().then(function (d) {
              if (!r.ok || !d || !d.ok || !d.token) {
                throw new Error((d && d.message) || 'Could not reveal saved token.');
              }
              input.value = d.token;
              input.dataset.pcAutoFilled = '1';
              input.type = 'text';
              btn.textContent = 'Hide';
              btn.setAttribute('aria-pressed', 'true');
            });
          }).catch(function () {
            btn.textContent = 'Show';
            btn.setAttribute('aria-pressed', 'false');
          }).finally(function () {
            btn.disabled = false;
          });
          return;
        }

        input.type = 'text';
        btn.textContent = 'Hide';
        btn.setAttribute('aria-pressed', 'true');
      });
    });

    root.querySelectorAll('[data-pc-test-form]').forEach(function (form) {
      form.addEventListener('submit', function () {
        var btn = form.querySelector('[data-pc-test-submit]');
        if (btn) {
          btn.disabled = true;
          btn.textContent = 'Sending…';
        }
      });
    });

    root.querySelectorAll('[data-pc-card]').forEach(function (card) {
      var channel = card.getAttribute('data-pc-card');
      var modeSel = document.getElementById(channel + '-tracking-mode');
      if (!modeSel) return;
      function syncMode() {
        var isTest = modeSel.value === 'test';
        card.querySelectorAll('[data-pc-test-section]').forEach(function (sec) {
          sec.hidden = !isTest;
        });
      }
      modeSel.addEventListener('change', syncMode);
      syncMode();
    });
  });
})();
