<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    Ajax::error('Method not allowed.', 405);
}
Csrf::requireValid();
if (($_POST['event'] ?? '') === 'preferences') {
    WebsiteAnalytics::consentChanged(true);
    WebsiteAnalytics::consentedLanding((string) ($_SERVER['HTTP_REFERER'] ?? ''));
} elseif (($_POST['event'] ?? '') === 'variant_selection') {
    $product = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT);
    $variant = filter_var($_POST['variant_id'] ?? null, FILTER_VALIDATE_INT);
    if ($product > 0 && $variant > 0) {
        WebsiteAnalytics::productVariant($product, $variant);
    }
} else {
    Ajax::error('Unsupported event.', 422);
}
Ajax::success([]);
