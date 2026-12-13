/* First-party website events use the storefront session and CSRF token. */
(function () {
    'use strict';

    function send(fields) {
        var token = document.querySelector('meta[name="csrf-token"]');
        if (!token || !token.content) return;
        fetch((window.AT_BASE || '') + '/ajax/privacy/website-analytics.php', {
            method: 'POST',
            credentials: 'same-origin',
            keepalive: true,
            headers: { 'X-CSRF-Token': token.content, 'Accept': 'application/json' },
            body: new URLSearchParams(fields)
        }).catch(function () {});
    }

    document.addEventListener('at:consent:change', function () {
        send({ event: 'preferences' });
    });
    document.addEventListener('change', function (event) {
        var input = event.target;
        var form = input && input.closest && input.closest('[data-website-product-id]');
        if (!form || form.dataset.websiteProductId === '0' || input.name !== 'variant_id' || !input.checked || !window.ATConsent
            || !window.ATConsent.analyticsAllowed()) return;
        send({ event: 'variant_selection', product_id: form.dataset.websiteProductId, variant_id: input.value });
    });
})();
