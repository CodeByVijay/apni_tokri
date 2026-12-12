<?php

declare(strict_types=1);

$svPromo = class_exists('PartnerStorefrontVisibility') ? PartnerStorefrontVisibility::getConfig() : [];
if (empty($svPromo['show_homepage'])) {
    return;
}
?>
<section class="at-section at-section--white at-partner-promo-section" id="partner-program" aria-labelledby="at-partner-promo-title">
    <div class="at-container">
        <div class="at-partner-promo">
            <div class="at-partner-promo__glow" aria-hidden="true"></div>
            <span class="at-partner-promo__particle" aria-hidden="true"></span>
            <span class="at-partner-promo__particle" aria-hidden="true"></span>
            <span class="at-partner-promo__particle" aria-hidden="true"></span>
            <div class="at-partner-promo__grid">
                <div class="at-partner-promo__content">
                    <span class="at-partner-promo__eyebrow">
                        <?= Security::escape((string) ($svPromo['footer_title'] ?: 'Partner Program')) ?>
                    </span>
                    <h2 id="at-partner-promo-title" class="at-partner-promo__title">
                        <?= Security::escape((string) $svPromo['home_heading']) ?>
                    </h2>
                    <p class="at-partner-promo__desc">
                        <?= Security::escape((string) $svPromo['home_description']) ?>
                    </p>
                    <ul class="at-partner-promo__benefits" aria-label="Program highlights">
                        <li><?= at_icon('tag', 'at-partner-promo__bicon') ?><span>Personal Coupons</span></li>
                        <li><?= at_icon('users', 'at-partner-promo__bicon') ?><span>Referral Links</span></li>
                        <li><?= at_icon('chart', 'at-partner-promo__bicon') ?><span>Performance Tracking</span></li>
                    </ul>
                    <div class="at-partner-promo__actions">
                        <a href="<?= Security::escape((string) $svPromo['portal_url']) ?>"
                           target="_blank" rel="noopener noreferrer"
                           class="at-partner-promo__btn-primary at-focusable">
                            <?= Security::escape((string) $svPromo['home_primary_cta']) ?>
                        </a>
                        <?php if (!empty($svPromo['home_show_secondary']) && (string) ($svPromo['login_url'] ?? '') !== ''): ?>
                            <a href="<?= Security::escape((string) $svPromo['login_url']) ?>"
                               target="_blank" rel="noopener noreferrer"
                               class="at-partner-promo__btn-secondary at-focusable">
                                <?= Security::escape((string) $svPromo['home_secondary_cta']) ?>
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="at-partner-promo__visual" aria-hidden="true">
                    <svg class="at-partner-promo__svg" viewBox="0 0 360 220" fill="none" xmlns="http://www.w3.org/2000/svg">
                        <defs>
                            <clipPath id="at-partner-promo-coupon-clip">
                                <rect x="234" y="44" width="88" height="24" rx="12"/>
                            </clipPath>
                            <linearGradient id="at-partner-promo-coupon-shine">
                                <stop stop-color="#fff" stop-opacity="0"/>
                                <stop offset="0.5" stop-color="#fff" stop-opacity="0.5"/>
                                <stop offset="1" stop-color="#fff" stop-opacity="0"/>
                            </linearGradient>
                        </defs>
                        <rect x="16" y="16" width="328" height="188" rx="18" fill="rgba(255,255,255,0.08)" stroke="rgba(246,201,69,0.28)" stroke-width="1.2"/>
                        <circle cx="56" cy="56" r="18" fill="#F6C945" fill-opacity="0.22" stroke="#F6C945" stroke-width="1.5"/>
                        <circle cx="56" cy="52" r="5" fill="#F6C945"/>
                        <path d="M46 66c2.5-4.2 17.5-4.2 20 0" stroke="#F6C945" stroke-width="1.6" stroke-linecap="round"/>
                        <rect x="86" y="44" width="112" height="10" rx="5" fill="rgba(255,255,255,0.85)"/>
                        <rect x="86" y="61" width="76" height="7" rx="3.5" fill="rgba(255,255,255,0.45)"/>
                        <rect x="234" y="44" width="88" height="24" rx="12" fill="#F6C945"/>
                        <g clip-path="url(#at-partner-promo-coupon-clip)">
                            <rect class="at-partner-promo__coupon-shine" x="234" y="44" width="32" height="24" fill="url(#at-partner-promo-coupon-shine)"/>
                        </g>
                        <rect x="250" y="53" width="56" height="6" rx="3" fill="#103322"/>
                        <rect x="38" y="94" width="134" height="44" rx="10" fill="rgba(16,51,34,0.65)" stroke="rgba(255,255,255,0.14)"/>
                        <rect x="50" y="106" width="58" height="7" rx="3.5" fill="#F6C945"/>
                        <rect x="50" y="120" width="96" height="6" rx="3" fill="rgba(255,255,255,0.55)"/>
                        <rect x="188" y="94" width="134" height="44" rx="10" fill="rgba(16,51,34,0.65)" stroke="rgba(255,255,255,0.14)"/>
                        <rect x="200" y="106" width="66" height="7" rx="3.5" fill="rgba(255,255,255,0.85)"/>
                        <rect x="200" y="120" width="88" height="6" rx="3" fill="rgba(246,201,69,0.75)"/>
                        <rect x="38" y="150" width="284" height="38" rx="10" fill="rgba(255,255,255,0.06)"/>
                        <g class="at-partner-promo__bars">
                            <rect x="54" y="168" width="28" height="12" rx="3" fill="rgba(255,255,255,0.32)"/>
                            <rect x="92" y="162" width="28" height="18" rx="3" fill="rgba(255,255,255,0.48)"/>
                            <rect x="130" y="157" width="28" height="23" rx="3" fill="#F6C945" fill-opacity="0.75"/>
                            <rect x="168" y="153" width="28" height="27" rx="3" fill="#F6C945"/>
                        </g>
                        <path class="at-partner-promo__graph-line" d="M218 172l22-12 18 6 28-14" stroke="#F6C945" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>
                        <circle class="at-partner-promo__graph-point" cx="286" cy="152" r="3.5" fill="#F6C945"/>
                    </svg>
                </div>
            </div>
        </div>
    </div>
</section>
<script <?= Security::cspNonceAttr() ?>>
(() => {
    if (!('IntersectionObserver' in window)) return;

    const banner = document.currentScript.previousElementSibling.querySelector('.at-partner-promo');
    new IntersectionObserver(([entry]) => {
        entry.target.classList.toggle('at-partner-promo--visible', entry.isIntersecting);
    }).observe(banner);
})();
</script>
