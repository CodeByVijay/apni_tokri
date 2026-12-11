<?php

declare(strict_types=1);

/**
 * Scoped POST handlers for admin product edit (one tab per save).
 */
final class ProductAdminSave
{
    public const ACTION_GENERAL = 'save_general';
    public const ACTION_VARIANTS = 'save_variants';
    public const ACTION_ATTRIBUTES = 'save_attributes';
    public const ACTION_SEO = 'save_seo';
    public const ACTION_COSTING = 'save_costing';
    public const ACTION_IMAGES = 'save_images';

    /** @var list<string> */
    private const ALLOWED = [
        self::ACTION_GENERAL,
        self::ACTION_VARIANTS,
        self::ACTION_ATTRIBUTES,
        self::ACTION_SEO,
        self::ACTION_COSTING,
        'save_pricing_calc',
        self::ACTION_IMAGES,
        'save',
    ];

  /** @var array<string, string> */
    private const TAB_FOR_ACTION = [
        self::ACTION_GENERAL => 'general',
        self::ACTION_VARIANTS => 'variants',
        self::ACTION_ATTRIBUTES => 'attributes',
        self::ACTION_SEO => 'seo',
        self::ACTION_COSTING => 'pricing',
        'save_pricing_calc' => 'pricing',
        self::ACTION_IMAGES => 'images',
        'save' => 'general',
    ];

    public static function isAllowedAction(string $action): bool
    {
        return in_array($action, self::ALLOWED, true);
    }

    public static function tabForAction(string $action): string
    {
        return self::TAB_FOR_ACTION[$action] ?? 'general';
    }

    /**
     * Normalise action from a tab-save POST (handles duplicate fields, scope fallback).
     */
    public static function resolveActionFromPost(array $post): string
    {
        $raw = $post['action'] ?? '';
        if (is_array($raw)) {
            $parts = [];
            foreach ($raw as $v) {
                $s = trim((string) $v);
                if ($s !== '') {
                    $parts[] = $s;
                }
            }
            $raw = $parts !== [] ? $parts[array_key_last($parts)] : '';
        }
        $action = trim((string) $raw);
        if ($action === '') {
            $action = trim((string) ($post['at_save_scope'] ?? ''));
        }
        if ($action === 'save' && (string) ($post['pricing_save_mode'] ?? '') === 'save_pricing_calc') {
            return 'save_pricing_calc';
        }

        return $action;
    }

    public static function canonicalAction(string $action): string
    {
        if ($action === self::ACTION_COSTING) {
            return 'save_pricing_calc';
        }
        if ($action === 'save') {
            return self::ACTION_GENERAL;
        }

        return $action;
    }

    public static function editUrl(?int $productId, string $tab): string
    {
        $base = url_base() . '/admin/products/edit.php';
        if ($productId !== null && $productId > 0) {
            $base .= '?id=' . $productId;
        }
        $hash = $tab !== '' && $tab !== 'general' ? '#' . rawurlencode($tab) : '';

        return $base . $hash;
    }

    /**
     * @return array{
     *   ok: bool,
     *   product_id?: int,
     *   errors?: array<string, string>,
     *   flash?: string,
     *   flash_type?: string,
     *   redirect?: string
     * }
     */
    public static function handlePost(array $post): array
    {
        $rawAction = self::resolveActionFromPost($post);
        if ($rawAction === '') {
            return [
                'ok' => false,
                'errors' => [
                    'save_action' => 'No save action was submitted. Click the tab save button again (do not use a stale or cached page).',
                ],
                'tab' => 'general',
            ];
        }
        if (!self::isAllowedAction($rawAction)) {
            return [
                'ok' => false,
                'errors' => [
                    'save_action' => 'Invalid save action. Refresh the page and try again.',
                ],
                'tab' => self::tabForAction($rawAction),
            ];
        }

        $action = self::canonicalAction($rawAction);
        $postId = isset($post['id']) && $post['id'] !== '' ? (int) $post['id'] : null;
        $tab = self::tabForAction($rawAction);

        try {
            return match ($action) {
                self::ACTION_GENERAL => self::saveGeneral($post, $postId, $tab),
                self::ACTION_VARIANTS => self::saveVariants($post, $postId, $tab),
                self::ACTION_ATTRIBUTES => self::saveAttributes($post, $postId, $tab),
                self::ACTION_SEO => self::saveSeo($post, $postId, $tab),
                'save_pricing_calc' => self::saveCosting($post, $postId, $tab),
                self::ACTION_IMAGES => self::saveImages($post, $postId, $tab),
                default => ['ok' => false, 'errors' => ['form' => 'Invalid save action.']],
            };
        } catch (ProductAdminSaveException $e) {
            return [
                'ok' => false,
                'product_id' => $postId ?? 0,
                'errors' => $e->errors,
                'tab' => $tab,
            ];
        } catch (Throwable $e) {
            $errorRef = strtoupper(substr(bin2hex(random_bytes(8)), 0, 8));
            error_log('ProductAdminSave::handlePost [' . $errorRef . ']: ' . $e->getMessage());

            return [
                'ok' => false,
                'product_id' => $postId ?? 0,
                'errors' => [
                    'form' => 'Something went wrong while saving. Nothing was changed. Try again or contact support and quote reference '
                        . $errorRef . '.',
                ],
                'tab' => $tab,
            ];
        }
    }

