<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) {
    http_response_code(403);
    exit('Forbidden');
}

$wsReady = class_exists('WebsiteAnalytics') && WebsiteAnalytics::ready();
$useDb = AdminPersistence::isAvailable();
$analyticsOn = $wsReady && WebsiteAnalyticsSettings::enabled('analytics_enabled');
$attributionOn = $wsReady && WebsiteAnalyticsSettings::enabled('attribution_enabled');
$diagnosticsOn = $wsReady && WebsiteAnalyticsSettings::enabled('diagnostics_enabled');
$referrerOn = $wsReady && WebsiteAnalyticsSettings::enabled('referrer_enabled');

$attrDays = $wsReady ? WebsiteAnalyticsSettings::days('attribution_days') : 30;
$eventDays = $wsReady ? WebsiteAnalyticsSettings::days('event_days') : 90;
$analyticsDays = $wsReady ? WebsiteAnalyticsSettings::days('analytics_days') : 180;
?>
<div class="vt-alert <?= $analyticsOn ? 'vt-alert--good' : 'vt-alert--info' ?>" role="status">
    <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
        <strong>Website Tracking Status:</strong>
        <span class="vt-badge <?= $analyticsOn ? 'vt-badge--good' : 'vt-badge--neutral' ?>">Analytics: <?= $analyticsOn ? 'Enabled' : 'Disabled' ?></span>
        <span class="vt-badge <?= $attributionOn ? 'vt-badge--good' : 'vt-badge--neutral' ?>">Attribution: <?= $attributionOn ? 'Enabled' : 'Disabled' ?></span>
        <span class="vt-badge <?= $diagnosticsOn ? 'vt-badge--info' : 'vt-badge--neutral' ?>">Diagnostics: <?= $diagnosticsOn ? 'Enabled' : 'Disabled' ?></span>
    </div>
    <span style="font-size:12px;">All switches default to off and always respect visitor cookie consent.</span>
</div>

<?php if (!$wsReady): ?>
    <div class="vt-alert vt-alert--warn" role="status">
        <span>Website measurement storage is not initialized yet. Apply the website analytics database migration to enable these settings.</span>
    </div>
