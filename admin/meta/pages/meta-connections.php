<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) {
    http_response_code(403);
    exit('Forbidden');
}

$ready = class_exists('MetaMarketingSettings') && MetaMarketingSettings::ready();
$view = $ready ? MetaMarketingReports::connections() : null;
$cfg = $view ? $view['configuration'] : [];
$liveReads = $view ? !empty($view['live_reads_enabled_on_host']) : false;
?>
<?php if (!$ready): ?>
    <div class="vt-alert vt-alert--warn" role="status">
        <span>Meta Marketing API synchronization tables are not initialized yet. Apply the Phase 3 migration to configure account connections.</span>
    </div>
<?php else: ?>
    <div id="vt-meta-conn-feedback" class="vt-alert vt-alert--info" role="status" hidden></div>

    <?php if (!$liveReads): ?>
        <div class="vt-alert vt-alert--info" role="status">
            <div>
                <strong>Live Meta API Reads Disabled on This Host:</strong>
                <span>Configuration can be saved locally, but live Meta API requests are disabled until explicitly enabled in host configuration.</span>
            </div>
        </div>
    <?php endif; ?>

    <!-- Connection Verification & Synchronization Controls -->
    <div class="vt-grid vt-grid--2">
        <section class="vt-card vt-animate-in">
            <div class="vt-card-head">
                <div>
                    <h3 class="vt-card-title">Connection Verification Status</h3>
                    <p class="vt-card-sub">A saved token is only marked Verified after Meta confirms read-only account &amp; insights access.</p>
                </div>
                <div id="vt-conn-status-badge"><span class="vt-badge vt-badge--neutral">Loading…</span></div>
            </div>
            <div id="vt-conn-account-meta" style="font-size:13px;color:var(--vt-ink-2);margin-bottom:12px;">Loading account details…</div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;">
                <button type="button" class="vt-btn vt-btn--primary vt-btn--sm" id="vt-meta-verify-btn" data-meta-action="verify">Queue Connection Check</button>
                <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" id="vt-meta-sync-btn" data-meta-action="sync">Queue Manual Sync</button>
                <button type="button" class="vt-btn vt-btn--danger vt-btn--sm" id="vt-meta-remove-token" data-meta-action="remove_token">Remove Token</button>
            </div>
            <p class="vt-help" style="margin-top:8px;">Checks and synchronization run in the background worker so the admin page stays fast. Synchronized metrics may be delayed.</p>
        </section>

        <section class="vt-card vt-animate-in">
            <div class="vt-card-head">
                <div>
                    <h3 class="vt-card-title">Synchronization Status &amp; Counts</h3>
                    <p class="vt-card-sub">Live background worker queue, freshness, and entity counts.</p>
                </div>
            </div>
            <div class="vt-grid vt-grid--2" id="vt-sync-diag-grid" style="gap:8px;">
                <div class="vt-card-sub">Loading synchronization status…</div>
            </div>
        </section>
    </div>

    <!-- Account & Read-Only API Form -->
    <section class="vt-card vt-animate-in">
        <div class="vt-card-head">
            <div>
                <h3 class="vt-card-title">Meta Business &amp; Ad Account Configuration</h3>
                <p class="vt-card-sub">Uses read-only Marketing API credentials, separate from your Conversions API token.</p>
            </div>
        </div>

        <form id="vt-meta-conn-form">
            <div class="vt-grid vt-grid--2">
                <div class="vt-field">
                    <label class="vt-label" for="account_id">Ad Account ID <span class="vt-badge vt-badge--info">Required</span></label>
                    <input class="vt-input" id="account_id" name="account_id" required value="<?= Security::escape((string) ($cfg['account_id'] ?? '')) ?>" placeholder="e.g. 123456789012345">
                    <small class="vt-help">Found in Meta Ads Manager URL or Account Overview (numeric ID, with or without act_).</small>
                </div>
                <div class="vt-field">
                    <label class="vt-label" for="version">Graph API Version <span class="vt-badge vt-badge--info">Required</span></label>
                    <input class="vt-input" id="version" name="version" required value="<?= Security::escape((string) ($cfg['version'] ?? 'v26.0')) ?>" placeholder="v26.0">
                    <small class="vt-help">Baseline version is v26.0.</small>
                </div>
                <div class="vt-field">
                    <label class="vt-label" for="portfolio_id">Business Portfolio ID <span class="vt-badge vt-badge--neutral">Optional</span></label>
                    <input class="vt-input" id="portfolio_id" name="portfolio_id" value="<?= Security::escape((string) ($cfg['portfolio_id'] ?? '')) ?>">
                    <small class="vt-help">Found in Meta Business Settings → Business Info.</small>
                </div>
                <div class="vt-field">
                    <label class="vt-label" for="page_id">Facebook Page ID <span class="vt-badge vt-badge--neutral">Optional</span></label>
                    <input class="vt-input" id="page_id" name="page_id" value="<?= Security::escape((string) ($cfg['page_id'] ?? '')) ?>">
                    <small class="vt-help">Found in Facebook Page → About → Page Transparency.</small>
                </div>
                <div class="vt-field">
                    <label class="vt-label" for="instagram_id">Instagram Account ID <span class="vt-badge vt-badge--neutral">Optional</span></label>
                    <input class="vt-input" id="instagram_id" name="instagram_id" value="<?= Security::escape((string) ($cfg['instagram_id'] ?? '')) ?>">
                    <small class="vt-help">Found in Meta Business Settings → Accounts → Instagram Accounts.</small>
                </div>
                <div class="vt-field">
                    <label class="vt-label" for="catalogue_id">Product Catalogue ID <span class="vt-badge vt-badge--neutral">Optional</span></label>
                    <input class="vt-input" id="catalogue_id" name="catalogue_id" value="<?= Security::escape((string) ($cfg['catalogue_id'] ?? '')) ?>">
                    <small class="vt-help">Found in Meta Commerce Manager → Catalogues.</small>
                </div>
            </div>

            <div class="vt-grid vt-grid--2">
                <div class="vt-field">
                    <label class="vt-label" for="read_token">Marketing API Read-Only Access Token</label>
                    <input class="vt-input" id="read_token" name="read_token" type="password" autocomplete="new-password" placeholder="Enter read-only token (ads_read)">
                    <small class="vt-help" id="vt-conn-token-note">Stored encrypted and never displayed. Leave blank to keep existing token on the same account.</small>
                </div>
                <div class="vt-field">
                    <label class="vt-label" for="token_expiry_utc">Token Expiry (UTC, Optional)</label>
                    <input class="vt-input" id="token_expiry_utc" name="token_expiry_utc" type="datetime-local" value="<?= Security::escape(str_replace(' ', 'T', substr((string) ($cfg['token_expiry_utc'] ?? ''), 0, 16))) ?>">
                </div>
            </div>

            <label class="vt-toggle-row" for="meta-sync-enabled" style="margin-bottom:14px;">
                <div>
                    <strong style="font-size:13.5px;display:block;">Enable Automatic Synchronization</strong>
                    <span style="font-size:12px;color:var(--vt-muted);">Periodically fetch campaign, ad set, ad, and daily insights in the background.</span>
                </div>
                <span class="vt-switch">
                    <input type="checkbox" id="meta-sync-enabled" name="enabled" value="1" <?= !empty($cfg['enabled']) ? 'checked' : '' ?>>
                    <span class="vt-switch-slider" aria-hidden="true"></span>
                </span>
            </label>

            <div class="vt-grid vt-grid--3">
                <div class="vt-field">
                    <label class="vt-label" for="frequency_minutes">Sync Frequency (minutes, 15–1440)</label>
                    <input class="vt-input" type="number" id="frequency_minutes" name="frequency_minutes" min="15" max="1440" value="<?= (int) ($cfg['frequency_minutes'] ?? 360) ?>" required>
                </div>
                <div class="vt-field">
                    <label class="vt-label" for="history_days">Historical Sync Window (days, 1–730)</label>
                    <input class="vt-input" type="number" id="history_days" name="history_days" min="1" max="730" value="<?= (int) ($cfg['history_days'] ?? 30) ?>" required>
                </div>
                <div class="vt-field">
                    <label class="vt-label" for="refresh_days">Recent Refresh Window (days, 1–30)</label>
                    <input class="vt-input" type="number" id="refresh_days" name="refresh_days" min="1" max="30" value="<?= (int) ($cfg['refresh_days'] ?? 7) ?>" required>
                </div>
            </div>

            <div class="vt-field">
                <span class="vt-label">Reporting Attribution Windows (leave unchecked for Meta defaults)</span>
                <div style="display:flex;gap:14px;flex-wrap:wrap;">
                    <?php foreach (MetaMarketingSettings::WINDOWS as $w): ?>
                        <label style="display:inline-flex;align-items:center;gap:6px;font-size:13px;">
                            <input type="checkbox" name="attribution_windows[]" value="<?= Security::escape($w) ?>" <?= in_array($w, $cfg['attribution_windows'] ?? [], true) ? 'checked' : '' ?>>
                            <?= Security::escape($w) ?>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>

            <button type="submit" class="vt-btn vt-btn--primary">Save Meta Connection Settings</button>
        </form>
    </section>
<?php endif; ?>