    /** @return array<string, mixed> */
    private static function saveGeneral(array $post, ?int $postId, string $tab): array
    {
        $generalInput = [
            'name' => $post['name'] ?? '',
            'slug' => $post['slug'] ?? '',
            'slug_manual' => !empty($post['slug_manual']),
            'sku' => $post['sku'] ?? '',
            'category_id' => $post['category_id'] ?? '',
            'short_description' => $post['short_description'] ?? '',
            'description' => $post['description'] ?? '',
            'product_type' => $post['product_type'] ?? ProductTypeRepository::defaultCode(),
            'status' => $post['status'] ?? 'draft',
            'is_featured' => $post['is_featured'] ?? null,
            'is_bestseller' => $post['is_bestseller'] ?? null,
            'is_new_arrival' => $post['is_new_arrival'] ?? null,
            'save_scope' => 'catalog',
        ];
        $result = ProductRepository::saveGeneral($postId, $generalInput);
        if (empty($result['ok'])) {
            return [
                'ok' => false,
                'product_id' => $postId ?? 0,
                'errors' => $result['errors'] ?? ['form' => (string) ($result['message'] ?? 'Could not save general details.')],
                'tab' => $tab,
            ];
        }
        $savedId = (int) ($result['id'] ?? 0);
        CatalogueGateway::reset();

        return [
            'ok' => true,
            'product_id' => $savedId,
            'flash' => $postId === null ? 'Product created. You can now save other sections.' : 'General details saved.',
            'redirect' => self::editUrl($savedId, $tab),
        ];
    }

    /** @return array<string, mixed> */
    private static function saveVariants(array $post, ?int $postId, string $tab): array
    {
        if ($postId === null || $postId <= 0) {
            return [
                'ok' => false,
                'errors' => ['form' => 'Save general details first to create the product.'],
                'tab' => $tab,
            ];
        }
        $variantRows = ProductAdminForm::variantRowsFromPost($post);
        $errors = ProductAdminForm::validateVariantRows($variantRows);
        if ($errors !== []) {
            return ['ok' => false, 'product_id' => $postId, 'errors' => $errors, 'tab' => $tab];
        }
        $vRes = ProductRepository::saveVariants(
            $postId,
            ProductAdminForm::variantRowsForRepository($variantRows),
            false
        );
        if (empty($vRes['ok'])) {
            return [
                'ok' => false,
                'product_id' => $postId,
                'errors' => ['variants' => (string) ($vRes['message'] ?? 'Variant save failed.')],
                'tab' => $tab,
            ];
        }
        CatalogueGateway::reset();

        return [
            'ok' => true,
            'product_id' => $postId,
            'flash' => 'Variants and stock saved.',
            'redirect' => self::editUrl($postId, $tab),
        ];
    }

    /** @return array<string, mixed> */
    private static function saveAttributes(array $post, ?int $postId, string $tab): array
    {
        if ($postId === null || $postId <= 0) {
            return [
                'ok' => false,
                'errors' => ['form' => 'Save general details first to create the product.'],
                'tab' => $tab,
            ];
        }
        $errors = ProductAdminForm::validateAttributesFromPost($post);
        if ($errors !== []) {
            return ['ok' => false, 'product_id' => $postId, 'errors' => $errors, 'tab' => $tab];
        }
        if (!empty($post[ProductIngredientSync::MANAGED_FLAG]) && isset($post[ProductIngredientSync::LINEUP_POST])) {
            $storedLineup = ProductIngredientSync::lineupMaterialIds(ProductCosting::ingredientsForAdmin($postId));
            $postLineup = ProductIngredientSync::postIntList($post[ProductIngredientSync::LINEUP_POST] ?? []);
            $lineupRes = $postLineup === $storedLineup
                ? ['ok' => true]
                : ProductIngredientSync::syncLineupFromPost($postId, $post);
            if (empty($lineupRes['ok'])) {
                return [
                    'ok' => false,
                    'product_id' => $postId,
                    'errors' => $lineupRes['errors'] ?? ['attributes' => 'Could not update ingredient lineup.'],
                    'tab' => $tab,
                ];
            }
        }
        ProductRepository::saveAttributes(
            $postId,
            ProductIngredientSync::applyAttributesOnSave(
                $postId,
                ProductAdminForm::attributesFromPost($post),
                $post
            )
        );
        CatalogueGateway::reset();

        return [
            'ok' => true,
            'product_id' => $postId,
            'flash' => 'Attributes saved.',
            'redirect' => self::editUrl($postId, $tab),
        ];
    }

