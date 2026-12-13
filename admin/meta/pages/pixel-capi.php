<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) {
    http_response_code(403);
    exit('Forbidden');
}

$actionUrl = url_base() . '/admin/meta/index.php?page=pixel-capi';
$partnerReady = MetaCapi::partnerTableReady();
$channels = [
    MetaAdsSettings::WEBSITE => [
        'title' => 'Website – Customer Acquisition',
        'domain' => 'veggietokri.com',
        'icon' => 'globe',
        'dataset' => MetaAdsSettings::WEBSITE_DATASET_ID,
        'form' => $metaForm,
        'available' => $useDb,
        'pixel_ready' => $metaStatus['pixel_ready'],
        'capi_ready' => $metaStatus['capi_ready'],
        'events' => 'PageView, ViewContent, AddToCart, InitiateCheckout and eligible prepaid Purchase.',
    ],
    MetaAdsSettings::PARTNER => [
        'title' => 'Partner Hub – Recruitment',
        'domain' => 'partner.veggietokri.com',
        'icon' => 'users',
        'dataset' => MetaPartnerEvents::DATASET_ID,
        'form' => $partnerReady ? MetaAdsSettings::partnerFormState() : [],
        'available' => $useDb && $partnerReady,
        'events' => 'PageView, CompleteRegistration, PartnerApproved and PartnerActivated.',
    ],
];

$channelSummaries = [];
foreach ($channels as $chKey => $chCard) {
    $chForm = $chCard['form'];
    $chMode = $chForm['tracking_mode'] ?? 'disabled';
    $chToken = $chForm['token_state'] ?? MetaAdsSettings::TOKEN_STATE_NOT_SET;
    $chActive = MetaAdsSettings::environment() === 'production' && $chMode === 'production';
    $chPixel = $chCard['pixel_ready'] ?? ($chActive && !empty($chForm['pixel_enabled']));
    $chCapi = $chCard['capi_ready'] ?? ($chActive && !empty($chForm['capi_enabled']) && $chToken === MetaAdsSettings::TOKEN_STATE_CONFIGURED);

    if ($chPixel && $chCapi) {
        $chBadge = ['Ready', 'vt-badge--good'];
    } elseif ($chPixel || $chCapi || $chMode === 'test' || $chToken === MetaAdsSettings::TOKEN_STATE_CONFIGURED) {
        $chBadge = [$chMode === 'test' ? 'Test Mode' : 'Partial Setup', 'vt-badge--warn'];
    } else {
        $chBadge = ['Inactive', 'vt-badge--neutral'];
    }
    $channelSummaries[$chKey] = [
        'pixel' => $chPixel,
        'capi' => $chCapi,
        'badge_label' => $chBadge[0],
        'badge_class' => $chBadge[1],
    ];
}
?>

<!-- Page Header -->
<div class="vt-card vt-pc-page-head vt-animate-in">
    <div class="vt-pc-page-head-main">
        <h2 class="vt-pc-page-title">Pixel &amp; Conversions API</h2>
        <p class="vt-pc-page-sub">Manage independent Meta tracking integrations for your business channels.</p>
    </div>
    <div class="vt-pc-header-statuses" aria-label="Channel tracking statuses">
        <div class="vt-pc-header-pill">
            <span class="vt-channel-dot vt-channel-dot--website" aria-hidden="true"></span>
            <span class="vt-pc-header-pill-name">Website:</span>
            <span class="vt-badge <?= Security::escape($channelSummaries[MetaAdsSettings::WEBSITE]['badge_class']) ?>">
                <?= Security::escape($channelSummaries[MetaAdsSettings::WEBSITE]['badge_label']) ?>
            </span>
        </div>
        <div class="vt-pc-header-pill">
            <span class="vt-channel-dot vt-channel-dot--partner" aria-hidden="true"></span>
            <span class="vt-pc-header-pill-name">Partner Hub:</span>
            <span class="vt-badge <?= Security::escape($channelSummaries[MetaAdsSettings::PARTNER]['badge_class']) ?>">
                <?= Security::escape($channelSummaries[MetaAdsSettings::PARTNER]['badge_label']) ?>
            </span>
        </div>
    </div>
