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
            <div class="at-partner-promo__bg-flow" aria-hidden="true"></div>
            <div class="at-partner-promo__glow" aria-hidden="true"></div>

            <svg class="at-partner-promo__waves" viewBox="0 0 1200 420" preserveAspectRatio="none" fill="none" aria-hidden="true">
                <defs>
                    <linearGradient id="at-pp-wave-grad-1" x1="0" y1="0" x2="1" y2="0">
                        <stop offset="0%" stop-color="#F6C945" stop-opacity="0"/>
                        <stop offset="45%" stop-color="#F6C945" stop-opacity="0.22"/>
                        <stop offset="75%" stop-color="#FFE07D" stop-opacity="0.14"/>
                        <stop offset="100%" stop-color="#F6C945" stop-opacity="0"/>
                    </linearGradient>
                    <linearGradient id="at-pp-wave-grad-2" x1="0" y1="0" x2="1" y2="0">
                        <stop offset="0%" stop-color="#6EE7A0" stop-opacity="0"/>
                        <stop offset="50%" stop-color="#F6C945" stop-opacity="0.16"/>
                        <stop offset="100%" stop-color="#6EE7A0" stop-opacity="0"/>
                    </linearGradient>
                </defs>
                <path class="at-partner-promo__wave at-partner-promo__wave--1" d="M-120 290 C 180 210, 420 350, 720 260 C 980 185, 1120 265, 1340 215 L 1340 440 L -120 440 Z" fill="url(#at-pp-wave-grad-1)"/>
                <path class="at-partner-promo__wave at-partner-promo__wave--2" d="M-140 325 C 150 375, 410 230, 710 305 C 960 365, 1140 245, 1340 285 L 1340 440 L -140 440 Z" fill="url(#at-pp-wave-grad-2)"/>
                <path class="at-partner-promo__wave-line" d="M-80 275 C 210 205, 450 335, 740 250 C 990 178, 1140 255, 1300 205" stroke="url(#at-pp-wave-grad-1)" stroke-width="1.6"/>
            </svg>

            <svg class="at-partner-promo__constellation" viewBox="0 0 800 360" fill="none" aria-hidden="true">
                <g stroke="rgba(246,201,69,0.22)" stroke-width="1">
                    <line class="at-partner-promo__const-line" x1="510" y1="54" x2="620" y2="96"/>
                    <line class="at-partner-promo__const-line" x1="620" y1="96" x2="735" y2="58"/>
                    <line class="at-partner-promo__const-line" x1="620" y1="96" x2="690" y2="215"/>
                    <line class="at-partner-promo__const-line" x1="535" y1="290" x2="690" y2="215"/>
                </g>
                <g fill="#F6C945">
                    <circle class="at-partner-promo__const-node" cx="510" cy="54" r="2.5"/>
                    <circle class="at-partner-promo__const-node" cx="620" cy="96" r="3"/>
                    <circle class="at-partner-promo__const-node" cx="735" cy="58" r="2.5"/>
                    <circle class="at-partner-promo__const-node" cx="690" cy="215" r="2.8"/>
                    <circle class="at-partner-promo__const-node" cx="535" cy="290" r="2.2"/>
                </g>
            </svg>

            <span class="at-partner-promo__particle" aria-hidden="true"></span>
            <span class="at-partner-promo__particle" aria-hidden="true"></span>
            <span class="at-partner-promo__particle" aria-hidden="true"></span>
            <span class="at-partner-promo__particle" aria-hidden="true"></span>
            <span class="at-partner-promo__particle" aria-hidden="true"></span>
            <span class="at-partner-promo__particle" aria-hidden="true"></span>

            <button type="button"
                    class="at-partner-promo__motion-toggle at-focusable"
                    aria-pressed="false"
                    aria-label="Pause banner animations"
                    title="Pause banner animations">
                <svg class="at-partner-promo__motion-icon at-partner-promo__motion-icon--pause" width="14" height="14" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true">
                    <rect x="3.5" y="2.5" width="3" height="11" rx="1"/>
                    <rect x="9.5" y="2.5" width="3" height="11" rx="1"/>
                </svg>
                <svg class="at-partner-promo__motion-icon at-partner-promo__motion-icon--play" width="14" height="14" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true">
                    <path d="M4.5 2.8a.75.75 0 0 1 1.14-.64l7.5 4.7a.75.75 0 0 1 0 1.28l-7.5 4.7A.75.75 0 0 1 4.5 12.2V2.8z"/>
                </svg>
                <span class="at-partner-promo__motion-label">Pause</span>
            </button>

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
                        <li class="at-partner-promo__benefit at-partner-promo__benefit--1"><?= at_icon('tag', 'at-partner-promo__bicon') ?><span>Personal Coupons</span></li>
                        <li class="at-partner-promo__benefit at-partner-promo__benefit--2"><?= at_icon('users', 'at-partner-promo__bicon') ?><span>Referral Links</span></li>
                        <li class="at-partner-promo__benefit at-partner-promo__benefit--3"><?= at_icon('chart', 'at-partner-promo__bicon') ?><span>Performance Tracking</span></li>
                    </ul>
                    <div class="at-partner-promo__actions">
                        <a href="<?= Security::escape((string) $svPromo['portal_url']) ?>"
                           target="_blank" rel="noopener noreferrer"
                           class="at-partner-promo__btn-primary at-focusable">
                            <span><?= Security::escape((string) $svPromo['home_primary_cta']) ?></span>
                            <svg class="at-partner-promo__cta-arrow" width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden="true">
                                <path d="M3.5 8h9m0 0L8.8 4.3M12.5 8l-3.7 3.7" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                            </svg>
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
                    <div class="at-pp-stage">
                        <div class="at-pp-stage__aura"></div>

                        <!-- Main Glass Dashboard Frame -->
                        <div class="at-pp-board">
                            <!-- Top Row: Partner Profile + Personalized Coupon -->
                            <div class="at-pp-row-top">
                                <!-- 1. Partner Profile Card -->
                                <div class="at-pp-card at-pp-profile">
                                    <div class="at-pp-avatar">
                                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none">
                                            <circle cx="12" cy="8.5" r="3.5" fill="#F6C945"/>
                                            <path d="M5.5 19.2c1.4-3.2 4.1-4.7 6.5-4.7s5.1 1.5 6.5 4.7" stroke="#F6C945" stroke-width="1.8" stroke-linecap="round"/>
                                        </svg>
                                        <span class="at-pp-avatar__dot"></span>
                                    </div>
                                    <div class="at-pp-profile__meta">
                                        <span class="at-pp-profile__label">Partner Hub</span>
                                        <span class="at-pp-bar-skeleton at-pp-bar-skeleton--lg"></span>
                                        <span class="at-pp-bar-skeleton at-pp-bar-skeleton--sm"></span>
                                    </div>
                                </div>

                                <!-- 2. Personalized Coupon Card -->
                                <div class="at-pp-card at-pp-coupon">
                                    <div class="at-pp-coupon__shine"></div>
                                    <div class="at-pp-coupon__icon">
                                        <svg width="16" height="16" viewBox="0 0 20 20" fill="none">
                                            <path d="M3 7.5a1.5 1.5 0 0 1 1.5-1.5h11A1.5 1.5 0 0 1 17 7.5V9a1.5 1.5 0 0 0 0 3v1.5a1.5 1.5 0 0 1-1.5 1.5h-11A1.5 1.5 0 0 1 3 13.5V12a1.5 1.5 0 0 0 0-3V7.5z" stroke="#103322" stroke-width="1.6"/>
                                            <path d="M8 6.5v7" stroke="#103322" stroke-width="1.4" stroke-dasharray="2 2"/>
                                        </svg>
                                    </div>
                                    <div class="at-pp-coupon__body">
                                        <span class="at-pp-coupon__tag">COUPON</span>
                                        <span class="at-pp-coupon__code"></span>
                                    </div>
                                </div>
                            </div>

                            <!-- Middle Row: Referral Network Card + Order Confirmation Badge -->
                            <div class="at-pp-row-mid">
                                <!-- 3. Referral Link & Connected Network Card -->
                                <div class="at-pp-card at-pp-referral">
                                    <div class="at-pp-card__head">
                                        <span class="at-pp-card__dot"></span>
                                        <span class="at-pp-card__title">Referral Network</span>
                                    </div>
                                    <svg class="at-pp-network-svg" viewBox="0 0 190 54" fill="none">
                                        <path class="at-pp-net-link at-pp-net-link--1" d="M22 28 C 50 10, 74 10, 96 26" stroke="rgba(246,201,69,0.75)" stroke-width="1.7" stroke-linecap="round"/>
                                        <path class="at-pp-net-link at-pp-net-link--2" d="M22 28 C 52 44, 74 44, 96 26" stroke="rgba(134,239,172,0.7)" stroke-width="1.5" stroke-linecap="round"/>
                                        <path class="at-pp-net-link at-pp-net-link--3" d="M96 26 C 122 12, 146 14, 168 20" stroke="rgba(246,201,69,0.85)" stroke-width="1.8" stroke-linecap="round"/>
                                        <path class="at-pp-net-link at-pp-net-link--4" d="M96 26 C 124 42, 146 42, 168 38" stroke="rgba(246,201,69,0.65)" stroke-width="1.5" stroke-linecap="round"/>

                                        <!-- Traveling signal pulse -->
                                        <circle class="at-pp-net-pulse" cx="22" cy="28" r="3.2" fill="#FFE896"/>

                                        <!-- Network Nodes -->
                                        <g class="at-pp-net-node at-pp-net-node--1">
                                            <circle cx="22" cy="28" r="8" fill="rgba(246,201,69,0.2)" stroke="#F6C945" stroke-width="1.5"/>
                                            <circle cx="22" cy="28" r="3" fill="#F6C945"/>
                                        </g>
                                        <g class="at-pp-net-node at-pp-net-node--2">
                                            <circle cx="96" cy="26" r="7" fill="rgba(255,255,255,0.14)" stroke="#F6C945" stroke-width="1.4"/>
                                            <circle cx="96" cy="26" r="2.8" fill="#FFFFFF"/>
                                        </g>
                                        <g class="at-pp-net-node at-pp-net-node--3">
                                            <circle cx="168" cy="20" r="6" fill="rgba(110,231,160,0.22)" stroke="#6EE7A0" stroke-width="1.4"/>
                                            <circle cx="168" cy="20" r="2.4" fill="#6EE7A0"/>
                                        </g>
                                        <g class="at-pp-net-node at-pp-net-node--4">
                                            <circle cx="168" cy="38" r="6" fill="rgba(246,201,69,0.2)" stroke="#F6C945" stroke-width="1.4"/>
                                            <circle cx="168" cy="38" r="2.4" fill="#F6C945"/>
                                        </g>
                                    </svg>
                                </div>

                                <!-- 4. Order Confirmation Indicator -->
                                <div class="at-pp-card at-pp-confirm">
                                    <div class="at-pp-confirm__badge">
                                        <span class="at-pp-confirm__ring"></span>
                                        <svg class="at-pp-confirm__svg" width="26" height="26" viewBox="0 0 28 28" fill="none">
                                            <circle cx="14" cy="14" r="11.5" fill="rgba(110,231,160,0.18)" stroke="#6EE7A0" stroke-width="1.5"/>
                                            <path class="at-pp-confirm__check" d="M8.8 14.4l3.4 3.4 7-7.4" stroke="#F6C945" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"/>
                                        </svg>
                                    </div>
                                    <span class="at-pp-confirm__label">Order Confirmed</span>
                                    <span class="at-pp-bar-skeleton at-pp-bar-skeleton--xs"></span>
                                </div>
                            </div>

                            <!-- Bottom Row: 5 & 6. Performance Chart Bars + Progressive Line Graph -->
                            <div class="at-pp-card at-pp-analytics">
                                <div class="at-pp-analytics__head">
                                    <span class="at-pp-card__title">Growth Overview</span>
                                    <span class="at-pp-analytics__pill">Live Sync</span>
                                </div>
                                <div class="at-pp-analytics__viz">
                                    <svg class="at-pp-chart-svg" viewBox="0 0 296 64" fill="none">
                                        <defs>
                                            <linearGradient id="at-pp-bar-gold" x1="0" y1="0" x2="0" y2="1">
                                                <stop offset="0%" stop-color="#FFE07D"/>
                                                <stop offset="100%" stop-color="#E5A91A"/>
                                            </linearGradient>
                                            <linearGradient id="at-pp-area-grad" x1="0" y1="0" x2="0" y2="1">
                                                <stop offset="0%" stop-color="#F6C945" stop-opacity="0.32"/>
                                                <stop offset="100%" stop-color="#F6C945" stop-opacity="0"/>
                                            </linearGradient>
                                        </defs>

                                        <!-- Subtle baseline -->
                                        <line x1="6" y1="56" x2="290" y2="56" stroke="rgba(255,255,255,0.14)" stroke-width="1"/>

                                        <!-- Performance Bars -->
                                        <g class="at-pp-bars">
                                            <rect class="at-pp-bar at-pp-bar--1" x="12" y="34" width="22" height="22" rx="4" fill="rgba(255,255,255,0.28)"/>
                                            <rect class="at-pp-bar at-pp-bar--2" x="42" y="25" width="22" height="31" rx="4" fill="rgba(255,255,255,0.44)"/>
                                            <rect class="at-pp-bar at-pp-bar--3" x="72" y="17" width="22" height="39" rx="4" fill="rgba(246,201,69,0.75)"/>
                                            <rect class="at-pp-bar at-pp-bar--4" x="102" y="9" width="22" height="47" rx="4" fill="url(#at-pp-bar-gold)"/>
                                        </g>

                                        <!-- Trend Line Area & Progressive Graph Line -->
                                        <path class="at-pp-graph-area" d="M150 48 L184 34 L214 39 L248 20 L282 11 L282 56 L150 56 Z" fill="url(#at-pp-area-grad)"/>
                                        <path class="at-pp-graph-line" d="M150 48 L184 34 L214 39 L248 20 L282 11" stroke="#F6C945" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>

                                        <!-- Moving Highlight Point -->
                                        <g class="at-pp-graph-point">
                                            <circle cx="150" cy="48" r="7" fill="rgba(246,201,69,0.3)"/>
                                            <circle cx="150" cy="48" r="3.6" fill="#FFE896" stroke="#103322" stroke-width="1.2"/>
                                        </g>
                                    </svg>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>
