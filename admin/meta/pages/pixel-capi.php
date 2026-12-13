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
        'dataset' => MetaPartnerEvents::DATASET_ID,
        'form' => $partnerReady ? MetaAdsSettings::partnerFormState() : [],
        'available' => $useDb && $partnerReady,
        'events' => 'PageView, CompleteRegistration, PartnerApproved and PartnerActivated.',
    ],
];
?>
<div class="vt-grid vt-grid--2">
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
        ?>
        <section class="vt-card" aria-labelledby="meta-<?= $channel ?>-title">
            <div class="vt-card-head">
                <div>
                    <h2 class="vt-card-title" id="meta-<?= $channel ?>-title"><?= Security::escape($card['title']) ?></h2>
                    <p class="vt-card-sub"><?= Security::escape($card['domain']) ?> · Dataset <?= $card['dataset'] ?></p>
                </div>
            </div>
            <p class="vt-help"><?= Security::escape($card['events']) ?></p>

            <?php if ($partner && !$partnerReady): ?>
                <p class="vt-alert vt-alert--warn" role="status">Apply the Partner Hub tracking migration to enable these settings.</p>
            <?php endif; ?>

            <dl>
                <dt>Connection status</dt>
                <dd>Pixel <?= $pixelReady ? 'ready with marketing consent' : 'inactive' ?> · CAPI <?= $capiReady ? 'ready for delivery' : 'inactive' ?></dd>
                <dt>Last production event accepted by Meta CAPI (IST)</dt>
                <dd><?= Security::escape($liveReceipt ?: 'No acceptance recorded') ?></dd>
                <?php if ($mode === 'test' && !empty($stats['last_sent_at']) && !$partner): ?>
                    <dt>Last event accepted on the Website test dataset</dt>
                    <dd><?= Security::escape($stats['last_sent_at']) ?></dd>
                <?php endif; ?>
                <?php if (!empty($stats['last_error'])): ?>
                    <dt>Most recent delivery error</dt>
                    <dd><?= Security::escape($stats['last_error']) ?></dd>
                <?php endif; ?>
                <?php if (is_array($probe)): ?>
                    <dt>Last synthetic connection test</dt>
                    <dd><?= Security::escape(($probe['accepted'] ? 'Accepted' : ($probe['error'] ?? 'Failed')) . ' · Dataset '
                        . $probe['dataset'] . ' · ' . $probe['at']) ?></dd>
                <?php endif; ?>
            </dl>

            <form method="post" action="<?= Security::escape($actionUrl) ?>">
                <?= Csrf::field() ?>
                <input type="hidden" name="meta_action" value="save_channel">
                <input type="hidden" name="channel" value="<?= $channel ?>">
                <fieldset <?= $card['available'] ? '' : 'disabled' ?>>
                    <div class="vt-field">
                        <label class="vt-label" for="<?= $channel ?>-tracking-mode">Tracking mode</label>
                        <select class="vt-select" id="<?= $channel ?>-tracking-mode" name="tracking_mode">
                            <?php foreach (['disabled' => 'Disabled', 'test' => $partner ? 'Test connection only' : 'Test dataset', 'production' => 'Production'] as $option => $label): ?>
                                <option value="<?= $option ?>" <?= ($form['tracking_mode'] ?? 'disabled') === $option ? 'selected' : '' ?>><?= $label ?></option>
                            <?php endforeach; ?>
                        </select>
                        <small class="vt-help"><?= $partner
                            ? 'Production enables consented tracking. Test connection mode pauses visitor tracking.'
                            : 'The Pixel runs in production. Website test mode sends eligible sandbox purchases from staging or testing.' ?></small>
                    </div>
                    <div class="vt-field">
                        <label class="vt-label" for="<?= $channel ?>-pixel-id">Meta Pixel ID</label>
                        <input class="vt-input" id="<?= $channel ?>-pixel-id" name="pixel_id" value="<?= $card['dataset'] ?>" readonly>
                        <?php if (isset($errors['pixel_id'])): ?><p class="vt-field-error"><?= Security::escape($errors['pixel_id']) ?></p><?php endif; ?>
                        <label><input type="checkbox" name="pixel_enabled" value="1" <?= !empty($form['pixel_enabled']) ? 'checked' : '' ?>> Enable Meta Pixel</label>
                    </div>
                    <div class="vt-field">
                        <label class="vt-label" for="<?= $channel ?>-dataset-id">Dataset ID</label>
                        <input class="vt-input" id="<?= $channel ?>-dataset-id" name="dataset_id" type="text" inputmode="numeric"
                               value="<?= Security::escape($partner || $isProduction ? $card['dataset'] : ($savedDataset ?: $card['dataset'])) ?>"
                               maxlength="25" <?= $partner || $isProduction ? 'readonly' : '' ?>>
                        <?php if (isset($errors['dataset_id'])): ?><p class="vt-field-error"><?= Security::escape($errors['dataset_id']) ?></p><?php endif; ?>
                        <label><input type="checkbox" name="capi_enabled" value="1" <?= !empty($form['capi_enabled']) ? 'checked' : '' ?>> Enable Conversions API</label>
                    </div>
                    <div class="vt-field">
                        <label class="vt-label" for="<?= $channel ?>-access-token">Conversions API access token</label>
                        <input class="vt-input" id="<?= $channel ?>-access-token" name="capi_access_token" type="password"
                               autocomplete="new-password" maxlength="512">
                        <small class="vt-help"><?= match ($tokenState) {
                            MetaAdsSettings::TOKEN_STATE_CONFIGURED => 'Encrypted token saved. Leave blank to keep it.',
                            MetaAdsSettings::TOKEN_STATE_UNREADABLE => 'The saved token is unreadable. Enter a replacement.',
                            default => 'Enter the token generated for this dataset.',
                        } ?></small>
                        <?php if (isset($errors['capi_access_token'])): ?><p class="vt-field-error"><?= Security::escape($errors['capi_access_token']) ?></p><?php endif; ?>
                    </div>
                    <div class="vt-field">
                        <label class="vt-label" for="<?= $channel ?>-test-code">Test Event Code</label>
                        <input class="vt-input" id="<?= $channel ?>-test-code" name="test_event_code" type="text"
                               value="<?= Security::escape((string) ($form['test_event_code'] ?? '')) ?>" maxlength="32">
                        <?php if (isset($errors['test_event_code'])): ?><p class="vt-field-error"><?= Security::escape($errors['test_event_code']) ?></p><?php endif; ?>
                        <small class="vt-help">Required in test mode. Leave blank in production mode.</small>
                    </div>
                    <button type="submit" class="vt-btn vt-btn--primary">Save <?= $partner ? 'Partner Hub' : 'Website' ?> settings</button>
                </fieldset>
            </form>

            <hr class="my-4">
            <form method="post" action="<?= Security::escape($actionUrl) ?>">
                <?= Csrf::field() ?>
                <input type="hidden" name="meta_action" value="test_connection">
                <input type="hidden" name="channel" value="<?= $channel ?>">
                <fieldset <?= $card['available'] && $tokenState === MetaAdsSettings::TOKEN_STATE_CONFIGURED ? '' : 'disabled' ?>>
                    <div class="vt-field">
                        <label class="vt-label" for="<?= $channel ?>-connection-code">Test Event Code for connection check</label>
                        <input class="vt-input" id="<?= $channel ?>-connection-code" name="connection_test_code" type="text"
                               maxlength="32" autocomplete="off" placeholder="<?= empty($card['form']['test_event_code']) ? 'Enter code from Events Manager' : 'Use saved code' ?>">
                        <small class="vt-help">Sends one synthetic VeggieTokriConnectionTest event. View it in this dataset’s Test Events tab.</small>
                    </div>
                    <button type="submit" class="vt-btn vt-btn--secondary">Send test event</button>
                </fieldset>
            </form>
            <?php if ($card['available'] && $tokenState !== MetaAdsSettings::TOKEN_STATE_NOT_SET): ?>
                <form method="post" action="<?= Security::escape($actionUrl) ?>" class="mt-3"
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
