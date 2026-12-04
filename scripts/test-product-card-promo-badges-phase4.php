<?php

declare(strict_types=1);

/**
 * Phase 4 product card promo badge rules (no HTTP).
 *
 * CLI: php8.3 scripts/test-product-card-promo-badges-phase4.php
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$fail = 0;
$ok = static function (bool $pass, string $msg) use (&$fail): void {
    echo ($pass ? 'OK' : 'FAIL') . "  {$msg}\n";
    if (!$pass) {
        $fail++;
    }
};

$product = [
    'flags' => ['new', 'bestseller'],
    'category_slug' => 'ready-to-cook-combos',
    'variants' => [],
];

$p = catalogue_product_card_promo_badges(true, 15, $product, null);
$ok(($p['dominant']['type'] ?? '') === 'sale', 'priority: sale over new/bestseller/combo');

$p2 = catalogue_product_card_promo_badges(true, 0, $product, [
    'limited_time' => true,
    'show_headline_on_image' => false,
    'headline' => 'Extra 10% OFF',
]);
$ok(($p2['dominant']['type'] ?? '') === 'limited', 'priority: limited when no sale');
$types = array_column($p2['secondaries'], 'type');
$ok(in_array('new', $types, true), 'secondary: new preserved with limited dominant');

$p3 = catalogue_product_card_promo_badges(false, 20, $product, null);
$ok($p3['dominant'] === null && $p3['secondaries'] === [], 'sold out: no left-stack promos');

$open = catalogue_product_card_promo_badges(true, 0, ['flags' => [], 'category_slug' => 'fresh'], [
    'limited_time' => false,
    'show_headline_on_image' => true,
    'headline' => 'Extra 5% OFF',
]);
$ok(($open['dominant']['type'] ?? '') === 'extra', 'unconditional extra on image when no sale/limited');

$comboOnly = catalogue_product_card_promo_badges(true, 0, [
    'flags' => [],
    'category_slug' => 'ready-to-cook-combos',
], null);
$ok(($comboOnly['dominant']['type'] ?? '') === 'combo', 'combo from RTC category slug');

$ok(!catalogue_product_is_combo_deal(['category_slug' => 'fresh']), 'combo: fresh category not combo');

$conditionalBadge = [
    'headline' => 'Extra 10% OFF',
    'limited_time' => false,
    'show_headline_on_image' => false,
    'qualifier' => 'Min cart ₹500',
    'conditional' => true,
];
$bodyOnly = catalogue_product_card_promo_badges(true, 0, ['flags' => [], 'category_slug' => 'fresh'], $conditionalBadge);
$ok(($bodyOnly['dominant']['type'] ?? '') !== 'extra', 'conditional: extra headline kept off image stack');

echo $fail === 0 ? "\nAll Phase 4 promo badge unit tests passed.\n" : "\n{$fail} failed.\n";
exit($fail > 0 ? 1 : 0);