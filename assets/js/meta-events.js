/* Consent-gated Meta Pixel and Google tag loading. */
(function () {
    'use strict';

    var cfg = window.__AT_META__ || {};
    var pixelStarted = false;
    var pixelGranted = false;
    var googleStarted = false;

    function load(url) {
        var script = document.createElement('script');
        script.async = true;
        script.src = url;
        document.head.appendChild(script);
    }

    function ready() {
        return !!(cfg.configured && cfg.pixelId && window.ATConsent && window.ATConsent.marketingAllowed());
    }

    function updatePixel() {
        if (!ready()) {
            cfg.events = [];
            if (pixelGranted) window.fbq('consent', 'revoke');
            pixelGranted = false;
            return;
        }
        if (!pixelStarted) {
            pixelStarted = true;
            if (!window.fbq) {
                var fbq = window.fbq = function () {
                    if (fbq.callMethod) fbq.callMethod.apply(fbq, arguments);
                    else fbq.queue.push(arguments);
                };
                window._fbq = window._fbq || fbq;
                fbq.push = fbq;
                fbq.loaded = true;
                fbq.version = '2.0';
                fbq.queue = [];
                load('https://connect.facebook.net/en_US/fbevents.js');
            }
            window.fbq('consent', 'grant');
            pixelGranted = true;
            window.fbq('set', 'autoConfig', false, String(cfg.pixelId));
            window.fbq('init', String(cfg.pixelId));
            window.fbq('track', 'PageView');
        } else if (!pixelGranted) {
            window.fbq('consent', 'grant');
            pixelGranted = true;
        }
    }

    function track(name, params, options) {
        updatePixel();
        if (!pixelGranted || !name) return;
        if (options && options.eventID) {
            window.fbq('track', name, params || {}, { eventID: String(options.eventID) });
        } else {
            window.fbq('track', name, params || {});
        }
    }

    function updateGoogle(isSaving) {
        if (!window.ATConsent || (!cfg.gtm && !cfg.ga4)) return;
        var analytics = window.ATConsent.analyticsAllowed();
        // The site's GTM container can include both analytics and advertising tags.
        var allowed = analytics && (!cfg.gtm || window.ATConsent.marketingAllowed());
        if (cfg.ga4) window['ga-disable-' + cfg.ga4] = !allowed;
        if (googleStarted) {
            if (cfg.gtm && !allowed && !isSaving) window.location.reload();
            return;
        }
        if (!allowed) return;
        googleStarted = true;
        window.dataLayer = window.dataLayer || [];
        if (cfg.gtm) {
            window.dataLayer.push({ 'gtm.start': Date.now(), event: 'gtm.js' });
            load('https://www.googletagmanager.com/gtm.js?id=' + encodeURIComponent(cfg.gtm));
        } else {
            window.gtag = window.gtag || function () { window.dataLayer.push(arguments); };
            window.gtag('js', new Date());
            window.gtag('config', cfg.ga4);
            load('https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(cfg.ga4));
        }
    }

    window.ATMeta = { track: track, ready: ready };
    document.addEventListener('at:consent:change', function (event) {
        updatePixel();
        updateGoogle(!!(event.detail && event.detail.saving));
    });
    document.addEventListener('at:meta:event', function (event) {
        var data = event.detail;
        if (data) track(data.name, data.params, data.options);
    });
    document.addEventListener('change', function (event) {
        var variant = event.target;
        if (!variant || !variant.matches || !variant.matches('[data-at-product-form] [data-meta-content-id]') || !variant.checked) return;
        var params = { content_ids: [variant.dataset.metaContentId], content_type: 'product', currency: cfg.currency };
        var price = Number(variant.dataset.price);
        if (price > 0) params.value = price;
        track('ViewContent', params);
    });

    document.addEventListener('visibilitychange', function () {
        if (document.hidden) return;
        updatePixel();
        updateGoogle(false);
    });
    updatePixel();
    updateGoogle(false);
    var events = cfg.events || [];
    cfg.events = [];
    events.forEach(function (event) { track(event.name, event.params, event.options); });
})();
