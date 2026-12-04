<?php

declare(strict_types=1);

/**
 * Render six EN email layout previews to /tmp (not in repo).
 * php8.3 scripts/run-in-disposable-db.php scripts/render-cart-recovery-email-previews.php
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/install/sql_importer.php';

$root = dirname(__DIR__);
$pdo = Database::pdo();
foreach (['1.54.0_customer_cart_events.sql', '1.54.1_order_cart_cleanup_reservations.sql', '1.55.0_cart_recovery_phase3.sql'] as $m) {
    InstallSqlImporter::importFile($pdo, $root . '/database/migrations/' . $m);
}
CartRecoverySchema::resetCache();
CartRecoveryTemplateSeeder::ensureDefaults();

$outDir = '/tmp/veggie_tokri_cart_recovery_email_previews';
if (!is_dir($outDir)) {
    mkdir($outDir, 0755, true);
}

$custId = (int) $pdo->query('SELECT id FROM customers WHERE is_active=1 ORDER BY id LIMIT 1')->fetchColumn();
$snap = AdminCustomerCartReadService::snapshotForCustomer($custId);
if (($snap['lines'] ?? []) === []) {
    $variantId = (int) $pdo->query(
        'SELECT v.id FROM product_variants v INNER JOIN products p ON p.id=v.product_id WHERE p.status="published" LIMIT 1'
    )->fetchColumn();
    if ($variantId > 0) {
        $pdo->prepare('INSERT INTO carts (customer_id, created_at, updated_at) VALUES (?, NOW(), NOW())')->execute([$custId]);
        $cartId = (int) $pdo->lastInsertId();
        $price = (float) $pdo->query('SELECT COALESCE(NULLIF(sale_price,0), price) FROM product_variants WHERE id=' . $variantId)->fetchColumn();
        $pdo->prepare('INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price, created_at) VALUES (?,?,?,?,NOW())')
            ->execute([$cartId, $variantId, 2, $price]);
        $snap = AdminCustomerCartReadService::snapshotForCustomer($custId);
    }
}

$ctx = [
    'savings_inr' => 25.0,
    'coupon_id' => 0,
    'coupon_code' => 'SAVE50',
    'has_fresh_produce' => true,
];
$extras = [
    'customer_name' => 'Preview Customer',
    'cart_url' => SeoUrl::absolute('/cart'),
    'coupon_code' => 'SAVE50',
    'unsubscribe_url' => SeoUrl::absolute('/marketing-unsubscribe.php?token=preview'),
];

$slugs = [];
foreach (CartRecoveryTemplateRepository::activeForChannel('email', 'en') as $t) {
    $slug = (string) ($t['theme_slug'] ?? '');
    if ($slug !== '' && !in_array($slug, $slugs, true)) {
        $slugs[] = $slug;
    }
}
$written = 0;
foreach ($slugs as $slug) {
    $tpl = CartRecoveryTemplateRepository::findActiveTheme('email', $slug, 'en');
    if ($tpl === null) {
        continue;
    }
    $rendered = CartRecoveryRenderer::render('email', $tpl, $snap, $extras);
    $path = $outDir . '/' . $slug . '.html';
    file_put_contents($path, (string) ($rendered['html'] ?? ''));
    fwrite(STDOUT, "WROTE {$path}\n");
    $written++;
}
fwrite(STDOUT, "TOTAL {$written} previews in {$outDir}\n");
exit($written >= 6 ? 0 : 1);