<?php

declare(strict_types=1);

/**
 * Storefront ingredient text — local fixtures only (HTTP).
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$fail = 0;
$ok = static function (bool $c, string $l) use (&$fail): void {
    echo ($c ? 'OK' : 'FAIL') . ': ' . $l . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
};

$base = rtrim((string) (getenv('APNI_TOKRI_VERIFY_BASE_URL') ?: 'http://127.0.0.1/veggie_tokri'), '/');
$fixtureFile = dirname(__DIR__) . '/docs/pricing-acceptance/local-fixture-ids.json';
if (!is_readable($fixtureFile)) {
    echo "SKIP: run scripts/seed-local-acceptance-fixtures.php first\n";
    exit(2);
}
$data = json_decode((string) file_get_contents($fixtureFile), true) ?: [];
$pidTom = (int) ($data['chopped_tomato']['product_id'] ?? 0);
$slugTom = (string) ($data['chopped_tomato']['slug'] ?? '');
$pidKit = (int) ($data['bhindi_kit']['product_id'] ?? 0);
$slugKit = (string) ($data['bhindi_kit']['slug'] ?? '');

$pdo = Database::pdo();
$restore = [];

function publish_temp(PDO $pdo, int $id): ?string
{
    $prev = (string) ($pdo->query('SELECT status FROM products WHERE id = ' . $id)->fetchColumn() ?: '');
    if ($prev !== 'published') {
        $pdo->prepare("UPDATE products SET status = 'published' WHERE id = ?")->execute([$id]);
        CatalogueGateway::reset();

        return $prev;
    }

    return null;
}

$get = static function (string $url): string {
    return (string) file_get_contents($url);
};

if ($pidTom > 0 && $slugTom !== '') {
    $r = publish_temp($pdo, $pidTom);
    if ($r !== null) {
        $restore[$pidTom] = $r;
    }
    $html = $get($base . '/product/' . rawurlencode($slugTom));
    $text = ProductIngredientSync::customerTextForVariant(ProductCosting::ingredientsForAdmin($pidTom), ProductIngredientSync::lineupMaterialIds(ProductCosting::ingredientsForAdmin($pidTom)), 0);
    $ok($text !== '' && str_contains($html, Security::escape($text)), 'single-ingredient PDP shows ingredient text');
    $ok(!str_contains($html, 'purchase rate') && !str_contains($html, 'wastage'), 'PDP does not expose costing internals');
    $vars = ProductRepository::variants($pidTom);
    foreach ($vars as $v) {
        $vid = (int) ($v['id'] ?? 0);
        if ($vid <= 0) {
            continue;
        }
        $vtext = ProductIngredientSync::customerTextByVariant($pidTom)[$vid] ?? $text;
        $ok(strpos($html, Security::escape($vtext)) !== false || strpos($html, Security::escape($text)) !== false, 'PDP includes pack ingredient text');
        break;
    }
}

if ($pidKit > 0 && $slugKit !== '') {
    $r = publish_temp($pdo, $pidKit);
    if ($r !== null) {
        $restore[$pidKit] = $r;
    }
    $html = $get($base . '/product/' . rawurlencode($slugKit));
    $legacy = '';
    foreach (ProductRepository::attributes($pidKit) as $a) {
        if (ProductIngredientSync::isIngredientsKey((string) $a['attr_key'])) {
            $legacy = (string) $a['attr_value'];
        }
    }
    $ok(str_contains($html, Security::escape(explode(',', $legacy)[0] ?? '')), 'combo PDP still shows legacy ingredient attribute text');
}

foreach ($restore as $id => $status) {
    $pdo->prepare('UPDATE products SET status = ? WHERE id = ?')->execute([$status, $id]);
}
CatalogueGateway::reset();

echo PHP_EOL . ($fail === 0 ? 'STOREFRONT INGREDIENT OK' : "{$fail} FAILED") . PHP_EOL;
exit($fail === 0 ? 0 : 1);