<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';
require_once APNI_TOKRI_ROOT . '/includes/meta/marketing/load.php';
require_once APNI_TOKRI_ROOT . '/includes/meta/marketing/reports.php';
AdminDemoPerms::denyIfCannot('meta');

admin_layout_start(['pageTitle' => 'Marketing API settings', 'activeAdminNav' => 'meta']);
?>
<div class="at-card max-w-3xl">
    <div class="at-card__body">
        <h1 class="font-bold mb-4">Marketing API settings</h1>
        <?php if (!MetaMarketingSettings::ready()): ?>
            <p role="status">Apply the Phase 3 migration to configure synchronization.</p>
        <?php else: ?>
            <?php
            $view = MetaMarketingReports::connections();
            $settings = $view['configuration'];
            $action = url_base() . '/admin/meta/ajax/marketing-api.php';
            ?>
            <p class="mb-2">Connection <?= Security::escape(str_replace('_', ' ', $view['connection_status'])) ?></p>
            <?php if (!$view['live_reads_enabled_on_host']): ?>
                <p class="mb-3">Live Marketing API reads are disabled on this host.</p>
            <?php endif; ?>
            <?php if ($view['account'] !== null): ?>
                <p class="mb-3"><?= Security::escape(implode(' · ', array_filter([
                    $view['account']['name'], $view['account']['currency'], $view['account']['timezone_name'],
                ]))) ?></p>
            <?php endif; ?>
            <form method="post" action="<?= Security::escape($action) ?>">
                <?= Csrf::field() ?>
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="return_to" value="settings">
                <?php foreach (['account_id' => 'Ad account ID', 'portfolio_id' => 'Business Portfolio ID',
                    'page_id' => 'Facebook Page ID', 'instagram_id' => 'Instagram account ID',
                    'catalogue_id' => 'Catalogue ID', 'version' => 'Graph API version'] as $field => $label): ?>
                    <div class="at-field">
                        <label class="at-label" for="<?= $field ?>"><?= Security::escape($label) ?></label>
                        <input class="at-input" id="<?= $field ?>" name="<?= $field ?>"
                            value="<?= Security::escape((string) ($settings[$field] ?? '')) ?>"
                            <?= in_array($field, ['version','account_id'], true) ? 'required' : '' ?>>
                    </div>
                <?php endforeach; ?>
                <div class="at-field">
                    <label class="at-label" for="read_token">Marketing API read-only token</label>
                    <input class="at-input" id="read_token" name="read_token" type="password" autocomplete="new-password">
                    <small><?= $view['token_configured'] ? 'Encrypted token saved. Leave the field blank to keep it for the same account.' : 'No readable token is saved.' ?></small>
                </div>
                <div class="at-field">
                    <label class="at-label" for="token_expiry_utc">Token expiry in UTC, if known</label>
                    <input class="at-input" id="token_expiry_utc" name="token_expiry_utc" type="datetime-local"
                        value="<?= Security::escape(str_replace(' ', 'T', substr((string) $settings['token_expiry_utc'], 0, 16))) ?>">
                </div>
                <label class="block mb-3">
                    <input type="checkbox" name="enabled" value="1" <?= $settings['enabled'] ? 'checked' : '' ?>>
                    Enable synchronization
                </label>
                <?php foreach (['frequency_minutes' => ['Frequency in minutes', 15, 1440],
                    'history_days' => ['Historical days', 1, 730], 'refresh_days' => ['Recent days to refresh', 1, 30]] as $field => [$label, $min, $max]): ?>
                    <div class="at-field">
                        <label class="at-label" for="<?= $field ?>"><?= Security::escape($label) ?></label>
                        <input class="at-input" type="number" id="<?= $field ?>" name="<?= $field ?>"
                            min="<?= $min ?>" max="<?= $max ?>" value="<?= (int) $settings[$field] ?>" required>
                    </div>
                <?php endforeach; ?>
                <fieldset class="mb-3">
                    <legend>Requested Insights attribution windows</legend>
                    <p>Leave all unchecked to use Meta defaults.</p>
                    <?php foreach (MetaMarketingSettings::WINDOWS as $window): ?>
                        <label class="block">
                            <input type="checkbox" name="attribution_windows[]" value="<?= $window ?>"
                                <?= in_array($window, $settings['attribution_windows'], true) ? 'checked' : '' ?>>
                            <?= Security::escape($window) ?>
                        </label>
                    <?php endforeach; ?>
                </fieldset>
                <button class="at-btn at-btn--primary" type="submit">Save Marketing API settings</button>
            </form>
            <?php if ($view['token_configured']): ?>
                <form method="post" action="<?= Security::escape($action) ?>" class="mt-4">
                    <?= Csrf::field() ?>
                    <input type="hidden" name="return_to" value="settings">
                    <button class="at-btn at-btn--secondary" type="submit" name="action" value="verify">Queue connection check</button>
                    <button class="at-btn at-btn--secondary" type="submit" name="action" value="sync" <?= $settings['enabled'] ? '' : 'disabled' ?>>Queue synchronization</button>
                    <button class="at-btn at-btn--secondary" type="submit" name="action" value="remove_token">Remove token and disable synchronization</button>
                </form>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>
<?php admin_layout_end();
