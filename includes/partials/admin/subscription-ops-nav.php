<?php

declare(strict_types=1);

$opsBase = url_base() . '/admin/subscriptions';
$opsLinks = [
    'operations.php' => 'Today',
    'daily.php' => 'Daily board',
    'subscribers.php' => 'Customers',
    'renewals.php' => 'Renewals',
    'menu-planner.php' => 'Menu planner',
    'planned-quantities.php' => 'Preparation',
    'deliveries.php' => 'Packing queue',
    'stalled-substitutions.php' => 'Substitutions',
    'allowance-payments.php' => 'Additional payments',
    'cancellation-requests.php' => 'Cancellations',
    'finance.php' => 'Cash and profit',
    'profitability.php' => 'Plan margins',
    'cron-health.php' => 'Background jobs',
    'index.php' => 'Plans',
];
?>
<nav class="flex flex-wrap gap-2 mb-4 text-sm" aria-label="Subscription operations">
    <?php foreach ($opsLinks as $file => $label): ?>
        <a class="at-btn at-btn--secondary at-btn--sm at-focusable" href="<?= Security::escape($opsBase . '/' . $file) ?>"><?= Security::escape($label) ?></a>
    <?php endforeach; ?>
</nav>