<script <?= Security::cspNonceAttr() ?>>
(() => {
    const section = document.currentScript.previousElementSibling;
    const banner = section ? section.querySelector('.at-partner-promo') : null;
    if (!banner) return;

    const toggleBtn = banner.querySelector('.at-partner-promo__motion-toggle');
    const toggleLabel = toggleBtn ? toggleBtn.querySelector('.at-partner-promo__motion-label') : null;

    if (toggleBtn) {
        toggleBtn.addEventListener('click', () => {
            const isPaused = banner.classList.toggle('at-partner-promo--paused');
            toggleBtn.setAttribute('aria-pressed', isPaused ? 'true' : 'false');
            toggleBtn.setAttribute('aria-label', isPaused ? 'Play banner animations' : 'Pause banner animations');
            toggleBtn.setAttribute('title', isPaused ? 'Play banner animations' : 'Pause banner animations');
            if (toggleLabel) {
                toggleLabel.textContent = isPaused ? 'Play' : 'Pause';
            }
        });
    }

    if ('IntersectionObserver' in window) {
        new IntersectionObserver(([entry]) => {
            banner.classList.toggle('at-partner-promo--visible', entry.isIntersecting);
        }, { threshold: 0.08 }).observe(banner);
    } else {
        banner.classList.add('at-partner-promo--visible');
    }
})();
</script>
