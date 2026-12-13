<?php

declare(strict_types=1);

/**
 * First-party cookie consent — banner + preferences dialog.
 * Rendered once by includes/layout/footer-public.php. Behaviour lives in
 * assets/js/meta-consent.js; styles in assets/css/consent.css.
 * Hidden by default — JS reveals the banner only when no valid consent exists.
 */
$consentPrivacyUrl = url_base() . '/page/privacy-policy';
$consentBrandName = class_exists('AppSettings') ? (string) AppSettings::get('site.name', 'Veggie Tokri') : 'Veggie Tokri';
?>
<div id="at-consent" class="at-consent" hidden>
    <div class="at-consent__card" role="region" aria-labelledby="at-consent-title">
        <div class="at-consent__top">
            <div class="at-consent__icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3 5 6v5.5c0 4.4 3 8 7 9.5 4-1.5 7-5.1 7-9.5V6l-7-3z"/><path d="m9 12 2.2 2.2L15.5 10"/></svg>
            </div>
            <div class="at-consent__body">
                <div class="at-consent__kicker"><?= Security::escape($consentBrandName) ?> Privacy</div>
                <h2 class="at-consent__title" id="at-consent-title">Your privacy matters</h2>
                <p class="at-consent__text">We use cookies to keep your basket and sign-in working. With your permission, we also use analytics and marketing cookies to improve your shopping experience. <a class="at-consent__link at-focusable" href="<?= Security::escape($consentPrivacyUrl) ?>">Privacy Policy</a></p>
            </div>
        </div>
        <div class="at-consent__actions">
            <button type="button" class="at-consent__btn at-consent__btn--primary at-focusable" data-consent-accept>Accept All</button>
            <button type="button" class="at-consent__btn at-consent__btn--secondary at-focusable" data-consent-reject>Reject Optional</button>
            <button type="button" class="at-consent__btn at-consent__btn--link at-focusable" data-consent-manage>Manage Preferences</button>
        </div>
    </div>
</div>

<div id="at-consent-modal" class="at-consent-modal" hidden>
    <div class="at-consent-modal__backdrop" data-consent-close></div>
    <div class="at-consent-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="at-consent-modal-title">
        <div class="at-consent-modal__head">
            <div class="at-consent-modal__brand-wrap">
                <div class="at-consent-modal__shield" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3 5 6v5.5c0 4.4 3 8 7 9.5 4-1.5 7-5.1 7-9.5V6l-7-3z"/><path d="m9 12 2.2 2.2L15.5 10"/></svg>
                </div>
                <div>
                    <span class="at-consent-modal__brand"><?= Security::escape($consentBrandName) ?></span>
                    <h2 class="at-consent-modal__title" id="at-consent-modal-title">Cookie Preferences</h2>
                </div>
            </div>
            <button type="button" class="at-consent-modal__close at-focusable" data-consent-close aria-label="Close cookie preferences">
                <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M6 6l12 12M18 6 6 18"/></svg>
            </button>
        </div>
        <p class="at-consent-modal__intro">Manage your cookie settings below. Essential cookies remain active so your cart and account work securely. Read our <a class="at-consent__link at-focusable" href="<?= Security::escape($consentPrivacyUrl) ?>">Privacy Policy</a>.</p>

        <div class="at-consent-cats">
            <div class="at-consent-cat at-consent-cat--essential">
                <div class="at-consent-cat__info">
                    <div class="at-consent-cat__head">
                        <span class="at-consent-cat__name">Essential Cookies</span>
                        <span class="at-consent-cat__locked">
                            <svg viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                            Required
                        </span>
                    </div>
                    <span class="at-consent-cat__desc">Required for login, shopping cart, checkout and website security.</span>
                </div>
                <div class="at-consent-cat__control">
                    <label class="at-switch at-switch--locked" aria-label="Essential cookies (always enabled)">
                        <input type="checkbox" id="at-consent-essential" checked disabled aria-disabled="true" tabindex="-1">
                        <span class="at-switch__track" aria-hidden="true"></span>
                    </label>
                    <span class="at-consent-cat__state is-on">Always On</span>
                </div>
            </div>

            <div class="at-consent-cat">
                <div class="at-consent-cat__info">
                    <label class="at-consent-cat__name" for="at-consent-analytics">Analytics Cookies</label>
                    <span class="at-consent-cat__desc">Help us understand website visits, product views and shopping activity.</span>
                </div>
                <div class="at-consent-cat__control">
                    <label class="at-switch">
                        <input type="checkbox" id="at-consent-analytics" data-consent-pref="analytics">
                        <span class="at-switch__track" aria-hidden="true"></span>
                        <span class="sr-only">Allow analytics cookies</span>
                    </label>
                    <span class="at-consent-cat__state" data-consent-state="analytics">Disabled</span>
                </div>
            </div>

            <div class="at-consent-cat">
                <div class="at-consent-cat__info">
                    <label class="at-consent-cat__name" for="at-consent-marketing">Marketing &amp; Advertising</label>
                    <span class="at-consent-cat__desc">Help measure advertising performance and improve our campaigns.</span>
                </div>
                <div class="at-consent-cat__control">
                    <label class="at-switch">
                        <input type="checkbox" id="at-consent-marketing" data-consent-pref="marketing">
                        <span class="at-switch__track" aria-hidden="true"></span>
                        <span class="sr-only">Allow marketing cookies</span>
                    </label>
                    <span class="at-consent-cat__state" data-consent-state="marketing">Disabled</span>
                </div>
            </div>
        </div>

        <p id="at-consent-save-status" class="at-consent-modal__status" role="status"></p>
        <div class="at-consent-modal__actions">
            <button type="button" class="at-consent__btn at-consent__btn--primary at-focusable" data-consent-accept>Accept All</button>
            <button type="button" class="at-consent__btn at-consent__btn--soft at-focusable" data-consent-save>Save My Preferences</button>
            <button type="button" class="at-consent__btn at-consent__btn--secondary at-focusable" data-consent-reject>Reject Optional</button>
        </div>
    </div>
</div>
