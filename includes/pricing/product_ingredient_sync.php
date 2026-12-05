<?php

declare(strict_types=1);

/**
 * Unified product ingredients — Attributes lineup ↔ costing rows ↔ storefront text.
 */
final class ProductIngredientSync
{
    public const MANAGED_FLAG = 'ingredients_managed';
    public const LINEUP_POST = 'ing_lineup';
    public const LEGACY_CONFIRM = 'ingredients_legacy_confirm';

    public static function isIngredientsKey(string $key): bool
    {
        $k = strtolower(trim($key));

        return $k === 'ingredients' || str_contains($k, 'ingredient');
    }

    /**
     * Ordered distinct material ids for the Attributes chip list.
     *
     * @param array<int, array<string, mixed>> $rows ProductCosting::ingredientsForAdmin()
     * @return list<int>
     */
    public static function lineupMaterialIds(array $rows): array
    {
        $base = [];
        $fallback = [];
        foreach ($rows as $row) {
            $mid = (int) ($row['raw_material_id'] ?? 0);
            if ($mid <= 0) {
                continue;
            }
            $scope = (int) ($row['variant_scope'] ?? $row['variant_id'] ?? 0);
            $order = (int) ($row['sort_order'] ?? 0);
            if ($scope === 0) {
                if (!isset($base[$mid]) || $order < $base[$mid]) {
                    $base[$mid] = $order;
                }
            } elseif (!isset($fallback[$mid])) {
                $fallback[$mid] = $order;
            }
        }
        if ($base !== []) {
            asort($base, SORT_NUMERIC);

            return array_map('intval', array_keys($base));
        }
        if ($fallback !== []) {
            asort($fallback, SORT_NUMERIC);

            return array_map('intval', array_keys($fallback));
        }

        return [];
    }

    /**
     * Merge POST table rows with lineup placeholders; preserve variant-specific rows.
     *
     * @param array<string, mixed> $post
     * @param list<int> $allowedVariantIds
     * @return array<int, array<string, mixed>>
     */
    public static function mergeIngredientRowsFromPost(array $post, array $allowedVariantIds): array
    {
        if (!empty($post[self::LEGACY_CONFIRM])) {
            $names = ProductCosting::attributeIngredientNames(
                array_map(static fn (array $a): array => ['attr_key' => $a['label'] ?? '', 'attr_value' => $a['value'] ?? ''], ProductAdminForm::attributesFromPost($post))
            );
            if ($names !== [] && Install::isSchemaReady()) {
                $materials = RawMaterialRepository::listAll();
                foreach (ProductCosting::suggestMaterialsForNames($names, $materials) as $sug) {
                    $mid = (int) ($sug['material_id'] ?? 0);
                    if ($mid > 0) {
                        if (!is_array($post[self::LINEUP_POST] ?? null)) {
                            $post[self::LINEUP_POST] = [];
                        }
                        if (!in_array((string) $mid, array_map('strval', (array) $post[self::LINEUP_POST]), true)) {
                            $post[self::LINEUP_POST][] = (string) $mid;
                        }
                    }
                }
            }
        }
        $tableRows = ProductCosting::ingredientsFromPost($post);
        $lineup = self::postIntList($post[self::LINEUP_POST] ?? []);
        $byKey = [];
        foreach ($tableRows as $row) {
            $mid = (int) ($row['raw_material_id'] ?? 0);
            if ($mid <= 0) {
                continue;
            }
            $vid = (int) ($row['variant_id'] ?? 0);
            $byKey[$mid . '|' . $vid] = $row;
        }
        foreach ($lineup as $mid) {
            $key = $mid . '|0';
            if (!isset($byKey[$key])) {
                $byKey[$key] = [
                    'raw_material_id' => $mid,
                    'qty' => '',
                    'qty_unit' => '',
                    'wastage_pct' => '',
                    'variant_id' => 0,
                ];
            }
        }
        if ($lineup !== []) {
            $ordered = [];
            $seen = [];
            foreach ($lineup as $mid) {
                $key = $mid . '|0';
                if (isset($byKey[$key]) && !isset($seen[$key])) {
                    $ordered[] = $byKey[$key];
                    $seen[$key] = true;
                }
            }
            foreach ($byKey as $key => $row) {
                if (!isset($seen[$key])) {
                    $ordered[] = $row;
                }
            }

            return $ordered;
        }

        return array_values($byKey);
    }

