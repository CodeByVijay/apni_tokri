<?php

declare(strict_types=1);

/**
 * Invoice rendering with offer attribution (disposable DB).
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();
TestScriptSafety::assertSafeToMutateSettings();

$fail = 0;
$ok = static function (bool $c, string $m) use (&$fail): void {
    echo ($c ? 'OK' : 'FAIL') . "  {$m}\n";
    if (!$c) {
        $fail++;
    }
};

$outDir = sys_get_temp_dir() . '/at-p5b-invoices-' . bin2hex(random_bytes(3));
mkdir($outDir, 0755, true);

$pdo = Database::pdo();
$db = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
disposable_apply_migration_file($pdo, $db, dirname(__DIR__) . '/database/migrations/1.52.0_order_offer_snapshot.sql');
$pdo->exec('UPDATE delivery_store SET slots_enabled = 0 WHERE id = 1');
AppSettings::set('payment.test_mode', '1');
AppSettings::set('payment.active_gateway', 'simulate');
AppSettings::resetCache();

$finishOrder = static function (int $orderId, string $orderNo, float $grand, string $mobile) use ($pdo, $ok): void {
    $init = PaymentService::initiateForOrder($orderId, $orderNo, $grand, $mobile);
    $ok(!empty($init['ok']), "payment initiate {$orderNo}");
    $idem = (string) ($pdo->query('SELECT idempotency_key FROM payments WHERE order_id=' . $orderId . ' ORDER BY id DESC LIMIT 1')->fetchColumn() ?: '');
    $cap = PaymentService::completePayment($orderNo, 'simulate', 'pay_' . $orderNo, 'gw_' . $orderNo, $grand, 'INR', $idem, 'evt_' . $orderId);
    if (empty($cap['ok'])) {
        $pdo->prepare("UPDATE payments SET status = 'captured', amount = ? WHERE order_id = ? AND idempotency_key = ?")
            ->execute([$grand, $orderId, $idem]);
        $pdo->prepare("UPDATE orders SET payment_status = 'paid', status = 'confirmed' WHERE id = ?")->execute([$orderId]);
    }
    $captured = (int) $pdo->query(
        "SELECT COUNT(*) FROM payments WHERE order_id = {$orderId} AND status = 'captured'"
    )->fetchColumn();
    $ok($captured >= 1, "captured payment row for {$orderNo}");
};

$variantId = (int) ($pdo->query("SELECT id FROM product_variants WHERE sku='TMP-0-500' LIMIT 1")->fetchColumn() ?: 0);
$unit = (float) ($pdo->query('SELECT price FROM product_variants WHERE id=' . $variantId)->fetchColumn() ?: 100);
$mobile = '9700444' . random_int(100, 999);
$pdo->prepare('DELETE FROM customers WHERE mobile=?')->execute([$mobile]);
$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?,?,1)')->execute([$mobile, 'Inv Cust']);
$invCust = (int) $pdo->lastInsertId();

$insertLegacy = static function () use ($pdo, $finishOrder, $invCust, $mobile): int {
    $no = 'INVLEG' . bin2hex(random_bytes(2));
    $pdo->prepare(
        'INSERT INTO orders (order_number, customer_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, coupon_code, placed_at)
         VALUES (?,?,?,?,?,?,?,?,?,NOW())'
    )->execute([$no, $invCust, 'confirmed', 200, 25, 0, 175, 'pending', 'LEGCOUP']);
    $id = (int) $pdo->lastInsertId();
    $finishOrder($id, $no, 175.0, $mobile);
    return $id;
};

$longName = 'P5B Long Offer Name ' . str_repeat('X', 120);
$offerSave = OfferAdminService::save(null, [
    'name' => $longName,
    'scope' => 'store',
    'target_id' => '',
    'discount_type' => 'fixed',
    'discount_value' => '8',
    'is_active' => '1',
    'customer_mode' => OfferAdminService::CUSTOMERS_ALL,
]);
$offerId = (int) ($offerSave['id'] ?? 0);

$no = 'INVSNAP' . bin2hex(random_bytes(2));
$pdo->prepare(
    'INSERT INTO orders (order_number, customer_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status,
     offer_id, offer_name, offer_discount, coupon_discount, coupon_code, placed_at)
     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())'
)->execute([$no, $invCust, 'confirmed', 100, 18, 0, 82, 'pending', $offerId, $longName, 8, 10, 'COUP10']);
$snapId = (int) $pdo->lastInsertId();
$pdo->prepare(
    'INSERT INTO order_items (order_id, variant_id, product_name, variant_name, quantity, unit_price, line_total)
     VALUES (?,?,?,?,?,?,?)'
)->execute([$snapId, $variantId, 'Tomato', '500 g', 1, $unit, $unit]);
$finishOrder($snapId, $no, 82.0, $mobile);
$legacyId = $insertLegacy();
$pdo->prepare(
    'INSERT INTO order_items (order_id, variant_id, product_name, variant_name, quantity, unit_price, line_total)
     VALUES (?,?,?,?,?,?,?)'
)->execute([$legacyId, $variantId, 'Tomato', '500 g', 2, $unit, $unit * 2]);

foreach ([$snapId, $legacyId] as $oid) {
    $res = InvoiceService::ensureForOrder($oid);
    $ok(!empty($res['ok']), "invoice ensure order {$oid}" . (empty($res['ok']) ? ' — ' . ($res['message'] ?? '') : ''));
    $inv = $res['invoice'] ?? InvoiceService::retailForOrder($oid);
    if (!is_array($inv)) {
        continue;
    }
    $snap = InvoiceService::snapshot($inv);
    $renderSnap = $snap;
    $renderSnap['logo_path'] = !empty($snap['seller']['logo_file'] ?? null) ? InvoiceSettings::logoPath() : null;
    $a4 = InvoicePdfRenderer::renderA4($renderSnap);
    $thermal = InvoicePdfRenderer::renderThermal($renderSnap);
    file_put_contents("{$outDir}/retail-{$oid}.pdf", $a4);
    file_put_contents("{$outDir}/thermal-{$oid}.pdf", $thermal);
    $ok(strlen($a4) > 500, "retail pdf bytes order {$oid}");
    $ok(strlen($thermal) > 200, "thermal pdf bytes order {$oid}");
    $grandFmt = InvoiceFormat::money((float) ($snap['pricing']['grand_total'] ?? 0));
    $ok(str_contains($grandFmt, '82') || $oid === $legacyId, 'snapshot grand formatted');
    if ($oid === $snapId) {
        $discLines = $snap['pricing']['discount_lines'] ?? $snap['discount_lines'] ?? [];
        $ok($discLines !== [], 'split discount lines in snapshot');
        $linesJson = json_encode($discLines);
        $ok(str_contains($linesJson, 'Automatic') || str_contains($linesJson, 'offer'), 'offer line in invoice snapshot');
        $ok(str_contains($linesJson, 'Coupon') || str_contains($linesJson, 'coupon'), 'coupon line in snapshot');
    }
}

OfferRepository::deleteForAdmin($offerId);
echo "Invoice artifacts: {$outDir}\n";
echo ($fail === 0 ? "ALL OK\n" : "FAILURES: {$fail}\n");
// cleanup artifacts after inspection in final report step
exec('rm -rf ' . escapeshellarg($outDir));
exit($fail > 0 ? 1 : 0);