<?php

declare(strict_types=1);

$base = url_base();
$showBottomNav = $showBottomNav ?? ($GLOBALS['atShowBottomNav'] ?? true);
$activeNav = $activeNav ?? ($GLOBALS['atBottomNavActive'] ?? '');
$homeMobileChrome = !empty($GLOBALS['atHomeMobileChrome']);
if ($activeNav === '' && $homeMobileChrome) {
    $activeNav = 'home';
}
$cartCount = isset($cartCount) ? (int) $cartCount : DemoCart::itemCount();
$cmsFooterLinks = CmsPageService::footerLinksForPublic();
$cmsAboutFooterLink = null;
$cmsPolicyFooterLinks = [];
foreach ($cmsFooterLinks as $cmsFooterLink) {
    if (($cmsFooterLink['slug'] ?? '') === 'about-us') {
        $cmsAboutFooterLink = $cmsFooterLink;
        continue;
    }
    $cmsPolicyFooterLinks[] = $cmsFooterLink;
}
$svFooter = class_exists('PartnerStorefrontVisibility') ? PartnerStorefrontVisibility::getConfig() : [];
$showFooterPartner = !empty($svFooter['show_footer']);
?>
<footer class="at-footer mt-auto<?= $showBottomNav ? ' at-footer--with-bottom-nav' : '' ?>" role="contentinfo">
    <div class="at-container at-footer__grid<?= $showFooterPartner ? ' at-footer__grid--with-partner' : '' ?>">
        <div class="at-footer__brand">
            <a href="<?= Security::escape($base) ?>/" class="at-logo !text-white">
                <img src="<?= Security::escape(BrandingSettings::footerLogoUrl()) ?>" alt="<?= Security::escape(BrandingSettings::logoAlt()) ?>" width="44" height="44">
                <span class="at-logo__word !text-white"><?= Security::escape(__('brand_name')) ?></span>
            </a>
            <?php $footerBrandDesc = BrandingSettings::footerBrandDescription(); ?>
            <?php if ($footerBrandDesc !== null): ?>
            <p class="at-footer__desc max-w-xs leading-relaxed"><?= Security::escape($footerBrandDesc) ?></p>
            <?php endif; ?>
            <?php $footerSocialLinks = BrandingSocialLinks::visibleFooterLinks(); ?>
            <?php if ($footerSocialLinks !== []): ?>
            <nav class="at-footer-social" aria-label="Social media">
                <?php foreach ($footerSocialLinks as $socialLink): ?>
                <a href="<?= Security::escape($socialLink['url']) ?>"
                   class="at-footer-social__link at-footer-social__link--<?= Security::escape($socialLink['id']) ?> at-focusable"
                   target="_blank" rel="noopener noreferrer"
                   title="<?= Security::escape($socialLink['label']) ?>"
                   aria-label="<?= Security::escape($socialLink['label']) ?>">
                    <?= at_footer_social_icon($socialLink['id']) ?>
                </a>
                <?php endforeach; ?>
            </nav>
            <?php endif; ?>
            <ul class="at-footer__trust !grid-flow-col !auto-cols-max gap-4 text-xs text-white/70">
                <li class="flex items-center gap-1.5"><?= at_icon('shield', 'w-4 h-4') ?>Secure payments</li>
                <li class="flex items-center gap-1.5"><?= at_icon('refresh', 'w-4 h-4') ?>Clear refund policy</li>
            </ul>
        </div>
        <div class="at-footer__about">
            <h3><?= Security::escape(__('footer_about')) ?></h3>
            <ul>
                <?php if ($cmsAboutFooterLink !== null): ?>
                <li><a class="at-focusable" href="<?= Security::escape((string) $cmsAboutFooterLink['href']) ?>"><?= Security::escape((string) $cmsAboutFooterLink['title']) ?></a></li>
                <?php endif; ?>
                <li><a class="at-focusable" href="<?= Security::escape($base) ?>/faqs"><?= Security::escape(__('nav_faqs')) ?></a></li>
                <li><a class="at-focusable" href="<?= Security::escape($base) ?>/contact"><?= Security::escape(__('nav_contact')) ?></a></li>
                <li><a class="at-focusable" href="<?= Security::escape($base) ?>/my-subscriptions">Subscriptions</a></li>
            </ul>
        </div>
        <div class="at-footer__policies">
            <h3><?= Security::escape(__('footer_policies')) ?></h3>
            <ul>
                <?php foreach ($cmsPolicyFooterLinks as $cmsPolicyLink): ?>
                <li><a class="at-focusable" href="<?= Security::escape((string) $cmsPolicyLink['href']) ?>"><?= Security::escape((string) $cmsPolicyLink['title']) ?></a></li>
                <?php endforeach; ?>
                <li><button type="button" class="at-footer__consent-link at-focusable" data-consent-manage>Cookie Preferences</button></li>
            </ul>
        </div>
        <?php if ($showFooterPartner): ?>
        <div class="at-footer__partner">
            <h3><?= Security::escape((string) $svFooter['footer_title']) ?></h3>
            <ul>
                <li><a class="at-focusable" href="<?= Security::escape((string) $svFooter['portal_url']) ?>" target="_blank" rel="noopener noreferrer"><?= Security::escape((string) $svFooter['footer_primary_label']) ?></a></li>
                <?php if ((string) ($svFooter['login_url'] ?? '') !== ''): ?>
                <li><a class="at-focusable" href="<?= Security::escape((string) $svFooter['login_url']) ?>" target="_blank" rel="noopener noreferrer"><?= Security::escape((string) $svFooter['footer_login_label']) ?></a></li>
                <?php endif; ?>
            </ul>
        </div>
        <?php endif; ?>
        <div class="at-footer__support">
            <h3><?= Security::escape(__('footer_support')) ?></h3>
            <p><?= Security::escape(__('need_help')) ?></p>
            <ul class="mt-3">
                <?php
                $footerPhone = BusinessSettings::supportPhoneDisplay();
                $footerTel = BusinessSettings::supportPhoneTelUrl();
                $footerEmail = BusinessSettings::supportEmail();
                $footerWa = BusinessSettings::whatsappUrl();
                ?>
                <?php if ($footerPhone !== null && $footerTel !== null): ?>
                <li class="flex items-center gap-2"><?= at_icon('phone', 'w-4 h-4 text-[var(--at-yellow)]') ?>
                    <a class="text-white/90 underline at-focusable" href="<?= Security::escape($footerTel) ?>"><?= Security::escape($footerPhone) ?></a>
                </li>
                <?php endif; ?>
                <?php if ($footerEmail !== null): ?>
                <li class="flex items-center gap-2"><?= at_icon('mail', 'w-4 h-4 text-[var(--at-yellow)]') ?>
                    <a class="text-white/90 underline at-focusable" href="mailto:<?= Security::escape($footerEmail) ?>"><?= Security::escape($footerEmail) ?></a>
                </li>
                <?php endif; ?>
                <?php if ($footerWa !== null): ?>
                <li class="flex items-center gap-2"><?= at_icon('chat', 'w-4 h-4 text-[var(--at-yellow)]') ?>
                    <a class="text-white/90 underline at-focusable" href="<?= Security::escape($footerWa) ?>" target="_blank" rel="noopener noreferrer">WhatsApp</a>
                </li>
                <?php endif; ?>
                <?php if ($footerPhone === null && $footerEmail === null && $footerWa === null): ?>
                <li class="text-white/70 text-sm">Configure phone, email and WhatsApp in Admin → Settings → Business.</li>
                <?php endif; ?>
            </ul>
            <a href="<?= Security::escape($base) ?>/support" class="at-btn at-btn--light at-btn--sm at-focusable at-footer__ticket">Raise a ticket</a>
            <?php $footerAppBadges = BrandingAppStores::visibleFooterBadges(); ?>
            <?php if ($footerAppBadges !== []): ?>
            <section class="at-footer-apps" aria-labelledby="at-footer-apps-heading">
                <h3 id="at-footer-apps-heading">Download Our App</h3>
                <p class="at-footer-apps__desc">Get fresh vegetables and daily essentials delivered to your doorstep.</p>
                <div class="at-footer-apps__badges">
                    <?php foreach ($footerAppBadges as $storeBadge): ?>
                    <a href="<?= Security::escape($storeBadge['url']) ?>"
                       class="at-footer-apps__badge at-focusable"
                       target="_blank" rel="noopener noreferrer"
                       aria-label="<?= Security::escape($storeBadge['badge_alt']) ?>">
                        <img src="<?= Security::escape($storeBadge['badge_src']) ?>"
                             alt="<?= Security::escape($storeBadge['badge_alt']) ?>"
                             width="<?= $storeBadge['id'] === 'google_play' ? '646' : '155' ?>"
                             height="<?= $storeBadge['id'] === 'google_play' ? '250' : '60' ?>"
                             loading="lazy" decoding="async"
                             class="at-footer-apps__badge-img">
                    </a>
                    <?php endforeach; ?>
                </div>
            </section>
            <?php endif; ?>
        </div>
    </div>
    <div class="border-t border-white/10">
        <div class="at-container at-footer__legal-inner flex flex-col sm:flex-row gap-2 sm:items-center sm:justify-between text-xs text-white/60">
            <span>&copy; <?= date('Y') ?> <?= Security::escape(BusinessSettings::legalName()) ?>. All rights reserved.
                <?php
                $fssai = BusinessSettings::fssaiLicence();
                $udyam = BusinessSettings::udyamPublicDisplay();
                $registrationLine = [];
                if ($fssai !== null) {
                    $registrationLine[] = 'FSSAI Lic. No.: ' . Security::escape($fssai);
                }
                if ($udyam !== null) {
                    $registrationLine[] = 'Udyam Registration No.: ' . Security::escape($udyam['number']);
                }
                if ($registrationLine !== []): ?>
                    <span class="block sm:inline sm:ml-2"><?= implode(' | ', $registrationLine) ?></span>
                <?php endif; ?>
            </span>
            <?php if (AppEnvironment::allowsStorefrontDevelopmentLinks()): ?>
            <span>
                <a href="<?= Security::escape($base) ?>/styleguide" class="at-focusable">Design system</a>
                <span class="mx-2">·</span>
                <a href="<?= Security::escape($base) ?>/health-check" class="at-focusable">Health check</a>
            </span>
            <?php endif; ?>
        </div>
    </div>