    /** @return array<string, mixed> */
    private static function saveSeo(array $post, ?int $postId, string $tab): array
    {
        if ($postId === null || $postId <= 0) {
            return [
                'ok' => false,
                'errors' => ['form' => 'Save general details first to create the product.'],
                'tab' => $tab,
            ];
        }
        $result = ProductRepository::saveSeoFields($postId, [
            'meta_title' => $post['meta_title'] ?? '',
            'meta_description' => $post['meta_description'] ?? '',
            'robots_index' => $post['robots_index'] ?? null,
        ]);
        if (empty($result['ok'])) {
            return [
                'ok' => false,
                'product_id' => $postId,
                'errors' => $result['errors'] ?? ['form' => (string) ($result['message'] ?? 'SEO save failed.')],
                'tab' => $tab,
            ];
        }
        CatalogueGateway::reset();

        return [
            'ok' => true,
            'product_id' => $postId,
            'flash' => (string) ($result['message'] ?? 'SEO details saved.'),
            'redirect' => self::editUrl($postId, $tab),
        ];
    }

    /** @return array<string, mixed> */
    private static function saveCosting(array $post, ?int $postId, string $tab): array
    {
        if ($postId === null || $postId <= 0) {
            return [
                'ok' => false,
                'errors' => ['form' => 'Save general details first to create the product.'],
                'tab' => $tab,
            ];
        }
        if (!Permission::canModule('pricing')) {
            return [
                'ok' => false,
                'product_id' => $postId,
                'errors' => ['pricing' => 'You do not have permission to change pricing settings.'],
                'tab' => $tab,
            ];
        }
        $post['pricing_present'] = '1';
        $adminId = (int) (AdminAuth::id() ?? 0);
        $prep = ProductPricingAdmin::applySimpleModeToPost($postId, $post);
        if ($prep['errors'] !== []) {
            return ['ok' => false, 'product_id' => $postId, 'errors' => $prep['errors'], 'tab' => $tab];
        }
        $save = ProductPricingAdmin::savePricingConfig($postId, $post, $adminId);
        if (empty($save['ok'])) {
            return [
                'ok' => false,
                'product_id' => $postId,
                'errors' => $save['errors'] ?? ['pricing' => 'Costing could not be saved.'],
                'tab' => $tab,
            ];
        }
        $calc = PricingReview::calculateProduct($postId, $adminId);
        $sum = $calc['calc']['summary'] ?? ['variants' => 0, 'errors' => 0];
        $stored = $calc['stored'] ?? ['inserted' => 0, 'superseded' => 0, 'errors' => 0];
        $persisted = (int) ($stored['inserted'] ?? 0) + (int) ($stored['superseded'] ?? 0) + (int) ($stored['kept'] ?? 0);
        $msg = 'Costing saved (selling prices unchanged).';
        if ($persisted > 0) {
            $msg .= ' ' . $persisted . ' suggested price row(s) ready for review — accept then Save prices to publish.';
        } elseif ((int) ($sum['variants'] ?? 0) > 0) {
            $msg .= ' ' . (int) $sum['variants'] . ' price(s) calculated.';
        }
        if ((int) ($sum['errors'] ?? 0) > 0) {
            $msg .= ' ' . (int) $sum['errors'] . ' pack size(s) still need attention.';
        }
        CatalogueGateway::reset();

        return [
            'ok' => true,
            'product_id' => $postId,
            'flash' => $msg,
            'redirect' => self::editUrl($postId, $tab),
        ];
    }

    /** @return array<string, mixed> */
    private static function saveImages(array $post, ?int $postId, string $tab): array
    {
        if ($postId === null || $postId <= 0) {
            return [
                'ok' => false,
                'errors' => ['form' => 'Save general details first to create the product.'],
                'tab' => $tab,
            ];
        }
        $ids = [];
        foreach (preg_split('/\s*,\s*/', (string) ($post['image_order'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $p) {
            if (ctype_digit($p)) {
                $ids[] = (int) $p;
            }
        }
        if ($ids === [] && !empty($post['image_order_from_gallery'])) {
            foreach (preg_split('/\s*,\s*/', (string) $post['image_order_from_gallery'], -1, PREG_SPLIT_NO_EMPTY) as $p) {
                if (ctype_digit($p)) {
                    $ids[] = (int) $p;
                }
            }
        }
        if ($ids !== [] && !ProductImageAdminService::reorder($postId, $ids)) {
            return [
                'ok' => false,
                'product_id' => $postId,
                'errors' => ['images' => 'Could not save image order.'],
                'tab' => $tab,
            ];
        }
        CatalogueGateway::reset();

        return [
            'ok' => true,
            'product_id' => $postId,
            'flash' => $ids === [] ? 'Images are saved as you upload, remove, or reorder them.' : 'Image order saved.',
            'redirect' => self::editUrl($postId, $tab),
        ];
    }
}