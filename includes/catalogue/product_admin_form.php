<?php

declare(strict_types=1);

/** Parse and validate admin product edit form (variants & attributes). */
final class ProductAdminForm
{
    /**
     * @param array<string, mixed> $post
     * @return list<array<string, mixed>>
     */
    public static function variantRowsFromPost(array $post): array
    {
        $rows = [];
        $vNames = $post['variant_name'] ?? [];
        if (!is_array($vNames)) {
            return [];
        }
        $vIds = $post['variant_id'] ?? [];
        $vSkus = $post['variant_sku'] ?? [];
        $vPrices = $post['variant_price'] ?? [];
        $vSales = $post['variant_sale'] ?? [];
        $vStocks = $post['variant_stock'] ?? [];
        $vLows = $post['variant_low'] ?? [];
        $vMaxes = $post['variant_max'] ?? [];
        $vMins = $post['variant_min'] ?? [];
        $vActives = $post['variant_is_active'] ?? [];
        $vPriceDirty = $post['variant_price_dirty'] ?? [];
        $vSaleDirty = $post['variant_sale_dirty'] ?? [];
        foreach ($vNames as $i => $vname) {
            $maxRaw = is_array($vMaxes) ? ($vMaxes[$i] ?? '') : '';
            $minRaw = is_array($vMins) ? ($vMins[$i] ?? '') : '';
            $rowId = is_array($vIds) ? ($vIds[$i] ?? '') : '';
            $row = [
                'id' => $rowId,
                'name' => $vname,
                'sku' => is_array($vSkus) ? ($vSkus[$i] ?? '') : '',
                'price' => is_array($vPrices) ? ($vPrices[$i] ?? '') : '',
                'sale_price' => is_array($vSales) ? ($vSales[$i] ?? '') : '',
                'price_dirty' => is_array($vPriceDirty) && ((string) ($vPriceDirty[$i] ?? '') === '1'),
                'sale_dirty' => is_array($vSaleDirty) && ((string) ($vSaleDirty[$i] ?? '') === '1'),
                'stock_qty' => is_array($vStocks) ? ($vStocks[$i] ?? 0) : 0,
                'low_stock_threshold' => is_array($vLows) ? ($vLows[$i] ?? 5) : 5,
                'max_qty_per_order' => $maxRaw,
                'min_qty_per_order' => $minRaw,
                'sort_order' => $i,
            ];
            if (is_array($vActives) && array_key_exists($i, $vActives) && trim((string) $vActives[$i]) !== '') {
                $row['is_active'] = (int) $vActives[$i] === 1 ? 1 : 0;
            } elseif ($rowId === '' || (int) $rowId <= 0) {
                // New rows default active unless variant_is_active[] is posted (ops automation).
                $row['is_active'] = 1;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, string>
     */
    public static function validateVariantRows(array $rows): array
    {
        $errors = [];
        foreach ($rows as $i => $row) {
            $name = trim((string) ($row['name'] ?? ''));
            $sku = trim((string) ($row['sku'] ?? ''));
            $priceRaw = trim((string) ($row['price'] ?? ''));
            $saleRaw = trim((string) ($row['sale_price'] ?? ''));
            $stockRaw = trim((string) ($row['stock_qty'] ?? ''));
            $hasOther = $sku !== '' || $priceRaw !== '' || $saleRaw !== '' || ($stockRaw !== '' && $stockRaw !== '0');
            if ($name === '') {
                if ($hasOther) {
                    $errors['variants'] = 'Each variant row with SKU, price, or stock needs a variant name (row ' . ($i + 1) . ').';
                }
                continue;
            }
            if ($priceRaw === '') {
                $errors['variants'] = 'Enter a price for variant “' . $name . '”.';
                break;
            }
            if (!is_numeric($priceRaw) || (float) $priceRaw < 0) {
                $errors['variants'] = 'Variant price must be zero or greater for “' . $name . '”.';
                break;
            }
            if ($saleRaw !== '' && (!is_numeric($saleRaw) || (float) $saleRaw < 0)) {
                $errors['variants'] = 'Sale price must be zero or greater for “' . $name . '”.';
                break;
            }
            $maxRaw = trim((string) ($row['max_qty_per_order'] ?? ''));
            if ($maxRaw !== '' && $maxRaw !== '0' && (!ctype_digit($maxRaw) || (int) $maxRaw < 1)) {
                $errors['variants'] = 'Max per order must be a positive number or 0 for unlimited (“' . $name . '”).';
                break;
            }
            $minRaw = trim((string) ($row['min_qty_per_order'] ?? ''));
            $minVal = $minRaw === '' ? CartQuantityRules::DEFAULT_MIN_PER_ORDER : (int) $minRaw;
            if ($minRaw !== '' && (!ctype_digit($minRaw) || (int) $minRaw < 1)) {
                $errors['variants'] = 'Min per order must be a positive integer (“' . $name . '”).';
                break;
            }
            $maxEffective = $maxRaw === '' ? CartQuantityRules::DEFAULT_MAX_PER_ORDER : CartQuantityRules::parseAdminMaxPerOrderInput($maxRaw);
            if ($maxEffective !== null && $minVal > $maxEffective) {
                $errors['variants'] = 'Min per order cannot exceed max per order for “' . $name . '”.';
                break;
            }
            $stockVal = is_numeric($stockRaw) ? (int) $stockRaw : 0;
            if ($minVal > $stockVal) {
                $errors['variants'] = 'Minimum per order cannot exceed available stock for “' . $name . '”.';
                break;
            }
        }

        return $errors;
    }

    /**
     * Rows for ProductRepository::saveVariants (numeric price, etc.).
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public static function variantRowsForRepository(array $rows): array
    {
        $out = [];
        foreach ($rows as $i => $row) {
            $entry = [
                'id' => $row['id'] ?? '',
                'name' => $row['name'] ?? '',
                'sku' => $row['sku'] ?? '',
                'price' => $row['price'] ?? 0,
                'sale_price' => $row['sale_price'] ?? '',
                'stock_qty' => $row['stock_qty'] ?? 0,
                'low_stock_threshold' => $row['low_stock_threshold'] ?? 5,
                'max_qty_per_order' => $row['max_qty_per_order'] ?? '',
                'min_qty_per_order' => $row['min_qty_per_order'] ?? '',
                'price_dirty' => !empty($row['price_dirty']),
                'sale_dirty' => !empty($row['sale_dirty']),
                'sort_order' => $i,
            ];
            if (array_key_exists('is_active', $row)) {
                $entry['is_active'] = $row['is_active'];
            } elseif (($row['id'] ?? '') === '' || (int) ($row['id'] ?? 0) <= 0) {
                $entry['is_active'] = 1;
            }
            $out[] = $entry;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $post
     * @return list<array<string, mixed>>
     */
    public static function variantsForDisplay(array $post): array
    {
        $rows = [];
        foreach (self::variantRowsFromPost($post) as $row) {
            $sale = trim((string) ($row['sale_price'] ?? ''));
            $rows[] = [
                'id' => $row['id'] ?? '',
                'name' => (string) ($row['name'] ?? ''),
                'sku' => (string) ($row['sku'] ?? ''),
                'price' => (string) ($row['price'] ?? ''),
                'sale_price' => $sale === '' ? null : $sale,
                'stock_qty' => (int) ($row['stock_qty'] ?? 0),
                'low_stock_threshold' => (int) ($row['low_stock_threshold'] ?? 5),
                'max_qty_per_order' => $row['max_qty_per_order'] ?? CartQuantityRules::DEFAULT_MAX_PER_ORDER,
                'min_qty_per_order' => (int) ($row['min_qty_per_order'] ?? CartQuantityRules::DEFAULT_MIN_PER_ORDER),
            ];
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $post
     * @return list<array{label: string, value: string}>
     */
    public static function attributesFromPost(array $post): array
    {
        $attrs = [];
        $labels = $post['attr_label'] ?? [];
        $values = $post['attr_value'] ?? [];
        if (!is_array($labels)) {
            return [];
        }
        foreach ($labels as $i => $label) {
            $attrs[] = [
                'label' => $label,
                'value' => is_array($values) ? ($values[$i] ?? '') : '',
            ];
        }

        return $attrs;
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, string>
     */
    public static function validateAttributesFromPost(array $post): array
    {
        $errors = [];
        $ingredientsManaged = !empty($post[ProductIngredientSync::MANAGED_FLAG]);
        foreach (self::attributesFromPost($post) as $i => $a) {
            $key = trim((string) ($a['label'] ?? ''));
            $val = trim((string) ($a['value'] ?? ''));
            if ($key === '' && $val === '') {
                continue;
            }
            if ($ingredientsManaged && ProductIngredientSync::isIngredientsKey($key)) {
                continue;
            }
            if ($key === '') {
                $errors['attributes'] = 'Attribute label is required when a value is provided (row ' . ($i + 1) . ').';
                break;
            }
            if ($val === '') {
                $errors['attributes'] = 'Attribute value is required for “' . $key . '”.';
                break;
            }
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $post
     * @return list<array{attr_key: string, attr_value: string}>
     */
    public static function attributesForDisplay(array $post): array
    {
        $out = [];
        foreach (self::attributesFromPost($post) as $a) {
            $out[] = [
                'attr_key' => (string) ($a['label'] ?? ''),
                'attr_value' => (string) ($a['value'] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * Repopulate General / SEO panels after a failed save.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public static function generalDefaultsFromPost(array $post): array
    {
        return [
            'name' => trim((string) ($post['name'] ?? '')),
            'slug' => trim((string) ($post['slug'] ?? '')),
            'sku' => trim((string) ($post['sku'] ?? '')),
            'category_id' => trim((string) ($post['category_id'] ?? '')),
            'short_description' => trim((string) ($post['short_description'] ?? '')),
            'description' => trim((string) ($post['description'] ?? '')),
            'product_type' => trim((string) ($post['product_type'] ?? ProductTypeRepository::defaultCode())),
            'status' => trim((string) ($post['status'] ?? 'draft')),
            'is_featured' => !empty($post['is_featured']) ? 1 : 0,
            'is_bestseller' => !empty($post['is_bestseller']) ? 1 : 0,
            'is_new_arrival' => !empty($post['is_new_arrival']) ? 1 : 0,
            'meta_title' => trim((string) ($post['meta_title'] ?? '')),
            'meta_description' => trim((string) ($post['meta_description'] ?? '')),
            'robots_index' => !empty($post['robots_index']) ? 1 : 0,
        ];
    }

    /** @param array<string, string> $errors */
    public static function inputErrorClass(array $errors, string $key): string
    {
        return isset($errors[$key]) ? ' at-input--error' : '';
    }

    /**
     * Map flat validation keys to tabbed, admin-friendly issues for the edit screen.
     *
     * @param array<string, string> $errors
     * @return list<array{tab: string, tab_label: string, field: string, anchor: string, message: string}>
     */
    public static function validationIssues(array $errors): array
    {
        $issues = [];
        foreach ($errors as $key => $message) {
            $message = trim((string) $message);
            if ($message === '') {
                continue;
            }
            $meta = self::validationMetaForKey((string) $key);
            $issues[] = [
                'tab' => (string) ($meta['tab'] ?? 'general'),
                'tab_label' => (string) ($meta['tab_label'] ?? 'General'),
                'field' => (string) $key,
                'anchor' => (string) ($meta['anchor'] ?? '#name'),
                'message' => $message,
            ];
        }

        return $issues;
    }

    /**
     * @return array{tab: string, tab_label: string, anchor: string}
     */
    private static function validationMetaForKey(string $key): array
    {
        $map = [
            'name' => ['general', 'General', '#name'],
            'slug' => ['general', 'General', '#slug'],
            'sku' => ['general', 'General', '#sku'],
            'product_type' => ['general', 'General', '#product_type'],
            'category_id' => ['general', 'General', '#category_id'],
            'status' => ['general', 'General', '#status'],
            'variants' => ['variants', 'Variants & stock', '#at-variant-rows'],
            'attributes' => ['attributes', 'Attributes', '#at-attribute-rows'],
            'meta_title' => ['seo', 'SEO', '#meta_title'],
            'meta_description' => ['seo', 'SEO', '#meta_desc'],
            'pricing' => ['pricing', 'Cost & pricing', '[data-admin-panel="pricing"]'],
            'ingredients' => ['pricing', 'Cost & pricing', '#at-ingredient-rows'],
            'simple_material' => ['pricing', 'Cost & pricing', '[data-at-pack-weight-shortcut]'],
            'images' => ['images', 'Images', '#images'],
        ];
        if (isset($map[$key])) {
            [$tab, $label, $anchor] = $map[$key];

            return ['tab' => $tab, 'tab_label' => $label, 'anchor' => $anchor];
        }
        if (str_starts_with($key, 'ing_')) {
            $idx = substr($key, 4);
            if (ctype_digit($idx)) {
                return [
                    'tab' => 'pricing',
                    'tab_label' => 'Cost & pricing',
                    'anchor' => '[data-at-validation-ing="' . $idx . '"]',
                ];
            }
        }
        if (str_starts_with($key, 'vcost_')) {
            $vid = substr($key, 6);
            if (ctype_digit($vid)) {
                return [
                    'tab' => 'pricing',
                    'tab_label' => 'Cost & pricing',
                    'anchor' => '[data-at-validation-vcost="' . $vid . '"]',
                ];
            }
        }
        if (str_starts_with($key, 'simple_qty_')) {
            return ['tab' => 'pricing', 'tab_label' => 'Cost & pricing', 'anchor' => '[data-at-pack-weight-shortcut]'];
        }
        foreach (PricingCostSettings::CHARGES as $chargeKey => $_label) {
            if ($key === $chargeKey . '_rate' || $key === $chargeKey . '_basis') {
                return ['tab' => 'pricing', 'tab_label' => 'Cost & pricing', 'anchor' => '[name="' . $key . '"]'];
            }
        }
        foreach (['wastage_pct', 'packaging_charge', 'margin_pct'] as $scalar) {
            if ($key === $scalar) {
                return ['tab' => 'pricing', 'tab_label' => 'Cost & pricing', 'anchor' => '[name="' . $key . '"]'];
            }
        }
        if ($key === 'save_action') {
            return ['tab' => 'general', 'tab_label' => 'Save', 'anchor' => '[data-at-product-tab-save-actions]'];
        }
        if ($key === 'form') {
            return ['tab' => 'general', 'tab_label' => 'General', 'anchor' => '[data-at-product-tab-save-actions]'];
        }

        return ['tab' => 'general', 'tab_label' => 'General', 'anchor' => '#name'];
    }
}

/** Validation failures surfaced during atomic product save (not unexpected errors). */
final class ProductAdminSaveException extends RuntimeException
{
    /** @param array<string, string> $errors */
    public function __construct(
        public readonly array $errors,
        string $message = 'Product save validation failed.'
    ) {
        parent::__construct($message);
    }
}
