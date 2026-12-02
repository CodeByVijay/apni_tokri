<?php

declare(strict_types=1);

/**
 * HTTP acceptance: calculate → accept → publish → save product → verify prices unchanged.
 *
 * php8.3 scripts/verify-price-publication-browser-flow.php
 * APNI_TOKRI_VERIFY_BASE_URL=http://127.0.0.1/veggie_tokri
 * APNI_TOKRI_VERIFY_ADMIN_EMAIL=...
 * APNI_TOKRI_VERIFY_ADMIN_PASS=...
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$fail = 0;
function vpf(bool $c, string $l): void
{
    global $fail;
    echo ($c ? 'OK' : 'FAIL') . ': ' . $l . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
}

$base = rtrim((string) (getenv('APNI_TOKRI_VERIFY_BASE_URL') ?: 'http://127.0.0.1/veggie_tokri'), '/');
$email = trim((string) (getenv('APNI_TOKRI_VERIFY_ADMIN_EMAIL') ?: ''));
$pass = (string) (getenv('APNI_TOKRI_VERIFY_ADMIN_PASS') ?: '');
$productId = (int) (getenv('APNI_TOKRI_VERIFY_PRODUCT_ID') ?: 7);

if ($email === '' || $pass === '') {
    echo "Set APNI_TOKRI_VERIFY_ADMIN_EMAIL and APNI_TOKRI_VERIFY_ADMIN_PASS\n";
    exit(2);
}

$cookie = tempnam(sys_get_temp_dir(), 'atpub');
$csrfField = Csrf::fieldName();

$get = static function (string $url) use ($cookie): string {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $cookie, CURLOPT_COOKIEFILE => $cookie, CURLOPT_FOLLOWLOCATION => true]);
    $body = (string) curl_exec($ch);
    curl_close($ch);

    return $body;
};

$post = static function (string $url, array $fields) use ($cookie): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($fields),
        CURLOPT_COOKIEJAR => $cookie,
        CURLOPT_COOKIEFILE => $cookie,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADER => true,
    ]);
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return ['code' => $code, 'body' => $raw];
};

$loginHtml = $get($base . '/admin/login.php');
preg_match('/name="' . preg_quote($csrfField, '/') . '"[^>]*value="([^"]+)"/', $loginHtml, $m);
vpf(($m[1] ?? '') !== '', 'login CSRF');
$post($base . '/admin/login.php', [$csrfField => $m[1] ?? '', 'email' => $email, 'password' => $pass]);

Install::ensureConnection();
$pdo = Database::pdo();
$variantsBefore = $pdo->query('SELECT id, price, sale_price FROM product_variants WHERE product_id = ' . $productId . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);

$editUrl = $base . '/admin/products/edit.php?id=' . $productId . '#pricing';
$editHtml = $get($editUrl);
preg_match('/name="' . preg_quote($csrfField, '/') . '"[^>]*value="([^"]+)"/', $editHtml, $mEdit);
$editCsrf = $mEdit[1] ?? '';
$post($base . '/admin/products/edit.php', [
    $csrfField => $editCsrf,
    'action' => 'review_calculate',
    'id' => (string) $productId,
]);
$editHtml = $get($editUrl);
preg_match('/name="' . preg_quote($csrfField, '/') . '"[^>]*value="([^"]+)"/', $editHtml, $mEdit);
$editCsrf = $mEdit[1] ?? '';
preg_match_all('/name="ids\[\]" value="(\d+)"/', $editHtml, $idsM);
$suggestionIds = array_map('intval', $idsM[1] ?? []);
vpf($suggestionIds !== [], 'review checkboxes found on product edit');

// Accept first pending via row form
if (preg_match('/name="action" value="review_decide_accept"[^>]*form="(at-review-row-(\d+))"/', $editHtml, $acc)
    || preg_match('/id="(at-review-row-(\d+))"/', $editHtml, $acc)) {
    $sid = (int) ($acc[2] ?? 0);
    if ($sid > 0) {
        $rowHtml = $get($editUrl);
        preg_match_all('/name="' . preg_quote($csrfField, '/') . '"[^>]*value="([^"]+)"/', $rowHtml, $allCsrf);
        $post($base . '/admin/products/edit.php', [
            $csrfField => $allCsrf[1][0] ?? $editCsrf,
            'action' => 'review_decide_accept',
            'id' => (string) $productId,
            'suggestion_id' => (string) $sid,
        ]);
    }
}

$editHtml = $get($editUrl);
preg_match('/name="' . preg_quote($csrfField, '/') . '"[^>]*value="([^"]+)"/', $editHtml, $mBulk);
$bulkCsrf = $mBulk[1] ?? $editCsrf;
$pubIds = [];
if (preg_match_all('/data-publishable="1"[^>]*name="ids\[\]" value="(\d+)"/', $editHtml, $pubM)
    || preg_match_all('/name="ids\[\]" value="(\d+)"[^>]*data-publishable="1"/', $editHtml, $pubM)) {
    $pubIds = array_map('intval', $pubM[1]);
}
if ($pubIds === [] && $suggestionIds !== []) {
    $pubIds = [$suggestionIds[0]];
}
vpf($pubIds !== [], 'publishable suggestion id resolved');
$resPub = $post($base . '/admin/products/edit.php', [
    $csrfField => $bulkCsrf,
    'action' => 'review_publish',
    'id' => (string) $productId,
    'ids' => $pubIds,
]);
vpf(in_array($resPub['code'], [302, 303], true), 'publish returns redirect');

$variantsAfterPub = $pdo->query('SELECT id, price, sale_price FROM product_variants WHERE product_id = ' . $productId . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$changed = false;
foreach ($variantsAfterPub as $row) {
    foreach ($variantsBefore as $b) {
        if ((int) $b['id'] === (int) $row['id']
            && ((float) $b['price'] !== (float) $row['price'] || (string) $b['sale_price'] !== (string) $row['sale_price'])) {
            $changed = true;
        }
    }
}
vpf($changed, 'at least one variant price changed after publish');

$editHtml = $get($base . '/admin/products/edit.php?id=' . $productId);
preg_match('/name="' . preg_quote($csrfField, '/') . '"[^>]*value="([^"]+)"/', $editHtml, $mSave);
preg_match_all('/name="variant_id\[\]" value="(\d+)"/', $editHtml, $vIds);
preg_match_all('/name="variant_price\[\]"[^>]*value="([^"]*)"/', $editHtml, $vPrices);
preg_match_all('/name="variant_sale\[\]"[^>]*value="([^"]*)"/', $editHtml, $vSales);
preg_match_all('/name="variant_price_dirty\[\]" value="([^"]*)"/', $editHtml, $vPd);
preg_match_all('/name="variant_sale_dirty\[\]" value="([^"]*)"/', $editHtml, $vSd);
$postFields = [
    $csrfField => $mSave[1] ?? $bulkCsrf,
    'action' => 'save',
    'id' => (string) $productId,
    'name' => 'Chopped Tomato',
    'pricing_present' => '1',
];
$names = $pdo->query('SELECT name FROM product_variants WHERE product_id=' . $productId . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
foreach ($vIds[1] ?? [] as $i => $vid) {
    $postFields['variant_id'][] = $vid;
    $postFields['variant_name'][] = $names[$i] ?? 'pack';
    $postFields['variant_sku'][] = '';
    $postFields['variant_price'][] = $vPrices[1][$i] ?? '1';
    $postFields['variant_sale'][] = $vSales[1][$i] ?? '';
    $postFields['variant_price_dirty'][] = $vPd[1][$i] ?? '0';
    $postFields['variant_sale_dirty'][] = $vSd[1][$i] ?? '0';
    $postFields['variant_stock'][] = '10';
    $postFields['variant_low'][] = '5';
    $postFields['variant_min'][] = '1';
    $postFields['variant_max'][] = '20';
}
$post($base . '/admin/products/edit.php', $postFields);
$variantsAfterSave = $pdo->query('SELECT id, price, sale_price FROM product_variants WHERE product_id = ' . $productId . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
vpf($variantsAfterSave === $variantsAfterPub, 'Save product without dirty flags preserves published prices');

$evidenceDir = dirname(__DIR__) . '/docs/pricing-acceptance/price-publication-regression';
if (!is_dir($evidenceDir)) {
    mkdir($evidenceDir, 0755, true);
}
file_put_contents($evidenceDir . '/http-acceptance-snapshot.json', json_encode([
    'product_id' => $productId,
    'before' => $variantsBefore,
    'after_publish' => $variantsAfterPub,
    'after_save_product' => $variantsAfterSave,
], JSON_PRETTY_PRINT));

echo PHP_EOL . ($fail === 0 ? 'HTTP ACCEPTANCE PASSED' : "$fail FAILED") . PHP_EOL;
unlink($cookie);
exit($fail === 0 ? 0 : 1);