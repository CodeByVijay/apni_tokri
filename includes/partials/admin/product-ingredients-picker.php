<?php

declare(strict_types=1);

/**
 * Unified Ingredients picker (Attributes tab) — syncs with Cost & Pricing.
 *
 * Variables:
 *   $ingredientLineup         list<int> material ids in order
 *   $ingredientMaterials      RawMaterialRepository::listAll()
 *   $ingredientLegacy         ProductIngredientSync::legacyLinkState()
 *   $ingredientMaterialIndex  map id => row
 */

$ingredientLineup = array_values(array_map('intval', (array) ($ingredientLineup ?? [])));
$ingredientMaterials = (array) ($ingredientMaterials ?? []);
$ingredientLegacy = (array) ($ingredientLegacy ?? ['show_banner' => false, 'legacy_text' => '', 'suggestions' => []]);
$ingredientMaterialIndex = (array) ($ingredientMaterialIndex ?? []);
foreach ($ingredientMaterials as $im) {
    $iid = (int) ($im['id'] ?? 0);
    if ($iid > 0) {
        $ingredientMaterialIndex[$iid] = $im;
    }
}
?>
<input type="hidden" name="<?= Security::escape(ProductIngredientSync::MANAGED_FLAG) ?>" value="1">
<div class="at-ingredients-managed" data-at-ingredients-managed>
    <h3 class="at-h3">Ingredients</h3>
    <p class="text-sm at-muted">Choose raw materials for this product. The same list appears under Cost &amp; pricing — add quantities there when you are ready.</p>
    <?php if (!empty($ingredientLegacy['show_banner'])): ?>
        <div class="at-alert at-alert--warning text-sm" data-at-ingredients-legacy-banner>
            <p><strong><?= !empty($ingredientLegacy['partial_mismatch'])
                ? 'Legacy ingredient text lists more items than are linked in costing.'
                : 'Existing ingredient text is not linked yet.' ?></strong> <?= Security::escape((string) $ingredientLegacy['legacy_text']) ?></p>
            <?php if (!empty($ingredientLegacy['suggestions'])): ?>
                <ul class="mt-2 list-disc pl-5">
                    <?php foreach ((array) $ingredientLegacy['suggestions'] as $sug): ?>
                        <li>
                            <?= Security::escape((string) ($sug['name'] ?? '')) ?>
                            <?php if (!empty($sug['material_id'])): ?>
                                — matches <strong><?= Security::escape((string) ($sug['material_label'] ?? '')) ?></strong> (<?= Security::escape((string) ($sug['match'] ?? '')) ?>)
                            <?php else: ?>
                                — <span class="at-muted">no raw material match</span>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <p class="mt-2">Confirm to link structured ingredients. Quantities are never guessed; customer text updates after you save.</p>
                <label class="flex items-center gap-2 mt-2">
                    <input type="checkbox" name="<?= Security::escape(ProductIngredientSync::LEGACY_CONFIRM) ?>" value="1" class="at-focusable" data-at-ingredients-legacy-confirm>
                    <span>I confirm linking these ingredients from the list above</span>
                </label>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <div class="at-ingredients-picker" data-at-ingredients-picker>
        <div class="at-ingredients-picker__chips" data-at-ingredients-chips aria-live="polite">
        <?php foreach ($ingredientLineup as $chipMid):
            $chipMid = (int) $chipMid;
            $chipMat = $ingredientMaterialIndex[$chipMid] ?? null;
            if ($chipMat === null) {
                continue;
            }
            $chipLabel = (string) ($chipMat['name'] ?? ('#' . $chipMid)); ?>
            <span class="at-ingredient-chip" data-at-ingredient-chip data-material-id="<?= $chipMid ?>" draggable="true">
                <input type="hidden" name="<?= Security::escape(ProductIngredientSync::LINEUP_POST) ?>[]" value="<?= $chipMid ?>">
                <span class="at-ingredient-chip__moves" aria-hidden="true">
                    <button type="button" class="at-ingredient-chip__move at-focusable" data-at-ingredient-chip-up aria-label="Move <?= Security::escape($chipLabel) ?> earlier">↑</button>
                    <button type="button" class="at-ingredient-chip__move at-focusable" data-at-ingredient-chip-down aria-label="Move <?= Security::escape($chipLabel) ?> later">↓</button>
                </span>
                <span class="at-ingredient-chip__label"><?= Security::escape($chipLabel) ?></span>
                <button type="button" class="at-ingredient-chip__remove at-focusable" data-at-ingredient-chip-remove aria-label="Remove <?= Security::escape($chipLabel) ?>">×</button>
            </span>
        <?php endforeach; ?>
        </div>
        <div class="at-ingredients-picker__add mt-2">
            <label class="sr-only" for="at-ingredients-add-select">Add ingredient</label>
            <select id="at-ingredients-add-select" class="at-select at-focusable" data-at-ingredients-add-select data-at-searchable-material data-at-ss-empty="1" aria-label="Search and add ingredient">
                <option value="">Add ingredient…</option>
                <?php foreach ($ingredientMaterials as $m):
                    $mmid = (int) ($m['id'] ?? 0);
                    if ($mmid <= 0) {
                        continue;
                    }
                    $ml = (string) ($m['name'] ?? '');
                    if ((int) ($m['is_active'] ?? 0) !== 1) {
                        $ml .= ' (inactive)';
                    } ?>
                    <option value="<?= $mmid ?>" data-label="<?= Security::escape($ml) ?>" data-code="<?= Security::escape((string) ($m['code'] ?? '')) ?>"><?= Security::escape($ml) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <p class="text-xs at-muted mt-2">Drag chips or use ↑↓ to reorder. Order is shared with the costing recipe table.</p>
    </div>
</div>