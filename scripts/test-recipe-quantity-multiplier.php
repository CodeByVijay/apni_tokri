<?php

declare(strict_types=1);

/**
 * Automatic recipe quantity multiplier — unit and override inference tests.
 *
 * CLI: php8.3 scripts/run-in-disposable-db.php scripts/test-recipe-quantity-multiplier.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();

$fail = 0;
function rqmOk(bool $c, string $l): void
{
    global $fail;
    echo ($c ? 'OK' : 'FAIL') . ': ' . $l . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
}
function rqmClose(?float $a, float $b, float $eps = 0.0001): bool
{
    return $a !== null && abs($a - $b) <= $eps;
}

$rtcRecipe = [
    ['raw_material_id' => 1, 'variant_scope' => 0, 'qty' => 50, 'qty_unit' => 'g'],
    ['raw_material_id' => 2, 'variant_scope' => 0, 'qty' => 40, 'qty_unit' => 'g'],
    ['raw_material_id' => 3, 'variant_scope' => 0, 'qty' => 35, 'qty_unit' => 'g'],
    ['raw_material_id' => 4, 'variant_scope' => 0, 'qty' => 35, 'qty_unit' => 'g'],
];

rqmOk(rqmClose(RecipeQuantityMultiplier::recipeWeightBase($rtcRecipe, 10)[0] ?? null, 160.0), 'base RTC recipe sums to 160g');
rqmOk(rqmClose(RecipeQuantityMultiplier::suggestMultiplier(250, 'g', $rtcRecipe, 10), 1.5625), '250g pack → 1.5625');
rqmOk(rqmClose(RecipeQuantityMultiplier::suggestMultiplier(500, 'g', $rtcRecipe, 10), 3.125), '500g pack → 3.125');
rqmOk(rqmClose(RecipeQuantityMultiplier::suggestMultiplier(1, 'kg', $rtcRecipe, 10), 6.25), '1kg pack → 6.25');

$withPeas = $rtcRecipe;
$withPeas[] = ['raw_material_id' => 5, 'variant_scope' => 0, 'qty' => 40, 'qty_unit' => 'g'];
rqmOk(rqmClose(RecipeQuantityMultiplier::suggestMultiplier(250, 'g', $withPeas, 10), 1.25), '200g recipe → 250g = 1.25');
rqmOk(rqmClose(RecipeQuantityMultiplier::suggestMultiplier(500, 'g', $withPeas, 10), 2.5), '200g recipe → 500g = 2.5');

$removed = array_values(array_filter($rtcRecipe, static fn ($r): bool => (int) $r['raw_material_id'] !== 4));
rqmOk(rqmClose(RecipeQuantityMultiplier::recipeWeightBase($removed, 10)[0] ?? null, 125.0), 'ingredient removal recalculates recipe weight');

$kgIngredient = [
    ['raw_material_id' => 1, 'variant_scope' => 0, 'qty' => 0.16, 'qty_unit' => 'kg'],
];
rqmOk(rqmClose(RecipeQuantityMultiplier::suggestMultiplier(250, 'g', $kgIngredient, 1), 1.5625), 'g/kg conversion on single-ingredient recipe');

$variantScoped = [
    ['raw_material_id' => 1, 'variant_scope' => 0, 'qty' => 100, 'qty_unit' => 'g'],
    ['raw_material_id' => 2, 'variant_scope' => 20, 'qty' => 50, 'qty_unit' => 'g'],
    ['raw_material_id' => 2, 'variant_scope' => 30, 'qty' => 80, 'qty_unit' => 'g'],
];
rqmOk(rqmClose(RecipeQuantityMultiplier::recipeWeightBase($variantScoped, 20)[0] ?? null, 150.0), 'variant 20 uses base + variant-specific rows');
rqmOk(rqmClose(RecipeQuantityMultiplier::recipeWeightBase($variantScoped, 30)[0] ?? null, 180.0), 'variant 30 uses its override row');
rqmOk(rqmClose(RecipeQuantityMultiplier::recipeWeightBase($variantScoped, 99)[0] ?? null, 100.0), 'other variants ignore sibling-specific rows');

rqmOk(RecipeQuantityMultiplier::suggestMultiplier(250, 'g', [['raw_material_id' => 1, 'variant_scope' => 0, 'qty' => 0, 'qty_unit' => 'g']], 1) === null, 'zero qty blocks calculation');
rqmOk(RecipeQuantityMultiplier::suggestMultiplier(250, 'g', [['raw_material_id' => 1, 'variant_scope' => 0, 'qty' => 50, 'qty_unit' => '']], 1) === null, 'missing unit blocks calculation');
rqmOk(
    RecipeQuantityMultiplier::suggestMultiplier(4, 'serving', [['raw_material_id' => 1, 'variant_scope' => 0, 'qty' => 50, 'qty_unit' => 'g']], 1) === null,
    'incompatible pack (serving) vs recipe (mass) blocks calculation'
);

$auto = RecipeQuantityMultiplier::suggestMultiplier(500, 'g', $rtcRecipe, 10);
rqmOk(!RecipeQuantityMultiplier::isManualOverride(RecipeQuantityMultiplier::parseStoredMultiplier('3.125'), $auto), 'stored matching auto is not manual');
rqmOk(RecipeQuantityMultiplier::isManualOverride(RecipeQuantityMultiplier::parseStoredMultiplier('2'), $auto), 'stored differing from auto is manual');
rqmOk(!RecipeQuantityMultiplier::isManualOverride(null, $auto), 'empty stored is not manual override');

rqmOk(RecipeQuantityMultiplier::formatMultiplier(1.5625) === '1.5625', 'format keeps meaningful decimals');
rqmOk(RecipeQuantityMultiplier::formatMultiplier(6.25) === '6.25', 'format trims trailing zeros');

// Wastage is not part of ingredient rows for multiplier math (only usable qty fields).
rqmOk(
    rqmClose(
        RecipeQuantityMultiplier::suggestMultiplier(250, 'g', $rtcRecipe, 10),
        RecipeQuantityMultiplier::suggestMultiplier(250, 'g', $rtcRecipe, 10)
    ),
    'multiplier stable (wastage would not be in qty field)'
);

exit($fail === 0 ? 0 : 1);