(function ($) {
  'use strict';

  function relativeTime(iso) {
    if (!iso) return '';
    var t = new Date(iso.replace(' ', 'T'));
    if (isNaN(t.getTime())) return iso;
    var sec = Math.floor((Date.now() - t.getTime()) / 1000);
    if (sec < 60) return 'Just now';
    if (sec < 3600) return Math.floor(sec / 60) + 'm ago';
    if (sec < 86400) return Math.floor(sec / 3600) + 'h ago';
    return Math.floor(sec / 86400) + 'd ago';
  }

  function postNotificationAction(pollUrl, csrf, data, done) {
    $.ajax({
      url: pollUrl,
      method: 'POST',
      data: $.extend({ _csrf_token: csrf }, data),
      dataType: 'json'
    }).done(done);
  }

  function initAdminNotifications() {
    var $root = $('#at-admin-notifications');
    if (!$root.length) return;

    var pollUrl = $root.data('poll-url');
    var csrf = $root.data('csrf');
    var $badge = $('#at-admin-notifications-badge');
    var $list = $('#at-admin-notifications-list');
    var $panel = $('#at-admin-notifications-panel');
    var $toggle = $('#at-admin-notifications-toggle');
    var pollMs = 45000;
    var timer = null;
    var open = false;
    var cachedItems = [];
    var ignoreNextDocClick = false;

    function renderItems(items) {
      if (!items || !items.length) {
        $list.html('<p class="text-sm at-muted p-4">No notifications.</p>');
        return;
      }
      function esc(s) { return $('<div>').text(s || '').html(); }
      var bellSvg = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M6 17V11a6 6 0 0 1 12 0v6l1.5 2h-15L6 17z"/><path d="M10 21h4"/></svg>';
      var chatSvg = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M4 5h16v11H9l-5 4V5z"/></svg>';
      var html = '<ul>';
      items.forEach(function (it) {
        var unread = !it.is_read;
        var paymentPending = it.event_kind === 'payment_pending';
        var icon = it.event_kind === 'customer_reply' ? chatSvg : bellSvg;
        html += '<li><a class="at-admin-notif-card at-admin-notif-card--compact at-focusable' + (unread ? ' is-unread' : '') + (paymentPending ? ' is-payment-pending' : '') + '" href="' + esc(it.href || '#') + '" data-notification-id="' + (parseInt(it.id, 10) || '') + '">';
        html += '<span class="at-admin-notif-card__icon" aria-hidden="true">' + icon + '</span>';
        html += '<span class="at-admin-notif-card__body">';
        html += '<span class="at-admin-notif-card__title-row"><span class="at-admin-notif-card__title">' + esc(it.title) + '</span>';
        if (unread) html += '<span class="at-admin-notif-card__dot" aria-label="Unread"></span>';
        html += '</span>';
        if (paymentPending) html += '<strong class="at-admin-notif-card__warning">' + esc(it.warning) + '</strong>';
        html += '<span class="at-admin-notif-card__desc">' + esc(it.body) + '</span>';
        html += '<span class="at-admin-notif-card__foot">';
        if (paymentPending) html += '<span class="at-admin-notif-card__action">View Pending Order</span> · ';
        if (it.ticket_number) html += '<span class="font-mono">' + esc(it.ticket_number) + '</span> · ';
        if (it.customer_name) html += esc(it.customer_name) + ' · ';
        html += esc(it.relative_time || relativeTime(it.created_at || ''));
        html += '</span></span></a></li>';
      });
      html += '</ul>';
      $list.html(html);
    }

    function setBadge(n) {
      n = parseInt(n, 10) || 0;
      if (n <= 0) {
        $badge.addClass('hidden').text('0');
        return;
      }
      $badge.removeClass('hidden').text(n > 99 ? '99+' : String(n));
    }

    function closePanel() {
      open = false;
      $panel.removeClass('is-open');
      $toggle.attr('aria-expanded', 'false');
    }

    function openPanel() {
      open = true;
      $panel.addClass('is-open');
      $toggle.attr('aria-expanded', 'true');
      renderItems(cachedItems);
    }

    function refresh() {
      if (document.hidden || !pollUrl) return;
      $.getJSON(pollUrl).done(function (res) {
        if (res && res.success && res.data) {
          setBadge(res.data.unread);
          cachedItems = res.data.items || [];
          if (open) renderItems(cachedItems);
        }
      });
    }

    function startPoll() {
      if (timer) clearInterval(timer);
      timer = setInterval(refresh, pollMs);
    }

    $toggle.on('click', function (e) {
      e.preventDefault();
      e.stopPropagation();
      ignoreNextDocClick = true;
      if (open) {
        closePanel();
      } else {
        openPanel();
        refresh();
      }
    });

    $(document).on('click', function () {
      if (ignoreNextDocClick) {
        ignoreNextDocClick = false;
        return;
      }
      if (open) closePanel();
    });

    $(document).on('keydown', function (e) {
      if (e.key === 'Escape' && open) {
        closePanel();
      }
    });

    $list.on('click', 'a[data-notification-id]', function () {
      var id = $(this).data('notification-id');
      if (!id) return;
      postNotificationAction(pollUrl, csrf, { action: 'mark_read', notification_id: id });
    });

    $('#at-admin-notifications-mark-all').on('click', function (e) {
      e.preventDefault();
      postNotificationAction(pollUrl, csrf, { action: 'mark_all_read' }, function (res) {
        if (res && res.success) {
          setBadge(0);
          cachedItems = (cachedItems || []).map(function (it) {
            it.is_read = true;
            return it;
          });
          renderItems(cachedItems);
        }
      });
    });

    document.addEventListener('visibilitychange', function () {
      if (!document.hidden) refresh();
    });

    refresh();
    startPoll();
  }

  function initNotificationCenter() {
    var $center = $('#at-notification-center');
    if (!$center.length) return;
    var pollUrl = $center.data('poll-url');
    var csrf = $center.data('csrf');

    $center.on('click', 'a[data-notification-id]', function (e) {
      var id = $(this).data('notification-id');
      var href = $(this).attr('href');
      if (!id || !href || !pollUrl) return;
      e.preventDefault();
      postNotificationAction(pollUrl, csrf, { action: 'mark_read', notification_id: id }, function () {
        window.location.href = href;
      });
    });
  }

  function initSecretCredentialToggles() {
    $(document).on('click', '[data-secret-toggle]', function () {
      var $btn = $(this);
      var id = $btn.attr('aria-controls');
      var $input = id ? $('#' + id) : $btn.closest('.at-secret-input-wrap').find('.at-secret-input');
      if (!$input.length) return;
      var show = $input.attr('type') === 'password';
      $input.attr('type', show ? 'text' : 'password');
      $btn.attr('aria-pressed', show ? 'true' : 'false');
      $btn.attr('aria-label', show ? 'Hide value' : 'Show value');
    });
  }

  function slugifyAscii(text) {
    var s = (text || '').toString().trim();
    if (!s) return '';
    if (s.normalize) {
      s = s.normalize('NFKD').replace(/[\u0300-\u036f]/g, '');
    }
    s = s.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').replace(/-+/g, '-');
    return s.substring(0, 191);
  }

  function needsServerSlug(text) {
    return /[^\u0000-\u007f]/.test(text || '');
  }

  function initAdminSlugSync() {
    $('[data-at-admin-slug]').each(function () {
      var $form = $(this);
      var apiUrl = $form.attr('data-slug-api') || '';
      $form.find('[data-at-slug-group]').each(function () {
        var $group = $(this);
        var $source = $($group.data('source'));
        var $target = $($group.data('target'));
        var $manual = $($group.data('manual'));
        var $preview = $group.data('preview') ? $($group.data('preview')) : null;
        var previewPrefix = $group.data('previewPrefix') || $group.data('preview-prefix') || '';
        if (!$source.length || !$target.length || !$manual.length) return;

        var debounceTimer = null;
        var slugManual = $manual.val() === '1';

        function setManual(isManual) {
          slugManual = isManual;
          $manual.val(isManual ? '1' : '0');
        }

        function updatePreview() {
          if (!$preview || !$preview.length) return;
          var s = ($target.val() || '').trim();
          $preview.text(previewPrefix + (s ? slugifyAscii(s) : '…'));
        }

        function applySlug(val) {
          if (slugManual) return;
          $target.val(val || '');
          updatePreview();
        }

        function syncFromSource() {
          if (slugManual) return;
          var t = $source.val() || '';
          if (needsServerSlug(t) && apiUrl) {
            clearTimeout(debounceTimer);
            debounceTimer = setTimeout(function () {
              $.getJSON(apiUrl, { name: t }).done(function (res) {
                if (res && res.success && res.data && !slugManual) {
                  applySlug(res.data.slug || '');
                }
              });
            }, 200);
          } else {
            applySlug(slugifyAscii(t));
          }
        }

        $source.on('input paste', function () {
          setTimeout(syncFromSource, 0);
        });

        $target.on('input', function () {
          var v = ($target.val() || '').trim();
          if (v === '') {
            setManual(false);
            syncFromSource();
          } else {
            setManual(true);
          }
          updatePreview();
        });

        if ($manual.val() === '1') {
          slugManual = true;
        }
        if (!$target.val().trim() && ($source.val() || '').trim()) {
          syncFromSource();
        } else {
          updatePreview();
        }
      });
    });
  }

  function dismissAdminFlash($flash) {
    if (!$flash.length || $flash.hasClass('is-dismissed')) {
      return;
    }
    $flash.addClass('is-dismissed');
    $flash.one('animationend', function () {
      $flash.remove();
      var $wrap = $('[data-at-admin-flashes]');
      if ($wrap.length && $wrap.children('.at-admin-flash').length === 0) {
        $wrap.remove();
      }
    });
  }

  function initAdminFlashDismiss() {
    $(document).on('click', '.at-admin-flash__close', function () {
      dismissAdminFlash($(this).closest('.at-admin-flash'));
    });
    $('[data-at-admin-flash-autodismiss]').each(function () {
      var $flash = $(this);
      var ms = parseInt($flash.attr('data-at-admin-flash-autodismiss'), 10);
      if (!ms || ms < 1000) {
        return;
      }
      window.setTimeout(function () {
        dismissAdminFlash($flash);
      }, ms);
    });
  }

  function initAdminSkuFill() {
    $(document).on('click', '[data-at-fill-sku]', function () {
      var sku = $(this).attr('data-at-fill-sku') || '';
      if (sku) {
        $('#sku').val(sku).trigger('focus');
      }
    });
  }

  /** Hidden tab panels use display:none; required fields there block submit with no visible hint. */
  function initAdminTabbedFormValidation() {
    $('form[data-at-admin-tabbed-form]').on('submit', function () {
      var $form = $(this);
      $form.find('[data-admin-panel].hidden').find('input, select, textarea').each(function () {
        this.required = false;
      });
    });
  }

  function initProductEditValidation() {
    var $root = $('[data-at-product-edit]');
    var $form = $('#at-product-edit-form');
    if (!$root.length || !$form.length) {
      return;
    }
    var raw = $form.attr('data-at-validation-issues');
    if (!raw) {
      return;
    }
    var issues;
    try {
      issues = JSON.parse(raw);
    } catch (e) {
      return;
    }
    if (!issues || !issues.length) {
      return;
    }

    function openTab(tabId) {
      var $btn = $root.find('[data-admin-tab="' + tabId + '"]').first();
      if ($btn.length) {
        $btn.trigger('click');
      }
    }

    function markInvalid($el) {
      if (!$el || !$el.length) {
        return;
      }
      $el.addClass('at-input--error').attr('aria-invalid', 'true');
    }

    function focusIssue(issue) {
      if (!issue) {
        return;
      }
      openTab(issue.tab || 'general');
      var anchor = issue.anchor || '';
      var $target = anchor ? $root.find(anchor).first() : $();
      if (!$target.length && issue.field) {
        $target = $root.find('[data-validation-field="' + issue.field + '"]').first();
      }
      if ($target.length) {
        var $focus = $target.is('input, select, textarea, button') ? $target : $target.find('input, select, textarea').filter(':visible').first();
        if ($focus.length) {
          markInvalid($focus);
          $focus.trigger('focus');
        } else {
          markInvalid($target);
        }
        if ($target[0] && $target[0].scrollIntoView) {
          $target[0].scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        }
      }
    }

    issues.forEach(function (issue) {
      if (issue.anchor) {
        var $anchor = $root.find(issue.anchor).first();
        if ($anchor.length) {
          markInvalid($anchor.is('input, select, textarea') ? $anchor : $anchor.find('input, select, textarea').first());
        }
      }
    });

    openTab(issues[0].tab || 'general');
    window.setTimeout(function () {
      focusIssue(issues[0]);
    }, 80);

    $root.on('click', '[data-at-validation-fix]', function () {
      var $btn = $(this);
      focusIssue({
        tab: $btn.attr('data-validation-tab'),
        anchor: $btn.attr('data-validation-anchor'),
        field: $btn.attr('data-validation-field')
      });
    });

    $form.on('input change', 'input, select, textarea', function () {
      var $el = $(this);
      $el.removeClass('at-input--error').removeAttr('aria-invalid');
    });
  }

  function initProductInlineReorder($root) {
    var $tbody = $root.find('[data-at-product-reorder-body]');
    if (!$tbody.length) {
      return null;
    }
    var rowSel = '[data-at-product-reorder-row]';
    var dragKey = null;

    function ensureRowKeys() {
      $tbody.find(rowSel).each(function () {
        var $row = $(this);
        if (!$row.attr('data-at-product-reorder-key')) {
          $row.attr('data-at-product-reorder-key', 'r' + Math.random().toString(36).slice(2, 11));
        }
      });
    }

    function syncUi() {
      ensureRowKeys();
      var $rows = $tbody.find(rowSel);
      $rows.each(function (i) {
        var $row = $(this);
        $row.find('[data-at-product-reorder-seq]').text(i + 1);
        var isFirst = i === 0;
        var isLast = i === $rows.length - 1;
        $row.find('[data-at-product-reorder-up]').prop('disabled', isFirst).attr('aria-disabled', isFirst ? 'true' : 'false');
        $row.find('[data-at-product-reorder-down]').prop('disabled', isLast).attr('aria-disabled', isLast ? 'true' : 'false');
      });
    }

    function moveRow($row, direction) {
      if (direction < 0) {
        var $prev = $row.prev(rowSel);
        if ($prev.length) {
          $prev.before($row);
        }
      } else {
        var $next = $row.next(rowSel);
        if ($next.length) {
          $next.after($row);
        }
      }
      syncUi();
    }

    $root.on('click', '[data-at-product-reorder-up]', function () {
      moveRow($(this).closest(rowSel), -1);
    });
    $root.on('click', '[data-at-product-reorder-down]', function () {
      moveRow($(this).closest(rowSel), 1);
    });

    $tbody.on('dragstart', '[data-at-product-reorder-drag-handle]', function (e) {
      var $row = $(this).closest(rowSel);
      ensureRowKeys();
      dragKey = $row.attr('data-at-product-reorder-key');
      if (e.originalEvent && e.originalEvent.dataTransfer) {
        e.originalEvent.dataTransfer.effectAllowed = 'move';
        e.originalEvent.dataTransfer.setData('text/plain', dragKey || '');
      }
      $row.addClass('is-dragging');
      $tbody.addClass('is-reorder-dragging');
    });
    $tbody.on('dragend', '[data-at-product-reorder-drag-handle]', function () {
      $(this).closest(rowSel).removeClass('is-dragging');
      $tbody.removeClass('is-reorder-dragging');
      dragKey = null;
    });
    $tbody.on('dragover', rowSel, function (e) {
      e.preventDefault();
      if (e.originalEvent && e.originalEvent.dataTransfer) {
        e.originalEvent.dataTransfer.dropEffect = 'move';
      }
    });
    $tbody.on('drop', rowSel, function (e) {
      e.preventDefault();
      var targetKey = $(this).attr('data-at-product-reorder-key');
      if (!dragKey || !targetKey || dragKey === targetKey) {
        return;
      }
      var $drag = $tbody.find('[data-at-product-reorder-key="' + dragKey + '"]');
      var $target = $tbody.find('[data-at-product-reorder-key="' + targetKey + '"]');
      if (!$drag.length || !$target.length) {
        return;
      }
      if ($drag.index() < $target.index()) {
        $target.after($drag);
      } else {
        $target.before($drag);
      }
      syncUi();
    });

    $root.on('keydown', '[data-at-product-reorder-up], [data-at-product-reorder-down]', function (e) {
      if (e.key !== 'Enter' && e.key !== ' ') {
        return;
      }
      e.preventDefault();
      $(this).trigger('click');
    });

    syncUi();

    return { syncUi: syncUi, clearRowKey: function ($row) { $row.removeAttr('data-at-product-reorder-key'); } };
  }

  function initAdminProductDynamicRows() {
    var $form = $('form[data-at-product-form]');
    if (!$form.length) return;

    var variantReorder = initProductInlineReorder($('[data-at-product-variant-reorder]'));
    var attributeReorder = initProductInlineReorder($('[data-at-product-attribute-reorder]'));

    $form.on('click', '[data-at-add-variant]', function () {
      var $tbody = $('#at-variant-rows');
      var $proto = $tbody.find('[data-at-variant-row]').first();
      if (!$proto.length) return;
      var $row = $proto.clone();
      $row.removeAttr('data-at-product-reorder-key').removeClass('is-dragging');
      $row.find('input').each(function () {
        var $el = $(this);
        if ($el.attr('name') === 'variant_id[]') {
          $el.val('');
        } else if ($el.attr('type') === 'number') {
          var n = $el.attr('name');
          $el.val(n === 'variant_low[]' ? '5' : n === 'variant_stock[]' ? '0' : n === 'variant_max[]' ? '20' : n === 'variant_min[]' ? '1' : '');
        } else {
          $el.val('');
        }
      });
      $tbody.append($row);
      if (variantReorder) {
        variantReorder.syncUi();
      }
    });

    $form.on('click', '[data-at-remove-variant]', function () {
      var $tbody = $('#at-variant-rows');
      var $rows = $tbody.find('[data-at-variant-row]');
      if ($rows.length <= 1) {
        $rows.first().find('input').each(function () {
          var $el = $(this);
          if ($el.attr('name') === 'variant_id[]') {
            $el.val('');
          } else if ($el.attr('type') === 'number') {
            var n = $el.attr('name');
            $el.val(n === 'variant_low[]' ? '5' : n === 'variant_max[]' ? '20' : n === 'variant_min[]' ? '1' : '0');
          } else {
            $el.val('');
          }
        });
        if (variantReorder) {
          variantReorder.syncUi();
        }
        return;
      }
      $(this).closest('[data-at-variant-row]').remove();
      if (variantReorder) {
        variantReorder.syncUi();
      }
    });

    $form.on('click', '[data-at-add-attribute]', function () {
      var $wrap = $('#at-attribute-rows');
      var $proto = $wrap.find('[data-at-attribute-row]').first();
      if (!$proto.length) return;
      var $row = $proto.clone();
      $row.removeAttr('data-at-product-reorder-key').removeClass('is-dragging');
      $row.find('input').val('');
      $wrap.append($row);
      if (attributeReorder) {
        attributeReorder.syncUi();
      }
    });

    $form.on('click', '[data-at-remove-attribute]', function () {
      var $wrap = $('#at-attribute-rows');
      var $rows = $wrap.find('[data-at-attribute-row]');
      if ($rows.length <= 1) {
        $rows.first().find('input').val('');
        if (attributeReorder) {
          attributeReorder.syncUi();
        }
        return;
      }
      $(this).closest('[data-at-attribute-row]').remove();
      if (attributeReorder) {
        attributeReorder.syncUi();
      }
    });

    function unwrapSearchableSelect($row) {
      if (window.AtSearchableMaterialSelect && $row.length) {
        window.AtSearchableMaterialSelect.unwrap($row[0]);
      }
    }

    $form.on('click', '[data-at-add-ingredient]', function () {
      var $wrap = $('#at-ingredient-rows');
      var $proto = $wrap.find('[data-at-ingredient-row]').first();
      if (!$proto.length) return;
      var $row = $proto.clone();
      unwrapSearchableSelect($row);
      $row.find('input').val('');
      $row.find('select').prop('selectedIndex', 0);
      $row.find('[data-at-ingredient-flag]').remove();
      $row.find('[data-at-ing-rate-display]').text('—');
      $row.find('[data-at-ing-cost-preview]').text('—');
      $wrap.append($row);
      if (window.AtSearchableMaterialSelect) {
        window.AtSearchableMaterialSelect.mountAll($row[0]);
      }
      if (window.atPricingRecipePreviewSync) {
        window.atPricingRecipePreviewSync();
      }
    });

    $form.on('click', '[data-at-remove-ingredient]', function () {
      var $wrap = $('#at-ingredient-rows');
      var $rows = $wrap.find('[data-at-ingredient-row]');
      if ($rows.length <= 1) {
        $rows.first().find('input').val('');
        $rows.first().find('select').prop('selectedIndex', 0);
        $rows.first().find('[data-at-ingredient-flag]').remove();
        return;
      }
      $(this).closest('[data-at-ingredient-row]').remove();
      if (window.atPricingRecipePreviewSync) {
        window.atPricingRecipePreviewSync();
      }
    });
  }

  function initUnifiedProductIngredients() {
    var $managed = $('[data-at-ingredients-managed]');
    var $panel = $('[data-at-product-pricing-panel]');
    if (!$managed.length && !$panel.length) return;

    var $rowsWrap = $('#at-ingredient-rows');

    function materialOptionLabel(mid) {
      var $opt = $managed.find('[data-at-ingredients-add-select] option[value="' + mid + '"]');
      if ($opt.length) return $opt.text();
      $opt = $panel.find('[data-at-ing-material] option[value="' + mid + '"]').first();
      return $opt.length ? $opt.text() : '#' + mid;
    }

    function appendChip(mid) {
      mid = String(mid || '');
      if (!mid || mid === '0') return;
      if ($managed.find('[data-at-ingredient-chip][data-material-id="' + mid + '"]').length) return;
      var $chip = $(
        '<span class="at-ingredient-chip" data-at-ingredient-chip data-material-id="' + mid + '">' +
          '<input type="hidden" name="ing_lineup[]" value="' + mid + '">' +
          '<span class="at-ingredient-chip__moves" aria-hidden="true">' +
            '<button type="button" class="at-ingredient-chip__move at-focusable" data-at-ingredient-chip-up type="button">↑</button>' +
            '<button type="button" class="at-ingredient-chip__move at-focusable" data-at-ingredient-chip-down type="button">↓</button>' +
          '</span>' +
          '<span class="at-ingredient-chip__label"></span>' +
          '<button type="button" class="at-ingredient-chip__remove at-focusable" data-at-ingredient-chip-remove type="button">×</button>' +
        '</span>'
      );
      $chip.find('.at-ingredient-chip__label').text(materialOptionLabel(mid));
      $chip.attr('draggable', 'true');
      $managed.find('[data-at-ingredients-chips]').append($chip);
      ensureBaseRow(mid);
      syncSimpleMaterialHidden();
      syncSimpleMaterialRate();
      if (window.atPricingSimpleUiSync) window.atPricingSimpleUiSync();
    }
    window.atPricingAppendChip = appendChip;

    function removeChip(mid) {
      $managed.find('[data-at-ingredient-chip][data-material-id="' + mid + '"]').remove();
    }

    function isBaseRow($row) {
      var scope = String($row.find('[name="ing_scope[]"]').val() || '');
      return scope === '' || scope === '0';
    }

    function rowHasCosting($row) {
      var q = $.trim($row.find('[data-at-ing-qty]').val() || '');
      return q !== '' && parseFloat(q) > 0;
    }

    function findBaseRows(mid) {
      return $rowsWrap.find('[data-at-ingredient-row]').filter(function () {
        var $row = $(this);
        return isBaseRow($row) && String($row.find('[data-at-ing-material]').val()) === String(mid);
      });
    }

    function ensureBaseRow(mid) {
      if (!$rowsWrap.length) return;
      if (findBaseRows(mid).length) return;
      var $proto = $rowsWrap.find('[data-at-ingredient-row]').first();
      if (!$proto.length) return;
      var $row = $proto.clone();
      if (window.AtSearchableMaterialSelect && $row.length) {
        window.AtSearchableMaterialSelect.unwrap($row[0]);
      }
      $row.attr('data-at-ing-scope', '0');
      $row.find('input').val('');
      $row.find('select').prop('selectedIndex', 0);
      $row.find('[data-at-ingredient-flag]').remove();
      $row.find('[data-at-ing-material]').val(String(mid));
      $row.find('[data-at-ing-rate-display]').text('—');
      $row.find('[data-at-ing-cost-preview]').text('—');
      $rowsWrap.append($row);
      if (window.AtSearchableMaterialSelect) {
        window.AtSearchableMaterialSelect.mountAll($row[0]);
      }
      if (window.atPricingRecipePreviewSync) window.atPricingRecipePreviewSync();
      syncSimpleMaterialHidden();
      syncSimpleMaterialRate();
      if (window.atPricingSimpleUiSync) window.atPricingSimpleUiSync();
    }

    function removeBaseRows(mid, skipConfirm) {
      findBaseRows(mid).each(function () {
        var $row = $(this);
        if (!skipConfirm && rowHasCosting($row)) {
          if (!window.confirm('Remove this ingredient and its saved quantities from costing?')) return;
        }
        $row.remove();
      });
      if (window.atPricingRecipePreviewSync) window.atPricingRecipePreviewSync();
    }

    function syncSimpleMaterialHidden() {
      var first = $managed.find('[data-at-ingredient-chip]').first().attr('data-material-id') || '';
      if (!first) {
        var $firstRow = $rowsWrap.find('[data-at-ingredient-row]').first();
        first = $firstRow.find('[data-at-ing-material]').val() || '';
      }
      var $sel = $panel.find('[data-at-simple-material-select]');
      if ($sel.length && first) {
        $sel.val(String(first));
      }
    }

    function reorderHiddenLineup() {
      $managed.find('[data-at-ingredients-chips] [name="ing_lineup[]"]').remove();
      $managed.find('[data-at-ingredient-chip]').each(function () {
        var mid = $(this).attr('data-material-id');
        $('<input type="hidden" name="ing_lineup[]">').val(mid).prependTo($(this));
      });
    }

    if ($managed.length) {
      $managed.on('change', '[data-at-ingredients-add-select]', function () {
        var mid = $(this).val();
        if (!mid) return;
        appendChip(mid);
        $(this).val('');
        reorderHiddenLineup();
        syncSimpleMaterialRate();
        if (window.atPricingSimpleUiSync) window.atPricingSimpleUiSync();
      });

      $managed.on('click', '[data-at-ingredient-chip-remove]', function () {
        var $chip = $(this).closest('[data-at-ingredient-chip]');
        var mid = $chip.attr('data-material-id');
        if (findBaseRows(mid).filter(function () { return rowHasCosting($(this)); }).length) {
          if (!window.confirm('This ingredient has costing quantities. Remove it from Attributes and Cost & pricing?')) return;
        }
        removeBaseRows(mid, true);
        $chip.remove();
        reorderHiddenLineup();
        syncSimpleMaterialHidden();
        syncSimpleMaterialRate();
        if (window.atPricingSimpleUiSync) window.atPricingSimpleUiSync();
      });
    }

    $panel.on('change', '[data-at-ing-material]', function () {
      var $row = $(this).closest('[data-at-ingredient-row]');
      if (!isBaseRow($row)) return;
      var mid = $(this).val();
      if (mid) appendChip(mid);
      reorderHiddenLineup();
      syncSimpleMaterialRate();
      if (window.atPricingSimpleUiSync) window.atPricingSimpleUiSync();
    });

    $panel.on('click', '[data-at-remove-ingredient]', function () {
      var $row = $(this).closest('[data-at-ingredient-row]');
      if (!isBaseRow($row)) return;
      var mid = $row.find('[data-at-ing-material]').val();
      if (mid && rowHasCosting($row)) {
        if (!window.confirm('Remove this ingredient and its costing configuration?')) {
          return false;
        }
      }
      if (mid) removeChip(mid);
      reorderHiddenLineup();
      syncSimpleMaterialHidden();
      syncSimpleMaterialRate();
      if (window.atPricingSimpleUiSync) window.atPricingSimpleUiSync();
    });

    var $addIng = $panel.find('[data-at-add-ingredient]');
    if ($addIng.length) {
      $addIng.off('click.ingsync');
    }

    function syncSimpleMaterialRate() {
      var $wrap = $panel.find('[data-at-simple-material-rate]');
      var $out = $wrap.find('[data-at-simple-material-rate-text]');
      var $edit = $wrap.find('[data-at-edit-material-rate]');
      if (!$out.length) return;
      var mid = $panel.find('[data-at-simple-material-select]').val() || '';
      var $opt = $panel.find('[data-at-ing-material] option[value="' + mid + '"]').first();
      if (!$opt.length) {
        $opt = $managed.find('[data-at-ingredients-add-select] option[value="' + mid + '"]');
      }
      if (!mid || !$opt.length) {
        $out.text('Choose the ingredient in Attributes or the recipe table first.');
        if ($edit.length) $edit.prop('hidden', true);
        return;
      }
      var rate = $opt.attr('data-purchase-rate');
      var unit = $opt.attr('data-purchase-unit') || '';
      var label = ($opt.attr('data-label') || $opt.text()).split('\u2014')[0].trim();
      if (rate) {
        $out.html('Today\u2019s rate: <strong>\u20B9' + parseFloat(rate).toFixed(2) + '/' + unit + '</strong>');
      } else {
        $out.html('Material: <strong>' + label + '</strong>');
      }
      if ($edit.length) $edit.prop('hidden', false);
    }
    window.atPricingSimpleMaterialRateSync = syncSimpleMaterialRate;

    var $chipWrap = $managed.find('[data-at-ingredients-chips]');
    var dragMid = null;
    $chipWrap.on('dragstart', '[data-at-ingredient-chip]', function (e) {
      dragMid = $(this).attr('data-material-id');
      $(this).addClass('is-dragging');
      if (e.originalEvent && e.originalEvent.dataTransfer) {
        e.originalEvent.dataTransfer.effectAllowed = 'move';
      }
    });
    $chipWrap.on('dragend', '[data-at-ingredient-chip]', function () {
      $(this).removeClass('is-dragging');
      dragMid = null;
    });
    $chipWrap.on('dragover', '[data-at-ingredient-chip]', function (e) {
      e.preventDefault();
    });
    $chipWrap.on('drop', '[data-at-ingredient-chip]', function (e) {
      e.preventDefault();
      var targetMid = $(this).attr('data-material-id');
      if (!dragMid || !targetMid || dragMid === targetMid) return;
      var $drag = $chipWrap.find('[data-at-ingredient-chip][data-material-id="' + dragMid + '"]');
      var $target = $chipWrap.find('[data-at-ingredient-chip][data-material-id="' + targetMid + '"]');
      if ($drag.index() < $target.index()) {
        $target.after($drag);
      } else {
        $target.before($drag);
      }
      reorderHiddenLineup();
      syncSimpleMaterialHidden();
    });

    function moveChip($chip, dir) {
      if (!$chip.length) return;
      if (dir < 0) {
        var $prev = $chip.prev('[data-at-ingredient-chip]');
        if ($prev.length) {
          $chip.insertBefore($prev);
        }
      } else {
        var $next = $chip.next('[data-at-ingredient-chip]');
        if ($next.length) {
          $chip.insertAfter($next);
        }
      }
      reorderHiddenLineup();
      syncSimpleMaterialHidden();
    }

    $chipWrap.on('click', '[data-at-ingredient-chip-up]', function (e) {
      e.preventDefault();
      moveChip($(this).closest('[data-at-ingredient-chip]'), -1);
    });
    $chipWrap.on('click', '[data-at-ingredient-chip-down]', function (e) {
      e.preventDefault();
      moveChip($(this).closest('[data-at-ingredient-chip]'), 1);
    });

    syncSimpleMaterialHidden();
    syncSimpleMaterialRate();
    if (window.atPricingSimpleUiSync) window.atPricingSimpleUiSync();
  }

  function initAdminProductPricingPanel() {
    var $panel = $('[data-at-product-pricing-panel]');
    if (!$panel.length) return;
    var $managed = $('[data-at-ingredients-managed]');

    var pricingUnitFamilies = {
      mass: { g: 1, kg: 1000 },
      volume: { ml: 1, litre: 1000 },
      count: { piece: 1, serving: 1 }
    };
    var pricingUnitAliases = {
      gram: 'g', grams: 'g', gm: 'g', gms: 'g',
      kilo: 'kg', kilogram: 'kg', kilograms: 'kg', kgs: 'kg',
      l: 'litre', ltr: 'litre', liter: 'litre', litres: 'litre', liters: 'litre',
      pc: 'piece', pcs: 'piece', pieces: 'piece',
      servings: 'serving', serve: 'serving', serves: 'serving'
    };
    function pricingNormalizeUnit(unit) {
      var u = String(unit || '').toLowerCase().trim();
      if (!u) return '';
      if (pricingUnitAliases[u]) return pricingUnitAliases[u];
      var all = ['g', 'kg', 'ml', 'litre', 'piece', 'serving'];
      return all.indexOf(u) >= 0 ? u : '';
    }
    function pricingUnitFamily(unit) {
      var u = pricingNormalizeUnit(unit);
      if (!u) return null;
      var fam;
      for (fam in pricingUnitFamilies) {
        if (pricingUnitFamilies[fam][u] != null) return fam;
      }
      return null;
    }
    function pricingUnitsConvert(qty, from, to) {
      var f = pricingNormalizeUnit(from);
      var t = pricingNormalizeUnit(to);
      if (!f || !t) return null;
      var famFrom = pricingUnitFamily(f);
      if (famFrom === null || famFrom !== pricingUnitFamily(t)) return null;
      var units = pricingUnitFamilies[famFrom];
      return qty * units[f] / units[t];
    }
    function ingredientCostPreview(rate, rateUnit, qty, unit, wastagePct) {
      if (!(rate > 0) || !(qty > 0) || wastagePct >= 100) return null;
      var qInRate = pricingUnitsConvert(qty, unit, rateUnit);
      if (qInRate === null) return null;
      var purchased = qInRate / (1 - wastagePct / 100);
      return purchased * rate;
    }

    var lineupMaterialCount = function () {
      var ids = {};
      if ($managed.length) {
        $managed.find('[data-at-ingredient-chip]').each(function () {
          var mid = $(this).attr('data-material-id');
          if (mid) ids[mid] = true;
        });
      }
      if (Object.keys(ids).length === 0) {
        $panel.find('[data-at-ingredient-row]').each(function () {
          var $row = $(this);
          var scope = String($row.find('[name="ing_scope[]"]').val() || '');
          if (scope !== '' && scope !== '0') return;
          var mid = $row.find('[data-at-ing-material]').val();
          if (mid) ids[mid] = true;
        });
      }
      return Object.keys(ids).length;
    };

    var syncSimpleEligibility = function () {
      var $toggle = $panel.find('[data-at-simple-mode-toggle]');
      if (!$toggle.length) return;
      var multi = lineupMaterialCount() > 1;
      $panel.find('[data-at-simple-lineup-blocked]').prop('hidden', !multi);
      $toggle.prop('disabled', multi);
      if (multi && $toggle.prop('checked')) {
        $toggle.prop('checked', false);
      }
    };

    var syncSimplePackCosts = function () {
      var simpleOn = $panel.find('[data-at-simple-mode-toggle]').is(':checked');
      if (!simpleOn) return;
      var $sel = $panel.find('[data-at-simple-material-select]');
      var $opt = $sel.find('option:selected');
      var rate = parseFloat($opt.attr('data-purchase-rate') || '');
      var rateUnit = ($opt.attr('data-purchase-unit') || '').toLowerCase();
      var wastRaw = $panel.find('[name="simple_wastage"]').val();
      var wastage = wastRaw === '' || wastRaw == null
        ? parseFloat($panel.find('[data-at-ing-wastage]').first().attr('data-default-wastage') || '0')
        : parseFloat(wastRaw);
      $panel.find('[data-at-pack-ing-cost]').each(function () {
        var $cell = $(this);
        var $tr = $cell.closest('tr');
        var qty = parseFloat($tr.find('input[name*="[qty]"]').val() || '');
        var unit = ($tr.find('select[name*="[qty_unit]"]').val() || '').toLowerCase();
        var cost = ingredientCostPreview(rate, rateUnit, qty, unit, isNaN(wastage) ? 0 : wastage);
        $cell.text(cost === null ? '\u2014' : '\u20B9' + cost.toFixed(2));
      });
    };

    var syncSimpleUi = function () {
      var simpleOn = $panel.find('[data-at-simple-mode-toggle]').is(':checked');
      var advancedOn = $panel.find('[data-at-advanced-pricing-toggle]').is(':checked');
      $panel.find('[data-at-pricing-advanced]').prop('hidden', simpleOn && !advancedOn);
      $panel.find('[data-at-vcost-multiplier-col]').toggleClass('hidden', simpleOn);
      $panel.find('[data-at-vcost-charge-cols]').toggleClass('hidden', simpleOn);
      $panel.find('[data-at-vcost-multiplier-help]').toggleClass('hidden', simpleOn);
      $panel.find('[data-at-pricing-calc-only]').toggleClass('hidden', simpleOn);
      $panel.find('[data-at-pack-ing-cost-col], [data-at-pack-ing-cost]').prop('hidden', !simpleOn);
      $panel.find('.at-pricing-pack').toggleClass('at-pricing-pack--simple', simpleOn);
      syncSimpleEligibility();
      syncSimplePackCosts();
      if (!simpleOn) {
        syncQuantityMultipliers();
      }
    };
    window.atPricingSimpleUiSync = syncSimpleUi;

    var rowRateLabel = function ($opt) {
      if (!$opt.val()) return '\u2014';
      var rate = $opt.attr('data-purchase-rate');
      var unit = $opt.attr('data-purchase-unit') || '';
      return rate ? '\u20B9' + parseFloat(rate).toFixed(2) + '/' + unit : '\u2014';
    };

    var rowCostPreview = function ($row) {
      var $opt = $row.find('[data-at-ing-material] option:selected');
      var rate = parseFloat($opt.attr('data-purchase-rate') || '');
      var rateUnit = ($opt.attr('data-purchase-unit') || '').toLowerCase();
      var qty = parseFloat($row.find('[data-at-ing-qty]').val() || '');
      var unit = ($row.find('[data-at-ing-unit]').val() || '').toLowerCase();
      var wastRaw = $row.find('[data-at-ing-wastage]').val();
      var wastage = wastRaw === '' || wastRaw == null
        ? parseFloat($row.find('[data-at-ing-wastage]').attr('data-default-wastage') || '0')
        : parseFloat(wastRaw);
      return ingredientCostPreview(rate, rateUnit, qty, unit, isNaN(wastage) ? 0 : wastage);
    };

    var formatQtyNum = function (n) {
      if (!(n >= 0) || !isFinite(n)) return '';
      var s = (Math.round(n * 1000) / 1000).toString();
      return s.replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, '');
    };

    var MULT_EPS = 0.00005;
    var recipeMultiplierFamilyBase = { mass: 'g', volume: 'ml', count: 'piece' };

    var formatMultiplierNum = function (n) {
      if (!(n > 0) || !isFinite(n)) return '';
      var rounded = Math.round(n * 1000000) / 1000000;
      var s = rounded.toFixed(6);
      return s.replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, '');
    };

    var ingredientRowsFromDom = function () {
      var rows = [];
      $panel.find('[data-at-ingredient-row]').each(function () {
        var $row = $(this);
        var mid = parseInt($row.find('[data-at-ing-material]').val(), 10);
        if (!mid) return;
        var scope = parseInt($row.find('[name="ing_scope[]"]').val() || '0', 10);
        if (isNaN(scope)) scope = 0;
        rows.push({
          raw_material_id: mid,
          variant_scope: scope,
          qty: $row.find('[data-at-ing-qty]').val(),
          qty_unit: $row.find('[data-at-ing-unit]').val()
        });
      });
      return rows;
    };

    var effectiveIngredientsForVariant = function (ingredientRows, variantId) {
      var byMaterial = {};
      ingredientRows.forEach(function (row) {
        var mid = row.raw_material_id;
        if (!mid) return;
        if (row.variant_scope === variantId) {
          byMaterial[mid] = { variant: row };
        } else if (row.variant_scope === 0) {
          if (!byMaterial[mid]) byMaterial[mid] = {};
          byMaterial[mid].base = row;
        }
      });
      var effective = [];
      Object.keys(byMaterial).forEach(function (mid) {
        var g = byMaterial[mid];
        var row = (g.variant || g.base);
        if (row) effective.push(row);
      });
      return effective;
    };

    var recipeWeightBaseForVariant = function (ingredientRows, variantId) {
      var effective = effectiveIngredientsForVariant(ingredientRows, variantId);
      if (!effective.length) return null;
      var family = null;
      var baseUnit = null;
      var total = 0;
      for (var i = 0; i < effective.length; i++) {
        var row = effective[i];
        var qty = parseFloat(row.qty || '');
        if (!(qty > 0)) return null;
        var unit = pricingNormalizeUnit(row.qty_unit || '');
        if (!unit) return null;
        var fam = pricingUnitFamily(unit);
        if (!fam) return null;
        if (!family) {
          family = fam;
          baseUnit = recipeMultiplierFamilyBase[family];
        } else if (family !== fam) {
          return null;
        }
        var converted = pricingUnitsConvert(qty, unit, baseUnit);
        if (converted === null) return null;
        total += converted;
      }
      if (!(total > 0)) return null;
      return { total: total, family: family };
    };

    var packWeightBaseFromRow = function ($tr) {
      var qty = parseFloat($tr.find('input[name*="[qty]"]').val() || '');
      var unit = pricingNormalizeUnit($tr.find('select[name*="[qty_unit]"]').val() || '');
      if (!(qty > 0) || !unit) return null;
      var fam = pricingUnitFamily(unit);
      if (!fam) return null;
      var baseUnit = recipeMultiplierFamilyBase[fam];
      var converted = pricingUnitsConvert(qty, unit, baseUnit);
      if (converted === null || !(converted > 0)) return null;
      return { total: converted, family: fam };
    };

    var autoMultiplierForPackRow = function (ingredientRows, variantId, $tr) {
      var pack = packWeightBaseFromRow($tr);
      var recipe = recipeWeightBaseForVariant(ingredientRows, variantId);
      if (!pack || !recipe || pack.family !== recipe.family || !(recipe.total > 0)) return null;
      return pack.total / recipe.total;
    };

    var initMultiplierManualState = function ($in, auto) {
      var raw = $.trim($in.val() || '');
      if (raw === '') {
        $in.removeAttr('data-at-multiplier-manual');
        return;
      }
      var stored = parseFloat(raw);
      if (isNaN(stored) || stored <= 0) {
        $in.removeAttr('data-at-multiplier-manual');
        return;
      }
      if (auto !== null && Math.abs(stored - auto) <= MULT_EPS) {
        $in.removeAttr('data-at-multiplier-manual');
      } else {
        $in.attr('data-at-multiplier-manual', '1');
      }
    };

    var quantityMultiplierStateReady = false;
    var syncQuantityMultipliers = function () {
      if ($panel.find('[data-at-simple-mode-toggle]').is(':checked')) return;
      var ingredientRows = ingredientRowsFromDom();
      $panel.find('[data-at-validation-vcost]').each(function () {
        var $tr = $(this);
        var variantId = parseInt($tr.attr('data-at-validation-vcost'), 10);
        if (!variantId) return;
        var $in = $tr.find('input[name*="[recipe_multiplier]"]');
        if (!$in.length) return;
        var auto = autoMultiplierForPackRow(ingredientRows, variantId, $tr);
        if (!quantityMultiplierStateReady) {
          initMultiplierManualState($in, auto);
        }
        var manual = $in.attr('data-at-multiplier-manual') === '1';
        if (!manual && auto !== null) {
          $in.val(formatMultiplierNum(auto));
        }
      });
      quantityMultiplierStateReady = true;
    };
    window.atPricingQuantityMultiplierSync = syncQuantityMultipliers;

    var scopeLabel = function ($row) {
      var scope = String($row.find('[name="ing_scope[]"]').val() || '');
      if (scope === '' || scope === '0') {
        return 'Base recipe total';
      }
      var txt = $.trim($row.find('[name="ing_scope[]"] option:selected').text() || '');
      return (txt || 'Pack ' + scope) + ' total';
    };

    var syncRecipePreview = function () {
      var groups = {};
      var groupOrder = [];
      $panel.find('[data-at-ingredient-row]').each(function () {
        var $row = $(this);
        var $opt = $row.find('[data-at-ing-material] option:selected');
        $row.find('[data-at-ing-rate-display]').text(rowRateLabel($opt));
        $row.find('[data-at-edit-material-rate][data-at-edit-material-rate-source="row"]').prop('hidden', !$opt.val());
        var cost = rowCostPreview($row);
        if (cost === null) {
          $row.find('[data-at-ing-cost-preview]').text('\u2014');
        } else {
          $row.find('[data-at-ing-cost-preview]').text('\u20B9' + cost.toFixed(2));
        }
        var scopeKey = String($row.find('[name="ing_scope[]"]').val() || '0');
        var label = scopeLabel($row);
        if (!groups[scopeKey]) {
          groups[scopeKey] = { label: label, parts: [], cost: 0 };
          groupOrder.push(scopeKey);
        }
        if (cost !== null) {
          groups[scopeKey].cost += cost;
        }
        var qty = parseFloat($row.find('[data-at-ing-qty]').val() || '');
        var unit = $row.find('[data-at-ing-unit]').val() || '';
        if (qty > 0 && unit) {
          groups[scopeKey].parts.push(formatQtyNum(qty) + ' ' + unit);
        }
      });
      var $tfoot = $panel.find('[data-at-recipe-totals-body]');
      $tfoot.find('[data-at-recipe-total-row]').remove();
      var $fallback = $tfoot.find('[data-at-recipe-total-fallback]');
      if (groupOrder.length <= 1) {
        var g0 = groups[groupOrder[0] || '0'];
        if (g0 && g0.cost > 0) {
          $fallback.prop('hidden', false);
          $panel.find('[data-at-recipe-cost-total]').text('\u20B9' + g0.cost.toFixed(2));
          $panel.find('[data-at-recipe-weight-summary]').text(
            g0.parts.length ? '(' + g0.parts.join(' + ') + ')' : ''
          );
        } else {
          $fallback.prop('hidden', false);
          $panel.find('[data-at-recipe-cost-total]').text('\u2014');
          $panel.find('[data-at-recipe-weight-summary]').text('');
        }
      } else {
        $fallback.prop('hidden', true);
        groupOrder.forEach(function (key) {
          var g = groups[key];
          if (!g || (g.cost <= 0 && !g.parts.length)) return;
          var weight = g.parts.length ? '(' + g.parts.join(' + ') + ')' : '';
          var $tr = $(
            '<tr class="at-pricing-recipe-total" data-at-recipe-total-row>' +
              '<td colspan="5"><strong></strong> <span class="at-pricing-hint"></span></td>' +
              '<td class="at-pricing-cell--num"></td><td></td></tr>'
          );
          $tr.find('strong').text(g.label);
          $tr.find('.at-pricing-hint').text(weight);
          $tr.find('.at-pricing-cell--num').text(g.cost > 0 ? '\u20B9' + g.cost.toFixed(2) : '\u2014');
          $tfoot.append($tr);
        });
      }
      syncSimpleEligibility();
      syncQuantityMultipliers();
    };
    window.atPricingRecipePreviewSync = syncRecipePreview;

    $panel.on('change', '[data-at-simple-mode-toggle]', function () {
      var $t = $(this);
      if ($t.is(':checked') && lineupMaterialCount() > 1) {
        $t.prop('checked', false);
        window.alert('Simple setup works for one ingredient only. Remove extra ingredients from Attributes first.');
        return;
      }
      if ($t.is(':checked')) {
        var hasQty = false;
        $panel.find('[data-at-ingredient-row]').each(function () {
          var q = parseFloat($(this).find('[data-at-ing-qty]').val() || '');
          if (q > 0) hasQty = true;
        });
        if (hasQty && !window.confirm('Simple setup rebuilds ingredient quantities from pack sizes when you save. Existing quantities in the table are not deleted until save — turn off simple setup to keep manual quantities.')) {
          $t.prop('checked', false);
        }
      }
      syncSimpleUi();
    });
    $panel.on('change', '[data-at-advanced-pricing-toggle]', syncSimpleUi);
    $panel.on('change input', '[data-at-simple-material-select], [name="simple_wastage"], .at-pricing-pack input, .at-pricing-pack select', function () {
      syncSimplePackCosts();
      syncRecipePreview();
    });
    $panel.on('change', '[data-at-simple-material-select]', function () {
      var mid = $(this).val();
      var prev = $managed.find('[data-at-ingredient-chip]').first().attr('data-material-id');
      if (prev && mid && prev !== mid && $panel.find('[data-at-ingredient-row]').filter(function () {
        return parseFloat($(this).find('[data-at-ing-qty]').val() || '') > 0;
      }).length) {
        if (!window.confirm('Change the main ingredient? Saved quantities stay until you save — review pack sizes after switching.')) {
          $(this).val(prev);
          return;
        }
      }
      if (mid) {
        if ($managed.length) {
          $managed.find('[data-at-ingredient-chip]').remove();
          if (typeof window.atPricingAppendChip === 'function') {
            window.atPricingAppendChip(mid);
          }
        }
      }
      syncSimpleMaterialRate();
    });
    $panel.on('change input', '[data-at-ing-material], [data-at-ing-qty], [data-at-ing-unit], [name="ing_scope[]"]', syncRecipePreview);
    $panel.on('change input', '[data-at-ing-wastage]', syncRecipePreview);
    $panel.on('change input', 'input[name*="[recipe_multiplier]"]', function () {
      var $in = $(this);
      var $tr = $in.closest('[data-at-validation-vcost]');
      var variantId = parseInt($tr.attr('data-at-validation-vcost'), 10);
      var auto = autoMultiplierForPackRow(ingredientRowsFromDom(), variantId, $tr);
      var raw = $.trim($in.val() || '');
      if (raw === '') {
        $in.removeAttr('data-at-multiplier-manual');
        return;
      }
      var stored = parseFloat(raw);
      if (isNaN(stored) || stored <= 0) {
        $in.removeAttr('data-at-multiplier-manual');
        return;
      }
      if (auto !== null && Math.abs(stored - auto) <= MULT_EPS) {
        $in.removeAttr('data-at-multiplier-manual');
      } else {
        $in.attr('data-at-multiplier-manual', '1');
      }
    });
    $panel.on('click', '[data-at-save-pricing-calc]', function () {
      $('[data-at-pricing-save-mode]').val('save_pricing_calc');
    });
    $(document).on('click', '#at-product-edit-form button[type="submit"][name="action"]:not([data-at-save-pricing-calc])', function () {
      $('[data-at-pricing-save-mode]').val('');
    });
    syncSimpleUi();
    syncRecipePreview();
  }

  function initAdminMaterialRateModal() {
    var $modal = $('#at-material-rate-modal');
    var $panel = $('[data-at-product-pricing-panel]');
    if (!$modal.length || !$panel.length) return;

    var state = { materialId: 0, expectedRate: 0, unit: '', name: '' };
    var ajaxUrl = $panel.attr('data-at-ajax-material-rate') || '';

    function csrfToken() {
      return $('meta[name="csrf-token"]').attr('content') || '';
    }

    function materialMeta(mid) {
      mid = String(mid || '');
      if (!mid) return null;
      var $opt = $panel.find('[data-at-ing-material] option[value="' + mid + '"]').first();
      if (!$opt.length) {
        $opt = $panel.find('[data-at-simple-material-select] option[value="' + mid + '"]').first();
      }
      if (!$opt.length) return null;
      var rate = parseFloat($opt.attr('data-purchase-rate') || '');
      var unit = $opt.attr('data-purchase-unit') || '';
      var name = ($opt.attr('data-label') || $opt.text() || '').trim();
      name = name.split('\u2014')[0].trim();
      if (!name) name = 'Material #' + mid;
      if (isNaN(rate)) rate = 0;
      return { id: mid, name: name, rate: rate, unit: unit };
    }

    function formatRateDisplay(rate, unit) {
      if (isNaN(rate) || rate < 0) return '\u2014';
      return '\u20B9' + rate.toFixed(2) + '/' + (unit || '');
    }

    function applyMaterialRateToDom(mid, rate, unit, rateRaw) {
      mid = String(mid);
      var raw = rateRaw || (Math.round(rate * 10000) / 10000).toFixed(4);
      $('#at-product-edit-form, [data-at-product-pricing-panel]').find('option[value="' + mid + '"]').each(function () {
        $(this).attr('data-purchase-rate', raw);
        if (unit) $(this).attr('data-purchase-unit', unit);
      });
      $panel.find('[data-at-pricing-rate-current][data-material-id="' + mid + '"]').text(formatRateDisplay(rate, unit));
      $panel.find('input[form="at-rate-form-' + mid + '"]').val(rate.toFixed(2));
      if (window.atPricingRecipePreviewSync) window.atPricingRecipePreviewSync();
      if (window.atPricingSimpleUiSync) window.atPricingSimpleUiSync();
      if (window.atPricingSimpleMaterialRateSync) window.atPricingSimpleMaterialRateSync();
    }

    function showToast(msg) {
      var $t = $panel.find('[data-at-pricing-rate-toast]');
      if (!$t.length) return;
      $t.text(msg).prop('hidden', false);
      clearTimeout(showToast._timer);
      showToast._timer = setTimeout(function () {
        $t.prop('hidden', true);
      }, 9000);
    }

    function openModal(meta) {
      state.materialId = parseInt(meta.id, 10) || 0;
      state.expectedRate = meta.rate;
      state.unit = meta.unit;
      state.name = meta.name;
      $modal.find('[data-at-material-rate-name]').text(meta.name);
      $modal.find('[data-at-material-rate-current]').text(formatRateDisplay(meta.rate, meta.unit));
      var $new = $modal.find('[data-at-material-rate-new]');
      $new.val(meta.rate > 0 ? meta.rate.toFixed(2) : '');
      $modal.find('[data-at-material-rate-error]').prop('hidden', true).text('');
      $modal.addClass('is-open').attr('aria-hidden', 'false');
      $('body').addClass('at-modal-open');
      setTimeout(function () {
        $new.trigger('focus').select();
      }, 40);
    }

    function closeModal() {
      $modal.removeClass('is-open').attr('aria-hidden', 'true');
      $('body').removeClass('at-modal-open');
      state.materialId = 0;
    }

    $panel.on('click', '[data-at-edit-material-rate]', function (e) {
      e.preventDefault();
      var mid = '';
      var source = $(this).attr('data-at-edit-material-rate-source');
      if (source === 'simple') {
        mid = $panel.find('[data-at-simple-material-select]').val() || '';
      } else {
        mid = $(this).closest('[data-at-ingredient-row]').find('[data-at-ing-material]').val() || '';
      }
      var meta = materialMeta(mid);
      if (!meta) {
        window.alert('Choose an ingredient first.');
        return;
      }
      openModal(meta);
    });

    $modal.find('[data-at-material-rate-close]').on('click', closeModal);
    $modal.on('click', function (e) {
      if (e.target === $modal[0]) closeModal();
    });
    $(document).on('keydown.atMaterialRateModal', function (e) {
      if (e.key === 'Escape' && $modal.hasClass('is-open')) {
        e.preventDefault();
        closeModal();
      }
    });

    $modal.find('[data-at-material-rate-submit]').on('click', function () {
      if (!state.materialId || !ajaxUrl) return;
      var $err = $modal.find('[data-at-material-rate-error]');
      var $btn = $(this);
      var newRaw = $.trim($modal.find('[data-at-material-rate-new]').val() || '');
      $err.prop('hidden', true).text('');
      $btn.prop('disabled', true);
      $.ajax({
        url: ajaxUrl,
        method: 'POST',
        dataType: 'json',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        data: {
          material_id: state.materialId,
          purchase_rate: newRaw,
          expected_rate: state.expectedRate.toFixed(2),
          product_id: $('#at-product-edit-form input[name="id"]').val() || '',
          _csrf_token: csrfToken()
        }
      }).done(function (resp) {
        if (!resp || !resp.success) {
          $err.text((resp && resp.error && resp.error.message) || 'Update failed.').prop('hidden', false);
          return;
        }
        var d = resp.data || {};
        var rate = parseFloat(d.purchase_rate);
        applyMaterialRateToDom(String(d.material_id), rate, d.purchase_unit || state.unit, d.purchase_rate_raw);
        closeModal();
        if ((d.updated || 0) > 0) {
          if (typeof window.atPricingReviewMarkStaleAfterRateUpdate === 'function') {
            window.atPricingReviewMarkStaleAfterRateUpdate();
          }
          showToast('Purchase rate updated. Please calculate prices again.');
        } else {
          showToast(resp.message || 'Purchase rate updated.');
        }
      }).fail(function (xhr) {
        var msg = 'Update failed.';
        try {
          var j = xhr.responseJSON;
          if (j && j.error && j.error.message) msg = j.error.message;
        } catch (ignore) {}
        $err.text(msg).prop('hidden', false);
      }).always(function () {
        $btn.prop('disabled', false);
      });
    });
  }

  function initAdminPricingDynamicRows() {
    $(document).on('click', '[data-at-add-pack]', function () {
      var $wrap = $('#at-pack-rows');
      var $proto = $wrap.find('[data-at-pack-row]').first();
      if (!$proto.length) return;
      var $row = $proto.clone();
      $row.find('input').val('');
      $row.find('select').prop('selectedIndex', 0);
      $wrap.append($row);
    });
    $(document).on('click', '[data-at-remove-pack]', function () {
      var $rows = $('#at-pack-rows [data-at-pack-row]');
      if ($rows.length <= 1) {
        $rows.first().find('input').val('');
        $rows.first().find('select').prop('selectedIndex', 0);
        return;
      }
      $(this).closest('[data-at-pack-row]').remove();
    });
  }


  /* Smart Pricing — Phase 4 review page + product-level review. */
  function initAdminPricingReview() {
    /* Calculate-scope picker: show only the input for the chosen scope. */
    var $scope = $('[data-at-review-scope]');
    if ($scope.length) {
      var syncScope = function () {
        $('[data-at-scope-pane]').each(function () {
          $(this).prop('hidden', $(this).data('at-scope-pane') !== $scope.val());
        });
      };
      $scope.on('change', syncScope);
      syncScope();
    }

    /* Custom price live preview — advisory only; the server re-validates. */
    function syncCustomPreview($input) {
      var $box = $input.closest('[data-at-custom-box]');
      if (!$box.length) return;
      var $preview = $box.find('[data-at-custom-preview]');
      var $confirm = $box.find('[data-at-custom-confirm]');
      var price = parseFloat($input.val());
      var cost = parseFloat($input.data('cost')) || 0;
      var target = parseFloat($input.data('target')) || 0;
      var current = parseFloat($input.data('current')) || 0;
      var suggested = parseFloat($input.data('suggested')) || 0;
      if (!(price > 0)) {
        $preview.text('Enter a price to preview profit and margin.');
        $confirm.prop('hidden', true);
        return;
      }
      var profit = price - cost;
      var margin = price > 0 ? (profit / price) * 100 : 0;
      var parts = ['Profit ₹' + profit.toFixed(2) + '/packet · margin ' + margin.toFixed(2) + '%'];
      if (current > 0) {
        var dCur = price - current;
        parts.push((dCur >= 0 ? '+' : '\u2212') + '₹' + Math.abs(dCur).toFixed(2) + ' vs current');
      }
      if (suggested > 0) {
        var dSug = price - suggested;
        parts.push((dSug >= 0 ? '+' : '\u2212') + '₹' + Math.abs(dSug).toFixed(2) + ' vs suggested');
      }
      if (profit < 0) {
        $preview.text('Below total cost — selling at a loss is not allowed. ' + parts.join(' · '));
      } else if (margin < target - 0.000001) {
        $preview.text('Below your target margin of ' + target + '% — confirmation and a reason are required. ' + parts.join(' · '));
      } else {
        $preview.text(parts.join(' · '));
      }
      $confirm.prop('hidden', !(profit >= 0 && margin < target - 0.000001));
    }
    $(document).on('input change', '[data-at-custom-input]', function () {
      syncCustomPreview($(this));
    });
    $('[data-at-custom-input]').each(function () {
      if ($(this).val()) syncCustomPreview($(this));
    });

    /* Expandable full-width cost breakdown / custom price detail rows. */
    $(document).on('click', '[data-at-pricing-detail-toggle]', function () {
      var $btn = $(this);
      $btn.closest('[data-at-pricing-menu]').prop('open', false);
      var targetId = String($btn.data('target') || '');
      var panel = String($btn.data('panel') || '');
      if (targetId === '' || panel === '') return;
      var $detailRow = $('#' + targetId.replace(/([^a-zA-Z0-9_-])/g, '\\$1'));
      if (!$detailRow.length) return;
      var openPanel = $detailRow.attr('data-at-open-panel') || '';
      var isVisible = !$detailRow.prop('hidden');
      if (isVisible && openPanel === panel) {
        $detailRow.prop('hidden', true).removeAttr('data-at-open-panel');
        $('[data-at-pricing-detail-toggle][data-target="' + targetId + '"]').attr('aria-expanded', 'false');
        return;
      }
      $detailRow.prop('hidden', false).attr('data-at-open-panel', panel);
      $detailRow.find('[data-at-pricing-detail-section]').each(function () {
        var $sec = $(this);
        var match = $sec.data('at-pricing-detail-section') === panel;
        if (this.tagName === 'DETAILS') {
          this.open = match;
        }
      });
      $('[data-at-pricing-detail-toggle][data-target="' + targetId + '"]').attr('aria-expanded', 'false');
      $btn.attr('aria-expanded', 'true');
    });

    /* Close button inside an expanded panel. */
    $(document).on('click', '[data-at-pricing-detail-close]', function () {
      var targetId = String($(this).data('target') || '');
      var $detailRow = $('#' + targetId.replace(/([^a-zA-Z0-9_-])/g, '\\$1'));
      $detailRow.prop('hidden', true).removeAttr('data-at-open-panel');
      $('[data-at-pricing-detail-toggle][data-target="' + targetId + '"]').attr('aria-expanded', 'false');
    });

    /* Row action menus: one open at a time; close on outside click or Escape. */
    $(document).on('click', function (e) {
      $('[data-at-pricing-menu][open]').each(function () {
        if (!$.contains(this, e.target)) this.open = false;
      });
    });
    $(document).on('keydown', function (e) {
      if (e.key !== 'Escape') return;
      $('[data-at-pricing-menu][open]').each(function () {
        this.open = false;
        $(this).children('summary').trigger('focus');
      });
    });

    /* Bulk selection state. */
    var $checks = $('[data-at-review-check]');

    function publishableChecks() {
      return $('[data-at-review-check]').filter(function () {
        return $(this).is(':checked') && $(this).data('publishable') == 1;
      });
    }

    function syncBulk() {
      var $all = $('[data-at-review-check]');
      if (!$all.length) return;
      var checked = $all.filter(':checked').length;
      var pubCount = publishableChecks().length;
      $('[data-at-review-count]').text(checked + ' selected');
      $('[data-at-bulk-submit]').prop('disabled', checked === 0);
      $('[data-at-review-save]').prop('disabled', pubCount === 0);
      var $hint = $('[data-at-review-save-hint]');
      if ($hint.length) {
        var ready = parseInt(String($hint.data('ready') || '0'), 10) || 0;
        if (pubCount > 0) {
          $hint.text('');
        } else if (ready > 0) {
          $hint.text('Accepted prices are ready — tick one or more rows above to enable Save prices (accepting alone does not publish).');
        } else if (checked > 0) {
          $hint.text('Selected row(s) are not ready to publish (pending, rejected, or needs configuration).');
        } else {
          $hint.text('Accept suggestions first, then select rows to publish selling prices.');
        }
      }
    }
    window.atPricingReviewSyncBulk = syncBulk;

    window.atPricingReviewMarkStaleAfterRateUpdate = function () {
      var touched = 0;
      var staleLabel = 'Needs Recalculation';
      var staleNote = 'Inputs changed — recalculate, then review again.';
      $('[data-at-review-check]').each(function () {
        var $c = $(this);
        var st = String($c.attr('data-status') || $c.data('status') || '');
        if (st !== 'pending' && st !== 'accepted' && st !== 'custom') return;
        touched += 1;
        $c.data('status', 'needs_recalculation');
        $c.attr('data-status', 'needs_recalculation');
        $c.data('publishable', 0);
        $c.attr('data-publishable', '0');
        $c.prop('checked', false);
        var $tr = $c.closest('tr');
        $tr.find('.at-pricing-ident__meta .at-status').first()
          .removeClass('at-status--ok at-status--bad at-status--info at-status--neutral')
          .addClass('at-status--warn')
          .text(staleLabel);
        var $actions = $tr.find('.at-pricing-cell--actions');
        $actions.empty().append($('<span>', { class: 'at-pricing-ident__note', text: staleNote }));
      });
      $('[data-at-review-check-all]').prop('checked', false);
      if (typeof window.atPricingReviewSyncBulk === 'function') {
        window.atPricingReviewSyncBulk();
      }
      return touched;
    };

    if (!$checks.length) return;

    $(document).on('change', '[data-at-review-check]', syncBulk);
    $('[data-at-review-check-all]').on('change', function () {
      $checks.prop('checked', $(this).is(':checked'));
      syncBulk();
    });
    syncBulk();

    /* Save Prices confirmation modal. */
    var $modal = $('#at-review-save-modal');
    if (!$modal.length) return;

    function openModal() {
      var $pub = publishableChecks();
      var excluded = $checks.filter(':checked').length - $pub.length;
      var up = 0, down = 0, same = 0, custom = 0, belowTarget = 0;
      var names = [];
      var products = {};
      $pub.each(function () {
        var $c = $(this);
        var dir = $c.data('direction');
        if (dir === 'increase') up++;
        else if (dir === 'decrease') down++;
        else same++;
        if ($c.data('custom') == 1) custom++;
        if ($c.data('below-target') == 1) belowTarget++;
        names.push($c.data('label'));
        var product = String($c.data('label')).split(' \u2013 ')[0];
        products[product] = true;
      });
      var summary = 'Save ' + $pub.length + ' approved price' + ($pub.length === 1 ? '' : 's') +
        ' across ' + Object.keys(products).length + ' product' + (Object.keys(products).length === 1 ? '' : 's') +
        ': ' + up + ' increase' + (up === 1 ? '' : 's') + ', ' + down + ' decrease' + (down === 1 ? '' : 's') +
        ', ' + same + ' unchanged.';
      if (custom > 0) summary += ' ' + custom + ' custom price' + (custom === 1 ? '' : 's') + '.';
      if (belowTarget > 0) summary += ' \u26a0 ' + belowTarget + ' below target margin.';
      if (excluded > 0) summary += ' ' + excluded + ' selected row' + (excluded === 1 ? '' : 's') + ' not ready to save will be excluded.';
      $modal.find('[data-at-review-save-summary]').text(summary);
      var $list = $modal.find('[data-at-review-save-list]').empty();
      names.slice(0, 40).forEach(function (n) {
        $('<li>').text(n).appendTo($list);
      });
      if (names.length > 40) {
        $('<li>').text('\u2026 and ' + (names.length - 40) + ' more').appendTo($list);
      }
      $modal.addClass('is-open').attr('aria-hidden', 'false');
      $('body').addClass('at-modal-open');
    }

    function closeModal() {
      $modal.removeClass('is-open').attr('aria-hidden', 'true');
      $('body').removeClass('at-modal-open');
    }

    $('[data-at-review-save]').on('click', openModal);
    $modal.find('[data-at-review-save-close]').on('click', closeModal);
    $modal.on('click', function (e) {
      if (e.target === $modal[0]) closeModal();
    });
    $modal.find('[data-at-review-save-confirm]').on('click', function () {
      /* Publish is atomic — submit only publishable rows so pending/rejected
         selections cannot abort the batch. */
      var $toRestore = $();
      $checks.filter(':checked').each(function () {
        if ($(this).data('publishable') != 1) {
          $(this).prop('disabled', true);
          $toRestore = $toRestore.add($(this));
        }
      });
      var $actionInput = $('[data-at-review-action-input]');
      $actionInput.val($actionInput.data('publish-value') || 'publish');
      closeModal();
      var $form = $('#at-review-bulk-form');
      $form.one('submit', function () {
        $toRestore.prop('disabled', false);
      });
      $form.trigger('submit');
    });
  }

  /** Avoid stale Variants tab prices overwriting Smart Pricing publish on Save product. */
  function initAdminVariantSellingDirty() {
    $(document).on('input change', '[data-at-variant-price]', function () {
      $(this).closest('td').find('[data-at-variant-price-dirty]').val('1');
    });
    $(document).on('input change', '[data-at-variant-sale]', function () {
      $(this).closest('td').find('[data-at-variant-sale-dirty]').val('1');
    });
  }

  function initSettingsTabsNav() {
    var $wrap = $('[data-at-settings-tabs]');
    if (!$wrap.length) {
      return;
    }
    function scrollActiveIntoView($link, smooth) {
      if (!$link.length) {
        return;
      }
      var el = $link[0];
      var wrap = $wrap[0];
      if (wrap.scrollWidth <= wrap.clientWidth) {
        return;
      }
      var target =
        el.offsetLeft - wrap.clientWidth / 2 + el.offsetWidth / 2;
      var max = Math.max(0, wrap.scrollWidth - wrap.clientWidth);
      target = Math.max(0, Math.min(target, max));
      if (typeof wrap.scrollTo === 'function') {
        wrap.scrollTo({ left: target, behavior: smooth ? 'smooth' : 'auto' });
      } else {
        wrap.scrollLeft = target;
      }
    }

    var $active = $wrap.find('.at-admin-tabs a.is-active').first();
    scrollActiveIntoView($active, false);

    $wrap.on('focusin', 'a', function () {
      scrollActiveIntoView($(this), true);
    });

    var resizeTimer;
    $(window).on('resize', function () {
      clearTimeout(resizeTimer);
      resizeTimer = setTimeout(function () {
        scrollActiveIntoView($wrap.find('.at-admin-tabs a.is-active').first(), false);
      }, 120);
    });
  }

  function formatFileSize(bytes) {
    bytes = parseInt(bytes, 10) || 0;
    if (bytes < 1024) return bytes + ' B';
    if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' KB';
    return (bytes / (1024 * 1024)).toFixed(2) + ' MB';
  }

  function initAdminProductImages() {
    var $root = $('[data-at-product-images]');
    if (!$root.length) return;

    var uploadUrl = $root.data('upload-url');
    var csrf = $root.data('csrf');
    var productId = parseInt($root.data('product-id'), 10);
    var maxImages = parseInt($root.data('max-images'), 10) || 10;
    var queue = [];
    var uploading = false;
    var seenKeys = {};

    function refreshMeta() {
      var count = $root.find('[data-image-id]').length;
      $root.attr('data-image-count', String(count));
    }

    function syncUploadButton() {
      $root.find('[data-at-image-upload]').prop('disabled', queue.length === 0 || uploading);
      $root.find('[data-at-image-clear-queue]').toggleClass('hidden', queue.length === 0);
      $root.find('[data-at-image-queue]').toggleClass('hidden', queue.length === 0);
    }

    function renderQueue() {
      var $list = $root.find('[data-at-image-queue]');
      $list.empty();
      queue.forEach(function (file) {
        var $li = $('<li class="flex items-center justify-between gap-2 text-sm border border-neutral-200 rounded-lg px-3 py-2"/>');
        $li.append(
          $('<span class="truncate"/>').text(file.name + ' · ' + formatFileSize(file.size))
        );
        $li.append(
          $('<button type="button" class="at-btn at-btn--ghost at-btn--xs at-focusable">Remove</button>').on('click', function () {
            var i = queue.indexOf(file);
            if (i >= 0) queue.splice(i, 1);
            rebuildSeen();
            renderQueue();
            syncUploadButton();
          })
        );
        $list.append($li);
      });
      syncUploadButton();
    }

    function rebuildSeen() {
      seenKeys = {};
      queue.forEach(function (f) {
        seenKeys[f.name + '|' + f.size] = true;
      });
    }

    function addFiles(fileList) {
      var existing = $root.find('[data-image-id]').length;
      var slots = maxImages - existing;
      if (slots <= 0) {
        alert('This product already has the maximum number of images.');
        return;
      }
      var added = 0;
      for (var i = 0; i < fileList.length; i++) {
        if (queue.length >= slots) break;
        var f = fileList[i];
        if (!f || !f.type || f.type.indexOf('image/') !== 0) continue;
        var key = f.name + '|' + f.size;
        if (seenKeys[key]) continue;
        queue.push(f);
        seenKeys[key] = true;
        added++;
      }
      if (fileList.length > added + (slots - queue.length) && queue.length >= slots) {
        alert('Only ' + slots + ' more image(s) can be added (maximum ' + maxImages + ' per product).');
      }
      renderQueue();
    }

    function buildGalleryItem(img) {
      var primaryBadge = img.is_primary
        ? '<span class="at-product-img-card__badge">Primary</span>'
        : '';
      var primaryAction = img.is_primary
        ? '<span class="at-product-img-card__primary-pill" aria-hidden="true">Primary</span>'
        : '<button type="button" class="at-btn at-btn--ghost at-focusable at-product-img-card__btn" data-at-set-primary="' +
          img.id +
          '">Set primary</button>';
      var altVal = img.alt_text ? $('<span/>').text(img.alt_text).html() : '';
      var altBlock =
        String($root.data('media-library')) === '1'
          ? '<input type="text" class="at-input at-product-img-card__alt" maxlength="255" placeholder="Alt text (optional)" value="' +
            altVal +
            '" data-at-image-alt="' +
            img.id +
            '">'
          : '';
      return (
        '<li class="at-product-img-card" data-image-id="' +
        img.id +
        '" draggable="true">' +
        '<div class="at-product-img-card__media">' +
        '<img src="' +
        $('<span/>').text(img.url).html() +
        '" alt="' +
        altVal +
        '" class="at-product-img-card__thumb" width="112" height="112" loading="lazy">' +
        primaryBadge +
        '</div>' +
        '<div class="at-product-img-card__body">' +
        altBlock +
        '<div class="at-product-img-card__actions">' +
        primaryAction +
        '<form method="post" data-at-delete-image-form">' +
        '<input type="hidden" name="_csrf_token" value="' +
        $('<span/>').text(csrf).html() +
        '">' +
        '<input type="hidden" name="action" value="delete_image">' +
        '<input type="hidden" name="id" value="' +
        productId +
        '">' +
        '<input type="hidden" name="image_id" value="' +
        img.id +
        '">' +
        '<button type="submit" class="at-btn at-btn--danger at-focusable at-product-img-card__btn">Remove</button>' +
        '</form></div></div></li>'
      );
    }

    function renderGallery(images) {
      var html = '';
      images.forEach(function (img) {
        html += buildGalleryItem(img);
      });
      $root.find('[data-at-product-images-gallery]').html(html);
      refreshMeta();
      bindGalleryActions();
      bindGalleryDnD();
    }

    function persistOrder() {
      var ids = [];
      $root.find('[data-at-product-images-gallery] [data-image-id]').each(function () {
        ids.push($(this).attr('data-image-id'));
      });
      $('#at-image-order-from-gallery').val(ids.join(','));
      $.ajax({
        url: uploadUrl,
        method: 'POST',
        data: {
          _csrf_token: csrf,
          action: 'reorder',
          product_id: productId,
          image_order: ids.join(','),
        },
        dataType: 'json',
      });
    }

    var dragId = null;

    function bindGalleryDnD() {
      var $gal = $root.find('[data-at-product-images-gallery]');
      $gal.find('[data-image-id]').each(function () {
        var el = this;
        el.ondragstart = function (e) {
          dragId = $(el).attr('data-image-id');
          e.dataTransfer.effectAllowed = 'move';
        };
        el.ondragover = function (e) {
          e.preventDefault();
          e.dataTransfer.dropEffect = 'move';
        };
        el.ondrop = function (e) {
          e.preventDefault();
          var targetId = $(el).attr('data-image-id');
          if (!dragId || dragId === targetId) return;
          var $drag = $gal.find('[data-image-id="' + dragId + '"]');
          var $target = $gal.find('[data-image-id="' + targetId + '"]');
          if ($drag.index() < $target.index()) {
            $target.after($drag);
          } else {
            $target.before($drag);
          }
          persistOrder();
        };
      });
    }

    function bindGalleryActions() {
      $root.find('[data-at-image-alt]').off('change').on('change', function () {
        var imageId = $(this).attr('data-at-image-alt');
        var alt = $(this).val();
        $.ajax({
          url: uploadUrl,
          method: 'POST',
          data: {
            _csrf_token: csrf,
            action: 'update_alt',
            product_id: productId,
            image_id: imageId,
            alt_text: alt,
          },
          dataType: 'json',
        });
      });
      $root.find('[data-at-set-primary]').off('click').on('click', function () {
        var imageId = $(this).attr('data-at-set-primary');
        $.ajax({
          url: uploadUrl,
          method: 'POST',
          data: {
            _csrf_token: csrf,
            action: 'set_primary',
            product_id: productId,
            image_id: imageId,
          },
          dataType: 'json',
        }).done(function (res) {
          if (res && res.success && res.data && res.data.images) {
            renderGallery(res.data.images);
          }
        });
      });
    }

    var $drop = $root.find('[data-at-image-dropzone]');
    var $input = $root.find('[data-at-image-file-input]');
    if ($drop.length && $input.length) {
      $drop.on('click', function (e) {
        if (e.target === $input[0]) return;
        $input[0].click();
      });
      $drop.on('keydown', function (e) {
        if (e.key === 'Enter' || e.key === ' ') {
          e.preventDefault();
          $input[0].click();
        }
      });
      $drop.on('dragover', function (e) {
        e.preventDefault();
        $drop.addClass('is-dragover');
      });
      $drop.on('dragleave drop', function (e) {
        e.preventDefault();
        $drop.removeClass('is-dragover');
        if (e.type === 'drop' && e.originalEvent.dataTransfer && e.originalEvent.dataTransfer.files) {
          addFiles(e.originalEvent.dataTransfer.files);
        }
      });
      $input.on('change', function () {
        if (this.files) addFiles(this.files);
        this.value = '';
      });
    }

    $root.find('[data-at-image-clear-queue]').on('click', function () {
      queue = [];
      rebuildSeen();
      renderQueue();
    });

    $root.find('[data-at-image-upload]').on('click', function () {
      if (uploading || queue.length === 0) return;
      uploading = true;
      syncUploadButton();
      var $status = $root.find('[data-at-image-upload-status]');
      $status.empty();
      var fd = new FormData();
      fd.append('_csrf_token', csrf);
      fd.append('action', 'upload');
      fd.append('product_id', String(productId));
      queue.forEach(function (file) {
        fd.append('images[]', file);
      });
      $.ajax({
        url: uploadUrl,
        method: 'POST',
        data: fd,
        processData: false,
        contentType: false,
        dataType: 'json',
      })
        .done(function (res) {
          if (!res || !res.success) {
            $status.append($('<p class="text-red-700"/>').text((res.error && res.error.message) || 'Upload failed.'));
            return;
          }
          (res.data.results || []).forEach(function (r) {
            var $line = $('<p/>');
            $line.text((r.ok ? '✓ ' : '✗ ') + (r.filename || 'File') + (r.message ? ' — ' + r.message : ''));
            if (!r.ok) $line.addClass('text-red-700');
            else $line.addClass('text-green-800');
            $status.append($line);
          });
          if (res.data.images) {
            renderGallery(res.data.images);
          }
          queue = [];
          rebuildSeen();
          renderQueue();
        })
        .fail(function (xhr) {
          var msg = 'Upload failed.';
          try {
            var j = xhr.responseJSON;
            if (j && j.error && j.error.message) msg = j.error.message;
          } catch (err) {
            /* ignore */
          }
          $status.append($('<p class="text-red-700"/>').text(msg));
        })
        .always(function () {
          uploading = false;
          syncUploadButton();
        });
    });

    bindGalleryActions();
    bindGalleryDnD();
    initProductMediaPicker($root, uploadUrl, csrf, productId, {
      buildGalleryItem: buildGalleryItem,
      refreshMeta: refreshMeta,
      bindGalleryActions: bindGalleryActions,
      bindGalleryDnD: bindGalleryDnD,
    });
  }

  function initProductMediaPicker($root, uploadUrl, csrf, productId, helpers) {
    var $picker = $root.find('[data-at-media-picker]');
    if (!$picker.length) return;
    var mediaAjax = $picker.data('media-ajax');
    var selected = {};
    var page = 1;
    var totalPages = 1;

    function renderPickerItems(items, append) {
      var $grid = $picker.find('[data-at-media-picker-grid]');
      if (!append) $grid.empty();
      items.forEach(function (item) {
        var mid = item.id;
        var on = selected[mid] ? ' is-selected' : '';
        var $li = $(
          '<li class="at-media-card at-media-card--selectable' +
            on +
            '" data-pick-media="' +
            mid +
            '"><img src="' +
            $('<span/>').text(item.url).html() +
            '" alt="" class="at-media-card__thumb" loading="lazy"><span class="at-media-card__check" aria-hidden="true">✓</span></li>'
        );
        $grid.append($li);
      });
    }

    function loadPicker(append) {
      if (!append) page = 1;
      var q = $picker.find('[data-at-media-picker-q]').val() || '';
      var usage = $picker.find('[data-at-media-picker-usage]').val() || '';
      $picker.find('[data-at-media-picker-status]').text('Loading…');
      $.ajax({
        url: mediaAjax,
        method: 'GET',
        data: {
          action: 'list',
          q: q,
          usage: usage,
          sort: 'newest',
          page: page,
          per_page: 24,
        },
        dataType: 'json',
      })
        .done(function (res) {
          if (!res || !res.success || !res.data) return;
          totalPages = res.data.total_pages || 1;
          renderPickerItems(res.data.items || [], !!append);
          $picker.find('[data-at-media-picker-status]').text(
            (res.data.total || 0) + ' item(s) · page ' + (res.data.page || 1) + '/' + (totalPages || 1)
          );
          $picker.find('[data-at-media-picker-more]').toggleClass('hidden', page >= totalPages);
        })
        .fail(function () {
          $picker.find('[data-at-media-picker-status]').text('Could not load media.');
        });
    }

    $root.find('[data-at-open-media-picker]').on('click', function () {
      selected = {};
      $picker.removeClass('hidden');
      $picker.find('[data-at-media-picker-confirm]').prop('disabled', true);
      loadPicker(false);
    });
    $picker.find('[data-at-media-picker-close], .at-media-picker__backdrop').on('click', function () {
      $picker.addClass('hidden');
    });
    $picker.find('[data-at-media-picker-search]').on('click', function () {
      loadPicker(false);
    });
    $picker.find('[data-at-media-picker-more]').on('click', function () {
      if (page < totalPages) {
        page += 1;
        loadPicker(true);
      }
    });
    $picker.on('click', '[data-pick-media]', function () {
      var id = parseInt($(this).attr('data-pick-media'), 10);
      if (selected[id]) {
        delete selected[id];
        $(this).removeClass('is-selected');
      } else {
        selected[id] = true;
        $(this).addClass('is-selected');
      }
      var n = Object.keys(selected).length;
      $picker.find('[data-at-media-picker-confirm]').prop('disabled', n === 0);
    });
    $picker.find('[data-at-media-picker-confirm]').on('click', function () {
      var ids = Object.keys(selected);
      if (!ids.length) return;
      $.ajax({
        url: uploadUrl,
        method: 'POST',
        data: {
          _csrf_token: csrf,
          action: 'attach_media',
          product_id: productId,
          media_ids: ids.join(','),
        },
        dataType: 'json',
      }).done(function (res) {
        if (res && res.success && res.data && res.data.images) {
          var html = '';
          res.data.images.forEach(function (img) {
            html += helpers.buildGalleryItem(img);
          });
          $root.find('[data-at-product-images-gallery]').html(html);
          helpers.refreshMeta();
          helpers.bindGalleryActions();
          helpers.bindGalleryDnD();
          $picker.addClass('hidden');
        } else if (res && !res.success) {
          alert((res.error && res.error.message) || 'Could not attach media.');
        }
      });
    });
  }

  function initAdminMediaLibrary() {
    var $root = $('[data-at-media-library]');
    if (!$root.length) return;
    var ajaxUrl = $root.data('ajax-url');
    var csrf = $root.data('csrf');
    var mediaTab = String($root.data('media-tab') || 'all');
    var $drop = $root.find('[data-at-media-dropzone]');
    var $input = $root.find('[data-at-media-file-input]');
    var $status = $root.find('[data-at-media-upload-status]');
    var $bulkToolbar = $root.find('[data-at-media-bulk-toolbar]');
    var $bulkCount = $root.find('[data-at-media-selected-count]');
    var $bulkResults = $root.find('[data-at-media-bulk-results]');
    var $selectAll = $root.find('[data-at-media-select-all-page]');

    function uploadFiles(files) {
      if (!files || !files.length) return;
      $status.empty().append($('<p/>').text('Uploading…'));
      var fd = new FormData();
      fd.append('_csrf_token', csrf);
      fd.append('action', 'upload');
      for (var i = 0; i < files.length; i++) {
        fd.append('images[]', files[i]);
      }
      $.ajax({
        url: ajaxUrl,
        method: 'POST',
        data: fd,
        processData: false,
        contentType: false,
        dataType: 'json',
      })
        .done(function (res) {
          if (!res || !res.success) {
            $status.append($('<p class="text-red-700"/>').text((res.error && res.error.message) || 'Upload failed.'));
            return;
          }
          (res.data.results || []).forEach(function (r) {
            var $p = $('<p/>').text((r.ok ? '✓ ' : '✗ ') + r.filename + (r.message ? ' — ' + r.message : ''));
            if (!r.ok) $p.addClass('text-red-700');
            else $p.addClass('text-green-800');
            $status.append($p);
          });
          if ((res.data.results || []).some(function (r) {
            return r.ok;
          })) {
            window.setTimeout(function () {
              window.location.reload();
            }, 600);
          }
        })
        .fail(function () {
          $status.append($('<p class="text-red-700"/>').text('Upload failed.'));
        });
    }

    $root.find('[data-at-media-upload-trigger]').on('click', function () {
      $input[0].click();
    });
    $drop.on('click', function (e) {
      if (e.target === $input[0]) return;
      $input[0].click();
    });
    $drop.on('dragover', function (e) {
      e.preventDefault();
      $drop.addClass('is-dragover');
    });
    $drop.on('dragleave drop', function (e) {
      e.preventDefault();
      $drop.removeClass('is-dragover');
      if (e.type === 'drop' && e.originalEvent.dataTransfer && e.originalEvent.dataTransfer.files) {
        uploadFiles(e.originalEvent.dataTransfer.files);
      }
    });
    $input.on('change', function () {
      if (this.files) uploadFiles(this.files);
      this.value = '';
    });

    var $zipPanel = $root.find('[data-at-media-zip-panel]');
    var $zipInput = $root.find('[data-at-media-zip-input]');
    var $zipMeta = $root.find('[data-at-media-zip-meta]');
    var $zipSubmit = $root.find('[data-at-media-zip-submit]');
    var $zipResultPanel = $root.find('[data-at-media-zip-result-panel]');
    var $zipResultHeading = $root.find('[data-at-media-zip-result-heading]');
    var $zipResults = $root.find('[data-at-media-zip-results]');
    var $zipProgressWrap = $root.find('[data-at-media-zip-progress-wrap]');
    var $zipProgress = $root.find('[data-at-media-zip-progress]');
    var $zipProgressLabel = $root.find('[data-at-media-zip-progress-label]');
    var $zipErrDl = $root.find('[data-at-media-zip-error-download]');
    var $zipErrBtn = $root.find('[data-at-media-zip-download-errors]');
    var $zipDismiss = $root.find('[data-at-media-zip-dismiss]');
    var $zipRefresh = $root.find('[data-at-media-zip-refresh-library]');
    var zipCsvBlob = null;
    var zipCsvName = 'media-zip-errors.csv';
    var selectedZip = null;
    /** ZIP results remain until admin dismisses; no auto-hide (meets 20s+ visibility requirement). */
    var ZIP_RESULT_MIN_VISIBLE_MS = 20000;

    function formatBytes(n) {
      n = parseInt(n, 10) || 0;
      if (n < 1024) return n + ' B';
      if (n < 1048576) return (n / 1024).toFixed(1) + ' KB';
      return (n / 1048576).toFixed(2) + ' MB';
    }

    function resetZipProgressOnly() {
      $zipProgressWrap.addClass('hidden');
      $zipProgress.val(0);
      $zipProgressLabel.text('');
    }

    function clearZipResultPanel() {
      zipCsvBlob = null;
      $zipErrDl.addClass('hidden');
      $zipResults.empty();
      $zipResultHeading.text('');
      $zipResultPanel.addClass('hidden').removeClass('is-error');
      $zipRefresh.addClass('hidden');
    }

    function showZipResultPanel(zipFileName, statusText, summary, isError, showRefresh) {
      $zipResultPanel.removeClass('hidden');
      $zipResultPanel.toggleClass('is-error', !!isError);
      $zipResultHeading.text(
        (zipFileName || 'ZIP') + ' — ' + (statusText || 'Processing complete')
      );
      $zipResults.empty();
      if (isError) {
        $zipResults.append($('<p class="text-red-700"/>').text(statusText || 'ZIP import failed.'));
        return;
      }
      summary = summary || {};
      var lines = [
        'Total files found: ' + (summary.total_found || 0),
        'Successfully uploaded: ' + (summary.uploaded || 0),
        'Duplicates skipped: ' + (summary.duplicates || 0),
        'Invalid rejected: ' + (summary.invalid || 0),
        'Failed: ' + (summary.failed || 0),
      ];
      lines.forEach(function (line) {
        $zipResults.append($('<p class="text-green-900"/>').text(line));
      });
      if (showRefresh) {
        $zipRefresh.removeClass('hidden');
      } else {
        $zipRefresh.addClass('hidden');
      }
    }

    function uploadZip(file) {
      if (!file) return;
      clearZipResultPanel();
      resetZipProgressOnly();
      $zipResultPanel.removeClass('hidden');
      $zipResults.append($('<p class="at-muted"/>').text('Uploading ZIP…'));
      $zipSubmit.prop('disabled', true);
      var zipFileName = file.name || 'archive.zip';
      var fd = new FormData();
      fd.append('_csrf_token', csrf);
      fd.append('action', 'upload_zip');
      fd.append('archive', file);
      var xhr = new XMLHttpRequest();
      xhr.open('POST', ajaxUrl, true);
      xhr.upload.addEventListener('progress', function (ev) {
        if (!ev.lengthComputable) return;
        $zipProgressWrap.removeClass('hidden');
        var pct = Math.round((ev.loaded / ev.total) * 100);
        $zipProgress.val(pct);
        $zipProgressLabel.text('Upload ' + pct + '%');
      });
      xhr.onreadystatechange = function () {
        if (xhr.readyState !== 4) return;
        $zipSubmit.prop('disabled', false);
        if (xhr.status < 200 || xhr.status >= 300) {
          showZipResultPanel(zipFileName, 'ZIP import failed.', null, true, false);
          return;
        }
        var res;
        try {
          res = JSON.parse(xhr.responseText);
        } catch (err) {
          showZipResultPanel(zipFileName, 'Invalid server response.', null, true, false);
          return;
        }
        if (!res || !res.success) {
          showZipResultPanel(
            zipFileName,
            (res.error && res.error.message) || 'ZIP import failed.',
            null,
            true,
            false
          );
          return;
        }
        $zipProgressLabel.text('Processing complete');
        var summary = (res.data && res.data.summary) || {};
        var refresh =
          (summary.uploaded || 0) > 0
          || (summary.duplicates || 0) > 0
          || (summary.total_found || 0) > 0;
        showZipResultPanel(zipFileName, 'Processing complete', summary, false, refresh);
        var b64 = res.data && res.data.error_report_csv_base64;
        $zipErrDl.addClass('hidden');
        if (b64) {
          try {
            var bin = atob(b64);
            var bytes = new Uint8Array(bin.length);
            for (var i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
            zipCsvBlob = new Blob([bytes], { type: 'text/csv;charset=utf-8' });
            zipCsvName = (res.data.error_report_filename) || zipCsvName;
            $zipErrDl.removeClass('hidden');
          } catch (e2) {
            zipCsvBlob = null;
          }
        }
      };
      xhr.send(fd);
    }

    $root.find('[data-at-media-zip-trigger]').on('click', function () {
      $zipInput[0].click();
    });
    $zipInput.on('change', function () {
      var file = this.files && this.files[0];
      selectedZip = file || null;
      if (!file) {
        $zipMeta.addClass('hidden').text('');
        $zipSubmit.addClass('hidden').prop('disabled', true);
        return;
      }
      var name = file.name || 'archive.zip';
      if (!/\.zip$/i.test(name)) {
        $zipMeta.removeClass('hidden').text('Please choose a .zip file.');
        $zipSubmit.addClass('hidden').prop('disabled', true);
        this.value = '';
        selectedZip = null;
        return;
      }
      $zipMeta.removeClass('hidden').text(name + ' · ' + formatBytes(file.size));
      $zipSubmit.removeClass('hidden').prop('disabled', false);
    });
    $zipSubmit.on('click', function () {
      uploadZip(selectedZip);
    });
    $zipDismiss.on('click', function () {
      clearZipResultPanel();
      resetZipProgressOnly();
    });
    $zipRefresh.on('click', function () {
      window.location.reload();
    });
    $zipErrBtn.on('click', function () {
      if (!zipCsvBlob) return;
      var url = URL.createObjectURL(zipCsvBlob);
      var a = document.createElement('a');
      a.href = url;
      a.download = zipCsvName;
      document.body.appendChild(a);
      a.click();
      document.body.removeChild(a);
      URL.revokeObjectURL(url);
    });

    function selectableCheckboxes() {
      return $root.find('[data-at-media-select]:not(:disabled)');
    }

    function selectedIds() {
      var ids = [];
      selectableCheckboxes().filter(':checked').each(function () {
        ids.push(String($(this).val()));
      });
      return ids;
    }

    function syncBulkToolbar() {
      var ids = selectedIds();
      var n = ids.length;
      $bulkCount.text(n + ' selected');
      $root.find('[data-at-media-bulk-trash],[data-at-media-bulk-restore],[data-at-media-bulk-purge],[data-at-media-clear-selection]')
        .prop('disabled', n === 0);
      var $enabled = selectableCheckboxes();
      var checked = $enabled.filter(':checked').length;
      $selectAll.prop('indeterminate', checked > 0 && checked < $enabled.length);
      $selectAll.prop('checked', $enabled.length > 0 && checked === $enabled.length);
    }

    function renderBulkResults(payload) {
      if (!payload || !payload.results) {
        $bulkResults.addClass('hidden').empty();
        return;
      }
      var html = '<p><strong>' + (payload.succeeded || 0) + '</strong> succeeded, '
        + '<strong>' + (payload.failed || 0) + '</strong> failed, '
        + '<strong>' + (payload.blocked || 0) + '</strong> blocked.</p>';
      if (payload.results.length) {
        html += '<ul>';
        payload.results.forEach(function (r) {
          var line = (r.success ? '✓' : '✗') + ' #' + r.media_id;
          if (r.filename) line += ' ' + r.filename;
          if (r.reason) line += ' — ' + r.reason;
          if (r.warning) line += ' — ' + r.warning;
          html += '<li>' + line + '</li>';
        });
        html += '</ul>';
      }
      $bulkResults.removeClass('hidden').html(html);
    }

    function applyBulkSelectionAfterRun(payload) {
      (payload.results || []).forEach(function (r) {
        var $cb = $root.find('[data-at-media-select][value="' + r.media_id + '"]');
        if (r.success) {
          $cb.prop('checked', false);
          var $card = $root.find('[data-media-id="' + r.media_id + '"]');
          if (r.action === 'soft_delete' || r.action === 'purge') {
            $card.fadeOut(200, function () {
              $(this).remove();
              syncBulkToolbar();
            });
          } else if (r.action === 'restore' && mediaTab === 'trash') {
            $card.fadeOut(200, function () {
              $(this).remove();
              syncBulkToolbar();
            });
          }
        }
      });
      syncBulkToolbar();
    }

    function runBulkAction(action) {
      var ids = selectedIds();
      if (!ids.length) return;
      var fd = new FormData();
      fd.append('_csrf_token', csrf);
      fd.append('action', action);
      ids.forEach(function (id) {
        fd.append('media_ids[]', id);
      });
      $.ajax({
        url: ajaxUrl,
        method: 'POST',
        data: fd,
        processData: false,
        contentType: false,
        dataType: 'json',
      }).done(function (res) {
        if (!res || !res.success) {
          alert((res && res.error && res.error.message) || 'Bulk action failed.');
          return;
        }
        renderBulkResults(res.data);
        applyBulkSelectionAfterRun(res.data);
        if ((res.data.succeeded || 0) > 0 && (res.data.failed || 0) === 0 && (res.data.blocked || 0) === 0) {
          window.setTimeout(function () {
            window.location.reload();
          }, 800);
        }
      }).fail(function () {
        alert('Bulk action failed.');
      });
    }

    $root.on('change', '[data-at-media-select]', syncBulkToolbar);
    $selectAll.on('change', function () {
      var on = $selectAll.prop('checked');
      selectableCheckboxes().prop('checked', on);
      syncBulkToolbar();
    });
    $root.on('click', '[data-at-media-clear-selection]', function () {
      selectableCheckboxes().prop('checked', false);
      $selectAll.prop('checked', false).prop('indeterminate', false);
      syncBulkToolbar();
    });
    $root.on('click', '[data-at-media-bulk-trash]', function () {
      if (!window.confirm('Move ' + selectedIds().length + ' unused image(s) to trash?')) return;
      runBulkAction('bulk_soft_delete');
    });
    $root.on('click', '[data-at-media-bulk-restore]', function () {
      runBulkAction('bulk_restore');
    });

    $root.on('click', '[data-at-media-soft-delete]', function () {
      var mid = $(this).attr('data-at-media-soft-delete');
      if (!window.confirm('Move this unused image to trash?')) return;
      $.ajax({
        url: ajaxUrl,
        method: 'POST',
        data: { _csrf_token: csrf, action: 'soft_delete', media_id: mid },
        dataType: 'json',
      }).done(function (res) {
        if (res && res.success) window.location.reload();
        else alert((res.error && res.error.message) || 'Delete failed.');
      });
    });

    $root.on('click', '[data-at-media-restore]', function () {
      var mid = $(this).attr('data-at-media-restore');
      $.ajax({
        url: ajaxUrl,
        method: 'POST',
        data: { _csrf_token: csrf, action: 'restore', media_id: mid },
        dataType: 'json',
      }).done(function (res) {
        if (res && res.success) window.location.reload();
        else alert((res.error && res.error.message) || 'Restore failed.');
      });
    });

    var $purgeModal = $root.find('[data-at-media-purge-modal]');
    var $purgePreview = $root.find('[data-at-media-purge-preview]');
    var $purgeFilename = $root.find('[data-at-media-purge-filename]');
    var $purgeSize = $root.find('[data-at-media-purge-size]');
    var $purgeConfirm = $root.find('[data-at-media-purge-confirm]');
    var $purgeSubmit = $root.find('[data-at-media-purge-submit]');
    var $purgeHint = $root.find('[data-at-media-purge-confirm-hint]');
    var $purgeSingle = $root.find('[data-at-media-purge-single]');
    var $purgeBulkSummary = $root.find('[data-at-media-purge-bulk-summary]');
    var $purgeTitle = $root.find('[data-at-media-purge-title]');
    var purgeMediaId = null;
    var purgeBulkIds = null;

    function closePurgeModal() {
      purgeMediaId = null;
      purgeBulkIds = null;
      $purgeModal.addClass('hidden');
      $purgeConfirm.prop('checked', false);
      $purgeSubmit.prop('disabled', true);
      $purgeHint.addClass('hidden');
      $purgeSingle.removeClass('hidden');
      $purgeBulkSummary.addClass('hidden').text('');
      $purgeTitle.text('Permanently delete image?');
    }

    function openPurgeModalSingle($btn) {
      purgeBulkIds = null;
      purgeMediaId = $btn.attr('data-at-media-purge');
      $purgeSingle.removeClass('hidden');
      $purgeBulkSummary.addClass('hidden').text('');
      $purgeTitle.text('Permanently delete image?');
      $purgePreview.attr('src', $btn.attr('data-media-url') || '');
      $purgeFilename.text($btn.attr('data-media-filename') || '');
      var bytes = parseInt($btn.attr('data-media-size') || '0', 10);
      $purgeSize.text(bytes > 0 ? (Math.round((bytes / 1024) * 10) / 10) + ' KB' : '—');
      $purgeConfirm.prop('checked', false);
      $purgeSubmit.prop('disabled', true);
      $purgeHint.addClass('hidden');
      $purgeModal.removeClass('hidden');
    }

    function openPurgeModalBulk(ids) {
      purgeMediaId = null;
      purgeBulkIds = ids.slice();
      $purgeSingle.addClass('hidden');
      $purgeBulkSummary.removeClass('hidden').text(
        'You selected ' + ids.length + ' trashed image(s). This action is irreversible.'
      );
      $purgeTitle.text('Permanently delete selected images?');
      $purgeConfirm.prop('checked', false);
      $purgeSubmit.prop('disabled', true);
      $purgeHint.addClass('hidden');
      $purgeModal.removeClass('hidden');
    }

    $root.on('click', '[data-at-media-purge]', function () {
      openPurgeModalSingle($(this));
    });
    $root.on('click', '[data-at-media-bulk-purge]', function () {
      var ids = selectedIds();
      if (!ids.length) return;
      openPurgeModalBulk(ids);
    });
    $root.on('click', '[data-at-media-purge-close]', closePurgeModal);
    $purgeConfirm.on('change', function () {
      var on = $purgeConfirm.prop('checked');
      $purgeSubmit.prop('disabled', !on);
      $purgeHint.toggleClass('hidden', on);
    });
    $purgeSubmit.on('click', function () {
      if (!$purgeConfirm.prop('checked')) {
        $purgeHint.removeClass('hidden');
        return;
      }
      if (!purgeMediaId && (!purgeBulkIds || !purgeBulkIds.length)) {
        $purgeHint.removeClass('hidden');
        return;
      }
      $purgeSubmit.prop('disabled', true);
      var fd = new FormData();
      fd.append('_csrf_token', csrf);
      fd.append('confirm_purge', '1');
      if (purgeBulkIds && purgeBulkIds.length) {
        fd.append('action', 'bulk_purge');
        purgeBulkIds.forEach(function (id) {
          fd.append('media_ids[]', id);
        });
      } else {
        fd.append('action', 'purge');
        fd.append('media_id', purgeMediaId);
      }
      $.ajax({
        url: ajaxUrl,
        method: 'POST',
        data: fd,
        processData: false,
        contentType: false,
        dataType: 'json',
      })
        .done(function (res) {
          if (res && res.success) {
            closePurgeModal();
            if (purgeBulkIds && purgeBulkIds.length) {
              renderBulkResults(res.data);
              applyBulkSelectionAfterRun(res.data);
              if ((res.data.failed || 0) === 0 && (res.data.blocked || 0) === 0) {
                window.setTimeout(function () {
                  window.location.reload();
                }, 800);
              }
            } else {
              if (res.message && res.message.indexOf('could not be deleted') !== -1) {
                alert(res.message);
              }
              window.location.reload();
            }
          } else {
            alert((res.error && res.error.message) || 'Permanent delete failed.');
            $purgeSubmit.prop('disabled', !$purgeConfirm.prop('checked'));
          }
        })
        .fail(function () {
          alert('Permanent delete failed.');
          $purgeSubmit.prop('disabled', !$purgeConfirm.prop('checked'));
        });
    });
    syncBulkToolbar();
  }

  function initSortableReorder($root, rowIdAttr) {
    var $form = $root.find('[data-at-dslots-reorder-form]');
    if (!$form.length) return;

    var $tbody = $root.find('[data-at-dslots-reorder-body]');
    var $orderInput = $form.find('[data-at-dslots-order-input]');
    var $baselineInput = $form.find('[data-at-dslots-baseline-input]');
    var $save = $form.find('[data-at-dslots-save]');
    var $cancel = $form.find('[data-at-dslots-cancel]');
    var $unsaved = $form.find('[data-at-dslots-unsaved-hint]');
    var $status = $root.find('[data-at-dslots-reorder-status]');
    var initial = String($form.attr('data-at-dslots-initial') || $baselineInput.val() || '');
    var dragId = null;

    function currentOrder() {
      var ids = [];
      $tbody.find('[data-at-dslots-row]').each(function () {
        ids.push($(this).attr(rowIdAttr));
      });
      return ids.join(',');
    }

    function syncUi() {
      $tbody.find('[data-at-dslots-row]').each(function (i) {
        var $row = $(this);
        $row.find('[data-at-dslots-seq]').text(i + 1);
        var isFirst = i === 0;
        var isLast = i === $tbody.find('[data-at-dslots-row]').length - 1;
        $row.find('[data-at-dslots-up]').prop('disabled', isFirst).attr('aria-disabled', isFirst ? 'true' : 'false');
        $row.find('[data-at-dslots-down]').prop('disabled', isLast).attr('aria-disabled', isLast ? 'true' : 'false');
      });
      var order = currentOrder();
      $orderInput.val(order);
      var dirty = order !== initial;
      $save.prop('disabled', !dirty);
      $unsaved.toggleClass('hidden', !dirty);
      $root.toggleClass('is-dirty', dirty);
      if (dirty) {
        $status.removeClass('hidden').text('Unsaved changes — save or cancel to finish.');
      } else {
        $status.addClass('hidden').text('');
      }
    }

    function moveRow($row, direction) {
      if (direction < 0) {
        var $prev = $row.prev('[data-at-dslots-row]');
        if ($prev.length) {
          $prev.before($row);
        }
      } else {
        var $next = $row.next('[data-at-dslots-row]');
        if ($next.length) {
          $next.after($row);
        }
      }
      syncUi();
    }

    function restoreInitial() {
      var ids = initial.split(',').filter(Boolean);
      ids.forEach(function (id) {
        var $row = $tbody.find('[' + rowIdAttr + '="' + id + '"]');
        if ($row.length) {
          $tbody.append($row);
        }
      });
      syncUi();
    }

    $form.on('click', '[data-at-dslots-up]', function () {
      moveRow($(this).closest('[data-at-dslots-row]'), -1);
    });
    $form.on('click', '[data-at-dslots-down]', function () {
      moveRow($(this).closest('[data-at-dslots-row]'), 1);
    });
    $cancel.on('click', function () {
      restoreInitial();
    });

    $tbody.on('dragstart', '[data-at-dslots-drag-handle]', function (e) {
      var $row = $(this).closest('[data-at-dslots-row]');
      dragId = $row.attr(rowIdAttr);
      if (e.originalEvent && e.originalEvent.dataTransfer) {
        e.originalEvent.dataTransfer.effectAllowed = 'move';
        e.originalEvent.dataTransfer.setData('text/plain', dragId || '');
      }
      $row.addClass('is-dragging');
    });
    $tbody.on('dragend', '[data-at-dslots-drag-handle]', function () {
      $(this).closest('[data-at-dslots-row]').removeClass('is-dragging');
      dragId = null;
    });
    $tbody.on('dragover', '[data-at-dslots-row]', function (e) {
      e.preventDefault();
      if (e.originalEvent && e.originalEvent.dataTransfer) {
        e.originalEvent.dataTransfer.dropEffect = 'move';
      }
    });
    $tbody.on('drop', '[data-at-dslots-row]', function (e) {
      e.preventDefault();
      var targetId = $(this).attr(rowIdAttr);
      if (!dragId || !targetId || dragId === targetId) return;
      var $drag = $tbody.find('[' + rowIdAttr + '="' + dragId + '"]');
      var $target = $tbody.find('[' + rowIdAttr + '="' + targetId + '"]');
      if (!$drag.length || !$target.length) return;
      if ($drag.index() < $target.index()) {
        $target.after($drag);
      } else {
        $target.before($drag);
      }
      syncUi();
    });

    $form.on('keydown', '[data-at-dslots-up], [data-at-dslots-down]', function (e) {
      if (e.key !== 'Enter' && e.key !== ' ') return;
      e.preventDefault();
      $(this).trigger('click');
    });

    syncUi();
  }

  function initDeliverySlotReorder() {
    $('[data-at-delivery-slot-reorder]').each(function () {
      initSortableReorder($(this), 'data-slot-id');
    });
  }

  function initCategoryReorder() {
    $('[data-at-category-reorder]').each(function () {
      initSortableReorder($(this), 'data-category-id');
    });
  }

  function initAdminSidebarToggle() {
    var storageKey = 'vt_admin_sidebar_state_v1';
    var root = document.documentElement;
    var $toggle = $('#at-admin-sidebar-toggle');
    var $sidebar = $('#at-admin-sidebar');
    var $backdrop = $('#at-admin-sidebar-backdrop');
    if (!$toggle.length || !$sidebar.length) {
      root.classList.remove('at-admin-sidebar-no-transition');
      return;
    }

    var media = window.matchMedia ? window.matchMedia('(max-width: 1023.98px)') : null;
    var resizeTimer = null;

    function storedState() {
      try {
        var value = window.localStorage.getItem(storageKey);
        return value === 'hidden' || value === 'visible' ? value : null;
      } catch (e) {
        return null;
      }
    }

    function isMobile() {
      return media ? media.matches : window.innerWidth < 1024;
    }

    function isHidden() {
      return root.classList.contains('at-admin-sidebar-hidden');
    }

    function syncUi() {
      var hidden = isHidden();
      var label = hidden ? 'Show sidebar' : 'Hide sidebar';
      root.setAttribute('data-at-admin-sidebar-state', hidden ? 'hidden' : 'visible');
      $toggle
        .attr('aria-expanded', hidden ? 'false' : 'true')
        .attr('aria-label', label)
        .attr('title', label);
      $sidebar
        .attr('aria-hidden', hidden ? 'true' : 'false')
        .prop('inert', hidden);
      document.body.classList.toggle('at-admin-sidebar-drawer-open', isMobile() && !hidden);
    }

    function queueResizeNotification() {
      window.clearTimeout(resizeTimer);
      resizeTimer = window.setTimeout(function () {
        window.dispatchEvent(new Event('resize'));
      }, 230);
    }

    function setHidden(hidden, persist) {
      root.classList.toggle('at-admin-sidebar-hidden', hidden);
      if (persist && !isMobile()) {
        try {
          window.localStorage.setItem(storageKey, hidden ? 'hidden' : 'visible');
        } catch (e) {}
      }
      syncUi();
      queueResizeNotification();
    }

    $toggle.on('click', function () {
      setHidden(!isHidden(), true);
    });

    $sidebar.on('click', 'a', function () {
      if (isMobile()) {
        setHidden(true, false);
      }
    });

    $backdrop.on('click', function () {
      setHidden(true, true);
    });

    $(document).on('keydown.at-admin-sidebar', function (e) {
      if (e.key === 'Escape' && isMobile() && !isHidden()) {
        setHidden(true, true);
      }
    });

    window.addEventListener('pageshow', function (e) {
      if (!e.persisted || !isMobile()) {
        return;
      }
      root.classList.add('at-admin-sidebar-no-transition');
      setHidden(true, false);
      window.setTimeout(function () {
        root.classList.remove('at-admin-sidebar-no-transition');
      }, 50);
    });

    function syncBreakpointDefault() {
      root.classList.toggle('at-admin-sidebar-hidden', isMobile() || storedState() === 'hidden');
      syncUi();
    }

    if (media) {
      if (typeof media.addEventListener === 'function') {
        media.addEventListener('change', syncBreakpointDefault);
      } else if (typeof media.addListener === 'function') {
        media.addListener(syncBreakpointDefault);
      }
    }

    syncUi();
    var clearPreload = function () {
      root.classList.remove('at-admin-sidebar-no-transition');
    };
    if (typeof window.requestAnimationFrame === 'function') {
      window.requestAnimationFrame(function () {
        window.requestAnimationFrame(clearPreload);
      });
    } else {
      window.setTimeout(clearPreload, 50);
    }
  }

  function initAdminRefresh() {
    var $btn = $('#at-admin-refresh');
    if (!$btn.length) {
      return;
    }
    $btn.on('click', function () {
      if ($btn.hasClass('is-loading')) {
        return;
      }
      var base = $btn.attr('data-refresh-url') || '';
      if (base === '') {
        return;
      }
      $btn.addClass('is-loading').prop('disabled', true).attr('aria-busy', 'true');
      var target;
      try {
        target = new URL(base, window.location.origin);
      } catch (e) {
        target = new URL(window.location.pathname, window.location.origin);
      }
      target.searchParams.delete('_at_r');
      target.searchParams.delete('_at_cb');
      target.searchParams.set('_at_r', String(Date.now()));
      if (window.location.hash) {
        target.hash = window.location.hash;
      }
      window.location.replace(target.pathname + target.search + target.hash);
    });
  }

  function initPricingAcceptSaveAll() {
    $(document).on('submit', '#at-pricing-accept-save-all', function () {
      var $btn = $('[data-at-accept-save-all]').first();
      if (!$btn.length || $btn.prop('disabled')) {
        return false;
      }
      var label = String($btn.data('processing-label') || 'Saving prices...');
      $btn.prop('disabled', true).attr('aria-disabled', 'true').addClass('is-loading');
      $btn.find('[data-at-accept-save-all-label]').text(label);
    });
  }

  function initSubmitOnce() {
    $(document).on('click', 'button[type="submit"][data-at-submit-once], input[type="submit"][data-at-submit-once]', function () {
      var $btn = $(this);
      var formId = $btn.attr('form');
      var $form = formId ? $('#' + formId) : $btn.closest('form');
      if (!$form.length) return;
      var label = $btn.data('at-saving-label') || 'Saving…';
      $form.one('submit', function () {
        window.setTimeout(function () {
          $btn.prop('disabled', true).attr('aria-disabled', 'true').addClass('is-loading');
          if ($btn.is('button') && label) {
            $btn.data('at-label-restore', $btn.text());
            $btn.text(label);
          }
        }, 0);
      });
    });
  }

  /** Per-tab save: dirty state, image order sync, tab-switch guard. */
  function initProductTabSave() {
    var $root = $('[data-at-product-edit]');
    var $form = $('#at-product-edit-form');
    if (!$root.length || !$form.length) {
      return;
    }

    var snapshots = {};
    var pendingTab = null;
    var $modal = $('[data-at-product-unsaved-modal]');
    var $postAction = $('#at-product-post-action');
    var $saveScope = $('#at-product-save-scope');

    function applySaveAction($btn) {
      if (!$btn || !$btn.length) {
        return;
      }
      var act = ($btn.attr('data-at-save-action') || '').toString().trim();
      if (!act) {
        return;
      }
      $postAction.val(act);
      $saveScope.val(act);
    }

    function tabPanel(tabId) {
      return $root.find('[data-at-tab-panel="' + tabId + '"]').first();
    }

    function activeTab() {
      var $btn = $root.find('[data-admin-tab].is-active').first();
      return ($btn.attr('data-admin-tab') || 'general').toString();
    }

    function fieldsForTab(tabId) {
      var $panel = tabPanel(tabId);
      if (!$panel.length) {
        return $();
      }
      if (tabId === 'images') {
        return $panel.find('[data-at-product-images-gallery]');
      }
      var $inputs = $panel.find(':input[name]').not('[type="hidden"][name="action"]');
      if (tabId === 'pricing') {
        $inputs = $inputs.add($panel.find(':input[name]').filter(function () {
          return $(this).closest('[data-at-tab-panel="pricing"]').length > 0;
        }));
      }
      return $inputs;
    }

    function serializeTab(tabId) {
      if (tabId === 'images') {
        var ids = [];
        tabPanel('images').find('[data-at-product-images-gallery] [data-image-id]').each(function () {
          ids.push($(this).attr('data-image-id') || '');
        });
        return ids.join(',');
      }
      var parts = [];
      fieldsForTab(tabId).each(function () {
        var $el = $(this);
        var name = $el.attr('name');
        if (!name) {
          return;
        }
        var type = ($el.attr('type') || '').toLowerCase();
        if (type === 'checkbox' || type === 'radio') {
          parts.push(name + '=' + ($el.is(':checked') ? ($el.val() || 'on') : ''));
        } else {
          parts.push(name + '=' + ($el.val() || ''));
        }
      });
      return parts.join('\n');
    }

    function captureSnapshots() {
      $root.find('[data-at-tab-panel]').each(function () {
        var tab = $(this).attr('data-at-tab-panel');
        if (tab) {
          snapshots[tab] = serializeTab(tab);
        }
      });
    }

    function isDirty(tabId) {
      if (tabId === undefined || tabId === null) {
        tabId = activeTab();
      }
      if (snapshots[tabId] === undefined) {
        return false;
      }
      return snapshots[tabId] !== serializeTab(tabId);
    }

    function setUnsavedUi(tabId, dirty) {
      $root.find('[data-at-tab-unsaved="' + tabId + '"]').toggleClass('hidden', !dirty);
    }

    function refreshDirty(tabId) {
      if (!tabId) {
        $root.find('[data-at-tab-panel]').each(function () {
          refreshDirty($(this).attr('data-at-tab-panel'));
        });
        return;
      }
      setUnsavedUi(tabId, isDirty(tabId));
    }

    function syncImageOrderHidden() {
      var ids = [];
      $root.find('[data-at-product-images-gallery] [data-image-id]').each(function () {
        ids.push($(this).attr('data-image-id'));
      });
      $('#at-image-order-from-gallery').val(ids.join(','));
    }

    function openTab(tabId) {
      var $btn = $root.find('[data-admin-tab="' + tabId + '"]').first();
      if ($btn.length) {
        $btn.trigger('click');
      }
    }

    function restoreTab(tabId) {
      snapshots[tabId] = serializeTab(tabId);
      refreshDirty(tabId);
    }

    captureSnapshots();
    refreshDirty();

    $root.on('input change', '[data-at-tab-panel] :input', function () {
      var tab = $(this).closest('[data-at-tab-panel]').attr('data-at-tab-panel');
      if (tab) {
        refreshDirty(tab);
      }
    });
    $root.on('click', '[data-at-set-primary], [data-at-delete-image-form]', function () {
      window.setTimeout(function () {
        captureSnapshots();
        refreshDirty('images');
      }, 400);
    });

    $root.on('mousedown', '[data-at-save-action]', function () {
      applySaveAction($(this));
    });
    $root.on('keydown', '[data-at-save-action]', function (e) {
      if (e.key === 'Enter' || e.key === ' ') {
        applySaveAction($(this));
      }
    });

    $form.on('submit', function () {
      var $focused = $(document.activeElement);
      if ($focused.is('[data-at-save-action]')) {
        applySaveAction($focused);
      }
      if (!$postAction.val()) {
        var tab = activeTab();
        var $tabBtn = $root.find('[data-at-tab-save="' + tab + '"]').filter('[data-at-save-action]').first();
        applySaveAction($tabBtn);
      }
    });

    $root.on('click', '[data-at-tab-save], [data-at-save-pricing-calc]', function () {
      applySaveAction($(this));
      var tab = $(this).attr('data-at-tab-save');
      if (tab === 'images') {
        syncImageOrderHidden();
      }
      if (tab === 'pricing' || $(this).is('[data-at-save-pricing-calc]')) {
        $('[data-at-pricing-save-mode]').val('save_pricing_calc');
      } else {
        $('[data-at-pricing-save-mode]').val('');
      }
    });

    function closeUnsavedModal() {
      $modal.removeClass('is-open').attr('aria-hidden', 'true');
      $('body').removeClass('at-modal-open');
      pendingTab = null;
    }

    window.atProductEditRequestTab = function (target) {
      var current = activeTab();
      if (!target || target === current || !isDirty(current)) {
        return true;
      }
      pendingTab = target;
      $modal.addClass('is-open').attr('aria-hidden', 'false');
      $('body').addClass('at-modal-open');
      return false;
    };

    $modal.on('click', '[data-at-product-unsaved-close], [data-at-product-unsaved-stay]', closeUnsavedModal);
    $modal.on('click', function (ev) {
      if (ev.target === $modal[0]) {
        closeUnsavedModal();
      }
    });
    $modal.on('click', '[data-at-product-unsaved-discard]', function () {
      var current = activeTab();
      if (pendingTab) {
        closeUnsavedModal();
        window.location.reload();
      } else {
        restoreTab(current);
        closeUnsavedModal();
      }
    });
    $modal.on('click', '[data-at-product-unsaved-save]', function () {
      var current = activeTab();
      var $saveBtn = $root.find('[data-at-tab-save="' + current + '"]').first();
      closeUnsavedModal();
      if ($saveBtn.length && !$saveBtn.prop('disabled')) {
        if (pendingTab) {
          $saveBtn.one('click', function () {
            window.setTimeout(function () {
              openTab(pendingTab);
            }, 0);
          });
        }
        $saveBtn.trigger('click');
      }
    });

    var failTab = $form.attr('data-at-fail-tab');
    if (failTab) {
      openTab(failTab);
    }
  }

  $(function () {
    initAdminSidebarToggle();
    if (window.AtSearchableMaterialSelect) {
      window.AtSearchableMaterialSelect.mountAll(document);
    }
    $('[data-admin-tab]').on('click', function (e) {
      e.preventDefault();
      var target = $(this).data('admin-tab');
      var $root = $(this).closest('[data-at-product-edit]');
      if ($root.length && typeof window.atProductEditRequestTab === 'function') {
        if (!window.atProductEditRequestTab(target)) {
          return;
        }
      }
      var $scope = $root.length ? $root : $(this).closest('.at-admin-tabs').parent();
      $(this).closest('.at-admin-tabs').find('[data-admin-tab]').removeClass('is-active');
      $(this).addClass('is-active');
      $scope.find('[data-admin-panel]').addClass('hidden');
      $scope.find('[data-admin-panel="' + target + '"]').removeClass('hidden');
      if (window.AtSearchableMaterialSelect) {
        var $panel = $scope.find('[data-admin-panel="' + target + '"]');
        if ($panel.length) {
          window.AtSearchableMaterialSelect.mountAll($panel[0]);
        }
      }
    });

    var $productEdit = $('[data-at-product-edit]');
    if ($productEdit.length && window.location.hash.length > 1) {
      var hashTab = window.location.hash.substring(1);
      if ($productEdit.find('[data-admin-tab="' + hashTab + '"]').length) {
        $productEdit.find('[data-admin-tab="' + hashTab + '"]').trigger('click');
      }
    }
    $('.js-image-sortable li').each(function (i) {
      $(this).attr('data-order', i + 1);
    });
    initAdminRefresh();
    initAdminNotifications();
    initNotificationCenter();
    initSecretCredentialToggles();
    initAdminSlugSync();
    initAdminSkuFill();
    initAdminTabbedFormValidation();
    initProductEditValidation();
    initProductTabSave();
    initAdminProductDynamicRows();
    initUnifiedProductIngredients();
    initAdminProductPricingPanel();
    initAdminMaterialRateModal();
    initAdminPricingDynamicRows();
    initAdminPricingReview();
    initAdminVariantSellingDirty();
    initPricingAcceptSaveAll();
    initAdminProductImages();
    initAdminMediaLibrary();
    initSubmitOnce();
    initAdminFlashDismiss();
    initSettingsTabsNav();
    initDeliverySlotReorder();
    initCategoryReorder();
  });
})(jQuery);
