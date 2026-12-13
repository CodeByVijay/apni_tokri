<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) {
    http_response_code(403);
    exit('Forbidden');
}

/** @var array<string, mixed> $metaStatus */
/** @var bool $useDb */

$stats = MetaCapi::stats();
$tokenLabel = match ($metaStatus['token_state'] ?? MetaAdsSettings::TOKEN_STATE_NOT_SET) {
    MetaAdsSettings::TOKEN_STATE_CONFIGURED => 'Saved and readable',
    MetaAdsSettings::TOKEN_STATE_UNREADABLE => 'Unreadable (check encryption key)',
    default => 'Not configured',
};

$configRows = [
    'Tracking environment' => AppEnvironment::env(),
    'Tracking mode' => (string) ($metaStatus['tracking_mode'] ?? 'disabled'),
    'Meta Pixel' => !empty($metaStatus['pixel_ready']) ? 'Ready with visitor consent' : 'Disabled or configuration incomplete',
    'Conversions API' => !empty($metaStatus['capi_ready']) ? 'Configured for background delivery' : 'Disabled or configuration incomplete',
    'Intended Dataset ID' => (string) ($metaStatus['effective_dataset_id'] ?? 'Not configured'),
    'Access token' => $tokenLabel,
    'Last worker run' => ($stats['last_worker_at'] ?? null) ?: 'No completed run recorded',
];

$queueRows = [];
if (!empty($stats['table'])) {
    $queueRows = [
        'Waiting to send (Pending)' => $stats['pending'] ?? 0,
        'Sending / Lease recovery (Processing)' => $stats['processing'] ?? 0,
        'Accepted by Meta (Sent)' => $stats['sent'] ?? 0,
        'Could not send / Paused (Failed)' => $stats['failed'] ?? 0,
        'Blocked by consent or order status (Suppressed)' => $stats['suppressed'] ?? 0,
        'Requires review (Quarantined)' => $stats['quarantined'] ?? 0,
        'Browser-only records' => $stats['browser_only'] ?? 0,
        'Oldest waiting event' => ($stats['oldest_pending'] ?? null) ?: '—',
        'Last acceptance for this destination' => ($stats['last_sent_at'] ?? null) ?: '—',
        'Last failure for this destination' => ($stats['last_failure_at'] ?? null) ?: '—',
        'Failure detail' => ($stats['last_error'] ?? null) ?: '—',
        'Outbox write failures' => $stats['enqueue_failures'] ?? '—',
    ];
}
?>
<div class="vt-alert vt-alert--info" role="status">
    <div>
        <strong>Important:</strong>
        <span>"Accepted by Meta" confirms that Meta's API received the event for your dataset. It does <strong>not</strong> mean an advertisement caused the order. Attribution is reported separately in Phase 2 / Meta Ads Manager.</span>
    </div>
</div>

<?php if (empty($stats['table']) || !empty($stats['unavailable'])): ?>
    <div class="vt-alert vt-alert--warn" role="status">
        <span>Tracking diagnostics are unavailable. Check the Phase 1 migration and database connection.</span>
    </div>
<?php endif; ?>

<div class="vt-grid vt-grid--2">
    <section class="vt-card vt-animate-in">
        <div class="vt-card-head">
            <div>
                <h2 class="vt-card-title">Channel &amp; Destination Configuration</h2>
                <p class="vt-card-sub">Current environment, intended dataset destination, and worker status.</p>
            </div>
        </div>
        <div class="vt-table-wrap">
            <table class="vt-table">
                <tbody>
                    <?php foreach ($configRows as $label => $value): ?>
                        <tr>
                            <th><?= Security::escape($label) ?></th>
                            <td><?= Security::escape((string) $value) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php if ($useDb): ?>
            <form method="post" action="<?= Security::escape(MetaAdsSettings::sectionUrl('status')) ?>"
                  style="margin-top:14px;"
                  onsubmit="return confirm('Disable both Meta Pixel and Conversions API immediately?');">
                <?= Csrf::field() ?>
                <input type="hidden" name="section" value="status">
                <input type="hidden" name="meta_action" value="disable_tracking">
                <button type="submit" class="vt-btn vt-btn--danger vt-btn--sm">Emergency Disable Meta Tracking</button>
            </form>
        <?php endif; ?>
    </section>

    <section class="vt-card vt-animate-in">
        <div class="vt-card-head">
            <div>
                <h2 class="vt-card-title">Conversions API Outbox &amp; Health</h2>
                <p class="vt-card-sub">Live queue counts from the Phase 1 CAPI outbox table.</p>
            </div>
        </div>
        <?php if ($queueRows !== []): ?>
            <div class="vt-table-wrap">
                <table class="vt-table">
                    <tbody>
                        <?php foreach ($queueRows as $label => $value): ?>
                            <tr>
                                <th><?= Security::escape($label) ?></th>
                                <td><?= Security::escape((string) $value) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <p class="vt-card-sub">Queue metrics are unavailable until the Phase 1 outbox table is ready.</p>
        <?php endif; ?>
    </section>
</div>
