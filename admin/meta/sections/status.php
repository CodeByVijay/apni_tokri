<?php

declare(strict_types=1);

$stats = MetaCapi::stats();
$rows = [
    'Environment' => AppEnvironment::env(),
    'Tracking mode' => $metaStatus['tracking_mode'],
    'Pixel' => $metaStatus['pixel_ready'] ? 'Ready with visitor consent' : 'Disabled or configuration incomplete',
    'Conversions API' => $metaStatus['capi_ready'] ? 'Configured for background delivery' : 'Disabled or configuration incomplete',
    'Dataset ID' => $metaStatus['effective_dataset_id'] ?? 'Not configured',
    'Access token' => match ($metaStatus['token_state']) {
        MetaAdsSettings::TOKEN_STATE_CONFIGURED => 'Saved and readable',
        MetaAdsSettings::TOKEN_STATE_UNREADABLE => 'Unreadable',
        default => 'Not configured',
    },
    'Last worker run' => $stats['last_worker_at'] ?: 'No completed run recorded',
];
if ($stats['table']) {
    $rows += [
        'Waiting to send' => $stats['pending'],
        'Sending or awaiting lease recovery' => $stats['processing'],
        'Accepted by Meta' => $stats['sent'],
        'Could not send or delivery paused' => $stats['failed'],
        'Blocked by consent or order status' => $stats['suppressed'],
        'Requires review' => $stats['quarantined'],
        'Browser-only records' => $stats['browser_only'],
        'Oldest waiting event' => ($stats['oldest_pending'] ?? null) ?: '—',
        'Last acceptance for this destination' => ($stats['last_sent_at'] ?? null) ?: '—',
        'Last failure for this destination' => $stats['last_failure_at'] ?? '—',
        'Failure detail' => $stats['last_error'] ?? '—',
        'Outbox write failures' => $stats['enqueue_failures'] ?? '—',
    ];
}
?>
<div class="at-card max-w-5xl">
    <div class="at-card__body">
        <h3 class="font-bold mb-2">Tracking health</h3>
        <?php if (!$stats['table'] || !empty($stats['unavailable'])): ?>
            <p role="status">Tracking diagnostics are unavailable. Check the Phase 1 migration and database connection.</p>
        <?php endif; ?>
        <table class="at-table">
            <tbody>
                <?php foreach ($rows as $label => $value): ?>
                    <tr>
                        <th class="text-left"><?= Security::escape($label) ?></th>
                        <td><?= Security::escape((string) $value) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <p class="mt-3">API acceptance confirms receipt by Meta. Check Meta reporting for attributed sales.</p>
        <?php if ($useDb): ?>
            <form method="post" action="<?= Security::escape(MetaAdsSettings::sectionUrl('status')) ?>" class="mt-3">
                <?= Csrf::field() ?>
                <input type="hidden" name="section" value="status">
                <input type="hidden" name="meta_action" value="disable_tracking">
                <button type="submit" class="at-btn at-btn--secondary">Disable Meta tracking</button>
            </form>
        <?php endif; ?>
    </div>
</div>