    /**
     * Customer-facing ingredient names for one pack variant (names only).
     *
     * @param array<int, array<string, mixed>> $rows
     * @param list<int> $lineup
     */
    public static function customerTextForVariant(array $rows, array $lineup, int $variantId): string
    {
        $byMaterial = [];
        foreach ($rows as $row) {
            $mid = (int) ($row['raw_material_id'] ?? 0);
            if ($mid <= 0) {
                continue;
            }
            $scope = (int) ($row['variant_scope'] ?? $row['variant_id'] ?? 0);
            if ($scope === $variantId) {
                $byMaterial[$mid]['variant'] = $row;
            } elseif ($scope === 0) {
                $byMaterial[$mid]['base'] = $row;
            }
        }
        if ($byMaterial === []) {
            return '';
        }
        $names = [];
        $materialOrder = $lineup !== [] ? $lineup : array_keys($byMaterial);
        foreach ($materialOrder as $mid) {
            $mid = (int) $mid;
            $group = $byMaterial[$mid] ?? null;
            if ($group === null) {
                continue;
            }
            $active = $group['variant'] ?? $group['base'] ?? null;
            if ($active === null) {
                continue;
            }
            $label = trim((string) ($active['material_name'] ?? ''));
            if ($label !== '') {
                $names[] = $label;
            }
        }
        foreach ($byMaterial as $mid => $group) {
            if (in_array((int) $mid, $materialOrder, true)) {
                continue;
            }
            if (!isset($group['variant'])) {
                continue;
            }
            $label = trim((string) ($group['variant']['material_name'] ?? ''));
            if ($label !== '') {
                $names[] = $label;
            }
        }

        return implode(', ', array_values(array_unique($names)));
    }

    /** @return array<int, string> variant_scope id => ingredient text */
    public static function customerTextByVariant(int $productId): array
    {
        if ($productId <= 0 || !Install::isSchemaReady()) {
            return [];
        }
        $rows = ProductCosting::ingredientsForAdmin($productId);
        if ($rows === []) {
            return [];
        }
        $lineup = self::lineupMaterialIds($rows);
        $out = [0 => self::customerTextForVariant($rows, $lineup, 0)];
        foreach (ProductRepository::variants($productId) as $v) {
            $vid = (int) ($v['id'] ?? 0);
            if ($vid > 0) {
                $text = self::customerTextForVariant($rows, $lineup, $vid);
                if ($text !== '') {
                    $out[$vid] = $text;
                }
            }
        }

        return $out;
    }

    /**
     * @param list<array{label: string, value: string}> $attrs
     * @param array<string, mixed> $post
     * @return list<array{label: string, value: string}>
     */
    public static function applyAttributesOnSave(int $productId, array $attrs, array $post): array
    {
        if (empty($post[self::MANAGED_FLAG])) {
            return $attrs;
        }
        $filtered = [];
        $legacyValue = '';
        foreach ($attrs as $a) {
            $label = trim((string) ($a['label'] ?? ''));
            if (self::isIngredientsKey($label)) {
                $legacyValue = trim((string) ($a['value'] ?? ''));
                continue;
            }
            if ($label !== '' || trim((string) ($a['value'] ?? '')) !== '') {
                $filtered[] = $a;
            }
        }
        $rows = $productId > 0 ? ProductCosting::ingredientsForAdmin($productId) : [];
        $lineup = self::lineupMaterialIds($rows);
        $generated = self::customerTextForVariant($rows, $lineup, 0);
        if ($generated === '' && $lineup === [] && $legacyValue !== '' && empty($post[self::LEGACY_CONFIRM])) {
            $filtered[] = ['label' => 'Ingredients', 'value' => $legacyValue];

            return $filtered;
        }
        if ($generated !== '') {
            $filtered[] = ['label' => 'Ingredients', 'value' => $generated];
        } elseif ($legacyValue !== '' && empty($post[self::LEGACY_CONFIRM])) {
            $filtered[] = ['label' => 'Ingredients', 'value' => $legacyValue];
        }

        return $filtered;
    }

    /** @return array{show_banner: bool, legacy_text: string, suggestions: list<array<string, mixed>>} */
    public static function legacyLinkState(int $productId, array $attributes, array $materials): array
    {
        $legacyNames = ProductCosting::attributeIngredientNames($attributes);
        $lineup = $productId > 0 ? self::lineupMaterialIds(ProductCosting::ingredientsForAdmin($productId)) : [];
        $partialMismatch = $legacyNames !== [] && $lineup !== [] && count($legacyNames) > count($lineup);
        $show = ($legacyNames !== [] && $lineup === []) || $partialMismatch;
        $suggestions = $show ? ProductCosting::suggestMaterialsForNames($legacyNames, $materials) : [];

        return [
            'show_banner' => $show,
            'legacy_text' => $show ? implode(', ', $legacyNames) : '',
            'suggestions' => $suggestions,
            'partial_mismatch' => $partialMismatch,
        ];
    }