<?php else: ?>
    <form method="post" action="<?= Security::escape(url_base() . '/admin/meta/website-settings.php') ?>" style="display:flex;flex-direction:column;gap:16px;">
        <?= Csrf::field() ?>
        <input type="hidden" name="return_to" value="workspace">

        <!-- Section 1: Website Tracking -->
        <section class="vt-card vt-animate-in">
            <div class="vt-card-head">
                <div style="display:flex;align-items:center;gap:9px;">
                    <span class="vt-kpi-ico" aria-hidden="true"><?= vt_meta_mod_icon('globe') ?></span>
                    <div>
                        <h3 class="vt-card-title">Website Tracking</h3>
                        <p class="vt-card-sub">Choose which consented website events and campaign tags are recorded on your storefront.</p>
                    </div>
                </div>
            </div>

            <div class="vt-grid vt-grid--2" style="gap:12px;">
                <?php
                $toggles = [
                    [
                        'key' => 'analytics_enabled',
                        'title' => 'Website Analytics',
                        'desc' => 'Measure consented storefront visits, product views, cart actions, and checkout funnel stages.',
                        'checked' => $analyticsOn,
                    ],
                    [
                        'key' => 'attribution_enabled',
                        'title' => 'Marketing Attribution',
                        'desc' => 'Capture supported campaign UTM tags and Meta ad parameters on eligible landing pages.',
                        'checked' => $attributionOn,
                    ],
                    [
                        'key' => 'diagnostics_enabled',
                        'title' => 'Website Failure Diagnostics',
                        'desc' => 'Record anonymized checkout, coupon, serviceability, and payment failure categories.',
                        'checked' => $diagnosticsOn,
                    ],
                    [
                        'key' => 'referrer_enabled',
                        'title' => 'External Referrer Attribution',
                        'desc' => 'Recognize external referring domains when no explicit UTM campaign tags are present.',
                        'checked' => $referrerOn,
                    ],
                ];
                foreach ($toggles as $tg): ?>
                    <label class="vt-toggle-row" for="ws-<?= Security::escape($tg['key']) ?>">
                        <div>
                            <strong style="font-size:13.5px;display:block;margin-bottom:2px;"><?= Security::escape($tg['title']) ?></strong>
                            <span style="font-size:12px;color:var(--vt-muted);display:block;line-height:1.4;"><?= Security::escape($tg['desc']) ?></span>
                        </div>
                        <span class="vt-switch">
                            <input type="checkbox" id="ws-<?= Security::escape($tg['key']) ?>" name="<?= Security::escape($tg['key']) ?>" value="1" <?= $tg['checked'] ? 'checked' : '' ?>>
                            <span class="vt-switch-slider" aria-hidden="true"></span>
                        </span>
                    </label>
                <?php endforeach; ?>
            </div>
        </section>

        <!-- Section 2 & 3: Attribution Settings + Data Retention & Privacy -->
        <div class="vt-grid vt-grid--2">
            <section class="vt-card vt-animate-in">
                <div class="vt-card-head">
                    <div style="display:flex;align-items:center;gap:9px;">
                        <span class="vt-kpi-ico" aria-hidden="true"><?= vt_meta_mod_icon('link') ?></span>
                        <div>
                            <h3 class="vt-card-title">Attribution Settings</h3>
                            <p class="vt-card-sub">How long a marketing click remains eligible to receive credit for an order.</p>
                        </div>
                    </div>
                </div>

                <?php [$attrMin, $attrMax] = WebsiteAnalyticsSettings::DAYS['attribution_days']; ?>
                <div class="vt-field">
                    <label class="vt-label" for="ws-attribution_days">Attribution window (days)</label>
                    <input class="vt-input" type="number" name="attribution_days" id="ws-attribution_days"
                           min="<?= (int) $attrMin ?>" max="<?= (int) $attrMax ?>" required value="<?= (int) $attrDays ?>">
                    <small class="vt-help">Allowed range: <?= (int) $attrMin ?> to <?= (int) $attrMax ?> days. Must not exceed visit &amp; attribution retention.</small>
                </div>

                <div class="vt-alert vt-alert--info" style="margin-top:8px;">
                    <div>
                        <strong>Practical Example:</strong>
                        <span>With a <strong><?= (int) $attrDays ?>-day</strong> window, if a shopper clicks your Instagram ad on Monday and returns directly to place a paid order 5 days later, the order is attributed to that ad.</span>
                    </div>
                </div>
            </section>

            <section class="vt-card vt-animate-in">
                <div class="vt-card-head">
                    <div style="display:flex;align-items:center;gap:9px;">
                        <span class="vt-kpi-ico" aria-hidden="true"><?= vt_meta_mod_icon('database') ?></span>
                        <div>
                            <h3 class="vt-card-title">Data Retention &amp; Privacy</h3>
                            <p class="vt-card-sub">Automatic cleanup windows and visitor consent safeguards.</p>
                        </div>
                    </div>
                </div>

                <?php
                [$evMin, $evMax] = WebsiteAnalyticsSettings::DAYS['event_days'];
                [$anMin, $anMax] = WebsiteAnalyticsSettings::DAYS['analytics_days'];
                ?>
                <div class="vt-field">
                    <label class="vt-label" for="ws-event_days">Event retention (days)</label>
                    <input class="vt-input" type="number" name="event_days" id="ws-event_days"
                           min="<?= (int) $evMin ?>" max="<?= (int) $evMax ?>" required value="<?= (int) $eventDays ?>">
                    <small class="vt-help">Allowed: <?= (int) $evMin ?>–<?= (int) $evMax ?> days. Must be ≤ visit and attribution retention.</small>
                </div>

                <div class="vt-field">
                    <label class="vt-label" for="ws-analytics_days">Visit and attribution retention (days)</label>
                    <input class="vt-input" type="number" name="analytics_days" id="ws-analytics_days"
                           min="<?= (int) $anMin ?>" max="<?= (int) $anMax ?>" required value="<?= (int) $analyticsDays ?>">
                    <small class="vt-help">Allowed: <?= (int) $anMin ?>–<?= (int) $anMax ?> days. Covers both event and attribution windows.</small>
                </div>

                <p class="vt-card-sub" style="margin-top:8px;">
                    <strong>Consent &amp; Privacy:</strong> Analytics and attribution only run when the visitor grants consent. Withdrawing consent removes linked browser journey records while preserving operational order accounting.
                </p>
            </section>
        </div>

        <div style="display:flex;justify-content:flex-end;gap:10px;">
            <button type="submit" class="vt-btn vt-btn--primary" <?= $useDb ? '' : 'disabled' ?>>Save Website Tracking Settings</button>
        </div>
    </form>
<?php endif; ?>