</div>

<!-- Dual Independent Integration Cards -->
<div class="vt-pc-grid">
    <?php foreach ($channels as $channel => $card):
        $partner = $channel === MetaAdsSettings::PARTNER;
        $stats = MetaCapi::stats($channel);
        $form = $card['form'];
        $mode = $form['tracking_mode'] ?? 'disabled';
        $tokenState = $form['token_state'] ?? MetaAdsSettings::TOKEN_STATE_NOT_SET;
        $active = MetaAdsSettings::environment() === 'production' && $mode === 'production';
        $pixelReady = $card['pixel_ready'] ?? ($active && !empty($form['pixel_enabled']));
        $capiReady = $card['capi_ready'] ?? ($active && !empty($form['capi_enabled'])
            && $tokenState === MetaAdsSettings::TOKEN_STATE_CONFIGURED);
        $errors = $metaErrorChannel === $channel ? $metaErrors : [];
        if ($metaErrorChannel === $channel && isset($metaPosted['tracking_mode'])) {
            $form['tracking_mode'] = $metaPosted['tracking_mode'];
            $form['pixel_enabled'] = ($metaPosted['pixel_enabled'] ?? '') === '1';
            $form['capi_enabled'] = ($metaPosted['capi_enabled'] ?? '') === '1';
        }
        $probe = json_decode((string) AppSettings::get(MetaAdsSettings::connectionTestKey($channel), ''), true);
        $liveReceipt = $stats['last_production_sent_at'] ?? null;
        $savedDataset = trim((string) ($form['dataset_id'] ?? ''));
        $isProduction = MetaAdsSettings::environment() === 'production';
        $isTestMode = ($mode === 'test');
        $summary = $channelSummaries[$channel];
        ?>
        <section class="vt-card vt-pc-card<?= $partner ? ' vt-pc-card--partner' : '' ?> vt-animate-in" data-pc-card="<?= $channel ?>" aria-labelledby="meta-<?= $channel ?>-title">
            <!-- Card Header -->
            <div class="vt-pc-card-head">
                <div class="vt-pc-card-identity">
                    <span class="vt-pc-channel-ico<?= $partner ? ' vt-pc-channel-ico--partner' : '' ?>" aria-hidden="true">
                        <?= vt_meta_mod_icon($card['icon']) ?>
                    </span>
                    <div class="vt-pc-card-titles">
                        <h3 class="vt-card-title" id="meta-<?= $channel ?>-title"><?= Security::escape($card['title']) ?></h3>
                        <p class="vt-pc-domain"><?= Security::escape($card['domain']) ?></p>
                    </div>
                </div>
                <span class="vt-badge <?= Security::escape($summary['badge_class']) ?>">
                    <?= Security::escape($summary['badge_label']) ?>
                </span>
            </div>

            <p class="vt-pc-events"><?= Security::escape($card['events']) ?></p>

            <?php if ($partner && !$partnerReady): ?>
                <div class="vt-alert vt-alert--warn" role="status">Apply the Partner Hub tracking migration to enable these settings.</div>
            <?php endif; ?>

            <!-- Status Summary Strip -->
            <div class="vt-pc-status-grid">
                <div class="vt-pc-status-item">
                    <span class="vt-pc-status-label">Dataset ID</span>
                    <span class="vt-pc-status-val"><code><?= Security::escape((string) $card['dataset']) ?></code></span>
                </div>
                <div class="vt-pc-status-item">
                    <span class="vt-pc-status-label">Pixel Status</span>
                    <span class="vt-pc-status-val">
                        <span class="vt-badge <?= $pixelReady ? 'vt-badge--good' : 'vt-badge--neutral' ?>">
                            <?= $pixelReady ? 'Ready (Consent-Gated)' : 'Inactive' ?>
                        </span>
                    </span>
                </div>
                <div class="vt-pc-status-item">
                    <span class="vt-pc-status-label">CAPI Status</span>
                    <span class="vt-pc-status-val">
                        <span class="vt-badge <?= $capiReady ? 'vt-badge--good' : 'vt-badge--neutral' ?>">
                            <?= $capiReady ? 'Ready' : 'Inactive' ?>
                        </span>
                    </span>
                </div>
                <div class="vt-pc-status-item">
                    <span class="vt-pc-status-label">Last Accepted Event (IST)</span>
                    <span class="vt-pc-status-val"><?= Security::escape($liveReceipt ?: 'No acceptance recorded') ?></span>
                </div>
                <?php if ($mode === 'test' && !empty($stats['last_sent_at']) && !$partner): ?>
                    <div class="vt-pc-status-item vt-pc-status-item--full">
                        <span class="vt-pc-status-label">Last Event Accepted on Website Test Dataset</span>
                        <span class="vt-pc-status-val"><?= Security::escape($stats['last_sent_at']) ?></span>
                    </div>
                <?php endif; ?>
                <?php if (!empty($stats['last_error'])): ?>
                    <div class="vt-pc-status-item vt-pc-status-item--full vt-pc-status-item--error">
                        <span class="vt-pc-status-label">Most Recent Delivery Error</span>
                        <span class="vt-pc-status-val"><?= Security::escape($stats['last_error']) ?></span>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Configuration Form -->
            <form method="post" action="<?= Security::escape($actionUrl) ?>" class="vt-pc-form">
                <?= Csrf::field() ?>
                <input type="hidden" name="meta_action" value="save_channel">
                <input type="hidden" name="channel" value="<?= $channel ?>">
                <fieldset class="vt-pc-fieldset" <?= $card['available'] ? '' : 'disabled' ?>>

                    <!-- Section A: Tracking Configuration -->
                    <div class="vt-pc-section">
                        <h4 class="vt-pc-section-title">Tracking Configuration</h4>
                        <div class="vt-field">
                            <label class="vt-label" for="<?= $channel ?>-tracking-mode">Tracking Mode</label>
                            <select class="vt-select" id="<?= $channel ?>-tracking-mode" name="tracking_mode">
                                <?php foreach (['disabled' => 'Disabled', 'test' => $partner ? 'Test connection only' : 'Test dataset', 'production' => 'Production'] as $option => $label): ?>
                                    <option value="<?= $option ?>" <?= ($form['tracking_mode'] ?? 'disabled') === $option ? 'selected' : '' ?>><?= $label ?></option>
                                <?php endforeach; ?>
                            </select>
                            <small class="vt-help"><?= $partner
                                ? 'Production enables consented tracking. Test connection mode pauses visitor tracking.'
                                : 'The Pixel runs in production. Website test mode sends eligible sandbox purchases from staging or testing.' ?></small>
                        </div>

                        <div class="vt-pc-two-col">
                            <div class="vt-field">
                                <label class="vt-label" for="<?= $channel ?>-pixel-id">Meta Pixel ID</label>
                                <input class="vt-input vt-input--readonly" id="<?= $channel ?>-pixel-id" name="pixel_id" value="<?= Security::escape((string) $card['dataset']) ?>" readonly>
                                <?php if (isset($errors['pixel_id'])): ?><p class="vt-field-error"><?= Security::escape($errors['pixel_id']) ?></p><?php endif; ?>
                                <label class="vt-pc-check-row">
                                    <input type="checkbox" name="pixel_enabled" value="1" <?= !empty($form['pixel_enabled']) ? 'checked' : '' ?>>
                                    <span>Enable Meta Pixel</span>
                                </label>
                            </div>

                            <div class="vt-field">
                                <label class="vt-label" for="<?= $channel ?>-dataset-id">Dataset ID</label>
                                <input class="vt-input<?= ($partner || $isProduction) ? ' vt-input--readonly' : '' ?>" id="<?= $channel ?>-dataset-id" name="dataset_id" type="text" inputmode="numeric"
                                       value="<?= Security::escape($partner || $isProduction ? (string) $card['dataset'] : ($savedDataset ?: (string) $card['dataset'])) ?>"
                                       maxlength="25" <?= $partner || $isProduction ? 'readonly' : '' ?>>
                                <?php if (isset($errors['dataset_id'])): ?><p class="vt-field-error"><?= Security::escape($errors['dataset_id']) ?></p><?php endif; ?>
                                <label class="vt-pc-check-row">
                                    <input type="checkbox" name="capi_enabled" value="1" <?= !empty($form['capi_enabled']) ? 'checked' : '' ?>>
                                    <span>Enable Conversions API</span>
                                </label>
                            </div>
                        </div>
                    </div>

                    <!-- Section B: API Credentials -->
                    <div class="vt-pc-section">
                        <div class="vt-pc-section-head">
                            <h4 class="vt-pc-section-title">API Credentials</h4>
                            <span class="vt-badge <?= match ($tokenState) {
                                MetaAdsSettings::TOKEN_STATE_CONFIGURED => 'vt-badge--good',
                                MetaAdsSettings::TOKEN_STATE_UNREADABLE => 'vt-badge--danger',
                                default => 'vt-badge--neutral',
                            } ?>">
                                <?= match ($tokenState) {
                                    MetaAdsSettings::TOKEN_STATE_CONFIGURED => 'Saved',
                                    MetaAdsSettings::TOKEN_STATE_UNREADABLE => 'Unreadable',
                                    default => 'Not Configured',
                                } ?>
                            </span>
                        </div>
                        <div class="vt-field">
                            <label class="vt-label" for="<?= $channel ?>-access-token">Conversions API Access Token</label>
                            <div class="vt-pc-password-wrap">
                                <input class="vt-input" id="<?= $channel ?>-access-token" name="capi_access_token" type="password"
                                       autocomplete="new-password" maxlength="512"
                                       placeholder="<?= $tokenState === MetaAdsSettings::TOKEN_STATE_CONFIGURED ? '•••••••••••••••••••• (Saved)' : 'Paste Meta Conversions API access token' ?>">
                                <button type="button"
                                        class="vt-pc-eye-btn"
                                        data-pc-toggle-token="<?= $channel ?>-access-token"
                                        data-pc-channel="<?= Security::escape($channel) ?>"
                                        data-pc-has-token="<?= $tokenState === MetaAdsSettings::TOKEN_STATE_CONFIGURED ? '1' : '0' ?>"
                                        data-pc-reveal-url="<?= Security::escape($actionUrl) ?>"
                                        aria-label="Show or hide access token"
                                        aria-pressed="false">Show</button>
                            </div>
                            <small class="vt-help"><?= match ($tokenState) {
                                MetaAdsSettings::TOKEN_STATE_CONFIGURED => 'Encrypted token saved. Leaving this field blank retains the existing saved token.',
                                MetaAdsSettings::TOKEN_STATE_UNREADABLE => 'The saved token is unreadable. Enter a replacement token.',
                                default => 'Enter the Conversions API access token generated for this dataset.',
                            } ?></small>
                            <?php if (isset($errors['capi_access_token'])): ?><p class="vt-field-error"><?= Security::escape($errors['capi_access_token']) ?></p><?php endif; ?>
                        </div>
                    </div>

                    <!-- Section C: Test Configuration (Test Mode only) -->
                    <div class="vt-pc-section" data-pc-test-section<?= $isTestMode ? '' : ' hidden' ?>>
                        <h4 class="vt-pc-section-title">Test Configuration</h4>
                        <div class="vt-field">
                            <label class="vt-label" for="<?= $channel ?>-test-code">Test Event Code</label>
                            <input class="vt-input" id="<?= $channel ?>-test-code" name="test_event_code" type="text"
                                   value="<?= Security::escape((string) ($form['test_event_code'] ?? '')) ?>" maxlength="32" placeholder="e.g. TEST12345">
                            <?php if (isset($errors['test_event_code'])): ?><p class="vt-field-error"><?= Security::escape($errors['test_event_code']) ?></p><?php endif; ?>
                            <small class="vt-help">Required in test mode. Leave blank in production mode.</small>
                        </div>
                    </div>

                    <div class="vt-pc-save-row">
                        <button type="submit" class="vt-btn vt-btn--primary">Save <?= $partner ? 'Partner Hub' : 'Website' ?> settings</button>
                    </div>
                </fieldset>
            </form>

            <!-- Dedicated Bottom Section: Connection Test (Test Mode only) -->
            <div class="vt-pc-test-box" data-pc-test-section<?= $isTestMode ? '' : ' hidden' ?>>
                <div class="vt-pc-section-head">
                    <div>
                        <h4 class="vt-pc-section-title">Connection Test</h4>
                        <p class="vt-pc-test-sub">Sends one synthetic <code>VeggieTokriConnectionTest</code> event to verify CAPI delivery.</p>
                    </div>
                    <?php if (is_array($probe)): ?>
                        <span class="vt-badge <?= !empty($probe['accepted']) ? 'vt-badge--good' : 'vt-badge--danger' ?>">
                            <?= !empty($probe['accepted']) ? 'Last Test: Accepted' : 'Last Test: Failed' ?>
                        </span>
                    <?php endif; ?>
                </div>

                <?php if (is_array($probe)): ?>
                    <div class="vt-pc-probe-result <?= !empty($probe['accepted']) ? 'is-good' : 'is-error' ?>">
                        <strong><?= Security::escape(!empty($probe['accepted']) ? 'Accepted' : ($probe['error'] ?? 'Failed')) ?></strong>
                        <span>Dataset <code><?= Security::escape((string) $probe['dataset']) ?></code> · <?= Security::escape((string) $probe['at']) ?></span>
                    </div>
                <?php endif; ?>

                <form method="post" action="<?= Security::escape($actionUrl) ?>" class="vt-pc-test-form" data-pc-test-form>
                    <?= Csrf::field() ?>
                    <input type="hidden" name="meta_action" value="test_connection">
                    <input type="hidden" name="channel" value="<?= $channel ?>">
                    <fieldset class="vt-pc-fieldset" <?= $card['available'] && $tokenState === MetaAdsSettings::TOKEN_STATE_CONFIGURED ? '' : 'disabled' ?>>
                        <div class="vt-pc-test-row">
                            <div class="vt-field" style="flex:1 1 200px;margin-bottom:0;">
                                <label class="vt-label" for="<?= $channel ?>-connection-code">Test Event Code</label>
                                <input class="vt-input" id="<?= $channel ?>-connection-code" name="connection_test_code" type="text"
                                       maxlength="32" autocomplete="off" placeholder="<?= empty($card['form']['test_event_code']) ? 'Enter code from Events Manager' : 'Use saved code' ?>">
                            </div>
                            <button type="submit" class="vt-btn vt-btn--secondary vt-pc-test-btn" data-pc-test-submit>Send test event</button>
                        </div>
                    </fieldset>
                </form>
            </div>

            <?php if ($card['available'] && $tokenState !== MetaAdsSettings::TOKEN_STATE_NOT_SET): ?>
                <form method="post" action="<?= Security::escape($actionUrl) ?>" class="vt-pc-remove-form"
                      onsubmit="return confirm('Remove the saved token and disable CAPI for this portal?');">
                    <?= Csrf::field() ?>
                    <input type="hidden" name="meta_action" value="remove_channel_token">
                    <input type="hidden" name="channel" value="<?= $channel ?>">
                    <input type="hidden" name="confirm_clear" value="1">
                    <button type="submit" class="vt-btn vt-btn--danger vt-btn--sm">Remove saved token</button>
                </form>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
</div>