</footer>

<?php if ($showBottomNav): ?>
<nav class="at-bottom-nav md:hidden" aria-label="Mobile shortcuts">
    <div class="at-bottom-nav__inner">
        <a href="<?= Security::escape($base) ?>/" class="at-focusable <?= $activeNav === 'home' ? 'is-active' : '' ?>">
            <?= at_icon('home') ?><?= Security::escape(__('nav_home')) ?>
        </a>
        <a href="<?= Security::escape($base) ?>/category" class="at-focusable <?= $activeNav === 'categories' ? 'is-active' : '' ?>">
            <?= at_icon('grid') ?><?= Security::escape(__('nav_categories')) ?>
        </a>
        <a href="<?= Security::escape($base) ?>/cart" class="at-focusable <?= $activeNav === 'cart' ? 'is-active' : '' ?>">
            <?= at_icon('cart') ?><?= Security::escape(__('nav_cart')) ?>
            <span data-at-cart-count class="at-cart-badge <?= $cartCount > 0 ? '' : 'hidden' ?>"><?= (int) $cartCount ?></span>
        </a>
        <a href="<?= Security::escape($base) ?><?= CustomerService::isLoggedIn() ? '/my-account' : '/login' ?>" class="at-focusable <?= $activeNav === 'account' ? 'is-active' : '' ?>">
            <?= at_icon('user') ?><?= Security::escape(__('nav_account')) ?>
        </a>
    </div>
