<?php

declare(strict_types=1);

$tokenState = (string) ($metaStatus['token_state'] ?? MetaAdsSettings::TOKEN_STATE_NOT_SET);
$tokenBadge = match ($tokenState) {
    MetaAdsSettings::TOKEN_STATE_CONFIGURED => admin_status_badge('active', 'Saved'),
    MetaAdsSettings::TOKEN_STATE_UNREADABLE => admin_status_badge('error', 'Unreadable'),
    default => admin_status_badge('inactive', 'Not configured'),
};
$pixelBadge = !empty($metaStatus['pixel_enabled'])
    ? (!empty($metaStatus['pixel_ready'])
        ? admin_status_badge('active', 'Ready')
        : admin_status_badge('error', 'Blocked by configuration'))
    : (!empty($metaStatus['pixel_configured'])
        ? admin_status_badge('processing', 'Configured — disabled')
        : admin_status_badge('inactive', 'Not configured'));
$capiBadge = !empty($metaStatus['capi_enabled'])
    ? (!empty($metaStatus['capi_ready'])
        ? admin_status_badge('active', 'Configured')
        : admin_status_badge('error', 'Blocked by configuration'))
    : (!empty($metaStatus['capi_configured'])
        ? admin_status_badge('processing', 'Configured — disabled')
        : admin_status_badge('inactive', 'Not configured'));
$envLabel = ucfirst((string) ($metaStatus['environment'] ?? 'unknown'));
$envBadge = AppEnvironment::isProduction()
    ? admin_status_badge('active', $envLabel)
    : admin_status_badge('processing', $envLabel);
?>
<?php
$browserTrackingBadge = MetaPixel::configured()
    ? admin_status_badge('active', 'Active (consent-gated)')
    : admin_status_badge('inactive', 'Not active');
$consentBadge = MetaConsent::marketingAllowed()
    ? admin_status_badge('active', 'Granted (this browser)')
    : admin_status_badge('processing', 'Awaiting visitor consent');
?>
<div class="at-alert at-alert--info mb-4" role="status">
    Browser tracking requires marketing consent. The Conversions API worker sends eligible purchases in the background.
</div>
<div class="grid gap-4 lg:grid-cols-2 max-w-5xl">
    <div class="at-card">
        <div class="at-card__body">
            <h3 class="font-bold mb-2">Integration status</h3>
            <div class="flex justify-between items-center py-2 border-b border-slate-100">
                <span>Environment</span><?= $envBadge ?>
            </div>
            <div class="flex justify-between items-center py-2 border-b border-slate-100">
                <span>Meta Pixel</span><?= $pixelBadge ?>
            </div>
            <div class="flex justify-between items-center py-2 border-b border-slate-100">
                <span>Browser tracking</span><?= $browserTrackingBadge ?>
            </div>
            <div class="flex justify-between items-center py-2 border-b border-slate-100">
                <span>Marketing consent</span><?= $consentBadge ?>
            </div>
            <div class="flex justify-between items-center py-2 border-b border-slate-100">
                <span>Conversions API</span><?= $capiBadge ?>
            </div>
            <div class="flex justify-between items-center py-2">
                <span>Access token</span><?= $tokenBadge ?>
            </div>
            <div class="at-page-actions mt-3 flex flex-wrap gap-2">
                <a class="at-btn at-btn--secondary" href="<?= Security::escape(MetaAdsSettings::sectionUrl('pixel')) ?>">Pixel settings</a>
                <a class="at-btn at-btn--secondary" href="<?= Security::escape(MetaAdsSettings::sectionUrl('capi')) ?>">Conversions API</a>
                <a class="at-btn at-btn--secondary" href="<?= Security::escape(url_base() . '/admin/meta/website-settings.php') ?>">Website measurement</a>
            </div>
        </div>
    </div>
    <div class="at-card">
        <div class="at-card__body">
            <h3 class="font-bold mb-2">How tracking works</h3>
            <p class="text-sm text-slate-600 mb-3">
                Meta Ads connects Veggie Tokri to Meta Business so ad campaigns on Facebook and
                Instagram can be measured: product views, add-to-cart, checkout and purchases.
            </p>
            <ul class="list-disc pl-5 text-sm text-slate-600 space-y-1">
                <li>Review the environment, destination and queue health in Connection &amp; status.</li>
                <li>Meta API acceptance records delivery to the dataset. Attribution is reported separately in Meta.</li>
            </ul>
            <p class="text-sm text-slate-500 mt-3">
                Visitors control marketing cookies via the storefront consent banner and
                the footer “Cookie Preferences” link. The access token is stored encrypted
                and is never shown on this screen.
            </p>
        </div>
    </div>
</div>
