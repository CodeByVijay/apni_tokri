<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$token = trim((string) ($_GET['token'] ?? ''));
$channel = trim((string) ($_GET['channel'] ?? 'email'));
$result = CustomerMarketingPreferences::processUnsubscribeToken($token, $channel);
$pageTitle = 'Email preferences';
require APNI_TOKRI_ROOT . '/includes/layout/head-public.php';
?>
<main class="max-w-lg mx-auto px-4 py-12">
    <h1 class="text-2xl font-bold mb-4">Marketing preferences</h1>
    <?php if (!empty($result['ok'])): ?>
        <p>You have been unsubscribed from <?= Security::escape($channel === 'whatsapp' ? 'WhatsApp' : 'email') ?> cart recovery messages.</p>
        <p class="text-sm at-muted mt-4">Order and payment emails are not affected. You can update preferences anytime after signing in to your account.</p>
    <?php else: ?>
        <p class="text-red-700"><?= Security::escape((string) ($result['message'] ?? 'This link is invalid.')) ?></p>
    <?php endif; ?>
</main>
<?php require APNI_TOKRI_ROOT . '/includes/layout/footer-public.php'; ?>