</nav>
<?php endif; ?>

<script type="application/json" id="at-delivery-msgs"><?= json_encode(DeliveryCustomerMessages::clientPayload(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?></script>
<script defer src="<?= Security::escape(asset_url('assets/js/native-ptr.js')) ?>"></script>
<script defer src="<?= Security::escape(asset_url('assets/js/apni-tokri.js')) ?>"></script>
<script defer src="<?= Security::escape(asset_url('assets/js/offer-countdown.js')) ?>"></script>
<script defer src="<?= Security::escape(asset_url('assets/js/cart.js')) ?>"></script>
<script defer src="<?= Security::escape(asset_url('assets/js/delivery-location.js')) ?>"></script>
<?php
global $loadCatalogueJs;
$loadCatalogueJs = !empty($loadCatalogueJs);
?>
<?php if (!empty($GLOBALS['loadAddressMap'])): ?>
<script defer src="<?= Security::escape(asset_url('assets/vendor/leaflet/leaflet.js')) ?>"></script>
<script defer <?= Security::cspNonceAttr() ?>>window.AT_MAP_CONFIG = <?= json_encode(MapConfig::clientConfig(), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script defer src="<?= Security::escape(asset_url('assets/js/address-map.js')) ?>"></script>
<?php endif; ?>
<?php if (!empty($GLOBALS['loadAddressAutocompleteJs'])): ?>
<script defer <?= Security::cspNonceAttr() ?>>window.AT_ADDRESS_AUTOCOMPLETE = <?= json_encode(AddressAutocompleteSettings::publicClientConfig(), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script defer src="<?= Security::escape(asset_url('assets/js/address-autocomplete.js')) ?>"></script>
<?php endif; ?>
<?php if ($loadCatalogueJs): ?>
<script defer src="<?= Security::escape(asset_url('assets/js/catalogue.js')) ?>"></script>
<?php endif; ?>
<?php
$loadPushJs = !empty($loadPushJs) && FirebaseProjectManager::publicWebConfig() !== null;
if ($loadPushJs):
    ?><script type="module" src="<?= Security::escape(asset_url('assets/js/push-notifications.mjs')) ?>"></script>
<?php endif; ?>

<?php require APNI_TOKRI_ROOT . '/includes/partials/consent-banner.php'; ?>
<?php if (!empty($GLOBALS['atAiChatFloating']) || !empty($GLOBALS['atAiChatContact'])): ?>
    <?php require_once APNI_TOKRI_ROOT . '/includes/ai_support/widget.php'; ?>
    <div class="at-ai-dock" data-ai-dock hidden>
        <?php ai_support_panel(); ?>
        <?php if (!empty($GLOBALS['atAiChatFloating'])): ?>
            <button class="at-ai-launcher at-focusable" data-ai-launch data-ai-open type="button" aria-controls="at-ai-panel-floating" aria-expanded="false" aria-label="Ask Veggie Tokri">
                <?= at_icon('chat') ?><span data-ai-launch-label>Ask Veggie Tokri</span>
            </button>
        <?php endif; ?>
    </div>
    <script type="application/json" id="at-ai-config"><?=
        json_encode(ai_support_widget_config(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR)
    ?></script>
    <script defer src="<?= Security::escape(asset_url('assets/js/ai-support.js')) ?>"></script>
<?php endif; ?>
<?php MetaPixel::renderBootstrap(); ?>
<?php if (WebsiteAnalytics::browserEnabled()): ?>
    <script defer src="<?= Security::escape(asset_url('assets/js/website-analytics.js')) ?>"></script>
<?php endif; ?>
</body>
</html>
