<?php

declare(strict_types=1);

/**
 * Product slug rename ↔ SEO redirect acceptance (disposable DB).
 * CLI: php scripts/run-in-disposable-db.php scripts/test-product-slug-redirect-acceptance.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();

$pass = 0;
$fail = 0;
function psrOk(bool $c, string $l): void
{
    global $pass, $fail;
    echo ($c ? 'PASS' : 'FAIL') . ': ' . $l . PHP_EOL;
    $c ? $pass++ : $fail++;
}

$tok = bin2hex(random_bytes(3));
$cat = CategoryRepository::save(null, ['name' => 'Slug UAT ' . $tok, 'slug' => 'slug-uat-' . $tok, 'is_active' => 1]);
$catId = (int) ($cat['id'] ?? 0);

$slugA = 'slug-a-' . $tok;
$slugB = 'slug-b-' . $tok;
$slugC = 'slug-c-' . $tok;

$prod = ProductRepository::saveGeneral(null, [
    'name' => 'Slug Product ' . $tok,
    'slug' => $slugA,
    'sku' => 'VT-SLU-' . $tok,
    'category_id' => $catId,
    'status' => 'published',
    'product_type' => ProductTypeRepository::defaultCode(),
]);
$pid = (int) ($prod['id'] ?? 0);
psrOk($pid > 0, 'Fixture published product');

$pathA = SeoRedirectPath::productPage($slugA);
$pathB = SeoRedirectPath::productPage($slugB);
$pathC = SeoRedirectPath::productPage($slugC);

$saveSlug = static function (int $id, string $slug) use ($catId, $tok): array {
    $row = ProductRepository::find($id);
    if ($row === null) {
        return ['ok' => false];
    }

    return ProductRepository::saveGeneral($id, [
        'name' => (string) ($row['name'] ?? 'Slug Product ' . $tok),
        'slug' => $slug,
        'slug_manual' => true,
        'sku' => (string) ($row['sku'] ?? ''),
        'category_id' => $catId,
        'status' => 'published',
        'product_type' => (string) ($row['product_type'] ?? ProductTypeRepository::defaultCode()),
    ]);
};

$r1 = $saveSlug($pid, $slugB);
psrOk(!empty($r1['ok']), 'Rename A → B');

$afterB = SeoRedirectRepository::findByFromPath($pathA);
psrOk($afterB !== null && (string) ($afterB['to_path'] ?? '') === $pathB, 'Redirect A → B exists');

$r2 = $saveSlug($pid, $slugA);
psrOk(!empty($r2['ok']), 'Rename B → A (slug reuse)');

$liveSlug = (string) Database::pdo()->query('SELECT slug FROM products WHERE id = ' . $pid)->fetchColumn();
psrOk($liveSlug === $slugA, 'Live slug is A again');

$fromA = SeoRedirectRepository::findByFromPath($pathA);
psrOk($fromA === null, 'No redirect from live canonical A');

$fromB = SeoRedirectRepository::findByFromPath($pathB);
psrOk($fromB !== null && (string) ($fromB['to_path'] ?? '') === $pathA, 'Historical B → A');

psrOk(SeoRedirectService::resolveFinalDestination($pathB) === $pathA, 'Resolve B lands on A');
psrOk(SeoRedirectService::resolveFinalDestination($pathA) === null, 'Canonical A not redirected');

$r3 = $saveSlug($pid, $slugB);
$r4 = $saveSlug($pid, $slugC);
$r5 = $saveSlug($pid, $slugA);
psrOk(!empty($r3['ok']) && !empty($r4['ok']) && !empty($r5['ok']), 'Chain A → B → C → A');

psrOk(
    SeoRedirectService::resolveFinalDestination($pathC) === $pathA
        && SeoRedirectService::resolveFinalDestination($pathB) === $pathA,
    'Historical B and C resolve to canonical A'
);

$loopManual = SeoRedirectService::registerPermanent($pathB, $pathC);
psrOk(empty($loopManual['ok']) || SeoRedirectService::wouldCreateLoop($pathB, $pathC) === false, 'Manual registerPermanent still uses strict loop guard');

echo PHP_EOL . 'Summary: ' . $pass . ' passed, ' . $fail . ' failed' . PHP_EOL;
exit($fail > 0 ? 1 : 0);