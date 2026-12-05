(function () {
    'use strict';
    var ajaxUrl = document.getElementById('acr-ajax');
    var csrfEl = document.getElementById('acr-csrf');
    if (!ajaxUrl || !csrfEl) return;

    var base = ajaxUrl.value;
    var csrf = csrfEl.value;
    var drawer = document.getElementById('acr-drawer');
    var backdrop = document.getElementById('acr-drawer-backdrop');
    var closeBtn = document.getElementById('acr-drawer-close');
    var customerLabel = document.getElementById('acr-drawer-customer');
    var localeSel = document.getElementById('acr-locale');
    var templateSel = document.getElementById('acr-template');
    var marginBox = document.getElementById('acr-margin-box');
    var emailSubject = document.getElementById('acr-email-subject');
    var emailFrame = document.getElementById('acr-email-frame');
    var waPreview = document.getElementById('acr-wa-preview');
    var historyList = document.getElementById('acr-history');
    var recoveryStats = document.getElementById('acr-recovery-stats');
    var hidCust = document.getElementById('acr-drawer-customer-id');
    var hidCart = document.getElementById('acr-drawer-cart-id');
    var hidOrder = document.getElementById('acr-drawer-order-id');
    var hidKind = document.getElementById('acr-drawer-recovery-kind');
    var couponExisting = document.getElementById('acr-coupon-existing');
    var couponCreate = document.getElementById('acr-coupon-create');
    var busy = false;
    var statusEl = document.getElementById('acr-inline-status');
    var statusTimer = null;
    var recipientEmail = document.getElementById('acr-recipient-email');
    var recipientMobile = document.getElementById('acr-recipient-mobile');
    var lastContacts = null;

    function showInlineStatus(message, kind) {
        if (!statusEl) return;
        kind = kind || 'info';
        statusEl.textContent = message;
        statusEl.classList.remove('hidden', 'at-alert--error', 'at-alert--success', 'at-alert--warning');
        statusEl.classList.add('at-alert');
        if (kind === 'error') statusEl.classList.add('at-alert--error');
        else if (kind === 'success') statusEl.classList.add('at-alert--success');
        else statusEl.classList.add('at-alert--warning');
        if (statusTimer) clearTimeout(statusTimer);
        statusTimer = setTimeout(function () {
            statusEl.classList.add('hidden');
        }, kind === 'error' ? 12000 : 8000);
    }

    function token() {
        return 't' + Date.now() + '-' + Math.random().toString(36).slice(2, 10);
    }

    function applyContacts(c) {
        lastContacts = c || null;
        var emailBtn = document.getElementById('acr-send-email');
        var waBtn = document.getElementById('acr-send-whatsapp');
        if (recipientEmail) {
            recipientEmail.textContent = c && c.email_ready && c.email
                ? c.email
                : 'No valid email on file';
        }
        if (recipientMobile) {
            recipientMobile.textContent = c && c.mobile_ready && c.mobile_masked
                ? c.mobile_masked
                : 'No valid mobile on file';
        }
        if (emailBtn) {
            emailBtn.disabled = !(c && c.email_ready);
            emailBtn.title = c && c.email_ready ? '' : 'Add a valid email on the customer profile.';
        }
        if (waBtn) {
            waBtn.disabled = !(c && c.mobile_ready);
            waBtn.title = c && c.mobile_ready ? '' : 'Add a valid mobile on the customer profile.';
        }
    }

    function restoreSendButtonState(btn) {
        if (!btn || !btn.dataset.acrBusy) {
            return;
        }
        delete btn.dataset.acrBusy;
        if (lastContacts) {
            applyContacts(lastContacts);
        } else {
            btn.disabled = false;
        }
    }

    function post(action, data, btn) {
        if (busy && action === 'send') {
            return Promise.resolve({ success: false, message: 'Please wait…' });
        }
        if (action === 'send') busy = true;
        if (btn) {
            btn.disabled = true;
            btn.dataset.acrBusy = '1';
        }
        var body = new FormData();
        body.append('action', action);
        body.append('_csrf_token', csrf);
        Object.keys(data).forEach(function (k) {
            if (data[k] !== undefined && data[k] !== null) body.append(k, String(data[k]));
        });
        return fetch(base, { method: 'POST', body: body, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .finally(function () {
                if (action === 'send') busy = false;
                if (btn) restoreSendButtonState(btn);
            });
    }

    function basePayload() {
        return {
            customer_id: hidCust.value,
            cart_id: hidCart.value,
            order_id: hidOrder.value || '',
            recovery_kind: hidKind.value,
            locale: localeSel.value,
            template_mode: templateSel.value,
        };
    }

    function couponPayload() {
        var modeEl = document.querySelector('input[name="acr-coupon-mode"]:checked');
        var mode = modeEl ? modeEl.value : 'none';
        var out = { coupon_mode: mode };
        if (mode === 'existing') {
            out.coupon_id = couponExisting ? couponExisting.value : '';
        }
        if (mode === 'create') {
            out.coupon_discount_type = document.getElementById('acr-discount-type').value;
            out.coupon_discount_value = document.getElementById('acr-discount-value').value;
            out.coupon_min_cart = document.getElementById('acr-min-cart').value;
            out.coupon_max_discount = document.getElementById('acr-max-discount').value;
            out.coupon_ends_at = document.getElementById('acr-ends-at').value;
        }
        return out;
    }

    function renderMargin(m) {
        if (!marginBox) return;
        if (!m) {
            marginBox.innerHTML = '<strong>Discount impact</strong><p class="at-muted m-0 mt-1">Choose a coupon to estimate discount. Margin appears when verified product costs exist.</p>';
            return;
        }
        if (!m.available) {
            marginBox.innerHTML = '<strong>Discount impact</strong><p class="at-muted m-0 mt-1">' + (m.message || 'Margin preview unavailable.') + '</p>';
            return;
        }
        marginBox.innerHTML =
            '<strong>Discount impact</strong>' +
            '<p class="m-0 mt-1">Est. discount: <strong>₹' + (m.discount_inr != null ? m.discount_inr : '—') + '</strong>' +
            (m.margin_inr != null ? ' · Est. margin after discount: <strong>₹' + m.margin_inr + '</strong>' : '') +
            (m.margin_percent != null ? ' (' + m.margin_percent + '%)' : '') + '</p>';
    }

    function fillTemplates(meta) {
        var opts = templateSel;
        var cur = opts.value;
        opts.innerHTML = '';
        var smart = document.createElement('option');
        smart.value = 'smart';
        smart.textContent = 'Smart selection (recommended)';
        opts.appendChild(smart);
        (meta.templates && meta.templates.email ? meta.templates.email : []).forEach(function (t) {
            var o = document.createElement('option');
            o.value = String(t.id);
            o.textContent = t.label;
            opts.appendChild(o);
        });
        if (cur && Array.prototype.some.call(opts.options, function (o) { return o.value === cur; })) {
            opts.value = cur;
        }
    }

    function fillCoupons(list) {
        if (!couponExisting) return;
        couponExisting.innerHTML = '<option value="">— Select coupon —</option>';
        (list || []).forEach(function (c) {
            var o = document.createElement('option');
            o.value = String(c.id);
            o.textContent = c.label;
            couponExisting.appendChild(o);
        });
    }

    function formatGate(gate) {
        if (!gate || gate.ok) return '';
        return gate.message || '';
    }

    function renderRecoveryStats(summary) {
        if (!recoveryStats) return;
        if (!summary) {
            recoveryStats.textContent = '';
            return;
        }
        var parts = [];
        var okCount = summary.successful_count != null ? summary.successful_count : 0;
        parts.push(okCount + ' successful');
        if (summary.last_successful_at) {
            parts.push('last success ' + summary.last_successful_at);
        }
        if (summary.last_attempt_at) {
            parts.push('latest attempt ' + summary.last_attempt_at);
        }
        recoveryStats.textContent = parts.join(' · ');
    }

    function fillHistory(rows) {
        if (!historyList) return;
        historyList.innerHTML = '';
        if (!rows || !rows.length) {
            var li = document.createElement('li');
            li.textContent = 'No reminders yet.';
            historyList.appendChild(li);
            return;
        }
        rows.forEach(function (r) {
            var li = document.createElement('li');
            li.className = 'border border-gray-100 rounded p-2 bg-[var(--at-surface-2)]';
            var title = document.createElement('div');
            title.textContent = (r.status_label || r.status || 'Reminder')
                + (r.theme ? ' · ' + r.theme : '')
                + (r.at ? ' · attempted ' + r.at : '');
            li.appendChild(title);
            if (r.successful_at) {
                var okLine = document.createElement('div');
                okLine.className = 'mt-1';
                okLine.textContent = 'Delivered (transport accepted) ' + r.successful_at;
                li.appendChild(okLine);
            }
            if (r.error_message) {
                var err = document.createElement('div');
                err.className = 'mt-1 text-[var(--at-danger,#dc2626)]';
                err.textContent = r.error_message;
                li.appendChild(err);
            }
            if (r.can_retry) {
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'at-btn at-btn--secondary at-btn--sm at-focusable mt-2';
                btn.textContent = 'Retry email';
                btn.addEventListener('click', function () {
                    post('email_retry', { customer_id: hidCust.value, reminder_id: r.id }, btn).then(function (res) {
                        if (!res.success) {
                            showInlineStatus((res.error && res.error.message) || res.message || 'Retry failed', 'error');
                            return;
                        }
                        showInlineStatus('Email queued for retry.', 'success');
                        loadMeta();
                    });
                });
                li.appendChild(btn);
            }
            historyList.appendChild(li);
        });
    }

    function loadMeta() {
        return post('meta', Object.assign({ customer_id: hidCust.value }, { locale: localeSel.value }), null).then(function (res) {
            if (!res.success) return;
            var d = res.data || {};
            fillTemplates(d);
            fillCoupons(d.coupons);
            fillHistory(d.history);
            renderRecoveryStats(d.recovery_summary);
            if (d.contacts) applyContacts(d.contacts);
            if (d.recovery_summary && d.recovery_summary.email_send_gate && !d.recovery_summary.email_send_gate.ok) {
                var emailGateMsg = formatGate(d.recovery_summary.email_send_gate);
                if (emailGateMsg && d.recovery_summary.email_send_gate.code === 'pending_email') {
                    showInlineStatus(emailGateMsg, 'warning');
                }
            }
        });
    }

    function refreshPreview(btn) {
        var payload = Object.assign({}, basePayload(), couponPayload());
        return post('preview', payload, btn).then(function (res) {
            if (!res.success) {
                showInlineStatus((res.error && res.error.message) || res.message || 'Preview failed', 'error');
                return;
            }
            if (statusEl) statusEl.classList.add('hidden');
            var d = res.data || res;
            if (emailSubject) emailSubject.textContent = d.email_subject || '';
            if (emailFrame) {
                var doc = emailFrame.contentDocument || emailFrame.contentWindow.document;
                doc.open();
                doc.write(d.email_html || '<p>No preview</p>');
                doc.close();
            }
            if (waPreview) waPreview.textContent = d.whatsapp_message || '';
            renderMargin(d.margin);
            if (d.contacts) applyContacts(d.contacts);
        });
    }

    function refreshMargin() {
        var payload = Object.assign({ customer_id: hidCust.value }, couponPayload());
        post('coupon_margin', payload, null).then(function (res) {
            if (res.success) renderMargin((res.data || {}).margin);
        });
    }

    function openDrawer(row) {
        hidCust.value = row.getAttribute('data-customer-id');
        hidCart.value = row.getAttribute('data-cart-id') || '0';
        hidOrder.value = row.getAttribute('data-order-id') || '0';
        hidKind.value = row.getAttribute('data-recovery-kind') || 'merchandise_cart';
        if (customerLabel) customerLabel.textContent = row.getAttribute('data-customer-label') || ('Customer #' + hidCust.value);
        drawer.classList.remove('hidden');
        drawer.setAttribute('aria-hidden', 'false');
        loadMeta().then(function () { return refreshPreview(null); });
    }

    function closeDrawer() {
        drawer.classList.add('hidden');
        drawer.setAttribute('aria-hidden', 'true');
        var waConfirm = document.getElementById('acr-wa-confirm');
        if (waConfirm) waConfirm.classList.add('hidden');
        var waSend = document.getElementById('acr-send-whatsapp');
        if (waSend && waSend.dataset.acrReminderId) delete waSend.dataset.acrReminderId;
        if (statusEl) statusEl.classList.add('hidden');
    }

    document.querySelectorAll('.js-acr-open').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var row = btn.closest('[data-customer-id]');
            if (row) openDrawer(row);
        });
    });
    if (backdrop) backdrop.addEventListener('click', closeDrawer);
    if (closeBtn) closeBtn.addEventListener('click', closeDrawer);

    if (localeSel) {
        localeSel.addEventListener('change', function () {
            loadMeta().then(function () { return refreshPreview(null); });
        });
    }
    if (templateSel) templateSel.addEventListener('change', function () { refreshPreview(null); });

    document.querySelectorAll('input[name="acr-coupon-mode"]').forEach(function (r) {
        r.addEventListener('change', function () {
            var mode = document.querySelector('input[name="acr-coupon-mode"]:checked');
            var v = mode ? mode.value : 'none';
            if (couponExisting) couponExisting.disabled = v !== 'existing';
            if (couponCreate) couponCreate.classList.toggle('hidden', v !== 'create');
            refreshMargin();
            refreshPreview(null);
        });
    });
    if (couponExisting) couponExisting.addEventListener('change', function () { refreshMargin(); refreshPreview(null); });
    ['acr-discount-type', 'acr-discount-value', 'acr-min-cart', 'acr-max-discount', 'acr-ends-at'].forEach(function (id) {
        var el = document.getElementById(id);
        if (el) el.addEventListener('change', function () { refreshMargin(); refreshPreview(null); });
    });

    var refreshBtn = document.getElementById('acr-refresh-preview');
    if (refreshBtn) refreshBtn.addEventListener('click', function () { refreshPreview(refreshBtn); });

    var emailBtn = document.getElementById('acr-send-email');
    if (emailBtn) {
        emailBtn.addEventListener('click', function () {
            if (!window.confirm('Queue recovery email to this customer?')) return;
            var payload = Object.assign({}, basePayload(), couponPayload(), {
                channel: 'email',
                idempotency_token: token(),
            });
            post('send', payload, emailBtn).then(function (res) {
                if (!res.success) {
                    var errMsg = (res.error && res.error.message) || res.message || 'Send failed';
                    showInlineStatus(errMsg, 'error');
                    loadMeta();
                    return;
                }
                var d = res.data || res;
                showInlineStatus(d.duplicate ? 'This reminder was already recorded.' : 'Email queued for delivery.', 'success');
                loadMeta();
            });
        });
    }

    var waConfirmBtn = document.getElementById('acr-wa-confirm');
    if (waConfirmBtn) {
        waConfirmBtn.addEventListener('click', function () {
            var waBtn = document.getElementById('acr-send-whatsapp');
            var rid = waBtn && waBtn.dataset.acrReminderId ? parseInt(waBtn.dataset.acrReminderId, 10) : 0;
            if (!rid) {
                showInlineStatus('No pending WhatsApp reminder to confirm.', 'error');
                return;
            }
            post('whatsapp_confirm', { customer_id: hidCust.value, reminder_id: rid }, waConfirmBtn).then(function (res) {
                if (!res.success) {
                    showInlineStatus((res.error && res.error.message) || res.message || 'Could not confirm.', 'error');
                    return;
                }
                showInlineStatus('WhatsApp reminder marked as manually sent.', 'success');
                waConfirmBtn.classList.add('hidden');
                if (waBtn) delete waBtn.dataset.acrReminderId;
                loadMeta();
            });
        });
    }

    var waBtn = document.getElementById('acr-send-whatsapp');
    if (waBtn) {
        waBtn.addEventListener('click', function () {
            if (!window.confirm('Open WhatsApp compose? This does not confirm the message was delivered.')) return;
            var payload = Object.assign({}, basePayload(), couponPayload(), {
                channel: 'whatsapp',
                idempotency_token: token(),
            });
            post('send', payload, waBtn).then(function (res) {
                if (!res.success) {
                    showInlineStatus((res.error && res.error.message) || res.message || 'Could not open WhatsApp', 'error');
                    return;
                }
                var d = res.data || res;
                if (d.whatsapp_url) {
                    window.open(d.whatsapp_url, '_blank', 'noopener');
                    if (d.reminder_id) {
                        waBtn.dataset.acrReminderId = String(d.reminder_id);
                        showInlineStatus('WhatsApp compose opened. Use “Mark WhatsApp sent” below when the message is delivered.', 'success');
                        var waConfirm = document.getElementById('acr-wa-confirm');
                        if (waConfirm) waConfirm.classList.remove('hidden');
                    } else {
                        showInlineStatus('WhatsApp compose opened.', 'success');
                    }
                    loadMeta();
                } else {
                    loadMeta();
                }
            });
        });
    }
})();