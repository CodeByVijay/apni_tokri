<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';
AdminDemoPerms::denyIfCannot('meta');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    Csrf::requireValid();
    try {
        if (!WebsiteAnalytics::ready() || !AdminPersistence::isAvailable()) {
            admin_flash_set('Apply the website analytics migration before saving.', 'error');
        } elseif (WebsiteAnalyticsSettings::save($_POST)) {
            admin_flash_set('Website measurement settings saved.');
        } else {
            admin_flash_set('Enter valid retention periods. Analytics retention must cover the event and attribution windows.', 'error');
        }
    } catch (Throwable $e) {
        admin_flash_set('Website measurement settings could not be saved.', 'error');
    }
    $redirectTarget = (($_POST['return_to'] ?? '') === 'workspace')
        ? url_base() . '/admin/meta/index.php?page=website-settings'
        : url_base() . '/admin/meta/website-settings.php';
    header('Location: ' . $redirectTarget, true, 303);
    exit;
}
admin_layout_start(['pageTitle' => 'Website measurement', 'activeAdminNav' => 'meta']);
?>
<div class="at-card max-w-3xl">
    <div class="at-card__body">
        <h1 class="font-bold mb-4">Website measurement</h1>
        <p class="mb-4"><a href="<?= Security::escape(MetaAdsSettings::sectionUrl('overview')) ?>">Back to Meta Ads</a></p>
        <?php if (!WebsiteAnalytics::ready()): ?>
            <p role="status">Apply the website analytics migration to enable measurement.</p>
        <?php else: ?>
            <form method="post">
                <?= Csrf::field() ?>
                <?php foreach ([
                    'analytics_enabled' => 'Collect consented website analytics',
                    'attribution_enabled' => 'Capture consented marketing attribution',
                    'diagnostics_enabled' => 'Collect website failure diagnostics',
                    'referrer_enabled' => 'Use external referrer domains for attribution',
                ] as $key => $label): ?>
                    <label class="block mb-3">
                        <input type="checkbox" name="<?= Security::escape($key) ?>" value="1" <?= WebsiteAnalyticsSettings::enabled($key) ? 'checked' : '' ?>>
                        <?= Security::escape($label) ?>
                    </label>
                <?php endforeach; ?>
                <?php foreach (['attribution_days' => 'Attribution window (days)', 'event_days' => 'Event retention (days)',
                    'analytics_days' => 'Visit and attribution retention (days)'] as $key => $label): ?>
                    <?php [$min, $max] = WebsiteAnalyticsSettings::DAYS[$key]; ?>
                    <div class="at-field">
                        <label class="at-label" for="<?= Security::escape($key) ?>"><?= Security::escape($label) ?></label>
                        <input class="at-input" type="number" name="<?= Security::escape($key) ?>" id="<?= Security::escape($key) ?>"
                            min="<?= (int) $min ?>" max="<?= (int) $max ?>" required value="<?= WebsiteAnalyticsSettings::days($key) ?>">
                    </div>
                <?php endforeach; ?>
                <button class="at-btn at-btn--primary mt-4" type="submit">Save settings</button>
            </form>
        <?php endif; ?>
    </div>
</div>
<?php admin_layout_end();
