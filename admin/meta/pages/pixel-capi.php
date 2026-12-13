<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) {
    http_response_code(403);
    exit('Forbidden');
}

/** @var array<string, mixed> $metaForm */
/** @var array<string, string> $metaErrors */
/** @var bool $useDb */
/** @var string $metaSection */

$pixelActionUrl = MetaAdsSettings::sectionUrl('pixel');
$capiActionUrl = MetaAdsSettings::sectionUrl('capi');
$tokenState = (string) ($metaForm['token_state'] ?? MetaAdsSettings::TOKEN_STATE_NOT_SET);
?>
<div class="vt-alert vt-alert--info" role="status">
    <div>
        <strong>Privacy &amp; Consent First:</strong>
        <span>Enabling Meta Pixel or CAPI does not bypass visitor marketing consent. Access tokens are stored encrypted and are never shown in HTML or JavaScript.</span>
    </div>
</div>

<div class="vt-grid vt-grid--2">
    <!-- Meta Pixel Card -->
    <section class="vt-card vt-animate-in">
        <div class="vt-card-head">
            <div>
                <h2 class="vt-card-title">Meta Pixel (Browser Tracking)</h2>
                <p class="vt-card-sub">Measures storefront PageView, ViewContent, AddToCart, InitiateCheckout and Purchase events.</p>
            </div>
            <span class="vt-badge <?= !empty($metaForm['pixel_enabled']) ? 'vt-badge--good' : 'vt-badge--neutral' ?>">
                <?= !empty($metaForm['pixel_enabled']) ? 'Enabled' : 'Disabled' ?>
            </span>
        </div>

        <form method="POST" action="<?= Security::escape($pixelActionUrl) ?>">
            <?= Csrf::field() ?>
            <input type="hidden" name="meta_action" value="save_pixel">
            <input type="hidden" name="section" value="pixel">

            <label style="display:flex;align-items:flex-start;gap:8px;margin-bottom:14px;cursor:pointer;">
                <input type="checkbox" name="pixel_enabled" value="1" <?= !empty($metaForm['pixel_enabled']) ? 'checked' : '' ?> style="margin-top:3px;">
                <span>
                    <strong>Enable Meta Pixel</strong><br>
                    <small class="vt-help" style="margin-top:1px;">Loads in production only when a valid Pixel ID is saved and the visitor grants marketing consent.</small>
                </span>
            </label>

            <div class="vt-field">
                <label class="vt-label" for="meta-pixel-id">Meta Pixel ID</label>
                <input class="vt-input" id="meta-pixel-id" type="text" name="pixel_id" inputmode="numeric"
                       value="<?= Security::escape((string) ($metaForm['pixel_id'] ?? '')) ?>"
                       placeholder="e.g. 123456789012345" maxlength="25">
                <?php if (!empty($metaErrors['pixel_id'])): ?>
                    <p class="vt-field-error"><?= Security::escape($metaErrors['pixel_id']) ?></p>
                <?php endif; ?>
                <small class="vt-help">Found in Meta Events Manager → Data sources → Settings → Dataset ID (numbers only).</small>
            </div>

            <button type="submit" class="vt-btn vt-btn--primary" <?= $useDb ? '' : 'disabled' ?>>Save pixel settings</button>
        </form>
    </section>

    <!-- Conversions API Card -->
    <section class="vt-card vt-animate-in">
        <div class="vt-card-head">
            <div>
                <h2 class="vt-card-title">Conversions API (Server-Side Delivery)</h2>
                <p class="vt-card-sub">Background worker sends verified prepaid purchases to your approved Meta dataset.</p>
            </div>
            <span class="vt-badge <?= !empty($metaForm['capi_enabled']) ? 'vt-badge--good' : 'vt-badge--neutral' ?>">
                <?= !empty($metaForm['capi_enabled']) ? 'Enabled' : 'Disabled' ?>
            </span>
        </div>

        <?php if ($tokenState === MetaAdsSettings::TOKEN_STATE_UNREADABLE): ?>
            <div class="vt-alert vt-alert--warn" role="alert" style="margin-bottom:12px;">
                An access token is stored but could not be decrypted — the encryption key may be missing or rotated. Re-enter the token or remove it below.
            </div>
        <?php endif; ?>

        <form method="POST" action="<?= Security::escape($capiActionUrl) ?>">
            <?= Csrf::field() ?>
            <input type="hidden" name="meta_action" value="save_capi">
            <input type="hidden" name="section" value="capi">

            <div class="vt-field">
                <label class="vt-label" for="meta-tracking-mode">Tracking mode</label>
                <select class="vt-select" name="tracking_mode" id="meta-tracking-mode">
                    <?php foreach (['disabled' => 'Disabled', 'test' => 'Test dataset', 'production' => 'Production'] as $mode => $label): ?>
                        <option value="<?= Security::escape($mode) ?>" <?= ($metaForm['tracking_mode'] ?? '') === $mode ? 'selected' : '' ?>><?= Security::escape($label) ?></option>
                    <?php endforeach; ?>
                </select>
                <small class="vt-help">Applies to both channels. Test mode sends server events only.</small>
            </div>

            <label style="display:flex;align-items:flex-start;gap:8px;margin-bottom:14px;cursor:pointer;">
                <input type="checkbox" name="capi_enabled" value="1" <?= !empty($metaForm['capi_enabled']) ? 'checked' : '' ?> style="margin-top:3px;">
                <span>
                    <strong>Enable Conversions API</strong><br>
                    <small class="vt-help" style="margin-top:1px;">Requires a Dataset ID (or Pixel ID) and a saved Conversions API access token.</small>
                </span>
            </label>

            <div class="vt-field">
                <label class="vt-label" for="meta-dataset-id">Dataset ID</label>
                <input class="vt-input" id="meta-dataset-id" type="text" name="dataset_id" inputmode="numeric"
                       value="<?= Security::escape((string) ($metaForm['dataset_id'] ?? '')) ?>"
                       placeholder="Defaults to the Meta Pixel ID" maxlength="25">
                <?php if (!empty($metaErrors['dataset_id'])): ?>
                    <p class="vt-field-error"><?= Security::escape($metaErrors['dataset_id']) ?></p>
                <?php endif; ?>
                <small class="vt-help">Optional — leave empty to reuse your Meta Pixel ID.</small>
            </div>

            <div class="vt-field">
                <?php
                $credId = 'meta-capi-access-token';
                $credName = 'capi_access_token';
                $credLabel = 'Conversions API access token';
                $credSaved = $tokenState === MetaAdsSettings::TOKEN_STATE_CONFIGURED;
                require APNI_TOKRI_ROOT . '/includes/partials/admin/secret-credential-field.php';
                ?>
                <?php if (!empty($metaErrors['capi_access_token'])): ?>
                    <p class="vt-field-error"><?= Security::escape($metaErrors['capi_access_token']) ?></p>
                <?php endif; ?>
                <small class="vt-help">Stored encrypted. Leave empty to keep the saved token — it is never displayed here.</small>
            </div>

            <div class="vt-field">
                <label class="vt-label" for="meta-test-event-code">Test event code</label>
                <input class="vt-input" id="meta-test-event-code" type="text" name="test_event_code"
                       value="<?= Security::escape((string) ($metaForm['test_event_code'] ?? '')) ?>"
                       placeholder="e.g. TEST12345" maxlength="32">
                <?php if (!empty($metaErrors['test_event_code'])): ?>
                    <p class="vt-field-error"><?= Security::escape($metaErrors['test_event_code']) ?></p>
                <?php endif; ?>
                <small class="vt-help">Required in Test dataset mode. Leave blank in Production mode.</small>
            </div>

            <button type="submit" class="vt-btn vt-btn--primary" <?= $useDb ? '' : 'disabled' ?>>Save Conversions API settings</button>
        </form>

        <?php if ($tokenState !== MetaAdsSettings::TOKEN_STATE_NOT_SET): ?>
            <hr style="margin:16px 0;border:0;border-top:1px solid var(--vt-line);">
            <form method="POST" action="<?= Security::escape($capiActionUrl) ?>"
                  onsubmit="return confirm('Remove the stored Conversions API access token? This also disables the Conversions API.');">
                <?= Csrf::field() ?>
                <input type="hidden" name="meta_action" value="clear_token">
                <input type="hidden" name="section" value="capi">
                <input type="hidden" name="confirm_clear" value="1">
                <button type="submit" class="vt-btn vt-btn--danger vt-btn--sm" <?= $useDb ? '' : 'disabled' ?>>Remove stored access token</button>
            </form>
        <?php endif; ?>
    </section>
</div>
