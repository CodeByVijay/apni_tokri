(function ($) {
    var cfg = window.AT_SUB_DASH;
    if (!cfg || !$) {
        return;
    }

    var lines = [];
    var busy = false;
    var networkMessage = 'We couldn\'t complete your request. Please try again.';

    function money(amount) {
        var n = Math.round((Number(amount) || 0) * 100) / 100;
        var whole = Math.abs(n - Math.round(n)) < 0.001;
        return '₹' + (whole ? String(Math.round(n)) : n.toFixed(2));
    }

    function showAlert(type, message) {
        var el = document.getElementById('at-sub-alert');
        if (!el) {
            return;
        }
        el.className = 'at-alert at-alert--' + type + ' at-subdash__alert';
        el.textContent = message;
        el.hidden = false;
        el.scrollIntoView({ block: 'nearest' });
    }

    function readFlash() {
        try {
            var raw = sessionStorage.getItem('atSubNotice');
            if (!raw) {
                return;
            }
            sessionStorage.removeItem('atSubNotice');
            var parsed = JSON.parse(raw);
            if (parsed && parsed.message) {
                showAlert(parsed.type || 'success', parsed.message);
            }
        } catch (e) {
            /* ignore storage failures */
        }
    }

    function flashAndReload(type, message) {
        try {
            sessionStorage.setItem('atSubNotice', JSON.stringify({ type: type, message: message }));
        } catch (e) {
            /* reload still shows the new server state */
        }
        window.location.reload();
    }

    function errorMessage(xhr) {
        if (!xhr || xhr.status === 0) {
            return networkMessage;
        }
        var body = xhr.responseJSON;
        if (body && body.error && body.error.message) {
            return body.error.message;
        }
        return networkMessage;
    }

    function actionButtons() {
        return $('#at-subdash [data-action], #at-sub-save, #at-sub-confirm, #at-sub-pause, #at-sub-resume, .at-subdash-modal [data-confirm]');
    }

    function setBusy(button, on) {
        busy = on;
        if (button) {
            button.classList.toggle('is-loading', on);
            button.setAttribute('aria-busy', on ? 'true' : 'false');
        }
        actionButtons().prop('disabled', on);
    }

    function openModal(id) {
        var el = document.getElementById(id);
        if (!el) {
            return;
        }
        el.classList.add('is-open');
        el.setAttribute('aria-hidden', 'false');
        document.body.classList.add('at-modal-open');
        var focus = el.querySelector('[data-dismiss], [data-confirm]');
        if (focus) {
            focus.focus();
        }
    }

    function closeModal(el) {
        if (!el) {
            return;
        }
        el.classList.remove('is-open');
        el.setAttribute('aria-hidden', 'true');
        if (!document.querySelector('.at-modal-backdrop.is-open')) {
            document.body.classList.remove('at-modal-open');
        }
    }

    function selectedIds() {
        var ids = [];
        $('.at-multi-day:checked').each(function () {
            ids.push(parseInt(this.value, 10));
        });
        return ids;
    }

    function selectedLabels() {
        var labels = [];
        $('.at-multi-day:checked').each(function () {
            labels.push(this.getAttribute('data-label') || this.value);
        });
        return labels;
    }

    function updateSelectionCount() {
        var n = selectedIds().length;
        var text = n === 1 ? '1 delivery selected' : n + ' deliveries selected';
        $('#at-sub-count').text(text);
        $('#at-sub-confirm').text(n > 1 ? 'Confirm basket (' + n + ' deliveries)' : 'Confirm basket');
        $('#at-sub-save').text(n > 1 ? 'Save basket draft (' + n + ' deliveries)' : 'Save basket draft');
    }

    function selectionTotal() {
        var total = 0;
        lines.forEach(function (line) {
            total += line.price * line.qty;
        });
        return Math.round(total * 100) / 100;
    }

    function renderSelected() {
        var host = document.getElementById('at-sub-selected');
        var summary = document.getElementById('at-sub-value');
        if (!host || !summary) {
            return;
        }
        host.innerHTML = '';
        if (!lines.length) {
            host.innerHTML = '<p class="text-sm at-muted">Your basket is empty. Choose fresh vegetables for this delivery.</p>';
        }
        lines.forEach(function (line) {
            var row = document.createElement('div');
            row.className = 'at-subdash__selected-row';
            var thumb = line.image
                ? '<img class="at-subdash__thumb" alt="" src="' + escapeAttr(line.image) + '">'
                : '<span class="at-subdash__thumb at-subdash__thumb--empty" aria-hidden="true">VT</span>';
            row.innerHTML = thumb +
                '<div class="min-w-0"><p class="at-subdash__item-name">' + escapeHtml(line.product_name) + '</p>' +
                '<p class="at-subdash__item-meta">' + escapeHtml(line.variant_name) + ' · ' + money(line.price) + '</p>' +
                '<div class="at-subdash__selected-tools">' +
                '<div class="at-qty at-qty--sm at-subdash__qty">' +
                '<button type="button" data-qty="-1" data-id="' + line.id + '" aria-label="Decrease quantity">−</button>' +
                '<input type="number" min="1" step="1" value="' + line.qty + '" data-qty-input="' + line.id + '" aria-label="Quantity">' +
                '<button type="button" data-qty="1" data-id="' + line.id + '" aria-label="Increase quantity">+</button>' +
                '</div>' +
                '<button type="button" class="at-btn at-btn--ghost at-btn--sm" data-remove="' + line.id + '">Remove</button>' +
                '<strong>' + money(line.price * line.qty) + '</strong>' +
                '</div></div>';
            host.appendChild(row);
        });
        var total = selectionTotal();
        var allowance = Number(cfg.allowance) || 0;
        var remain = Math.max(0, Math.round((allowance - total) * 100) / 100);
        summary.textContent = 'Selected basket value ' + money(total) + ' · Daily allowance ' + money(allowance) + ' · Remaining ' + money(remain);
    }

    function escapeHtml(value) {
        return String(value).replace(/[&<>"']/g, function (ch) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[ch];
        });
    }

    function escapeAttr(value) {
        return escapeHtml(value);
    }

    function renderResults() {
        var host = document.getElementById('at-sub-results');
        var query = ($('#at-sub-search').val() || '').toLowerCase().trim();
        if (!host) {
            return;
        }
        var matches = (cfg.catalogue || []).filter(function (item) {
            if (!query) {
                return true;
            }
            return (item.product_name + ' ' + item.variant_name).toLowerCase().indexOf(query) !== -1;
        }).slice(0, 8);
        host.innerHTML = '';
        if (!cfg.catalogue || !cfg.catalogue.length) {
            host.innerHTML = '<p class="text-sm at-muted">Fresh products are not available to add right now. Please check again shortly.</p>';
            return;
        }
        if (!matches.length) {
            host.innerHTML = '<p class="text-sm at-muted">No matching vegetables. Try another name.</p>';
            return;
        }
        matches.forEach(function (item) {
            var row = document.createElement('div');
            row.className = 'at-subdash__result';
            var thumb = item.image
                ? '<img class="at-subdash__thumb" alt="" src="' + escapeAttr(item.image) + '">'
                : '<span class="at-subdash__thumb at-subdash__thumb--empty" aria-hidden="true">VT</span>';
            row.innerHTML = thumb +
                '<div class="min-w-0"><p class="at-subdash__item-name">' + escapeHtml(item.product_name) + '</p>' +
                '<p class="at-subdash__item-meta">' + escapeHtml(item.variant_name) + ' · ' + money(item.price) + '</p></div>' +
                '<button type="button" class="at-btn at-btn--secondary at-btn--sm" data-add="' + item.id + '">Add</button>';
            host.appendChild(row);
        });
    }

    function addVariant(id) {
        var existing = lines.filter(function (line) { return line.id === id; })[0];
        if (existing) {
            existing.qty += 1;
            renderSelected();
            return;
        }
        var item = (cfg.catalogue || []).filter(function (row) { return row.id === id; })[0];
        if (!item) {
            return;
        }
        lines.push({
            id: item.id,
            product_name: item.product_name,
            variant_name: item.variant_name,
            price: Number(item.price) || 0,
            qty: 1,
            image: item.image || ''
        });
        renderSelected();
    }

    function postBasket(dayMap, confirm) {
        return $.ajax({
            url: cfg.basketUrl,
            method: 'POST',
            dataType: 'json',
            data: {
                _csrf_token: cfg.csrf,
                action: 'save',
                subscription_number: cfg.subscriptionNumber,
                confirm: confirm ? 1 : 0,
                days: dayMap
            }
        });
    }

    function linesPayload() {
        return lines.filter(function (line) { return line.qty > 0; }).map(function (line) {
            return { variant_id: line.id, qty: line.qty };
        });
    }

    function dayMapFor(ids) {
        var payload = linesPayload();
        var days = {};
        ids.forEach(function (id) {
            days[id] = { lines: payload };
        });
        return days;
    }

    function handleSaveResult(response, confirm) {
        var data = (response && response.data) || {};
        var failed = data.failed || [];
        var message = data.message || (response && response.message) || (confirm ? 'Your basket has been confirmed.' : 'Your basket draft has been saved.');
        if (failed.length) {
            showAlert(failed.length && (data.succeeded || []).length ? 'warning' : 'error', message);
            (data.succeeded || []).forEach(function (row) {
                var badge = document.querySelector('[data-day-card="' + row.day_id + '"] [data-state-label]');
                if (badge) {
                    badge.textContent = confirm ? 'Confirmed' : 'Draft saved';
                }
            });
            return;
        }
        flashAndReload('success', message);
    }

    $('#at-sub-search').on('input', renderResults);
    $('#at-sub-results').on('click', '[data-add]', function () {
        addVariant(parseInt(this.getAttribute('data-add'), 10));
    });
    $('#at-sub-selected').on('click', '[data-qty]', function () {
        var id = parseInt(this.getAttribute('data-id'), 10);
        var delta = parseInt(this.getAttribute('data-qty'), 10);
        lines.forEach(function (line) {
            if (line.id === id) {
                line.qty = Math.max(1, line.qty + delta);
            }
        });
        renderSelected();
    });
    $('#at-sub-selected').on('change', '[data-qty-input]', function () {
        var id = parseInt(this.getAttribute('data-qty-input'), 10);
        var qty = parseFloat(this.value);
        lines.forEach(function (line) {
            if (line.id === id) {
                line.qty = qty > 0 ? qty : 1;
            }
        });
        renderSelected();
    });
    $('#at-sub-selected').on('click', '[data-remove]', function () {
        var id = parseInt(this.getAttribute('data-remove'), 10);
        lines = lines.filter(function (line) { return line.id !== id; });
        renderSelected();
    });

    $('.at-multi-day').on('change', updateSelectionCount);
    $('#at-sub-all').on('click', function () {
        $('.at-multi-day').prop('checked', true);
        updateSelectionCount();
    });
    $('#at-sub-clear').on('click', function () {
        $('.at-multi-day').prop('checked', false);
        updateSelectionCount();
    });

    $('#at-sub-save').on('click', function () {
        if (busy) {
            return;
        }
        var ids = selectedIds();
        if (!ids.length) {
            showAlert('warning', 'Choose at least one delivery date.');
            return;
        }
        if (!linesPayload().length) {
            showAlert('warning', 'Your basket is empty. Choose fresh vegetables for this delivery.');
            return;
        }
        var button = this;
        setBusy(button, true);
        postBasket(dayMapFor(ids), false).done(function (response) {
            setBusy(button, false);
            handleSaveResult(response, false);
        }).fail(function (xhr) {
            setBusy(button, false);
            showAlert('error', errorMessage(xhr));
        });
    });

    $('#at-sub-confirm').on('click', function () {
        if (busy) {
            return;
        }
        var ids = selectedIds();
        if (!ids.length) {
            showAlert('warning', 'Choose at least one delivery date.');
            return;
        }
        if (!linesPayload().length) {
            showAlert('warning', 'Your basket is empty. Choose fresh vegetables for this delivery.');
            return;
        }
        var labels = selectedLabels();
        var list = document.getElementById('at-sub-confirm-dates');
        if (list) {
            list.innerHTML = '';
            labels.forEach(function (label) {
                var li = document.createElement('li');
                li.textContent = label;
                list.appendChild(li);
            });
        }
        var note = document.getElementById('at-sub-confirm-note');
        if (note) {
            note.textContent = ids.length > 1
                ? 'You are confirming ' + ids.length + ' deliveries. Selected basket value ' + money(selectionTotal()) + '.'
                : 'Selected basket value ' + money(selectionTotal()) + '.';
        }
        openModal('at-sub-confirm-modal');
    });

    $('[data-confirm="basket"]').on('click', function () {
        if (busy) {
            return;
        }
        var ids = selectedIds();
        var button = this;
        setBusy(button, true);
        postBasket(dayMapFor(ids), true).done(function (response) {
            setBusy(button, false);
            closeModal(document.getElementById('at-sub-confirm-modal'));
            handleSaveResult(response, true);
        }).fail(function (xhr) {
            setBusy(button, false);
            closeModal(document.getElementById('at-sub-confirm-modal'));
            showAlert('error', errorMessage(xhr));
        });
    });

    $('#at-subdash').on('click', '[data-action]', function () {
        if (busy) {
            return;
        }
        var action = this.getAttribute('data-action');
        var dayId = parseInt(this.getAttribute('data-day') || '0', 10);
        if (action === 'jump') {
            var card = document.getElementById('delivery-' + dayId);
            if (card) {
                card.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
            return;
        }
        if (action === 'customize') {
            $('.at-multi-day').prop('checked', false);
            $('.at-multi-day[value="' + dayId + '"]').prop('checked', true);
            updateSelectionCount();
            var editor = document.getElementById('at-sub-customize');
            if (editor) {
                editor.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
            return;
        }
        if (action === 'skip') {
            var label = this.getAttribute('data-label') || '';
            $('#at-skip-date').text(label);
            $('#at-skip-modal').data('day', dayId);
            openModal('at-skip-modal');
            return;
        }
        if (action === 'restore') {
            $('#at-restore-date').text(this.getAttribute('data-label') || '');
            $('#at-restore-modal').data('day', dayId);
            openModal('at-restore-modal');
            return;
        }
        if (action === 'accept') {
            var button = this;
            setBusy(button, true);
            $.ajax({
                url: cfg.basketUrl,
                method: 'POST',
                dataType: 'json',
                data: {
                    _csrf_token: cfg.csrf,
                    action: 'accept',
                    subscription_number: cfg.subscriptionNumber,
                    day_id: dayId
                }
            }).done(function (response) {
                var data = (response && response.data) || {};
                flashAndReload('success', data.message || 'Your basket has been confirmed.');
            }).fail(function (xhr) {
                setBusy(button, false);
                showAlert('error', errorMessage(xhr));
            });
            return;
        }
        if (action === 'confirm-saved') {
            var day = (cfg.days || []).filter(function (row) { return row.id === dayId; })[0];
            if (!day || !day.items || !day.items.length) {
                showAlert('warning', 'Your basket is empty. Choose fresh vegetables for this delivery.');
                return;
            }
            var saved = {};
            saved[dayId] = {
                lines: day.items.map(function (item) {
                    return { variant_id: item.variant_id, qty: item.qty };
                })
            };
            var savedButton = this;
            setBusy(savedButton, true);
            postBasket(saved, true).done(function (response) {
                setBusy(savedButton, false);
                handleSaveResult(response, true);
            }).fail(function (xhr) {
                setBusy(savedButton, false);
                showAlert('error', errorMessage(xhr));
            });
        }
    });

    $('[data-confirm="skip"]').on('click', function () {
        if (busy) {
            return;
        }
        var dayId = $('#at-skip-modal').data('day');
        var button = this;
        setBusy(button, true);
        $.ajax({
            url: cfg.lifecycleUrl,
            method: 'POST',
            dataType: 'json',
            data: {
                _csrf_token: cfg.csrf,
                action: 'skip',
                subscription_number: cfg.subscriptionNumber,
                day_id: dayId
            }
        }).done(function (response) {
            var data = (response && response.data) || {};
            closeModal(document.getElementById('at-skip-modal'));
            flashAndReload('success', data.message || 'Delivery skipped successfully. Your delivery credit is safe.');
        }).fail(function (xhr) {
            setBusy(button, false);
            closeModal(document.getElementById('at-skip-modal'));
            showAlert('error', errorMessage(xhr));
        });
    });

    $('[data-confirm="restore"]').on('click', function () {
        if (busy) {
            return;
        }
        var dayId = $('#at-restore-modal').data('day');
        var button = this;
        setBusy(button, true);
        $.ajax({
            url: cfg.lifecycleUrl,
            method: 'POST',
            dataType: 'json',
            data: {
                _csrf_token: cfg.csrf,
                action: 'restore',
                subscription_number: cfg.subscriptionNumber,
                day_id: dayId
            }
        }).done(function (response) {
            var data = (response && response.data) || {};
            closeModal(document.getElementById('at-restore-modal'));
            flashAndReload('success', data.message || 'Your delivery has been restored successfully.');
        }).fail(function (xhr) {
            setBusy(button, false);
            closeModal(document.getElementById('at-restore-modal'));
            showAlert('error', errorMessage(xhr));
        });
    });

    $('#at-sub-pause').on('click', function () {
        var start = $('#at-pause-start').val();
        var resume = $('#at-pause-resume').val();
        if (!start || !resume) {
            showAlert('warning', 'Choose both a pause start and a resume date.');
            return;
        }
        $('#at-pause-summary').text('Pause from ' + start + ' until ' + resume + '. Your delivery credits stay on the subscription.');
        openModal('at-pause-modal');
    });

    $('[data-confirm="pause"]').on('click', function () {
        if (busy) {
            return;
        }
        var button = this;
        setBusy(button, true);
        $.ajax({
            url: cfg.lifecycleUrl,
            method: 'POST',
            dataType: 'json',
            data: {
                _csrf_token: cfg.csrf,
                action: 'pause',
                subscription_number: cfg.subscriptionNumber,
                pause_start_date: $('#at-pause-start').val(),
                resume_on_date: $('#at-pause-resume').val()
            }
        }).done(function (response) {
            var data = (response && response.data) || {};
            flashAndReload('success', data.message || 'Your pause has been scheduled. Delivery credits are unchanged.');
        }).fail(function (xhr) {
            setBusy(button, false);
            closeModal(document.getElementById('at-pause-modal'));
            showAlert('error', errorMessage(xhr));
        });
    });

    $('#at-sub-resume').on('click', function () {
        openModal('at-resume-modal');
    });
    $('[data-confirm="resume"]').on('click', function () {
        if (busy) {
            return;
        }
        var button = this;
        setBusy(button, true);
        $.ajax({
            url: cfg.lifecycleUrl,
            method: 'POST',
            dataType: 'json',
            data: {
                _csrf_token: cfg.csrf,
                action: 'resume',
                subscription_number: cfg.subscriptionNumber
            }
        }).done(function (response) {
            var data = (response && response.data) || {};
            flashAndReload('success', data.message || 'Your subscription is active again.');
        }).fail(function (xhr) {
            setBusy(button, false);
            closeModal(document.getElementById('at-resume-modal'));
            showAlert('error', errorMessage(xhr));
        });
    });

    $('.at-sub-cancel-day').on('click', function () {
        $('#at-cancel-day-modal').data('id', $(this).data('id'));
        openModal('at-cancel-day-modal');
    });
    $('[data-confirm="cancel-day"]').on('click', function () {
        if (busy) {
            return;
        }
        var id = $('#at-cancel-day-modal').data('id');
        var button = this;
        setBusy(button, true);
        $.ajax({
            url: cfg.substitutionUrl,
            method: 'POST',
            dataType: 'json',
            data: {
                _csrf_token: cfg.csrf,
                action: 'reject',
                substitution_id: id,
                reject_resolution: 'cancel_day'
            }
        }).done(function () {
            flashAndReload('success', 'This delivery has been cancelled.');
        }).fail(function (xhr) {
            setBusy(button, false);
            closeModal(document.getElementById('at-cancel-day-modal'));
            showAlert('error', errorMessage(xhr));
        });
    });

    $('.at-sub-approve, .at-sub-partial').on('click', function () {
        if (busy) {
            return;
        }
        var button = this;
        var action = button.getAttribute('data-decision');
        setBusy(button, true);
        var payload = {
            _csrf_token: cfg.csrf,
            action: action,
            substitution_id: button.getAttribute('data-id')
        };
        if (action === 'reject') {
            payload.reject_resolution = 'partial_delivery';
        }
        $.ajax({
            url: cfg.substitutionUrl,
            method: 'POST',
            dataType: 'json',
            data: payload
        }).done(function (resp) {
            if (resp && resp.data && resp.data.requires_payment && resp.data.checkout && resp.data.checkout.mode === 'simulate') {
                var checkout = resp.data.checkout;
                $.post(cfg.base + '/ajax/payment/simulate.php', {
                    _csrf_token: cfg.csrf,
                    substitution_id: checkout.substitution_id || payload.substitution_id,
                    payment_token: checkout.token,
                    idempotency_key: checkout.idempotency_key,
                    outcome: 'success'
                }).done(function () {
                    flashAndReload('success', 'Your choice has been saved.');
                }).fail(function (xhr) {
                    setBusy(button, false);
                    showAlert('error', errorMessage(xhr));
                });
                return;
            }
            flashAndReload('success', 'Your choice has been saved.');
        }).fail(function (xhr) {
            setBusy(button, false);
            showAlert('error', errorMessage(xhr));
        });
    });

    $(document).on('click', '[data-dismiss]', function () {
        if (busy) {
            return;
        }
        closeModal(this.closest('.at-modal-backdrop'));
    });
    $(document).on('keydown', function (event) {
        if (event.key === 'Escape' && !busy) {
            document.querySelectorAll('.at-modal-backdrop.is-open').forEach(closeModal);
        }
    });

    readFlash();
    renderResults();
    renderSelected();
    updateSelectionCount();
})(window.jQuery);