    /**
     * Server-side costing integrity — blocks price calculation and publication when unresolved.
     *
     * @param list<array{label?: string, value?: string, attr_key?: string, attr_value?: string}> $attributes
     * @return list<string>
     */
    public static function costingIntegrityErrors(int $productId, array $attributes = []): array
    {
        if ($productId <= 0 || !Install::isSchemaReady()) {
            return [];
        }
        $errors = [];
        $norm = [];
        foreach ($attributes as $a) {
            $norm[] = [
                'label' => (string) ($a['label'] ?? $a['attr_key'] ?? ''),
                'value' => (string) ($a['value'] ?? $a['attr_value'] ?? ''),
            ];
        }
        if ($norm === []) {
            foreach (ProductRepository::attributes($productId) as $a) {
                $norm[] = [
                    'label' => (string) ($a['attr_key'] ?? ''),
                    'value' => (string) ($a['attr_value'] ?? ''),
                ];
            }
        }
        $materials = RawMaterialRepository::listAll();
        $legacy = self::legacyLinkState($productId, $norm, $materials);
        if (!empty($legacy['partial_mismatch'])) {
            $errors[] = 'Costing is incomplete: legacy Ingredients text lists more items than are linked in costing ('
                . ($legacy['legacy_text'] ?? '') . '). Link and cost every ingredient before calculating or publishing prices.';
        }

        return $errors;
    }

    /**
     * @param list<array{attr_key: string, attr_value: string}> $attributes
     * @return list<array{attr_key: string, attr_value: string}>
     */
    public static function stripIngredientsFromAttributeList(array $attributes): array
    {
        $out = [];
        foreach ($attributes as $a) {
            if (self::isIngredientsKey((string) ($a['attr_key'] ?? ''))) {
                continue;
            }
            $out[] = $a;
        }
        if ($out === []) {
            $out[] = ['attr_key' => '', 'attr_value' => ''];
        }

        return $out;
    }

    /** @return list<int> */
    public static function postIntList(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $v) {
            $n = (int) $v;
            if ($n > 0 && !in_array($n, $out, true)) {
                $out[] = $n;
            }
        }

        return $out;
    }

    /**
     * Update base-recipe lineup from Attributes tab without touching quantities on existing rows.
     *
     * @param array<string, mixed> $post
     * @return array{ok: bool, errors?: array<string, string>}
     */
    public static function syncLineupFromPost(int $productId, array $post): array
    {
        if ($productId <= 0) {
            return ['ok' => false, 'errors' => ['attributes' => 'Invalid product.']];
        }
        $desired = self::postIntList($post[self::LINEUP_POST] ?? []);
        $existingRows = ProductCosting::ingredientsForAdmin($productId);
        $byKey = [];
        foreach ($existingRows as $row) {
            $mid = (int) ($row['raw_material_id'] ?? 0);
            $vid = (int) ($row['variant_id'] ?? $row['variant_scope'] ?? 0);
            if ($mid <= 0) {
                continue;
            }
            $byKey[$mid . '|' . $vid] = $row;
        }
        $clean = [];
        foreach ($desired as $mid) {
            $key = $mid . '|0';
            $prev = $byKey[$key] ?? null;
            $clean[] = [
                'raw_material_id' => $mid,
                'variant_id' => 0,
                'qty' => $prev !== null && ($prev['qty'] ?? null) !== null && $prev['qty'] !== ''
                    ? (string) $prev['qty']
                    : '',
                'qty_unit' => $prev !== null && ($prev['qty_unit'] ?? null) !== null && $prev['qty_unit'] !== ''
                    ? (string) $prev['qty_unit']
                    : '',
                'wastage_pct' => $prev !== null && ($prev['wastage_pct'] ?? null) !== null && $prev['wastage_pct'] !== ''
                    ? (string) $prev['wastage_pct']
                    : '',
            ];
        }
        foreach ($byKey as $key => $row) {
            if (str_ends_with($key, '|0')) {
                continue;
            }
            $mid = (int) ($row['raw_material_id'] ?? 0);
            if ($mid <= 0 || in_array($mid, $desired, true)) {
                $clean[] = [
                    'raw_material_id' => $mid,
                    'variant_id' => (int) ($row['variant_id'] ?? $row['variant_scope'] ?? 0),
                    'qty' => $row['qty'] !== null && $row['qty'] !== '' ? (string) $row['qty'] : '',
                    'qty_unit' => $row['qty_unit'] !== null && $row['qty_unit'] !== '' ? (string) $row['qty_unit'] : '',
                    'wastage_pct' => $row['wastage_pct'] !== null && $row['wastage_pct'] !== '' ? (string) $row['wastage_pct'] : '',
                ];
            }
        }
        $variantIds = [];
        foreach (ProductRepository::variants($productId) as $sv) {
            $variantIds[] = (int) ($sv['id'] ?? 0);
        }

        return ProductCosting::saveIngredients($productId, $clean, $variantIds);
    }
}